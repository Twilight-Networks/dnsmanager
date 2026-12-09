<?php
/**
 * Datei: tests/ui/h3e.php
 * Zweck: Regressionstests der zonenbezogenen History-Integration und des Synchronisationsstatus H3e (docs/ui/H3E.md,
 *        Testfallmatrix) gegen die isolierte Testkopie der UI-Golden-Basis (php-cgi als www-data, Datenbank dnsmgr_uig_app).
 *
 * Gruppen: A Einstiege und Zonenfilter, B Berechtigung und Informationsschutz, C fachliche Darstellung gegen das
 * Core-Orakel, S History-Sitzungsschlüssel, R Darstellung ohne Datenbank (alle Zustände, Gründe, Rückstände, Escaping,
 * Feldkataloge), G statisch, H Performance und Schreibfreiheit. H3E_ONLY=A,B,… beschränkt; H3E_ISO=RC führt die
 * Web-Requests unter READ COMMITTED aus (Sitzungsisolation der Testkopie wie H3d).
 *
 * Testdaten: h3d_scenario.php und h3e_scenario.php über die echten Schreibpfade; einmal je Lauf erzeugt, in
 * dnsmgr_uig_h3e gesichert und vor jeder Gruppe wiederhergestellt. Zustände, Gründe, P und Head stammen aus dem Core
 * (in-process, nur lesend) als Orakel; geprüft wird, dass die Oberfläche genau diese Werte darstellt und nichts ableitet.
 *
 * Aufruf (über run.sh h3e): php h3e.php <Harness-Repo-Verzeichnis>
 */
require __DIR__ . '/lib.php';

const H3E_DB = 'dnsmgr_uig_h3e';
const COUNT_DIR = T . '/h3d-count';
const TOKEN_LEN = 395;
$REPO = $argv[1] ?? dirname(__DIR__, 2);
$ISO = getenv('H3E_ISO') === 'RC' ? 'RC' : 'RR';
$ONLY = array_values(array_filter(explode(',', (string)getenv('H3E_ONLY'))));
$G = static fn (string $g): bool => $ONLY === [] || in_array($g, $ONLY, true);
$RES = ['pass' => 0, 'fail' => 0, 'failed' => []];

function ok(bool $c, string $id, string $msg): void
{
    global $RES, $ISO;
    $c ? $RES['pass']++ : $RES['fail']++;
    if (!$c) {
        $RES['failed'][] = $id;
    }
    fwrite(STDOUT, sprintf("%s %s [%s] %s\n", $c ? 'PASS' : 'FAIL', $id, $ISO, $msg));
}

/* ================================================================ Vorbereitung (wie H3d, nur Testkopie) */

function h3ePrepare(): void
{
    $f = APP . '/web/inc/app/AppBootstrap.php';
    $s = (string)file_get_contents($f);
    if (!str_contains($s, 'H3dCountingPDO')) {
        $new = preg_replace('/return new PDO\(\$dsn, DB_USER, DB_PASS, \[(.*?)\]\);/s',
            '$h3dCls = class_exists(\'H3dCountingPDO\', false) ? \'H3dCountingPDO\' : \'PDO\'; $h3dPdo = new $h3dCls($dsn, DB_USER, DB_PASS, [$1]);'
            . ' if (getenv(\'H3D_ISO\') === \'RC\') { $h3dPdo->exec(\'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED\'); } return $h3dPdo;', $s, 1, $n);
        if ($n !== 1) {
            fwrite(STDERR, "ABBRUCH: AppBootstrap der Testkopie nicht anpassbar\n");
            exit(1);
        }
        file_put_contents($f, $new);
    }
    @mkdir(T . '/h3d-ini', 0755);
    copy(__DIR__ . '/h3d_count.php', T . '/h3d_count.php');
    chmod(T . '/h3d_count.php', 0644);
    file_put_contents(T . '/h3d-ini/zz-h3d-count.ini', 'auto_prepend_file=' . T . "/h3d_count.php\n");
    chmod(T . '/h3d-ini/zz-h3d-count.ini', 0644);
    if (!is_dir(COUNT_DIR)) {
        mkdir(COUNT_DIR, 0700);
        chown(COUNT_DIR, 'www-data');
    }
}

function tables(string $db): array
{
    return $GLOBALS['root']->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$db' AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")
        ->fetchAll(PDO::FETCH_COLUMN);
}

function restore(): void
{
    $r = $GLOBALS['root'];
    $r->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach (tables(H3E_DB) as $t) {
        $r->exec('DELETE FROM `' . DB . "`.`$t`");
        $r->exec('INSERT INTO `' . DB . "`.`$t` SELECT * FROM `" . H3E_DB . "`.`$t`");
    }
    $r->exec('SET FOREIGN_KEY_CHECKS=1');
    foreach (glob(T . '/sess/sess_*') ?: [] as $f) {
        unlink($f);
    }
}

function checksums(): array
{
    $out = [];
    foreach (tables(DB) as $t) {
        $out[$t] = $GLOBALS['root']->query('CHECKSUM TABLE `' . DB . "`.`$t`")->fetch(PDO::FETCH_NUM)[1];
    }
    return $out;
}

function get(array &$c, string $path, bool $count = false): array
{
    global $ISO;
    $env = ['H3D_ISO' => $ISO];
    $file = null;
    if ($count) {
        $file = COUNT_DIR . '/req-' . bin2hex(random_bytes(6)) . '.json';
        $env += ['PHP_INI_SCAN_DIR' => ':' . T . '/h3d-ini', 'H3D_COUNT_FILE' => $file];
    }
    $r = cgi('GET', $path, '', $c, $env);
    if ($file !== null) {
        clearstatcache();
        $r['count'] = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        @unlink($file);
    }
    return $r;
}

function dec(string $s): string
{
    return html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function text(string $html): string
{
    return preg_replace('/\s+/u', ' ', dec(strip_tags(preg_replace('#<script\b[^>]*>.*?</script>#s', '', $html))));
}

function hrefs(string $html): array
{
    preg_match_all('#\bhref="([^"]*)"#', $html, $m);
    return array_map('dec', $m[1]);
}

function queryOf(string $url): array
{
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    return $q;
}

/** Karte (section.dm-card) mit Überschrift $title */
function card(string $html, string $title): ?string
{
    foreach (explode('<section class="dm-card"', $html) as $part) {
        if (str_contains($part, '<h2 class="dm-card-title">' . htmlspecialchars($title, ENT_QUOTES) . '</h2>')) {
            return $part;
        }
    }
    return null;
}

/** Texte der Chips (dm-chip) eines Ausschnitts */
function chips(string $html): array
{
    preg_match_all('#<span class="dm-chip dm-chip-[a-z]+">(?:<svg.*?</svg>)?(.*?)</span>#s', $html, $m);
    return array_map(static fn (string $x): string => trim(text($x)), $m[1]);
}

/** Zeilen (Zellentexte) eines tbody */
function tableRows(string $html): array
{
    $out = [];
    if (!preg_match('#<tbody>(.*?)</tbody>#s', $html, $tb)) {
        return [];
    }
    preg_match_all('#<tr>(.*?)</tr>#s', $tb[1], $rows);
    foreach ($rows[1] as $r) {
        preg_match_all('#<td[^>]*>(.*?)</td>#s', $r, $cells);
        $out[] = array_map(static fn (string $x): string => trim(text($x)), $cells[1]);
    }
    return $out;
}

function sessEdit(array $c, ?callable $fn = null): array
{
    $sid = $c['twl_dnsmgr_sid'] ?? '';
    session_save_path(T . '/sess');
    session_id($sid);
    @session_start(['use_cookies' => 0, 'use_strict_mode' => 0]);
    if ($fn !== null) {
        $fn($_SESSION);
    }
    $data = $_SESSION;
    $fn !== null ? session_write_close() : session_abort();
    return $data;
}

/* ================================================================ Core-Orakel (in-process, nur lesend) */

foreach (['Actor', 'ZoneAccess', 'ActorAccess', 'history/HistoryRefSealer', 'history/HistoryTime', 'history/ZoneHistoryReadService',
    'publish/PublishHistoryReadService', 'publish/ZoneSyncReadService'] as $f) {
    require_once APP . "/web/inc/app/$f.php";
}
$ORACLE_PDO = new PDO('mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=' . DB . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$ADMIN = new Actor(1, 'u0admin', 'admin', '192.0.2.57', 'web');
$ZONEADMIN = new Actor(2, 'u0zone', 'zoneadmin', '192.0.2.57', 'web');
$ORACLE_KEY = HistoryRefSealer::generateKey();

function syncOracle(Actor $a, ?int $zone): ?array
{
    global $ORACLE_PDO, $ORACLE_KEY;
    $s = new ZoneSyncReadService($ORACLE_PDO, new ZoneAccess($ORACLE_PDO), new ActorAccess($ORACLE_PDO), null, new HistoryRefSealer($ORACLE_KEY));
    return $zone === null ? $s->listZoneSyncOverview($a) : $s->getZoneSync($a, $zone);
}

/** Lauf-ID eines versiegelten Laufverweises des Orakels */
function oracleRun(Actor $a, string $ref): int
{
    global $ORACLE_KEY;
    return (int)(new HistoryRefSealer($ORACLE_KEY))->open(PublishHistoryReadService::REF_RUN, $a, $ref)['i'];
}

function headOracle(Actor $a, int $zone): ?array
{
    global $ORACLE_PDO;
    $s = new HistoryRefSealer(HistoryRefSealer::generateKey());
    $pub = new PublishHistoryReadService($ORACLE_PDO, new ZoneAccess($ORACLE_PDO), new ActorAccess($ORACLE_PDO), $s);
    $l = (new ZoneHistoryReadService($ORACLE_PDO, new ZoneAccess($ORACLE_PDO), new ActorAccess($ORACLE_PDO), $s, null, $pub))->listZoneRevisions($a, $zone, null, 1);
    $h = $l['items'][0] ?? null;
    return is_array($h) && $h['isHead'] ? $h : null;
}

$LANG_DE = require APP . '/web/lang/de.php';
/** Erwartete Bezeichnung eines Codes (Schlüssel history_<gruppe>_<code>) */
function lbl(string $group, ?string $code): string
{
    global $LANG_DE;
    return $code === null ? '–' : (string)($LANG_DE['history_' . $group . '_' . $code] ?? '##fehlt:' . $group . '_' . $code);
}

/* ================================================================ Lauf */

fwrite(STDOUT, "H3e – zonenbezogene History und Synchronisationsstatus ($ISO)\n");
h3ePrepare();
$scenarioFile = T . '/h3e-scenario.json';
$haveSnapshot = in_array(H3E_DB, $GLOBALS['root']->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN), true) && is_file($scenarioFile);
if (getenv('H3E_SCENARIO_ONLY') === '1') {
    // Screenshot-Modus (run.sh serve mit UIG_H3E_DATA=1): beide Szenarien ohne Zurücksetzen und ohne Tests
    passthru('php ' . escapeshellarg(__DIR__ . '/h3d_scenario.php') . ' ' . escapeshellarg(T . '/h3d-scenario.json'), $rc);
    if ($rc === 0) {
        passthru('php ' . escapeshellarg(__DIR__ . '/h3e_scenario.php') . ' ' . escapeshellarg($scenarioFile), $rc);
    }
    exit($rc);
}
if (!$haveSnapshot) {
    resetDb();
    $t0 = microtime(true);
    foreach (['h3d_scenario.php' => T . '/h3d-scenario.json', 'h3e_scenario.php' => $scenarioFile] as $script => $file) {
        $o = [];
        exec('php ' . escapeshellarg(__DIR__ . '/' . $script) . ' ' . escapeshellarg($file) . ' 2>&1', $o, $rc);
        fwrite(STDOUT, implode("\n", $o) . "\n");
        if ($rc !== 0) {
            fwrite(STDERR, "ABBRUCH: Szenario $script (Exit $rc)\n");
            exit(1);
        }
    }
    fwrite(STDOUT, sprintf("Szenarien erzeugt in %.1f s\n", microtime(true) - $t0));
    $r = $GLOBALS['root'];
    $r->exec('DROP DATABASE IF EXISTS `' . H3E_DB . '`');
    $r->exec('CREATE DATABASE `' . H3E_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    foreach (tables(DB) as $t) {
        $r->exec('CREATE TABLE `' . H3E_DB . "`.`$t` LIKE `" . DB . "`.`$t`");
        $r->exec('INSERT INTO `' . H3E_DB . "`.`$t` SELECT * FROM `" . DB . "`.`$t`");
    }
}
$S = json_decode((string)file_get_contents($scenarioFile), true);
$SD = json_decode((string)file_get_contents(T . '/h3d-scenario.json'), true);
$Z = $S['zones'];
$DELETED = (int)$SD['zones']['deleted'];
$NF_TEXT = 'Eintrag nicht verfügbar';
restore();
$OV_A = syncOracle($ADMIN, null);
$states = array_count_values(array_column($OV_A['items'], 'state'));
ksort($states);
fwrite(STDOUT, 'Zustände im Szenario (admin): ' . json_encode(array_map(static fn ($i) => $i['zoneName'] . '=' . $i['state'] . '/' . ($i['reason'] ?? '-')
    . ' ' . $i['rule'] . ' [' . implode(',', array_map(static fn ($t) => $t['serverName'] . ':' . $t['rule'] . ':' . $t['reasonInternal'], $i['targets'])) . ']', $OV_A['items'])) . "\n");

/* ================================================================ A Einstiege und Zonenfilter */
if ($G('A')) {
    restore();
    $a = session('admin');
    $zp = get($a, 'pages/zones.php');
    $hist = array_values(array_filter(hrefs($zp['body']), static fn (string $h): bool => str_starts_with($h, 'pages/history.php')));
    $expect = [];
    foreach ($OV_A['items'] as $i) {
        $expect[] = 'pages/history.php?zone=' . $i['zoneId'];
    }
    sort($hist);
    sort($expect);
    // ein Menüeintrag pages/history.php plus je Zone genau ein Einstieg mit dem Zonenfilter
    $perZone = array_values(array_filter($hist, static fn (string $h): bool => $h !== 'pages/history.php'));
    ok($zp['status'] === 200 && $perZone === $expect && in_array('pages/history.php?zone=' . $Z['rev'], $perZone, true), 'EA01',
        'Zonenliste admin: je Zone (Forward und Reverse) genau ein History-Einstieg mit Zonen-ID ' . json_encode($perZone));
    $syncLinks = array_values(array_filter(hrefs($zp['body']), static fn (string $h): bool => str_starts_with($h, 'pages/zone_sync.php')));
    sort($syncLinks);
    ok($syncLinks === array_map(static fn ($h) => str_replace('pages/history.php?zone=', 'pages/zone_sync.php?zone=', $h), $expect), 'EA02',
        'Zonenliste admin: je Zone genau ein Link auf die Synchronisationsdetails');
    $z = session('zoneadmin');
    $zz = get($z, 'pages/zones.php');
    $zh = array_values(array_filter(hrefs($zz['body']), static fn (string $h): bool => preg_match('#^pages/(history|zone_sync)\.php\?zone=#', $h) === 1));
    ok($zz['status'] === 200 && $zh === ['pages/zone_sync.php?zone=1', 'pages/history.php?zone=1'], 'EA03', 'Zonenliste zoneadmin: nur Einstiege der eigenen Zone ' . json_encode($zh));
    $rec = [];
    foreach (['fwd' => [$a, 1], 'rev' => [$a, $Z['rev']], 'za' => [$z, 1]] as $k => [$c, $id]) {
        $b = get($c, 'pages/records.php?zone_id=' . $id)['body'];
        $rec[$k] = in_array('pages/history.php?zone=' . $id, hrefs($b), true) && in_array('pages/zone_sync.php?zone=' . $id, hrefs($b), true)
            && preg_match('#<div class="dm-page-actions">.*pages/history\.php\?zone=' . $id . '#s', $b) === 1;
    }
    ok($rec === ['fwd' => true, 'rev' => true, 'za' => true], 'EA04', 'Record-Ansicht (Forward, Reverse, zoneadmin): Einstiege History und Synchronisation im Seitenkopf ' . json_encode($rec));
    $sel = [];
    foreach (['admin-rev' => [$a, $Z['rev']], 'admin-fwd' => [$a, 1], 'zoneadmin' => [$z, 1]] as $k => [$c, $id]) {
        $h = get($c, 'pages/history.php?zone=' . $id);
        $sel[$k] = $h['status'] === 200 && preg_match('#<select[^>]*name="zone"[^>]*>.*?<option value="' . $id . '" selected>#s', $h['body']) === 1;
    }
    ok($sel === ['admin-rev' => true, 'admin-fwd' => true, 'zoneadmin' => true], 'EA05', 'History-Einstieg: Zonenfilter der zentralen Liste vorausgewählt ' . json_encode($sel));
    $s = get($a, 'pages/zone_sync.php?zone=1')['body'];
    ok(preg_match('#<a href="pages/zones.php" class="[^"]*active#', $s) === 1
        && preg_match('#<span class="here" aria-current="page">Synchronisation</span>#', $s) === 1
        && str_contains($s, '<span class="sep" aria-hidden="true">/</span><a href="pages/zones.php">'), 'EA06', 'Synchronisationsdetails: Navigation Zonen aktiv, Pfad Zonen / Synchronisation');
    $links = hrefs($s);
    ok(in_array('pages/history.php?zone=1', $links, true) && in_array('pages/records.php?zone_id=1', $links, true) && in_array('pages/zones.php', $links, true), 'EA07',
        'Synchronisationsdetails: Rückweg zu Zonen, Einträge und History der Zone');
}

/* ================================================================ B Berechtigung und Informationsschutz */
if ($G('B')) {
    restore();
    $anon = [];
    $r = get($anon, 'pages/zone_sync.php?zone=1');
    ok($r['status'] === 302 && str_ends_with((string)$r['location'], '/login.php') && trim($r['body']) === '', 'EB01', 'anonym: 302 zur Anmeldung ohne Inhalt');
    $z = session('zoneadmin');
    $nf = get($z, 'pages/zone_sync.php?zone=999');
    $variants = ['zone=2', 'zone=' . $Z['rev'], 'zone=' . $Z['teil'], 'zone=' . $DELETED, 'zone=abc', 'zone=0', 'zone=01', 'zone[]=1', 'zone=' . str_repeat('9', 12), ''];
    $res = [];
    foreach ($variants as $v) {
        $x = get($z, 'pages/zone_sync.php' . ($v === '' ? '' : '?' . $v));
        $res[$v] = $x['status'] === 404 && text($x['body']) === text($nf['body']) && str_contains($x['body'], $NF_TEXT);
    }
    ok($nf['status'] === 404 && !in_array(false, $res, true), 'EB02', 'zoneadmin: fremde, gelöschte, nicht vorhandene Zone und ungültige Parameter einheitlich 404 ' . json_encode($res));
    $leak = [];
    foreach (['other.u0.test', 'h3e-teil', 'h3e-neu', 'h3d-geloescht', 'in-addr.arpa'] as $needle) {
        foreach ($variants as $v) {
            if (str_contains(get($z, 'pages/zone_sync.php?' . $v)['body'], $needle)) {
                $leak[] = "$v:$needle";
            }
        }
    }
    ok($leak === [], 'EB03', 'zoneadmin: keine fremden Zonennamen in Nicht-verfügbar-Antworten ' . json_encode($leak));
    $a = session('admin');
    $d = get($a, 'pages/zone_sync.php?zone=' . $DELETED);
    $do = syncOracle($ADMIN, $DELETED);
    ok($d['status'] === 200 && $do['deleted'] === true && str_contains(text($d['body']), 'h3d-geloescht.u0.test') && str_contains(text($d['body']), 'Die Zone ist gelöscht.')
        && card($d['body'], 'Zielserver') === null && !in_array('pages/records.php?zone_id=' . $DELETED, hrefs($d['body']), true), 'EB04',
        'admin: gelöschte Zone mit Zustand „Gelöscht“, ohne Ziele und ohne Link auf die Einträge');
    // Entzug zwischen Übersicht und Details
    $z = session('zoneadmin');
    $ok1 = get($z, 'pages/zone_sync.php?zone=1')['status'] === 200;
    $GLOBALS['root']->exec('DELETE FROM `' . DB . '`.user_zones WHERE user_id = 2');
    $after = get($z, 'pages/zone_sync.php?zone=1');
    $zl = get($z, 'pages/zones.php');
    ok($ok1 && $after['status'] === 404 && text($after['body']) === text($nf['body']) && !str_contains($zl['body'], 'pages/zone_sync.php?zone=1'), 'EB05',
        'Entzug: Details danach 404 wie nicht vorhanden, Zonenliste ohne Einstieg');
    restore();
    [$c4] = loginAs('u0admin2', 'u0admin2');
    $ok2 = get($c4, 'pages/zone_sync.php?zone=1')['status'] === 200;
    $GLOBALS['root']->exec('UPDATE `' . DB . '`.users SET active = 0 WHERE id = 4');
    $r1 = get($c4, 'pages/zone_sync.php?zone=1');
    $GLOBALS['root']->exec('UPDATE `' . DB . '`.users SET active = 1 WHERE id = 4');
    [$c4] = loginAs('u0admin2', 'u0admin2');
    $GLOBALS['root']->exec("UPDATE `" . DB . "`.users SET role = 'zoneadmin' WHERE id = 4");
    $r2 = get($c4, 'pages/zone_sync.php?zone=1');
    $c5 = session('admin');
    sessEdit($c5, static function (array &$s): void { $s['role'] = 'viewer'; });
    $r3 = get($c5, 'pages/zone_sync.php?zone=1');
    ok($ok2 && $r1['status'] === 302 && $r2['status'] === 302 && $r3['status'] === 302 && !str_contains($r1['body'] . $r2['body'] . $r3['body'], 'dm-card'), 'EB06',
        'deaktiviertes Konto, Rollenänderung in der Datenbank und nicht zugelassene Sitzungsrolle: Widerruf ohne Inhalt');
    restore();
    $z = session('zoneadmin');
    $zb = get($z, 'pages/zone_sync.php?zone=1')['body'];
    $o = syncOracle($ADMIN, 1);
    $runId = (int)$o['published']['runId'];
    $internal = ['dm-hist-diag', 'Administrator-Diagnose', 'Interner Grund', 'Versuchs-ID', 'Lauf-ID', 'Render-Hash', 'Datei-Hash', 'Ordnungsschlüssel',
        (string)$o['published']['renderHash'], (string)$o['published']['fileHash'], 'conf_sync', 'monitoring', 'reference_incomplete', 'legacy_only'];
    $found = array_values(array_filter($internal, static fn (string $x): bool => $x !== '' && str_contains($zb, $x)));
    $ids = preg_match('#\b(Z\d{1,2}|T\d{1,2}[a-e]?)\b#', text($zb), $m) ? $m[0] : null;
    ok($found === [] && $ids === null && !str_contains(text($zb), '#' . $runId), 'EB07',
        'zoneadmin: keine Admin-Diagnose, keine internen Gründe, Regeln, globalen IDs oder Render-/Datei-Hashes ' . json_encode([$found, $ids]));
    $a2 = session('admin');
    $ab = get($a2, 'pages/zone_sync.php?zone=1')['body'];
    ok(str_contains($ab, 'dm-hist-diag') && str_contains(text($ab), (string)$o['published']['renderHash']) && str_contains(text($ab), (string)$o['rule']), 'EB08',
        'admin: freigegebene Diagnosefelder vorhanden (Regel, Render-Hash)');
}

/* ================================================================ C Darstellung gegen das Core-Orakel */
if ($G('C')) {
    restore();
    $a = session('admin');
    $z = session('zoneadmin');
    // Übersicht: Zustand je Zone wie listZoneSyncOverview() (admin und zoneadmin)
    $ov = [];
    foreach (['admin' => [$a, $ADMIN], 'zoneadmin' => [$z, $ZONEADMIN]] as $role => [$c, $actor]) {
        $body = get($c, 'pages/zones.php')['body'];
        foreach (syncOracle($actor, null)['items'] as $i) {
            $ok = preg_match('#<td class="dm-col-sync"><div class="dm-sync-cell"><a class="dm-sync-link" href="pages/zone_sync\.php\?zone=' . $i['zoneId'] . '"[^>]*>(.*?)</a> <a class="dm-sync-history" href="pages/history\.php\?zone=' . $i['zoneId'] . '"#s', $body, $m) === 1
                && chips($m[1]) === [lbl('sync_state', $i['state'])];
            $ov["$role:" . $i['zoneName']] = $ok ? $i['state'] : 'FEHLER';
        }
    }
    ok(!in_array('FEHLER', $ov, true) && count($ov) === count($OV_A['items']) + 1, 'EC01', 'Zonenliste: Synchronisationszustand je Zone wie Core-Übersicht ' . json_encode($ov));
    $need = ['synced', 'pending_clean', 'partial', 'unknown', 'unverified'];
    ok(array_diff($need, array_keys($states)) === [], 'EC02', 'Szenario deckt alle öffentlichen Zonenzustände mit echten Nachweisen ab ' . json_encode($states));
    // Details je Zone: Zustand, Grund, Ziele, P, Head
    $det = [];
    foreach ($OV_A['items'] as $i) {
        $id = (int)$i['zoneId'];
        $o = syncOracle($ADMIN, $id);
        $h = headOracle($ADMIN, $id);
        $b = get($a, 'pages/zone_sync.php?zone=' . $id)['body'];
        $zc = (string)card($b, 'Zustand der Zone');
        $sc = (string)card($b, 'Stände der Zone');
        $tc = (string)card($b, 'Zielserver');
        $chk = [];
        $chk['state'] = chips($zc) === [lbl('sync_state', $o['state'])];
        $chk['reason'] = preg_match('#<dt>Grund</dt><dd>(.*?)</dd>#s', $zc, $rm) === 1 && trim(text($rm[1])) === lbl('sync_reason', $o['reason']);
        $rows = tableRows($tc);
        $exp = array_map(static fn (array $t): array => [$t['serverName'], lbl('sync_target_state', $t['state']), lbl('sync_reason', $t['reason'])], $o['targets']);
        $chk['targets'] = array_map(static fn (array $r): array => array_slice($r, 0, 3), $rows) === $exp;
        $headPart = explode('Nachgewiesener veröffentlichter Stand', $sc)[0];
        $pPart = explode('Nachgewiesener veröffentlichter Stand', $sc)[1] ?? '';
        $chk['head'] = $h !== null && str_contains($headPart, 'href="pages/history_revision.php?zone=' . $id . '&amp;rev=' . $h['revisionNo'] . '"');
        if ($o['published'] === null) {
            $chk['p'] = str_contains(text($pPart), 'Kein nachgewiesener veröffentlichter Stand.') && !str_contains($pPart, 'history_event.php');
        } else {
            $p = $o['published'];
            $runLinks = array_values(array_filter(hrefs($pPart), static fn (string $x): bool => str_starts_with($x, 'pages/history_event.php?type=run&ref=')));
            $ev = $runLinks !== [] ? get($a, $runLinks[0]) : ['status' => 0, 'body' => ''];
            $chk['p'] = str_contains(text($pPart), (string)$p['contentHash']) && str_contains(text($pPart), (string)$p['soaSerial'])
                && ($p['revisionNo'] === null || str_contains($pPart, 'rev=' . $p['revisionNo'] . '"'))
                && count($runLinks) === 1 && strlen(queryOf($runLinks[0])['ref']) === TOKEN_LEN && $ev['status'] === 200
                && str_contains(text($ev['body']), 'Publish-Lauf') && str_contains(text($ev['body']), (string)$i['zoneName']);
        }
        $det[$i['zoneName']] = array_keys(array_filter($chk, static fn (bool $x): bool => !$x));
    }
    ok(array_filter($det) === [], 'EC03', 'Details je Zone: Zustand, Grund, Zielzustände und -gründe, Head-Revision und P wie Core; Laufverweis öffnet den Lauf ' . json_encode($det));
    // P ≠ Head (u0.test: Änderung nach dem nachgewiesenen Publish)
    $o1 = syncOracle($ADMIN, 1);
    $h1 = headOracle($ADMIN, 1);
    $b1 = get($a, 'pages/zone_sync.php?zone=1')['body'];
    $sc = (string)card($b1, 'Stände der Zone');
    ok($o1['state'] === 'pending_clean' && $o1['published'] !== null && $o1['published']['revisionNo'] < $h1['revisionNo']
        && str_contains($sc, 'rev=' . $h1['revisionNo'] . '"') && str_contains($sc, 'rev=' . $o1['published']['revisionNo'] . '"')
        && str_contains(text($sc), 'historischer Revisionsstand') && str_contains(text($sc), 'Dieser Stand muss nicht der aktuelle Stand sein')
        && str_contains(text($sc), 'Der aktuelle Stand stammt aus einer separaten History-Abfrage.')
        && str_contains(text($sc), 'Der Synchronisationszustand bezieht sich auf den Stand zum Zeitpunkt seiner Ermittlung.'), 'EC04',
        "P ≠ Head: Head-Revision {$h1['revisionNo']} und nachgewiesene Revision {$o1['published']['revisionNo']} getrennt gekennzeichnet, kein Vergleich in der UI");
    // zoneadmin sieht dieselben öffentlichen Werte; Laufverweis mit eigenem Sitzungsschlüssel
    $oz = syncOracle($ZONEADMIN, 1);
    $bz = get($z, 'pages/zone_sync.php?zone=1')['body'];
    $runZ = array_values(array_filter(hrefs((string)card($bz, 'Stände der Zone')), static fn (string $x): bool => str_starts_with($x, 'pages/history_event.php?type=run')));
    $evZ = $runZ !== [] ? get($z, $runZ[0]) : ['status' => 0, 'body' => ''];
    ok(chips((string)card($bz, 'Zustand der Zone')) === [lbl('sync_state', $oz['state'])] && $evZ['status'] === 200
        && oracleRun($ZONEADMIN, $oz['published']['runRef']) === (int)$S['runs']['u0'], 'EC05', 'zoneadmin: Zustand wie Core, Laufverweis öffnet den nachgewiesenen Lauf');
    // Keine positive Darstellung ohne Projektion: Zone ohne Eintrag in der Übersicht (Sitzungsschlüssel ungültig ⇒ Übersicht nicht verfügbar)
    $c = session('admin');
    sessEdit($c, static function (array &$s): void { $s['history_ref_key'] = ['k' => 'kaputt', 'b' => []]; });
    $bad = get($c, 'pages/zones.php');
    $cells = preg_match_all('#<td class="dm-col-sync">(.*?)</td>#s', $bad['body'], $m) ? $m[1] : [];
    $allNa = $cells !== [] && array_filter($cells, static fn (string $x): bool => chips($x) !== ['nicht verfügbar']) === [];
    ok($bad['status'] === 200 && $allNa && str_contains(text($bad['body']), 'Der Synchronisationszustand ist derzeit nicht verfügbar.'), 'EC06',
        'Übersicht nicht verfügbar (ungültiger Sitzungsschlüssel): jede Zone „nicht verfügbar“, Hinweis, Zonenliste bleibt nutzbar');
    $okChips = count(array_filter($cells, static fn (string $x): bool => str_contains($x, 'dm-chip-ok')));
    ok($cells !== [] && $okChips === 0, 'EC07', 'ohne Projektion kein positiver Zustand in der Zonenliste');
    // Erfolgreicher legacy-Publish (Kennzeichen 0) ist kein Synchronisationsnachweis
    $ol = syncOracle($ADMIN, (int)$Z['legacy']);
    $runRes = (string)$GLOBALS['root']->query('SELECT outcome FROM `' . DB . '`.zone_publish_attempts WHERE run_id = ' . (int)$S['runs']['legacy'])->fetchColumn();
    $lz = get($a, 'pages/zones.php')['body'];
    $cell = preg_match('#<a class="dm-sync-link" href="pages/zone_sync\.php\?zone=' . (int)$Z['legacy'] . '"[^>]*>(.*?)</a>#s', $lz, $lm) ? chips($lm[1]) : [];
    $lb = get($a, 'pages/zone_sync.php?zone=' . (int)$Z['legacy'])['body'];
    ok($ol['changed'] === 0 && $ol['state'] === 'unknown' && $ol['published'] === null && $cell === [lbl('sync_state', 'unknown')]
        && chips((string)card($lb, 'Zustand der Zone')) === [lbl('sync_state', 'unknown')] && str_contains(text($lb), 'Kein nachgewiesener veröffentlichter Stand.'), 'EC09',
        "operativ erfolgreicher legacy-Publish (Versuch $runRes, Kennzeichen 0): Zustand unbekannt, kein P – Kennzeichen und Publish kein Nachweis");
    sessEdit($c, static function (array &$s): void { $s['history_ref_key'] = ['k' => 'kaputt', 'b' => []]; });
    $sd = get($c, 'pages/zone_sync.php?zone=1');
    ok($sd['status'] === 503 && !str_contains($sd['body'], 'dm-chip-ok'), 'EC08', 'Details ohne gültigen Sitzungsschlüssel: 503, keine Zustandsdarstellung');
}

/* ================================================================ S History-Sitzungsschlüssel (E186, H3d) */
if ($G('S')) {
    restore();
    $a = session('admin');
    get($a, 'pages/zones.php');
    $k1 = sessEdit($a)['history_ref_key']['k'] ?? null;
    get($a, 'pages/zone_sync.php?zone=1');
    get($a, 'pages/history.php');
    $s = sessEdit($a);
    $k2 = $s['history_ref_key']['k'] ?? null;
    $extra = array_values(array_filter(array_keys($s), static fn (string $k): bool => stripos($k, 'key') !== false || stripos($k, 'sync') !== false));
    ok(is_string($k1) && strlen($k1) === 32 && $k1 === $k2 && $extra === ['history_ref_key'], 'ES01',
        'Zonenliste, Synchronisationsdetails und History verwenden denselben Sitzungsschlüssel; kein zweiter Schlüssel ' . json_encode($extra));
    $b = get($a, 'pages/zone_sync.php?zone=1')['body'];
    $run = array_values(array_filter(hrefs($b), static fn (string $x): bool => str_starts_with($x, 'pages/history_event.php?type=run')))[0] ?? 'x';
    $other = session('admin');
    $r1 = get($a, $run);
    $r2 = get($other, $run);
    ok($r1['status'] === 200 && $r2['status'] === 404, 'ES02', 'Laufverweis gilt nur in der eigenen Sitzung (andere Sitzung 404)');
    $html = get($a, 'pages/zone_sync.php?zone=1')['body'];
    ok(!str_contains($html, base64_encode((string)$k2)) && !str_contains($html, bin2hex((string)$k2)), 'ES03', 'Schlüssel erscheint nicht im HTML');
}

/* ================================================================ R Darstellung ohne Datenbank */
if ($G('R')) {
    if (!defined('BASE_URL')) {
        define('BASE_URL', '/dnsmanager-ui');
    }
    require_once APP . '/web/inc/helpers.php';
    require_once APP . '/web/inc/web/ui_components.php';
    require_once APP . '/web/inc/web/zone_sync_view.php';
    require_once APP . '/web/inc/app/publish/SyncViewPolicy.php';
    $missing = [];
    $icons = ['zone' => [], 'target' => []];
    foreach (['de', 'en', 'es'] as $lng) {
        $GLOBALS['LANG'] = require APP . "/web/lang/$lng.php";
        $GLOBALS['lang'] = $lng;
        $unknown = $GLOBALS['LANG']['history_value_unknown'];
        foreach (array_diff(SyncViewPolicy::ZONE_STATES, []) as $st) {
            $h = zone_sync_state_chip($st);
            if (str_contains($h, $unknown)) { $missing[] = "$lng:zone:$st"; }
            $icons['zone'][$st] = preg_match('#href="[^"]*\#bi-([a-z0-9-]+)"#', $h, $m) ? $m[1] : '?';
        }
        foreach (SyncViewPolicy::TARGET_STATES as $st) {
            $h = zone_sync_target_chip($st);
            if (str_contains($h, $unknown)) { $missing[] = "$lng:target:$st"; }
            $icons['target'][$st] = preg_match('#href="[^"]*\#bi-([a-z0-9-]+)"#', $h, $m) ? $m[1] : '?';
        }
        foreach (SyncViewPolicy::RESIDUE_KINDS as $k) {
            if (str_contains(zone_sync_residue_chip($k), $unknown) || hv_label('sync_residue_text', $k) === $unknown) { $missing[] = "$lng:residue:$k"; }
        }
        $reasons = array_unique(array_merge(array_values(SyncViewPolicy::PUBLIC_TARGET_REASONS), array_values(SyncViewPolicy::PUBLIC_ZONE_REASONS),
            array_values(SyncViewPolicy::PUBLIC_TARGET_REASON_PREFIX), [SyncViewPolicy::FALLBACK_REASON]));
        foreach ($reasons as $rs) {
            if (zone_sync_reason($rs) === ui_e($unknown)) { $missing[] = "$lng:reason:$rs"; }
        }
        foreach (['publish_run', 'cleanup_run', 'monitoring_watermark'] as $bs) {
            if (hv_label('sync_basis', $bs) === $unknown) { $missing[] = "$lng:basis:$bs"; }
        }
    }
    ok($missing === [], 'ER01', 'alle öffentlichen Zustände, Gründe, Rückstandsarten und Beobachtungsbasen der SyncViewPolicy in de/en/es bezeichnet ' . json_encode($missing));
    ok(count(array_unique($icons['zone'])) === count($icons['zone']) && count(array_unique($icons['target'])) === count($icons['target']) && !in_array('?', $icons['zone'] + $icons['target'], true),
        'ER02', 'Zustände zusätzlich durch je eigenes Symbol unterschieden (nicht nur Farbe) ' . json_encode($icons));
    $GLOBALS['LANG'] = require APP . '/web/lang/de.php';
    $GLOBALS['lang'] = 'de';
    $u1 = zone_sync_state_chip('h3e_neu');
    $u2 = zone_sync_target_chip(null);
    $u3 = zone_sync_overview_cell(['available' => true, 'items' => []], 7, 'x.test');
    ok(str_contains($u1, 'dm-chip-neutral') && str_contains($u1, 'unbekannter Wert') && !str_contains($u1, 'h3e_neu') && str_contains($u2, 'dm-chip-neutral')
        && chips($u3) === ['nicht verfügbar'] && str_contains($u3, 'dm-chip-neutral'), 'ER03', 'unbekannter Zustand und fehlende Projektion: neutral, nie roh, nie positiv');
    $xss = '<script>H3E-XSS</script>';
    $sentinel = 'H3E-UNBEKANNT-SENTINEL';
    $view = ['zoneId' => 7, 'zoneName' => 'x' . $xss, 'deleted' => false, 'state' => 'partial', 'reason' => 'targets_diverge', 'changed' => 2, 'bindDirty' => null,
        'rule' => 'Z7', 'reasonInternal' => 'targets_diverge', 'h3eUnbekannt' => $sentinel,
        'published' => ['revisionNo' => null, 'contentHash' => 'c' . $xss, 'soaSerial' => 42, 'observedAt' => '2026-12-01 10:00:00.000000', 'runRef' => str_repeat('A', TOKEN_LEN),
            'attemptId' => 11, 'runId' => 12, 'revisionBasis' => 'legacy', 'renderHash' => 'r' . $xss, 'fileHash' => 'f', 'h3eUnbekannt' => $sentinel],
        'targets' => [['serverId' => 1, 'serverName' => 'ns' . $xss, 'nameSource' => 'current', 'state' => 'content_equal', 'reason' => 'serial_divergent',
            'observedAt' => '2026-12-01 09:00:00.000000', 'rule' => 'T15', 'reasonInternal' => 'serial_divergent' . $xss, 'evidenceAttemptId' => 11, 'lastState' => 'verified',
            'lastMethod' => 'monitoring', 'observationOrderKey' => 99, 'observationOrderBasis' => 'monitoring_watermark', 'fenceWouldReject' => true, 'h3eUnbekannt' => $sentinel]],
        'residues' => [['serverId' => 3, 'serverName' => 'old' . $xss, 'nameSource' => 'observation', 'kind' => 'residue_inactive_unobserved'],
            ['serverId' => 4, 'serverName' => 'x', 'nameSource' => 'current', 'kind' => 'residue']],
        'readAt' => '2026-12-01 11:00:00.000000', 'timeBasis' => ['zoneVerified' => false]];
    $adm = zone_sync_zone_card($view, true) . zone_sync_states_card($view, ['revisionNo' => 9, 'contentHash' => 'h' . $xss], true, true)
        . zone_sync_targets_card($view['targets'], true) . zone_sync_residues_card($view['residues']);
    $za = zone_sync_zone_card($view, false) . zone_sync_states_card($view, null, true, false) . zone_sync_targets_card($view['targets'], false);
    ok(!str_contains($adm . $za, $xss) && substr_count($adm, '&lt;script&gt;H3E-XSS&lt;/script&gt;') >= 6, 'ER04', 'dynamische Werte (Zonen-, Servername, Hashes, interne Werte) escaped');
    ok(!str_contains($adm . $za, $sentinel) && str_contains($adm, 'dm-hist-diag') && !str_contains($za, 'dm-hist-diag') && !str_contains($za, 'monitoring')
        && !str_contains($za, '>99<'), 'ER05', 'Admin-Diagnose nur über die Feldkataloge (Sentinel nie ausgegeben); zoneadmin-Darstellung ohne Diagnose');
    $catZone = ['rule', 'reasonInternal'];
    $catPub = ['attemptId', 'runId', 'revisionBasis', 'renderHash', 'fileHash'];
    $catTgt = ['rule', 'reasonInternal', 'evidenceAttemptId', 'lastState', 'lastMethod', 'observationOrderKey', 'observationOrderBasis', 'fenceWouldReject'];
    ok(ZONE_SYNC_DIAG_ZONE === $catZone && ZONE_SYNC_DIAG_PUBLISHED === $catPub && ZONE_SYNC_DIAG_TARGET === $catTgt, 'ER06',
        'Diagnosekataloge = Feldvertrag Abschnitt 5p (admin zusätzlich)');
    $t = text($adm);
    ok(str_contains($t, 'keine Revisionsnummer') && str_contains($t, 'Kennzeichen 2') && str_contains($t, 'Monitoring-Wasserstand (kein Publish-Lauf dieser Zone)')
        && str_contains($t, 'Möglicher Rückstand') && str_contains($t, 'Der deaktivierte Server war Ziel eines Veröffentlichungsversuchs. Ob die Zone dort vorhanden ist, ist nicht nachgewiesen.')
        && !str_contains($t, 'verteilt') && str_contains($t, '(Name aus der Beobachtung)') && str_contains($t, 'Inhalt gleich, Serial abweichend')
        && str_contains($t, 'Ein Monitoring-Wasserstand ist kein Publish-Lauf dieser Zone.'), 'ER07',
        'P ohne Revisionsnummer, unbekanntes Kennzeichen, Monitoring-Wasserstand, möglicher Rückstand und content_equal unterscheidbar gekennzeichnet');
    $none = zone_sync_states_card(['zoneId' => 7, 'published' => null], null, false, true);
    ok(str_contains(text($none), 'Kein nachgewiesener veröffentlichter Stand.') && str_contains(text($none), 'nicht, dass die Zone nie veröffentlicht wurde')
        && str_contains(text($none), 'Der aktuelle Stand konnte nicht gelesen werden.') && !str_contains($none, 'history_event'), 'ER08',
        'kein P: keine erfundene Veröffentlichung, kein Schluss auf „nie veröffentlicht“; Head nicht lesbar gekennzeichnet');
    $flags = [zone_sync_flag(0), zone_sync_flag(1), zone_sync_flag(null), zone_sync_flag('1')];
    ok($flags === ['Nein', 'Ja', '<span class="dm-muted">–</span>', '<span class="dm-muted">–</span>'], 'ER09', 'operative Kennzeichen als gespeicherte Werte ' . json_encode($flags));
}

/* ================================================================ G statisch */
if ($G('G')) {
    $src = [];
    foreach (['web/pages/zone_sync.php', 'web/pages/zones.php', 'web/pages/records.php', 'web/inc/web/zone_sync_view.php'] as $f) {
        // nur Code: Kommentare und Docblocks entfernt (Tokenizer), damit Erwähnungen in der Dokumentation nicht zählen
        $src[$f] = implode('', array_map(static fn ($t): string => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $t[1]) : $t,
            token_get_all((string)file_get_contents(APP . '/' . $f))));
    }
    $all = implode("\n", $src);
    $forbidden = [];
    foreach (['ZoneSyncEvaluator', 'getZoneSyncFacts', 'SerialNumber', 'ZoneSyncFacts', 'evaluate(', '->project(', 'PDO::', '->prepare(', '->query(', 'beginTransaction',
        'FenceContext', 'PublishService', 'verification_store', 'serial_references'] as $needle) {
        if (str_contains($all, $needle)) { $forbidden[] = $needle; }
    }
    ok($forbidden === [], 'EG01', 'keine Zustandsableitung, keine eigenen SQL-Anweisungen und keine Schreibpfade in Adapter und Seiten ' . json_encode($forbidden));
    $zonesCalls = substr_count($src['web/pages/zones.php'], 'zone_sync_overview_map(') + substr_count($src['web/pages/zones.php'], 'getZoneSync(');
    ok(substr_count($src['web/pages/zones.php'], 'zone_sync_overview_map(') === 1 && !str_contains($src['web/pages/zones.php'], 'getZoneSync(')
        && substr_count($src['web/inc/web/zone_sync_view.php'], '->listZoneSyncOverview(') === 1 && $zonesCalls === 1, 'EG02', 'Zonenliste: genau ein gebündelter Übersichtsaufruf, kein getZoneSync()');
    $p1 = strpos($src['web/pages/zone_sync.php'], 'requireRole(HISTORY_ROLES);');
    $p2 = strpos($src['web/pages/zone_sync.php'], 'actorFromSession()');
    $p3 = strpos($src['web/pages/zone_sync.php'], 'zone_sync_detail(');
    ok($p1 !== false && $p2 !== false && $p3 !== false && $p1 < $p2 && $p1 < $p3 && substr_count($src['web/inc/web/zone_sync_view.php'], 'history_sealer()') === 1
        && !str_contains($all, 'generateKey(') && !str_contains($all, "\$_SESSION['history"), 'EG03',
        'Rollenprüfung vor Akteur und Diensten; Schlüssel nur über history_sealer() (keine zweite Schlüsselverwaltung)');
    $L = [];
    foreach (['de', 'en', 'es'] as $lng) {
        $L[$lng] = require APP . "/web/lang/$lng.php";
    }
    preg_match_all("#hv_tf?\('([a-z0-9_]+[a-z0-9])'(?! \.)#", $all, $m1);
    preg_match_all("#\\\$LANG\['([a-z0-9_]+)'\]#", $all, $m2);
    $used = array_unique(array_merge($m1[1], $m2[1]));
    $miss = [];
    foreach ($used as $k) {
        foreach ($L as $lng => $arr) {
            if (!isset($arr[$k])) { $miss[] = "$lng:$k"; }
        }
    }
    $sync = static fn (array $a): array => array_keys(array_filter($a, static fn ($v, $k) => str_starts_with((string)$k, 'history_sync_'), ARRAY_FILTER_USE_BOTH));
    ok($miss === [] && $sync($L['de']) === $sync($L['en']) && $sync($L['de']) === $sync($L['es']) && array_diff_key($L['de'], $L['en']) === []
        && array_diff_key($L['en'], $L['de']) === [] && array_diff_key($L['de'], $L['es']) === [] && array_diff_key($L['es'], $L['de']) === [], 'EG04', 'Sprachschlüssel: verwendete in de/en/es, gleiche Schlüsselmengen ' . json_encode(array_slice($miss, 0, 5)));
    $new = $src['web/pages/zone_sync.php'] . $src['web/inc/web/zone_sync_view.php'];
    ok(preg_match('#(https?:)?//[a-z0-9.-]+\.[a-z]{2,}/#i', $new) === 0 && !str_contains($new, '<script') && !str_contains($new, ' style="'), 'EG05',
        'keine externen URLs, keine Inline-Skripte oder -Stile (CSP unverändert)');
    $base = getenv('H3E_BASE') ?: '';
    if ($base !== '') {
        exec('git -C ' . escapeshellarg($REPO) . ' diff --name-only ' . escapeshellarg($base) . ' HEAD 2>&1', $files, $rc);
        // H3e: gezielt freigegeben (09.12.2026) nur die statischen Prüfungen SS06 und SZ04 der History-Suiten
        $histOk = ['tests/history/h3c1_static_test.php', 'tests/history/h3c2_static_test.php'];
        $core = array_values(array_filter($files, static fn (string $f): bool => !in_array($f, $histOk, true)
            && preg_match('#^(web/inc/app/|agent/|sql/|web/actions/|web/api/|tests/sync_state_vectors\.json$|tests/history/)#', $f) === 1));
        ok($rc === 0 && $core === [], 'EG06', "Umfang gegen $base: keine Änderungen an Core, Agent, Schema, Actions, API, Sync-Vektoren oder History-Suiten (ausgenommen die freigegebenen Prüfungen SS06/SZ04) " . json_encode($core));
        $vec = hash('sha256', (string)shell_exec('git -C ' . escapeshellarg($REPO) . ' show HEAD:tests/sync_state_vectors.json'));
        ok($vec === '6ebf9dd0dc59da7aad509aa9ac67e1640c07fe048b30c3df64eaf138fd75c17d', 'EG07', 'normative Sync-Vektoren unverändert (SHA-256 ' . substr($vec, 0, 12) . '…)');
    }
}

/* ================================================================ H Performance und Schreibfreiheit */
if ($G('H')) {
    restore();
    $sum = static function (?array $log): array {
        $out = ['total' => 0, 'sync' => 0, 'write' => 0, 'lock' => 0, 'entries' => []];
        foreach ($log ?? [] as $s) {
            $out['total']++;
            if ($s['entry'] !== null) {
                $out['entries'][$s['entry']] = ($out['entries'][$s['entry']] ?? 0) + 1;
                if (str_starts_with($s['entry'], 'ZoneSyncReadService::')) { $out['sync']++; }
            }
            if ($s['kind'] !== 'read') { $out[$s['kind']]++; }
        }
        ksort($out['entries']);
        return $out;
    };
    $root = $GLOBALS['root'];
    $measure = static function (string $role, string $path) use ($sum): array {
        $c = session($role);
        get($c, $path);
        return $sum(get($c, $path, true)['count']);
    };
    // zoneadmin: 1 zugewiesene Zone gegenüber 50; admin: 5 Zonen gegenüber 50
    $z1 = $measure('zoneadmin', 'pages/zones.php');
    $a5 = $measure('admin', 'pages/zones.php');
    $nA = count(syncOracle($ADMIN, null)['items']);
    $root->exec('SET FOREIGN_KEY_CHECKS=0');
    $maxId = (int)$root->query('SELECT MAX(id) FROM `' . DB . '`.zones')->fetchColumn();
    for ($i = 1; $i <= 49; $i++) {
        $id = $maxId + $i;
        $root->exec('INSERT INTO `' . DB . "`.zones (id, name, type, ttl, soa_ns, soa_mail, soa_refresh, soa_retry, soa_expire, soa_minimum, soa_serial, changed, allow_dyndns)"
            . " VALUES ($id, 'h3e-last-" . sprintf('%02d', $i) . ".u0.test', 'forward', 3600, 'ns1.u0.test.', 'hostmaster.u0.test.', 3600, 900, 1209600, 300, 2026120101, 1, 0)");
        $root->exec('INSERT INTO `' . DB . "`.zone_servers (zone_id, server_id, is_master) VALUES ($id, 1, 1)");
        $root->exec('INSERT INTO `' . DB . "`.user_zones (user_id, zone_id) VALUES (2, $id)");
    }
    $root->exec('SET FOREIGN_KEY_CHECKS=1');
    $z50 = $measure('zoneadmin', 'pages/zones.php');
    $a54 = $measure('admin', 'pages/zones.php');
    $ovItems = count(syncOracle($ZONEADMIN, null)['items']);
    $nA54 = count(syncOracle($ADMIN, null)['items']);
    $one = static fn (array $s): bool => array_keys(array_filter($s['entries'], static fn ($n, $e) => str_starts_with($e, 'ZoneSyncReadService::'), ARRAY_FILTER_USE_BOTH))
        === ['ZoneSyncReadService::listZoneSyncOverview'];
    ok($ovItems === 50 && $one($z1) && $one($z50) && $one($a5) && $one($a54) && $z1['sync'] === $z50['sync'] && $a5['sync'] === $a54['sync'], 'EH01',
        "Zonenliste: genau ein listZoneSyncOverview()-Aufruf, Anweisungen der Übersicht unabhängig von der Zonenzahl (zoneadmin 1/50: {$z1['sync']}/{$z50['sync']}, admin {$nA}/{$nA54}: {$a5['sync']}/{$a54['sync']})");
    ok($z1['total'] === $z50['total'] && $a5['total'] === $a54['total'], 'EH02',
        "Zonenliste gesamt unabhängig von der Zonenzahl (keine N+1): zoneadmin {$z1['total']}/{$z50['total']}, admin {$a5['total']}/{$a54['total']} " . json_encode($z50['entries']));
    restore();
    $d = $measure('admin', 'pages/zone_sync.php?zone=1');
    ok(array_keys($d['entries']) === ['ZoneHistoryReadService::listZoneRevisions', 'ZoneSyncReadService::getZoneSync'], 'EH03',
        'Synchronisationsdetails: nur getZoneSync() und listZoneRevisions() ' . json_encode($d['entries']));
    $before = checksums();
    $stubBefore = (string)@file_get_contents(T . '/stub.log');
    $writes = $locks = 0;
    foreach (['admin', 'zoneadmin'] as $role) {
        $c = session($role);
        foreach (['pages/zones.php', 'pages/zone_sync.php?zone=1', 'pages/zone_sync.php?zone=' . $Z['rev'], 'pages/zone_sync.php?zone=' . $Z['teil'],
            'pages/zone_sync.php?zone=' . $DELETED, 'pages/records.php?zone_id=1'] as $p) {
            $x = $sum(get($c, $p, true)['count']);
            $writes += $x['write'];
            $locks += $x['lock'];
        }
    }
    ok($writes === 0 && $locks === 0, 'EH04', "keine Schreibanweisungen und keine Sperren durch Zonenliste, Details und Record-Ansicht ($writes/$locks)");
    ok(checksums() === $before, 'EH05', 'alle Tabellen der Testdatenbank unverändert');
    ok((string)@file_get_contents(T . '/stub.log') === $stubBefore, 'EH06', 'keine Agent-Aufrufe');
    $log = (string)@file_get_contents(T . '/app.log');
    $php = preg_match_all('/PHP (Fatal error|Warning|Notice|Deprecated|Parse error)|event=php_error/', $log);
    ok($php === 0, 'EH07', "keine PHP-Meldungen der Testkopie im gesamten Lauf ($php)");
}

fwrite(STDOUT, sprintf("\nH3e %s: %d bestanden, %d fehlgeschlagen%s\n", $ISO, $RES['pass'], $RES['fail'], $RES['failed'] ? ' (' . implode(', ', $RES['failed']) . ')' : ''));
file_put_contents(T . '/h3e-result-' . $ISO . '.json', json_encode($RES));
exit($RES['fail'] === 0 ? 0 : 1);
