<?php
/**
 * Datei: inc/app/publish/ServerVerificationStore.php
 * Zweck: Einziger Schreiber von zone_server_verification (AS4b; Datenvertrag AS3 Abschnitt 5h, Ordnungs- und
 *        Schreibvertrag Abschnitt 5i/5j, K3). Statisch geprüft: keine andere Stelle schreibt die Tabelle.
 *
 * Beobachtung (je Zone × Server):
 * - "letzte Beobachtung" (last_*) wird bei jeder angenommenen Beobachtung vollständig ersetzt;
 * - "letzter positiver Nachweis" (verified_*) wird NUR bei last_state = verified geschrieben – in jedem anderen Fall steht
 *   er nicht in der Änderung und bleibt technisch unveränderbar erhalten (keine Löschung, kein Überschreiben).
 *
 * Ordnungsvertrag (J7, K3) – Schlüssel (last_run_id, Quelle), last_run_id NULL ≙ 0, nie die SOA-Serial:
 * - Publish (conf_sync, cleanup): last_run_id = erzeugender Lauf R; geschrieben nur, solange R lebt (assertRunAlive in
 *   derselben Transaktion).
 * - Monitoring: last_run_id = Wasserstand W (zuletzt abgeschlossener Lauf vor Beginn der Beobachtung); der Aufrufer hält
 *   bei der Speicherung den Publish-Lock und hat W unter diesem Lock erneut bestätigt (MonitoringService).
 * - größerer Schlüssel ⇒ annehmen, kleinerer ⇒ ablehnen (stale); gleicher Schlüssel ⇒ ausdrückliche Rangfolge
 *   (ACCEPT_EQUAL): conf_sync → cleanup, Publish → Monitoring, Monitoring → Monitoring; alles andere ablehnen.
 *
 * Schreibtransaktion: erste Anweisung ist die sperrende Lesung der Zeile (kein vorheriger konsistenter Read; vermeidet
 * 1020 unter REPEATABLE READ mit Snapshot-Isolation); last_observed_at = GREATEST(NOW(6), bisheriger Wert) (monoton,
 * chk_zsv_verified_order). Die CHECKs aus AS3 bleiben unverändert wirksam. Fehler sind nicht sicherheitsrelevant (wie
 * J4): Rollback, Logzeile "[publish] Verifikation: …", Bericht; 1020/1213 einmal erneut, sonst keine Wiederholung. Das
 * operative Ergebnis bleibt unverändert.
 *
 * AS5 (D20–D23, docs/ARCHITECTURE_HISTORY.md Abschnitt 5k): Mit SerialReferenceStore wird jede angenommene Beobachtung in
 * DERSELBEN Transaktion zusätzlich in zone_serial_references gespiegelt (mit Historie; der Datenvertrag dieser Tabelle und
 * die Regeln oben bleiben unverändert). Eine nach dem Ordnungsvertrag abgewiesene oder ohne Laufberechtigung eingehende
 * Beobachtung wird dort ohne gesicherte Ordnung (order_certain 0) festgehalten. Scheitert die Speicherung, wird eine
 * Verlustmarke geschrieben (Ergebnis failed); scheitert auch diese, lautet das Ergebnis lost. Ob ein Lauf daraufhin endet,
 * entscheidet der Aufrufer (PublishJournal: Abbruch, D22).
 */

require_once __DIR__ . '/PublishLedger.php';
require_once __DIR__ . '/PublishRun.php';
require_once __DIR__ . '/RunLockLost.php';
require_once __DIR__ . '/SerialReferenceStore.php';

final class ServerVerificationStore
{
    public const STATES = ['verified', 'serial_differs', 'still_served', 'absent', 'unknown'];

    /** Rangfolge bei gleichem Ordnungsschlüssel: [bestehende Quelle, neue Quelle] ⇒ annehmen (K3) */
    private const ACCEPT_EQUAL = [
        'conf_sync>cleanup' => true,
        'conf_sync>monitoring' => true,
        'cleanup>monitoring' => true,
        'monitoring>monitoring' => true,
    ];

    private PDO $pdo;
    private Closure $log;
    /** @var array<string, int> */
    private array $counts = ['stored' => 0, 'stale' => 0, 'failed' => 0, 'lost' => 0];
    /** @var string[] */
    private array $errors = [];

    public function __construct(PDO $pdo, ?callable $log = null, private readonly ?SerialReferenceStore $refs = null)
    {
        $this->pdo = $pdo;
        $this->log = $log !== null ? Closure::fromCallable($log) : static function (string $l, string $m): void {
        };
    }

    /** Entscheidung nach dem Ordnungsvertrag (rein) */
    public static function accepts(?array $row, string $newMethod, int $newKey): bool
    {
        if ($row === null) {
            return true;
        }
        $rowKey = (int)($row['last_run_id'] ?? 0);
        if ($newKey !== $rowKey) {
            return $newKey > $rowKey;
        }

        return isset(self::ACCEPT_EQUAL[(string)$row['last_method'] . '>' . $newMethod]);
    }

    /**
     * Publish-Beobachtung (conf_sync, cleanup) im laufenden Lauf.
     *
     * @param array{state: string, reason?: ?string, served?: ?int, fileSerial?: ?int, fileHash?: ?string} $obs
     * @return string stored | stale | failed | lost (AS5: auch die Verlustmarke nicht speicherbar)
     */
    public function recordPublish(PublishLedger $ledger, PublishRun $run, string $method, int $zoneId, string $zoneName,
        int $serverId, string $serverName, array $obs, ?int $attemptId): string
    {
        if (!in_array($method, ['conf_sync', 'cleanup'], true)) {
            throw new InvalidArgumentException("Ungültige Quelle '$method'");
        }

        return $this->write($method, $run->id, $run->id, $attemptId, $zoneId, $zoneName, $serverId, $serverName, $obs,
            static fn () => $ledger->assertRunAlive($run));
    }

    /**
     * Monitoring-Beobachtungen; der Aufrufer hält den Publish-Lock und hat den Wasserstand W bestätigt.
     *
     * @param array<int, array{zoneId: int, zoneName: string, serverId: int, serverName: string, obs: array}> $items
     * @return array<string, int>
     */
    public function recordMonitoring(int $watermark, array $items): array
    {
        usort($items, static fn (array $a, array $b): int => [$a['zoneId'], $a['serverId']] <=> [$b['zoneId'], $b['serverId']]);
        $n = ['stored' => 0, 'stale' => 0, 'failed' => 0, 'lost' => 0];
        foreach ($items as $it) {
            $r = $this->write('monitoring', $watermark, null, null, (int)$it['zoneId'], (string)$it['zoneName'],
                (int)$it['serverId'], (string)$it['serverName'], $it['obs'], null);
            $n[$r]++;
        }

        return $n;
    }

    /**
     * AS5 (E87): Lesemethode für die Serial-Referenzermittlung (SerialReferenceReader) – alle Zeilen eines normalisierten
     * Zonennamens (auch gelöschter Vorgänger) für die gegebenen Server. Nicht sperrend.
     *
     * @param list<int> $serverIds
     * @return list<array<string, mixed>>
     */
    public function rowsForName(string $normName, array $serverIds): array
    {
        if ($serverIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($serverIds), '?'));
        $stmt = $this->pdo->prepare("SELECT * FROM zone_server_verification WHERE LOWER(TRIM(TRAILING '.' FROM zone_name)) = ?"
            . " AND server_id IN ($in) ORDER BY zone_id, server_id");
        $stmt->execute(array_merge([$normName], array_map('intval', $serverIds)));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }

    /** Spalten der lesenden Synchronisationsfakten (H3c1, E178): feste Liste, keine weiteren Felder */
    public const SYNC_COLUMNS = ['zone_id', 'server_id', 'zone_name', 'server_name', 'last_state', 'last_reason', 'last_method',
        'last_served_serial', 'last_file_serial', 'last_file_hash', 'last_run_id', 'last_attempt_id', 'last_observed_at',
        'verified_serial', 'verified_file_hash', 'verified_run_id', 'verified_at'];

    /**
     * H3c1 (E178, docs/ARCHITECTURE_HISTORY.md Abschnitt 5o): Beobachtungen aller Server zur Zone $zoneId – nur lesend,
     * nicht sperrend, mit der Berechtigung in derselben Anweisung. $access ist die Bedingung aus
     * ZoneAccess::readableZoneCondition() auf die Spalte z.id (aktuelle Zone); ohne Berechtigung oder für eine nicht
     * (mehr) vorhandene Zone entsteht keine Zeile. last_* ist die aktuelle Beobachtung, verified_* nur historisch (E171).
     *
     * @param array{sql: string, params: array<int, int>} $access
     * @return list<array<string, mixed>> geordnet nach server_id
     */
    public function readForZone(int $zoneId, array $access): array
    {
        [$sql, $params] = self::accessParts($access);
        $cols = implode(', ', array_map(static fn (string $c): string => "v.$c", self::SYNC_COLUMNS));
        $stmt = $this->pdo->prepare("SELECT $cols FROM zones z JOIN zone_server_verification v ON v.zone_id = z.id"
            . " WHERE z.id = ? AND ($sql) ORDER BY v.server_id");
        $stmt->execute(array_merge([$zoneId], $params));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }

    /**
     * H3c1 (Review PR #115, R2): Beobachtungen FRÜHERER Zonen-IDs desselben normalisierten Namens wie die aktuelle Zone
     * $zoneId (gelöschte Vorgänger; Grundlage der Referenzlückenregel des SerialReferenceReader über rowsForName()). Nur als
     * interne, namensbezogene Fakten – nie als aktuelle Beobachtung der Zone. Nicht sperrend; Berechtigung auf die aktuelle
     * Zone (z.id) in derselben Anweisung; Zeilen der aktuellen Zonen-ID liefert ausschließlich readForZone().
     *
     * @param array{sql: string, params: array<int, int>} $access
     * @return list<array<string, mixed>> geordnet nach zone_id, server_id
     */
    public function readHistoricForName(int $zoneId, array $access): array
    {
        [$sql, $params] = self::accessParts($access);
        $cols = implode(', ', array_map(static fn (string $c): string => "v.$c", self::SYNC_COLUMNS));
        $stmt = $this->pdo->prepare("SELECT $cols FROM zones z JOIN zone_server_verification v"
            . " ON LOWER(TRIM(TRAILING '.' FROM v.zone_name)) = LOWER(TRIM(TRAILING '.' FROM z.name)) AND v.zone_id <> z.id"
            . " WHERE z.id = ? AND ($sql) ORDER BY v.zone_id, v.server_id");
        $stmt->execute(array_merge([$zoneId], $params));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }

    /**
     * H3c2 (M12, docs/ARCHITECTURE_HISTORY.md Abschnitt 5p): gebündelte Fassung von readForZone() für alle berechtigten
     * Zonen (bzw. genau eine, $zoneId) in EINER Anweisung – gleiche Spalten, gleiche Berechtigung ($access auf z.id) in
     * derselben Anweisung, nicht sperrend. Keine Parameterliste proportional zur Zonenzahl.
     *
     * @param array{sql: string, params: array<int, int>} $access
     * @return list<array<string, mixed>> geordnet nach zone_id, server_id
     */
    public function readForZones(array $access, ?int $zoneId = null): array
    {
        [$sql, $params] = self::accessParts($access);
        $cols = implode(', ', array_map(static fn (string $c): string => "v.$c", self::SYNC_COLUMNS));
        $stmt = $this->pdo->prepare("SELECT $cols FROM zones z JOIN zone_server_verification v ON v.zone_id = z.id"
            . " WHERE ($sql)" . ($zoneId === null ? '' : ' AND z.id = ?') . ' ORDER BY v.zone_id, v.server_id');
        $stmt->execute(array_merge($params, $zoneId === null ? [] : [$zoneId]));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }

    /**
     * H3c2 (M12): gebündelte Fassung von readHistoricForName(): Beobachtungen früherer Zonen-IDs desselben normalisierten
     * Namens je berechtigter aktueller Zone (Spalte current_zone_id), nie die aktuelle Zone selbst. Berechtigung auf die
     * aktuelle Zone in derselben Anweisung, nicht sperrend.
     *
     * @param array{sql: string, params: array<int, int>} $access
     * @return list<array<string, mixed>> geordnet nach current_zone_id, zone_id, server_id
     */
    public function readHistoricForNames(array $access, ?int $zoneId = null): array
    {
        [$sql, $params] = self::accessParts($access);
        $cols = implode(', ', array_map(static fn (string $c): string => "v.$c", self::SYNC_COLUMNS));
        $stmt = $this->pdo->prepare("SELECT z.id AS current_zone_id, $cols FROM zones z JOIN zone_server_verification v"
            . " ON LOWER(TRIM(TRAILING '.' FROM v.zone_name)) = LOWER(TRIM(TRAILING '.' FROM z.name)) AND v.zone_id <> z.id"
            . " WHERE ($sql)" . ($zoneId === null ? '' : ' AND z.id = ?') . ' ORDER BY z.id, v.zone_id, v.server_id');
        $stmt->execute(array_merge($params, $zoneId === null ? [] : [$zoneId]));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }

    /**
     * @param array<string, mixed> $access
     * @return array{0: string, 1: list<int>}
     */
    private static function accessParts(array $access): array
    {
        $sql = $access['sql'] ?? null;
        $params = $access['params'] ?? null;
        if (!is_string($sql) || $sql === '' || !is_array($params)) {
            throw new InvalidArgumentException('Ungültige Berechtigungsbedingung');
        }
        foreach ($params as $p) {
            if (!is_int($p)) {
                throw new InvalidArgumentException('Ungültige Berechtigungsbedingung');
            }
        }

        return [$sql, array_values($params)];
    }

    /** AS5 (D5, E87): Server mit Zeilen für einen normalisierten Zonennamen */
    public function serverIdsForName(string $normName): array
    {
        $stmt = $this->pdo->prepare("SELECT DISTINCT server_id FROM zone_server_verification WHERE LOWER(TRIM(TRAILING '.' FROM zone_name)) = ?");
        $stmt->execute([$normName]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $stmt->closeCursor();

        return $ids;
    }

    /**
     * Eindeutige Zuordnung eines Cleanup-Ergebnisses (O5): genau eine bestehende Zeile mit diesem Server und Zonennamen,
     * deren Zone dem Server nicht (mehr) zugewiesen ist. Keine Ableitung aus dem Namen allein, keine Neuanlage.
     *
     * Ein Lesefehler gilt wie eine nicht eindeutige Zuordnung (keine Beobachtung, Zähler failed, Logzeile); das operative
     * Ergebnis des Cleanups bleibt unberührt.
     *
     * @return array{zoneId: int, zoneName: string}|null
     */
    public function resolveCleanupPair(int $serverId, string $zoneName): ?array
    {
        try {
            return $this->resolvePair($serverId, $zoneName);
        } catch (Throwable $e) {
            $this->counts['failed']++;
            $this->errors[] = "Cleanup-Zuordnung $zoneName Server $serverId: " . $e->getMessage();
            ($this->log)('warning', "[publish] Verifikation: Cleanup-Zuordnung $zoneName Server $serverId – " . $e->getMessage());
            return null;
        }
    }

    /** @return array{zoneId: int, zoneName: string}|null */
    private function resolvePair(int $serverId, string $zoneName): ?array
    {
        $stmt = $this->pdo->prepare('SELECT zone_id FROM zone_server_verification WHERE server_id = ? AND zone_name = ?');
        $stmt->execute([$serverId, $zoneName]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $stmt->closeCursor();
        if (count($ids) !== 1) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM zone_servers WHERE zone_id = ? AND server_id = ?');
        $stmt->execute([$ids[0], $serverId]);
        $assigned = (int)$stmt->fetchColumn() > 0;
        $stmt->closeCursor();

        return $assigned ? null : ['zoneId' => $ids[0], 'zoneName' => $zoneName];
    }

    /** @return array{stored: int, stale: int, failed: int, lost: int, errors: string[]} */
    public function report(): array
    {
        return $this->counts + ['errors' => $this->errors];
    }

    /**
     * Felder der letzten Beobachtung nach Zustand (Datenvertrag 5h; inkonsistente Angaben sind ein Programmfehler).
     *
     * @return array{0: ?int, 1: ?int, 2: ?string} [served, fileSerial, fileHash]
     */
    private static function lastFields(array $obs): array
    {
        $state = $obs['state'] ?? null;
        $served = $obs['served'] ?? null;
        $fs = $obs['fileSerial'] ?? null;
        $fh = $obs['fileHash'] ?? null;
        $ok = match ($state) {
            'verified' => $served !== null && $fs !== null && $served === $fs && $fh !== null,
            'serial_differs' => $served !== null && $fs !== null && $served !== $fs,
            'still_served' => $served !== null,
            'absent' => $served === null,
            'unknown' => true,
            default => false,
        };
        if (!$ok) {
            throw new LogicException("Beobachtung $state mit unvollständigen oder widersprüchlichen Werten");
        }
        if ($state === 'still_served' || $state === 'absent') {
            return [$served, null, null];
        }

        return [$served, $fs, $fh];
    }

    private function write(string $method, int $orderKey, ?int $proofRunId, ?int $attemptId, int $zoneId, string $zoneName,
        int $serverId, string $serverName, array $obs, ?callable $inTrx): string
    {
        $what = "Zone $zoneName Server $serverName ($method)";
        for ($try = 1; $try <= 2; $try++) {
            try {
                [$served, $fs, $fh] = self::lastFields($obs);
                $reason = $obs['reason'] ?? null;
                if ($reason !== null && preg_match('/^[a-z0-9_:]{1,64}$/D', $reason) !== 1) {
                    $reason = null;
                }
                $this->pdo->beginTransaction();
                $stmt = $this->pdo->prepare('SELECT * FROM zone_server_verification WHERE zone_id = ? AND server_id = ? FOR UPDATE');
                $stmt->execute([$zoneId, $serverId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
                $stmt->closeCursor();
                if ($inTrx !== null) {
                    $inTrx();
                }
                if (!self::accepts($row, $method, $orderKey)) {
                    $this->pdo->rollBack();
                    ($this->log)('info', "[publish] Verifikation: $what veraltet (Schlüssel $orderKey/$method, vorhanden "
                        . ($row['last_run_id'] ?? 0) . '/' . $row['last_method'] . ') – nicht gespeichert');
                    return $this->uncertain($method, $orderKey, $attemptId, $zoneId, $zoneName, $serverId, $serverName, $obs, $what);
                }
                $stmt = $this->pdo->prepare('SELECT GREATEST(NOW(6), COALESCE(?, NOW(6)))');
                $stmt->execute([$row['last_observed_at'] ?? null]);
                $at = (string)$stmt->fetchColumn();
                $stmt->closeCursor();
                $runId = $orderKey > 0 ? $orderKey : null;
                $last = ['zone_name' => $zoneName, 'server_name' => $serverName, 'last_state' => $obs['state'], 'last_reason' => $reason,
                    'last_method' => $method, 'last_served_serial' => $served, 'last_file_serial' => $fs, 'last_file_hash' => $fh,
                    'last_run_id' => $runId, 'last_attempt_id' => $attemptId, 'last_observed_at' => $at];
                if ($obs['state'] === 'verified') {
                    // positiver Nachweis = genau diese Beobachtung (chk_zsv_verified_current)
                    $last += ['verified_serial' => $served, 'verified_file_hash' => $fh, 'verified_run_id' => $proofRunId, 'verified_at' => $at];
                }
                // AS5 (D20): dieselbe Beobachtung mit Historie in zone_serial_references (gleiche Transaktion)
                $this->refs?->mirrorObservation($row, $method, $orderKey, $attemptId, $zoneId, $zoneName, $serverId, $serverName,
                    ['state' => $obs['state'], 'reason' => $reason, 'served' => $served, 'fileSerial' => $fs, 'fileHash' => $fh]);
                if ($row === null) {
                    $cols = array_merge(['zone_id', 'server_id'], array_keys($last));
                    $this->pdo->prepare('INSERT INTO zone_server_verification (' . implode(', ', $cols) . ') VALUES ('
                        . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute(array_merge([$zoneId, $serverId], array_values($last)));
                } else {
                    $set = implode(', ', array_map(static fn (string $c): string => "$c = ?", array_keys($last)));
                    $this->pdo->prepare("UPDATE zone_server_verification SET $set WHERE zone_id = ? AND server_id = ?")
                        ->execute(array_merge(array_values($last), [$zoneId, $serverId]));
                }
                $this->pdo->commit();
                $this->counts['stored']++;
                return 'stored';
            } catch (RunLockLost $e) {
                $this->rollbackQuietly();
                ($this->log)('warning', "[publish] Verifikation: $what ohne Laufberechtigung – nicht gespeichert");
                return $this->uncertain($method, $orderKey, $attemptId, $zoneId, $zoneName, $serverId, $serverName, $obs, $what);
            } catch (Throwable $e) {
                $this->rollbackQuietly();
                $code = $e instanceof PDOException ? (int)($e->errorInfo[1] ?? 0) : 0;
                if ($try === 1 && in_array($code, [1020, 1213], true)) {
                    continue;
                }
                $this->counts['failed']++;
                $this->errors[] = "$what: " . $e->getMessage();
                ($this->log)('warning', "[publish] Verifikation: $what – " . $e->getMessage());
                return $this->loss($orderKey, $method === 'conf_sync' ? $attemptId : null, $zoneId, $zoneName, $serverId, $serverName,
                    'observation_not_stored', $what);
            }
        }

        return 'failed';
    }

    /**
     * AS5 (D23): nicht angenommene Beobachtung ohne gesicherte Ordnung festhalten (Messwerte gehen nicht verloren, lösen
     * aber nichts ab). Scheitert das, Verlustmarke.
     *
     * Review AS5 (Befund 1): Ergebnis wird an write() und damit an recordPublish()/recordMonitoring() weitergereicht –
     * stale (ungeordnete Referenz gespeichert bzw. ohne Serial-Referenzen), failed (Speicherung gescheitert, Verlustmarke
     * gespeichert), lost (auch die Verlustmarke fehlt). Zähler: stale nur bei Erfolg; sonst failed (und lost über loss()).
     *
     * @return string stale | failed | lost
     */
    private function uncertain(string $method, int $orderKey, ?int $attemptId, int $zoneId, string $zoneName, int $serverId,
        string $serverName, array $obs, string $what): string
    {
        if ($this->refs === null) {
            $this->counts['stale']++;
            return 'stale';
        }
        try {
            [$served, $fs, $fh] = self::lastFields($obs);
            $reason = $obs['reason'] ?? null;
            if ($reason !== null && preg_match('/^[a-z0-9_:]{1,64}$/D', $reason) !== 1) {
                $reason = null;
            }
            $this->refs->recordUncertain($method, $orderKey, $attemptId, $zoneId, $zoneName, $serverId, $serverName,
                ['state' => $obs['state'], 'reason' => $reason, 'served' => $served, 'fileSerial' => $fs, 'fileHash' => $fh]);
        } catch (Throwable $e) {
            $this->counts['failed']++;
            $this->errors[] = "$what: ungeordnete Serial-Referenz nicht gespeichert: " . $e->getMessage();
            ($this->log)('warning', "[publish] Verifikation: $what – ungeordnete Serial-Referenz nicht gespeichert: " . $e->getMessage());
            return $this->loss($orderKey, $method === 'conf_sync' ? $attemptId : null, $zoneId, $zoneName, $serverId, $serverName,
                'uncertain_not_stored', $what);
        }
        $this->counts['stale']++;

        return 'stale';
    }

    /** AS5 (D22): Verlustmarke; Ergebnis failed (Marke gespeichert) bzw. lost (auch die Marke fehlt) */
    private function loss(int $runKey, ?int $attemptId, int $zoneId, string $zoneName, int $serverId, string $serverName,
        string $reason, string $what): string
    {
        if ($this->refs === null) {
            return 'failed';
        }
        try {
            $this->refs->recordLoss($runKey, $attemptId, $zoneId, $zoneName, $serverId, $serverName, $reason);
            return 'failed';
        } catch (Throwable $e) {
            $this->counts['lost']++;
            $this->errors[] = "$what: Verlustmarke nicht gespeichert: " . $e->getMessage();
            ($this->log)('error', "[publish] Verifikation: $what – Verlustmarke nicht gespeichert: " . $e->getMessage());
            return 'lost';
        }
    }

    private function rollbackQuietly(): void
    {
        try {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        } catch (Throwable $e) {
            // Transaktion bereits beendet (z. B. 1020/1213)
        }
    }
}
