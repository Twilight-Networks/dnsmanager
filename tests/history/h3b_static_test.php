<?php
/**
 * Datei: tests/history/h3b_static_test.php
 * Zweck: H3b statisch – Core-/UI-Trennung und zulässige Datenzugriffe der History-Lesepfade.
 *
 *   php h3b_static_test.php <App-Verzeichnis> [<Basis-Verzeichnis>]
 *
 * ST01 Lesepfade ohne Schreib- oder Sperranweisungen · ST02 kein SELECT * · ST03 jede Datenabfrage mit Berechtigung
 * · ST04 jede öffentliche Lesemethode in einer Lesesicht · ST05 Wächter "gelöschte Zone" für zoneadmins vorhanden
 * · ST06 Operationskatalog vollständig · ST07 keine Journal-, Verifikations- oder Serial-Tabellen (R11/E87 unberührt)
 * · ST08 (nur mit Basis-Verzeichnis = Stand vor H3b, Umfangsnachweis des H3b-PR) gegenüber der Basis nur neue Dateien
 *   unter web/inc/app/history (keine Seiten, Templates, Schreibpfade, kein Schema, kein Agent)
 */

require_once __DIR__ . '/lib.php';
[$app, $base] = [rtrim($argv[1] ?? '', '/'), rtrim($argv[2] ?? '', '/')];
if (!is_dir("$app/web/inc/app/history") || ($base !== '' && !is_dir("$base/web"))) {
    fwrite(STDERR, "Aufruf: php h3b_static_test.php <App-Verzeichnis> [<Basis-Verzeichnis>]\n");
    exit(2);
}
$h = "$app/web/inc/app/history";
$files = ['HistoryTime', 'HistoryRefSealer', 'HistoryQuery', 'HistoryCursor', 'ReadSnapshot', 'HistoryEventSource',
    'ZoneHistoryReadService', 'HistoryEventReadService'];
$src = [];
foreach ($files as $f) {
    $src[$f] = (string)file_get_contents("$h/$f.php");
}
$all = implode("\n", $src);

T::section('ST statische Nachweise H3b');
$w = [];
foreach ($src as $f => $s) {
    if (preg_match('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|FOR\s+UPDATE|LOCK\s+IN\s+SHARE|GET_LOCK|RELEASE_LOCK|ALTER\s+TABLE|TRUNCATE)\b/i', $s)) {
        $w[] = $f;
    }
}
T::eq([], $w, 'ST01', 'Lesepfade ohne Schreib-, Sperr- oder DDL-Anweisungen');
T::ok(preg_match('/SELECT\s+\*/i', $all) !== 1, 'ST02', 'kein SELECT *');

// ST03: jede Methode des Read-Service mit Datenabfrage (->all() bzw. ->query()) bezieht eine Berechtigungsbedingung ein
$svc = $src['ZoneHistoryReadService'];
preg_match_all('/(?:public|private) (?:static )?function (\w+)\(.*?\n    \}\n/s', $svc, $m, PREG_SET_ORDER);
$missing = [];
$exempt = ['serverNames' => 'nur Server-IDs aus berechtigt gelesenen Snapshots', 'now' => 'NOW(6)', 'all' => 'Hilfsfunktion'];
foreach ($m as [$body, $name]) {
    if (isset($exempt[$name]) || !preg_match('/\$this->(all|pdo->query)\(/', $body)) {
        continue;
    }
    if (!preg_match('/zoneVisible|changeSetVisibility|adminOnly|readableZoneCondition|activeCondition|visibleRevisions|visibleAudits/', $body)) {
        $missing[] = $name;
    }
}
T::eq([], $missing, 'ST03', 'jede Datenabfrage mit Berechtigung in derselben Anweisung (Ausnahmen: ' . implode(', ', array_keys($exempt)) . ')');
$pub = [];
foreach (['getChangeSet', 'getRevision', 'compareRevisions', 'listZoneRevisions', 'listFilterOptions'] as $fn) {
    if (!preg_match('/public function ' . $fn . '\(.*?\$this->snapshot->run\(/s', $svc)) {
        $pub[] = $fn;
    }
}
T::ok($pub === [] && str_contains($src['HistoryEventReadService'], '$this->snapshot->run('), 'ST04', 'jede öffentliche Lesemethode in genau einer Lesesicht (ReadSnapshot)');
T::ok(str_contains($svc, 'zd_read.deleted_at IS NOT NULL') && str_contains($svc, "if (\$actor->isAdmin()) {\n            return ['sql' => \$acc['sql']"), 'ST05', 'zoneadmin: Wächter "gelöschte Zone" in zoneVisible (Ergänzung zur CASCADE-Wirkung von user_zones)');

// ST06: alle Operationsnamen der Schreibpfade im Katalog
require_once "$app/web/inc/app/Actor.php";
require_once "$h/ZoneHistoryReadService.php";
// Quellen der Operationsnamen: Literale in HistoryContext::…(…, '<op>') bzw. withOperation('<op>'), Operationskonstanten
// der History-Schreibbausteine und die Operationen der Benutzerverwaltung (über eine Variable übergeben). publish.* sind
// Kontexte von Publish-Läufen (Journal), keine Änderungsmengen.
$used = [];
$writerDirs = array_filter(glob("$app/web/inc/app/*/*.php") ?: [], static fn (string $f): bool => !in_array(basename($f, '.php'), $files, true));
foreach (array_merge($writerDirs, glob("$app/web/inc/*.php") ?: [], glob("$app/web/inc/deploy/*.php") ?: []) as $f) {
    $s = (string)file_get_contents($f);
    preg_match_all("/(?:HistoryContext::(?:forUser|forDyndnsAccount|system)\([^;]*?|withOperation\()\s*'([a-z_]+\.[a-z_]+)'/", $s, $m1);
    preg_match_all("/const (?:OPERATION|OP_[A-Z_]+) = '([a-z_]+\.[a-z_]+)'/", $s, $m2);
    preg_match_all("/'(user\.(?:enable|disable))'/", $s, $m3);
    foreach (array_merge($m1[1], $m2[1], $m3[1]) as $o) {
        if (!str_starts_with($o, 'publish.')) {
            $used[$o] = true;
        }
    }
}
$used = array_keys($used);
sort($used);
$cat = ZoneHistoryReadService::OPERATIONS;
$catSorted = $cat;
sort($catSorted);
T::ok($used === $catSorted && array_diff(ZoneHistoryReadService::ZONEADMIN_OPERATIONS, $cat) === [], 'ST06',
    'Operationskatalog = in den Schreibpfaden verwendete Operationen (' . count($used) . '); zoneadmin-Katalog ⊆ Katalog'
    . ($used === $catSorted ? '' : ' – Code: ' . implode(', ', array_diff($used, $cat)) . ' / Katalog: ' . implode(', ', array_diff($cat, $used))));
T::ok(preg_match('/\b(publish_runs|zone_publish_attempts|zone_publish_targets|publish_cleanup_results|zone_server_verification|zone_serial_references)\b|PublishLedger|PublishJournal\b/', $all) !== 1,
    'ST07', 'keine Journal-, Verifikations- oder Serial-Tabellen in den H3b-Dateien (R11, E87 unberührt)');

// ST08: gegenüber der Basis nur neue Dateien unter web/inc/app/history; keine geänderte Datei unter web/ oder agent/
if ($base === '') {
    T::finish('h3b_static');
}
$changed = [];
foreach (['web', 'agent', 'sql'] as $dir) {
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
$expect = array_map(static fn (string $f): string => "neu: web/inc/app/history/$f.php", $files);
sort($expect);
T::eq($expect, $changed, 'ST08', 'gegenüber der Basis nur die acht neuen Dateien unter web/inc/app/history (keine Seite, kein Template, kein Schreibpfad, kein Schema)');

T::finish('h3b_static');
