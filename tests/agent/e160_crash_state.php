<?php
/**
 * Datei: tests/agent/e160_crash_state.php
 * Zweck: Testhilfe (as2b-Live-Tests E28, MV37) – stellt mit den Funktionen des Agenten den Zustand eines abgebrochenen
 *        Cleanups her, wie ihn ein SIGKILL hinterlässt (unter der Agent-Sperre, als Benutzer des Agenten aufrufen):
 *          prepared  – Sicherungen und Journal, zones.conf ohne die Includes, Sentinels gesetzt (vor dem Festschreibpunkt)
 *          committed – zusätzlich Journal festgeschrieben (nach dem Festschreibpunkt, vor dem Löschen)
 *          foreign   – Wiederherstellungsbereich mit einer fremden Datei (nicht eindeutig)
 *        Kein Bestandteil des Agenten.
 *
 * Aufruf: php tests/agent/e160_crash_state.php <agent-Verzeichnis> <api_config.php> <prepared|committed|foreign> [<Basisname> …]
 */

$agent = $argv[1];
$config = require $argv[2];
$kind = $argv[3];
$bases = array_slice($argv, 4);
require "$agent/inc/file_utils.php";
require "$agent/inc/cleanup_recovery.php";

$h = fopen(agentLockPath($config), 'c');
if ($h === false || !flock($h, LOCK_EX)) {
    fwrite(STDERR, "Sperre nicht erhalten\n");
    exit(2);
}
if ($kind === 'foreign') {
    $a = cleanupAreaPath($config);
    mkdir($a, 0700);
    file_put_contents("$a/fremd", "nicht vom Cleanup\n");
    exit(0);
}
$zc = (string)$config['zones_conf_file'];
$old = file_get_contents($zc);
$confs = [];
foreach ($bases as $b) {
    $p = rtrim((string)$config['zone_conf_dir'], '/') . "/$b.conf";
    $confs[$b] = ['path' => $p, 'real' => realpath($p)];
}
$begin = cleanupBegin($config, $confs, $zc, true, $old, fileperms($zc) & 0777);
if (!$begin['ok'] || $begin['txn'] === null || $begin['retained'] !== []) {
    fwrite(STDERR, json_encode($begin['retained']) . "\n");
    exit(1);
}
$txn = $begin['txn'];
$reals = array_column($confs, 'real');
$inc = array_values(array_filter(zonesConfIncludes($old), static fn (string $p): bool => !in_array($p, $reals, true)));
writeTextFileAtomic($zc, implode("\n", array_map(static fn (string $p): string => 'include "' . $p . '";', $inc)) . "\n");
syncDirectory(dirname($zc));
cleanupPlaceSentinels($txn, $bases);
if ($kind === 'committed') {
    cleanupCommit($txn, $bases, $zc);
}
echo json_encode(['op' => $txn['op']]), "\n";
