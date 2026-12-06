<?php
/**
 * Datei: inc/app/history/HistoryQuery.php
 * Zweck: Filter der gemeinsamen Ereignisliste (H3b, docs/ARCHITECTURE_HISTORY.md Abschnitt 5n, E184).
 *
 * Unveränderlicher Wert mit strenger Validierung; ungültige Werte ergeben InvalidArgumentException. Rollenbezogene
 * Prüfungen (Operationskatalog, Akteursreferenz, Serverfilter) übernimmt der lesende Service.
 *
 * - range: 1h | 12h | 24h (Standard) | 7d | 30d | custom (dann from und to, Wanduhrzeit der Datenbank, HistoryTime)
 * - asOf: fixierter Bezugszeitpunkt der Ereignisliste (vom ersten Seitenaufruf, DB-Wanduhrzeit); null = jetzt
 * - category: all | dns | audit | publish
 * - zoneId, operation, actorRef (versiegelte Akteursreferenz aus den Filteroptionen), channel, serverId,
 *   publishResult (Veröffentlichungen, ab H3c)
 * - limit: Seitengröße 1–100, Standard 50
 */

require_once __DIR__ . '/HistoryTime.php';

final class HistoryQuery
{
    public const CATEGORIES = ['all', 'dns', 'audit', 'publish'];
    public const CHANNELS = ['web', 'api', 'cli', 'system'];
    public const PUBLISH_RESULTS = ['published', 'partial', 'failed', 'unknown'];
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 100;

    public readonly ?string $from;
    public readonly ?string $to;
    public readonly ?string $asOf;

    /**
     * @throws InvalidArgumentException bei ungültigen Werten
     */
    public function __construct(
        public readonly string $range = '24h',
        ?string $from = null,
        ?string $to = null,
        ?string $asOf = null,
        public readonly string $category = 'all',
        public readonly ?int $zoneId = null,
        public readonly ?string $operation = null,
        public readonly ?string $actorRef = null,
        public readonly ?string $channel = null,
        public readonly ?int $serverId = null,
        public readonly ?string $publishResult = null,
        public readonly int $limit = self::DEFAULT_LIMIT
    ) {
        if ($range !== 'custom' && !isset(HistoryTime::RANGES[$range])) {
            throw new InvalidArgumentException('Ungültiger Zeitraum.');
        }
        if ($range === 'custom') {
            if ($from === null || $to === null) {
                throw new InvalidArgumentException('Benutzerdefinierter Zeitraum verlangt Beginn und Ende.');
            }
            $this->from = HistoryTime::normalize($from);
            $this->to = HistoryTime::normalize($to);
            if (strcmp($this->from, $this->to) > 0) {
                throw new InvalidArgumentException('Beginn liegt nach dem Ende.');
            }
        } else {
            if ($from !== null || $to !== null) {
                throw new InvalidArgumentException('Beginn und Ende nur beim benutzerdefinierten Zeitraum.');
            }
            $this->from = null;
            $this->to = null;
        }
        $this->asOf = $asOf === null ? null : HistoryTime::normalize($asOf);
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new InvalidArgumentException('Ungültige Kategorie.');
        }
        if ($zoneId !== null && $zoneId < 1) {
            throw new InvalidArgumentException('Ungültige Zone.');
        }
        if ($operation !== null && preg_match('/^[a-z_]{1,32}\.[a-z_]{1,32}$/D', $operation) !== 1) {
            throw new InvalidArgumentException('Ungültige Operation.');
        }
        if ($actorRef !== null && ($actorRef === '' || strlen($actorRef) > 1024)) {
            throw new InvalidArgumentException('Ungültiger Akteur.');
        }
        if ($channel !== null && !in_array($channel, self::CHANNELS, true)) {
            throw new InvalidArgumentException('Ungültiger Kanal.');
        }
        if ($serverId !== null && $serverId < 1) {
            throw new InvalidArgumentException('Ungültiger Server.');
        }
        if ($publishResult !== null && !in_array($publishResult, self::PUBLISH_RESULTS, true)) {
            throw new InvalidArgumentException('Ungültiges Ergebnis.');
        }
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('limit muss zwischen 1 und ' . self::MAX_LIMIT . ' liegen.');
        }
    }

    /**
     * Strenge Übernahme von Eingabewerten (z. B. GET-Parameter des Web-Adapters). Leere Zeichenketten gelten als nicht
     * gesetzt; Ganzzahlen nur als Dezimalziffern.
     *
     * Schlüssel: range, from, to, asof, category, zone, operation, actor, channel, server, result
     *
     * @param array<string, mixed> $in
     *
     * @throws InvalidArgumentException
     */
    public static function fromInput(array $in, int $limit = self::DEFAULT_LIMIT): self
    {
        $s = static function (string $k) use ($in): ?string {
            $v = $in[$k] ?? null;
            if ($v === null || $v === '') {
                return null;
            }
            if (!is_string($v)) {
                throw new InvalidArgumentException("Ungültiger Wert: $k");
            }
            return $v;
        };
        $i = static function (string $k) use ($s): ?int {
            $v = $s($k);
            if ($v === null) {
                return null;
            }
            if (preg_match('/^[1-9][0-9]{0,9}$/D', $v) !== 1 || (int)$v > 2147483647) {
                throw new InvalidArgumentException("Ungültiger Wert: $k");
            }
            return (int)$v;
        };

        return new self($s('range') ?? '24h', $s('from'), $s('to'), $s('asof'), $s('category') ?? 'all', $i('zone'),
            $s('operation'), $s('actor'), $s('channel'), $i('server'), $s('result'), $limit);
    }

    /** Gleiche Abfrage mit fixiertem Bezugszeitpunkt */
    public function withAsOf(string $asOf): self
    {
        return new self($this->range, $this->from, $this->to, $asOf, $this->category, $this->zoneId, $this->operation,
            $this->actorRef, $this->channel, $this->serverId, $this->publishResult, $this->limit);
    }

    /**
     * Zeitraum gegen den Bezugszeitpunkt auflösen (Wanduhrzeit der Datenbank, HistoryTime).
     *
     * @return array{from: string, to: string}
     */
    public function resolveRange(string $asOf): array
    {
        $asOf = HistoryTime::normalize($asOf);
        if ($this->range === 'custom') {
            $to = strcmp((string)$this->to, $asOf) > 0 ? $asOf : (string)$this->to;
            return ['from' => (string)$this->from, 'to' => $to];
        }

        return ['from' => HistoryTime::minus($asOf, $this->range), 'to' => $asOf];
    }
}
