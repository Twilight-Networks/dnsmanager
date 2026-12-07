<?php
/**
 * Datei: inc/app/publish/SyncViewPolicy.php
 * Zweck: Rollenbezogene Projektion des Synchronisationsergebnisses (H3c2, docs/ARCHITECTURE_HISTORY.md Abschnitt 5p,
 *        „Öffentlicher Feld- und Wertevertrag“; E186, E10, Q7).
 *
 * Regeln:
 * - Explizite Feldlisten je Rolle; keine generische Serialisierung des Ergebnisses oder der Fakten.
 * - Gründe nur über die Kataloge (PUBLIC_TARGET_REASONS, Präfix observation_unknown:, PUBLIC_ZONE_REASONS); ein unbekannter
 *   interner Grund wird nie durchgereicht.
 * - Fail-closed: Jedes Ziel- und Zonenergebnis wird gegen RULE_CATALOG geprüft (Regel bekannt, Zustand und interner Grund
 *   zulässig, S_t genau bei T13b–T16). Eine Verletzung macht das Ziel zu unknown/verification_pending und die Zone zu
 *   unknown/verification_pending ohne published – nie ein positiver Zustand.
 * - zoneadmin: keine globalen IDs (Lauf, Versuch, Wasserstand), keine internen Gründe, keine Agent-Rohwerte; der Lauf von P
 *   nur als versiegelter Verweis (HistoryRefSealer, Zweck der Publish History, feste Länge). admin zusätzlich die in 5p
 *   freigegebenen Diagnosefelder. Andere Rollen ⇒ null. Gelöschte Zone (Z0) nur admin.
 * - Die Kataloge entsprechen der normativen Vektordatei tests/sync_state_vectors.json (Prüfung in den Tests); zur Laufzeit
 *   wird keine Datei gelesen.
 */

require_once __DIR__ . '/../Actor.php';
require_once __DIR__ . '/../history/HistoryRefSealer.php';
require_once __DIR__ . '/../history/HistoryTime.php';
require_once __DIR__ . '/PublishHistoryReadService.php';
require_once __DIR__ . '/ZoneSyncResult.php';

final class SyncViewPolicy
{
    public const FALLBACK_REASON = 'verification_pending';

    /** Zulässige Zustände und interne Gründe je Regel ('observation_unknown:*' = Präfix; '<target>' = Grund des Ziels) */
    public const RULE_CATALOG = [
        'T1' => ['unknown', ['publish_in_progress', 'publish_interrupted']], 'T2' => ['never_confirmed', ['never_published_to_target']],
        'T3' => ['unknown', ['reference_incomplete']], 'T4' => ['unknown', ['server_reactivated']],
        'T5' => ['unknown', ['legacy_only', 'no_observation']], 'T6' => ['unknown', ['observation_outdated', 'stale_rejection']],
        'T7' => ['unknown', ['cleanup_after_observation']], 'T8' => ['unknown', ['observation_unmirrored']],
        'T9' => ['unknown', ['observation_unknown:*']], 'T10' => ['unknown', ['served_file_unknown']], 'T11' => ['differs', ['not_served']],
        'T12' => ['differs', ['serial_differs']], 'T13a' => ['unknown', ['contradicting_evidence', 'ambiguous_file_match']],
        'T13' => ['differs', ['unknown_file']], 'T13b' => ['unknown', ['contradicting_evidence']],
        'T13c' => ['unknown', ['serial_decision_conflict']], 'T13d' => ['unknown', ['pre_epoch_evidence']],
        'T13e' => ['unknown', ['reference_incomplete']], 'T14' => ['in_sync', [null]], 'T15' => ['content_equal', ['serial_divergent']],
        'T16' => ['behind', ['older_publication']],
        'Z0' => ['deleted', ['deleted']], 'Z1' => ['unknown', ['publish_in_progress', 'publish_interrupted']], 'Z2' => ['unknown', ['no_head']],
        'Z3' => ['unknown', ['unrecorded_change']], 'Z5' => ['unknown', ['no_targets']], 'Z4' => ['unverified', ['never_published']],
        'Z6' => ['unknown', ['<target>']], 'Z7' => ['partial', ['targets_diverge', 'serial_divergent']],
        'Z8' => ['unknown', ['published_without_revision']], 'Z9' => ['synced', [null]], 'Z10' => ['pending_clean', ['pending']],
        'Z11' => ['unknown', ['pending_flag_only']], 'Z12' => ['unknown', ['head_differs_without_pending']],
    ];

    /** Interner ⇒ öffentlicher Grund eines Ziels (Spalte „Grund öffentlich“, Abschnitt 5o) */
    public const PUBLIC_TARGET_REASONS = [
        'publish_in_progress' => 'publication_running', 'publish_interrupted' => 'publication_running',
        'never_published_to_target' => 'never_published_to_target', 'reference_incomplete' => 'verification_pending',
        'server_reactivated' => 'target_confirmation_pending', 'legacy_only' => 'verification_pending',
        'no_observation' => 'verification_pending', 'observation_outdated' => 'verification_pending',
        'stale_rejection' => 'verification_pending', 'cleanup_after_observation' => 'verification_pending',
        'observation_unmirrored' => 'verification_pending', 'served_file_unknown' => 'verification_failed',
        'not_served' => 'not_served', 'serial_differs' => 'serial_mismatch', 'contradicting_evidence' => 'verification_failed',
        'ambiguous_file_match' => 'verification_failed', 'unknown_file' => 'unknown_file',
        'serial_decision_conflict' => 'verification_pending', 'pre_epoch_evidence' => 'verification_pending',
        'serial_divergent' => 'serial_divergent', 'older_publication' => 'older_publication',
    ];
    public const PUBLIC_TARGET_REASON_PREFIX = ['observation_unknown:' => 'verification_failed'];

    /** Interner ⇒ öffentlicher Grund der Zone (Z6: Grund des Ziels) */
    public const PUBLIC_ZONE_REASONS = [
        'publish_in_progress' => 'publication_running', 'publish_interrupted' => 'publication_running', 'no_head' => 'no_head',
        'unrecorded_change' => 'unrecorded_change', 'no_targets' => 'no_targets', 'never_published' => 'never_published',
        'targets_diverge' => 'targets_diverge', 'serial_divergent' => 'serial_divergent',
        'published_without_revision' => 'published_without_revision', 'pending' => 'pending',
        'pending_flag_only' => 'pending_flag_only', 'head_differs_without_pending' => 'head_differs_without_pending',
        'deleted' => 'deleted',
    ];

    public const TARGET_STATES = ['in_sync', 'content_equal', 'behind', 'differs', 'unknown', 'never_confirmed'];
    public const ZONE_STATES = ['synced', 'pending_clean', 'partial', 'unknown', 'unverified', 'deleted'];
    public const RESIDUE_KINDS = ['residue', 'residue_inactive_server', 'residue_unknown', 'residue_inactive_unobserved'];
    public const HINTS = ['fence_would_reject'];
    /** Regeln mit maßgeblichem Versuch S_t */
    private const EVIDENCE_RULES = ['T13b', 'T13c', 'T13d', 'T13e', 'T14', 'T15', 'T16'];

    public function __construct(private readonly HistoryRefSealer $sealer)
    {
    }

    /**
     * Projektion je Rolle. null = keine Information (andere Rolle, gelöschte Zone für Nicht-Admins).
     *
     * @return array<string, mixed>|null
     */
    public function project(Actor $actor, ZoneSyncResult $r): ?array
    {
        $admin = $actor->isAdmin();
        if (!$admin && $actor->role !== 'zoneadmin') {
            return null;
        }
        $timeBasis = HistoryTime::basis();
        if ($r->deleted || $r->rule === 'Z0') {
            if (!$admin || !$r->deleted || $r->rule !== 'Z0') {
                return null;
            }
            return ['zoneId' => $r->zoneId, 'zoneName' => $r->zoneName, 'deleted' => true, 'deletedAt' => $r->deletedAt,
                'state' => 'deleted', 'reason' => 'deleted', 'readAt' => $r->readAt, 'timeBasis' => $timeBasis];
        }

        $targets = [];
        $invalid = false;
        foreach ($r->targets as $t) {
            $valid = self::validTarget($t);
            $invalid = $invalid || !$valid;
            $row = ['serverId' => $t->serverId, 'serverName' => $t->serverName, 'nameSource' => 'current',
                'state' => $valid ? $t->state : 'unknown', 'reason' => $valid ? self::publicTargetReason($t->reason) : self::FALLBACK_REASON,
                'observedAt' => $t->observedAt];
            if ($admin) {
                $row += ['rule' => $t->rule, 'reasonInternal' => $t->reason, 'evidenceAttemptId' => $t->evidenceAttemptId,
                    'lastState' => $t->lastState, 'lastMethod' => $t->lastMethod, 'observationOrderKey' => $t->observationOrderKey,
                    'observationOrderBasis' => $t->observationOrderBasis, 'fenceWouldReject' => in_array('fence_would_reject', $t->hints, true)];
            }
            $targets[] = $row;
        }
        $invalid = $invalid || !self::validZone($r) || !self::validPublished($r);
        $out = ['zoneId' => $r->zoneId, 'zoneName' => $r->zoneName, 'deleted' => false,
            'state' => $invalid ? 'unknown' : $r->state,
            'reason' => $invalid ? self::FALLBACK_REASON : self::publicZoneReason($r),
            'changed' => $r->changed, 'bindDirty' => $r->bindDirty];
        if ($admin) {
            $out += ['rule' => $r->rule, 'reasonInternal' => $r->reason];
        }
        $p = $invalid ? null : $r->published;
        if ($p === null) {
            $out['published'] = null;
        } else {
            $pub = ['revisionNo' => $p->revisionNo, 'contentHash' => $p->contentHash, 'soaSerial' => $p->soaSerial, 'observedAt' => $p->observedAt,
                'runRef' => $this->sealer->seal(PublishHistoryReadService::REF_RUN, $actor, ['i' => $p->runId])];
            if ($admin) {
                $pub += ['attemptId' => $p->attemptId, 'runId' => $p->runId, 'revisionBasis' => $p->revisionBasis, 'renderHash' => $p->renderHash,
                    'fileHash' => $p->fileHash];
            }
            $out['published'] = $pub;
        }
        $out['targets'] = $targets;
        $out['residues'] = array_values(array_map(static fn (SyncResidue $x): array => ['serverId' => $x->serverId, 'serverName' => $x->serverName,
            'nameSource' => $x->nameSource === 'observation' ? 'observation' : 'current',
            'kind' => in_array($x->kind, self::RESIDUE_KINDS, true) ? $x->kind : 'residue_unknown'], $r->residues));
        $out['readAt'] = $r->readAt;
        $out['timeBasis'] = $timeBasis;

        return $out;
    }

    /** Öffentlicher Grund eines Ziels oder Rückfallgrund (nie Durchreichen) */
    public static function publicTargetReason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }
        if (isset(self::PUBLIC_TARGET_REASONS[$reason])) {
            return self::PUBLIC_TARGET_REASONS[$reason];
        }
        foreach (self::PUBLIC_TARGET_REASON_PREFIX as $prefix => $public) {
            if (str_starts_with($reason, $prefix)) {
                return $public;
            }
        }

        return self::FALLBACK_REASON;
    }

    private static function publicZoneReason(ZoneSyncResult $r): ?string
    {
        if ($r->rule === 'Z6') {
            return self::publicTargetReason($r->reason);
        }
        if ($r->reason === null) {
            return null;
        }

        return self::PUBLIC_ZONE_REASONS[$r->reason] ?? self::FALLBACK_REASON;
    }

    /** Ziel gegen RULE_CATALOG (Zustand, interner Grund, S_t) */
    private static function validTarget(TargetSyncResult $t): bool
    {
        $c = self::RULE_CATALOG[$t->rule] ?? null;
        if ($c === null || !str_starts_with($t->rule, 'T') || $c[0] !== $t->state || !in_array($t->state, self::TARGET_STATES, true)) {
            return false;
        }
        $reasonOk = in_array($t->reason, $c[1], true)
            || ($c[1] === ['observation_unknown:*'] && is_string($t->reason) && str_starts_with($t->reason, 'observation_unknown:'));
        $evidenceOk = in_array($t->rule, self::EVIDENCE_RULES, true) ? $t->evidenceAttemptId !== null : $t->evidenceAttemptId === null;
        $hintsOk = array_diff($t->hints, self::HINTS) === [];

        return $reasonOk && $evidenceOk && $hintsOk;
    }

    /** Zone gegen RULE_CATALOG; Z6 trägt den Grund des ersten unbekannten Ziels */
    private static function validZone(ZoneSyncResult $r): bool
    {
        $c = self::RULE_CATALOG[$r->rule] ?? null;
        if ($c === null || !str_starts_with($r->rule, 'Z') || $c[0] !== $r->state || !in_array($r->state, self::ZONE_STATES, true)) {
            return false;
        }
        if ($r->rule === 'Z6') {
            foreach ($r->targets as $t) {
                if ($t->state === 'unknown' || $t->state === 'never_confirmed') {
                    return $t->reason === $r->reason;
                }
            }
            return false;
        }
        if (!in_array($r->reason, $c[1], true)) {
            return false;
        }
        // positive Zonenzustände nur mit P und nur, wenn alle Ziele zum P-Vertrag gehören
        if (in_array($r->rule, ['Z8', 'Z9', 'Z10', 'Z11', 'Z12'], true)) {
            if ($r->published === null || $r->targets === []) {
                return false;
            }
            foreach ($r->targets as $t) {
                if (!in_array($t->state, ['in_sync', 'content_equal', 'behind'], true) || $t->evidenceAttemptId !== $r->published->attemptId) {
                    return false;
                }
            }
        }

        return true;
    }

    /** P nur mit identischem S_t aller Ziele im P-Vertrag */
    private static function validPublished(ZoneSyncResult $r): bool
    {
        if ($r->published === null) {
            return true;
        }
        if ($r->targets === []) {
            return false;
        }
        foreach ($r->targets as $t) {
            if (!in_array($t->state, ['in_sync', 'content_equal', 'behind'], true) || $t->evidenceAttemptId !== $r->published->attemptId) {
                return false;
            }
        }

        return $r->published->revisionBasis === 'head' || $r->published->revisionNo === null;
    }
}
