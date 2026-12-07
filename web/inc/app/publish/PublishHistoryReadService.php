<?php
/**
 * Datei: inc/app/publish/PublishHistoryReadService.php
 * Zweck: Lesender Zugriff auf Publish-Läufe, Versuche, Zielzeilen und Cleanup-Ergebnisse für die History (H3c1,
 *        docs/ARCHITECTURE_HISTORY.md Abschnitt 5o): Quelle "Publish-Läufe" (Rang 1) der gemeinsamen Ereignisliste,
 *        Detailansicht eines Laufs, Veröffentlichungen einer Revision, Akteure und Operationen für die Filteroptionen.
 *
 * Verbindliche Regeln (AH §16, E10, Q7, R1, E180, E183, E185, E186, D3):
 * - Ausschließlich nicht sperrende SELECT-Anweisungen in einer expliziten Lesesicht (ReadSnapshot); keine Schreibvorgänge.
 *   Einzige Live-Abfrage ist die Lebendigkeit laufender Läufe (PublishJournalReader::aliveRuns, J5) – nur für den
 *   Laufstatus und die wirksamen Kanalzustände, nie für die Ergebniskategorie (D3).
 * - Berechtigung in JEDER Anweisung: admin über ActorAccess::activeCondition() (Rolle admin), Zonenbezug über
 *   ZoneAccess::readableZoneCondition() auf die Zonenspalte des Versuchs, für zoneadmins zusätzlich "Zone nicht gelöscht".
 *   Ein Lauf ist für zoneadmins sichtbar, wenn er mindestens einen sichtbaren Versuch hat; ausgegeben werden nur diese
 *   Versuche, Zähler nur über sie. Laufstatus, Laufergebnis (publish_runs.result), Full Rebuild, Cleanup, Lauf- und
 *   Versuchs-IDs, Korrelation, Benutzer-ID, Fehlertexte, HTTP-Status und Agent-Felder nur für admin.
 * - Kombinierte Filter: Zone, Ergebnis und Zielserver gelten für DENSELBEN autorisierten Versuch (und dessen Zielzeile);
 *   ein Lauf trifft nur, wenn ein einzelner sichtbarer Versuch alle gesetzten Kriterien erfüllt. Ausnahme R5 (E184): Für
 *   admin trifft beim reinen Zonenfilter (ohne Ergebnis- und Serverfilter) zusätzlich ein Zonen-Lauf OHNE registrierten
 *   Versuch über requested_zone_id; er erscheint mit zones = [] und Zählern 0 (requestedZoneId nur für admin).
 * - Ergebniskategorie (D3) je Versuch nur aus dem gespeicherten outcome: published, partial, failed, unknown (NULL oder
 *   abandoned, Anzeige „Offen / Unbekannt“); "veröffentlicht" ist ein operatives Ergebnis, nie "synchron" (E65).
 * - Operation (Publish-Läufe speichern keine Operation): kind all ⇒ publish.all; kind zone mit DynDNS-Akteur ⇒
 *   publish.dyndns; sonst publish.zone.
 * - Nicht vorhanden, nicht berechtigt und ungültige Referenz ergeben identisch null. Verweise und Läufe nur versiegelt
 *   (HistoryRefSealer, feste Länge); numerische IDs nur für admin.
 * - Akteur: Publish-Läufe speichern keinen Namen; angezeigt wird der aktuelle Benutzername, ausdrücklich als aktuell
 *   gekennzeichnet (labelSource = current, E179); DynDNS nur Konto-ID; System ohne Namen. Servernamen der Zielzeilen sind
 *   die bei der Registrierung gespeicherten (historisch).
 */

require_once __DIR__ . '/../Actor.php';
require_once __DIR__ . '/../ActorAccess.php';
require_once __DIR__ . '/../ZoneAccess.php';
require_once __DIR__ . '/../history/HistoryEventSource.php';
require_once __DIR__ . '/../history/PublicationHistorySource.php';
require_once __DIR__ . '/../history/HistoryRefSealer.php';
require_once __DIR__ . '/../history/HistoryCursor.php';
require_once __DIR__ . '/../history/HistoryQuery.php';
require_once __DIR__ . '/../history/HistoryTime.php';
require_once __DIR__ . '/../history/ReadSnapshot.php';
require_once __DIR__ . '/PublishJournalReader.php';

final class PublishHistoryReadService implements HistoryEventSource, PublicationHistorySource
{
    /** Operationen der Publish-Läufe (abgeleitet aus kind und Akteurtyp) */
    public const OPERATIONS = ['publish.all', 'publish.dyndns', 'publish.zone'];

    /** Ergebniskategorien je Versuch (D3) */
    public const RESULTS = ['published', 'partial', 'failed', 'unknown'];

    /** Öffentliche Zielzustände und Gründe (zoneadmin) */
    public const PUBLIC_TARGET_STATES = ['running', 'delivered', 'failed', 'rejected', 'unknown'];
    public const PUBLIC_TARGET_REASONS = ['publication_running', 'delivery_failed', 'configuration_failed', 'rejected_by_target', 'outcome_unknown'];

    public const ACTOR_OPTIONS_LIMIT = 200;

    /** Zweck versiegelter Laufverweise (auch SyncViewPolicy: Lauf von P, H3c2) */
    public const REF_RUN = 'history_publish_run';

    private const RUN_COLUMNS = 'pr.id, pr.kind, pr.requested_zone_id, pr.full_rebuild, pr.history_watermark, pr.actor_type, pr.actor_user_id,'
        . ' pr.actor_dyndns_account_id, pr.channel, pr.correlation_id, pr.started_at, pr.status, pr.result, pr.finished_at,'
        . ' ua.username AS actor_current_name';

    private const ATTEMPT_COLUMNS = 'a.id, a.run_id, a.zone_id, a.zone_name, a.revision_no, a.revision_basis, a.content_hash, a.render_hash,'
        . ' a.file_hash, a.soa_serial, a.target_count, a.generated_at, a.outcome, a.finished_at, h.deleted_at';

    private const TARGET_COLUMNS = 't.attempt_id, t.server_id, t.server_name, t.zone_sync, t.zone_sync_at, t.zone_http_status,'
        . ' t.zone_error_code, t.zone_error_detail, t.conf_sync, t.conf_sync_at, t.conf_http_status, t.conf_error_code,'
        . ' t.conf_error_detail, t.conf_hash, t.zone_protocol, t.zone_effect, t.zone_installed_serial, t.zone_installed_hash,'
        . ' t.zone_reload, t.zone_fence_decision, t.zone_fence_code, t.conf_protocol, t.conf_effect, t.conf_reload,'
        . ' t.conf_fence_decision, t.conf_fence_code, t.conf_verify_state, t.conf_verify_reason, t.conf_verify_file_serial,'
        . ' t.conf_verify_file_hash, t.conf_verify_served_serial';

    private const CLEANUP_COLUMNS = 'c.run_id, c.server_id, c.server_name, c.registered_at, c.status, c.finished_at, c.valid_zone_count,'
        . ' c.removed_conf_count, c.removed_zone_file_count, c.http_status, c.error_code, c.error_detail, c.cleanup_protocol,'
        . ' c.cleanup_effect, c.fence_decision, c.fence_code, c.served_absent_count, c.served_still_count, c.served_unknown_count,'
        . ' c.unassigned_count';

    private ReadSnapshot $snapshot;
    private PublishJournalReader $journal;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ZoneAccess $zoneAccess,
        private readonly ActorAccess $actorAccess,
        private readonly HistoryRefSealer $sealer,
        ?ReadSnapshot $snapshot = null,
        ?PublishJournalReader $journal = null
    ) {
        // E180 (Review PR #115, R1): Lesesicht und Journal-Leser müssen zur Verbindung dieses Dienstes gehören – sonst
        // lägen Laufzeile, Versuche und Lebendigkeit in verschiedenen Lesesichten (auch in getPublishRun und
        // listAttemptsForRevision mit eigener Lesesicht).
        if ($snapshot !== null && !$snapshot->usesConnection($pdo)) {
            throw new InvalidArgumentException('Lesesicht gehört zu einer anderen Verbindung.');
        }
        if ($journal !== null && !$journal->usesConnection($pdo)) {
            throw new InvalidArgumentException('Journal-Leser gehört zu einer anderen Verbindung.');
        }
        $this->snapshot = $snapshot ?? new ReadSnapshot($pdo);
        $this->journal = $journal ?? new PublishJournalReader($pdo);
    }

    /* ================================================================ Ereignisquelle (Publish-Läufe) */

    public function rank(): int
    {
        return HistoryCursor::RANK_PUBLISH_RUN;
    }

    /** Gehört dieser Dienst zur angegebenen Verbindung? (PublicationHistorySource, R1) */
    public function usesConnection(PDO $pdo): bool
    {
        return $this->pdo === $pdo;
    }

    public function operations(Actor $actor): array
    {
        return in_array($actor->role, ['admin', 'zoneadmin'], true) ? self::OPERATIONS : [];
    }

    public function fetchEvents(Actor $actor, HistoryQuery $query, array $range, ?array $actorFilter, ?HistoryCursor $after,
        int $max, ReadSnapshot $snapshot): array
    {
        $snapshot->assertActiveOn($this->pdo);
        if ($max < 1 || $max > HistoryQuery::MAX_LIMIT + 1) {
            throw new InvalidArgumentException('Ungültige Anzahl.');
        }
        if (!in_array($query->category, ['all', 'publish'], true)
            || ($query->operation !== null && !in_array($query->operation, $this->operations($actor), true))) {
            return [];
        }
        $visible = $this->runVisibility($actor, 'pr.id', $query->zoneId, $query->publishResult, $query->serverId);
        if ($visible === null) {
            return [];
        }

        $where = ['pr.started_at >= ?', 'pr.started_at <= ?'];
        $params = [$range['from'], $range['to']];
        if ($after !== null) {
            $c = $after->successorCondition($this->rank(), 'pr.started_at', 'pr.id');
            $where[] = $c['sql'];
            array_push($params, ...$c['params']);
        }
        if ($query->operation !== null) {
            $where[] = self::operationCondition($query->operation);
        }
        if ($query->channel !== null) {
            $where[] = 'pr.channel = ?';
            $params[] = $query->channel;
        }
        if ($actorFilter !== null) {
            $where[] = 'pr.actor_type = ?';
            $params[] = (string)$actorFilter['type'];
            if ($actorFilter['type'] === 'user') {
                $where[] = 'pr.actor_user_id = ?';
                $params[] = (int)$actorFilter['id'];
            } elseif ($actorFilter['type'] === 'dyndns_account') {
                $where[] = 'pr.actor_dyndns_account_id = ?';
                $params[] = (int)$actorFilter['id'];
            }
        }
        $where[] = $visible['sql'];
        array_push($params, ...$visible['params']);
        $params[] = $max;

        $runs = $this->all('SELECT ' . self::RUN_COLUMNS . ' FROM publish_runs pr LEFT JOIN users ua ON ua.id = pr.actor_user_id'
            . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY pr.started_at DESC, pr.id DESC LIMIT ?', $params);
        $snapshot->phase('publish_runs');
        if ($runs === []) {
            return [];
        }
        $runIds = array_map(static fn (array $r): int => (int)$r['id'], $runs);
        $attempts = $this->group($this->visibleAttempts($actor, $runIds), 'run_id');
        $cleanup = $actor->isAdmin() ? $this->group($this->cleanupRows($actor, $runIds), 'run_id') : [];
        $alive = $actor->isAdmin() ? $this->aliveOf($runs) : [];
        $snapshot->phase('publish_parts');

        $out = [];
        foreach ($runs as $r) {
            $id = (int)$r['id'];
            $out[] = [
                'ts' => HistoryTime::normalize((string)$r['started_at']),
                'rank' => $this->rank(),
                'id' => $id,
                'item' => $this->runRow($actor, $r, $attempts[$id] ?? [], $cleanup[$id] ?? [], $alive[$id] ?? false),
            ];
        }

        return $out;
    }

    /* ================================================================ Details */

    /**
     * Vollständige Details eines Publish-Laufs: admin mit allen Versuchen, Zielzeilen (Kanäle, Agent-Felder, L2, Fehlertexte,
     * HTTP-Status) und Cleanup; zoneadmin nur sichtbare Versuche mit Zielzustand und öffentlichem Grund.
     *
     * @return array<string, mixed>|null null = nicht vorhanden, nicht berechtigt oder ungültige Referenz
     */
    public function getPublishRun(Actor $actor, string $runRef): ?array
    {
        $id = $this->openRunRef($actor, $runRef);
        if ($id === null) {
            return null;
        }

        return $this->snapshot->run(function (ReadSnapshot $s) use ($actor, $id): ?array {
            $visible = $this->runVisibility($actor, 'pr.id', null, null, null);
            if ($visible === null) {
                return null;
            }
            $runs = $this->all('SELECT ' . self::RUN_COLUMNS . ' FROM publish_runs pr LEFT JOIN users ua ON ua.id = pr.actor_user_id'
                . ' WHERE pr.id = ? AND ' . $visible['sql'], array_merge([$id], $visible['params']));
            if ($runs === []) {
                return null;
            }
            $s->phase('publish_run');
            $attempts = $this->visibleAttempts($actor, [$id]);
            $targets = $this->group($this->targetRows($actor, array_map(static fn (array $a): int => (int)$a['id'], $attempts)), 'attempt_id');
            $cleanup = $actor->isAdmin() ? $this->cleanupRows($actor, [$id]) : [];
            $alive = $this->aliveOf($runs)[$id] ?? false;
            $s->phase('publish_parts');

            $row = $this->runRow($actor, $runs[0], $attempts, $cleanup, $alive);
            $row['attempts'] = array_map(fn (array $a): array => $this->attemptDetail($actor, $a, $targets[(int)$a['id']] ?? [], $alive), $attempts);
            if ($actor->isAdmin()) {
                $r = $runs[0];
                $row['requestedZoneId'] = $r['requested_zone_id'] === null ? null : (int)$r['requested_zone_id'];
                $row['historyWatermark'] = (int)$r['history_watermark'];
                $row['finishedAt'] = $r['finished_at'] === null ? null : HistoryTime::normalize((string)$r['finished_at']);
                $row['storedStatus'] = (string)$r['status'];
                $row['cleanup'] = array_map(fn (array $c): array => $this->cleanupDetail($c, $alive), $cleanup);
            }
            $row['timeBasis'] = HistoryTime::basis();

            return $row;
        });
    }

    /**
     * Veröffentlichungen einer Revision (eigene Lesesicht).
     *
     * @return list<array<string, mixed>>|null null = Revision bzw. Zone nicht sichtbar
     *
     * @throws InvalidArgumentException bei ungültiger Zonen-ID oder Revisionsnummer
     */
    public function listAttemptsForRevision(Actor $actor, int $zoneId, int $revisionNo): ?array
    {
        self::assertPositive($zoneId, $revisionNo);

        return $this->snapshot->run(function (ReadSnapshot $s) use ($actor, $zoneId, $revisionNo): ?array {
            $v = $this->zoneVisible($actor, 'r.zone_id');
            if ($v === null) {
                return null;
            }
            $exists = $this->all('SELECT r.revision_no FROM zone_revisions r WHERE r.zone_id = ? AND r.revision_no = ? AND ' . $v['sql'],
                array_merge([$zoneId, $revisionNo], $v['params']));
            if ($exists === []) {
                return null;
            }

            return $this->publicationsForRevision($actor, $zoneId, $revisionNo, $s);
        });
    }

    public function publicationsForRevision(Actor $actor, int $zoneId, int $revisionNo, ReadSnapshot $snapshot): array
    {
        $snapshot->assertActiveOn($this->pdo);
        self::assertPositive($zoneId, $revisionNo);
        $v = $this->zoneVisible($actor, 'a.zone_id');
        if ($v === null) {
            return [];
        }
        $rows = $this->all('SELECT ' . self::ATTEMPT_COLUMNS . ', pr.kind AS run_kind, pr.actor_type AS run_actor_type,'
            . ' pr.started_at AS run_started_at, pr.status AS run_status'
            . ' FROM zone_publish_attempts a JOIN publish_runs pr ON pr.id = a.run_id'
            . ' LEFT JOIN zone_history_state h ON h.zone_id = a.zone_id'
            . " WHERE a.zone_id = ? AND a.revision_no = ? AND a.revision_basis = 'head' AND " . $v['sql']
            . ' ORDER BY a.id DESC', array_merge([$zoneId, $revisionNo], $v['params']));
        $snapshot->phase('publications');
        if ($rows === []) {
            return [];
        }
        $targets = $this->group($this->targetRows($actor, array_map(static fn (array $a): int => (int)$a['id'], $rows)), 'attempt_id');
        $alive = $this->journal->aliveRuns(array_map(static fn (array $a): int => (int)$a['run_id'],
            array_filter($rows, static fn (array $a): bool => $a['run_status'] === 'running')));
        $out = [];
        foreach ($rows as $a) {
            $runAlive = $alive[(int)$a['run_id']] ?? false;
            $pub = [
                'runRef' => $this->runRef($actor, (int)$a['run_id']),
                'occurredAt' => HistoryTime::normalize((string)$a['run_started_at']),
                'operation' => self::operationOf((string)$a['run_kind'], (string)$a['run_actor_type']),
            ] + $this->attemptDetail($actor, $a, $targets[(int)$a['id']] ?? [], $runAlive);
            if ($actor->isAdmin()) {
                $pub['runId'] = (int)$a['run_id'];
            }
            $out[] = $pub;
        }

        return $out;
    }

    public function filterActors(Actor $actor, array $range, ReadSnapshot $snapshot): array
    {
        $snapshot->assertActiveOn($this->pdo);
        $visible = $this->runVisibility($actor, 'pr.id', null, null, null);
        if ($visible === null) {
            return [];
        }
        $rows = $this->all('SELECT pr.actor_type, pr.actor_user_id, pr.actor_dyndns_account_id, MAX(ua.username) AS actor_current_name'
            . ' FROM publish_runs pr LEFT JOIN users ua ON ua.id = pr.actor_user_id'
            . ' WHERE pr.started_at >= ? AND pr.started_at <= ? AND ' . $visible['sql']
            . ' GROUP BY pr.actor_type, pr.actor_user_id, pr.actor_dyndns_account_id'
            . ' ORDER BY pr.actor_type, pr.actor_user_id, pr.actor_dyndns_account_id LIMIT ?',
            array_merge([(string)$range['from'], (string)$range['to']], $visible['params'], [self::ACTOR_OPTIONS_LIMIT]));
        $out = [];
        foreach ($rows as $r) {
            $type = (string)$r['actor_type'];
            $out[] = [
                'type' => $type,
                'id' => match ($type) {
                    'user' => (int)$r['actor_user_id'],
                    'dyndns_account' => (int)$r['actor_dyndns_account_id'],
                    default => null,
                },
                'view' => $this->actorView($actor, $r),
            ];
        }

        return $out;
    }

    /* ================================================================ Reine Regeln */

    /** Ergebniskategorie eines Versuchs (D3) aus dem gespeicherten outcome */
    public static function resultCategory(?string $outcome): string
    {
        return match ($outcome) {
            'published', 'partial', 'failed' => $outcome,
            default => 'unknown',
        };
    }

    /** Operation eines Laufs (abgeleitet; Publish-Läufe speichern keine Operation) */
    public static function operationOf(string $kind, string $actorType): string
    {
        if ($kind === 'all') {
            return 'publish.all';
        }

        return $actorType === 'dyndns_account' ? 'publish.dyndns' : 'publish.zone';
    }

    /**
     * L2 (E169) einer Zielzeile – nur Anzeige für admin, nie allein Grundlage für "synchron":
     * confirmed = zone_sync ok ∧ as2 ∧ effect applied/unchanged ∧ Reload ok ∧ installierter Hash und Serial = Versuch
     *             ∧ conf_sync ok ∧ as2 ∧ Fencing beider Kanäle ≠ reject;
     * legacy    = zone_sync ok ohne as2-Nachweis; sonst not_confirmed.
     *
     * @param array<string, mixed> $a Versuch (file_hash, soa_serial)
     * @param array<string, mixed> $t Zielzeile
     */
    public static function l2(array $a, array $t): string
    {
        if ($t['zone_sync'] === 'ok' && $t['zone_protocol'] !== 'as2') {
            return 'legacy';
        }
        $ok = $t['zone_sync'] === 'ok' && $t['zone_protocol'] === 'as2' && in_array($t['zone_effect'], ['applied', 'unchanged'], true)
            && $t['zone_reload'] === 'ok' && $t['zone_installed_hash'] !== null && (string)$t['zone_installed_hash'] === (string)$a['file_hash']
            && $t['zone_installed_serial'] !== null && (int)$t['zone_installed_serial'] === (int)$a['soa_serial']
            && $t['conf_sync'] === 'ok' && $t['conf_protocol'] === 'as2'
            && $t['zone_fence_decision'] !== 'reject' && $t['conf_fence_decision'] !== 'reject';

        return $ok ? 'confirmed' : 'not_confirmed';
    }

    /**
     * Öffentlicher Zielzustand (zoneadmin) aus den wirksamen Kanalzuständen (J5).
     *
     * @return array{state: string, reason: ?string}
     */
    public static function publicTarget(string $zone, string $conf): array
    {
        return match (true) {
            $zone === 'sending' || $conf === 'sending' => ['state' => 'running', 'reason' => 'publication_running'],
            $zone === 'rejected' => ['state' => 'rejected', 'reason' => 'rejected_by_target'],
            $zone === 'failed' => ['state' => 'failed', 'reason' => 'delivery_failed'],
            $zone !== 'ok' => ['state' => 'unknown', 'reason' => 'outcome_unknown'],
            $conf === 'ok' => ['state' => 'delivered', 'reason' => null],
            $conf === 'rejected' => ['state' => 'rejected', 'reason' => 'rejected_by_target'],
            $conf === 'failed' => ['state' => 'failed', 'reason' => 'configuration_failed'],
            default => ['state' => 'unknown', 'reason' => 'outcome_unknown'],
        };
    }

    /* ================================================================ Sichtbarkeit (Berechtigung in derselben Anweisung) */

    /**
     * Zone sichtbar: Berechtigung nach ZoneAccess, für zoneadmins zusätzlich nicht gelöscht (wie ZoneHistoryReadService).
     *
     * @return array{sql: string, params: list<int>}|null
     */
    private function zoneVisible(Actor $actor, string $column): ?array
    {
        $acc = $this->zoneAccess->readableZoneCondition($actor, $column);
        if ($acc === null) {
            return null;
        }
        if ($actor->isAdmin()) {
            return ['sql' => $acc['sql'], 'params' => array_values($acc['params'])];
        }

        return [
            'sql' => '(' . $acc['sql'] . " AND NOT EXISTS (SELECT 1 FROM zone_history_state zd_pub WHERE zd_pub.zone_id = $column"
                . ' AND zd_pub.deleted_at IS NOT NULL))',
            'params' => array_values($acc['params']),
        ];
    }

    /** @return array{sql: string, params: list<int>}|null nur admin (aktive DB-Rolle admin) */
    private function adminOnly(Actor $actor): ?array
    {
        if (!$actor->isAdmin()) {
            return null;
        }
        $c = $this->actorAccess->activeCondition($actor);

        return $c === null ? null : ['sql' => $c['sql'], 'params' => array_values($c['params'])];
    }

    /**
     * Sichtbarkeit eines Laufs. admin ohne Versuchskriterien: alle Läufe (Rolle admin). Sonst (zoneadmin immer): es gibt
     * EINEN sichtbaren Versuch des Laufs, der alle gesetzten Kriterien (Zone, Ergebnis D3, Zielserver) zugleich erfüllt.
     *
     * @return array{sql: string, params: list<int|string>}|null
     */
    private function runVisibility(Actor $actor, string $runColumn, ?int $zoneId, ?string $result, ?int $serverId): ?array
    {
        if ($actor->isAdmin() && $zoneId === null && $result === null && $serverId === null) {
            return $this->adminOnly($actor);
        }
        if ($result !== null && !in_array($result, self::RESULTS, true)) {
            throw new InvalidArgumentException('Ungültiges Ergebnis.');
        }
        $v = $this->zoneVisible($actor, 'va.zone_id');
        if ($v === null) {
            return null;
        }
        $sql = "EXISTS (SELECT 1 FROM zone_publish_attempts va WHERE va.run_id = $runColumn";
        $params = [];
        if ($zoneId !== null) {
            $sql .= ' AND va.zone_id = ?';
            $params[] = $zoneId;
        }
        if ($result !== null) {
            $sql .= ' AND ' . self::resultCondition('va.outcome', $result);
        }
        if ($serverId !== null) {
            $sql .= ' AND EXISTS (SELECT 1 FROM zone_publish_targets vt WHERE vt.attempt_id = va.id AND vt.server_id = ?)';
            $params[] = $serverId;
        }
        $sql .= ' AND ' . $v['sql'] . ')';
        $params = array_merge($params, $v['params']);

        // R5 (Freigabe 07.12.2026, E184): Nur admin (aktive DB-Rolle admin, in derselben Anweisung) und nur beim reinen
        // Zonenfilter trifft zusätzlich ein Zonen-Lauf OHNE registrierten Versuch über requested_zone_id (z. B. vor J2
        // gescheitert). Läufe mit Versuchen treffen ausschließlich über ihre Versuche; Ergebnis- und Serverfilter bleiben
        // an registrierte Versuche gebunden. zoneadmins: keine zusätzliche Sichtbarkeit.
        if ($actor->isAdmin() && $zoneId !== null && $result === null && $serverId === null) {
            $adm = $this->adminOnly($actor);
            if ($adm !== null) {
                $alias = substr($runColumn, 0, (int)strrpos($runColumn, '.'));
                $sql = "($sql OR ($alias.kind = 'zone' AND $alias.requested_zone_id = ?"
                    . " AND NOT EXISTS (SELECT 1 FROM zone_publish_attempts vn WHERE vn.run_id = $runColumn) AND " . $adm['sql'] . '))';
                $params = array_merge($params, [$zoneId], $adm['params']);
            }
        }

        return ['sql' => $sql, 'params' => $params];
    }

    /** SQL-Bedingung der Ergebniskategorie (D3) auf eine outcome-Spalte (feste Literale) */
    private static function resultCondition(string $column, string $result): string
    {
        return $result === 'unknown' ? "($column IS NULL OR $column = 'abandoned')" : "$column = '$result'";
    }

    /** SQL-Bedingung der abgeleiteten Operation (feste Literale) */
    private static function operationCondition(string $operation): string
    {
        return match ($operation) {
            'publish.all' => "pr.kind = 'all'",
            'publish.dyndns' => "pr.kind = 'zone' AND pr.actor_type = 'dyndns_account'",
            'publish.zone' => "pr.kind = 'zone' AND pr.actor_type <> 'dyndns_account'",
            default => throw new InvalidArgumentException('Ungültige Operation.'),
        };
    }

    /**
     * Sichtbare Versuche der Läufe (admin alle, zoneadmin nur berechtigter, nicht gelöschter Zonen).
     *
     * @param list<int> $runIds
     * @return list<array<string, mixed>>
     */
    private function visibleAttempts(Actor $actor, array $runIds): array
    {
        $v = $this->zoneVisible($actor, 'a.zone_id');
        if ($v === null || $runIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($runIds), '?'));

        return $this->all('SELECT ' . self::ATTEMPT_COLUMNS . ' FROM zone_publish_attempts a LEFT JOIN zone_history_state h ON h.zone_id = a.zone_id'
            . " WHERE a.run_id IN ($in) AND " . $v['sql'] . ' ORDER BY a.run_id, a.zone_id, a.id', array_merge($runIds, $v['params']));
    }

    /**
     * Zielzeilen sichtbarer Versuche (Berechtigung über die Zone des Versuchs in derselben Anweisung).
     *
     * @param list<int> $attemptIds
     * @return list<array<string, mixed>>
     */
    private function targetRows(Actor $actor, array $attemptIds): array
    {
        $v = $this->zoneVisible($actor, 'ta.zone_id');
        if ($v === null || $attemptIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($attemptIds), '?'));

        return $this->all('SELECT ' . self::TARGET_COLUMNS . ' FROM zone_publish_targets t JOIN zone_publish_attempts ta ON ta.id = t.attempt_id'
            . " WHERE t.attempt_id IN ($in) AND " . $v['sql'] . ' ORDER BY t.attempt_id, t.server_id', array_merge($attemptIds, $v['params']));
    }

    /**
     * Cleanup-Ergebnisse der Läufe – nur admin.
     *
     * @param list<int> $runIds
     * @return list<array<string, mixed>>
     */
    private function cleanupRows(Actor $actor, array $runIds): array
    {
        $adm = $this->adminOnly($actor);
        if ($adm === null || $runIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($runIds), '?'));

        return $this->all('SELECT ' . self::CLEANUP_COLUMNS . " FROM publish_cleanup_results c WHERE c.run_id IN ($in) AND " . $adm['sql']
            . ' ORDER BY c.run_id, c.server_id', array_merge($runIds, $adm['params']));
    }

    /**
     * Lebendigkeit der als running gespeicherten Läufe (J5, gebündelt)
     *
     * @param list<array<string, mixed>> $runs
     * @return array<int, bool>
     */
    private function aliveOf(array $runs): array
    {
        return $this->journal->aliveRuns(array_map(static fn (array $r): int => (int)$r['id'],
            array_values(array_filter($runs, static fn (array $r): bool => $r['status'] === 'running'))));
    }

    /* ================================================================ Ausgabe (rollenbezogen, feste Felder) */

    /**
     * @param array<string, mixed>       $r        Laufzeile
     * @param list<array<string, mixed>> $attempts sichtbare Versuche
     * @param list<array<string, mixed>> $cleanup  Cleanup-Zeilen (nur admin)
     * @return array<string, mixed>
     */
    private function runRow(Actor $actor, array $r, array $attempts, array $cleanup, bool $alive): array
    {
        $counts = array_fill_keys(self::RESULTS, 0);
        $zones = [];
        foreach ($attempts as $a) {
            $cat = self::resultCategory($a['outcome'] === null ? null : (string)$a['outcome']);
            $counts[$cat]++;
            $z = [
                'zoneId' => (int)$a['zone_id'],
                'zoneName' => (string)$a['zone_name'],
                'revisionNo' => $a['revision_basis'] === 'head' ? (int)$a['revision_no'] : null,
                'result' => $cat,
            ];
            if ($actor->isAdmin()) {
                $z += ['attemptId' => (int)$a['id'], 'revisionBasis' => (string)$a['revision_basis'], 'zoneDeleted' => $a['deleted_at'] !== null,
                    'targetCount' => (int)$a['target_count']];
            }
            $zones[] = $z;
        }
        $row = [
            'type' => 'publish_run',
            'ref' => $this->runRef($actor, (int)$r['id']),
            'occurredAt' => HistoryTime::normalize((string)$r['started_at']),
            'operation' => self::operationOf((string)$r['kind'], (string)$r['actor_type']),
            'channel' => (string)$r['channel'],
            'categories' => ['publish'],
            'actor' => $this->actorView($actor, $r),
            'zones' => $zones,
            'counts' => $counts,
        ];
        if ($actor->isAdmin()) {
            $row['runId'] = (int)$r['id'];
            $row['correlationId'] = (string)$r['correlation_id'];
            $row['status'] = self::runStatus((string)$r['status'], $alive);
            $row['result'] = $r['result'] === null ? null : (string)$r['result'];
            $row['fullRebuild'] = (int)$r['full_rebuild'] === 1;
            // R5: angefragte Zone (Zonen-Läufe), auch für Läufe ohne registrierten Versuch (dann zones = [], Zähler 0)
            $row['requestedZoneId'] = $r['requested_zone_id'] === null ? null : (int)$r['requested_zone_id'];
            $row['cleanup'] = array_map(static fn (array $c): array => ['serverId' => (int)$c['server_id'], 'serverName' => (string)$c['server_name'],
                'serverNameSource' => 'historical', 'status' => PublishJournalReader::effectiveState((string)$c['status'], $alive)], $cleanup);
        }

        return $row;
    }

    /** Laufstatus nach J5 (nur admin): running nur bei nachweisbar lebendigem Lauf, sonst unknown */
    private static function runStatus(string $stored, bool $alive): string
    {
        return $stored === 'running' ? ($alive ? 'running' : 'unknown') : $stored;
    }

    /**
     * @param array<string, mixed>       $a       Versuch
     * @param list<array<string, mixed>> $targets Zielzeilen
     * @return array<string, mixed>
     */
    private function attemptDetail(Actor $actor, array $a, array $targets, bool $runAlive): array
    {
        $out = [
            'zoneId' => (int)$a['zone_id'],
            'zoneName' => (string)$a['zone_name'],
            'revisionNo' => $a['revision_basis'] === 'head' ? (int)$a['revision_no'] : null,
            'result' => self::resultCategory($a['outcome'] === null ? null : (string)$a['outcome']),
            'targets' => [],
        ];
        foreach ($targets as $t) {
            $zone = PublishJournalReader::effectiveState((string)$t['zone_sync'], $runAlive);
            $conf = PublishJournalReader::effectiveState((string)$t['conf_sync'], $runAlive);
            $view = ['serverId' => (int)$t['server_id'], 'serverName' => (string)$t['server_name'], 'serverNameSource' => 'historical']
                + self::publicTarget($zone, $conf);
            if ($actor->isAdmin()) {
                $view += [
                    'l2' => self::l2($a, $t),
                    'zoneSync' => [
                        'stored' => (string)$t['zone_sync'], 'effective' => $zone, 'at' => self::ts($t['zone_sync_at']),
                        'httpStatus' => self::intOrNull($t['zone_http_status']), 'errorCode' => $t['zone_error_code'],
                        'errorDetail' => $t['zone_error_detail'], 'protocol' => $t['zone_protocol'], 'effect' => $t['zone_effect'],
                        'installedSerial' => self::intOrNull($t['zone_installed_serial']), 'installedHash' => $t['zone_installed_hash'],
                        'reload' => $t['zone_reload'], 'fenceDecision' => $t['zone_fence_decision'], 'fenceCode' => $t['zone_fence_code'],
                    ],
                    'confSync' => [
                        'stored' => (string)$t['conf_sync'], 'effective' => $conf, 'at' => self::ts($t['conf_sync_at']),
                        'httpStatus' => self::intOrNull($t['conf_http_status']), 'errorCode' => $t['conf_error_code'],
                        'errorDetail' => $t['conf_error_detail'], 'confHash' => $t['conf_hash'], 'protocol' => $t['conf_protocol'],
                        'effect' => $t['conf_effect'], 'reload' => $t['conf_reload'], 'fenceDecision' => $t['conf_fence_decision'],
                        'fenceCode' => $t['conf_fence_code'], 'verifyState' => $t['conf_verify_state'], 'verifyReason' => $t['conf_verify_reason'],
                        'verifyFileSerial' => self::intOrNull($t['conf_verify_file_serial']), 'verifyFileHash' => $t['conf_verify_file_hash'],
                        'verifyServedSerial' => self::intOrNull($t['conf_verify_served_serial']),
                    ],
                ];
            }
            $out['targets'][] = $view;
        }
        if ($actor->isAdmin()) {
            $out += [
                'attemptId' => (int)$a['id'],
                'zoneDeleted' => $a['deleted_at'] !== null,
                'revisionBasis' => (string)$a['revision_basis'],
                'contentHash' => (string)$a['content_hash'],
                'renderHash' => (string)$a['render_hash'],
                'fileHash' => (string)$a['file_hash'],
                'soaSerial' => (int)$a['soa_serial'],
                'targetCount' => (int)$a['target_count'],
                'generatedAt' => HistoryTime::normalize((string)$a['generated_at']),
                'finishedAt' => self::ts($a['finished_at']),
                'outcome' => $a['outcome'] === null ? null : (string)$a['outcome'],
                'effectiveOutcome' => PublishJournalReader::effectiveState($a['outcome'] === null ? null : (string)$a['outcome'], $runAlive),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $c Cleanup-Zeile (nur admin)
     * @return array<string, mixed>
     */
    private function cleanupDetail(array $c, bool $runAlive): array
    {
        return [
            'serverId' => (int)$c['server_id'], 'serverName' => (string)$c['server_name'], 'serverNameSource' => 'historical',
            'status' => PublishJournalReader::effectiveState((string)$c['status'], $runAlive), 'storedStatus' => (string)$c['status'],
            'registeredAt' => HistoryTime::normalize((string)$c['registered_at']), 'finishedAt' => self::ts($c['finished_at']),
            'validZoneCount' => self::intOrNull($c['valid_zone_count']), 'removedConfCount' => self::intOrNull($c['removed_conf_count']),
            'removedZoneFileCount' => self::intOrNull($c['removed_zone_file_count']), 'httpStatus' => self::intOrNull($c['http_status']),
            'errorCode' => $c['error_code'], 'errorDetail' => $c['error_detail'], 'protocol' => $c['cleanup_protocol'],
            'effect' => $c['cleanup_effect'], 'fenceDecision' => $c['fence_decision'], 'fenceCode' => $c['fence_code'],
            'servedAbsentCount' => self::intOrNull($c['served_absent_count']), 'servedStillCount' => self::intOrNull($c['served_still_count']),
            'servedUnknownCount' => self::intOrNull($c['served_unknown_count']), 'unassignedCount' => self::intOrNull($c['unassigned_count']),
        ];
    }

    /**
     * Akteur eines Laufs: aktueller Benutzername (als aktuell gekennzeichnet), DynDNS nur Konto-ID, System ohne Namen;
     * Benutzer-ID nur für admin.
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function actorView(Actor $actor, array $r): array
    {
        $type = (string)$r['actor_type'];
        $name = $type === 'user' && $r['actor_current_name'] !== null ? (string)$r['actor_current_name'] : null;
        $out = [
            'type' => $type,
            'label' => $name,
            'labelSource' => $name !== null ? 'current' : null,
            'dyndnsAccountId' => $type === 'dyndns_account' ? (int)$r['actor_dyndns_account_id'] : null,
        ];
        if ($actor->isAdmin()) {
            $out['userId'] = $type === 'user' ? (int)$r['actor_user_id'] : null;
        }

        return $out;
    }

    private function runRef(Actor $actor, int $id): string
    {
        return $this->sealer->seal(self::REF_RUN, $actor, ['i' => $id]);
    }

    /** Geöffnete Referenz oder null (ungültig, manipuliert, fremde Sitzung oder fremder Akteur – wie nicht vorhanden) */
    private function openRunRef(Actor $actor, string $ref): ?int
    {
        try {
            $d = $this->sealer->open(self::REF_RUN, $actor, $ref);
        } catch (InvalidArgumentException) {
            return null;
        }
        $id = $d['i'] ?? null;

        return is_int($id) && $id >= 1 ? $id : null;
    }

    /* ================================================================ Hilfen */

    private static function ts(mixed $v): ?string
    {
        return $v === null ? null : HistoryTime::normalize((string)$v);
    }

    private static function intOrNull(mixed $v): ?int
    {
        return $v === null ? null : (int)$v;
    }

    /** @throws InvalidArgumentException */
    private static function assertPositive(int ...$values): void
    {
        foreach ($values as $v) {
            if ($v < 1 || $v > 4294967295) {
                throw new InvalidArgumentException('Ungültige Nummer.');
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, list<array<string, mixed>>>
     */
    private function group(array $rows, string $key): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r[$key]][] = $r;
        }

        return $out;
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
