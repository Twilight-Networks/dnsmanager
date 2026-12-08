<?php
/**
 * Datei: tests/ui/h3d_mutations.php
 * Zweck: Mutationsproben MU01–MU16 der History-Oberfläche H3d (docs/ui/H3D.md, Gruppe I). Jede Probe verändert genau eine
 *        Stelle der Testkopie (/tmp/dnsmgr-uig/app), führt die betroffenen Gruppen von h3d.php aus und verlangt, dass
 *        mindestens einer der erwarteten Testfälle fehlschlägt. Danach wird die Datei byte-gleich wiederhergestellt.
 *        Voraussetzung: vorheriger grüner Lauf von h3d.php (Sicherung dnsmgr_uig_h3s vorhanden).
 *
 * Aufruf (über run.sh h3d mit UIG_H3D_MUTATIONS=1): php h3d_mutations.php <Harness-Repo-Verzeichnis>
 */
require __DIR__ . '/lib.php';
$repo = $argv[1] ?? dirname(__DIR__, 2);

/** [ID, Datei relativ zu APP, Suchtext, Ersatz, Gruppen, erwartete Fall-IDs (mindestens eine FAIL), Beschreibung] */
$M = [
    ['MU01', 'web/pages/history_event.php', "requireRole(HISTORY_ROLES);\n", "\n", 'G', ['HG08'], 'Rollenprüfung im Ereignis-Endpunkt entfernt'],
    ['MU02', 'web/inc/web/history_view.php', '$ref = (string)$item[\'ref\'];', '$ref = (string)($item[\'changeSetId\'] ?? $item[\'runId\'] ?? $item[\'ref\']);', 'B',
        ['HB14'], 'numerische Ersatz-ID statt versiegelter Referenz in der Liste'],
    ['MU03', 'web/pages/history_revision.php', '$actor = actorFromSession();', '$actor = new Actor(1, \'u0admin\', \'admin\', null, \'web\');', 'A,E',
        ['HA13', 'HE01'], 'Revisionspfad liest mit privilegiertem Akteur statt der Sitzung (fehlende Autorisierung)'],
    ['MU04', 'web/inc/web/history_view.php', "dm-hist-content\">' . ui_e((string)\$r['content'])", "dm-hist-content\">' . (string)\$r['content']", 'E',
        ['HE04'], 'fehlendes Escaping eines historischen Werts (Snapshot-Inhalt)'],
    ['MU05', 'web/inc/web/history_adapter.php', "        if (\$entry === null) {\n            \$entry = ['k' => HistoryRefSealer::generateKey()",
        "        if (true) {\n            \$entry = ['k' => HistoryRefSealer::generateKey()", 'B', ['HB01'], 'Schlüssel bei jedem Request neu erzeugt'],
    ['MU06', 'web/inc/web/history_adapter.php', "        if (\$entry['b'] !== \$binding) {\n            \$entry = null;\n        }\n", '', 'B', ['HB12'],
        'Schlüssel nicht an die Anmeldung gebunden', ['web/inc/auth.php', "unset(\$_SESSION['history_ref_key']);", '']],
    ['MU07', 'web/inc/web/history_adapter.php', "    return history_url('list', \$params);\n}", "    return history_url('list');\n}", 'C', ['HC17'],
        'Rückkehr ohne Filter- und Positionskontext'],
    ['MU08', 'web/pages/history.php', "+ ['asof' => (string)\$page['asOf'], 'cursor' => (string)\$page['nextCursor']]", "+ ['cursor' => (string)\$page['nextCursor']]", 'C',
        ['HC12', 'HC14'], 'Weiter-Link ohne asof'],
    ['MU09', 'web/pages/history.php', "'<input type=\"hidden\" name=\"f\" value=\"1\">'",
        "'<input type=\"hidden\" name=\"f\" value=\"1\"><input type=\"hidden\" name=\"cursor\" value=\"' . ui_e((string)\$cursor) . '\">'", 'C', ['HC15'],
        'Filterformular überträgt den Cursor'],
    ['MU10', 'web/pages/history.php', "            echo hv_event_row(\$item, \$context);\n",
        "            echo hv_event_row(\$item, \$context);\n            if (\$item['type'] === 'change_set') { echo hv_change_set_detail(\$svc['changes']->getChangeSet(\$actor, \$item['ref']), \$context, true); }\n",
        'F,H', ['HF02', 'HH01'], 'Vorabladung der Ereignisdetails in der Liste'],
    ['MU11', 'web/lang/de.php', "'history_result_published' => 'veröffentlicht (operativ)',", "'history_result_published' => 'synchronisiert',", 'D', ['HD19'],
        'erfolgreicher Publish als Synchronisationsnachweis bezeichnet'],
    ['MU12', 'web/pages/history.php', 'if ($selectedActor !== null && !$actorFound) {', 'if (false) {', 'C', ['HC19'],
        'Akteursfilter ohne passende Option still entfernt'],
    // Review PR #117 (R1–R3)
    ['MU13', 'web/inc/web/history_view.php', "['type' => \$type, 'ref' => \$ref, 'fragment' => '1'] + history_context_params(\$context));",
        "['type' => \$type, 'ref' => \$ref, 'fragment' => '1']);", 'C', ['HC22'], 'Fragment-URL ohne Listenkontext (R1)'],
    ['MU14', 'web/pages/history_compare.php', "(\$list === null || (\$rcursor !== null && \$list['items'] === []))", "\$list === null", 'A',
        ['HA17', 'HA18'], 'leere Revisionsseite mit gültigem Cursor nach Entzug als verfügbar behandelt (R2)'],
    ['MU15', 'web/inc/web/history_view.php', "    foreach (\$catalog as \$k) {\n        \$v = \$fields[\$k] ?? null;",
        "    foreach (array_keys(\$fields) as \$k) {\n        \$v = \$fields[\$k] ?? null;", 'R', ['HR02'], 'Admin-Diagnose generisch statt über den Feldkatalog (R3)'],
    ['MU16', 'web/inc/web/history_view.php', "        if (\$isAdmin && !\$compact) {\n            \$html .= hv_admin_attempt_diagnostics(\$a);",
        "        if (\$isAdmin && !\$compact && (\$a['targets'] ?? []) !== []) {\n            \$html .= hv_admin_attempt_diagnostics(\$a);", 'R,D',
        ['HR04', 'HD23'], 'Versuchsdiagnose nur bei vorhandenen Zielzeilen (R3)'],
];

$only = array_filter(explode(',', (string)getenv('MU_ONLY')));
$fail = 0;
foreach ($M as $m) {
    [$id, $file, $search, $replace, $groups, $expect, $desc] = $m;
    if ($only !== [] && !in_array($id, $only, true)) {
        continue;
    }
    $edits = [[$file, $search, $replace]];
    if (isset($m[7])) {
        $edits[] = $m[7];
    }
    $backup = [];
    $applied = true;
    foreach ($edits as [$f, $a, $b]) {
        $path = APP . '/' . $f;
        $orig = (string)file_get_contents($path);
        $backup[$path] = $orig;
        if (substr_count($orig, $a) !== 1) {
            $applied = false;
            break;
        }
        file_put_contents($path, str_replace($a, $b, $orig));
    }
    $out = [];
    $failed = [];
    if ($applied) {
        exec('H3D_ONLY=' . escapeshellarg($groups) . ' php ' . escapeshellarg(__DIR__ . '/h3d.php') . ' ' . escapeshellarg($repo) . ' 2>&1', $out);
        foreach ($out as $l) {
            if (preg_match('/^FAIL (\S+)/', $l, $mm)) {
                $failed[] = $mm[1];
            }
        }
    }
    foreach ($backup as $path => $orig) {
        file_put_contents($path, $orig);
    }
    $restored = true;
    foreach ($backup as $path => $orig) {
        $restored = $restored && hash_file('sha256', $path) === hash('sha256', $orig);
    }
    $hit = array_values(array_intersect($expect, $failed));
    $okM = $applied && $restored && $hit !== [];
    $okM || $fail++;
    printf("%s %s %s – erkannt durch %s (FAIL insgesamt: %s)%s\n", $okM ? 'PASS' : 'FAIL', $id, $desc, $hit ? implode(', ', $hit) : '–',
        $failed ? implode(', ', $failed) : 'keine', $applied ? '' : ' [Mutation nicht anwendbar]');
}
printf("\nH3d-Mutationsproben: %d nicht erkannt\n", $fail);
exit($fail === 0 ? 0 : 1);
