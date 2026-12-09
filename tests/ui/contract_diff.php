<?php
/**
 * Datei: tests/ui/contract_diff.php
 * Zweck: Enger Vergleich des Seitenvertrags (Formulare und Linkziele) zweier Golden-Ergebnisse für H3d (docs/ui/H3D.md).
 *        compare.php kann eine Abweichung nur für das ganze Feld „contract“ freigeben (Ausnahmedatei
 *        baseline/exceptions-h3d.json). Dieses Skript weist nach, dass die freigegebene Abweichung ausschließlich aus dem
 *        erwarteten neuen Linkziel besteht:
 *        - Formulare (Methode, Ziel, Kodierung, Felder) aller Seiten unverändert;
 *        - Linkziele: nur hinzugefügt, genau „pages/history.php“, genau bei angemeldeten Rollen admin und zoneadmin auf
 *          Seiten im Layout (Basis enthält „pages/dashboard.php“); keine Entfernung, keine weiteren Ziele;
 *        - anonyme Seiten und Seiten ohne Layout unverändert.
 *        Modus „h3e“ (docs/ui/H3E.md): hinzugefügt nur auf Zonen- und Record-Seiten (Fall-IDs page/admin|zoneadmin/zones*
 *        bzw. records*) und nur Paare „pages/history.php?zone=N“ und „pages/zone_sync.php?zone=N“ für Zonen N, auf die die
 *        Seite der Basis bereits verlinkt (pages/records.php?zone_id=N…, d. h. berechtigte Zonen); Formulare unverändert,
 *        nichts entfernt, alle übrigen Seiten unverändert.
 * Aufruf: php contract_diff.php <basis.json> <ergebnis.json> [neues Linkziel, Standard pages/history.php | h3e]
 */
[$_, $baseFile, $newFile] = $argv + [null, null, null];
$expected = $argv[3] ?? 'pages/history.php';
if (!$baseFile || !$newFile) { fwrite(STDERR, "Aufruf: php contract_diff.php <basis.json> <ergebnis.json> [Linkziel]\n"); exit(2); }
$base = json_decode((string)file_get_contents($baseFile), true)['cases'] ?? null;
$new = json_decode((string)file_get_contents($newFile), true)['cases'] ?? null;
if (!is_array($base) || !is_array($new)) { fwrite(STDERR, "Ungültige Eingabedatei\n"); exit(2); }

/** H3e: nur Paare History/Synchronisation je berechtigter Zone der Seite, nur auf Zonen- und Record-Seiten */
function h3eLinksOk(string $id, array $baseLinks, array $plus): bool
{
    if ($plus === []) {
        return true;
    }
    if (preg_match('#^page/(admin|zoneadmin)/(zones|records)#', $id) !== 1) {
        return false;
    }
    $zones = [];
    foreach ($baseLinks as $l) {
        if (preg_match('#^pages/records\.php\?zone_id=([1-9][0-9]*)(&|$)#', $l, $m) === 1) {
            $zones[(int)$m[1]] = true;
        }
    }
    $hist = $sync = [];
    foreach ($plus as $l) {
        if (preg_match('#^pages/(history|zone_sync)\.php\?zone=([1-9][0-9]*)$#D', $l, $m) !== 1 || !isset($zones[(int)$m[2]])) {
            return false;
        }
        if ($m[1] === 'history') {
            $hist[] = (int)$m[2];
        } else {
            $sync[] = (int)$m[2];
        }
    }
    sort($hist);
    sort($sync);

    return $hist === $sync;
}

$fail = 0; $added = 0; $same = 0;
foreach ($base as $id => $b) {
    if (($b['kind'] ?? '') !== 'page') { continue; }
    $n = $new[$id] ?? null;
    if ($n === null) { echo "FEHLT    $id\n"; $fail++; continue; }
    $bc = $b['contract'] ?? ['forms' => [], 'links' => []];
    $nc = $n['contract'] ?? ['forms' => [], 'links' => []];
    $layout = in_array('pages/dashboard.php', $bc['links'], true) && in_array($b['role'] ?? '', ['admin', 'zoneadmin'], true);
    $plus = array_values(array_diff($nc['links'], $bc['links']));
    $minus = array_values(array_diff($bc['links'], $nc['links']));
    $formsSame = $bc['forms'] === $nc['forms'];
    $ok = $formsSame && $minus === [] && ($expected === 'h3e' ? h3eLinksOk((string)$id, $bc['links'], $plus)
        : ($layout ? $plus === [$expected] : $plus === []));
    if (!$ok) {
        $fail++;
        echo "ABWEICHUNG $id: Formulare " . ($formsSame ? 'gleich' : 'verschieden') . ', hinzu ' . json_encode($plus) . ', entfernt ' . json_encode($minus) . "\n";
    } elseif ($plus !== []) {
        $added++;
        echo "NUR-LINK $id: +" . ($expected === 'h3e' ? implode(' +', $plus) : $expected) . "\n";
    } else {
        $same++;
    }
}
foreach (array_keys($new) as $id) {
    if (($new[$id]['kind'] ?? '') === 'page' && !isset($base[$id])) { echo "NEU      $id\n"; $fail++; }
}
echo "\nSeitenvertrag: unverändert $same, nur erwartetes Linkziel hinzugefügt $added, Abweichungen $fail\n";
exit($fail === 0 ? 0 : 1);
