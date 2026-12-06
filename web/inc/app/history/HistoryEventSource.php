<?php
/**
 * Datei: inc/app/history/HistoryEventSource.php
 * Zweck: Quelle der gemeinsamen Ereignisliste (H3b: Änderungsmengen; ab H3c: Publish-Läufe).
 *
 * INTERNE Schnittstelle des Core (kein Web- oder MCP-Vertrag): Aufrufer ist ausschließlich HistoryEventReadService.
 *
 * Eine Quelle liefert innerhalb der vom HistoryEventReadService geöffneten Lesesicht höchstens $max Zeilen in der Ordnung
 * (ts DESC, id DESC), jeweils nach der Cursor-Position (HistoryCursor::successorCondition mit ihrem Rang), gefiltert und
 * mit der Berechtigung in derselben Anweisung. Jede Zeile enthält den Sortierschlüssel und die rollenbezogene Ausgabe.
 *
 * Vorbedingung (Review PR #114, B3): Die übergebene Lesesicht ist aktiv und gehört zu derselben Verbindung wie die Quelle
 * (ReadSnapshot::assertActiveOn); sonst LogicException. Die Quelle öffnet keine eigene Transaktion.
 * Die Sortierschlüssel ts, rank und id (numerische globale ID) bleiben innerhalb der Komposition: HistoryEventReadService
 * gibt nur 'item' aus und bildet den Cursor ausschließlich versiegelt.
 */

require_once __DIR__ . '/../Actor.php';
require_once __DIR__ . '/HistoryCursor.php';
require_once __DIR__ . '/HistoryQuery.php';
require_once __DIR__ . '/ReadSnapshot.php';

interface HistoryEventSource
{
    /** Rang in der Ordnung (HistoryCursor::RANK_*) */
    public function rank(): int;

    /**
     * Operationen dieser Quelle, die der Akteur filtern darf (fester Katalog je Rolle, keine Daten)
     *
     * @return list<string>
     */
    public function operations(Actor $actor): array;

    /**
     * @param array{from: string, to: string}                 $range aufgelöster Zeitraum (Wanduhrzeit der Datenbank)
     * @param array{type: string, id: ?int}|null              $actorFilter geöffnete Akteursreferenz
     * @return list<array{ts: string, rank: int, id: int, item: array<string, mixed>}>
     */
    public function fetchEvents(Actor $actor, HistoryQuery $query, array $range, ?array $actorFilter, ?HistoryCursor $after,
        int $max, ReadSnapshot $snapshot): array;
}
