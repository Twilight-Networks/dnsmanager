<?php
/**
 * API-Endpunkt: /api/v1/zones/zone_cleanup.php
 *
 * Zweck:
 * - Gleicht die vom DNS-Manager verwalteten Zonen dieses Servers mit dem Sollzustand ab
 *   (valid_zones = vollständige Liste der diesem Server in der Datenbank zugewiesenen Zonen)
 * - Verwaist ist eine vorhandene zone_conf_dir/<safe-zone-name>.conf, deren Basename nicht in valid_zones steht
 * - Entfernt verwaiste .conf-Dateien und je verwaister .conf ausschließlich die exakt gepaarte
 *   Zonendatei zone_data_dir/db.<safe-zone-name> (keine sonstigen db.*, keine .jnl, keine fremden Dateien)
 * - Ersetzt vorher zones.conf atomar (ohne die verwaisten Includes), prüft sie mit named-checkconf
 *   (bei Fehler: alte zones.conf wiederherstellen, nichts löschen, kein Reload) und führt danach genau einen
 *   BIND-Reload aus
 * - Ohne verwaiste .conf: keine Änderung, kein Reload (No-op)
 *
 * Request (JSON):
 * - valid_zones: Pflicht, Array nicht-leerer Strings
 * - allow_empty: Eine leere valid_zones-Liste ist nur mit allow_empty === true (JSON-Boolean) zulässig
 *
 * AS2a (Modi observe/enforce; docs/ARCHITECTURE_HISTORY.md Abschnitt 5f): Prozessfristen (E117), Exit-Code des
 * Reloads (E93), Ergebnis je Zone (zones: conf/file = removed|absent|kept|unknown) und aggregierte Wirkung effect nach
 * der Vorrangregel (nachgewiesene Änderung und ein Rest ⇒ partial; nie none nach einer Änderung). Kein Rollback nach dem
 * Löschen bzw. dem Reload-Versuch. Im Modus off ist das Verhalten unverändert (E95, E101).
 *
 * AS2b (observe/enforce; Abschnitt 5g): Vor der Änderung werden die Zonennamen der verwaisten Dateien aus dem
 * Konfigurationsnachweis bestimmt (nur bei eindeutiger Zuordnung und ausreichender Restzeit, E120/E123); nach dem Reload
 * wird unter der Agent-Sperre je Zone der Nachweis der Entfernung geführt (zones[].served = absent | still_served |
 * unknown, E92/E124; nach gescheitertem Reload nur still_served oder unknown, E122) und verification ergänzt.
 * HTTP-Status, message, effect und die übrigen Felder bleiben unverändert.
 *
 * E128 (Review, E159): In observe/enforce entscheidet der Vorabnachweis (agentCleanupNames, vor dem Schreiben von
 * zones.conf) je verwaister .conf: entfernt wird sie (samt db.<base> und Include) nur, wenn
 *   a) ihr Zonenname eindeutig nachgewiesen ist und die .conf in der bisherigen zones.conf eingebunden ist, oder
 *   b) sie nicht eingebunden ist und keine Zonenanweisung irgendeiner Klasse db.<base> referenziert (gültiger Nachweis;
 *      z. B. Wiederholung nach gescheitertem Löschen – nichts verwendet die Datei).
 * Andernfalls bleiben .conf, db.<base> und der Include erhalten (fail-closed; zones[].served = unknown mit dem Grund).
 * Sind alle Verwaisten betroffen: 409 orphan_unresolved, effect none, keine Änderung, kein Reload; sonst
 * cleanup_incomplete mit effect partial. Modus off unverändert.
 *
 * E160–E164 (Nachreview E159, observe/enforce): Ein Include ist kein Herkunftsnachweis. Vor dem Löschen wird der Zustand
 * nach dem Entfernen an Ort und Stelle nachgestellt und von BIND geprüft: Sicherungen und Journal dauerhaft im
 * Wiederherstellungsbereich (inc/cleanup_recovery.php), zones.conf ohne die Includes der Kandidaten, jede Kandidaten-.conf
 * durch einen in jedem Include-Kontext ungültigen Sentinel ersetzt. Bestätigt ist ein Kandidat nur, wenn die Prüfung
 * gelingt (nirgends mehr eingebunden, auch nicht verschachtelt oder per Glob), keine Anweisung und keine Pfadangabe
 * (auch per Symlink/Hardlink) db.<base> bzw. die .conf verwendet und alle Anweisungen ohne Maskierung textgleich mit
 * dem Stand vorher sind – abzüglich genau der erwarteten Zonenanweisungen. Danach Festschreibpunkt (Journal committed),
 * erst dann Löschen. Nicht bestätigte Kandidaten werden behalten (Original zurück); sonst vollständige Rückführung.
 * E163: Am Anfang (alle Modi) wird ein unterbrochener Vorgang wiederhergestellt bzw. abgeschlossen; ist sein Zustand
 * nicht eindeutig, wird ohne Änderung abgelehnt (500 cleanup_recovery_failed).
 *
 * Sicherheit:
 * - Zugriff nur mit gültigem Bearer-Token
 * - Kein Datenbankzugriff erforderlich
 * - Serialisiert mit zone_sync.php und conf_sync.php über denselben Agent-Lock
 */

require_once __DIR__ . '/../../../inc/init.php';
require_once __DIR__ . '/../../../config/api_config.php';
require_once __DIR__ . '/../../../inc/auth.php';
require_once __DIR__ . '/../../../inc/bind_utils.php';
require_once __DIR__ . '/../../../inc/file_utils.php';
require_once __DIR__ . '/../../../inc/fence.php';
require_once __DIR__ . '/../../../inc/dns_state.php';
require_once __DIR__ . '/../../../inc/dns_verify.php';
require_once __DIR__ . '/../../../inc/cleanup_recovery.php';
require_once __DIR__ . '/../../../inc/response.php';

// === Konfiguration laden und Token prüfen ===
$config = require __DIR__ . '/../../../config/api_config.php';
$validTokens = loadApiTokens($config['token_file']);
requireValidToken($validTokens);

// AS2a: neue Fristen und Angaben nur in observe/enforce
$as2 = fenceMode($config) !== 'off';
if ($as2) {
    agentResponseAttach('effect', 'none');   // bis zur ersten nachgewiesenen Änderung
}
// E118: fehlender oder ungültiger fencing_mode ⇒ früher Abbruch (fence_misconfigured, 503) vor jeder Prüfung, jedem
// externen Prozess und jeder Änderung; kein stiller Rückfall auf off
agentRejectMisconfiguredMode($config);

// === Eingabe prüfen ===
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input) || !array_key_exists('valid_zones', $input) || !is_array($input['valid_zones'])) {
    sendJsonResponse(400, ['status' => 'error', 'message' => 'Ungültige Eingabeparameter: valid_zones (Array) erforderlich']);
}

// Sollzonen als safeZoneName-Menge (Duplikate werden dabei zusammengefasst)
$validSafeNames = [];
foreach ($input['valid_zones'] as $zone) {
    if (!is_string($zone) || trim($zone) === '') {
        sendJsonResponse(400, ['status' => 'error', 'message' => 'Ungültiger Eintrag in valid_zones: nicht-leerer String erwartet']);
    }
    $validSafeNames[safeZoneName($zone)] = true;
}

// Leere Liste ist potentiell destruktiv: nur mit explizitem allow_empty === true
$allowEmpty = array_key_exists('allow_empty', $input) && $input['allow_empty'] === true;
if (empty($validSafeNames) && !$allowEmpty) {
    sendJsonResponse(400, ['status' => 'error', 'message' => 'Leere valid_zones-Liste nur mit allow_empty=true zulässig']);
}

// === Pfade ===
$confDir = $config['zone_conf_dir'];
$zoneDir = $config['zone_data_dir'];
$zonesConfPath = $config['zones_conf_file'];

// === Gemeinsamen Agent-Lock erwerben (identisch zu zone_sync.php/conf_sync.php, blockierend) ===
// Scan, zones.conf-Ersatz, Löschungen und Reload erfolgen vollständig unter diesem Lock.
$lockPath = agentLockPath($config);
if ($as2) {
    // AS2a (E117): nicht blockierend mit Frist; es müssen mindestens 8 s Arbeitszeit verbleiben
    $lock = agentLockWithDeadline($lockPath, 8.0);
    $lockHandle = $lock['handle'];
    if ($lockHandle === null) {
        if ($lock['reason'] === 'timeout') {
            sendJsonResponse(503, ['status' => 'error', 'message' => 'Agent-Sperre innerhalb der Frist nicht erhalten – keine Änderung', 'code' => 'lock_timeout']);
        }
        sendJsonResponse(500, ['status' => 'error', 'message' => 'Fehler beim Erwerben des Sperrmechanismus für den Zonen-Cleanup']);
    }
} else {
    $lockHandle = @fopen($lockPath, 'c');
    if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
        if (is_resource($lockHandle)) {
            fclose($lockHandle);
        }
        sendJsonResponse(500, ['status' => 'error', 'message' => 'Fehler beim Erwerben des Sperrmechanismus für den Zonen-Cleanup']);
    }
}

// Lock freigeben (vor jedem sendJsonResponse nach Lock-Erwerb; mehrfacher Aufruf unschädlich)
$releaseLock = function () use (&$lockHandle): void {
    if (is_resource($lockHandle)) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
    $lockHandle = null;
};

// === AS1: Fencing-Prüfung unter dem Lock, vor jeder Änderung (F3) ===
$fence = agentFenceCheck($config, $input);
if (!$fence['allow']) {
    $releaseLock();
    sendJsonResponse($fence['http'], $fence['body']);
}

// === E163: unterbrochenen Cleanup wiederherstellen bzw. abschließen (alle Modi, unter dem Lock, vor jeder Änderung) ===
agentCleanupRecoverOrFail($config, $as2, $releaseLock);

// === Verwaltete .conf-Dateien scannen ===
// S43 (AS1): Lesefehler des Verzeichnisses erkennen (sonst "keine verwaisten Zonen" als Erfolg)
$confFiles = listConfFiles($confDir);
if ($confFiles === false) {
    $releaseLock();
    sendJsonResponse(500, ['status' => 'error', 'message' => 'Fehler beim Lesen des Konfigurationsverzeichnisses']);
}

$keepConfFiles = [];   // bleiben in zones.conf (Reihenfolge wie glob, analog conf_sync.php)
$orphanConfFiles = []; // safe-zone-name => Pfad der verwaisten .conf
foreach ($confFiles as $file) {
    if (!is_file($file)) {
        continue;
    }
    $base = basename($file, '.conf');
    // Nur eindeutig verwaltete Namen (<safe-zone-name>.conf) können verwaist sein
    if ($base !== '' && $base === safeZoneName($base) && !isset($validSafeNames[$base])) {
        $orphanConfFiles[$base] = $file;
    } else {
        $keepConfFiles[] = $file;
    }
}

// === E98 (S43-Ergänzung): bisherige zones.conf vollständig lesen und Vollständigkeit der Auflistung nachweisen ===
// Ein getdents()-Fehler mitten im Durchlauf kann scandir() und glob() gleichermaßen verkürzen, ohne dass PHP einen Fehler
// meldet. Jedes bisherige Include muss deshalb entweder in der Behalten-Liste oder unter den als verwaist erkannten
// Dateien stehen; sonst ohne jede Änderung und ohne Reload abbrechen (auch statt eines No-op-Erfolgs).
// E99: Existenz fail-closed prüfen
$zonesConfState = pathState($zonesConfPath);
if ($zonesConfState === 'error') {
    $releaseLock();
    sendJsonResponse(500, ['status' => 'error', 'message' => 'Zustand der bestehenden zones.conf nicht prüfbar – keine Änderung vorgenommen']);
}
$zonesConfExisted = $zonesConfState === 'present';
$oldZonesConf = null;
$oldZonesConfPerms = null;
if ($zonesConfExisted) {
    $oldZonesConf = is_file($zonesConfPath) ? readFileComplete($zonesConfPath) : false;
    if ($oldZonesConf === false) {
        $releaseLock();
        sendJsonResponse(500, ['status' => 'error', 'message' => 'Sicherung der bestehenden zones.conf fehlgeschlagen – keine Änderung vorgenommen']);
    }
    $perms = @fileperms($zonesConfPath);
    $oldZonesConfPerms = $perms !== false ? ($perms & 0777) : null;
}
$keepPaths = [];
$listedPaths = [];
$orphanReal = [];   // E128 (E159): safe-zone-name => realpath der verwaisten .conf
foreach (array_merge($keepConfFiles, array_values($orphanConfFiles)) as $i => $file) {
    $real = realpath($file);
    if ($real === false) {
        $listedPaths = null;
        break;
    }
    $listedPaths[] = $real;
    if ($i < count($keepConfFiles)) {
        $keepPaths[] = $real;
    }
}
if ($listedPaths !== null) {
    foreach ($orphanConfFiles as $base => $file) {
        $orphanReal[$base] = realpath($file);
    }
}
$missingIncludes = $listedPaths === null ? null : array_values(array_diff(zonesConfIncludes((string)$oldZonesConf), $listedPaths));
if ($missingIncludes === null || $missingIncludes !== []) {
    $releaseLock();
    sendJsonResponse(500, [
        'status' => 'error',
        'message' => 'Verzeichnisauflistung nicht zweifelsfrei vollständig – keine Änderung, kein Reload',
        'code' => 'listing_incomplete',
        'missing_includes' => $missingIncludes === null ? null : count($missingIncludes),
        'removed_conf' => [],
        'removed_zone_files' => []
    ]);
}

// === No-op: keine verwaisten .conf ===
if (empty($orphanConfFiles)) {
    $releaseLock();
    sendJsonResponse(200, [
        'status' => 'success',
        'message' => 'Keine verwaisten Zonen gefunden, keine Änderung.',
        'removed_conf' => [],
        'removed_zone_files' => [],
        'rndc' => ''
    ] + ($as2 ? ['effect' => 'unchanged', 'zones' => []] : []));
}

// === AS2b (E120, E123): Zonennamen der verwaisten Dateien aus dem Konfigurationsnachweis VOR der Änderung ===
// Nur mit ausreichender Restzeit und mit eigener Abschnittsfrist; Preflight, Reload und Antwort behalten ihr Budget.
$verifyNames = $as2 ? agentCleanupNames($config, array_map('strval', array_keys($orphanConfFiles))) : null;

// === E128 (E159): Löschentscheidung VOR dem Schreiben von zones.conf (Regeln a/b im Dateikopf) ===
$retained = [];   // safe-zone-name => Grund
if ($as2) {
    $included = array_flip(zonesConfIncludes((string)$oldZonesConf));
    foreach ($orphanConfFiles as $base => $file) {
        $n = $verifyNames['names'][(string)$base] ?? ['name' => null, 'reason' => 'zone_name_unresolved'];
        $inc = isset($included[$orphanReal[$base]]);
        $refs = $verifyNames['refs'][(string)$base] ?? null;   // null: kein gültiger Nachweis
        if ($n['name'] !== null) {
            if (!$inc) {
                // Anweisung mit db.<base> stammt nicht aus der verwaisten .conf (fremde Anweisung)
                $retained[$base] = 'orphan_not_included';
            }
        } elseif ($inc || $refs !== 0) {
            // nicht eindeutig zugeordnet, Konfiguration unbestimmbar bzw. db.<base> weiter referenziert
            $retained[$base] = (string)($n['reason'] ?? 'zone_name_unresolved');
        }
        // sonst: nicht eingebunden und von keiner Zonenanweisung referenziert ⇒ entfernen (Regel b)
    }
}
// Antwort, wenn keine Verwaiste nachweislich entfernt werden darf: keine Änderung, kein Reload (zones.conf unverändert
// bzw. wiederhergestellt)
$respondRetained = static function () use (&$retained, $orphanConfFiles, $verifyNames, $releaseLock): void {
    $zoneResults = [];
    foreach ($orphanConfFiles as $base => $file) {
        // E99: nicht prüfbare Zonendatei bleibt "unknown" (wie bisher), sonst unverändert "kept"
        $zoneResults[] = ['zone' => (string)$base, 'conf' => 'kept', 'file' => ($retained[$base] ?? null) === 'zone_file_unverifiable' ? 'unknown' : 'kept',
            'name' => $verifyNames['names'][(string)$base]['name'] ?? null, 'served' => 'unknown', 'served_reason' => $retained[$base] ?? 'zone_name_unresolved'];
    }
    $releaseLock();
    sendJsonResponse(409, [
        'status' => 'error',
        'message' => 'Verwaiste Zonen nicht eindeutig zugeordnet – keine Änderung, kein Reload',
        'code' => 'orphan_unresolved',
        'removed_conf' => [],
        'removed_zone_files' => [],
        'effect' => 'none',
        'zones' => $zoneResults,
        'verification' => ['rounds' => 0, 'elapsed_ms' => 0, 'window_ms' => 0, 'control_queries' => 0, 'name_proof' => $verifyNames['proof']]
    ]);
};
if ($retained !== [] && count($retained) === count($orphanConfFiles)) {
    $respondRetained();
}

// === A/B: neue zones.conf ohne die zu entfernenden Includes im Speicher erzeugen ===
// Nachreview E159 (observe/enforce): Ausgangspunkt ist die bisherige Include-Liste; nur zur Entfernung freigegebene
// Includes entfallen, alle übrigen bleiben an ihrer Position, nicht eingebundene Dateien werden nie neu eingebunden.
// Modus off: bisherige Bildung aus den behaltenen .conf-Dateien (unverändert).
$oldIncludes = zonesConfIncludes((string)$oldZonesConf);
$buildZonesConf = static function (array $removeSet) use ($as2, $keepPaths, $oldIncludes): string {
    $includes = [];
    foreach ($as2 ? $oldIncludes : $keepPaths as $path) {
        if (!$as2 || !isset($removeSet[$path])) {
            $includes[] = 'include "' . $path . '";';
        }
    }
    return implode("\n", $includes) . "\n";
};
// Kandidaten: Basisname => nachgewiesener Zonenname (Regel a) bzw. null (Regel b; im Modus off alle Verwaisten)
$candidates = [];
foreach ($orphanConfFiles as $base => $file) {
    if (!isset($retained[$base])) {
        $candidates[$base] = $as2 ? ($verifyNames['names'][(string)$base]['name'] ?? null) : null;
    }
}
// Die Sicherung der bisherigen zones.conf (für Rollback) liegt bereits vollständig gelesen vor (E98, oben).

// === E160 (observe/enforce): Vorgang beginnen – Voraussetzungen je Kandidat (E162), Sicherungen und Journal dauerhaft ===
$txn = null;
if ($as2) {
    // Review E162: ursprünglicher Pfad der Auflistung (Symlink-Prüfung vor der Auflösung) und realpath
    $confReal = [];
    foreach ($candidates as $base => $name) {
        $confReal[(string)$base] = ['path' => $orphanConfFiles[$base], 'real' => $orphanReal[$base]];
    }
    $begin = cleanupBegin($config, $confReal, $zonesConfPath, $zonesConfExisted, $zonesConfExisted ? (string)$oldZonesConf : null, $oldZonesConfPerms);
    foreach ($begin['retained'] as $base => $why) {
        $retained[$base] = $why;
        unset($candidates[$base]);
    }
    $txn = $begin['txn'];
    if ($candidates === []) {
        $respondRetained();   // nichts verändert
    }
}

// Rückführung vor dem Festschreibpunkt: observe/enforce über das Journal (zones.conf und Originale, E163), Modus off wie
// bisher (nur zones.conf)
$restoreAll = static function () use (&$txn, $config, $zonesConfExisted, $zonesConfPath, $oldZonesConf, $oldZonesConfPerms): bool {
    if ($txn !== null) {
        $txn = null;
        return agentCleanupRecover($config)['state'] === 'recovered';
    }
    $restored = $zonesConfExisted
        ? writeTextFileAtomic($zonesConfPath, $oldZonesConf, $oldZonesConfPerms)
        : (pathState($zonesConfPath) === 'absent' || @unlink($zonesConfPath));   // E99
    // AS1: wiederhergestellten Zustand dauerhaft machen
    return $restored && syncDirectory(dirname($zonesConfPath));
};
$failRollback = static function (string $what) use ($releaseLock): never {
    error_log("[zone_cleanup] ROLLBACK FEHLGESCHLAGEN: $what");
    $releaseLock();
    sendJsonResponse(500, [
        'status' => 'error',
        'message' => "$what – Rückführung fehlgeschlagen, manuelle Prüfung der BIND-Konfiguration erforderlich (Sicherungen bleiben erhalten). Keine Orphans entfernt, kein Reload.",
        'rollback' => 'failed',
        'code' => 'orphan_unresolved',
        'effect' => 'unknown'
    ]);
};

// Nachreview E159: höchstens zwei Runden aus Schreiben, Preflight und Entfernungsnachweis. Nicht bestätigte Kandidaten
// werden behalten (Original und Include zurück); bleibt kein Kandidat bzw. scheitert auch die zweite Runde, wird der
// Vorgang vollständig zurückgeführt und nichts entfernt.
for ($round = 1; ; $round++) {
    $removeSet = [];
    foreach ($candidates as $base => $name) {
        $removeSet[$orphanReal[$base]] = true;
    }
    $zonesConfContent = $buildZonesConf($removeSet);

    // === C: zones.conf atomar ersetzen (Temp-Datei im selben Verzeichnis + rename) ===
    // Bei Fehler bleibt die bisherige zones.conf unverändert. E160: Mit Journal wird der Vorgang zurückgeführt (auch die
    // zones.conf und die Sentinels einer ersten Runde).
    if (!writeTextFileAtomic($zonesConfPath, $zonesConfContent)) {
        if ($txn !== null && !$restoreAll()) {
            $failRollback('Fehler beim Schreiben von zones.conf');
        }
        $releaseLock();
        sendJsonResponse(500, ['status' => 'error', 'message' => 'Fehler beim Schreiben von zones.conf']);
    }

    // === Verbindlicher named-checkconf-Preflight – VOR dem Löschen der Orphans und vor dem Reload ===
    $preflight = $as2 ? agentCheckconfTimed($config) : checkBindConfig();
    if (!$preflight['ok']) {
        $preflightTimeout = $as2 && $preflight['status'] !== 'ok';
        // Alte zones.conf wiederherstellen (atomar) bzw. entfernen, falls sie vorher nicht existierte (E160: über das
        // Journal einschließlich der Originale einer früheren Runde). Es wurden noch keine Orphan-Dateien gelöscht; kein Reload.
        $restored = $restoreAll();

        if (!$restored) {
            error_log('[zone_cleanup] ROLLBACK FEHLGESCHLAGEN: zones.conf konnte nach named-checkconf-Fehler nicht wiederhergestellt werden');
            $releaseLock();
            sendJsonResponse(500, [
                'status' => 'error',
                'message' => 'named-checkconf fehlgeschlagen und Wiederherstellung der zones.conf fehlgeschlagen – manuelle Prüfung der BIND-Konfiguration erforderlich. Keine Orphans entfernt, kein Reload.',
                'rollback' => 'failed',
                'check_output' => trim($preflight['output']),
                'exit_code' => $preflight['exit_code']
            ] + ($as2 ? ['effect' => 'unknown'] : []));
        }

        // Diagnose: Ist der wiederhergestellte vorherige Zustand gültig? (löst keinen Reload aus)
        $previous = $as2 ? agentCheckconfTimed($config) : checkBindConfig();
        $message = 'BIND-Konfigurationsprüfung (named-checkconf) fehlgeschlagen – zones.conf wiederhergestellt, keine Orphans entfernt, kein Reload';
        $response = [
            'status' => 'error',
            'check_output' => trim($preflight['output']),
            'exit_code' => $preflight['exit_code'],
            'rollback' => 'ok',
            'previous_config_valid' => $previous['ok'],
            'removed_conf' => [],
            'removed_zone_files' => []
        ];
        if (!$previous['ok']) {
            $message .= ' (Hinweis: auch der wiederhergestellte vorherige Zustand ist laut named-checkconf ungültig)';
            $response['previous_check_output'] = trim($previous['output']);
        }
        $response['message'] = $message;
        if ($as2) {
            $response['effect'] = 'none';   // zones.conf nachweislich wiederhergestellt, nichts gelöscht, kein Reload
            if ($preflightTimeout) {
                $response['code'] = 'check_timeout';
                $response['message'] = 'BIND-Konfigurationsprüfung nicht abgeschlossen (Frist) – zones.conf wiederhergestellt, keine Orphans entfernt, kein Reload';
            }
        }

        $releaseLock();
        sendJsonResponse($as2 && $preflightTimeout ? 503 : 422, $response);
    }

    if (!$as2) {
        break;
    }
    // === E160: Endzustand nach dem Entfernen nachstellen – Kandidaten-.conf durch Sentinels ersetzen ===
    if (!cleanupPlaceSentinels($txn, array_keys($candidates))) {
        foreach ($candidates as $base => $name) {
            $retained[$base] = 'recovery_io_failed';
        }
        if (!$restoreAll()) {
            $failRollback('Sentinel nicht setzbar');
        }
        $respondRetained();
    }
    // === Nachreview E159, E160–E164: Entfernungsnachweis am nachgestellten Endzustand ===
    $failing = agentRemovalProof($config, $verifyNames['pre'] ?? ['zones' => [], 'directory' => null], $candidates,
        cleanupIdent($txn, array_keys($candidates)));
    if ($failing === []) {
        break;
    }
    foreach ($failing as $base => $why) {
        $retained[$base] = $why;
        unset($candidates[$base]);
    }
    // Vor einer weiteren Runde alle Sentinels zurück: Preflight und Nachweis jeder Runde beginnen mit den Originalen
    // (BIND meldet ggf. nur den ersten noch eingebundenen Sentinel; die übrigen prüft erst die nächste Runde)
    $restoredOk = true;
    foreach (array_keys($txn['placed']) as $base) {
        $restoredOk = $restoredOk && cleanupRestoreConf($txn, (string)$base);
    }
    if (!$restoredOk || $candidates === [] || $round >= 2) {
        foreach ($candidates as $base => $name) {
            $retained[$base] = 'removal_proof_incomplete';
        }
        // vollständige Rückführung; es wurde noch nichts gelöscht, kein Reload
        if (!$restoreAll()) {
            $failRollback('Entfernung der Verwaisten nicht nachgewiesen');
        }
        $respondRetained();
    }
}

// === E160: Festschreibpunkt (Journal committed, dauerhaft) – erst danach wird gelöscht ===
$applied = null;
if ($txn !== null) {
    $commit = cleanupCommit($txn, array_keys($candidates), $zonesConfPath);
    if ($commit === 'unchanged') {
        foreach ($candidates as $base => $name) {
            $retained[$base] = 'recovery_io_failed';
        }
        if (!$restoreAll()) {
            $failRollback('Festschreiben nicht möglich');
        }
        $respondRetained();
    }
    if ($commit === 'unknown') {
        // Journal geschrieben, Dauerhaftigkeit nicht bestätigt: nichts löschen; der nächste Aufruf schließt den Vorgang
        // ab (Journal festgeschrieben) bzw. führt ihn zurück (Journal nach einem Absturz noch prepared)
        error_log('[zone_cleanup] Festschreibpunkt nicht dauerhaft bestätigt – Abschluss beim nächsten Aufruf');
        $releaseLock();
        sendJsonResponse(500, [
            'status' => 'error',
            'message' => 'Festschreiben des Cleanups nicht dauerhaft bestätigt – Abschluss beim nächsten Aufruf, kein Reload',
            'code' => 'cleanup_incomplete',
            'removed_conf' => [],
            'removed_zone_files' => [],
            'effect' => 'unknown'
        ]);
    }
    $applied = cleanupApplyCommitted($config, $txn['journal']);
}

// === D: erst jetzt pro Orphan zuerst die exakt gepaarte db.<zone>, danach die verwaiste .conf entfernen ===
// Reihenfolge db vor .conf: Die verwaiste .conf ist der einzige Orphan-Marker (db.* wird bewusst nicht
// gescannt). Scheitert das Löschen der db-Datei, bleibt die .conf bestehen, damit der nächste Cleanup
// denselben Orphan erneut erkennt und erneut versucht.
$removedConf = [];
$removedZoneFiles = [];
$errors = [];
$zoneResults = [];   // AS2a: Ergebnis je Zone (conf/file: removed | absent | kept | unknown)
foreach ($orphanConfFiles as $base => $confFile) {
    $zoneFile = "$zoneDir/db.$base";
    $zr = ['zone' => $base, 'conf' => 'kept', 'file' => 'kept'];
    if (isset($retained[$base]) && $retained[$base] === 'zone_file_unverifiable') {
        // E99 (Vertrag wie bisher): Zonendatei nicht prüfbar ⇒ .conf bleibt Marker, Ergebnis unknown; E160 prüft das vor
        // jeder Änderung, es wurde nichts verändert
        $errors[] = 'Verwaiste Zonendatei nicht prüfbar: ' . basename($zoneFile);
        $zr['file'] = 'unknown';
        $zoneResults[] = $zr;
        continue;
    }
    if (isset($retained[$base])) {
        // E128 (E159): nicht eindeutig zugeordnet bzw. nicht eingebunden ⇒ nichts entfernen
        $errors[] = "Verwaiste Zone nicht eindeutig zugeordnet, behalten: $base ({$retained[$base]})";
        $zoneResults[] = $zr;
        continue;
    }
    if ($applied !== null) {
        // E160: nach dem Festschreibpunkt über das Journal entfernt (db.<base> zuerst, dann Sentinel; Merker wie E99)
        $a = $applied['zones'][(string)$base] ?? ['conf' => 'unknown', 'file' => 'unknown', 'error' => 'conflict'];
        $zr['conf'] = $a['conf'];
        $zr['file'] = $a['file'];
        if ($a['file'] === 'removed') {
            $removedZoneFiles[] = basename($zoneFile);
        }
        if ($a['conf'] === 'removed') {
            $removedConf[] = basename($confFile);
        }
        $msg = match ($a['error']) {
            null => null,
            'db_unverifiable' => 'Verwaiste Zonendatei nicht prüfbar: ' . basename($zoneFile),
            'db_unlink' => 'Verwaiste Zonendatei konnte nicht entfernt werden: ' . basename($zoneFile),
            'db_foreign' => 'Verwaiste Zonendatei nach dem Nachweis verändert, behalten: ' . basename($zoneFile),
            'conf_unlink' => 'Verwaiste Konfigurationsdatei konnte nicht entfernt werden: ' . basename($confFile),
            'not_durable' => "Festschreibpunkt nicht dauerhaft bestätigt, nichts entfernt: $base",
            default => "Verwaiste Zone nicht eindeutig abschließbar, behalten: $base",
        };
        if ($msg !== null) {
            $errors[] = $msg;
        }
        $zoneResults[] = $zr;
        continue;
    }
    // E99: Prüffehler ⇒ .conf als Orphan-Marker behalten (Retry beim nächsten Cleanup), nie als "entfernt" werten
    $zoneFileState = pathState($zoneFile);
    if ($zoneFileState === 'error') {
        $errors[] = "Verwaiste Zonendatei nicht prüfbar: " . basename($zoneFile);
        $zr['file'] = 'unknown';
        $zoneResults[] = $zr;
        continue;
    }
    if ($zoneFileState === 'present') {
        if (!@unlink($zoneFile) && ($after = pathState($zoneFile)) !== 'absent') {
            // .conf als Orphan-Marker behalten → Retry beim nächsten Cleanup
            $errors[] = "Verwaiste Zonendatei konnte nicht entfernt werden: " . basename($zoneFile);
            $zr['file'] = $after === 'present' ? 'kept' : 'unknown';
            $zoneResults[] = $zr;
            continue;
        }
        $removedZoneFiles[] = basename($zoneFile);
        $zr['file'] = 'removed';
    } else {
        $zr['file'] = 'absent';
    }

    if (!@unlink($confFile) && ($after = pathState($confFile)) !== 'absent') {
        // Bereits entfernte db-Datei wird nicht wiederhergestellt
        $errors[] = "Verwaiste Konfigurationsdatei konnte nicht entfernt werden: " . basename($confFile);
        $zr['conf'] = $after === 'present' ? 'kept' : 'unknown';
        $zoneResults[] = $zr;
        continue;
    }
    $removedConf[] = basename($confFile);
    $zr['conf'] = 'removed';
    $zoneResults[] = $zr;
}
if ($applied !== null && $applied['pending']) {
    $errors[] = 'Cleanup nicht vollständig abgeschlossen – Abschluss beim nächsten Aufruf (Wiederherstellungsbereich)';
}

// === AS1: Änderungen dauerhaft machen (fsync der Verzeichnisse) vor dem Reload ===
// Der Bestand ist bereits verändert; ein Fehler macht den Cleanup unvollständig (Fehlerantwort mit "rndc").
if (!syncDirectories([$confDir, $zoneDir, dirname($zonesConfPath)])) {
    $errors[] = 'Änderungen nicht dauerhaft bestätigt (fsync des Verzeichnisses fehlgeschlagen)';
}

// === E: genau ein BIND-Reload (zones.conf includiert die Orphans bereits nicht mehr) ===
if ($as2) {
    // AS2a (E93, E117): Exit-Code und Frist. zones.conf ist hier bereits ersetzt (nachgewiesene Änderung) – die
    // Wirkung ist daher nie none (Vorrangregel in cleanupAggregateEffect). Kein Rollback.
    $reload = agentReloadTimed($config);
    // AS2b (E92, E119, E122, E124): Nachweis der Entfernung unter der Agent-Sperre
    // E128 (E159): behaltene Verwaiste werden nicht auf Entfernung geprüft (Ergebnis unknown mit dem Behaltgrund)
    $verifyFor = $verifyNames['names'];
    foreach ($retained as $base => $why) {
        $verifyFor[(string)$base] = ['name' => null, 'reason' => $why];
    }
    $removal = agentVerifyRemoved($config, $verifyFor, $reload['status'], microtime(true));
    $releaseLock();
    foreach ($zoneResults as &$zr) {
        $vr = $removal['zones'][$zr['zone']] ?? ['name' => null, 'served' => 'unknown', 'served_reason' => 'zone_name_unresolved'];
        if (isset($retained[$zr['zone']])) {
            $vr['name'] = $verifyNames['names'][(string)$zr['zone']]['name'] ?? null;
        }
        $zr['name'] = $vr['name'];
        $zr['served'] = $vr['served'];
        $zr['served_reason'] = $vr['served_reason'];
    }
    unset($zr);
    $verificationMeta = $removal['meta'] + ['name_proof' => $verifyNames['proof']];
    $effect = cleanupAggregateEffect(true, $zoneResults);
    $reloadReport = ['status' => $reload['status'], 'exit_code' => $reload['exit_code']];
    if (!empty($errors) || $reload['status'] !== 'ok') {
        $codeMap = ['timeout' => 'reload_timeout', 'not_started' => 'reload_not_started', 'failed' => 'reload_failed'];
        sendJsonResponse(500, [
            'status' => 'error',
            'message' => !empty($errors) ? 'Zonen-Cleanup unvollständig: nicht alle verwaisten Dateien konnten entfernt werden.'
                : 'Verwaiste Zonen entfernt, BIND-Reload nicht erfolgreich – Ladezustand unbestimmt',
            'code' => !empty($errors) ? 'cleanup_incomplete' : $codeMap[$reload['status']],
            'errors' => $errors,
            'removed_conf' => $removedConf,
            'removed_zone_files' => $removedZoneFiles,
            'rndc' => $reload['output'],
            'effect' => $effect,
            'rollback' => 'not_attempted',
            'zones' => $zoneResults,
            'reload' => $reloadReport
        ] + ($reload['status'] !== 'ok' ? ['bind_state' => 'unknown'] : []) + ['verification' => $verificationMeta]);
    }
    sendJsonResponse(200, [
        'status' => 'success',
        'message' => 'Verwaiste Zonen entfernt, zones.conf neu geschrieben.',
        'removed_conf' => $removedConf,
        'removed_zone_files' => $removedZoneFiles,
        'rndc' => $reload['output'],
        'effect' => $effect,
        'zones' => $zoneResults,
        'reload' => $reloadReport,
        'verification' => $verificationMeta
    ]);
}
$rndcOutput = reloadBind();

// === F: Lock freigeben ===
$releaseLock();

if (!empty($errors)) {
    sendJsonResponse(500, [
        'status' => 'error',
        'message' => 'Zonen-Cleanup unvollständig: nicht alle verwaisten Dateien konnten entfernt werden.',
        'errors' => $errors,
        'removed_conf' => $removedConf,
        'removed_zone_files' => $removedZoneFiles,
        'rndc' => trim($rndcOutput)
    ]);
}

sendJsonResponse(200, [
    'status' => 'success',
    'message' => 'Verwaiste Zonen entfernt, zones.conf neu geschrieben.',
    'removed_conf' => $removedConf,
    'removed_zone_files' => $removedZoneFiles,
    'rndc' => trim($rndcOutput)
]);
