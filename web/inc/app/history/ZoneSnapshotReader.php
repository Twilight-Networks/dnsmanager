<?php
/**
 * Datei: inc/app/history/ZoneSnapshotReader.php
 * Zweck: Liest den aktuellen DNS-Inhalt einer Zone unter Zonensperre als ZoneStateSnapshot (AP1/H2a, E23).
 *
 * Konsistenzregeln (MariaDB 11.8, REPEATABLE READ mit innodb_snapshot_isolation = 1 sowie READ COMMITTED):
 * - Aufruf nur in einer offenen Transaktion (sonst LogicException).
 * - Zuerst die Zonenzeile mit SELECT … FOR UPDATE (zones X, Lock-Reihenfolge ARCHITECTURE_CORE.md Abschnitt 1;
 *   bereits gehaltene Sperre wird nur bestätigt).
 * - Danach Serverzuweisung und Records ausschließlich als sperrende Lesevorgänge (LOCK IN SHARE MODE). Sperrende
 *   Lesevorgänge sehen immer den neuesten bestätigten Stand und erzeugen keinen Read-View; das Ergebnis hängt damit
 *   weder vom Zeitpunkt des Read-Views noch von der Isolationsstufe ab, und ein späterer Konflikt (Fehler 1020) kann
 *   aus diesen Lesevorgängen nicht entstehen. lockAndRead() führt keine nicht sperrenden Lesevorgänge aus.
 * - Ausnahme nur für Lesepfade (H3c1): readInSnapshot() liest denselben Inhalt nicht sperrend in einer aktiven Lesesicht
 *   (ReadSnapshot, E180) mit der Berechtigung in jeder Anweisung – für den Vergleich mit dem Head (Z3), nie für Schreibpfade.
 * - Explizite Spalten (Whitelist); keine Hashes, Tokens oder Passwortdaten.
 * - Schreibt nichts.
 */

require_once __DIR__ . '/ReadSnapshot.php';
require_once __DIR__ . '/ZoneStateSnapshot.php';

final class ZoneSnapshotReader
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Sperrt die Zone (X) und liest ihren Snapshot.
     *
     * @return ZoneStateSnapshot|null null = Zone existiert nicht (mehr)
     *
     * @throws LogicException ohne offene Transaktion
     * @throws PDOException bei Datenbankfehlern (Aufrufer: Rollback)
     */
    public function lockAndRead(int $zoneId): ?ZoneStateSnapshot
    {
        if (!$this->pdo->inTransaction()) {
            throw new LogicException('ZoneSnapshotReader::lockAndRead() erfordert eine offene Transaktion');
        }

        $stmt = $this->pdo->prepare(
            'SELECT name, type, ttl, prefix_length, soa_ns, soa_mail, soa_refresh, soa_retry, soa_expire, soa_minimum'
            . ' FROM zones WHERE id = ? FOR UPDATE'
        );
        $stmt->bindValue(1, $zoneId, PDO::PARAM_INT);
        $stmt->execute();
        $zone = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if ($zone === false) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            'SELECT server_id, is_master FROM zone_servers WHERE zone_id = ? ORDER BY server_id LOCK IN SHARE MODE'
        );
        $stmt->bindValue(1, $zoneId, PDO::PARAM_INT);
        $stmt->execute();
        $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        $stmt = $this->pdo->prepare(
            'SELECT name, type, content, ttl, server_id FROM records WHERE zone_id = ? ORDER BY id LOCK IN SHARE MODE'
        );
        $stmt->bindValue(1, $zoneId, PDO::PARAM_INT);
        $stmt->execute();
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return ZoneStateSnapshot::fromRows($zone, $assignments, $records);
    }

    /**
     * H3c1 (Z3 der Synchronisationsfakten, docs/ARCHITECTURE_HISTORY.md Abschnitt 5o): aktueller Inhalt der Zone in einer
     * aktiven Lesesicht (ReadSnapshot), NICHT sperrend. Gleiche Spalten, gleiche Reihenfolge und gleicher Aufbau
     * (ZoneStateSnapshot::fromRows) wie lockAndRead(); der Hash ist damit mit head_hash vergleichbar. Die Berechtigung steht
     * in jeder Anweisung ($access: Bedingung aus ZoneAccess::readableZoneCondition() auf z.id). Nur für Lesepfade; Schreibpfade
     * verwenden weiterhin ausschließlich lockAndRead().
     *
     * @param array{sql: string, params: array<int, int>} $access
     * @return ZoneStateSnapshot|null null = Zone nicht vorhanden oder nicht berechtigt
     *
     * @throws LogicException ohne aktive Lesesicht derselben Verbindung
     */
    public function readInSnapshot(int $zoneId, array $access, ReadSnapshot $snapshot): ?ZoneStateSnapshot
    {
        $snapshot->assertActiveOn($this->pdo);
        $sql = $access['sql'] ?? null;
        $params = $access['params'] ?? null;
        if (!is_string($sql) || $sql === '' || !is_array($params) || array_filter($params, static fn ($p): bool => !is_int($p)) !== []) {
            throw new InvalidArgumentException('Ungültige Berechtigungsbedingung');
        }
        $params = array_values($params);
        $read = function (string $query) use ($zoneId, $params): array {
            $stmt = $this->pdo->prepare($query);
            $i = 1;
            foreach (array_merge([$zoneId], $params) as $p) {
                $stmt->bindValue($i++, $p, PDO::PARAM_INT);
            }
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows;
        };

        $zone = $read('SELECT z.name, z.type, z.ttl, z.prefix_length, z.soa_ns, z.soa_mail, z.soa_refresh, z.soa_retry, z.soa_expire,'
            . " z.soa_minimum FROM zones z WHERE z.id = ? AND ($sql)");
        if ($zone === []) {
            return null;
        }
        $assignments = $read('SELECT zs.server_id, zs.is_master FROM zones z JOIN zone_servers zs ON zs.zone_id = z.id'
            . " WHERE z.id = ? AND ($sql) ORDER BY zs.server_id");
        $records = $read('SELECT r.name, r.type, r.content, r.ttl, r.server_id FROM zones z JOIN records r ON r.zone_id = z.id'
            . " WHERE z.id = ? AND ($sql) ORDER BY r.id");

        return ZoneStateSnapshot::fromRows($zone[0], $assignments, $records);
    }

    /**
     * H3c2 (M12, docs/ARCHITECTURE_HISTORY.md Abschnitt 5p): gebündelte Fassung von readInSnapshot() für alle berechtigten
     * Zonen (bzw. genau eine, $zoneId) mit genau drei Anweisungen. Gleiche Spalten in derselben Reihenfolge und gleicher
     * Aufbau (ZoneStateSnapshot::fromRows) wie lockAndRead() und readInSnapshot(); die Zonen-ID (zone_key) wird nur zur
     * Zuordnung mitgelesen und vor fromRows entfernt. Nicht sperrend, Berechtigung in jeder Anweisung, aktive Lesesicht
     * derselben Verbindung erforderlich.
     *
     * @param array{sql: string, params: array<int, int>} $access
     * @return array<int, ZoneStateSnapshot> zone_id => Snapshot (nur berechtigte, vorhandene Zonen)
     *
     * @throws LogicException ohne aktive Lesesicht derselben Verbindung
     */
    public function readManyInSnapshot(array $access, ?int $zoneId, ReadSnapshot $snapshot): array
    {
        $snapshot->assertActiveOn($this->pdo);
        $sql = $access['sql'] ?? null;
        $params = $access['params'] ?? null;
        if (!is_string($sql) || $sql === '' || !is_array($params) || array_filter($params, static fn ($p): bool => !is_int($p)) !== []) {
            throw new InvalidArgumentException('Ungültige Berechtigungsbedingung');
        }
        $bind = array_merge(array_values($params), $zoneId === null ? [] : [$zoneId]);
        $filter = $zoneId === null ? '' : ' AND z.id = ?';
        $read = function (string $query) use ($bind): array {
            $stmt = $this->pdo->prepare($query);
            $i = 1;
            foreach ($bind as $p) {
                $stmt->bindValue($i++, $p, PDO::PARAM_INT);
            }
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows;
        };

        $zones = $read('SELECT z.id AS zone_key, z.name, z.type, z.ttl, z.prefix_length, z.soa_ns, z.soa_mail, z.soa_refresh, z.soa_retry, z.soa_expire,'
            . " z.soa_minimum FROM zones z WHERE ($sql)$filter ORDER BY z.id");
        $assignments = $read('SELECT z.id AS zone_key, zs.server_id, zs.is_master FROM zones z JOIN zone_servers zs ON zs.zone_id = z.id'
            . " WHERE ($sql)$filter ORDER BY z.id, zs.server_id");
        $records = $read('SELECT z.id AS zone_key, r.name, r.type, r.content, r.ttl, r.server_id FROM zones z JOIN records r ON r.zone_id = z.id'
            . " WHERE ($sql)$filter ORDER BY z.id, r.id");
        $group = static function (array $rows): array {
            $out = [];
            foreach ($rows as $row) {
                $key = (int)$row['zone_key'];
                unset($row['zone_key']);
                $out[$key][] = $row;
            }
            return $out;
        };
        $byAssignment = $group($assignments);
        $byRecord = $group($records);
        $out = [];
        foreach ($group($zones) as $key => $zoneRows) {
            $out[$key] = ZoneStateSnapshot::fromRows($zoneRows[0], $byAssignment[$key] ?? [], $byRecord[$key] ?? []);
        }

        return $out;
    }
}
