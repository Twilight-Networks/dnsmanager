<?php
/**
 * Datei: tests/history/h3c2_mutations.php
 * Zweck: Definitionen der H3c2-Mutationsproben MZ01–MZ45 (h3c2_mutation_test.sh). Jede Probe ändert genau eine Stelle
 *        (exakter, eindeutiger Textersatz) und muss von der angegebenen Suite erkannt werden:
 *        pure = h3c2_pure_test.php, static = h3c2_static_test.php, db:<Gruppen> = h3c2_test.php RR, h3c1:<Gruppen> = h3c1_test.php RR.
 *
 * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}> [ID, Datei, alt, neu, Suite, Beschreibung]
 */

$E = 'web/inc/app/publish/ZoneSyncEvaluator.php';
$V = 'web/inc/app/publish/SyncViewPolicy.php';
$R = 'web/inc/app/publish/ZoneSyncReadService.php';
$SV = 'web/inc/app/publish/ServerVerificationStore.php';

return [
    ['MZ01', $E, <<<'O'
        switch ($o['lastState']) {
O, <<<'N'
        switch ($o['verifiedSerial'] !== null ? 'verified' : $o['lastState']) {
N, 'pure', 'historisches verified_* statt aktueller last_*-Beobachtung'],
    ['MZ02', $E, <<<'O'
$f->matches[$sid]['candidates'] ?? []), static fn
O, <<<'N'
$f->matches[$sid]['hashMatches'] ?? []), static fn
N, 'pure', 'K ohne Serial-Prüfung (Hash-Treffer als Kandidaten)'],
    ['MZ03', $E, <<<'O'
        if ($hash !== [] && $k === []) {
O, <<<'N'
        if ($k === []) {
            return $result('T13', 'differs', 'unknown_file');
        }
        if ($hash !== [] && $k === []) {
N, 'pure', 'T13 vor T13a (B2)'],
    ['MZ04', $E, <<<'O'
        if ($f->targets === []) {
            return ['Z5'
O, <<<'N'
        if ($f->attempts === []) {
            return ['Z4', 'unverified', 'never_published'];
        }
        if ($f->targets === []) {
            return ['Z5'
N, 'pure', 'Z4 vor Z5 (B4)'],
    ['MZ05', $E, <<<'O'
        if ($f->epoch === null || $pos === 'before' || $pos === 'none') {
O, <<<'N'
        if ($pos === 'before') {
N, 'pure', 'fehlende Epoche nicht berücksichtigt (M1)'],
    ['MZ06', $E, <<<'O'
        if (!($f->runs[$sRun]['as5Marker'] ?? false) || $m === null || $check === null) {
O, <<<'N'
        if ($m === null || $check === null) {
N, 'pure', 'fehlende AS5-Laufmarke des maßgeblichen Versuchs (T13e a)'],
    ['MZ07', $E, <<<'O'
                if ($g['runKey'] === null || (int)$g['runKey'] >= $lastRegRun) {
O, <<<'N'
                if ($g['kind'] !== 'fallback_run' && ($g['runKey'] === null || (int)$g['runKey'] >= $lastRegRun)) {
N, 'pure', 'ignorierter Rückfall (fallback_run)'],
    ['MZ08', $E, <<<'O'
        if ($m !== null) {
            foreach ($gaps as $g) {
O, <<<'N'
        if ($m !== null) {
            foreach ($f->adminRefIds !== [] ? [] : $gaps as $g) {
N, 'pure', 'administrative Referenz hebt Synchronisationslücke auf'],
    ['MZ09', $E, <<<'O'
            && !($g['kind'] === 'unmirrored_observation' && $g['sameZone'] === true)));
O, <<<'N'
            && $g['sameZone'] === true && $g['kind'] !== 'unmirrored_observation'));
N, 'pure', 'historische Beobachtungen und Lücken früherer Zonen-IDs ignoriert'],
    ['MZ10', $E, <<<'O'
            && !($g['kind'] === 'unmirrored_observation' && $g['sameZone'] === true)));
O, <<<'N'
            && !($g['kind'] === 'unmirrored_observation' && $g['sameZone'] === true)
            && !($g['kind'] === 'uncertain_order' && ($ctx['refs'][(int)$g['refId']]['fileSerial'] ?? null) === null
                && ($ctx['refs'][(int)$g['refId']]['servedSerial'] ?? null) === null)));
N, 'pure', 'ungeordnete Referenzen ohne Serial-Werte ignoriert'],
    ['MZ11', $E, <<<'O'
        if ($rT !== null && $last < $rT) {
O, <<<'N'
        if (false) {
N, 'pure', 'veraltete Beobachtung (T6) ignoriert'],
    ['MZ12', $E, <<<'O'
            if ((int)$cs > $w) {
O, <<<'N'
            if (false) {
N, 'pure', 'Reaktivierung ignoriert (T4)'],
    ['MZ13', $E, <<<'O'
            if ($bad && ((int)$c['runId'] > $last
O, <<<'N'
            if (false && ((int)$c['runId'] > $last
N, 'pure', 'Cleanup-Effekt ignoriert (T7)'],
    ['MZ14', $E, <<<'O'
        if ($check === null || !$c['newSerialKnown'] || $c['newSerial'] === null || $sRun <= (int)$c['runKey']
O, <<<'N'
        return true;
        if ($check === null || !$c['newSerialKnown'] || $c['newSerial'] === null || $sRun <= (int)$c['runKey']
N, 'pure', 'unbegründete Konfliktauflösung'],
    ['MZ15', $E, <<<'O'
            if (SerialNumber::compare($serial, $v) !== SerialNumber::NEWER) {
O, <<<'N'
            if (SerialNumber::compare($serial, $v) === SerialNumber::OLDER) {
N, 'pure', 'Gleichheit bzw. undefined statt RFC-1982-newer (KR2)'],
    ['MZ16', $E, <<<'O'
        if ($check === null || !$c['newSerialKnown'] || $c['newSerial'] === null || $sRun <= (int)$c['runKey']
O, <<<'N'
        if ($check === null || $sRun <= (int)$c['runKey']
N, 'pure', 'nicht eindeutiger historischer Journal-Bezug als bekannt (B3)'],
    ['MZ17', $E, <<<'O'
            if ((int)$c['serverId'] !== $sid || $c['decision'] !== 'would_reject') {
O, <<<'N'
            if ((int)$c['serverId'] !== $sid || !in_array($c['decision'], ['would_reject', 'reject'], true)) {
N, 'pure', 'reject (enforce) wie would_reject behandelt'],
    ['MZ18', $E, <<<'O'
            if (!self::conflictResolved($c, $refs, $sa, $sRun, $check, $sid)) {
O, <<<'N'
            if (false) {
N, 'pure', 'positiver Zustand trotz Serial-Konflikt (T13c entfällt)'],
    ['MZ19', $E, <<<'O'
            if ($s !== null && $s !== $t->evidenceAttemptId) {
                return null;
            }
O, <<<'N'
N, 'pure', 'P trotz unterschiedlicher maßgeblicher Versuche'],
    ['MZ20', $E, <<<'O'
            if (!in_array($t->state, self::P_STATES, true) || $t->evidenceAttemptId === null || $t->observedAt === null) {
O, <<<'N'
            if ($t->evidenceAttemptId === null || $t->observedAt === null) {
N, 'pure', 'P trotz unbekannter Ziele'],
    ['MZ21', $E, <<<'O'
            if (!in_array($t->state, self::P_STATES, true) || $t->evidenceAttemptId === null || $t->observedAt === null) {
                return null;
            }
            if ($s !== null && $s !== $t->evidenceAttemptId) {
                return null;
            }
            $s = $t->evidenceAttemptId;
O, <<<'N'
            if ($t->registeredAttemptId === null) {
                return null;
            }
            $s = $t->evidenceAttemptId ?? $t->registeredAttemptId;
            $t = new TargetSyncResult($t->serverId, $t->serverName, $t->rule, $t->state, $t->reason, $s, $t->registeredAttemptId,
                $t->effectiveAttemptId, $t->relevantRunId, $t->observedAt ?? '9999-01-01 00:00:00.000000', $t->lastState, $t->lastMethod,
                $t->observationOrderKey, $t->observationOrderBasis, $t->hints);
N, 'pure', 'P aus einem operativen Publish-Ergebnis (registrierter Versuch ohne Nachweis)'],
    ['MZ22', $E, <<<'O'
            if (in_array($zs($aid), self::POSSIBLY_EFFECTIVE, true) || in_array($cs($aid), self::POSSIBLY_EFFECTIVE, true)
O, <<<'N'
            if ($row['zoneSync'] === 'failed' || in_array($zs($aid), self::POSSIBLY_EFFECTIVE, true) || in_array($cs($aid), self::POSSIBLY_EFFECTIVE, true)
N, 'pure', 'sicher unwirksamer Versuch entwertet P'],
    ['MZ23', $E, <<<'O'
    private const POSSIBLY_EFFECTIVE = ['ok', 'unknown', 'abandoned', 'sending'];
O, <<<'N'
    private const POSSIBLY_EFFECTIVE = ['ok', 'abandoned', 'sending'];
N, 'pure', 'möglicherweise wirksamer Versuch (Timeout) entwertet P nicht'],
    ['MZ24', $E, <<<'O'
        if ($f->currentHash === null || $f->currentHash !== $f->head['hash']) {
O, <<<'N'
        if ($f->currentHash === null) {
N, 'pure', 'Drift ignoriert (Z3)'],
    ['MZ25', $E, <<<'O'
            return ['Z11', 'unknown', 'pending_flag_only'];
O, <<<'N'
            return ['Z9', 'synced', null];
N, 'pure', 'widersprüchliches Pending-Flag als synced (Z11)'],
    ['MZ26', $E, <<<'O'
        if ($f->targets === []) {
            return ['Z5'
O, <<<'N'
        if (self::residues($f) !== []) {
            return ['Z7', 'partial', 'targets_diverge'];
        }
        if ($f->targets === []) {
            return ['Z5'
N, 'pure', 'Rückstände verändern den Zonenzustand'],
    ['MZ27', $V, <<<'O'
            if ($admin) {
                $row += ['rule'
O, <<<'N'
            if (true) {
                $row += ['rule'
N, 'pure', 'Informationsabfluss: Diagnosefelder und IDs für zoneadmin'],
    ['MZ28', $SV, <<<'O'
            . " WHERE ($sql)" . ($zoneId === null ? '' : ' AND z.id = ?') . ' ORDER BY z.id, v.zone_id, v.server_id');
O, <<<'N'
            . " WHERE (1 = 1 OR $sql)" . ($zoneId === null ? '' : ' AND z.id = ?') . ' ORDER BY z.id, v.zone_id, v.server_id');
N, 'db:SR', 'Offenlegung nicht autorisierter früherer Zonen-IDs (historische Beobachtungen ohne Berechtigung)'],
    ['MZ29', $E, <<<'O'
                && ($g['refId'] === null || ((int)$g['refId'] < (int)$check['id'] && strcmp((string)$g['at'], (string)$check['recordedAt']) <= 0));
O, <<<'N'
                && true;
N, 'pure', 'B1: verspätet gespeicherte schreibbezogene Lücke nach dem accept überwunden'],
    ['MZ30', $E, <<<'O'
            } elseif ($r['source'] === 'no_report' || ($r['source'] === 'loss' && !in_array($r['reason'], self::OBSERVATION_LOSS_REASONS, true))) {
O, <<<'N'
            } elseif ($r['source'] === 'no_report' || $r['source'] === 'loss') {
N, 'pure', 'B2: Beobachtungsverlust mit Versuchs-ID entwertet den gebundenen Abschluss'],
    ['MZ31', $E, <<<'O'
            $overcome = $g['runKey'] !== null && (int)$g['runKey'] < $sRun && $newer
O, <<<'N'
            $overcome = $g['runKey'] !== null && (int)$g['runKey'] < $sRun
N, 'pure', 'A2: Lücke ohne Neuheitsnachweis N überwunden (idempotenter accept)'],
    ['MZ32', $E, <<<'O'
        return (int)$g['runKey'] === $last && in_array($o['lastMethod'], self::MONITORING_METHODS, true) && $monitoring;
O, <<<'N'
        return (int)$g['runKey'] === $last && in_array($o['lastMethod'], self::MONITORING_METHODS, true);
N, 'pure', 'A4: gleicher Laufschlüssel ohne nachgewiesene Monitoring-Herkunft'],
    ['MZ33', $V, <<<'O'
    private static function validTarget(TargetSyncResult $t): bool
    {
O, <<<'N'
    private static function validTarget(TargetSyncResult $t): bool
    {
        return true;
N, 'pure', 'Fail-closed der Projektion ausgeschaltet'],
    ['MZ34', $V, <<<'O'
                'runRef' => $this->sealer->seal(PublishHistoryReadService::REF_RUN, $actor, ['i' => $p->runId])];
O, <<<'N'
                'runRef' => (string)$p->runId];
N, 'pure', 'Laufverweis nicht versiegelt (globale Lauf-ID für zoneadmin)'],
    ['MZ35', $R, <<<'O'
            . ' FROM zones z LEFT JOIN zone_history_state h ON h.zone_id = z.id WHERE (' . $acc['sql'] . ")$zf ORDER BY z.id", $zp) as $z) {
O, <<<'N'
            . ' FROM zones z LEFT JOIN zone_history_state h ON h.zone_id = z.id WHERE (1 = 1 OR ' . $acc['sql'] . "))$zf ORDER BY z.id", $zp) as $z) {
N, 'db:SA', 'Übersicht ohne Zonenberechtigung'],
    ['MZ36', $E, <<<'O'
        if (count($intents) !== 1 || count($checks) !== 1) {
            return null;
        }
        [$i, $c] = [$intents[0], $checks[0]];
O, <<<'N'
        if (count($intents) > 1 || count($checks) !== 1) {
            return null;
        }
        [$i, $c] = [$intents[0] ?? ['zoneId' => $f->zoneId, 'runKey' => $bRun, 'orderCertain' => 1, 'id' => 0], $checks[0]];
N, 'pure', 'A3: gebundener Abschluss ohne intent'],
    ['MZ37', $E, <<<'O'
        $ok = (int)$i['zoneId'] === $f->zoneId && (int)$i['runKey'] === $bRun && (int)$i['orderCertain'] === 1
            && (int)$c['zoneId'] === $f->zoneId && (int)$c['runKey'] === $bRun && (int)$c['orderCertain'] === 1
O, <<<'N'
        $ok = (int)$c['orderCertain'] === 1
N, 'pure', 'A3: Lauf- und Zonenbezug des agent_check nicht geprüft'],
    ['MZ38', $E, <<<'O'
            && (int)$i['id'] < (int)$c['id'] && (int)$c['id'] < $m
O, <<<'N'
            && (int)$i['id'] < (int)$c['id']
N, 'pure', 'A3: agent_check mit ID nach der Spiegelzeile M_t als Nachweis'],
    ['MZ41', $E, <<<'O'
            && strcmp((string)$c['recordedAt'], (string)$mRow['recordedAt']) <= 0;
O, <<<'N'
            ;
N, 'pure', 'A3: widersprechender Zeitpunkt des agent_check gegenüber M_t ignoriert'],
    ['MZ39', $E, <<<'O'
            || (int)$c['refId'] >= (int)$check['id']) {
O, <<<'N'
            ) {
N, 'pure', 'A3/KR: verspätet gespeicherter Konflikt nach dem auflösenden accept als aufgelöst'],
    ['MZ40', $R, <<<'O'
            if ((int)$c['run_id'] < $bounds[$id]) {
O, <<<'N'
            if ((int)$c['run_id'] < min($bounds)) {
N, 'db:SO', 'Cleanup-Grenze der Übersicht nicht je Zone (gebündelte Fakten ≠ Einzelfakten)'],
    ['MZ42', $SV, <<<'O'
 AND v.zone_id <> z.id"
            . " WHERE ($sql)" . ($zoneId === null ? '' : ' AND z.id = ?') . ' ORDER BY z.id, v.zone_id, v.server_id');
O, <<<'N'
"
            . " WHERE ($sql)" . ($zoneId === null ? '' : ' AND z.id = ?') . ' ORDER BY z.id, v.zone_id, v.server_id');
N, 'db:SR', 'R2 (Review #116): gebündelter historischer Leser liefert die aktuelle Zone zusätzlich als historische Beobachtung'],
    ['MZ43', $R, <<<'O'
            if ($acc === null || $adm === null
                || (int)
O, <<<'N'
            if ($acc === null || $adm === null || false
                && (int)
N, 'db:SA', 'R1 (Review #116): Übersicht ohne Prüfung des aktiven Kontos mit übereinstimmender Rolle'],
    ['MZ44', $R, <<<'O'
'running')), self::RUN_CHUNK) as $runningChunk) {
O, <<<'N'
'running')), PHP_INT_MAX) as $runningChunk) {
N, 'db:SK', 'J5-Lebendigkeit nicht blockweise (Parametergrenze)'],
    ['MZ45', $R, <<<'O'
        foreach (array_chunk($allRuns, self::RUN_CHUNK) as $chunk) {
O, <<<'N'
        foreach (array_chunk(array_slice($allRuns, 0, self::RUN_CHUNK), self::RUN_CHUNK) as $chunk) {
N, 'db:SK', 'Läufe jenseits des ersten Blocks gehen verloren'],
];
