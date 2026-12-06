<?php
/**
 * Datei: inc/app/history/HistoryEventReadService.php
 * Zweck: Gemeinsame, chronologische Ereignisliste der History (H3b, docs/ARCHITECTURE_HISTORY.md Abschnitt 5n, E182–E184).
 *
 * - Komposition der Quellen (H3b: Änderungsmengen über ZoneHistoryReadService; ab H3c zusätzlich Publish-Läufe). Kennt
 *   selbst keine Tabellen; jede Quelle prüft die Berechtigung in ihrer eigenen Anweisung.
 * - Eine Lesesicht (ReadSnapshot) für die ganze Seite: Bezugszeitpunkt readAt, alle Quellen auf demselben Stand.
 * - Keyset-Paginierung (HistoryCursor): Ordnung (ts DESC, rank ASC, id DESC); jede Quelle liefert höchstens limit + 1
 *   Zeilen nach der Position; Zusammenführung hier.
 * - asOf: Beim ersten Aufruf = NOW(6) der Datenbank; Folgeseiten übernehmen ihn (Obergrenze, Auflösung relativer
 *   Zeiträume). Später committete Zeilen mit älterem Zeitstempel erscheinen nur, wenn ihr Schlüssel im noch nicht
 *   durchlaufenen Bereich liegt; sonst erst nach erneutem Laden ohne Cursor und asOf. Keine Duplikate.
 * - Der Cursor ist versiegelt (sitzungs- und akteursgebunden) und an den Fingerabdruck der Abfragesemantik gebunden;
 *   ein anderer Filter weist ihn ab (InvalidArgumentException).
 */

require_once __DIR__ . '/../Actor.php';
require_once __DIR__ . '/HistoryEventSource.php';
require_once __DIR__ . '/HistoryCursor.php';
require_once __DIR__ . '/HistoryQuery.php';
require_once __DIR__ . '/HistoryRefSealer.php';
require_once __DIR__ . '/HistoryTime.php';
require_once __DIR__ . '/ReadSnapshot.php';
require_once __DIR__ . '/ZoneHistoryReadService.php';

final class HistoryEventReadService
{
    /** Version der Abfragesemantik im Fingerabdruck */
    private const SEMANTICS_VERSION = 1;

    private ReadSnapshot $snapshot;

    /**
     * @param list<HistoryEventSource> $sources
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly HistoryRefSealer $sealer,
        private readonly ZoneHistoryReadService $changeSets,
        private readonly array $sources,
        ?ReadSnapshot $snapshot = null
    ) {
        foreach ($sources as $s) {
            if (!$s instanceof HistoryEventSource) {
                throw new InvalidArgumentException('Ungültige Ereignisquelle.');
            }
        }
        if ($snapshot !== null && !$snapshot->usesConnection($pdo)) {
            throw new InvalidArgumentException('Lesesicht gehört zu einer anderen Verbindung.');
        }
        $this->snapshot = $snapshot ?? new ReadSnapshot($pdo);
    }

    /**
     * Eine Seite der Ereignisliste.
     *
     * @return array{items: list<array<string, mixed>>, hasMore: bool, nextCursor: ?string, asOf: string,
     *               range: array{from: string, to: string}, readAt: string, limit: int, timeBasis: array}
     *
     * @throws InvalidArgumentException bei ungültigem Cursor, Akteur, Operation oder asOf in der Zukunft
     */
    public function listEvents(Actor $actor, HistoryQuery $query, ?string $cursor = null): array
    {
        $actorFilter = $query->actorRef === null ? null : $this->changeSets->openActorRef($actor, $query->actorRef);
        if ($query->operation !== null) {
            $known = [];
            foreach ($this->sources as $s) {
                $known = array_merge($known, $s->operations($actor));
            }
            if (!in_array($query->operation, $known, true)) {
                throw new InvalidArgumentException('Ungültige Operation.');
            }
        }

        return $this->snapshot->run(function (ReadSnapshot $snap) use ($actor, $query, $cursor, $actorFilter): array {
            $readAt = HistoryTime::normalize((string)$this->pdo->query('SELECT NOW(6)')->fetchColumn());
            $asOf = $query->asOf ?? $readAt;
            if (strcmp($asOf, $readAt) > 0) {
                throw new InvalidArgumentException('Bezugszeitpunkt liegt in der Zukunft.');
            }
            $range = $query->withAsOf($asOf)->resolveRange($asOf);
            $fp = HistoryCursor::fingerprint([
                'v' => self::SEMANTICS_VERSION, 'range' => $query->range, 'from' => $range['from'], 'to' => $range['to'],
                'asOf' => $asOf, 'category' => $query->category, 'zone' => $query->zoneId, 'operation' => $query->operation,
                'actor' => $actorFilter, 'channel' => $query->channel, 'server' => $query->serverId,
                'result' => $query->publishResult, 'limit' => $query->limit,
            ]);
            $after = $cursor === null ? null : HistoryCursor::open($this->sealer, $actor, $cursor, $fp);

            $base = [
                'items' => [], 'hasMore' => false, 'nextCursor' => null, 'asOf' => $asOf, 'range' => $range,
                'readAt' => $readAt, 'limit' => $query->limit, 'timeBasis' => HistoryTime::basis(),
            ];
            if (!in_array($actor->role, ['admin', 'zoneadmin'], true) || strcmp($range['from'], $range['to']) > 0) {
                return $base;
            }

            $rows = [];
            foreach ($this->sources as $source) {
                foreach ($source->fetchEvents($actor, $query, $range, $actorFilter, $after, $query->limit + 1, $snap) as $r) {
                    $rows[] = $r;
                }
            }
            $page = self::merge($rows, $query->limit);
            $base['items'] = array_map(static fn (array $r): array => $r['item'], $page['rows']);
            $base['hasMore'] = $page['hasMore'];
            if ($page['hasMore']) {
                $last = $page['rows'][count($page['rows']) - 1];
                $base['nextCursor'] = (new HistoryCursor($last['ts'], $last['rank'], $last['id']))->seal($this->sealer, $actor, $fp);
            }

            return $base;
        });
    }

    /**
     * Zusammenführung der Quellen (rein): Ordnung (ts DESC, rank ASC, id DESC), höchstens $limit Zeilen.
     *
     * @param list<array{ts: string, rank: int, id: int, item: array}> $rows
     * @return array{rows: list<array{ts: string, rank: int, id: int, item: array}>, hasMore: bool}
     */
    public static function merge(array $rows, int $limit): array
    {
        usort($rows, static fn (array $a, array $b): int => HistoryCursor::compareKeys($a, $b));

        return ['rows' => array_slice($rows, 0, $limit), 'hasMore' => count($rows) > $limit];
    }
}
