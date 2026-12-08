<?php
/**
 * Datei: tests/ui/h3e_scenario.php
 * Zweck: Synchronisations-Testdaten für H3e (docs/ui/H3E.md) über die echten Schreibpfade der Testkopie, aufbauend auf
 *        dem H3d-Szenario (h3d_scenario.php, legacy-Läufe ohne Nachweis). Ein Ersatz-Agent mit AS5-Antworten
 *        (H3eAgent unten, nach tests/history/as5_fake_agent.php: Vorher-Prüfung mit RFC 1982, Verifikation in conf_sync;
 *        kein Netzwerk, kein named) erzeugt echte Nachweise, sodass der Core die Zustände selbst ableitet:
 *        - Reverse-Zone (Server 1, observe, Monitoring-Beobachtung): nachgewiesen synchron (Z9) mit P;
 *        - u0.test (Server 1 und 2, observe, Monitoring-Beobachtung), danach Record-Änderung: Veröffentlichung ausstehend
 *          (Z10), P = ältere Revision als der Head;
 *        Bereits bekannte Zonen erhalten beim Publish kein conf_sync und damit keine Beobachtung; diese liefert wie im
 *        Betrieb das Monitoring (ServerVerificationStore::recordMonitoring() unter dem Publish-Lock, Wasserstand = höchste
 *        Lauf-ID, wie MonitoringService und tests/history/h3c2_test.php).
 *        - h3e-teil.u0.test (Server 1 observe, Server 2 enforce mit fremder Datei höherer Serial): teilweise (Z7);
 *        - h3e-neu.u0.test (Server 1, nie veröffentlicht): Zustand nach Core (erwartet Z4 nicht bestätigt);
 *        - h3e-legacy.u0.test (Server 1 im Modus legacy): operativ erfolgreich veröffentlicht, Änderungskennzeichen 0, aber
 *          ohne Nachweis (erwartet unbekannt) – ein erfolgreicher Publish ist kein Synchronisationsnachweis;
 *        - other.u0.test bleibt aus H3d (legacy, kein Nachweis): unbekannt.
 *        Der Ersatz-Agent liegt bewusst hier (eigene Klasse): as5_fake_agent.php lädt SerialNumber aus dem Harness-Baum
 *        und kollidiert in der Testkopie mit deren SerialNumber.
 *
 * Aufruf (durch h3e.php nach h3d_scenario.php): php h3e_scenario.php <Ausgabe.json>
 */
require __DIR__ . '/lib.php';
[$_, $outFile] = $argv + [null, null];
if (!$outFile) { fwrite(STDERR, "Aufruf: php h3e_scenario.php <Ausgabe.json>\n"); exit(2); }

define('BIND_BASE_DIR', T . '/h3d-bind');
define('PASSWORD_MIN_LENGTH', 12);
foreach (['Actor', 'ZoneAccess', 'ActorAccess', 'TopologyLock', 'zones/ZoneService', 'zones/ZoneInput', 'records/RecordService',
    'records/RecordInput', 'history/HistoryContext', 'publish/PublishService', 'publish/FenceContext', 'publish/SerialNumber', 'publish/PublishLedger',
    'publish/SerialReferenceStore', 'publish/ServerVerificationStore'] as $f) {
    require_once APP . "/web/inc/app/$f.php";
}
require_once APP . '/web/inc/deploy/BindZoneBuildBackend.php';
require_once APP . '/web/inc/deploy/LegacyBindPublishBackend.php';
require_once APP . '/web/inc/deploy/bind_file_generator.php';
require_once APP . '/web/inc/deploy/AgentClient.php';

/** Ersatz-Agent mit AS5-Antworten (observe bzw. enforce je api_ip), Zustand je (api_ip, Zone) */
final class H3eAgent implements AgentClient
{
    /** @var array<string, string> api_ip => observe | enforce | legacy (Agent in off: Erfolg ohne AS2-Felder) */
    public array $modes = [];
    /** @var array<string, array{serial: int, sha: string}> */
    public array $file = [];

    public static function resp(int $http, array $body): array
    {
        return ['body' => json_encode($body), 'httpCode' => $http, 'curlError' => '', 'curlErrno' => 0, 'tlsConfigError' => false];
    }

    public function get(?string $apiIp, string $endpoint, string $token, ?int $connectTimeout, int $timeout): array
    {
        return self::resp(200, ['status' => 'ok', 'message' => '']);
    }

    public function postJson(?string $apiIp, string $endpoint, string $token, array $payload, ?int $connectTimeout, int $timeout): array
    {
        $ip = (string)$apiIp;
        $mode = $this->modes[$ip] ?? 'observe';
        $zone = (string)($payload['zone_name'] ?? '');
        $k = "$ip|$zone";
        if ($mode === 'legacy') {
            return self::resp(200, $endpoint === '/zones/zone_cleanup.php'
                ? ['status' => 'success', 'removed_conf' => [], 'removed_zone_files' => []] : ['status' => 'success', 'message' => 'ok']);
        }
        $fence = isset($payload['fence_token']) ? ['fence' => ['mode' => $mode, 'decision' => 'accept', 'code' => null, 'token' => $payload['fence_token']]] : [];
        if ($endpoint === '/zones/zone_sync.php') {
            $bytes = (string)base64_decode((string)$payload['zone_data']);
            preg_match('/\n\s+(\d+)\s+; Serial\n/', $bytes, $m);
            $new = (int)$m[1];
            $sha = hash('sha256', $bytes);
            $f = $this->file[$k] ?? null;
            $cmp = $f === null ? null : SerialNumber::compare($new, $f['serial']);
            $code = null;
            if ($cmp !== null && $cmp !== 'newer' && !($cmp === 'equal' && hash_equals($f['sha'], $sha))) {
                $code = $cmp === 'undefined' ? 'serial_undefined' : ($cmp === 'older' ? 'stale_serial' : 'serial_conflict');
            }
            $report = ['mode' => $mode, 'decision' => $code === null ? 'accept' : ($mode === 'enforce' ? 'reject' : 'would_reject'),
                'code' => $code, 'row' => 10, 'new_serial' => $new, 'file_state' => $f === null ? 'missing' : 'valid',
                'file_serial' => $f['serial'] ?? null, 'file_sha256' => $f['sha'] ?? null, 'file_reason' => null,
                'config_state' => $f !== null ? 'yes' : 'no', 'config_reason' => null,
                'served_state' => $f !== null ? 'served' : 'not_auth', 'served_serial' => $f['serial'] ?? null, 'served_reason' => null,
                'served_rcode' => 'NOERROR', 'cmp_file' => $cmp, 'cmp_served' => $cmp];
            if ($report['decision'] === 'reject') {
                return self::resp(409, ['status' => 'error', 'message' => 'abgelehnt', 'code' => $code, 'effect' => 'none', 'serial_check' => $report] + $fence);
            }
            $this->file[$k] = ['serial' => $new, 'sha' => $sha];
            return self::resp(200, ['status' => 'success', 'message' => 'ok', 'effect' => 'applied', 'reload' => ['status' => 'ok', 'exit_code' => 0],
                'installed' => ['serial' => $new, 'sha256' => $sha], 'serial_check' => $report] + $fence);
        }
        if ($endpoint === '/zones/conf_sync.php') {
            $f = $this->file[$k] ?? null;
            $ver = $f === null
                ? ['state' => 'unknown', 'reason' => 'file_missing', 'zone' => $zone, 'file_serial' => null, 'file_sha256' => null, 'served_serial' => null]
                : ['state' => 'verified', 'reason' => null, 'zone' => $zone, 'file_serial' => $f['serial'], 'file_sha256' => $f['sha'], 'served_serial' => $f['serial']];
            return self::resp(200, ['status' => 'success', 'message' => 'ok', 'effect' => 'unchanged', 'reload' => ['status' => 'ok', 'exit_code' => 0],
                'verification' => $ver] + $fence);
        }
        if ($endpoint === '/zones/zone_cleanup.php') {
            return self::resp(200, ['status' => 'success', 'message' => 'ok', 'effect' => 'unchanged', 'removed_conf' => [], 'removed_zone_files' => [],
                'zones' => []] + $fence);
        }

        return self::resp(404, ['status' => 'error', 'message' => 'unbekannt']);
    }
}

$p = new PDO('mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=' . DB . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$A = new Actor(1, 'u0admin', 'admin', '192.0.2.57', 'web');
$check = static function (ServiceResult $r, string $what): void {
    if (!$r->ok) {
        fwrite(STDERR, "SZENARIO H3e: $what fehlgeschlagen: " . json_encode(array_map(fn ($m) => $m->code, $r->messages)) . "\n");
        exit(1);
    }
};
$records = static fn (): RecordService => new RecordService($p, new ZoneAccess($p), [new BindZoneBuildBackend($p), 'validateAndFlag']);
$zones = static fn (): ZoneService => new ZoneService($p, new BindZoneBuildBackend($p), new TopologyLock($p));
$fd = (string)$p->query('SELECT fence_domain FROM system_status WHERE id = 1')->fetchColumn();
$agent = new H3eAgent();
$agent->modes = ['127.0.0.2' => 'observe', '127.0.0.3' => 'observe'];
$pub = static function (int $zone) use ($p, $agent, $fd, $A): ServiceResult {
    $p->exec("UPDATE zones SET changed = 1 WHERE id = $zone");   // wie h3d_scenario.php: Veröffentlichung anfordern
    return (new PublishService($p, new LegacyBindPublishBackend($p, $agent), null, new FenceContext($fd === '' ? null : $fd)))
        ->publishZone($zone, 5, HistoryContext::forUser($A, 'publish.zone'));
};
$lastRun = static fn (): int => (int)$p->query('SELECT MAX(id) FROM publish_runs')->fetchColumn();
$out = ['zones' => [], 'runs' => []];
/** Monitoring-Beobachtung der aktuellen Agent-Datei für (Zone, Server) */
$monitor = static function (int $zone, string $zoneName, array $servers) use ($p, $agent, $lastRun): void {
    $w = $lastRun();
    if ((int)$p->query("SELECT GET_LOCK('" . PublishLedger::MAIN_LOCK . "', 5)")->fetchColumn() !== 1) {
        fwrite(STDERR, "SZENARIO H3e: Publish-Sperre belegt
");
        exit(1);
    }
    try {
        $rows = [];
        foreach ($servers as [$sid, $sname, $ip]) {
            $f = $agent->file["$ip|$zoneName"];
            $rows[] = ['zoneId' => $zone, 'zoneName' => $zoneName, 'serverId' => $sid, 'serverName' => $sname,
                'obs' => ['state' => 'verified', 'reason' => null, 'served' => $f['serial'], 'fileSerial' => $f['serial'], 'fileHash' => $f['sha']]];
        }
        (new ServerVerificationStore($p, null, new SerialReferenceStore($p)))->recordMonitoring($w, $rows);
    } finally {
        $p->query("SELECT RELEASE_LOCK('" . PublishLedger::MAIN_LOCK . "')")->fetchColumn();
    }
};
$NS1 = [1, 'ns1.u0.test', '127.0.0.2'];
$NS2 = [2, 'ns2.u0.test', '127.0.0.3'];

// E1 neue Zonen: teilweise (zwei Server) und nie veröffentlicht (ein Server)
foreach (['teil' => ['h3e-teil.u0.test', [1, 2]], 'neu' => ['h3e-neu.u0.test', [1]], 'legacy' => ['h3e-legacy.u0.test', [1]]] as $label => [$name, $servers]) {
    $check($zones()->createZone($A, new ZoneInput('forward', $name, null, '3600', 'H3E ' . $label, 'hostmaster.u0.test.', '3600', '900', '1209600',
        '300', false, $servers, 1)), "Zone $name anlegen");
    $out['zones'][$label] = (int)$p->query('SELECT id FROM zones WHERE name = ' . $p->quote($name))->fetchColumn();
}
$out['zones'] += ['u0' => 1, 'other' => 2, 'rev' => 3];

// E2 Reverse-Zone: nachgewiesen synchron
$check($pub(3), 'Publish Reverse-Zone');
$out['runs']['rev'] = $lastRun();
$monitor(3, '2.0.192.in-addr.arpa', [$NS1]);

// E3 u0.test: nachgewiesen veröffentlicht, danach Änderung ohne Veröffentlichung (P = ältere Revision als der Head)
$check($pub(1), 'Publish u0.test');
$out['runs']['u0'] = $lastRun();
$monitor(1, 'u0.test', [$NS1, $NS2]);
$check($records()->createRecord($A, 1, new RecordInput('A', 'h3e-nach-publish', '192.0.2.91', 3600)), 'Record nach Publish');

// E4 h3e-teil.u0.test: Server 2 (enforce) hält eine fremde Datei mit höherer Serial ⇒ Ablehnung, Server 1 übernimmt
$agent->modes['127.0.0.3'] = 'enforce';
$agent->file['127.0.0.3|h3e-teil.u0.test'] = ['serial' => 4000000000, 'sha' => str_repeat('b', 64)];
$pub($out['zones']['teil']);   // Ergebnis teilweise (Ablehnung auf Server 2) ist beabsichtigt
$out['runs']['teil'] = $lastRun();

// E5 h3e-legacy.u0.test: Server 1 vorübergehend im Modus legacy ⇒ operativ veröffentlicht, Kennzeichen 0, kein Nachweis
$agent->modes['127.0.0.2'] = 'legacy';
$check($pub($out['zones']['legacy']), 'Publish legacy');
$out['runs']['legacy'] = $lastRun();
$agent->modes['127.0.0.2'] = 'observe';

file_put_contents($outFile, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
chmod($outFile, 0600);
echo 'Szenario H3e: Zonen ' . json_encode($out['zones']) . ', Läufe ' . json_encode($out['runs']) . "\n";
