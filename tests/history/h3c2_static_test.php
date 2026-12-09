<?php
/**
 * Datei: tests/history/h3c2_static_test.php
 * Zweck: H3c2 statisch – reiner Evaluator, explizite Projektion, Zustandsableitung nur im Core, gekapselte gebündelte Leser,
 *        Integrität der eingefrorenen Vektoren und (mit Basis-Verzeichnis) Umfang gegenüber dem Stand vor H3c2.
 *
 *   php h3c2_static_test.php <App-Verzeichnis> [<Basis-Verzeichnis = Stand vor H3c2>]
 *
 * SZ01 ZoneSyncEvaluator rein: keine Datenbank, kein Netzwerk, kein Dateisystem, keine Zeit, keine Sitzung/HTTP, keine
 *      Ausgabe, kein Zufall, keine Zustandsvariablen; nur die freigegebenen Abhängigkeiten
 * SZ02 SyncViewPolicy ohne Datenbank, I/O und Zeit; keine generische Serialisierung (Ergebnisobjekte, Fakten)
 * SZ03 Evaluator liest nie verified_* (E171) und vergleicht Serials nur über SerialNumber::compare (RFC 1982)
 * SZ04 Zustandsableitung (Zustands- und Regelnamen) nur in ZoneSyncEvaluator/SyncViewPolicy; Evaluator, Projektion und
 *      Ergebnisobjekte nur im Core-Pfad (kein Adapter, keine Seite, keine API, kein Skript); keine Datei unter tests/ zur
 *      Laufzeit. H3e (freigegeben 09.12.2026): ausschließlich der Web-Adapter web/inc/web/zone_sync_view.php darf die
 *      öffentlichen Pfade getZoneSync/listZoneSyncOverview aufrufen und die öffentlichen Zustands- und Grundcodes als
 *      Darstellungsschlüssel enthalten; interne Grundnamen, Evaluator, Projektion und Ergebnisobjekte bleiben verboten
 * SZ05 gebündelte Lesemethoden der Stores: Berechtigung ($sql) in jeder Anweisung, nicht sperrend, kein SELECT *, feste
 *      Spalten; Verification Store und Serial-Referenzen weiterhin nur über ihre gekapselten Leser (SS01 H3c1)
 * SZ06 ZoneSyncReadService: getZoneSync/listZoneSyncOverview in genau einer Lesesicht; keine Anweisung in einer Schleife
 *      über Zonen (Lauf-IDs nur blockweise), keine Zustandsnamen
 * SZ07 Projektion: exakte Feldlisten je Rolle im Quelltext (Abschnitt 5p)
 * SZ08 Integrität der eingefrorenen Vektordatei (unabhängig vom reinen Test)
 * SZ09 (nur mit Basis) Umfang: genau die freigegebenen Dateien unter web/, nichts unter agent/, sql/, scripts/; Schreibpfade,
 *      Serial-Auswahl, Ablöseregeln, Faktenvertrag (ZoneSyncFacts) und bestehende Lesemethoden unverändert
 */

require_once __DIR__ . '/lib.php';
[$app, $base] = [rtrim($argv[1] ?? '', '/'), rtrim($argv[2] ?? '', '/')];
if (!is_dir("$app/web/inc/app/publish") || ($base !== '' && !is_dir("$base/web"))) {
    fwrite(STDERR, "Aufruf: php h3c2_static_test.php <App-Verzeichnis> [<Basis-Verzeichnis>]\n");
    exit(2);
}
const VECTORS_SHA256 = '6ebf9dd0dc59da7aad509aa9ac67e1640c07fe048b30c3df64eaf138fd75c17d';
$P = "$app/web/inc/app/publish";
$H = "$app/web/inc/app/history";
$read = static fn (string $f): string => (string)file_get_contents($f);
/** Quelltext ohne Kommentare (Docblocks und Zeilenkommentare) */
$code = static function (string $src): string {
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
};

/** @return array<string, string> Methodenname => Rumpf */
function methods(string $src): array
{
    preg_match_all('/\n    (?:public|private|protected) (?:static )?function (\w+)\(.*?\n    \}\n/s', $src, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as [$body, $name]) {
        $out[$name] = $body;
    }
    return $out;
}

T::section('SZ statische Nachweise H3c2');
$eval = $code($read("$P/ZoneSyncEvaluator.php"));
$policy = $code($read("$P/SyncViewPolicy.php"));
$result = $code($read("$P/ZoneSyncResult.php"));
$io = '/\b(PDO|mysqli|query\(|prepare\(|exec\(|curl_\w+|fsockopen|stream_socket_\w+|file_get_contents|file_put_contents|fopen|fwrite|fread|'
    . 'unlink|mkdir|glob|is_file|scandir|file\(|time\(|microtime|hrtime|date\(|DateTime|strtotime|NOW|\$_(SESSION|SERVER|GET|POST|COOKIE|REQUEST|ENV)|'
    . 'session_\w+|header\(|setcookie|echo|print|printf|var_dump|error_log|rand\(|mt_rand|random_\w+|uniqid|getenv|global\s|static\s+\$)/';
preg_match_all($io, $eval, $mE);
preg_match_all('/require_once\s+__DIR__\s*\.\s*\'([^\']+)\'/', $eval, $req);
T::ok($mE[0] === [] && $req[1] === ['/SerialNumber.php', '/ZoneSyncFacts.php', '/ZoneSyncResult.php'], 'SZ01',
    'ZoneSyncEvaluator rein (kein I/O, keine Datenbank, keine Zeit, keine Sitzung, kein Zufall, keine Zustandsvariablen; nur SerialNumber, Fakten, Ergebnisse)'
    . ($mE[0] === [] ? '' : ' – gefunden: ' . implode(', ', array_unique($mE[0]))));
preg_match_all($io, $policy, $mP);
$serialize = '/\b(toArray|jsonSerialize|JsonSerializable|get_object_vars|var_export|serialize\(|json_encode|__serialize|ReflectionClass)\b/';
T::ok($mP[0] === [] && !preg_match($serialize, $policy) && !preg_match($serialize, $result) && !preg_match($serialize, $eval)
    && !str_contains($policy, 'ZoneSyncFacts') && !str_contains($result, 'ZoneSyncFacts'), 'SZ02',
    'SyncViewPolicy und Ergebnisobjekte ohne I/O und Zeit, ohne generische Serialisierung, ohne Zugriff auf Fakten');
T::ok(!preg_match('/verified(Serial|FileHash|RunId|At)|verified_(serial|file_hash|run_id|at)/', $eval)
    && preg_match_all('/SerialNumber::compare\(/', $eval) >= 3
    && !preg_match('/(soaSerial|fileSerial|servedSerial|newSerial)\'?\]?\)?\s*(<|>|<=|>=)\s*/', $eval), 'SZ03',
    'Evaluator: aktuelle Beobachtung nur last_* (kein verified_*), Serial-Vergleiche ausschließlich über SerialNumber::compare');

// SZ04 Zustandsableitung nur im Core; keine Verwendung außerhalb des Core-Pfads
$states = '/\b(in_sync|content_equal|never_confirmed|pending_clean|targets_diverge|serial_decision_conflict|reference_incomplete|pending_flag_only)\b/';
$allowed = ['web/inc/app/publish/ZoneSyncEvaluator.php', 'web/inc/app/publish/SyncViewPolicy.php'];
$classes = '/\b(ZoneSyncEvaluator|SyncViewPolicy|ZoneSyncResult|TargetSyncResult|PublishedState|SyncResidue|getZoneSync|listZoneSyncOverview)\b/';
$core = ['web/inc/app/publish/ZoneSyncEvaluator.php', 'web/inc/app/publish/SyncViewPolicy.php', 'web/inc/app/publish/ZoneSyncResult.php',
    'web/inc/app/publish/ZoneSyncReadService.php'];
$hitState = [];
$hitUse = [];
$hitTests = [];
foreach (['web', 'scripts', 'agent'] as $dir) {
    if (!is_dir("$app/$dir")) {
        continue;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$app/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        if (!in_array($f->getExtension(), ['php', 'inc', 'sh', 'js', 'tpl'], true)) {
            continue;
        }
        $rel = substr($f->getPathname(), strlen($app) + 1);
        $src = $code($read($f->getPathname()));
        // H3e (freigegeben 09.12.2026, PR #118): genau der Web-Adapter der Synchronisationsansichten darf die öffentlichen
        // Pfade getZoneSync/listZoneSyncOverview aufrufen und die öffentlichen Zustands- und Grundcodes als Schlüssel seiner
        // Darstellungstabellen enthalten; interne Grundnamen, Evaluator, Projektion und Ergebnisobjekte bleiben dort verboten
        $adapter = $rel === 'web/inc/web/zone_sync_view.php';
        if (!in_array($rel, $allowed, true) && preg_match($adapter ? '/\b(serial_decision_conflict|reference_incomplete)\b/' : $states, $src)) {
            $hitState[] = $rel;
        }
        if (!in_array($rel, $core, true) && preg_match($adapter ? '/\b(ZoneSyncEvaluator|SyncViewPolicy|ZoneSyncResult|TargetSyncResult|PublishedState|SyncResidue)\b/' : $classes, $src)) {
            $hitUse[] = $rel;
        }
        if (preg_match('/sync_state_vectors|\/tests\//', $src)) {
            $hitTests[] = $rel;
        }
    }
}
T::eq(['state' => [], 'use' => [], 'tests' => []], ['state' => $hitState, 'use' => $hitUse, 'tests' => $hitTests], 'SZ04',
    'Zustands-/Grundnamen nur in Evaluator und Projektion; Evaluator, Projektion, Ergebnisobjekte und Zustandspfade nur im Core (keine UI, kein Adapter, kein Skript); keine Datei unter tests/ zur Laufzeit');

// SZ05 gebündelte Lesemethoden
$bulk = [["$P/ServerVerificationStore.php", 'readForZones'], ["$P/ServerVerificationStore.php", 'readHistoricForNames'],
    ["$P/SerialReferenceStore.php", 'syncRowsForZones'], ["$P/PublishJournalReader.php", 'reactivationsForZones'],
    ["$H/ZoneSnapshotReader.php", 'readManyInSnapshot']];
$bad = [];
foreach ($bulk as [$f, $m]) {
    $b = methods($read($f))[$m] ?? '';
    $selects = preg_match_all('/SELECT /', $b);
    $withAcc = preg_match_all('/WHERE \(\$sql\)/', $b);
    if ($b === '' || $selects < 1 || $withAcc !== $selects || preg_match('/SELECT\s+\*|FOR\s+UPDATE|LOCK\s+IN\s+SHARE|INSERT|UPDATE\s+\w+\s+SET|DELETE|GET_LOCK/i', $b)
        || !str_contains($b, 'Ungültige Berechtigungsbedingung') && !str_contains($b, 'accessParts(')) {
        $bad[] = basename($f) . "::$m";
    }
}
$snapB = methods($read("$H/ZoneSnapshotReader.php"))['readManyInSnapshot'] ?? '';
$flat = static fn (string $s): string => (string)preg_replace('/[\'"]\s*\.\s*[\'"]/', '', $s);
preg_match_all('/SELECT (.+?) FROM/s', $flat(methods($read("$H/ZoneSnapshotReader.php"))['lockAndRead'] ?? ''), $l);
preg_match_all('/SELECT (.+?) FROM/s', $flat($snapB), $n);
$norm = static fn (array $sel): array => array_map(static fn (string $c): string => implode(',', array_map(static fn (string $x): string => preg_replace('/^\w+\./', '', trim($x)),
    array_filter(explode(',', $c), static fn (string $x): bool => trim($x) !== 'z.id AS zone_key'))), $sel);
T::ok($bad === [] && count($n[1]) === 3 && $norm($l[1]) === $norm($n[1]) && str_contains($snapB, 'ZoneStateSnapshot::fromRows(')
    && str_contains($snapB, "\$snapshot->assertActiveOn(\$this->pdo);"), 'SZ05',
    'gebündelte Lesemethoden: Berechtigung in jeder Anweisung, nicht sperrend, kein SELECT *; readManyInSnapshot mit den Spalten von lockAndRead und aktiver Lesesicht'
    . ($bad === [] ? '' : ' – ' . implode(', ', $bad)));

// SZ06 Zustandspfade
$svc = methods($read("$P/ZoneSyncReadService.php"));
$rf = $svc['readFacts'] ?? '';
// genau acht Anweisungen (zone, assignments, attempts, targets, name_journal, cleanup, runs, system) – eine davon blockweise
// über Lauf-IDs; die übrigen Phasen über die gebündelten Store-Methoden (je eine Anweisung)
$stmts = preg_match_all('/\$this->all\(/', $rf);
$chunk = preg_match_all('/foreach \(array_chunk\(\$allRuns, self::RUN_CHUNK\) as \$chunk\) \{\n            \$in = [^\n]+\n            foreach \(\$this->all\(/', $rf);
$stores = preg_match_all('/->(readManyInSnapshot|readForZones|readHistoricForNames|syncRowsForZones|reactivationsForZones)\(\$acc, \$zoneId/', $rf);
T::ok(str_contains($svc['getZoneSync'] ?? '', '$this->snapshot->run(') && str_contains($svc['listZoneSyncOverview'] ?? '', '$this->snapshot->run(')
    && str_contains($svc['getZoneSyncFacts'] ?? '', '$this->snapshot->run(') && $stmts === 8 && $chunk === 1 && $stores === 5
    && !preg_match('/foreach \((\$zones|array_keys\(\$zones\))[^{]*\{(?:(?!\n        \}).)*(\$this->(all|pdo)|->(readFor|syncRows|reactivations|readMany|aliveRuns))/s', $rf)
    && !preg_match($states, $code($read("$P/ZoneSyncReadService.php"))) && preg_match_all('/->readFacts\(/', $code($read("$P/ZoneSyncReadService.php"))) === 2,
    'SZ06', 'Zustandspfade in genau einer Lesesicht; ein gemeinsamer gebündelter Leser (Einzel- und Übersichtspfad); Anweisungen in Schleifen nur blockweise über Lauf-IDs; keine Zustandsnamen im Leser');

// SZ07 Feldlisten der Projektion
$proj = methods($read("$P/SyncViewPolicy.php"))['project'] ?? '';
preg_match_all("/'([a-zA-Z]+)' =>/", $proj, $keys);
$expected = ['zoneId', 'zoneName', 'deleted', 'deletedAt', 'state', 'reason', 'readAt', 'timeBasis', 'serverId', 'serverName', 'nameSource', 'state', 'reason',
    'observedAt', 'rule', 'reasonInternal', 'evidenceAttemptId', 'lastState', 'lastMethod', 'observationOrderKey', 'observationOrderBasis', 'fenceWouldReject',
    'zoneId', 'zoneName', 'deleted', 'state', 'reason', 'changed', 'bindDirty', 'rule', 'reasonInternal', 'revisionNo', 'contentHash', 'soaSerial', 'observedAt',
    'runRef', 'i', 'attemptId', 'runId', 'revisionBasis', 'renderHash', 'fileHash', 'serverId', 'serverName', 'nameSource', 'kind'];
T::eq($expected, $keys[1], 'SZ07', 'Projektion: exakte Feldliste je Rolle (zoneadmin, admin-Zusatz, gelöscht, P, Ziele, Rückstände) im Quelltext');

// SZ08 Integrität der eingefrorenen Vektoren
T::eq(VECTORS_SHA256, hash_file('sha256', "$app/tests/sync_state_vectors.json"), 'SZ08', 'eingefrorene Vektordatei unverändert (SHA-256)');

// SZ09 Umfang gegenüber der Basis
if ($base === '') {
    T::finish('h3c2_static');
}
$changed = [];
foreach (['web', 'agent', 'sql', 'scripts'] as $dir) {
    if (!is_dir("$app/$dir")) {
        continue;
    }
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
    'geändert: web/inc/app/history/ZoneSnapshotReader.php',
    'geändert: web/inc/app/publish/PublishHistoryReadService.php',
    'geändert: web/inc/app/publish/PublishJournalReader.php',
    'geändert: web/inc/app/publish/SerialReferenceStore.php',
    'geändert: web/inc/app/publish/ServerVerificationStore.php',
    'geändert: web/inc/app/publish/ZoneSyncReadService.php',
    'neu: web/inc/app/publish/SyncViewPolicy.php',
    'neu: web/inc/app/publish/ZoneSyncEvaluator.php',
    'neu: web/inc/app/publish/ZoneSyncResult.php',
], $changed, 'SZ09', 'Umfang: nur Core-Lesepfade unter web/inc/app (keine Seite, kein Template, kein Schema, kein Agent, kein Skript)');
$same = [];
foreach ([['history/ZoneSnapshotReader.php', ['lockAndRead', 'readInSnapshot']],
    ['publish/SerialReferenceStore.php', ['mirrorObservation', 'insert', 'epoch', 'runMarkers', 'recordIntent', 'recordAgentCheck', 'recordNoReport',
        'recordLoss', 'recordUncertain', 'insertAdmin', 'ensureEpoch', 'recordRun', 'pairRows', 'syncRowsForZone', 'isMirrored']],
    ['publish/ServerVerificationStore.php', ['write', 'uncertain', 'loss', 'recordPublish', 'recordMonitoring', 'rowsForName', 'readForZone', 'readHistoricForName']],
    ['publish/PublishJournalReader.php', ['runAlive', 'aliveRuns', 'reactivationsForZone', 'isReactivation', 'effectiveState']]] as [$f, $ms]) {
    $now = methods($read("$app/web/inc/app/$f"));
    $was = methods($read("$base/web/inc/app/$f"));
    foreach ($ms as $m) {
        if (($now[$m] ?? 'a') !== ($was[$m] ?? 'b')) {
            $same[] = "$f::$m";
        }
    }
}
$unchangedFiles = ['publish/SerialReferenceReader.php', 'publish/SerialPolicy.php', 'publish/SerialNumber.php', 'publish/ZoneSyncFacts.php',
    'publish/PublishService.php', 'publish/PublishJournal.php', 'publish/PublishLedger.php', 'publish/AgentResponseParser.php', 'SchemaCheck.php'];
foreach ($unchangedFiles as $f) {
    if (hash_file('sha256', "$app/web/inc/app/$f") !== hash_file('sha256', "$base/web/inc/app/$f")) {
        $same[] = $f;
    }
}
$pubNow = (string)preg_replace('/\n    \/\*\* Zweck versiegelter Laufverweise[^\n]*\n    public const REF_RUN/', "\n    private const REF_RUN", $read("$P/PublishHistoryReadService.php"));
if ($pubNow !== $read("$base/web/inc/app/publish/PublishHistoryReadService.php")) {
    $same[] = 'publish/PublishHistoryReadService.php (mehr als REF_RUN öffentlich)';
}
T::ok($same === [], 'SZ09b', 'unverändert: Schreibpfade und bestehende Lesemethoden der Stores, Serial-Auswahl und Ablöseregeln, Faktenvertrag, Journal, SchemaCheck;'
    . ' Publish History nur REF_RUN öffentlich' . ($same === [] ? '' : ' – geändert: ' . implode(', ', $same)));

T::finish('h3c2_static');
