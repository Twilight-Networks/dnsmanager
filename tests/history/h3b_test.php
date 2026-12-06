<?php
/**
 * Datei: tests/history/h3b_test.php
 * Zweck: H3b – History Read Services unter REPEATABLE READ (innodb_snapshot_isolation = ON) und READ COMMITTED in einer
 *        isolierten Datenbank dnsmgr_t21_r<RUN>_h3b{rr,rc}. Die Historie entsteht ausschließlich über die echten
 *        Schreibpfade (Fixture fixture_h2b.sql, Baseline, Services); nur die Fälle G (gleiche Zeitstempel, späte Commits)
 *        setzen Zeitstempel bzw. Testzeilen direkt.
 *
 * Gruppen (Umgebungsvariable H3B_ONLY=A,L,… beschränkt):
 *   A  Berechtigung und Informationsabfluss (E10, Q7, R1, gelöschte Zonen, Entzug)
 *   R  Referenzen (Manipulation, fremde Sitzung, fremder Akteur)
 *   L  Geheimnis-Suchtest und exakte Ausgabeschlüssel
 *   G  Keyset-Paginierung (Ties, neue und späte Commits, Filterwechsel, Grenzen, asOf)
 *   D  Snapshot- und Diff-Verträge
 *   C  Lesekonsistenz (deterministische Interleavings, Sperrfreiheit, keine offene Transaktion)
 *
 *   php h3b_test.php <App-Verzeichnis> <RR|RC>
 */

require_once __DIR__ . '/h2b_lib.php';

H2b::init($argv[1] ?? '', $argv[2] ?? '', 'h3b');
$app = H2b::$app;
foreach (['ActorAccess', 'history/HistoryRefSealer', 'history/HistoryQuery', 'history/HistoryCursor', 'history/HistoryTime',
    'history/ReadSnapshot', 'history/ZoneHistoryReadService', 'history/HistoryEventReadService'] as $f) {
    require_once "$app/web/inc/app/$f.php";
}
if (!defined('PASSWORD_MIN_LENGTH')) {
    define('PASSWORD_MIN_LENGTH', 12);   // wie audit_test.php (Konfiguration der Anwendung wird nicht geladen)
}
$only = array_filter(explode(',', (string)getenv('H3B_ONLY')));
$group = static fn (string $g): bool => $only === [] || in_array($g, $only, true);
echo "H3b Read Services (" . H2b::$iso . "), Datenbank " . H2b::$db . "\n";

$admin = H2b::admin();
$zoneadmin = H2b::zoneadmin();
$KEY_A = HistoryRefSealer::generateKey();   // Sitzung admin
$KEY_Z = HistoryRefSealer::generateKey();   // Sitzung zoneadmin

/** Services einer Sitzung (eigener Schlüssel), optional mit Haken der Lesesicht */
$svc = static function (PDO $p, string $key, ?Closure $hook = null): array {
    $sealer = new HistoryRefSealer($key);
    $snap = new ReadSnapshot($p, $hook);
    $zh = new ZoneHistoryReadService($p, new ZoneAccess($p), new ActorAccess($p), $sealer, $snap);
    return [$zh, new HistoryEventReadService($p, $sealer, $zh, [$zh], $snap), $sealer];
};
/** Alle Ereignisse über alle Seiten */
$allEvents = static function (HistoryEventReadService $ev, Actor $a, HistoryQuery $q): array {
    $items = [];
    $cursor = null;
    $asOf = null;
    for ($i = 0; $i < 500; $i++) {
        $r = $ev->listEvents($a, $asOf === null ? $q : $q->withAsOf($asOf), $cursor);
        $asOf = $r['asOf'];
        array_push($items, ...$r['items']);
        if (!$r['hasMore']) {
            return $items;
        }
        $cursor = $r['nextCursor'];
    }
    $items[] = ['changeSetId' => -1, 'ref' => 'Paginierung endet nicht'];   // macht jeden Vergleich rot (kein Abbruch der Suite)
    return $items;
};
$ok = static fn (ServiceResult $r, string $what) => $r->ok ?: throw new RuntimeException("$what fehlgeschlagen: " . json_encode($r->messages));
/** Rekursiv alle Schlüssel einer Ausgabe */
$keysOf = static function (mixed $v) use (&$keysOf): array {
    if (!is_array($v)) {
        return [];
    }
    $out = [];
    foreach ($v as $k => $x) {
        if (is_string($k)) {
            $out[] = $k;
        }
        $out = array_merge($out, $keysOf($x));
    }
    return array_values(array_unique($out));
};
$wide = new HistoryQuery('30d');

/**
 * Szenario über die echten Schreibpfade. Liefert Änderungsmengen-IDs je Schritt.
 *
 * zoneadmin (22) ist Zone 1 (alpha) zugewiesen; Zone 6 (delta, Server 2) wird gelöscht.
 */
$scenario = static function (PDO $p) use ($admin, $zoneadmin, $ok): array {
    $cs = [];
    $step = static function (string $name, callable $fn) use ($p, &$cs): void {
        $m = H2b::mark($p);
        $fn();
        $cs[$name] = array_map(static fn (array $c): int => $c['id'], H2b::since($p, $m));
    };
    $step('rec_alpha', fn () => $ok(H2b::records($p)->createRecord($admin, 1, H2b::record('A', 'www2', '192.0.2.11')), 'record alpha'));
    $step('rec_beta', fn () => $ok(H2b::records($p)->createRecord($admin, 2, H2b::record('A', 'b2', '192.0.2.21')), 'record beta'));
    $step('autoptr', fn () => $ok(H2b::records($p)->createRecord($admin, 1, H2b::record('A', 'srv', '192.0.2.77'), true), 'autoptr'));
    $s = H2b::all($p, 'SELECT * FROM servers WHERE id = 2')[0];
    $step('server', fn () => $ok(H2b::servers($p)->updateServer($admin, 2, new ServerInput('ns2b.h2b.test', $s['dns_ip4'], '', $s['api_ip'], '', false, true)), 'server'));
    $step('zone_desc', fn () => $ok(H2b::zones($p)->updateZone($admin, 1, H2b::zoneInput($p, $admin, 1, ['description' => 'Alpha neu'])), 'zone desc'));
    // Hostname innerhalb der Zone 1: Revision in Zone 1 und Audit-Ereignis dyndns_account mit zone_id 1 (nur admin, Q7)
    $step('dyn_rename', fn () => $ok(H2b::dyndns($p)->updateAccount($admin, 1, new DyndnsAccountInput('h2b_dynkonto', '', 'dyn1', 1)), 'dyn rename'));
    $step('dyn_switch', fn () => $ok(H2b::dyndns($p)->updateAccount($admin, 1, new DyndnsAccountInput('h2b_dynkonto', '', 'dyn', 4)), 'dyn switch'));
    $step('dyn_create', fn () => $ok(H2b::dyndns($p)->createAccount($admin, new DyndnsAccountInput('h2b_zweit', 'Zweit-H3B-Passwort-1', 'zwei', 1)), 'dyn create'));
    $step('user', fn () => $ok((new UserService($p))->createUser($admin, new UserInput('h3b_neu', 'zoneadmin', [2]), 'H3B-Benutzer-Passwort-7'), 'user'));
    // Zweiter Administrator, der nur in einer fremden Zone (beta) ändert: darf in keiner zoneadmin-Ausgabe erscheinen
    $step('admin2', fn () => $ok((new UserService($p))->createUser($admin, new UserInput('h3b_admin2', 'admin', []), 'H3B-Benutzer-Passwort-8'), 'admin2'));
    $admin2 = new Actor((int)H2b::one($p, "SELECT id FROM users WHERE username = 'h3b_admin2'"), 'h3b_admin2', 'admin', '192.0.2.99');
    $step('admin2_beta', fn () => $ok(H2b::records($p)->createRecord($admin2, 2, H2b::record('A', 'fremd', '192.0.2.22')), 'admin2 beta'));
    $p->exec("INSERT INTO records (zone_id, name, type, content, ttl) VALUES (1, 'drift', 'TXT', '\"d\"', 3600)");
    $step('drift', fn () => $ok(H2b::records($p)->createRecord($admin, 1, H2b::record('TXT', 'nach', '"n"')), 'nach drift'));
    $step('zone_delete', fn () => $ok(H2b::zones($p)->deleteZone($admin, 6), 'zone delete'));
    $step('zoneadmin_rec', fn () => $ok(H2b::records($p)->createRecord($zoneadmin, 1, H2b::record('A', 'za', '192.0.2.12')), 'zoneadmin record'));

    return $cs;
};

$p = H2b::reset(true);
$cs = $scenario($p);
$allCs = array_map('intval', array_column(H2b::all($p, 'SELECT id FROM history_change_sets ORDER BY id'), 'id'));
[$zhA, $evA, $sealA] = $svc($p, $KEY_A);
[$zhZ, $evZ, $sealZ] = $svc($p, $KEY_Z);
$adminItems = $allEvents($evA, $admin, $wide);
$zoneItems = $allEvents($evZ, $zoneadmin, $wide);
$idsOf = static fn (array $items): array => array_map(static fn (array $i): int => $i['changeSetId'], $items);
/** Änderungsmengen-ID einer zoneadmin-Zeile über die gleichlautende admin-Zeile (nur Testauswertung) */
$csOfZone = static function (array $item) use (&$p): int {
    $rev = $item['revisions'][0] ?? null;
    if ($rev !== null) {
        return (int)H2b::one($p, 'SELECT change_set_id FROM zone_revisions WHERE zone_id = ? AND revision_no = ?', [$rev['zoneId'], $rev['revisionNo']]);
    }
    return (int)H2b::one($p, 'SELECT id FROM history_change_sets WHERE created_at = ? AND operation = ? ORDER BY id DESC LIMIT 1',
        [$item['occurredAt'], $item['operation']]);
};
$zoneCs = array_map($csOfZone, $zoneItems);
sort($zoneCs);

/* ================================================================ A Berechtigung und Informationsabfluss */
if ($group('A')) {
    T::section('A Berechtigung und Informationsabfluss');
    $sortedAdmin = $idsOf($adminItems);
    sort($sortedAdmin);
    T::eq($allCs, $sortedAdmin, 'HA01', 'admin sieht alle Änderungsmengen (' . count($allCs) . ')');
    $expectZ = array_merge($cs['rec_alpha'], $cs['autoptr'], $cs['server'], $cs['zone_desc'], $cs['dyn_switch'], $cs['dyn_create'], $cs['drift'], $cs['zoneadmin_rec']);
    $baselineZ = array_map('intval', array_column(H2b::all($p, 'SELECT change_set_id FROM zone_revisions WHERE zone_id = 1 ORDER BY change_set_id'), 'change_set_id'));
    $expectZ = array_values(array_unique(array_merge($baselineZ, array_filter($expectZ, static fn (int $id): bool =>
        (int)H2b::one($p, 'SELECT COUNT(*) FROM zone_revisions WHERE change_set_id = ? AND zone_id = 1', [$id]) > 0
        || (int)H2b::one($p, "SELECT COUNT(*) FROM audit_events WHERE change_set_id = ? AND entity_type = 'zone' AND zone_id = 1", [$id]) > 0))));
    sort($expectZ);
    T::eq($expectZ, $zoneCs, 'HA02', 'zoneadmin sieht genau die Änderungsmengen mit sichtbaren Bestandteilen der Zone 1');
    $foreign = [];
    foreach ($zoneItems as $it) {
        foreach (array_merge($it['zones'], $it['revisions'], $it['auditEvents']) as $x) {
            if (($x['zoneId'] ?? 1) !== 1) {
                $foreign[] = $x;
            }
        }
    }
    T::eq([], $foreign, 'HA03', 'zoneadmin: keine fremde Zone in Zonen, Revisionen oder Audit-Ereignissen');
    $c2 = $cs['rec_beta'][0];
    $forged = $sealZ->seal('history_change_set', $zoneadmin, ['i' => $c2]);
    $none = $sealZ->seal('history_change_set', $zoneadmin, ['i' => 999999]);
    T::ok($zhZ->getChangeSet($zoneadmin, $forged) === null && $zhZ->getChangeSet($zoneadmin, $none) === null, 'HA04', 'fremde und nicht vorhandene Änderungsmenge identisch null (auch mit gültig versiegelter Referenz)');
    T::ok($zhZ->getRevision($zoneadmin, 2, 1) === null && $zhZ->getRevision($zoneadmin, 1, 9999) === null, 'HA04b', 'fremde und nicht vorhandene Revision identisch null');

    $p->exec('UPDATE users SET active = 0 WHERE id = 22');
    $r = $evZ->listEvents($zoneadmin, $wide);
    T::ok($r['items'] === [] && $zhZ->getRevision($zoneadmin, 1, 1) === null && $zhZ->listFilterOptions($zoneadmin, $wide)['zones'] === [], 'HA05', 'deaktiviertes Konto: keine Daten');
    $p->exec('UPDATE users SET active = 1 WHERE id = 22');
    $fake = new Actor(22, 'h2b_zoneadmin', 'admin', null);
    T::ok($evZ->listEvents($fake, $wide)['items'] === [] && $zhZ->getRevision($fake, 2, 1) === null, 'HA06', 'Actor-Rolle admin bei DB-Rolle zoneadmin: keine Daten');

    $q2 = new HistoryQuery('30d', limit: 2);
    $p1 = $evZ->listEvents($zoneadmin, $q2);
    $p->exec('DELETE FROM user_zones WHERE user_id = 22 AND zone_id = 1');
    $p2 = $evZ->listEvents($zoneadmin, $q2->withAsOf($p1['asOf']), $p1['nextCursor']);
    $detail = $zhZ->getChangeSet($zoneadmin, $p1['items'][0]['ref']);
    $p->exec('INSERT INTO user_zones (user_id, zone_id) VALUES (22, 1)');
    T::ok(count($p1['items']) === 2 && $p2['items'] === [] && $detail === null, 'HA07', 'Entzug zwischen Seite 1 und 2: Folgeseite leer, Detail null');

    $delHead = (int)H2b::one($p, 'SELECT head_revision_no FROM zone_history_state WHERE zone_id = 6');
    $optA = $zhA->listFilterOptions($admin, $wide);
    $optZ = $zhZ->listFilterOptions($zoneadmin, $wide);
    T::ok($zhA->getRevision($admin, 6, $delHead)['kind'] === 'delete' && $zhZ->getRevision($zoneadmin, 6, $delHead) === null
        && in_array(['zoneId' => 6, 'zoneName' => 'delta.h2b.test', 'deleted' => true], $optA['zones'], true), 'HA08', 'gelöschte Zone nur für admin (Revision und Filteroption)');

    $srvZ = array_values(array_filter($zoneItems, static fn (array $i): bool => $i['operation'] === 'server.update'))[0] ?? null;
    $srvA = array_values(array_filter($adminItems, static fn (array $i): bool => $i['operation'] === 'server.update'))[0] ?? null;
    T::ok($srvZ !== null && array_column($srvZ['revisions'], 'zoneId') === [1] && $srvZ['categories'] === ['dns'] && $srvZ['auditEvents'] === []
        && array_column($srvA['revisions'], 'zoneId') === [1, 6] && array_column($srvA['auditEvents'], 'entityType') === ['server'], 'HA09', 'Serveränderung über zwei Zonen: zoneadmin nur Zone 1, ohne Server-Audit und Zähler');
    $dynZ = array_values(array_filter($zoneItems, static fn (array $i): bool => $i['operation'] === 'dyndns_account.update'));
    $dynOk = count($dynZ) === 2;
    foreach ($dynZ as $d) {
        $dynOk = $dynOk && array_column($d['revisions'], 'zoneId') === [1] && $d['auditEvents'] === [] && $d['categories'] === ['dns'];
    }
    T::ok($dynOk, 'HA10', 'DynDNS-Umbenennung und -Zonenwechsel: zoneadmin nur Revision der Zone 1, ohne DynDNS-Audit');

    $types = [];
    foreach ($zoneItems as $it) {
        $d = $zhZ->getChangeSet($zoneadmin, $it['ref']);
        foreach (array_merge($it['auditEvents'], $d['auditEvents']) as $e) {
            $types[$e['entityType']] = true;
        }
    }
    T::eq(['zone'], array_keys($types), 'HA11', 'Q7: zoneadmin sieht in Liste und Detail nur Audit-Ereignisse vom Typ zone');
    $audZ = $allEvents($evZ, $zoneadmin, new HistoryQuery('30d', category: 'audit'));
    $dnsZ = $allEvents($evZ, $zoneadmin, new HistoryQuery('30d', category: 'dns'));
    T::ok(!in_array('server.update', array_column($audZ, 'operation'), true) && in_array('server.update', array_column($dnsZ, 'operation'), true)
        && !in_array('dyndns_account.create', array_column($zoneItems, 'operation'), true), 'HA12', 'Kategorie aus sichtbaren Bestandteilen: Serveränderung nicht unter Audit; DynDNS-Kontoanlage unsichtbar');

    $fwd = $cs['autoptr'][0];
    $ptr = $cs['autoptr'][1] ?? null;
    $refA = $sealA->seal('history_change_set', $admin, ['i' => $fwd]);
    $refZ = $sealZ->seal('history_change_set', $zoneadmin, ['i' => $fwd]);
    $dA = $zhA->getChangeSet($admin, $refA);
    $dZ = $zhZ->getChangeSet($zoneadmin, $refZ);
    T::ok($ptr !== null && count($dA['dependencies']) === 1 && $dA['dependencies'][0]['record']['zoneId'] === 3 && $dZ !== null && $dZ['dependencies'] === [], 'HA13', 'AutoPTR-Abhängigkeit: admin sichtbar, zoneadmin (Reverse-Zone fremd) vollständig ausgelassen');
    T::ok(in_array($ptr, array_column($dA['related'], 'changeSetId'), true) && $dZ['related'] === [], 'HA14', 'Verknüpfung über Korrelation: admin sieht AutoPTR, zoneadmin nichts');
    T::ok(array_column($optZ['zones'], 'zoneId') === [1] && $optZ['servers'] === [] && $optZ['operations'] === ZoneHistoryReadService::ZONEADMIN_OPERATIONS
        && array_diff(array_column($optZ['actors'], 'label'), ['h2b_admin', 'h2b_zoneadmin', null]) === []
        && in_array('h3b_admin2', array_column($optA['actors'], 'label'), true)
        && !str_contains(json_encode($zoneItems) . json_encode($optZ), 'h3b_admin2'), 'HA15', 'Filteroptionen zoneadmin: nur Zone 1, keine Server, eigener Katalog, nur Akteure sichtbarer Ereignisse');
    $userOpt = array_values(array_filter($optA['actors'], static fn (array $a): bool => $a['type'] === 'user' && $a['userId'] === 21))[0];
    $byActor = $allEvents($evA, $admin, new HistoryQuery('30d', actorRef: $userOpt['ref']));
    T::ok($byActor !== [] && array_unique(array_column(array_column($byActor, 'actor'), 'userId')) === [21], 'HA16', 'Akteursfilter über versiegelte Referenz');
    T::throws(InvalidArgumentException::class, fn () => $evZ->listEvents($zoneadmin, new HistoryQuery('30d', actorRef: $userOpt['ref'])), 'HA17', 'Akteursreferenz der admin-Sitzung in der zoneadmin-Sitzung abgewiesen');
    T::throws(InvalidArgumentException::class, fn () => $evZ->listEvents($zoneadmin, new HistoryQuery('30d', operation: 'user.create')), 'HA18', 'Operation außerhalb des zoneadmin-Katalogs abgewiesen');
    T::ok($evZ->listEvents($zoneadmin, new HistoryQuery('30d', zoneId: 2))['items'] === [] && $evZ->listEvents($zoneadmin, new HistoryQuery('30d', serverId: 1))['items'] === [], 'HA19', 'Filter auf fremde Zone bzw. Server: leer');
    $srvF = $allEvents($evA, $admin, new HistoryQuery('30d', serverId: 2));
    T::eq(['server.update'], array_values(array_unique(array_column($srvF, 'operation'))), 'HA20', 'Serverfilter (admin): nur Server-Audit-Ereignisse');
    $zf = $allEvents($evZ, $zoneadmin, new HistoryQuery('30d', zoneId: 1, category: 'audit'));
    T::ok($zf !== [] && array_diff(array_column($zf, 'operation'), ['zone.update', 'zone.create']) === [], 'HA21', 'Zone + Audit (zoneadmin): nur Zonen-Ereignisse');

    // B1 (Review PR #114): gemischte Änderungsmenge, verdeckte Audit-Ereignisse (server, dyndns_account) VOR dem sichtbaren
    // Zonen-Ereignis; vertragskonform nach den CHECKs von audit_events (seq 1..n lückenlos, zone_id je Typ)
    $p->exec("INSERT INTO history_change_sets (operation, actor_type, actor_user_id, actor_label, channel)"
        . " VALUES ('zone.update', 'user', 21, 'h2b_admin', 'web')");
    $mixed = (int)$p->lastInsertId();
    $p->exec("INSERT INTO audit_events (change_set_id, seq, entity_type, entity_id, entity_label, zone_id, action, changes) VALUES"
        . " ($mixed, 1, 'server', 1, 'ns1.h2b.test', NULL, 'update', '{\"active\":{\"old\":true,\"new\":true}}'),"
        . " ($mixed, 2, 'dyndns_account', 1, 'dyn', 1, 'update', '{\"hostname\":{\"old\":\"dyn\",\"new\":\"dyn\"}}'),"
        . " ($mixed, 3, 'zone', 1, 'alpha.h2b.test', 1, 'update', '{\"description\":{\"old\":\"a\",\"new\":\"b\"}}')");
    $mixedTs = HistoryTime::normalize((string)H2b::one($p, 'SELECT created_at FROM history_change_sets WHERE id = ?', [$mixed]));
    $findMixed = static fn (array $items): ?array => array_values(array_filter($items, static fn (array $i): bool =>
        ($i['changeSetId'] ?? null) === $mixed || (!isset($i['changeSetId']) && $i['occurredAt'] === $mixedTs
        && $i['operation'] === 'zone.update' && $i['revisions'] === [])))[0] ?? null;
    $mz = $findMixed($evZ->listEvents($zoneadmin, new HistoryQuery('30d', limit: 100))['items']);
    $ma = $findMixed($evA->listEvents($admin, new HistoryQuery('30d', limit: 100))['items']);
    $mzd = $mz === null ? null : $zhZ->getChangeSet($zoneadmin, $mz['ref']);
    $zSeq = static fn (?array $r): array => $r === null ? [] : array_map(static fn (array $e): array => [$e['seq'], $e['entityType']], $r['auditEvents']);
    T::ok($mz !== null && $zSeq($mz) === [[1, 'zone']] && $zSeq($mzd) === [[1, 'zone']] && $mz['categories'] === ['audit']
        && !preg_match('/"seq":[23]\b/', json_encode([$mz, $mzd])), 'HA22', 'B1: verdeckte Audit-Ereignisse vor dem sichtbaren: zoneadmin erhält in Liste und Detail nur seq 1, weder Position noch Anzahl verdeckter Ereignisse');
    T::eq([[1, 'server'], [2, 'dyndns_account'], [3, 'zone']], $zSeq($ma), 'HA23', 'B1: admin behält die gespeicherten Sequenznummern');
}

/* ================================================================ R Referenzen */
if ($group('R')) {
    T::section('R Referenzen (R1)');
    $forbidden = ['changeSetId', 'correlationId', 'userId', 'otherChangeSetId'];
    $outZ = ['list' => $zoneItems, 'opt' => $zhZ->listFilterOptions($zoneadmin, $wide)];
    foreach ($zoneItems as $it) {
        $outZ['detail'][] = $zhZ->getChangeSet($zoneadmin, $it['ref']);
        foreach ($it['revisions'] as $rv) {
            $outZ['rev'][] = $zhZ->getRevision($zoneadmin, $rv['zoneId'], $rv['revisionNo']);
        }
    }
    $outZ['revs'] = $zhZ->listZoneRevisions($zoneadmin, 1, null, 2);
    T::eq([], array_values(array_intersect($keysOf($outZ), $forbidden)), 'RA01', 'zoneadmin: keine globalen IDs, Korrelation oder Benutzer-ID in Liste, Detail, Revisionen, Optionen');
    $json = json_encode($outZ);
    $leak = [];
    foreach ($outZ['list'] as $it) {
        $id = $csOfZone($it);
        if (preg_match('/"(?:id|changeSet|cs)"\s*:\s*' . $id . '\b/', $json)) {
            $leak[] = $id;
        }
    }
    T::eq([], $leak, 'RA01b', 'keine Änderungsmengen-ID als Wert eines ID-Feldes');
    $ref = $zoneItems[0]['ref'];
    $mut = $ref;
    $mut[25] = $mut[25] === 'x' ? 'y' : 'x';
    [$zhZ2] = $svc($p, HistoryRefSealer::generateKey());
    T::ok($zhZ->getChangeSet($zoneadmin, $mut) === null && $zhZ->getChangeSet($zoneadmin, substr($ref, 0, 40)) === null
        && $zhZ2->getChangeSet($zoneadmin, $ref) === null && $zhZ->getChangeSet($admin, $ref) === null
        && $zhZ->getChangeSet($zoneadmin, (string)$csOfZone($zoneItems[0])) === null, 'RA02', 'manipuliert, gekürzt, fremde Sitzung, fremder Akteur, Klartext-ID: null');
    $page = $evZ->listEvents($zoneadmin, new HistoryQuery('30d', limit: 1));
    $mc = $page['nextCursor'];
    $mc[30] = $mc[30] === 'x' ? 'y' : 'x';
    T::throws(InvalidArgumentException::class, fn () => $evZ->listEvents($zoneadmin, (new HistoryQuery('30d', limit: 1))->withAsOf($page['asOf']), $mc), 'RA03', 'manipulierter Cursor abgewiesen');
    [, $evZ2] = $svc($p, HistoryRefSealer::generateKey());
    T::throws(InvalidArgumentException::class, fn () => $evZ2->listEvents($zoneadmin, (new HistoryQuery('30d', limit: 1))->withAsOf($page['asOf']), $page['nextCursor']), 'RA04', 'Cursor einer anderen Sitzung abgewiesen');
    $pa = $evA->listEvents($admin, new HistoryQuery('30d', limit: 1));
    T::throws(InvalidArgumentException::class, fn () => $evA->listEvents($zoneadmin, (new HistoryQuery('30d', limit: 1))->withAsOf($pa['asOf']), $pa['nextCursor']), 'RA05', 'Cursor des admin für zoneadmin (gleicher Schlüssel) abgewiesen');
    $rv = $zhZ->listZoneRevisions($zoneadmin, 1, null, 1);
    T::throws(InvalidArgumentException::class, fn () => $zhZ->listZoneRevisions($zoneadmin, 2, $rv['nextCursor'], 1), 'RA06', 'Revisions-Cursor einer anderen Zone abgewiesen');

    // B2 (Review PR #114): Änderungsmenge mit zehnstelliger ID neben ein- bis zweistelligen; gleiche Länge aller Verweise
    // und Cursor der zoneadmin-Ausgabe
    $p->exec("INSERT INTO history_change_sets (id, operation, actor_type, actor_user_id, actor_label, channel)"
        . " VALUES (9000000000, 'zone.update', 'user', 21, 'h2b_admin', 'web')");
    $p->exec("INSERT INTO audit_events (change_set_id, seq, entity_type, entity_id, entity_label, zone_id, action, changes)"
        . " VALUES (9000000000, 1, 'zone', 1, 'alpha.h2b.test', 1, 'update', '{\"description\":{\"old\":\"b\",\"new\":\"c\"}}')");
    $itemsZ = $allEvents($evZ, $zoneadmin, $wide);
    $refLens = array_unique(array_map(static fn (array $i): int => strlen($i['ref']), $itemsZ));
    $curLens = [];
    $cur = null;
    $asOf = null;
    do {
        $pg = $evZ->listEvents($zoneadmin, $asOf === null ? new HistoryQuery('30d', limit: 1) : (new HistoryQuery('30d', limit: 1))->withAsOf($asOf), $cur);
        $asOf = $pg['asOf'];
        $cur = $pg['nextCursor'];
        if ($cur !== null) {
            $curLens[strlen($cur)] = true;
        }
    } while ($cur !== null);
    $big = $zhZ->getChangeSet($zoneadmin, $itemsZ[0]['ref']);
    T::ok(count($itemsZ) > 5 && count($refLens) === 1 && count($curLens) === 1 && reset($refLens) === array_key_first($curLens)
        && $big !== null && $big['auditEvents'][0]['entityLabel'] === 'alpha.h2b.test', 'RA07', 'B2: Verweise und Cursor für IDs mit 1–10 Stellen gleich lang (' . reset($refLens) . ' Zeichen), Wert vollständig zurückgewonnen');
}

/* ================================================================ L Geheimnisse und Ausgabeschlüssel */
if ($group('L')) {
    T::section('L Geheimnisse und Ausgabeschlüssel');
    $dump = [];
    foreach ([[$admin, $zhA, $evA, $adminItems], [$zoneadmin, $zhZ, $evZ, $zoneItems]] as [$a, $zh, $ev, $items]) {
        $dump[] = $items;
        $dump[] = $zh->listFilterOptions($a, $wide);
        foreach ($items as $it) {
            $dump[] = $zh->getChangeSet($a, $it['ref']);
            foreach ($it['revisions'] as $rv) {
                $dump[] = $zh->getRevision($a, $rv['zoneId'], $rv['revisionNo']);
            }
        }
        $dump[] = $zh->listZoneRevisions($a, 1);
        $dump[] = $zh->compareRevisions($a, 1, 1, (int)H2b::one($p, 'SELECT head_revision_no FROM zone_history_state WHERE zone_id = 1'));
    }
    $text = json_encode($dump, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $hits = [];
    foreach (['H2BTOKEN', 'H2BFIXTURE', '$2y$', '$argon2', H2b::DYN_PASSWORD, 'h2b_dynkonto', 'h2b_zweit', 'Zweit-H3B-Passwort-1',
        'H3B-Benutzer-Passwort-7', 'H3B-Benutzer-Passwort-8', '192.0.2.99', 'api_token', 'password_hash'] as $needle) {
        if (str_contains($text, $needle)) {
            $hits[] = $needle;
        }
    }
    foreach (H2b::all($p, 'SELECT password_hash FROM users UNION SELECT password_hash FROM dyndns_accounts UNION SELECT api_token FROM servers') as $r) {
        if (str_contains($text, (string)array_values($r)[0])) {
            $hits[] = 'Hash/Token';
        }
    }
    T::eq([], $hits, 'HL01', 'Suchtest über alle Ausgaben beider Rollen: keine Geheimnisse, DynDNS-Benutzernamen oder Client-IP');
    $rowKeys = ['type', 'ref', 'occurredAt', 'operation', 'channel', 'categories', 'actor', 'zones', 'revisions', 'auditEvents'];
    T::ok(array_keys($zoneItems[0]) === $rowKeys && array_keys($adminItems[0]) === array_merge($rowKeys, ['changeSetId', 'correlationId']), 'HL02', 'exakte Schlüssel der Ereigniszeile je Rolle');
    T::ok(array_keys($zoneItems[0]['actor']) === ['type', 'label', 'labelSource', 'dyndnsAccountId']
        && array_keys($adminItems[0]['actor']) === ['type', 'label', 'labelSource', 'dyndnsAccountId', 'userId'], 'HL03', 'exakte Schlüssel des Akteurs je Rolle');
    $dynApi = H2b::mark($p);
    H2b::dyndnsApi($p)->update('h2b_dynkonto', H2b::DYN_PASSWORD, '192.0.2.53', null);
    $apiRow = array_values(array_filter($evA->listEvents($admin, $wide)['items'], static fn (array $i): bool => $i['operation'] === 'dyndns.api_update'))[0] ?? null;
    T::ok($apiRow !== null && $apiRow['actor']['type'] === 'dyndns_account' && $apiRow['actor']['label'] === null && $apiRow['actor']['dyndnsAccountId'] === 1
        && !str_contains(json_encode($apiRow), 'h2b_dynkonto'), 'HL04', 'DynDNS-Akteur nur mit Konto-ID, ohne Benutzernamen');
}

/* ================================================================ G Keyset-Paginierung */
if ($group('G')) {
    T::section('G Keyset-Paginierung');
    $full = $idsOf($allEvents($evA, $admin, $wide));
    $okPages = true;
    for ($l = 1; $l <= 6; $l++) {
        $okPages = $okPages && $idsOf($allEvents($evA, $admin, new HistoryQuery('30d', limit: $l))) === $full;
    }
    T::ok($okPages && count($full) === count(array_unique($full)), 'HG10', 'Vereinigung aller Seiten (Seitengröße 1–6) = ungeteilte Liste, ohne Duplikate');
    $tie = array_slice($full, 2, 5);
    $ts = H2b::one($p, 'SELECT created_at FROM history_change_sets WHERE id = ?', [$tie[0]]);
    $p->exec('UPDATE history_change_sets SET created_at = ' . $p->quote((string)$ts) . ' WHERE id IN (' . implode(',', $tie) . ')');
    $exp = array_map('intval', array_column(H2b::all($p, 'SELECT id FROM history_change_sets ORDER BY created_at DESC, id DESC'), 'id'));
    $okTie = true;
    for ($l = 1; $l <= 4; $l++) {
        $okTie = $okTie && $idsOf($allEvents($evA, $admin, new HistoryQuery('30d', limit: $l))) === $exp;
    }
    T::ok($okTie, 'HG01', 'gleiche Zeitstempel (5 Änderungsmengen) über Seitengrenzen: Ordnung nach ID, vollständig');
    $q = new HistoryQuery('30d', limit: 2);
    $p1 = $evA->listEvents($admin, $q);
    $markNew = H2b::mark($p);
    $ok(H2b::records($p)->createRecord($admin, 2, H2b::record('A', 'neu-zwischen', '192.0.2.31')), 'neu zwischen Seiten');
    $rest = [];
    $cur = $p1['nextCursor'];
    while ($cur !== null) {
        $r = $evA->listEvents($admin, $q->withAsOf($p1['asOf']), $cur);
        array_push($rest, ...$idsOf($r['items']));
        $cur = $r['nextCursor'];
    }
    $seen = array_merge($idsOf($p1['items']), $rest);
    T::ok(!in_array($markNew + 1, $seen, true) && count($seen) === count(array_unique($seen)), 'HG02', 'neues Ereignis zwischen Seiten: nicht auf Folgeseiten, keine Duplikate');
    T::ok(in_array($markNew + 1, $idsOf($evA->listEvents($admin, $q)['items']), true), 'HG02b', 'nach erneutem Laden (ohne asOf) sichtbar');

    // Späte Commits: Audit-Ereignis mit älterem Zeitstempel nach Seite 1 eingefügt (hinter bzw. vor dem Cursor)
    $p1 = $evA->listEvents($admin, $q);
    $tsCursor = $p1['items'][1]['occurredAt'];
    $ins = static function (string $ts) use ($p): int {
        $p->exec("INSERT INTO history_change_sets (created_at, operation, actor_type, actor_user_id, actor_label, channel) VALUES ("
            . $p->quote($ts) . ", 'zone.update', 'user', 21, 'h2b_admin', 'web')");
        $id = (int)$p->lastInsertId();
        $p->exec("INSERT INTO audit_events (change_set_id, seq, entity_type, entity_id, entity_label, zone_id, action, changes) VALUES ($id, 1, 'zone', 2, 'beta.h2b.test', 2, 'update', '{\"description\":{\"old\":null,\"new\":\"spaet\"}}')");
        return $id;
    };
    $behind = $ins((string)H2b::one($p, 'SELECT DATE_SUB(?, INTERVAL 1 DAY)', [$tsCursor]));
    $before = $ins((string)H2b::one($p, 'SELECT DATE_ADD(?, INTERVAL 1 MICROSECOND)', [$p1['items'][0]['occurredAt']]));
    $rest = [];
    $cur = $p1['nextCursor'];
    while ($cur !== null) {
        $r = $evA->listEvents($admin, $q->withAsOf($p1['asOf']), $cur);
        array_push($rest, ...$idsOf($r['items']));
        $cur = $r['nextCursor'];
    }
    T::ok(in_array($behind, $rest, true) && !in_array($before, $rest, true) && !in_array($before, $idsOf($p1['items']), true), 'HG03', 'später Commit: im noch nicht durchlaufenen Bereich sichtbar, im durchlaufenen erst nach erneutem Laden');
    T::throws(InvalidArgumentException::class, fn () => $evA->listEvents($admin, (new HistoryQuery('30d', limit: 2, category: 'dns'))->withAsOf($p1['asOf']), $p1['nextCursor']), 'HG04', 'Filterwechsel: Cursor abgewiesen');
    T::throws(InvalidArgumentException::class, fn () => $evA->listEvents($admin, $q, $p1['nextCursor']), 'HG04b', 'anderes asOf: Cursor abgewiesen');
    T::throws(InvalidArgumentException::class, fn () => $evA->listEvents($admin, $q->withAsOf('2099-01-01 00:00:00')), 'HG08', 'asOf in der Zukunft abgewiesen');
    $n = count($evA->listEvents($admin, new HistoryQuery('30d', limit: 100))['items']);
    T::ok($n < 100 && $evA->listEvents($admin, new HistoryQuery('30d', limit: $n))['hasMore'] === false
        && $evA->listEvents($admin, new HistoryQuery('30d', limit: $n - 1))['hasMore'] === true, 'HG09', "hasMore exakt an der Grenze ($n)");
    $empty = $evA->listEvents($admin, new HistoryQuery('custom', '2000-01-01 00:00:00', '2000-01-02 00:00:00'));
    T::ok($empty['items'] === [] && $empty['nextCursor'] === null, 'HG11', 'leerer Zeitraum');
    // Keyset-Prädikat im SQL gegen die reine Ordnung (beide Ränge, alle Kombinationen)
    $pts = ['2026-12-06 10:00:00.000000', '2026-12-06 10:00:00.000001'];
    $agree = true;
    foreach ($pts as $ct) {
        foreach ([0, 1] as $cr) {
            foreach ([1, 5] as $ci) {
                $c = new HistoryCursor($ct, $cr, $ci);
                foreach ($pts as $rt) {
                    foreach ([0, 1] as $rr) {
                        foreach ([1, 5, 9] as $ri) {
                            $cond = $c->successorCondition($rr, 'x.ts', 'x.id');
                            $sqlv = (int)H2b::one($p, 'SELECT CASE WHEN ' . $cond['sql'] . ' THEN 1 ELSE 0 END FROM (SELECT CAST(? AS DATETIME(6)) AS ts, ? AS id) x',
                                array_merge($cond['params'], [$rt, $ri]));
                            $agree = $agree && ($sqlv === 1) === $c->precedes(['ts' => $rt, 'rank' => $rr, 'id' => $ri]);
                        }
                    }
                }
            }
        }
    }
    T::ok($agree, 'HG12', 'Nachfolgerbedingung im SQL = reine Ordnung für alle Rang-/Zeit-/ID-Kombinationen');
}

/* ================================================================ D Snapshot und Diff */
if ($group('D')) {
    T::section('D Snapshot- und Diff-Verträge');
    $p = H2b::reset(true);
    $cs = $scenario($p);
    [$zhA, $evA] = $svc($p, $KEY_A);
    [$zhZ] = $svc($p, $KEY_Z);
    $bad = [];
    foreach (H2b::all($p, 'SELECT zone_id, revision_no, kind, content_hash, diff_summary FROM zone_revisions ORDER BY id') as $r) {
        $rev = $zhA->getRevision($admin, (int)$r['zone_id'], (int)$r['revision_no']);
        $stored = $r['diff_summary'] === null ? null : json_decode($r['diff_summary'], true);
        if ($rev['snapshot']['contentHash'] !== $r['content_hash'] || $rev['kind'] !== $r['kind']
            || ($stored !== null && $rev['diff']['summary'] !== $stored) || count($rev['snapshot']['records']) !== $rev['snapshot']['recordCount']) {
            $bad[] = "{$r['zone_id']}#{$r['revision_no']}";
        }
    }
    T::eq([], $bad, 'HD01', 'jede Revision: Snapshot-Hash = gespeichert, Diff-Zusammenfassung = gespeicherte diff_summary');
    $head1 = (int)H2b::one($p, 'SELECT head_revision_no FROM zone_history_state WHERE zone_id = 1');
    $ab = $zhA->compareRevisions($admin, 1, 1, $head1);
    $ba = $zhA->compareRevisions($admin, 1, $head1, 1);
    T::ok($ab['diff']['records']['added'] === $ba['diff']['records']['removed'] && $ab['diff']['records']['removed'] === $ba['diff']['records']['added']
        && $ab['diff']['summary']['records']['added'] > 0, 'HD02', 'beliebiger Vergleich in beiden Richtungen spiegelbildlich');
    T::ok($zhA->compareRevisions($admin, 1, 1, 999) === null && $zhZ->compareRevisions($zoneadmin, 2, 1, 1) === null, 'HD03', 'nicht vorhandene bzw. fremde Revision: null');
    $delHead = (int)H2b::one($p, 'SELECT head_revision_no FROM zone_history_state WHERE zone_id = 6');
    $del = $zhA->getRevision($admin, 6, $delHead);
    T::ok($del['kind'] === 'delete' && $del['zoneDeleted'] === true && $del['isHead'] === true && $del['diff']['empty'] === true, 'HD04', 'Löschrevision: Inhalt vor dem Löschen, ohne inhaltlichen Unterschied zum Vorgänger');
    $r1 = $zhA->getRevision($admin, 2, 1);
    T::ok($r1['predecessorRevisionNo'] === null && count($r1['diff']['records']['added']) === $r1['snapshot']['recordCount'] && $r1['kind'] === 'baseline', 'HD05', 'Baseline: Diff gegen leer');
    T::ok($zhA->compareRevisions($admin, 1, 2, 2)['identical'] === true && $zhA->compareRevisions($admin, 1, 2, 2)['diff']['empty'] === true, 'HD06', 'Vergleich mit sich selbst leer');
    $srvRev = (int)H2b::one($p, 'SELECT revision_no FROM zone_revisions WHERE change_set_id = ? AND zone_id = 1', [$cs['server'][0]]);
    $sr = $zhA->getRevision($admin, 1, $srvRev);
    $names = array_column($sr['snapshot']['servers'], 'currentName', 'serverId');
    T::ok($names === [1 => 'ns1.h2b.test', 2 => 'ns2b.h2b.test'] && $sr['snapshot']['servers'][0]['nameSource'] === 'current'
        && $sr['diff']['summary']['records']['added'] >= 1, 'HD07', 'Servernamen als aktuell gekennzeichnet; NS-Änderung als Record-Diff');
    T::throws(InvalidArgumentException::class, fn () => $zhA->getRevision($admin, 1, 0), 'HD08', 'Revisionsnummer 0 abgewiesen');
    $list = $zhA->listZoneRevisions($admin, 1, null, 2);
    $all = [];
    $cur = null;
    do {
        $page = $zhA->listZoneRevisions($admin, 1, $cur, 2);
        array_push($all, ...array_column($page['items'], 'revisionNo'));
        $cur = $page['nextCursor'];
    } while ($cur !== null);
    T::ok(count($list['items']) === 2 && $all === range($head1, 1), 'HD09', 'Revisionsliste paginiert absteigend vollständig');
}

/* ================================================================ C Lesekonsistenz */
if ($group('C')) {
    T::section('C Lesekonsistenz (E180)');
    $p = H2b::reset(true);
    $cs = $scenario($p);
    [$zhA, $evA] = $svc($p, $KEY_A);
    $other = H2b::pdo();
    $fired = [];
    $hook = static function (string $phase) use (&$fired, $other, $admin, $ok): void {
        if ($phase === 'snapshot' && !isset($fired['c1'])) {
            $fired['c1'] = H2b::mark($other) + 1;
            $ok(H2b::records($other)->createRecord($admin, 1, H2b::record('A', 'nebenlaeufig', '192.0.2.41')), 'nebenläufig');
        }
    };
    [, $evH] = $svc($p, $KEY_A, $hook);
    $r = $evH->listEvents($admin, new HistoryQuery('30d', limit: 100));
    T::ok(isset($fired['c1']) && !in_array($fired['c1'], $idsOf($r['items']), true) && strcmp($r['readAt'], (string)H2b::one($p, 'SELECT created_at FROM history_change_sets WHERE id = ?', [$fired['c1']])) > 0,
        'HC-I01', 'Änderung nach Beginn der Lesesicht (vor NOW(6) committet): unsichtbar, obwohl ihr Zeitstempel vor readAt liegt');
    T::ok(in_array($fired['c1'], $idsOf($evA->listEvents($admin, new HistoryQuery('30d', limit: 100))['items']), true), 'HC-I01b', 'Positivkontrolle: im nächsten Lesevorgang sichtbar');

    $refZ = $sealZ->seal('history_change_set', $zoneadmin, ['i' => $cs['rec_alpha'][0]]);
    $hook2 = static function (string $phase) use ($other): void {
        if ($phase === 'change_set') {
            $other->exec('DELETE FROM user_zones WHERE user_id = 22 AND zone_id = 1');
        }
    };
    [$zhH2] = $svc($p, $KEY_Z, $hook2);
    $d = $zhH2->getChangeSet($zoneadmin, $refZ);
    [$zhZn] = $svc($p, $KEY_Z);
    $after = $zhZn->getChangeSet($zoneadmin, $refZ);
    $other->exec('INSERT INTO user_zones (user_id, zone_id) VALUES (22, 1)');
    T::ok($d !== null && $d['revisions'] !== [] && $after === null, 'HC-I02', 'Entzug während des Lesens: Ergebnis konsistent zur Lesesicht; nächster Request null');

    $head = (int)H2b::one($p, 'SELECT head_revision_no FROM zone_history_state WHERE zone_id = 1');
    $hook3 = static function (string $phase) use ($other, $admin, $ok): void {
        if ($phase === 'snapshot') {
            $ok(H2b::records($other)->createRecord($admin, 1, H2b::record('A', 'nebenlaeufig2', '192.0.2.42')), 'nebenläufig 2');
        }
    };
    [$zhH3] = $svc($p, $KEY_A, $hook3);
    $in = $zhH3->getRevision($admin, 1, $head + 1);
    T::ok($in === null && $zhA->getRevision($admin, 1, $head + 1) !== null, 'HC-I03', 'neue Revision während des Lesens unsichtbar, danach sichtbar');

    $p->beginTransaction();
    T::throws(LogicException::class, fn () => $evA->listEvents($admin, $wide), 'HC-I04', 'offene Transaktion auf derselben Verbindung: LogicException');
    $p->rollBack();
    $p->exec('START TRANSACTION');
    T::throws(LogicException::class, fn () => $zhA->getRevision($admin, 1, 1), 'HC-I04b', 'auch bei per SQL begonnener Transaktion (@@in_transaction)');
    $p->exec('ROLLBACK');

    // Sperrfreiheit: Schreibtransaktion hält Zone 1 und eine unbestätigte Revision; Lesen wartet nicht und sieht nichts davon
    $mark = sys_get_temp_dir() . '/h3b-hold-' . bin2hex(random_bytes(4));
    $w = H2b::spawn('hold-zone', '1', '4', $mark, 'legacy-insert');
    $holdOk = H2b::waitFile($mark);
    $t0 = microtime(true);
    $r = $evA->listEvents($admin, new HistoryQuery('30d', limit: 100));
    $rev = $zhA->listZoneRevisions($admin, 1);
    $dt = microtime(true) - $t0;
    H2b::join($w);
    @unlink($mark);
    T::ok($holdOk && $dt < 2.0 && $rev['items'][0]['revisionNo'] === (int)H2b::one($p, 'SELECT head_revision_no FROM zone_history_state WHERE zone_id = 1')
        , 'HC-I05', sprintf('Lesen während gehaltener Schreibsperren ohne Wartezeit (%.2f s), nur bestätigter Stand', $dt));
    $iso0 = (string)H2b::one($p, 'SELECT @@session.transaction_isolation');
    $evA->listEvents($admin, $wide);
    T::ok((int)H2b::one($p, 'SELECT @@in_transaction') === 0 && (string)H2b::one($p, 'SELECT @@session.transaction_isolation') === $iso0
        && !H2b::hasOpenTrx($p), 'HC-I06', "nach dem Lesen keine offene Transaktion, Sitzungsisolation unverändert ($iso0)");

    // B3 (Review PR #114): interner Quellenvertrag – Lesesicht aktiv und auf derselben Verbindung
    $qq = new HistoryQuery('30d');
    $rng = $qq->resolveRange((string)H2b::one($p, 'SELECT NOW(6)'));
    $snapP = new ReadSnapshot($p);
    T::throws(LogicException::class, fn () => $zhA->fetchEvents($admin, $qq, $rng, null, null, 10, $snapP), 'HC-I07', 'fetchEvents ohne aktive Lesesicht abgewiesen');
    $snapO = new ReadSnapshot($other);
    $thrown = null;
    $snapO->run(function (ReadSnapshot $s) use ($zhA, $admin, $qq, $rng, &$thrown): void {
        try {
            $zhA->fetchEvents($admin, $qq, $rng, null, null, 10, $s);
        } catch (LogicException $e) {
            $thrown = $e;
        }
    });
    T::ok($thrown instanceof LogicException && (int)H2b::one($p, 'SELECT @@in_transaction') === 0, 'HC-I08', 'aktive Lesesicht einer anderen Verbindung abgewiesen, keine Transaktion auf der Quellverbindung geöffnet');
    $p->exec('START TRANSACTION');
    $snapFake = new ReadSnapshot($p);
    T::throws(LogicException::class, fn () => $zhA->fetchEvents($admin, $qq, $rng, null, null, 10, $snapFake), 'HC-I09', 'offene Transaktion ohne Lesesicht genügt nicht');
    $p->exec('ROLLBACK');
    $sealX = new HistoryRefSealer($KEY_A);
    $zhOther = new ZoneHistoryReadService($other, new ZoneAccess($other), new ActorAccess($other), $sealX);
    T::throws(LogicException::class, fn () => (new HistoryEventReadService($p, $sealX, $zhA, [$zhOther]))->listEvents($admin, $qq), 'HC-I10', 'Quelle auf anderer Verbindung als die komponierende Lesesicht abgewiesen');
    T::throws(InvalidArgumentException::class, fn () => new HistoryEventReadService($p, $sealX, $zhA, [$zhA], new ReadSnapshot($other)), 'HC-I11', 'Lesesicht einer anderen Verbindung im Konstruktor abgewiesen');
    T::ok((int)H2b::one($p, 'SELECT @@in_transaction') === 0 && (int)H2b::one($other, 'SELECT @@in_transaction') === 0, 'HC-I12', 'nach den Negativfällen keine offene Transaktion auf beiden Verbindungen');
}

T::finish('h3b ' . H2b::$iso);
