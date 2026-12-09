<?php
/**
 * Datei: tests/history/h3c1_static_test.php
 * Zweck: H3c1 statisch – exklusive Leser, Lesepfade ohne Schreib-/Sperranweisungen, Berechtigung je Abfrage, interner
 *        Faktenleser ohne Adapter, Umfang.
 *
 *   php h3c1_static_test.php <App-Verzeichnis> [<Basis-Verzeichnis>]
 *
 * SS01 Verification Store und Serial-Referenzen werden nur von ihren gekapselten Lesern gelesen (E87/E178)
 * SS02 kein SELECT * in den neuen Dateien und Lesemethoden · SS03 Lesepfade ohne Schreib-, Sperr- oder DDL-Anweisungen
 * SS04 jede Datenabfrage der neuen Services mit Berechtigung · SS05 jede öffentliche Lesemethode in einer Lesesicht bzw.
 * mit assertActiveOn als erster Anweisung · SS06 Faktenleser und Fakten nicht aus Adaptern, Seiten, API oder Skripten
 * (H3e, freigegeben 09.12.2026: der Web-Adapter web/inc/web/zone_sync_view.php darf den Lesedienst ZoneSyncReadService
 * mit seinen öffentlichen Projektionspfaden verwenden; Fakten und getZoneSyncFacts() bleiben auch dort verboten)
 * · SS07 readInSnapshot mit denselben Spalten wie lockAndRead · SS08 feste Spalten der Lesemethoden · SS09 Evaluator und
 * SyncViewPolicy nur als eigene Dateien (H3c2, freigegeben 07.12.2026), keine Zustandsableitung in den H3c1-Lesepfaden
 * · SS10 Wächter „gelöschte Zone“ der Publish History
 * · SS11 (nur mit Basis-Verzeichnis = Stand vor H3c1) Umfang: genau die freigegebenen Dateien unter web/, nichts unter
 *   agent/, sql/, scripts/; lockAndRead, Serial-Auswahl und Schreibpfade der Stores unverändert
 */

require_once __DIR__ . '/lib.php';
[$app, $base] = [rtrim($argv[1] ?? '', '/'), rtrim($argv[2] ?? '', '/')];
if (!is_dir("$app/web/inc/app/publish") || ($base !== '' && !is_dir("$base/web"))) {
    fwrite(STDERR, "Aufruf: php h3c1_static_test.php <App-Verzeichnis> [<Basis-Verzeichnis>]\n");
    exit(2);
}
$P = "$app/web/inc/app/publish";
$H = "$app/web/inc/app/history";
$read = static fn (string $f): string => (string)file_get_contents($f);

/** @return array<string, string> Methodenname => Rumpf (Einrückung 4, Klassenmethoden) */
function methods(string $src): array
{
    preg_match_all('/\n    (?:public|private|protected) (?:static )?function (\w+)\(.*?\n    \}\n/s', $src, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as [$body, $name]) {
        $out[$name] = $body;
    }
    return $out;
}

$newFiles = ["$P/PublishHistoryReadService.php", "$P/ZoneSyncReadService.php", "$P/ZoneSyncFacts.php", "$H/PublicationHistorySource.php"];
$storeMethods = [
    ["$P/ServerVerificationStore.php", 'readForZone'], ["$P/ServerVerificationStore.php", 'readHistoricForName'], ["$P/SerialReferenceStore.php", 'syncRowsForZone'],
    ["$P/PublishJournalReader.php", 'aliveRuns'], ["$P/PublishJournalReader.php", 'reactivationsForZone'],
    ["$H/ZoneSnapshotReader.php", 'readInSnapshot'],
];
$readCode = [];
foreach ($newFiles as $f) {
    $readCode[basename($f)] = $read($f);
}
foreach ($storeMethods as [$f, $m]) {
    $readCode[basename($f) . "::$m"] = methods($read($f))[$m] ?? '';
}

T::section('SS statische Nachweise H3c1');
// SS01 exklusive Leser
$hits = ['zsv' => [], 'zsr' => []];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$app/web", FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() !== 'php') {
        continue;
    }
    $rel = substr($f->getPathname(), strlen($app) + 1);
    $s = $read($f->getPathname());
    if (preg_match('/\b(FROM|JOIN)\s+zone_server_verification\b/i', $s)) {
        $hits['zsv'][] = $rel;
    }
    if (preg_match('/\b(FROM|JOIN)\s+zone_serial_references\b/i', $s)) {
        $hits['zsr'][] = $rel;
    }
}
sort($hits['zsv']);
sort($hits['zsr']);
T::eq(['zsv' => ['web/inc/app/publish/ServerVerificationStore.php'], 'zsr' => ['web/inc/app/publish/SerialReferenceStore.php']], $hits, 'SS01',
    'Verification Store und Serial-Referenzen werden nur in ihren gekapselten Lesern abgefragt (E87, E178)');
T::ok(!array_filter($readCode, static fn (string $s): bool => preg_match('/SELECT\s+\*/i', $s) === 1), 'SS02', 'kein SELECT * in den neuen Dateien und Lesemethoden');
$w = [];
foreach ($readCode as $k => $s) {
    if (preg_match('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|FOR\s+UPDATE|LOCK\s+IN\s+SHARE|GET_LOCK|RELEASE_LOCK|ALTER\s+TABLE|TRUNCATE|beginTransaction|START\s+TRANSACTION)\b/i', $s)) {
        $w[] = $k;
    }
}
T::eq([], $w, 'SS03', 'Lesepfade ohne Schreib-, Sperr-, Transaktions- oder DDL-Anweisungen');

// SS04 Berechtigung in jeder Datenabfrage der neuen Services
$missing = [];
$exempt = ['all' => 'Hilfsfunktion', 'aliveOf' => 'Lebendigkeit bereits berechtigt gelesener Läufe'];
// PublishHistoryReadService: jede Methode mit Datenabfrage bezieht eine Sichtbarkeitsbedingung ein (wie H3b ST03)
foreach (methods($read("$P/PublishHistoryReadService.php")) as $name => $body) {
    if (isset($exempt[$name]) || !preg_match('/\$this->(all|pdo->query|pdo->prepare)\(/', $body)) {
        continue;
    }
    if (!preg_match('/zoneVisible|runVisibility|adminOnly/', $body)) {
        $missing[] = "PublishHistoryReadService::$name";
    }
}
// ZoneSyncReadService: JEDE Anweisung enthält die Bedingung ($acc bzw. $adm) im Anweisungstext
foreach (methods($read("$P/ZoneSyncReadService.php")) as $name => $body) {
    if (isset($exempt[$name])) {
        continue;
    }
    preg_match_all('/\$this->all\((.*?)\);\n/s', $body, $calls);
    foreach ($calls[1] as $i => $call) {
        if (!preg_match('/\$(acc|adm)\[\'sql\'\]/', $call)) {
            $missing[] = "ZoneSyncReadService::$name#$i";
        }
    }
    if (preg_match('/\$this->pdo->(query|prepare)\((?!\'SELECT NOW\(6\)\')/', $body)) {
        $missing[] = "ZoneSyncReadService::$name (pdo)";
    }
}
T::eq([], $missing, 'SS04', 'jede Datenabfrage der neuen Services mit Berechtigung in derselben Anweisung (Ausnahmen: ' . implode(', ', array_keys($exempt)) . ')');
$storeAcc = [];
foreach ($storeMethods as [$f, $m]) {
    if ($m === 'aliveRuns') {
        continue;
    }
    $b = methods($read($f))[$m] ?? '';
    if (!str_contains($b, '$sql') || !preg_match('/WHERE z\.id = \? AND \(\$sql\)/', $b)) {
        $storeAcc[] = basename($f) . "::$m";
    }
}
T::eq([], $storeAcc, 'SS04b', 'gekapselte Lesemethoden: Berechtigung ($access auf z.id) in jeder Anweisung');

// SS05 Lesesicht
$pub = methods($read("$P/PublishHistoryReadService.php"));
$sync = methods($read("$P/ZoneSyncReadService.php"));
$snapR = methods($read("$H/ZoneSnapshotReader.php"));
$bad = [];
foreach (['getPublishRun', 'listAttemptsForRevision'] as $m) {
    if (!str_contains($pub[$m] ?? '', '$this->snapshot->run(')) {
        $bad[] = $m;
    }
}
foreach (['fetchEvents' => $pub, 'publicationsForRevision' => $pub, 'filterActors' => $pub, 'readInSnapshot' => $snapR] as $m => $src) {
    if (!preg_match('/\{\n        \$snapshot->assertActiveOn\(\$this->pdo\);/', $src[$m] ?? '')) {
        $bad[] = $m;
    }
}
if (!str_contains($sync['getZoneSyncFacts'] ?? '', '$this->snapshot->run(')) {
    $bad[] = 'getZoneSyncFacts';
}
T::eq([], $bad, 'SS05', 'öffentliche Lesemethoden in genau einer Lesesicht bzw. assertActiveOn als erste Anweisung');

// SS06 Faktenleser intern
$adapters = [];
foreach (['web', 'scripts', 'agent'] as $dir) {
    if (!is_dir("$app/$dir")) {
        continue;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$app/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        if (!in_array($f->getExtension(), ['php', 'sh', 'inc'], true)) {
            continue;
        }
        $rel = substr($f->getPathname(), strlen($app) + 1);
        // H3c2 (freigegeben 07.12.2026): der reine Evaluator ist der einzige weitere Core-Abnehmer der Fakten
        if (in_array($rel, ['web/inc/app/publish/ZoneSyncReadService.php', 'web/inc/app/publish/ZoneSyncFacts.php',
            'web/inc/app/publish/ZoneSyncEvaluator.php'], true)) {
            continue;
        }
        // H3e (freigegeben 09.12.2026, PR #118): der Web-Adapter der Synchronisationsansichten darf den Lesedienst mit
        // seinen öffentlichen Projektionspfaden verwenden; Fakten (ZoneSyncFacts, getZoneSyncFacts) bleiben auch dort verboten
        $pattern = $rel === 'web/inc/web/zone_sync_view.php' ? '/\b(ZoneSyncFacts|getZoneSyncFacts)\b/' : '/\b(ZoneSyncReadService|ZoneSyncFacts|getZoneSyncFacts)\b/';
        if (preg_match($pattern, $read($f->getPathname()))) {
            $adapters[] = $rel;
        }
    }
}
T::eq([], $adapters, 'SS06', 'Faktenleser und Fakten nur im Core-Faktenpfad (kein Adapter, keine Seite, keine API, kein Skript)');

// SS07 gleiche Spalten wie lockAndRead
$lock = $snapR['lockAndRead'] ?? '';
$ins = $snapR['readInSnapshot'] ?? '';
$flat = static fn (string $s): string => (string)preg_replace('/[\'"]\s*\.\s*[\'"]/', '', $s);
preg_match_all('/SELECT (.+?) FROM/s', $flat($lock), $l);
preg_match_all('/SELECT (.+?) FROM/s', $flat($ins), $n);
$norm = static fn (array $sel): array => array_map(static fn (string $c): string => implode(',', array_map(static fn (string $x): string => preg_replace('/^\w+\./', '', trim($x)), explode(',', $c))), $sel);
T::ok(count($l[1]) === 3 && $norm($l[1]) === $norm($n[1]) && str_contains($ins, 'ZoneStateSnapshot::fromRows(') && !preg_match('/FOR UPDATE|LOCK IN SHARE/i', $ins),
    'SS07', 'readInSnapshot: dieselben Spalten in derselben Reihenfolge wie lockAndRead, gleicher Aufbau, nicht sperrend');

// SS08 feste Spalten
require_once "$P/SerialReferenceStore.php";
require_once "$P/ServerVerificationStore.php";
T::ok(SerialReferenceStore::SYNC_COLUMNS === ['id', 'source', 'zone_id', 'server_id', 'run_key', 'attempt_id', 'order_certain', 'obs_state', 'reason',
    'decision', 'code', 'file_state', 'served_state', 'file_serial', 'served_serial', 'file_hash', 'recorded_at']
    && !array_intersect(ServerVerificationStore::SYNC_COLUMNS, ['api_token', 'evidence']), 'SS08', 'feste Spalten (R4): syncRowsForZone wie vereinbart, ohne Evidenz und Namen');

// SS09 (angepasst mit der Freigabe von H3c2, 07.12.2026): Evaluator und Projektion existieren nur als eigene Dateien im
// Publish-Core, nie in den H3c1-Lesepfaden; die Zustandsableitung bleibt außerhalb der Leser (SS09b)
$h3c2 = array_values(array_filter(['ZoneSyncEvaluator', 'SyncViewPolicy'], static fn (string $c): bool =>
    !is_file("$P/$c.php") || is_file("$H/$c.php") || str_contains(implode('', $readCode), "class $c")));
T::eq([], $h3c2, 'SS09', 'ZoneSyncEvaluator und SyncViewPolicy nur als eigene Dateien im Publish-Core (H3c2), nicht in den H3c1-Lesepfaden');
T::ok(!preg_match('/\b(in_sync|content_equal|never_confirmed|pending_clean|targets_diverge)\b/', implode('', $readCode)), 'SS09b', 'keine Zustandsableitung (Zustandsnamen T/Z) in den H3c1-Lesepfaden');

// SS10 Wächter gelöschte Zone in der Publish History
$pubSrc = $read("$P/PublishHistoryReadService.php");
T::ok(str_contains($pubSrc, 'zd_pub.deleted_at IS NOT NULL') && preg_match_all('/->zoneVisible\(\$actor, \'[a-z]+\.zone_id\'\)/', $pubSrc) >= 4, 'SS10',
    'Publish History: Versuche nur über zoneVisible (zoneadmin mit Wächter "gelöschte Zone")');

// SS11 Umfang gegenüber der Basis
if ($base === '') {
    T::finish('h3c1_static');
}
$changed = [];
foreach (['web', 'agent', 'sql', 'scripts'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$app/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        $rel = substr($f->getPathname(), strlen($app) + 1);
        $b = "$base/$rel";
        if (!is_file($b)) {
            $changed[] = "neu: $rel";
        } elseif (hash_file('sha256', $b) !== hash_file('sha256', $f->getPathname())) {
            $changed[] = "geändert: $rel";
        }
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$base/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        if (!is_file("$app/" . substr($f->getPathname(), strlen($base) + 1))) {
            $changed[] = 'entfernt: ' . substr($f->getPathname(), strlen($base) + 1);
        }
    }
}
sort($changed);
T::eq([
    'geändert: web/inc/app/history/ZoneHistoryReadService.php',
    'geändert: web/inc/app/history/ZoneSnapshotReader.php',
    'geändert: web/inc/app/publish/PublishJournalReader.php',
    'geändert: web/inc/app/publish/SerialReferenceStore.php',
    'geändert: web/inc/app/publish/ServerVerificationStore.php',
    'neu: web/inc/app/history/PublicationHistorySource.php',
    'neu: web/inc/app/publish/PublishHistoryReadService.php',
    'neu: web/inc/app/publish/ZoneSyncFacts.php',
    'neu: web/inc/app/publish/ZoneSyncReadService.php',
], $changed, 'SS11', 'Umfang: nur Core-Lesepfade unter web/inc/app (keine Seite, kein Template, kein Schema, kein Agent, kein Skript)');
$same = [];
foreach ([['history/ZoneSnapshotReader.php', 'lockAndRead'], ['publish/SerialReferenceStore.php', 'mirrorObservation'],
    ['publish/SerialReferenceStore.php', 'insert'], ['publish/SerialReferenceStore.php', 'epoch'], ['publish/SerialReferenceStore.php', 'runMarkers'],
    ['publish/ServerVerificationStore.php', 'write'], ['publish/ServerVerificationStore.php', 'rowsForName'], ['publish/PublishJournalReader.php', 'runAlive']] as [$f, $m]) {
    if ((methods($read("$app/web/inc/app/$f"))[$m] ?? 'a') !== (methods($read("$base/web/inc/app/$f"))[$m] ?? 'b')) {
        $same[] = "$f::$m";
    }
}
$srr = hash_file('sha256', "$app/web/inc/app/publish/SerialReferenceReader.php") === hash_file('sha256', "$base/web/inc/app/publish/SerialReferenceReader.php");
T::ok($same === [] && $srr, 'SS11b', 'unverändert: lockAndRead, Schreibpfade und bestehende Leser der Stores, SerialReferenceReader (Serial-Auswahl, Ablöseregeln)'
    . ($same === [] ? '' : ' – geändert: ' . implode(', ', $same)));

T::finish('h3c1_static');
