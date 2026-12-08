<?php
/**
 * Datei: inc/web/history_view.php
 * Zweck: Darstellung der globalen History-Oberfläche (H3d, docs/ui/H3D.md).
 *
 * - Reine Darstellungsfunktionen: Sie geben ausschließlich Felder aus, die die öffentlichen Core-Lesepfade für die
 *   Rolle bereits geliefert haben (rollenbezogene Projektion im Core). Keine Datenbank, keine Autorisierung, keine
 *   fachliche Ableitung (keine Diff-Berechnung, keine Publish- oder Synchronisationszustände, keine D3-Einordnung).
 * - Jede dynamische Ausgabe wird mit ui_e() kodiert; historische Werte sind Daten, nie Markup.
 * - Interne Codes werden über feste Sprachschlüssel angezeigt; unbekannte Codes erscheinen nur als neutraler Text
 *   („unbekannter Wert“), nie roh (Ausnahme: ausdrücklich freigegebene Diagnosefelder für Administratoren).
 * - Zeitpunkte: gespeicherte Wanduhrzeit der Datenbank (E185), nur sprachabhängig umgestellt, ohne Umrechnung.
 * - Diffs: Paare alt/neu aus dem Core-Diff für ui_diff() (keine eigene Paarbildung, keine Diff-Semantik).
 */

require_once __DIR__ . '/history_adapter.php';
require_once __DIR__ . '/ui_components.php';
require_once __DIR__ . '/../app/history/AuditPolicy.php';   // öffentlicher Feldkatalog der Audit-Ereignisse (Whitelist)

/** Höchstzahl der Diff-Paare je Revision in der kompakten Darstellung (aufgeklappte Zeile) */
const HISTORY_COMPACT_PAIRS = 25;

/** Höchstzahl angezeigter Zonen in der Ereigniszeile */
const HISTORY_ROW_ZONES = 3;

/**
 * Review R3: feste Feldkataloge der Admin-Diagnose nach dem öffentlichen Vertrag von getPublishRun() (H3c1). Nur diese
 * Felder werden dargestellt (in dieser Reihenfolge); weitere Felder der gelieferten Daten erscheinen nie automatisch.
 */
const HISTORY_DIAG_ATTEMPT = ['attemptId', 'zoneDeleted', 'revisionBasis', 'contentHash', 'renderHash', 'fileHash', 'soaSerial', 'targetCount',
    'generatedAt', 'finishedAt', 'outcome', 'effectiveOutcome'];
const HISTORY_DIAG_ZONE_CHANNEL = ['stored', 'effective', 'at', 'httpStatus', 'errorCode', 'errorDetail', 'protocol', 'effect', 'installedSerial',
    'installedHash', 'reload', 'fenceDecision', 'fenceCode'];
const HISTORY_DIAG_CONF_CHANNEL = ['stored', 'effective', 'at', 'httpStatus', 'errorCode', 'errorDetail', 'confHash', 'protocol', 'effect', 'reload',
    'fenceDecision', 'fenceCode', 'verifyState', 'verifyReason', 'verifyFileSerial', 'verifyFileHash', 'verifyServedSerial'];
const HISTORY_DIAG_CLEANUP = ['serverId', 'status', 'storedStatus', 'registeredAt', 'finishedAt', 'validZoneCount', 'removedConfCount',
    'removedZoneFileCount', 'httpStatus', 'errorCode', 'errorDetail', 'protocol', 'effect', 'fenceDecision', 'fenceCode', 'servedAbsentCount',
    'servedStillCount', 'servedUnknownCount', 'unassignedCount'];
/** Zeitpunktfelder der Kataloge (Anzeige als Wanduhrzeit, E185) und Wahrheitswerte */
const HISTORY_DIAG_TIME_FIELDS = ['at', 'generatedAt', 'finishedAt', 'registeredAt'];
const HISTORY_DIAG_BOOL_FIELDS = ['zoneDeleted'];

/** Sprachtext */
function hv_t(string $key): string
{
    return (string)($GLOBALS['LANG'][$key] ?? $key);
}

/** Sprachtext mit sprintf-Werten */
function hv_tf(string $key, mixed ...$values): string
{
    return sprintf(hv_t($key), ...$values);
}

/**
 * Lokalisierte Bezeichnung eines internen Codes einer Gruppe (Schlüssel history_<gruppe>_<code>); unbekannte Codes
 * ergeben einen neutralen Text statt des Rohwerts.
 */
function hv_label(string $group, mixed $code): string
{
    if (!is_string($code) || preg_match('/^[a-z0-9_.]{1,64}$/D', $code) !== 1) {
        return hv_t('history_value_unknown');
    }
    $key = 'history_' . $group . '_' . str_replace('.', '_', $code);

    return isset($GLOBALS['LANG'][$key]) ? (string)$GLOBALS['LANG'][$key] : hv_t('history_value_unknown');
}

/** Sprachabhängige Schreibweise einer gespeicherten Wanduhrzeit (nur Umstellung der Ziffern, keine Umrechnung) */
function hv_time_text(string $ts): string
{
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2}:\d{2})/', $ts, $m) !== 1) {
        return $ts;
    }

    return match ($GLOBALS['lang'] ?? 'de') {
        'en' => "$m[1]-$m[2]-$m[3] $m[4]",
        'es' => "$m[3]/$m[2]/$m[1] $m[4]",
        default => "$m[3].$m[2].$m[1] $m[4]",
    };
}

/** Zeitpunkt als <time> (datetime ohne Zonenangabe = Wanduhrzeit; title mit dem gespeicherten Wert) */
function hv_time(?string $ts): string
{
    if ($ts === null || $ts === '') {
        return '<span class="dm-muted">–</span>';
    }

    return '<time datetime="' . ui_e(str_replace(' ', 'T', $ts)) . '" title="' . ui_e($ts) . '">' . ui_e(hv_time_text($ts)) . '</time>';
}

/** Hinweis zur Zeitbasis (E185): gespeicherte Wanduhrzeit, Zeitzone nicht belegt */
function hv_time_basis(?array $basis = null): string
{
    $verified = is_array($basis) && ($basis['zoneVerified'] ?? false) === true;

    return '<p class="dm-hist-timebasis">' . ui_icon('info-circle') . '<span>'
        . ui_e($verified ? hv_t('history_time_basis') : hv_t('history_time_basis_unverified')) . '</span></p>';
}

/**
 * Akteur einer Ereigniszeile.
 *
 * @param array<string, mixed> $actor type, label, labelSource, dyndnsAccountId[, userId]
 */
function hv_actor(array $actor, bool $withMeta = false): string
{
    $type = (string)($actor['type'] ?? '');
    $html = match ($type) {
        'user' => $actor['label'] !== null
            ? '<span class="dm-hist-actor">' . ui_e((string)$actor['label']) . '</span>'
            : '<span class="dm-muted">' . ui_e(hv_t('history_actor_user_unnamed')) . '</span>',
        'dyndns_account' => '<span class="dm-hist-actor">' . ui_e(hv_tf('history_actor_dyndns', (int)$actor['dyndnsAccountId'])) . '</span>',
        'system' => '<span class="dm-hist-actor">' . ui_e(hv_t('history_actor_system')) . '</span>',
        default => '<span class="dm-muted">' . ui_e(hv_t('history_value_unknown')) . '</span>',
    };
    if ($withMeta) {
        if (($actor['labelSource'] ?? null) !== null) {
            $html .= ' <span class="dm-hist-note">(' . ui_e(hv_label('label_source', $actor['labelSource'])) . ')</span>';
        }
        if (array_key_exists('userId', $actor) && $actor['userId'] !== null) {
            $html .= ' <span class="dm-hist-id">' . ui_e(hv_tf('history_user_id', (int)$actor['userId'])) . '</span>';
        }
    }

    return $html;
}

/** Kategorien als Chips (nur die vom Core gelieferten) */
function hv_categories(array $categories): string
{
    $variants = ['dns' => 'accent', 'audit' => 'info', 'publish' => 'neutral'];
    $out = [];
    foreach ($categories as $c) {
        $out[] = ui_chip(hv_label('category', $c), $variants[$c] ?? 'neutral');
    }

    return implode(' ', $out);
}

/** Variante einer D3-Ergebniskategorie (nur Darstellung) */
function hv_result_variant(string $result): string
{
    return match ($result) {
        'published' => 'ok',
        'partial' => 'warn',
        'failed' => 'err',
        default => 'neutral',
    };
}

/** D3-Ergebnis eines Zonenversuchs als Chip mit Text („veröffentlicht (operativ)“, nie „synchron“) */
function hv_result_chip(string $result): string
{
    return ui_chip(hv_label('result', $result), hv_result_variant($result));
}

/** Öffentlicher Zielzustand als Chip */
function hv_target_chip(string $state): string
{
    $variant = match ($state) {
        'delivered' => 'ok',
        'failed', 'rejected' => 'err',
        'running' => 'info',
        default => 'neutral',
    };

    return ui_chip(hv_label('target_state', $state), $variant);
}

/**
 * Zonen einer Zeile (nur sichtbare, vom Core geliefert); höchstens HISTORY_ROW_ZONES Namen, danach „+n weitere“ über
 * die sichtbaren Zonen.
 *
 * @param list<array<string, mixed>> $zones
 */
function hv_zones(array $zones, int $max = HISTORY_ROW_ZONES): string
{
    if ($zones === []) {
        return '<span class="dm-muted">–</span>';
    }
    $names = [];
    foreach (array_slice($zones, 0, $max) as $z) {
        $deleted = ($z['deleted'] ?? $z['zoneDeleted'] ?? false) === true;
        $names[] = '<span class="dm-mono dm-hist-zone">' . ui_e((string)$z['zoneName']) . '</span>'
            . ($deleted ? ' ' . ui_chip(hv_t('history_zone_deleted'), 'neutral') : '');
    }
    $more = count($zones) - $max;

    return implode(', ', $names) . ($more > 0 ? ' <span class="dm-muted">' . ui_e(hv_tf('history_more', $more)) . '</span>' : '');
}

/** Spalte mit sichtbarer bzw. vorgelesener Bezeichnung (Rasterzeile der Ereignisliste) */
function hv_cell(string $class, string $label, string $html): string
{
    return '<span class="dm-hist-c dm-hist-c-' . $class . '"><span class="dm-hist-c-label">' . ui_e($label) . '</span>'
        . '<span class="dm-hist-c-val">' . $html . '</span></span>';
}

/**
 * Kurze Zusammenfassung einer Änderungsmenge: Zähler aus den gespeicherten Diff-Zusammenfassungen der sichtbaren
 * Revisionen und die sichtbaren Audit-Ereignisse.
 *
 * @param array<string, mixed> $item
 */
function hv_change_set_summary(array $item): string
{
    $added = $removed = $changed = $fields = $servers = 0;
    foreach ($item['revisions'] ?? [] as $r) {
        $s = is_array($r['diffSummary'] ?? null) ? $r['diffSummary'] : [];
        $added += (int)($s['records']['added'] ?? 0);
        $removed += (int)($s['records']['removed'] ?? 0);
        $changed += (int)($s['records']['changed'] ?? 0);
        $fields += is_array($s['zone_fields'] ?? null) ? count($s['zone_fields']) : 0;
        $servers += (int)($s['servers']['added'] ?? 0) + (int)($s['servers']['removed'] ?? 0) + (int)($s['servers']['changed'] ?? 0);
    }
    $parts = [];
    if (($item['revisions'] ?? []) !== []) {
        if ($added > 0) {
            $parts[] = '<span class="dm-hist-count dm-hist-add">' . ui_e(hv_tf('history_count_added', $added)) . '</span>';
        }
        if ($removed > 0) {
            $parts[] = '<span class="dm-hist-count dm-hist-del">' . ui_e(hv_tf('history_count_removed', $removed)) . '</span>';
        }
        if ($changed > 0) {
            $parts[] = '<span class="dm-hist-count dm-hist-chg">' . ui_e(hv_tf('history_count_changed', $changed)) . '</span>';
        }
        if ($fields > 0) {
            $parts[] = '<span class="dm-hist-count">' . ui_e(hv_tf('history_count_fields', $fields)) . '</span>';
        }
        if ($servers > 0) {
            $parts[] = '<span class="dm-hist-count">' . ui_e(hv_tf('history_count_servers', $servers)) . '</span>';
        }
        if ($parts === []) {
            $parts[] = '<span class="dm-muted">' . ui_e(hv_t('history_no_content_change')) . '</span>';
        }
    }
    $audits = $item['auditEvents'] ?? [];
    if ($audits !== []) {
        $a = $audits[0];
        $text = hv_label('entity', $a['entityType']) . ' ' . (string)$a['entityLabel'] . ': ' . hv_label('action', $a['action']);
        $parts[] = '<span class="dm-hist-audit">' . ui_e($text) . '</span>'
            . (count($audits) > 1 ? ' <span class="dm-muted">' . ui_e(hv_tf('history_more', count($audits) - 1)) . '</span>' : '');
    }

    return implode(' ', $parts);
}

/**
 * Kurze Zusammenfassung eines Publish-Laufs: D3-Zähler der sichtbaren Versuche (nur > 0); ohne registrierten Versuch
 * (R5, nur admin sichtbar) ein Hinweis.
 *
 * @param array<string, mixed> $item
 */
function hv_run_summary(array $item): string
{
    if (($item['zones'] ?? []) === []) {
        return '<span class="dm-muted">' . ui_e(hv_t('history_run_no_attempt_short')) . '</span>';
    }
    $parts = [];
    foreach (HistoryQuery::PUBLISH_RESULTS as $r) {
        $n = (int)($item['counts'][$r] ?? 0);
        if ($n > 0) {
            $parts[] = ui_chip(hv_label('result', $r) . ' ' . $n, hv_result_variant($r));
        }
    }

    return implode(' ', $parts);
}

/**
 * Eine Zeile der Ereignisliste: eingeklappt, unabhängig aufklappbar (details/summary). Der aufgeklappte Bereich enthält
 * ohne JavaScript nur einen Link auf die Ereignisansicht; history.js lädt das Fragment erst beim Öffnen.
 *
 * @param array<string, mixed>  $item    Ereigniszeile des Core
 * @param array<string, string> $context Listenkontext (Filter und Position) für die Rückkehr
 */
function hv_event_row(array $item, array $context): string
{
    $isRun = ($item['type'] ?? '') === 'publish_run';
    $type = $isRun ? 'run' : 'cs';
    $ref = (string)$item['ref'];
    $detailUrl = history_url('event', ['type' => $type, 'ref' => $ref] + history_context_params($context));
    // Review R1: auch das nachgeladene Fragment erhält den Listenkontext (h_*), damit seine weiterführenden Links zur
    // selben gefilterten Seite zurückführen
    $fragmentUrl = history_url('event', ['type' => $type, 'ref' => $ref, 'fragment' => '1'] + history_context_params($context));
    $summary = $isRun ? hv_run_summary($item) : hv_change_set_summary($item);
    $zones = $item['zones'] ?? [];

    return '<li class="dm-hist-item"><details class="dm-hist-row" data-dm-hist-src="' . ui_e($fragmentUrl) . '">'
        . '<summary class="dm-hist-sum">'
        . hv_cell('time', hv_t('history_col_time'), hv_time((string)$item['occurredAt']))
        . hv_cell('cat', hv_t('history_col_category'), hv_categories($item['categories'] ?? []))
        . hv_cell('op', hv_t('history_col_operation'), ui_e(hv_label('op', $item['operation'] ?? '')))
        . hv_cell('zones', hv_t('history_col_zones'), hv_zones($zones))
        . hv_cell('actor', hv_t('history_col_actor'), hv_actor($item['actor'] ?? []))
        . hv_cell('channel', hv_t('history_col_channel'), ui_e(hv_label('channel', $item['channel'] ?? '')))
        . hv_cell('summary', hv_t('history_col_summary'), $summary)
        . '</summary>'
        . '<div class="dm-hist-body" data-dm-hist-body><p class="dm-hist-placeholder">' . ui_e(hv_t('history_details_on_demand'))
        . ' <a href="' . ui_e($detailUrl) . '">' . ui_e(hv_t('history_open_event')) . '</a></p></div>'
        . '</details></li>';
}

/* ================================================================ Diffs */

/** Record als Textzeile (Name, TTL, Typ, Inhalt; Serverbindung) – Inhalt unverändert */
function hv_record_text(array $r, array $serverNames = []): string
{
    $text = (string)$r['name'] . ' ' . ($r['ttl'] === null ? '–' : (string)(int)$r['ttl']) . ' ' . (string)$r['type'] . ' ' . (string)$r['content'];
    if (($r['serverId'] ?? null) !== null) {
        $id = (int)$r['serverId'];
        $text .= '  [' . hv_tf('history_record_server', isset($serverNames[$id]) ? $serverNames[$id] : '#' . $id) . ']';
    }

    return $text;
}

/** Wert eines Zonenfelds als Text (null als „–“) */
function hv_scalar_text(mixed $v): string
{
    if ($v === null) {
        return '–';
    }
    if (is_bool($v)) {
        return $v ? hv_t('yes') : hv_t('no');
    }

    return is_scalar($v) ? (string)$v : '';
}

/** Texte für ui_diff() */
function hv_diff_texts(string $label): array
{
    return ['chars' => hv_t('diff_chars'), 'summaryChanged' => hv_t('diff_summary_changed'), 'summaryNone' => hv_t('diff_summary_none'),
        'showFull' => hv_t('diff_show_full'), 'showLess' => hv_t('diff_show_less'), 'label' => $label];
}

/**
 * Diff einer Revision bzw. eines Vergleichs aus dem Core-Diff (diffView): Zonenfelder, Serverzuweisung, Records.
 * Kompakt: höchstens HISTORY_COMPACT_PAIRS Record-Paare, Hinweis auf die übrigen (Anzahl aus dem Core-Diff).
 *
 * @param array<string, mixed> $diff
 */
function hv_diff(array $diff, bool $compact, string $fullUrl = ''): string
{
    if (($diff['empty'] ?? false) === true) {
        return '<p class="dm-hist-empty-diff">' . ui_icon('check-circle') . '<span>' . ui_e(hv_t('history_diff_empty')) . '</span></p>';
    }
    $names = [];
    foreach (['added', 'removed', 'changed'] as $k) {
        foreach ($diff['servers'][$k] ?? [] as $s) {
            if (($s['currentName'] ?? null) !== null) {
                $names[(int)$s['serverId']] = (string)$s['currentName'];
            }
        }
    }
    $html = '';
    if (($diff['zone'] ?? []) !== []) {
        $html .= '<div class="dm-hist-diff-part"><h4 class="dm-hist-h">' . ui_e(hv_t('history_diff_zone_fields')) . '</h4><dl class="dm-hist-fields">';
        foreach ($diff['zone'] as $f) {
            $html .= '<dt>' . ui_e(hv_label('zone_field', $f['field'])) . '</dt><dd>'
                . ui_diff([[$f['old'] === null ? null : hv_scalar_text($f['old']), $f['new'] === null ? null : hv_scalar_text($f['new'])]],
                    hv_diff_texts(hv_label('zone_field', $f['field'])))
                . '</dd>';
        }
        $html .= '</dl></div>';
    }
    $srv = $diff['servers'] ?? [];
    if (($srv['added'] ?? []) !== [] || ($srv['removed'] ?? []) !== [] || ($srv['changed'] ?? []) !== []) {
        $pairs = [];
        foreach ($srv['removed'] ?? [] as $s) {
            $pairs[] = [hv_server_text($s, (bool)$s['isMaster']), null];
        }
        foreach ($srv['added'] ?? [] as $s) {
            $pairs[] = [null, hv_server_text($s, (bool)$s['isMaster'])];
        }
        foreach ($srv['changed'] ?? [] as $s) {
            $pairs[] = [hv_server_text($s, (bool)$s['oldIsMaster']), hv_server_text($s, (bool)$s['newIsMaster'])];
        }
        $html .= '<div class="dm-hist-diff-part"><h4 class="dm-hist-h">' . ui_e(hv_t('history_diff_servers')) . '</h4>'
            . ui_diff($pairs, hv_diff_texts(hv_t('history_diff_servers'))) . '<p class="dm-hist-note">' . ui_e(hv_t('history_server_name_current')) . '</p></div>';
    }
    $rec = $diff['records'] ?? [];
    $pairs = [];
    foreach ($rec['removed'] ?? [] as $r) {
        $pairs[] = [hv_record_text($r, $names), null];
    }
    foreach ($rec['added'] ?? [] as $r) {
        $pairs[] = [null, hv_record_text($r, $names)];
    }
    foreach ($rec['changed'] ?? [] as $c) {
        $base = ['name' => $c['name'], 'type' => $c['type'], 'content' => $c['content']];
        $pairs[] = [hv_record_text($base + $c['old'], $names), hv_record_text($base + $c['new'], $names)];
    }
    if ($pairs !== []) {
        $total = count($pairs);
        $shown = $compact ? array_slice($pairs, 0, HISTORY_COMPACT_PAIRS) : $pairs;
        $html .= '<div class="dm-hist-diff-part"><h4 class="dm-hist-h">' . ui_e(hv_t('history_diff_records')) . '</h4>'
            . '<p class="dm-hist-legend">' . ui_e(hv_t('history_diff_legend')) . '</p>'
            . ui_diff($shown, hv_diff_texts(hv_t('history_diff_records')));
        if ($total > count($shown)) {
            $html .= '<p class="dm-hist-more">' . ui_e(hv_tf('history_diff_more', $total - count($shown)))
                . ($fullUrl !== '' ? ' <a href="' . ui_e($fullUrl) . '">' . ui_e(hv_t('history_open_full')) . '</a>' : '') . '</p>';
        }
        $html .= '</div>';
    }

    return $html;
}

/** Server einer Zuweisung als Text (aktueller Name, gekennzeichnet; gelöschter Server nur mit ID) */
function hv_server_text(array $s, bool $master): string
{
    $name = ($s['currentName'] ?? null) !== null ? (string)$s['currentName'] : hv_tf('history_server_deleted', (int)$s['serverId']);

    return $name . ' (' . ($master ? hv_t('history_server_master') : hv_t('history_server_secondary')) . ')';
}

/* ================================================================ Audit */

/**
 * Inhalt eines Audit-Ereignisses nach dem gespeicherten Vertrag (AuditPolicy): nur Felder der Whitelist des
 * Entitätstyps; Wertfelder als Vorher/Nachher, Geheimnisse nur als Kennzeichen, Fakten als Wert, Zonenzuweisungen
 * als hinzugefügte/entfernte IDs. Unbekannte Felder werden nicht ausgegeben.
 *
 * @param array<string, mixed> $ev
 */
function hv_audit_event(array $ev): string
{
    $type = (string)$ev['entityType'];
    $title = hv_label('entity', $type) . ' ' . (string)$ev['entityLabel'];
    $html = '<div class="dm-hist-audit-ev"><div class="dm-hist-audit-head"><strong>' . ui_e($title) . '</strong> '
        . ui_chip(hv_label('action', $ev['action']), 'info') . '</div>';
    $changes = $ev['changes'] ?? null;
    $fields = AuditPolicy::FIELDS[$type] ?? [];
    if (!is_array($changes) || $changes === []) {
        return $html . '<p class="dm-muted">' . ui_e(hv_t('history_audit_no_fields')) . '</p></div>';
    }
    $html .= '<dl class="dm-hist-fields">';
    foreach ($fields as $field => $class) {
        if (!array_key_exists($field, $changes)) {
            continue;
        }
        $v = $changes[$field];
        $label = hv_label('audit_field', $type . '_' . $field);
        $html .= '<dt>' . ui_e($label) . '</dt><dd>';
        if ($class === 'secret') {
            $html .= ui_chip(hv_label('secret', $v), 'neutral') . ' <span class="dm-hist-note">' . ui_e(hv_t('history_secret_hidden')) . '</span>';
        } elseif (in_array($class, ['count', 'ref', 'serial'], true)) {
            $html .= '<span class="dm-mono">' . ui_e(is_int($v) ? (string)$v : hv_t('history_value_unknown')) . '</span>';
        } elseif ($class === 'result') {
            $html .= ui_chip(hv_label('audit_result', $v), $v === 'ok' ? 'ok' : 'err');
        } elseif ($class === 'zones') {
            $html .= hv_audit_zones(is_array($v) ? $v : []);
        } else {
            $old = is_array($v) && array_key_exists('old', $v) ? hv_audit_value($class, $v['old']) : null;
            $new = is_array($v) && array_key_exists('new', $v) ? hv_audit_value($class, $v['new']) : null;
            // Geschwärzte Werte (AuditPolicy: Wert null mit *_redacted) erscheinen als Kennzeichen, nie als „–“
            if (is_array($v) && ($v['old_redacted'] ?? false) === true) {
                $old = hv_t('history_audit_redacted');
            }
            if (is_array($v) && ($v['new_redacted'] ?? false) === true) {
                $new = hv_t('history_audit_redacted');
            }
            $html .= ui_diff([[$old, $new]], hv_diff_texts($label));
            if (is_array($v) && (($v['old_truncated'] ?? false) === true || ($v['new_truncated'] ?? false) === true)) {
                $html .= '<p class="dm-hist-note">' . ui_e(hv_t('history_audit_truncated')) . '</p>';
            }
        }
        $html .= '</dd>';
    }

    return $html . '</dl></div>';
}

/** Wert eines Audit-Wertfelds als Text (bool lokalisiert, Rolle lokalisiert, null als „–“) */
function hv_audit_value(string $class, mixed $v): string
{
    if ($v === null) {
        return '–';
    }
    if ($class === 'bool') {
        return ($v === true || $v === 1 || $v === '1') ? hv_t('yes') : hv_t('no');
    }
    if ($class === 'role' && is_string($v)) {
        return isset($GLOBALS['LANG']['role_' . $v]) && in_array($v, ['admin', 'zoneadmin'], true) ? (string)$GLOBALS['LANG']['role_' . $v] : hv_t('history_value_unknown');
    }

    return is_scalar($v) ? (string)$v : hv_t('history_value_unknown');
}

/** Zonenzuweisung eines Benutzers (AuditPolicy, Klasse zones) */
function hv_audit_zones(array $v): string
{
    if (($v['mode'] ?? null) === 'all') {
        return ui_e(hv_tf('history_audit_zones_all', (int)($v['count'] ?? 0)));
    }
    $parts = [];
    foreach (['added' => 'history_audit_zones_added', 'removed' => 'history_audit_zones_removed'] as $k => $key) {
        if (isset($v[$k]) && is_array($v[$k])) {
            $parts[] = ui_e(hv_t($key)) . ': <span class="dm-mono">' . ui_e(implode(', ', array_map(static fn ($i): string => '#' . (int)$i, $v[$k]))) . '</span>';
        } elseif (isset($v[$k . '_count'])) {
            $parts[] = ui_e(hv_t($key)) . ': ' . ui_e(hv_tf('history_audit_zones_count', (int)$v[$k . '_count']));
        }
    }

    return implode('<br>', $parts);
}

/* ================================================================ Ereignisdetails */

/** Kopf eines Ereignisses (Zeit, Operation, Akteur, Kanal, Kategorien) als Beschreibungsliste */
function hv_event_meta(array $e, array $extra = []): string
{
    $html = '<dl class="dm-hist-meta">'
        . '<dt>' . ui_e(hv_t('history_col_time')) . '</dt><dd>' . hv_time((string)$e['occurredAt']) . '</dd>'
        . '<dt>' . ui_e(hv_t('history_col_operation')) . '</dt><dd>' . ui_e(hv_label('op', $e['operation'] ?? '')) . '</dd>'
        . '<dt>' . ui_e(hv_t('history_col_actor')) . '</dt><dd>' . hv_actor($e['actor'] ?? [], true) . '</dd>'
        . '<dt>' . ui_e(hv_t('history_col_channel')) . '</dt><dd>' . ui_e(hv_label('channel', $e['channel'] ?? '')) . '</dd>';
    if (($e['categories'] ?? []) !== []) {
        $html .= '<dt>' . ui_e(hv_t('history_col_category')) . '</dt><dd>' . hv_categories($e['categories']) . '</dd>';
    }
    foreach ($extra as [$label, $valueHtml]) {
        $html .= '<dt>' . ui_e($label) . '</dt><dd>' . $valueHtml . '</dd>';
    }

    return $html . '</dl>';
}

/**
 * Details einer Änderungsmenge (getChangeSet).
 *
 * @param array<string, mixed>  $cs
 * @param array<string, string> $context Rückkehrkontext
 * @param bool                  $compact true = aufgeklappte Zeile (kompakter Diff), false = Ereignisansicht
 */
function hv_change_set_detail(array $cs, array $context, bool $compact): string
{
    $ctx = history_context_params($context);
    $fullUrl = history_url('event', ['type' => 'cs', 'ref' => (string)$cs['ref']] + $ctx);
    $extra = [];
    if (array_key_exists('changeSetId', $cs)) {
        $extra[] = [hv_t('history_change_set_id'), '<span class="dm-mono">' . (int)$cs['changeSetId'] . '</span>'];
        $extra[] = [hv_t('history_correlation_id'), $cs['correlationId'] === null ? '<span class="dm-muted">–</span>'
            : '<span class="dm-mono">' . ui_e((string)$cs['correlationId']) . '</span>'];
    }
    $html = $compact ? '' : hv_event_meta($cs, $extra);
    if ($compact && $extra !== []) {
        $html .= '<p class="dm-hist-ids">' . ui_e(hv_t('history_change_set_id')) . ' <span class="dm-mono">' . (int)$cs['changeSetId'] . '</span></p>';
    }

    foreach ($cs['revisions'] ?? [] as $r) {
        $zone = (int)$r['zoneId'];
        $no = (int)$r['revisionNo'];
        $links = '<a class="btn btn-sm btn-outline-secondary" href="' . ui_e(history_url('revision', ['zone' => $zone, 'rev' => $no] + $ctx)) . '">'
            . ui_e(hv_t('history_open_revision')) . '</a>';
        if (($r['predecessorRevisionNo'] ?? null) !== null) {
            $links .= ' <a class="btn btn-sm btn-outline-secondary" href="' . ui_e(history_url('compare', ['zone' => $zone,
                'from' => (int)$r['predecessorRevisionNo'], 'to' => $no] + $ctx)) . '">' . ui_e(hv_t('history_compare_revisions')) . '</a>';
        }
        $html .= '<section class="dm-hist-rev"><header class="dm-hist-rev-head"><h3 class="dm-hist-h3"><span class="dm-mono">'
            . ui_e((string)$r['zoneName']) . '</span> · ' . ui_e(hv_tf('history_revision_no', $no)) . '</h3> '
            . ui_chip(hv_label('kind', $r['kind']), 'neutral')
            . (($r['zoneDeleted'] ?? false) ? ' ' . ui_chip(hv_t('history_zone_deleted'), 'neutral') : '')
            . (($r['isHead'] ?? false) ? ' ' . ui_chip(hv_t('history_is_head'), 'accent') : '')
            . '<span class="dm-hist-rev-links">' . $links . '</span></header>'
            . '<p class="dm-hist-note">' . ui_e(($r['predecessorRevisionNo'] ?? null) === null ? hv_t('history_diff_initial')
                : hv_tf('history_diff_against', (int)$r['predecessorRevisionNo'])) . '</p>'
            . hv_diff(is_array($r['diff'] ?? null) ? $r['diff'] : ['empty' => true], $compact, $fullUrl) . '</section>';
    }

    if (($cs['auditEvents'] ?? []) !== []) {
        $html .= '<section class="dm-hist-sec"><h3 class="dm-hist-h3">' . ui_e(hv_t('history_audit_events')) . '</h3>';
        foreach ($cs['auditEvents'] as $ev) {
            $html .= hv_audit_event($ev);
        }
        $html .= '</section>';
    }

    if (($cs['dependencies'] ?? []) !== []) {
        $html .= '<section class="dm-hist-sec"><h3 class="dm-hist-h3">' . ui_e(hv_t('history_dependencies')) . '</h3><ul class="dm-hist-links">';
        foreach ($cs['dependencies'] as $d) {
            $rec = $d['record'];
            $dep = $d['dependsOn'];
            $html .= '<li>' . ui_chip(hv_label('dependency', $d['kind']), 'neutral') . ' <span class="dm-mono">'
                . ui_e($rec['name'] . ' ' . $rec['type'] . ' ' . $rec['content']) . '</span> (' . ui_e($rec['zoneName'] . ' · ' . hv_tf('history_revision_no', (int)$rec['revisionNo'])) . ') '
                . ui_e(hv_t('history_depends_on')) . ' <span class="dm-mono">' . ui_e($dep['name'] . ' ' . $dep['type'] . ' ' . $dep['content']) . '</span> ('
                . ui_e($dep['zoneName'] . ' · ' . hv_tf('history_revision_no', (int)$dep['revisionNo'])) . ') '
                . '<a href="' . ui_e(history_url('event', ['type' => 'cs', 'ref' => (string)$d['otherChangeSetRef']] + $ctx)) . '">'
                . ui_e(hv_t('history_open_related')) . '</a>'
                . (array_key_exists('otherChangeSetId', $d) ? ' <span class="dm-hist-id">' . ui_e(hv_tf('history_id', (int)$d['otherChangeSetId'])) . '</span>' : '')
                . '</li>';
        }
        $html .= '</ul></section>';
    }

    if (($cs['related'] ?? []) !== []) {
        $html .= '<section class="dm-hist-sec"><h3 class="dm-hist-h3">' . ui_e(hv_t('history_related')) . '</h3><ul class="dm-hist-links">';
        foreach ($cs['related'] as $rel) {
            $html .= '<li>' . hv_time((string)$rel['occurredAt']) . ' · ' . ui_e(hv_label('op', $rel['operation'])) . ' '
                . '<a href="' . ui_e(history_url('event', ['type' => 'cs', 'ref' => (string)$rel['ref']] + $ctx)) . '">'
                . ui_e(hv_t('history_open_related')) . '</a>'
                . (array_key_exists('changeSetId', $rel) ? ' <span class="dm-hist-id">' . ui_e(hv_tf('history_id', (int)$rel['changeSetId'])) . '</span>' : '')
                . '</li>';
        }
        $html .= '</ul></section>';
    }

    if ($compact) {
        $html .= '<p class="dm-hist-full-link"><a class="btn btn-sm btn-outline-primary" href="' . ui_e($fullUrl) . '">'
            . ui_e(hv_t('history_open_full')) . '</a></p>';
    }

    return $html;
}

/**
 * Details eines Publish-Laufs (getPublishRun). Ergebnis je Zonenversuch nach D3 („veröffentlicht (operativ)“);
 * Laufstatus und Laufergebnis (nur admin) getrennt davon. Ein Lauf ohne registrierten Versuch (R5) erscheint mit
 * Hinweis, ohne erfundene Versuche, Revisionen oder Ziele.
 *
 * @param array<string, mixed>  $run
 * @param array<string, string> $context
 */
function hv_run_detail(array $run, array $context, bool $compact): string
{
    $ctx = history_context_params($context);
    $fullUrl = history_url('event', ['type' => 'run', 'ref' => (string)$run['ref']] + $ctx);
    $isAdmin = array_key_exists('runId', $run);
    $extra = [];
    if ($isAdmin) {
        $extra[] = [hv_t('history_run_id'), '<span class="dm-mono">' . (int)$run['runId'] . '</span>'];
        $extra[] = [hv_t('history_run_status'), ui_chip(hv_label('run_status', $run['status']), 'neutral')
            . (isset($run['storedStatus']) ? ' <span class="dm-hist-note">' . ui_e(hv_t('history_run_stored_status')) . ' <code>' . ui_e((string)$run['storedStatus']) . '</code></span>' : '')];
        $extra[] = [hv_t('history_run_result'), $run['result'] === null ? '<span class="dm-muted">–</span>' : '<code>' . ui_e((string)$run['result']) . '</code>'];
        $extra[] = [hv_t('history_run_full_rebuild'), ui_e(($run['fullRebuild'] ?? false) ? hv_t('yes') : hv_t('no'))];
        $extra[] = [hv_t('history_run_requested_zone'), $run['requestedZoneId'] === null ? '<span class="dm-muted">–</span>'
            : '<span class="dm-mono">' . ui_e(hv_tf('history_id', (int)$run['requestedZoneId'])) . '</span>'];
        if (array_key_exists('finishedAt', $run)) {
            $extra[] = [hv_t('history_run_finished_at'), hv_time($run['finishedAt'])];
            $extra[] = [hv_t('history_run_watermark'), '<span class="dm-mono">' . (int)$run['historyWatermark'] . '</span>'];
        }
        $extra[] = [hv_t('history_correlation_id'), '<span class="dm-mono">' . ui_e((string)$run['correlationId']) . '</span>'];
    }
    $html = $compact ? '' : hv_event_meta($run, $extra);
    $html .= ui_notice('info', hv_t('history_publish_not_sync_title'), ['text' => hv_t('history_publish_not_sync_text')]);
    if ($compact && $isAdmin) {
        $html .= '<p class="dm-hist-ids">' . ui_e(hv_t('history_run_status')) . ' ' . ui_chip(hv_label('run_status', $run['status']), 'neutral')
            . ' · ' . ui_e(hv_t('history_run_result')) . ' ' . ($run['result'] === null ? '–' : '<code>' . ui_e((string)$run['result']) . '</code>') . '</p>';
    }

    $attempts = $run['attempts'] ?? [];
    if ($attempts === []) {
        $html .= ui_notice('warn', hv_t('history_run_no_attempt_title'), ['text' => hv_t('history_run_no_attempt_text')]);
    }
    foreach ($attempts as $a) {
        $zone = (int)$a['zoneId'];
        $head = '<header class="dm-hist-rev-head"><h3 class="dm-hist-h3"><span class="dm-mono">' . ui_e((string)$a['zoneName']) . '</span>';
        if ($a['revisionNo'] !== null) {
            $head .= ' · <a href="' . ui_e(history_url('revision', ['zone' => $zone, 'rev' => (int)$a['revisionNo']] + $ctx)) . '">'
                . ui_e(hv_tf('history_revision_no', (int)$a['revisionNo'])) . '</a>';
        } else {
            $head .= ' · <span class="dm-muted">' . ui_e(hv_t('history_no_revision_ref')) . '</span>';
        }
        $head .= '</h3> ' . hv_result_chip((string)$a['result'])
            . (($a['zoneDeleted'] ?? false) ? ' ' . ui_chip(hv_t('history_zone_deleted'), 'neutral') : '') . '</header>';
        $html .= '<section class="dm-hist-rev">' . $head;
        if (($a['targets'] ?? []) === []) {
            $html .= '<p class="dm-muted">' . ui_e(hv_t('history_no_targets')) . '</p>';
        } else {
            $html .= '<div class="table-responsive"><table class="dm-table dm-hist-targets"><thead><tr><th>' . ui_e(hv_t('history_target_server'))
                . '</th><th>' . ui_e(hv_t('history_target_state')) . '</th><th>' . ui_e(hv_t('history_target_reason')) . '</th>'
                . ($isAdmin ? '<th>' . ui_e(hv_t('history_target_l2')) . '</th>' : '') . '</tr></thead><tbody>';
            foreach ($a['targets'] as $t) {
                $html .= '<tr><td><span class="dm-mono">' . ui_e((string)$t['serverName']) . '</span> <span class="dm-hist-note">('
                    . ui_e(hv_label('label_source', $t['serverNameSource'] ?? '')) . ')</span></td><td>' . hv_target_chip((string)$t['state']) . '</td><td>'
                    . ($t['reason'] === null ? '<span class="dm-muted">–</span>' : ui_e(hv_label('target_reason', $t['reason']))) . '</td>'
                    . ($isAdmin ? '<td>' . ui_e(hv_label('l2', $t['l2'] ?? '')) . '</td>' : '') . '</tr>';
            }
            $html .= '</tbody></table></div>';
        }
        // Review R3: Versuchsdiagnose auch für einen registrierten Versuch ohne Zielzeilen (target_count 0)
        if ($isAdmin && !$compact) {
            $html .= hv_admin_attempt_diagnostics($a);
        }
        $html .= '</section>';
    }

    if ($isAdmin && !$compact && isset($run['cleanup']) && $run['cleanup'] !== []) {
        $html .= '<section class="dm-hist-sec"><h3 class="dm-hist-h3">' . ui_e(hv_t('history_cleanup')) . '</h3>';
        foreach ($run['cleanup'] as $c) {
            $html .= hv_admin_diag_block(hv_tf('history_cleanup_server', (string)$c['serverName']), $c, HISTORY_DIAG_CLEANUP);
        }
        $html .= '</section>';
    }

    if ($compact) {
        $html .= '<p class="dm-hist-full-link"><a class="btn btn-sm btn-outline-primary" href="' . ui_e($fullUrl) . '">'
            . ui_e(hv_t('history_open_full')) . '</a></p>';
    }

    return $html;
}

/**
 * Diagnose eines Zonenversuchs für Administratoren (ausdrücklich freigegebene Felder aus getPublishRun, aufklappbar).
 *
 * @param array<string, mixed> $a
 */
function hv_admin_attempt_diagnostics(array $a): string
{
    $html = '<details class="dm-hist-diag"><summary>' . ui_e(hv_t('history_admin_diagnostics')) . '</summary><div class="dm-hist-diag-body">';
    $html .= hv_admin_diag_block(hv_t('history_attempt'), $a, HISTORY_DIAG_ATTEMPT);
    foreach ($a['targets'] ?? [] as $t) {
        foreach (['zoneSync' => ['history_channel_zone', HISTORY_DIAG_ZONE_CHANNEL], 'confSync' => ['history_channel_conf', HISTORY_DIAG_CONF_CHANNEL]] as $k => [$label, $catalog]) {
            if (isset($t[$k]) && is_array($t[$k])) {
                $html .= hv_admin_diag_block(hv_tf($label, (string)$t['serverName']), $t[$k], $catalog);
            }
        }
    }

    return $html . '</div></details>';
}

/**
 * Admin-Diagnosefelder als Beschreibungsliste – ausschließlich die Felder des übergebenen Katalogs (Review R3), in
 * dessen Reihenfolge, mit festen Bezeichnungen (history_diag_<feld>). Weitere Felder von $fields werden nie
 * ausgegeben. Werte als Code (ausdrücklich freigegebene Diagnosedaten, H3c1), Zeitpunktfelder als Wanduhrzeit,
 * Wahrheitswerte als Ja/Nein; fehlende Werte als „–“.
 *
 * @param array<string, mixed> $fields
 * @param list<string>         $catalog
 */
function hv_admin_diag_block(string $title, array $fields, array $catalog): string
{
    $html = '<div class="dm-hist-diag-block"><h4 class="dm-hist-h">' . ui_e($title) . '</h4><dl class="dm-hist-fields">';
    foreach ($catalog as $k) {
        $v = $fields[$k] ?? null;
        if ($v === null || is_array($v)) {
            $val = '<span class="dm-muted">–</span>';
        } elseif (in_array($k, HISTORY_DIAG_BOOL_FIELDS, true)) {
            $val = ui_e($v === true ? hv_t('yes') : hv_t('no'));
        } elseif (in_array($k, HISTORY_DIAG_TIME_FIELDS, true) && is_string($v)) {
            $val = hv_time($v);
        } else {
            $val = '<code class="dm-hist-code">' . ui_e(is_scalar($v) ? (string)$v : '') . '</code>';
        }
        $html .= '<dt>' . ui_e(hv_t('history_diag_' . $k)) . '</dt><dd>' . $val . '</dd>';
    }

    return $html . '</dl></div>';
}

/* ================================================================ Revision und Snapshot */

/**
 * Vollständiger historischer Snapshot (getRevision['snapshot']): Zonenfelder, Serverzuweisungen, Records.
 *
 * @param array<string, mixed> $s
 */
function hv_snapshot(array $s): string
{
    $html = '<div class="dm-hist-snap"><h3 class="dm-hist-h3">' . ui_e(hv_t('history_snapshot_zone')) . '</h3><dl class="dm-hist-fields dm-hist-fields-grid">';
    foreach ($s['zone'] ?? [] as $field => $v) {
        $html .= '<dt>' . ui_e(hv_label('zone_field', (string)$field)) . '</dt><dd class="dm-mono">' . ui_e(hv_scalar_text($v)) . '</dd>';
    }
    $html .= '</dl><h3 class="dm-hist-h3">' . ui_e(hv_t('history_snapshot_servers')) . '</h3>';
    $names = [];
    if (($s['servers'] ?? []) === []) {
        $html .= '<p class="dm-muted">–</p>';
    } else {
        $html .= '<div class="table-responsive"><table class="dm-table"><thead><tr><th>' . ui_e(hv_t('history_target_server')) . '</th><th>'
            . ui_e(hv_t('history_server_role')) . '</th></tr></thead><tbody>';
        foreach ($s['servers'] as $sv) {
            if ($sv['currentName'] !== null) {
                $names[(int)$sv['serverId']] = (string)$sv['currentName'];
            }
            $html .= '<tr><td class="dm-mono">' . ui_e($sv['currentName'] === null ? hv_tf('history_server_deleted', (int)$sv['serverId']) : (string)$sv['currentName'])
                . '</td><td>' . ui_e($sv['isMaster'] ? hv_t('history_server_master') : hv_t('history_server_secondary')) . '</td></tr>';
        }
        $html .= '</tbody></table></div><p class="dm-hist-note">' . ui_e(hv_t('history_server_name_current')) . '</p>';
    }
    $html .= '<h3 class="dm-hist-h3">' . ui_e(hv_tf('history_snapshot_records', (int)($s['recordCount'] ?? 0))) . '</h3>';
    if (($s['records'] ?? []) === []) {
        return $html . '<p class="dm-muted">–</p></div>';
    }
    $html .= '<div class="table-responsive"><table class="dm-table dm-hist-records"><thead><tr><th>' . ui_e(hv_t('name')) . '</th><th>'
        . ui_e(hv_t('ttl')) . '</th><th>' . ui_e(hv_t('history_record_type')) . '</th><th>' . ui_e(hv_t('history_record_content')) . '</th><th>'
        . ui_e(hv_t('history_target_server')) . '</th></tr></thead><tbody>';
    foreach ($s['records'] as $r) {
        $html .= '<tr><td class="dm-mono">' . ui_e((string)$r['name']) . '</td><td class="dm-mono">' . ($r['ttl'] === null ? '–' : (int)$r['ttl'])
            . '</td><td class="dm-mono">' . ui_e((string)$r['type']) . '</td><td class="dm-mono dm-hist-content">' . ui_e((string)$r['content'])
            . '</td><td class="dm-mono">' . ($r['serverId'] === null ? '–' : ui_e($names[(int)$r['serverId']] ?? '#' . (int)$r['serverId'])) . '</td></tr>';
    }

    return $html . '</tbody></table></div></div>';
}

/**
 * Veröffentlichungen einer Revision (getRevision['publications']): Versuche mit D3-Ergebnis und Zielzuständen,
 * Link zum Lauf. Kein Nachweis eines synchronisierten Zustands.
 *
 * @param list<array<string, mixed>> $pubs
 */
function hv_publications(array $pubs, array $context): string
{
    $ctx = history_context_params($context);
    if ($pubs === []) {
        return '<p class="dm-muted">' . ui_e(hv_t('history_publications_none')) . '</p>';
    }
    $html = '<ul class="dm-hist-pubs">';
    foreach ($pubs as $p) {
        $html .= '<li><div>' . hv_time((string)$p['occurredAt']) . ' · ' . ui_e(hv_label('op', $p['operation'])) . ' ' . hv_result_chip((string)$p['result'])
            . ' <a href="' . ui_e(history_url('event', ['type' => 'run', 'ref' => (string)$p['runRef']] + $ctx)) . '">'
            . ui_e(hv_t('history_open_run')) . '</a>'
            . (array_key_exists('runId', $p) ? ' <span class="dm-hist-id">' . ui_e(hv_tf('history_id', (int)$p['runId'])) . '</span>' : '') . '</div>';
        if (($p['targets'] ?? []) !== []) {
            $html .= '<div class="dm-hist-pub-targets">';
            foreach ($p['targets'] as $t) {
                $html .= '<span><span class="dm-mono">' . ui_e((string)$t['serverName']) . '</span> ' . hv_target_chip((string)$t['state']) . '</span> ';
            }
            $html .= '</div>';
        }
        $html .= '</li>';
    }

    return $html . '</ul>' . '<p class="dm-hist-note">' . ui_e(hv_t('history_publish_not_sync_text')) . '</p>';
}

/* ================================================================ Seitenbausteine */

/** Rückkehr-Schaltfläche zur Liste mit Kontext */
function hv_back_button(array $context): string
{
    return '<a class="btn btn-outline-secondary" href="' . ui_e(history_back_url($context)) . '">' . ui_icon('arrow-left') . ' '
        . ui_e(hv_t('history_back_to_list')) . '</a>';
}

/**
 * Einheitliche Fehlerdarstellung eines Detailpfads (nicht vorhanden, nicht berechtigt, ungültige Referenz): gleicher
 * Text, keine Objektangaben.
 */
function hv_not_available(array $context): string
{
    return ui_card_open('') . ui_empty_state(hv_t('history_not_available_title'), [
        'icon' => 'inbox', 'text' => hv_t('history_not_available_text'), 'actionHtml' => hv_back_button($context),
    ]) . ui_card_close();
}
