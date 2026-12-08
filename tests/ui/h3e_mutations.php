<?php
/**
 * Datei: tests/ui/h3e_mutations.php
 * Zweck: Mutationsproben ME01–ME09 der zonenbezogenen History-Integration und des Synchronisationsstatus H3e
 *        (docs/ui/H3E.md). Jede Probe verändert genau eine Stelle der Testkopie (/tmp/dnsmgr-uig/app), führt die
 *        betroffenen Gruppen von h3e.php aus und verlangt, dass mindestens einer der erwarteten Testfälle fehlschlägt.
 *        Danach wird die Datei byte-gleich wiederhergestellt. Voraussetzung: vorheriger Lauf von h3e.php (Sicherung
 *        dnsmgr_uig_h3e vorhanden).
 *
 * Aufruf (über run.sh h3e mit UIG_H3E_MUTATIONS=1): php h3e_mutations.php <Harness-Repo-Verzeichnis>
 */
require __DIR__ . '/lib.php';
$repo = $argv[1] ?? dirname(__DIR__, 2);

/** [ID, Datei relativ zu APP, Suchtext, Ersatz, Gruppen, erwartete Fall-IDs (mindestens eine FAIL), Beschreibung] */
$M = [
    ['ME01', 'web/pages/zone_sync.php', "requireRole(HISTORY_ROLES);\n", "\n", 'G', ['EG03'], 'Rollenprüfung der Synchronisationsdetails entfernt'],
    ['ME02', 'web/pages/zone_sync.php', '$actor = actorFromSession();', '$actor = new Actor(1, \'u0admin\', \'admin\', null, \'web\');', 'B',
        ['EB02', 'EB07'], 'Details lesen mit privilegiertem Akteur statt der Sitzung (fehlende Autorisierung, Informationsabfluss)'],
    ['ME03', 'web/pages/zones.php', "zone_sync_overview_cell(\$syncMap, (int)\$z['id'], (string)\$z['name'])",
        "zone_sync_overview_cell(['available' => true, 'items' => [(int)\$z['id'] => zone_sync_service(\$pdo, history_sealer())->getZoneSync(\$actor, (int)\$z['id'])]], (int)\$z['id'], (string)\$z['name'])",
        'G,H', ['EG02', 'EH01', 'EH02'], 'Zustand je Tabellenzeile über getZoneSync() (N+1)'],
    ['ME04', 'web/inc/web/zone_sync_view.php', "ui_chip(hv_t('history_sync_not_available'), 'neutral', 'exclamation-circle-fill')", "zone_sync_state_chip('synced')",
        'R,C', ['ER03', 'EC06', 'EC07'], 'fehlende Projektion als positiver Zustand dargestellt'],
    ['ME05', 'web/inc/web/zone_sync_view.php', "\$html .= '<tr><td class=\"dm-mono\">' . ui_e(\$name)", "\$html .= '<tr><td class=\"dm-mono\">' . \$name", 'R', ['ER04'],
        'Servername der Zielserver ohne Escaping'],
    ['ME06', 'web/inc/web/zone_sync_view.php', "    foreach (\$catalog as \$k) {\n        \$v = \$fields[\$k] ?? null;",
        "    foreach (array_keys(\$fields) as \$k) {\n        \$v = \$fields[\$k] ?? null;", 'R', ['ER05'], 'Admin-Diagnose generisch statt über den Feldkatalog'],
    ['ME07', 'web/inc/web/zone_sync_view.php', "        : zone_sync_state_chip(\$item['state'] ?? null);",
        "        : zone_sync_state_chip((\$item['changed'] ?? 1) === 0 ? 'synced' : (\$item['state'] ?? null));", 'C', ['EC01', 'EC09'],
        'Änderungskennzeichen 0 als Synchronisationsnachweis gedeutet'],
    ['ME08', 'web/inc/web/zone_sync_view.php', "zone_sync_service(\$pdo, history_sealer())->listZoneSyncOverview(\$actor)",
        "zone_sync_service(\$pdo, new HistoryRefSealer(HistoryRefSealer::generateKey()))->listZoneSyncOverview(\$actor)", 'G', ['EG03'],
        'zweite Schlüsselverwaltung statt des History-Sitzungsschlüssels'],
    ['ME09', 'web/inc/web/zone_sync_view.php', "\$html .= '<p>' . ui_e(hv_t('history_sync_published_none')) . '</p>'",
        "\$html .= '<p>' . ui_e(hv_t('history_sync_reason_never_published')) . '</p>'", 'R', ['ER08'], 'fehlender Nachweis P als „nie veröffentlicht“ dargestellt'],
];

$only = array_filter(explode(',', (string)getenv('ME_ONLY')));
$fail = 0;
foreach ($M as $m) {
    [$id, $file, $search, $replace, $groups, $expect, $desc] = $m;
    if ($only !== [] && !in_array($id, $only, true)) {
        continue;
    }
    $path = APP . '/' . $file;
    $orig = (string)file_get_contents($path);
    $applied = substr_count($orig, $search) === 1;
    $out = [];
    $failed = [];
    if ($applied) {
        file_put_contents($path, str_replace($search, $replace, $orig));
        exec('H3E_ONLY=' . escapeshellarg($groups) . ' php ' . escapeshellarg(__DIR__ . '/h3e.php') . ' ' . escapeshellarg($repo) . ' 2>&1', $out);
        foreach ($out as $l) {
            if (preg_match('/^FAIL (\S+)/', $l, $mm)) {
                $failed[] = $mm[1];
            }
        }
    }
    file_put_contents($path, $orig);
    $restored = hash_file('sha256', $path) === hash('sha256', $orig);
    $hit = array_values(array_intersect($expect, $failed));
    $okM = $applied && $restored && $hit !== [];
    $okM || $fail++;
    printf("%s %s %s – erkannt durch %s (FAIL insgesamt: %s)%s\n", $okM ? 'PASS' : 'FAIL', $id, $desc, $hit ? implode(', ', $hit) : '–',
        $failed ? implode(', ', $failed) : 'keine', $applied ? '' : ' [Mutation nicht anwendbar]');
}
printf("\nH3e-Mutationsproben: %d nicht erkannt\n", $fail);
exit($fail === 0 ? 0 : 1);
