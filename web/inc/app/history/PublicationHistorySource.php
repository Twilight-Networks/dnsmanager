<?php
/**
 * Datei: inc/app/history/PublicationHistorySource.php
 * Zweck: Veröffentlichungsbezug der History-Lesepfade (H3c1, docs/ARCHITECTURE_HISTORY.md Abschnitt 5o).
 *
 * INTERNE Schnittstelle des Core (kein Web- oder MCP-Vertrag): ZoneHistoryReadService ergänzt Revisionen um ihre
 * Veröffentlichungen und die Filteroptionen um Operationen und Akteure der Publish-Läufe, ohne selbst Journaldaten zu
 * lesen (die History-Lesepfade kennen das Publish-Journal nicht; R11). Implementierung: PublishHistoryReadService.
 *
 * Vorbedingung wie HistoryEventSource: Die übergebene Lesesicht ist aktiv und gehört zu derselben Verbindung
 * (ReadSnapshot::assertActiveOn); die Quelle öffnet keine eigene Transaktion und prüft die Berechtigung in jeder Anweisung.
 */

require_once __DIR__ . '/../Actor.php';
require_once __DIR__ . '/ReadSnapshot.php';

interface PublicationHistorySource
{
    /** Gehört die Quelle zur angegebenen Verbindung? (E180, Review PR #115 R1) */
    public function usesConnection(PDO $pdo): bool;

    /**
     * Veröffentlichungsversuche einer Revision (revision_basis = head), rollenbezogen und berechtigungskonform.
     *
     * @return list<array<string, mixed>>
     */
    public function publicationsForRevision(Actor $actor, int $zoneId, int $revisionNo, ReadSnapshot $snapshot): array;

    /**
     * Akteure sichtbarer Publish-Läufe im Zeitraum (für die Akteursfilter): je Akteur Typ, ID (null bei system) und die
     * rollenbezogene Ansicht.
     *
     * @param array{from: string, to: string} $range
     * @return list<array{type: string, id: ?int, view: array<string, mixed>}>
     */
    public function filterActors(Actor $actor, array $range, ReadSnapshot $snapshot): array;

    /**
     * Operationen der Publish-Läufe, die der Akteur filtern darf (fester Katalog je Rolle)
     *
     * @return list<string>
     */
    public function operations(Actor $actor): array;
}
