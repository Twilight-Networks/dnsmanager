<?php
/**
 * Datei: inc/app/publish/ZoneSyncReadService.php
 * Zweck: Faktenleser und rollenbezogene Lesepfade des Synchronisationsmodells (H3c1/H3c2, docs/ARCHITECTURE_HISTORY.md
 *        Abschnitte 5o und 5p, E176–E178, E181, E187–E189): liest alle Fakten in EINER Lesesicht (ReadSnapshot, E180).
 *
 * - getZoneSyncFacts() (H3c1, INTERN): ungefilterte Fakten einer Zone (ZoneSyncFacts); kein Web-, API- oder MCP-Vertrag,
 *   nur im Core aufgerufen (statisch geprüft).
 * - getZoneSync() (H3c2): autorisierter Faktenleser → reiner ZoneSyncEvaluator → SyncViewPolicy für eine Zone.
 * - listZoneSyncOverview() (H3c2): dieselbe Kette für alle berechtigten Zonen in derselben Lesesicht.
 * Beide H3c2-Pfade und getZoneSyncFacts() verwenden denselben gebündelten Faktenleser (readFacts, M12): jede Lesephase ist
 * EINE Anweisung für alle betroffenen Zonen (keine Anweisung je Zone, Server, Versuch oder Referenz); die Zuordnung zu den
 * Zonen erfolgt in PHP, die Ableitung je Zone über das unveränderte ZoneSyncFacts::derive(). Ungefilterte Fakten verlassen
 * den Core nicht: getZoneSync()/listZoneSyncOverview() liefern nur die explizite Projektion der SyncViewPolicy.
 *
 * Regeln:
 * - Ausschließlich nicht sperrende SELECT-Anweisungen; keine Schreibvorgänge, keine Sperren. Einzige Live-Abfrage ist die
 *   gebündelte Lebendigkeit laufender Läufe (PublishJournalReader::aliveRuns, J5/E181) zum Lesezeitpunkt.
 * - Berechtigung in JEDER zonenbezogenen Anweisung über ZoneAccess::readableZoneCondition() auf z.id (Verbindung über
 *   zones z). Ausgenommen sind nur installationsweite Marken ohne Zonenbezug (AS5-Epoche und Laufmarken) und die
 *   Lebendigkeitsprüfung bereits berechtigt gelesener Lauf-IDs.
 * - Verification Store und Serial-Referenzen nur über ihre gekapselten Leser (E87/E178); der aktuelle Inhalt nur über
 *   ZoneSnapshotReader (nicht sperrend in der Lesesicht).
 * - Gelöschte Zone: nur admin erhält eine Faktenmenge "gelöscht" (Z0); sonst null wie nicht vorhanden.
 * - Feste Lesereihenfolge (Phasen für deterministische Nebenläufigkeitstests): zone, content, assignments, attempts,
 *   targets, verification, serial_refs, name_journal, cleanup, runs, reactivations, system.
 * - Keine Zustandsableitung in diesem Leser (nur ZoneSyncEvaluator), keine Feldauswahl (nur SyncViewPolicy).
 */

require_once __DIR__ . '/../Actor.php';
require_once __DIR__ . '/../ActorAccess.php';
require_once __DIR__ . '/../ZoneAccess.php';
require_once __DIR__ . '/../history/HistoryRefSealer.php';
require_once __DIR__ . '/../history/HistoryTime.php';
require_once __DIR__ . '/../history/ReadSnapshot.php';
require_once __DIR__ . '/../history/ZoneSnapshotReader.php';
require_once __DIR__ . '/PublishJournalReader.php';
require_once __DIR__ . '/SerialReferenceStore.php';
require_once __DIR__ . '/ServerVerificationStore.php';
require_once __DIR__ . '/SyncViewPolicy.php';
require_once __DIR__ . '/ZoneSyncEvaluator.php';
require_once __DIR__ . '/ZoneSyncFacts.php';

final class ZoneSyncReadService
{
    /** Höchstzahl der Lauf-IDs je Anweisung (Parametergrenze; Zahl der Anweisungen wächst nur mit der Datenmenge) */
    public const RUN_CHUNK = 1000;

    private ReadSnapshot $snapshot;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ZoneAccess $zoneAccess,
        private readonly ActorAccess $actorAccess,
        ?ReadSnapshot $snapshot = null,
        private readonly ?HistoryRefSealer $sealer = null
    ) {
        if ($snapshot !== null && !$snapshot->usesConnection($pdo)) {
            throw new InvalidArgumentException('Lesesicht gehört zu einer anderen Verbindung.');
        }
        $this->snapshot = $snapshot ?? new ReadSnapshot($pdo);
    }

    /**
     * Alle Synchronisationsfakten einer Zone in einer Lesesicht (H3c1, intern).
     *
     * @return ZoneSyncFacts|null null = Zone nicht vorhanden oder nicht berechtigt (gelöschte Zone: nur admin, als "gelöscht")
     *
     * @throws InvalidArgumentException bei ungültiger Zonen-ID
     * @throws LogicException bei bereits offener Transaktion
     */
    public function getZoneSyncFacts(Actor $actor, int $zoneId): ?ZoneSyncFacts
    {
        self::assertZoneId($zoneId);

        return $this->snapshot->run(fn (ReadSnapshot $s): ?ZoneSyncFacts => $this->factsOfZone($actor, $zoneId, $s));
    }

    /**
     * H3c2: rollenbezogener Synchronisationszustand einer Zone (Abschnitt 5p, Feldvertrag der SyncViewPolicy).
     *
     * @return array<string, mixed>|null null = nicht vorhanden, nicht berechtigt, andere Rolle oder (Nicht-Admin) gelöscht
     *
     * @throws InvalidArgumentException bei ungültiger Zonen-ID
     * @throws LogicException ohne Sitzungsschlüssel (HistoryRefSealer) oder bei bereits offener Transaktion
     */
    public function getZoneSync(Actor $actor, int $zoneId): ?array
    {
        self::assertZoneId($zoneId);
        $policy = $this->policy();

        return $this->snapshot->run(function (ReadSnapshot $s) use ($actor, $zoneId, $policy): ?array {
            $facts = $this->factsOfZone($actor, $zoneId, $s);

            return $facts === null ? null : $policy->project($actor, ZoneSyncEvaluator::evaluate($facts));
        });
    }

    /**
     * H3c2: gebündelte Zustandsübersicht aller berechtigten, bestehenden Zonen in EINER Lesesicht (Ordnung: Zonenname, ID).
     * Dieselbe Auswertung und Projektion wie getZoneSync(); gelöschte Zonen nur über getZoneSync() (admin).
     * Rückgabevertrag (Review PR #116, R1): reguläre Übersicht (ggf. items = []) nur für ein aktives Konto mit zugelassener,
     * in der Datenbank übereinstimmender Rolle (ActorAccess::activeCondition, geprüft in derselben Lesesicht); deaktiviertes
     * oder nicht vorhandenes Konto, abweichende Datenbankrolle und nicht zugelassene Rolle ⇒ null. Die Berechtigung in jeder
     * Datenabfrage (readableZoneCondition) bleibt unverändert bestehen.
     *
     * @return array{readAt: string, timeBasis: array, items: list<array<string, mixed>>}|null null = keine Zustandssicht
     *
     * @throws LogicException ohne Sitzungsschlüssel (HistoryRefSealer) oder bei bereits offener Transaktion
     */
    public function listZoneSyncOverview(Actor $actor): ?array
    {
        $policy = $this->policy();

        return $this->snapshot->run(function (ReadSnapshot $s) use ($actor, $policy): ?array {
            $readAt = HistoryTime::normalize((string)$this->pdo->query('SELECT NOW(6)')->fetchColumn());
            $acc = $this->access($actor);
            $adm = $this->actorAccess->activeCondition($actor);
            if ($acc === null || $adm === null
                || (int)($this->all('SELECT (' . $adm['sql'] . ') AS active', array_values(array_map('intval', $adm['params'])))[0]['active'] ?? 0) !== 1) {
                return null;
            }
            $facts = $this->readFacts($acc, null, $readAt, $s);
            uasort($facts, static fn (ZoneSyncFacts $a, ZoneSyncFacts $b): int => [(string)$a->zone['name'], $a->zoneId] <=> [(string)$b->zone['name'], $b->zoneId]);
            $items = [];
            foreach ($facts as $f) {
                $view = $policy->project($actor, ZoneSyncEvaluator::evaluate($f));
                if ($view !== null) {
                    $items[] = $view;
                }
            }

            return ['readAt' => $readAt, 'timeBasis' => HistoryTime::basis(), 'items' => $items];
        });
    }

    private function policy(): SyncViewPolicy
    {
        if ($this->sealer === null) {
            throw new LogicException('Synchronisationszustand erfordert den Sitzungsschlüssel (HistoryRefSealer).');
        }

        return new SyncViewPolicy($this->sealer);
    }

    private static function assertZoneId(int $zoneId): void
    {
        if ($zoneId < 1 || $zoneId > 2147483647) {
            throw new InvalidArgumentException('Ungültige Zone.');
        }
    }

    /** @return array{sql: string, params: list<int>}|null */
    private function access(Actor $actor): ?array
    {
        $acc = $this->zoneAccess->readableZoneCondition($actor, 'z.id');

        return $acc === null ? null : ['sql' => $acc['sql'], 'params' => array_values(array_map('intval', $acc['params']))];
    }

    /** Fakten genau einer Zone in der aktiven Lesesicht (gebündelter Leser mit einer Zone; gelöscht: nur admin) */
    private function factsOfZone(Actor $actor, int $zoneId, ReadSnapshot $s): ?ZoneSyncFacts
    {
        $readAt = HistoryTime::normalize((string)$this->pdo->query('SELECT NOW(6)')->fetchColumn());
        $acc = $this->access($actor);
        if ($acc === null) {
            return null;
        }
        $facts = $this->readFacts($acc, $zoneId, $readAt, $s);

        return $facts[$zoneId] ?? $this->deletedFacts($actor, $zoneId, $readAt);
    }

    /**
     * Gebündelter Faktenleser (M12): alle berechtigten Zonen ($zoneId = null) bzw. genau eine Zone, je Phase EINE Anweisung
     * (Lauf-IDs in Blöcken zu RUN_CHUNK). Die Fakten je Zone sind identisch mit dem Einzelpfad.
     *
     * @param array{sql: string, params: list<int>} $acc
     * @return array<int, ZoneSyncFacts> zone_id => Fakten (nur bestehende, berechtigte Zonen)
     */
    private function readFacts(array $acc, ?int $zoneId, string $readAt, ReadSnapshot $s): array
    {
        $zf = $zoneId === null ? '' : ' AND z.id = ?';
        $zp = array_merge($acc['params'], $zoneId === null ? [] : [$zoneId]);

        // zone: Zonen, Head, changed
        $zones = [];
        foreach ($this->all('SELECT z.id, z.name, z.changed, z.soa_serial, h.head_revision_no, h.head_hash, h.tracking, h.deleted_at'
            . ' FROM zones z LEFT JOIN zone_history_state h ON h.zone_id = z.id WHERE (' . $acc['sql'] . ")$zf ORDER BY z.id", $zp) as $z) {
            $zones[(int)$z['id']] = $z;
        }
        $s->phase('zone');
        if ($zones === []) {
            return [];
        }

        // content: aktueller Inhalt nicht sperrend (Z3)
        $snaps = (new ZoneSnapshotReader($this->pdo))->readManyInSnapshot($acc, $zoneId, $s);
        $s->phase('content');

        // assignments: T = aktive zugewiesene Server; deaktivierte Zuweisungen getrennt
        $targets = [];
        $inactive = [];
        foreach ($this->all('SELECT z.id AS zone_id, zs.server_id, zs.is_master, sv.name, sv.active FROM zones z JOIN zone_servers zs ON zs.zone_id = z.id'
            . ' JOIN servers sv ON sv.id = zs.server_id WHERE (' . $acc['sql'] . ")$zf ORDER BY z.id, zs.server_id", $zp) as $t) {
            $row = ['serverId' => (int)$t['server_id'], 'name' => (string)$t['name'], 'nameSource' => 'current', 'isMaster' => (int)$t['is_master'] === 1];
            if ((int)$t['active'] === 1) {
                $targets[(int)$t['zone_id']][] = $row;
            } else {
                $inactive[(int)$t['zone_id']][] = $row;
            }
        }
        $s->phase('assignments');

        // attempts: alle Versuche der Zonen (kein Abfragefenster, P-Vertrag)
        $attempts = [];
        foreach ($this->all('SELECT a.zone_id, a.id, a.run_id, a.revision_no, a.revision_basis, a.content_hash, a.render_hash, a.file_hash, a.soa_serial,'
            . ' a.target_count, a.generated_at, a.outcome, a.finished_at FROM zones z JOIN zone_publish_attempts a ON a.zone_id = z.id'
            . ' WHERE (' . $acc['sql'] . ")$zf ORDER BY a.zone_id, a.id", $zp) as $a) {
            $attempts[(int)$a['zone_id']][] = [
                'id' => (int)$a['id'], 'runId' => (int)$a['run_id'], 'revisionNo' => self::intOrNull($a['revision_no']),
                'revisionBasis' => (string)$a['revision_basis'], 'contentHash' => (string)$a['content_hash'],
                'renderHash' => (string)$a['render_hash'], 'fileHash' => (string)$a['file_hash'], 'soaSerial' => (int)$a['soa_serial'],
                'targetCount' => (int)$a['target_count'], 'generatedAt' => HistoryTime::normalize((string)$a['generated_at']),
                'outcome' => $a['outcome'], 'finishedAt' => self::ts($a['finished_at']),
            ];
        }
        $s->phase('attempts');

        // targets: Zielzeilen dieser Versuche
        $attemptTargets = [];
        foreach ($this->all('SELECT a.zone_id AS zone_key, t.attempt_id, t.server_id, t.zone_sync, t.zone_sync_at, t.zone_error_code, t.zone_protocol, t.zone_effect,'
            . ' t.zone_installed_serial, t.zone_installed_hash, t.zone_reload, t.zone_fence_decision, t.zone_fence_code, t.conf_sync,'
            . ' t.conf_sync_at, t.conf_error_code, t.conf_protocol, t.conf_effect, t.conf_reload, t.conf_fence_decision, t.conf_fence_code,'
            . ' t.conf_verify_state, t.conf_verify_reason, t.conf_verify_file_serial, t.conf_verify_file_hash, t.conf_verify_served_serial'
            . ' FROM zones z JOIN zone_publish_attempts a ON a.zone_id = z.id JOIN zone_publish_targets t ON t.attempt_id = a.id'
            . ' WHERE (' . $acc['sql'] . ")$zf ORDER BY a.zone_id, a.id, t.server_id", $zp) as $t) {
            $attemptTargets[(int)$t['zone_key']][] = [
                'attemptId' => (int)$t['attempt_id'], 'serverId' => (int)$t['server_id'],
                'zoneSync' => (string)$t['zone_sync'], 'zoneSyncAt' => self::ts($t['zone_sync_at']), 'zoneErrorCode' => $t['zone_error_code'],
                'zoneProtocol' => $t['zone_protocol'], 'zoneEffect' => $t['zone_effect'],
                'zoneInstalledSerial' => self::intOrNull($t['zone_installed_serial']), 'zoneInstalledHash' => $t['zone_installed_hash'],
                'zoneReload' => $t['zone_reload'], 'zoneFenceDecision' => $t['zone_fence_decision'], 'zoneFenceCode' => $t['zone_fence_code'],
                'confSync' => (string)$t['conf_sync'], 'confSyncAt' => self::ts($t['conf_sync_at']), 'confErrorCode' => $t['conf_error_code'],
                'confProtocol' => $t['conf_protocol'], 'confEffect' => $t['conf_effect'], 'confReload' => $t['conf_reload'],
                'confFenceDecision' => $t['conf_fence_decision'], 'confFenceCode' => $t['conf_fence_code'],
                'confVerifyState' => $t['conf_verify_state'], 'confVerifyReason' => $t['conf_verify_reason'],
                'confVerifyFileSerial' => self::intOrNull($t['conf_verify_file_serial']), 'confVerifyFileHash' => $t['conf_verify_file_hash'],
                'confVerifyServedSerial' => self::intOrNull($t['conf_verify_served_serial']),
            ];
        }
        $s->phase('targets');

        // verification: gekapselter Leser (E87/E178); nur die eigene zone_id ist aktuelle Beobachtung O_t. nameVerification
        // (Review PR #115, R2): Beobachtungen früherer Zonen-IDs desselben normalisierten Namens – nur interne Namensfakten
        $obsRow = static fn (array $v): array => [
            'zoneId' => (int)$v['zone_id'],
            'serverId' => (int)$v['server_id'], 'serverName' => (string)$v['server_name'], 'lastState' => (string)$v['last_state'],
            'lastReason' => $v['last_reason'], 'lastMethod' => (string)$v['last_method'],
            'lastServedSerial' => self::intOrNull($v['last_served_serial']), 'lastFileSerial' => self::intOrNull($v['last_file_serial']),
            'lastFileHash' => $v['last_file_hash'], 'lastRunId' => self::intOrNull($v['last_run_id']),
            'lastAttemptId' => self::intOrNull($v['last_attempt_id']), 'lastObservedAt' => HistoryTime::normalize((string)$v['last_observed_at']),
            'verifiedSerial' => self::intOrNull($v['verified_serial']), 'verifiedFileHash' => $v['verified_file_hash'],
            'verifiedRunId' => self::intOrNull($v['verified_run_id']), 'verifiedAt' => self::ts($v['verified_at']),
        ];
        $zsv = new ServerVerificationStore($this->pdo);
        $verification = [];
        foreach ($zsv->readForZones($acc, $zoneId) as $v) {
            $verification[(int)$v['zone_id']][] = $obsRow($v);
        }
        $nameVerification = [];
        foreach ($zsv->readHistoricForNames($acc, $zoneId) as $v) {
            $nameVerification[(int)$v['current_zone_id']][] = $obsRow($v);
        }
        $s->phase('verification');

        // serial_refs: gekapselter Leser (R4/E178), Epoche und Laufmarken (installationsweit)
        $store = new SerialReferenceStore($this->pdo);
        $serialRefs = [];
        foreach ($store->syncRowsForZones($acc, $zoneId) as $r) {
            $cz = (int)$r['current_zone_id'];
            $serialRefs[$cz][] = [
                'id' => (int)$r['id'], 'source' => (string)$r['source'], 'zoneId' => (int)$r['zone_id'], 'serverId' => (int)$r['server_id'],
                'runKey' => (int)$r['run_key'], 'attemptId' => self::intOrNull($r['attempt_id']), 'orderCertain' => (int)$r['order_certain'],
                'obsState' => $r['obs_state'], 'reason' => $r['reason'], 'decision' => $r['decision'], 'code' => $r['code'],
                'fileState' => $r['file_state'], 'servedState' => $r['served_state'], 'fileSerial' => self::intOrNull($r['file_serial']),
                'servedSerial' => self::intOrNull($r['served_serial']), 'fileHash' => $r['file_hash'],
                'recordedAt' => HistoryTime::normalize((string)$r['recorded_at']), 'sameZone' => (int)$r['zone_id'] === $cz,
            ];
        }
        $e = $store->epoch();
        $epoch = $e === null ? null : ['id' => $e['id'], 'runKey' => $e['run_key'], 'recordedAt' => HistoryTime::normalize($e['recorded_at'])];
        // Review PR #115, R4: alle AS5-Laufmarken unabhängig von der Epoche (fehlende Epoche ≠ fehlende Laufmarken)
        $runMarkers = array_keys($store->runMarkers(0));
        sort($runMarkers);
        $s->phase('serial_refs');

        // name_journal: Journal-Zielzeilen des normalisierten Namens über alle Zonen-IDs (B1-Rückfall, B3-Konfliktserial)
        $nameTargets = [];
        foreach ($this->all('SELECT z.id AS current_zone_id, a.id AS attempt_id, a.run_id, a.zone_id, a.soa_serial, a.file_hash, t.server_id, t.zone_sync, t.zone_protocol'
            . ' FROM zones z JOIN zone_publish_attempts a ON ' . SerialReferenceStore::normSql('a.zone_name') . ' = ' . SerialReferenceStore::normSql('z.name')
            . ' JOIN zone_publish_targets t ON t.attempt_id = a.id WHERE (' . $acc['sql'] . ")$zf ORDER BY z.id, a.id, t.server_id", $zp) as $j) {
            $cz = (int)$j['current_zone_id'];
            $nameTargets[$cz][] = [
                'attemptId' => (int)$j['attempt_id'], 'runId' => (int)$j['run_id'], 'zoneId' => (int)$j['zone_id'],
                'serverId' => (int)$j['server_id'], 'soaSerial' => (int)$j['soa_serial'], 'fileHash' => (string)$j['file_hash'],
                'zoneSync' => (string)$j['zone_sync'], 'zoneProtocol' => $j['zone_protocol'], 'sameZone' => (int)$j['zone_id'] === $cz,
            ];
        }
        $s->phase('name_journal');

        // cleanup: Ergebnisse auf zugewiesenen Servern ab dem kleinsten Beobachtungsschlüssel je Zone (T7); eine Anweisung ab
        // der kleinsten Grenze aller Zonen, Zuordnung und Grenze je Zone in PHP (Cleanup eines Servers ggf. mehreren Zonen)
        $bounds = [];
        foreach (array_keys($zones) as $id) {
            $assigned = array_merge(array_column($targets[$id] ?? [], 'serverId'), array_column($inactive[$id] ?? [], 'serverId'));
            $bound = 0;
            if ($assigned !== []) {
                $keys = [];
                foreach ($assigned as $sid) {
                    $o = array_values(array_filter($verification[$id] ?? [], static fn (array $v): bool => $v['serverId'] === $sid));
                    $keys[] = $o === [] ? 0 : (int)($o[0]['lastRunId'] ?? 0);
                }
                $bound = min($keys);
            }
            $bounds[$id] = $bound;
        }
        $cleanup = [];
        foreach ($this->all('SELECT z.id AS zone_key, c.run_id, c.server_id, c.status, c.cleanup_protocol, c.cleanup_effect, c.fence_decision, c.fence_code,'
            . ' c.served_absent_count, c.served_still_count, c.served_unknown_count, c.finished_at FROM zones z'
            . ' JOIN zone_servers zs ON zs.zone_id = z.id JOIN publish_cleanup_results c ON c.server_id = zs.server_id'
            . ' WHERE (' . $acc['sql'] . ")$zf AND c.run_id >= ? ORDER BY z.id, c.run_id, c.server_id", array_merge($zp, [min($bounds)])) as $c) {
            $id = (int)$c['zone_key'];
            if ((int)$c['run_id'] < $bounds[$id]) {
                continue;
            }
            $cleanup[$id][] = [
                'runId' => (int)$c['run_id'], 'serverId' => (int)$c['server_id'], 'status' => (string)$c['status'],
                'protocol' => $c['cleanup_protocol'], 'effect' => $c['cleanup_effect'], 'fenceDecision' => $c['fence_decision'],
                'fenceCode' => $c['fence_code'], 'servedAbsentCount' => self::intOrNull($c['served_absent_count']),
                'servedStillCount' => self::intOrNull($c['served_still_count']), 'servedUnknownCount' => self::intOrNull($c['served_unknown_count']),
                'finishedAt' => self::ts($c['finished_at']),
            ];
        }
        $s->phase('cleanup');

        // runs: alle referenzierten Läufe (Versuche, Beobachtungen, positive Nachweise, Cleanup) mit Wasserstand; gebündelt
        $runIdsOf = [];
        foreach (array_keys($zones) as $id) {
            $ids = array_merge(array_column($attempts[$id] ?? [], 'runId'), array_column($cleanup[$id] ?? [], 'runId'),
                array_filter(array_column($verification[$id] ?? [], 'lastRunId')), array_filter(array_column($verification[$id] ?? [], 'verifiedRunId')));
            $ids = array_values(array_unique(array_map('intval', $ids)));
            sort($ids);
            $runIdsOf[$id] = $ids;
        }
        $allRuns = array_values(array_unique(array_merge(...array_values($runIdsOf))));
        sort($allRuns);
        $runRows = [];
        foreach (array_chunk($allRuns, self::RUN_CHUNK) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '?'));
            foreach ($this->all('SELECT pr.id, pr.kind, pr.status, pr.result, pr.history_watermark, pr.started_at, pr.finished_at'
                . " FROM publish_runs pr WHERE pr.id IN ($in) AND EXISTS (SELECT 1 FROM zones z WHERE (" . $acc['sql'] . ")$zf) ORDER BY pr.id",
                array_merge($chunk, $zp)) as $r) {
                $runRows[(int)$r['id']] = ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'status' => (string)$r['status'],
                    'result' => $r['result'], 'historyWatermark' => (int)$r['history_watermark'],
                    'startedAt' => HistoryTime::normalize((string)$r['started_at']), 'finishedAt' => self::ts($r['finished_at'])];
            }
        }
        // J5 gebündelt; Lauf-IDs in Blöcken zu RUN_CHUNK (Parametergrenze). Durch J6 bleibt höchstens der zuletzt
        // unterbrochene Lauf bis zum nächsten Laufbeginn 'running'; die Blockbildung sichert die Grenze unabhängig davon.
        $alive = [];
        foreach (array_chunk(array_keys(array_filter($runRows, static fn (array $r): bool => $r['status'] === 'running')), self::RUN_CHUNK) as $runningChunk) {
            $alive += (new PublishJournalReader($this->pdo))->aliveRuns($runningChunk);
        }
        foreach ($runRows as $id => $r) {
            $runRows[$id]['alive'] = $alive[$id] ?? false;
        }
        $s->phase('runs');

        $reactivations = (new PublishJournalReader($this->pdo))->reactivationsForZones($acc, $zoneId);
        $s->phase('reactivations');

        $sys = $this->all('SELECT ss.bind_dirty FROM system_status ss WHERE ss.id = 1 AND EXISTS (SELECT 1 FROM zones z WHERE (' . $acc['sql'] . ")$zf)", $zp);
        $bindDirty = $sys === [] ? null : (int)$sys[0]['bind_dirty'];
        $s->phase('system');

        $out = [];
        foreach ($zones as $id => $z) {
            $runs = [];
            foreach ($runIdsOf[$id] as $rid) {
                if (isset($runRows[$rid])) {
                    $runs[$rid] = $runRows[$rid];
                }
            }
            $normName = SerialReferenceStore::normName((string)$z['name']);
            $react = $reactivations[$id] ?? [];
            ksort($react);
            $raw = ['zoneId' => $id, 'epoch' => $epoch, 'runMarkers' => $runMarkers, 'runs' => $runs, 'verification' => $verification[$id] ?? [],
                'nameVerification' => $nameVerification[$id] ?? [], 'serialRefs' => $serialRefs[$id] ?? [],
                'nameTargets' => $normName === null ? [] : ($nameTargets[$id] ?? []), 'attempts' => $attempts[$id] ?? [],
                'attemptTargets' => $attemptTargets[$id] ?? []];
            $d = ZoneSyncFacts::derive($raw);
            $out[$id] = new ZoneSyncFacts(
                $id,
                $readAt,
                false,
                ['id' => $id, 'name' => (string)$z['name'], 'normName' => $normName, 'changed' => (int)$z['changed'],
                    'soaSerial' => (int)$z['soa_serial'], 'deletedAt' => null],
                $z['head_revision_no'] === null ? null : ['revisionNo' => (int)$z['head_revision_no'], 'hash' => (string)$z['head_hash'],
                    'tracking' => (string)$z['tracking'], 'deletedAt' => self::ts($z['deleted_at'])],
                isset($snaps[$id]) ? $snaps[$id]->contentHash() : null,
                $bindDirty,
                $targets[$id] ?? [],
                $inactive[$id] ?? [],
                $attempts[$id] ?? [],
                $attemptTargets[$id] ?? [],
                $d['runs'],
                $d['verification'],
                $serialRefs[$id] ?? [],
                $epoch,
                $runMarkers,
                $raw['nameTargets'],
                $d['conflicts'],
                $d['referenceGaps'],
                $d['adminRefIds'],
                $d['matches'],
                $react,
                $cleanup[$id] ?? [],
                $d['nameVerification']
            );
        }

        return $out;
    }

    /** Gelöschte Zone: nur admin (Rolle admin in derselben Anweisung), sonst null */
    private function deletedFacts(Actor $actor, int $zoneId, string $readAt): ?ZoneSyncFacts
    {
        if (!$actor->isAdmin()) {
            return null;
        }
        $adm = $this->actorAccess->activeCondition($actor);
        if ($adm === null) {
            return null;
        }
        $rows = $this->all('SELECT h.deleted_at, r.zone_name FROM zone_history_state h JOIN zone_revisions r'
            . ' ON r.zone_id = h.zone_id AND r.revision_no = h.head_revision_no WHERE h.zone_id = ? AND h.deleted_at IS NOT NULL AND ' . $adm['sql'],
            array_merge([$zoneId], array_values($adm['params'])));
        if ($rows === []) {
            return null;
        }

        return ZoneSyncFacts::deletedZone($zoneId, $readAt, (string)$rows[0]['zone_name'], HistoryTime::normalize((string)$rows[0]['deleted_at']));
    }

    private static function ts(mixed $v): ?string
    {
        return $v === null ? null : HistoryTime::normalize((string)$v);
    }

    private static function intOrNull(mixed $v): ?int
    {
        return $v === null ? null : (int)$v;
    }

    /**
     * @param list<int|string> $params
     * @return list<array<string, mixed>>
     */
    private function all(string $sql, array $params): array
    {
        $stmt = $this->pdo->prepare($sql);
        $i = 1;
        foreach ($params as $p) {
            $stmt->bindValue($i++, $p, is_int($p) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }
}
