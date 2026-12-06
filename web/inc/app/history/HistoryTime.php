<?php
/**
 * Datei: inc/app/history/HistoryTime.php
 * Zweck: Zeitvertrag der History-Lesepfade (H3b, docs/ARCHITECTURE_HISTORY.md Abschnitt 5n, E185).
 *
 * Befund (H3b, lesende Erhebung auf ns1 am 06.12.2026): History-, Audit- und Journalzeitpunkte entstehen
 * datenbankseitig (DEFAULT CURRENT_TIMESTAMP(6) bzw. NOW(6)) in der Zeitzone der Datenbanksitzung und werden als
 * DATETIME(6) ohne Zonenangabe gespeichert. Die Anwendung setzt keine Sitzungszeitzone (AppBootstrap::createPdo);
 * die Datenbank verwendet die Systemzeitzone. Eine aktuelle Messung belegt nicht die Zeitzone historischer Werte.
 *
 * Vertrag:
 * - Zeitpunkte werden unverändert als gespeicherte Wanduhrzeit der Datenbank geliefert ("YYYY-MM-DD HH:MM:SS.ffffff")
 *   und als solche gekennzeichnet (basis()). Keine Umrechnung, keine Annahme der PHP-Standardzeitzone.
 * - Relative Zeiträume und Zeitfilter rechnen in derselben Wanduhrzeit (reine Kalenderarithmetik ohne Zeitzone). Sie
 *   sind exakt, solange die Zeitbasis keine Zeitumstellung enthält; andernfalls weicht ein relativer Zeitraum um die
 *   Umstellung ab (dokumentierte Grenze).
 * - Ordnung und Paginierung verwenden die gespeicherten Werte (+ ID); sie sind deterministisch, in einer
 *   Rückstellungsstunde der Sommerzeit aber nicht zwingend chronologisch.
 *
 * Rein: keine Datenbank, keine Session.
 */

final class HistoryTime
{
    /** Kennung der Zeitbasis: gespeicherte Wanduhrzeit der Datenbank, Zeitzone nicht belegt */
    public const BASIS = 'db_wallclock';

    /** Relative Zeiträume (freigegeben, H3) */
    public const RANGES = ['1h' => 'PT1H', '12h' => 'PT12H', '24h' => 'PT24H', '7d' => 'P7D', '30d' => 'P30D'];

    /** Intervall des Monitoring-Crons auf der Testinstallation (5 Minuten, `/etc/cron.d/dnsmanager_monitoring`) */
    public const MONITORING_INTERVAL_SECONDS = 300;

    /** Hinweis auf das Alter einer Beobachtung ab 2 × Monitoring-Intervall (R2; Verwendung ab H3c, keine Herabstufung) */
    public const OBSERVATION_AGE_NOTICE_SECONDS = 2 * self::MONITORING_INTERVAL_SECONDS;

    private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?$/D';

    /**
     * Kennzeichnung der gelieferten Zeitpunkte.
     *
     * @return array{basis: string, zone: null, zoneVerified: false}
     */
    public static function basis(): array
    {
        return ['basis' => self::BASIS, 'zone' => null, 'zoneVerified' => false];
    }

    /**
     * Strenge Prüfung und Normalisierung auf sechs Nachkommastellen.
     *
     * @throws InvalidArgumentException bei ungültigem Format oder Datum
     */
    public static function normalize(string $value): string
    {
        if (preg_match(self::PATTERN, $value, $m) !== 1) {
            throw new InvalidArgumentException('Ungültiger Zeitpunkt.');
        }
        [$y, $mo, $d, $h, $mi, $s] = array_map('intval', array_slice($m, 1, 6));
        if (!checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $s > 59 || $y < 1000) {
            throw new InvalidArgumentException('Ungültiger Zeitpunkt.');
        }

        return sprintf('%04d-%02d-%02d %02d:%02d:%02d.%s', $y, $mo, $d, $h, $mi, $s, str_pad($m[7] ?? '', 6, '0'));
    }

    /**
     * Wanduhrzeit minus relativer Zeitraum (Kalenderarithmetik ohne Zeitzone).
     *
     * @throws InvalidArgumentException bei unbekanntem Zeitraum oder ungültigem Zeitpunkt
     */
    public static function minus(string $value, string $range): string
    {
        if (!isset(self::RANGES[$range])) {
            throw new InvalidArgumentException('Unbekannter Zeitraum.');
        }
        $t = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', self::normalize($value), new DateTimeZone('UTC'));
        if ($t === false) {
            throw new InvalidArgumentException('Ungültiger Zeitpunkt.');
        }

        return $t->sub(new DateInterval(self::RANGES[$range]))->format('Y-m-d H:i:s.u');
    }
}
