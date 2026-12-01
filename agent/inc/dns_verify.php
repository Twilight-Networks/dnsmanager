<?php
/**
 * Datei: inc/dns_verify.php
 * Zweck: Nachverifikation nach dem Reload (AS2b; docs/ARCHITECTURE_HISTORY.md Abschnitt 5g).
 *
 * - conf_sync (E107, E121): verified ⇔ K = ja, gültige verwaltete Datei und autoritative SOA mit der Serial dieser Datei;
 *   serial_differs nur aus der letzten vollständigen Runde; sonst unknown. Nie not_loaded (E77).
 * - zone_cleanup (E92, E122–E124): absent ⇔ Reload im selben Aufruf mit Exit-Code 0, K = nein und not_auth;
 *   still_served ⇔ autoritative SOA; sonst unknown. Zonennamen nur aus einem eindeutigen Konfigurationsnachweis vor der
 *   Änderung (E123).
 * - Polling (E106, E120): erste Runde unmittelbar nach dem Reload, danach 50 ms, verdoppelt bis höchstens 500 ms; Fenster
 *   höchstens 10 s nach Reload-Ende und nie über TW − 1 s hinaus (Abschnittsfrist, inc/proc.php). Je Runde höchstens eine
 *   Kontrollabfrage (Rundenspeicher in dnsServedState). Keine Beobachtung wird in eine spätere Runde übernommen.
 * - Die Nachverifikation ändert nie HTTP-Status, effect, message oder rollback (E107, E125).
 * - AS4b (E109): verifyLoadedOnce() – genau eine Runde derselben Bausteine ohne Polling für den lesenden Endpunkt
 *   zones/zone_verify; Cleanup meldet bei still_served zusätzlich served_serial aus der konkreten DNS-Beobachtung.
 *
 * Verwendet ausschließlich die AS2a-Bausteine aus inc/dns_state.php und inc/proc.php (DNS-Abfrage, strenger Parser,
 * Konfigurations- und Dateinachweis, Prozessfristen). Nur in den Modi observe/enforce verwendet (E101).
 * Die Datei definiert ausschließlich Funktionen und Konstanten (kein Seiteneffekt beim Einbinden).
 */

require_once __DIR__ . '/dns_state.php';

/** Polling-Fenster nach Reload-Ende (Sekunden, E106) */
const VERIFY_WINDOW = 10.0;
/** Antwortreserve vor TW (Sekunden, E120) */
const VERIFY_RESPONSE_RESERVE = 1.0;
/** Wartezeit nach der ersten Runde und Obergrenze der Verdopplung (Sekunden, E120) */
const VERIFY_BACKOFF_FIRST = 0.05;
const VERIFY_BACKOFF_MAX = 0.5;
/** Vorabnachweis im Cleanup: Eintrittsbedingung (Restzeit bis TW, Sekunden; E120) */
const VERIFY_PREPROOF_MIN_REMAINING = 20.0;
/**
 * Vorabnachweis im Cleanup: Zeit, die bis TW in jedem Fall für die AS2a-Schritte nach dem Nachweis frei bleibt
 * (Preflight 3 s + Reload 5 s + Antwortreserve 1 s + Nachlauf eines abgebrochenen Prozesses 1 s = 10 s). Der Nachweis
 * läuft mit der Abschnittsfrist TW − 10 s.
 */
const VERIFY_PREPROOF_RESERVE = AGENT_CAP_CHECKCONF + AGENT_CAP_RNDC_RELOAD + VERIFY_RESPONSE_RESERVE + AGENT_PROC_KILL_MAX;
/** Mindestrestzeit nach dem Vorabnachweis (Preflight + Reload + Antwortreserve); sonst wird das Ergebnis verworfen */
const VERIFY_PREPROOF_AFTER_MIN = AGENT_CAP_CHECKCONF + AGENT_CAP_RNDC_RELOAD + VERIFY_RESPONSE_RESERVE;
/**
 * B-M1-1 (E167): Höchstdauer der Beobachtung in der Vorher-Prüfung von zone_sync ab ihrem Beginn (erste Runde
 * eingeschlossen); Wiederholungen nur bei vorübergehendem Grund (E166).
 */
const VERIFY_PRE_WINDOW = 6.0;
/**
 * B-M1-1 (E167): Zeit, die bis TW in jedem Fall für die Schritte nach der Vorher-Prüfung frei bleibt (Preflight 3 s +
 * Reload 5 s + Antwortreserve 1 s + Nachlauf eines abgebrochenen Prozesses 1 s = 10 s, wie VERIFY_PREPROOF_RESERVE).
 */
const VERIFY_PRE_RESERVE = VERIFY_PREPROOF_RESERVE;
/** Gründe von D, die sich innerhalb des Aufrufs nicht ändern (Konfiguration der Kontrollzone bzw. Eltern-ACL) */
const VERIFY_D_STRUCTURAL = ['control_zone_missing', 'control_zone_own_acl', 'control_zone_managed', 'refused_with_parent'];

// ------------------------------------------------------------------------------------------------------------------
// Reine Funktionen (ohne Ein-/Ausgabe)
// ------------------------------------------------------------------------------------------------------------------

/** Wartezeit nach Runde $n (n ≥ 1): 50 ms, verdoppelt, höchstens 500 ms. */
function verifyBackoff(int $n): float {
    return min(VERIFY_BACKOFF_FIRST * (2 ** max(0, $n - 1)), VERIFY_BACKOFF_MAX);
}

/** Ende des Polling-Fensters: min(Reload-Ende + 10 s, TW − 1 s). */
function verifyPollDeadline(float $reloadEnd, float $tw): float {
    return min($reloadEnd + VERIFY_WINDOW, $tw - VERIFY_RESPONSE_RESERVE);
}

/** Vorübergehender Grund eines unbestimmbaren Konfigurationsnachweises (erneute Prüfung in der nächsten Runde)? */
function verifyConfigTransient(?string $reason): bool {
    return $reason !== null && ($reason === 'zone_count_mismatch' || $reason === 'rndc_status_unparsable'
        || preg_match('/_(timeout|not_started|error)$/D', $reason) === 1);
}

/**
 * B-M1-1 (E166, rein): Ist eine Beobachtung der Vorher-Prüfung (E103) nur vorübergehend unbestimmt – typisch während
 * BIND eine große Zone lädt (Messung M1)? Abschließend:
 *   - K unbestimmbar mit vorübergehendem Grund (verifyConfigTransient: zone_count_mismatch, *_timeout, *_not_started,
 *     *_error); nicht: rndc_status_unparsable – dnsConfigProof meldet so auch rndc status mit Exit-Code ≠ 0 (BIND nicht
 *     erreichbar); während eines Ladevorgangs liefert rndc status nach Messung M1 stets eine auswertbare Antwort –, *_rc,
 *     Format, nicht unterstützte Kontexte;
 *   - D unknown mit dns_timeout bzw. process_timeout (keine Antwort), configured_not_served nur bei SERVFAIL (die
 *     konfigurierte Zone lädt noch), control_zone_not_served nur, wenn die Kontrollabfrage mit Timeout bzw. SERVFAIL
 *     endete.
 * Nicht vorübergehend (sofortige Entscheidung wie bisher): Datei unlesbar (Zeile 1), connection_refused, REFUSED einer
 * konfigurierten Zone, strukturelle Gründe der Kontrollzone, Elternzonen-Gründe, unerwartete Antworten, Widersprüche
 * (Zeilen 4, 5) und jede eindeutige Beobachtung (Serial-Entscheidung, Zeilen 6–11). Ein vorübergehender Grund
 * rechtfertigt nur eine erneute Beobachtung, nie eine Annahme.
 */
function verifyPreTransient(array $f, array $k, array $d): bool {
    if ($f['state'] === 'unreadable') {
        return false;
    }
    if ($k['state'] === 'undeterminable') {
        return $k['reason'] !== 'rndc_status_unparsable' && verifyConfigTransient($k['reason']);
    }
    if ($d['state'] !== 'unknown') {
        return false;
    }

    return match ($d['reason']) {
        'dns_timeout', 'process_timeout' => true,
        'configured_not_served' => $d['rcode'] === 'SERVFAIL',
        'control_zone_not_served' => in_array($d['control_rcode'] ?? null, ['timeout', 'SERVFAIL'], true),
        default => false,
    };
}

/**
 * B-M1-1 (E165, rein): Ist eine Runde der Vorher-Prüfung vollständig (kein Schritt wegen der Frist nicht gestartet)?
 * Eine unvollständige Runde wird verworfen; es gilt die letzte vollständige Runde.
 */
function verifyPreRoundComplete(array $k, array $d): bool {
    return !verifyNotStarted($k['reason'] ?? null) && ($d['reason'] ?? null) !== 'dig_not_started';
}

/**
 * B-M1-1 (E167, rein): Ende des Wiederholungsfensters der Vorher-Prüfung oder null (keine weitere Runde):
 * min(Beginn + 6 s, TW − 10 s); null, wenn es nicht nach jetzt liegt.
 */
function verifyPreDeadline(float $start, float $tw, float $now): ?float {
    $end = min($start + VERIFY_PRE_WINDOW, $tw - VERIFY_PRE_RESERVE);

    return $end > $now ? $end : null;
}

/** Wurde ein Schritt wegen der Frist nicht gestartet (Runde unvollständig)? */
function verifyNotStarted(?string $reason): bool {
    return $reason !== null && str_ends_with($reason, '_not_started');
}

/** Dateizustand nur vorübergehend unbestimmt (named-checkzone innerhalb der Frist nicht abgeschlossen)? */
function verifyFileTransient(?array $f): bool {
    return $f !== null && $f['state'] === 'unreadable' && $f['reason'] === 'check_timeout';
}

/**
 * Polling-Steuerung: Runde 1 sofort, danach Wartezeiten nach verifyBackoff(); keine Runde beginnt nach $deadline, und
 * keine Wartezeit reicht über $deadline hinaus.
 *
 * @param callable $round fn(int $n): bool – true, wenn nichts mehr offen ist
 *
 * @return array{rounds: int, done: bool}
 */
function verifyPoll(float $deadline, callable $round, ?callable $now = null, ?callable $sleep = null): array {
    $now ??= static fn (): float => microtime(true);
    $sleep ??= static function (float $s): void {
        usleep((int)round($s * 1e6));
    };
    $n = 0;
    while ($now() < $deadline) {
        if ($round(++$n)) {
            return ['rounds' => $n, 'done' => true];
        }
        $wait = verifyBackoff($n);
        if ($now() + $wait >= $deadline) {
            break;
        }
        $sleep($wait);
    }

    return ['rounds' => $n, 'done' => false];
}

/**
 * Bewertung einer Runde in conf_sync (E121, R1–R3).
 *
 * @param array      $f          dnsZoneFileState() dieser Prüfsequenz
 * @param array|null $k          dnsZoneConfigState() aus einem nach dem Reload erzeugten Nachweis (null: nicht ermittelt)
 * @param bool       $kTransient K vorübergehend unbestimmbar
 * @param array|null $d          dnsServedState(), abgefragt nach K in dieser Runde (null: nicht abgefragt)
 *
 * @return array{final: bool, complete: bool, state: string, reason: ?string}
 *         final: Ergebnis steht fest (verified bzw. dauerhaft unknown); complete: Runde vollständig ausgeführt
 */
function verifyLoadedDecide(array $f, ?array $k, bool $kTransient, ?array $d): array {
    $r = static fn (bool $final, bool $complete, string $state, ?string $reason): array
        => ['final' => $final, 'complete' => $complete, 'state' => $state, 'reason' => $reason];
    if (verifyFileTransient($f)) {
        return $r(false, false, 'unknown', 'file_check_timeout');
    }
    if ($f['state'] !== 'valid') {
        return $r(true, true, 'unknown', 'file_' . $f['state']);
    }
    if ($k === null) {
        return $r(false, false, 'unknown', 'config_not_evaluated');
    }
    if ($k['state'] === 'undeterminable') {
        return $kTransient ? $r(false, !verifyNotStarted($k['reason']), 'unknown', 'config_' . $k['reason'])
            : $r(true, true, 'unknown', 'config_' . $k['reason']);
    }
    if ($k['state'] !== 'yes') {
        return $r(true, true, 'unknown', 'config_not_configured');
    }
    if ($d === null || verifyNotStarted($d['reason'])) {
        return $r(false, false, 'unknown', $d['reason'] ?? 'served_not_queried');
    }
    if ($d['state'] === 'served' && is_int($d['serial']) && is_int($f['serial'])) {
        return $d['serial'] === $f['serial'] ? $r(true, true, 'verified', null) : $r(false, true, 'serial_differs', null);
    }

    return $r(false, true, 'unknown', $d['reason'] ?? 'served_unknown');
}

/**
 * Bewertung einer Zone in einer Runde des Cleanups (E92, E124).
 *
 * @param bool  $reloadOk   Reload im selben Aufruf mit Exit-Code 0
 * @param array $k          dnsZoneConfigState() aus dem Nachweis dieser Runde (nach dem Reload)
 * @param bool  $kTransient Konfigurationsnachweis vorübergehend unbestimmbar
 * @param array $d          dnsServedState(), abgefragt nach K in dieser Runde
 *
 * @return array{final: bool, complete: bool, state: string, reason: ?string}
 */
function verifyRemovedDecide(bool $reloadOk, array $k, bool $kTransient, array $d): array {
    $r = static fn (bool $final, bool $complete, string $state, ?string $reason): array
        => ['final' => $final, 'complete' => $complete, 'state' => $state, 'reason' => $reason];
    if (verifyNotStarted($d['reason'])) {
        return $r(false, false, 'unknown', $d['reason']);
    }
    // Nachweis der Entfernung nur mit erfolgreichem Reload, K = nein und not_auth (E92)
    if ($reloadOk && $k['state'] === 'no' && $d['state'] === 'not_auth') {
        return $r(true, true, 'absent', $d['reason']);
    }
    // Zone nach dem Reload weiter konfiguriert bzw. dauerhaft unbestimmbar: absent ist in diesem Aufruf ausgeschlossen
    $settled = !$reloadOk || $k['state'] === 'yes' || ($k['state'] === 'undeterminable' && !$kTransient);
    $why = $k['state'] === 'yes' ? 'still_configured' : ($k['state'] === 'undeterminable' ? 'config_' . $k['reason'] : null);
    if ($d['state'] === 'served') {
        // R4: still_served nur aus der letzten vollständigen Runde – auch bei K = ja bzw. strukturell unbestimmbar weiter
        // prüfen. Fest nur ohne erfolgreichen Reload (E122: genau eine Runde nur mit SOA-Abfrage).
        return $r(!$reloadOk, true, 'still_served', $why);
    }
    if ($settled) {
        return $r(true, true, 'unknown', $why ?? ($d['reason'] ?? 'served_unknown'));
    }
    if ($k['state'] === 'no' && in_array($d['reason'], VERIFY_D_STRUCTURAL, true)) {
        return $r(true, true, 'unknown', $d['reason']);
    }

    return $r(false, !($kTransient && verifyNotStarted($k['reason'])), 'unknown', $why ?? ($d['reason'] ?? 'served_unknown'));
}

/**
 * Endergebnis nach R3/R4: ein festes Ergebnis gilt; sonst entscheidet die letzte vollständige Runde – serial_differs bzw.
 * still_served nur, wenn die letzte vollständige Runde sie zeigt; eine unbekannte letzte Runde ergibt unknown
 * (last_round_unknown); ohne vollständige Runde unknown (budget_exhausted).
 *
 * @return array{state: string, reason: ?string, last_reason?: ?string}
 */
function verifyFinalize(?array $final, ?array $lastComplete): array {
    if ($final !== null) {
        return ['state' => $final['state'], 'reason' => $final['reason']];
    }
    if ($lastComplete === null) {
        return ['state' => 'unknown', 'reason' => 'budget_exhausted'];
    }
    if (in_array($lastComplete['state'], ['serial_differs', 'still_served'], true)) {
        return ['state' => $lastComplete['state'], 'reason' => $lastComplete['reason']];
    }

    return ['state' => 'unknown', 'reason' => 'last_round_unknown', 'last_reason' => $lastComplete['reason']];
}

/**
 * Zonennamen verwaister .conf-Dateien aus einem Konfigurationsnachweis vor der Änderung (E123): Kandidat ist jede Zone mit
 * K = ja, deren verwaltete Datei genau zone_data_dir/db.<base> ist. Nur bei genau einem Kandidaten wird der Name
 * verwendet; keine Ableitung aus dem Dateinamen.
 *
 * E128 (E156): Der Name stammt aus der Zonenanweisung, deren file genau auf zone_data_dir/db.<base> auflöst; genau eine
 * solche Anweisung über ALLE Klassen und Namen einschließlich der Wurzel (mehrere ⇒ zone_name_ambiguous; Review Punkt 2),
 * und K mit genau diesem Pfad = ja (dnsZoneConfigState prüft dabei Klasse IN und dass db.<base> ein verwalteter Pfad
 * derselben Zone ist). Großbuchstaben und abschließender Punkt im Basisnamen werden so aufgelöst, ohne den Namen aus dem
 * Dateinamen abzuleiten. zone_cleanup.php entfernt nur Verwaiste mit aufgelöstem Namen (E159).
 *
 * @param array<int, string> $bases Basisnamen der verwaisten .conf-Dateien
 *
 * @return array<string, array{name: ?string, reason: ?string}>
 */
function verifyOrphanNames(array $config, array $proof, array $bases): array {
    $out = [];
    foreach ($bases as $base) {
        $base = (string)$base;
        if ($proof['state'] !== 'ok') {
            $out[$base] = ['name' => null, 'reason' => verifyNotStarted($proof['reason']) ? 'budget_exhausted' : 'config_undeterminable'];
            continue;
        }
        $target = verifyOrphanTarget($config, $base);
        $tr = verifyTargetRefs($proof, $target);
        if (!$tr['complete']) {
            // Nachreview E159: nicht auflösbarer file-Pfad in der Konfiguration ⇒ Referenzlage unbestimmt
            $out[$base] = ['name' => null, 'reason' => 'config_refs_unresolved'];
            continue;
        }
        $stmts = $tr['names'];
        if (count($stmts) > 1) {
            $out[$base] = ['name' => null, 'reason' => 'zone_name_ambiguous'];
            continue;
        }
        $out[$base] = $stmts !== [] && dnsZoneConfigState($config, $stmts[0], $proof, $target)['state'] === 'yes'
            ? ['name' => $stmts[0], 'reason' => null] : ['name' => null, 'reason' => 'zone_name_unresolved'];
    }

    return $out;
}

/** E128 (E156): verwalteter Pfad einer verwaisten .conf (Basisname ist bereits safeZoneName-konform) */
function verifyOrphanTarget(array $config, string $base): string {
    return rtrim((string)$config['zone_data_dir'], '/') . '/db.' . $base;
}

/**
 * E128 (E156, E159): Namen aller Zonenanweisungen (jede Klasse, auch die Wurzel ""), deren file auf $target auflöst.
 *
 * Nachreview E159: Ein file-Pfad, den dnsResolveConfPath() nicht eindeutig auflöst (relative Pfade mit „.“ bzw. „..“,
 * „//“, relativ ohne directory – BIND selbst akzeptiert solche Pfade), kann auf $target verweisen: complete = false.
 * Nachreview E162: ebenso ein nicht auflösbarer journal-Pfad.
 * Eine unvollständige Ermittlung ist nie „keine Referenz“.
 *
 * @return array{names: list<string>, complete: bool}
 */
function verifyTargetRefs(array $proof, string $target): array {
    $stmts = [];
    $complete = true;
    foreach ($proof['zones'] as $z) {
        foreach ($z[2]['file'] ?? [] as $f) {
            $resolved = dnsResolveConfPath((string)$f, $proof['directory']);
            if ($resolved === null) {
                $complete = false;
            } elseif ($resolved === $target) {
                $stmts[] = $z[0];
                break;
            }
        }
        // Nachreview E162: auch journal-Pfade müssen eindeutig auflösbar sein (fail-closed; die Namenszuordnung nach
        // E156 bleibt bei file)
        foreach ($z[2]['journal'] ?? [] as $f) {
            if (dnsResolveConfPath((string)$f, $proof['directory']) === null) {
                $complete = false;
            }
        }
    }

    return ['names' => $stmts, 'complete' => $complete];
}

/**
 * E164 (rein): Fehlerzeilen eines gescheiterten named-checkconf den Sentinels zuordnen. Zuordenbar ist eine Zeile
 * "<datei>:<zeile>: …", deren Datei auf eine Kandidaten-.conf auflöst (sie trägt den Sentinel). Jede andere Zeile – oder
 * gar keine – macht das Ergebnis nicht zuordenbar; dann werden alle Kandidaten behalten. Die Zeilen selbst werden weder
 * gespeichert noch zurückgegeben.
 *
 * @param array<string, string> $candConfs Basisname ⇒ Pfad der Kandidaten-.conf
 * @param callable|null         $real      realpath-Ersatz (reine Tests)
 *
 * @return array{included: string[], unattributed: bool}
 */
function verifySentinelAttribution(string $out, array $candConfs, ?callable $real = null): array {
    $real ??= static fn (string $p): string|false => @realpath($p);
    $byPath = [];
    foreach ($candConfs as $base => $path) {
        $r = $real($path);
        $byPath[$r !== false ? $r : $path] = (string)$base;
    }
    $inc = [];
    $un = false;
    $lines = 0;
    foreach (preg_split('/\r?\n/', $out) as $line) {
        if (trim($line) === '') {
            continue;
        }
        $lines++;
        if (preg_match('/^(.+?):(\d+): /', $line, $m) !== 1) {
            $un = true;
            continue;
        }
        $r = $real($m[1]);
        $key = $r !== false ? $r : $m[1];
        if (isset($byPath[$key])) {
            $inc[$byPath[$key]] = true;
        } else {
            $un = true;
        }
    }

    return ['included' => array_keys($inc), 'unattributed' => $un || $lines === 0 || $inc === []];
}

/**
 * E162 (rein): alle absoluten Pfadangaben (Zeichenketten mit führendem "/") der Anweisungen.
 *
 * @return string[]
 */
function verifyConfigPaths(array $stmts): array {
    $out = [];
    foreach ($stmts as $s) {
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', (string)$s['text'], $m);
        foreach ($m[1] as $q) {
            $q = stripcslashes($q);
            if ($q !== '' && $q[0] === '/') {
                $out[$q] = true;
            }
        }
    }

    return array_keys($out);
}

/** E162: realpath und [dev, ino] einer Pfadangabe (Symlinks aufgelöst) */
function verifyFileId(string $path): array {
    clearstatcache(true, $path);
    $real = @realpath($path);
    $st = @stat($path);

    return ['real' => $real === false ? null : $real, 'id' => $st === false ? null : [(int)$st['dev'], (int)$st['ino']]];
}

/**
 * E162 (rein mit $fileId): Verweist eine Pfadangabe der Konfiguration – direkt, über einen Symlink oder als Hardlink –
 * auf die .conf bzw. db.<base> eines Kandidaten (Identitäten vor dem Ersetzen ermittelt)?
 *
 * @param array{conf: string, db: string, ids: array<int, array{int, int}>} $ident
 */
function verifyIdentityShared(array $paths, array $ident, callable $fileId): bool {
    foreach ($paths as $p) {
        if ($p === $ident['conf'] || $p === $ident['db']) {
            return true;
        }
        $f = $fileId($p);
        if ($f['real'] !== null && ($f['real'] === $ident['conf'] || $f['real'] === $ident['db'])) {
            return true;
        }
        if ($f['id'] !== null && in_array($f['id'], $ident['ids'], true)) {
            return true;
        }
    }

    return false;
}

/**
 * Nachreview E159, E160/E161/E164: effektive Konfiguration nach dem Schreiben der Kandidaten-zones.conf und dem Setzen der
 * Sentinels – ein Aufruf named-checkconf -p OHNE -x (E161: Geheimnisse werden mitverglichen). Die Ausgabe bleibt im
 * Speicher und wird nie zurückgegeben oder protokolliert; scheitert die Prüfung, werden nur die Fehlerzeilen den
 * Sentinels zugeordnet (E164).
 *
 * @param array<string, string> $candConfs Basisname ⇒ Pfad der Kandidaten-.conf
 *
 * @return array{state: string, reason: ?string, zones: array, directory: ?string, stmts: array, included: string[], unattributed: bool}
 */
function verifyZonesNow(array $config, array $candConfs = []): array {
    $fail = static fn (string $r, array $inc = [], bool $un = true): array => ['state' => 'undeterminable', 'reason' => $r,
        'zones' => [], 'directory' => null, 'stmts' => [], 'included' => $inc, 'unattributed' => $un];
    $checkconf = (string)($config['bind_named_checkconf'] ?? '/usr/bin/named-checkconf');
    $conf = (string)($config['bind_named_conf_path'] ?? '/etc/bind/named.conf');
    $x = agentRunProcess([$checkconf, '-p', $conf], AGENT_CAP_CHECKCONF);
    if ($x['status'] !== 'ok') {
        return $fail('checkconf_print_' . $x['status']);
    }
    if ($x['exit_code'] !== 0) {
        $a = verifySentinelAttribution($x['output'], $candConfs);
        unset($x);
        return $fail('checkconf_print_rc', $a['included'], $a['unattributed']);
    }
    $px = dnsParseCheckconf($x['output']);
    unset($x);
    if (!$px['ok']) {
        return $fail('checkconf_print_format');
    }
    $dirs = $px['options']['directory'] ?? [];
    if (count($dirs) !== 1 || ($directory = dnsResolveConfPath($dirs[0], null)) === null) {
        return $fail('directory_unresolved');
    }

    return ['state' => 'ok', 'reason' => null, 'zones' => $px['zones'], 'directory' => $directory, 'stmts' => $px['stmts'],
        'included' => [], 'unattributed' => false];
}

/**
 * Nachreview E159, E160–E164 (rein mit $fileId): Entfernungsnachweis am nachgestellten Endzustand. Ein Include ist kein
 * Herkunftsnachweis; geprüft wird der Zustand, den das Entfernen herstellt: zones.conf ohne die Includes der Kandidaten
 * und ihre .conf durch einen Sentinel ersetzt (E160).
 *   - Prüfung gescheitert: Fehler eindeutig Sentinels zugeordnet ⇒ genau diese Kandidaten orphan_still_included (noch
 *     irgendwo eingebunden, auch verschachtelt oder per Glob); sonst alle behalten (E164);
 *   - keine Anweisung (jede Klasse) referenziert db.<base>; alle file-Pfade eindeutig auflösbar; die nachgewiesene Zone
 *     eines Kandidaten nach Regel a ist entfallen;
 *   - keine Pfadangabe (absolut bzw. relative file-/journal-Pfade nach Auflösung gegen directory) verweist direkt, per
 *     Symlink oder Hardlink auf .conf bzw. db.<base> (E162);
 *   - E161: alle Anweisungen der obersten Ebene sind textgleich (ohne Maskierung) mit denen vor der Änderung, abzüglich
 *     genau der erwarteten Zonenanweisungen der Kandidaten nach Regel a (Reihenfolge erhalten).
 *
 * @param array $pre    Vorabnachweis (zones, directory, stmts; vor der Änderung)
 * @param array $post   verifyZonesNow() am nachgestellten Endzustand
 * @param array<string, ?string> $remove Basisname => nachgewiesener Zonenname (Regel a) bzw. null (Regel b)
 * @param array<string, array> $ident Basisname ⇒ Identitäten (cleanupIdent)
 *
 * @return array<string, string> Basisname => Grund für nicht bestätigte Kandidaten (leer: alle bestätigt)
 */
function verifyRemovalDecide(array $config, array $pre, array $post, array $remove, array $ident = [], ?callable $fileId = null): array {
    $all = static fn (string $why): array => array_fill_keys(array_map('strval', array_keys($remove)), $why);
    if ($post['state'] !== 'ok') {
        $inc = $post['included'] ?? [];
        if (($post['reason'] ?? null) === 'checkconf_print_rc' && empty($post['unattributed']) && $inc !== []
            && array_diff($inc, array_map('strval', array_keys($remove))) === []) {
            return array_fill_keys($inc, 'orphan_still_included');
        }
        return $all(verifyNotStarted($post['reason']) ? 'budget_exhausted' : 'config_undeterminable');
    }
    if (!isset($pre['stmts']) || !is_array($pre['stmts'])) {
        return $all('config_undeterminable');
    }
    $fileId ??= 'verifyFileId';
    $present = [];
    foreach ($post['zones'] as $z) {
        $present[$z[1] . ' ' . $z[0]] = true;
    }
    $paths = verifyConfigPaths($post['stmts']);
    // Review E162: relative file- bzw. journal-Pfade nach Auflösung gegen directory ebenfalls prüfen (unauflösbare machen
    // die Referenzlage ohnehin unbestimmt)
    foreach ($post['zones'] as $z) {
        foreach (['file', 'journal'] as $opt) {
            foreach ($z[2][$opt] ?? [] as $f) {
                $r = dnsResolveConfPath((string)$f, $post['directory']);
                if ($r !== null && !in_array($r, $paths, true)) {
                    $paths[] = $r;
                }
            }
        }
    }
    $fail = [];
    foreach ($remove as $base => $name) {
        $base = (string)$base;
        $refs = verifyTargetRefs($post, verifyOrphanTarget($config, $base));
        if (!$refs['complete']) {
            $fail[$base] = 'config_refs_unresolved';
        } elseif ($refs['names'] !== [] || ($name !== null && isset($present['IN ' . $name]))) {
            $fail[$base] = $name !== null ? 'orphan_origin_unproven' : 'orphan_still_referenced';
        } elseif (isset($ident[$base]) && verifyIdentityShared($paths, $ident[$base], $fileId)) {
            $fail[$base] = 'file_identity_shared';
        } elseif (!isset($ident[$base])) {
            $fail[$base] = 'config_undeterminable';
        }
    }
    if ($fail !== []) {
        return $fail;
    }
    // E161: erwarteter Endzustand = Anweisungen vorher ohne genau die Zonenanweisungen der Kandidaten nach Regel a
    $drop = [];
    foreach ($remove as $base => $name) {
        if ($name === null) {
            continue;
        }
        $target = verifyOrphanTarget($config, (string)$base);
        $hits = [];
        foreach ($pre['stmts'] as $i => $s) {
            $z = $s['zone'] !== null ? ($pre['zones'][$s['zone']] ?? null) : null;
            if ($z === null || $z[0] !== $name || $z[1] !== 'IN') {
                continue;
            }
            foreach ($z[2]['file'] ?? [] as $f) {
                if (dnsResolveConfPath((string)$f, $pre['directory']) === $target) {
                    $hits[] = $i;
                    break;
                }
            }
        }
        if (count($hits) !== 1 || isset($drop[$hits[0]])) {
            return $all('config_change_unexpected');
        }
        $drop[$hits[0]] = true;
    }
    $expected = [];
    foreach ($pre['stmts'] as $i => $s) {
        if (!isset($drop[$i])) {
            $expected[] = $s['text'];
        }
    }
    $actual = array_map(static fn (array $s): string => $s['text'], $post['stmts']);

    return $expected === $actual ? [] : $all('config_change_unexpected');
}

/**
 * Nachreview E159, E160: Entfernungsnachweis nach dem Schreiben der Kandidaten-zones.conf und dem Setzen der Sentinels
 * (unter der Agent-Sperre). Läuft nur mit ausreichender Restzeit und mit eigener Abschnittsfrist, die Reload und Antwort
 * ihr Budget lässt; sonst fail-closed.
 *
 * @return array<string, string> wie verifyRemovalDecide()
 */
function verifyRemovalProof(array $config, array $pre, array $remove, array $ident): array {
    $keep = AGENT_CAP_RNDC_RELOAD + VERIFY_RESPONSE_RESERVE + AGENT_PROC_KILL_MAX;
    if (agentRemaining() < $keep + AGENT_PROC_MIN_RUNTIME) {
        return array_fill_keys(array_map('strval', array_keys($remove)), 'budget_exhausted');
    }
    $candConfs = array_map(static fn (array $i): string => $i['conf'], $ident);
    $post = agentWithSectionDeadline(agentWorkDeadline() - $keep, static fn (): array => verifyZonesNow($config, $candConfs));

    return verifyRemovalDecide($config, $pre, $post, $remove, $ident);
}

// ------------------------------------------------------------------------------------------------------------------
// Abläufe (unter der Agent-Sperre, E119)
// ------------------------------------------------------------------------------------------------------------------

/** Verifikationsobjekt von conf_sync ohne DNS-Abfrage (z. B. gescheiterter Reload, E122). */
function verifyLoadedNotAttempted(string $zoneName, string $reason): array {
    return ['state' => 'unknown', 'reason' => $reason, 'zone' => dnsNormName($zoneName), 'file_serial' => null,
        'file_sha256' => null, 'served_serial' => null, 'served_rcode' => null, 'served_reason' => null,
        'config_state' => null, 'config_reason' => null, 'rounds' => 0, 'elapsed_ms' => 0, 'window_ms' => 0,
        'observations' => ['complete_rounds' => 0, 'serial_differs' => 0, 'unknown' => 0, 'last_served_serial' => null]];
}

/**
 * Nachverifikation in conf_sync nach erfolgreichem Reload (E107, E121).
 *
 * @param float $reloadEnd Ende von rndc reload (Unix-Zeit)
 */
function verifyLoaded(array $config, string $zoneName, float $reloadEnd): array {
    $t0 = microtime(true);
    $deadline = verifyPollDeadline($reloadEnd, agentWorkDeadline());
    $v = verifyLoadedNotAttempted($zoneName, 'budget_exhausted');
    $v['window_ms'] = (int)round(max(0.0, $deadline - $reloadEnd) * 1000);
    $zone = $v['zone'];
    if ($zone === null) {
        $v['reason'] = 'zone_name_invalid';
        return $v;
    }
    // Verwaltete Datei wie in zone_sync aus dem Namen der Anfrage (Dateiname); K und D mit dem normalisierten Namen, K
    // prüft gegen genau diesen Pfad (E128, E155)
    $path = dnsManagedZonePath($config, $zoneName);
    $f = null;
    $proof = null;
    $k = null;
    $kTransient = false;
    $final = null;
    $last = null;
    $obs = &$v['observations'];

    $round = static function (int $n) use ($config, $zone, $path, &$f, &$proof, &$k, &$kTransient, &$final, &$last, &$obs): bool {
        // R1: Datei einmal (erneut nur bei abgebrochener Prüfung), K aus einem Nachweis nach dem Reload (erneut nur bei
        // vorübergehendem Grund), D in dieser Runde nach K
        if ($f === null || verifyFileTransient($f)) {
            $f = dnsZoneFileState($config, $zone, $path);
            unset($f['bytes']);
        }
        $d = null;
        if (!verifyFileTransient($f) && $f['state'] === 'valid') {
            if ($k === null || $kTransient) {
                $proof = dnsConfigProof($config, true);
                // E128 (E155): K gegen denselben verwalteten Pfad wie der Dateizustand (Schreibweise der Anfrage)
                $k = dnsZoneConfigState($config, $zone, $proof, $path);
                $kTransient = $k['state'] === 'undeterminable' && verifyConfigTransient($k['reason']);
            }
            if ($k['state'] === 'yes') {
                $d = dnsServedState($config, $zone, $k, $proof);
            }
        }
        $o = verifyLoadedDecide($f, $k, $kTransient, $d) + ['f' => $f, 'k' => $k, 'd' => $d];
        if ($o['complete']) {
            $obs['complete_rounds']++;
            if ($o['state'] === 'serial_differs') {
                $obs['serial_differs']++;
            } elseif ($o['state'] === 'unknown') {
                $obs['unknown']++;
            }
            if (($d['state'] ?? null) === 'served') {
                $obs['last_served_serial'] = $d['serial'];
            }
        }
        if ($o['final']) {
            $final = $o;
            return true;
        }
        if ($o['complete']) {
            $last = $o;
        }
        return false;
    };
    $p = agentWithSectionDeadline($deadline, static fn (): array => verifyPoll($deadline, $round));

    $decisive = $final ?? $last;
    $v = verifyFinalize($final, $last) + $v;
    $v['rounds'] = $p['rounds'];
    $v['elapsed_ms'] = (int)round((microtime(true) - $t0) * 1000);
    if ($decisive !== null) {
        $v['file_serial'] = $decisive['f']['serial'] ?? null;
        $v['file_sha256'] = $decisive['f']['sha256'] ?? null;
        $v['config_state'] = $decisive['k']['state'] ?? null;
        $v['config_reason'] = $decisive['k']['reason'] ?? null;
        $v['served_serial'] = $decisive['d']['serial'] ?? null;
        $v['served_rcode'] = $decisive['d']['rcode'] ?? null;
        $v['served_reason'] = $decisive['d']['reason'] ?? null;
    }
    if ($v['state'] !== 'verified') {
        error_log(sprintf('[verify] conf_sync %s: %s (%s), Runden %d, %d ms', $zone, $v['state'], (string)$v['reason'], $v['rounds'], $v['elapsed_ms']));
    }

    return $v;
}

/**
 * Vorabnachweis im Cleanup (E120, E123): Zonennamen der verwaisten Dateien aus dem Konfigurationsnachweis vor der
 * Änderung. Läuft nur mit mindestens 20 s Restzeit und mit der Abschnittsfrist TW − 10 s, sodass Preflight, Reload und
 * Antwort des Cleanups ihr AS2a-Budget behalten. Reicht die Zeit nicht, bleiben die Namen offen (budget_exhausted).
 *
 * @param array<int, string> $bases
 *
 * @return array{names: array<string, array{name: ?string, reason: ?string}>, proof: array,
 *               refs?: array<string, ?int>, pre?: array{zones: array, directory: ?string}}
 *         refs (E159, nur mit gültigem Nachweis): Zahl der Zonenanweisungen je Basisname, deren file auf db.<base> auflöst;
 *         null bei nicht vollständig auflösbaren file-Pfaden. pre: Zonenanweisungen und (E161) alle Anweisungen ohne
 *         Maskierung vor der Änderung (Entfernungsnachweis; enthält Geheimnisse – nie protokollieren oder zurückgeben).
 */
function verifyCleanupNames(array $config, array $bases): array {
    $t0 = microtime(true);
    $open = static function (string $reason) use ($bases): array {
        $o = [];
        foreach ($bases as $b) {
            $o[(string)$b] = ['name' => null, 'reason' => $reason];
        }
        return $o;
    };
    $meta = static fn (string $state, ?string $reason): array => ['state' => $state, 'reason' => $reason,
        'ms' => (int)round((microtime(true) - $t0) * 1000), 'remaining_ms' => (int)round(agentRemaining() * 1000)];

    if (agentRemaining() < VERIFY_PREPROOF_MIN_REMAINING) {
        return ['names' => $open('budget_exhausted'), 'proof' => $meta('skipped', 'budget_exhausted')];
    }
    // E161: ohne Maskierung (-p ohne -x); die Anweisungen bleiben im Speicher (Vergleich im Entfernungsnachweis)
    $proof = agentWithSectionDeadline(agentWorkDeadline() - VERIFY_PREPROOF_RESERVE,
        static fn (): array => dnsConfigProof($config, true, true));
    // Dynamische Prüfung danach: Ist die Reserve für Preflight, Reload und Antwort nicht mehr sicher vorhanden, wird das
    // Ergebnis verworfen (kein Ersatznachweis)
    if (agentRemaining() < VERIFY_PREPROOF_AFTER_MIN) {
        return ['names' => $open('budget_exhausted'), 'proof' => $meta('discarded', 'budget_exhausted')];
    }
    if ($proof['state'] !== 'ok') {
        $reason = verifyNotStarted($proof['reason']) ? 'budget_exhausted' : 'config_undeterminable';
        return ['names' => $open($reason), 'proof' => $meta('undeterminable', $proof['reason'])];
    }

    // E159: Zahl der Zonenanweisungen je verwaistem Pfad (nur mit gültigem Nachweis und vollständig auflösbaren Pfaden;
    // sonst null bzw. kein Eintrag) und die Zonenanweisungen vor der Änderung (Vergleich im Herkunftsnachweis)
    $refs = [];
    foreach ($bases as $b) {
        $r = verifyTargetRefs($proof, verifyOrphanTarget($config, (string)$b));
        $refs[(string)$b] = $r['complete'] ? count($r['names']) : null;
    }

    return ['names' => verifyOrphanNames($config, $proof, $bases), 'proof' => $meta('ok', null), 'refs' => $refs,
        'pre' => ['zones' => $proof['zones'], 'directory' => $proof['directory'], 'stmts' => $proof['stmts'] ?? null]];
}

/**
 * Nachweis der Entfernung im Cleanup (E92, E122, E124).
 *
 * @param array<string, array{name: ?string, reason: ?string}> $names Ergebnis von verifyCleanupNames()
 * @param string                                               $reloadStatus agentReloadTimed()['status']
 *
 * @return array{zones: array<string, array{name: ?string, served: string, served_reason: ?string}>, meta: array}
 */
function verifyRemoved(array $config, array $names, string $reloadStatus, float $reloadEnd): array {
    $t0 = microtime(true);
    $deadline = verifyPollDeadline($reloadEnd, agentWorkDeadline());
    $reloadOk = $reloadStatus === 'ok';
    $zones = [];
    $pending = [];
    foreach ($names as $base => $n) {
        $zones[(string)$base] = ['name' => $n['name'], 'served' => 'unknown', 'served_reason' => $n['reason']];
        if ($n['name'] !== null) {
            $pending[(string)$base] = $n['name'];
        }
    }
    $final = [];
    $last = [];
    $controlQueries = 0;
    $rounds = 0;

    if ($pending !== [] && !$reloadOk) {
        // E122: eine Runde nur mit SOA-Abfrage – still_served nachweisbar, absent nie; kein K, keine Kontrollabfrage
        $rounds = 1;
        agentWithSectionDeadline($deadline, static function () use ($config, $pending, $reloadStatus, &$final): void {
            foreach ($pending as $base => $name) {
                if (agentRemaining() < AGENT_PROC_MIN_RUNTIME) {
                    $final[$base] = ['state' => 'unknown', 'reason' => 'budget_exhausted'];
                    continue;
                }
                $r = dnsQuery($config, $name);
                $soa = dnsAuthoritativeSoa($r, $name);
                $final[$base] = $soa !== null
                    ? ['state' => 'still_served', 'reason' => 'reload_' . $reloadStatus, 'serial' => $soa]
                    : ['state' => 'unknown', 'reason' => verifyNotStarted($r['reason']) ? 'budget_exhausted' : 'reload_' . $reloadStatus];
            }
        });
    } elseif ($pending !== []) {
        $proof = null;
        $kTransient = false;
        $round = static function (int $n) use ($config, &$pending, &$proof, &$kTransient, &$final, &$last, &$controlQueries): bool {
            if ($proof === null || $kTransient) {
                $proof = dnsConfigProof($config, true);
                $kTransient = $proof['state'] !== 'ok' && verifyConfigTransient($proof['reason']);
            }
            // Rundenspeicher der Kontrollzone: neu je Runde, gebunden an den Nachweis dieser Runde
            $cache = [];
            foreach ($pending as $base => $name) {
                // E128 (E156): K mit dem verwalteten Pfad der verwaisten .conf
                $k = dnsZoneConfigState($config, $name, $proof, verifyOrphanTarget($config, (string)$base));
                $d = dnsServedState($config, $name, $k, $proof, $cache);
                $o = verifyRemovedDecide(true, $k, $kTransient, $d);
                if ($o['state'] === 'still_served') {
                    // AS4b: ausgelieferte Serial der konkreten DNS-Beobachtung dieser Runde
                    $o['serial'] = is_int($d['serial'] ?? null) ? $d['serial'] : null;
                }
                if ($o['final']) {
                    $final[$base] = $o;
                    unset($pending[$base]);
                } elseif ($o['complete']) {
                    $last[$base] = $o;
                }
                // R4: eine unvollständige Runde (Schritt wegen der Frist nicht gestartet) ersetzt die letzte vollständige nicht
            }
            $controlQueries += $cache['control_queries'] ?? 0;
            return $pending === [];
        };
        $p = agentWithSectionDeadline($deadline, static fn (): array => verifyPoll($deadline, $round));
        $rounds = $p['rounds'];
    }

    $notAbsent = 0;
    foreach ($zones as $base => &$z) {
        if ($z['name'] === null) {
            $notAbsent++;
            continue;
        }
        $res = verifyFinalize($final[$base] ?? null, $last[$base] ?? null);
        $z['served'] = $res['state'];
        $z['served_reason'] = $res['reason'] === 'last_round_unknown' ? 'last_round_unknown:' . ($res['last_reason'] ?? '') : $res['reason'];
        if ($res['state'] === 'still_served') {
            // AS4b (O6, additiv): nur aus der entscheidenden Beobachtung; unbekannt bleibt null (kein erfundener Wert)
            $src = $final[$base] ?? $last[$base] ?? null;
            $z['served_serial'] = is_int($src['serial'] ?? null) ? $src['serial'] : null;
        }
        if ($res['state'] !== 'absent') {
            $notAbsent++;
        }
    }
    unset($z);
    $meta = ['rounds' => $rounds, 'elapsed_ms' => (int)round((microtime(true) - $t0) * 1000),
        'window_ms' => (int)round(max(0.0, $deadline - $reloadEnd) * 1000), 'control_queries' => $controlQueries];
    if ($notAbsent > 0) {
        error_log(sprintf('[verify] zone_cleanup: %d von %d Zonen ohne Nachweis der Entfernung, Runden %d, %d ms', $notAbsent, count($zones), $rounds, $meta['elapsed_ms']));
    }

    return ['zones' => $zones, 'meta' => $meta];
}

// ------------------------------------------------------------------------------------------------------------------
// Einzige Aufrufpunkte in den Endpunkten. Die AS1-Regression ersetzt ausschließlich diese Funktionen in ihrer
// Sandbox-Kopie des Agenten (dort gibt es keinen passenden BIND); der Produktionscode hat keinen Schalter.
// ------------------------------------------------------------------------------------------------------------------

/**
 * AS4b (E109): genau eine Runde der Nachverifikation ohne Polling für zones/zone_verify (rein lesend, unter der
 * gemeinsamen Agent-Sperre). Dieselben Bausteine und Entscheidungen wie verifyLoaded(); eine einzelne vollständige Runde
 * ist die letzte vollständige Runde (R3/R4).
 */
function verifyLoadedOnce(array $config, string $zoneName): array {
    $t0 = microtime(true);
    $v = verifyLoadedNotAttempted($zoneName, 'budget_exhausted');
    $zone = $v['zone'];
    if ($zone === null) {
        $v['reason'] = 'zone_name_invalid';
        return $v;
    }
    $path = dnsManagedZonePath($config, $zoneName);
    $o = agentWithSectionDeadline(agentWorkDeadline() - VERIFY_RESPONSE_RESERVE, static function () use ($config, $zone, $path): array {
        $f = dnsZoneFileState($config, $zone, $path);
        unset($f['bytes']);
        $k = null;
        $kTransient = false;
        $d = null;
        if (!verifyFileTransient($f) && $f['state'] === 'valid') {
            $proof = dnsConfigProof($config, true);
            $k = dnsZoneConfigState($config, $zone, $proof, $path);   // E128 (E155)
            $kTransient = $k['state'] === 'undeterminable' && verifyConfigTransient($k['reason']);
            if ($k['state'] === 'yes') {
                $d = dnsServedState($config, $zone, $k, $proof);
            }
        }
        return verifyLoadedDecide($f, $k, $kTransient, $d) + ['f' => $f, 'k' => $k, 'd' => $d];
    });
    $v = verifyFinalize($o['final'] ? $o : null, $o['complete'] ? $o : null) + $v;
    $v['rounds'] = 1;
    $v['elapsed_ms'] = (int)round((microtime(true) - $t0) * 1000);
    $v['file_serial'] = $o['f']['serial'] ?? null;
    $v['file_sha256'] = $o['f']['sha256'] ?? null;
    $v['config_state'] = $o['k']['state'] ?? null;
    $v['config_reason'] = $o['k']['reason'] ?? null;
    $v['served_serial'] = $o['d']['serial'] ?? null;
    $v['served_rcode'] = $o['d']['rcode'] ?? null;
    $v['served_reason'] = $o['d']['reason'] ?? null;

    return $v;
}

function agentVerifyOnce(array $config, string $zoneName): array {
    return verifyLoadedOnce($config, $zoneName);
}

function agentVerifyLoaded(array $config, string $zoneName, float $reloadEnd): array {
    return verifyLoaded($config, $zoneName, $reloadEnd);
}

/** Nachreview E159, E160: Einstiegspunkt des Entfernungsnachweises (die AS1-Regression ersetzt ihn in ihrer Kopie) */
function agentRemovalProof(array $config, array $pre, array $remove, array $ident): array {
    return verifyRemovalProof($config, $pre, $remove, $ident);
}

function agentCleanupNames(array $config, array $bases): array {
    return verifyCleanupNames($config, $bases);
}

function agentVerifyRemoved(array $config, array $names, string $reloadStatus, float $reloadEnd): array {
    return verifyRemoved($config, $names, $reloadStatus, $reloadEnd);
}
