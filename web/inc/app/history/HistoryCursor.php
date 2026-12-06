<?php
/**
 * Datei: inc/app/history/HistoryCursor.php
 * Zweck: Keyset-Position der gemeinsamen Ereignisliste (H3b, docs/ARCHITECTURE_HISTORY.md Abschnitt 5n, E183).
 *
 * Ordnung aller Quellen: (ts DESC, rank ASC, id DESC); rank 0 = Änderungsmenge, rank 1 = Publish-Lauf (ab H3c).
 * Die Position ist die letzte ausgegebene Zeile. Nachfolger einer Position c in einer Quelle mit Rang r:
 *   r = c.rank:  ts < c.ts OR (ts = c.ts AND id < c.id)
 *   r > c.rank:  ts <= c.ts          (gleicher Zeitpunkt: Zeilen höheren Rangs folgen)
 *   r < c.rank:  ts < c.ts           (gleicher Zeitpunkt: Zeilen niedrigeren Rangs sind bereits ausgegeben)
 *
 * Der Cursor wird mit HistoryRefSealer versiegelt (sitzungs- und akteursgebunden, R1) und trägt den Fingerabdruck
 * der Abfragesemantik. Der Fingerabdruck erkennt nur einen Wechsel der Abfrage (Cursor wird abgewiesen); er ist kein
 * Sicherheitsmerkmal – die Berechtigung steckt in jeder Abfrage.
 */

require_once __DIR__ . '/HistoryRefSealer.php';
require_once __DIR__ . '/HistoryTime.php';

final class HistoryCursor
{
    public const RANK_CHANGE_SET = 0;
    public const RANK_PUBLISH_RUN = 1;

    private const PURPOSE = 'history_cursor';

    public function __construct(public readonly string $ts, public readonly int $rank, public readonly int $id)
    {
        if ($rank < 0 || $rank > 1 || $id < 1) {
            throw new InvalidArgumentException('Ungültige Position.');
        }
    }

    /**
     * Fingerabdruck der Abfragesemantik (kanonisches JSON, SHA-256)
     *
     * @param array<string, mixed> $semantics
     */
    public static function fingerprint(array $semantics): string
    {
        ksort($semantics);
        return hash('sha256', json_encode($semantics, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function seal(HistoryRefSealer $sealer, Actor $actor, string $fingerprint): string
    {
        return $sealer->seal(self::PURPOSE, $actor, ['f' => $fingerprint, 't' => $this->ts, 'k' => $this->rank, 'i' => $this->id]);
    }

    /**
     * @throws InvalidArgumentException bei ungültigem Cursor oder abweichender Abfrage
     */
    public static function open(HistoryRefSealer $sealer, Actor $actor, string $token, string $fingerprint): self
    {
        $d = $sealer->open(self::PURPOSE, $actor, $token);
        if (($d['f'] ?? null) !== $fingerprint || !is_string($d['t'] ?? null) || !is_int($d['k'] ?? null) || !is_int($d['i'] ?? null)) {
            throw new InvalidArgumentException('Ungültige Referenz.');
        }

        return new self(HistoryTime::normalize($d['t']), $d['k'], $d['i']);
    }

    /**
     * Nachfolgerbedingung für eine Quelle mit Rang $rank.
     *
     * @return array{sql: string, params: list<string|int>}
     */
    public function successorCondition(int $rank, string $tsColumn, string $idColumn): array
    {
        if ($rank === $this->rank) {
            return ['sql' => "($tsColumn < ? OR ($tsColumn = ? AND $idColumn < ?))", 'params' => [$this->ts, $this->ts, $this->id]];
        }
        if ($rank > $this->rank) {
            return ['sql' => "$tsColumn <= ?", 'params' => [$this->ts]];
        }

        return ['sql' => "$tsColumn < ?", 'params' => [$this->ts]];
    }

    /**
     * Ordnung zweier Zeilen (ts DESC, rank ASC, id DESC): < 0, wenn $a vor $b ausgegeben wird.
     *
     * @param array{ts: string, rank: int, id: int} $a
     * @param array{ts: string, rank: int, id: int} $b
     */
    public static function compareKeys(array $a, array $b): int
    {
        return strcmp($b['ts'], $a['ts']) ?: ($a['rank'] <=> $b['rank']) ?: ($b['id'] <=> $a['id']);
    }

    /**
     * Liegt die Zeile nach dieser Position (reine Form der Nachfolgerbedingung)?
     *
     * @param array{ts: string, rank: int, id: int} $row
     */
    public function precedes(array $row): bool
    {
        return self::compareKeys(['ts' => $this->ts, 'rank' => $this->rank, 'id' => $this->id], $row) < 0;
    }
}
