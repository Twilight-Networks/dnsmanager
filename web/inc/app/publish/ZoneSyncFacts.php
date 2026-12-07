<?php
/**
 * Datei: inc/app/publish/ZoneSyncFacts.php
 * Zweck: Unveränderliche Synchronisationsfakten einer Zone zu einem Lesestand (H3c1, docs/ARCHITECTURE_HISTORY.md
 *        Abschnitt 5o, E176/E178). Eingabe des späteren reinen ZoneSyncEvaluator (H3c2); selbst KEINE Zustandsableitung.
 *
 * INTERN: Die Fakten enthalten Werte, die zoneadmins nie erhalten dürfen (frühere Zonen-IDs desselben normalisierten
 * Namens, Versuchs- und Lauf-IDs, Agent-Rohwerte, Fencing-Codes, Reaktivierungen). Sie verlassen den Core nie; die
 * rollenbezogene Projektion folgt mit H3c2 (SyncViewPolicy). Statisch geprüft: kein Adapter kennt diese Klasse.
 *
 * Inhalt (alle Listen in fester Ordnung):
 * - zone/head/changed/bindDirty/currentHash: Stand der aktuellen Zone in derselben Lesesicht (currentHash nicht sperrend
 *   gelesen, zs1, vergleichbar mit head.hash).
 * - targets (aktive zugewiesene Server = T), inactiveAssignments (zugewiesen, deaktiviert).
 * - attempts/attemptTargets: alle Versuche der zone_id (kein Abfragefenster) mit Zielzeilen, Kanälen und Agent-Feldern.
 * - runs: alle referenzierten Läufe (Versuche, Beobachtungen, Cleanup) mit Status, Wasserstand, J5-Lebendigkeit, AS5-
 *   Laufmarke und Lage zur Epoche (before | at | after | none); B1.
 * - verification: Beobachtungen je Server (last_* aktuell, verified_* nur historisch, E171) mit mirrorRefId (M_t).
 * - serialRefs: alle Referenzzeilen des normalisierten Namens (auch früherer Zonen-IDs: sameZone = false), ungeordnete
 *   Zeilen auch ohne Werte; epoch, runMarkers (alle AS5-Laufmarken, auch ohne Epoche; Review PR #115, R4).
 * - nameVerification: Beobachtungen FRÜHERER Zonen-IDs desselben normalisierten Namens mit mirrorRefId – nur interne
 *   Namensfakten für Referenzlücken, nie aktuelle Beobachtung (Review PR #115, R2).
 * - nameTargets: Journal-Zielzeilen des normalisierten Namens über alle Zonen-IDs (für B1-Rückfallerkennung und B3).
 * - conflicts: agent_check mit Serial-Code (reject oder would_reject) je Paar mit den Serials für KR2 (neue Serial des
 *   konfliktbehafteten Versuchs aus dem Journal-Bezug, Datei- und ausgelieferte Serial); newSerial = null, wenn der
 *   Journal-Bezug fehlt, mehrdeutig ist oder in Zonen-ID bzw. Lauf-ID widerspricht (journalRef missing | ambiguous |
 *   contradicting | ok; B3, Review PR #115 R3: keine unbegründete Auflösung).
 * - referenceGaps: unvollständige Referenzdaten je Server (fallback_run, open_intent, loss, uncertain_order,
 *   unmirrored_observation, je mit zoneId/sameZone) – OHNE Aufhebung durch administrative Referenzen (B1); adminRefIds
 *   getrennt.
 * - matches je Server: hashMatches (Versuche mit file_hash = last_file_hash) und candidates (K: zusätzlich
 *   soa_serial = last_served_serial = last_file_serial) – B2, Auswertung in H3c2.
 * - reactivations, cleanup, readAt.
 */

final class ZoneSyncFacts
{
    /**
     * @param array<string, mixed>|null           $zone
     * @param array<string, mixed>|null           $head
     * @param list<array<string, mixed>>          $targets
     * @param list<array<string, mixed>>          $inactiveAssignments
     * @param list<array<string, mixed>>          $attempts
     * @param list<array<string, mixed>>          $attemptTargets
     * @param array<int, array<string, mixed>>    $runs
     * @param list<array<string, mixed>>          $verification
     * @param list<array<string, mixed>>          $serialRefs
     * @param array{id: int, runKey: int, recordedAt: string}|null $epoch
     * @param list<int>                           $runMarkers
     * @param list<array<string, mixed>>          $nameTargets
     * @param list<array<string, mixed>>          $conflicts
     * @param list<array<string, mixed>>          $referenceGaps
     * @param list<int>                           $adminRefIds
     * @param array<int, array{hashMatches: list<int>, candidates: list<int>}> $matches
     * @param array<int, list<int>>               $reactivations
     * @param list<array<string, mixed>>          $cleanup
     * @param list<array<string, mixed>>          $nameVerification Beobachtungen früherer Zonen-IDs desselben Namens (intern, R2)
     */
    public function __construct(
        public readonly int $zoneId,
        public readonly string $readAt,
        public readonly bool $deleted,
        public readonly ?array $zone,
        public readonly ?array $head,
        public readonly ?string $currentHash,
        public readonly ?int $bindDirty,
        public readonly array $targets,
        public readonly array $inactiveAssignments,
        public readonly array $attempts,
        public readonly array $attemptTargets,
        public readonly array $runs,
        public readonly array $verification,
        public readonly array $serialRefs,
        public readonly ?array $epoch,
        public readonly array $runMarkers,
        public readonly array $nameTargets,
        public readonly array $conflicts,
        public readonly array $referenceGaps,
        public readonly array $adminRefIds,
        public readonly array $matches,
        public readonly array $reactivations,
        public readonly array $cleanup,
        public readonly array $nameVerification = []
    ) {
    }

    /** Gelöschte Zone (nur admin; Z0 – kein Sync-Zustand) */
    public static function deletedZone(int $zoneId, string $readAt, string $zoneName, string $deletedAt): self
    {
        return new self($zoneId, $readAt, true, ['id' => $zoneId, 'name' => $zoneName, 'deletedAt' => $deletedAt], null, null, null,
            [], [], [], [], [], [], [], null, [], [], [], [], [], [], [], []);
    }

    /** Lage eines Laufs zur AS5-Epoche (B1): none = keine Epoche */
    public static function epochPosition(int $runId, ?array $epoch): string
    {
        if ($epoch === null) {
            return 'none';
        }

        return $runId < $epoch['runKey'] ? 'before' : ($runId === $epoch['runKey'] ? 'at' : 'after');
    }

    /**
     * Ableitung der reinen Faktenteile (ohne Datenbank): Lauf-Merkmale, M_t, Konflikte, Referenzlücken, Treffer.
     * Bewusst ohne Zustandsableitung (T1–T16, Z0–Z12 folgen mit H3c2).
     *
     * @param array<string, mixed> $raw Rohfakten aus ZoneSyncReadService
     * @return array<string, mixed>
     */
    public static function derive(array $raw): array
    {
        $epoch = $raw['epoch'];
        $markers = array_fill_keys($raw['runMarkers'], true);
        $serialCodes = ['stale_serial', 'serial_conflict', 'serial_undefined'];

        // Läufe: J5-Lebendigkeit, AS5-Laufmarke, Lage zur Epoche
        $runs = [];
        foreach ($raw['runs'] as $id => $r) {
            $runs[$id] = $r + ['as5Marker' => isset($markers[$id]), 'epochPosition' => self::epochPosition($id, $epoch)];
        }

        // M_t: geordnete Spiegelzeile der aktuellen Beobachtung (Quelle = last_method, zone_verify ≙ monitoring,
        // run_key = last_run_id, gleiche Werte, order_certain = 1, gleiche zone_id, höchste ID); für historische
        // Beobachtungen (Review PR #115, R2) mit deren eigener zone_id
        $mirrorOf = static function (array $v, array $serialRefs): ?int {
            $method = $v['lastMethod'] === 'zone_verify' ? 'monitoring' : $v['lastMethod'];
            $mirror = null;
            foreach ($serialRefs as $r) {
                if ($r['zoneId'] === $v['zoneId'] && $r['serverId'] === $v['serverId'] && $r['source'] === $method
                    && $r['runKey'] === ($v['lastRunId'] ?? 0) && $r['orderCertain'] === 1 && $r['obsState'] === $v['lastState']
                    && $r['fileSerial'] === $v['lastFileSerial'] && $r['fileHash'] === $v['lastFileHash']
                    && $r['servedSerial'] === $v['lastServedSerial']) {
                    $mirror = max($mirror ?? 0, $r['id']);
                }
            }

            return $mirror;
        };
        $verification = [];
        foreach ($raw['verification'] as $v) {
            $verification[] = $v + ['mirrorRefId' => $mirrorOf($v, $raw['serialRefs'])];
        }
        // R2: Beobachtungen früherer Zonen-IDs desselben normalisierten Namens – nur interne Namensfakten
        $nameVerification = [];
        foreach ($raw['nameVerification'] ?? [] as $v) {
            if ($v['zoneId'] === $raw['zoneId']) {
                continue;   // aktuelle Zone nur über verification
            }
            $nameVerification[] = $v + ['mirrorRefId' => $mirrorOf($v, $raw['serialRefs']), 'sameZone' => false];
        }

        // B3: Konfliktreferenzen mit den Serials für KR2. Der Journal-Bezug gilt nur, wenn GENAU eine Zielzeile des
        // normalisierten Namens zu attempt_id × server_id existiert UND deren Zonen-ID und Lauf-ID mit der Referenz
        // übereinstimmen (Review PR #115, R3); fehlend, mehrdeutig oder widersprüchlich ⇒ newSerial = null.
        $journal = [];
        foreach ($raw['nameTargets'] as $j) {
            $journal[$j['attemptId'] . '|' . $j['serverId']][] = $j;
        }
        $conflicts = [];
        foreach ($raw['serialRefs'] as $r) {
            if ($r['source'] !== 'agent_check' || !in_array($r['decision'], ['reject', 'would_reject'], true)
                || !in_array($r['code'], $serialCodes, true)) {
                continue;
            }
            $hit = $r['attemptId'] === null ? [] : ($journal[$r['attemptId'] . '|' . $r['serverId']] ?? []);
            $ref = match (true) {
                $hit === [] => 'missing',
                count($hit) > 1 => 'ambiguous',
                $hit[0]['zoneId'] !== $r['zoneId'] || $hit[0]['runId'] !== $r['runKey'] => 'contradicting',
                default => 'ok',
            };
            $known = $ref === 'ok';
            $conflicts[] = [
                'refId' => $r['id'], 'serverId' => $r['serverId'], 'zoneId' => $r['zoneId'], 'sameZone' => $r['zoneId'] === $raw['zoneId'],
                'attemptId' => $r['attemptId'], 'runKey' => $r['runKey'], 'orderCertain' => $r['orderCertain'],
                'decision' => $r['decision'], 'code' => $r['code'],
                'newSerial' => $known ? $hit[0]['soaSerial'] : null, 'newSerialKnown' => $known, 'journalRef' => $ref,
                'fileSerial' => $r['fileSerial'], 'servedSerial' => $r['servedSerial'], 'recordedAt' => $r['recordedAt'],
            ];
        }

        // B1: Referenzlücken je Server (ohne Aufhebung durch administrative Referenzen); zoneId/sameZone kennzeichnen
        // Lücken aus früheren Zonen-IDs desselben normalisierten Namens (intern)
        $gap = static fn (int $serverId, string $kind, ?int $runKey, ?int $attemptId, ?int $refId, ?string $at, ?int $zoneId): array => [
            'serverId' => $serverId, 'kind' => $kind, 'runKey' => $runKey, 'attemptId' => $attemptId, 'refId' => $refId, 'at' => $at,
            'zoneId' => $zoneId, 'sameZone' => $zoneId === $raw['zoneId'],
        ];
        $gaps = [];
        $adminRefIds = [];
        if ($epoch !== null) {
            $seen = [];
            foreach ($raw['nameTargets'] as $j) {
                $key = $j['runId'] . '|' . $j['serverId'];
                if ($j['zoneProtocol'] === 'as2' && $j['runId'] > $epoch['runKey'] && !isset($markers[$j['runId']]) && !isset($seen[$key])) {
                    $seen[$key] = true;
                    $gaps[] = $gap($j['serverId'], 'fallback_run', $j['runId'], $j['attemptId'], null, null, $j['zoneId']);
                }
            }
        }
        $completed = [];
        foreach ($raw['serialRefs'] as $r) {
            if (in_array($r['source'], ['agent_check', 'no_report', 'loss'], true) && $r['attemptId'] !== null) {
                $completed[$r['attemptId'] . '|' . $r['serverId']] = true;
            }
        }
        foreach ($raw['serialRefs'] as $r) {
            if ($r['source'] === 'admin') {
                $adminRefIds[] = $r['id'];
                continue;
            }
            $kind = null;
            if ($r['source'] === 'intent' && !isset($completed[$r['attemptId'] . '|' . $r['serverId']])) {
                $kind = 'open_intent';
            } elseif ($r['source'] === 'loss') {
                $kind = 'loss';
            } elseif ($r['orderCertain'] === 0) {
                $kind = 'uncertain_order';
            }
            if ($kind !== null) {
                $gaps[] = $gap($r['serverId'], $kind, $r['runKey'], $r['attemptId'], $r['id'], $r['recordedAt'], $r['zoneId']);
            }
        }
        foreach (array_merge($verification, $nameVerification) as $v) {
            if ($v['mirrorRefId'] === null && $epoch !== null && strcmp($v['lastObservedAt'], $epoch['recordedAt']) > 0) {
                $gaps[] = $gap($v['serverId'], 'unmirrored_observation', $v['lastRunId'], null, null, $v['lastObservedAt'], $v['zoneId']);
            }
        }
        usort($gaps, static fn (array $a, array $b): int => [$a['serverId'], $a['kind'], $a['refId'] ?? 0, $a['runKey'] ?? 0, $a['zoneId'] ?? 0]
            <=> [$b['serverId'], $b['kind'], $b['refId'] ?? 0, $b['runKey'] ?? 0, $b['zoneId'] ?? 0]);

        // B2: Treffer je Server (nur registrierte Versuche der zone_id)
        $registered = [];
        foreach ($raw['attemptTargets'] as $t) {
            $registered[$t['serverId']][$t['attemptId']] = true;
        }
        $byId = [];
        foreach ($raw['attempts'] as $a) {
            $byId[$a['id']] = $a;
        }
        $matches = [];
        foreach ($verification as $v) {
            $hash = [];
            $cand = [];
            foreach (array_keys($registered[$v['serverId']] ?? []) as $aid) {
                $a = $byId[$aid] ?? null;
                if ($a === null || $v['lastFileHash'] === null || $a['fileHash'] !== $v['lastFileHash']) {
                    continue;
                }
                $hash[] = $aid;
                if ($v['lastServedSerial'] !== null && $v['lastFileSerial'] !== null && $a['soaSerial'] === $v['lastServedSerial']
                    && $a['soaSerial'] === $v['lastFileSerial']) {
                    $cand[] = $aid;
                }
            }
            sort($hash);
            sort($cand);
            $matches[$v['serverId']] = ['hashMatches' => $hash, 'candidates' => $cand];
        }

        return ['runs' => $runs, 'verification' => $verification, 'conflicts' => $conflicts, 'referenceGaps' => $gaps,
            'adminRefIds' => $adminRefIds, 'matches' => $matches, 'nameVerification' => $nameVerification];
    }

    /** Vollständige Darstellung (Tests, Vektoren H3c2); INTERN */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
