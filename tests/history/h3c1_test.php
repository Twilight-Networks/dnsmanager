<?php
/**
 * Datei: tests/history/h3c1_test.php
 * Zweck: H3c1 – Faktenleser und Publish History unter REPEATABLE READ (innodb_snapshot_isolation = ON) und READ COMMITTED
 *        in einer isolierten Datenbank dnsmgr_t21_r<RUN>_h3c1{rr,rc}. Publish-Daten entstehen über den echten
 *        PublishService mit dem Ersatz-Agenten (as5_fake_agent.php: legacy/observe/enforce, kein Netzwerk, kein named);
 *        Generator und named-checkzone sind echt. Nur die Fälle zu Epoche/Laufmarken (SF08), Konfliktreferenzen (SF09),
 *        Beobachtungsvarianten (SF05/SF10) und Zeitstempel-Ties (PE01) setzen Testzeilen bzw. Werte direkt.
 *
 * Gruppen (Umgebungsvariable H3C1_ONLY=PA,PE,… beschränkt):
 *   PA  Berechtigung und Informationsabfluss der Publish History (Liste, Detail, Revisionen, Filteroptionen, Filter)
 *   PE  gemeinsame Ereignisliste Rang 0/1 (Keyset, Ties, Kategorien, laufender Lauf, J5)
 *   SF  Synchronisationsfakten (Berechtigung der Lesemethoden, aliveRuns, Reaktivierung, Drift, M_t, ungeordnete
 *       Beobachtungen, Cleanup, AS5-Epoche/Laufmarken/Rückfall (B1), historische Konfliktreferenzen (B3), Treffer (B2))
 *   SC  Lesekonsistenz (deterministische Interleavings, Sperrfreiheit, Lesesicht-Vertrag)
 *
 *   php h3c1_test.php <App-Verzeichnis> <RR|RC>
 */

require_once __DIR__ . '/h2b_lib.php';

H2b::init($argv[1] ?? '', $argv[2] ?? '', 'h3c1');
$app = H2b::$app;
define('BIND_BASE_DIR', sys_get_temp_dir() . '/dnsmgr-h3c1-bind');
foreach (['ActorAccess', 'history/HistoryRefSealer', 'history/HistoryQuery', 'history/HistoryCursor', 'history/HistoryTime',
    'history/ReadSnapshot', 'history/ZoneHistoryReadService', 'history/HistoryEventReadService', 'history/ZoneSnapshotReader',
    'publish/FenceContext', 'publish/SerialNumber', 'publish/SerialPolicy', 'publish/SerialReferenceStore', 'publish/SerialReferenceReader',
    'publish/SerialReferenceAdminService', 'publish/ServerVerificationStore', 'publish/PublishLedger', 'publish/PublishJournalReader',
    'publish/PublishHistoryReadService', 'publish/ZoneSyncReadService', 'publish/ZoneSyncFacts'] as $f) {
    require_once "$app/web/inc/app/$f.php";
}
require_once "$app/web/inc/deploy/LegacyBindPublishBackend.php";
require_once "$app/web/inc/deploy/bind_file_generator.php";
require_once __DIR__ . '/as5_fake_agent.php';
if (!defined('PASSWORD_MIN_LENGTH')) {
    define('PASSWORD_MIN_LENGTH', 12);
}
$only = array_filter(explode(',', (string)getenv('H3C1_ONLY')));
$group = static fn (string $g): bool => $only === [] || in_array($g, $only, true);
echo 'H3c1 Faktenleser und Publish History (' . H2b::$iso . '), Datenbank ' . H2b::$db . "\n";

const IP1 = '192.0.2.1';
const IP2 = '192.0.2.2';
const SECRET = 'GEHEIM-DETAIL-H3C1';
$admin = H2b::admin();
$zoneadmin = H2b::zoneadmin();
$KEY_A = HistoryRefSealer::generateKey();
$KEY_Z = HistoryRefSealer::generateKey();
$wide = new HistoryQuery('30d');
$pubQ = static fn (array $over = []): HistoryQuery => HistoryQuery::fromInput(['range' => '30d', 'category' => 'publish'] + $over, 100);

/** Services einer Sitzung (eigener Schlüssel), optional mit Haken der Lesesicht */
$svc = static function (PDO $p, string $key, ?Closure $hook = null): array {
    $sealer = new HistoryRefSealer($key);
    $snap = new ReadSnapshot($p, $hook);
    $pub = new PublishHistoryReadService($p, new ZoneAccess($p), new ActorAccess($p), $sealer, $snap);
    $zh = new ZoneHistoryReadService($p, new ZoneAccess($p), new ActorAccess($p), $sealer, $snap, $pub);
    $ev = new HistoryEventReadService($p, $sealer, $zh, [$zh, $pub], $snap);
    $sync = new ZoneSyncReadService($p, new ZoneAccess($p), new ActorAccess($p), $snap);
    return ['zh' => $zh, 'ev' => $ev, 'pub' => $pub, 'sync' => $sync, 'sealer' => $sealer];
};
$allEvents = static function (HistoryEventReadService $ev, Actor $a, HistoryQuery $q): array {
    $items = [];
    $cursor = null;
    $asOf = null;
    for ($i = 0; $i < 500; $i++) {
        $r = $ev->listEvents($a, $asOf === null ? $q : $q->withAsOf($asOf), $cursor);
        $asOf = $r['asOf'];
        array_push($items, ...$r['items']);
        if (!$r['hasMore']) {
            return $items;
        }
        $cursor = $r['nextCursor'];
    }
    $items[] = ['type' => 'error', 'ref' => 'Paginierung endet nicht'];
    return $items;
};
$keysOf = static function (mixed $v) use (&$keysOf): array {
    if (!is_array($v)) {
        return [];
    }
    $out = [];
    foreach ($v as $k => $x) {
        if (is_string($k)) {
            $out[] = $k;
        }
        $out = array_merge($out, $keysOf($x));
    }
    return array_values(array_unique($out));
};
$ok = static fn (ServiceResult $r, string $what) => $r->ok ?: throw new RuntimeException("$what fehlgeschlagen: " . json_encode($r->messages));
$publisher = static fn (PDO $p, As5FakeAgent $a): PublishService => new PublishService($p, new LegacyBindPublishBackend($p, $a), null,
    new FenceContext(H2b::FENCE_DOMAIN));
$ctxOf = static fn (ServiceResult $r): array => $r->messages[array_key_last($r->messages)]->context;
$publishZone = static function (PDO $p, As5FakeAgent $a, int $zone, ?HistoryContext $ctx = null) use ($publisher, $ctxOf): array {
    $p->exec("UPDATE zones SET changed = 1 WHERE id = $zone");
    return $ctxOf($publisher($p, $a)->publishZone($zone, 0, $ctx));
};
$lastRun = static fn (PDO $p): int => (int)H2b::one($p, 'SELECT MAX(id) FROM publish_runs');
$attemptOf = static fn (PDO $p, int $run, int $zone): array => H2b::all($p, 'SELECT * FROM zone_publish_attempts WHERE run_id = ? AND zone_id = ?', [$run, $zone])[0] ?? [];
$runIdsOf = static fn (array $items): array => array_values(array_map(static fn (array $i): int => $i['runId'],
    array_filter($items, static fn (array $i): bool => $i['type'] === 'publish_run')));
$at = static fn (array $items): array => array_values(array_map(static fn (array $i): string => $i['occurredAt'],
    array_filter($items, static fn (array $i): bool => $i['type'] === 'publish_run')));
$accessFor = static fn (PDO $p, Actor $a): ?array => (new ZoneAccess($p))->readableZoneCondition($a, 'z.id');

/**
 * Grundszenario über die echten Schreibpfade:
 *   R1 Publish Zone beta (2) legacy, Server 1
 *   R2 Publish Zone alpha (1) observe, Server 1 und 2 (conf_sync-Verifikation)
 *   R3 Publish All: alpha veröffentlicht, beta auf Server 1 vom Agenten abgelehnt (Fehlertext mit SECRET), Cleanup
 *   R4 DynDNS-Publish alpha (Akteur DynDNS-Konto 1, Kanal api)
 *   R5 Publish Zone delta (6) observe, Server 2; danach wird delta gelöscht
 * zoneadmin (22) ist nur alpha zugewiesen.
 */
$scenario = static function (PDO $p) use ($publishZone, $publisher, $lastRun, $admin, $ok): array {
    $a = new As5FakeAgent();
    $R = [];
    $r = $publishZone($p, $a, 2);
    $R[1] = $lastRun($p);
    $a->modes[IP1] = 'observe';
    $a->modes[IP2] = 'observe';
    $r2 = $publishZone($p, $a, 1);
    $R[2] = $lastRun($p);
    $helper = new As5FakeAgent();
    $helper->modes = $a->modes;
    $fail = static function (array $payload) use ($helper): array {
        if (($payload['zone_name'] ?? '') === 'beta.h2b.test') {
            return As5FakeAgent::resp(500, ['status' => 'error', 'message' => 'Testfehler ' . SECRET]);
        }
        return $helper->postJson(IP1, '/zones/zone_sync.php', '', $payload, null, 5);
    };
    $a->queue['/zones/zone_sync.php|' . IP1] = [$fail, $fail];
    $p->exec('UPDATE zones SET changed = 1 WHERE id IN (1, 2)');
    $publisher($p, $a)->publishAll($admin);
    $R[3] = $lastRun($p);
    $a->queue = [];
    $dynCtx = HistoryContext::forDyndnsAccount(1, 'publish.zone');
    $publishZone($p, $a, 1, $dynCtx);
    $R[4] = $lastRun($p);
    $publishZone($p, $a, 6);
    $R[5] = $lastRun($p);
    $ok(H2b::zones($p)->deleteZone($admin, 6), 'delta löschen');
    return ['R' => $R, 'agent' => $a, 'dynCorr' => $dynCtx->correlationId, 'first' => [$r['status'], $r2['status']]];
};

/* ================================================================ PA Berechtigung und Informationsabfluss */
if ($group('PA')) {
    T::section('PA Berechtigung Publish History');
    $p = H2b::reset(true);
    $sc = $scenario($p);
    $R = $sc['R'];
    $A = $svc($p, $KEY_A);
    $Z = $svc($p, $KEY_Z);
    $betaR3 = $attemptOf($p, $R[3], 2);
    $betaCat = PublishHistoryReadService::resultCategory($betaR3['outcome'] ?? null);
    T::ok($sc['first'] === ['published', 'published'] && in_array($betaCat, ['failed', 'partial'], true)
        && ($attemptOf($p, $R[3], 1)['outcome'] ?? null) === 'published', 'PA00', 'Szenario: R1/R2 veröffentlicht, R3 alpha veröffentlicht, beta ' . $betaCat);

    $itemsA = $allEvents($A['ev'], $admin, $pubQ());
    $itemsZ = $allEvents($Z['ev'], $zoneadmin, $pubQ());
    $byRun = [];
    foreach ($itemsA as $i) {
        $byRun[$i['runId']] = $i;
    }
    T::eq([$R[5], $R[4], $R[3], $R[2], $R[1]], $runIdsOf($itemsA), 'PA01', 'admin: alle fünf Läufe, neueste zuerst');
    $expZ = [$byRun[$R[4]]['occurredAt'], $byRun[$R[3]]['occurredAt'], $byRun[$R[2]]['occurredAt']];
    $z3 = array_values(array_filter($itemsZ, static fn (array $i): bool => $i['occurredAt'] === $byRun[$R[3]]['occurredAt']))[0] ?? [];
    T::ok($at($itemsZ) === $expZ && array_column($z3['zones'] ?? [], 'zoneName') === ['alpha.h2b.test']
        && ($z3['counts'] ?? null) === ['published' => 1, 'partial' => 0, 'failed' => 0, 'unknown' => 0]
        && array_column($byRun[$R[3]]['zones'], 'zoneName') === ['alpha.h2b.test', 'beta.h2b.test'], 'PA01b',
        'zoneadmin: nur Läufe mit sichtbarem Versuch (R2, R3, R4); Publish All nur mit alpha, Zähler nur über sichtbare Versuche');

    // PA02 exakte Schlüssel
    $rowZ = ['type', 'ref', 'occurredAt', 'operation', 'channel', 'categories', 'actor', 'zones', 'counts'];
    $rowA = array_merge($rowZ, ['runId', 'correlationId', 'status', 'result', 'fullRebuild', 'requestedZoneId', 'cleanup']);
    T::ok(array_keys($itemsZ[0]) === $rowZ && array_keys($itemsA[0]) === $rowA
        && array_keys($z3['zones'][0]) === ['zoneId', 'zoneName', 'revisionNo', 'result']
        && array_keys($byRun[$R[3]]['zones'][0]) === ['zoneId', 'zoneName', 'revisionNo', 'result', 'attemptId', 'revisionBasis', 'zoneDeleted', 'targetCount']
        && array_keys($itemsZ[0]['actor']) === ['type', 'label', 'labelSource', 'dyndnsAccountId']
        && array_keys($itemsA[0]['actor']) === ['type', 'label', 'labelSource', 'dyndnsAccountId', 'userId'], 'PA02', 'exakte Schlüssel der Laufzeile, Versuche und Akteure je Rolle');
    $detZ = $Z['pub']->getPublishRun($zoneadmin, $z3['ref']);
    $detA = $A['pub']->getPublishRun($admin, $byRun[$R[3]]['ref']);
    $tZ = $detZ['attempts'][0]['targets'][0] ?? [];
    T::ok($detZ !== null && array_keys($detZ) === array_merge($rowZ, ['attempts', 'timeBasis']) && count($detZ['attempts']) === 1
        && array_keys($detZ['attempts'][0]) === ['zoneId', 'zoneName', 'revisionNo', 'result', 'targets']
        && array_keys($tZ) === ['serverId', 'serverName', 'serverNameSource', 'state', 'reason']
        && array_keys($detA) === array_merge($rowA, ['attempts', 'historyWatermark', 'finishedAt', 'storedStatus', 'timeBasis'])
        && count($detA['attempts']) === 2, 'PA02b', 'Detail: zoneadmin nur sichtbarer Versuch mit Zustand und öffentlichem Grund; admin vollständig');
    $outZ = ['list' => $allEvents($Z['ev'], $zoneadmin, $wide), 'det' => [], 'opt' => $Z['zh']->listFilterOptions($zoneadmin, $wide)];
    foreach ($itemsZ as $i) {
        $outZ['det'][] = $Z['pub']->getPublishRun($zoneadmin, $i['ref']);
        foreach ($i['zones'] as $zz) {
            $outZ['det'][] = $Z['zh']->getRevision($zoneadmin, $zz['zoneId'], (int)$zz['revisionNo']);
        }
    }
    $forbidden = ['runId', 'attemptId', 'changeSetId', 'correlationId', 'userId', 'status', 'fullRebuild', 'cleanup', 'storedStatus',
        'historyWatermark', 'requestedZoneId', 'errorDetail', 'errorCode', 'httpStatus', 'zoneSync', 'confSync', 'l2', 'fileHash',
        'soaSerial', 'renderHash', 'outcome', 'effectiveOutcome', 'fenceCode', 'fenceDecision', 'revisionBasis', 'targetCount'];
    T::eq([], array_values(array_intersect($keysOf($outZ), $forbidden)), 'PA02c', 'zoneadmin: keine IDs, Laufstatus/-ergebnis, Agent-Felder, Fehlerdaten in Liste, Detail, Revision, Optionen');
    $text = json_encode($outZ, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $hits = [];
    foreach ([SECRET, 'Testfehler', 'beta.h2b.test', 'delta.h2b.test', 'H2BTOKEN', '$2y$', 'h2b_dynkonto', '192.0.2.99', $sc['dynCorr']] as $needle) {
        if (str_contains($text, $needle)) {
            $hits[] = $needle;
        }
    }
    T::eq([], $hits, 'PA02d', 'Suchtest zoneadmin: kein Fehlertext, keine fremde/gelöschte Zone, keine Geheimnisse, keine Korrelation');

    // PA03 Laufergebnis wegen fremder Zone
    T::ok($byRun[$R[3]]['result'] !== null && !array_key_exists('result', $z3) && !array_key_exists('status', $z3)
        && $byRun[$R[3]]['counts'][$betaCat] === 1, 'PA03', 'publish_runs.result (wegen beta) nur admin; zoneadmin sieht nur alpha mit Kategorie published');

    // PA04 Filter, kombiniert auf denselben Versuch
    $f = static fn (array $over, Actor $a, array $s) => $runIdsOf($allEvents($s['ev'], $a, $pubQ($over)));
    $fz = static fn (array $over) => $at($allEvents($Z['ev'], $zoneadmin, $pubQ($over)));
    T::eq([$R[3]], $f(['zone' => '2', 'result' => $betaCat], $admin, $A), 'PA04', 'admin: Zone beta ∧ Ergebnis ' . $betaCat . ' ⇒ R3');
    T::eq([], $f(['zone' => '1', 'result' => $betaCat], $admin, $A), 'PA04b', 'admin: Zone alpha ∧ Ergebnis ' . $betaCat . ' ⇒ kein Lauf (Kriterien auf denselben Versuch)');
    T::eq([$R[3]], $f(['server' => '1', 'result' => $betaCat], $admin, $A), 'PA04c', 'admin: Server 1 ∧ ' . $betaCat . ' ⇒ R3');
    T::eq([], $f(['server' => '2', 'result' => $betaCat], $admin, $A), 'PA04d', 'admin: Server 2 ∧ ' . $betaCat . ' ⇒ kein Lauf (Zielzeile desselben Versuchs)');
    T::ok($fz(['zone' => '2']) === [] && $fz(['result' => $betaCat]) === [] && $fz(['zone' => '1']) === $expZ
        && $fz(['server' => '2']) === $expZ && $fz(['zone' => '1', 'result' => 'published', 'server' => '1']) === $expZ, 'PA04e',
        'zoneadmin: fremde Zone und fremdes Fehlergebnis ohne Treffer; eigene Zone, Server und Kombination');
    T::ok($f(['operation' => 'publish.dyndns'], $admin, $A) === [$R[4]] && $f(['operation' => 'publish.all'], $admin, $A) === [$R[3]]
        && $f(['operation' => 'publish.zone'], $admin, $A) === [$R[5], $R[2], $R[1]] && $f(['channel' => 'api'], $admin, $A) === [$R[4]]
        && $fz(['operation' => 'publish.dyndns']) === [$byRun[$R[4]]['occurredAt']], 'PA04f', 'Operation (abgeleitet) und Kanal');
    $optA = $A['zh']->listFilterOptions($admin, $wide);
    $optZ = $Z['zh']->listFilterOptions($zoneadmin, $wide);
    $dynRef = static fn (array $opt): ?string => (array_values(array_filter($opt['actors'], static fn (array $x): bool => $x['type'] === 'dyndns_account'))[0]['ref'] ?? null);
    T::ok($dynRef($optA) !== null && $f(['actor' => $dynRef($optA)], $admin, $A) === [$R[4]] && $dynRef($optZ) !== null
        && $fz(['actor' => $dynRef($optZ)]) === [$byRun[$R[4]]['occurredAt']], 'PA04g', 'Akteursfilter mit Publish-Akteur aus den Filteroptionen');

    // PA05 DynDNS-Verknüpfung
    $r4 = $byRun[$R[4]];
    $z4 = array_values(array_filter($itemsZ, static fn (array $i): bool => $i['occurredAt'] === $r4['occurredAt']))[0] ?? [];
    T::ok($r4['operation'] === 'publish.dyndns' && $r4['channel'] === 'api' && $r4['actor']['type'] === 'dyndns_account'
        && $r4['actor']['dyndnsAccountId'] === 1 && $r4['actor']['label'] === null && $r4['correlationId'] === $sc['dynCorr']
        && ($z4['operation'] ?? null) === 'publish.dyndns' && ($z4['actor']['dyndnsAccountId'] ?? null) === 1 && !isset($z4['correlationId']),
        'PA05', 'DynDNS-Publish: Operation publish.dyndns, nur Konto-ID; Korrelation (Verknüpfung) nur admin');

    // PA06 Fehlertexte
    $betaT = array_values(array_filter($detA['attempts'], static fn (array $x): bool => $x['zoneId'] === 2))[0]['targets'][0] ?? [];
    T::ok(str_contains((string)($betaT['zoneSync']['errorDetail'] ?? ''), SECRET) && $betaT['zoneSync']['httpStatus'] === 500
        && in_array($betaT['state'], ['failed', 'rejected'], true), 'PA06', 'admin: Fehlertext, HTTP-Status und Kanaldaten im Detail');
    $alphaTA = array_values(array_filter($detA['attempts'], static fn (array $x): bool => $x['zoneId'] === 1))[0]['targets'] ?? [];
    T::ok(array_column($alphaTA, 'l2') === ['confirmed', 'confirmed'] && $tZ['state'] === 'delivered' && $tZ['reason'] === null,
        'PA06b', 'L2 (E169) für admin bestätigt; zoneadmin nur Zustand delivered');

    // PA07 gelöschte Zone
    $r5 = $byRun[$R[5]];
    T::ok($r5['zones'][0]['zoneDeleted'] === true && $A['pub']->getPublishRun($admin, $r5['ref']) !== null
        && !in_array($r5['occurredAt'], $at($itemsZ), true), 'PA07', 'gelöschte Zone: admin mit Kennzeichnung, zoneadmin nichts');

    // PA08 Entzug, deaktiviertes Konto, abweichende Rolle
    $p->exec('DELETE FROM user_zones WHERE user_id = 22');
    $gone = $allEvents($Z['ev'], $zoneadmin, $pubQ()) === [] && $Z['pub']->getPublishRun($zoneadmin, $z3['ref']) === null
        && $Z['pub']->listAttemptsForRevision($zoneadmin, 1, 1) === null;
    $p->exec('INSERT INTO user_zones (user_id, zone_id) VALUES (22, 1)');
    $fake = new Actor(22, 'h2b_zoneadmin', 'admin', '192.0.2.99');
    T::ok($gone && $allEvents($A['ev'], H2b::inactive(), $pubQ()) === [] && $allEvents($Z['ev'], $fake, $pubQ()) === []
        && $Z['pub']->getPublishRun($fake, $z3['ref']) === null, 'PA08', 'Entzug, deaktiviertes Konto und abweichende DB-Rolle: keine Daten');

    // PA09 Referenzen
    $lens = array_unique(array_map(static fn (array $i): int => strlen($i['ref']), array_merge($itemsA, $itemsZ)));
    $tampered = $z3['ref'];
    $tampered[20] = $tampered[20] === 'A' ? 'B' : 'A';
    T::ok($lens === [395] && $A['pub']->getPublishRun($admin, $z3['ref']) === null && $Z['pub']->getPublishRun($zoneadmin, $tampered) === null
        && $Z['pub']->getPublishRun($zoneadmin, $byRun[$R[1]]['ref']) === null
        && $Z['pub']->getPublishRun($zoneadmin, $Z['sealer']->seal('history_publish_run', $zoneadmin, ['i' => $R[1]])) === null,
        'PA09', 'Laufreferenzen 395 Zeichen; fremde Sitzung, Manipulation, fremder Lauf ⇒ null');

    // PA10 Revisionen mit Veröffentlichungen
    $a2 = $attemptOf($p, $R[2], 1);
    $revZ = $Z['zh']->getRevision($zoneadmin, 1, (int)$a2['revision_no']);
    $revA = $A['zh']->getRevision($admin, 1, (int)$a2['revision_no']);
    $pz = $revZ['publications'] ?? [];
    $pa = $revA['publications'] ?? [];
    $noRef = static fn (array $l): array => array_map(static function (array $x): array {
        unset($x['runRef']);
        return $x;
    }, $l);
    T::ok($a2['revision_basis'] === 'head' && count($pz) >= 1 && count($pa) === count($pz) && $pa[count($pa) - 1]['runId'] === $R[2]
        && array_keys($pz[0]) === ['runRef', 'occurredAt', 'operation', 'zoneId', 'zoneName', 'revisionNo', 'result', 'targets']
        && !isset($pz[0]['runId']) && $pa[count($pa) - 1]['attemptId'] === (int)$a2['id']
        && $Z['pub']->getPublishRun($zoneadmin, $pz[count($pz) - 1]['runRef']) !== null
        && $Z['pub']->listAttemptsForRevision($zoneadmin, 2, 1) === null
        && $noRef($A['pub']->listAttemptsForRevision($admin, 1, (int)$a2['revision_no']) ?? []) === $noRef($pa), 'PA10',
        'getRevision füllt publications (gleiche Lesesicht); Revisionsbezug Zone/Revisionsnummer; fremde Zone null');

    // PA11 Filteroptionen
    T::ok(array_values(array_intersect(PublishHistoryReadService::OPERATIONS, $optA['operations'])) === PublishHistoryReadService::OPERATIONS
        && array_values(array_intersect(PublishHistoryReadService::OPERATIONS, $optZ['operations'])) === PublishHistoryReadService::OPERATIONS
        && count($optZ['actors']) === count(array_unique(array_column($optZ['actors'], 'ref'))), 'PA11', 'Filteroptionen: Publish-Operationen, Akteure ohne Doppelung');

    // PA12 Ergebniskategorie D3: abandoned ⇒ unknown (gespeichertes outcome, keine Live-Abfrage)
    $p->prepare("UPDATE zone_publish_attempts SET outcome = 'abandoned' WHERE run_id = ?")->execute([$R[5]]);
    T::ok($f(['result' => 'unknown'], $admin, $A) === [$R[5]] && !in_array($R[5], $f(['result' => 'published'], $admin, $A), true)
        && PublishHistoryReadService::resultCategory(null) === 'unknown' && PublishHistoryReadService::resultCategory('abandoned') === 'unknown'
        && PublishHistoryReadService::resultCategory('partial') === 'partial', 'PA12', 'D3: unknown = NULL oder abandoned; Filter und Anzeige gleich');

    // PA13–PA19 (R5, Freigabe 07.12.2026): Zonen-Läufe ohne registrierten Versuch über requested_zone_id (nur admin, nur
    // reiner Zonenfilter). Die Läufe entstehen über den echten Ledger (J1 und Abschluss vor J2, wie ein Generierungsfehler).
    $runWithout = static function (int $zone) use ($p): int {
        $pl = H2b::pdo();
        $pl->query("SELECT GET_LOCK('" . PublishLedger::MAIN_LOCK . "', 0)")->fetchColumn();
        $ledger = new PublishLedger($pl);
        $run = $ledger->registerRun('zone', $zone, false, HistoryContext::system('publish.zone', 'system'));
        $ledger->finishRun($run, 'generation_failed');
        $ledger->releaseRunLock($run);
        $pl->query("SELECT RELEASE_LOCK('" . PublishLedger::MAIN_LOCK . "')")->fetchColumn();
        return $run->id;
    };
    $R7 = $runWithout(2);
    $R8 = $runWithout(1);
    $noAttempts = (int)H2b::one($p, 'SELECT COUNT(*) FROM zone_publish_attempts WHERE run_id IN (?, ?)', [$R7, $R8]);
    $allA = $allEvents($A['ev'], $admin, $pubQ());
    $r7 = array_values(array_filter($allA, static fn (array $i): bool => $i['runId'] === $R7))[0] ?? [];
    T::eq(['attempts' => 0, 'zones' => [], 'counts' => ['published' => 0, 'partial' => 0, 'failed' => 0, 'unknown' => 0], 'requestedZoneId' => 2,
        'keys' => $rowA, 'r1' => 2, 'r3' => null, 'status' => 'finished', 'result' => 'generation_failed'],
        ['attempts' => $noAttempts, 'zones' => $r7['zones'] ?? 'fehlt', 'counts' => $r7['counts'] ?? 'fehlt', 'requestedZoneId' => $r7['requestedZoneId'] ?? 'fehlt',
        'keys' => array_keys($r7), 'r1' => $byRun[$R[1]]['requestedZoneId'] ?? 'fehlt', 'r3' => array_key_exists('requestedZoneId', $byRun[$R[3]]) ? $byRun[$R[3]]['requestedZoneId'] : 'fehlt',
        'status' => $r7['status'] ?? '', 'result' => $r7['result'] ?? ''], 'PA13',
        'R5: Lauf ohne Versuch in der Admin-Liste mit requestedZoneId, leeren zones und Zählern 0; requestedZoneId auch für Läufe mit Versuchen');
    T::eq(['z2' => [$R7, $R[3], $R[1]], 'z1' => [$R8, $R[4], $R[3], $R[2]], 'z6' => [$R[5]], 'z4' => []],
        ['z2' => $f(['zone' => '2'], $admin, $A), 'z1' => $f(['zone' => '1'], $admin, $A), 'z6' => $f(['zone' => '6'], $admin, $A),
        'z4' => $f(['zone' => '4'], $admin, $A)], 'PA14', 'R5: admin-Zonenfilter trifft Läufe ohne Versuch der passenden Zone, nicht anderer Zonen');
    T::eq(['result' => [$R[3]], 'resultPub' => [$R[1]], 'server' => [$R[3], $R[1]], 'serverResult' => [$R[3]]],
        ['result' => $f(['zone' => '2', 'result' => $betaCat], $admin, $A), 'resultPub' => $f(['zone' => '2', 'result' => 'published'], $admin, $A),
        'server' => $f(['zone' => '2', 'server' => '1'], $admin, $A), 'serverResult' => $f(['zone' => '2', 'server' => '1', 'result' => $betaCat], $admin, $A)],
        'PA15', 'R5: mit Ergebnis- oder Zielserverfilter nur registrierte Versuche (Lauf ohne Versuch nie Treffer)');
    T::eq(['opZone' => [$R7, $R[1]], 'opAll' => [$R[3]], 'channelApi' => [], 'channelSystem' => [$R7, $R[1]], 'unknown' => []],
        ['opZone' => $f(['zone' => '2', 'operation' => 'publish.zone'], $admin, $A), 'opAll' => $f(['zone' => '2', 'operation' => 'publish.all'], $admin, $A),
        'channelApi' => $f(['zone' => '2', 'channel' => 'api'], $admin, $A), 'channelSystem' => $f(['zone' => '2', 'channel' => 'system'], $admin, $A),
        'unknown' => $f(['zone' => '2', 'result' => 'unknown'], $admin, $A)], 'PA16',
        'R5: Operation, Kanal und Ergebnis „Offen / Unbekannt“ unverändert (Lauf ohne Versuch hat keine Ergebniskategorie)');
    // Pfad nur für Läufe OHNE Versuch: ein Zonen-Lauf mit Versuchen trifft nie über requested_zone_id
    $p->prepare('UPDATE publish_runs SET requested_zone_id = 4 WHERE id = ?')->execute([$R[2]]);
    $viaRequested = $f(['zone' => '4'], $admin, $A);
    $p->prepare('UPDATE publish_runs SET requested_zone_id = 1 WHERE id = ?')->execute([$R[2]]);
    $paged = true;
    for ($l = 1; $l <= 3; $l++) {
        $paged = $paged && $runIdsOf($allEvents($A['ev'], $admin, HistoryQuery::fromInput(['range' => '30d', 'category' => 'publish', 'zone' => '2'], $l)))
            === [$R7, $R[3], $R[1]];
    }
    T::ok($viaRequested === [] && $paged, 'PA17', 'R5: Lauf mit Versuchen trifft nicht über requested_zone_id; Keyset mit Seitengrößen 1–3 vollständig und ohne Duplikate');
    $zl = $at($allEvents($Z['ev'], $zoneadmin, $pubQ(['zone' => '1'])));
    $zAll = $at($allEvents($Z['ev'], $zoneadmin, $pubQ()));
    $r8at = (array_values(array_filter($allA, static fn (array $i): bool => $i['runId'] === $R8))[0] ?? [])['occurredAt'] ?? 'fehlt';
    T::ok($zl === $expZ && !in_array($r8at, $zAll, true) && $fz(['zone' => '2']) === [], 'PA18', 'R5: keine zusätzliche Sichtbarkeit für zoneadmins (Lauf ohne Versuch der eigenen Zone unsichtbar)');
    $fake = new Actor(22, 'h2b_zoneadmin', 'admin', '192.0.2.99');
    T::ok($allEvents($A['ev'], H2b::inactive(), $pubQ(['zone' => '2'])) === [] && $allEvents($A['ev'], $fake, $pubQ(['zone' => '1'])) === []
        && $allEvents($Z['ev'], $fake, $pubQ(['zone' => '2'])) === [], 'PA19', 'R5: deaktiviertes Admin-Konto und abweichende DB-Rolle finden keine Läufe ohne Versuch');
}

/* ================================================================ PE gemeinsame Ereignisliste */
if ($group('PE')) {
    T::section('PE gemeinsame Ereignisliste (Rang 0 und 1)');
    $p = H2b::reset(true);
    $sc = $scenario($p);
    $R = $sc['R'];
    $A = $svc($p, $KEY_A);
    $Z = $svc($p, $KEY_Z);
    $key = static fn (array $i): string => $i['type'] === 'publish_run' ? 'r' . $i['runId'] : 'c' . $i['changeSetId'];
    $full = array_map($key, $allEvents($A['ev'], $admin, $wide));
    $okPages = true;
    for ($l = 1; $l <= 6; $l++) {
        $okPages = $okPages && array_map($key, $allEvents($A['ev'], $admin, new HistoryQuery('30d', limit: $l))) === $full;
    }
    $nRuns = count(array_filter($full, static fn (string $k): bool => $k[0] === 'r'));
    T::ok($okPages && count($full) === count(array_unique($full)) && $nRuns === 5, 'PE01', 'gemischte Liste: Seitengrößen 1–6 = ungeteilte Liste, ohne Duplikate, alle Läufe');
    // Ties: drei Läufe und die zwei ältesten Änderungsmengen mit identischem Zeitstempel; die IDs beider Quellen überschneiden
    // sich (Lauf-IDs 2–4, Änderungsmengen-IDs ab 1), die Ordnung muss also über den Rang entstehen
    $cs = array_map('intval', array_column(H2b::all($p, 'SELECT id FROM history_change_sets ORDER BY id ASC LIMIT 2'), 'id'));
    $cs = [$cs[1], $cs[0]];
    $ts = (string)H2b::one($p, 'SELECT created_at FROM history_change_sets WHERE id = ?', [$cs[0]]);
    $p->prepare('UPDATE history_change_sets SET created_at = ? WHERE id IN (?, ?)')->execute([$ts, $cs[0], $cs[1]]);
    $p->prepare('UPDATE publish_runs SET started_at = ? WHERE id IN (?, ?, ?)')->execute([$ts, $R[2], $R[3], $R[4]]);
    $exp = [];
    foreach (H2b::all($p, 'SELECT id, created_at AS ts, 0 AS k FROM history_change_sets UNION ALL SELECT id, started_at, 1 FROM publish_runs') as $r) {
        $exp[] = ['ts' => HistoryTime::normalize((string)$r['ts']), 'rank' => (int)$r['k'], 'id' => (int)$r['id']];
    }
    usort($exp, static fn (array $a, array $b): int => HistoryCursor::compareKeys($a, $b));
    $exp = array_map(static fn (array $e): string => ($e['rank'] === 1 ? 'r' : 'c') . $e['id'], $exp);
    $okTie = true;
    for ($l = 1; $l <= 6; $l++) {
        $okTie = $okTie && array_map($key, $allEvents($A['ev'], $admin, new HistoryQuery('30d', limit: $l))) === $exp;
    }
    $tiePos = array_search('c' . $cs[0], $exp, true);
    T::ok($okTie && array_slice($exp, (int)$tiePos, 5) === ['c' . $cs[0], 'c' . $cs[1], 'r' . $R[4], 'r' . $R[3], 'r' . $R[2]], 'PE01b',
        'gleiche Zeitstempel Rang 0/1 über Seitengrenzen: (ts DESC, rank ASC, id DESC), vollständig');
    $zKey = static fn (array $i): string => $i['type'] . '@' . $i['occurredAt'] . '#' . $i['operation'];
    $zItems = $allEvents($Z['ev'], $zoneadmin, $wide);
    $zPaged = true;
    for ($l = 1; $l <= 4; $l++) {
        $zPaged = $zPaged && array_map($zKey, $allEvents($Z['ev'], $zoneadmin, new HistoryQuery('30d', limit: $l))) === array_map($zKey, $zItems);
    }
    T::ok($zPaged && count(array_filter($zItems, static fn (array $i): bool => $i['type'] === 'publish_run')) === 3, 'PE01c', 'zoneadmin: gemischte Liste vollständig über Seiten');

    $cat = static fn (string $c) => array_unique(array_column($allEvents($A['ev'], $admin, new HistoryQuery('30d', category: $c)), 'type'));
    T::ok(array_values($cat('publish')) === ['publish_run'] && !in_array('publish_run', $cat('dns'), true) && !in_array('publish_run', $cat('audit'), true)
        && array_values(array_unique(array_column($allEvents($A['ev'], $admin, new HistoryQuery('30d', publishResult: 'published')), 'type'))) === ['publish_run'],
        'PE02', 'Kategorie publish nur Läufe; dns/audit ohne Läufe; Ergebnisfilter nur Läufe');
    $fp = $A['ev']->listEvents($admin, new HistoryQuery('30d', limit: 1));
    T::throws(InvalidArgumentException::class, fn () => $A['ev']->listEvents($admin, (new HistoryQuery('30d', category: 'publish', limit: 1))->withAsOf($fp['asOf']), $fp['nextCursor']),
        'PE02b', 'Cursor nach Filterwechsel (Kategorie) abgewiesen');

    // PE03 laufender Lauf (J5): eigene Verbindung hält Publish-Lock und Laufsperre
    $p2 = H2b::pdo();
    $p2->query("SELECT GET_LOCK('" . PublishLedger::MAIN_LOCK . "', 0)")->fetchColumn();
    $run = (new PublishLedger($p2))->registerRun('zone', 1, false, HistoryContext::system('publish.zone', 'system'));
    $top = $A['ev']->listEvents($admin, new HistoryQuery('1h', category: 'publish', limit: 1))['items'][0] ?? [];
    $alive1 = (new PublishJournalReader($p))->aliveRuns([$run->id, $R[3], 999999]);
    $zSees = in_array($top['occurredAt'] ?? '', $at($allEvents($Z['ev'], $zoneadmin, $pubQ())), true);
    $p2->query("SELECT RELEASE_LOCK('" . PublishLedger::MAIN_LOCK . "')")->fetchColumn();
    $topNoMain = $A['ev']->listEvents($admin, new HistoryQuery('1h', category: 'publish', limit: 1))['items'][0] ?? [];
    $p2->query('SELECT RELEASE_ALL_LOCKS()')->fetchColumn();
    $topDead = $A['ev']->listEvents($admin, new HistoryQuery('1h', category: 'publish', limit: 1))['items'][0] ?? [];
    T::ok(($top['runId'] ?? 0) === $run->id && $top['status'] === 'running' && $top['result'] === null && !$zSees
        && $alive1 === [$R[3] => false, $run->id => true, 999999 => false] && ($topNoMain['status'] ?? '') === 'unknown'
        && ($topDead['status'] ?? '') === 'unknown' && $A['pub']->getPublishRun($admin, $topDead['ref'])['storedStatus'] === 'running',
        'PE03', 'laufender Lauf: running nur mit Laufsperre UND Publish-Lock (J5), sonst unknown; aliveRuns gebündelt; zoneadmin ohne sichtbaren Versuch nichts');
    $p2 = null;
}

/* ================================================================ SF Synchronisationsfakten */
if ($group('SF')) {
    T::section('SF Synchronisationsfakten');
    $p = H2b::reset(true);
    $sc = $scenario($p);
    $R = $sc['R'];
    $A = $svc($p, $KEY_A);
    $Z = $svc($p, $KEY_Z);
    $fA = $A['sync']->getZoneSyncFacts($admin, 1);
    $fZ = $Z['sync']->getZoneSyncFacts($zoneadmin, 1);
    $del = $A['sync']->getZoneSyncFacts($admin, 6);
    T::ok($fA instanceof ZoneSyncFacts && $fZ instanceof ZoneSyncFacts && $fA->toArray() === array_replace($fZ->toArray(), ['readAt' => $fA->readAt])
        && $Z['sync']->getZoneSyncFacts($zoneadmin, 2) === null && $A['sync']->getZoneSyncFacts(H2b::inactive(), 1) === null
        && $Z['sync']->getZoneSyncFacts(new Actor(22, 'h2b_zoneadmin', 'admin', null), 1) === null
        && $del !== null && $del->deleted && $del->zone['name'] === 'delta.h2b.test' && $Z['sync']->getZoneSyncFacts($zoneadmin, 6) === null
        && $A['sync']->getZoneSyncFacts($admin, 999) === null, 'SF01', 'Fakten: berechtigt identisch für admin/zoneadmin; fremd, inaktiv, falsche Rolle, nicht vorhanden ⇒ null; gelöscht nur admin');
    $accZ = $accessFor($p, $zoneadmin);
    $accA = $accessFor($p, $admin);
    $snapOk = (new ReadSnapshot($p))->run(static fn (ReadSnapshot $s): array => [
        (new ZoneSnapshotReader($p))->readInSnapshot(2, $accZ, $s), (new ZoneSnapshotReader($p))->readInSnapshot(1, $accZ, $s)?->contentHash()]);
    T::ok((new ServerVerificationStore($p))->readForZone(2, $accZ) === [] && (new SerialReferenceStore($p))->syncRowsForZone(2, $accZ) === []
        && (new PublishJournalReader($p))->reactivationsForZone(2, $accZ) === [] && count((new ServerVerificationStore($p))->readForZone(1, $accA)) === 2
        && (new ServerVerificationStore($p))->readForZone(1, $accZ) !== []
        && (new ServerVerificationStore($p))->readHistoricForName(1, $accA) === []   // R2: eigene Beobachtungen nie als historisch
        && (new ServerVerificationStore($p))->readForZone(1, $accessFor($p, H2b::inactive())) === []
        && (new SerialReferenceStore($p))->syncRowsForZone(1, $accessFor($p, H2b::inactive())) === []
        && (new PublishJournalReader($p))->reactivationsForZone(1, $accessFor($p, H2b::inactive())) === []
        && count((new SerialReferenceStore($p))->syncRowsForZone(2, $accA)) > 0 && $snapOk[0] === null && $snapOk[1] === H2b::currentHash($p, 1),
        'SF01b', 'gekapselte Lesemethoden: Berechtigung in derselben Anweisung (fremde Zone leer), readInSnapshot = aktueller zs1-Hash');
    T::throws(InvalidArgumentException::class, fn () => (new SerialReferenceStore($p))->syncRowsForZone(1, ['sql' => '1', 'params' => ['x']]), 'SF01c', 'ungültige Berechtigungsbedingung abgewiesen');
    $cols = array_keys((new SerialReferenceStore($p))->syncRowsForZone(1, $accA)[0] ?? []);
    T::ok($cols === SerialReferenceStore::SYNC_COLUMNS && array_keys((new ServerVerificationStore($p))->readForZone(1, $accA)[0] ?? []) === ServerVerificationStore::SYNC_COLUMNS,
        'SF01d', 'feste Spalten der Lesemethoden (kein SELECT *, keine Evidenz, keine Namen der Referenzzeilen)');

    // Grundinhalt der Fakten
    $att = array_column($fA->attempts, 'id');
    $a2 = $attemptOf($p, $R[2], 1);
    T::ok($fA->zone['changed'] === 0 && $fA->head !== null && $fA->currentHash === $fA->head['hash'] && $fA->bindDirty !== null
        && array_column($fA->targets, 'serverId') === [1, 2] && $fA->inactiveAssignments === [] && count($att) === 3
        && in_array((int)$a2['id'], $att, true) && isset($fA->runs[$R[2]], $fA->runs[$R[3]], $fA->runs[$R[4]])
        && $fA->runs[$R[3]]['historyWatermark'] > 0 && $fA->runs[$R[3]]['alive'] === false && count($fA->verification) === 2,
        'SF00', 'Zone, Head, aktueller Hash, Ziele, alle Versuche der zone_id, Läufe mit Wasserstand und J5, Beobachtungen');

    // SF04 Drift (nicht erfasste Änderung)
    $p->exec("INSERT INTO records (zone_id, name, type, content, ttl) VALUES (1, 'drift', 'TXT', '\"d\"', 3600)");
    $fD = $A['sync']->getZoneSyncFacts($admin, 1);
    $driftHash = H2b::currentHash($p, 1);
    $p->exec("DELETE FROM records WHERE zone_id = 1 AND name = 'drift'");
    T::ok($fD->currentHash !== null && $fD->currentHash !== $fD->head['hash'] && $fD->currentHash === $driftHash
        && $A['sync']->getZoneSyncFacts($admin, 1)->currentHash === $fD->head['hash'], 'SF04', 'Drift: aktueller Inhalt (nicht sperrend, zs1) ≠ head_hash; nach Rücknahme gleich');

    // SF05 M_t
    $v1 = array_values(array_filter($fA->verification, static fn (array $v): bool => $v['serverId'] === 1))[0];
    $m = $v1['mirrorRefId'] === null ? null : array_values(array_filter($fA->serialRefs, static fn (array $r): bool => $r['id'] === $v1['mirrorRefId']))[0];
    T::ok($v1['lastState'] === 'verified' && $m !== null && $m['source'] === $v1['lastMethod'] && $m['runKey'] === $v1['lastRunId']
        && $m['orderCertain'] === 1 && $m['servedSerial'] === $v1['lastServedSerial'], 'SF05', 'M_t: geordnete Spiegelzeile der aktuellen Beobachtung (Quelle, Lauf, Werte)');
    $W = $lastRun($p);
    $p->query("SELECT GET_LOCK('" . PublishLedger::MAIN_LOCK . "', 0)")->fetchColumn();
    (new ServerVerificationStore($p, null, new SerialReferenceStore($p)))->recordMonitoring($W, [['zoneId' => 1, 'zoneName' => 'alpha.h2b.test',
        'serverId' => 1, 'serverName' => 'ns1.h2b.test', 'obs' => ['state' => 'verified', 'reason' => null, 'served' => $v1['lastServedSerial'],
        'fileSerial' => $v1['lastFileSerial'], 'fileHash' => $v1['lastFileHash']]]]);
    $p->query("SELECT RELEASE_LOCK('" . PublishLedger::MAIN_LOCK . "')")->fetchColumn();
    $fM = $A['sync']->getZoneSyncFacts($admin, 1);
    $vM = array_values(array_filter($fM->verification, static fn (array $v): bool => $v['serverId'] === 1))[0];
    $mM = array_values(array_filter($fM->serialRefs, static fn (array $r): bool => $r['id'] === $vM['mirrorRefId']))[0] ?? [];
    $p->exec('UPDATE zone_server_verification SET last_observed_at = NOW(6), verified_at = NOW(6), last_run_id = last_run_id + 1000 WHERE zone_id = 1 AND server_id = 1');
    $fU = $A['sync']->getZoneSyncFacts($admin, 1);
    $vU = array_values(array_filter($fU->verification, static fn (array $v): bool => $v['serverId'] === 1))[0];
    T::ok($vM['lastMethod'] === 'monitoring' && ($mM['source'] ?? '') === 'monitoring' && $mM['runKey'] === $W && $vU['mirrorRefId'] === null
        && in_array(['serverId' => 1, 'kind' => 'unmirrored_observation'], array_map(static fn (array $g): array => ['serverId' => $g['serverId'], 'kind' => $g['kind']], $fU->referenceGaps), true),
        'SF05b', 'M_t nach Monitoring; nicht gespiegelte Beobachtung nach der Epoche ⇒ mirrorRefId null und Lücke unmirrored_observation');
    $p->exec('UPDATE zone_server_verification SET last_run_id = last_run_id - 1000 WHERE zone_id = 1 AND server_id = 1');

    // SF06 ungeordnete Beobachtung ohne Werte; Verlust bleibt trotz administrativer Referenz
    $st = new SerialReferenceStore($p);
    $st->recordUncertain('monitoring', $W, null, 1, 'alpha.h2b.test', 2, 'ns2.h2b.test', ['state' => 'unknown', 'reason' => 'h3c1_test', 'served' => null, 'fileSerial' => null, 'fileHash' => null]);
    $unc = (int)H2b::one($p, 'SELECT MAX(id) FROM zone_serial_references');
    $st->recordLoss($W, null, 1, 'alpha.h2b.test', 2, 'ns2.h2b.test', 'h3c1_test');
    $loss = (int)H2b::one($p, 'SELECT MAX(id) FROM zone_serial_references');
    $adm = new SerialReferenceAdminService($p, new FenceContext(H2b::FENCE_DOMAIN));
    $s2 = (string)$v1['lastServedSerial'];
    $adm->record(1, 'alpha.h2b.test', 2, 'ns2.h2b.test', $s2, null, 'dig +norec (H3c1-Test)');
    $adm->record(1, 'alpha.h2b.test', 2, 'ns2.h2b.test', null, $s2, 'named-checkzone (H3c1-Test)');
    $fL = $A['sync']->getZoneSyncFacts($admin, 1);
    $uRow = array_values(array_filter($fL->serialRefs, static fn (array $r): bool => $r['id'] === $unc))[0] ?? [];
    $gapKinds = array_map(static fn (array $g): string => $g['kind'] . ':' . ($g['refId'] ?? '-'), array_filter($fL->referenceGaps, static fn (array $g): bool => $g['serverId'] === 2));
    T::ok(($uRow['orderCertain'] ?? 1) === 0 && $uRow['obsState'] === 'unknown' && $uRow['fileSerial'] === null && $uRow['servedSerial'] === null
        && in_array("uncertain_order:$unc", $gapKinds, true) && in_array("loss:$loss", $gapKinds, true) && count($fL->adminRefIds) === 2,
        'SF06', 'ungeordnete Beobachtung ohne Werte als Fakt und Lücke; Verlust bleibt trotz administrativer Erfassung von F und D (B1)');

    // SF07 Cleanup (nur ab dem kleinsten Beobachtungsschlüssel der zugewiesenen Server, T7)
    $a = $sc['agent'];
    $a->queue['/zones/zone_cleanup.php|' . IP2] = [As5FakeAgent::resp(500, ['status' => 'error', 'message' => 'Cleanup ' . SECRET])];
    $p->exec('UPDATE zones SET changed = 1 WHERE id = 1');
    $publisher($p, $a)->publishAll($admin);
    $R6 = $lastRun($p);
    $fC = $A['sync']->getZoneSyncFacts($admin, 1);
    $c6 = array_values(array_filter($fC->cleanup, static fn (array $c): bool => $c['runId'] === $R6 && $c['serverId'] === 2))[0] ?? [];
    $c61 = array_values(array_filter($fC->cleanup, static fn (array $c): bool => $c['runId'] === $R6 && $c['serverId'] === 1))[0] ?? [];
    $minKey = min(array_map(static fn (array $v): int => (int)$v['lastRunId'], $fC->verification));
    T::ok(in_array($c6['status'] ?? '', ['failed', 'rejected', 'unknown', 'partial'], true) && ($c61['status'] ?? '') === 'ok' && isset($fC->runs[$R6])
        && array_filter($fC->cleanup, static fn (array $c): bool => $c['runId'] < $minKey) === [] && count($fA->cleanup) >= 0,
        'SF07', 'Cleanup-Ergebnisse je zugewiesenem Server ab dem Beobachtungsschlüssel; gescheitertes Cleanup als Fakt (' . ($c6['status'] ?? '-') . ')');

    // SF03 Reaktivierung und deaktivierte Zuweisung
    $srv = H2b::all($p, 'SELECT * FROM servers WHERE id = 2')[0];
    $in = static fn (bool $active) => new ServerInput((string)$srv['name'], (string)$srv['dns_ip4'], (string)($srv['dns_ip6'] ?? ''), (string)$srv['api_ip'], '', false, $active);
    $ok(H2b::servers($p)->updateServer($admin, 2, $in(false)), 'Server 2 deaktivieren');
    $fI = $A['sync']->getZoneSyncFacts($admin, 1);
    $ok(H2b::servers($p)->updateServer($admin, 2, $in(true)), 'Server 2 reaktivieren');
    $reCs = (int)H2b::one($p, 'SELECT MAX(id) FROM history_change_sets');
    $fR = $A['sync']->getZoneSyncFacts($admin, 1);
    T::ok(array_column($fI->targets, 'serverId') === [1] && array_column($fI->inactiveAssignments, 'serverId') === [2]
        && ($fR->reactivations[2] ?? []) === [$reCs] && $reCs > $fR->runs[$R6]['historyWatermark'] && !isset($fR->reactivations[1]),
        'SF03', 'deaktivierte Zuweisung getrennt; Reaktivierung (nicht die Deaktivierung) mit Änderungsmengen-ID > Wasserstand');

    // SF10 (B2) Hash-Treffer ohne Serial-Gleichheit
    $fB = $A['sync']->getZoneSyncFacts($admin, 1);
    $lastAlpha = (int)H2b::one($p, 'SELECT MAX(id) FROM zone_publish_attempts WHERE zone_id = 1');
    $vB = array_values(array_filter($fB->verification, static fn (array $v): bool => $v['serverId'] === 1))[0];
    $cand0 = $fB->matches[1]['candidates'] ?? [];
    $p->exec('UPDATE zone_server_verification SET last_served_serial = last_served_serial + 7, last_file_serial = last_file_serial + 7,'
        . ' verified_serial = verified_serial + 7 WHERE zone_id = 1 AND server_id = 1');
    $fB2 = $A['sync']->getZoneSyncFacts($admin, 1);
    T::ok($vB['lastFileHash'] !== null && in_array($lastAlpha, $cand0, true) && in_array($lastAlpha, $fB->matches[1]['hashMatches'], true)
        && in_array($lastAlpha, $fB2->matches[1]['hashMatches'], true) && !in_array($lastAlpha, $fB2->matches[1]['candidates'], true),
        'SF10', 'B2: Hash-Treffer ohne Serial-Gleichheit als eigener Fakt (hashMatches ohne candidates)');
}

/* ================================================================ SF08/SF09 AS5-Epoche und historische Konfliktreferenzen */
if ($group('SF')) {
    T::section('SF AS5-Epoche, Laufmarken, Rückfall (B1) und Konfliktreferenzen (B3)');
    $p = H2b::reset(true);
    $sc = $scenario($p);
    $R = $sc['R'];
    $A = $svc($p, $KEY_A);
    $Z = $svc($p, $KEY_Z);
    $f0 = $A['sync']->getZoneSyncFacts($admin, 1);
    T::ok($f0->epoch !== null && $f0->epoch['runKey'] === $R[1] && $f0->runs[$R[2]]['as5Marker'] === true && $f0->runs[$R[2]]['epochPosition'] === 'after'
        && array_filter($f0->referenceGaps, static fn (array $g): bool => $g['kind'] === 'fallback_run') === [], 'SF08', 'AS5-Normalfall: Epoche am ersten Lauf, Laufmarken, keine Rückfall-Lücke');
    $p->exec("DELETE FROM zone_serial_references WHERE source IN ('epoch', 'run')");
    $p->prepare("INSERT INTO zone_serial_references (source, run_key, recorded_at) SELECT 'epoch', ?, started_at FROM publish_runs WHERE id = ?")->execute([$R[2], $R[2]]);
    $p->prepare("INSERT INTO zone_serial_references (source, run_key) VALUES ('run', ?)")->execute([$R[2]]);
    $fE = $A['sync']->getZoneSyncFacts($admin, 1);
    $fE2 = $A['sync']->getZoneSyncFacts($admin, 2);
    $fb = array_map(static fn (array $g): string => $g['serverId'] . ':' . $g['runKey'], array_filter($fE->referenceGaps, static fn (array $g): bool => $g['kind'] === 'fallback_run'));
    T::ok($fE->runs[$R[2]]['epochPosition'] === 'at' && $fE->runs[$R[2]]['as5Marker'] && $fE->runs[$R[3]]['epochPosition'] === 'after'
        && !$fE->runs[$R[3]]['as5Marker'] && $fE2->runs[$R[1]]['epochPosition'] === 'before' && !$fE2->runs[$R[1]]['as5Marker']
        && in_array("1:{$R[3]}", $fb, true) && in_array("2:{$R[3]}", $fb, true) && in_array("1:{$R[4]}", $fb, true) && !in_array("1:{$R[2]}", $fb, true),
        'SF08b', 'Versuche vor, an und nach der Epoche; fehlende Laufmarke nach der Epoche mit as2 ⇒ Rückfall-Lücke je Server');
    // SF08e (Review PR #115, R4): fehlende Epoche bei vorhandener Laufmarke – die Marke bleibt eigenständiger Fakt
    $p->exec("DELETE FROM zone_serial_references WHERE source = 'epoch'");
    $fM = $A['sync']->getZoneSyncFacts($admin, 1);
    T::eq(['epoch' => null, 'markers' => [$R[2]], 'r2' => [true, 'none'], 'r3' => [false, 'none']], ['epoch' => $fM->epoch, 'markers' => $fM->runMarkers,
        'r2' => [$fM->runs[$R[2]]['as5Marker'], $fM->runs[$R[2]]['epochPosition']], 'r3' => [$fM->runs[$R[3]]['as5Marker'], $fM->runs[$R[3]]['epochPosition']]],
        'SF08e', 'R4: fehlende Epoche ≠ fehlende Laufmarken – vorhandene AS5-Laufmarke bleibt Fakt, Lage none');
    $p->prepare("INSERT INTO zone_serial_references (source, run_key, recorded_at) SELECT 'epoch', ?, started_at FROM publish_runs WHERE id = ?")->execute([$R[2], $R[2]]);
    $p->exec("DELETE FROM zone_serial_references WHERE source = 'run'");
    $fN = $A['sync']->getZoneSyncFacts($admin, 1);
    T::ok($fN->runs[$R[2]]['epochPosition'] === 'at' && !$fN->runs[$R[2]]['as5Marker'] && $fN->runMarkers === [], 'SF08c', 'Lauf an der Epochengrenze ohne Laufmarke (Epoche aus Monitoring) erkennbar');
    $p->exec("DELETE FROM zone_serial_references WHERE source = 'epoch'");
    $fX = $A['sync']->getZoneSyncFacts($admin, 1);
    T::ok($fX->epoch === null && $fX->runs[$R[2]]['epochPosition'] === 'none' && array_filter($fX->referenceGaps, static fn (array $g): bool => in_array($g['kind'], ['fallback_run', 'unmirrored_observation'], true)) === [],
        'SF08d', 'fehlende Epoche: Lage none, keine epochenabhängigen Lücken (Auswertung in H3c2)');

    // SF09 (B3): Konflikt aus früherer Zonen-ID desselben normalisierten Namens
    $p = H2b::reset(true);
    $a = new As5FakeAgent();
    $publishZone($p, $a, 2);   // legacy: Versuch ohne agent_check (Bezugsziel der nicht bestimmbaren Konfliktzeile)
    // R3: zwei legacy-Versuche von delta (ohne agent_check) als Bezugsziele widersprüchlicher Konfliktzeilen
    $publishZone($p, $a, 6);
    $l1 = (int)H2b::one($p, 'SELECT MAX(id) FROM zone_publish_attempts WHERE zone_id = 6');
    $publishZone($p, $a, 6);
    $l2 = (int)H2b::one($p, 'SELECT MAX(id) FROM zone_publish_attempts WHERE zone_id = 6');
    $a->modes[IP1] = 'observe';
    $a->modes[IP2] = 'observe';
    $a->file[IP2 . '|delta.h2b.test'] = ['serial' => 4000000000, 'sha' => str_repeat('b', 64)];
    $a->served[IP2 . '|delta.h2b.test'] = 4000000000;   // wie AS5 W08c: gültiges would_reject stale_serial mit belegendem Vergleich
    $r6 = $publishZone($p, $a, 6);
    $att6 = (int)H2b::one($p, 'SELECT MAX(id) FROM zone_publish_attempts WHERE zone_id = 6');
    $ser6 = (int)H2b::one($p, 'SELECT soa_serial FROM zone_publish_attempts WHERE id = ?', [$att6]);
    // R2: Beobachtung der späteren Vorgängerzone nach der Epoche ohne Spiegelzeile (z. B. Rückfall) – bleibt nach der Löschung
    $p->exec('UPDATE zone_server_verification SET last_run_id = last_run_id + 1000, last_observed_at = NOW(6), verified_at = NOW(6)'
        . " WHERE zone_id = 6 AND server_id = 2 AND last_state = 'verified'");
    $ok(H2b::zones($p)->deleteZone($admin, 6), 'delta löschen');
    $ok(H2b::zones($p)->createZone($admin, H2b::newZone('Delta.h2b.test', [2], 2)), 'Delta neu');
    $z7 = (int)H2b::one($p, "SELECT id FROM zones WHERE name = 'Delta.h2b.test'");
    $p->prepare('INSERT INTO user_zones (user_id, zone_id) VALUES (22, ?)')->execute([$z7]);
    // nicht eindeutig bestimmbarer Bezug: Konfliktzeile des Namens delta mit dem Versuch einer anderen Zone (beta)
    $betaAtt = (int)H2b::one($p, 'SELECT MAX(id) FROM zone_publish_attempts WHERE zone_id = 2');
    $p->prepare("INSERT INTO zone_serial_references (source, zone_id, zone_name, server_id, server_name, run_key, attempt_id, decision, code,"
        . " file_state, file_serial, config_state, served_state, served_serial) VALUES ('agent_check', 6, 'delta.h2b.test', 1, 'ns1.h2b.test', 1, ?,"
        . " 'would_reject', 'serial_conflict', 'valid', 123, 'yes', 'served', 123)")->execute([$betaAtt]);
    $bad = (int)H2b::one($p, 'SELECT MAX(id) FROM zone_serial_references');
    // R3: widersprüchliche Bezüge innerhalb desselben normalisierten Namens (delta): Lauf-ID bzw. Zonen-ID der Referenz
    // passen nicht zum Versuch
    $ins = $p->prepare("INSERT INTO zone_serial_references (source, zone_id, zone_name, server_id, server_name, run_key, attempt_id, decision, code,"
        . " file_state, file_serial, config_state, served_state, served_serial) VALUES ('agent_check', ?, 'delta.h2b.test', 2, 'ns2.h2b.test', ?, ?,"
        . " 'would_reject', 'serial_conflict', 'valid', 77, 'yes', 'served', 77)");
    $run1 = (int)H2b::one($p, 'SELECT run_id FROM zone_publish_attempts WHERE id = ?', [$l1]);
    $run2 = (int)H2b::one($p, 'SELECT run_id FROM zone_publish_attempts WHERE id = ?', [$l2]);
    $ins->execute([6, $run1 + 999, $l1]);
    $badRun = (int)H2b::one($p, 'SELECT MAX(id) FROM zone_serial_references');
    $ins->execute([2, $run2, $l2]);
    $badZone = (int)H2b::one($p, 'SELECT MAX(id) FROM zone_serial_references');
    $A = $svc($p, $KEY_A);
    $Z = $svc($p, $KEY_Z);
    $f7 = $Z['sync']->getZoneSyncFacts($zoneadmin, $z7);
    $cf = array_values(array_filter($f7?->conflicts ?? [], static fn (array $c): bool => $c['attemptId'] === $att6))[0] ?? [];
    $cb = array_values(array_filter($f7?->conflicts ?? [], static fn (array $c): bool => $c['refId'] === $bad))[0] ?? [];
    $pick = static fn (array $c): array => array_intersect_key($c, array_flip(['decision', 'code', 'sameZone', 'zoneId', 'newSerial', 'newSerialKnown', 'fileSerial', 'serverId']));
    T::eq(['status' => 'published', 'conflict' => ['serverId' => 2, 'zoneId' => 6, 'sameZone' => false, 'decision' => 'would_reject', 'code' => 'stale_serial',
        'newSerial' => $ser6, 'newSerialKnown' => true, 'fileSerial' => 4000000000]], ['status' => $r6['status'], 'conflict' => $pick($cf)], 'SF09',
        'B3: Konflikt der früheren Zonen-ID mit neuer Serial über den Journal-Bezug, Datei- und ausgelieferter Serial');
    T::eq(['newSerial' => null, 'newSerialKnown' => false, 'foreignRows' => true], ['newSerial' => array_key_exists('newSerial', $cb) ? $cb['newSerial'] : 'fehlt',
        'newSerialKnown' => $cb['newSerialKnown'] ?? 'fehlt', 'foreignRows' => count(array_filter($f7?->serialRefs ?? [], static fn (array $r): bool => !$r['sameZone'])) >= 3],
        'SF09b', 'B3: nicht eindeutig bestimmbarer Journal-Bezug ⇒ newSerial null (keine unbegründete Auflösung); Zeilen früherer Zonen-IDs nur intern');
    $cr = static fn (int $id): array => array_intersect_key(array_values(array_filter($f7?->conflicts ?? [], static fn (array $c): bool => $c['refId'] === $id))[0] ?? [],
        array_flip(['newSerial', 'newSerialKnown', 'journalRef']));
    T::eq(['ok' => ['newSerial' => $ser6, 'newSerialKnown' => true, 'journalRef' => 'ok'],
        'missing' => ['newSerial' => null, 'newSerialKnown' => false, 'journalRef' => 'missing'],
        'run' => ['newSerial' => null, 'newSerialKnown' => false, 'journalRef' => 'contradicting'],
        'zone' => ['newSerial' => null, 'newSerialKnown' => false, 'journalRef' => 'contradicting']],
        ['ok' => $cr((int)($cf['refId'] ?? 0)), 'missing' => $cr($bad), 'run' => $cr($badRun), 'zone' => $cr($badZone)], 'SF09d',
        'R3: Journal-Bezug nur bei übereinstimmender Zonen- und Lauf-ID; fehlend bzw. widersprüchlich ⇒ newSerial null, newSerialKnown false');
    // R2: historische nicht gespiegelte Beobachtung nur als interner Namensfakt, nie als aktuelle Beobachtung
    $nv = array_values(array_filter($f7?->nameVerification ?? [], static fn (array $v): bool => $v['zoneId'] === 6 && $v['serverId'] === 2))[0] ?? [];
    $hg = array_values(array_filter($f7?->referenceGaps ?? [], static fn (array $g): bool => $g['kind'] === 'unmirrored_observation'));
    T::eq(['verification' => [], 'matches' => [], 'nameVerification' => ['zoneId' => 6, 'mirrorRefId' => null, 'sameZone' => false],
        'gaps' => [['serverId' => 2, 'zoneId' => 6, 'sameZone' => false]]],
        ['verification' => $f7?->verification, 'matches' => $f7?->matches,
        'nameVerification' => array_intersect_key($nv, array_flip(['zoneId', 'sameZone', 'mirrorRefId'])),
        'gaps' => array_map(static fn (array $g): array => array_intersect_key($g, array_flip(['serverId', 'zoneId', 'sameZone'])), $hg)], 'SF09e',
        'R2: nicht gespiegelte Beobachtung der gelöschten Vorgängerzone nach der Epoche als Namensfakt und Lücke; keine aktuelle Beobachtung der neuen Zone');
    T::ok((new ServerVerificationStore($p))->readHistoricForName($z7, $accessFor($p, H2b::inactive())) === []
        && (new ServerVerificationStore($p))->readHistoricForName(1, $accessFor($p, $zoneadmin)) === []
        && count((new ServerVerificationStore($p))->readHistoricForName($z7, $accessFor($p, $zoneadmin))) === 1
        && (new ServerVerificationStore($p))->readHistoricForName(2, $accessFor($p, $zoneadmin)) === [], 'SF09f',
        'readHistoricForName: Berechtigung auf die aktuelle Zone in derselben Anweisung; nur frühere Zonen-IDs');
    $outZ = json_encode([$allEvents($Z['ev'], $zoneadmin, $wide), $Z['zh']->listFilterOptions($zoneadmin, $wide)]);
    T::ok(!str_contains($outZ, '"zoneId":6') && !str_contains($outZ, '4000000000') && !str_contains($outZ, '"attemptId"'),
        'SF09c', 'zoneadmin-Ausgaben ohne frühere Zonen-ID, Versuche oder Konfliktwerte');
}

/* ================================================================ SC Lesekonsistenz */
if ($group('SC')) {
    T::section('SC Lesekonsistenz und Lesesicht-Vertrag');
    $p = H2b::reset(true);
    $sc = $scenario($p);
    $R = $sc['R'];
    $a = $sc['agent'];
    $A = $svc($p, $KEY_A);
    $p2 = H2b::pdo();
    $before = $A['sync']->getZoneSyncFacts($admin, 1);
    $waits = -1;
    $hookFacts = static function (string $phase) use ($p2, $a, $publishZone, &$waits): void {
        if ($phase === 'attempts') {
            $publishZone($p2, $a, 1);   // vollständiger Publish-Lauf auf einer zweiten Verbindung während der Lesesicht
            $waits = H2b::lockWaits($p2);
        }
    };
    $H = $svc($p, $KEY_A, $hookFacts);
    $mid = $H['sync']->getZoneSyncFacts($admin, 1);
    $after = $A['sync']->getZoneSyncFacts($admin, 1);
    $ids = static fn (ZoneSyncFacts $f): array => array_column($f->attempts, 'id');
    // Review PR #115, R6: Die Tabellen INNODB_TRX/INNODB_LOCKS/INNODB_LOCK_WAITS werden aus einem Zwischenspeicher gelesen,
    // der höchstens alle 0,1 s aufgefrischt wird (SC06). Die Abfrage von INNODB_LOCK_WAITS im Haken füllt ihn, solange die
    // Lesesicht offen ist; deshalb wird hier erst nach mehr als 0,1 s ohne weitere Abfrage dieser Tabellen geprüft – über
    // die Leseverbindung selbst UND über eine getrennte Beobachtungsverbindung.
    $mon = H2b::pdo();
    usleep(250000);
    $openSelf = H2b::hasOpenTrx($p);
    $openExt = (int)H2b::one($mon, 'SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = ?', [(int)H2b::one($p, 'SELECT CONNECTION_ID()')]);
    T::eq(['openSelf' => false, 'openExt' => 0, 'attempts' => true, 'targets' => true, 'refs' => true, 'verification' => true, 'runs' => true,
        'after' => true, 'waits' => 0, 'inTrx' => 0, 'locks' => 0], [
        'openSelf' => $openSelf, 'openExt' => $openExt,
        'attempts' => $ids($mid) === $ids($before),
        'targets' => array_values(array_unique(array_column($mid->attemptTargets, 'attemptId'))) === array_values(array_unique(array_column($before->attemptTargets, 'attemptId'))),
        'refs' => max(array_column($mid->serialRefs, 'id')) === max(array_column($before->serialRefs, 'id')),
        'verification' => $mid->verification === $before->verification, 'runs' => $mid->runs === $before->runs,
        'after' => count($ids($after)) === count($ids($before)) + 1, 'waits' => $waits,
        // Vertrag wie H3b HC-I12: keine offene Transaktion auf der Leseverbindung und keine von ihr gehaltene Sperre
        'inTrx' => (int)H2b::one($p, 'SELECT @@in_transaction'),
        'locks' => (int)H2b::one($p, 'SELECT COALESCE(SUM(trx_rows_locked + trx_tables_locked + trx_lock_structs), 0) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = CONNECTION_ID()'),
    ], 'SC01', 'Fakten in einer Lesesicht: nebenläufiger Publish (ohne Lock-Wait) nach dem Lesebeginn unsichtbar, danach sichtbar; danach keine Transaktion, Sperre oder InnoDB-Transaktion (selbst und fremd beobachtet)');
    $newRun = $lastRun($p);
    $hookList = static function (string $phase) use ($p2, $a, $publishZone): void {
        if ($phase === 'snapshot') {
            $publishZone($p2, $a, 1);
        }
    };
    $L = $svc($p, $KEY_A, $hookList);
    $page = $L['ev']->listEvents($admin, new HistoryQuery('1h', category: 'publish'));
    $page2 = $A['ev']->listEvents($admin, new HistoryQuery('1h', category: 'publish'));
    T::ok(($page['items'][0]['runId'] ?? 0) === $newRun && ($page2['items'][0]['runId'] ?? 0) === $lastRun($p) && $lastRun($p) > $newRun,
        'SC02', 'Ereignisliste: nach Beginn der Lesesicht committeter Lauf unsichtbar, nach erneutem Laden sichtbar');
    $ref = $page2['items'][0]['ref'];
    $hookDet = static function (string $phase) use ($p2, &$newest): void {
        if ($phase === 'publish_run') {
            $p2->prepare("UPDATE zone_publish_attempts SET outcome = 'partial' WHERE run_id = ?")->execute([$newest]);
        }
    };
    $newest = $lastRun($p);
    $D = $svc($p, $KEY_A, $hookDet);
    $det = $D['pub']->getPublishRun($admin, $ref);
    $det2 = $A['pub']->getPublishRun($admin, $ref);
    T::ok(($det['attempts'][0]['outcome'] ?? '') === 'published' && ($det2['attempts'][0]['outcome'] ?? '') === 'partial'
        && $det['zones'][0]['result'] === 'published' && $det2['zones'][0]['result'] === 'partial', 'SC03', 'Detail: Änderung nach Lesebeginn unsichtbar (Laufzeile und Versuche aus einer Lesesicht)');

    // SC04 Lesesicht-Vertrag
    T::throws(LogicException::class, fn () => $A['pub']->fetchEvents($admin, $wide, ['from' => '2000-01-01 00:00:00.000000', 'to' => '2100-01-01 00:00:00.000000'], null, null, 5, new ReadSnapshot($p)),
        'SC04', 'fetchEvents ohne aktive Lesesicht ⇒ LogicException');
    T::throws(LogicException::class, fn () => (new ReadSnapshot($p2))->run(fn (ReadSnapshot $s) => $A['pub']->publicationsForRevision($admin, 1, 1, $s)),
        'SC04b', 'Lesesicht einer fremden Verbindung ⇒ LogicException');
    T::throws(LogicException::class, fn () => (new ZoneSnapshotReader($p))->readInSnapshot(1, $accessFor($p, $admin), new ReadSnapshot($p)), 'SC04c', 'readInSnapshot ohne Lesesicht ⇒ LogicException');
    T::throws(InvalidArgumentException::class, fn () => new ZoneSyncReadService($p, new ZoneAccess($p), new ActorAccess($p), new ReadSnapshot($p2)), 'SC04d', 'Faktenleser mit Lesesicht einer anderen Verbindung abgewiesen');
    // Review PR #115, R1: Verbindungsidentität der Publish History und der Revisions-/Detailpfade
    $sealX = new HistoryRefSealer($KEY_A);
    T::throws(InvalidArgumentException::class, fn () => new PublishHistoryReadService($p, new ZoneAccess($p), new ActorAccess($p), $sealX, new ReadSnapshot($p2)),
        'SC04f', 'Publish History mit Lesesicht einer anderen Verbindung abgewiesen');
    T::throws(InvalidArgumentException::class, fn () => new PublishHistoryReadService($p, new ZoneAccess($p), new ActorAccess($p), $sealX, null, new PublishJournalReader($p2)),
        'SC04g', 'Publish History mit Journal-Leser einer anderen Verbindung abgewiesen');
    $pubOther = new PublishHistoryReadService($p2, new ZoneAccess($p2), new ActorAccess($p2), $sealX);
    T::throws(InvalidArgumentException::class, fn () => new ZoneHistoryReadService($p, new ZoneAccess($p), new ActorAccess($p), $sealX, null, $pubOther),
        'SC04h', 'Revisionspfad: Veröffentlichungsquelle einer anderen Verbindung abgewiesen');
    T::throws(InvalidArgumentException::class, fn () => new ZoneHistoryReadService($p, new ZoneAccess($p), new ActorAccess($p), $sealX, new ReadSnapshot($p2)),
        'SC04i', 'Revisionspfad: Lesesicht einer anderen Verbindung abgewiesen');
    $same = new PublishHistoryReadService($p, new ZoneAccess($p), new ActorAccess($p), $sealX, new ReadSnapshot($p), new PublishJournalReader($p));
    T::ok($same->getPublishRun($admin, $ref) !== null && is_array($same->listAttemptsForRevision($admin, 1, 1))
        && (int)H2b::one($p, 'SELECT @@in_transaction') === 0 && (int)H2b::one($p2, 'SELECT @@in_transaction') === 0, 'SC04j',
        'gleiche Verbindung: Detail- und Revisionspfad mit injizierter Lesesicht und Journal-Leser; keine offene Transaktion');
    $p->exec('START TRANSACTION');
    T::throws(LogicException::class, fn () => $A['sync']->getZoneSyncFacts($admin, 1), 'SC04e', 'Faktenleser in offener Transaktion ⇒ LogicException');
    $p->exec('ROLLBACK');
    $pF = H2b::pdo();
    $fresh = $svc($pF, $KEY_A);
    $fresh['sync']->getZoneSyncFacts($admin, 1);
    $fresh['ev']->listEvents($admin, $wide);
    $fresh['pub']->getPublishRun($admin, $ref);
    usleep(250000);   // Zwischenspeicher der INNODB_*-Tabellen (SC06)
    T::ok((int)H2b::one($p, 'SELECT @@in_transaction') === 0 && (int)$p->query("SELECT IS_FREE_LOCK('" . PublishLedger::MAIN_LOCK . "')")->fetchColumn() === 1
        && !H2b::hasOpenTrx($p) && !H2b::hasOpenTrx($pF) && (int)H2b::one($pF, 'SELECT @@in_transaction') === 0, 'SC05',
        'keine offene Transaktion, keine gehaltene Sperre, keine InnoDB-Transaktion auf der Szenario- und einer frischen Verbindung');

    // SC06 (Review PR #115, R6): minimaler, anwendungsunabhängiger Fall des Zwischenspeichers der INNODB_*-Tabellen.
    // Eine zweite Verbindung fragt INNODB_LOCK_WAITS ab, während eine Read-only-Lesesicht offen ist (Cache älter als
    // 0,1 s); innerhalb von 0,1 s nach dem COMMIT zeigt INNODB_TRX den bereits beendeten Eintrag (trx_id 0, read-only,
    // ohne Sperren) noch an, danach nicht mehr. @@in_transaction ist durchgehend 0. Dies ist das in SC01 ursprünglich
    // beobachtete Bild; es betrifft nur die Beobachtung über die Informationstabellen, nicht die Transaktion.
    $cX = H2b::pdo();
    $tX = (int)H2b::one($cX, 'SELECT CONNECTION_ID()');
    usleep(250000);
    $cX->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $cX->exec('START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT');
    $cX->query('SELECT COUNT(*) FROM zones')->fetchColumn();
    H2b::lockWaits($p2);
    $cX->exec('COMMIT');
    $inTrxX = (int)H2b::one($cX, 'SELECT @@in_transaction');
    $stale = H2b::all($mon, 'SELECT trx_id, trx_is_read_only, trx_lock_structs FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = ?', [$tX]);
    usleep(250000);
    $later = H2b::all($mon, 'SELECT trx_id FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = ?', [$tX]);
    T::eq(['inTrx' => 0, 'stale' => [['trx_id' => 0, 'trx_is_read_only' => 1, 'trx_lock_structs' => 0]], 'later' => []],
        ['inTrx' => $inTrxX, 'stale' => array_map(static fn (array $r): array => array_map('intval', $r), $stale), 'later' => $later], 'SC06',
        'R6: Zwischenspeicher der INNODB_*-Tabellen (≤ 0,1 s) zeigt die beendete Lesesicht kurzzeitig weiter an; danach kein Eintrag');
    $cX = null;
    $mon = null;
    $pF = null;
    $p2 = null;
}

T::finish('h3c1');
