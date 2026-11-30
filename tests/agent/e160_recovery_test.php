<?php
/**
 * Datei: tests/agent/e160_recovery_test.php
 * Zweck: Funktionstest E160/E163 (agent/inc/cleanup_recovery.php) in einem Temp-Verzeichnis ohne BIND: Beginn mit
 *        Voraussetzungen (E162), Sentinels, Festschreibpunkt, Abschluss und Wiederherstellung aus jedem Zwischenzustand,
 *        Idempotenz, erneuter Abbruch während der Wiederherstellung (nachgestellt), Konflikte (fail-closed, nichts
 *        verändert), Rechte/Gruppe/Eigentümer und Format der Hilfsdateien.
 *        Die Abbrüche an jedem Systemaufruf prüft zusätzlich die AS1-Regression (as1_test.py, Gruppen C und R).
 *
 * Aufruf (root, Test-VM): php tests/agent/e160_recovery_test.php [<Checkout>]
 * Exit-Code 0 nur ohne Fehlschlag.
 */

$root = $argv[1] ?? dirname(__DIR__, 2);
require $root . '/agent/inc/file_utils.php';
require $root . '/agent/inc/cleanup_recovery.php';
ini_set("error_log", "/dev/null");
ini_set("display_errors", "1");

$pass = 0;
$fail = 0;
function t(string $id, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $id . ($detail !== '' && !$ok ? " $detail" : '') . "\n";
}

$TMP = sys_get_temp_dir() . '/e160-test-' . getmypid();
$NOGROUP = posix_getgrnam('nogroup')['gid'] ?? 65534;

/** Ausgangsbestand: a (bleibt), b und c (verwaist), zones.conf bindet alle ein */
function fixture(): array {
    global $TMP;
    if (is_dir($TMP)) {
        exec('rm -rf ' . escapeshellarg($TMP));
    }
    $z = "$TMP/zones";
    mkdir("$z/conf", 0755, true);
    $cfg = ['zone_data_dir' => $z, 'zone_conf_dir' => "$z/conf", 'zones_conf_file' => "$z/zones.conf"];
    foreach (['a.test', 'b.test', 'c.test'] as $n) {
        file_put_contents("$z/conf/$n.conf", "zone \"$n\" { type master; file \"$z/db.$n\"; };\n");
        chmod("$z/conf/$n.conf", 0644);
        file_put_contents("$z/db.$n", "\$TTL 300\n@ SOA ns. h. 1 1 1 1 1\n");
    }
    $zc = implode('', array_map(static fn ($n) => "include \"$z/conf/$n.conf\";\n", ['a.test', 'b.test', 'c.test']));
    file_put_contents("$z/zones.conf", $zc);
    return $cfg;
}

function snap(array $cfg): array {
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cfg['zone_data_dir'], FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $p = $f->getPathname();
        clearstatcache(true, $p);
        $st = lstat($p);
        $out[substr($p, strlen($cfg['zone_data_dir']))] = [is_dir($p) && !is_link($p) ? 'DIR' : (is_link($p) ? 'LINK' : hash_file('sha256', $p)), $st['mode'] & 07777, $st['uid'], $st['gid']];
    }
    ksort($out);
    return $out;
}

function begin(array $cfg, array $bases = ['b.test', 'c.test']): array {
    $z = $cfg['zone_data_dir'];
    $confs = [];
    foreach ($bases as $b) {
        $confs[$b] = ['path' => "$z/conf/$b.conf", 'real' => realpath("$z/conf/$b.conf")];
    }
    $old = file_get_contents("$z/zones.conf");
    return cleanupBegin($cfg, $confs, "$z/zones.conf", true, $old, 0644);
}

/** zones.conf wie der Cleanup (bisherige Liste ohne $drop) */
function writeOwnZonesConf(array $cfg, array $drop): void {
    $z = $cfg['zone_data_dir'];
    $inc = array_filter(zonesConfIncludes(file_get_contents("$z/zones.conf")), static fn ($p) => !in_array(basename($p, '.conf'), $drop, true));
    writeTextFileAtomic("$z/zones.conf", implode("\n", array_map(static fn ($p) => 'include "' . $p . '";', $inc)) . "\n");
}

$area = static fn (array $cfg): string => cleanupAreaPath($cfg);

// ------------------------------------------------------------------ Beginn, Format, Voraussetzungen
$cfg = fixture();
$s0 = snap($cfg);
$b = begin($cfg);
$A = $area($cfg);
$st = lstat($A);
$files = array_values(array_diff(scandir($A), ['.', '..']));
$heads = array_map(static fn ($f) => strtok(file_get_contents("$A/$f"), "\n"), $files);
t('R01 Beginn: Bereich 0700 (Eigentümer Agent), Journal prepared und Sicherungen mit BIND-ungültiger Kopfzeile, Originale unverändert',
    $b['ok'] && $b['txn'] !== null && ($st['mode'] & 07777) === 0700 && $st['uid'] === posix_geteuid() && count($files) === 4
    && count(array_filter($heads, static fn ($h) => $h === CLEANUP_BACKUP_HEAD || $h === CLEANUP_JOURNAL_HEAD)) === 4
    && cleanupParse(file_get_contents("$A/journal"), CLEANUP_JOURNAL_HEAD)['meta']['state'] === 'prepared'
    && array_filter(snap($cfg), static fn ($k) => !str_starts_with($k, '/' . CLEANUP_AREA), ARRAY_FILTER_USE_KEY) === $s0, json_encode([$files, $heads]));
$sent = cleanupSentinelText(str_repeat('0', 32), 'b.test');
t('R02 Sentinel: unbekanntes Schlüsselwort und nicht geschlossener Kommentar, eine Zeile',
    str_starts_with($sent, CLEANUP_SENTINEL_TAG . ' v1 ') && str_ends_with($sent, "; /*\n") && substr_count($sent, "\n") === 1);
$r = agentCleanupRecover($cfg);
t('R03 Abbruch nach dem Beginn (prepared, nichts verändert) ⇒ Bereich entfernt, Bestand unverändert', $r['state'] === 'recovered' && !file_exists($A) && snap($cfg) === $s0, json_encode($r));
t('R04 erneute Wiederherstellung ⇒ clean (idempotent)', agentCleanupRecover($cfg) === ['state' => 'clean', 'acted' => false, 'reason' => null]);

// Voraussetzungen E162 / Eigentümer
$cfg = fixture();
$z = $cfg['zone_data_dir'];
link("$z/conf/b.test.conf", "$z/hard.conf");
symlink("$z/conf/a.test.conf", "$z/conf/l.test.conf");
link("$z/db.c.test", "$z/db.hard");
$pp = static fn (string $p): array => ['path' => $p, 'real' => realpath($p)];
$b = cleanupBegin($cfg, ['b.test' => $pp("$z/conf/b.test.conf"), 'l.test' => $pp("$z/conf/l.test.conf"), 'c.test' => $pp("$z/conf/c.test.conf")],
    "$z/zones.conf", true, file_get_contents("$z/zones.conf"), 0644);
// fremder Eigentümer bei nicht-root-Agent ⇒ orphan_file_unsupported: Live-Test as2b (Agent als www-data)
t('R05 Voraussetzungen: Hardlink der .conf bzw. von db.<base> ⇒ file_identity_shared, Symlink ⇒ orphan_file_unsupported, kein Bereich',
    $b['ok'] && $b['txn'] === null && $b['retained'] === ['b.test' => 'file_identity_shared', 'l.test' => 'orphan_file_unsupported', 'c.test' => 'file_identity_shared']
    && !file_exists($area($cfg)), json_encode($b['retained']));

// ------------------------------------------------------------------ vor dem Festschreibpunkt: Rückführung
$cfg = fixture();
$z = $cfg['zone_data_dir'];
chmod("$z/conf/b.test.conf", 0640);
chgrp("$z/conf/b.test.conf", $NOGROUP);
$s0 = snap($cfg);
$b = begin($cfg);
$txn = $b['txn'];
writeOwnZonesConf($cfg, ['b.test', 'c.test']);
cleanupPlaceSentinels($txn, ['b.test', 'c.test']);
$sentOk = file_get_contents("$z/conf/b.test.conf") === cleanupSentinelText($txn['op'], 'b.test') && (fileperms("$z/conf/b.test.conf") & 07777) === 0640
    && filegroup("$z/conf/b.test.conf") === $NOGROUP;
$r = agentCleanupRecover($cfg);
t('R06 Abbruch nach Sentinels (prepared) ⇒ Originale (Inhalt, Rechte 0640, Gruppe) und bisherige zones.conf zurück, Bereich entfernt',
    $sentOk && $r['state'] === 'recovered' && snap($cfg) === $s0, json_encode([$sentOk, $r]));
// Abbruch während der Wiederherstellung: b bereits zurück, c noch Sentinel, zones.conf noch neu
$b = begin($cfg);
$txn = $b['txn'];
writeOwnZonesConf($cfg, ['b.test', 'c.test']);
cleanupPlaceSentinels($txn, ['b.test', 'c.test']);
cleanupRestoreConf($txn, 'b.test');
$r = agentCleanupRecover($cfg);
t('R07 erneuter Abbruch während der Rückführung (teilweise zurück) ⇒ Fortsetzung, Endzustand = Ausgangszustand', $r['state'] === 'recovered' && snap($cfg) === $s0);
// Abbruch während des Aufräumens: Sicherungen schon entfernt, Journal noch vorhanden, Dateien zurück
$b = begin($cfg);
foreach (glob($area($cfg) . '/*.bak') as $f) {
    unlink($f);
}
$r = agentCleanupRecover($cfg);
t('R08 Abbruch beim Aufräumen (nur Journal übrig, Dateien im Ausgangszustand) ⇒ abgeschlossen', $r['state'] === 'recovered' && snap($cfg) === $s0);
// Abbruch während des Beginns: Sicherungen ohne Journal, Temp-Datei (auch leer)
$b = begin($cfg);
unlink($area($cfg) . '/journal');
touch($area($cfg) . '/journal.0123456789abcdef.tmp');
$r = agentCleanupRecover($cfg);
t('R09 Abbruch beim Beginn (Sicherungen ohne Journal, leere Temp-Datei) ⇒ Reste entfernt, Bestand unverändert', $r['state'] === 'recovered' && snap($cfg) === $s0);

// ------------------------------------------------------------------ Konflikte: fail-closed, nichts verändert
$conflict = static function (string $id, string $label, callable $prep) use (&$cfg): void {
    $cfg = fixture();
    $b = begin($cfg);
    $txn = $b['txn'];
    $prep($cfg, $txn);
    $before = snap($cfg);
    $r = agentCleanupRecover($cfg);
    $r2 = agentCleanupRecover($cfg);
    t("$id $label ⇒ failed ohne Änderung, Sicherungen erhalten", $r['state'] === 'failed' && !$r['acted'] && $r2['state'] === 'failed' && snap($cfg) === $before, json_encode($r));
};
$conflict('R10', 'prepared, Original fehlt (vor dem Festschreibpunkt wird nie gelöscht)', static function ($cfg, $txn) {
    writeOwnZonesConf($cfg, ['b.test']);
    cleanupPlaceSentinels($txn, ['b.test']);
    unlink($cfg['zone_conf_dir'] . '/b.test.conf');
});
$conflict('R11', 'prepared, fremder Inhalt am ursprünglichen Pfad', static function ($cfg, $txn) {
    file_put_contents($cfg['zone_conf_dir'] . '/c.test.conf', "zone \"c.test\" { type master; file \"/x\"; };\n");
});
$conflict('R12', 'prepared, zones.conf weder bisheriger noch eigener Stand', static function ($cfg, $txn) {
    file_put_contents($cfg['zones_conf_file'], "include \"/etc/fremd.conf\";\n");
});
$conflict('R13', 'unbekannte Datei im Bereich', static function ($cfg, $txn) {
    file_put_contents(cleanupAreaPath($cfg) . '/fremd', "x\n");
});
$conflict('R14', 'Bereich für andere zugänglich (0755)', static function ($cfg, $txn) {
    chmod(cleanupAreaPath($cfg), 0755);
});
$conflict('R15', 'Sicherung beschädigt (Prüfsumme) bei gesetztem Sentinel', static function ($cfg, $txn) {
    cleanupPlaceSentinels($txn, ['b.test']);
    $p = cleanupBackupPath(cleanupAreaPath($cfg), $txn['op'], cleanupKeyCand('b.test'));
    file_put_contents($p, file_get_contents($p) . 'x');
});
$conflict('R16', 'festgeschrieben, .conf entfernt, db.<base> wieder vorhanden', static function ($cfg, $txn) {
    cleanupPlaceSentinels($txn, ['b.test']);
    cleanupCommit($txn, ['b.test'], $cfg['zones_conf_file']);
    unlink($cfg['zone_conf_dir'] . '/b.test.conf');
});
$conflict('R17', 'festgeschrieben, fremder Inhalt am ursprünglichen Pfad', static function ($cfg, $txn) {
    cleanupPlaceSentinels($txn, ['b.test']);
    cleanupCommit($txn, ['b.test'], $cfg['zones_conf_file']);
    file_put_contents($cfg['zone_conf_dir'] . '/b.test.conf', "fremd\n");
});
// Journal unlesbar
$cfg = fixture();
begin($cfg);
file_put_contents(cleanupAreaPath($cfg) . '/journal', CLEANUP_JOURNAL_HEAD . "\n{kaputt\n");
$before = snap($cfg);
t('R18 Journal unlesbar ⇒ failed ohne Änderung', agentCleanupRecover($cfg)['state'] === 'failed' && snap($cfg) === $before);
// Bereich ist ein Symlink
$cfg = fixture();
mkdir("$TMP/elsewhere", 0700);
symlink("$TMP/elsewhere", cleanupAreaPath($cfg));
t('R19 Bereich als Symlink ⇒ unsafe: Wiederherstellung failed, Beginn behält alle (recovery_area_unavailable)',
    agentCleanupRecover($cfg)['state'] === 'failed' && begin($cfg)['retained'] === ['b.test' => 'recovery_area_unavailable', 'c.test' => 'recovery_area_unavailable']);

// ------------------------------------------------------------------ nach dem Festschreibpunkt: Abschluss
$cfg = fixture();
$z = $cfg['zone_data_dir'];
$b = begin($cfg);
$txn = $b['txn'];
writeOwnZonesConf($cfg, ['b.test', 'c.test']);
cleanupPlaceSentinels($txn, ['b.test', 'c.test']);
$zcNew = file_get_contents("$z/zones.conf");
$c = cleanupCommit($txn, ['b.test', 'c.test'], $cfg['zones_conf_file']);
$r = agentCleanupRecover($cfg);
t('R20 Abbruch direkt nach dem Festschreibpunkt ⇒ Entfernung abgeschlossen (db und .conf entfernt, zones.conf neu, Bereich entfernt)',
    $c === 'ok' && $r['state'] === 'recovered' && !file_exists("$z/conf/b.test.conf") && !file_exists("$z/db.b.test") && !file_exists("$z/conf/c.test.conf")
    && !file_exists("$z/db.c.test") && file_exists("$z/conf/a.test.conf") && file_get_contents("$z/zones.conf") === $zcNew && !file_exists($area($cfg)));
// teilweise abgeschlossen: b fertig, c: db entfernt, Sentinel noch da
$cfg = fixture();
$z = $cfg['zone_data_dir'];
$b = begin($cfg);
$txn = $b['txn'];
writeOwnZonesConf($cfg, ['b.test', 'c.test']);
cleanupPlaceSentinels($txn, ['b.test', 'c.test']);
cleanupCommit($txn, ['b.test', 'c.test'], $cfg['zones_conf_file']);
unlink("$z/db.b.test");
unlink("$z/conf/b.test.conf");
unlink("$z/db.c.test");
$r = agentCleanupRecover($cfg);
t('R21 erneuter Abbruch während des Abschlusses (teilweise entfernt) ⇒ fortgesetzt', $r['state'] === 'recovered' && !file_exists("$z/conf/c.test.conf") && !file_exists($area($cfg)));
// Runde 2: b nicht bestätigt (Original zurück), nur c festgeschrieben
$cfg = fixture();
$z = $cfg['zone_data_dir'];
$b = begin($cfg);
$txn = $b['txn'];
$orig = file_get_contents("$z/conf/b.test.conf");
writeOwnZonesConf($cfg, ['b.test', 'c.test']);
cleanupPlaceSentinels($txn, ['b.test', 'c.test']);
cleanupRestoreConf($txn, 'b.test');
cleanupCommit($txn, ['c.test'], $cfg['zones_conf_file']);
$a = cleanupApplyCommitted($cfg, $txn['journal']);
t('R22 Abschluss nur der festgeschriebenen Kandidaten (Runde 2): b unverändert, c entfernt, nichts offen',
    !$a['pending'] && file_get_contents("$z/conf/b.test.conf") === $orig && file_exists("$z/db.b.test") && !file_exists("$z/conf/c.test.conf")
    && $a['zones'] === ['c.test' => ['conf' => 'removed', 'file' => 'removed', 'error' => null]] && !file_exists($area($cfg)), json_encode($a));
// db nach dem Nachweis ersetzt ⇒ nicht anfassen, Merker zurück
$cfg = fixture();
$z = $cfg['zone_data_dir'];
$b = begin($cfg, ['b.test']);
$txn = $b['txn'];
$orig = file_get_contents("$z/conf/b.test.conf");
cleanupPlaceSentinels($txn, ['b.test']);
cleanupCommit($txn, ['b.test'], $cfg['zones_conf_file']);
unlink("$z/db.b.test");
file_put_contents("$z/db.b.test", "neu\n");
$a = cleanupApplyCommitted($cfg, $txn['journal']);
t('R23 db.<base> nach dem Nachweis ersetzt ⇒ nicht entfernt, .conf als Merker zurück (E99), nichts offen',
    !$a['pending'] && $a['zones']['b.test']['error'] === 'db_foreign' && $a['zones']['b.test']['conf'] === 'kept'
    && file_get_contents("$z/db.b.test") === "neu\n" && file_get_contents("$z/conf/b.test.conf") === $orig, json_encode($a));
// Temp-Dateien abgebrochener Ersetzungen (gültiger Inhalt) werden entfernt
$cfg = fixture();
$z = $cfg['zone_data_dir'];
$s0 = snap($cfg);
$b = begin($cfg, ['b.test']);
file_put_contents("$z/conf/b.test.conf.0123456789abcdef.tmp", "zone \"b.test\" { type master; file \"x\"; };\n");
$r = agentCleanupRecover($cfg);
t('R24 Temp-Datei einer abgebrochenen Ersetzung (gültiger Inhalt) ⇒ entfernt', $r['state'] === 'recovered' && snap($cfg) === $s0);
// ------------------------------------------------------------------ Review E160–E164
// Befund 2 (E162): Symlink am ursprünglichen Kandidatenpfad – das fremde Ziel (Eigentümer Agent) wird weder ersetzt noch
// gelöscht; geprüft wird der Pfad vor der Auflösung
$cfg = fixture();
$z = $cfg['zone_data_dir'];
mkdir("$TMP/fremd", 0755);
file_put_contents("$TMP/fremd/ziel.conf", "acl \"fremd\" { 192.0.2.1; };\n");
symlink("$TMP/fremd/ziel.conf", "$z/conf/s.test.conf");
$zielSha = hash_file('sha256', "$TMP/fremd/ziel.conf");
$b = cleanupBegin($cfg, ['s.test' => ['path' => "$z/conf/s.test.conf", 'real' => realpath("$z/conf/s.test.conf")]],
    "$z/zones.conf", true, file_get_contents("$z/zones.conf"), 0644);
t('R26 Symlink am ursprünglichen Kandidatenpfad (Ziel aufgelöst übergeben) ⇒ orphan_file_unsupported, Ziel und Symlink unverändert, kein Bereich',
    $b['ok'] && $b['txn'] === null && $b['retained'] === ['s.test' => 'orphan_file_unsupported'] && is_link("$z/conf/s.test.conf")
    && hash_file('sha256', "$TMP/fremd/ziel.conf") === $zielSha && !file_exists($area($cfg)), json_encode($b['retained']));
// Befund 3: Kandidat mit Basisname "zones" neben der globalen zones.conf – getrennte Namensräume
$cfg = fixture();
$z = $cfg['zone_data_dir'];
file_put_contents("$z/conf/zones.conf", "zone \"zones\" { type master; file \"$z/db.zones\"; };\n");
file_put_contents("$z/db.zones", "\$TTL 300\n@ SOA ns. h. 1 1 1 1 1\n");
file_put_contents("$z/zones.conf", file_get_contents("$z/zones.conf") . "include \"$z/conf/zones.conf\";\n");
$s0 = snap($cfg);
$b = begin($cfg, ['zones', 'b.test']);
$txn = $b['txn'];
$bak = array_values(array_diff(scandir($area($cfg)), ['.', '..', 'journal']));
writeOwnZonesConf($cfg, ['zones', 'b.test']);
cleanupPlaceSentinels($txn, ['zones', 'b.test']);
$r = agentCleanupRecover($cfg);
t('R27 Basisname "zones": getrennte Sicherungen (global/cand), Abbruch vor dem Festschreibpunkt ⇒ globale zones.conf und Kandidat je korrekt zurück',
    count($bak) === 3 && count(array_filter($bak, static fn ($n) => str_contains($n, '.global.zones.conf.bak'))) === 1
    && count(array_filter($bak, static fn ($n) => str_contains($n, '.cand.zones.conf.bak'))) === 1
    && $r['state'] === 'recovered' && snap($cfg) === $s0, json_encode([$bak, $r]));
$b = begin($cfg, ['zones']);
$txn = $b['txn'];
writeOwnZonesConf($cfg, ['zones']);
cleanupPlaceSentinels($txn, ['zones']);
$zcNew = file_get_contents("$z/zones.conf");
cleanupCommit($txn, ['zones'], "$z/zones.conf");
$r = agentCleanupRecover($cfg);
t('R28 Basisname "zones" nach dem Festschreibpunkt ⇒ Kandidat entfernt, globale zones.conf im festgeschriebenen Stand',
    $r['state'] === 'recovered' && !file_exists("$z/conf/zones.conf") && !file_exists("$z/db.zones") && file_get_contents("$z/zones.conf") === $zcNew
    && !file_exists($area($cfg)));
// Befund 1: Festschreibpunkt – endgültige zones.conf im Journal; widersprüchlicher Stand ⇒ keine Löschung
$cfg = fixture();
$z = $cfg['zone_data_dir'];
$b = begin($cfg, ['b.test']);
$txn = $b['txn'];
$zcOld = file_get_contents("$z/zones.conf");
writeOwnZonesConf($cfg, ['b.test']);
cleanupPlaceSentinels($txn, ['b.test']);
$c = cleanupCommit($txn, ['b.test'], "$z/zones.conf");
$jr = cleanupParse(file_get_contents($area($cfg) . '/journal'), CLEANUP_JOURNAL_HEAD)['meta'];
file_put_contents("$z/zones.conf", $zcOld);   // nachgestellt: rename der zones.conf nach einem Absturz verloren
$before = snap($cfg);
$r = agentCleanupRecover($cfg);
$a = cleanupApplyCommitted($cfg, $txn['journal']);
t('R29 festgeschrieben, zones.conf nicht im festgeschriebenen Stand (z. B. rename nach Absturz verloren) ⇒ keine Löschung, Sicherungen bleiben (Wiederherstellung und Abschluss)',
    $c === 'ok' && is_string($jr['zonesconf']['final_sha256'] ?? null) && $r['state'] === 'failed' && !$r['acted'] && $a['pending']
    && $a['zones']['b.test']['error'] === 'conflict' && snap($cfg) === $before && file_exists("$z/db.b.test"), json_encode([$c, $r, $a]));
// Gegenprobe: festgeschriebener Stand ⇒ Abschluss
writeOwnZonesConf($cfg, ['b.test']);
$r = agentCleanupRecover($cfg);
t('R30 Gegenprobe: zones.conf im festgeschriebenen Stand ⇒ Abschluss (db.<base> und .conf entfernt)',
    $r['state'] === 'recovered' && !file_exists("$z/db.b.test") && !file_exists("$z/conf/b.test.conf") && !file_exists($area($cfg)), json_encode($r));

// eigene zones.conf erkennen
$old = "include \"/c/a.conf\";\ninclude \"/c/b.conf\";\ninclude \"/c/c.conf\";\n";
t('R25 cleanupIsOwnZonesConf: bisherige Liste ohne Teilmenge der Kandidaten ⇒ eigen; fremde Zeile, Reihenfolge, Nicht-Kandidat ⇒ nicht eigen',
    cleanupIsOwnZonesConf("include \"/c/a.conf\";\n", $old, ['/c/b.conf', '/c/c.conf'])
    && cleanupIsOwnZonesConf("include \"/c/a.conf\";\ninclude \"/c/c.conf\";\n", $old, ['/c/b.conf', '/c/c.conf'])
    && cleanupIsOwnZonesConf("\n", "include \"/c/b.conf\";\n", ['/c/b.conf'])
    && !cleanupIsOwnZonesConf("include \"/c/a.conf\";\n// x\n", $old, ['/c/b.conf', '/c/c.conf'])
    && !cleanupIsOwnZonesConf("include \"/c/c.conf\";\ninclude \"/c/a.conf\";\n", $old, ['/c/b.conf', '/c/c.conf'])
    && !cleanupIsOwnZonesConf("include \"/c/c.conf\";\n", $old, ['/c/b.conf', '/c/c.conf']));

exec('rm -rf ' . escapeshellarg($TMP));
echo "Ergebnis: $pass bestanden, $fail fehlgeschlagen\n";
exit($fail === 0 ? 0 : 1);
