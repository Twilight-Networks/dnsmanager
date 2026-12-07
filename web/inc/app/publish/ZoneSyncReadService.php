<?php
/**
 * Datei: inc/app/publish/ZoneSyncReadService.php
 * Zweck: Interner Faktenleser des Synchronisationsmodells (H3c1, docs/ARCHITECTURE_HISTORY.md Abschnitt 5o, E176–E178,
 *        E181): liest alle Fakten einer Zone in EINER Lesesicht (ReadSnapshot, E180) und liefert ZoneSyncFacts.
 *
 * INTERN: getZoneSyncFacts() ist kein Web-, API- oder MCP-Vertrag und wird nur im Core aufgerufen (statisch geprüft: kein
 * Adapter, keine Seite, kein Skript). Die Fakten enthalten nicht freigegebene Werte (frühere Zonen-IDs, Lauf-/Versuchs-IDs,
 * Agent-Rohwerte); die rollenbezogene Projektion und die Zustandsableitung (ZoneSyncEvaluator, T1–T16, Z0–Z12) folgen erst
 * mit H3c2.
 *
 * Regeln:
 * - Ausschließlich nicht sperrende SELECT-Anweisungen; keine Schreibvorgänge, keine Sperren. Einzige Live-Abfrage ist die
 *   gebündelte Lebendigkeit laufender Läufe (PublishJournalReader::aliveRuns, J5/E181).
 * - Berechtigung in JEDER zonenbezogenen Anweisung über ZoneAccess::readableZoneCondition() auf z.id der aktuellen Zone
 *   (Verbindung über zones z). Ausgenommen sind nur installationsweite Marken ohne Zonenbezug (AS5-Epoche und Laufmarken,
 *   SerialReferenceStore::epoch()/runMarkers()) und die Lebendigkeitsprüfung bereits berechtigt gelesener Lauf-IDs.
 * - Verification Store und Serial-Referenzen nur über ihre gekapselten Leser (ServerVerificationStore::readForZone(),
 *   SerialReferenceStore::syncRowsForZone(), E87/E178); der aktuelle Inhalt nur über ZoneSnapshotReader::readInSnapshot().
 * - Gelöschte Zone: nur admin erhält eine Faktenmenge "gelöscht" (Z0); sonst null wie nicht vorhanden.
 * - Feste Lesereihenfolge (Phasen für deterministische Nebenläufigkeitstests): zone, content, assignments, attempts,
 *   targets, verification, serial_refs, name_journal, cleanup, runs, reactivations, system.
 */

require_once __DIR__ . '/../Actor.php';
require_once __DIR__ . '/../ActorAccess.php';
require_once __DIR__ . '/../ZoneAccess.php';
require_once __DIR__ . '/../history/HistoryTime.php';
require_once __DIR__ . '/../history/ReadSnapshot.php';
require_once __DIR__ . '/../history/ZoneSnapshotReader.php';
require_once __DIR__ . '/PublishJournalReader.php';
require_once __DIR__ . '/SerialReferenceStore.php';
require_once __DIR__ . '/ServerVerificationStore.php';
require_once __DIR__ . '/ZoneSyncFacts.php';

final class ZoneSyncReadService
{
    private ReadSnapshot $snapshot;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ZoneAccess $zoneAccess,
        private readonly ActorAccess $actorAccess,
        ?ReadSnapshot $snapshot = null
    ) {
        if ($snapshot !== null && !$snapshot->usesConnection($pdo)) {
            throw new InvalidArgumentException('Lesesicht gehört zu einer anderen Verbindung.');
        }
        $this->snapshot = $snapshot ?? new ReadSnapshot($pdo);
    }

    /**
     * Alle Synchronisationsfakten einer Zone in einer Lesesicht.
     *
     * @return ZoneSyncFacts|null null = Zone nicht vorhanden oder nicht berechtigt (gelöschte Zone: nur admin, als "gelöscht")
     *
     * @throws InvalidArgumentException bei ungültiger Zonen-ID
     * @throws LogicException bei bereits offener Transaktion
     */
    public function getZoneSyncFacts(Actor $actor, int $zoneId): ?ZoneSyncFacts
    {
        if ($zoneId < 1 || $zoneId > 2147483647) {
            throw new InvalidArgumentException('Ungültige Zone.');
        }

        return $this->snapshot->run(function (ReadSnapshot $s) use ($actor, $zoneId): ?ZoneSyncFacts {
            $readAt = HistoryTime::normalize((string)$this->pdo->query('SELECT NOW(6)')->fetchColumn());
            $acc = $this->zoneAccess->readableZoneCondition($actor, 'z.id');
            if ($acc === null) {
                return null;
            }
            $acc = ['sql' => $acc['sql'], 'params' => array_values(array_map('intval', $acc['params']))];

            // zone: aktuelle Zone, Head, changed
            $zone = $this->all('SELECT z.id, z.name, z.changed, z.soa_serial, h.head_revision_no, h.head_hash, h.tracking, h.deleted_at'
                . ' FROM zones z LEFT JOIN zone_history_state h ON h.zone_id = z.id WHERE z.id = ? AND ' . $acc['sql'],
                array_merge([$zoneId], $acc['params']));
            $s->phase('zone');
            if ($zone === []) {
                return $this->deletedFacts($actor, $zoneId, $readAt);
            }
            $z = $zone[0];
            $normName = SerialReferenceStore::normName((string)$z['name']);

            // content: aktueller Inhalt nicht sperrend (Z3)
            $snap = (new ZoneSnapshotReader($this->pdo))->readInSnapshot($zoneId, $acc, $s);
            $s->phase('content');

            // assignments: T = aktive zugewiesene Server; deaktivierte Zuweisungen getrennt
            $targets = [];
            $inactive = [];
            foreach ($this->all('SELECT zs.server_id, zs.is_master, sv.name, sv.active FROM zones z JOIN zone_servers zs ON zs.zone_id = z.id'
                . ' JOIN servers sv ON sv.id = zs.server_id WHERE z.id = ? AND ' . $acc['sql'] . ' ORDER BY zs.server_id',
                array_merge([$zoneId], $acc['params'])) as $t) {
                $row = ['serverId' => (int)$t['server_id'], 'name' => (string)$t['name'], 'nameSource' => 'current', 'isMaster' => (int)$t['is_master'] === 1];
                if ((int)$t['active'] === 1) {
                    $targets[] = $row;
                } else {
                    $inactive[] = $row;
                }
            }
            $s->phase('assignments');

            // attempts: alle Versuche der zone_id (kein Abfragefenster, P-Vertrag)
            $attempts = array_map(static fn (array $a): array => [
                'id' => (int)$a['id'], 'runId' => (int)$a['run_id'], 'revisionNo' => self::intOrNull($a['revision_no']),
                'revisionBasis' => (string)$a['revision_basis'], 'contentHash' => (string)$a['content_hash'],
                'renderHash' => (string)$a['render_hash'], 'fileHash' => (string)$a['file_hash'], 'soaSerial' => (int)$a['soa_serial'],
                'targetCount' => (int)$a['target_count'], 'generatedAt' => HistoryTime::normalize((string)$a['generated_at']),
                'outcome' => $a['outcome'], 'finishedAt' => self::ts($a['finished_at']),
            ], $this->all('SELECT a.id, a.run_id, a.revision_no, a.revision_basis, a.content_hash, a.render_hash, a.file_hash, a.soa_serial,'
                . ' a.target_count, a.generated_at, a.outcome, a.finished_at FROM zones z JOIN zone_publish_attempts a ON a.zone_id = z.id'
                . ' WHERE z.id = ? AND ' . $acc['sql'] . ' ORDER BY a.id', array_merge([$zoneId], $acc['params'])));
            $s->phase('attempts');

            // targets: Zielzeilen dieser Versuche
            $attemptTargets = array_map(static fn (array $t): array => [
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
            ], $this->all('SELECT t.attempt_id, t.server_id, t.zone_sync, t.zone_sync_at, t.zone_error_code, t.zone_protocol, t.zone_effect,'
                . ' t.zone_installed_serial, t.zone_installed_hash, t.zone_reload, t.zone_fence_decision, t.zone_fence_code, t.conf_sync,'
                . ' t.conf_sync_at, t.conf_error_code, t.conf_protocol, t.conf_effect, t.conf_reload, t.conf_fence_decision, t.conf_fence_code,'
                . ' t.conf_verify_state, t.conf_verify_reason, t.conf_verify_file_serial, t.conf_verify_file_hash, t.conf_verify_served_serial'
                . ' FROM zones z JOIN zone_publish_attempts a ON a.zone_id = z.id JOIN zone_publish_targets t ON t.attempt_id = a.id'
                . ' WHERE z.id = ? AND ' . $acc['sql'] . ' ORDER BY a.id, t.server_id', array_merge([$zoneId], $acc['params'])));
            $s->phase('targets');

            // verification: gekapselter Leser (E87/E178); nur die aktuelle zone_id ist aktuelle Beobachtung O_t.
            // nameVerification (Review PR #115, R2): Beobachtungen früherer Zonen-IDs desselben normalisierten Namens – nur
            // interne Namensfakten (Referenzlücken), nie Beobachtung der aktuellen Zone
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
            $verification = array_map($obsRow, $zsv->readForZone($zoneId, $acc));
            $nameVerification = array_map($obsRow, $zsv->readHistoricForName($zoneId, $acc));
            $s->phase('verification');

            // serial_refs: gekapselter Leser (R4/E178), Epoche und Laufmarken (installationsweit)
            $store = new SerialReferenceStore($this->pdo);
            $serialRefs = array_map(static fn (array $r): array => [
                'id' => (int)$r['id'], 'source' => (string)$r['source'], 'zoneId' => (int)$r['zone_id'], 'serverId' => (int)$r['server_id'],
                'runKey' => (int)$r['run_key'], 'attemptId' => self::intOrNull($r['attempt_id']), 'orderCertain' => (int)$r['order_certain'],
                'obsState' => $r['obs_state'], 'reason' => $r['reason'], 'decision' => $r['decision'], 'code' => $r['code'],
                'fileState' => $r['file_state'], 'servedState' => $r['served_state'], 'fileSerial' => self::intOrNull($r['file_serial']),
                'servedSerial' => self::intOrNull($r['served_serial']), 'fileHash' => $r['file_hash'],
                'recordedAt' => HistoryTime::normalize((string)$r['recorded_at']), 'sameZone' => (int)$r['zone_id'] === $zoneId,
            ], $store->syncRowsForZone($zoneId, $acc));
            $e = $store->epoch();
            $epoch = $e === null ? null : ['id' => $e['id'], 'runKey' => $e['run_key'], 'recordedAt' => HistoryTime::normalize($e['recorded_at'])];
            // Review PR #115, R4: alle AS5-Laufmarken unabhängig von der Epoche (fehlende Epoche ≠ fehlende Laufmarken)
            $runMarkers = array_keys($store->runMarkers(0));
            sort($runMarkers);
            $s->phase('serial_refs');

            // name_journal: Journal-Zielzeilen des normalisierten Namens über alle Zonen-IDs (B1-Rückfall, B3-Konfliktserial)
            $nameTargets = $normName === null ? [] : array_map(static fn (array $j): array => [
                'attemptId' => (int)$j['attempt_id'], 'runId' => (int)$j['run_id'], 'zoneId' => (int)$j['zone_id'],
                'serverId' => (int)$j['server_id'], 'soaSerial' => (int)$j['soa_serial'], 'fileHash' => (string)$j['file_hash'],
                'zoneSync' => (string)$j['zone_sync'], 'zoneProtocol' => $j['zone_protocol'], 'sameZone' => (int)$j['zone_id'] === $zoneId,
            ], $this->all('SELECT a.id AS attempt_id, a.run_id, a.zone_id, a.soa_serial, a.file_hash, t.server_id, t.zone_sync, t.zone_protocol'
                . ' FROM zones z JOIN zone_publish_attempts a ON ' . SerialReferenceStore::normSql('a.zone_name') . ' = ' . SerialReferenceStore::normSql('z.name')
                . ' JOIN zone_publish_targets t ON t.attempt_id = a.id WHERE z.id = ? AND ' . $acc['sql'] . ' ORDER BY a.id, t.server_id',
                array_merge([$zoneId], $acc['params'])));
            $s->phase('name_journal');

            // cleanup: Ergebnisse auf zugewiesenen Servern ab dem kleinsten Beobachtungsschlüssel (T7)
            $assigned = array_merge(array_column($targets, 'serverId'), array_column($inactive, 'serverId'));
            $bound = 0;
            if ($assigned !== []) {
                $keys = [];
                foreach ($assigned as $sid) {
                    $o = array_values(array_filter($verification, static fn (array $v): bool => $v['serverId'] === $sid));
                    $keys[] = $o === [] ? 0 : (int)($o[0]['lastRunId'] ?? 0);
                }
                $bound = min($keys);
            }
            $cleanup = array_map(static fn (array $c): array => [
                'runId' => (int)$c['run_id'], 'serverId' => (int)$c['server_id'], 'status' => (string)$c['status'],
                'protocol' => $c['cleanup_protocol'], 'effect' => $c['cleanup_effect'], 'fenceDecision' => $c['fence_decision'],
                'fenceCode' => $c['fence_code'], 'servedAbsentCount' => self::intOrNull($c['served_absent_count']),
                'servedStillCount' => self::intOrNull($c['served_still_count']), 'servedUnknownCount' => self::intOrNull($c['served_unknown_count']),
                'finishedAt' => self::ts($c['finished_at']),
            ], $this->all('SELECT c.run_id, c.server_id, c.status, c.cleanup_protocol, c.cleanup_effect, c.fence_decision, c.fence_code,'
                . ' c.served_absent_count, c.served_still_count, c.served_unknown_count, c.finished_at FROM zones z'
                . ' JOIN zone_servers zs ON zs.zone_id = z.id JOIN publish_cleanup_results c ON c.server_id = zs.server_id'
                . ' WHERE z.id = ? AND ' . $acc['sql'] . ' AND c.run_id >= ? ORDER BY c.run_id, c.server_id',
                array_merge([$zoneId], $acc['params'], [$bound])));
            $s->phase('cleanup');

            // runs: alle referenzierten Läufe (Versuche, Beobachtungen, positive Nachweise, Cleanup) mit Wasserstand
            $runIds = array_merge(array_column($attempts, 'runId'), array_column($cleanup, 'runId'),
                array_filter(array_column($verification, 'lastRunId')), array_filter(array_column($verification, 'verifiedRunId')));
            $runIds = array_values(array_unique(array_map('intval', $runIds)));
            sort($runIds);
            $runs = [];
            if ($runIds !== []) {
                $in = implode(', ', array_fill(0, count($runIds), '?'));
                foreach ($this->all('SELECT pr.id, pr.kind, pr.status, pr.result, pr.history_watermark, pr.started_at, pr.finished_at'
                    . " FROM zones z JOIN publish_runs pr ON pr.id IN ($in) WHERE z.id = ? AND " . $acc['sql'] . ' ORDER BY pr.id',
                    array_merge($runIds, [$zoneId], $acc['params'])) as $r) {
                    $runs[(int)$r['id']] = ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'status' => (string)$r['status'],
                        'result' => $r['result'], 'historyWatermark' => (int)$r['history_watermark'],
                        'startedAt' => HistoryTime::normalize((string)$r['started_at']), 'finishedAt' => self::ts($r['finished_at'])];
                }
                $alive = (new PublishJournalReader($this->pdo))->aliveRuns(array_keys(array_filter($runs, static fn (array $r): bool => $r['status'] === 'running')));
                foreach ($runs as $id => $r) {
                    $runs[$id]['alive'] = $alive[$id] ?? false;
                }
            }
            $s->phase('runs');

            $reactivations = (new PublishJournalReader($this->pdo))->reactivationsForZone($zoneId, $acc);
            ksort($reactivations);
            $s->phase('reactivations');

            $sys = $this->all('SELECT ss.bind_dirty FROM zones z JOIN system_status ss ON ss.id = 1 WHERE z.id = ? AND ' . $acc['sql'],
                array_merge([$zoneId], $acc['params']));
            $s->phase('system');

            $raw = ['zoneId' => $zoneId, 'epoch' => $epoch, 'runMarkers' => $runMarkers, 'runs' => $runs, 'verification' => $verification,
                'nameVerification' => $nameVerification, 'serialRefs' => $serialRefs, 'nameTargets' => $nameTargets, 'attempts' => $attempts, 'attemptTargets' => $attemptTargets];
            $d = ZoneSyncFacts::derive($raw);

            return new ZoneSyncFacts(
                $zoneId,
                $readAt,
                false,
                ['id' => (int)$z['id'], 'name' => (string)$z['name'], 'normName' => $normName, 'changed' => (int)$z['changed'],
                    'soaSerial' => (int)$z['soa_serial'], 'deletedAt' => null],
                $z['head_revision_no'] === null ? null : ['revisionNo' => (int)$z['head_revision_no'], 'hash' => (string)$z['head_hash'],
                    'tracking' => (string)$z['tracking'], 'deletedAt' => self::ts($z['deleted_at'])],
                $snap?->contentHash(),
                $sys === [] ? null : (int)$sys[0]['bind_dirty'],
                $targets,
                $inactive,
                $attempts,
                $attemptTargets,
                $d['runs'],
                $d['verification'],
                $serialRefs,
                $epoch,
                $runMarkers,
                $nameTargets,
                $d['conflicts'],
                $d['referenceGaps'],
                $d['adminRefIds'],
                $d['matches'],
                $reactivations,
                $cleanup,
                $d['nameVerification']
            );
        });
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
