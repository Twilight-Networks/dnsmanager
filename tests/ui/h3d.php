<?php
/**
 * Datei: tests/ui/h3d.php
 * Zweck: Regressionstests der globalen History-Oberfläche H3d (docs/ui/H3D.md, Testfallmatrix Abschnitt 8) gegen die
 *        isolierte Testkopie der UI-Golden-Basis (php-cgi als www-data, Datenbank dnsmgr_uig_app).
 *
 * Gruppen: A Navigation/Autorisierung, B Referenzen/Sitzungsschlüssel, C Filter/Paginierung, D fachliche Darstellung,
 * E Informationsabfluss, F Progressive Enhancement (HTTP-seitig; Browserprüfungen separat), R Darstellung der
 * Admin-Diagnose (ohne Datenbank), G statisch, H Performance/Schreibfreiheit. H3D_ONLY=A,B,… beschränkt; H3D_ISO=RC führt die Web-Requests unter READ COMMITTED aus
 * (Sitzungsisolation der Testkopie, siehe h3dPrepare()).
 *
 * Testdaten: h3d_scenario.php über die echten Schreibpfade; einmal je Lauf erzeugt und in dnsmgr_uig_h3s gesichert,
 * vor jeder Gruppe wiederhergestellt. Erwartungen stammen aus den Verträgen (Core-Ausgabe als Orakel für Reihenfolge
 * und Filterergebnis, Datenbank für Vollständigkeit), nicht aus der Implementierung der Oberfläche.
 *
 * Aufruf (über run.sh h3d): php h3d.php <Harness-Repo-Verzeichnis>
 */
require __DIR__ . '/lib.php';

const H3S = 'dnsmgr_uig_h3s';
const COUNT_DIR = T . '/h3d-count';
const TOKEN_LEN = 395;
$REPO = $argv[1] ?? dirname(__DIR__, 2);
$ISO = getenv('H3D_ISO') === 'RC' ? 'RC' : 'RR';
$ONLY = array_values(array_filter(explode(',', (string)getenv('H3D_ONLY'))));
$G = static fn (string $g): bool => $ONLY === [] || in_array($g, $ONLY, true);
$RES = ['pass' => 0, 'fail' => 0, 'failed' => []];

function ok(bool $c, string $id, string $msg): void
{
    global $RES, $ISO;
    $c ? $RES['pass']++ : $RES['fail']++;
    if (!$c) {
        $RES['failed'][] = $id;
    }
    // direkt auf STDOUT (nicht über die Ausgabeschicht), damit sessEdit() Sessions im CLI öffnen kann (headers_sent)
    fwrite(STDOUT, sprintf("%s %s [%s] %s\n", $c ? 'PASS' : 'FAIL', $id, $ISO, $msg));
}

/* ================================================================ Vorbereitung der Testkopie */

/**
 * Nur Testkopie: AppBootstrap::createPdo() nutzt H3dCountingPDO, wenn per auto_prepend geladen, und setzt bei
 * H3D_ISO=RC die Sitzungsisolation READ COMMITTED. ini-Datei für die Zähl-Requests, Ablage der Zählungen.
 */
function h3dPrepare(): void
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

/** Szenario-Stand vollständig wiederherstellen (alle Tabellen) und Sessions löschen */
function restore(): void
{
    $r = $GLOBALS['root'];
    $r->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach (tables(H3S) as $t) {
        $r->exec('DELETE FROM `' . DB . "`.`$t`");
        $r->exec('INSERT INTO `' . DB . "`.`$t` SELECT * FROM `" . H3S . "`.`$t`");
    }
    $r->exec('SET FOREIGN_KEY_CHECKS=1');
    foreach (glob(T . '/sess/sess_*') ?: [] as $f) {
        unlink($f);
    }
}

/** Prüfsummen aller Tabellen der Testdatenbank (Schreibfreiheit) */
function checksums(): array
{
    $out = [];
    foreach (tables(DB) as $t) {
        $out[$t] = $GLOBALS['root']->query('CHECKSUM TABLE `' . DB . "`.`$t`")->fetch(PDO::FETCH_NUM)[1];
    }
    return $out;
}

/* ================================================================ Requests und HTML */

/** GET als Sitzung $c; $count = Zählung der Anweisungen (Rückgabe unter 'count') */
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

/** Sichtbarer Text (Tags entfernt, Entitäten dekodiert) */
function text(string $html): string
{
    return dec(strip_tags(preg_replace('#<script\b[^>]*>.*?</script>#s', '', $html)));
}

/** Zeilen der Ereignisliste: type, ref, occurredAt (datetime), Fragment-URL, Markup */
function rows(string $html): array
{
    $out = [];
    if (preg_match_all('#<li class="dm-hist-item"><details class="dm-hist-row"( open)? data-dm-hist-src="([^"]+)">(.*?)</details></li>#s', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $src = dec($x[2]);
            parse_str((string)parse_url($src, PHP_URL_QUERY), $q);
            preg_match('#<time datetime="([^"]+)"#', $x[3], $t);
            $out[] = ['type' => $q['type'] ?? '', 'ref' => $q['ref'] ?? '', 'at' => str_replace('T', ' ', $t[1] ?? ''), 'src' => $src,
                'open' => $x[1] !== '', 'html' => $x[3]];
        }
    }
    return $out;
}

function hrefs(string $html): array
{
    preg_match_all('#\bhref="([^"]*)"#', $html, $m);
    return array_map('dec', $m[1]);
}

function nextHref(string $html): ?string
{
    return preg_match('#rel="next" href="([^"]+)"#', $html, $m) ? dec($m[1]) : null;
}

function queryOf(string $url): array
{
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    return $q;
}

/** Wert eines Query-Parameters aller Links mit Ziel $path */
function linkParams(string $html, string $path): array
{
    return array_values(array_map('queryOf', array_filter(hrefs($html), static fn (string $h): bool => str_starts_with($h, $path))));
}

/** Alle Seiten einer Liste über die Weiter-Links (Browser-Semantik) */
function allPages(array &$c, string $path, int $max = 20): array
{
    $pages = [];
    for ($i = 0; $i < $max && $path !== null; $i++) {
        $r = get($c, $path);
        $pages[] = $r;
        $path = $r['status'] === 200 ? nextHref($r['body']) : null;
    }
    return $pages;
}

/** Ausgewählte Option eines Selects */
function selected(string $html, string $name): ?array
{
    if (!preg_match('#<select[^>]*name="' . preg_quote($name, '#') . '"[^>]*>(.*?)</select>#s', $html, $m)) {
        return null;
    }
    if (!preg_match('#<option value="([^"]*)" selected>([^<]*)</option>#', $m[1], $o)) {
        return ['value' => '', 'label' => ''];
    }
    return ['value' => dec($o[1]), 'label' => dec($o[2])];
}

function options(string $html, string $name): array
{
    if (!preg_match('#<select[^>]*name="' . preg_quote($name, '#') . '"[^>]*>(.*?)</select>#s', $html, $m)) {
        return [];
    }
    preg_match_all('#<option value="([^"]*)"[^>]*>([^<]*)</option>#', $m[1], $o, PREG_SET_ORDER);
    return array_map(static fn (array $x): array => ['value' => dec($x[1]), 'label' => dec($x[2])], $o);
}

/** Sessiondaten lesen bzw. ändern (CLI, Datei der Testkopie; Eigentümer bleibt www-data) */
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

foreach (['Actor', 'ZoneAccess', 'ActorAccess', 'history/HistoryRefSealer', 'history/HistoryQuery', 'history/HistoryEventReadService',
    'history/ZoneHistoryReadService', 'publish/PublishHistoryReadService'] as $f) {
    require_once APP . "/web/inc/app/$f.php";
}
$ORACLE_PDO = new PDO('mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=' . DB . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$ADMIN = new Actor(1, 'u0admin', 'admin', '192.0.2.57', 'web');
$ZONEADMIN = new Actor(2, 'u0zone', 'zoneadmin', '192.0.2.57', 'web');

/** Alle Ereignisse des Core (type, occurredAt) für Akteur und Filter */
function oracle(Actor $a, array $in): array
{
    global $ORACLE_PDO;
    $s = new HistoryRefSealer(HistoryRefSealer::generateKey());
    $pub = new PublishHistoryReadService($ORACLE_PDO, new ZoneAccess($ORACLE_PDO), new ActorAccess($ORACLE_PDO), $s);
    $zh = new ZoneHistoryReadService($ORACLE_PDO, new ZoneAccess($ORACLE_PDO), new ActorAccess($ORACLE_PDO), $s, null, $pub);
    $ev = new HistoryEventReadService($ORACLE_PDO, $s, $zh, [$zh, $pub]);
    $q = HistoryQuery::fromInput($in, 100);
    $items = [];
    $cursor = null;
    for ($i = 0; $i < 50; $i++) {
        $r = $ev->listEvents($a, $q, $cursor);
        $q = $q->withAsOf($r['asOf']);
        foreach ($r['items'] as $it) {
            $items[] = ($it['type'] === 'publish_run' ? 'run' : 'cs') . '|' . $it['occurredAt'];
        }
        if (!$r['hasMore']) {
            break;
        }
        $cursor = $r['nextCursor'];
    }
    return $items;
}

function seq(array $rows): array
{
    return array_map(static fn (array $r): string => $r['type'] . '|' . $r['at'], $rows);
}

/* ================================================================ Lauf */

fwrite(STDOUT, "H3d – globale History-Oberfläche ($ISO)\n");
h3dPrepare();
$scenarioFile = T . '/h3d-scenario.json';
$haveSnapshot = in_array(H3S, $GLOBALS['root']->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN), true) && is_file($scenarioFile);
if (getenv('H3D_SCENARIO_ONLY') === '1') {
    // Screenshot-Modus (run.sh serve mit UIG_H3D_DATA=1): Szenario auf dem frisch zurückgesetzten Stand mit bereits
    // angemeldeten Sessions erzeugen, ohne Zurücksetzen und ohne Tests
    passthru('php ' . escapeshellarg(__DIR__ . '/h3d_scenario.php') . ' ' . escapeshellarg($scenarioFile), $rc);
    exit($rc);
}
if (!$haveSnapshot) {
    resetDb();
    $cmd = 'php ' . escapeshellarg(__DIR__ . '/h3d_scenario.php') . ' ' . escapeshellarg($scenarioFile) . ' 2>&1';
    $t0 = microtime(true);
    exec($cmd, $o, $rc);
    fwrite(STDOUT, implode("\n", $o) . "\n");
    if ($rc !== 0) {
        fwrite(STDERR, "ABBRUCH: Szenario (Exit $rc)\n");
        exit(1);
    }
    fwrite(STDOUT, sprintf("Szenario erzeugt in %.1f s\n", microtime(true) - $t0));
    $r = $GLOBALS['root'];
    $r->exec('DROP DATABASE IF EXISTS `' . H3S . '`');
    $r->exec('CREATE DATABASE `' . H3S . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    foreach (tables(DB) as $t) {
        $r->exec('CREATE TABLE `' . H3S . "`.`$t` LIKE `" . DB . "`.`$t`");
        $r->exec('INSERT INTO `' . H3S . "`.`$t` SELECT * FROM `" . DB . "`.`$t`");
    }
}
$S = json_decode((string)file_get_contents($scenarioFile), true);
$CS = $S['cs'];
$RUN = $S['runs'];
$PAGES = ['pages/history.php', 'pages/history_event.php', 'pages/history_revision.php', 'pages/history_compare.php'];
$q = static fn (array $p): string => http_build_query($p, '', '&', PHP_QUERY_RFC3986);
$csDb = static fn (int $id): array => $GLOBALS['root']->query('SELECT * FROM `' . DB . "`.history_change_sets WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
$runDb = static fn (int $id): array => $GLOBALS['root']->query('SELECT * FROM `' . DB . "`.publish_runs WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
$tsCs = static fn (int $id): string => (string)$GLOBALS['root']->query('SELECT created_at FROM `' . DB . "`.history_change_sets WHERE id = $id")->fetchColumn();
$tsRun = static fn (int $id): string => (string)$GLOBALS['root']->query('SELECT started_at FROM `' . DB . "`.publish_runs WHERE id = $id")->fetchColumn();
$norm = static fn (string $ts): string => strlen($ts) === 19 ? $ts . '.000000' : str_pad($ts, 26, '0');
/** Zeile einer Liste zu einem Ereignis (über den gespeicherten Zeitpunkt) */
$rowAt = static fn (array $rows, string $type, string $ts): ?array => array_values(array_filter($rows, static fn (array $r): bool => $r['type'] === $type && $r['at'] === $ts))[0] ?? null;
$wide = '?range=30d';

/* ================================================================ A Navigation und Autorisierung */
if ($G('A')) {
    restore();
    $a = session('admin');
    $z = session('zoneadmin');
    foreach (['admin' => $a, 'zoneadmin' => $z] as $role => $c) {
        $d = get($c, 'pages/dashboard.php');
        $n = substr_count($d['body'], 'href="pages/history.php"');
        ok($d['status'] === 200 && $n === 1, $role === 'admin' ? 'HA01' : 'HA02', "Menü $role: genau ein History-Link ($n)");
    }
    $anon = [];
    $all = [];
    foreach (['pages/history.php', 'pages/history_event.php?type=cs&ref=x', 'pages/history_event.php?type=cs&ref=x&fragment=1',
        'pages/history_revision.php?zone=1&rev=1', 'pages/history_compare.php?zone=1'] as $p) {
        $r = get($anon, $p);
        $all[] = [$p, $r['status'], $r['location'], strlen(trim($r['body']))];
    }
    ok(array_filter($all, static fn ($x) => !($x[1] === 302 && str_ends_with((string)$x[2], '/login.php') && $x[3] === 0)) === [], 'HA03',
        'anonym: alle Endpunkte 302 zur Anmeldung ohne Inhalt ' . json_encode($all));
    // HA04 (unbekannte Rolle in der Datenbank) ist durch das Schema ausgeschlossen (users.role ENUM admin|zoneadmin); geprüft
    // wird die abweichende Rolle in der Session (HA05) und die Rollenänderung in der Datenbank (HA08)
    $roleEnum = (string)$GLOBALS['root']->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . DB . "' AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'")->fetchColumn();
    ok($roleEnum === "enum('admin','zoneadmin')", 'HA04', "unbekannte Rolle in der Datenbank nicht speicherbar ($roleEnum); Abdeckung über HA05/HA08");
    $c = session('admin');
    sessEdit($c, static function (array &$s): void { $s['role'] = 'viewer'; });
    $r = get($c, 'pages/history.php');
    ok($r['status'] === 302 && str_ends_with((string)$r['location'], '/login.php') && !str_contains($r['body'], 'dm-hist'), 'HA05', 'Session mit nicht zugelassener Rolle: Widerruf, kein Inhalt');
    [$c4] = loginAs('u0admin2', 'u0admin2');
    $ok1 = get($c4, 'pages/history.php')['status'] === 200;
    $GLOBALS['root']->exec('UPDATE `' . DB . '`.users SET active = 0 WHERE id = 4');
    $r = get($c4, 'pages/history_event.php?type=cs&ref=x&fragment=1');
    ok($ok1 && $r['status'] === 302 && str_ends_with((string)$r['location'], '/login.php'), 'HA06', 'deaktiviertes Konto: bestehende Sitzung widerrufen (auch Fragment)');
    $GLOBALS['root']->exec('UPDATE `' . DB . '`.users SET active = 1 WHERE id = 4');
    [$c4] = loginAs('u0admin2', 'u0admin2');
    $GLOBALS['root']->exec('UPDATE `' . DB . '`.users SET session_epoch = session_epoch + 1 WHERE id = 4');
    $r = get($c4, 'pages/history_revision.php?zone=1&rev=1');
    ok($r['status'] === 302 && str_ends_with((string)$r['location'], '/login.php'), 'HA07', 'widerrufene Sitzung (Generation erhöht): 302 zur Anmeldung');
    [$c4] = loginAs('u0admin2', 'u0admin2');
    $GLOBALS['root']->exec("UPDATE `" . DB . "`.users SET role = 'zoneadmin' WHERE id = 4");
    $r1 = get($c4, 'pages/history.php');
    [$c4b] = loginAs('u0admin2', 'u0admin2');
    $r2 = get($c4b, 'pages/history.php?range=30d');
    ok($r1['status'] === 302 && $r2['status'] === 200 && rows($r2['body']) === [] && !str_contains($r2['body'], 'name="server"'), 'HA08',
        'Rollenänderung admin → zoneadmin: Widerruf; nach Neuanmeldung zoneadmin-Sicht ohne Zonen (leer, kein Serverfilter)');
    restore();
    $z = session('zoneadmin');
    $list = get($z, 'pages/history.php?range=30d&operation=record.create');
    $row = rows($list['body'])[0] ?? null;
    $fragOk = $row !== null && get($z, $row['src'])['status'] === 200;
    $GLOBALS['root']->exec('DELETE FROM `' . DB . '`.user_zones WHERE user_id = 2');
    $f = get($z, (string)($row['src'] ?? 'x'));
    $p = get($z, 'pages/history_event.php?' . $q(['type' => $row['type'] ?? 'cs', 'ref' => $row['ref'] ?? 'x']));
    ok($fragOk && $f['status'] === 404 && $p['status'] === 404 && str_contains($f['body'], 'data-dm-hist-fragment'), 'HA09', 'Entzug zwischen Liste und Detail: Fragment und Seite 404');
    $l = get($z, 'pages/history.php?range=30d');
    ok($l['status'] === 200 && rows($l['body']) === [] && options($l['body'], 'zone') === [['value' => '', 'label' => 'Alle']], 'HA11', 'zoneadmin ohne Zonenzuweisung: leer, keine Zonenoptionen');
    restore();
    $z = session('zoneadmin');
    $zr = rows(implode('', array_map(static fn ($p) => $p['body'], allPages($z, 'pages/history.php?range=30d'))));
    $zoneTexts = [];
    foreach ($zr as $r) {
        if (preg_match('#dm-hist-c-zones.*?<span class="dm-hist-c-val">(.*?)</span></span>#s', $r['html'], $m)) {
            $zoneTexts[text($m[1])] = true;
        }
    }
    ok($zr !== [] && array_keys($zoneTexts) === ['u0.test'], 'HA10', 'zoneadmin: nur Ereignisse mit Zone u0.test (' . json_encode(array_keys($zoneTexts)) . ')');
    $r = get($z, 'pages/history.php?range=30d&zone=2');
    ok($r['status'] === 200 && rows($r['body']) === [] && !str_contains($r['body'], 'other.u0.test'), 'HA12', 'zoneadmin: Filter fremde Zone ⇒ leer, kein fremder Name');
    $nf = get($z, 'pages/history_revision.php?zone=999&rev=1');
    $variants = ['pages/history_revision.php?zone=2&rev=1', 'pages/history_revision.php?zone=3&rev=1', 'pages/history_compare.php?zone=2',
        'pages/history_compare.php?zone=2&from=1&to=2', 'pages/history_revision.php?zone=' . $S['zones']['deleted'] . '&rev=1'];
    $same = true;
    foreach ($variants as $v) {
        $r = get($z, $v);
        $same = $same && $r['status'] === 404 && text($r['body']) !== '' && str_contains($r['body'], 'Eintrag nicht verfügbar');
    }
    ok($nf['status'] === 404 && $same, 'HA13', 'zoneadmin: Revision/Vergleich fremder, gelöschter und nicht vorhandener Zone einheitlich 404');
    $a = session('admin');
    $ra = get($a, 'pages/history_revision.php?zone=' . $S['zones']['deleted'] . '&rev=1');
    ok($ra['status'] === 200 && str_contains(text($ra['body']), 'h3d-geloescht.u0.test') && str_contains($ra['body'], 'gelöscht'), 'HA14', 'gelöschte Zone: admin lesbar und gekennzeichnet, zoneadmin 404 (HA13)');
    $direct = [];
    foreach (['pages/history_event.php?type=run&ref=' . str_repeat('A', TOKEN_LEN), 'pages/history_event.php?type=cs&ref=1',
        'pages/history_revision.php?zone=2&rev=2', 'pages/history_compare.php?zone=3&from=1&to=1'] as $v) {
        $direct[] = get($z, $v)['status'];
    }
    ok($direct === [404, 404, 404, 404], 'HA15', 'Direktaufrufe ohne Recht bzw. mit erfundener Referenz/ID: 404 ' . json_encode($direct));
    $crumbs = true;
    foreach (['pages/history.php' => 'History', 'pages/history_revision.php?zone=1&rev=1' => 'Revision',
        'pages/history_compare.php?zone=1' => 'Revisionsvergleich'] as $p => $here) {
        $b = get($a, $p)['body'];
        $crumbs = $crumbs && preg_match('#<a href="pages/history.php" class="active">#', $b) === 1
            && preg_match('#<span class="here" aria-current="page">' . preg_quote($here, '#') . '</span>#', $b) === 1;
    }
    ok($crumbs, 'HA16', 'aktive Navigation und Pfadangabe auf Liste, Revision und Vergleich');

    // HA17 (Review R2): Entzug zwischen paginierten Revisionsabfragen mit einem tatsächlich ausgegebenen Revisionscursor
    restore();
    $z = session('zoneadmin');
    $c1 = get($z, 'pages/history_compare.php?zone=1');
    $older = nextHref($c1['body']);
    $before = $older !== null ? get($z, $older) : ['status' => 0, 'body' => ''];
    $GLOBALS['root']->exec('DELETE FROM `' . DB . '`.user_zones WHERE user_id = 2');
    $after = $older !== null ? get($z, $older) : ['status' => 0, 'body' => ''];
    $afterSel = $older !== null ? get($z, $older . '&from=1&to=2') : ['status' => 0, 'body' => ''];
    $nf = get($z, 'pages/history_compare.php?zone=999');
    $nfc = get($z, 'pages/history_compare.php?zone=999&rcursor=' . (queryOf((string)$older)['rcursor'] ?? 'x'));
    $ha17 = ['cursor' => $older !== null && isset(queryOf($older)['rcursor']) && strlen(queryOf($older)['rcursor']) === TOKEN_LEN,
        'before' => $before['status'] === 200 && str_contains($before['body'], 'dm-hist-revlist'),
        'after' => $after['status'], 'afterSel' => $afterSel['status'], 'nf' => $nf['status'],
        'same' => text($after['body']) === text($nf['body']) && text($afterSel['body']) === text($nf['body']),
        'noData' => !str_contains($after['body'], 'dm-hist-revlist') && !str_contains($after['body'], 'name="from"') && !str_contains($after['body'], 'u0.test')
            && !preg_match('/Revision \d+/', text($after['body']))];
    ok($ha17 === ['cursor' => true, 'before' => true, 'after' => 404, 'afterSel' => 404, 'nf' => 404, 'same' => true, 'noData' => true], 'HA17',
        'Entzug zwischen Revisionsseiten: gültiger Cursor ⇒ 404 wie nicht vorhanden, keine Auswahl, keine Metadaten ' . json_encode($ha17));
    // HA18 (Review R2): Revisionscursor nach Löschung der Zone (zoneadmin 404; admin behält die Historie gelöschter Zonen)
    restore();
    $z = session('zoneadmin');
    $a = session('admin');
    $zOlder = nextHref(get($z, 'pages/history_compare.php?zone=1')['body']);
    $aOlder = nextHref(get($a, 'pages/history_compare.php?zone=1')['body']);
    get($a, 'pages/zones.php');
    $del = cgi('POST', 'actions/zone_delete.php', http_build_query(['csrf_token' => csrfFromSession($a), 'id' => '1']), $a);
    $gone = (int)$GLOBALS['root']->query('SELECT COUNT(*) FROM `' . DB . '`.zones WHERE id = 1')->fetchColumn() === 0;
    $zAfter = get($z, (string)$zOlder);
    $aAfter = get($a, (string)$aOlder);
    $nf = get($z, 'pages/history_compare.php?zone=999');
    $ha18 = ['deleted' => $gone && $del['status'] === 302, 'zoneadmin' => $zAfter['status'], 'same' => text($zAfter['body']) === text($nf['body']),
        'noData' => !str_contains($zAfter['body'], 'dm-hist-revlist'), 'admin' => $aAfter['status'], 'adminRows' => substr_count($aAfter['body'], 'pages/history_revision.php?zone=1&amp;rev=') > 0];
    ok($ha18 === ['deleted' => true, 'zoneadmin' => 404, 'same' => true, 'noData' => true, 'admin' => 200, 'adminRows' => true], 'HA18',
        'Revisionscursor nach Löschung der Zone: zoneadmin 404 wie nicht vorhanden; admin liest die gelöschte Zone weiter ' . json_encode($ha18));
}

/* ================================================================ B Referenzen und Sitzungsschlüssel */
if ($G('B')) {
    restore();
    $a = session('admin');
    $l1 = get($a, 'pages/history.php?range=30d');
    $k1 = sessEdit($a)['history_ref_key']['k'] ?? null;
    $row = rows($l1['body'])[0];
    get($a, 'pages/history.php?range=30d&category=dns');
    $k2 = sessEdit($a)['history_ref_key']['k'] ?? null;
    $d = get($a, $row['src']);
    ok(is_string($k1) && strlen($k1) === 32 && $k1 === $k2 && $d['status'] === 200, 'HB01', 'Schlüssel 32 Byte, stabil über Requests; Referenz aus Request 1 in Request 3 gültig');
    ok($d['status'] === 200 && str_contains($d['body'], 'data-dm-hist-fragment'), 'HB02', 'Referenz derselben Sitzung: Detail 200');
    $a2 = session('admin');
    $other = get($a2, $row['src']);
    ok($other['status'] === 404, 'HB03', 'andere Sitzung desselben Benutzers: 404');
    [$c4] = loginAs('u0admin2', 'u0admin2');
    ok(get($c4, $row['src'])['status'] === 404, 'HB04', 'anderer Benutzer (admin): 404');
    // HB05: Referenz einer zoneadmin-Sitzung in der admin-Sitzung desselben Schlüssels ist nicht erzeugbar (Schlüssel je
    // Sitzung); geprüft wird die Rollenbindung über den Schlüssel einer Sitzung, deren Rolle in der Datenbank wechselt
    $z = session('zoneadmin');
    $zr = rows(get($z, 'pages/history.php?range=30d')['body'])[0];
    ok(get($a, $zr['src'])['status'] === 404 && get($z, $row['src'])['status'] === 404, 'HB05', 'Referenzen zwischen admin- und zoneadmin-Sitzung: 404 in beide Richtungen');
    $runRow = null;
    $csRow = null;
    foreach (rows($l1['body']) as $r) {
        if ($r['type'] === 'run' && $runRow === null) { $runRow = $r; }
        if ($r['type'] === 'cs' && $csRow === null) { $csRow = $r; }
    }
    $opts = options($l1['body'], 'actor');
    $actorRef = $opts[1]['value'] ?? 'x';
    $wrong = [
        get($a, 'pages/history_event.php?' . $q(['type' => 'run', 'ref' => $csRow['ref']]))['status'],
        get($a, 'pages/history_event.php?' . $q(['type' => 'cs', 'ref' => $runRow['ref']]))['status'],
        get($a, 'pages/history_event.php?' . $q(['type' => 'cs', 'ref' => $actorRef]))['status'],
        get($a, 'pages/history_event.php?' . $q(['type' => 'xx', 'ref' => $csRow['ref']]))['status'],
    ];
    ok($wrong === [404, 404, 404, 404], 'HB06', 'falscher Zweck (Änderungsmenge als Lauf, Lauf als Änderungsmenge, Akteur als Ereignis, Typ): 404');
    $ref = $csRow['ref'];
    $flip = $ref;
    $flip[100] = $flip[100] === 'A' ? 'B' : 'A';
    $manip = [];
    foreach ([$flip, substr($ref, 0, -1), $ref . 'A', '', '!!!', str_repeat('A', TOKEN_LEN)] as $m) {
        $manip[] = get($a, 'pages/history_event.php?' . $q(['type' => 'cs', 'ref' => $m]))['status'];
    }
    $bodies = [];
    foreach ([$flip, 'gibt-es-nicht'] as $m) {
        $bodies[] = text(get($a, 'pages/history_event.php?' . $q(['type' => 'cs', 'ref' => $m]))['body']);
    }
    ok($manip === array_fill(0, 6, 404) && $bodies[0] === $bodies[1], 'HB07', 'manipulierte Referenzen: einheitlich 404 mit gleichem Text ' . json_encode($manip));
    $p1 = get($a, 'pages/history.php?range=30d');
    $next = nextHref($p1['body']);
    $nq = queryOf((string)$next);
    $c = $nq['cursor'] ?? '';
    $c[50] = $c[50] === 'A' ? 'B' : 'A';
    $m1 = get($a, 'pages/history.php?' . $q(['range' => '30d', 'asof' => $nq['asof'] ?? '', 'cursor' => $c]));
    ok($m1['status'] === 400 && rows($m1['body']) === [] && str_contains($m1['body'], 'Seitenposition ungültig'), 'HB08', 'manipulierter Cursor: 400, keine Liste');
    $a2 = session('admin');
    $m2 = get($a2, (string)$next);
    ok($m2['status'] === 400 && rows($m2['body']) === [], 'HB09', 'fremder Cursor (andere Sitzung): 400');
    $a3 = session('admin');
    get($a3, 'pages/dashboard.php');
    $noKey = !isset(sessEdit($a3)['history_ref_key']);
    sessEdit($a3, static function (array &$s): void { $s['history_ref_key'] = ['k' => 'zu-kurz', 'b' => []]; });
    $bad = get($a3, 'pages/history.php');
    $after = sessEdit($a3);
    $good = get($a3, 'pages/history.php');
    ok($noKey && $bad['status'] === 503 && !isset($after['history_ref_key']) && $good['status'] === 200 && strlen(sessEdit($a3)['history_ref_key']['k'] ?? '') === 32,
        'HB10', 'kein Schlüssel ohne History-Zugriff; ungültiger Eintrag ⇒ 503 und entfernt; nächster Request erzeugt neuen Schlüssel');
    // HB11 Logout, erneuter Login, Widerruf
    $a4 = session('admin');
    $ref4 = rows(get($a4, 'pages/history.php?range=30d')['body'])[0]['src'];
    $kBefore = sessEdit($a4)['history_ref_key']['k'];
    $lo = $a4;
    cgi('POST', 'logout.php', http_build_query(['csrf_token' => csrfFromSession($lo)]), $lo);
    $afterLogout = get($lo, $ref4);
    [$a5] = loginAs('u0admin', 'u0admin');
    get($a5, 'pages/history.php');
    $kNew = sessEdit($a5)['history_ref_key']['k'] ?? '';
    $old5 = get($a5, $ref4)['status'];
    $GLOBALS['root']->exec('UPDATE `' . DB . '`.users SET session_epoch = session_epoch + 1 WHERE id = 1');
    $rv = get($a5, 'pages/history.php');
    $revoked = sessEdit($a5);
    $hb11 = [$afterLogout['status'], $kNew !== '', $kNew !== $kBefore, $old5, $rv['status'], isset($revoked['history_ref_key'])];
    ok($hb11 === [302, true, true, 404, 302, false], 'HB11', json_encode($hb11) . ' Logout ⇒ Referenz unbrauchbar; neuer Login ⇒ neuer Schlüssel, alte Referenz 404; Widerruf ⇒ Session ohne Schlüssel');
    restore();
    // HB12 Anmeldung in derselben PHP-Session ohne Logout
    $a6 = session('admin');
    $ref6 = rows(get($a6, 'pages/history.php?range=30d')['body'])[0]['src'];
    $k6 = sessEdit($a6)['history_ref_key']['k'];
    $page = cgi('GET', 'login.php', '', $a6);
    $tok = preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page['body'], $m) ? $m[1] : '';
    cgi('POST', 'login.php', http_build_query(['csrf_token' => $tok, 'username' => 'u0admin', 'password' => $GLOBALS['C']['u0admin']]), $a6);
    $afterLogin = sessEdit($a6);
    $r6 = get($a6, $ref6);
    ok(!isset($afterLogin['history_ref_key']) && $r6['status'] === 404 && (sessEdit($a6)['history_ref_key']['k'] ?? '') !== $k6, 'HB12',
        'erneute Anmeldung in derselben PHP-Session: Schlüssel verworfen, alte Referenz 404, neuer Schlüssel');
    // HB13 Schlüssel nie ausgegeben; HB14 Tokenlänge
    $a7 = session('admin');
    $bodies = [];
    $l = get($a7, 'pages/history.php?range=30d');
    $bodies[] = $l['body'];
    foreach (array_slice(rows($l['body']), 0, 10) as $r) {
        $bodies[] = get($a7, $r['src'])['body'];
        $bodies[] = get($a7, 'pages/history_event.php?' . $q(['type' => $r['type'], 'ref' => $r['ref']]))['body'];
    }
    $key = sessEdit($a7)['history_ref_key']['k'];
    $all = implode("\n", $bodies);
    $log = (string)file_get_contents(T . '/app.log');
    $forms = [$key, base64_encode($key), rtrim(strtr(base64_encode($key), '+/', '-_'), '='), bin2hex($key)];
    $leak = array_filter($forms, static fn ($f) => str_contains($all, $f) || str_contains($log, $f) || str_contains(json_encode($a7), $f));
    ok($leak === [] && !str_contains($all, 'history_ref_key'), 'HB13', 'Schlüssel (roh, base64, base64url, hex) in keiner Antwort, keinem Log, keinem Cookie');
    $lens = [];
    foreach (hrefs($all) as $h) {
        foreach (['ref', 'cursor', 'actor', 'h_cursor', 'h_actor'] as $k) {
            $v = queryOf($h)[$k] ?? null;
            if ($v !== null && $v !== '') { $lens[strlen($v)] = true; }
        }
    }
    foreach (options($l['body'], 'actor') as $o) {
        if ($o['value'] !== '') { $lens[strlen($o['value'])] = true; }
    }
    ok(array_keys($lens) === [TOKEN_LEN], 'HB14', 'alle Referenzen, Cursor und Akteursreferenzen ' . TOKEN_LEN . ' Zeichen ' . json_encode(array_keys($lens)));
}

/* ================================================================ C Filter und Paginierung */
if ($G('C')) {
    restore();
    $a = session('admin');
    $z = session('zoneadmin');
    $d = get($a, 'pages/history.php');
    $rd = rows($d['body']);
    ok($d['status'] === 200 && count($rd) === 50 && selected($d['body'], 'range')['value'] === '24h' && selected($d['body'], 'category')['value'] === 'all'
        && nextHref($d['body']) !== null, 'HC01', 'Standard: 24 h, alle Kategorien, 50 Zeilen, Weiter-Link');
    $rs = [];
    foreach (['1h', '12h', '24h', '7d', '30d'] as $r) {
        $x = get($a, 'pages/history.php?range=' . $r);
        $rs[] = $x['status'] === 200 && selected($x['body'], 'range')['value'] === $r && seq(array_slice(rows($x['body']), 0, 5)) === array_slice(oracle($GLOBALS['ADMIN'], ['range' => $r]), 0, 5);
    }
    ok(!in_array(false, $rs, true), 'HC02', 'Zeiträume 1h/12h/24h/7d/30d: 200, markiert, Reihenfolge wie Core');
    $now = (string)$GLOBALS['root']->query('SELECT NOW()')->fetchColumn();
    $from = (string)$GLOBALS['root']->query('SELECT NOW() - INTERVAL 2 HOUR')->fetchColumn();
    $form = ['f' => '1', 'range' => 'custom', 'from' => str_replace(' ', 'T', substr($from, 0, 16)), 'to' => str_replace(' ', 'T', substr($now, 0, 19)),
        'category' => 'all', 'zone' => '', 'operation' => '', 'actor' => '', 'channel' => '', 'server' => '', 'result' => ''];
    $cu = get($a, 'pages/history.php?' . $q($form));
    $exp = oracle($GLOBALS['ADMIN'], ['range' => 'custom', 'from' => substr($from, 0, 16) . ':00', 'to' => substr($now, 0, 19)]);
    ok($cu['status'] === 200 && seq(rows($cu['body'])) === array_slice($exp, 0, 50) && str_contains($cu['body'], 'value="' . $form['from'] . ':00"'), 'HC03',
        'benutzerdefiniert über das Formular (datetime-local, ohne JavaScript): Ergebnis wie Core, Eingabe unverändert');
    $bad = [];
    foreach ([['range' => 'custom', 'from' => '2026-02-31T10:00', 'to' => '2026-03-01T10:00'], ['range' => 'custom', 'from' => 'gestern', 'to' => 'heute'],
        ['range' => 'custom', 'from' => '2026-12-01T10:00', 'to' => '2026-11-01T10:00'], ['range' => '24h', 'from' => '2026-12-01 10:00:00']] as $in) {
        $x = get($a, 'pages/history.php?' . $q($in));
        $bad[] = $x['status'] === 400 && rows($x['body']) === [] && str_contains($x['body'], 'Ungültige Filterangabe');
    }
    ok(!in_array(false, $bad, true), 'HC04', 'ungültiges Datum, Text, vertauschte Grenzen, Beginn/Ende bei relativem Zeitraum (Link): 400');
    $combo = ['range' => '30d', 'category' => 'publish', 'zone' => '1', 'operation' => 'publish.zone', 'channel' => 'web', 'result' => 'partial'];
    $x = get($a, 'pages/history.php?' . $q($combo));
    $exp = oracle($GLOBALS['ADMIN'], $combo);
    ok($x['status'] === 200 && seq(rows($x['body'])) === $exp && count($exp) === 1, 'HC05', 'kombinierte Filter (Kategorie, Zone, Operation, Kanal, Ergebnis) = Core (' . count($exp) . ')');
    $ao = options($d['body'], 'zone');
    $labels = array_column($ao, 'label');
    ok(in_array('h3d-geloescht.u0.test (gelöscht)', $labels, true) && in_array('other.u0.test', $labels, true) && options($d['body'], 'server') !== [], 'HC06',
        'admin: Zonen einschließlich gelöschter (gekennzeichnet), Serveroptionen vorhanden');
    $zd = get($z, 'pages/history.php');
    ok(array_column(options($zd['body'], 'zone'), 'label') === ['Alle', 'u0.test'] && !str_contains($zd['body'], 'name="server"'), 'HC07', 'zoneadmin: nur u0.test, kein Serverfilter');
    $inv = [];
    foreach (['category=x', 'channel=fax', 'result=synced', 'operation=publish.foo', 'operation=user.create', 'zone=0', 'zone=-1', 'zone=1e3', 'server=abc', 'range=2h', 'asof=morgen'] as $p) {
        $inv[$p] = get($z, 'pages/history.php?' . $p)['status'];
    }
    ok(array_unique(array_values($inv)) === [400], 'HC08', 'unzulässige Werte (inkl. Operation außerhalb des zoneadmin-Katalogs): 400 ' . json_encode($inv));
    $arr = [];
    foreach (['zone[]=1', 'range[a]=1', 'cursor[]=x', 'actor[x]=1', 'category[]=all&category[]=dns'] as $p) {
        $arr[$p] = get($a, 'pages/history.php?' . $p)['status'];
    }
    ok(array_unique(array_values($arr)) === [400], 'HC09', 'Arrays und verschachtelte Parameter: 400 ' . json_encode($arr));
    $e = get($a, 'pages/history.php?range=custom&from=2020-01-01 00:00:00&to=2020-01-02 00:00:00');
    ok($e['status'] === 200 && rows($e['body']) === [] && str_contains($e['body'], 'Keine Ereignisse') && in_array('pages/history.php', hrefs($e['body']), true), 'HC10',
        'leere Ergebnismenge: Leerzustand mit Zurücksetzen');
    ok(in_array('pages/history.php', hrefs($x['body']), true), 'HC11', 'Zurücksetzen: Link auf pages/history.php ohne Parameter');
    foreach (['admin' => [$a, $GLOBALS['ADMIN']], 'zoneadmin' => [$z, $GLOBALS['ZONEADMIN']]] as $role => [$c, $actor]) {
        $pages = allPages($c, 'pages/history.php?range=30d');
        $all = [];
        foreach ($pages as $pg) {
            $all = array_merge($all, seq(rows($pg['body'])));
        }
        $exp = oracle($actor, ['range' => '30d']);
        $asofs = array_unique(array_map(static fn ($pg) => preg_match('#rel="next" href="[^"]*asof=([^&"]+)#', $pg['body'], $m) ? $m[1] : '-', $pages));
        if ($role === 'admin') {
            $dbCount = (int)$GLOBALS['root']->query('SELECT (SELECT COUNT(*) FROM `' . DB . '`.history_change_sets) + (SELECT COUNT(*) FROM `' . DB . '`.publish_runs)')->fetchColumn();
            ok(count($pages) >= 3 && $all === $exp && count($all) === $dbCount && count(array_unique($all)) === count($all), 'HC12',
                "Paginierung admin über " . count($pages) . " Seiten: vollständig ($dbCount), ohne Duplikate, Ordnung = Core");
        } else {
            ok(count($pages) >= 3 && $all === $exp && count(array_unique($all)) === count($all), 'HC12z', 'Paginierung zoneadmin über ' . count($pages) . ' Seiten = Core, ohne Duplikate');
        }
        if ($role === 'admin') {
            ok(count(array_diff($asofs, ['-'])) === 1, 'HC14', 'asof bleibt über alle Folgeseiten gleich');
        }
    }
    $tie = $norm($tsRun($RUN['published']));
    $allA = [];
    foreach (allPages($a, 'pages/history.php?range=30d') as $pg) {
        $allA = array_merge($allA, seq(rows($pg['body'])));
    }
    $iCs = array_search('cs|' . $tie, $allA, true);
    $iRun = array_search('run|' . $tie, $allA, true);
    ok($iCs !== false && $iRun !== false && $iCs < $iRun && $norm($tsCs($CS['zone_update'])) === $tie, 'HC13', 'gleicher Zeitstempel in beiden Quellen: Änderungsmenge vor Lauf');
    // HC15 Filterwechsel: Formular ohne Position; Cursor mit anderem Filter
    $p1 = get($a, 'pages/history.php?range=30d');
    preg_match('#<form method="get" action="pages/history.php" class="dm-card dm-hist-filters".*?</form>#s', $p1['body'], $fm);
    $fields = formFor($fm[0] ?? '', 'pages/history.php')['fields'] ?? [];
    $nq = queryOf((string)nextHref($p1['body']));
    $mix = get($a, 'pages/history.php?' . $q(['range' => '30d', 'category' => 'dns', 'asof' => $nq['asof'], 'cursor' => $nq['cursor']]));
    ok(!array_filter($fields, static fn ($f) => str_starts_with($f, 'cursor:') || str_starts_with($f, 'asof:')) && $mix['status'] === 400, 'HC15',
        'Filterformular ohne cursor/asof; Cursor mit geändertem Filter ⇒ 400 (keine Fortsetzung)');
    $p2 = get($a, (string)nextHref($p1['body']));
    $refresh = array_values(array_filter(hrefs($p2['body']), static fn ($h) => str_starts_with($h, 'pages/history.php?range=30d')));
    ok(in_array('pages/history.php?range=30d', $refresh, true), 'HC16', 'Aktualisieren: Filter ohne asof/cursor');
    // HC17 Rückkehr aus Detail, Revision und Vergleich mit vollem Kontext
    $p2rows = rows($p2['body']);
    $ctxUrl = (string)nextHref($p1['body']);
    $ev = get($a, 'pages/history_event.php?' . $q(['type' => $p2rows[0]['type'], 'ref' => $p2rows[0]['ref']] + array_combine(
        array_map(static fn ($k) => 'h_' . $k, array_keys(queryOf($ctxUrl))), array_values(queryOf($ctxUrl)))));
    $back = array_values(array_filter(hrefs($ev['body']), static fn ($h) => str_starts_with($h, 'pages/history.php?')));
    $revLink = array_values(array_filter(hrefs($ev['body']), static fn ($h) => str_starts_with($h, 'pages/history_revision.php') || str_starts_with($h, 'pages/history_compare.php')));
    $chain = $revLink !== [] ? get($a, $revLink[0]) : ['body' => ''];
    $back2 = array_values(array_filter(hrefs($chain['body']), static fn ($h) => str_starts_with($h, 'pages/history.php?')));
    $pBack = $back !== [] ? get($a, $back[0]) : ['body' => '', 'status' => 0];
    ok($back !== [] && queryOf($back[0]) == queryOf($ctxUrl) && $back2 !== [] && queryOf($back2[0]) == queryOf($ctxUrl)
        && $pBack['status'] === 200 && seq(rows($pBack['body'])) === seq($p2rows), 'HC17', 'Rückkehr aus Ereignis und Revision/Vergleich: gleicher Filter- und Positionskontext, gleiche Seite');
    // HC18 Akteursfilter mit neu versiegelten Referenzen
    $zoneActor = array_values(array_filter(options($p1['body'], 'actor'), static fn ($o) => str_starts_with($o['label'], 'u0zone')))[0] ?? null;
    $f1 = get($a, 'pages/history.php?' . $q(['range' => '30d', 'actor' => $zoneActor['value'] ?? 'x']));
    $f2 = get($a, (string)nextHref($f1['body']));
    $s1 = selected($f1['body'], 'actor');
    $s2 = selected($f2['body'], 'actor');
    $expA = oracle($GLOBALS['ADMIN'], ['range' => '30d', 'category' => 'all']);
    ok($zoneActor !== null && $f1['status'] === 200 && $f2['status'] === 200 && str_starts_with($s1['label'], 'u0zone') && str_starts_with($s2['label'], 'u0zone')
        && $s2['value'] !== $zoneActor['value'] && strlen($s2['value']) === TOKEN_LEN, 'HC18', 'Akteursfilter: auf Folgeseite mit neu versiegelter Referenz erkannt und ausgewählt');
    $past = get($a, 'pages/history.php?' . $q(['range' => 'custom', 'from' => '2020-01-01 00:00:00', 'to' => '2020-01-02 00:00:00', 'actor' => $zoneActor['value'] ?? 'x']));
    $sp = selected($past['body'], 'actor');
    $refreshP = array_values(array_filter(hrefs($past['body']), static fn ($h) => str_contains($h, 'actor=')));
    ok($past['status'] === 200 && $sp['value'] === ($zoneActor['value'] ?? '') && str_contains($sp['label'], 'nicht in der aktuellen Auswahl')
        && !str_contains($sp['label'], 'u0zone') && $refreshP !== [], 'HC19', 'Akteur nicht in den Optionen: Filter aktiv (Auswahl, Links), neutrale Bezeichnung ohne Name/ID');
    $bad = $zoneActor['value'] ?? 'x';
    $bad[60] = $bad[60] === 'A' ? 'B' : 'A';
    ok(get($a, 'pages/history.php?' . $q(['range' => '30d', 'actor' => $bad]))['status'] === 400, 'HC20', 'manipulierte Akteursreferenz: 400');
    $fut = (string)$GLOBALS['root']->query("SELECT DATE_FORMAT(NOW() + INTERVAL 1 DAY, '%Y-%m-%d %H:%i:%s')")->fetchColumn();
    ok(get($a, 'pages/history.php?' . $q(['asof' => $fut]))['status'] === 400, 'HC21', 'asof in der Zukunft: 400');

    // HC22 (Review R1): Kontext über die tatsächlich aus der Ereignisliste erzeugte Fragment-URL – gefilterte Folgeseite
    // mit Akteursfilter, Fragment, weiterführende Links (Ereignis, Revision, Vergleich, Verknüpfungen) und Rückkehr
    $adminActor = array_values(array_filter(options($p1['body'], 'actor'), static fn ($o) => str_starts_with($o['label'], 'u0admin ')))[0] ?? null;
    $l1 = get($a, 'pages/history.php?' . $q(['range' => '30d', 'operation' => 'record.create', 'actor' => $adminActor['value'] ?? 'x']));
    $nextUrl = (string)nextHref($l1['body']);
    $l2 = get($a, $nextUrl);
    $listCtx = queryOf($nextUrl);
    $rows2 = rows($l2['body']);
    $ctxOk = static function (string $url) use ($listCtx): bool {
        $qq = queryOf($url);
        foreach ($listCtx as $k => $v) {
            if (($qq['h_' . $k] ?? null) !== $v) { return false; }
        }
        return true;
    };
    $backOf = static fn (string $html): ?array => ($b = array_values(array_filter(hrefs($html), static fn ($h) => str_starts_with($h, 'pages/history.php?')))) !== [] ? queryOf($b[0]) : null;
    $hc22 = ['page2' => $l2['status'] === 200 && count($rows2) >= 5 && isset($listCtx['cursor'], $listCtx['asof'], $listCtx['actor'], $listCtx['operation'])];
    $row = $rowAt($rows2, 'cs', $norm($tsCs($CS['autoptr_a'])));
    $frag = $row !== null ? get($a, $row['src']) : ['status' => 0, 'body' => ''];
    $fl = array_values(array_filter(hrefs($frag['body']), static fn ($h) => str_starts_with($h, 'pages/history')));
    $hc22['fragment'] = $row !== null && $frag['status'] === 200 && str_contains($frag['body'], 'data-dm-hist-fragment');
    $hc22['fragmentLinksCtx'] = $fl !== [] && array_values(array_filter($fl, static fn ($h) => !$ctxOk($h))) === [];
    // Das Fragment versiegelt Referenzen neu (zufällige Nonce): „Vollständige Ansicht“ über den Linktext bestimmen
    $full = preg_match('#<a class="btn btn-sm btn-outline-primary" href="([^"]+)">Vollständige Ansicht</a>#u', $frag['body'], $fm) ? dec($fm[1]) : null;
    $related = array_values(array_filter($fl, static fn ($h) => str_starts_with($h, 'pages/history_event.php') && $h !== $full));
    $revL = array_values(array_filter($fl, static fn ($h) => str_starts_with($h, 'pages/history_revision.php')))[0] ?? null;
    $cmpL = array_values(array_filter($fl, static fn ($h) => str_starts_with($h, 'pages/history_compare.php')))[0] ?? null;
    $hc22['links'] = [$full !== null, count($related) >= 1, $revL !== null, $cmpL !== null];
    $back = [];
    foreach (['event' => $full, 'revision' => $revL, 'compare' => $cmpL, 'related' => $related[0] ?? null] as $k => $u) {
        $pg = $u !== null ? get($a, $u) : ['status' => 0, 'body' => ''];
        $bq = $backOf($pg['body']);
        $further = array_values(array_filter(hrefs($pg['body']), static fn ($h) => preg_match('#^pages/history_(event|revision|compare)\.php#', $h) === 1));
        $back[$k] = [$pg['status'], $bq == $listCtx, array_values(array_filter($further, static fn ($h) => !$ctxOk($h))) === []];
    }
    $hc22['targets'] = $back;
    $ret = get($a, 'pages/history.php?' . http_build_query($backOf((string)get($a, (string)$revL)['body']) ?? [], '', '&', PHP_QUERY_RFC3986));
    $hc22['return'] = $ret['status'] === 200 && seq(rows($ret['body'])) === seq($rows2) && str_starts_with((string)(selected($ret['body'], 'actor')['label'] ?? ''), 'u0admin');
    $expect = ['page2' => true, 'fragment' => true, 'fragmentLinksCtx' => true, 'links' => [true, true, true, true],
        'targets' => ['event' => [200, true, true], 'revision' => [200, true, true], 'compare' => [200, true, true], 'related' => [200, true, true]], 'return' => true];
    ok($hc22 === $expect, 'HC22', 'Kontext über die Fragment-URL der Liste (Folgeseite, Akteursfilter, asof, Cursor): Fragmentlinks, Ereignis, Revision, Vergleich, Verknüpfung und Rückkehr auf dieselbe Seite ' . json_encode($hc22));
}

/* ================================================================ D Fachliche Darstellung */
if ($G('D')) {
    restore();
    $a = session('admin');
    $z = session('zoneadmin');
    $listA = implode('', array_map(static fn ($p) => $p['body'], allPages($a, 'pages/history.php?range=30d')));
    $rowsA = rows($listA);
    $listZ = implode('', array_map(static fn ($p) => $p['body'], allPages($z, 'pages/history.php?range=30d')));
    $rowsZ = rows($listZ);
    $frag = static fn (array &$c, ?array $row): string => $row === null ? '' : get($c, $row['src'])['body'];
    $full = static fn (array &$c, ?array $row): string => $row === null ? '' : get($c, 'pages/history_event.php?' . $q(['type' => $row['type'], 'ref' => $row['ref']]))['body'];
    $csRow = static fn (array $rows, string $label) => $GLOBALS['rowAt']($rows, 'cs', $GLOBALS['norm']($GLOBALS['tsCs']($GLOBALS['CS'][$label])));
    $runRow = static fn (array $rows, string $label) => $GLOBALS['rowAt']($rows, 'run', $GLOBALS['norm']($GLOBALS['tsRun']($GLOBALS['RUN'][$label])));
    $GLOBALS['rowAt'] = $rowAt; $GLOBALS['norm'] = $norm; $GLOBALS['tsCs'] = $tsCs; $GLOBALS['tsRun'] = $tsRun; $GLOBALS['CS'] = $CS; $GLOBALS['RUN'] = $RUN;

    $r = $csRow($rowsA, 'zoneadmin');
    $f = text($frag($a, $r));
    ok($r !== null && str_contains($r['html'], 'u0.test') && str_contains($f, 'h3d-zoneadmin 3600 A 192.0.2.66') && str_contains($f, 'Revision'), 'HD01',
        'Änderungsmenge einer Zone: Zone, Revision, Diff mit hinzugefügtem Record');
    $ra = $csRow($rowsA, 'autoptr_a');
    $fa = text($full($a, $ra));
    $rz = $csRow($rowsZ, 'autoptr_a');
    $fz = $full($z, $rz);
    ok($ra !== null && str_contains($fa, 'u0.test') && $rz !== null && !str_contains($fz, 'in-addr.arpa') && !preg_match('#\+\d+ weitere#', $rz['html']), 'HD02',
        'zonenübergreifend (AutoPTR): admin vollständig; zoneadmin nur sichtbare Zone ohne Hinweis auf verdeckte');
    $ru = $csRow($rowsA, 'record_update');
    $fu = text($frag($a, $ru));
    ok(str_contains($fu, 'www 3600 A 192.0.2.80') && str_contains($fu, 'www 1800 A 192.0.2.88'), 'HD03', 'Record-Änderung: alter und neuer Stand als Paar');
    $rzu = $csRow($rowsA, 'zone_update');
    $fzu = $full($a, $rzu);
    ok($rzu !== null && str_contains($rzu['html'], '>DNS<') && str_contains($rzu['html'], '>Audit<') && str_contains(text($fzu), 'TTL'), 'HD04', 'DNS und Audit in derselben Änderungsmenge: beide Kategorien');
    $tzu = text($fzu);
    $rs = $csRow($rowsA, 'server_update');
    $ts = text($full($a, $rs));
    $rud = text($full($a, $csRow($rowsA, 'user_disable')));
    ok(str_contains($tzu, 'Beschreibung') && str_contains($tzu, '<b>H3D</b> Beschreibung "x" & <script>H3D-XSS</script>') && str_contains($ts, '192.0.2.12')
        && str_contains($ts, '192.0.2.22') && str_contains($rud, 'Aktiv') && str_contains($rud, 'Ja') && str_contains($rud, 'Nein'), 'HD05',
        'Audit Vorher/Nachher (Zone, Server, Benutzer) wie gespeichert');
    $rel = $full($a, $ra);
    $dr = $full($a, $csRow($rowsA, 'after_drift'));
    ok(str_contains(text($rel), 'Verknüpfte Änderungsmengen') && str_contains(text($rel), 'Automatischer PTR-Record') && str_contains(text($dr), 'Abweichung außerhalb der Anwendung'),
        'HD06', 'AutoPTR- und Drift-Verknüpfungen mit Links');
    ok(str_contains(text($rel), 'Abhängigkeiten') && !str_contains(text($fz), 'Abhängigkeiten') && !str_contains(text($fz), 'Verknüpfte'), 'HD07',
        'Abhängigkeiten/Verknüpfungen: admin sichtbar, zoneadmin nicht (fremde Reverse-Zone)');
    $labels = ['published' => 'veröffentlicht (operativ)', 'partial' => 'teilweise', 'failed' => 'fehlgeschlagen', 'unknown' => 'Offen / Unbekannt'];
    $hd08 = [];
    foreach ($labels as $run => $label) {
        $rr = $runRow($rowsA, $run);
        $hd08[$run] = [$rr !== null, $rr !== null && str_contains($rr['html'], $label), $rr !== null && str_contains(text($frag($a, $rr)), $label)];
    }
    $pa = text($full($a, $runRow($rowsA, 'publish_all')));
    $hd08['all'] = [str_contains($pa, 'teilweise'), str_contains($pa, 'veröffentlicht (operativ)')];
    ok(!in_array(false, array_merge(...array_values($hd08)), true), 'HD08', 'D3: published/partial/failed/unknown lokalisiert in Zeile und Detail '
        . json_encode([$hd08, $S['outcomes']]));
    $r5 = $runRow($rowsA, 'r5_u0');
    $t5 = text($full($a, $r5));
    $r5z = $runRow($rowsZ, 'r5_u0');
    $f5 = $full($a, $r5);
    ok($r5 !== null && str_contains($r5['html'], 'kein registrierter Zonenversuch') && str_contains($t5, 'Kein registrierter Zonenversuch') && str_contains($t5, 'ID 1')
        && !str_contains($f5, 'dm-hist-targets') && !str_contains($f5, 'dm-hist-rev-head') && $r5z === null, 'HD09', 'R5: Lauf ohne Versuch mit Hinweis und angefragter Zone (admin), keine erfundenen Ziele; zoneadmin nicht sichtbar');
    $hd10 = [];
    foreach ([['zone' => '1', 'result' => 'partial'], ['zone' => '2'], ['server' => '2', 'result' => 'failed'], ['zone' => '2', 'result' => 'failed']] as $in) {
        $in = ['range' => '30d', 'category' => 'publish'] + $in;
        $hd10[] = seq(rows(get($a, 'pages/history.php?' . $q($in))['body'])) === oracle($GLOBALS['ADMIN'], $in);
    }
    ok(!in_array(false, $hd10, true), 'HD10', 'kombinierte Zone-/Server-/Ergebnisfilter = Core (inkl. R5 beim reinen Zonenfilter)');
    $pz = $full($z, $runRow($rowsZ, 'partial'));
    $pA = $full($a, $runRow($rowsA, 'partial'));
    $hd11 = [str_contains(text($pA), 'Diagnose (Administrator)'), str_contains(text($pA), 'H3D-GEHEIM-SENTINEL'), str_contains(text($pA), 'Nachweis der Übernahme'),
        !str_contains(text($pz), 'Diagnose'), !str_contains($pz, 'H3D-GEHEIM-SENTINEL'), str_contains(text($pz), 'vom Zielserver abgelehnt')];
    if (in_array(false, $hd11, true)) {
        file_put_contents('/root/h3d-dev/hd11.txt', text($pA) . "\n=====\n" . text($pz));
    }
    ok(!in_array(false, $hd11, true), 'HD11', json_encode($hd11) . ' ' .
        'Publish-Diagnosen: admin mit Fehlertext/L2; zoneadmin nur Zustand und öffentlicher Grund');
    $rev = get($a, 'pages/history_revision.php?zone=1&rev=2')['body'];
    ok(preg_match('#ns2\.u0\.test</span> <span class="dm-hist-note">\(Name zum Zeitpunkt\)#', $pA) === 1 && str_contains(text($pA), 'u0admin (aktueller Name)')
        && str_contains(text($rev), 'Servernamen: aktueller Name') && str_contains(text($full($a, $ru)), 'u0admin (Name zum Zeitpunkt)'), 'HD12',
        'Namensquellen: Zielserver historisch, Snapshot-Server aktuell, Publish-Akteur aktuell, Änderungs-Akteur zum Zeitpunkt');
    $last = (int)$GLOBALS['root']->query('SELECT head_revision_no FROM `' . DB . '`.zone_history_state WHERE zone_id = 1')->fetchColumn();
    $recs = (int)$GLOBALS['root']->query('SELECT COUNT(*) FROM `' . DB . '`.records WHERE zone_id = 1')->fetchColumn();
    $hr = get($a, "pages/history_revision.php?zone=1&rev=$last")['body'];
    ok(substr_count($hr, '<td class="dm-mono dm-hist-content">') === $recs && str_contains(text($hr), 'Zonenfelder') && str_contains(text($hr), 'Serverzuweisungen')
        && str_contains(text($hr), 'Head zum Lesezeitpunkt'), 'HD13', "vollständiger Snapshot: alle $recs Records, Zonenfelder, Server");
    $r1 = text(get($a, 'pages/history_revision.php?zone=1&rev=1')['body']);
    ok(str_contains($r1, 'Erste Revision') && str_contains(text($rev), 'Vergleich mit Revision 1'), 'HD14', 'Diff zur Vorgängerrevision bzw. erste Revision');
    $c12 = get($a, 'pages/history_compare.php?zone=1&from=1&to=3')['body'];
    $c21 = get($a, 'pages/history_compare.php?zone=1&from=3&to=1')['body'];
    preg_match_all('#dm-diff-(add|del)"><span class="dm-diff-mark" aria-hidden="true">[^<]+</span><span class="dm-diff-text">([^<]*)#u', $c12, $m12);
    preg_match_all('#dm-diff-(add|del)"><span class="dm-diff-mark" aria-hidden="true">[^<]+</span><span class="dm-diff-text">([^<]*)#u', $c21, $m21);
    $flip = array_map(static fn ($k) => $k === 'add' ? 'del' : 'add', $m21[1]);
    sort($flip);
    $k12 = $m12[1];
    sort($k12);
    ok(str_contains(text($c12), 'Revision 1 → Revision 3') && str_contains(text($c21), 'Revision 3 → Revision 1') && $k12 === $flip && $m12[1] !== [], 'HD15',
        'Vergleich beide Richtungen: Richtung angezeigt, Diff gespiegelt');
    $same = get($a, 'pages/history_compare.php?zone=1&from=2&to=2')['body'];
    ok(str_contains(text($same), 'Beide Revisionen haben denselben Inhalt') && str_contains(text($same), 'Keine inhaltlichen Unterschiede'), 'HD16', 'identische Revisionen / leerer Diff');
    $dk = text($full($a, $csRow($rowsA, 'dkim')));
    $sp = text($full($a, $csRow($rowsA, 'special')));
    $spRev = text($hr);
    ok(str_contains($dk, $S['content']['dkim']) && str_contains($sp, $S['content']['special']) && str_contains($spRev, $S['content']['special'])
        && str_contains($spRev, $S['content']['dkim']), 'HD17', 'lange/mehrteilige/spezielle Inhalte vollständig und unverändert (Detail und Snapshot)');
    $ts0 = $tsCs($CS['zoneadmin']);
    $wall = substr($ts0, 8, 2) . '.' . substr($ts0, 5, 2) . '.' . substr($ts0, 0, 4) . ' ' . substr($ts0, 11, 8);
    ok(str_contains($listA, 'Zeitpunkte: gespeicherte Wanduhrzeit der Datenbank') && str_contains($csRow($rowsA, 'zoneadmin')['html'], $wall)
        && !preg_match('#(\bUTC\b|\bGMT\b|\bvor \d+ (Sekunden|Minuten|Stunden|Tagen))#u', text($listA))
        && !preg_match('#<time[^>]*datetime="[^"]*(Z|[+-]\d{2}:?\d{2})"#', $listA), 'HD18', 'Zeitbasis: Wanduhrzeit unverändert, gekennzeichnet, ohne Zone/Alter');
    $allHtml = $listA . $pA . $pz . $frag($a, $runRow($rowsA, 'published'));
    ok(!preg_match('/>\s*synchron/iu', $allHtml) && !preg_match('/synchron/iu', (string)(require APP . '/web/lang/de.php')['history_result_published'])
        && str_contains(text($allHtml), 'Veröffentlicht heißt nicht synchron.'), 'HD19', 'Publish ≠ Synchronisation: keine Ergebnisbezeichnung „synchron“, Hinweis vorhanden');
    $cmpPages = allPages($a, 'pages/history_compare.php?zone=1', 10);
    $revNos = [];
    foreach ($cmpPages as $pg) {
        preg_match_all('#<tr(?: class="dm-current")?><td><a href="pages/history_revision\.php\?zone=1&amp;rev=(\d+)#', $pg['body'], $mm);
        $revNos = array_merge($revNos, array_map('intval', $mm[1]));
    }
    $missing = get($a, 'pages/history_compare.php?zone=1&from=1&to=99999');
    ok($revNos === range($last, 1) && count($cmpPages) >= 3 && $missing['status'] === 404, 'HD20', "Revisionsauswahl über " . count($cmpPages) . " Seiten vollständig ($last); fehlende Revision 404");
    // HD23 (Review R3): registrierter Zonenversuch ohne Zielzeilen (target_count 0) – Versuchsdiagnose für admin
    $ntRun = $S['no_targets']['run'] ?? null;
    $ntRow = $ntRun !== null ? $rowAt($rowsA, 'run', $norm($tsRun((int)$ntRun))) : null;
    $ntA = $full($a, $ntRow);
    $ntZ = $ntRow !== null ? text(implode('', array_map(static fn ($r) => $full($z, $r), array_filter($rowsZ, static fn ($r) => $r['at'] === $ntRow['at'])))) : '';
    $hd23 = ['attempts' => (int)($S['no_targets']['attempts'] ?? 0), 'row' => $ntRow !== null, 'diag' => str_contains(text($ntA), 'Diagnose (Administrator)'),
        'noTargets' => str_contains(text($ntA), 'Keine Zielserver registriert.'), 'targetCount' => (bool)preg_match('/Anzahl Ziele\s*0/u', text($ntA)), 'zoneadmin' => !str_contains($ntZ, 'Diagnose')];
    ok($hd23 === ['attempts' => 1, 'row' => true, 'diag' => true, 'noTargets' => true, 'targetCount' => true, 'zoneadmin' => true], 'HD23',
        'Zonenversuch ohne Zielzeilen: Admin-Versuchsdiagnose sichtbar, kein Zielserver erfunden, zoneadmin ohne Diagnose ' . json_encode($hd23));
}

/* ================================================================ E Informationsabfluss */
if ($G('E')) {
    restore();
    $z = session('zoneadmin');
    $bodies = [];
    $pages = allPages($z, 'pages/history.php?range=30d');
    foreach ($pages as $pg) {
        $bodies[] = $pg['body'];
        foreach (rows($pg['body']) as $r) {
            $bodies[] = get($z, $r['src'])['body'];
            $ev = get($z, 'pages/history_event.php?' . $q(['type' => $r['type'], 'ref' => $r['ref']]));
            $bodies[] = $ev['body'];
        }
    }
    foreach ([1, 2, 3] as $rv) {
        $bodies[] = get($z, "pages/history_revision.php?zone=1&rev=$rv")['body'];
    }
    $bodies[] = get($z, 'pages/history_compare.php?zone=1&from=1&to=5')['body'];
    foreach (['pages/history_revision.php?zone=2&rev=1', 'pages/history.php?zone[]=1', 'pages/history_event.php?type=cs&ref=x'] as $p) {
        $bodies[] = get($z, $p)['body'];
    }
    $all = implode("\n", $bodies);
    $sent = array_filter(['H3D-FREMD-SENTINEL', 'other.u0.test', '2.0.192.in-addr.arpa', 'h3d-geloescht', 'H3D-GEHEIM-SENTINEL'], static fn ($s) => str_contains($all, $s));
    ok($sent === [], 'HE01', 'zoneadmin: keine fremden Zonen, keine gelöschte Zone, keine Sentinels in ' . count($bodies) . ' Antworten ' . json_encode(array_values($sent)));
    $corr = array_merge($GLOBALS['root']->query('SELECT correlation_id FROM `' . DB . '`.history_change_sets WHERE correlation_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN),
        $GLOBALS['root']->query('SELECT correlation_id FROM `' . DB . '`.publish_runs')->fetchAll(PDO::FETCH_COLUMN));
    $cLeak = array_filter($corr, static fn ($c) => str_contains($all, (string)$c));
    $labels = array_filter(['Änderungsmengen-ID', 'Lauf-ID', 'Versuchs-ID', 'Korrelation', 'Benutzer-ID', 'Laufstatus', 'Laufergebnis', 'Fehlertext', 'HTTP-Status',
        'Fencing', 'Bereinigung', 'History-Wasserstand', 'Angefragte Zone'], static fn ($l) => str_contains(text($all), $l));
    $idParams = [];
    foreach (hrefs($all) as $h) {
        foreach (array_keys(queryOf($h)) as $k) {
            $idParams[$k] = true;
        }
    }
    $allowed = ['range', 'from', 'to', 'category', 'zone', 'operation', 'actor', 'channel', 'server', 'result', 'asof', 'cursor', 'type', 'ref', 'fragment', 'rev', 'rcursor', 'v'];
    $extraParams = array_values(array_filter(array_keys($idParams), static fn ($k) => !in_array(preg_replace('/^h_/', '', $k), $allowed, true)));
    preg_match_all('#\sdata-([a-z-]+)=#', $all, $dm);
    $dataAttrs = array_values(array_unique($dm[1]));
    sort($dataAttrs);
    ok($cLeak === [] && $labels === [] && $extraParams === [] && array_diff($dataAttrs, ['bs-dismiss', 'bs-target', 'bs-toggle', 'dm-diff', 'dm-hist-body', 'dm-hist-custom',
        'dm-hist-fragment', 'dm-hist-range', 'dm-hist-src', 'dm-hist-state', 'theme-set']) === [], 'HE02',
        'zoneadmin: keine Korrelationen, keine ID-/Diagnosefelder, nur bekannte Parameter und data-Attribute ' . json_encode([$labels, $extraParams, $dataAttrs]));
    ok(!str_contains($all, 'Testfehler') && !str_contains($all, 'http_status') && !str_contains($all, 'fence'), 'HE03', 'zoneadmin: keine Fehlertexte, HTTP-Status, Fencing-Werte');
    $a = session('admin');
    $hr = get($a, 'pages/history_revision.php?zone=1&rev=' . (int)$GLOBALS['root']->query('SELECT head_revision_no FROM `' . DB . '`.zone_history_state WHERE zone_id = 1')->fetchColumn())['body'];
    $zuRows = rows(implode('', array_map(static fn ($p) => $p['body'], allPages($a, 'pages/history.php?range=30d&operation=zone.update'))));
    $zu = get($a, 'pages/history_event.php?' . $q(['type' => 'cs', 'ref' => $zuRows[0]['ref'] ?? 'x']))['body'];
    $xss = $hr . $zu . implode('', $bodies);
    ok(!str_contains($xss, '<script>H3D-XSS') && !str_contains($xss, '<b>H3D</b>') && !str_contains($xss, '<b>fett</b>') && str_contains($hr, '&lt;script&gt;H3D-XSS&lt;/script&gt;')
        && str_contains($zu, '&lt;b&gt;H3D&lt;/b&gt;'), 'HE04', 'HTML-/Script-Inhalte historischer Werte nur escapt');
    $refl = get($a, 'pages/history_event.php?' . $q(['type' => 'cs', 'ref' => '"><script>alert(1)</script>', 'h_range' => '"><script>x</script>', 'h_zone' => 'javascript:alert(1)']))['body'];
    $reflHrefs = array_filter(hrefs($refl), static fn ($h) => preg_match('#^(https?:|//|javascript:)#i', $h) === 1 && !str_starts_with($h, 'https://www.twilight-networks.com'));
    ok(!str_contains($refl, '<script>alert') && !str_contains($refl, '<script>x') && $reflHrefs === [], 'HE05', 'reflektierte Parameter escapt, keine fremden Linkziele');
    $err = [get($a, 'pages/history.php?zone[]=1')['body'], get($a, 'pages/history_event.php?type=cs&ref=x')['body'], get($a, 'pages/history_compare.php?zone=1&rcursor=kaputt')['body']];
    $errText = text(implode('', $err));
    ok(!preg_match('/(Exception|SQLSTATE|Stack trace|\/tmp\/dnsmgr|\.php on line|Ungültige Referenz\.)/', $errText), 'HE06', 'Fehlerantworten ohne Ausnahmetext, SQL, Pfade');
    $hdrOk = true;
    $info = [];
    foreach (['pages/history.php', 'pages/history.php?zone[]=1', 'pages/history_event.php?type=cs&ref=x', 'pages/history_event.php?type=cs&ref=x&fragment=1',
        'pages/history_revision.php?zone=1&rev=1', 'pages/history_compare.php?zone=1&from=1&to=2'] as $p) {
        $r = get($a, $p);
        $h = $r['head'] ?? '';
        $one = preg_match('/^Content-Security-Policy: default-src \'self\'; script-src \'self\'; style-src \'self\'/mi', $h) && preg_match('/^X-Content-Type-Options: nosniff/mi', $h)
            && preg_match('/^X-Frame-Options: DENY/mi', $h) && preg_match('/^Referrer-Policy: same-origin/mi', $h) && preg_match('/^Cache-Control: no-store/mi', $h)
            && preg_match('#^Content-type: text/html; charset=UTF-8#mi', $h);
        $hdrOk = $hdrOk && $one;
        $info[] = $r['status'];
    }
    ok($hdrOk, 'HE07', 'CSP, nosniff, X-Frame-Options, Referrer-Policy, Cache-Control no-store und Content-Type auf allen neuen Antworten ' . json_encode($info));
    $adminAll = $hr . $zu;
    foreach (array_slice(rows(get($a, 'pages/history.php?range=30d')['body']), 0, 20) as $r) {
        $adminAll .= get($a, 'pages/history_event.php?' . $q(['type' => $r['type'], 'ref' => $r['ref']]))['body'];
    }
    $secrets = array_merge($GLOBALS['root']->query('SELECT password_hash FROM `' . DB . '`.users')->fetchAll(PDO::FETCH_COLUMN),
        $GLOBALS['root']->query('SELECT api_token FROM `' . DB . '`.servers')->fetchAll(PDO::FETCH_COLUMN), array_values($GLOBALS['C']));
    ok(array_filter($secrets, static fn ($s) => $s !== '' && str_contains($adminAll, (string)$s)) === [] && !preg_match('/\$2[aby]\$\d\d\$/', $adminAll), 'HE08',
        'admin: keine Passwörter, Passwort-Hashes oder API-Tokens');
    $fr = get($a, rows(get($a, 'pages/history.php?range=30d&operation=record.update')['body'])[0]['src'])['body'];
    preg_match_all('#<script type="application/json" class="dm-diff-data">(.*?)</script>#s', $fr, $jm);
    $pairs = array_merge(...array_map(static fn ($j) => json_decode($j, true)['pairs'] ?? [], $jm[1] ?: ['{}']));
    ok($jm[1] !== [] && $pairs === [['www 3600 A 192.0.2.80', null], [null, 'www 1800 A 192.0.2.88']] && !str_contains($fr, 'csrf'), 'HE09',
        'Fragment: JSON-Daten nur die Diff-Paare der angeforderten Änderung');
}

/* ================================================================ F Progressive Enhancement (HTTP) */
if ($G('F')) {
    restore();
    $a = session('admin');
    $l = get($a, 'pages/history.php?range=30d');
    $rs = rows($l['body']);
    ok($rs !== [] && array_filter($rs, static fn ($r) => $r['open']) === [] && !str_contains($l['body'], '<details class="dm-hist-row" open'), 'HF01', 'alle Zeilen initial eingeklappt');
    ok(!str_contains($l['body'], 'dm-diff-data') && !str_contains($l['body'], 'dm-hist-fragment') && !str_contains($l['body'], 'H3D-XSS')
        && !str_contains($l['body'], 'h3d bulk 001"') && !str_contains($l['body'], 'dm-hist-audit-ev'), 'HF02', 'keine Detaildaten im initialen HTML');
    $nojs = true;
    $steps = [];
    $form = formFor($l['body'], 'pages/history.php');
    $steps['filter'] = $form !== null && in_array('f:hidden', $form['fields'], true) && in_array('range:select', $form['fields'], true) && in_array('from:datetime-local', $form['fields'], true);
    $steps['next'] = nextHref($l['body']) !== null && get($a, (string)nextHref($l['body']))['status'] === 200;
    $detailLink = array_values(array_filter(hrefs($rs[0]['html']), static fn ($h) => str_starts_with($h, 'pages/history_event.php')))[0] ?? '';
    $detail = get($a, $detailLink);
    $steps['detail'] = $detail['status'] === 200 && str_contains($detail['body'], 'dm-card');
    $revL = array_values(array_filter(hrefs(get($a, 'pages/history_event.php?' . $q(['type' => 'cs', 'ref' => rows(get($a, 'pages/history.php?range=30d&operation=record.update')['body'])[0]['ref']]))['body']),
        static fn ($h) => str_starts_with($h, 'pages/history_compare.php')))[0] ?? '';
    $steps['compare'] = $revL !== '' && get($a, $revL)['status'] === 200 && formFor(get($a, 'pages/history_compare.php?zone=1')['body'], 'pages/history_compare.php') !== null;
    $steps['long'] = str_contains(text(get($a, 'pages/history_revision.php?zone=1&rev=3')['body']), $S['content']['dkim']);
    ok(!in_array(false, $steps, true), 'HF03', 'ohne JavaScript per HTTP: Filterformular, Weiter, Detail, Vergleich, lange Werte vollständig ' . json_encode($steps));
}

/* ================================================================ R Darstellung der Admin-Diagnose (Review R3) */
if ($G('R')) {
    // Reine Darstellung (ohne Datenbank): history_view.php der Testkopie mit synthetischen Daten im Vertragsformat von
    // getPublishRun(); Feldkataloge hier unabhängig aus dem öffentlichen Vertrag (PublishHistoryReadService) abgeschrieben
    if (!defined('BASE_URL')) {
        define('BASE_URL', '/dnsmanager-ui');
    }
    require_once APP . '/web/inc/helpers.php';
    require_once APP . '/web/inc/web/ui_components.php';
    require_once APP . '/web/inc/web/history_view.php';
    $GLOBALS['LANG'] = require APP . '/web/lang/de.php';
    $GLOBALS['lang'] = 'de';
    $cat = [
        'attempt' => ['attemptId', 'zoneDeleted', 'revisionBasis', 'contentHash', 'renderHash', 'fileHash', 'soaSerial', 'targetCount', 'generatedAt', 'finishedAt', 'outcome', 'effectiveOutcome'],
        'zone' => ['stored', 'effective', 'at', 'httpStatus', 'errorCode', 'errorDetail', 'protocol', 'effect', 'installedSerial', 'installedHash', 'reload', 'fenceDecision', 'fenceCode'],
        'conf' => ['stored', 'effective', 'at', 'httpStatus', 'errorCode', 'errorDetail', 'confHash', 'protocol', 'effect', 'reload', 'fenceDecision', 'fenceCode',
            'verifyState', 'verifyReason', 'verifyFileSerial', 'verifyFileHash', 'verifyServedSerial'],
        'cleanup' => ['serverId', 'status', 'storedStatus', 'registeredAt', 'finishedAt', 'validZoneCount', 'removedConfCount', 'removedZoneFileCount', 'httpStatus',
            'errorCode', 'errorDetail', 'protocol', 'effect', 'fenceDecision', 'fenceCode', 'servedAbsentCount', 'servedStillCount', 'servedUnknownCount', 'unassignedCount'],
    ];
    $tsField = ['at', 'generatedAt', 'finishedAt', 'registeredAt'];
    $mk = static function (string $block, array $fields, string $prefix) use ($tsField): array {
        $out = [];
        foreach ($fields as $i => $f) {
            $out[$f] = in_array($f, $tsField, true) ? sprintf('2026-11-%02d 10:%02d:%02d.000000', 1 + $i, $i, $i) : ($f === 'zoneDeleted' ? false : "V-$prefix-$f");
        }
        return $out;
    };
    $sentinel = 'H3D-UNBEKANNT-SENTINEL';
    $xss = '<script>H3D-DIAG-XSS</script>';
    $zoneSync = ['errorDetail' => $xss] + $mk('zone', $cat['zone'], 'Z') + ['h3dUnbekannt' => $sentinel];
    $confSync = $mk('conf', $cat['conf'], 'C') + ['h3dUnbekannt' => $sentinel];
    $target = ['serverId' => 2, 'serverName' => 'ns2.<b>u0</b>.test', 'serverNameSource' => 'historical', 'state' => 'rejected', 'reason' => 'rejected_by_target',
        'l2' => 'not_confirmed', 'zoneSync' => $zoneSync, 'confSync' => $confSync, 'h3dUnbekannt' => $sentinel];
    $attempt = ['zoneId' => 1, 'zoneName' => 'u0.test', 'revisionNo' => 5, 'result' => 'partial', 'targets' => [$target]] + $mk('attempt', $cat['attempt'], 'A')
        + ['h3dUnbekannt' => $sentinel];
    $noTarget = ['zoneId' => 2, 'zoneName' => 'other.u0.test', 'revisionNo' => 3, 'result' => 'unknown', 'targets' => []] + $mk('attempt', $cat['attempt'], 'N');
    $cleanup = ['serverName' => 'ns1.u0.test', 'serverNameSource' => 'historical'] + $mk('cleanup', $cat['cleanup'], 'L') + ['h3dUnbekannt' => $sentinel];
    $run = ['type' => 'publish_run', 'ref' => str_repeat('A', TOKEN_LEN), 'occurredAt' => '2026-11-30 10:00:00.000000', 'operation' => 'publish.all', 'channel' => 'web',
        'categories' => ['publish'], 'actor' => ['type' => 'user', 'label' => 'u0admin', 'labelSource' => 'current', 'dyndnsAccountId' => null, 'userId' => 1],
        'zones' => [], 'counts' => ['published' => 0, 'partial' => 1, 'failed' => 0, 'unknown' => 1], 'runId' => 7, 'correlationId' => 'c0ffee', 'status' => 'finished',
        'result' => 'partial', 'fullRebuild' => false, 'requestedZoneId' => null, 'cleanup' => [$cleanup], 'attempts' => [$attempt, $noTarget],
        'historyWatermark' => 9, 'finishedAt' => '2026-11-30 10:00:05.000000', 'storedStatus' => 'finished', 'timeBasis' => HistoryTime::basis(),
        'h3dUnbekannt' => $sentinel];
    $html = hv_run_detail($run, [], false);
    $txt = text($html);
    $miss = [];
    foreach (['attempt' => 'A', 'zone' => 'Z', 'conf' => 'C', 'cleanup' => 'L'] as $block => $pfx) {
        foreach ($cat[$block] as $f) {
            if (!isset($GLOBALS['LANG']['history_diag_' . $f])) { $miss[] = "label:$f"; }
            if (in_array($f, $tsField, true) || $f === 'zoneDeleted' || ($block === 'zone' && $f === 'errorDetail')) { continue; }
            if (!str_contains($txt, "V-$pfx-$f")) { $miss[] = "$block:$f"; }
        }
    }
    $tsSeen = substr_count($html, 'datetime="2026-11-');
    ok($miss === [] && $tsSeen >= 6 && !str_contains($txt, 'weitere Angabe'), 'HR01', 'Admin-Diagnose: alle Felder der Kataloge Versuch, Zonenkanal, Konfigurationskanal (mit Verifikation) und Cleanup mit eigener Bezeichnung ' . json_encode([$miss, $tsSeen]));
    ok(!str_contains($html, $sentinel) && !str_contains($html, 'h3dUnbekannt'), 'HR02', 'unbekanntes zusätzliches Feld (Sentinel) in Lauf, Versuch, Ziel, Kanälen und Cleanup wird nicht dargestellt');
    ok(!str_contains($html, $xss) && str_contains($html, '&lt;script&gt;H3D-DIAG-XSS&lt;/script&gt;') && !str_contains($html, '<b>u0</b>'), 'HR03', 'Diagnosewerte und Servernamen escapt');
    $ntHtml = substr($html, (int)strpos($html, 'other.u0.test'));
    ok(str_contains($ntHtml, 'Keine Zielserver registriert.') && str_contains($ntHtml, 'Diagnose (Administrator)') && str_contains($ntHtml, 'V-N-attemptId')
        && str_contains($ntHtml, 'V-N-soaSerial'), 'HR04', 'Zonenversuch ohne Zielzeilen: versuchsbezogene Admin-Diagnose wird angezeigt');
    $zRun = ['type' => 'publish_run', 'ref' => $run['ref'], 'occurredAt' => $run['occurredAt'], 'operation' => 'publish.zone', 'channel' => 'web', 'categories' => ['publish'],
        'actor' => ['type' => 'user', 'label' => 'u0admin', 'labelSource' => 'current', 'dyndnsAccountId' => null], 'zones' => [], 'counts' => $run['counts'],
        'attempts' => [['zoneId' => 1, 'zoneName' => 'u0.test', 'revisionNo' => 5, 'result' => 'partial', 'targets' => [['serverId' => 2, 'serverName' => 'ns2.u0.test',
            'serverNameSource' => 'historical', 'state' => 'rejected', 'reason' => 'rejected_by_target']]],
            ['zoneId' => 1, 'zoneName' => 'u0.test', 'revisionNo' => 6, 'result' => 'unknown', 'targets' => []]], 'timeBasis' => HistoryTime::basis()];
    $zHtml = hv_run_detail($zRun, [], false);
    ok(!str_contains($zHtml, 'Diagnose') && !str_contains($zHtml, 'Versuchs-ID') && !str_contains($zHtml, 'Nachweis der Übernahme') && str_contains(text($zHtml), 'vom Zielserver abgelehnt'),
        'HR05', 'zoneadmin-Lauf (ohne Admin-Felder): keine Diagnosebereiche, nur öffentlicher Zustand und Grund');
}

/* ================================================================ G Statisch */
if ($G('G')) {
    $new = ['web/inc/web/history_adapter.php', 'web/inc/web/history_view.php', 'web/pages/history.php', 'web/pages/history_event.php',
        'web/pages/history_revision.php', 'web/pages/history_compare.php'];
    $src = [];
    // Quellen der Testkopie (git archive des geprüften Commits; Mutationsproben verändern sie gezielt)
    foreach ($new as $f) {
        $src[$f] = (string)file_get_contents(APP . "/$f");
    }
    // PHP-Quelltext über den Tokenizer: Kommentare entfernt, Zeichenketten wahlweise geleert (SQL steht in Zeichenketten)
    $code = static function (string $s, bool $keepStrings = false): string {
        $out = '';
        foreach (token_get_all($s) as $t) {
            if (!is_array($t)) {
                $out .= $t;
            } elseif (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $out .= ' ';
            } elseif (!$keepStrings && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                $out .= "''";
            } else {
                $out .= $t[1];
            }
        }
        return $out;
    };
    $js = static fn (string $s): string => (string)preg_replace(['#/\*.*?\*/#s', '#(^|\s)//[^\n]*#m'], ['', '$1'], $s);
    $hit = static function (string $re, array $files, callable $prep): array {
        $out = [];
        foreach ($files as $f => $s) {
            if (preg_match_all($re, $prep($s, $f), $m)) {
                $out[$f] = array_values(array_unique($m[0]));
            }
        }
        return $out;
    };
    // SQL steht in Zeichenketten: gesucht wird in den Zeichenketten (ohne Kommentare); Aufrufe im Code
    $sql = $hit('/(\bSELECT\s|\bINSERT\s+INTO|\bUPDATE\s+\w+\s+SET|\bDELETE\s+FROM|START TRANSACTION|SET (SESSION )?TRANSACTION|GET_LOCK|FOR UPDATE)/', $src, static fn ($s) => $code($s, true))
        + $hit('/(->query\(|->prepare\(|->exec\(|beginTransaction|->commit\(|->rollBack\(|new\s+ReadSnapshot|new\s+PDO)/i', $src, static fn ($s) => $code($s));
    ok($sql === [], 'HG01', 'keine SQL-Anweisungen, Transaktionen oder Lesesichten in Adaptern und Seiten ' . json_encode($sql, JSON_UNESCAPED_UNICODE));
    $forb = array_filter($src, static fn ($s) => preg_match('/(fetchEvents|getZoneSyncFacts|ZoneSyncReadService|ZoneSyncFacts|PublishJournalReader|ServerVerificationStore|SerialReferenceStore|SerialReferenceReader|ZoneSyncEvaluator|SyncViewPolicy|getZoneSync|listZoneSyncOverview)/', $s) === 1);
    ok($forb === [], 'HG02', 'keine internen Quellen, Fakten- oder Sync-Leser ' . json_encode(array_keys($forb)));
    $derive = $hit('/(ZoneSnapshotDiff|resultCategory|publicTarget|::l2\(|effectiveState|ui_diff_compare)/', $src, static fn ($s) => $code($s));
    ok($derive === [], 'HG03', 'keine eigene Diff-, D3- oder Zustandsableitung ' . json_encode($derive));
    $base = trim((string)shell_exec('git -C ' . escapeshellarg($REPO) . ' merge-base HEAD ' . escapeshellarg((string)getenv('H3D_BASE') ?: 'HEAD') . ' 2>/dev/null'));
    $changed = array_filter(explode("\n", trim((string)shell_exec('git -C ' . escapeshellarg($REPO) . ' diff --name-only ' . escapeshellarg($base !== '' ? $base : 'HEAD') . ' HEAD 2>/dev/null'))));
    $allowedFiles = array_merge($new, ['web/assets/js/history.js', 'web/assets/css/history.css', 'web/templates/layout.php', 'web/inc/auth.php', 'web/inc/js_lang_keys.php',
        'web/lang/de.php', 'web/lang/en.php', 'web/lang/es.php', 'docs/ui/H3D.md', 'docs/ARCHITECTURE_HISTORY.md', 'docs/UI_GUIDELINES.md', 'docs/UI_ROLE_MATRIX.md',
        'tests/ui/README.md', 'tests/ui/run.sh', 'tests/ui/lib.php', 'tests/ui/h3d.php', 'tests/ui/h3d_scenario.php', 'tests/ui/h3d_count.php', 'tests/ui/h3d_mutations.php',
        'tests/ui/contract_diff.php', 'tests/ui/baseline/exceptions-h3d.json', 'tests/ui/screenshots.ps1', 'tests/ui/layout375.ps1', 'tests/ui/h3d_browser.ps1']);
    $outside = array_values(array_filter($changed, static fn ($f) => !in_array($f, $allowedFiles, true) && !str_starts_with($f, 'docs/ui/screenshots/h3d/')));
    $core = array_values(array_filter($changed, static fn ($f) => preg_match('#^(web/inc/app/|sql/|agent/|web/actions/|web/api/|web/scripts/|tests/sync_state_vectors\.json)#', $f) === 1));
    ok(getenv('H3D_BASE') === false || ($base !== '' && $outside === [] && $core === []), 'HG04', 'Umfang gegenüber ' . (getenv('H3D_BASE') ?: '(ohne H3D_BASE übersprungen)')
        . ': nur freigegebene Dateien, kein Core/Schema/Agent/Schreibpfad ' . json_encode([$outside, $core]));
    $assets = ['web/assets/js/history.js' => '', 'web/assets/css/history.css' => ''];
    foreach ($assets as $f => $_) {
        $assets[$f] = (string)file_get_contents(APP . "/$f");
    }
    $prepAny = static fn (string $s, string $f) => str_ends_with($f, '.php') ? $code($s, true) : $js($s);
    $inline = $hit('/(<script(?![^>]*type="application\/json")[^>]*>|\son[a-z]+\s*=\s*["\']|\sstyle\s*=|javascript:|eval\(|new Function|innerHTML|outerHTML|insertAdjacentHTML|document\.write|setTimeout\(\s*["\'])/i',
        $src + $assets, $prepAny);
    ok($inline === [], 'HG05', 'keine Inline-Skripte/-Handler/style-Attribute, kein eval/new Function/innerHTML ' . json_encode($inline));
    $L = [];
    foreach (['de', 'en', 'es'] as $lg) {
        $L[$lg] = require APP . "/web/lang/$lg.php";
    }
    $used = [];
    foreach ($src as $s) {
        preg_match_all("/hv_tf?\\('([a-z0-9_]+)'[,)]/", $s, $m);
        $used = array_merge($used, $m[1]);
        preg_match_all("/LANG\\['([a-z0-9_]+)'\\]/", $s, $m);
        $used = array_merge($used, $m[1]);
    }
    preg_match_all("/\\bt\\('(history_[a-z0-9_]+)'\\)/", $assets['web/assets/js/history.js'], $m);
    $used = array_values(array_unique(array_merge($used, $m[1], ['menu_history', 'history_event_title', 'history_revision_title', 'history_compare_title'])));
    $missing = [];
    foreach ($L as $lg => $arr) {
        foreach ($used as $k) {
            if (!array_key_exists($k, $arr)) { $missing[] = "$lg:$k"; }
        }
    }
    $hist = static fn (array $arr): array => array_values(array_filter(array_keys($arr), static fn ($k) => str_starts_with($k, 'history_') || $k === 'menu_history'));
    $sets = [count($L['de']), count($L['en']), count($L['es'])];
    ok($missing === [] && $hist($L['de']) === $hist($L['en']) && $hist($L['de']) === $hist($L['es'])
        && array_diff_key($L['de'], $L['en']) === [] && array_diff_key($L['en'], $L['de']) === []
        && array_diff_key($L['de'], $L['es']) === [] && array_diff_key($L['es'], $L['de']) === [], 'HG06',
        'Sprachschlüssel: verwendete in de/en/es, Schlüsselmengen gleich ' . json_encode([$sets, array_slice($missing, 0, 5)]));
    $ext = $hit('#(https?:)?//(?!www\.twilight-networks\.com)[a-z0-9.-]+\.[a-z]{2,}/#i', $src + $assets, $prepAny);
    ok($ext === [], 'HG07', 'keine externen URLs/Assets ' . json_encode($ext));
    $roleFirst = [];
    foreach (['web/pages/history.php', 'web/pages/history_event.php', 'web/pages/history_revision.php', 'web/pages/history_compare.php'] as $f) {
        $p1 = strpos($src[$f], 'requireRole(HISTORY_ROLES);');
        $p2 = strpos($src[$f], 'history_services(');
        $p3 = strpos($src[$f], 'actorFromSession()');
        $roleFirst[$f] = $p1 !== false && $p2 !== false && $p3 !== false && $p1 < $p2 && $p1 < $p3;
    }
    ok(!in_array(false, $roleFirst, true), 'HG08', 'jede History-Seite prüft requireRole(HISTORY_ROLES) vor Akteur und Diensten');
}

/* ================================================================ H Performance und Schreibfreiheit */
if ($G('H')) {
    restore();
    $a = session('admin');
    $sum = static function (?array $log): array {
        $out = ['total' => 0, 'history' => 0, 'layout' => 0, 'other' => 0, 'write' => 0, 'lock' => 0, 'entries' => []];
        foreach ($log ?? [] as $s) {
            $out['total']++;
            $hist = $s['entry'] !== null || in_array($s['caller'], ['ReadSnapshot', 'PublishJournalReader', 'HistoryEventReadService', 'ZoneHistoryReadService', 'PublishHistoryReadService'], true);
            $lay = in_array($s['caller'], ['SystemStatusReadService', 'DiagnosticReadService'], true);
            $out[$hist ? 'history' : ($lay ? 'layout' : 'other')]++;
            if ($s['kind'] !== 'read') { $out[$s['kind']]++; }
            if ($s['entry'] !== null) { $out['entries'][$s['entry']] = ($out['entries'][$s['entry']] ?? 0) + 1; }
        }
        ksort($out['entries']);
        return $out;
    };
    get($a, 'pages/history.php');
    $one = get($a, 'pages/history.php?range=30d&operation=zone.update', true);
    $fifty = get($a, 'pages/history.php?range=30d&operation=record.create', true);
    $s1 = $sum($one['count']);
    $s50 = $sum($fifty['count']);
    $n1 = count(rows($one['body']));
    $n50 = count(rows($fifty['body']));
    $detailEntries = array_filter(array_keys($s50['entries']), static fn ($e) => preg_match('/::(getChangeSet|getPublishRun|getRevision|compareRevisions|listZoneRevisions|listAttemptsForRevision)$/', $e) === 1);
    ok($n1 === 1 && $n50 === 50 && $s1['history'] === $s50['history'] && $s1['layout'] === $s50['layout'] && $s1['total'] === $s50['total'] && $detailEntries === [], 'HH01',
        "Liste 1 vs. 50 Ereignisse: gleiche Anweisungszahl (History {$s1['history']}/{$s50['history']}, Layout {$s1['layout']}/{$s50['layout']}, gesamt {$s1['total']}/{$s50['total']}), keine Detailaufrufe "
        . json_encode($s50['entries']));
    $fr = get($a, rows($fifty['body'])[0]['src'], true);
    $sf = $sum($fr['count']);
    $fe = array_keys($sf['entries']);
    ok($fe === ['ZoneHistoryReadService::getChangeSet'] && $sf['layout'] === 0, 'HH02', 'Fragment: nur getChangeSet, keine Layoutabfragen ' . json_encode($sf));
    $before = checksums();
    $stubBefore = (string)@file_get_contents(T . '/stub.log');
    $writes = 0;
    $locks = 0;
    $z = session('zoneadmin');
    $paths = ['pages/history.php', 'pages/history.php?range=30d&category=publish', 'pages/history_revision.php?zone=1&rev=2', 'pages/history_compare.php?zone=1&from=1&to=4'];
    foreach (rows($fifty['body']) as $i => $r) {
        if ($i < 5) { $paths[] = $r['src']; }
    }
    foreach (rows(get($a, 'pages/history.php?range=30d&category=publish')['body']) as $r) {
        $paths[] = $r['src'];
        $paths[] = 'pages/history_event.php?' . $q(['type' => $r['type'], 'ref' => $r['ref']]);
    }
    foreach ([$a, $z] as $c) {
        foreach ($paths as $p) {
            $x = $sum(get($c, $p, true)['count']);
            $writes += $x['write'];
            $locks += $x['lock'];
        }
    }
    ok($writes === 0 && $locks === 0, 'HH03', 'keine Schreibanweisungen und keine Sperren durch ' . (2 * count($paths)) . " History-Requests ($writes/$locks)");
    ok(checksums() === $before, 'HH04', 'alle Tabellen der Testdatenbank unverändert');
    ok((string)@file_get_contents(T . '/stub.log') === $stubBefore, 'HH05', 'keine Agent-Aufrufe durch History-Requests');
}

fwrite(STDOUT, sprintf("\nH3d %s: %d bestanden, %d fehlgeschlagen%s\n", $ISO, $RES['pass'], $RES['fail'], $RES['failed'] ? ' (' . implode(', ', $RES['failed']) . ')' : ''));
file_put_contents(T . '/h3d-result-' . $ISO . '.json', json_encode($RES));
exit($RES['fail'] === 0 ? 0 : 1);
