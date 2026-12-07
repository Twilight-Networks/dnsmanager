<?php
/**
 * Datei: inc/app/publish/ZoneSyncResult.php
 * Zweck: Unveränderliche interne Ergebnisobjekte des ZoneSyncEvaluator (H3c2, docs/ARCHITECTURE_HISTORY.md Abschnitt 5p,
 *        „Interner Ergebnisvertrag“): Zonenergebnis, Zielergebnisse, nachgewiesener Stand P und Rückstände.
 *
 * INTERN: Die Objekte enthalten Werte, die zoneadmins nie erhalten (Versuchs- und Lauf-IDs, interne Gründe, Rohzustände der
 * Beobachtung). Es gibt bewusst keine generische Serialisierung (kein toArray(), kein JsonSerializable); einziger Abnehmer
 * ist SyncViewPolicy mit expliziten Feldlisten je Rolle. Die Anzeigewerte (Namen, Beobachtungszeitpunkte) trägt das Ergebnis
 * selbst, damit die Projektion die Fakten nicht kennen muss.
 */

/** Ergebnis je aktuellem Ziel t (Zielmatrix T1–T16, erster Treffer) */
final class TargetSyncResult
{
    /**
     * @param list<string> $hints z. B. fence_would_reject (L2, nur admin)
     */
    public function __construct(
        public readonly int $serverId,
        public readonly string $serverName,
        public readonly string $rule,
        public readonly string $state,
        public readonly ?string $reason,
        public readonly ?int $evidenceAttemptId,
        public readonly ?int $registeredAttemptId,
        public readonly ?int $effectiveAttemptId,
        public readonly ?int $relevantRunId,
        public readonly ?string $observedAt,
        public readonly ?string $lastState,
        public readonly ?string $lastMethod,
        public readonly ?int $observationOrderKey,
        public readonly ?string $observationOrderBasis,
        public readonly array $hints
    ) {
    }
}

/** Nachgewiesener veröffentlichter Stand P (P-Vertrag 5o; flüchtig, nie gespeichert) */
final class PublishedState
{
    public function __construct(
        public readonly int $attemptId,
        public readonly int $runId,
        public readonly string $revisionBasis,
        public readonly ?int $revisionNo,
        public readonly string $contentHash,
        public readonly string $renderHash,
        public readonly string $fileHash,
        public readonly int $soaSerial,
        public readonly string $observedAt
    ) {
    }
}

/** Rückstand eines Servers außerhalb der aktuellen Zielmenge (ohne Zustandswirkung) */
final class SyncResidue
{
    public function __construct(
        public readonly int $serverId,
        public readonly string $serverName,
        public readonly string $nameSource,
        public readonly string $kind
    ) {
    }
}

/** Ergebnis je Zone (Zonenmatrix Z0–Z12, erster Treffer) */
final class ZoneSyncResult
{
    /**
     * @param list<TargetSyncResult> $targets nach Server-ID
     * @param list<SyncResidue>      $residues nach Server-ID
     */
    public function __construct(
        public readonly int $zoneId,
        public readonly string $zoneName,
        public readonly bool $deleted,
        public readonly ?string $deletedAt,
        public readonly string $rule,
        public readonly string $state,
        public readonly ?string $reason,
        public readonly array $targets,
        public readonly ?PublishedState $published,
        public readonly array $residues,
        public readonly ?int $changed,
        public readonly ?int $bindDirty,
        public readonly string $readAt
    ) {
    }
}
