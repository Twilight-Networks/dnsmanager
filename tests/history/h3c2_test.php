<?php
/**
 * Datei: tests/history/h3c2_test.php
 * Zweck: H3c2 – Faktenleser, ZoneSyncEvaluator und SyncViewPolicy als zusammenhängende Kette unter REPEATABLE READ
 *        (innodb_snapshot_isolation = ON) und READ COMMITTED in einer isolierten Datenbank dnsmgr_t21_r<RUN>_h3c2{rr,rc}.
 *        Publish-Daten entstehen über den echten PublishService mit dem Ersatz-Agenten (as5_fake_agent.php:
 *        legacy/observe/enforce, kein Netzwerk, kein named); Generator und named-checkzone sind echt. Monitoring-
 *        Beobachtungen über ServerVerificationStore::recordMonitoring() unter dem Publish-Lock (wie MonitoringService).
 *        Direkte Testzeilen nur in SI07 (nachträglich verschärfte Konfliktwerte) und SC (nebenläufige Verlustmarke).
 *
 * Gruppen (Umgebungsvariable H3C2_ONLY=SI,SA,SO,SC,SR,SK,SP beschränkt):
 *   SI  Kette über echte Schreibpfade: legacy, observe, Monitoring, enforce-Ablehnung, Serial-Konflikt und Auflösung,
 *       laufender und unterbrochener Lauf (J5), gelöschte und neu angelegte Zone desselben Namens (paarweise Konflikte)
 *   SA  Berechtigung und Informationsschutz: Rollen, Entzug, deaktivierte Konten, abweichende Datenbankrolle, gelöschte
 *       Zone, exakte Schlüssel je Rolle, Suchtest, versiegelter Laufverweis
 *   SO  Einzel- und Übersichtsauswertung bei identischem Lesestand (Fakten und Projektion)
 *   SC  Lesekonsistenz: nebenläufige Änderungen während der Lesesicht unsichtbar, ohne Lock-Wait; danach keine
 *       Transaktion und keine Sperre (R6: Abstand zu INNODB_*-Abfragen)
 *   SR  gebündelte Store-Methoden: gleich den Einzelzonenmethoden, Berechtigung je Anweisung, keine Vermischung der
 *       aktuellen Zone mit historischen Beobachtungen
 *   SK  Blockgrenze RUN_CHUNK: vollständige Verarbeitung bei 1000/1001/2001 Läufen, blockweise J5, Anweisungen je Block
 *   SP  Bündelung: gemessene Zahl der SQL-Anweisungen (Questions) bei wachsender Zahl von Zonen, Zielen und Versuchen,
 *       Laufzeit, Speicher
 *
 *   php h3c2_test.php <App-Verzeichnis> <RR|RC>
 */

require_once __DIR__ . '/h2b_lib.php';

H2b::init($argv[1] ?? '', $argv[2] ?? '', 'h3c2');
$app = H2b::$app;
define('BIND_BASE_DIR', sys_get_temp_dir() . '/dnsmgr-h3c2-bind');
foreach (['ActorAccess', 'history/HistoryRefSealer', 'history/HistoryTime', 'history/ReadSnapshot', 'history/ZoneSnapshotReader',
    'publish/FenceContext', 'publish/SerialNumber', 'publish/SerialReferenceStore', 'publish/ServerVerificationStore', 'publish/PublishLedger',
    'publish/PublishJournalReader', 'publish/PublishHistoryReadService', 'publish/ZoneSyncReadService', 'publish/ZoneSyncFacts',
    'publish/ZoneSyncEvaluator', 'publish/SyncViewPolicy'] as $f) {
    require_once "$app/web/inc/app/$f.php";
}
require_once "$app/web/inc/deploy/LegacyBindPublishBackend.php";
require_once "$app/web/inc/deploy/bind_file_generator.php";
require_once __DIR__ . '/as5_fake_agent.php';
if (!defined('PASSWORD_MIN_LENGTH')) {
    define('PASSWORD_MIN_LENGTH', 12);
}
$only = array_filter(explode(',', (string)getenv('H3C2_ONLY')));
$group = static fn (string $g): bool => $only === [] || in_array($g, $only, true);
echo 'H3c2 Synchronisationszustand (' . H2b::$iso . '), Datenbank ' . H2b::$db . "\n";

const IP1 = '192.0.2.1';
const IP2 = '192.0.2.2';
const IP3 = '192.0.2.3';
$admin = H2b::admin();
$zoneadmin = H2b::zoneadmin();
$KEY_A = HistoryRefSealer::generateKey();
$KEY_Z = HistoryRefSealer::generateKey();

/** Lesepfad einer Sitzung (eigener Schlüssel), optional mit Haken der Lesesicht */
$svc = static fn (PDO $p, string $key, ?Closure $hook = null): ZoneSyncReadService =>
    new ZoneSyncReadService($p, new ZoneAccess($p), new ActorAccess($p), new ReadSnapshot($p, $hook), new HistoryRefSealer($key));
$publisher = static fn (PDO $p, As5FakeAgent $a): PublishService => new PublishService($p, new LegacyBindPublishBackend($p, $a), null,
    new FenceContext(H2b::FENCE_DOMAIN));
$publishZone = static function (PDO $p, As5FakeAgent $a, int $zone) use ($publisher): ServiceResult {
    $p->exec("UPDATE zones SET changed = 1 WHERE id = $zone");
    return $publisher($p, $a)->publishZone($zone, 0);
};
$lastRun = static fn (PDO $p): int => (int)H2b::one($p, 'SELECT MAX(id) FROM publish_runs');
$attemptOf = static fn (PDO $p, int $run, int $zone): array => H2b::all($p, 'SELECT * FROM zone_publish_attempts WHERE run_id = ? AND zone_id = ?', [$run, $zone])[0] ?? [];
/** Monitoring-Beobachtung wie MonitoringService (Wasserstand W = höchste Lauf-ID, Speicherung unter dem Publish-Lock) */
$monitor = static function (PDO $p, int $zone, string $zoneName, int $sid, string $sname, array $obs) use ($lastRun): int {
    $w = $lastRun($p);
    $p->query("SELECT GET_LOCK('" . PublishLedger::MAIN_LOCK . "', 0)")->fetchColumn();
    try {
        (new ServerVerificationStore($p, null, new SerialReferenceStore($p)))->recordMonitoring($w, [['zoneId' => $zone, 'zoneName' => $zoneName,
            'serverId' => $sid, 'serverName' => $sname, 'obs' => $obs]]);
    } finally {
        $p->query("SELECT RELEASE_LOCK('" . PublishLedger::MAIN_LOCK . "')")->fetchColumn();
    }
    return $w;
};
/** Beobachtung aus dem Zustand des Ersatz-Agenten */
$obsOf = static function (As5FakeAgent $a, string $ip, string $zoneName): array {
    $f = $a->file["$ip|$zoneName"] ?? null;
    $s = $a->stickyServed["$ip|$zoneName"] ?? ($a->served["$ip|$zoneName"] ?? null);
    if ($f === null || $s === null) {
        return ['state' => 'absent', 'reason' => null, 'served' => null, 'fileSerial' => null, 'fileHash' => null];
    }
    return ['state' => $f['serial'] === $s ? 'verified' : 'serial_differs', 'reason' => null, 'served' => $s, 'fileSerial' => $f['serial'], 'fileHash' => $f['sha']];
};
/** Konflikt beim nächsten zone_sync: Datei mit gleicher Serial und anderem Inhalt (observe ⇒ would_reject, übernommen) */
$conflictOnce = static function (As5FakeAgent $a, string $ip, string $zoneName): void {
    $armed = true;
    $a->hook = static function (string $ep, ?string $to, array $payload) use (&$armed, $a, $ip, $zoneName): void {
        if (!$armed || $ep !== '/zones/zone_sync.php' || $to !== $ip || ($payload['zone_name'] ?? '') !== $zoneName) {
            return;
        }
        preg_match('/\n\s+(\d+)\s+; Serial\n/', (string)base64_decode((string)$payload['zone_data']), $m);
        $a->file["$ip|$zoneName"] = ['serial' => (int)$m[1], 'sha' => str_repeat('c', 64)];
        $a->served["$ip|$zoneName"] = (int)$m[1];
        $armed = false;
    };
};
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
/** Versiegelten Laufverweis öffnen und durch "run:<ID>" ersetzen; readAt neutralisieren (Vergleiche) */
$norm = static function (?array $v, Actor $actor, string $key): ?array {
    if ($v === null) {
        return null;
    }
    if (isset($v['published']['runRef'])) {
        $d = (new HistoryRefSealer($key))->open(PublishHistoryReadService::REF_RUN, $actor, $v['published']['runRef']);
        $v['published']['runRef'] = 'run:' . $d['i'];
    }
    $v['readAt'] = '-';
    return $v;
};
$topZ = ['zoneId', 'zoneName', 'deleted', 'state', 'reason', 'changed', 'bindDirty', 'published', 'targets', 'residues', 'readAt', 'timeBasis'];
$topA = ['zoneId', 'zoneName', 'deleted', 'state', 'reason', 'changed', 'bindDirty', 'rule', 'reasonInternal', 'published', 'targets', 'residues', 'readAt', 'timeBasis'];
$pubZ = ['revisionNo', 'contentHash', 'soaSerial', 'observedAt', 'runRef'];
$pubA = array_merge($pubZ, ['attemptId', 'runId', 'revisionBasis', 'renderHash', 'fileHash']);
$tgtZ = ['serverId', 'serverName', 'nameSource', 'state', 'reason', 'observedAt'];
$tgtA = array_merge($tgtZ, ['rule', 'reasonInternal', 'evidenceAttemptId', 'lastState', 'lastMethod', 'observationOrderKey', 'observationOrderBasis', 'fenceWouldReject']);
$rules = static fn (?array $v): array => $v === null ? [] : array_merge([$v['rule'] ?? '-', $v['state']], array_map(static fn (array $t): string => $t['serverId'] . ':' . ($t['rule'] ?? $t['state']), $v['targets']));

/* ================================================================ SI Kette über echte Schreibpfade */
if ($group('SI')) {
    T::section('SI Kette Faktenleser → Evaluator → Projektion');
    $p = H2b::reset(true);
    $a = new As5FakeAgent();
    $S = $svc($p, $KEY_A);
    $SZ = $svc($p, $KEY_Z);

    // SI01 legacy (Agent in off): nur L2 legacy, keine Beobachtung
    $publishZone($p, $a, 2);
    $b = $S->getZoneSync($admin, 2);
    T::ok($rules($b) === ['Z6', 'unknown', '1:T5'] && $b['reasonInternal'] === 'legacy_only' && $b['reason'] === 'verification_pending'
        && $b['published'] === null && $b['changed'] === 0, 'SI01', 'legacy: operativ veröffentlicht, aber T5 legacy_only ⇒ unknown, kein P (P nie aus operativem Ergebnis)');

    // SI02 observe: vollständiger AS5-Nachweis
    $a->modes = [IP1 => 'observe', IP2 => 'observe'];
    $r = $publishZone($p, $a, 1);
    $run = $lastRun($p);
    $att = $attemptOf($p, $run, 1);
    $vA = $S->getZoneSync($admin, 1);
    $vZ = $SZ->getZoneSync($zoneadmin, 1);
    $head = H2b::head($p, 1);
    $runRef = $vZ['published']['runRef'] ?? '';
    $detail = (new PublishHistoryReadService($p, new ZoneAccess($p), new ActorAccess($p), new HistoryRefSealer($KEY_Z)))->getPublishRun($zoneadmin, $runRef);
    T::ok($r->ok && $rules($vA) === ['Z9', 'synced', '1:T14', '2:T14'] && $vA['published']['attemptId'] === (int)$att['id']
        && $vA['published']['runId'] === $run && $vA['published']['revisionNo'] === $head[0] && $vA['published']['contentHash'] === $head[1]
        && $vA['published']['soaSerial'] === (int)$att['soa_serial'] && array_column($vA['targets'], 'evidenceAttemptId') === [(int)$att['id'], (int)$att['id']]
        && $vZ['state'] === 'synced' && $vZ['reason'] === null && strlen($runRef) === 395 && $detail !== null
        && array_column($detail['zones'], 'zoneName') === ['alpha.h2b.test'], 'SI02',
        'observe: intent, accept, gespiegelte conf_sync-Beobachtung ⇒ T14/Z9, P = Versuch des Laufs; Laufverweis öffnet die Publish History (zoneadmin)');
    T::ok(array_keys($vA) === $topA && array_keys($vZ) === $topZ && array_keys($vA['published']) === $pubA && array_keys($vZ['published']) === $pubZ
        && array_keys($vA['targets'][0]) === $tgtA && array_keys($vZ['targets'][0]) === $tgtZ, 'SI02b', 'exakte Schlüssel je Rolle (Abschnitt 5p)');

    // SI03 Monitoring-Beobachtung (last_method monitoring ≙ zone_verify, Ordnungsschlüssel = Wasserstand)
    foreach ([[1, 'ns1.h2b.test', IP1], [2, 'ns2.h2b.test', IP2]] as [$sid, $sn, $ip]) {
        $w = $monitor($p, 1, 'alpha.h2b.test', $sid, $sn, $obsOf($a, $ip, 'alpha.h2b.test'));
    }
    $vM = $S->getZoneSync($admin, 1);
    T::ok($rules($vM) === ['Z9', 'synced', '1:T14', '2:T14'] && array_column($vM['targets'], 'lastMethod') === ['monitoring', 'monitoring']
        && array_column($vM['targets'], 'observationOrderBasis') === ['monitoring_watermark', 'monitoring_watermark']
        && array_column($vM['targets'], 'observationOrderKey') === [$w, $w], 'SI03', 'Monitoring-Beobachtung: weiterhin synced; Ordnungsschlüssel als Monitoring-Wasserstand gekennzeichnet');

    // SI04 enforce: Ablehnung stale_serial auf Server 1 (fremde Datei mit höherer Serial), Server 2 übernimmt
    $a->modes[IP1] = 'enforce';
    $a->file[IP1 . '|alpha.h2b.test'] = ['serial' => 4000000000, 'sha' => str_repeat('b', 64)];
    $a->served[IP1 . '|alpha.h2b.test'] = 4000000000;
    $publishZone($p, $a, 1);
    $run4 = $lastRun($p);
    $f4 = $S->getZoneSyncFacts($admin, 1);
    $v4 = $S->getZoneSync($admin, 1);
    $rej = array_values(array_filter($f4->conflicts, static fn (array $c): bool => $c['runKey'] === $run4));
    T::ok($rules($v4) === ['Z7', 'partial', '1:T13', '2:T14'] && ($rej[0]['decision'] ?? '') === 'reject' && ($rej[0]['code'] ?? '') === 'stale_serial',
        'SI04', 'enforce reject (stale_serial): kein T13c; Server 1 liefert fremde Datei (T13 differs), Server 2 T14 ⇒ Z7 partial');
    unset($a->file[IP1 . '|alpha.h2b.test'], $a->served[IP1 . '|alpha.h2b.test']);
    $a->modes[IP1] = 'observe';
    $publishZone($p, $a, 1);
    T::eq(['Z9', 'synced', '1:T14', '2:T14'], $rules($S->getZoneSync($admin, 1)), 'SI04b', 'nach Bereinigung und erneutem Publish wieder synced');

    // SI05 observe: Serial-Konflikt (gleiche Serial, anderer Inhalt) auf Server 1 ⇒ T13c; Auflösung durch neueren Versuch
    $conflictOnce($a, IP1, 'alpha.h2b.test');
    $publishZone($p, $a, 1);
    $run5 = $lastRun($p);
    $att5 = (int)$attemptOf($p, $run5, 1)['id'];
    $f5 = $S->getZoneSyncFacts($admin, 1);
    $v5 = $S->getZoneSync($admin, 1);
    $c5 = array_values(array_filter($f5->conflicts, static fn (array $c): bool => $c['runKey'] === $run5))[0] ?? [];
    T::ok($rules($v5) === ['Z6', 'unknown', '1:T13c', '2:T14'] && $v5['reasonInternal'] === 'serial_decision_conflict'
        && $v5['targets'][0]['evidenceAttemptId'] === $att5 && ($c5['decision'] ?? '') === 'would_reject' && ($c5['code'] ?? '') === 'serial_conflict'
        && ($c5['newSerialKnown'] ?? false) === true && $v5['published'] === null, 'SI05',
        'observe would_reject/serial_conflict trotz erfolgreicher Verifikation ⇒ T13c, Zone unknown, kein P (D1)');
    $a->hook = null;
    $publishZone($p, $a, 1);
    T::eq(['Z9', 'synced', '1:T14', '2:T14'], $rules($S->getZoneSync($admin, 1)), 'SI05b', 'KR1–KR4: späterer gebundener accept mit neuerer Serial, verifiziert ⇒ Konflikt aufgelöst, synced');

    // SI06 J5: laufender Lauf (lebendig) und unterbrochener Lauf
    $pR = H2b::pdo();
    $SR = $svc($pR, $KEY_A);
    $during = null;
    $a->hook = static function (string $ep, ?string $ip) use (&$during, $SR, $admin): void {
        if ($during === null && $ep === '/zones/zone_sync.php' && $ip === IP1) {
            $during = $SR->getZoneSync($admin, 1);
        }
    };
    $publishZone($p, $a, 1);
    $a->hook = null;
    $run6 = $lastRun($p);
    $row6 = H2b::all($p, 'SELECT finished_at, result FROM publish_runs WHERE id = ?', [$run6])[0];
    $p->prepare("UPDATE publish_runs SET status = 'running', finished_at = NULL, result = NULL WHERE id = ?")->execute([$run6]);
    $dead = $S->getZoneSync($admin, 1);
    $p->prepare("UPDATE publish_runs SET status = 'finished', finished_at = ?, result = ? WHERE id = ?")->execute([$row6['finished_at'], $row6['result'], $run6]);
    T::ok(($during['rule'] ?? '') === 'Z1' && $during['reasonInternal'] === 'publish_in_progress' && $during['reason'] === 'publication_running'
        && array_column($during['targets'], 'reasonInternal') === ['publish_in_progress', 'publish_in_progress']
        && $dead['rule'] === 'Z1' && $dead['reasonInternal'] === 'publish_interrupted' && array_column($dead['targets'], 'rule') === ['T1', 'T1']
        && $S->getZoneSync($admin, 1)['state'] === 'synced', 'SI06',
        'J5: während des Laufs (Laufsperre und Publish-Lock gehalten) publish_in_progress; Lauf running ohne Sperren ⇒ publish_interrupted (T1/Z1)');
    $pR = null;

    // SI07 gelöschte und neu angelegte Zone desselben Namens: Konflikte paarweise (Name × Server) über Zonen-IDs
    $p->exec('INSERT INTO user_zones (user_id, zone_id) VALUES (22, 6)');
    $a->modes[IP2] = 'observe';
    $conflictOnce($a, IP2, 'delta.h2b.test');
    $publishZone($p, $a, 6);
    $a->hook = null;
    $run7 = $lastRun($p);
    $att6 = (int)$attemptOf($p, $run7, 6)['id'];
    $v6 = $S->getZoneSync($admin, 6);
    $okDel = H2b::zones($p)->deleteZone($admin, 6)->ok;
    $gone = [$S->getZoneSync($admin, 6), $SZ->getZoneSync($zoneadmin, 6)];
    $okNew = H2b::zones($p)->createZone($admin, H2b::newZone('delta.h2b.test', [2], 2))->ok;
    $z7 = (int)H2b::one($p, "SELECT id FROM zones WHERE name = 'delta.h2b.test'");
    $p->prepare('INSERT INTO user_zones (user_id, zone_id) VALUES (22, ?)')->execute([$z7]);
    $vNew = $S->getZoneSync($admin, $z7);
    $publishZone($p, $a, $z7);
    $f7 = $S->getZoneSyncFacts($admin, $z7);
    $vRes = $S->getZoneSync($admin, $z7);
    $vResZ = $SZ->getZoneSync($zoneadmin, $z7);
    $old = array_values(array_filter($f7->conflicts, static fn (array $c): bool => $c['zoneId'] === 6))[0] ?? [];
    T::ok($rules($v6) === ['Z6', 'unknown', '2:T13c'] && $okDel && ($gone[0]['rule'] ?? null) === null && ($gone[0]['state'] ?? '') === 'deleted'
        && $gone[1] === null && $okNew && $z7 > 6 && $rules($vNew) === ['Z4', 'unverified', '2:T2']
        && ($old['sameZone'] ?? true) === false && ($old['decision'] ?? '') === 'would_reject' && $rules($vRes) === ['Z9', 'synced', '2:T14'],
        'SI07', 'gelöschte Zone: admin deleted, zoneadmin null; neue Zone gleichen Namens: Z4, nach Publish Konflikt der früheren Zone nach KR aufgelöst');
    // nachträglich verschärfter Konfliktwert der früheren Zone (Testzeile): Auflösung entfällt ⇒ T13c für die neue Zone
    $p->prepare("UPDATE zone_serial_references SET served_serial = ?, file_serial = ? WHERE id = ?")
        ->execute([(int)$attemptOf($p, $lastRun($p), $z7)['soa_serial'] + 1, (int)$attemptOf($p, $lastRun($p), $z7)['soa_serial'] + 1, (int)$old['refId']]);
    $vBack = $S->getZoneSync($admin, $z7);
    $zText = json_encode([$vResZ, $SZ->getZoneSync($zoneadmin, $z7), $SZ->listZoneSyncOverview($zoneadmin)]);
    T::eq(['Z6', 'unknown', '2:T13c'], $rules($vBack), 'SI07b', 'Konflikt der früheren Zonen-ID wirkt paarweise auf die neue Zone (KR2 verletzt ⇒ T13c)');
    T::ok(!str_contains($zText, '"zoneId":6') && !str_contains($zText, 'delta.h2b.test","deleted":true')
        && !preg_match('/"(runId|attemptId|rule|reasonInternal|evidenceAttemptId|observationOrderKey)"/', $zText), 'SI07c',
        'zoneadmin ohne frühere Zonen-ID, Versuchs- oder Lauf-IDs, Regeln und interne Gründe');
}

/* ================================================================ SA Berechtigung und Informationsschutz */
if ($group('SA')) {
    T::section('SA Berechtigung und Informationsschutz');
    $p = H2b::reset(true);
    $a = new As5FakeAgent();
    $publishZone($p, $a, 2);
    $a->modes = [IP1 => 'observe', IP2 => 'observe'];
    $publishZone($p, $a, 1);
    $publishZone($p, $a, 6);
    H2b::zones($p)->deleteZone($admin, 6);
    $S = $svc($p, $KEY_A);
    $SZ = $svc($p, $KEY_Z);
    $ovA = $S->listZoneSyncOverview($admin);
    $ovZ = $SZ->listZoneSyncOverview($zoneadmin);
    T::ok(array_column($ovA['items'], 'zoneId') === [3, 1, 2, 4] && array_column($ovZ['items'], 'zoneId') === [1]
        && array_keys($ovA) === ['readAt', 'timeBasis', 'items'] && $ovA['timeBasis'] === HistoryTime::basis(), 'SA01',
        'Übersicht: admin alle bestehenden Zonen (Name, ID), zoneadmin nur zugewiesene; gelöschte Zone nicht in der Übersicht');
    T::ok($SZ->getZoneSync($zoneadmin, 2) === null && $SZ->getZoneSync($zoneadmin, 999) === null && $SZ->getZoneSync($zoneadmin, 6) === null
        && ($S->getZoneSync($admin, 6)['state'] ?? '') === 'deleted' && array_keys($S->getZoneSync($admin, 6))
        === ['zoneId', 'zoneName', 'deleted', 'deletedAt', 'state', 'reason', 'readAt', 'timeBasis'], 'SA02',
        'fremde, nicht vorhandene und gelöschte Zone ⇒ null für zoneadmin; gelöscht nur admin (Z0, feste Schlüssel)');
    $fake = new Actor(22, 'h2b_zoneadmin', 'admin', '192.0.2.99');
    $fakeZ = new Actor(21, 'h2b_admin', 'zoneadmin', '192.0.2.99');
    $dyn = new Actor(24, 'h2b_dyn', 'dyndns', '192.0.2.99');
    $ghost = new Actor(99, 'h2b_unbekannt', 'admin', '192.0.2.99');
    $ghostZ = new Actor(98, 'h2b_unbekannt_z', 'zoneadmin', '192.0.2.99');
    // Rückgabevertrag (Review PR #116, R1): null für deaktiviertes, nicht vorhandenes Konto, abweichende DB-Rolle und nicht
    // zugelassene Rolle – Einzel- und Übersichtspfad
    T::eq(['inactive' => [null, null], 'fakeAdmin' => [null, null], 'fakeZoneadmin' => [null, null], 'ghost' => [null, null], 'ghostZ' => [null, null],
        'dyndns' => [null, null]], [
        'inactive' => [$S->getZoneSync(H2b::inactive(), 1), $S->listZoneSyncOverview(H2b::inactive())],
        'fakeAdmin' => [$S->getZoneSync($fake, 1), $S->listZoneSyncOverview($fake)],
        'fakeZoneadmin' => [$S->getZoneSync($fakeZ, 1), $S->listZoneSyncOverview($fakeZ)],
        'ghost' => [$S->getZoneSync($ghost, 1), $S->listZoneSyncOverview($ghost)],
        'ghostZ' => [$S->getZoneSync($ghostZ, 1), $S->listZoneSyncOverview($ghostZ)],
        'dyndns' => [$S->getZoneSync($dyn, 1), $S->listZoneSyncOverview($dyn)]], 'SA03',
        'deaktiviertes Konto, abweichende Datenbankrolle (beide Richtungen), nicht vorhandenes Konto und nicht zugelassene Rolle ⇒ null (Einzel und Übersicht)');
    $p->exec('DELETE FROM user_zones WHERE user_id = 22');
    $revoked = [$SZ->getZoneSync($zoneadmin, 1), $SZ->listZoneSyncOverview($zoneadmin)];
    $p->exec('INSERT INTO user_zones (user_id, zone_id) VALUES (22, 1)');
    $p->exec('UPDATE users SET active = 0 WHERE id = 22');
    $inactiveZ = [$SZ->getZoneSync($zoneadmin, 1), $SZ->listZoneSyncOverview($zoneadmin)];
    $p->exec('UPDATE users SET active = 1 WHERE id = 22');
    T::ok($revoked[0] === null && is_array($revoked[1]) && $revoked[1]['items'] === [] && array_keys($revoked[1]) === ['readAt', 'timeBasis', 'items']
        && $inactiveZ === [null, null] && $SZ->getZoneSync($zoneadmin, 1) !== null && count($SZ->listZoneSyncOverview($zoneadmin)['items']) === 1, 'SA04',
        'Entzug: aktiver zoneadmin ohne Zuweisung ⇒ reguläre leere Übersicht; Deaktivierung ⇒ null; beides ab dem nächsten Lesevorgang');
    T::throws(LogicException::class, fn () => (new ZoneSyncReadService($p, new ZoneAccess($p), new ActorAccess($p)))->getZoneSync($admin, 1), 'SA05',
        'ohne Sitzungsschlüssel kein Zustandspfad (versiegelte Verweise fail-closed)');
    T::throws(InvalidArgumentException::class, fn () => $S->getZoneSync($admin, 0), 'SA05b', 'ungültige Zonen-ID abgewiesen');
    $outZ = [$SZ->getZoneSync($zoneadmin, 1), $ovZ];
    $forbidden = ['runId', 'attemptId', 'evidenceAttemptId', 'rule', 'reasonInternal', 'lastState', 'lastMethod', 'observationOrderKey',
        'observationOrderBasis', 'fenceWouldReject', 'renderHash', 'fileHash', 'revisionBasis', 'conflicts', 'referenceGaps', 'serialRefs'];
    $text = json_encode($outZ, JSON_UNESCAPED_SLASHES);
    $hits = array_values(array_filter(['beta.h2b.test', 'delta.h2b.test', 'gamma.h2b.test', 'H2BTOKEN', '$2y$', 'h2b_dynkonto'], static fn (string $n): bool => str_contains($text, $n)));
    T::ok(array_values(array_intersect($keysOf($outZ), $forbidden)) === [] && $hits === []
        && strlen($ovZ['items'][0]['published']['runRef'] ?? '') === 395, 'SA06',
        'zoneadmin: keine IDs, Regeln, internen Gründe, Rohwerte, fremden Zonen oder Geheimnisse; Laufverweis versiegelt mit fester Länge');
    $refZ = $ovZ['items'][0]['published']['runRef'];
    T::throws(InvalidArgumentException::class, fn () => (new HistoryRefSealer($KEY_A))->open(PublishHistoryReadService::REF_RUN, $zoneadmin, $refZ), 'SA07',
        'Laufverweis an die Sitzung gebunden (fremder Schlüssel abgewiesen)');
    T::throws(InvalidArgumentException::class, fn () => (new HistoryRefSealer($KEY_Z))->open(PublishHistoryReadService::REF_RUN, $admin, $refZ), 'SA07b',
        'Laufverweis an den Akteur gebunden');
}

/* ================================================================ SO Einzel- und Übersichtsauswertung */
if ($group('SO')) {
    T::section('SO Einzel- und Übersichtsauswertung bei identischem Lesestand');
    $p = H2b::reset(true);
    $a = new As5FakeAgent();
    $p->exec('UPDATE zones SET changed = 1');
    $publisher($p, $a)->publishAll($admin);   // legacy, mit Cleanup (Cleanup-Zuordnung je Zone mit eigener Grenze)
    $publishZone($p, $a, 2);
    $a->modes = [IP1 => 'observe', IP2 => 'observe'];
    $publishZone($p, $a, 1);
    $conflictOnce($a, IP2, 'delta.h2b.test');
    $publishZone($p, $a, 6);
    $a->hook = null;
    $p->exec("INSERT INTO records (zone_id, name, type, content, ttl) VALUES (4, 'drift', 'TXT', '\"d\"', 3600)");   // Drift (Z3)
    $S = $svc($p, $KEY_A);
    // Fakten: gebündelter Leser für alle Zonen und je Zone in DERSELBEN Lesesicht
    $acc = (new ZoneAccess($p))->readableZoneCondition($admin, 'z.id');
    $acc = ['sql' => $acc['sql'], 'params' => array_values(array_map('intval', $acc['params']))];
    $cmp = (new ReadSnapshot($p))->run(function (ReadSnapshot $s) use ($S, $acc): array {
        $read = fn (?int $z): array => (fn () => $this->readFacts($acc, $z, '2026-12-07 12:00:00.000000', $s))->call($S);
        $all = $read(null);
        $diff = [];
        foreach ($all as $id => $f) {
            if (($read($id)[$id] ?? null)?->toArray() !== $f->toArray()) {
                $diff[] = $id;
            }
        }
        return ['zones' => array_keys($all), 'diff' => $diff];
    });
    T::ok($cmp['zones'] === [1, 2, 3, 4, 6] && $cmp['diff'] === [], 'SO01', 'gebündelte Fakten aller Zonen = Fakten je Zone im selben Lesestand');
    foreach ([[$admin, $KEY_A, 'SO02'], [$zoneadmin, $KEY_Z, 'SO03']] as [$actor, $key, $id]) {
        $svcX = $svc($p, $key);
        $ov = $svcX->listZoneSyncOverview($actor);
        $diff = [];
        foreach ($ov['items'] as $item) {
            if ($norm($item, $actor, $key) !== $norm($svcX->getZoneSync($actor, $item['zoneId']), $actor, $key)) {
                $diff[] = $item['zoneId'];
            }
        }
        T::ok($ov['items'] !== [] && $diff === [], $id, ($actor->isAdmin() ? 'admin' : 'zoneadmin') . ': Übersichtseintrag = getZoneSync je Zone (gleiche Auswertung und Projektion)');
    }
    $byZone = [];
    foreach ($S->listZoneSyncOverview($admin)['items'] as $i) {
        $byZone[$i['zoneId']] = $rules($i);
    }
    T::eq([3 => ['Z6', 'unknown', '1:T5'], 1 => ['Z9', 'synced', '1:T14', '2:T14'], 2 => ['Z6', 'unknown', '1:T5'], 6 => ['Z6', 'unknown', '2:T13c'],
        4 => ['Z3', 'unknown', '1:T5']], $byZone, 'SO04', 'Übersicht mit gemischten Zuständen (legacy, synced, Drift, Konflikt)');
    T::ok(count(H2b::all($p, 'SELECT run_id FROM publish_cleanup_results')) > 0, 'SO05', 'Szenario enthält Cleanup-Ergebnisse (Zuordnung je Zone geprüft in SO01)');
}

/* ================================================================ SC Lesekonsistenz */
if ($group('SC')) {
    T::section('SC Lesekonsistenz');
    $p = H2b::reset(true);
    $a = new As5FakeAgent();
    $a->modes = [IP1 => 'observe', IP2 => 'observe'];
    $publishZone($p, $a, 1);
    $S = $svc($p, $KEY_A);
    $p2 = H2b::pdo();
    $before = $norm($S->getZoneSync($admin, 1), $admin, $KEY_A);
    $waits = [];
    $hook = static function (string $phase) use ($p2, $a, $publishZone, $monitor, &$waits): void {
        if ($phase === 'attempts') {
            $publishZone($p2, $a, 1);   // vollständiger Publish-Lauf auf einer zweiten Verbindung während der Lesesicht
            $waits[] = H2b::lockWaits($p2);
        } elseif ($phase === 'verification') {
            $monitor($p2, 1, 'alpha.h2b.test', 1, 'ns1.h2b.test', ['state' => 'absent', 'reason' => null, 'served' => null, 'fileSerial' => null, 'fileHash' => null]);
        } elseif ($phase === 'serial_refs') {
            (new SerialReferenceStore($p2))->recordLoss((int)H2b::one($p2, 'SELECT MAX(id) FROM publish_runs'), null, 1, 'alpha.h2b.test', 2, 'ns2.h2b.test', 'h3c2_test');
        }
    };
    $H = $svc($p, $KEY_A, $hook);
    $mid = $norm($H->getZoneSync($admin, 1), $admin, $KEY_A);
    $after = $S->getZoneSync($admin, 1);
    $beforeOv = array_map(static fn (array $i) => $norm($i, $admin, $KEY_A), $S->listZoneSyncOverview($admin)['items']);
    $H2 = $svc($p, $KEY_A, $hook);
    $midOv = array_map(static fn (array $i) => $norm($i, $admin, $KEY_A), $H2->listZoneSyncOverview($admin)['items']);
    $mon = H2b::pdo();
    usleep(250000);   // R6: Zwischenspeicher der INNODB_*-Tabellen (≤ 0,1 s) nach der Abfrage im Haken
    $openExt = (int)H2b::one($mon, 'SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = ?', [(int)H2b::one($p, 'SELECT CONNECTION_ID()')]);
    T::eq(['mid' => true, 'ov' => true, 'after' => ['Z6', 'unknown', '1:T11', '2:T3'], 'waits' => [0, 0], 'inTrx' => 0, 'openSelf' => false, 'openExt' => 0],
        ['mid' => $mid === $before, 'ov' => $midOv === $beforeOv, 'after' => $rules($after), 'waits' => $waits,
        'inTrx' => (int)H2b::one($p, 'SELECT @@in_transaction'), 'openSelf' => H2b::hasOpenTrx($p), 'openExt' => $openExt], 'SC01',
        'nebenläufiger Publish, Monitoring und Verlustmarke während der Lesesicht unsichtbar (Einzel und Übersicht), ohne Lock-Wait; danach sichtbar; keine offene Transaktion');
    $p->exec('START TRANSACTION');
    T::throws(LogicException::class, fn () => $S->getZoneSync($admin, 1), 'SC02', 'Zustandspfad in offener Transaktion ⇒ LogicException');
    T::throws(LogicException::class, fn () => $S->listZoneSyncOverview($admin), 'SC02b', 'Übersicht in offener Transaktion ⇒ LogicException');
    $p->exec('ROLLBACK');
    T::throws(InvalidArgumentException::class, fn () => new ZoneSyncReadService($p, new ZoneAccess($p), new ActorAccess($p), new ReadSnapshot($p2), new HistoryRefSealer($KEY_A)),
        'SC03', 'Lesesicht einer anderen Verbindung abgewiesen');
    T::throws(LogicException::class, fn () => (new ZoneSnapshotReader($p))->readManyInSnapshot((new ZoneAccess($p))->readableZoneCondition($admin, 'z.id'), null, new ReadSnapshot($p)),
        'SC04', 'readManyInSnapshot ohne aktive Lesesicht ⇒ LogicException');
    $p2 = null;
    $mon = null;
}

/* ================================================================ SR gekapselte gebündelte Leser */
if ($group('SR')) {
    T::section('SR gebündelte Lesemethoden der Stores');
    $p = H2b::reset(true);
    $a = new As5FakeAgent();
    $a->modes = [IP1 => 'observe', IP2 => 'observe'];
    $publishZone($p, $a, 1);
    $publishZone($p, $a, 2);
    $publishZone($p, $a, 6);
    H2b::zones($p)->deleteZone($admin, 6);
    $srv = H2b::all($p, 'SELECT * FROM servers WHERE id = 2')[0];
    $in = static fn (bool $on) => new ServerInput((string)$srv['name'], (string)$srv['dns_ip4'], (string)($srv['dns_ip6'] ?? ''), (string)$srv['api_ip'], '', false, $on);
    $react = [H2b::servers($p)->updateServer($admin, 2, $in(false))->ok, H2b::servers($p)->updateServer($admin, 2, $in(true))->ok];
    H2b::zones($p)->createZone($admin, H2b::newZone('delta.h2b.test', [2], 2));
    $z7 = (int)H2b::one($p, "SELECT id FROM zones WHERE name = 'delta.h2b.test'");
    $publishZone($p, $a, $z7);
    T::eq([true, true], $react, 'SR00', 'Szenario: Server 2 deaktiviert und reaktiviert (Audit-Ereignis), Zone delta gelöscht und neu angelegt');
    $accA = (new ZoneAccess($p))->readableZoneCondition($admin, 'z.id');
    $accZ = (new ZoneAccess($p))->readableZoneCondition($zoneadmin, 'z.id');
    $accA['params'] = array_values(array_map('intval', $accA['params']));
    $accZ['params'] = array_values(array_map('intval', $accZ['params']));
    $zones = array_map('intval', array_column(H2b::all($p, 'SELECT id FROM zones ORDER BY id'), 'id'));
    $zsv = new ServerVerificationStore($p);
    $st = new SerialReferenceStore($p);
    $jr = new PublishJournalReader($p);
    $strip = static fn (array $rows): array => array_map(static function (array $r): array {
        unset($r['current_zone_id']);
        return $r;
    }, $rows);
    $per = static fn (callable $one): array => array_merge(...array_map($one, $zones));
    $byZone = static function (array $rows): array {
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['current_zone_id'];
            unset($r['current_zone_id']);
            $out[$id][] = $r;
        }
        return $out;
    };
    T::ok($zsv->readForZones($accA) === $per(fn (int $z): array => $zsv->readForZone($z, $accA))
        && $zsv->readForZones($accA, 1) === $zsv->readForZone(1, $accA), 'SR01', 'readForZones = readForZone je Zone (alle bzw. eine Zone)');
    $hist = $zsv->readHistoricForNames($accA);
    T::ok($hist !== [] && array_filter($hist, static fn (array $r): bool => (int)$r['zone_id'] === (int)$r['current_zone_id']) === []
        && $byZone($hist) === array_filter(array_combine($zones, array_map(fn (int $z): array => $zsv->readHistoricForName($z, $accA), $zones))),
        'SR02', 'readHistoricForNames = readHistoricForName je Zone; nie die aktuelle Zone selbst (R2)');
    T::ok($byZone($st->syncRowsForZones($accA)) === array_filter(array_combine($zones, array_map(fn (int $z): array => $st->syncRowsForZone($z, $accA), $zones))),
        'SR03', 'syncRowsForZones = syncRowsForZone je Zone (auch frühere Zonen-IDs desselben Namens)');
    $re = $jr->reactivationsForZones($accA);
    T::eq(array_filter(array_combine($zones, array_map(fn (int $z): array => $jr->reactivationsForZone($z, $accA), $zones))), $re,
        'SR04', 'reactivationsForZones = reactivationsForZone je Zone');
    T::ok($re !== [], 'SR04b', 'Szenario enthält Reaktivierungen');
    $snap = (new ReadSnapshot($p))->run(function (ReadSnapshot $s) use ($p, $accA, $accZ, $zones): array {
        $r = new ZoneSnapshotReader($p);
        $many = array_map(static fn (ZoneStateSnapshot $x): string => $x->contentHash(), $r->readManyInSnapshot($accA, null, $s));
        $one = [];
        foreach ($zones as $z) {
            $one[$z] = $r->readInSnapshot($z, $accA, $s)?->contentHash();
        }
        return [$many, $one, array_keys($r->readManyInSnapshot($accZ, null, $s)), array_keys($r->readManyInSnapshot($accZ, 2, $s))];
    });
    T::ok($snap[0] === $snap[1] && $snap[2] === [1] && $snap[3] === [], 'SR05', 'readManyInSnapshot = readInSnapshot je Zone; zoneadmin nur berechtigte Zone');
    T::eq(['zsv' => [1], 'hist' => [], 'refs' => [1], 'react' => [1], 'zsv2' => [], 'refs7' => [], 'hist7' => [], 'inactive' => []], [
        'zsv' => array_values(array_unique(array_map('intval', array_column($zsv->readForZones($accZ), 'zone_id')))), 'hist' => $zsv->readHistoricForNames($accZ),
        'refs' => array_values(array_unique(array_map('intval', array_column($st->syncRowsForZones($accZ), 'current_zone_id')))),
        'react' => array_keys($jr->reactivationsForZones($accZ)), 'zsv2' => $zsv->readForZones($accZ, 2), 'refs7' => $st->syncRowsForZones($accZ, $z7),
        'hist7' => $zsv->readHistoricForNames($accZ, $z7), 'inactive' => $zsv->readForZones((new ZoneAccess($p))->readableZoneCondition(H2b::inactive(), 'z.id'))],
        'SR06', 'Berechtigung in derselben Anweisung: zoneadmin nur Zeilen der zugewiesenen Zone (auch keine früheren Zonen-IDs fremder Zonen); deaktiviertes Konto nichts');
    T::throws(InvalidArgumentException::class, fn () => $st->syncRowsForZones(['sql' => '1', 'params' => ['x']]), 'SR07', 'ungültige Berechtigungsbedingung abgewiesen');
    T::ok(array_keys($st->syncRowsForZones($accA)[0] ?? []) === array_merge(['current_zone_id'], SerialReferenceStore::SYNC_COLUMNS)
        && array_keys($zsv->readForZones($accA)[0] ?? []) === ServerVerificationStore::SYNC_COLUMNS
        && array_keys($hist[0] ?? []) === array_merge(['current_zone_id'], ServerVerificationStore::SYNC_COLUMNS), 'SR08', 'feste Spalten der gebündelten Lesemethoden');
}

/* ================================================================ SK Blockgrenze RUN_CHUNK und J5 */
if ($group('SK')) {
    T::section('SK Blockgrenze RUN_CHUNK = ' . ZoneSyncReadService::RUN_CHUNK . ' (Lauf-IDs und J5)');
    $questions = static fn (PDO $p): int => (int)$p->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
    $rowsSK = [];
    foreach ([1000, 1001, 2001] as $n) {
        $p = H2b::reset(true);
        // isolierter Aufbau (Testzeilen): n Läufe im Zustand running ohne Sperren (J5: nicht lebendig) mit je einem
        // Cleanup-Ergebnis auf Server 1; Zone alpha (Server 1, 2) hat keine Beobachtung ⇒ Grenze 0 ⇒ alle n Läufe referenziert
        $vals = [];
        for ($i = 1; $i <= $n; $i++) {
            $vals[] = sprintf("('all', NULL, 0, 0, 0, 'system', 'cli', '00000000-0000-4000-8000-%012d', 'running')", $i);
        }
        foreach (array_chunk($vals, 500) as $chunk) {
            $p->exec('INSERT INTO publish_runs (kind, requested_zone_id, full_rebuild, connection_id, history_watermark, actor_type, channel, correlation_id, status) VALUES '
                . implode(', ', $chunk));
        }
        $p->exec("INSERT INTO publish_cleanup_results (run_id, server_id, server_name, status, finished_at, removed_conf_count, removed_zone_file_count)"
            . " SELECT id, 1, 'ns1.h2b.test', 'ok', NOW(6), 0, 0 FROM publish_runs");
        $runIds = array_map('intval', array_column(H2b::all($p, 'SELECT id FROM publish_runs ORDER BY id'), 'id'));
        $S = $svc($p, $KEY_A);
        $f = $S->getZoneSyncFacts($admin, 1);
        $q0 = $questions($p);
        $ov = $S->listZoneSyncOverview($admin);
        $nOv = $questions($p) - $q0 - 1;
        $q0 = $questions($p);
        $one = $S->getZoneSync($admin, 1);
        $nOne = $questions($p) - $q0 - 1;
        $item = array_values(array_filter($ov['items'], static fn (array $i): bool => $i['zoneId'] === 1))[0] ?? null;
        $rowsSK[$n] = ['runs' => array_keys($f->runs) === $runIds, 'alive' => array_values(array_unique(array_column($f->runs, 'alive'))) === [false],
            'cleanup' => count($f->cleanup) === $n && array_values(array_unique(array_column($f->cleanup, 'serverId'))) === [1],
            'equal' => $norm($item, $admin, $KEY_A) === $norm($one, $admin, $KEY_A), 'rules' => $rules($one), 'ov' => $nOv, 'one' => $nOne];
        printf("       info Läufe=%d | Übersicht %d Anw. | Einzel %d Anw.\n", $n, $nOv, $nOne);
    }
    T::eq(array_fill_keys([1000, 1001, 2001], true), array_map(static fn (array $r): bool => $r['runs'] && $r['alive'] && $r['cleanup'] && $r['equal'], $rowsSK),
        'SK01', 'vollständige Verarbeitung bei 1000, 1001 und 2001 Läufen: alle Läufe in den Fakten, J5 je Lauf, Cleanup-Zuordnung zur Zone, Übersicht = Einzel');
    T::eq([1000 => ['Z4', 'unverified', '1:T2', '2:T2'], 1001 => ['Z4', 'unverified', '1:T2', '2:T2'], 2001 => ['Z4', 'unverified', '1:T2', '2:T2']],
        array_map(static fn (array $r): array => $r['rules'], $rowsSK), 'SK02', 'unveränderte Auswertung über die Blockgrenze hinweg');
    // je weiterer Block: eine Laufanweisung und eine J5-Abfrage (Status und Sperren: zwei Anweisungen)
    T::eq([3, 3, 3, 3], [$rowsSK[1001]['ov'] - $rowsSK[1000]['ov'], $rowsSK[2001]['ov'] - $rowsSK[1001]['ov'], $rowsSK[1001]['one'] - $rowsSK[1000]['one'],
        $rowsSK[2001]['one'] - $rowsSK[1001]['one']], 'SK03', 'Anweisungen wachsen nur blockweise mit der Zahl der Läufe (je 1000: +1 Lauf-, +2 J5-Anweisungen), nie je Zone');
}

/* ================================================================ SP Bündelung und Abfragekomplexität */
if ($group('SP')) {
    T::section('SP gebündelte Übersicht: gemessene Anweisungen, Laufzeit, Speicher');
    $questions = static fn (PDO $p): int => (int)$p->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
    $measure = static function (PDO $p, callable $fn) use ($questions): array {
        memory_reset_peak_usage();
        $m0 = memory_get_usage();
        $q0 = $questions($p);
        $t0 = hrtime(true);
        $r = $fn();
        $ms = (hrtime(true) - $t0) / 1e6;
        $n = $questions($p) - $q0 - 1;
        return ['n' => $n, 'ms' => round($ms, 1), 'kb' => (int)round((memory_get_peak_usage() - $m0) / 1024), 'r' => $r];
    };
    $rows = [];
    $setup = static function (int $zones, array $servers, int $runs) use ($admin, $publisher): PDO {
        $p = H2b::reset(true);
        $p->exec("INSERT INTO servers (id, name, dns_ip4, dns_ip6, api_ip, api_token, is_local, active) VALUES"
            . " (3, 'ns3.h2b.test', '192.0.2.3', NULL, '192.0.2.3', 'H2BTOKEN-drei-0123456789abcdef0123456789', 0, 1)");
        for ($i = 1; $i <= $zones; $i++) {
            $r = H2b::zones($p)->createZone($admin, H2b::newZone(sprintf('pz%03d.h2b.test', $i), $servers, $servers[0]));
            if (!$r->ok) {
                throw new RuntimeException('Zone anlegen: ' . json_encode($r->messages));
            }
        }
        $p->exec("INSERT INTO user_zones (user_id, zone_id) SELECT 22, id FROM zones WHERE name LIKE 'pz%'");
        $a = new As5FakeAgent();
        $a->modes = [IP1 => 'observe', IP2 => 'observe', IP3 => 'observe'];
        for ($k = 0; $k < $runs; $k++) {
            $p->exec('UPDATE zones SET changed = 1');
            $publisher($p, $a)->publishAll($admin);
        }
        return $p;
    };
    $equal = true;
    foreach ([[5, [1], 1], [25, [1], 1], [100, [1], 1], [25, [1, 2, 3], 1], [25, [1], 3], [100, [1, 2, 3], 3]] as [$nz, $srv, $runs]) {
        $p = $setup($nz, $srv, $runs);
        $S = $svc($p, $KEY_A);
        $SZ = $svc($p, $KEY_Z);
        $ov = $measure($p, fn () => $S->listZoneSyncOverview($admin));
        $ovZ = $measure($p, fn () => $SZ->listZoneSyncOverview($zoneadmin));
        $zid = (int)H2b::one($p, "SELECT MIN(id) FROM zones WHERE name LIKE 'pz%'");
        $one = $measure($p, fn () => $S->getZoneSync($admin, $zid));
        $items = count($ov['r']['items']);
        $attempts = (int)H2b::one($p, 'SELECT COUNT(*) FROM zone_publish_attempts');
        $refs = (int)H2b::one($p, 'SELECT COUNT(*) FROM zone_serial_references');
        $item = array_values(array_filter($ov['r']['items'], static fn (array $i): bool => $i['zoneId'] === $zid))[0] ?? null;
        $equal = $equal && $norm($item, $admin, $KEY_A) === $norm($one['r'], $admin, $KEY_A);
        $rows[] = ['zones' => $items, 'targets' => count($srv), 'runs' => $runs, 'attempts' => $attempts, 'refs' => $refs,
            'overview' => $ov['n'], 'overviewZ' => $ovZ['n'], 'single' => $one['n'], 'ms' => $ov['ms'], 'kb' => $ov['kb'], 'msSingle' => $one['ms']];
        printf("       info zones=%d targets=%d runs=%d attempts=%d refs=%d | Übersicht admin %d Anw. (%.1f ms, %d KiB) zoneadmin %d Anw. | Einzel %d Anw. (%.1f ms)\n",
            $items, count($srv), $runs, $attempts, $refs, $ov['n'], $ov['ms'], $ov['kb'], $ovZ['n'], $one['n'], $one['ms']);
    }
    $counts = array_unique(array_merge(array_column($rows, 'overview'), array_column($rows, 'overviewZ')));
    $singles = array_unique(array_column($rows, 'single'));
    T::ok(count($counts) === 1 && count($singles) === 1 && $counts[array_key_first($counts)] <= 30 && $singles[array_key_first($singles)] <= 30,
        'SP01', 'konstante Zahl von SQL-Anweisungen (Übersicht ' . implode('/', $counts) . ', Einzel ' . implode('/', $singles)
        . ') unabhängig von Zonen (5–100), Zielen (1–3) und Versuchen (1–3 Läufe); kein N+1');
    T::ok($equal, 'SP02', 'Übersichtseintrag = Einzelauswertung je Messpunkt');
}

T::finish('h3c2');
