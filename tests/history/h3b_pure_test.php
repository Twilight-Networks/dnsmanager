<?php
/**
 * Datei: tests/history/h3b_pure_test.php
 * Zweck: H3b rein (ohne Datenbank): versiegelte Referenzen (R1), Filtervalidierung, Zeitvertrag, Keyset-Vertrag und
 *        Zusammenführung der Quellen mit gleichen Zeitstempeln über Seitengrenzen.
 *
 *   php h3b_pure_test.php <App-Verzeichnis>
 */

require_once __DIR__ . '/lib.php';
$app = rtrim($argv[1] ?? '', '/');
if (!is_dir("$app/web/inc/app/history")) {
    fwrite(STDERR, "Aufruf: php h3b_pure_test.php <App-Verzeichnis>\n");
    exit(2);
}
require_once "$app/web/inc/app/Actor.php";
require_once "$app/web/inc/app/history/HistoryRefSealer.php";
require_once "$app/web/inc/app/history/HistoryQuery.php";
require_once "$app/web/inc/app/history/HistoryCursor.php";
require_once "$app/web/inc/app/history/HistoryTime.php";
require_once "$app/web/inc/app/history/HistoryEventReadService.php";

$admin = new Actor(21, 'h2b_admin', 'admin', '192.0.2.99');
$zone = new Actor(22, 'h2b_zoneadmin', 'zoneadmin', '192.0.2.99');
$k1 = HistoryRefSealer::generateKey();
$k2 = HistoryRefSealer::generateKey();
$s1 = new HistoryRefSealer($k1);
$s2 = new HistoryRefSealer($k2);

/* ---------------------------------------------------------------- R: versiegelte Referenzen */
T::section('R Referenzen (R1)');
$t = $s1->seal('history_change_set', $zone, ['i' => 4711]);
T::eq(['i' => 4711], $s1->open('history_change_set', $zone, $t), 'RP01', 'Rundlauf');
T::ok($t !== $s1->seal('history_change_set', $zone, ['i' => 4711]), 'RP02', 'Zufällige Nonce: gleiche Referenz ergibt anderen Text');
$raw = base64_decode(strtr($t, '-_', '+/') . str_repeat('=', (4 - strlen($t) % 4) % 4), true);
T::ok(!str_contains((string)$raw, '4711') && !str_contains((string)$raw, '"i"') && !str_contains($t, '4711'), 'RP03', 'Klartext (ID) weder im Token noch in den dekodierten Bytes');
T::throws(InvalidArgumentException::class, fn () => $s2->open('history_change_set', $zone, $t), 'RP04', 'fremde Sitzung (anderer Schlüssel) abgewiesen');
T::throws(InvalidArgumentException::class, fn () => $s1->open('history_change_set', $admin, $t), 'RP05', 'fremder Akteur abgewiesen');
T::throws(InvalidArgumentException::class, fn () => $s1->open('history_cursor', $zone, $t), 'RP06', 'anderer Zweck abgewiesen');
$flip = $t;
$flip[20] = $flip[20] === 'A' ? 'B' : 'A';
T::throws(InvalidArgumentException::class, fn () => $s1->open('history_change_set', $zone, $flip), 'RP07', 'manipuliertes Zeichen abgewiesen');
T::throws(InvalidArgumentException::class, fn () => $s1->open('history_change_set', $zone, substr($t, 0, 30)), 'RP08', 'gekürzte Referenz abgewiesen');
foreach (['', '!!!', str_repeat('A', 2000), 'eyJpIjo0NzExfQ', base64_encode('{"p":"history_change_set","u":22,"r":"zoneadmin","d":{"i":1}}')] as $n => $bad) {
    T::throws(InvalidArgumentException::class, fn () => $s1->open('history_change_set', $zone, $bad), 'RP09.' . $n, 'ungültige bzw. unverschlüsselte Eingabe abgewiesen');
}
$otherRole = new Actor(22, 'h2b_zoneadmin', 'admin', null);
T::throws(InvalidArgumentException::class, fn () => $s1->open('history_change_set', $otherRole, $t), 'RP10', 'gleiche Benutzer-ID mit anderer Rolle abgewiesen');
T::throws(InvalidArgumentException::class, fn () => new HistoryRefSealer('kurz'), 'RP11', 'Schlüssel falscher Länge abgewiesen');
T::ok(!str_contains(print_r($s1, true), bin2hex($k1)) && !str_contains(print_r($s1, true), $k1), 'RP12', '__debugInfo verbirgt den Schlüssel');

// B2 (Review PR #114): Tokenlänge unabhängig von Stellenzahl der IDs, Zweck, Zeitpunkt, Akteur und Rolle
$ids = [1, 42, 12345, 99999999, 2147483647, 9000000000, PHP_INT_MAX];
$lens = [];
$round = true;
foreach ($ids as $i) {
    foreach ([$zone, $admin, new Actor(2147483647, 'x', 'zoneadmin', null)] as $a) {
        $tok = $s1->seal('history_change_set', $a, ['i' => $i]);
        $lens[strlen($tok)] = true;
        $round = $round && $s1->open('history_change_set', $a, $tok) === ['i' => $i];
        $c = new HistoryCursor('2026-12-06 10:00:00.' . str_pad((string)($i % 1000000), 6, '0'), $i % 2, $i);
        $ct = $c->seal($s1, $a, hash('sha256', (string)$i));
        $lens[strlen($ct)] = true;
        $o = HistoryCursor::open($s1, $a, $ct, hash('sha256', (string)$i));
        $round = $round && [$o->ts, $o->rank, $o->id] === [$c->ts, $c->rank, $c->id];
        foreach ([['t' => 'system', 'i' => null], ['t' => 'user', 'i' => $i], ['t' => 'dyndns_account', 'i' => $i]] as $ad) {
            $lens[strlen($s1->seal('history_actor', $a, $ad))] = true;
        }
        $lens[strlen($s1->seal('history_zone_revisions', $a, ['z' => $i, 'n' => $i]))] = true;
    }
}
T::eq(1, count($lens), 'RP13', 'alle Token (Änderungsmenge, Cursor, Akteur, Revisionscursor) gleich lang für IDs mit 1–19 Stellen und alle Akteure (' . implode(', ', array_keys($lens)) . ')');
T::ok($round, 'RP14', 'vollständige Rückgewinnung der Werte (IDs, Zeitpunkt, Rang) nach dem Auffüllen');
T::throws(LogicException::class, fn () => $s1->seal('history_change_set', $zone, ['x' => str_repeat('a', 300)]), 'RP15', 'Klartext ab Blocklänge: Programmfehler statt längerem Token');
$tk = $s1->seal('history_change_set', $zone, ['i' => 7]);
$raw = base64_decode(strtr($tk, '-_', '+/') . str_repeat('=', (4 - strlen($tk) % 4) % 4), true);
$ext = rtrim(strtr(base64_encode($raw . "\0"), '+/', '-_'), '=');
$last = $tk;
$last[strlen($last) - 2] = $last[strlen($last) - 2] === 'A' ? 'B' : 'A';
T::ok(strlen($raw) === SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES + HistoryRefSealer::PLAIN_BLOCK, 'RP16', 'Token = Nonce + MAC + fester Block');
T::throws(InvalidArgumentException::class, fn () => $s1->open('history_change_set', $zone, $ext), 'RP17', 'verlängerter Token abgewiesen');
T::throws(InvalidArgumentException::class, fn () => $s1->open('history_change_set', $zone, $last), 'RP18', 'Manipulation im aufgefüllten Bereich abgewiesen');
T::throws(InvalidArgumentException::class, fn () => $s2->open('history_change_set', $zone, $tk), 'RP19', 'Bindung an die Sitzung unverändert');

/* ---------------------------------------------------------------- Q: Filter */
T::section('Q Filter (HistoryQuery)');
$q = new HistoryQuery();
T::eq(['24h', 'all', 50, null], [$q->range, $q->category, $q->limit, $q->asOf], 'QP01', 'Standard: 24 h, alle, 50, kein asOf');
foreach ([
    'QP02 Zeitraum' => fn () => new HistoryQuery('2h'),
    'QP03 custom ohne Ende' => fn () => new HistoryQuery('custom', '2026-12-01 00:00:00'),
    'QP04 Beginn nach Ende' => fn () => new HistoryQuery('custom', '2026-12-02 00:00:00', '2026-12-01 00:00:00'),
    'QP05 from ohne custom' => fn () => new HistoryQuery('24h', '2026-12-01 00:00:00', '2026-12-02 00:00:00'),
    'QP06 Kategorie' => fn () => new HistoryQuery(category: 'x'),
    'QP07 Zone 0' => fn () => new HistoryQuery(zoneId: 0),
    'QP08 Operation' => fn () => new HistoryQuery(operation: "zone.create' OR 1=1"),
    'QP09 Kanal' => fn () => new HistoryQuery(channel: 'mcp'),
    'QP10 Ergebnis' => fn () => new HistoryQuery(publishResult: 'ok'),
    'QP11 limit 0' => fn () => new HistoryQuery(limit: 0),
    'QP12 limit 101' => fn () => new HistoryQuery(limit: 101),
    'QP13 asOf Format' => fn () => new HistoryQuery(asOf: '2026-12-06T10:00:00'),
    'QP14 asOf Datum' => fn () => new HistoryQuery(asOf: '2026-02-30 10:00:00'),
] as $id => $fn) {
    T::throws(InvalidArgumentException::class, $fn, substr($id, 0, 4), substr($id, 5) . ' abgewiesen');
}
foreach ([['zone' => '01'], ['zone' => '1.5'], ['zone' => '-1'], ['server' => '99999999999'], ['range' => ['24h']], ['zone' => 'abc']] as $n => $in) {
    T::throws(InvalidArgumentException::class, fn () => HistoryQuery::fromInput($in), 'QP15.' . $n, 'strenge Übernahme: ' . json_encode($in));
}
$f = HistoryQuery::fromInput(['range' => '7d', 'zone' => '12', 'category' => 'dns', 'operation' => 'record.create', 'channel' => '', 'asof' => '2026-12-06 10:00:00']);
T::eq(['7d', 12, 'dns', 'record.create', null, '2026-12-06 10:00:00.000000'], [$f->range, $f->zoneId, $f->category, $f->operation, $f->channel, $f->asOf], 'QP16', 'Übernahme gültiger Werte, leere Werte = nicht gesetzt');
T::eq(['from' => '2026-11-29 10:00:00.000000', 'to' => '2026-12-06 10:00:00.000000'], $f->resolveRange('2026-12-06 10:00:00'), 'QP17', 'relativer Zeitraum gegen asOf');
$c = new HistoryQuery('custom', '2026-12-01 00:00:00', '2026-12-31 00:00:00');
T::eq(['from' => '2026-12-01 00:00:00.000000', 'to' => '2026-12-06 10:00:00.000000'], $c->resolveRange('2026-12-06 10:00:00'), 'QP18', 'benutzerdefiniertes Ende auf asOf begrenzt');

/* ---------------------------------------------------------------- Z: Zeitvertrag */
T::section('Z Zeitvertrag (HistoryTime)');
T::eq('2026-12-06 18:01:36.344749', HistoryTime::normalize('2026-12-06 18:01:36.344749'), 'ZP01', 'Mikrosekunden unverändert');
T::eq('2026-12-06 18:01:36.300000', HistoryTime::normalize('2026-12-06 18:01:36.3'), 'ZP02', 'auf sechs Stellen ergänzt');
T::eq('2027-03-27 03:30:00.000000', HistoryTime::minus('2027-03-28 03:30:00', '24h'), 'ZP03', 'reine Kalenderarithmetik über die Sommerzeitumstellung (dokumentierte Grenze)');
T::eq(['basis' => 'db_wallclock', 'zone' => null, 'zoneVerified' => false], HistoryTime::basis(), 'ZP04', 'Zeitbasis gekennzeichnet, keine Zeitzone behauptet');
T::eq([300, 600], [HistoryTime::MONITORING_INTERVAL_SECONDS, HistoryTime::OBSERVATION_AGE_NOTICE_SECONDS], 'ZP05', 'R2: Intervall 5 min, Hinweis ab 10 min (zentral)');
T::throws(InvalidArgumentException::class, fn () => HistoryTime::normalize('2026-12-06 24:00:00'), 'ZP06', 'ungültige Uhrzeit');

/* ---------------------------------------------------------------- K: Keyset-Vertrag */
T::section('K Keyset (HistoryCursor, Zusammenführung)');
$cur0 = new HistoryCursor('2026-12-06 10:00:00.000000', 0, 50);
$cur1 = new HistoryCursor('2026-12-06 10:00:00.000000', 1, 7);
T::eq('(cs.created_at < ? OR (cs.created_at = ? AND cs.id < ?))', $cur0->successorCondition(0, 'cs.created_at', 'cs.id')['sql'], 'KP01', 'Quelle Rang 0, Cursor Rang 0');
T::eq('pr.started_at <= ?', $cur0->successorCondition(1, 'pr.started_at', 'pr.id')['sql'], 'KP02', 'Quelle Rang 1, Cursor Rang 0: gleicher Zeitpunkt folgt');
T::eq('cs.created_at < ?', $cur1->successorCondition(0, 'cs.created_at', 'cs.id')['sql'], 'KP03', 'Quelle Rang 0, Cursor Rang 1: gleicher Zeitpunkt bereits ausgegeben');
T::eq('(pr.started_at < ? OR (pr.started_at = ? AND pr.id < ?))', $cur1->successorCondition(1, 'pr.started_at', 'pr.id')['sql'], 'KP04', 'Quelle Rang 1, Cursor Rang 1');
T::throws(InvalidArgumentException::class, fn () => new HistoryCursor('2026-12-06 10:00:00.000000', 2, 1), 'KP05', 'ungültiger Rang');

// Synthetische Quellen mit vielen gleichen Zeitstempeln über beide Ränge (Seitengrenzen an jeder Stelle)
$rows = [];
$ts = ['2026-12-06 10:00:00.000002', '2026-12-06 10:00:00.000001', '2026-12-06 10:00:00.000001', '2026-12-06 10:00:00.000000'];
$id = 0;
foreach ($ts as $i => $t0) {
    foreach ([0, 1] as $rk) {
        foreach ([1, 2, 3] as $n) {
            $rows[] = ['ts' => $t0, 'rank' => $rk, 'id' => 100 * $i + 10 * $rk + $n, 'item' => []];
        }
    }
}
$expected = $rows;
usort($expected, static fn (array $a, array $b): int => HistoryCursor::compareKeys($a, $b));
$keys = static fn (array $l): array => array_map(static fn (array $r): string => $r['ts'] . '/' . $r['rank'] . '/' . $r['id'], $l);
$okAll = true;
for ($limit = 1; $limit <= 9; $limit++) {
    $after = null;
    $seen = [];
    for ($guard = 0; $guard < 100; $guard++) {
        $cand = [];
        foreach ([0, 1] as $rk) {
            $src = array_values(array_filter($rows, static fn (array $r): bool => $r['rank'] === $rk && ($after === null || $after->precedes($r))));
            usort($src, static fn (array $a, array $b): int => HistoryCursor::compareKeys($a, $b));
            $cand = array_merge($cand, array_slice($src, 0, $limit + 1));
        }
        $page = HistoryEventReadService::merge($cand, $limit);
        $seen = array_merge($seen, $page['rows']);
        if (!$page['hasMore']) {
            break;
        }
        $last = $page['rows'][count($page['rows']) - 1];
        $after = new HistoryCursor($last['ts'], $last['rank'], $last['id']);
    }
    $okAll = $okAll && $keys($seen) === $keys($expected);
}
T::ok($okAll, 'KP06', 'HG-K01/K02: Seiten 1–9 über gleiche Zeitstempel beider Quellen = vollständige Ordnung, ohne Duplikate und Lücken');
T::eq([true, false], [$cur0->precedes(['ts' => '2026-12-06 10:00:00.000000', 'rank' => 1, 'id' => 999]),
    $cur1->precedes(['ts' => '2026-12-06 10:00:00.000000', 'rank' => 0, 'id' => 1])], 'KP07', 'Rangfolge bei gleichem Zeitpunkt');
$fpA = HistoryCursor::fingerprint(['a' => 1, 'b' => 2]);
T::ok($fpA === HistoryCursor::fingerprint(['b' => 2, 'a' => 1]) && $fpA !== HistoryCursor::fingerprint(['a' => 1, 'b' => 3]), 'KP08', 'Fingerabdruck kanonisch und semantikabhängig');
$sealed = $cur0->seal($s1, $zone, $fpA);
T::eq([$cur0->ts, 0, 50], (fn ($c) => [$c->ts, $c->rank, $c->id])(HistoryCursor::open($s1, $zone, $sealed, $fpA)), 'KP09', 'Cursor-Rundlauf');
T::throws(InvalidArgumentException::class, fn () => HistoryCursor::open($s1, $zone, $sealed, HistoryCursor::fingerprint(['a' => 9])), 'KP10', 'anderer Filter: Cursor abgewiesen');
T::throws(InvalidArgumentException::class, fn () => HistoryCursor::open($s1, $admin, $sealed, $fpA), 'KP11', 'Cursor eines anderen Akteurs abgewiesen');
T::throws(InvalidArgumentException::class, fn () => HistoryCursor::open($s2, $zone, $sealed, $fpA), 'KP12', 'Cursor einer anderen Sitzung abgewiesen');

T::finish('h3b_pure');
