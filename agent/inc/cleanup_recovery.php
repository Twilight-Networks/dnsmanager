<?php
/**
 * Datei: inc/cleanup_recovery.php
 * Zweck: E160–E164 (Nachreview E159, docs/ARCHITECTURE_HISTORY.md E159–E164) – Entfernungsnachweis des Cleanups mit
 *        Sentinel am ursprünglichen Pfad, dauerhaftem Wiederherstellungsbereich und Journal; Wiederherstellung nach einem
 *        Abbruch unter der gemeinsamen Agent-Sperre (E163).
 *
 * E160 (nur observe/enforce): Vor dem Entfernen einer verwaisten .conf wird der Zustand nach dem Entfernen an Ort und
 * Stelle nachgestellt: Die Originaldatei wird gesichert und ihr Pfad durch einen Sentinel ersetzt, der in jedem
 * Include-Kontext von BIND ungültig ist (unbekanntes Schlüsselwort und nicht geschlossener Kommentar). Bindet irgendein
 * Include – direkt, verschachtelt, über einen Glob – den Pfad noch ein, scheitert named-checkconf; die Trefferbedingungen
 * aller Includes bleiben dabei erhalten, weil der Pfad selbst bestehen bleibt.
 *
 * Wiederherstellungsbereich <zone_data_dir>/.dnsmanager-recovery (Eigentümer Agent, 0700; vor jeder Verwendung geprüft):
 *   - journal: Kopfzeile + JSON (op, state prepared|committed, zones.conf, Kandidaten mit Rechten und Dateiidentitäten,
 *     commit = endgültig zu entfernende Basisnamen);
 *   - <op>.<base>.conf.bak / <op>.zones.conf.bak: Kopfzeile + JSON (Prüfsumme, Größe, Rechte) + Originalinhalt.
 * Jede Datei des Bereichs beginnt mit einer Kopfzeile, die BIND als unbekanntes Schlüsselwort ablehnt – erfasst ein Glob
 * eine Sicherung, scheitert die Prüfung, statt die Sicherung als Konfiguration zu lesen. Leere Temp-Dateien (Abbruch
 * zwischen Anlegen und Schreiben) gelten ausdrücklich nicht als ungültig; sie werden nur über ihren Namen erkannt und
 * entfernt.
 *
 * Ablauf (zone_cleanup, unter der Agent-Sperre): Sicherungen und Journal (prepared) dauerhaft schreiben → zones.conf
 * schreiben, Preflight → Sentinels setzen → Nachweis (dns_verify.php) → Festschreibpunkt: Journal committed (Datei-fsync,
 * rename, Verzeichnis-fsync) → db.<base> und Sentinel entfernen → Sicherungen, Journal und Bereich entfernen.
 * Vor dem Festschreibpunkt stellt jede Wiederherstellung den alten Zustand her (zones.conf, Originaldateien), danach wird
 * die Entfernung abgeschlossen. Ein fehlender Originalpfad gilt nur nach dem Festschreibpunkt als Abschluss.
 *
 * E163: agentCleanupRecover() läuft am Anfang jedes schreibenden Endpunkts unter der Agent-Sperre in allen Modi (auch off;
 * ohne Bereich nur eine Existenzprüfung). Sie prüft zuerst vollständig und ändert nur bei eindeutig rekonstruierbarem
 * Zustand; sonst fail-closed (Protokoll, Sicherungen bleiben). Sie ist idempotent und übersteht einen erneuten Abbruch:
 * Journal und Sicherungen werden erst entfernt, wenn alle Dateien dauerhaft im Zielzustand sind.
 *
 * Geheimnisse: Diese Datei liest nur Dateien des Cleanups (keine named-checkconf-Ausgabe). Protokolliert werden nur
 * Vorgangskennung, Basisnamen, Pfade und Gründe – nie Dateiinhalte.
 *
 * Die Datei definiert ausschließlich Funktionen und Konstanten (kein Seiteneffekt beim Einbinden).
 */

const CLEANUP_AREA = '.dnsmanager-recovery';
const CLEANUP_JOURNAL = 'journal';
const CLEANUP_JOURNAL_HEAD = 'dnsmanager-e160-journal v1;';
const CLEANUP_BACKUP_HEAD = 'dnsmanager-e160-backup v1;';
const CLEANUP_SENTINEL_TAG = 'dnsmanager-e160-sentinel';

/** Wiederherstellungsbereich (E160) */
function cleanupAreaPath(array $config): string {
    return rtrim((string)$config['zone_data_dir'], '/') . '/' . CLEANUP_AREA;
}

/** Sentinel einer Verwaisten: in jedem Include-Kontext ungültig (unbekanntes Schlüsselwort, nicht geschlossener Kommentar) */
function cleanupSentinelText(string $op, string $base): string {
    return CLEANUP_SENTINEL_TAG . " v1 op=$op base=$base; /*\n";
}

/**
 * Pfad einer Sicherung im Bereich. Review E160: getrennte Namensräume – global.zones.conf für die globale zones.conf,
 * cand.<base>.conf für Kandidaten (eine Verwaiste mit Basisname "zones" kollidiert so nicht mit der globalen Sicherung).
 */
function cleanupBackupPath(string $area, string $op, string $key): string {
    return "$area/$op.$key.bak";
}

/** Schlüssel der Sicherung der globalen zones.conf */
function cleanupKeyZonesConf(): string {
    return 'global.zones.conf';
}

/** Schlüssel der Sicherung einer Kandidaten-.conf */
function cleanupKeyCand(string $base): string {
    return "cand.$base.conf";
}

function cleanupLog(string $msg): void {
    error_log('[cleanup_recovery] ' . $msg);
}

/**
 * Ersetzt eine Datei atomar (Temp-Datei im selben Verzeichnis, fsync, rename) mit vorgegebenen Rechten, Gruppe und – nur
 * als root möglich – Eigentümer. Der Aufrufer synchronisiert das Verzeichnis. false: Ziel unverändert.
 */
function cleanupWriteReplace(string $path, string $content, ?int $mode = null, ?int $gid = null, ?int $uid = null): bool {
    try {
        $tmp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
    } catch (Throwable $e) {
        return false;
    }
    $fh = @fopen($tmp, 'x');
    if ($fh === false) {
        return false;
    }
    $ok = true;
    $len = strlen($content);
    $off = 0;
    while ($off < $len) {
        $w = @fwrite($fh, substr($content, $off));
        if ($w === false || $w === 0) {
            $ok = false;
            break;
        }
        $off += $w;
    }
    $st = $ok ? @fstat($fh) : false;
    if ($st === false) {
        $ok = false;
    }
    if ($ok && $uid !== null && (int)$st['uid'] !== $uid) {
        $ok = @chown($tmp, $uid);
    }
    if ($ok && $gid !== null && (int)$st['gid'] !== $gid) {
        $ok = @chgrp($tmp, $gid);
    }
    if ($ok && $mode !== null) {
        $ok = @chmod($tmp, $mode);
    }
    if ($ok) {
        $ok = @fflush($fh) && @fsync($fh);
    }
    $closed = @fclose($fh);
    if (!$ok || !$closed || !@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }

    return true;
}

/** Kopfzeile + JSON + Rumpf zerlegen; null bei abweichendem Format */
function cleanupParse(string $raw, string $head): ?array {
    if (!str_starts_with($raw, $head . "\n")) {
        return null;
    }
    $rest = substr($raw, strlen($head) + 1);
    $nl = strpos($rest, "\n");
    if ($nl === false) {
        return null;
    }
    $meta = json_decode(substr($rest, 0, $nl), true);
    if (!is_array($meta)) {
        return null;
    }

    return ['meta' => $meta, 'body' => substr($rest, $nl + 1)];
}

/** Sicherung lesen und gegen Prüfsumme, Größe und Vorgangskennung prüfen; null bei Abweichung */
function cleanupReadBackup(string $path, string $op, string $key): ?array {
    $raw = readFileComplete($path);
    if ($raw === false) {
        return null;
    }
    $b = cleanupParse($raw, CLEANUP_BACKUP_HEAD);
    if ($b === null || ($b['meta']['op'] ?? null) !== $op || ($b['meta']['key'] ?? null) !== $key
        || ($b['meta']['size'] ?? null) !== strlen($b['body']) || ($b['meta']['sha256'] ?? null) !== hash('sha256', $b['body'])) {
        return null;
    }

    return $b;
}

function cleanupWriteBackup(string $area, string $op, string $key, string $body, array $meta): bool {
    $meta = ['op' => $op, 'key' => $key, 'sha256' => hash('sha256', $body), 'size' => strlen($body)] + $meta;

    return cleanupWriteReplace(cleanupBackupPath($area, $op, $key),
        CLEANUP_BACKUP_HEAD . "\n" . json_encode($meta, JSON_UNESCAPED_SLASHES) . "\n" . $body, 0600);
}

function cleanupWriteJournal(string $area, array $journal): bool {
    return cleanupWriteReplace("$area/" . CLEANUP_JOURNAL,
        CLEANUP_JOURNAL_HEAD . "\n" . json_encode($journal, JSON_UNESCAPED_SLASHES) . "\n", 0600);
}

/**
 * Zustand des Bereichs: absent | ok | unsafe (kein Verzeichnis, Symlink, fremder Eigentümer, für andere zugänglich) | error
 */
function cleanupAreaState(string $area): string {
    $s = pathState($area);
    if ($s !== 'present') {
        return $s;
    }
    clearstatcache(true, $area);
    $st = @lstat($area);
    if ($st === false) {
        return 'error';
    }
    if (($st['mode'] & 0170000) !== 0040000 || (int)$st['uid'] !== posix_geteuid() || ($st['mode'] & 0077) !== 0) {
        return 'unsafe';
    }

    return 'ok';
}

/** Zustand einer Kandidaten-.conf: sentinel | original | absent | other | error */
function cleanupConfState(array $c, string $op, string $base): string {
    $s = pathState($c['conf']);
    if ($s !== 'present') {
        return $s;
    }
    clearstatcache(true, $c['conf']);
    $st = @lstat($c['conf']);
    if ($st === false) {
        return 'error';
    }
    if (($st['mode'] & 0170000) !== 0100000) {
        return 'other';
    }
    $raw = readFileComplete($c['conf']);
    if ($raw === false) {
        return 'error';
    }
    if ($raw === cleanupSentinelText($op, $base)) {
        return 'sentinel';
    }

    return hash('sha256', $raw) === $c['sha256'] ? 'original' : 'other';
}

/** Identität [dev, ino] einer Datei ohne Symlink-Auflösung oder null */
function cleanupLstatId(string $path): ?array {
    clearstatcache(true, $path);
    $st = @lstat($path);

    return $st === false ? null : [(int)$st['dev'], (int)$st['ino']];
}

/**
 * Ist $cur eine vom Cleanup geschriebene zones.conf zu $old? Format des Generators (nur include-Zeilen) und
 * Include-Liste = bisherige Liste ohne eine Teilmenge der Kandidaten-.conf (Reihenfolge erhalten).
 *
 * @param string[] $candConfs Pfade der Kandidaten-.conf
 */
function cleanupIsOwnZonesConf(string $cur, string $old, array $candConfs): bool {
    preg_match_all('/^include "([^"\r\n]*)";$/m', $cur, $m);
    $list = $m[1];
    if (implode("\n", array_map(static fn (string $p): string => 'include "' . $p . '";', $list)) . "\n" !== $cur) {
        return false;
    }
    $i = 0;
    foreach (zonesConfIncludes($old) as $p) {
        if ($i < count($list) && $list[$i] === $p) {
            $i++;
            continue;
        }
        if (!in_array($p, $candConfs, true)) {
            return false;
        }
    }

    return $i === count($list);
}

/** Bereich leeren (Sicherungen und Temp-Dateien, Journal zuletzt) und entfernen; true, wenn danach nichts übrig ist */
function cleanupDiscard(string $area, string $zoneDir): bool {
    $names = @scandir($area);
    if ($names === false) {
        return false;
    }
    $ok = true;
    foreach ($names as $n) {
        if ($n !== '.' && $n !== '..' && $n !== CLEANUP_JOURNAL && !@unlink("$area/$n")) {
            $ok = false;
        }
    }
    if (!$ok || !syncDirectory($area)) {
        return false;
    }
    if (pathState("$area/" . CLEANUP_JOURNAL) === 'present' && !@unlink("$area/" . CLEANUP_JOURNAL)) {
        return false;
    }

    return syncDirectory($area) && @rmdir($area) && syncDirectory($zoneDir);
}

/**
 * E160: Vorgang beginnen (vor dem ersten Schreiben von zones.conf). Prüft je Kandidat die Voraussetzungen für eine
 * exakte Wiederherstellung und die Dateiidentität (E162: reguläre Datei, kein Hardlink; Eigentümer und Gruppe müssen
 * wiederherstellbar sein – Eigentümer = Agent und Gruppe des Agenten bzw. des setgid-Verzeichnisses, als root beliebig;
 * db.<base> regulär ohne Hardlink) und schreibt danach Sicherungen und Journal (prepared) dauerhaft.
 *
 * Review E162: Geprüft wird der ursprüngliche Pfad vor der Auflösung (lstat): ist er ein Symlink, wird nichts ersetzt
 * oder gelöscht (orphan_file_unsupported); der aufgelöste Pfad muss dieselbe Datei sein.
 *
 * @param array<string, array{path: string, real: string}> $confs Basisname ⇒ ursprünglicher Pfad (Auflistung) und realpath
 *
 * @return array{ok: bool, reason: ?string, retained: array<string, string>, txn: ?array}
 *         ok false: Bereich nicht nutzbar – alle Kandidaten behalten (reason), nichts verändert
 */
function cleanupBegin(array $config, array $confs, string $zonesConfPath, bool $zcExisted, ?string $oldZonesConf, ?int $zcPerms): array {
    $zoneDir = rtrim((string)$config['zone_data_dir'], '/');
    $euid = posix_geteuid();
    $groups = array_map('intval', array_merge([posix_getegid()], posix_getgroups() ?: []));
    $retained = [];
    $cands = [];
    $contents = [];
    foreach ($confs as $base => $pp) {
        $base = (string)$base;
        $orig = (string)$pp['path'];
        $path = (string)$pp['real'];
        clearstatcache(true, $orig);
        clearstatcache(true, $path);
        $so = @lstat($orig);
        $st = @lstat($path);
        if ($so === false || $st === false || ($so['mode'] & 0170000) !== 0100000 || ($st['mode'] & 0170000) !== 0100000
            || [(int)$so['dev'], (int)$so['ino']] !== [(int)$st['dev'], (int)$st['ino']]
            || ($euid !== 0 && (int)$st['uid'] !== $euid)) {
            $retained[$base] = 'orphan_file_unsupported';
            continue;
        }
        $dirSt = @stat(dirname($path));
        $okGroups = $dirSt !== false && ($dirSt['mode'] & 02000) ? array_merge($groups, [(int)$dirSt['gid']]) : $groups;
        if ($euid !== 0 && !in_array((int)$st['gid'], $okGroups, true)) {
            $retained[$base] = 'orphan_file_unsupported';
            continue;
        }
        if ((int)$st['nlink'] !== 1) {
            $retained[$base] = 'file_identity_shared';
            continue;
        }
        $content = readFileComplete($path);
        if ($content === false) {
            $retained[$base] = 'orphan_file_unsupported';
            continue;
        }
        $db = "$zoneDir/db.$base";
        $dbState = pathState($db);
        $dbId = null;
        if ($dbState === 'error') {
            $retained[$base] = 'zone_file_unverifiable';
            continue;
        }
        if ($dbState === 'present') {
            clearstatcache(true, $db);
            $ds = @lstat($db);
            if ($ds === false) {
                $retained[$base] = 'zone_file_unverifiable';
                continue;
            }
            if (($ds['mode'] & 0170000) !== 0100000) {
                $retained[$base] = 'orphan_file_unsupported';
                continue;
            }
            if ((int)$ds['nlink'] !== 1) {
                $retained[$base] = 'file_identity_shared';
                continue;
            }
            $dbId = [(int)$ds['dev'], (int)$ds['ino']];
        }
        $cands[$base] = ['conf' => $path, 'db' => $db, 'sha256' => hash('sha256', $content), 'size' => strlen($content),
            'mode' => (int)$st['mode'] & 07777, 'uid' => (int)$st['uid'], 'gid' => (int)$st['gid'],
            'conf_id' => [(int)$st['dev'], (int)$st['ino']], 'db_id' => $dbId];
        $contents[$base] = $content;
    }
    if ($cands === []) {
        return ['ok' => true, 'reason' => null, 'retained' => $retained, 'txn' => null];
    }

    $area = cleanupAreaPath($config);
    $fail = static function (string $why) use (&$retained, $cands): array {
        foreach ($cands as $base => $_) {
            $retained[(string)$base] = 'recovery_area_unavailable';
        }
        cleanupLog("Beginn nicht möglich: $why");
        return ['ok' => false, 'reason' => 'recovery_area_unavailable', 'retained' => $retained, 'txn' => null];
    };
    $state = cleanupAreaState($area);
    if ($state === 'absent') {
        if (!@mkdir($area, 0700) || !@chmod($area, 0700) || !syncDirectory($zoneDir)) {
            @rmdir($area);
            return $fail('Bereich nicht anlegbar');
        }
        $state = cleanupAreaState($area);
    }
    $names = $state === 'ok' ? @scandir($area) : false;
    if ($names === false || array_diff($names, ['.', '..']) !== []) {
        return $fail("Bereich nicht nutzbar ($state)");
    }
    try {
        $op = bin2hex(random_bytes(16));
    } catch (Throwable $e) {
        return $fail('keine Zufallszahl');
    }
    $abort = static function (string $why) use ($area, $zoneDir, $fail): array {
        cleanupDiscard($area, $zoneDir);   // vor dem Journal wurde nichts verändert; Reste entfernt sonst E163
        return $fail($why);
    };
    if ($zcExisted && !cleanupWriteBackup($area, $op, cleanupKeyZonesConf(), (string)$oldZonesConf, ['mode' => $zcPerms])) {
        return $abort('Sicherung zones.conf');
    }
    foreach ($cands as $base => $c) {
        if (!cleanupWriteBackup($area, $op, cleanupKeyCand((string)$base), $contents[$base], ['mode' => $c['mode'], 'uid' => $c['uid'], 'gid' => $c['gid']])) {
            return $abort("Sicherung $base");
        }
    }
    $journal = ['op' => $op, 'state' => 'prepared',
        'zonesconf' => ['path' => $zonesConfPath, 'existed' => $zcExisted, 'sha256' => $zcExisted ? hash('sha256', (string)$oldZonesConf) : null, 'mode' => $zcPerms],
        'cands' => $cands, 'commit' => null];
    if (!syncDirectory($area) || !cleanupWriteJournal($area, $journal) || !syncDirectory($area)) {
        return $abort('Journal');
    }

    return ['ok' => true, 'reason' => null, 'retained' => $retained,
        'txn' => ['op' => $op, 'area' => $area, 'journal' => $journal, 'contents' => $contents, 'placed' => []]];
}

/** E160: Sentinels für die Kandidaten setzen (Rechte und Gruppe des Originals), danach Verzeichnis-fsync */
function cleanupPlaceSentinels(array &$txn, array $bases): bool {
    $dirs = [];
    foreach ($bases as $base) {
        $base = (string)$base;
        $c = $txn['journal']['cands'][$base];
        $dirs[dirname($c['conf'])] = true;
        if (isset($txn['placed'][$base])) {
            continue;
        }
        if (!cleanupWriteReplace($c['conf'], cleanupSentinelText($txn['op'], $base), $c['mode'], $c['gid'], $c['uid'])) {
            return false;
        }
        $txn['placed'][$base] = true;
    }

    return syncDirectories(array_keys($dirs));
}

/** Original einer Kandidaten-.conf zurückschreiben (nicht bestätigt, Runde 2), danach Verzeichnis-fsync */
function cleanupRestoreConf(array &$txn, string $base): bool {
    $c = $txn['journal']['cands'][$base];
    $ok = cleanupWriteReplace($c['conf'], $txn['contents'][$base], $c['mode'], $c['gid'], $c['uid']) && syncDirectory(dirname($c['conf']));
    if ($ok) {
        unset($txn['placed'][$base]);
    }

    return $ok;
}

/** E162: Identitäten der Kandidaten für den Nachweis (vor dem Ersetzen ermittelt) */
function cleanupIdent(array $txn, array $bases): array {
    $out = [];
    foreach ($bases as $base) {
        $c = $txn['journal']['cands'][(string)$base];
        $out[(string)$base] = ['conf' => $c['conf'], 'db' => $c['db'], 'ids' => array_values(array_filter([$c['conf_id'], $c['db_id']]))];
    }

    return $out;
}

/**
 * Festschreibpunkt: Journal committed mit den endgültig zu entfernenden Basisnamen. Review E160: Zuvor werden die
 * Verzeichnisse der endgültigen zones.conf und der Kandidaten synchronisiert (writeTextFileAtomic synchronisiert nur die
 * Datei) – erst dann ist der Endzustand auch nach einem Systemabsturz dauerhaft; die Prüfsumme der endgültigen zones.conf
 * steht im Journal und wird vor jeder Löschung geprüft. Der Punkt ist erreicht, wenn das Journal (Datei-fsync, rename)
 * und der Bereich (Verzeichnis-fsync) dauerhaft sind.
 *
 * @return string ok | unchanged (Journal weiter prepared) | unknown (geschrieben, Dauerhaftigkeit nicht bestätigt)
 */
function cleanupCommit(array &$txn, array $bases, string $zonesConfPath): string {
    $dirs = [dirname($zonesConfPath) => true];
    foreach ($txn['journal']['cands'] as $c) {
        $dirs[dirname($c['conf'])] = true;
    }
    if (!syncDirectories(array_keys($dirs))) {
        return 'unchanged';
    }
    $final = readFileComplete($zonesConfPath);
    if ($final === false) {
        return 'unchanged';
    }
    $j = $txn['journal'];
    $j['state'] = 'committed';
    $j['commit'] = array_values(array_map('strval', $bases));
    $j['zonesconf']['final_sha256'] = hash('sha256', $final);
    if (!cleanupWriteJournal($txn['area'], $j)) {
        return 'unchanged';
    }
    $txn['journal'] = $j;

    return syncDirectory($txn['area']) || syncDirectory($txn['area']) ? 'ok' : 'unknown';
}

/**
 * Plan nach dem Festschreibpunkt: je Basisname der Zustand und ob er eindeutig ist.
 *
 * @return array{plan: array<string, array{conf: string, db: string}>, conflicts: string[]}
 */
function cleanupCommittedPlan(array $journal): array {
    $plan = [];
    $conflicts = [];
    $commit = array_flip($journal['commit'] ?? []);
    // Review E160: vor jeder Löschung muss die zones.conf im festgeschriebenen Stand vorliegen
    $zc = $journal['zonesconf'] ?? [];
    $final = $zc['final_sha256'] ?? null;
    $zcPath = is_string($zc['path'] ?? null) ? $zc['path'] : '';
    $cur = $zcPath !== '' && pathState($zcPath) === 'present' ? readFileComplete($zcPath) : false;
    if (!is_string($final) || $cur === false || hash('sha256', $cur) !== $final) {
        $conflicts[] = 'zones.conf nicht im festgeschriebenen Stand';
    }
    foreach ($journal['cands'] as $base => $c) {
        $base = (string)$base;
        $cs = cleanupConfState($c, $journal['op'], $base);
        $dbs = pathState($c['db']);
        $plan[$base] = ['conf' => $cs, 'db' => $dbs];
        if (!isset($commit[$base])) {
            if ($cs !== 'sentinel' && $cs !== 'original') {
                $conflicts[] = "$base: nicht festgeschrieben, .conf $cs";
            }
            continue;
        }
        if ($cs === 'other' || $cs === 'error') {
            $conflicts[] = "$base: .conf $cs";
        } elseif ($cs === 'absent' && $dbs !== 'absent') {
            // Reihenfolge db vor Sentinel: ohne .conf darf es db.<base> nicht mehr geben
            $conflicts[] = "$base: .conf entfernt, db.<base> $dbs";
        }
    }

    return ['plan' => $plan, 'conflicts' => $conflicts];
}

/**
 * Nach dem Festschreibpunkt: db.<base> und Sentinel entfernen (Reihenfolge wie bisher: db zuerst; scheitert das Löschen
 * der Zonendatei, wird die Original-.conf als Merker zurückgeschrieben, E99). Nicht festgeschriebene Kandidaten erhalten
 * ihr Original. Danach Bereich entfernen. Wird zone_cleanup und agentCleanupRecover gemeinsam verwendet.
 *
 * @return array{zones: array<string, array{conf: string, file: string, error: ?string}>, pending: bool, durable: bool}
 *         error: db_unverifiable | db_unlink | db_foreign | conf_unlink | conflict | not_durable; pending: Journal bleibt
 *         bestehen; durable false: Festschreibpunkt nicht dauerhaft bestätigt, nichts verändert
 */
function cleanupApplyCommitted(array $config, array $journal): array {
    $area = cleanupAreaPath($config);
    $zoneDir = rtrim((string)$config['zone_data_dir'], '/');
    $op = $journal['op'];
    $p = cleanupCommittedPlan($journal);
    $commit = array_flip($journal['commit'] ?? []);
    $zones = [];
    $pending = false;
    $dirs = [$zoneDir => true];
    // Nachreview E160: Festschreibpunkt vor jeder Löschung dauerhaft bestätigen – auch bei Wiederaufnahme, wenn der
    // Verzeichnis-fsync nach dem Schreiben des Journals zuvor nicht bestätigt war (cleanupCommit: unknown). Bereich mit
    // dem Journal sowie die Verzeichnisse der zones.conf und der Kandidaten; scheitert das: keine Löschung, Sicherungen
    // und Journal bleiben.
    $durDirs = [$area => true];
    if (is_string($journal['zonesconf']['path'] ?? null)) {
        $durDirs[dirname($journal['zonesconf']['path'])] = true;
    }
    foreach ($journal['cands'] as $c) {
        $durDirs[dirname($c['conf'])] = true;
    }
    if (!syncDirectories(array_keys($durDirs))) {
        cleanupLog("Vorgang $op: Festschreibpunkt nicht dauerhaft bestätigt, keine Löschung");
        foreach ($journal['commit'] ?? [] as $base) {
            $zones[(string)$base] = ['conf' => 'unknown', 'file' => 'unknown', 'error' => 'not_durable'];
        }
        return ['zones' => $zones, 'pending' => true, 'durable' => false];
    }
    if ($p['conflicts'] !== []) {
        // Widersprüchlicher Zustand: keine Löschung, nichts zurückschreiben, Sicherungen und Journal bleiben (E163)
        cleanupLog("Vorgang $op: nicht eindeutig, keine Löschung – " . implode('; ', $p['conflicts']));
        $zones = [];
        foreach ($journal['commit'] ?? [] as $base) {
            $zones[(string)$base] = ['conf' => 'unknown', 'file' => 'unknown', 'error' => 'conflict'];
        }
        return ['zones' => $zones, 'pending' => true, 'durable' => true];
    }
    $restore = static function (string $base, array $c) use ($area, $op): bool {
        $b = cleanupReadBackup(cleanupBackupPath($area, $op, cleanupKeyCand($base)), $op, cleanupKeyCand($base));
        return $b !== null && cleanupWriteReplace($c['conf'], $b['body'], (int)$b['meta']['mode'], (int)$b['meta']['gid'], (int)$b['meta']['uid']);
    };
    foreach ($journal['cands'] as $base => $c) {
        $base = (string)$base;
        $dirs[dirname($c['conf'])] = true;
        $st = $p['plan'][$base];
        if (!isset($commit[$base])) {
            if ($st['conf'] === 'sentinel' && !$restore($base, $c)) {
                $pending = true;
            } elseif ($st['conf'] !== 'sentinel' && $st['conf'] !== 'original') {
                $pending = true;
            }
            continue;
        }
        $z = ['conf' => 'kept', 'file' => 'kept', 'error' => null];
        if ($st['conf'] === 'original') {
            $z['file'] = $st['db'] === 'present' ? 'kept' : ($st['db'] === 'absent' ? 'absent' : 'unknown');
        } elseif ($st['conf'] === 'absent') {
            $z = ['conf' => 'removed', 'file' => $c['db_id'] === null ? 'absent' : 'removed', 'error' => null];
            if ($st['db'] !== 'absent') {
                $z = ['conf' => 'unknown', 'file' => 'unknown', 'error' => 'conflict'];
                $pending = true;
            }
        } elseif ($st['conf'] !== 'sentinel') {
            $z = ['conf' => 'unknown', 'file' => 'unknown', 'error' => 'conflict'];
            $pending = true;
        } else {
            $dbGone = false;
            if ($st['db'] === 'error') {
                $z['file'] = 'unknown';
                $z['error'] = 'db_unverifiable';
            } elseif ($st['db'] === 'absent') {
                $z['file'] = $c['db_id'] === null ? 'absent' : 'removed';
                $dbGone = true;
            } elseif ($c['db_id'] === null || cleanupLstatId($c['db']) !== $c['db_id']) {
                $z['error'] = 'db_foreign';   // nach dem Nachweis ersetzt bzw. neu angelegt: nicht anfassen
            } elseif (!@unlink($c['db']) && ($after = pathState($c['db'])) !== 'absent') {
                $z['file'] = $after === 'present' ? 'kept' : 'unknown';
                $z['error'] = 'db_unlink';
            } else {
                $z['file'] = 'removed';
                $dbGone = true;
            }
            if (!$dbGone) {
                // .conf als Merker zurück (E99) – Wiederholung beim nächsten Cleanup
                if (!$restore($base, $c)) {
                    $z['conf'] = 'unknown';
                    $pending = true;
                }
            } elseif (!@unlink($c['conf']) && ($after = pathState($c['conf'])) !== 'absent') {
                $z['conf'] = $after === 'present' ? 'kept' : 'unknown';
                $z['error'] = 'conf_unlink';
                $pending = true;
            } else {
                $z['conf'] = 'removed';
            }
        }
        $zones[$base] = $z;
    }
    if (!syncDirectories(array_keys($dirs))) {
        $pending = true;
    }
    if (!$pending && !cleanupDiscard($area, $zoneDir)) {
        cleanupLog("Vorgang $op: abgeschlossen, Bereich nicht vollständig entfernt (Abschluss beim nächsten Aufruf)");
    }

    return ['zones' => $zones, 'pending' => $pending, 'durable' => true];
}

/**
 * E163: Wiederherstellung am Anfang eines schreibenden Endpunkts (unter der Agent-Sperre, nach der Fencing-Prüfung).
 * Ist der Zustand nicht eindeutig wiederherstellbar: Sperre freigeben und ohne weitere Änderung ablehnen (500
 * cleanup_recovery_failed; effect nur in observe/enforce: none ohne bzw. unknown nach einer Teiländerung).
 */
function agentCleanupRecoverOrFail(array $config, bool $as2, callable $releaseLock): void {
    $r = agentCleanupRecover($config);
    if ($r['state'] !== 'failed') {
        return;
    }
    $releaseLock();
    sendJsonResponse(500, [
        'status' => 'error',
        'message' => 'Unterbrochener Zonen-Cleanup nicht eindeutig wiederherstellbar – keine weitere Änderung, kein Reload; '
            . 'manuelle Prüfung erforderlich (Sicherungen im Wiederherstellungsbereich bleiben erhalten)',
        'code' => 'cleanup_recovery_failed'
    ] + ($as2 ? ['effect' => $r['acted'] ? 'unknown' : 'none'] : []));
}

/**
 * E163: Wiederherstellung unter der Agent-Sperre (alle Modi). Prüft zuerst vollständig; ändert nur bei eindeutig
 * rekonstruierbarem Zustand. Vor dem Festschreibpunkt: Originale und bisherige zones.conf zurück; danach: Entfernung
 * abschließen. Idempotent; ein erneuter Abbruch hinterlässt einen Zustand, den der nächste Aufruf fortsetzt.
 *
 * @return array{state: string, acted: bool, reason: ?string}  state: clean | recovered | failed
 */
function agentCleanupRecover(array $config): array {
    $area = cleanupAreaPath($config);
    $zoneDir = rtrim((string)$config['zone_data_dir'], '/');
    $failed = static function (string $reason, bool $acted = false) use ($area): array {
        cleanupLog("Wiederherstellung fehlgeschlagen ($area): $reason");
        return ['state' => 'failed', 'acted' => $acted, 'reason' => $reason];
    };
    $state = cleanupAreaState($area);
    if ($state === 'absent') {
        return ['state' => 'clean', 'acted' => false, 'reason' => null];
    }
    if ($state !== 'ok') {
        return $failed("Bereich $state");
    }
    $names = @scandir($area);
    if ($names === false) {
        return $failed('Bereich nicht lesbar');
    }
    $names = array_values(array_diff($names, ['.', '..']));
    $hasJournal = in_array(CLEANUP_JOURNAL, $names, true);
    $backups = [];
    foreach ($names as $n) {
        if ($n === CLEANUP_JOURNAL || preg_match('/\.[0-9a-f]{16}\.tmp$/D', $n) === 1) {
            continue;   // Temp-Dateien (auch leere) sind nie maßgeblich
        }
        if (preg_match('/^([0-9a-f]{32})\.(.+)\.bak$/D', $n, $m) !== 1) {
            return $failed("unbekannte Datei $n");
        }
        $backups[$n] = ['op' => $m[1], 'key' => $m[2]];
    }

    if (!$hasJournal) {
        // Vor dem Journal wurde nichts verändert (Abbruch beim Beginn): nur eigene Sicherungen und Temp-Dateien entfernen
        foreach ($backups as $n => $b) {
            if (cleanupReadBackup("$area/$n", $b['op'], $b['key']) === null) {
                return $failed("Sicherung $n ohne Journal nicht eindeutig");
            }
        }
        if (!cleanupDiscard($area, $zoneDir)) {
            return $failed('Reste eines abgebrochenen Beginns nicht entfernbar', true);
        }
        cleanupLog('Reste eines abgebrochenen Beginns entfernt');
        return ['state' => 'recovered', 'acted' => true, 'reason' => null];
    }

    $raw = readFileComplete("$area/" . CLEANUP_JOURNAL);
    $jp = $raw === false ? null : cleanupParse($raw, CLEANUP_JOURNAL_HEAD);
    $j = $jp['meta'] ?? null;
    if (!is_array($j) || !is_string($j['op'] ?? null) || preg_match('/^[0-9a-f]{32}$/D', $j['op']) !== 1
        || !in_array($j['state'] ?? null, ['prepared', 'committed'], true) || !is_array($j['cands'] ?? null)
        || !is_array($j['zonesconf'] ?? null)) {
        return $failed('Journal nicht lesbar');
    }
    $op = $j['op'];
    foreach ($backups as $n => $b) {
        if ($b['op'] !== $op) {
            return $failed("Sicherung $n gehört zu keinem Vorgang");
        }
    }
    foreach ($j['cands'] as $base => $c) {
        if (!is_array($c) || !is_string($c['conf'] ?? null) || !is_string($c['db'] ?? null) || !is_string($c['sha256'] ?? null)) {
            return $failed('Journal nicht lesbar');
        }
    }
    // Temp-Dateien abgebrochener Ersetzungen der Kandidaten (nie maßgeblich, ggf. mit gültigem Inhalt)
    $tmps = [];
    foreach ($j['cands'] as $base => $c) {
        foreach (glob($c['conf'] . '.*.tmp') ?: [] as $t) {
            if (preg_match('/^' . preg_quote(basename($c['conf']), '/') . '\.[0-9a-f]{16}\.tmp$/D', basename($t)) === 1) {
                $tmps[] = $t;
            }
        }
    }

    if ($j['state'] === 'committed') {
        $p = cleanupCommittedPlan($j);
        if ($p['conflicts'] !== []) {
            return $failed("Vorgang $op festgeschrieben, nicht eindeutig: " . implode('; ', $p['conflicts']));
        }
        foreach ($tmps as $t) {
            @unlink($t);
        }
        $r = cleanupApplyCommitted($config, $j);
        if (!$r['durable']) {
            return $failed("Vorgang $op: Festschreibpunkt nicht dauerhaft bestätigt, keine Löschung");
        }
        if ($r['pending']) {
            return $failed("Vorgang $op: Abschluss unvollständig", true);
        }
        cleanupLog("Vorgang $op nach dem Festschreibpunkt abgeschlossen");
        return ['state' => 'recovered', 'acted' => true, 'reason' => null];
    }

    // Vor dem Festschreibpunkt: vollständig prüfen, dann Originale und zones.conf zurück
    $zc = $j['zonesconf'];
    $zcPath = (string)$zc['path'];
    $candConfs = array_values(array_map(static fn (array $c): string => $c['conf'], $j['cands']));
    $zcAction = null;
    $zcBackup = null;
    $cur = pathState($zcPath) === 'present' ? readFileComplete($zcPath) : null;
    if (!empty($zc['existed'])) {
        if (!is_string($cur)) {
            return $failed("Vorgang $op: zones.conf fehlt bzw. nicht lesbar");
        }
        if (hash('sha256', $cur) !== $zc['sha256']) {
            $zcBackup = cleanupReadBackup(cleanupBackupPath($area, $op, cleanupKeyZonesConf()), $op, cleanupKeyZonesConf());
            if ($zcBackup === null || !cleanupIsOwnZonesConf($cur, $zcBackup['body'], $candConfs)) {
                return $failed("Vorgang $op: zones.conf weder bisheriger noch eigener Stand");
            }
            $zcAction = 'restore';
        }
    } elseif ($cur !== null) {
        if ($cur !== "\n") {
            return $failed("Vorgang $op: zones.conf unerwartet");
        }
        $zcAction = 'unlink';
    } elseif (pathState($zcPath) === 'error') {
        return $failed("Vorgang $op: zones.conf nicht prüfbar");
    }
    $confRestore = [];
    foreach ($j['cands'] as $base => $c) {
        $base = (string)$base;
        $cs = cleanupConfState($c, $op, $base);
        if ($cs === 'sentinel') {
            $b = cleanupReadBackup(cleanupBackupPath($area, $op, cleanupKeyCand($base)), $op, cleanupKeyCand($base));
            if ($b === null) {
                return $failed("Vorgang $op: Sicherung von $base fehlt bzw. beschädigt");
            }
            $confRestore[$base] = $b;
        } elseif ($cs !== 'original') {
            // vor dem Festschreibpunkt wird nie gelöscht: fehlend bzw. fremd ⇒ nicht eindeutig
            return $failed("Vorgang $op: $base.conf $cs vor dem Festschreibpunkt");
        }
    }
    $ok = true;
    foreach ($confRestore as $base => $b) {
        $c = $j['cands'][$base];
        $ok = $ok && cleanupWriteReplace($c['conf'], $b['body'], (int)$b['meta']['mode'], (int)$b['meta']['gid'], (int)$b['meta']['uid']);
    }
    $dirs = array_unique(array_merge(array_map('dirname', $candConfs), [dirname($zcPath)]));
    // Originale dauerhaft zurück, bevor zones.conf sie wieder einbindet
    $ok = $ok && syncDirectories($dirs);
    if ($ok && $zcAction === 'restore') {
        $ok = writeTextFileAtomic($zcPath, $zcBackup['body'], isset($zcBackup['meta']['mode']) ? (int)$zcBackup['meta']['mode'] : null);
    } elseif ($ok && $zcAction === 'unlink') {
        $ok = @unlink($zcPath) || pathState($zcPath) === 'absent';
    }
    foreach ($tmps as $t) {
        @unlink($t);
    }
    $ok = $ok && syncDirectories($dirs);
    if (!$ok) {
        return $failed("Vorgang $op: Rückführung unvollständig", true);
    }
    if (!cleanupDiscard($area, $zoneDir)) {
        return $failed("Vorgang $op: zurückgeführt, Bereich nicht entfernbar", true);
    }
    cleanupLog("Vorgang $op vor dem Festschreibpunkt zurückgeführt");

    return ['state' => 'recovered', 'acted' => true, 'reason' => null];
}
