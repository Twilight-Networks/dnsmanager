<?php
/**
 * Datei: inc/app/publish/ZoneSyncEvaluator.php
 * Zweck: Reiner fachlicher Evaluator des Synchronisationszustands (H3c2, docs/ARCHITECTURE_HISTORY.md Abschnitte 5o und
 *        5p): leitet aus den unveränderlichen Fakten (ZoneSyncFacts, H3c1) die Zielzustände (T1–T16 einschließlich
 *        T13a–T13e), den Zonenzustand (Z0–Z12), den nachgewiesenen Stand P, Rückstände und Hinweise ab.
 *
 * Regeln:
 * - Rein: keine Datenbank, kein Netzwerk, kein Agent, kein Dateisystem, keine Systemzeit, keine Sitzung, keine
 *   Seiteneffekte; identische Fakten ergeben identische Ergebnisse. Eingabe wird nicht verändert.
 * - First-Match: Die Reihenfolge der Prüfungen entspricht TARGET_RULES bzw. ZONE_RULES und ist fachlich verbindlich.
 * - Kein positiver Rückfall: Jeder nicht eindeutig bewertbare oder widersprüchliche Sachverhalt führt zu unknown, differs
 *   oder never_confirmed; in_sync/content_equal/behind entstehen nur über T14–T16 nach allen Prüfungen.
 * - Aktuelle Beobachtung ist ausschließlich last_* (verified_* ist historisch und wird nie gelesen, E171).
 * - Serial-Vergleiche ausschließlich über SerialNumber::compare() (RFC 1982), nie numerisch.
 * - Positive Aussagen gelten nur zum Beobachtungszeitpunkt und unter A1/A6/A7 und V1–V4 (Abschnitt 5o).
 */

require_once __DIR__ . '/SerialNumber.php';
require_once __DIR__ . '/ZoneSyncFacts.php';
require_once __DIR__ . '/ZoneSyncResult.php';

final class ZoneSyncEvaluator
{
    public const TARGET_RULES = ['T1', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'T9', 'T10', 'T11', 'T12', 'T13a', 'T13', 'T13b',
        'T13c', 'T13d', 'T13e', 'T14', 'T15', 'T16'];
    public const ZONE_RULES = ['Z0', 'Z1', 'Z2', 'Z3', 'Z5', 'Z4', 'Z6', 'Z7', 'Z8', 'Z9', 'Z10', 'Z11', 'Z12'];

    /** Kanalzustände, die möglicherweise gewirkt haben (J5: sending eines toten Laufs ⇒ unknown) */
    private const POSSIBLY_EFFECTIVE = ['ok', 'unknown', 'abandoned', 'sending'];
    /** Ablehnungscodes, die einen Versuch für t relevant machen (Fencing- bzw. Serial-Ablehnung) */
    private const RELEVANT_REJECT_CODES = ['stale_fence', 'stale_serial', 'serial_conflict', 'serial_undefined'];
    /** Verlustgründe mit reinem Beobachtungsbezug (ServerVerificationStore, MonitoringService, Spiegelung) */
    private const OBSERVATION_LOSS_REASONS = ['monitoring_not_stored', 'observation_not_stored', 'uncertain_not_stored', 'unmirrored_observation'];
    /** Quellen beobachtender Referenzzeilen */
    private const OBSERVATION_SOURCES = ['monitoring', 'conf_sync', 'cleanup'];
    /** Beobachtungsmethoden des Monitorings (5o: zone_verify ≙ monitoring; Ordnungsschlüssel = Wasserstand W) */
    private const MONITORING_METHODS = ['zone_verify', 'monitoring'];
    /** Zielzustände, die zum P-Vertrag gehören */
    private const P_STATES = ['in_sync', 'content_equal', 'behind'];

    /**
     * Bewertet eine Zone. Gelöschte Zone (nur admin erhält solche Fakten) ⇒ Z0 ohne Ziele, P und Rückstände.
     */
    public static function evaluate(ZoneSyncFacts $f): ZoneSyncResult
    {
        if ($f->deleted) {
            return new ZoneSyncResult($f->zoneId, (string)($f->zone['name'] ?? ''), true, $f->zone['deletedAt'] ?? null, 'Z0',
                'deleted', 'deleted', [], null, [], null, null, $f->readAt);
        }

        $ctx = self::context($f);
        $targets = [];
        foreach ($f->targets as $t) {
            $targets[] = self::evaluateTarget($f, $ctx, (int)$t['serverId'], (string)$t['name']);
        }
        $published = self::published($f, $ctx, $targets);
        [$rule, $state, $reason] = self::zoneState($f, $ctx, $targets, $published);

        return new ZoneSyncResult($f->zoneId, (string)$f->zone['name'], false, null, $rule, $state, $reason, $targets, $published,
            self::residues($f), (int)$f->zone['changed'], $f->bindDirty, $f->readAt);
    }

    /* ---------------------------------------------------------------------------------------------------------------- */
    /* Kontext (reine Indizes über die Fakten)                                                                           */
    /* ---------------------------------------------------------------------------------------------------------------- */

    /** @return array<string, mixed> */
    private static function context(ZoneSyncFacts $f): array
    {
        $attempts = [];
        foreach ($f->attempts as $a) {
            $attempts[(int)$a['id']] = $a;
        }
        $targetRows = [];
        foreach ($f->attemptTargets as $t) {
            $targetRows[(int)$t['attemptId']][(int)$t['serverId']] = $t;
        }
        $refs = [];
        foreach ($f->serialRefs as $r) {
            $refs[(int)$r['id']] = $r;
        }
        $verification = [];
        foreach ($f->verification as $v) {
            $verification[(int)$v['serverId']] = $v;
        }

        return ['attempts' => $attempts, 'targetRows' => $targetRows, 'refs' => $refs, 'verification' => $verification];
    }

    /** Wirksamer Kanalzustand nach J5 */
    private static function effective(ZoneSyncFacts $f, string $stored, int $runId): string
    {
        if ($stored === 'sending') {
            return ($f->runs[$runId]['alive'] ?? false) === true ? 'sending' : 'unknown';
        }

        return $stored;
    }

    /* ---------------------------------------------------------------------------------------------------------------- */
    /* Zielmatrix                                                                                                        */
    /* ---------------------------------------------------------------------------------------------------------------- */

    /** @param array<string, mixed> $ctx */
    private static function evaluateTarget(ZoneSyncFacts $f, array $ctx, int $sid, string $name): TargetSyncResult
    {
        $attempts = $ctx['attempts'];
        $rows = $ctx['targetRows'];
        $o = $ctx['verification'][$sid] ?? null;
        $basis = $o === null ? null : match ($o['lastMethod']) {
            'conf_sync' => 'publish_run',
            'cleanup' => 'cleanup_run',
            default => 'monitoring_watermark',
        };
        $registered = [];
        foreach ($rows as $aid => $byServer) {
            if (isset($byServer[$sid]) && isset($attempts[$aid])) {
                $registered[] = $aid;
            }
        }
        sort($registered);
        $aReg = $registered === [] ? null : max($registered);
        $zs = static fn (int $aid): string => self::effective($f, (string)$rows[$aid][$sid]['zoneSync'], (int)$attempts[$aid]['runId']);
        $cs = static fn (int $aid): string => self::effective($f, (string)$rows[$aid][$sid]['confSync'], (int)$attempts[$aid]['runId']);
        $relevant = [];
        $effective = [];
        foreach ($registered as $aid) {
            $row = $rows[$aid][$sid];
            if (in_array($zs($aid), self::POSSIBLY_EFFECTIVE, true)) {
                $effective[] = $aid;
            }
            if (in_array($zs($aid), self::POSSIBLY_EFFECTIVE, true) || in_array($cs($aid), self::POSSIBLY_EFFECTIVE, true)
                || ($row['zoneSync'] === 'rejected' && in_array($row['zoneErrorCode'], self::RELEVANT_REJECT_CODES, true))
                || ($row['confSync'] === 'rejected' && in_array($row['confErrorCode'], self::RELEVANT_REJECT_CODES, true))) {
                $relevant[] = $aid;
            }
        }
        $aEff = $effective === [] ? null : max($effective);
        $rT = $relevant === [] ? null : max(array_map(static fn (int $a): int => (int)$attempts[$a]['runId'], $relevant));

        $result = static fn (string $rule, string $state, ?string $reason, ?int $evidence = null, array $hints = []): TargetSyncResult =>
            new TargetSyncResult($sid, $name, $rule, $state, $reason, $evidence, $aReg, $aEff, $rT,
                $o['lastObservedAt'] ?? null, $o['lastState'] ?? null, $o['lastMethod'] ?? null,
                $o === null ? null : ($o['lastRunId'] === null ? null : (int)$o['lastRunId']), $basis, $hints);

        // T1 laufender bzw. unterbrochener Publish mit Versuch für t
        $running = array_values(array_filter($registered, static fn (int $a): bool => ($f->runs[(int)$attempts[$a]['runId']]['status'] ?? null) === 'running'));
        if ($running !== []) {
            $alive = array_filter($running, static fn (int $a): bool => ($f->runs[(int)$attempts[$a]['runId']]['alive'] ?? false) === true);
            return $result('T1', 'unknown', $alive !== [] ? 'publish_in_progress' : 'publish_interrupted');
        }
        // T2 nie registriert
        if ($registered === []) {
            return $result('T2', 'never_confirmed', 'never_published_to_target');
        }

        $refs = $ctx['refs'];
        $m = $o === null ? null : ($o['mirrorRefId'] === null ? null : (int)$o['mirrorRefId']);
        $mRow = $m === null ? null : ($refs[$m] ?? null);
        if ($m !== null && $mRow === null) {
            $m = null;   // Spiegelzeile nicht in den Fakten: kein Nachweis (fail-closed)
        }
        $last = $o === null ? null : (int)($o['lastRunId'] ?? 0);
        $gaps = array_values(array_filter($f->referenceGaps, static fn (array $g): bool => (int)$g['serverId'] === $sid
            && !($g['kind'] === 'unmirrored_observation' && $g['sameZone'] === true)));

        // T3 zeitlich relevante Referenzlücke
        if ($m !== null) {
            foreach ($gaps as $g) {
                if (!self::beforeObservation($g, $o, $mRow, $refs, $last)) {
                    return $result('T3', 'unknown', 'reference_incomplete');
                }
            }
        } else {
            $lastRegRun = (int)$attempts[$aReg]['runId'];
            foreach ($gaps as $g) {
                if ($g['runKey'] === null || (int)$g['runKey'] >= $lastRegRun) {
                    return $result('T3', 'unknown', 'reference_incomplete');
                }
            }
        }

        // T4 Reaktivierung nach dem Bezugswasserstand
        $react = $f->reactivations[$sid] ?? [];
        if ($o !== null && $o['lastRunId'] !== null && isset($f->runs[(int)$o['lastRunId']])) {
            $w = (int)$f->runs[(int)$o['lastRunId']]['historyWatermark'];
        } elseif ($o === null && $rT !== null && isset($f->runs[$rT])) {
            $w = (int)$f->runs[$rT]['historyWatermark'];
        } else {
            $w = 0;
        }
        foreach ($react as $cs) {
            if ((int)$cs > $w) {
                return $result('T4', 'unknown', 'server_reactivated');
            }
        }

        // T5 keine Beobachtung
        if ($o === null) {
            foreach ($registered as $aid) {
                $row = $rows[$aid][$sid];
                if ($row['zoneSync'] === 'ok' && in_array($row['zoneProtocol'], ['legacy', null], true)) {
                    return $result('T5', 'unknown', 'legacy_only');
                }
            }
            return $result('T5', 'unknown', 'no_observation');
        }

        // T6 veraltete Beobachtung
        if ($rT !== null && $last < $rT) {
            $onlyRejected = true;
            foreach ($relevant as $aid) {
                if ((int)$attempts[$aid]['runId'] > $last
                    && (in_array($zs($aid), self::POSSIBLY_EFFECTIVE, true) || in_array($cs($aid), self::POSSIBLY_EFFECTIVE, true))) {
                    $onlyRejected = false;
                }
            }
            return $result('T6', 'unknown', $onlyRejected ? 'stale_rejection' : 'observation_outdated');
        }

        // T7 nachgelagerter Cleanup mit möglicher Wirkung
        foreach ($f->cleanup as $c) {
            if ((int)$c['serverId'] !== $sid) {
                continue;
            }
            $st = (string)$c['status'];
            $bad = in_array($st, ['partial', 'unknown', 'abandoned'], true)
                || ($st === 'sending' && ($f->runs[(int)$c['runId']]['alive'] ?? false) !== true);
            if ($bad && ((int)$c['runId'] > $last || ((int)$c['runId'] === $last && $o['lastMethod'] === 'conf_sync'))) {
                return $result('T7', 'unknown', 'cleanup_after_observation');
            }
        }

        // T8 nicht gespiegelte Beobachtung nach der Epoche
        if ($m === null && $f->epoch !== null && strcmp((string)$o['lastObservedAt'], (string)$f->epoch['recordedAt']) > 0) {
            return $result('T8', 'unknown', 'observation_unmirrored');
        }

        // T9–T12 nach der aktuellen Beobachtung (last_*)
        switch ($o['lastState']) {
            case 'unknown':
                return $result('T9', 'unknown', 'observation_unknown:' . (string)($o['lastReason'] ?? ''));
            case 'still_served':
                return $result('T10', 'unknown', 'served_file_unknown');
            case 'absent':
                return $result('T11', 'differs', 'not_served');
            case 'serial_differs':
                return $result('T12', 'differs', 'serial_differs');
            case 'verified':
                break;
            default:
                return $result('T9', 'unknown', 'observation_unknown:' . (string)$o['lastState']);
        }

        // T13a/T13 Treffer (B2: T13a vor T13)
        $hash = array_map('intval', $f->matches[$sid]['hashMatches'] ?? []);
        $k = array_values(array_filter(array_map('intval', $f->matches[$sid]['candidates'] ?? []), static fn (int $a): bool => isset($attempts[$a])));
        if ($hash !== [] && $k === []) {
            return $result('T13a', 'unknown', 'contradicting_evidence');
        }
        $kinds = [];
        foreach ($k as $aid) {
            $a = $attempts[$aid];
            $kinds[$a['contentHash'] . '|' . $a['revisionBasis'] . '|' . ($a['revisionNo'] ?? '-')] = true;
        }
        if (count($kinds) > 1) {
            return $result('T13a', 'unknown', 'ambiguous_file_match');
        }
        if ($k === []) {
            return $result('T13', 'differs', 'unknown_file');
        }
        $s = max($k);
        $sa = $attempts[$s];
        $sRun = (int)$sa['runId'];

        // T13b maßgeblicher Versuch für t nicht möglicherweise wirksam
        if (!isset($rows[$s][$sid]) || !in_array($zs($s), self::POSSIBLY_EFFECTIVE, true)) {
            return $result('T13b', 'unknown', 'contradicting_evidence', $s);
        }

        $check = self::boundCheck($f, $refs, $s, $sRun, $sid, $m, $mRow);

        // T13c nicht aufgelöster Serial-Konflikt des Paars (D1, KR)
        foreach ($f->conflicts as $c) {
            if ((int)$c['serverId'] !== $sid || $c['decision'] !== 'would_reject') {
                continue;
            }
            if (!self::conflictResolved($c, $refs, $sa, $sRun, $check, $sid)) {
                return $result('T13c', 'unknown', 'serial_decision_conflict', $s);
            }
        }

        // T13d Nachweis vor der AS5-Epoche bzw. ohne Epoche
        $pos = $f->runs[$sRun]['epochPosition'] ?? 'none';
        if ($f->epoch === null || $pos === 'before' || $pos === 'none') {
            return $result('T13d', 'unknown', 'pre_epoch_evidence', $s);
        }

        // T13e B1-Nachweisvollständigkeit
        if (!($f->runs[$sRun]['as5Marker'] ?? false) || $m === null || $check === null) {
            return $result('T13e', 'unknown', 'reference_incomplete', $s);
        }
        $newer = self::newerProof((int)$sa['soaSerial'], $check);
        foreach ($gaps as $g) {
            if (self::observationGap($g, $refs)) {
                continue;   // Beobachtungsbezug: durch M_t überwunden (Lage vor O_t ist durch T3 gesichert)
            }
            $overcome = $g['runKey'] !== null && (int)$g['runKey'] < $sRun && $newer
                && ($g['refId'] === null || ((int)$g['refId'] < (int)$check['id'] && strcmp((string)$g['at'], (string)$check['recordedAt']) <= 0));
            if (!$overcome) {
                return $result('T13e', 'unknown', 'reference_incomplete', $s);
            }
        }

        // T14–T16 auf Basis des nachgewiesenen Versuchs
        $hints = ($rows[$s][$sid]['zoneFenceDecision'] ?? null) === 'would_reject' ? ['fence_would_reject'] : [];
        if ($s === $aEff) {
            return $result('T14', 'in_sync', null, $s, $hints);
        }
        if ($aEff !== null && $sa['renderHash'] === $attempts[$aEff]['renderHash']) {
            return $result('T15', 'content_equal', 'serial_divergent', $s, $hints);
        }

        return $result('T16', 'behind', 'older_publication', $s, $hints);
    }

    /**
     * Lücke nachweislich vor der aktuellen Beobachtung O_t (A1, A4): alle vorhandenen Ordnungsmerkmale stimmen überein.
     *
     * @param array<string, mixed>      $g
     * @param array<string, mixed>      $o
     * @param array<string, mixed>      $mRow
     * @param array<int, array<string, mixed>> $refs
     */
    private static function beforeObservation(array $g, array $o, array $mRow, array $refs, int $last): bool
    {
        if ($g['kind'] === 'fallback_run') {
            return $g['runKey'] !== null && ((int)$g['runKey'] < $last || ((int)$g['runKey'] === $last && in_array($o['lastMethod'], self::MONITORING_METHODS, true)));
        }
        if ($g['kind'] === 'unmirrored_observation') {
            return $g['runKey'] !== null && (int)$g['runKey'] < $last && $g['at'] !== null
                && strcmp((string)$g['at'], (string)$o['lastObservedAt']) < 0;
        }
        if ($g['refId'] === null || $g['runKey'] === null || $g['at'] === null) {
            return false;
        }
        if (!((int)$g['refId'] < (int)$mRow['id'] && strcmp((string)$g['at'], (string)$mRow['recordedAt']) <= 0)) {
            return false;
        }
        if ((int)$g['runKey'] < $last) {
            return true;
        }
        $r = $refs[(int)$g['refId']] ?? null;
        $monitoring = $r !== null && (($g['kind'] === 'uncertain_order' && $r['source'] === 'monitoring')
            || ($g['kind'] === 'loss' && $r['reason'] === 'monitoring_not_stored'));

        return (int)$g['runKey'] === $last && in_array($o['lastMethod'], self::MONITORING_METHODS, true) && $monitoring;
    }

    /**
     * Lückenart Beobachtungsbezug (sonst Schreibbezug).
     *
     * @param array<string, mixed>      $g
     * @param array<int, array<string, mixed>> $refs
     */
    private static function observationGap(array $g, array $refs): bool
    {
        if ($g['kind'] === 'unmirrored_observation') {
            return true;
        }
        $r = $g['refId'] === null ? null : ($refs[(int)$g['refId']] ?? null);
        if ($r === null) {
            return false;
        }
        if ($g['kind'] === 'loss') {
            return in_array($r['reason'], self::OBSERVATION_LOSS_REASONS, true);
        }
        if ($g['kind'] === 'uncertain_order') {
            return in_array($r['source'], self::OBSERVATION_SOURCES, true);
        }

        return false;
    }

    /**
     * Gebundener Abschluss des Versuchs B für t (A3, B2): genau ein intent und genau ein geordneter agent_check mit accept,
     * gleicher Lauf und gleiche Zone, vor M_t; keine no_report-Zeile und keine Verlustmarke mit Schreibbezug.
     *
     * @param array<int, array<string, mixed>> $refs
     * @param array<string, mixed>|null $mRow
     * @return array<string, mixed>|null die agent_check-Zeile oder null
     */
    private static function boundCheck(ZoneSyncFacts $f, array $refs, int $b, int $bRun, int $sid, ?int $m, ?array $mRow): ?array
    {
        if ($m === null || $mRow === null) {
            return null;
        }
        $intents = [];
        $checks = [];
        foreach ($refs as $r) {
            if ($r['attemptId'] === null || (int)$r['attemptId'] !== $b || (int)$r['serverId'] !== $sid) {
                continue;
            }
            if ($r['source'] === 'intent') {
                $intents[] = $r;
            } elseif ($r['source'] === 'agent_check') {
                $checks[] = $r;
            } elseif ($r['source'] === 'no_report' || ($r['source'] === 'loss' && !in_array($r['reason'], self::OBSERVATION_LOSS_REASONS, true))) {
                return null;
            }
        }
        if (count($intents) !== 1 || count($checks) !== 1) {
            return null;
        }
        [$i, $c] = [$intents[0], $checks[0]];
        $ok = (int)$i['zoneId'] === $f->zoneId && (int)$i['runKey'] === $bRun && (int)$i['orderCertain'] === 1
            && (int)$c['zoneId'] === $f->zoneId && (int)$c['runKey'] === $bRun && (int)$c['orderCertain'] === 1
            && $c['decision'] === 'accept' && $c['code'] === null
            && (int)$i['id'] < (int)$c['id'] && (int)$c['id'] < $m
            && strcmp((string)$c['recordedAt'], (string)$mRow['recordedAt']) <= 0;

        return $ok ? $c : null;
    }

    /**
     * Neuheitsnachweis N (A2): Rohwerte des gebundenen agent_check gegen die Serial des Versuchs nach RFC 1982;
     * missing/not_auth = nachgewiesene Abwesenheit, invalid/unreadable/unknown = nicht bestimmbar.
     *
     * @param array<string, mixed> $check
     */
    private static function newerProof(int $serial, array $check): bool
    {
        $file = match ($check['fileState']) {
            'valid' => $check['fileSerial'] !== null && SerialNumber::compare($serial, (int)$check['fileSerial']) === SerialNumber::NEWER,
            'missing' => true,
            default => false,
        };
        $served = match ($check['servedState']) {
            'served' => $check['servedSerial'] !== null && SerialNumber::compare($serial, (int)$check['servedSerial']) === SerialNumber::NEWER,
            'not_auth' => true,
            default => false,
        };

        return $file && $served;
    }

    /**
     * Konfliktauflösung KR1–KR4 relativ zum aktuellen S_t (M11, A3).
     *
     * @param array<string, mixed> $c Konfliktfakt (ZoneSyncFacts::conflicts)
     * @param array<int, array<string, mixed>> $refs
     * @param array<string, mixed> $sa Versuch S_t
     * @param array<string, mixed>|null $check gebundener agent_check von S_t
     */
    private static function conflictResolved(array $c, array $refs, array $sa, int $sRun, ?array $check, int $sid): bool
    {
        if ($check === null || !$c['newSerialKnown'] || $c['newSerial'] === null || $sRun <= (int)$c['runKey']
            || (int)$c['refId'] >= (int)$check['id']) {
            return false;
        }
        $row = $refs[(int)$c['refId']] ?? null;
        if ($row === null || (int)$row['serverId'] !== $sid) {
            return false;
        }
        $values = [(int)$c['newSerial']];
        switch ($row['fileState']) {
            case 'valid':
                if ($row['fileSerial'] === null) {
                    return false;
                }
                $values[] = (int)$row['fileSerial'];
                break;
            case 'missing':
                break;
            default:
                return false;   // nicht bestimmbar
        }
        switch ($row['servedState']) {
            case 'served':
                if ($row['servedSerial'] === null) {
                    return false;
                }
                $values[] = (int)$row['servedSerial'];
                break;
            case 'not_auth':
                break;
            default:
                return false;
        }
        $serial = (int)$sa['soaSerial'];
        if (!self::newerProof($serial, $check)) {
            return false;
        }
        foreach ($values as $v) {
            if (SerialNumber::compare($serial, $v) !== SerialNumber::NEWER) {
                return false;
            }
        }

        return true;
    }

    /* ---------------------------------------------------------------------------------------------------------------- */
    /* P, Zonenmatrix, Rückstände                                                                                        */
    /* ---------------------------------------------------------------------------------------------------------------- */

    /**
     * @param array<string, mixed> $ctx
     * @param list<TargetSyncResult> $targets
     */
    private static function published(ZoneSyncFacts $f, array $ctx, array $targets): ?PublishedState
    {
        if ($targets === []) {
            return null;
        }
        $s = null;
        $observed = null;
        foreach ($targets as $t) {
            if (!in_array($t->state, self::P_STATES, true) || $t->evidenceAttemptId === null || $t->observedAt === null) {
                return null;
            }
            if ($s !== null && $s !== $t->evidenceAttemptId) {
                return null;
            }
            $s = $t->evidenceAttemptId;
            $observed = $observed === null || strcmp($t->observedAt, $observed) < 0 ? $t->observedAt : $observed;
        }
        $a = $ctx['attempts'][$s] ?? null;
        if ($a === null) {
            return null;
        }

        return new PublishedState($s, (int)$a['runId'], (string)$a['revisionBasis'],
            $a['revisionBasis'] === 'head' && $a['revisionNo'] !== null ? (int)$a['revisionNo'] : null,
            (string)$a['contentHash'], (string)$a['renderHash'], (string)$a['fileHash'], (int)$a['soaSerial'], (string)$observed);
    }

    /**
     * @param array<string, mixed> $ctx
     * @param list<TargetSyncResult> $targets
     * @return array{0: string, 1: string, 2: ?string}
     */
    private static function zoneState(ZoneSyncFacts $f, array $ctx, array $targets, ?PublishedState $p): array
    {
        $changed = (int)$f->zone['changed'];
        $running = [];
        foreach ($f->attempts as $a) {
            $run = $f->runs[(int)$a['runId']] ?? null;
            if ($run !== null && $run['status'] === 'running') {
                $running[(int)$a['runId']] = $run;
            }
        }
        if ($running !== [] || $changed === 2) {
            $alive = array_filter($running, static fn (array $r): bool => ($r['alive'] ?? false) === true);
            return ['Z1', 'unknown', $alive !== [] ? 'publish_in_progress' : 'publish_interrupted'];
        }
        if ($f->head === null) {
            return ['Z2', 'unknown', 'no_head'];
        }
        if ($f->currentHash === null || $f->currentHash !== $f->head['hash']) {
            return ['Z3', 'unknown', 'unrecorded_change'];
        }
        if ($f->targets === []) {
            return ['Z5', 'unknown', 'no_targets'];
        }
        if ($f->attempts === []) {
            return ['Z4', 'unverified', 'never_published'];
        }
        foreach ($targets as $t) {
            if ($t->state === 'unknown' || $t->state === 'never_confirmed') {
                return ['Z6', 'unknown', $t->reason];
            }
        }
        foreach ($targets as $t) {
            if ($t->state === 'differs') {
                return ['Z7', 'partial', 'targets_diverge'];
            }
        }
        if ($p === null) {
            return ['Z7', 'partial', 'serial_divergent'];
        }
        if ($p->revisionBasis !== 'head') {
            return ['Z8', 'unknown', 'published_without_revision'];
        }
        $equal = $p->contentHash === $f->head['hash'];
        if ($equal && $changed === 0) {
            return ['Z9', 'synced', null];
        }
        if (!$equal && $changed === 1) {
            return ['Z10', 'pending_clean', 'pending'];
        }
        if ($equal) {
            return ['Z11', 'unknown', 'pending_flag_only'];
        }

        return ['Z12', 'unknown', 'head_differs_without_pending'];
    }

    /** @return list<SyncResidue> */
    private static function residues(ZoneSyncFacts $f): array
    {
        $current = array_fill_keys(array_map(static fn (array $t): int => (int)$t['serverId'], $f->targets), true);
        $inactive = [];
        foreach ($f->inactiveAssignments as $t) {
            $inactive[(int)$t['serverId']] = (string)$t['name'];
        }
        $out = [];
        $seen = [];
        foreach ($f->verification as $v) {
            $sid = (int)$v['serverId'];
            if (isset($current[$sid])) {
                continue;
            }
            $seen[$sid] = true;
            if ($v['lastState'] === 'absent') {
                continue;
            }
            $kind = isset($inactive[$sid]) ? 'residue_inactive_server' : ($v['lastState'] === 'unknown' ? 'residue_unknown' : 'residue');
            $out[$sid] = new SyncResidue($sid, (string)$v['serverName'], 'observation', $kind);
        }
        $registered = [];
        foreach ($f->attemptTargets as $t) {
            $registered[(int)$t['serverId']] = true;
        }
        foreach ($inactive as $sid => $name) {
            if (!isset($seen[$sid]) && isset($registered[$sid])) {
                $out[$sid] = new SyncResidue($sid, $name, 'current', 'residue_inactive_unobserved');
            }
        }
        ksort($out);

        return array_values($out);
    }
}
