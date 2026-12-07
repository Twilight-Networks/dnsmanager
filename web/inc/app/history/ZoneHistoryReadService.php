<?php
/**
 * Datei: inc/app/history/ZoneHistoryReadService.php
 * Zweck: Lesender Zugriff auf Änderungsmengen, Revisionen, Snapshots, Diffs, Audit-Ereignisse und Abhängigkeiten
 *        (H3b, docs/ARCHITECTURE_HISTORY.md Abschnitt 5n; Quelle "Änderungsmengen" der gemeinsamen Ereignisliste).
 *
 * Verbindliche Regeln (AH §16, E10, Q7, R1, E180, E186):
 * - Ausschließlich nicht sperrende SELECT-Anweisungen in einer expliziten Lesesicht (ReadSnapshot); keine Schreibvorgänge.
 * - Berechtigung in JEDER Anweisung, die zonenbezogene Daten liefert: ZoneAccess::readableZoneCondition() auf die
 *   Zonenspalte; für zoneadmins zusätzlich "Zone nicht gelöscht" (Historie gelöschter Zonen nur für admin). Inhalte nur
 *   für admin (Audit-Ereignisse der Typen server, user, dyndns_account) über ActorAccess::activeCondition() mit Rolle
 *   admin. Die Leserechte richten sich nach der aktuellen Zuweisung und umfassen die gesamte bisherige Historie der Zone.
 * - Nicht vorhanden und nicht berechtigt sind nicht unterscheidbar (null bzw. keine Zeile).
 * - Änderungsmengen über mehrere Zonen: nur die sichtbaren Bestandteile; keine Anzahl, Namen oder IDs verdeckter Zonen
 *   oder Ereignisse. Kategorie, Sichtbarkeit und Filtertreffer entstehen nur aus sichtbaren Bestandteilen.
 * - Globale IDs (Änderungsmengen) nur für admin; Verweise für alle Rollen als versiegelte, sitzungsgebundene Referenz
 *   (HistoryRefSealer). Revisionen werden über (zoneId, revisionNo) referenziert. Keine Korrelations-ID für zoneadmins.
 * - Keine Geheimnisse: Snapshots nur nach zs1, Audit-Inhalte nur wie von AuditPolicy gespeichert, DynDNS-Akteure nur mit
 *   Konto-ID, keine Client-IP, keine Benutzer-ID für zoneadmins.
 * - Diffs ausschließlich über ZoneSnapshotDiff (E22); keine eigene Paarbildung.
 * - Servernamen: Snapshots enthalten nur server_id (zs1); angezeigt wird der aktuelle Name, ausdrücklich als aktuell
 *   gekennzeichnet (E179), bzw. null bei gelöschtem Server.
 *
 * Fehlerverträge: ungültige Eingaben (Revisionsnummern, Cursor, Grenzen) ⇒ InvalidArgumentException; ungültige oder
 * fremde Referenzen ⇒ null wie nicht vorhanden; nicht kanonischer gespeicherter Snapshot ⇒ RuntimeException.
 */

require_once __DIR__ . '/../Actor.php';
require_once __DIR__ . '/../ActorAccess.php';
require_once __DIR__ . '/../ZoneAccess.php';
require_once __DIR__ . '/HistoryEventSource.php';
require_once __DIR__ . '/HistoryRefSealer.php';
require_once __DIR__ . '/PublicationHistorySource.php';
require_once __DIR__ . '/HistoryCursor.php';
require_once __DIR__ . '/HistoryQuery.php';
require_once __DIR__ . '/HistoryTime.php';
require_once __DIR__ . '/ReadSnapshot.php';
require_once __DIR__ . '/ZoneStateSnapshot.php';
require_once __DIR__ . '/ZoneSnapshotDiff.php';

final class ZoneHistoryReadService implements HistoryEventSource
{
    /** Alle Operationen der Änderungsmengen (fester Katalog aus den Schreibpfaden; statisch auf Vollständigkeit geprüft) */
    public const OPERATIONS = [
        'dyndns.api_update', 'dyndns_account.create', 'dyndns_account.delete', 'dyndns_account.password', 'dyndns_account.update',
        'history.baseline_lazy', 'history.drift', 'history.reconcile_deleted', 'migration.baseline',
        'record.auto_ptr', 'record.create', 'record.delete', 'record.update', 'serial.reference_record',
        'server.create', 'server.delete', 'server.reload', 'server.update',
        'user.create', 'user.delete', 'user.disable', 'user.enable', 'user.password', 'user.update',
        'zone.create', 'zone.delete', 'zone.update',
    ];

    /** Operationen, die für zoneadmins sichtbare Bestandteile (Revisionen oder Zonen-Ereignisse) erzeugen können */
    public const ZONEADMIN_OPERATIONS = [
        'dyndns.api_update', 'dyndns_account.delete', 'dyndns_account.update',
        'history.baseline_lazy', 'history.drift', 'history.reconcile_deleted', 'migration.baseline',
        'record.auto_ptr', 'record.create', 'record.delete', 'record.update', 'serial.reference_record',
        'server.update', 'zone.create', 'zone.delete', 'zone.update',
    ];

    public const REVISIONS_DEFAULT_LIMIT = 50;
    public const REVISIONS_MAX_LIMIT = 100;
    public const ACTOR_OPTIONS_LIMIT = 200;
    public const RELATED_LIMIT = 20;

    private const REF_CHANGE_SET = 'history_change_set';
    private const REF_ACTOR = 'history_actor';
    private const REF_REVISIONS_CURSOR = 'history_zone_revisions';

    private const CS_COLUMNS = 'cs.id, cs.created_at, cs.operation, cs.actor_type, cs.actor_user_id, cs.actor_label,'
        . ' cs.actor_dyndns_account_id, cs.channel, cs.correlation_id';

    private ReadSnapshot $snapshot;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ZoneAccess $zoneAccess,
        private readonly ActorAccess $actorAccess,
        private readonly HistoryRefSealer $sealer,
        ?ReadSnapshot $snapshot = null,
        private readonly ?PublicationHistorySource $publications = null
    ) {
        // E180 (Review PR #115, R1): Lesesicht und Veröffentlichungsquelle müssen zu derselben Verbindung gehören
        if ($snapshot !== null && !$snapshot->usesConnection($pdo)) {
            throw new InvalidArgumentException('Lesesicht gehört zu einer anderen Verbindung.');
        }
        if ($publications !== null && !$publications->usesConnection($pdo)) {
            throw new InvalidArgumentException('Veröffentlichungsquelle gehört zu einer anderen Verbindung.');
        }
        $this->snapshot = $snapshot ?? new ReadSnapshot($pdo);
    }

    /* ================================================================ Ereignisquelle (Änderungsmengen) */

    public function rank(): int
    {
        return HistoryCursor::RANK_CHANGE_SET;
    }

    public function operations(Actor $actor): array
    {
        return match ($actor->role) {
            'admin' => self::OPERATIONS,
            'zoneadmin' => self::ZONEADMIN_OPERATIONS,
            default => [],
        };
    }

    public function fetchEvents(Actor $actor, HistoryQuery $query, array $range, ?array $actorFilter, ?HistoryCursor $after,
        int $max, ReadSnapshot $snapshot): array
    {
        $snapshot->assertActiveOn($this->pdo);
        if ($max < 1 || $max > HistoryQuery::MAX_LIMIT + 1) {
            throw new InvalidArgumentException('Ungültige Anzahl.');
        }
        if ($query->category === 'publish' || $query->publishResult !== null
            || ($query->operation !== null && !in_array($query->operation, $this->operations($actor), true))) {
            return [];
        }
        $visible = $this->changeSetVisibility($actor, 'cs.id', $query->zoneId, $query->serverId, $query->category);
        if ($visible === null) {
            return [];
        }

        $where = ['cs.created_at >= ?', 'cs.created_at <= ?'];
        $params = [$range['from'], $range['to']];
        if ($after !== null) {
            $c = $after->successorCondition($this->rank(), 'cs.created_at', 'cs.id');
            $where[] = $c['sql'];
            array_push($params, ...$c['params']);
        }
        if ($query->operation !== null) {
            $where[] = 'cs.operation = ?';
            $params[] = $query->operation;
        }
        if ($query->channel !== null) {
            $where[] = 'cs.channel = ?';
            $params[] = $query->channel;
        }
        if ($actorFilter !== null) {
            $where[] = 'cs.actor_type = ?';
            $params[] = $actorFilter['type'];
            if ($actorFilter['type'] === 'user') {
                $where[] = 'cs.actor_user_id = ?';
                $params[] = (int)$actorFilter['id'];
            } elseif ($actorFilter['type'] === 'dyndns_account') {
                $where[] = 'cs.actor_dyndns_account_id = ?';
                $params[] = (int)$actorFilter['id'];
            }
        }
        $where[] = $visible['sql'];
        array_push($params, ...$visible['params']);
        $params[] = $max;

        $rows = $this->all('SELECT ' . self::CS_COLUMNS . ' FROM history_change_sets cs WHERE ' . implode(' AND ', $where)
            . ' ORDER BY cs.created_at DESC, cs.id DESC LIMIT ?', $params);
        $snapshot->phase('change_sets');
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn (array $r): int => (int)$r['id'], $rows);
        $revisions = $this->group($this->visibleRevisions($actor, $ids, false));
        $audits = $this->group($this->visibleAudits($actor, $ids, false));
        $snapshot->phase('parts');

        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $out[] = [
                'ts' => HistoryTime::normalize((string)$r['created_at']),
                'rank' => $this->rank(),
                'id' => $id,
                'item' => $this->eventRow($actor, $r, $revisions[$id] ?? [], $audits[$id] ?? [], false),
            ];
        }

        return $out;
    }

    /* ================================================================ Details */

    /**
     * Vollständige Details einer Änderungsmenge: sichtbare Revisionen mit Diff zur Vorgängerrevision, sichtbare
     * Audit-Ereignisse mit Inhalt, berechtigungskonforme Abhängigkeiten und verknüpfte Änderungsmengen (gleiche
     * Korrelation, z. B. Drift oder AutoPTR).
     *
     * @return array<string, mixed>|null null = nicht vorhanden, nicht berechtigt oder ungültige Referenz
     */
    public function getChangeSet(Actor $actor, string $changeSetRef): ?array
    {
        $id = $this->openChangeSetRef($actor, $changeSetRef);
        if ($id === null) {
            return null;
        }

        return $this->snapshot->run(function (ReadSnapshot $s) use ($actor, $id): ?array {
            $visible = $this->changeSetVisibility($actor, 'cs.id', null, null, 'all');
            if ($visible === null) {
                return null;
            }
            $rows = $this->all('SELECT ' . self::CS_COLUMNS . ' FROM history_change_sets cs WHERE cs.id = ? AND ' . $visible['sql'],
                array_merge([$id], $visible['params']));
            if ($rows === []) {
                return null;
            }
            $s->phase('change_set');
            $revisions = $this->visibleRevisions($actor, [$id], true);
            $audits = $this->visibleAudits($actor, [$id], true);
            $s->phase('parts');
            $row = $this->eventRow($actor, $rows[0], $revisions, $audits, true);
            $row['dependencies'] = $this->dependencies($actor, $id);
            $row['related'] = $this->related($actor, $rows[0]);

            return $row;
        });
    }

    /**
     * Eine Revision mit vollständigem Snapshot und Diff zur Vorgängerrevision.
     *
     * @return array<string, mixed>|null
     *
     * @throws InvalidArgumentException bei ungültiger Zonen-ID oder Revisionsnummer
     */
    public function getRevision(Actor $actor, int $zoneId, int $revisionNo): ?array
    {
        self::assertPositive($zoneId, $revisionNo);

        return $this->snapshot->run(function (ReadSnapshot $s) use ($actor, $zoneId, $revisionNo): ?array {
            $v = $this->zoneVisible($actor, 'r.zone_id');
            if ($v === null) {
                return null;
            }
            $rows = $this->all(
                'SELECT r.zone_id, r.zone_name, r.revision_no, r.kind, r.content_hash, r.diff_summary, h.head_revision_no, h.deleted_at,'
                . ' s.contract, s.payload, p.revision_no AS prev_no, p.content_hash AS prev_hash, ps.contract AS prev_contract,'
                . ' ps.payload AS prev_payload, ' . self::CS_COLUMNS
                . ' FROM zone_revisions r JOIN history_change_sets cs ON cs.id = r.change_set_id'
                . ' JOIN zone_snapshots s ON s.content_hash = r.content_hash'
                . ' LEFT JOIN zone_history_state h ON h.zone_id = r.zone_id'
                . ' LEFT JOIN zone_revisions p ON p.zone_id = r.zone_id AND p.revision_no = r.revision_no - 1'
                . ' LEFT JOIN zone_snapshots ps ON ps.content_hash = p.content_hash'
                . ' WHERE r.zone_id = ? AND r.revision_no = ? AND ' . $v['sql'],
                array_merge([$zoneId, $revisionNo], $v['params'])
            );
            if ($rows === []) {
                return null;
            }
            $s->phase('revision');
            $r = $rows[0];
            $current = self::snapshotOf((string)$r['content_hash'], (string)$r['contract'], (string)$r['payload']);
            $previous = $r['prev_no'] === null ? null
                : self::snapshotOf((string)$r['prev_hash'], (string)$r['prev_contract'], (string)$r['prev_payload']);
            $diff = ZoneSnapshotDiff::between($previous, $current);
            $names = $this->serverNames(array_merge(self::serverIdsOf($current), $previous === null ? [] : self::serverIdsOf($previous)));

            return $this->revisionHeader($actor, $r) + [
                'predecessorRevisionNo' => $r['prev_no'] === null ? null : (int)$r['prev_no'],
                'changeSet' => $this->changeSetSummary($actor, $r),
                'snapshot' => self::snapshotView($current, $names),
                'diff' => self::diffView($diff, $names),
                // H3c1: Veröffentlichungen dieser Revision (Quelle prüft die Berechtigung selbst, gleiche Lesesicht)
                'publications' => $this->publications?->publicationsForRevision($actor, $zoneId, $revisionNo, $s) ?? [],
            ];
        });
    }

    /**
     * Vergleich beliebiger Revisionen derselben Zone (Richtung from → to, beide Reihenfolgen zulässig).
     *
     * @return array<string, mixed>|null null = eine der Revisionen nicht vorhanden oder nicht berechtigt
     *
     * @throws InvalidArgumentException bei ungültigen Nummern
     * @throws RuntimeException bei unterschiedlichen Snapshot-Verträgen
     */
    public function compareRevisions(Actor $actor, int $zoneId, int $fromRevision, int $toRevision): ?array
    {
        self::assertPositive($zoneId, $fromRevision);
        self::assertPositive($zoneId, $toRevision);

        return $this->snapshot->run(function (ReadSnapshot $s) use ($actor, $zoneId, $fromRevision, $toRevision): ?array {
            $v = $this->zoneVisible($actor, 'r.zone_id');
            if ($v === null) {
                return null;
            }
            $rows = $this->all(
                'SELECT r.zone_id, r.zone_name, r.revision_no, r.kind, r.content_hash, h.head_revision_no, h.deleted_at,'
                . ' s.contract, s.payload, cs.created_at'
                . ' FROM zone_revisions r JOIN history_change_sets cs ON cs.id = r.change_set_id'
                . ' JOIN zone_snapshots s ON s.content_hash = r.content_hash'
                . ' LEFT JOIN zone_history_state h ON h.zone_id = r.zone_id'
                . ' WHERE r.zone_id = ? AND r.revision_no IN (?, ?) AND ' . $v['sql'],
                array_merge([$zoneId, $fromRevision, $toRevision], $v['params'])
            );
            $byNo = [];
            foreach ($rows as $r) {
                $byNo[(int)$r['revision_no']] = $r;
            }
            if (!isset($byNo[$fromRevision], $byNo[$toRevision])) {
                return null;
            }
            $s->phase('revisions');
            $a = $byNo[$fromRevision];
            $b = $byNo[$toRevision];
            $from = self::snapshotOf((string)$a['content_hash'], (string)$a['contract'], (string)$a['payload']);
            $to = self::snapshotOf((string)$b['content_hash'], (string)$b['contract'], (string)$b['payload']);
            if ($from->contract() !== $to->contract()) {
                throw new RuntimeException('Revisionen mit unterschiedlichem Snapshot-Vertrag sind nicht vergleichbar.');
            }
            $names = $this->serverNames(array_merge(self::serverIdsOf($from), self::serverIdsOf($to)));
            $head = static fn (array $r): array => [
                'revisionNo' => (int)$r['revision_no'], 'kind' => (string)$r['kind'], 'zoneName' => (string)$r['zone_name'],
                'occurredAt' => HistoryTime::normalize((string)$r['created_at']), 'contentHash' => (string)$r['content_hash'],
            ];

            return [
                'zoneId' => $zoneId,
                'zoneDeleted' => $b['deleted_at'] !== null,
                'from' => $head($a),
                'to' => $head($b),
                'identical' => $a['content_hash'] === $b['content_hash'],
                'diff' => self::diffView(ZoneSnapshotDiff::between($from, $to), $names),
                'timeBasis' => HistoryTime::basis(),
            ];
        });
    }

    /**
     * Revisionsliste einer Zone (neueste zuerst, Keyset über revision_no, versiegelter Cursor).
     *
     * @return array<string, mixed>|null null = Zone ohne sichtbare Revision (nicht vorhanden oder nicht berechtigt)
     *
     * @throws InvalidArgumentException bei ungültigem Cursor oder Limit
     */
    public function listZoneRevisions(Actor $actor, int $zoneId, ?string $cursor = null, int $limit = self::REVISIONS_DEFAULT_LIMIT): ?array
    {
        self::assertPositive($zoneId, 1);
        if ($limit < 1 || $limit > self::REVISIONS_MAX_LIMIT) {
            throw new InvalidArgumentException('limit muss zwischen 1 und ' . self::REVISIONS_MAX_LIMIT . ' liegen.');
        }
        $before = null;
        if ($cursor !== null) {
            $d = $this->sealer->open(self::REF_REVISIONS_CURSOR, $actor, $cursor);
            if (($d['z'] ?? null) !== $zoneId || !is_int($d['n'] ?? null) || $d['n'] < 2) {
                throw new InvalidArgumentException('Ungültige Referenz.');
            }
            $before = $d['n'];
        }

        return $this->snapshot->run(function (ReadSnapshot $s) use ($actor, $zoneId, $before, $limit): ?array {
            $v = $this->zoneVisible($actor, 'r.zone_id');
            if ($v === null) {
                return null;
            }
            $params = [$zoneId];
            $cond = '';
            if ($before !== null) {
                $cond = ' AND r.revision_no < ?';
                $params[] = $before;
            }
            $params = array_merge($params, $v['params'], [$limit + 1]);
            $rows = $this->all(
                'SELECT r.zone_id, r.zone_name, r.revision_no, r.kind, r.content_hash, r.diff_summary, h.head_revision_no, h.deleted_at, '
                . self::CS_COLUMNS
                . ' FROM zone_revisions r JOIN history_change_sets cs ON cs.id = r.change_set_id'
                . ' LEFT JOIN zone_history_state h ON h.zone_id = r.zone_id'
                . ' WHERE r.zone_id = ?' . $cond . ' AND ' . $v['sql'] . ' ORDER BY r.revision_no DESC LIMIT ?',
                $params
            );
            if ($rows === [] && $before === null) {
                return null;
            }
            $s->phase('revisions');
            $hasMore = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
            $items = [];
            foreach ($rows as $r) {
                $items[] = $this->revisionHeader($actor, $r) + ['changeSet' => $this->changeSetSummary($actor, $r)];
            }
            $last = $rows === [] ? null : (int)$rows[count($rows) - 1]['revision_no'];

            return [
                'zoneId' => $zoneId,
                'items' => $items,
                'hasMore' => $hasMore,
                'nextCursor' => $hasMore && $last !== null ? $this->sealer->seal(self::REF_REVISIONS_CURSOR, $actor, ['z' => $zoneId, 'n' => $last]) : null,
                'timeBasis' => HistoryTime::basis(),
            ];
        });
    }

    /**
     * Filteroptionen (berechtigungskonform): Zonen, Operationen, Kanäle, Kategorien, Akteure im gewählten Zeitraum,
     * Server (nur admin).
     *
     * @return array<string, mixed>
     */
    public function listFilterOptions(Actor $actor, HistoryQuery $query): array
    {
        return $this->snapshot->run(function (ReadSnapshot $s) use ($actor, $query): array {
            $asOf = $query->asOf ?? $this->now();
            $range = $query->resolveRange($asOf);
            $out = [
                'asOf' => $asOf, 'range' => $range, 'timeBasis' => HistoryTime::basis(),
                'categories' => HistoryQuery::CATEGORIES, 'channels' => HistoryQuery::CHANNELS,
                'operations' => $this->operations($actor), 'zones' => [], 'actors' => [], 'servers' => [],
            ];
            if (!in_array($actor->role, ['admin', 'zoneadmin'], true)) {
                $out['categories'] = [];
                $out['channels'] = [];
                return $out;
            }

            if ($actor->isAdmin()) {
                $adm = $this->actorAccess->activeCondition($actor);
                if ($adm !== null) {
                    foreach ($this->all('SELECT z.id, z.name FROM zones z WHERE ' . $adm['sql'] . ' ORDER BY z.name, z.id', $adm['params']) as $z) {
                        $out['zones'][] = ['zoneId' => (int)$z['id'], 'zoneName' => (string)$z['name'], 'deleted' => false];
                    }
                    foreach ($this->all('SELECT h.zone_id, r.zone_name FROM zone_history_state h JOIN zone_revisions r'
                        . ' ON r.zone_id = h.zone_id AND r.revision_no = h.head_revision_no'
                        . ' WHERE h.deleted_at IS NOT NULL AND ' . $adm['sql'] . ' ORDER BY r.zone_name, h.zone_id', $adm['params']) as $z) {
                        $out['zones'][] = ['zoneId' => (int)$z['zone_id'], 'zoneName' => (string)$z['zone_name'], 'deleted' => true];
                    }
                    foreach ($this->all('SELECT s.id, s.name FROM servers s WHERE ' . $adm['sql'] . ' ORDER BY s.name, s.id', $adm['params']) as $sv) {
                        $out['servers'][] = ['serverId' => (int)$sv['id'], 'name' => (string)$sv['name'], 'nameSource' => 'current'];
                    }
                }
            } else {
                $acc = $this->zoneAccess->readableZoneCondition($actor, 'z.id');
                if ($acc !== null) {
                    foreach ($this->all('SELECT z.id, z.name FROM zones z WHERE ' . $acc['sql'] . ' ORDER BY z.name, z.id', $acc['params']) as $z) {
                        $out['zones'][] = ['zoneId' => (int)$z['id'], 'zoneName' => (string)$z['name'], 'deleted' => false];
                    }
                }
            }

            $known = [];
            $visible = $this->changeSetVisibility($actor, 'cs.id', null, null, 'all');
            if ($visible !== null) {
                $rows = $this->all(
                    'SELECT cs.actor_type, cs.actor_user_id, cs.actor_dyndns_account_id, MAX(cs.actor_label) AS actor_label'
                    . ' FROM history_change_sets cs WHERE cs.created_at >= ? AND cs.created_at <= ? AND ' . $visible['sql']
                    . ' GROUP BY cs.actor_type, cs.actor_user_id, cs.actor_dyndns_account_id'
                    . ' ORDER BY cs.actor_type, cs.actor_user_id, cs.actor_dyndns_account_id LIMIT ?',
                    array_merge([$range['from'], $range['to']], $visible['params'], [self::ACTOR_OPTIONS_LIMIT])
                );
                foreach ($rows as $r) {
                    $type = (string)$r['actor_type'];
                    $id = match ($type) {
                        'user' => (int)$r['actor_user_id'],
                        'dyndns_account' => (int)$r['actor_dyndns_account_id'],
                        default => null,
                    };
                    $out['actors'][] = ['ref' => $this->sealer->seal(self::REF_ACTOR, $actor, ['t' => $type, 'i' => $id])]
                        + $this->actorView($actor, $r);
                    $known[$type . '|' . ($id ?? '')] = true;
                }
            }
            // H3c1: Operationen und Akteure sichtbarer Publish-Läufe (Quelle prüft die Berechtigung selbst, gleiche Lesesicht);
            // ein Akteur, der bereits aus Änderungsmengen bekannt ist, bleibt mit seinem historischen Namen
            if ($this->publications !== null) {
                $out['operations'] = array_values(array_merge($out['operations'], $this->publications->operations($actor)));
                foreach ($this->publications->filterActors($actor, $range, $s) as $pa) {
                    if (isset($known[$pa['type'] . '|' . ($pa['id'] ?? '')])) {
                        continue;
                    }
                    $known[$pa['type'] . '|' . ($pa['id'] ?? '')] = true;
                    $out['actors'][] = ['ref' => $this->sealer->seal(self::REF_ACTOR, $actor, ['t' => $pa['type'], 'i' => $pa['id']])] + $pa['view'];
                }
            }
            $s->phase('options');

            return $out;
        });
    }

    /**
     * Akteursreferenz aus den Filteroptionen öffnen (für HistoryEventReadService).
     *
     * @return array{type: string, id: ?int}
     *
     * @throws InvalidArgumentException bei ungültiger Referenz
     */
    public function openActorRef(Actor $actor, string $ref): array
    {
        $d = $this->sealer->open(self::REF_ACTOR, $actor, $ref);
        $type = $d['t'] ?? null;
        $id = $d['i'] ?? null;
        if (!in_array($type, ['user', 'dyndns_account', 'system'], true) || ($type === 'system') !== ($id === null)
            || ($id !== null && (!is_int($id) || $id < 1))) {
            throw new InvalidArgumentException('Ungültige Referenz.');
        }

        return ['type' => $type, 'id' => $id];
    }

    /* ================================================================ Sichtbarkeit (Berechtigung in derselben Anweisung) */

    /**
     * Zone sichtbar: Berechtigung nach ZoneAccess, für zoneadmins zusätzlich nicht gelöscht.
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
            'sql' => '(' . $acc['sql'] . " AND NOT EXISTS (SELECT 1 FROM zone_history_state zd_read WHERE zd_read.zone_id = $column"
                . ' AND zd_read.deleted_at IS NOT NULL))',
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
     * Sichtbarkeit einer Änderungsmenge über ihre sichtbaren Bestandteile, optional eingeschränkt auf Zone, Server
     * (nur Server-Audit, admin) und Kategorie.
     *
     * @return array{sql: string, params: list<int>}|null null = keine sichtbaren Bestandteile möglich
     */
    private function changeSetVisibility(Actor $actor, string $csColumn, ?int $zoneId, ?int $serverId, string $category): ?array
    {
        $parts = [];
        if (in_array($category, ['all', 'dns'], true) && $serverId === null) {
            $v = $this->zoneVisible($actor, 'rv.zone_id');
            if ($v !== null) {
                $parts[] = [
                    'sql' => "EXISTS (SELECT 1 FROM zone_revisions rv WHERE rv.change_set_id = $csColumn"
                        . ($zoneId !== null ? ' AND rv.zone_id = ?' : '') . ' AND ' . $v['sql'] . ')',
                    'params' => array_merge($zoneId !== null ? [$zoneId] : [], $v['params']),
                ];
            }
        }
        if (in_array($category, ['all', 'audit'], true)) {
            if ($actor->isAdmin()) {
                $adm = $this->adminOnly($actor);
                if ($adm !== null) {
                    $p = [];
                    $sql = "EXISTS (SELECT 1 FROM audit_events av WHERE av.change_set_id = $csColumn";
                    if ($zoneId !== null) {
                        $sql .= ' AND av.zone_id = ?';
                        $p[] = $zoneId;
                    }
                    if ($serverId !== null) {
                        $sql .= " AND av.entity_type = 'server' AND av.entity_id = ?";
                        $p[] = $serverId;
                    }
                    $parts[] = ['sql' => $sql . ') AND ' . $adm['sql'], 'params' => array_merge($p, $adm['params'])];
                }
            } elseif ($serverId === null) {
                $v = $this->zoneVisible($actor, 'av.zone_id');
                if ($v !== null) {
                    $parts[] = [
                        'sql' => "EXISTS (SELECT 1 FROM audit_events av WHERE av.change_set_id = $csColumn AND av.entity_type = 'zone'"
                            . ($zoneId !== null ? ' AND av.zone_id = ?' : '') . ' AND ' . $v['sql'] . ')',
                        'params' => array_merge($zoneId !== null ? [$zoneId] : [], $v['params']),
                    ];
                }
            }
        }
        if ($parts === []) {
            return null;
        }

        return [
            'sql' => '(' . implode(' OR ', array_map(static fn (array $p): string => $p['sql'], $parts)) . ')',
            'params' => array_merge(...array_map(static fn (array $p): array => $p['params'], $parts)),
        ];
    }

    /**
     * Sichtbare Revisionen der Änderungsmengen (optional mit Snapshot und Vorgänger-Snapshot).
     *
     * @param list<int> $changeSetIds
     * @return list<array<string, mixed>>
     */
    private function visibleRevisions(Actor $actor, array $changeSetIds, bool $withPayload): array
    {
        $v = $this->zoneVisible($actor, 'r.zone_id');
        if ($v === null || $changeSetIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($changeSetIds), '?'));

        return $this->all(
            'SELECT r.change_set_id, r.zone_id, r.zone_name, r.revision_no, r.kind, r.content_hash, r.diff_summary,'
            . ' h.head_revision_no, h.deleted_at'
            . ($withPayload ? ', s.contract, s.payload, p.revision_no AS prev_no, p.content_hash AS prev_hash,'
                . ' ps.contract AS prev_contract, ps.payload AS prev_payload' : '')
            . ' FROM zone_revisions r LEFT JOIN zone_history_state h ON h.zone_id = r.zone_id'
            . ($withPayload ? ' JOIN zone_snapshots s ON s.content_hash = r.content_hash'
                . ' LEFT JOIN zone_revisions p ON p.zone_id = r.zone_id AND p.revision_no = r.revision_no - 1'
                . ' LEFT JOIN zone_snapshots ps ON ps.content_hash = p.content_hash' : '')
            . " WHERE r.change_set_id IN ($in) AND " . $v['sql'] . ' ORDER BY r.change_set_id, r.zone_id, r.revision_no',
            array_merge($changeSetIds, $v['params'])
        );
    }

    /**
     * Sichtbare Audit-Ereignisse: admin alle Typen, zoneadmin nur Typ zone berechtigter, nicht gelöschter Zonen (Q7).
     *
     * @param list<int> $changeSetIds
     * @return list<array<string, mixed>>
     */
    private function visibleAudits(Actor $actor, array $changeSetIds, bool $withChanges): array
    {
        if ($changeSetIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($changeSetIds), '?'));
        $cols = 'a.change_set_id, a.seq, a.entity_type, a.entity_id, a.entity_label, a.zone_id, a.action, hz.deleted_at'
            . ($withChanges ? ', a.changes' : '');
        $from = ' FROM audit_events a LEFT JOIN zone_history_state hz ON hz.zone_id = a.zone_id';
        if ($actor->isAdmin()) {
            $adm = $this->adminOnly($actor);
            if ($adm === null) {
                return [];
            }
            return $this->all("SELECT $cols$from WHERE a.change_set_id IN ($in) AND " . $adm['sql'] . ' ORDER BY a.change_set_id, a.seq',
                array_merge($changeSetIds, $adm['params']));
        }
        $v = $this->zoneVisible($actor, 'a.zone_id');
        if ($v === null) {
            return [];
        }

        return $this->all("SELECT $cols$from WHERE a.change_set_id IN ($in) AND a.entity_type = 'zone' AND " . $v['sql']
            . ' ORDER BY a.change_set_id, a.seq', array_merge($changeSetIds, $v['params']));
    }

    /**
     * Abhängigkeiten der Änderungsmenge, nur wenn beide Seiten sichtbar sind (E10); sonst vollständig ausgelassen.
     *
     * @return list<array<string, mixed>>
     */
    private function dependencies(Actor $actor, int $changeSetId): array
    {
        $a = $this->zoneVisible($actor, 'd.zone_id');
        $b = $this->zoneVisible($actor, 'd.dep_zone_id');
        if ($a === null || $b === null) {
            return [];
        }
        $rows = $this->all(
            'SELECT d.kind, d.change_set_id, d.zone_id, d.revision_no, d.record_name, d.record_type, d.record_content,'
            . ' d.dep_change_set_id, d.dep_zone_id, d.dep_revision_no, d.dep_record_name, d.dep_record_type, d.dep_record_content,'
            . ' r1.zone_name, r2.zone_name AS dep_zone_name'
            . ' FROM history_dependencies d'
            . ' JOIN zone_revisions r1 ON r1.zone_id = d.zone_id AND r1.revision_no = d.revision_no'
            . ' JOIN zone_revisions r2 ON r2.zone_id = d.dep_zone_id AND r2.revision_no = d.dep_revision_no'
            . ' WHERE (d.change_set_id = ? OR d.dep_change_set_id = ?) AND ' . $a['sql'] . ' AND ' . $b['sql'] . ' ORDER BY d.id',
            array_merge([$changeSetId, $changeSetId], $a['params'], $b['params'])
        );
        $out = [];
        foreach ($rows as $r) {
            $otherId = (int)$r['change_set_id'] === $changeSetId ? (int)$r['dep_change_set_id'] : (int)$r['change_set_id'];
            $dep = [
                'kind' => (string)$r['kind'],
                'record' => ['zoneId' => (int)$r['zone_id'], 'zoneName' => (string)$r['zone_name'], 'revisionNo' => (int)$r['revision_no'],
                    'name' => (string)$r['record_name'], 'type' => (string)$r['record_type'], 'content' => (string)$r['record_content']],
                'dependsOn' => ['zoneId' => (int)$r['dep_zone_id'], 'zoneName' => (string)$r['dep_zone_name'], 'revisionNo' => (int)$r['dep_revision_no'],
                    'name' => (string)$r['dep_record_name'], 'type' => (string)$r['dep_record_type'], 'content' => (string)$r['dep_record_content']],
                'otherChangeSetRef' => $this->changeSetRef($actor, $otherId),
            ];
            if ($actor->isAdmin()) {
                $dep['otherChangeSetId'] = $otherId;
            }
            $out[] = $dep;
        }

        return $out;
    }

    /**
     * Sichtbare Änderungsmengen derselben Korrelation (Drift, AutoPTR, Mischvorgänge); die Korrelations-ID selbst wird
     * zoneadmins nicht ausgegeben.
     *
     * @param array<string, mixed> $cs
     * @return list<array<string, mixed>>
     */
    private function related(Actor $actor, array $cs): array
    {
        if ($cs['correlation_id'] === null) {
            return [];
        }
        $visible = $this->changeSetVisibility($actor, 'cs.id', null, null, 'all');
        if ($visible === null) {
            return [];
        }
        $rows = $this->all('SELECT cs.id, cs.created_at, cs.operation FROM history_change_sets cs WHERE cs.correlation_id = ?'
            . ' AND cs.id <> ? AND ' . $visible['sql'] . ' ORDER BY cs.created_at, cs.id LIMIT ?',
            array_merge([(string)$cs['correlation_id'], (int)$cs['id']], $visible['params'], [self::RELATED_LIMIT]));
        $out = [];
        foreach ($rows as $r) {
            $rel = ['ref' => $this->changeSetRef($actor, (int)$r['id']), 'operation' => (string)$r['operation'],
                'occurredAt' => HistoryTime::normalize((string)$r['created_at']), 'relation' => 'correlation'];
            if ($actor->isAdmin()) {
                $rel['changeSetId'] = (int)$r['id'];
            }
            $out[] = $rel;
        }

        return $out;
    }

    /* ================================================================ Ausgabe (rollenbezogen, feste Felder) */

    /**
     * @param array<string, mixed>       $cs
     * @param list<array<string, mixed>> $revisions sichtbare Revisionen
     * @param list<array<string, mixed>> $audits    sichtbare Audit-Ereignisse
     * @return array<string, mixed>
     */
    private function eventRow(Actor $actor, array $cs, array $revisions, array $audits, bool $detail): array
    {
        $zones = [];
        $revOut = [];
        $names = [];
        if ($detail) {
            $ids = [];
            foreach ($revisions as $r) {
                $cur = self::snapshotOf((string)$r['content_hash'], (string)$r['contract'], (string)$r['payload']);
                $prev = $r['prev_no'] === null ? null : self::snapshotOf((string)$r['prev_hash'], (string)$r['prev_contract'], (string)$r['prev_payload']);
                $ids = array_merge($ids, self::serverIdsOf($cur), $prev === null ? [] : self::serverIdsOf($prev));
            }
            $names = $this->serverNames($ids);
        }
        foreach ($revisions as $r) {
            $zid = (int)$r['zone_id'];
            $zones[$zid] ??= ['zoneId' => $zid, 'zoneName' => (string)$r['zone_name'], 'deleted' => $r['deleted_at'] !== null];
            $rev = $this->revisionHeader($actor, $r);
            if ($detail) {
                $cur = self::snapshotOf((string)$r['content_hash'], (string)$r['contract'], (string)$r['payload']);
                $prev = $r['prev_no'] === null ? null : self::snapshotOf((string)$r['prev_hash'], (string)$r['prev_contract'], (string)$r['prev_payload']);
                $rev['predecessorRevisionNo'] = $r['prev_no'] === null ? null : (int)$r['prev_no'];
                $rev['diff'] = self::diffView(ZoneSnapshotDiff::between($prev, $cur), $names);
            }
            $revOut[] = $rev;
        }
        $auditOut = [];
        $visibleSeq = 0;
        foreach ($audits as $a) {
            if ($a['entity_type'] === 'zone') {
                $zid = (int)$a['zone_id'];
                $zones[$zid] ??= ['zoneId' => $zid, 'zoneName' => (string)$a['entity_label'], 'deleted' => $a['deleted_at'] !== null];
            }
            // seq wird über alle Ereignisse der Änderungsmenge vergeben (AuditRecorder): admin erhält den gespeicherten
            // Wert; alle anderen Rollen eine Nummerierung ausschließlich der sichtbaren Ereignisse (1..n in gespeicherter
            // Reihenfolge), damit weder Position noch Anzahl verdeckter Ereignisse erkennbar ist (E10).
            $visibleSeq++;
            $ev = ['seq' => $actor->isAdmin() ? (int)$a['seq'] : $visibleSeq, 'entityType' => (string)$a['entity_type'], 'entityId' => (int)$a['entity_id'],
                'entityLabel' => (string)$a['entity_label'], 'zoneId' => $a['zone_id'] === null ? null : (int)$a['zone_id'],
                'action' => (string)$a['action']];
            if ($detail) {
                $changes = json_decode((string)$a['changes'], true);
                $ev['changes'] = is_array($changes) ? $changes : null;
            }
            $auditOut[] = $ev;
        }
        ksort($zones);
        $categories = [];
        if ($revOut !== []) {
            $categories[] = 'dns';
        }
        if ($auditOut !== []) {
            $categories[] = 'audit';
        }

        $row = [
            'type' => 'change_set',
            'ref' => $this->changeSetRef($actor, (int)$cs['id']),
            'occurredAt' => HistoryTime::normalize((string)$cs['created_at']),
            'operation' => (string)$cs['operation'],
            'channel' => (string)$cs['channel'],
            'categories' => $categories,
            'actor' => $this->actorView($actor, $cs),
            'zones' => array_values($zones),
            'revisions' => $revOut,
            'auditEvents' => $auditOut,
        ];
        if ($actor->isAdmin()) {
            $row['changeSetId'] = (int)$cs['id'];
            $row['correlationId'] = $cs['correlation_id'] === null ? null : (string)$cs['correlation_id'];
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $r Revisionszeile
     * @return array<string, mixed>
     */
    private function revisionHeader(Actor $actor, array $r): array
    {
        $summary = $r['diff_summary'] === null ? null : json_decode((string)$r['diff_summary'], true);

        return [
            'zoneId' => (int)$r['zone_id'],
            'zoneName' => (string)$r['zone_name'],
            'revisionNo' => (int)$r['revision_no'],
            'kind' => (string)$r['kind'],
            'contentHash' => (string)$r['content_hash'],
            'isHead' => $r['head_revision_no'] !== null && (int)$r['head_revision_no'] === (int)$r['revision_no'],
            'zoneDeleted' => $r['deleted_at'] !== null,
            'diffSummary' => is_array($summary) ? $summary : null,
        ];
    }

    /**
     * @param array<string, mixed> $r Zeile mit Spalten der Änderungsmenge (CS_COLUMNS)
     * @return array<string, mixed>
     */
    private function changeSetSummary(Actor $actor, array $r): array
    {
        $out = [
            'ref' => $this->changeSetRef($actor, (int)$r['id']),
            'occurredAt' => HistoryTime::normalize((string)$r['created_at']),
            'operation' => (string)$r['operation'],
            'channel' => (string)$r['channel'],
            'actor' => $this->actorView($actor, $r),
        ];
        if ($actor->isAdmin()) {
            $out['changeSetId'] = (int)$r['id'];
        }

        return $out;
    }

    /**
     * Akteur: Name des Benutzers zum Zeitpunkt (actor_label, E10), DynDNS nur Konto-ID, System ohne Namen.
     * Benutzer-ID nur für admin.
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function actorView(Actor $actor, array $r): array
    {
        $type = (string)$r['actor_type'];
        $out = [
            'type' => $type,
            'label' => $type === 'user' && $r['actor_label'] !== null ? (string)$r['actor_label'] : null,
            'labelSource' => $type === 'user' && $r['actor_label'] !== null ? 'historical' : null,
            'dyndnsAccountId' => $type === 'dyndns_account' ? (int)$r['actor_dyndns_account_id'] : null,
        ];
        if ($actor->isAdmin()) {
            $out['userId'] = $type === 'user' ? (int)$r['actor_user_id'] : null;
        }

        return $out;
    }

    private function changeSetRef(Actor $actor, int $id): string
    {
        return $this->sealer->seal(self::REF_CHANGE_SET, $actor, ['i' => $id]);
    }

    /** Geöffnete Referenz oder null (ungültig, manipuliert, fremde Sitzung oder fremder Akteur – wie nicht vorhanden) */
    private function openChangeSetRef(Actor $actor, string $ref): ?int
    {
        try {
            $d = $this->sealer->open(self::REF_CHANGE_SET, $actor, $ref);
        } catch (InvalidArgumentException) {
            return null;
        }
        $id = $d['i'] ?? null;

        return is_int($id) && $id >= 1 ? $id : null;
    }

    /**
     * Aktuelle Servernamen (ausdrücklich aktuell, E179); nur für Server-IDs aus berechtigt gelesenen Snapshots.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function serverNames(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $out = [];
        foreach ($this->all("SELECT id, name FROM servers WHERE id IN ($in)", $ids) as $r) {
            $out[(int)$r['id']] = (string)$r['name'];
        }

        return $out;
    }

    /* ================================================================ Snapshot und Diff (rein) */

    /** Gespeicherten Snapshot prüfen (kanonisch, Hash und Vertrag wie ZoneSnapshotStore::load) */
    private static function snapshotOf(string $hash, string $contract, string $payload): ZoneStateSnapshot
    {
        $s = ZoneStateSnapshot::fromPayload($payload);
        if ($s->contentHash() !== $hash || $s->contract() !== $contract) {
            throw new RuntimeException('Gespeicherter Snapshot ' . $hash . ' ist inkonsistent');
        }

        return $s;
    }

    /** @return list<int> */
    private static function serverIdsOf(ZoneStateSnapshot $s): array
    {
        $d = $s->data();
        $ids = array_map(static fn (array $x): int => (int)$x[0], $d['servers']);
        foreach ($d['records'] as $r) {
            if ($r[4] !== null) {
                $ids[] = (int)$r[4];
            }
        }

        return $ids;
    }

    /**
     * @param array<int, string> $names
     * @return array{serverId: int, currentName: ?string, nameSource: string}
     */
    private static function server(int $id, array $names): array
    {
        return ['serverId' => $id, 'currentName' => $names[$id] ?? null, 'nameSource' => 'current'];
    }

    /**
     * @param array{0: string, 1: string, 2: string, 3: ?int, 4: ?int} $r
     * @return array<string, mixed>
     */
    private static function record(array $r): array
    {
        return ['name' => $r[0], 'type' => $r[1], 'content' => $r[2], 'ttl' => $r[3], 'serverId' => $r[4]];
    }

    /**
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private static function snapshotView(ZoneStateSnapshot $s, array $names): array
    {
        $d = $s->data();

        return [
            'contract' => $s->contract(),
            'contentHash' => $s->contentHash(),
            'zone' => $d['zone'],
            'servers' => array_map(static fn (array $x): array => self::server((int)$x[0], $names) + ['isMaster' => (int)$x[1] === 1], $d['servers']),
            'records' => array_map(static fn (array $r): array => self::record($r), $d['records']),
            'recordCount' => $s->recordCount(),
        ];
    }

    /**
     * Ausgabeform von ZoneSnapshotDiff::between() (keine eigene Paarbildung).
     *
     * @param array<string, mixed> $diff
     * @param array<int, string>   $names
     * @return array<string, mixed>
     */
    private static function diffView(array $diff, array $names): array
    {
        $zone = [];
        foreach ($diff['zone'] as $field => $v) {
            $zone[] = ['field' => (string)$field, 'old' => $v['old'], 'new' => $v['new']];
        }

        return [
            'zone' => $zone,
            'servers' => [
                'added' => array_map(static fn (array $x): array => self::server((int)$x[0], $names) + ['isMaster' => (int)$x[1] === 1], $diff['servers']['added']),
                'removed' => array_map(static fn (array $x): array => self::server((int)$x[0], $names) + ['isMaster' => (int)$x[1] === 1], $diff['servers']['removed']),
                'changed' => array_map(static fn (array $x): array => self::server((int)$x['server_id'], $names)
                    + ['oldIsMaster' => (int)$x['old'] === 1, 'newIsMaster' => (int)$x['new'] === 1], $diff['servers']['changed']),
            ],
            'records' => [
                'added' => array_map(static fn (array $r): array => self::record($r), $diff['records']['added']),
                'removed' => array_map(static fn (array $r): array => self::record($r), $diff['records']['removed']),
                'changed' => array_map(static fn (array $c): array => [
                    'name' => $c['key'][0], 'type' => $c['key'][1], 'content' => $c['key'][2],
                    'old' => ['ttl' => $c['old'][0], 'serverId' => $c['old'][1]],
                    'new' => ['ttl' => $c['new'][0], 'serverId' => $c['new'][1]],
                ], $diff['records']['changed']),
            ],
            'summary' => ZoneSnapshotDiff::summary($diff),
            'empty' => ZoneSnapshotDiff::isEmpty($diff),
        ];
    }

    /* ================================================================ Hilfen */

    /** Aktueller Zeitpunkt der Datenbank (Wanduhrzeit, in der Lesesicht) */
    private function now(): string
    {
        return HistoryTime::normalize((string)$this->pdo->query('SELECT NOW(6)')->fetchColumn());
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
    private function group(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['change_set_id']][] = $r;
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
