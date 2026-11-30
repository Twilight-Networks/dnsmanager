<?php
/**
 * Datei: tests/ui/zone_name_e158.php
 * Zweck: E158 (Paket E128) – Eingabevalidierung neuer Zonennamen über die Weboberfläche der Testkopie:
 *        V1 neuer Forward-Zonenname mit abschließendem Punkt ⇒ abgelehnt (Fehlertoast ERR_ZONE_NAME_TRAILING_DOT), keine Änderung
 *        V2 neuer Zonenname mit Großbuchstaben ⇒ weiterhin angelegt (Name unverändert gespeichert)
 *        V3 bestehende Zone mit abschließendem Punkt (Altbestand mit NS-Record) ⇒ Seite und Formular erreichbar, Bearbeiten
 *           ohne Namensänderung (TTL) gelingt, Name unverändert
 *        V1b/V1c Reverse-Präfix (IPv4/IPv6) mit abschließendem Punkt über das Formular abgelehnt (Review E128, Punkt 3)
 *        V4 Sprachschlüssel ERR_ZONE_NAME_TRAILING_DOT in de, en und es vorhanden
 * Aufruf (über run.sh matrix): php zone_name_e158.php
 */
require __DIR__ . '/lib.php';

$pass = 0; $fail = 0;
$ok = function (bool $c, string $id, string $msg) use (&$pass, &$fail) { $c ? $pass++ : $fail++; printf("%s %s %s\n", $c ? 'PASS' : 'FAIL', $id, $msg); };

/** POST mit dem CSRF-Token der Sitzung */
function postE(string $path, array $pairs, array &$c): array
{
    $pairs[] = ['csrf_token', csrfFromSession($c)];
    return cgi('POST', $path, implode('&', array_map(fn($p) => rawurlencode((string)$p[0]) . '=' . rawurlencode((string)$p[1]), $pairs)), $c);
}
/** Formularwerte als Paare, überschrieben durch $override (Mehrfachnamen wie server_ids[] einzeln) */
function pairsE(array $form, array $override): array
{
    $pairs = [];
    foreach ($form['values'] as $n => $v) {
        if ($n === 'csrf_token' || array_key_exists($n, $override)) { continue; }
        foreach ((array)$v as $x) { $pairs[] = [is_array($v) ? $n . '[]' : $n, $x]; }
    }
    foreach ($override as $n => $v) {
        foreach ((array)$v as $x) { $pairs[] = [is_array($v) ? $n . '[]' : $n, $x]; }
    }
    return $pairs;
}
function zoneE(string $name): array|false
{
    $s = $GLOBALS['root']->prepare('SELECT id, name, ttl, soa_serial, changed FROM `' . DB . '`.zones WHERE BINARY name = ?');
    $s->execute([$name]);
    return $s->fetch(PDO::FETCH_ASSOC);
}
$count = fn(): int => (int)$GLOBALS['root']->query('SELECT COUNT(*) FROM `' . DB . '`.zones')->fetchColumn();
$create = function (array &$c, string $name): array {
    $form = formFor(cgi('GET', 'pages/zones.php?add_new=1', '', $c)['body'], 'actions/zone_add.php');
    return postE('actions/zone_add.php', pairsE($form, ['type' => 'forward', 'zone_prefix' => $name, 'soa_mail' => 'hostmaster.e158.test.',
        'server_ids' => ['1', '2'], 'master_server_id' => '1', 'description' => 'E158']), $c);
};

resetDb();
$a = session('admin');

// V1: abschließender Punkt bei der Neuanlage
$n0 = $count();
$snap0 = snap();
$r = $create($a, 'punkt.e158.test.');
$t = toasts($a);
$ok($r['status'] === 302 && in_array('error: Der Zonenname darf nicht mit einem Punkt enden.', $t, true) && $count() === $n0 && snap() === $snap0
    && zoneE('punkt.e158.test.') === false && zoneE('punkt.e158.test') === false, 'V1',
    'Neuanlage mit abschließendem Punkt abgelehnt, keine Änderung: ' . json_encode([$r['status'], $t], JSON_UNESCAPED_UNICODE));

// V1b/V1c (Review E128, Punkt 3): Reverse-Präfix mit abschließendem Punkt über das Formular (Typwechsel ohne JavaScript)
$createRev = function (array &$c, string $type, string $prefix, string $len): array {
    $r = postE('pages/zones.php?add_new=1', [['type', $type], ['zone_prefix', $prefix], ['apply_type', '1'], ['soa_mail', 'hostmaster.e158.test.']], $c);
    $form = formFor($r['body'], 'actions/zone_add.php');
    if ($form === null) {
        return ['status' => 0];
    }
    return postE('actions/zone_add.php', pairsE($form, ['type' => $type, 'zone_prefix' => $prefix, 'prefix_length' => $len, 'soa_mail' => 'hostmaster.e158.test.',
        'server_ids' => ['1', '2'], 'master_server_id' => '1', 'description' => 'E158']), $c);
};
foreach ([['V1b', 'reverse_ipv4', '10.11.', '16', '10.11..in-addr.arpa'], ['V1c', 'reverse_ipv6', '0.0.8.b.d.0.1.0.0.2.', '48', '0.0.8.b.d.0.1.0.0.2..ip6.arpa']] as [$id, $type, $prefix, $len, $full]) {
    $n0 = $count();
    $r = $createRev($a, $type, $prefix, $len);
    $t = toasts($a);
    $ok($r['status'] === 302 && in_array('error: Der Zonenname darf nicht mit einem Punkt enden.', $t, true) && $count() === $n0 && zoneE($full) === false, $id,
        "Reverse-Präfix '$prefix' ($type) mit abschließendem Punkt abgelehnt, keine Zone angelegt: " . json_encode([$r['status'], $t], JSON_UNESCAPED_UNICODE));
}

// V2: Großbuchstaben bleiben zulässig
$r = $create($a, 'Gross.E158.test');
$t = toasts($a);
$z = zoneE('Gross.E158.test');
$ok($r['status'] === 302 && $z !== false && !array_filter($t, fn($x) => str_starts_with($x, 'error:')), 'V2',
    'Neuanlage mit Großbuchstaben angelegt, Name unverändert gespeichert: ' . json_encode([$r['status'], $t, $z], JSON_UNESCAPED_UNICODE));

// V3: bestehende Zone mit abschließendem Punkt (Altbestand, direkt in der Datenbank wie von der früheren Neuanlage
// erzeugt: Zone, Serverzuweisung, NS-Record) bleibt bearbeitbar; V3b dieselbe Zone ohne Punkt als Gegenprobe
$legacy = function (string $name) use ($a): array {
    sqlx("INSERT INTO DB.zones (name, type, ttl, prefix_length, description, soa_ns, soa_mail, soa_refresh, soa_retry, soa_expire, soa_minimum, soa_serial, changed, allow_dyndns)"
        . " SELECT '$name', type, ttl, prefix_length, 'Altbestand E158', soa_ns, soa_mail, soa_refresh, soa_retry, soa_expire, soa_minimum, soa_serial, 0, 0"
        . " FROM DB.zones WHERE type = 'forward' ORDER BY id LIMIT 1");
    $old = zoneE($name);
    sqlx("INSERT INTO DB.zone_servers (zone_id, server_id, is_master) VALUES ({$old['id']}, 1, 1)");
    sqlx("INSERT INTO DB.records (zone_id, name, type, content, ttl, server_id) VALUES ({$old['id']}, '@', 'NS', 'ns1.u0.test.', 3600, 1)");
    $list = cgi('GET', 'pages/zones.php', '', $a);
    $edit = cgi('GET', "pages/zones.php?edit_id={$old['id']}", '', $a);
    $form = formFor($edit['body'], 'actions/zone_update.php', "editForm_{$old['id']}");
    $r = $form === null ? ['status' => 0] : postE('actions/zone_update.php', pairsE($form, ['ttl' => (string)((int)$old['ttl'] + 60)]), $a);
    $t = toasts($a);
    $new = zoneE($name);
    $ok = $list['status'] === 200 && str_contains($list['body'], $name) && $edit['status'] === 200 && $form !== null && $r['status'] === 302
        && $new !== false && (int)$new['ttl'] === (int)$old['ttl'] + 60 && !array_filter($t, fn($x) => str_starts_with($x, 'error:'));
    return [$ok, json_encode([$list['status'], $edit['status'], $r['status'], $t, $old['ttl'], $new['ttl'] ?? null], JSON_UNESCAPED_UNICODE)];
};
[$okDot, $detDot] = $legacy('alt.e158.test.');
[$okPlain, $detPlain] = $legacy('alt2.e158.test');
$ok($okDot, 'V3', 'Altbestand mit abschließendem Punkt: Liste und Formular erreichbar, Bearbeiten ohne Namensänderung gelingt: ' . $detDot);
$ok($okPlain, 'V3b', 'Gegenprobe ohne Punkt (gleiche Fixture): Bearbeiten gelingt: ' . $detPlain);

// V4: Sprachschlüssel
$want = ['de' => 'Der Zonenname darf nicht mit einem Punkt enden.', 'en' => 'The zone name must not end with a dot.',
    'es' => 'El nombre de la zona no debe terminar con un punto.'];
$got = [];
foreach (array_keys($want) as $l) {
    $LANG = [];
    $L = include APP . "/web/lang/$l.php";
    $arr = is_array($L) ? $L : $LANG;
    $got[$l] = $arr['ERR_ZONE_NAME_TRAILING_DOT'] ?? null;
}
$ok($got === $want, 'V4', 'Sprachschlüssel ERR_ZONE_NAME_TRAILING_DOT in de/en/es: ' . json_encode($got, JSON_UNESCAPED_UNICODE));

// V5: Validator direkt (Neuanlage requirePrefix = true, Bearbeitung requirePrefix = false)
require_once APP . '/web/inc/validators.php';
$base = ['soa_mail' => 'hostmaster.e158.test.', 'soa_refresh' => '3600', 'soa_retry' => '1800', 'soa_expire' => '1209600', 'soa_minimum' => '86400'];
$cases = [
    ['a.e158.test.', 'forward', true, ['ERR_ZONE_NAME_TRAILING_DOT']],
    ['A.E158.Test.', 'forward', true, ['ERR_ZONE_NAME_TRAILING_DOT']],
    ['a.e158.test', 'forward', true, []],
    ['A.E158.Test', 'forward', true, []],
    ['10.10', 'reverse_ipv4', true, []],
    ['10.10.', 'reverse_ipv4', true, ['ERR_ZONE_NAME_TRAILING_DOT']],            // Review E128, Punkt 3
    ['0.0.8.b.d.0.1.0.0.2', 'reverse_ipv6', true, []],
    ['0.0.8.b.d.0.1.0.0.2.', 'reverse_ipv6', true, ['ERR_ZONE_NAME_TRAILING_DOT']],
    ['10.10.', 'reverse_ipv4', false, []],                                         // Bearbeitung: keine Namensprüfung
    ['a.e158.test.', 'forward', false, []],   // Bearbeitung bestehender Zone: Name wird nicht geprüft
    ['', 'forward', true, ['ERR_ZONE_EMPTY', 'ERR_ZONE_NAME_INVALID']],
];
$bad = [];
foreach ($cases as [$name, $type, $req, $want]) {
    $in = $base + ['zone_prefix' => $name, 'type' => $type] + ($type === 'reverse_ipv4' ? ['prefix_length' => '24'] : ($type === 'reverse_ipv6' ? ['prefix_length' => '48'] : []));
    $got = array_values(array_filter(validateZoneInput($in, $req), fn($e) => str_starts_with($e, 'ERR_ZONE_NAME') || $e === 'ERR_ZONE_EMPTY'));
    if ($got !== $want) {
        $bad[] = "$name/$type/" . ($req ? 'neu' : 'bearbeiten') . ' → ' . json_encode($got);
    }
}
$ok($bad === [], 'V5', 'Validator: Punkt am Ende nur bei der Neuanlage abgelehnt, Großbuchstaben zulässig, Bearbeitung ohne Namensprüfung ('
    . count($cases) . ' Fälle) ' . implode('; ', $bad));

printf("Ergebnis E158: %d bestanden, %d fehlgeschlagen\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
