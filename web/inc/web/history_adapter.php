<?php
/**
 * Datei: inc/web/history_adapter.php
 * Zweck: Web-Adapter der globalen History-Oberfläche (H3d, docs/ui/H3D.md).
 *
 * - Sitzungsschlüssel der versiegelten Referenzen (E186): je authentifizierter Sitzung ein mit
 *   HistoryRefSealer::generateKey() erzeugter Schlüssel, ausschließlich in der PHP-Session, gebunden an die Anmeldung
 *   (Benutzer-ID, Rolle, Sitzungsgeneration, Anmeldezeitpunkt). Nie in Datenbank, Cookie, HTML oder Log.
 * - Service-Komposition der öffentlichen Core-Lesepfade auf EINER PDO-Verbindung: ZoneHistoryReadService
 *   (Änderungsmengen, Revisionen, Filteroptionen) und PublishHistoryReadService (Publish-Läufe, zugleich
 *   PublicationHistorySource) als Quellen von HistoryEventReadService.
 * - Technische Request-Aufbereitung: nur bekannte Schlüssel, nur Zeichenketten (Arrays und verschachtelte Parameter
 *   sind ungültig, nie stillschweigend ignoriert), Formularformat datetime-local ohne Zeitzonenumrechnung. Die fachliche
 *   Validierung bleibt in HistoryQuery::fromInput() bzw. den Lesemethoden.
 * - Rückkehrkontext (Filter und Listenposition) als feste Schlüssel h_* mit festem Ziel pages/history.php.
 *
 * Keine SQL-Anweisungen, keine Transaktionen, keine Lesesichten, keine Autorisierung: Die Rollenprüfung erfolgt in den
 * Seiten mit requireRole(), die Berechtigung in den Core-Lesemethoden.
 */

require_once __DIR__ . '/../app/Actor.php';
require_once __DIR__ . '/../app/ZoneAccess.php';
require_once __DIR__ . '/../app/ActorAccess.php';
require_once __DIR__ . '/../app/history/HistoryRefSealer.php';
require_once __DIR__ . '/../app/history/HistoryQuery.php';
require_once __DIR__ . '/../app/history/HistoryTime.php';
require_once __DIR__ . '/../app/history/HistoryEventReadService.php';
require_once __DIR__ . '/../app/history/ZoneHistoryReadService.php';
require_once __DIR__ . '/../app/publish/PublishHistoryReadService.php';
require_once __DIR__ . '/web_adapter.php';

/** Rollen mit Zugang zur History (Vertrag H3a/H3d) */
const HISTORY_ROLES = ['admin', 'zoneadmin'];

/** Session-Eintrag des Referenzschlüssels */
const HISTORY_SESSION_KEY = 'history_ref_key';

/** Filterschlüssel des Core (HistoryQuery::fromInput) */
const HISTORY_FILTER_KEYS = ['range', 'from', 'to', 'category', 'zone', 'operation', 'actor', 'channel', 'server', 'result'];

/** Listenposition: Bezugszeitpunkt und Cursor */
const HISTORY_POSITION_KEYS = ['asof', 'cursor'];

/** Seitengröße der Ereignisliste (Standard des Core, freigegeben H3a) */
const HISTORY_PAGE_SIZE = 50;

/** Seitengröße der Revisionsliste im Vergleich (Standard des Core) */
const HISTORY_REVISIONS_PAGE_SIZE = 50;

/** Obergrenze eines einzelnen Parameterwerts (Referenzen und Cursor haben 395 Zeichen) */
const HISTORY_PARAM_MAX = 1024;

/** Ausnahme: Referenzschlüssel nicht verfügbar (Kryptografie fehlt oder ungültiger Sessioneintrag) */
final class HistoryKeyUnavailable extends RuntimeException
{
}

/**
 * Bindung des Schlüssels an die aktuelle Anmeldung. Eine andere Anmeldung in derselben PHP-Session (anderer Benutzer,
 * andere Rolle, neue Sitzungsgeneration oder neuer Anmeldezeitpunkt) erhält einen neuen Schlüssel.
 *
 * @return array{0: int, 1: string, 2: mixed, 3: mixed}
 */
function history_key_binding(): array
{
    return [(int)($_SESSION['user_id'] ?? 0), (string)($_SESSION['role'] ?? ''), $_SESSION['session_epoch'] ?? null,
        $_SESSION['login_time'] ?? null];
}

/**
 * Versiegelung der History-Referenzen mit dem Schlüssel dieser Sitzung (E186).
 *
 * Erzeugt den Schlüssel beim ersten Zugriff der Anmeldung und verwendet ihn danach unverändert weiter. Fail-closed:
 * Ohne Kryptografie oder bei einem vorhandenen, aber ungültigen Eintrag wird keine Referenz erzeugt oder geöffnet
 * (HistoryKeyUnavailable); ein ungültiger Eintrag wird entfernt.
 *
 * @throws HistoryKeyUnavailable
 */
function history_sealer(): HistoryRefSealer
{
    if (!isset($_SESSION['user_id'])) {
        throw new HistoryKeyUnavailable('Keine Anmeldung.');
    }
    $binding = history_key_binding();
    $entry = $_SESSION[HISTORY_SESSION_KEY] ?? null;
    if ($entry !== null) {
        $valid = is_array($entry) && array_keys($entry) === ['k', 'b'] && is_string($entry['k']) && strlen($entry['k']) === 32
            && is_array($entry['b']);
        if (!$valid) {
            unset($_SESSION[HISTORY_SESSION_KEY]);
            throw new HistoryKeyUnavailable('Ungültiger Schlüsseleintrag.');
        }
        if ($entry['b'] !== $binding) {
            $entry = null;
        }
    }
    try {
        if ($entry === null) {
            $entry = ['k' => HistoryRefSealer::generateKey(), 'b' => $binding];
            $_SESSION[HISTORY_SESSION_KEY] = $entry;
        }
        return new HistoryRefSealer($entry['k']);
    } catch (RuntimeException | InvalidArgumentException) {
        unset($_SESSION[HISTORY_SESSION_KEY]);
        throw new HistoryKeyUnavailable('Referenzschlüssel nicht verfügbar.');
    }
}

/**
 * Komposition der öffentlichen History-Lesepfade auf einer Verbindung (E180: gleiche PDO-Verbindung für Quellen,
 * Veröffentlichungsquelle und Ereignisliste; jede Lesemethode öffnet ihre eigene Lesesicht).
 *
 * @return array{events: HistoryEventReadService, changes: ZoneHistoryReadService, publish: PublishHistoryReadService}
 */
function history_services(PDO $pdo, HistoryRefSealer $sealer): array
{
    $zoneAccess = new ZoneAccess($pdo);
    $actorAccess = new ActorAccess($pdo);
    $publish = new PublishHistoryReadService($pdo, $zoneAccess, $actorAccess, $sealer);
    $changes = new ZoneHistoryReadService($pdo, $zoneAccess, $actorAccess, $sealer, null, $publish);

    return [
        'events' => new HistoryEventReadService($pdo, $sealer, $changes, [$changes, $publish]),
        'changes' => $changes,
        'publish' => $publish,
    ];
}

/**
 * Technische Übernahme bekannter Parameter: nur Zeichenketten bis HISTORY_PARAM_MAX Byte. Ein Array (z. B. zone[]=1
 * oder range[a]=1) oder ein überlanger Wert macht die gesamte Eingabe ungültig (null), statt still ignoriert zu werden.
 *
 * @param array<string, mixed> $source z. B. $_GET
 * @param list<string>         $keys
 * @return array<string, string>|null
 */
function history_params(array $source, array $keys): ?array
{
    $out = [];
    foreach ($keys as $k) {
        if (!array_key_exists($k, $source)) {
            continue;
        }
        $v = $source[$k];
        if (!is_string($v) || strlen($v) > HISTORY_PARAM_MAX) {
            return null;
        }
        $out[$k] = $v;
    }

    return $out;
}

/**
 * Formularformat datetime-local (YYYY-MM-DDTHH:MM[:SS[.ffffff]]) in die Schreibweise des Zeitvertrags
 * (YYYY-MM-DD HH:MM:SS[.ffffff]) umschreiben – reine Formatumstellung ohne Zeitzonenumrechnung. Andere Werte bleiben
 * unverändert und werden vom Core geprüft.
 */
function history_form_time(string $value): string
{
    if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})(:\d{2}(?:\.\d{1,6})?)?$/D', $value, $m) === 1) {
        return $m[1] . ' ' . $m[2] . (($m[3] ?? '') !== '' ? $m[3] : ':00');
    }

    return $value;
}

/** Gespeicherte Wanduhrzeit als Wert eines datetime-local-Felds (Sekundengenauigkeit, ohne Umrechnung) */
function history_input_time(string $value): string
{
    if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}(?::\d{2})?)/', $value, $m) === 1) {
        return $m[1] . 'T' . (strlen($m[2]) === 5 ? $m[2] . ':00' : $m[2]);
    }

    return '';
}

/**
 * Eingabe der Ereignisliste für HistoryQuery::fromInput() aus den übernommenen Parametern.
 *
 * Formularaufbereitung: Sendet das Filterformular (f=1) einen anderen als den benutzerdefinierten Zeitraum, gehören
 * die Beginn-/Endfelder nicht zur Auswahl und werden nicht übernommen. Links und direkte Aufrufe ohne f=1 bleiben
 * streng (Beginn/Ende bei relativem Zeitraum ⇒ ungültiger Filter durch den Core).
 *
 * @param array<string, string> $params
 * @return array<string, string>
 */
function history_query_input(array $params): array
{
    $in = [];
    foreach (HISTORY_FILTER_KEYS as $k) {
        if (isset($params[$k])) {
            $in[$k] = $params[$k];
        }
    }
    if (($params['f'] ?? '') === '1' && ($in['range'] ?? '24h') !== 'custom') {
        unset($in['from'], $in['to']);
    }
    foreach (['from', 'to'] as $k) {
        if (isset($in[$k])) {
            $in[$k] = history_form_time($in[$k]);
        }
    }
    if (isset($params['asof']) && $params['asof'] !== '') {
        $in['asof'] = $params['asof'];
    }

    return $in;
}

/**
 * Filterparameter für Links (ohne Position): die übernommenen Werte, leere Werte entfallen. Beginn/Ende nur beim
 * benutzerdefinierten Zeitraum (wie vom Formular übernommen).
 *
 * @param array<string, string> $params
 * @return array<string, string>
 */
function history_filter_link_params(array $params): array
{
    $out = [];
    foreach (HISTORY_FILTER_KEYS as $k) {
        if (isset($params[$k]) && $params[$k] !== '') {
            $out[$k] = $params[$k];
        }
    }
    if (($out['range'] ?? '24h') !== 'custom') {
        unset($out['from'], $out['to']);
    }

    return $out;
}

/**
 * Rückkehrkontext aus den Parametern h_* (feste Schlüssel). Ein Wert mit falschem Typ verwirft den gesamten Kontext
 * (Rückkehr zur Standardansicht); die Werte selbst prüft die Liste wie jede Eingabe.
 *
 * @param array<string, mixed> $source
 * @return array<string, string> Schlüssel ohne Präfix
 */
function history_return_context(array $source): array
{
    $keys = array_merge(HISTORY_FILTER_KEYS, HISTORY_POSITION_KEYS);
    $prefixed = [];
    foreach ($keys as $k) {
        $prefixed[] = 'h_' . $k;
    }
    $p = history_params($source, $prefixed);
    if ($p === null) {
        return [];
    }
    $out = [];
    foreach ($keys as $k) {
        if (isset($p['h_' . $k]) && $p['h_' . $k] !== '') {
            $out[$k] = $p['h_' . $k];
        }
    }

    return $out;
}

/**
 * Kontext als h_*-Parameter für weiterführende Links.
 *
 * @param array<string, string> $context
 * @return array<string, string>
 */
function history_context_params(array $context): array
{
    $out = [];
    foreach (array_merge(HISTORY_FILTER_KEYS, HISTORY_POSITION_KEYS) as $k) {
        if (isset($context[$k]) && $context[$k] !== '') {
            $out['h_' . $k] = $context[$k];
        }
    }

    return $out;
}

/**
 * Interner Link auf einen History-Pfad (nur bekannte Ziele).
 *
 * @param string                $target list | event | revision | compare
 * @param array<string, scalar> $params
 */
function history_url(string $target, array $params = []): string
{
    $path = match ($target) {
        'list' => 'pages/history.php',
        'event' => 'pages/history_event.php',
        'revision' => 'pages/history_revision.php',
        'compare' => 'pages/history_compare.php',
        default => throw new LogicException('Unbekanntes History-Ziel.'),
    };
    $q = http_build_query(array_map('strval', $params), '', '&', PHP_QUERY_RFC3986);

    return $q === '' ? $path : $path . '?' . $q;
}

/** Rückkehr zur Liste mit dem übergebenen Kontext (festes Ziel) */
function history_back_url(array $context): string
{
    $params = [];
    foreach (array_merge(HISTORY_FILTER_KEYS, HISTORY_POSITION_KEYS) as $k) {
        if (isset($context[$k])) {
            $params[$k] = $context[$k];
        }
    }

    return history_url('list', $params);
}

/**
 * Positive Ganzzahl aus einem Parameter (nur Dezimalziffern ohne führende Null) oder null.
 */
function history_positive_int(mixed $value): ?int
{
    if (!is_string($value) || preg_match('/^[1-9][0-9]{0,9}$/D', $value) !== 1 || (int)$value > 4294967295) {
        return null;
    }

    return (int)$value;
}

/**
 * Fehler eines History-Endpunkts protokollieren: nur Endpunkt und Ausnahmeklasse, nie Meldung, Referenz oder
 * Schlüssel.
 */
function history_log_error(string $endpoint, Throwable $e): void
{
    if (function_exists('appLog')) {
        appLog('error', sprintf('event=history_error endpoint=%s class=%s user=%s', $endpoint, get_class($e),
            (string)($_SESSION['username'] ?? 'unknown')));
    }
}
