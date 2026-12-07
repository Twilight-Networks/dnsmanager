<?php
/**
 * Datei: tests/history/h3c2_pure_test.php
 * Zweck: H3c2 rein (ohne Datenbank, Netzwerk und Agent): normative Vektoren tests/sync_state_vectors.json (sync-state-v1)
 *        gegen ZoneSyncEvaluator und SyncViewPolicy (docs/ARCHITECTURE_HISTORY.md Abschnitte 5o und 5p).
 *
 *   php h3c2_pure_test.php <App-Verzeichnis>
 *
 * VI  Integrität: SHA-256 der eingefrorenen Vektordatei, Vertrag, eindeutige IDs, Kataloge = Konstanten des Codes
 * VF  Faktenkonsistenz: abgeleitete Faktenteile jedes Vektors = ZoneSyncFacts::derive() der Rohfakten
 * VE  je Vektor: Zonenregel, Zustand, interner und öffentlicher Grund, Zielergebnisse (Regel, Zustand, Gründe, S_t), P,
 *     Rückstände, Hinweise
 * VP  Rollenprojektion (admin, zoneadmin) exakt einschließlich Schlüsselreihenfolge; versiegelter Laufverweis mit fester
 *     Länge, an Akteur und Sitzung gebunden; andere Rollen ⇒ null
 * VD  Determinismus und Unveränderlichkeit der Eingabe
 * VX  Fail-closed der Projektion: unbekannter Grund, unzulässige Kombination, P bei abweichendem Ziel, unbekannte Regel
 * VZ  nicht normative Zusatzfälle, aus Vektorfakten abgeleitet: je eine Bedingung von T13e (Laufmarke, Bindung, Lage zu M_t)
 * VC  Abdeckung: jede Ziel- und Zonenregel mindestens einmal als erste zutreffende Regel
 */

require_once __DIR__ . '/lib.php';
$app = rtrim($argv[1] ?? '', '/');
if (!is_dir("$app/web/inc/app/publish")) {
    fwrite(STDERR, "Aufruf: php h3c2_pure_test.php <App-Verzeichnis>\n");
    exit(2);
}
require_once "$app/web/inc/app/Actor.php";
require_once "$app/web/inc/app/history/HistoryRefSealer.php";
require_once "$app/web/inc/app/publish/ZoneSyncFacts.php";
require_once "$app/web/inc/app/publish/ZoneSyncEvaluator.php";
require_once "$app/web/inc/app/publish/SyncViewPolicy.php";

/** Eingefrorene Prüfsumme der normativen Vektoren (Freigabe Phase B, Commit bf01060; Abschnitt 5p) */
const VECTORS_SHA256 = '6ebf9dd0dc59da7aad509aa9ac67e1640c07fe048b30c3df64eaf138fd75c17d';
const VECTORS_COUNT = 134;

$file = "$app/tests/sync_state_vectors.json";
$bytes = (string)file_get_contents($file);
$doc = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
$admin = new Actor(21, 'h2b_admin', 'admin', '192.0.2.99');
$zoneadmin = new Actor(22, 'h2b_zoneadmin', 'zoneadmin', '192.0.2.99');
$other = new Actor(24, 'h2b_dyndns', 'dyndns', '192.0.2.99');
$sealer = new HistoryRefSealer(HistoryRefSealer::generateKey());
$foreign = new HistoryRefSealer(HistoryRefSealer::generateKey());
$policy = new SyncViewPolicy($sealer);

/* ---------------------------------------------------------------- VI Integrität */
T::section('VI Integrität und Kataloge');
T::eq(VECTORS_SHA256, hash('sha256', $bytes), 'VI01', 'SHA-256 der eingefrorenen Vektordatei');
$ids = array_column($doc['vectors'], 'id');
T::ok($doc['contract'] === 'sync-state-v1' && count($ids) === VECTORS_COUNT && count(array_unique($ids)) === VECTORS_COUNT, 'VI02',
    'Vertrag sync-state-v1, ' . VECTORS_COUNT . ' eindeutige Vektoren');
$cat = $doc['catalog'];
T::eq(['target' => ZoneSyncEvaluator::TARGET_RULES, 'zone' => ZoneSyncEvaluator::ZONE_RULES], $doc['ruleOrder'], 'VI03', 'Regelreihenfolge (First-Match) = Vektordatei');
$ruleCatalog = [];
foreach (SyncViewPolicy::RULE_CATALOG as $rule => [$state, $reasons]) {
    $ruleCatalog[$rule] = [$state, array_map(static fn (?string $r): ?string => $r === '<target>' ? '<Grund des Ziels>' : $r, $reasons)];
}
T::eq([
    'targetStates' => $cat['targetStates'], 'zoneStates' => $cat['zoneStates'], 'publicTargetReasons' => $cat['publicTargetReasons'],
    'prefix' => $cat['publicTargetReasonPrefix'], 'publicZoneReasons' => $cat['publicZoneReasons'], 'fallback' => $cat['publicFallbackReason'],
    'residueKinds' => $cat['residueKinds'], 'hints' => $cat['hints'], 'ruleCatalog' => $cat['ruleCatalog'],
], [
    'targetStates' => SyncViewPolicy::TARGET_STATES, 'zoneStates' => SyncViewPolicy::ZONE_STATES,
    'publicTargetReasons' => SyncViewPolicy::PUBLIC_TARGET_REASONS, 'prefix' => SyncViewPolicy::PUBLIC_TARGET_REASON_PREFIX,
    'publicZoneReasons' => SyncViewPolicy::PUBLIC_ZONE_REASONS, 'fallback' => SyncViewPolicy::FALLBACK_REASON,
    'residueKinds' => SyncViewPolicy::RESIDUE_KINDS, 'hints' => SyncViewPolicy::HINTS, 'ruleCatalog' => $ruleCatalog,
], 'VI04', 'Kataloge (Zustände, Gründe, Präfix, Rückfallgrund, Rückstände, Hinweise, Regelkatalog) = Konstanten des Codes');

/** ZoneSyncFacts aus einem Vektor (benannte Argumente in Konstruktorreihenfolge) */
$factsOf = static fn (array $f): ZoneSyncFacts => new ZoneSyncFacts(...$f);

/** Zielergebnis in Vektorform */
$targetView = static fn (TargetSyncResult $t): array => ['serverId' => $t->serverId, 'rule' => $t->rule, 'state' => $t->state,
    'reason' => $t->reason, 'publicReason' => SyncViewPolicy::publicTargetReason($t->reason), 'evidenceAttemptId' => $t->evidenceAttemptId];
$resultView = static function (ZoneSyncResult $r) use ($targetView): array {
    $publicZone = $r->rule === 'Z6' ? SyncViewPolicy::publicTargetReason($r->reason)
        : ($r->reason === null ? null : (SyncViewPolicy::PUBLIC_ZONE_REASONS[$r->reason] ?? 'UNBEKANNT'));
    $hints = [];
    foreach ($r->targets as $t) {
        foreach ($t->hints as $h) {
            $hints[] = ['serverId' => $t->serverId, 'hint' => $h];
        }
    }
    $p = $r->published;

    return [
        'zone' => ['rule' => $r->rule, 'state' => $r->state, 'reason' => $r->reason, 'publicReason' => $publicZone],
        'targets' => array_map($targetView, $r->targets),
        'p' => $p === null ? null : ['attemptId' => $p->attemptId, 'runId' => $p->runId, 'revisionBasis' => $p->revisionBasis,
            'revisionNo' => $p->revisionNo, 'contentHash' => $p->contentHash, 'renderHash' => $p->renderHash, 'fileHash' => $p->fileHash,
            'soaSerial' => $p->soaSerial, 'observedAt' => $p->observedAt],
        'residues' => array_map(static fn (SyncResidue $x): array => ['serverId' => $x->serverId, 'kind' => $x->kind], $r->residues),
        'hints' => $hints,
    ];
};

/* ---------------------------------------------------------------- VF Faktenkonsistenz */
T::section('VF Faktenkonsistenz (Rohfakten ⇒ derive)');
$bad = [];
foreach ($doc['vectors'] as $v) {
    $f = $v['facts'];
    if ($f['deleted']) {
        continue;
    }
    $runs = [];
    foreach ($f['runs'] as $id => $r) {
        unset($r['as5Marker'], $r['epochPosition']);
        $runs[$id] = $r;
    }
    $strip = static fn (array $rows, array $keys): array => array_map(static fn (array $x): array => array_diff_key($x, array_flip($keys)), $rows);
    $d = ZoneSyncFacts::derive(['zoneId' => $f['zoneId'], 'epoch' => $f['epoch'], 'runMarkers' => $f['runMarkers'], 'runs' => $runs,
        'verification' => $strip($f['verification'], ['mirrorRefId']), 'nameVerification' => $strip($f['nameVerification'], ['mirrorRefId', 'sameZone']),
        'serialRefs' => $f['serialRefs'], 'nameTargets' => $f['nameTargets'], 'attempts' => $f['attempts'], 'attemptTargets' => $f['attemptTargets']]);
    foreach (['runs', 'verification', 'conflicts', 'referenceGaps', 'adminRefIds', 'matches', 'nameVerification'] as $k) {
        if ($d[$k] != $f[$k]) {
            $bad[] = $v['id'] . ":$k";
        }
    }
}
T::eq([], $bad, 'VF01', 'abgeleitete Faktenteile aller Vektoren = ZoneSyncFacts::derive() der Rohfakten');

/* ---------------------------------------------------------------- VE Evaluator je Vektor */
T::section('VE Evaluator je Vektor (' . count($doc['vectors']) . ')');
$hitT = [];
$hitZ = [];
foreach ($doc['vectors'] as $v) {
    $f = $factsOf($v['facts']);
    $r = ZoneSyncEvaluator::evaluate($f);
    $got = $resultView($r);
    $exp = $v['expect'];
    $exp['p'] = $exp['p'];
    T::eq($exp, $got, 'VE-' . $v['id'], $v['title']);
    $hitZ[$got['zone']['rule']] = true;
    foreach ($got['targets'] as $t) {
        $hitT[$t['rule']] = true;
    }
}

/* ---------------------------------------------------------------- VP Projektion */
T::section('VP Rollenprojektion');
$normRef = static function (?array $view, Actor $actor) use ($sealer): ?array {
    if ($view === null || !isset($view['published']['runRef'])) {
        return $view;
    }
    $ref = $view['published']['runRef'];
    try {
        $d = $sealer->open(PublishHistoryReadService::REF_RUN, $actor, $ref);
    } catch (InvalidArgumentException) {
        $d = ['i' => 'ungültig'];
    }
    $view['published']['runRef'] = strlen($ref) === 395 ? '<sealed:run:' . ($d['i'] ?? '?') . '>' : 'Länge ' . strlen($ref);
    return $view;
};
foreach ($doc['vectors'] as $v) {
    if (!isset($v['projection'])) {
        continue;
    }
    $r = ZoneSyncEvaluator::evaluate($factsOf($v['facts']));
    T::eq($v['projection'], ['admin' => $normRef($policy->project($admin, $r), $admin), 'zoneadmin' => $normRef($policy->project($zoneadmin, $r), $zoneadmin)],
        'VP-' . $v['id'], 'vollständige Ausgabe je Rolle (Felder, Werte, Reihenfolge; Laufverweis versiegelt)');
}
$base = ZoneSyncEvaluator::evaluate($factsOf(array_values(array_filter($doc['vectors'], static fn (array $v): bool => $v['id'] === 'SZ-BASE'))[0]['facts']));
$pz = $policy->project($zoneadmin, $base);
$ref = $pz['published']['runRef'] ?? '';
T::ok($policy->project($other, $base) === null && $policy->project(new Actor(25, 'x', '', null), $base) === null, 'VP90', 'andere Rollen ⇒ null');
T::throws(InvalidArgumentException::class, fn () => $sealer->open(PublishHistoryReadService::REF_RUN, $admin, $ref), 'VP91', 'Laufverweis des zoneadmin für admin nicht gültig (akteursgebunden)');
T::throws(InvalidArgumentException::class, fn () => $foreign->open(PublishHistoryReadService::REF_RUN, $zoneadmin, $ref), 'VP92', 'Laufverweis in fremder Sitzung nicht gültig');
$deleted = array_values(array_filter($doc['vectors'], static fn (array $v): bool => $v['id'] === 'Z0'))[0];
T::ok($policy->project($zoneadmin, ZoneSyncEvaluator::evaluate($factsOf($deleted['facts']))) === null, 'VP93', 'gelöschte Zone: zoneadmin null');
$text = json_encode($pz);
T::ok(!preg_match('/"(runId|attemptId|evidenceAttemptId|observationOrderKey|rule|reasonInternal|lastState|lastMethod|fileHash|renderHash|revisionBasis)"/', $text)
    && !str_contains($text, '"60"') && !str_contains($text, ':600'), 'VP94', 'zoneadmin: keine globalen IDs, Regeln, internen Gründe oder Rohwerte');

/* ---------------------------------------------------------------- VD Determinismus und Unveränderlichkeit */
T::section('VD Determinismus und Unveränderlichkeit');
$det = [];
foreach ($doc['vectors'] as $v) {
    $f = $factsOf($v['facts']);
    $before = serialize($f->toArray());
    $a = serialize(ZoneSyncEvaluator::evaluate($f));
    $b = serialize(ZoneSyncEvaluator::evaluate($factsOf($v['facts'])));
    if ($a !== $b || serialize($f->toArray()) !== $before || $f->toArray() !== $v['facts']) {
        $det[] = $v['id'];
    }
}
T::eq([], $det, 'VD01', 'gleiche Fakten ⇒ identisches Ergebnis; Eingabefakten unverändert');
T::ok(!method_exists(ZoneSyncResult::class, 'toArray') && !in_array(JsonSerializable::class, class_implements(ZoneSyncResult::class), true)
    && !method_exists(TargetSyncResult::class, 'toArray'), 'VD02', 'Ergebnisobjekte ohne generische Serialisierung');

/* ---------------------------------------------------------------- VX Fail-closed */
T::section('VX Fail-closed der Projektion');
$t0 = $base->targets[0];
$withTarget = static fn (TargetSyncResult $t, ?string $rule = null, ?string $reason = null): ZoneSyncResult => new ZoneSyncResult($base->zoneId, $base->zoneName, false,
    null, $rule ?? $base->rule, $base->state, $reason ?? $base->reason, [$t, $base->targets[1]], $base->published, [], $base->changed, $base->bindDirty, $base->readAt);
$mk = static fn (string $rule, string $state, ?string $reason, ?int $ev): TargetSyncResult => new TargetSyncResult($t0->serverId, $t0->serverName, $rule, $state, $reason,
    $ev, $t0->registeredAttemptId, $t0->effectiveAttemptId, $t0->relevantRunId, $t0->observedAt, $t0->lastState, $t0->lastMethod,
    $t0->observationOrderKey, $t0->observationOrderBasis, []);
$cases = [
    'VX01 unbekannter interner Grund bei in_sync' => $mk('T14', 'in_sync', 'neuer_grund', 600),
    'VX02 positiver Zustand mit unzulässiger Regel' => $mk('T13e', 'in_sync', null, 600),
    'VX03 unbekannte Regel' => $mk('T99', 'in_sync', null, 600),
    'VX04 in_sync ohne maßgeblichen Versuch' => $mk('T14', 'in_sync', null, null),
    'VX05 unbekannter Zielzustand' => $mk('T14', 'ok', null, 600),
    'VX06 P mit abweichendem S_t' => $mk('T14', 'in_sync', null, 601),
];
foreach ($cases as $name => $t) {
    $id = substr($name, 0, 4);
    $view = $policy->project($zoneadmin, $withTarget($t));
    $va = $policy->project($admin, $withTarget($t));
    T::ok($view['state'] === 'unknown' && $view['reason'] === 'verification_pending' && $view['published'] === null
        && $view['targets'][0]['state'] === ($id === 'VX06' ? 'in_sync' : 'unknown') && $va['state'] === 'unknown' && $va['published'] === null,
        $id, substr($name, 5) . ' ⇒ Zone unknown/verification_pending, kein P');
}
$zBad = new ZoneSyncResult($base->zoneId, $base->zoneName, false, null, 'Z9', 'synced', 'unerwartet', $base->targets, $base->published, [], 0, 0, $base->readAt);
$zUnknown = new ZoneSyncResult($base->zoneId, $base->zoneName, false, null, 'Z7', 'partial', 'neuer_zonengrund', $base->targets, null, [], 0, 0, $base->readAt);
$z6 = new ZoneSyncResult($base->zoneId, $base->zoneName, false, null, 'Z6', 'unknown', 'anderer_grund', [$mk('T3', 'unknown', 'reference_incomplete', null), $base->targets[1]],
    null, [], 0, 0, $base->readAt);
T::ok($policy->project($zoneadmin, $zBad)['state'] === 'unknown' && $policy->project($zoneadmin, $zUnknown)['reason'] === 'verification_pending'
    && $policy->project($zoneadmin, $z6)['reason'] === 'verification_pending' && SyncViewPolicy::publicTargetReason('neu') === 'verification_pending',
    'VX07', 'Zonengrund außerhalb des Katalogs bzw. Z6 mit fremdem Grund ⇒ verification_pending; unbekannter Zielgrund nie durchgereicht');

/* ---------------------------------------------------------------- VZ Zusatzfälle (nicht normativ) */
// Aus den Fakten eingefrorener Vektoren abgeleitete Einzelfälle, die je eine Bedingung des gebundenen Nachweises (A3) bzw.
// der Laufmarke (T13e a) isoliert prüfen. Die Vektordatei bleibt unverändert; Erwartung jeweils T13e nach Abschnitt 5p.
T::section('VZ Zusatzfälle zu T13e (aus Vektorfakten abgeleitet)');
$baseFacts = array_values(array_filter($doc['vectors'], static fn (array $v): bool => $v['id'] === 'SZ-BASE'))[0]['facts'];
$rule1 = static fn (array $f): string => ZoneSyncEvaluator::evaluate($factsOf($f))->targets[0]->rule;
$refIdx = static fn (array $f, string $source, int $server): int => array_keys(array_filter($f['serialRefs'],
    static fn (array $r): bool => $r['source'] === $source && $r['attemptId'] === 600 && $r['serverId'] === $server))[0];
$mOf = static fn (array $f): array => array_values(array_filter($f['serialRefs'], static fn (array $r): bool => $r['id'] === $f['verification'][0]['mirrorRefId']))[0];
$noMarker = $baseFacts;
$noMarker['runMarkers'] = array_values(array_diff($noMarker['runMarkers'], [60]));
$noMarker['runs'][60]['as5Marker'] = false;
$late = $baseFacts;
$late['serialRefs'][$refIdx($late, 'agent_check', 1)]['recordedAt'] = '2026-12-31 23:00:00.000000';
$afterM = $baseFacts;
$afterM['serialRefs'][$refIdx($afterM, 'agent_check', 1)]['id'] = $mOf($afterM)['id'] + 500;
$intentRun = $baseFacts;
$intentRun['serialRefs'][$refIdx($intentRun, 'intent', 1)]['runKey'] = 59;
$checkZone = $baseFacts;
$checkZone['serialRefs'][$refIdx($checkZone, 'agent_check', 1)]['zoneId'] = 7;
T::eq(['T14', 'T13e', 'T13e', 'T13e', 'T13e', 'T13e'], [$rule1($baseFacts), $rule1($noMarker), $rule1($late), $rule1($afterM), $rule1($intentRun), $rule1($checkZone)],
    'VZ01', 'Ausgangsfall T14; jeweils T13e: Lauf ohne AS5-Laufmarke, agent_check mit späterem Zeitpunkt als M_t, agent_check mit ID nach M_t, intent mit fremdem Lauf, agent_check mit fremder Zone');

/* ---------------------------------------------------------------- VC Abdeckung */
T::section('VC Matrixabdeckung');
T::eq([[], []], [array_values(array_diff(ZoneSyncEvaluator::TARGET_RULES, array_keys($hitT))), array_values(array_diff(ZoneSyncEvaluator::ZONE_RULES, array_keys($hitZ)))],
    'VC01', 'jede Ziel- (21) und Zonenregel (13) mindestens einmal erster Treffer');

T::finish('h3c2_pure');
