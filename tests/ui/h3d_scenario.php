<?php
/**
 * Datei: tests/ui/h3d_scenario.php
 * Zweck: History-Testdaten für H3d (docs/ui/H3D.md) über die echten Schreibpfade der Testkopie (in-process, eigener
 *        Prozess): Baseline, Records (lange und spezielle Inhalte, AutoPTR), Zonen-, Server- und Benutzeränderungen,
 *        Drift, gelöschte Zone, Massendaten für die Paginierung und Publish-Läufe aller D3-Kategorien einschließlich
 *        Läufen ohne registrierten Versuch (R5) mit einem Ersatz-Agenten (H3dFakeAgent unten: Antworten wie ein Agent im
 *        Modus off/legacy, gezielte Fehlerantworten; kein Netzwerk, kein named). BIND_BASE_DIR zeigt wie in den
 *        H3c1-Tests auf ein temporäres Verzeichnis.
 *
 * Aufruf (durch h3d.php nach resetDb()): php h3d_scenario.php <Ausgabe.json>
 * Ausgabe: IDs der Änderungsmengen, Läufe, Zonen und Benutzer je Bezeichnung (nur für die Tests).
 */
require __DIR__ . '/lib.php';
[$_, $outFile] = $argv + [null, null];
if (!$outFile) { fwrite(STDERR, "Aufruf: php h3d_scenario.php <Ausgabe.json>\n"); exit(2); }

define('BIND_BASE_DIR', T . '/h3d-bind');
define('PASSWORD_MIN_LENGTH', 12);
foreach (['Actor', 'ZoneAccess', 'ActorAccess', 'TopologyLock', 'zones/ZoneService', 'zones/ZoneInput', 'zones/ZoneUpdateInput',
    'zones/ZoneReadService', 'records/RecordService', 'records/RecordInput', 'servers/ServerService', 'servers/ServerInput',
    'users/UserService', 'users/UserInput', 'history/HistoryBaselineService', 'history/HistoryContext', 'publish/PublishService',
    'publish/FenceContext', 'publish/PublishLedger'] as $f) {
    require_once APP . "/web/inc/app/$f.php";
}
require_once APP . '/web/inc/deploy/BindZoneBuildBackend.php';
require_once APP . '/web/inc/deploy/LegacyBindPublishBackend.php';
require_once APP . '/web/inc/deploy/bind_file_generator.php';
require_once APP . '/web/inc/deploy/AgentClient.php';

/** Ersatz-Agent: Erfolg wie ein Agent ohne AS2-Felder (legacy); queue["<Endpunkt>|<api_ip>"] liefert vorgegebene Antworten */
final class H3dFakeAgent implements AgentClient
{
    /** @var array<string, list<callable>> */
    public array $queue = [];

    public static function resp(int $http, array $body): array
    {
        return ['body' => json_encode($body), 'httpCode' => $http, 'curlError' => '', 'curlErrno' => 0, 'tlsConfigError' => false];
    }

    public function postJson(?string $apiIp, string $endpoint, string $token, array $payload, ?int $connectTimeout, int $timeout): array
    {
        $k = $endpoint . '|' . $apiIp;
        if (!empty($this->queue[$k])) {
            $r = array_shift($this->queue[$k]);
            $res = $r($payload);
            if ($res !== null) {
                return $res;
            }
        }
        return self::resp(200, $endpoint === '/zones/zone_cleanup.php'
            ? ['status' => 'success', 'removed_conf' => [], 'removed_zone_files' => []]
            : ['status' => 'success', 'message' => 'ok']);
    }

    public function get(?string $apiIp, string $endpoint, string $token, ?int $connectTimeout, int $timeout): array
    {
        return self::resp(200, ['status' => 'ok', 'message' => '']);
    }
}

$p = new PDO('mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=' . DB . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$A = new Actor(1, 'u0admin', 'admin', '192.0.2.57', 'web');
$Z = new Actor(2, 'u0zone', 'zoneadmin', '192.0.2.57', 'web');
$out = ['cs' => [], 'runs' => [], 'zones' => ['u0' => 1, 'other' => 2, 'rev' => 3], 'content' => []];
$check = static function (ServiceResult $r, string $what): void {
    if (!$r->ok) {
        fwrite(STDERR, "SZENARIO: $what fehlgeschlagen: " . json_encode(array_map(fn ($m) => $m->code, $r->messages)) . "\n");
        exit(1);
    }
};
$lastCs = static fn (): int => (int)$p->query('SELECT MAX(id) FROM history_change_sets')->fetchColumn();
$lastRun = static fn (): int => (int)$p->query('SELECT MAX(id) FROM publish_runs')->fetchColumn();
$records = static fn (): RecordService => new RecordService($p, new ZoneAccess($p), [new BindZoneBuildBackend($p), 'validateAndFlag']);
$zones = static fn (): ZoneService => new ZoneService($p, new BindZoneBuildBackend($p), new TopologyLock($p));
$recId = static function (int $zone, string $name, string $type) use ($p): int {
    $s = $p->prepare('SELECT id FROM records WHERE zone_id = ? AND name = ? AND type = ? ORDER BY id DESC LIMIT 1');
    $s->execute([$zone, $name, $type]);
    return (int)$s->fetchColumn();
};

// S0 Baseline (migration.baseline, Kanal cli)
$check((new HistoryBaselineService($p))->run(true), 'Baseline');
$out['cs']['baseline'] = $lastCs();

// S1 langer DKIM-ähnlicher TXT (mehrteilig, > 255 Zeichen) in u0.test
$key = str_repeat('MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA' . 'q83Hd0x', 9);
$dkim = '"v=DKIM1; k=rsa; p=' . substr($key, 0, 200) . '" "' . substr($key, 200, 200) . '" "' . substr($key, 400) . '"';   // je Zeichenkette ≤ 255
$check($records()->createRecord($A, 1, new RecordInput('TXT', 'h3d-lang._domainkey', $dkim, 3600)), 'DKIM-TXT');
$out['cs']['dkim'] = $lastCs();
$out['content']['dkim'] = (string)$p->query("SELECT content FROM records WHERE name = 'h3d-lang._domainkey'")->fetchColumn();

// S2 TXT mit Sonderzeichen: Unicode, Anführungszeichen, Mehrfachleerzeichen, HTML/Script
$special = '"Grüße ✓ 日本 \"zitiert\"  zwei  Leerzeichen <script>H3D-XSS</script> & <b>fett</b> \'apo\'"';
$check($records()->createRecord($A, 1, new RecordInput('TXT', 'h3d-spezial', $special, 3600)), 'Sonder-TXT');
$out['cs']['special'] = $lastCs();
$out['content']['special'] = (string)$p->query("SELECT content FROM records WHERE name = 'h3d-spezial'")->fetchColumn();

// S3 fremde Zone mit Sentinel (nur admin sichtbar)
$check($records()->createRecord($A, 2, new RecordInput('TXT', 'h3d-fremd', '"H3D-FREMD-SENTINEL"', 3600)), 'fremder TXT');
$out['cs']['foreign'] = $lastCs();

// S4 A-Record mit AutoPTR (zonenübergreifend: u0.test + Reverse-Zone, Abhängigkeit und Korrelation)
$check($records()->createRecord($A, 1, new RecordInput('A', 'h3d-ptr', '192.0.2.77', 3600), true), 'AutoPTR');
$ids = $p->query("SELECT id, operation FROM history_change_sets WHERE id > {$out['cs']['foreign']} ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
$out['cs']['autoptr_a'] = (int)array_search('record.create', $ids, true);
$out['cs']['autoptr_ptr'] = (int)array_search('record.auto_ptr', $ids, true);

// S5 zoneadmin legt einen Record in seiner Zone an
$check($records()->createRecord($Z, 1, new RecordInput('A', 'h3d-zoneadmin', '192.0.2.66', 3600)), 'zoneadmin-Record');
$out['cs']['zoneadmin'] = $lastCs();

// S6 Zonenänderung: TTL (Revision) und Beschreibung mit HTML (Audit zone)
$zr = (new ZoneReadService($p, new ZoneAccess($p)))->getZone($A, 1);
$servers = array_map(fn ($s) => (int)$s['id'], $zr['servers']);
$master = array_values(array_filter($zr['servers'], fn ($s) => $s['role'] === 'master'))[0]['id'];
$check($zones()->updateZone($A, 1, new ZoneUpdateInput('7200', null, '<b>H3D</b> Beschreibung "x" & <script>H3D-XSS</script>', true,
    $zr['soa']['mail'], (string)$zr['soa']['refresh'], (string)$zr['soa']['retry'], (string)$zr['soa']['expire'], (string)$zr['soa']['minimum'],
    $servers, (int)$master, null, $zr['editVersion'], false)), 'Zonenänderung');
$out['cs']['zone_update'] = $lastCs();

// S7 Serveränderung (Audit server, nur admin)
$check((new ServerService($p, new BindZoneBuildBackend($p), new TopologyLock($p)))->updateServer($A, 2,
    new ServerInput('ns2.u0.test', '192.0.2.22', '', '127.0.0.3', '', false, true)), 'Serveränderung');
$out['cs']['server_update'] = $lastCs();

// S8 Benutzer deaktivieren und wieder aktivieren (Audit user, nur admin)
$users = new UserService($p);
$check($users->setActive($A, 4, false), 'Benutzer deaktivieren');
$out['cs']['user_disable'] = $lastCs();
$check($users->setActive($A, 4, true), 'Benutzer aktivieren');
$out['cs']['user_enable'] = $lastCs();

// S9 Drift: Änderung außerhalb der Anwendung, danach regulärer Schreibvorgang (history.drift + record.create)
$p->exec("UPDATE records SET ttl = 4242 WHERE zone_id = 1 AND name = 'mail' AND type = 'A'");
$before = $lastCs();
$check($records()->createRecord($A, 1, new RecordInput('A', 'h3d-nach-drift', '192.0.2.55', 3600)), 'nach Drift');
$ids = $p->query("SELECT id, operation FROM history_change_sets WHERE id > $before ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
$out['cs']['drift'] = (int)array_search('history.drift', $ids, true);
$out['cs']['after_drift'] = (int)array_search('record.create', $ids, true);

// S10 Record ändern (TTL und Inhalt) in u0.test
$check($records()->updateRecord($A, $recId(1, 'www', 'A'), 1, new RecordInput('A', 'www', '192.0.2.88', 1800)), 'Record ändern');
$out['cs']['record_update'] = $lastCs();

// S11 gelöschte Zone (admin sieht ihre Historie, zoneadmin nie)
$check($zones()->createZone($A, new ZoneInput('forward', 'h3d-geloescht.u0.test', null, '3600', 'H3D geloescht', 'hostmaster.u0.test.', '3600',
    '900', '1209600', '300', false, [1], 1)), 'Zone anlegen');
$out['cs']['zone_create_deleted'] = $lastCs();
$delId = (int)$p->query("SELECT id FROM zones WHERE name = 'h3d-geloescht.u0.test'")->fetchColumn();
$out['zones']['deleted'] = $delId;
$check($records()->createRecord($A, $delId, new RecordInput('A', 'www', '192.0.2.44', 3600)), 'Record gelöschte Zone');
$check($zones()->deleteZone($A, $delId), 'Zone löschen');
$out['cs']['zone_delete'] = $lastCs();

// S12 Massendaten (Paginierung: mehr als zwei Seiten zu 50 für admin und zoneadmin)
for ($i = 1; $i <= 110; $i++) {
    $check($records()->createRecord($i % 2 === 0 ? $A : $Z, 1, new RecordInput('TXT', sprintf('h3d-bulk-%03d', $i), sprintf('"h3d bulk %03d"', $i), 3600)), "Bulk $i");
}
$out['cs']['bulk_last'] = $lastCs();

// S13 Publish-Läufe (Ersatz-Agent, alle D3-Kategorien, R5)
$fd = (string)$p->query('SELECT fence_domain FROM system_status WHERE id = 1')->fetchColumn();
$agent = new H3dFakeAgent();
$pub = static fn (): PublishService => new PublishService($p, new LegacyBindPublishBackend($p, $agent), null, new FenceContext($fd === '' ? null : $fd));
$zonePub = static function (int $zone, ?HistoryContext $ctx) use ($p, $pub): ServiceResult {
    $p->exec("UPDATE zones SET changed = 1 WHERE id = $zone");
    return $pub()->publishZone($zone, 5, $ctx);
};
// P1 veröffentlicht (beide Server)
$zonePub(1, HistoryContext::forUser($A, 'publish.zone'));
$out['runs']['published'] = $lastRun();
// P2 teilweise: Server 2 lehnt mit Fehlertext (Sentinel, nur admin sichtbar) ab
$fail = static fn (array $payload): array => H3dFakeAgent::resp(500, ['status' => 'error', 'message' => 'Testfehler H3D-GEHEIM-SENTINEL']);
$agent->queue['/zones/zone_sync.php|127.0.0.3'] = [$fail, $fail];
$zonePub(1, HistoryContext::forUser($A, 'publish.zone'));
$out['runs']['partial'] = $lastRun();
$agent->queue = [];
// P3 Publish All: other.u0.test auf Server 1 fehlgeschlagen, übrige veröffentlicht
$failOther = static fn (array $payload): ?array => ($payload['zone_name'] ?? '') === 'other.u0.test'
    ? H3dFakeAgent::resp(500, ['status' => 'error', 'message' => 'Testfehler H3D-GEHEIM-SENTINEL']) : null;
$agent->queue['/zones/zone_sync.php|127.0.0.2'] = [$failOther, $failOther, $failOther, $failOther];
$p->exec('UPDATE zones SET changed = 1 WHERE id IN (1, 2, 3)');
$pub()->publishAll($A);
$out['runs']['publish_all'] = $lastRun();
$agent->queue = [];
// P4 DynDNS-Lauf (Akteur DynDNS-Konto 1, Kanal api)
$zonePub(1, HistoryContext::forDyndnsAccount(1, 'publish.zone'));
$out['runs']['dyndns'] = $lastRun();
// P4b fehlgeschlagen: Transportfehler aller Aufrufe an den einzigen Server von other.u0.test (wie nicht erreichbar)
$down = static fn (array $payload): array => ['body' => false, 'httpCode' => 0, 'curlError' => 'Failed to connect', 'curlErrno' => 7, 'tlsConfigError' => false];
$agent->queue['/zones/zone_sync.php|127.0.0.2'] = [$down, $down, $down];
$agent->queue['/zones/conf_sync.php|127.0.0.2'] = [$down, $down, $down];
$zonePub(2, HistoryContext::forUser($A, 'publish.zone'));
$out['runs']['failed'] = $lastRun();
$agent->queue = [];
// P5 „Offen / Unbekannt“: Versuch als abandoned gespeichert
$zonePub(2, HistoryContext::forUser($A, 'publish.zone'));
$out['runs']['unknown'] = $lastRun();
$p->prepare("UPDATE zone_publish_attempts SET outcome = 'abandoned' WHERE run_id = ?")->execute([$out['runs']['unknown']]);
// P5b registrierter Zonenversuch ohne Zielzeilen (target_count 0, B4): einziger Server von other.u0.test vorübergehend
// inaktiv (Testdatenänderung), danach wieder aktiv
$p->exec('UPDATE servers SET active = 0 WHERE id = 1');
$before = $lastRun();
$zonePub(2, HistoryContext::forUser($A, 'publish.zone'));
$p->exec('UPDATE servers SET active = 1 WHERE id = 1');
$nt = $lastRun();
$out['no_targets'] = ['run' => $nt > $before ? $nt : null,
    'attempts' => $nt > $before ? (int)$p->query("SELECT COUNT(*) FROM zone_publish_attempts WHERE run_id = $nt AND target_count = 0")->fetchColumn() : 0];
// P6/P7 Läufe ohne registrierten Versuch (R5) über den echten Ledger (J1 und Abschluss vor J2)
foreach (['r5_u0' => 1, 'r5_other' => 2] as $label => $zone) {
    $pl = new PDO('mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=' . DB . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ((int)$pl->query("SELECT GET_LOCK('" . PublishLedger::MAIN_LOCK . "', 5)")->fetchColumn() !== 1) {
        fwrite(STDERR, "SZENARIO: Publish-Sperre belegt\n");
        exit(1);
    }
    $ledger = new PublishLedger($pl);
    $run = $ledger->registerRun('zone', $zone, false, HistoryContext::forUser($A, 'publish.zone'));
    $ledger->finishRun($run, 'generation_failed');
    $ledger->releaseRunLock($run);
    $pl->query("SELECT RELEASE_LOCK('" . PublishLedger::MAIN_LOCK . "')")->fetchColumn();
    $out['runs'][$label] = $run->id;
}
foreach ($out['runs'] as $label => $id) {
    if ($id < 1) { fwrite(STDERR, "SZENARIO: Lauf $label fehlt\n"); exit(1); }
}

// S14 gleicher Zeitstempel in beiden Quellen (Rang 0 vor Rang 1): Änderungsmenge der Zonenänderung = Start von P1
$p->prepare('UPDATE history_change_sets SET created_at = (SELECT started_at FROM publish_runs WHERE id = ?) WHERE id = ?')
    ->execute([$out['runs']['published'], $out['cs']['zone_update']]);

$out['outcomes'] = $p->query('SELECT run_id, zone_id, outcome FROM zone_publish_attempts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$out['counts'] = ['change_sets' => (int)$p->query('SELECT COUNT(*) FROM history_change_sets')->fetchColumn(),
    'runs' => (int)$p->query('SELECT COUNT(*) FROM publish_runs')->fetchColumn()];
file_put_contents($outFile, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
chmod($outFile, 0600);
echo 'Szenario: ' . $out['counts']['change_sets'] . ' Änderungsmengen, ' . $out['counts']['runs'] . " Publish-Läufe\n";
