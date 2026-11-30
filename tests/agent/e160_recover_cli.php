<?php
/**
 * Datei: tests/agent/e160_recover_cli.php
 * Zweck: Testhilfe (AS1-Regression, as2b-Live-Tests) – führt die Wiederherstellung E163 (agentCleanupRecover) eines
 *        Agent-Baums unter der Agent-Sperre aus und gibt das Ergebnis als JSON aus. Kein Bestandteil des Agenten.
 *
 * Aufruf: php tests/agent/e160_recover_cli.php <agent-Verzeichnis> <api_config.php>
 */

$agent = $argv[1];
$config = require $argv[2];
require "$agent/inc/file_utils.php";
require "$agent/inc/cleanup_recovery.php";

$h = fopen(agentLockPath($config), 'c');
if ($h === false || !flock($h, LOCK_EX)) {
    echo json_encode(['state' => 'lock_failed']), "\n";
    exit(2);
}
echo json_encode(agentCleanupRecover($config)), "\n";
