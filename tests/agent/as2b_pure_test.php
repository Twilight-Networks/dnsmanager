<?php
/**
 * Datei: tests/agent/as2b_pure_test.php
 * Zweck: Tests für AS2b ohne BIND (docs/ARCHITECTURE_HISTORY.md Abschnitt 5g).
 *   Rein (ohne Ein-/Ausgabe):
 *   B  Rundenfolge (50 ms, verdoppelt bis 500 ms)
 *   W  Fensterende min(Reload-Ende + 10 s, TW − 1 s)
 *   P  Polling-Steuerung mit simulierter Uhr (keine Runde nach dem Fensterende, keine Wartezeit darüber hinaus)
 *   DL Entscheidungsmatrix conf_sync (E121, R1–R3)
 *   DR Entscheidungsmatrix Cleanup (E92, E122, E124)
 *   F  Endergebnis nach R3/R4 (letzte vollständige Runde)
 *   N  Zonennamen aus dem Konfigurationsnachweis (E123)
 *   E  E128: Identität und verwalteter Pfad (E154 dnsIsManagedPathOf/dnsZoneConfigState mit Pfad, E156 Namen verwaister
 *      Dateien mit Großbuchstaben bzw. abschließendem Punkt, mehrdeutig und abweichend, E157 verwaltete Kontrollzone;
 *      Review: Eindeutigkeit über alle Klassen CH/HS, höchstens ein abschließender Punkt; Nachreview E159: nicht
 *      auflösbare file-Pfade ⇒ Referenzlage unbestimmt; E160–E164: Entfernungsnachweis verifyRemovalDecide mit
 *      vollständigem Vergleich ohne Maskierung, Sentinel-Zuordnung und Dateiidentität)
 *   Mit Ersatzprogrammen für dig, named-checkconf, named-checkzone und rndc (Linux, root; kein BIND, kein Netzwerk):
 *   C  Rundenspeicher der Kontrollzone (Wiederverwendung nur in derselben Runde und für denselben Nachweis)
 *   S  Abschnittsfrist (inc/proc.php)
 *   L  Abläufe verifyLoaded()/verifyRemoved() mit Antwortfolgen (kein Übertrag über Runden, R4, E122)
 *   BU Vorabnachweis im Cleanup: Eintrittsschwelle 20 s knapp unter-/oberhalb, maximaler Zeitverbrauch, Restzeit danach
 *   V  AS4b: verifyLoadedOnce() (eine Runde ohne Polling für zones/zone_verify) und served_serial bei still_served im Cleanup
 *   PT B-M1-1 (E166/E167, rein): vorübergehende Gründe der Vorher-Prüfung, Fensterende der Wiederholung
 *   PQ B-M1-1 (E165–E168): Vorher-Prüfung dnsPreTransferCheck() mit deterministischen Antwortfolgen (Ersatz-dig/-rndc,
 *      eigener Prozess mit gesteuerter Restzeit): Wiederholung, Abbruch bei eindeutiger Beobachtung bzw. Serial-
 *      Entscheidung, frischer Nachweis und eigene Kontrollabfrage je Runde, Frist und Reserve, unvollständige Runde
 *
 * Aufruf (root, Test-VM): php tests/agent/as2b_pure_test.php [<Checkout>] [<Gruppen, z. B. BWPDLDRFNCSLVBU>]
 * Exit-Code 0 nur ohne Fehlschlag.
 */

$root = $argv[1] ?? dirname(__DIR__, 2);
$only = $argv[2] ?? null;
if (!function_exists('safeZoneName')) {
    // wie agent/inc/bind_utils.php (dort mit Konfigurationsabhängigkeit beim Einbinden)
    function safeZoneName(string $name): string {
        return preg_replace('/[^a-zA-Z0-9._\-]/', '_', $name);
    }
}
require $root . '/agent/inc/file_utils.php';
require $root . '/agent/inc/dns_verify.php';

$pass = 0;
$fail = 0;
function t(string $id, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $id . ($detail !== '' ? " $detail" : '') . "\n";
}
function run(string $g): bool {
    global $only;
    return $only === null || str_contains($only, $g);
}
$dec = static fn (array $o): string => ($o['final'] ? 'F' : '-') . ($o['complete'] ? 'C' : '-') . ':' . $o['state'] . ':' . ($o['reason'] ?? '');

// ---------------------------------------------------------------- B: Rundenfolge
if (run('B')) {
    $seq = array_map('verifyBackoff', range(1, 7));
    t('B01 50/100/200/400/500/500/500 ms', $seq === [0.05, 0.1, 0.2, 0.4, 0.5, 0.5, 0.5], json_encode($seq));
}

// ---------------------------------------------------------------- W: Fensterende
if (run('W')) {
    t('W01 Fenster 10 s', verifyPollDeadline(100.0, 200.0) === 110.0);
    t('W02 begrenzt durch TW − 1 s', verifyPollDeadline(100.0, 105.0) === 104.0);
    t('W03 Reload-Ende nach TW − 1 s ⇒ Fensterende vor Reload-Ende', verifyPollDeadline(100.0, 100.5) < 100.0);
    t('W04 Reserve Vorabnachweis = Preflight + Reload + Antwort + Nachlauf', VERIFY_PREPROOF_RESERVE === 10.0 && VERIFY_PREPROOF_AFTER_MIN === 9.0
        && VERIFY_PREPROOF_MIN_REMAINING === 20.0, VERIFY_PREPROOF_RESERVE . '/' . VERIFY_PREPROOF_AFTER_MIN);
}

// ---------------------------------------------------------------- PT: B-M1-1 Klassifikation und Fenster (rein)
if (run('PT')) {
    $fOk = ['state' => 'valid'];
    $kY = ['state' => 'yes', 'reason' => null];
    $kN = ['state' => 'no', 'reason' => null];
    $kU = static fn (string $r): array => ['state' => 'undeterminable', 'reason' => $r];
    $dX = static fn (string $reason, ?string $rc, ?string $ctl = null): array => ['state' => 'unknown', 'serial' => null, 'reason' => $reason, 'rcode' => $rc,
        'control' => $ctl === null ? null : 'not_served'] + ($ctl === null ? [] : ['control_rcode' => $ctl]);
    $vec = [
        // [Erwartung, f, k, d, Bezeichnung]
        [true, $fOk, $kY, $dX('dns_timeout', 'timeout'), 'D Timeout'],
        [true, $fOk, $kY, $dX('process_timeout', 'timeout'), 'D Prozess-Timeout'],
        [true, $fOk, $kY, $dX('configured_not_served', 'SERVFAIL'), 'konfiguriert, SERVFAIL (lädt)'],
        [false, $fOk, $kY, $dX('configured_not_served', 'REFUSED'), 'konfiguriert, REFUSED (ACL)'],
        [false, $fOk, $kY, $dX('configured_not_served', 'NOERROR'), 'konfiguriert, ohne SOA'],
        [true, $fOk, $kN, $dX('control_zone_not_served', 'REFUSED', 'timeout'), 'Kontrollabfrage Timeout'],
        [true, $fOk, $kN, $dX('control_zone_not_served', 'REFUSED', 'SERVFAIL'), 'Kontrollabfrage SERVFAIL'],
        [false, $fOk, $kN, $dX('control_zone_not_served', 'REFUSED', 'REFUSED'), 'Kontrollabfrage REFUSED'],
        [false, $fOk, $kN, $dX('control_zone_missing', 'REFUSED'), 'Kontrollzone fehlt'],
        [false, $fOk, $kN, $dX('control_zone_own_acl', 'REFUSED'), 'Kontrollzone eigene ACL'],
        [false, $fOk, $kN, $dX('control_zone_managed', 'REFUSED'), 'Kontrollzone verwaltet'],
        [false, $fOk, $kN, $dX('refused_with_parent', 'REFUSED'), 'REFUSED mit Elternzone'],
        [false, $fOk, $kN, $dX('parent_answer_unexpected', 'NOERROR'), 'Elternantwort unerwartet'],
        [false, $fOk, $kN, $dX('answer_unexpected', 'NOERROR'), 'Antwort unerwartet'],
        [false, $fOk, $kY, $dX('connection_refused', 'conn_refused'), 'Verbindung abgewiesen (BIND nicht erreichbar)'],
        [false, $fOk, $kY, $dX('dig_not_started', 'error'), 'dig nicht gestartet (Frist)'],
        [true, $fOk, $kU('zone_count_mismatch'), $dX('not_queried', null), 'K Zonenzahl abweichend'],
        [true, $fOk, $kU('rndc_status_timeout'), $dX('not_queried', null), 'K rndc status Timeout'],
        [true, $fOk, $kU('checkconf_list_not_started'), $dX('not_queried', null), 'K nicht gestartet'],
        [false, $fOk, $kU('rndc_status_rc'), $dX('not_queried', null), 'K rndc status Exit-Code ≠ 0'],
        [false, $fOk, $kU('rndc_status_unparsable'), $dX('not_queried', null), 'K rndc status nicht auswertbar (auch Exit-Code ≠ 0)'],
        [false, $fOk, $kU('views_present'), $dX('not_queried', null), 'K Views'],
        [false, $fOk, $kU('checkconf_print_rc'), $dX('not_queried', null), 'K Konfiguration ungültig'],
        [false, ['state' => 'unreadable'], $kU('zone_count_mismatch'), $dX('not_queried', null), 'Datei unlesbar (Zeile 1)'],
        [false, $fOk, $kY, ['state' => 'served', 'serial' => 5, 'reason' => null, 'rcode' => 'NOERROR', 'control' => null], 'eindeutig served'],
        [false, $fOk, $kN, ['state' => 'not_auth', 'serial' => null, 'reason' => 'refused_control_ok', 'rcode' => 'REFUSED', 'control' => 'ok'], 'eindeutig not_auth'],
    ];
    $bad = [];
    foreach ($vec as [$exp, $f, $k, $d, $label]) {
        if (verifyPreTransient($f, $k, $d) !== $exp) {
            $bad[] = $label;
        }
    }
    t('PT01 E166: vorübergehende Gründe abschließend (Timeout, SERVFAIL der konfigurierten Zone, Kontrollabfrage Timeout/SERVFAIL, K vorübergehend); alle übrigen nicht',
        $bad === [], implode(', ', $bad));
    t('PT03 E165: Runde vollständig nur ohne nicht gestarteten Schritt (K *_not_started, D dig_not_started)',
        verifyPreRoundComplete($kY, $dX('dns_timeout', 'timeout')) && verifyPreRoundComplete($kU('zone_count_mismatch'), $dX('not_queried', null))
        && !verifyPreRoundComplete($kU('checkconf_list_not_started'), $dX('not_queried', null))
        && !verifyPreRoundComplete($kY, $dX('dig_not_started', 'error')));
    t('PT02 E167: Fensterende min(Beginn + 6 s, TW − 10 s); nicht nach jetzt ⇒ keine Wiederholung',
        verifyPreDeadline(100.0, 124.0, 100.1) === 106.0 && verifyPreDeadline(100.0, 112.0, 100.1) === 102.0
        && verifyPreDeadline(100.0, 110.0, 100.1) === null && verifyPreDeadline(100.0, 124.0, 106.0) === null
        && VERIFY_PRE_RESERVE === AGENT_CAP_CHECKCONF + AGENT_CAP_RNDC_RELOAD + VERIFY_RESPONSE_RESERVE + AGENT_PROC_KILL_MAX);
}

// ---------------------------------------------------------------- P: Polling-Steuerung (simulierte Uhr)
if (run('P')) {
    $sim = static function (float $deadline, callable $done, float $cost = 0.0) {
        $clock = 0.0;
        $starts = [];
        $sleeps = [];
        $p = verifyPoll($deadline, static function (int $n) use (&$clock, &$starts, $done, $cost): bool {
            $starts[] = $clock;
            $clock += $cost;
            return $done($n);
        }, static function () use (&$clock): float {
            return $clock;
        }, static function (float $s) use (&$clock, &$sleeps): void {
            $sleeps[] = $s;
            $clock += $s;
        });
        return [$p, $starts, $sleeps, $clock];
    };
    [$p, $st, $sl] = $sim(10.0, static fn (int $n): bool => true);
    t('P01 erste Runde sofort, fertig ⇒ eine Runde, keine Wartezeit', $p === ['rounds' => 1, 'done' => true] && $st === [0.0] && $sl === []);
    [$p, $st, $sl, $end] = $sim(10.0, static fn (int $n): bool => false);
    $ok = max($st) < 10.0 && $end <= 10.0 && array_slice($sl, 0, 5) === [0.05, 0.1, 0.2, 0.4, 0.5] && $p['done'] === false;
    t('P02 nie fertig ⇒ keine Runde und keine Wartezeit über das Fensterende', $ok, "rounds={$p['rounds']} letzte={$st[count($st) - 1]} ende=$end");
    [$p] = $sim(-1.0, static fn (int $n): bool => true);
    t('P03 Fensterende schon erreicht ⇒ keine Runde', $p === ['rounds' => 0, 'done' => false]);
    [$p, $st] = $sim(10.0, static fn (int $n): bool => false, 3.0);
    // Runden beginnen bei 0; 3,05; 6,15; 9,35 s (Rundendauer 3 s plus Wartezeit) – alle vor dem Fensterende
    t('P04 Runde dauert 3 s ⇒ keine Runde beginnt nach dem Fensterende', max($st) < 10.0 && $p['rounds'] === 4, json_encode($st));
    [$p] = $sim(10.0, static fn (int $n): bool => $n === 3);
    t('P05 fertig in Runde 3', $p === ['rounds' => 3, 'done' => true]);
}

// ---------------------------------------------------------------- DL: conf_sync (E121)
$fV = ['state' => 'valid', 'serial' => 5, 'sha256' => str_repeat('a', 64), 'reason' => null];
$kY = ['state' => 'yes', 'reason' => null, 'ancestor' => null];
$kN = ['state' => 'no', 'reason' => null, 'ancestor' => null];
$kU = static fn (string $r): array => ['state' => 'undeterminable', 'reason' => $r, 'ancestor' => null];
$dS = static fn (int $s): array => ['state' => 'served', 'serial' => $s, 'reason' => null, 'rcode' => 'NOERROR', 'control' => null];
$dU = static fn (string $r, string $rc = 'SERVFAIL'): array => ['state' => 'unknown', 'serial' => null, 'reason' => $r, 'rcode' => $rc, 'control' => null];
$dNA = ['state' => 'not_auth', 'serial' => null, 'reason' => 'refused_control_ok', 'rcode' => 'REFUSED', 'control' => 'ok'];
if (run('DL')) {
    $cases = [
        ['DL01 Datei-Prüfung abgebrochen ⇒ unvollständig', [['state' => 'unreadable', 'serial' => null, 'reason' => 'check_timeout'], null, false, null], '--:unknown:file_check_timeout'],
        ['DL02 Datei fehlt ⇒ unknown, fest', [['state' => 'missing', 'serial' => null, 'reason' => null], null, false, null], 'FC:unknown:file_missing'],
        ['DL03 Datei ungültig ⇒ unknown, fest', [['state' => 'invalid', 'serial' => null, 'reason' => null], $kY, false, $dS(5)], 'FC:unknown:file_invalid'],
        ['DL04 Datei unlesbar ⇒ unknown, fest', [['state' => 'unreadable', 'serial' => null, 'reason' => 'read_incomplete'], null, false, null], 'FC:unknown:file_unreadable'],
        ['DL05 K vorübergehend (Zonenzahl) ⇒ weiter, vollständig', [$fV, $kU('zone_count_mismatch'), true, null], '-C:unknown:config_zone_count_mismatch'],
        ['DL06 K nicht gestartet (Frist) ⇒ unvollständig', [$fV, $kU('rndc_status_not_started'), true, null], '--:unknown:config_rndc_status_not_started'],
        ['DL07 K strukturell (Views) ⇒ unknown, fest', [$fV, $kU('views_present'), false, null], 'FC:unknown:config_views_present'],
        ['DL08 K = nein ⇒ unknown, fest', [$fV, $kN, false, $dS(5)], 'FC:unknown:config_not_configured'],
        ['DL09 D nicht abgefragt ⇒ unvollständig', [$fV, $kY, false, null], '--:unknown:served_not_queried'],
        ['DL10 dig nicht gestartet ⇒ unvollständig', [$fV, $kY, false, $dU('dig_not_started', 'error')], '--:unknown:dig_not_started'],
        ['DL11 SOA = Datei-Serial ⇒ verified', [$fV, $kY, false, $dS(5)], 'FC:verified:'],
        ['DL12 SOA ≠ Datei-Serial ⇒ serial_differs, weiter', [$fV, $kY, false, $dS(4)], '-C:serial_differs:'],
        ['DL13 SERVFAIL ⇒ unknown, weiter (nie positiv)', [$fV, $kY, false, $dU('configured_not_served')], '-C:unknown:configured_not_served'],
        ['DL14 Timeout ⇒ unknown, weiter (nie positiv)', [$fV, $kY, false, $dU('dns_timeout', 'timeout')], '-C:unknown:dns_timeout'],
        ['DL15 Antwort nicht auswertbar ⇒ unknown', [$fV, $kY, false, $dU('header_ambiguous', 'error')], '-C:unknown:header_ambiguous'],
    ];
    foreach ($cases as [$id, $args, $exp]) {
        $got = $dec(verifyLoadedDecide(...$args));
        t($id, $got === $exp, "got=$got");
    }
}

// ---------------------------------------------------------------- DR: Cleanup (E92, E122, E124)
if (run('DR')) {
    $cases = [
        ['DR01 Reload ok, K nein, not_auth ⇒ absent', [true, $kN, false, $dNA], 'FC:absent:refused_control_ok'],
        ['DR02 Reload gescheitert ⇒ nie absent', [false, $kN, false, $dNA], 'FC:unknown:refused_control_ok'],
        ['DR03 K nein, ausgeliefert ⇒ still_served, weiter', [true, $kN, false, $dS(1)], '-C:still_served:'],
        ['DR04 K ja, ausgeliefert ⇒ still_served, weiter (R4: nur aus der letzten Runde)', [true, $kY, false, $dS(1)], '-C:still_served:still_configured'],
        ['DR04b K strukturell, ausgeliefert ⇒ still_served, weiter (R4)', [true, $kU('views_present'), false, $dS(1)], '-C:still_served:config_views_present'],
        ['DR04c Reload gescheitert, ausgeliefert ⇒ still_served, fest (E122: eine Runde)', [false, $kY, false, $dS(1)], 'FC:still_served:still_configured'],
        ['DR05 K ja, nicht ausgeliefert ⇒ unknown, fest (absent ausgeschlossen)', [true, $kY, false, $dU('configured_not_served')], 'FC:unknown:still_configured'],
        ['DR06 K vorübergehend, ausgeliefert ⇒ still_served, weiter', [true, $kU('zone_count_mismatch'), true, $dS(1)], '-C:still_served:config_zone_count_mismatch'],
        ['DR07 K vorübergehend, nicht ausgeliefert ⇒ unknown, weiter', [true, $kU('zone_count_mismatch'), true, $dU('config_undeterminable', 'REFUSED')], '-C:unknown:config_zone_count_mismatch'],
        ['DR08 K strukturell ⇒ unknown, fest', [true, $kU('views_present'), false, $dU('config_undeterminable', 'REFUSED')], 'FC:unknown:config_views_present'],
        ['DR09 Kontrollzone fehlt ⇒ unknown, fest', [true, $kN, false, $dU('control_zone_missing', 'REFUSED')], 'FC:unknown:control_zone_missing'],
        ['DR10 Eltern-ACL REFUSED ⇒ unknown, fest', [true, $kN, false, $dU('refused_with_parent', 'REFUSED')], 'FC:unknown:refused_with_parent'],
        ['DR11 Timeout ⇒ unknown, weiter', [true, $kN, false, $dU('dns_timeout', 'timeout')], '-C:unknown:dns_timeout'],
        ['DR12 SERVFAIL (K nein) ⇒ unknown, weiter, nie absent', [true, $kN, false, $dU('answer_unexpected')], '-C:unknown:answer_unexpected'],
        ['DR13 dig nicht gestartet ⇒ unvollständig', [true, $kN, false, $dU('dig_not_started', 'error')], '--:unknown:dig_not_started'],
        ['DR14 K vorübergehend und nicht gestartet ⇒ unvollständig', [true, $kU('checkconf_list_not_started'), true, $dU('config_undeterminable', 'REFUSED')], '--:unknown:config_checkconf_list_not_started'],
        ['DR15 not_auth ohne K = nein ⇒ nie absent', [true, $kU('zone_count_mismatch'), true, $dNA], '-C:unknown:config_zone_count_mismatch'],
    ];
    foreach ($cases as [$id, $args, $exp]) {
        $got = $dec(verifyRemovedDecide(...$args));
        t($id, $got === $exp, "got=$got");
    }
}

// ---------------------------------------------------------------- F: Endergebnis (R3/R4)
if (run('F')) {
    $o = static fn (bool $f, string $s, ?string $r = null): array => ['final' => $f, 'complete' => true, 'state' => $s, 'reason' => $r];
    // Simulation über Runden: nur vollständige Runden ersetzen die letzte Beobachtung
    $seqEnd = static function (array $rounds): array {
        $final = null;
        $last = null;
        foreach ($rounds as $r) {
            if ($r['final']) {
                $final = $r;
                break;
            }
            if ($r['complete']) {
                $last = $r;
            }
        }
        return verifyFinalize($final, $last);
    };
    $inc = ['final' => false, 'complete' => false, 'state' => 'unknown', 'reason' => 'dig_not_started'];
    t('F01 festes Ergebnis gilt', verifyFinalize($o(true, 'verified'), $o(false, 'serial_differs'))['state'] === 'verified');
    t('F02 keine vollständige Runde ⇒ budget_exhausted', verifyFinalize(null, null) === ['state' => 'unknown', 'reason' => 'budget_exhausted']);
    $r = $seqEnd([$o(false, 'serial_differs'), $o(false, 'unknown', 'dns_timeout')]);
    t('F03 Abweichung, danach unknown ⇒ unknown (last_round_unknown)', $r['state'] === 'unknown' && $r['reason'] === 'last_round_unknown' && $r['last_reason'] === 'dns_timeout', json_encode($r));
    $r = $seqEnd([$o(false, 'unknown', 'configured_not_served'), $o(false, 'serial_differs')]);
    t('F04 letzte vollständige Runde serial_differs ⇒ serial_differs', $r['state'] === 'serial_differs', json_encode($r));
    $r = $seqEnd([$o(false, 'serial_differs'), $inc]);
    t('F05 unvollständige letzte Runde ersetzt die vollständige nicht', $r['state'] === 'serial_differs', json_encode($r));
    $r = $seqEnd([$o(false, 'still_served'), $o(false, 'unknown', 'dns_timeout')]);
    t('F06 still_served, danach unknown ⇒ unknown', $r['state'] === 'unknown', json_encode($r));
    $r = $seqEnd([$o(false, 'unknown', 'dns_timeout'), $o(true, 'absent', 'refused_control_ok'), $o(false, 'still_served')]);
    t('F07 absent ist endgültig (R3)', $r['state'] === 'absent', json_encode($r));
    // R1 (Review): K = ja, zuerst ausgeliefert, später nicht mehr ⇒ nie still_served aus Runde 1
    $kYes = ['state' => 'yes', 'reason' => null, 'ancestor' => null];
    $rounds = [verifyRemovedDecide(true, $kYes, false, $dS(1)), verifyRemovedDecide(true, $kYes, false, $dU('configured_not_served'))];
    $r = $seqEnd($rounds);
    t('F08 K ja: ausgeliefert, danach nicht ⇒ unknown, nicht still_served aus Runde 1', $r['state'] === 'unknown' && $r['reason'] === 'still_configured', json_encode($r));
    $r = $seqEnd([verifyRemovedDecide(true, $kYes, false, $dS(1)), verifyRemovedDecide(true, $kYes, false, $dS(1))]);
    t('F09 K ja: in allen Runden ausgeliefert ⇒ still_served aus der letzten Runde', $r['state'] === 'still_served', json_encode($r));
}

// ---------------------------------------------------------------- N: Zonennamen (E123)
$tmp = sys_get_temp_dir() . '/as2b-pure-' . getmypid();
@mkdir("$tmp/zones/conf", 0755, true);
@mkdir("$tmp/cache", 0755, true);
$proofOf = static function (array $names, string $state = 'ok', ?string $reason = null) use ($tmp): array {
    $list = [];
    $zones = [];
    foreach ($names as $n => $file) {
        $list[] = [$n, 'IN', '_default', 'master'];
        $zones[] = [$n, 'IN', ['type' => ['master'], 'file' => [$file]]];
    }
    return ['state' => $state, 'reason' => $reason, 'list' => $list, 'zones' => $zones, 'directory' => "$tmp/cache"];
};
if (run('N')) {
    $cfg = ['zone_data_dir' => "$tmp/zones", 'zone_conf_dir' => "$tmp/zones/conf"];
    $p = $proofOf(['a.test' => "$tmp/zones/db.a.test", 'b.test' => "$tmp/other/db.b.test", 'c.test' => "$tmp/zones/db.c.test"]);
    $n = verifyOrphanNames($cfg, $p, ['a.test', 'A.test', 'b.test', 'x.test', 'c.test.']);
    t('N01 eindeutig ⇒ Name', $n['a.test'] === ['name' => 'a.test', 'reason' => null]);
    t('N02 Großbuchstaben ⇒ offen (keine Ableitung aus dem Dateinamen)', $n['A.test']['name'] === null && $n['A.test']['reason'] === 'zone_name_unresolved');
    t('N03 Zone mit fremdem Dateipfad ⇒ offen', $n['b.test']['name'] === null);
    t('N04 nicht konfiguriert ⇒ offen', $n['x.test']['name'] === null);
    t('N05 abschließender Punkt ⇒ offen', $n['c.test.']['name'] === null);
    $p2 = $p;
    $p2['list'][] = ['a.test', 'IN', '_default', 'master'];   // doppelter Eintrag ⇒ K unbestimmbar ⇒ kein Kandidat
    t('N06 mehrdeutige Konfiguration ⇒ offen', verifyOrphanNames($cfg, $p2, ['a.test'])['a.test']['name'] === null);
    t('N07 Nachweis unbestimmbar ⇒ offen (config_undeterminable)', verifyOrphanNames($cfg, $proofOf([], 'undeterminable', 'views_present'), ['a.test'])['a.test']
        === ['name' => null, 'reason' => 'config_undeterminable']);
    t('N08 Nachweis wegen Frist nicht gestartet ⇒ budget_exhausted', verifyOrphanNames($cfg, $proofOf([], 'undeterminable', 'checkconf_list_not_started'), ['a.test'])['a.test']['reason'] === 'budget_exhausted');
    t('N09 numerischer Basisname', array_keys(verifyOrphanNames($cfg, $p, [123])) === ['123'] || array_keys(verifyOrphanNames($cfg, $p, [123])) === [123]);
}

// ---------------------------------------------------------------- E: E128 Identität und verwalteter Pfad
if (run('E')) {
    $cfg = ['zone_data_dir' => "$tmp/zones", 'zone_conf_dir' => "$tmp/zones/conf"];
    $z = "$tmp/zones";
    // E154: verwalteter Pfad derselben Zone in beliebiger Schreibweise
    $mp = [
        ["$z/db.up.test", 'up.test', true], ["$z/db.Up.test", 'up.test', true], ["$z/db.up.test.", 'up.test', true],
        ["$z/db.UP.Test.", 'up.test', true], ["$z/db.other.test", 'up.test', false], ["$tmp/other/db.Up.test", 'up.test', false],
        ["$z/sub/db.up.test", 'up.test', false], ["$z/up.test", 'up.test', false], ["$z/db.up..test", 'up.test', false],
        ["$z/db.", 'up.test', false], ["$z/db.up.test.bak", 'up.test', false],
    ];
    $bad = [];
    foreach ($mp as [$path, $zone, $want]) {
        if (dnsIsManagedPathOf($cfg, $path, $zone) !== $want) {
            $bad[] = basename(dirname($path)) . '/' . basename($path);
        }
    }
    t('E01 dnsIsManagedPathOf: Schreibweisen derselben Zone ja; fremde Zone, fremdes Verzeichnis, Unterverzeichnis, Präfix, Zusatz nein', $bad === [], implode(', ', $bad));
    $p = $proofOf(['up.test' => "$z/db.Up.test", 'dot.test' => "$z/db.dot.test.", 'both.test' => "$z/db.Both.Test.", 'low.test' => "$z/db.low.test"]);
    $k = static fn (string $zone, ?string $path = null): array => dnsZoneConfigState($cfg, $zone, $p, $path);
    t('E02 K mit Pfad der Anfrage (Großbuchstaben) ⇒ ja', $k('up.test', "$z/db.Up.test")['state'] === 'yes');
    t('E03 K mit Pfad der Anfrage (abschließender Punkt) ⇒ ja', $k('dot.test', "$z/db.dot.test.")['state'] === 'yes');
    t('E04 K mit Pfad der Anfrage (beides) ⇒ ja', $k('both.test', "$z/db.Both.Test.")['state'] === 'yes');
    t('E05 K ohne Pfad (bisheriger Aufruf) bei abweichender Schreibweise ⇒ zone_file_mismatch', $k('up.test')['reason'] === 'zone_file_mismatch');
    t('E06 K: Anfrage in anderer Schreibweise als die Konfiguration (db.UP.test) ⇒ zone_file_mismatch', $k('up.test', "$z/db.UP.test")['reason'] === 'zone_file_mismatch');
    t('E07 K: Pfad einer fremden Zone ⇒ zone_file_mismatch (Identitätsprüfung)', $k('low.test', "$z/db.Up.test")['reason'] === 'zone_file_mismatch');
    t('E08 K: Pfad außerhalb von zone_data_dir ⇒ zone_file_mismatch', $k('up.test', "$tmp/other/db.Up.test")['reason'] === 'zone_file_mismatch');
    t('E09 K: nicht konfiguriert bleibt nein (auch mit Pfad)', $k('new.test', "$z/db.New.test")['state'] === 'no');
    t('E10 K kanonisch unverändert ja (mit und ohne Pfad)', $k('low.test')['state'] === 'yes' && $k('low.test', "$z/db.low.test")['state'] === 'yes');
    $p2 = $p;
    $p2['list'][] = ['up.test', 'IN', '_default', 'master'];
    t('E11 K: doppelter Eintrag ⇒ zone_ambiguous (fail-closed, auch mit passendem Pfad)', dnsZoneConfigState($cfg, 'up.test', $p2, "$z/db.Up.test")['reason'] === 'zone_ambiguous');
    // E156: Namen verwaister Dateien
    $n = verifyOrphanNames($cfg, $p, ['Up.test', 'dot.test.', 'Both.Test.', 'UP.test', 'low.test']);
    t('E12 verwaist mit Großbuchstaben ⇒ Name aus der Konfiguration', $n['Up.test'] === ['name' => 'up.test', 'reason' => null], json_encode($n['Up.test']));
    t('E13 verwaist mit abschließendem Punkt ⇒ Name aus der Konfiguration', $n['dot.test.'] === ['name' => 'dot.test', 'reason' => null], json_encode($n['dot.test.']));
    t('E14 verwaist mit beidem ⇒ Name aus der Konfiguration', $n['Both.Test.'] === ['name' => 'both.test', 'reason' => null]);
    t('E15 andere Schreibweise ohne passende Anweisung (db.UP.test) ⇒ zone_name_unresolved', $n['UP.test'] === ['name' => null, 'reason' => 'zone_name_unresolved']);
    t('E16 kanonisch unverändert', $n['low.test'] === ['name' => 'low.test', 'reason' => null]);
    $pa = $proofOf(['x1.test' => "$z/db.X1.test", 'x2.test' => "$z/db.X1.test"]);
    t('E17 zwei Anweisungen mit derselben verwalteten Datei ⇒ zone_name_ambiguous', verifyOrphanNames($cfg, $pa, ['X1.test'])['X1.test']
        === ['name' => null, 'reason' => 'zone_name_ambiguous']);
    $pf = $proofOf(['other.test' => "$z/db.Up2.test"]);
    t('E18 Anweisung einer fremden Zone verweist auf db.<base> ⇒ zone_name_unresolved (keine Verwechslung)', verifyOrphanNames($cfg, $pf, ['Up2.test'])['Up2.test']
        === ['name' => null, 'reason' => 'zone_name_unresolved']);
    // E157: verwaltete Kontrollzone in anderer Schreibweise (vor jeder DNS-Abfrage erkannt)
    $cc = $cfg + ['l3_control_zone' => 'ctl.test'];
    t('E19 Kontrollzone mit verwalteter Datei in anderer Schreibweise ⇒ managed', dnsControlZoneState($cc, $proofOf(['ctl.test' => "$z/db.CTL.Test."]))['state'] === 'managed');
    @file_put_contents("$z/conf/Ctl.Test..conf", "zone \"Ctl.Test.\" { };\n");
    t('E20 Kontrollzone mit verwalteter .conf in anderer Schreibweise (Datei außerhalb) ⇒ managed',
        dnsControlZoneState($cc, $proofOf(['ctl.test' => "$tmp/other/db.ctl"]))['state'] === 'managed');
    @unlink("$z/conf/Ctl.Test..conf");
    t('E21 Konfigurationsverzeichnis nicht lesbar ⇒ managed (fail-closed)', dnsControlZoneState(['zone_data_dir' => $z, 'zone_conf_dir' => "$tmp/fehlt", 'l3_control_zone' => 'ctl.test'],
        $proofOf(['ctl.test' => "$tmp/other/db.ctl"]))['state'] === 'managed');
    // Review E128, Punkt 2: weitere Zonenanweisung beliebiger Klasse mit derselben verwalteten Datei ⇒ keine Zuordnung
    $withClass = static function (array $p, string $name, string $class, string $file): array {
        $p['list'][] = [$name, $class, '_default', 'master'];
        $p['zones'][] = [$name, $class, ['type' => ['master'], 'file' => [$file]]];
        return $p;
    };
    $pIn = $proofOf(['foo.test' => "$z/db.foo.test"]);
    t('E22 IN- und CH-Zone verweisen auf db.foo.test ⇒ zone_name_ambiguous', verifyOrphanNames($cfg, $withClass($pIn, 'foo.test', 'CH', "$z/db.foo.test"), ['foo.test'])['foo.test']
        === ['name' => null, 'reason' => 'zone_name_ambiguous']);
    t('E23 IN- und HS-Zone (anderer Name) verweisen auf db.foo.test ⇒ zone_name_ambiguous', verifyOrphanNames($cfg, $withClass($pIn, 'bar.test', 'HS', "$z/db.foo.test"), ['foo.test'])['foo.test']
        === ['name' => null, 'reason' => 'zone_name_ambiguous']);
    t('E24 eindeutige IN-Zuordnung bleibt gültig (CH-Zone anderen Namens mit anderer Datei stört nicht)', verifyOrphanNames($cfg, $withClass($pIn, 'chaos.test', 'CH', "$z/db.other"), ['foo.test'])['foo.test']
        === ['name' => 'foo.test', 'reason' => null]);
    t('E24b gleichnamige CH-Zone mit anderer Datei ⇒ keine Zuordnung (K mehrdeutig, bestehende Regel)', verifyOrphanNames($cfg, $withClass($pIn, 'foo.test', 'CH', "$z/db.other"), ['foo.test'])['foo.test']['name'] === null);
    $pCh = ['state' => 'ok', 'reason' => null, 'list' => [['foo.test', 'CH', '_default', 'master']],
        'zones' => [['foo.test', 'CH', ['type' => ['master'], 'file' => ["$z/db.foo.test"]]]], 'directory' => "$tmp/cache"];
    t('E25 nur eine CH-Zone verweist auf die Datei ⇒ zone_name_unresolved (K verlangt IN)', verifyOrphanNames($cfg, $pCh, ['foo.test'])['foo.test']
        === ['name' => null, 'reason' => 'zone_name_unresolved']);
    // Review E128, Punkt 4: höchstens ein abschließender Punkt in der Pfadidentität
    $md = [["$z/db.example.test", true], ["$z/db.Example.test", true], ["$z/db.example.test.", true], ["$z/db.example.test..", false],
        ["$z/db.example.test...", false], ["$z/db.Example.Test..", false], ["$z/db.example..test", false], ["$z/db.example..test.", false]];
    $bad = [];
    foreach ($md as [$path, $want]) {
        if (dnsIsManagedPathOf($cfg, $path, 'example.test') !== $want) {
            $bad[] = basename($path);
        }
    }
    t('E26 Pfadidentität: kanonisch, Großbuchstaben, ein Punkt gültig; zwei/drei Punkte am Ende und innere Doppelpunkte ungültig', $bad === [], implode(', ', $bad));
    t('E27 K mit Pfad db.<Name>.. für eine nicht konfigurierte Zone ⇒ zone_file_mismatch (nicht „nein“)',
        dnsZoneConfigState($cfg, 'new2.test', $proofOf([]), "$z/db.new2.test..")['reason'] === 'zone_file_mismatch');
    // E159: Referenzen je verwaistem Pfad über alle Klassen (Grundlage der Löschentscheidung)
    $pr = $withClass($withClass($pIn, 'foo.test', 'CH', "$z/db.foo.test"), '', 'IN', "$z/db.root");
    t('E29 verifyTargetRefs: IN und CH auf db.foo.test ⇒ 2, Wurzel auf db.root ⇒ 1, unreferenziert ⇒ 0',
        count(verifyTargetRefs($pr, "$z/db.foo.test")['names']) === 2 && verifyTargetRefs($pr, "$z/db.root") === ['names' => [''], 'complete' => true]
        && verifyTargetRefs($pr, "$z/db.none") === ['names' => [], 'complete' => true]);
    // Nachreview E159, Punkt 3: nicht auflösbare file-Pfade sind nie „keine Referenz“
    $withFile = static function (array $p, string $name, string $file): array {
        $p['list'][] = [$name, 'IN', '_default', 'master'];
        $p['zones'][] = [$name, 'IN', ['type' => ['master'], 'file' => [$file]]];
        return $p;
    };
    $bad = [];
    foreach (['../zones/db.foo.test', './db.foo.test', 'zones//db.foo.test', "$z/./db.foo.test", "$z/../zones/db.foo.test"] as $f) {
        $r = verifyTargetRefs($withFile($pIn, 'bar.test', $f), "$z/db.foo.test");
        if ($r['complete'] !== false) {
            $bad[] = $f;
        }
    }
    $noDir = $withFile($pIn, 'bar.test', 'db.rel');
    $noDir['directory'] = null;
    if (verifyTargetRefs($noDir, "$z/db.foo.test")['complete'] !== false) {
        $bad[] = 'relativ ohne directory';
    }
    t('E30 verifyTargetRefs: Pfade mit „..“, „.“, „//“ bzw. relativ ohne directory ⇒ unvollständig; absolut ⇒ vollständig', $bad === []
        && verifyTargetRefs($pIn, "$z/db.foo.test") === ['names' => ['foo.test'], 'complete' => true], implode(', ', $bad));
    t('E31 Namensauflösung bei nicht auflösbarem Pfad in der Konfiguration ⇒ config_refs_unresolved', verifyOrphanNames($cfg, $withFile($pIn, 'bar.test', '../x/db.y'), ['foo.test'])['foo.test']
        === ['name' => null, 'reason' => 'config_refs_unresolved']);
    // Nachreview E159, E160–E164: Entfernungsnachweis am nachgestellten Endzustand (Anweisungen aus named-checkconf -p)
    $px = static function (string $text) use ($tmp): array {
        $r = dnsParseCheckconf($text);
        return ['state' => $r['ok'] ? 'ok' : 'format', 'reason' => null, 'zones' => $r['zones'], 'directory' => "$tmp/cache",
            'stmts' => $r['stmts'], 'included' => [], 'unattributed' => false];
    };
    $zt = static fn (string $name, string $file, string $extra = ''): string => "zone \"$name\" {\n\ttype master;\n\tfile \"$file\";\n$extra};\n";
    $opt = "options {\n\tdirectory \"$tmp/cache\";\n};\n";
    $key = static fn (string $secret): string => "key \"k1\" {\n\talgorithm \"hmac-sha256\";\n\tsecret \"$secret\";\n};\n";
    $acl = "acl \"a1\" {\n\t192.0.2.0/24;\n};\n";
    $log = "logging {\n\tchannel \"c1\" {\n\t\tnull;\n\t};\n};\n";
    $base = $acl . $log . $opt . $key('AAAAAAAA');
    $pre = $px($base . $zt('foo.test', "$z/db.foo.test") . $zt('keep.test', "$z/db.keep.test", "\tallow-update {\n\t\tkey \"k1\";\n\t};\n"));
    $postOk = $px($base . $zt('keep.test', "$z/db.keep.test", "\tallow-update {\n\t\tkey \"k1\";\n\t};\n"));
    $ids = ['foo.test' => ['conf' => "$z/conf/foo.test.conf", 'db' => "$z/db.foo.test", 'ids' => [[7, 101], [7, 102]]],
        'rest.test' => ['conf' => "$z/conf/rest.test.conf", 'db' => "$z/db.rest.test", 'ids' => [[7, 201]]],
        'r.test' => ['conf' => "$z/conf/r.test.conf", 'db' => "$z/db.r.test", 'ids' => []]];
    $links = [];   // Pfad ⇒ [realpath, [dev, ino]] (Symlinks, Hardlinks)
    $fid = static function (string $path) use (&$links): array {
        return isset($links[$path]) ? ['real' => $links[$path][0], 'id' => $links[$path][1]] : ['real' => $path, 'id' => [9, crc32($path)]];
    };
    $dec = static fn (array $pre, array $post, array $remove) => verifyRemovalDecide($cfg, $pre, $post, $remove, $ids, $fid);
    t('E32 Zone entfallen, keine Referenz, alle übrigen Anweisungen textgleich ⇒ bestätigt', $dec($pre, $postOk, ['foo.test' => 'foo.test']) === []);
    t('E33 fremde Anweisung mit db.<base> bleibt ⇒ orphan_origin_unproven', $dec($pre, $pre, ['foo.test' => 'foo.test']) === ['foo.test' => 'orphan_origin_unproven']);
    t('E34 Zone bleibt mit anderer Datei konfiguriert ⇒ orphan_origin_unproven',
        $dec($pre, $px($base . $zt('foo.test', "$z/db.other") . $zt('keep.test', "$z/db.keep.test")), ['foo.test' => 'foo.test']) === ['foo.test' => 'orphan_origin_unproven']);
    t('E35 weitere Zone entfallen (verschachtelter Include) ⇒ config_change_unexpected für alle',
        $dec($pre, $px($base), ['foo.test' => 'foo.test']) === ['foo.test' => 'config_change_unexpected']);
    t('E36 nach dem Entfernen nicht auflösbarer Pfad ⇒ config_refs_unresolved',
        $dec($pre, $px($base . $zt('keep.test', "$z/db.keep.test", "\tallow-update {\n\t\tkey \"k1\";\n\t};\n") . $zt('bar.test', '../db.x')), ['foo.test' => 'foo.test'])
            === ['foo.test' => 'config_refs_unresolved']);
    t('E37 Regel b: unverändert ⇒ bestätigt; weiter referenziert ⇒ orphan_still_referenced',
        $dec($postOk, $postOk, ['rest.test' => null]) === []
        && $dec($postOk, $px($base . $zt('keep.test', "$z/db.keep.test") . $zt('other.test', "$z/db.rest.test")), ['rest.test' => null]) === ['rest.test' => 'orphan_still_referenced']);
    $und = static fn (string $reason, array $inc = [], bool $un = true): array => ['state' => 'undeterminable', 'reason' => $reason, 'zones' => [], 'directory' => null,
        'stmts' => [], 'included' => $inc, 'unattributed' => $un];
    t('E38 Nachweis unbestimmbar bzw. wegen der Frist nicht gestartet ⇒ alle behalten',
        $dec($pre, $und('checkconf_print_format'), ['foo.test' => 'foo.test', 'r.test' => null]) === ['foo.test' => 'config_undeterminable', 'r.test' => 'config_undeterminable']
        && $dec($pre, $und('checkconf_print_not_started'), ['foo.test' => 'foo.test']) === ['foo.test' => 'budget_exhausted']);
    // E161: jede weitere Abweichung der effektiven Konfiguration – auch ohne Änderung von Zonenname und Klasse
    $variants = [
        'ACL entfallen' => $log . $opt . $key('AAAAAAAA'),
        'Key entfallen' => $acl . $log . $opt,
        'Logging geändert' => $acl . "logging {\n\tchannel \"c2\" {\n\t\tnull;\n\t};\n};\n" . $opt . $key('AAAAAAAA'),
        'Geheimnis gleicher Länge geändert' => $acl . $log . $opt . $key('BBBBBBBB'),
        'Anweisung hinzugekommen' => $base . "server 192.0.2.9/32 {\n\tkeys \"k1\";\n};\n",
    ];
    $bad = [];
    foreach ($variants as $label => $b2) {
        if ($dec($pre, $px($b2 . $zt('keep.test', "$z/db.keep.test", "\tallow-update {\n\t\tkey \"k1\";\n\t};\n")), ['foo.test' => 'foo.test']) !== ['foo.test' => 'config_change_unexpected']) {
            $bad[] = $label;
        }
    }
    if ($dec($pre, $px($base . $zt('keep.test', "$z/db.keep.test", "\tallow-update {\n\t\tkey \"k2\";\n\t};\n")), ['foo.test' => 'foo.test']) !== ['foo.test' => 'config_change_unexpected']) {
        $bad[] = 'Zonenoption im Unterblock geändert';
    }
    if ($dec($pre, $px($base . $zt('keep.test', "$z/db.keep.test")), ['foo.test' => 'foo.test']) !== ['foo.test' => 'config_change_unexpected']) {
        $bad[] = 'Zonenoption entfallen';
    }
    $preTwo = $px($base . $zt('a.test', "$z/db.a.test") . $zt('b.test', "$z/db.b.test") . $zt('foo.test', "$z/db.foo.test"));
    if ($dec($preTwo, $px($base . $zt('b.test', "$z/db.b.test") . $zt('a.test', "$z/db.a.test")), ['foo.test' => 'foo.test']) !== ['foo.test' => 'config_change_unexpected']) {
        $bad[] = 'Reihenfolge geändert';
    }
    t('E39 E161: ACL, Key, Logging, Geheimnis gleicher Länge, Zonenoption (auch im Unterblock), zusätzliche Anweisung, Reihenfolge ⇒ config_change_unexpected',
        $bad === [], implode(', ', $bad));
    t('E40 E164: Fehler eindeutig dem Sentinel zugeordnet ⇒ nur dieser Kandidat orphan_still_included; sonst alle behalten',
        $dec($pre, $und('checkconf_print_rc', ['foo.test'], false), ['foo.test' => 'foo.test', 'rest.test' => null]) === ['foo.test' => 'orphan_still_included']
        && $dec($pre, $und('checkconf_print_rc', ['foo.test'], true), ['foo.test' => 'foo.test', 'rest.test' => null]) === ['foo.test' => 'config_undeterminable', 'rest.test' => 'config_undeterminable']
        && $dec($pre, $und('checkconf_print_rc', ['fremd.test'], false), ['foo.test' => 'foo.test']) === ['foo.test' => 'config_undeterminable']
        && $dec($pre, $und('checkconf_print_rc', [], false), ['foo.test' => 'foo.test']) === ['foo.test' => 'config_undeterminable']);
    $real = static fn (string $p): string|false => match ($p) { 'rel/foo.conf' => "$z/conf/foo.test.conf", 'missing' => false, default => $p };
    $cc = ['foo.test' => "$z/conf/foo.test.conf", 'rest.test' => "$z/conf/rest.test.conf"];
    $sa = static fn (string $out): array => verifySentinelAttribution($out, $cc, $real);
    t('E41 E164 Zuordnung: Zeilen der Sentinel-Datei (auch relativ) ⇒ zugeordnet; fremde Zeile, Zeile ohne Datei bzw. keine Zeile ⇒ nicht zuordenbar',
        $sa("$z/conf/foo.test.conf:1: unknown option 'dnsmanager-e160-sentinel'\n$z/conf/foo.test.conf:2: unexpected end of input\n") === ['included' => ['foo.test'], 'unattributed' => false]
        && $sa("rel/foo.conf:1: unknown option 'x'\n$z/conf/rest.test.conf:1: unknown option 'x'\n") === ['included' => ['foo.test', 'rest.test'], 'unattributed' => false]
        && $sa("$z/conf/foo.test.conf:1: unknown option 'x'\n/etc/bind/named.conf:3: unknown option 'y'\n")['unattributed'] === true
        && $sa("named-checkconf: loading configuration failed\n")['unattributed'] === true
        && $sa('')['unattributed'] === true);
    $sym = $px($base . $zt('keep.test', "$z/db.keep.test", "\tallow-update {\n\t\tkey \"k1\";\n\t};\n") . $zt('ln.test', "$tmp/other/db.link"));
    $preSym = $px($base . $zt('foo.test', "$z/db.foo.test") . $zt('keep.test', "$z/db.keep.test", "\tallow-update {\n\t\tkey \"k1\";\n\t};\n") . $zt('ln.test', "$tmp/other/db.link"));
    $r1 = $dec($preSym, $sym, ['foo.test' => 'foo.test']);
    $links["$tmp/other/db.link"] = ["$z/db.foo.test", [7, 102]];   // Symlink auf db.foo.test
    $r2 = $dec($preSym, $sym, ['foo.test' => 'foo.test']);
    $links["$tmp/other/db.link"] = ["$tmp/other/db.link", [7, 102]];   // Hardlink (gleiche Identität)
    $r3 = $dec($preSym, $sym, ['foo.test' => 'foo.test']);
    $links["$tmp/other/db.link"] = ["$z/conf/foo.test.conf", [7, 999]];   // Symlink auf die .conf
    $r4 = $dec($preSym, $sym, ['foo.test' => 'foo.test']);
    $links = [];
    t('E42 E162: Pfadangabe verweist per Symlink bzw. Hardlink auf db.<base> oder .conf ⇒ file_identity_shared; Gegenprobe ohne ⇒ bestätigt',
        $r1 === [] && $r2 === ['foo.test' => 'file_identity_shared'] && $r3 === ['foo.test' => 'file_identity_shared'] && $r4 === ['foo.test' => 'file_identity_shared'],
        json_encode([$r1, $r2, $r3, $r4]));
    $preNo = $pre;
    unset($preNo['stmts']);
    t('E43 Vorabnachweis ohne Anweisungen bzw. ohne Identitäten ⇒ config_undeterminable (fail-closed)',
        $dec($preNo, $postOk, ['foo.test' => 'foo.test']) === ['foo.test' => 'config_undeterminable']
        && verifyRemovalDecide($cfg, $pre, $postOk, ['foo.test' => 'foo.test'], [], $fid) === ['foo.test' => 'config_undeterminable']);
    $pk = dnsParseCheckconf($base . $zt('keep.test', "$z/db.keep.test"));
    t('E44 dnsParseCheckconf: Anweisungen vollständig und unmaskiert, Zonenindex, Text zusammengesetzt = Eingabe',
        $pk['ok'] && count($pk['stmts']) === 5 && $pk['stmts'][4]['zone'] === 0 && $pk['stmts'][3]['kind'] === 'key'
        && str_contains($pk['stmts'][3]['text'], 'AAAAAAAA') && implode('', array_column($pk['stmts'], 'text')) === $base . $zt('keep.test', "$z/db.keep.test"));
    // Review E162: relativer file-Pfad (gegen directory aufgelöst) verweist per Symlink auf db.<base>
    $preRel = $px($base . $zt('foo.test', "$z/db.foo.test") . $zt('keep.test', "$z/db.keep.test", "\tallow-update {\n\t\tkey \"k1\";\n\t};\n") . $zt('rel.test', 'sub/db.rel'));
    $postRel = $px($base . $zt('keep.test', "$z/db.keep.test", "\tallow-update {\n\t\tkey \"k1\";\n\t};\n") . $zt('rel.test', 'sub/db.rel'));
    $r1 = $dec($preRel, $postRel, ['foo.test' => 'foo.test']);
    $links["$tmp/cache/sub/db.rel"] = ["$z/db.foo.test", [7, 102]];
    $r2 = $dec($preRel, $postRel, ['foo.test' => 'foo.test']);
    $links = [];
    t('E46 E162: relativer file-Pfad nach Auflösung gegen directory per Symlink auf db.<base> ⇒ file_identity_shared; Gegenprobe ⇒ bestätigt',
        $r1 === [] && $r2 === ['foo.test' => 'file_identity_shared'], json_encode([$r1, $r2]));
    // Nachreview E162: nicht auflösbare journal-Pfade ⇒ Referenzlage unbestimmt (fail-closed)
    $jn = static fn (string $j): array => $px($opt . $zt('foo.test', "$z/db.foo.test") . $zt('jn.test', "$z/db.jn", "\tjournal \"$j\";\n"));
    t('E47 verifyTargetRefs: journal-Pfad mit „..“ bzw. „//“ ⇒ unvollständig; absolut bzw. relativ auflösbar ⇒ vollständig',
        verifyTargetRefs($jn('../x.jnl'), "$z/db.foo.test")['complete'] === false
        && verifyTargetRefs($jn('sub//x.jnl'), "$z/db.foo.test")['complete'] === false
        && verifyTargetRefs($jn('/var/x.jnl'), "$z/db.foo.test") === ['names' => ['foo.test'], 'complete' => true]
        && verifyTargetRefs($jn('sub/x.jnl'), "$z/db.foo.test")['complete'] === true);
    $postJn = $px($base . $zt('keep.test', "$z/db.keep.test", "\tallow-update {\n\t\tkey \"k1\";\n\t};\n") . $zt('jn.test', "$z/db.jn", "\tjournal \"../x.jnl\";\n"));
    $preJn = $px($base . $zt('foo.test', "$z/db.foo.test") . $zt('keep.test', "$z/db.keep.test", "\tallow-update {\n\t\tkey \"k1\";\n\t};\n") . $zt('jn.test', "$z/db.jn", "\tjournal \"../x.jnl\";\n"));
    t('E48 Entfernungsnachweis: nicht auflösbarer journal-Pfad ⇒ config_refs_unresolved',
        $dec($preJn, $postJn, ['foo.test' => 'foo.test']) === ['foo.test' => 'config_refs_unresolved']);
    t('E45 verifyConfigPaths: absolute Zeichenketten ohne Duplikate (unescaped), relative nicht',
        verifyConfigPaths($px($opt . $zt('a.test', '/x/db.a') . $zt('b.test', 'rel/db.b') . $zt('c.test', '/x/db.a'))['stmts']) === ["$tmp/cache", '/x/db.a']);
    t('E28 verwaist db.x.test.. mit passender Anweisung ⇒ zone_name_unresolved', verifyOrphanNames($cfg, $proofOf(['x.test' => "$z/db.x.test.."]), ['x.test..'])['x.test..']
        === ['name' => null, 'reason' => 'zone_name_unresolved']);
}

// ---------------------------------------------------------------- Ersatzprogramme (C, S, L, BU)
$fake = "$tmp/fake";
@mkdir($fake, 0755, true);
$dig = <<<'SH'
#!/bin/sh
# Ersatz für dig: Antwort aus der Folge $D/seq.<name> (je Aufruf eine Zeile, danach die letzte Zeile wiederholt)
D=__D__
prev=""; name=""
for a in "$@"; do name=$prev; prev=$a; done
n=$(printf '%s' "$name" | sed 's/\.$//')
echo "$n" >> $D/dig.log
f=$D/seq.$n; [ -f "$f" ] || f=$D/seq.default
c=$(cat "$f.ptr" 2>/dev/null || echo 0); c=$((c+1)); echo $c > "$f.ptr"
t=$(wc -l < "$f"); i=$c; [ $i -gt $t ] && i=$t
l=$(sed -n "${i}p" "$f")
hdr() { printf ';; Got answer:\n;; ->>HEADER<<- opcode: QUERY, status: %s, id: 4711\n;; flags: %s; QUERY: 1, ANSWER: %s, AUTHORITY: %s, ADDITIONAL: 1\n\n' "$1" "$2" "$3" "$4"; }
case "$l" in
  refused) hdr REFUSED qr 0 0 ;;
  slowrefused) sleep 0.25; hdr REFUSED qr 0 0 ;;
  servfail) hdr SERVFAIL qr 0 0 ;;
  timeout) sleep 5 ;;
  dnstimeout) printf ';; communications error to 127.0.0.1#53: timed out\n' ;;
  connrefused) printf ';; communications error to 127.0.0.1#53: connection refused\n' ;;
  soa:*) s=${l#soa:}; hdr NOERROR "qr aa" 1 0; printf ';; ANSWER SECTION:\n%s.\t300\tIN\tSOA\tns.%s. h.%s. %s 3600 900 604800 300\n\n' "$n" "$n" "$n" "$s" ;;
  nx:*) p=${l#nx:}; hdr NXDOMAIN "qr aa" 0 1; printf ';; AUTHORITY SECTION:\n%s.\t300\tIN\tSOA\tns.%s. h.%s. 1 3600 900 604800 300\n\n' "$p" "$p" "$p" ;;
esac
exit 0
SH;
$checkconf = <<<'SH'
#!/bin/sh
# Ersatz für named-checkconf: -l und -px aus Dateien, Verzögerung aus $D/checkconf.sleep
D=__D__
echo "$*" >> $D/checkconf.log
[ -f $D/checkconf.sleep ] && sleep $(cat $D/checkconf.sleep)
case "$1" in
  -l) cat $D/list.txt ;;
  -p) cat $D/px.txt ;;
esac
exit 0
SH;
$checkzone = <<<'SH'
#!/bin/sh
D=__D__
echo "$*" >> $D/checkzone.log
printf 'zone %s/IN: loaded serial %s\nOK\n' "$1" "$(cat $D/fileserial)"
exit 0
SH;
$rndc = <<<'SH'
#!/bin/sh
# Ersatz für rndc status: Zonenzahl aus der Folge $D/rndc.seq, Verzögerung aus $D/rndc.sleep
D=__D__
echo "$*" >> $D/rndc.log
[ -f $D/rndc.sleep ] && sleep $(cat $D/rndc.sleep)
f=$D/rndc.seq
c=$(cat "$f.ptr" 2>/dev/null || echo 0); c=$((c+1)); echo $c > "$f.ptr"
t=$(wc -l < "$f"); i=$c; [ $i -gt $t ] && i=$t
[ -f $D/rndc.rc ] && { echo "rndc: connect failed: 127.0.0.1#953: connection refused"; exit $(cat $D/rndc.rc); }
printf 'number of zones: %s (0 automatic)\nserver is up and running\n' "$(sed -n "${i}p" "$f")"
exit 0
SH;
foreach (['dig' => $dig, 'checkconf' => $checkconf, 'checkzone' => $checkzone, 'rndc' => $rndc] as $n => $s) {
    file_put_contents("$fake/$n", str_replace('__D__', $fake, $s));
    chmod("$fake/$n", 0755);
}
$fcfg = ['zone_data_dir' => "$tmp/zones", 'zone_conf_dir' => "$tmp/zones/conf", 'l3_control_zone' => 'ctl.test',
    'bind_dig' => "$fake/dig", 'bind_named_checkconf' => "$fake/checkconf", 'bind_named_checkzone' => "$fake/checkzone",
    'bind_rndc' => "$fake/rndc", 'bind_named_conf_path' => "$tmp/named.conf"];
/** Ersatz-Konfiguration: Zonen (Name ⇒ Datei) für -l/-px, Zonenzahl, Antwortfolgen je Name */
$scene = static function (array $zones, array $seqs, array $rndcSeq = [], int $fileSerial = 5) use ($fake, $tmp): void {
    foreach (glob("$fake/*.log") ?: [] as $f) {
        unlink($f);
    }
    foreach (glob("$fake/seq.*") ?: [] as $f) {
        unlink($f);
    }
    foreach (glob("$fake/*.ptr") ?: [] as $f) {
        unlink($f);
    }
    @unlink("$fake/checkconf.sleep");
    @unlink("$fake/rndc.sleep");
    @unlink("$fake/rndc.rc");
    $zones['ctl.test'] ??= "$tmp/ctl/db.ctl.test";
    $l = '';
    $px = "options {\n\tdirectory \"$tmp/cache\";\n};\n";
    foreach ($zones as $n => $f) {
        $l .= "$n IN _default master\n";
        $px .= "zone \"$n\" {\n\ttype master;\n\tfile \"$f\";\n};\n";
        if (str_starts_with($f, "$tmp/zones/")) {
            file_put_contents($f, "; Testdatei\n");
        }
    }
    file_put_contents("$fake/list.txt", $l);
    file_put_contents("$fake/px.txt", $px);
    file_put_contents("$fake/rndc.seq", implode("\n", $rndcSeq ?: [count($zones)]) . "\n");
    file_put_contents("$fake/fileserial", (string)$fileSerial);
    $seqs['ctl.test'] ??= ['soa:1'];
    $seqs['default'] ??= ['refused'];
    foreach ($seqs as $n => $s) {
        file_put_contents("$fake/seq.$n", implode("\n", $s) . "\n");
    }
};
$count = static function (string $log, ?string $match = null) use ($fake): int {
    $lines = is_file("$fake/$log.log") ? file("$fake/$log.log", FILE_IGNORE_NEW_LINES) : [];
    return count($match === null ? $lines : array_filter($lines, static fn ($l) => $l === $match));
};
$linux = PHP_OS_FAMILY === 'Linux' && function_exists('posix_getuid') && posix_getuid() === 0 && is_executable('/usr/bin/setsid');

// ---------------------------------------------------------------- C: Rundenspeicher der Kontrollzone
if (run('C') && $linux) {
    $scene([], ['z1.solo' => ['refused'], 'z2.solo' => ['refused']]);
    $p = dnsConfigProof($fcfg, true);
    t('C00 Ersatz-Nachweis ok', $p['state'] === 'ok', json_encode([$p['state'], $p['reason']]));
    $k1 = dnsZoneConfigState($fcfg, 'z1.solo', $p);
    $k2 = dnsZoneConfigState($fcfg, 'z2.solo', $p);
    $round = [];
    $d1 = dnsServedState($fcfg, 'z1.solo', $k1, $p, $round);
    $d2 = dnsServedState($fcfg, 'z2.solo', $k2, $p, $round);
    t('C01 zwei Zonen, eine Runde ⇒ eine Kontrollabfrage', $d1['state'] === 'not_auth' && $d2['state'] === 'not_auth'
        && $count('dig', 'ctl.test') === 1 && ($round['control_queries'] ?? 0) === 1, 'ctl=' . $count('dig', 'ctl.test'));
    $round2 = [];
    dnsServedState($fcfg, 'z1.solo', $k1, $p, $round2);
    t('C02 neue Runde ⇒ neue Kontrollabfrage', $count('dig', 'ctl.test') === 2 && ($round2['control_queries'] ?? 0) === 1);
    $p3 = $p;
    $p3['list'][] = ['other.test', 'IN', '_default', 'master'];
    dnsServedState($fcfg, 'z1.solo', $k1, $p3, $round2);
    t('C03 anderer Nachweis in derselben Runde ⇒ keine Wiederverwendung', $count('dig', 'ctl.test') === 3);
    dnsServedState($fcfg, 'z1.solo', $k1, $p);
    dnsServedState($fcfg, 'z2.solo', $k2, $p);
    t('C04 ohne Rundenspeicher (zone_sync) ⇒ je Aufruf geprüft wie bisher', $count('dig', 'ctl.test') === 5);
    file_put_contents("$fake/seq.ctl.test", "refused\n");
    @unlink("$fake/seq.ctl.test.ptr");
    $round3 = [];
    $d = dnsServedState($fcfg, 'z1.solo', $k1, $p, $round3);
    t('C05 Kontrollzone nicht ausgeliefert ⇒ unknown, nie not_auth; Abfrage gezählt', $d['state'] === 'unknown' && $d['reason'] === 'control_zone_not_served'
        && ($round3['control_queries'] ?? 0) === 1, json_encode([$d, $round3['control_queries'] ?? null]));
    // R2 (Review): gezählt werden nur tatsächlich ausgeführte DNS-Abfragen der Kontrollzone
    $noQuery = static function (string $id, array $cfg, array $proof, string $exp) use ($count, $k1, $k2): void {
        $before = $count('dig');
        $round = [];
        $d1 = dnsServedState($cfg, 'z1.solo', $k1, $proof, $round);
        $d2 = dnsServedState($cfg, 'z2.solo', $k2, $proof, $round);
        $digs = $count('dig') - $before;   // nur die beiden Abfragen der Zonen selbst
        t($id, $d1['reason'] === "control_zone_$exp" && $d2['reason'] === "control_zone_$exp" && $d1['state'] === 'unknown'
            && ($round['control_queries'] ?? 0) === 0 && $digs === 2 && ($round['control']['state'] ?? null) === $exp,
            json_encode(['d1' => $d1['reason'], 'queries' => $round['control_queries'] ?? 0, 'digs' => $digs]));
    };
    $scene([], ['z1.solo' => ['refused'], 'z2.solo' => ['refused']]);
    $p = dnsConfigProof($fcfg, true);
    $noQuery('C06 Kontrollzone fehlt ⇒ keine Abfrage, nicht gezählt, für beide Zonen derselben Runde', ['l3_control_zone' => 'fehlt.test'] + $fcfg, $p, 'missing');
    $pAcl = $p;
    foreach ($pAcl['zones'] as $i => $z) {
        if ($z[0] === 'ctl.test') {
            $pAcl['zones'][$i][2]['allow-query'] = ['any'];
        }
    }
    $noQuery('C07 Kontrollzone mit eigener ACL ⇒ keine Abfrage, nicht gezählt', $fcfg, $pAcl, 'own_acl');
    file_put_contents("$tmp/zones/conf/ctl.test.conf", "zone \"ctl.test\" { type master; file \"x\"; };\n");
    $noQuery('C08 Kontrollzone vom DNS-Manager verwaltet ⇒ keine Abfrage, nicht gezählt', $fcfg, $p, 'managed');
    unlink("$tmp/zones/conf/ctl.test.conf");
    $before = $count('dig');
    $c = dnsControlZoneState($fcfg, ['state' => 'undeterminable', 'reason' => 'views_present'] + $p);
    t('C09 Konfiguration nicht prüfbar ⇒ unverifiable ohne Abfrage', $c['state'] === 'unverifiable' && $count('dig') === $before
        && ($c['queried'] ?? false) === false, json_encode($c));
    $round = [];
    dnsServedState($fcfg, 'z1.solo', $k1, $p, $round);
    dnsServedState($fcfg, 'z2.solo', $k2, $p, $round);
    t('C10 erfolgreiche Abfrage, zwei Zonen derselben Runde ⇒ genau eine gezählte Abfrage', ($round['control_queries'] ?? 0) === 1
        && ($round['control']['state'] ?? null) === 'ok' && ($round['control']['queried'] ?? null) === true
        && $count('dig', 'ctl.test') === 1, 'ctl=' . $count('dig', 'ctl.test'));
    // Review R2 (Nachtrag): gezählt wird nur ein tatsächlich gestarteter dig-Prozess der Kontrollabfrage
    $scene([], ['z1.solo' => ['slowrefused']]);
    $p = dnsConfigProof($fcfg, true);
    $round = [];
    // Abschnitt 0,45 s: die Abfrage der Zone startet (≈ 0,25 s), danach reicht die Restzeit nicht für die Kontrollabfrage
    $d = agentWithSectionDeadline(microtime(true) + 0.45, static function () use ($fcfg, $k1, $p, &$round): array {
        return dnsServedState($fcfg, 'z1.solo', $k1, $p, $round);
    });
    t('C11 Kontrollabfrage nicht gestartet (dig_not_started) ⇒ nicht gezählt, Zustand unverändert not_served/unknown',
        ($round['control_queries'] ?? 0) === 0 && ($round['control']['queried'] ?? null) === false
        && ($round['control']['state'] ?? null) === 'not_served' && $d['state'] === 'unknown' && $d['reason'] === 'control_zone_not_served'
        && $count('dig', 'z1.solo') === 1 && $count('dig', 'ctl.test') === 0,
        json_encode(['d' => $d['reason'], 'control' => $round['control'] ?? null, 'queries' => $round['control_queries'] ?? 0, 'ctl' => $count('dig', 'ctl.test')]));
    $scene([], ['z1.solo' => ['refused'], 'ctl.test' => ['timeout']]);
    $p = dnsConfigProof($fcfg, true);
    $round = [];
    $t0 = microtime(true);
    $d = dnsServedState($fcfg, 'z1.solo', $k1, $p, $round);
    $dt = microtime(true) - $t0;
    t('C12 Kontrollabfrage gestartet, Zeitüberschreitung ⇒ gezählt, not_served/unknown', ($round['control_queries'] ?? 0) === 1
        && ($round['control']['queried'] ?? null) === true && ($round['control']['state'] ?? null) === 'not_served'
        && $d['state'] === 'unknown' && $count('dig', 'ctl.test') === 1 && $dt > 1.4, sprintf('dt=%.2f %s', $dt, json_encode($round['control'] ?? null)));
    $q = dnsQuery($fcfg, 'z1.solo');
    $qn = agentWithSectionDeadline(microtime(true) + 0.1, static fn (): array => dnsQuery($fcfg, 'z1.solo'));
    t('C13 dnsQuery: started nur bei gestartetem Prozess', $q['started'] === true && $qn['started'] === false && $qn['reason'] === 'dig_not_started',
        json_encode([$q['started'], $qn['started'], $qn['reason']]));
}

// ---------------------------------------------------------------- S: Abschnittsfrist
if (run('S') && $linux) {
    $base = agentRemaining();
    $t0 = microtime(true);
    $r = agentWithSectionDeadline(microtime(true) + 1.0, static fn () => agentRunProcess(['/bin/sleep', '5'], 8.0));
    $dt = microtime(true) - $t0;
    t('S01 Prozess endet mit der Abschnittsfrist', $r['status'] === 'timeout' && $dt >= 0.9 && $dt < 2.2, sprintf('%s %.2f s', $r['status'], $dt));
    t('S02 danach wieder TW', abs(agentRemaining() - ($base - $dt)) < 0.3, sprintf('%.2f', agentRemaining()));
    $in = agentWithSectionDeadline(microtime(true) + 1.0, static fn () => agentWithSectionDeadline(microtime(true) + 5.0, static fn () => agentRemaining()));
    t('S03 innerer Abschnitt verlängert nicht', $in <= 1.0, sprintf('%.2f', $in));
    try {
        agentWithSectionDeadline(microtime(true) + 1.0, static function (): void {
            throw new RuntimeException('x');
        });
    } catch (RuntimeException $e) {
    }
    t('S04 nach Ausnahme wiederhergestellt', agentRemaining() > 2.0, sprintf('%.2f', agentRemaining()));
    $r = agentWithSectionDeadline(microtime(true) + 0.2, static fn () => agentRunProcess(['/bin/true'], 8.0));
    t('S05 Restzeit unter Mindestlaufzeit ⇒ nicht gestartet', $r['status'] === 'not_started');
    $r = agentWithSectionDeadline(microtime(true) + 100.0, static fn () => agentRemaining());
    t('S06 Abschnitt nie über TW hinaus', $r <= agentWorkDeadline() - microtime(true) + 0.01, sprintf('%.2f', $r));
}

// ---------------------------------------------------------------- L: Abläufe mit Antwortfolgen
if (run('L') && $linux) {
    $zf = "$tmp/zones/db.a.test";
    $scene(['a.test' => $zf], ['a.test' => ['servfail', 'servfail', 'soa:5']]);
    $v = verifyLoaded($fcfg, 'a.test', microtime(true));
    t('L01 SERVFAIL, SERVFAIL, SOA = Datei ⇒ verified in Runde 3', $v['state'] === 'verified' && $v['rounds'] === 3 && $v['served_serial'] === 5
        && $v['file_serial'] === 5 && $v['file_sha256'] === hash_file('sha256', $zf), json_encode([$v['state'], $v['rounds'], $v['reason']]));
    t('L01b K und Datei je einmal ermittelt', $count('checkzone') === 1 && $count('checkconf') === 2, 'checkzone=' . $count('checkzone') . ' checkconf=' . $count('checkconf'));
    $scene(['a.test' => $zf], ['a.test' => ['soa:4']]);
    $t0 = microtime(true);
    $v = verifyLoaded($fcfg, 'a.test', microtime(true) - 9.0);   // Fenster ≈ 1 s
    t('L02 dauerhaft andere Serial ⇒ serial_differs am Fensterende', $v['state'] === 'serial_differs' && $v['served_serial'] === 4 && $v['file_serial'] === 5
        && microtime(true) - $t0 < 1.6 && $v['rounds'] >= 3, json_encode([$v['state'], $v['rounds'], round(microtime(true) - $t0, 2)]));
    $scene(['a.test' => $zf], ['a.test' => ['soa:4', 'soa:4', 'soa:4', 'servfail']]);
    $v = verifyLoaded($fcfg, 'a.test', microtime(true) - 9.0);
    t('L03 erst Abweichung, letzte Runde SERVFAIL ⇒ unknown (R4)', $v['state'] === 'unknown' && $v['reason'] === 'last_round_unknown'
        && $v['observations']['serial_differs'] === 3, json_encode([$v['state'], $v['reason'], $v['observations']]));
    $scene(['a.test' => $zf], ['a.test' => ['soa:5']], [9, 2]);   // Zonenzahl zuerst falsch (9 ≠ 2)
    $v = verifyLoaded($fcfg, 'a.test', microtime(true));
    t('L04 K vorübergehend ⇒ erneut geprüft ⇒ verified', $v['state'] === 'verified' && $v['rounds'] === 2 && $count('rndc') === 2, json_encode([$v['state'], $v['rounds']]));
    $scene(['a.test' => $zf], ['a.test' => ['soa:5']]);
    $v = verifyLoaded($fcfg, 'a.test', microtime(true) - 11.0);   // Fenster schon abgelaufen
    t('L05 kein Budget ⇒ unknown budget_exhausted, keine Abfrage', $v['state'] === 'unknown' && $v['reason'] === 'budget_exhausted' && $v['rounds'] === 0
        && $count('dig') === 0, json_encode([$v['state'], $v['reason']]));
    t('L06 ungültiger Zonenname ⇒ unknown', verifyLoaded($fcfg, 'a..b', microtime(true))['reason'] === 'zone_name_invalid');
    // Cleanup
    $names = ['o1.solo' => ['name' => 'o1.solo', 'reason' => null], 'o2.solo' => ['name' => 'o2.solo', 'reason' => null],
        'O3.solo' => ['name' => null, 'reason' => 'zone_name_unresolved']];
    $scene([], ['o1.solo' => ['soa:1', 'refused'], 'o2.solo' => ['refused']]);
    $r = verifyRemoved($fcfg, $names, 'ok', microtime(true));
    t('L07 absent nach Reload, Kontrollabfrage je Runde höchstens eine', $r['zones']['o1.solo']['served'] === 'absent' && $r['zones']['o2.solo']['served'] === 'absent'
        && $r['zones']['O3.solo']['served'] === 'unknown' && $r['meta']['rounds'] === 2 && $r['meta']['control_queries'] === 2
        && $count('dig', 'ctl.test') === 2, json_encode($r));
    // kein Übertrag: Runde 1 Kontrollzone ok, Zone noch ausgeliefert; Runde 2 REFUSED, Kontrollzone nicht mehr ok ⇒ kein absent
    $scene([], ['o1.solo' => ['soa:1', 'refused'], 'ctl.test' => ['soa:1', 'refused'], 'o2.solo' => ['refused']]);
    $r = verifyRemoved($fcfg, ['o2.solo' => $names['o2.solo'], 'o1.solo' => $names['o1.solo']], 'ok', microtime(true) - 9.0);
    t('L08 kein Übertrag des Kontrollzonen-Ergebnisses über Runden', $r['zones']['o2.solo']['served'] === 'absent'
        && $r['zones']['o1.solo']['served'] !== 'absent', json_encode($r['zones']));
    $scene([], ['o1.solo' => ['soa:1'], 'o2.solo' => ['refused']]);
    $r = verifyRemoved($fcfg, ['o1.solo' => $names['o1.solo'], 'o2.solo' => $names['o2.solo']], 'timeout', microtime(true));
    t('L09 Reload gescheitert ⇒ still_served bzw. unknown, nie absent, ohne K und Kontrollabfrage', $r['zones']['o1.solo']['served'] === 'still_served'
        && $r['zones']['o2.solo']['served'] === 'unknown' && $r['zones']['o2.solo']['served_reason'] === 'reload_timeout'
        && $count('checkconf') === 0 && $count('dig', 'ctl.test') === 0 && $r['meta']['rounds'] === 1, json_encode($r));
    $scene([], ['o1.solo' => ['soa:1']]);
    $r = verifyRemoved($fcfg, ['o1.solo' => $names['o1.solo']], 'ok', microtime(true) - 9.0);
    t('L10 nach dem Reload weiter ausgeliefert (K nein) ⇒ still_served aus letzter Runde', $r['zones']['o1.solo']['served'] === 'still_served', json_encode($r['zones']));
    $scene([], ['o1.solo' => ['soa:1', 'timeout']]);
    $r = verifyRemoved($fcfg, ['o1.solo' => $names['o1.solo']], 'ok', microtime(true) - 7.5);
    t('L11 ausgeliefert, dann Timeout ⇒ unknown (R4)', $r['zones']['o1.solo']['served'] === 'unknown', json_encode($r['zones']));
}

// ---------------------------------------------------------------- V: AS4b – eine Runde (zone_verify) und served_serial im Cleanup
if (run('V') && $linux) {
    $zf = "$tmp/zones/db.a.test";
    $scene(['a.test' => $zf], ['a.test' => ['soa:5']]);
    $v = verifyLoadedOnce($fcfg, 'a.test');
    t('V01 eine Runde, SOA = Datei ⇒ verified mit Rohwerten', $v['state'] === 'verified' && $v['rounds'] === 1 && $v['served_serial'] === 5
        && $v['file_serial'] === 5 && $v['file_sha256'] === hash_file('sha256', $zf) && $count('dig', 'a.test') === 1, json_encode([$v['state'], $v['rounds'], $v['reason']]));
    $scene(['a.test' => $zf], ['a.test' => ['soa:4', 'soa:5']]);
    $v = verifyLoadedOnce($fcfg, 'a.test');
    t('V02 andere Serial ⇒ serial_differs, kein Polling (genau eine Abfrage)', $v['state'] === 'serial_differs' && $v['served_serial'] === 4 && $v['file_serial'] === 5
        && $count('dig', 'a.test') === 1, json_encode([$v['state'], $v['reason'], $count('dig', 'a.test')]));
    $scene(['a.test' => $zf], ['a.test' => ['servfail', 'soa:5']]);
    $v = verifyLoadedOnce($fcfg, 'a.test');
    t('V03 SERVFAIL ⇒ unknown, nie verified, keine Wiederholung', $v['state'] === 'unknown' && $count('dig', 'a.test') === 1, json_encode([$v['state'], $v['reason']]));
    $scene(['b.test' => "$tmp/zones/db.b.test"], ['a.test' => ['soa:5']]);
    @unlink($zf);
    $v = verifyLoadedOnce($fcfg, 'a.test');
    t('V04 verwaltete Datei fehlt ⇒ unknown ohne DNS-Abfrage', $v['state'] === 'unknown' && $count('dig', 'a.test') === 0, json_encode([$v['state'], $v['reason']]));
    t('V05 ungültiger Zonenname ⇒ unknown zone_name_invalid', verifyLoadedOnce($fcfg, 'a..b')['reason'] === 'zone_name_invalid');
    t('V06 agentVerifyOnce vorhanden (Endpunkt zones/zone_verify)', function_exists('agentVerifyOnce'));
    $names = ['o1.solo' => ['name' => 'o1.solo', 'reason' => null], 'o2.solo' => ['name' => 'o2.solo', 'reason' => null]];
    $scene([], ['o1.solo' => ['soa:7'], 'o2.solo' => ['refused']]);
    $r = verifyRemoved($fcfg, $names, 'timeout', microtime(true));
    t('V07 gescheiterter Reload (E122): still_served mit served_serial der Beobachtung, unknown ohne served_serial',
        $r['zones']['o1.solo']['served'] === 'still_served' && ($r['zones']['o1.solo']['served_serial'] ?? null) === 7
        && !array_key_exists('served_serial', $r['zones']['o2.solo']), json_encode($r['zones']));
    $scene([], ['o1.solo' => ['soa:8'], 'o2.solo' => ['refused']]);
    $r = verifyRemoved($fcfg, $names, 'ok', microtime(true) - 9.0);
    t('V08 Polling: still_served mit served_serial aus der letzten Runde, absent ohne served_serial',
        $r['zones']['o1.solo']['served'] === 'still_served' && ($r['zones']['o1.solo']['served_serial'] ?? null) === 8
        && $r['zones']['o2.solo']['served'] === 'absent' && !array_key_exists('served_serial', $r['zones']['o2.solo']), json_encode($r['zones']));
    $scene([], ['o1.solo' => ['soa:3', 'soa:9']]);
    $r = verifyRemoved($fcfg, ['o1.solo' => $names['o1.solo']], 'ok', microtime(true) - 9.0);
    t('V09 served_serial stammt aus der entscheidenden (letzten) Beobachtung', ($r['zones']['o1.solo']['served_serial'] ?? null) === 9, json_encode($r['zones']));
}

// ---------------------------------------------------------------- BU: Vorabnachweis (Eintrittsschwelle, Zeitverbrauch)
if (run('BU') && $linux) {
    $zf = "$tmp/zones/db.a.test";
    $bu = static function (float $elapsed, ?float $checkconfSleep, ?float $rndcSleep) use ($scene, $fcfg, $root, $tmp, $fake, $zf): array {
        $scene(['a.test' => $zf], []);
        if ($checkconfSleep !== null) {
            file_put_contents("$fake/checkconf.sleep", (string)$checkconfSleep);
        }
        if ($rndcSleep !== null) {
            file_put_contents("$fake/rndc.sleep", (string)$rndcSleep);
        }
        $code = '$_SERVER["REQUEST_TIME_FLOAT"] = microtime(true) - ' . $elapsed . ';'
            . 'function safeZoneName(string $n): string { return preg_replace("/[^a-zA-Z0-9._\\-]/", "_", $n); }'
            . 'require ' . var_export("$root/agent/inc/file_utils.php", true) . ';'
            . 'require ' . var_export("$root/agent/inc/dns_verify.php", true) . ';'
            . '$t0 = microtime(true); $r = verifyCleanupNames(' . var_export($fcfg, true) . ', ["a.test"]);'
            . '$r["wall"] = microtime(true) - $t0; $r["rem"] = agentRemaining(); echo json_encode($r);';
        $out = shell_exec('php -r ' . escapeshellarg($code));
        return json_decode((string)$out, true) ?: ['raw' => $out];
    };
    $r = $bu(4.1, null, null);   // Restzeit ≈ 19,9 s
    t('BU01 knapp unter 20 s ⇒ übersprungen, budget_exhausted, kein Prozess', ($r['proof']['state'] ?? null) === 'skipped'
        && $r['names']['a.test']['reason'] === 'budget_exhausted' && $count('checkconf') === 0 && $count('rndc') === 0, json_encode($r['proof'] ?? $r));
    $r = $bu(3.9, null, null);   // Restzeit ≈ 20,1 s
    t('BU02 knapp über 20 s ⇒ Nachweis, Name eindeutig', ($r['proof']['state'] ?? null) === 'ok' && $r['names']['a.test']['name'] === 'a.test', json_encode($r['proof'] ?? $r));
    $r = $bu(3.9, 2.9, 2.9);   // -l, -px und rndc status je knapp unter der Obergrenze
    t('BU03 größter Verbrauch innerhalb der Obergrenzen ⇒ Restzeit danach ≥ 9 s', ($r['proof']['state'] ?? null) === 'ok' && $r['rem'] >= VERIFY_PREPROOF_AFTER_MIN
        && $r['wall'] > 8.4, sprintf('wall=%.2f rem=%.2f', $r['wall'] ?? -1, $r['rem'] ?? -1));
    $r = $bu(3.9, 30, null);   // named-checkconf hängt
    t('BU04 hängender Nachweis ⇒ Abbruch nach Obergrenze, offen, Restzeit ≥ 9 s', ($r['proof']['state'] ?? null) === 'undeterminable'
        && $r['names']['a.test']['name'] === null && $r['rem'] >= VERIFY_PREPROOF_AFTER_MIN && $r['wall'] < 4.5, sprintf('wall=%.2f rem=%.2f %s', $r['wall'] ?? -1, $r['rem'] ?? -1, json_encode($r['proof'] ?? null)));
    $r = $bu(3.9, 2.9, 30);   // -l/-px knapp, rndc status hängt: insgesamt Obergrenzen ausgeschöpft
    t('BU05 alle drei Schritte bis zur Obergrenze ⇒ Restzeit danach ≥ 9 s', $r['rem'] >= VERIFY_PREPROOF_AFTER_MIN && $r['names']['a.test']['name'] === null
        && $r['wall'] > 8.4, sprintf('wall=%.2f rem=%.2f', $r['wall'] ?? -1, $r['rem'] ?? -1));
    $r = $bu(14.5, null, null);   // Restzeit ≈ 9,5 s (Sperre spät erhalten)
    t('BU06 späte Sperre ⇒ übersprungen', ($r['proof']['state'] ?? null) === 'skipped', json_encode($r['proof'] ?? $r));
}

// ---------------------------------------------------------------- PQ: B-M1-1 Vorher-Prüfung mit Antwortfolgen
if (run('PQ') && $linux) {
    $za = "$tmp/zones/db.a.test";
    // Ein Aufruf von dnsPreTransferCheck() in einem eigenen Prozess; $elapsed steuert die Restzeit bis TW (24 s)
    $pq = static function (string $zone, int $new, float $elapsed = 0.0, string $mode = 'enforce') use ($fcfg, $root): array {
        $code = '$_SERVER["REQUEST_TIME_FLOAT"] = microtime(true) - ' . $elapsed . ';'
            . 'function safeZoneName(string $n): string { return preg_replace("/[^a-zA-Z0-9._\\-]/", "_", $n); }'
            . 'require ' . var_export("$root/agent/inc/file_utils.php", true) . ';'
            . 'require ' . var_export("$root/agent/inc/serial.php", true) . ';'
            . 'require ' . var_export("$root/agent/inc/dns_verify.php", true) . ';'
            . '$t0 = microtime(true); $r = dnsPreTransferCheck(' . var_export($fcfg, true) . ', ' . var_export($mode, true) . ', '
            . var_export($zone, true) . ', ' . $new . ', "neu", null);'
            . '$r["wall"] = microtime(true) - $t0; $r["rem"] = agentRemaining(); echo json_encode($r);';
        $out = shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1');
        return json_decode((string)$out, true) ?: ['raw' => $out, 'report' => []];
    };
    $sum = static fn (array $r): string => json_encode(['allow' => $r['allow'] ?? null, 'code' => $r['code'] ?? null,
        'row' => $r['report']['row'] ?? null, 'rounds' => $r['report']['rounds'] ?? null, 'ms' => $r['report']['elapsed_ms'] ?? null,
        'k' => $r['report']['config_reason'] ?? null, 'd' => $r['report']['served_reason'] ?? null, 'wall' => round($r['wall'] ?? -1, 2),
        'rem' => round($r['rem'] ?? -1, 2), 'raw' => isset($r['raw']) ? substr((string)$r['raw'], 0, 200) : null]);
    $scene(['a.test' => $za], ['a.test' => ['dnstimeout', 'dnstimeout', 'soa:5']]);
    $r = $pq('a.test', 6);
    t('PQ01 Ladefenster: Timeout, Timeout, SOA ⇒ Annahme erst nach eindeutiger Runde 3 (Zeile 10), K je Runde frisch, Bericht rounds/elapsed_ms',
        ($r['allow'] ?? null) === true && $r['report']['row'] === 10 && $r['report']['rounds'] === 3 && $r['report']['served_serial'] === 5
        && $r['report']['cmp_served'] === 'newer' && is_int($r['report']['elapsed_ms']) && $count('dig', 'a.test') === 3
        && $count('rndc') === 3 && $count('checkconf', "-l $tmp/named.conf") === 3, $sum($r));
    $scene(['a.test' => $za], ['a.test' => ['servfail']]);
    $r = $pq('a.test', 6, 12.5);   // TW − 10 s liegt 1,5 s voraus
    t('PQ02 dauerhaft SERVFAIL ⇒ 503 served_state_unknown (Zeile 3) am Fensterende mit eigentlichem Grund (SERVFAIL), Reserve ≥ 10 s eingehalten',
        ($r['allow'] ?? null) === false && $r['code'] === 'served_state_unknown' && $r['report']['row'] === 3 && $r['report']['rounds'] >= 3
        && $r['report']['served_reason'] === 'configured_not_served' && $r['report']['served_rcode'] === 'SERVFAIL'
        && $r['wall'] < 1.8 && $r['rem'] >= VERIFY_PRE_RESERVE - 0.3, $sum($r));
    $scene(['a.test' => $za], ['a.test' => ['connrefused', 'soa:5']]);
    $r = $pq('a.test', 6);
    t('PQ03 Verbindung abgewiesen (BIND nicht erreichbar) ⇒ sofort 503, keine Wiederholung', ($r['allow'] ?? null) === false
        && $r['report']['row'] === 3 && $r['report']['rounds'] === 1 && $count('dig', 'a.test') === 1, $sum($r));
    $scene(['a.test' => $za], ['a.test' => ['servfail']]);
    file_put_contents("$fake/checkconf.sleep", '0.4');
    $r = $pq('a.test', 6, 12.8);   // Fenster ≈ 1,2 s; spätere Runden starten -l nicht mehr
    t('PQ13 langsamer Nachweis: am Fensterende abgeschnittene bzw. nicht gestartete Runde ⇒ verworfen; Bericht nennt den Grund der letzten vollständigen Runde',
        ($r['allow'] ?? null) === false && $r['report']['row'] === 3 && $r['report']['served_reason'] === 'configured_not_served'
        && $r['report']['config_state'] === 'yes', $sum($r));
    $scene(['a.test' => $za], ['a.test' => ['servfail', 'soa:9', 'soa:5']]);
    $r = $pq('a.test', 6);
    t('PQ04 SERVFAIL, dann SOA 9 > neue Serial 6 ⇒ 409 stale_serial in Runde 2, keine weitere Runde', ($r['allow'] ?? null) === false
        && $r['code'] === 'stale_serial' && $r['http'] === 409 && $r['report']['rounds'] === 2 && $count('dig', 'a.test') === 2, $sum($r));
    $scene(['a.test' => $za], ['a.test' => ['soa:4']]);
    $r = $pq('a.test', 6);
    t('PQ05 eindeutig in Runde 1 ⇒ eine Runde, keine Wiederholung (Normalfall)', ($r['allow'] ?? null) === true && $r['report']['rounds'] === 1
        && $count('dig') === 1 && $r['wall'] < 1.0, $sum($r));
    @unlink("$tmp/zones/db.b.test");   // neue Zone: keine verwaltete Datei (andere Gruppen legen sie ggf. an)
    $scene([], ['b.test' => ['refused'], 'ctl.test' => ['dnstimeout', 'soa:1']]);
    $r = $pq('b.test', 1);
    t('PQ06 neue Zone, Kontrollabfrage Timeout ⇒ Runde 2 mit eigener Kontrollabfrage ⇒ not_auth, Neuinstallation (Zeile 6)',
        ($r['allow'] ?? null) === true && $r['report']['row'] === 6 && $r['report']['rounds'] === 2 && $count('dig', 'ctl.test') === 2
        && $count('dig', 'b.test') === 2, $sum($r));
    $scene([], ['b.test' => ['refused'], 'ctl.test' => ['refused']]);
    $r = $pq('b.test', 1);
    t('PQ07 Kontrollabfrage REFUSED ⇒ sofort 503 (nicht vorübergehend)', ($r['allow'] ?? null) === false && $r['report']['rounds'] === 1
        && $r['report']['served_reason'] === 'control_zone_not_served', $sum($r));
    $scene(['a.test' => $za], ['a.test' => ['soa:5']], [9, 2]);   // Zonenzahl zuerst abweichend (9 ≠ 2)
    $r = $pq('a.test', 6);
    t('PQ08 K vorübergehend (Zonenzahl) ⇒ Runde 2 mit frischem Nachweis ⇒ Annahme; K und D aus derselben Runde',
        ($r['allow'] ?? null) === true && $r['report']['rounds'] === 2 && $r['report']['config_state'] === 'yes' && $count('rndc') === 2
        && $count('dig', 'a.test') === 1, $sum($r));
    $scene(['a.test' => $za], ['a.test' => ['soa:5']]);
    file_put_contents("$fake/rndc.rc", '1');
    $r = $pq('a.test', 6);
    t('PQ09 rndc status Exit-Code ≠ 0 (BIND gestört) ⇒ sofort 503 (Zeile 2), keine Wiederholung', ($r['allow'] ?? null) === false
        && $r['report']['row'] === 2 && $r['report']['config_reason'] === 'rndc_status_unparsable' && $r['report']['rounds'] === 1 && $count('rndc') === 1, $sum($r));
    $scene(['a.test' => $za], ['a.test' => ['servfail', 'soa:5']]);
    $r = $pq('a.test', 6, 14.5);   // TW − 10 s bereits erreicht
    t('PQ10 Restzeit reicht nicht ⇒ genau eine Runde, Ergebnis wie bisher (503)', ($r['allow'] ?? null) === false && $r['report']['rounds'] === 1
        && $count('dig', 'a.test') === 1, $sum($r));
    $scene(['a.test' => $za], ['a.test' => ['servfail', 'timeout', 'soa:5']]);
    $r = $pq('a.test', 6, 13.0);   // Fenster ≈ 1 s: Runde 2 (dig hängt) wird an der Abschnittsfrist abgebrochen
    t('PQ11 an der Abschnittsfrist abgeschnittene Runde ⇒ verworfen, letzte vollständige Runde (SERVFAIL) gilt, keine Annahme, Reserve eingehalten',
        ($r['allow'] ?? null) === false && $r['code'] === 'served_state_unknown' && $r['report']['rounds'] === 2 && $count('dig', 'a.test') === 2
        && $r['report']['served_reason'] === 'configured_not_served'
        && $r['wall'] < 2.2 && $r['rem'] >= VERIFY_PRE_RESERVE - 1.2, $sum($r));
    $scene(['a.test' => $za], ['a.test' => ['servfail', 'soa:9']]);
    $r = $pq('a.test', 6, 0.0, 'observe');
    t('PQ12 observe: Wiederholung wie enforce, Serial-Entscheidung mit unveränderter observe-Semantik (would_reject)',
        ($r['allow'] ?? null) === true && $r['code'] === 'stale_serial' && $r['report']['decision'] === 'would_reject' && $r['report']['rounds'] === 2, $sum($r));
}

exec('rm -rf ' . escapeshellarg($tmp));
echo "\nErgebnis: $pass bestanden, $fail fehlgeschlagen\n";
exit($fail === 0 ? 0 : 1);
