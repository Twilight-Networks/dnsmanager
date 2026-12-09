<?php
/**
 * Datei: inc/web/zone_sync_view.php
 * Zweck: Web-Adapter und Darstellung der zonenbezogenen History-Integration und des Synchronisationsstatus (H3e,
 *        docs/ui/H3E.md).
 *
 * - Service-Komposition: ZoneSyncReadService (H3c2) mit dem History-Sitzungsschlüssel aus H3d (history_sealer(), E186);
 *   keine zweite Schlüsselverwaltung. Einziger Ort außerhalb des Core, der die öffentlichen Lesepfade getZoneSync() und
 *   listZoneSyncOverview() aufruft (statische Prüfungen SS06/SZ04 der History-Suiten); Seiten nutzen nur die Funktionen
 *   dieser Datei. Fakten, Evaluator, Projektion und Ergebnisobjekte werden hier nie verwendet.
 * - Zustände, Gründe, P und Rückstände stammen ausschließlich aus der rollenbezogenen Projektion des Core
 *   (SyncViewPolicy). Diese Datei leitet nichts ab: keine Synchronisations-, Serial-, Verifikations-, Fencing- oder
 *   P-Regeln, kein Vergleich von Head und P, keine Altersberechnung.
 * - Ausgabe nur über explizite Feldlisten: öffentliche Felder fest im Markup, Admin-Diagnose ausschließlich über die
 *   Kataloge ZONE_SYNC_DIAG_* (Feldvertrag Abschnitt 5p); weitere gelieferte Felder erscheinen nie automatisch.
 * - Unbekannte Codes erscheinen als neutraler Text (hv_label), nie roh und nie als positiver Zustand. Jede dynamische
 *   Ausgabe wird mit ui_e() kodiert.
 * - Zeitpunkte als gespeicherte Wanduhrzeit der Datenbank (E185), ohne Umrechnung und ohne Aussage zur Aktualität.
 */

require_once __DIR__ . '/history_view.php';
require_once __DIR__ . '/../app/publish/ZoneSyncReadService.php';

/** Admin-Diagnose der Zone (Feldvertrag 5p, „admin zusätzlich“) */
const ZONE_SYNC_DIAG_ZONE = ['rule', 'reasonInternal'];
/** Admin-Diagnose des nachgewiesenen veröffentlichten Stands P */
const ZONE_SYNC_DIAG_PUBLISHED = ['attemptId', 'runId', 'revisionBasis', 'renderHash', 'fileHash'];
/** Admin-Diagnose je Zielserver */
const ZONE_SYNC_DIAG_TARGET = ['rule', 'reasonInternal', 'evidenceAttemptId', 'lastState', 'lastMethod', 'observationOrderKey',
    'observationOrderBasis', 'fenceWouldReject'];
/** Wahrheitswerte der Diagnosekataloge */
const ZONE_SYNC_DIAG_BOOL_FIELDS = ['fenceWouldReject'];

/** Darstellung der Zonenzustände: Variante und Symbol (Bedeutung zusätzlich immer als Text) */
const ZONE_SYNC_STATE_STYLE = [
    'synced' => ['ok', 'check-circle'],
    'pending_clean' => ['info', 'cloud-arrow-up'],
    'partial' => ['warn', 'exclamation-triangle'],
    'unknown' => ['neutral', 'info-circle'],
    'unverified' => ['neutral', 'inbox'],
    'deleted' => ['neutral', 'trash'],
];

/** Darstellung der Zielzustände */
const ZONE_SYNC_TARGET_STYLE = [
    'in_sync' => ['ok', 'check-circle'],
    'content_equal' => ['info', 'arrow-repeat'],
    'behind' => ['warn', 'arrow-left'],
    'differs' => ['err', 'x-circle'],
    'unknown' => ['neutral', 'info-circle'],
    'never_confirmed' => ['neutral', 'inbox'],
];

/** Darstellung der Rückstandsarten (ein möglicher Rückstand ist kein bestätigter) */
const ZONE_SYNC_RESIDUE_STYLE = [
    'residue' => ['warn', 'exclamation-triangle'],
    'residue_inactive_server' => ['warn', 'exclamation-triangle'],
    'residue_unknown' => ['neutral', 'info-circle'],
    'residue_inactive_unobserved' => ['neutral', 'info-circle'],
];

/** Zustandsdienst der Synchronisation auf der Verbindung der Seite mit dem History-Sitzungsschlüssel (H3d) */
function zone_sync_service(PDO $pdo, HistoryRefSealer $sealer): ZoneSyncReadService
{
    return new ZoneSyncReadService($pdo, new ZoneAccess($pdo), new ActorAccess($pdo), null, $sealer);
}

/**
 * Projektion einer Zone (getZoneSync) für die Detailseite; null = nicht vorhanden, nicht berechtigt oder ungültige Zonen-ID
 * (einheitlich nicht verfügbar).
 *
 * @return array<string, mixed>|null
 */
function zone_sync_detail(PDO $pdo, HistoryRefSealer $sealer, Actor $actor, int $zoneId): ?array
{
    try {
        return zone_sync_service($pdo, $sealer)->getZoneSync($actor, $zoneId);
    } catch (InvalidArgumentException) {
        return null;
    }
}

/** Link auf die Synchronisationsdetails einer Zone */
function zone_sync_url(int $zoneId): string
{
    return 'pages/zone_sync.php?zone=' . $zoneId;
}

/** Link auf die zentrale History mit vorausgewähltem Zonenfilter (H3d) */
function zone_history_url(int $zoneId): string
{
    return history_url('list', ['zone' => $zoneId]);
}

/**
 * Gebündelte Zustandsübersicht für die Zonenliste: EIN Aufruf von listZoneSyncOverview(), Zuordnung nach Zonen-ID.
 * Fehler (Schlüssel nicht verfügbar, Lesefehler) und eine Übersicht null ergeben keine Zuordnung – die Liste zeigt dann
 * „nicht verfügbar“, nie einen positiven Zustand. Die Zonenliste selbst bleibt unberührt.
 *
 * @return array{available: bool, items: array<int, array<string, mixed>>}
 */
function zone_sync_overview_map(PDO $pdo, Actor $actor): array
{
    try {
        $overview = zone_sync_service($pdo, history_sealer())->listZoneSyncOverview($actor);
    } catch (Throwable $e) {
        history_log_error('zones_sync', $e);
        return ['available' => false, 'items' => []];
    }
    if ($overview === null) {
        return ['available' => false, 'items' => []];
    }
    $map = [];
    foreach ($overview['items'] as $item) {
        if (is_array($item) && is_int($item['zoneId'] ?? null)) {
            $map[$item['zoneId']] = $item;
        }
    }

    return ['available' => true, 'items' => $map];
}

/** Zonenzustand als Kennzeichen; unbekannte Werte neutral */
function zone_sync_state_chip(mixed $state): string
{
    [$variant, $icon] = ZONE_SYNC_STATE_STYLE[is_string($state) ? $state : ''] ?? ['neutral', 'exclamation-circle-fill'];

    return ui_chip(hv_label('sync_state', $state), $variant, $icon);
}

/** Zielzustand als Kennzeichen */
function zone_sync_target_chip(mixed $state): string
{
    [$variant, $icon] = ZONE_SYNC_TARGET_STYLE[is_string($state) ? $state : ''] ?? ['neutral', 'exclamation-circle-fill'];

    return ui_chip(hv_label('sync_target_state', $state), $variant, $icon);
}

/** Rückstandsart als Kennzeichen */
function zone_sync_residue_chip(mixed $kind): string
{
    [$variant, $icon] = ZONE_SYNC_RESIDUE_STYLE[is_string($kind) ? $kind : ''] ?? ['neutral', 'exclamation-circle-fill'];

    return ui_chip(hv_label('sync_residue', $kind), $variant, $icon);
}

/** Öffentlicher Grund als Text (null ⇒ „–“) */
function zone_sync_reason(mixed $reason): string
{
    if ($reason === null) {
        return '<span class="dm-muted">–</span>';
    }

    return ui_e(hv_label('sync_reason', $reason));
}

/**
 * Zelle „Synchronisation“ der Zonenliste: Zustand der gebündelten Projektion als Link auf die Details. Ohne Projektion
 * für die Zone (Übersicht nicht verfügbar oder Zone nicht enthalten) „nicht verfügbar“.
 *
 * @param array{available: bool, items: array<int, array<string, mixed>>} $map
 */
function zone_sync_overview_cell(array $map, int $zoneId, string $zoneName): string
{
    $item = $map['items'][$zoneId] ?? null;
    $chip = $item === null
        ? ui_chip(hv_t('history_sync_not_available'), 'neutral', 'exclamation-circle-fill')
        : zone_sync_state_chip($item['state'] ?? null);
    $label = hv_tf('history_sync_details_for', $zoneName);

    return '<a class="dm-sync-link" href="' . ui_e(zone_sync_url($zoneId)) . '" title="' . ui_e($label) . '">' . $chip
        . '<span class="visually-hidden"> – ' . ui_e($label) . '</span></a>';
}

/**
 * Admin-Diagnosefelder ausschließlich aus dem übergebenen Katalog (in dessen Reihenfolge, feste Bezeichnungen
 * history_sync_diag_<feld>). Werte als Code, Wahrheitswerte als Ja/Nein, die Beobachtungsbasis zusätzlich mit
 * Klartext; fehlende Werte als „–“.
 *
 * @param array<string, mixed> $fields
 * @param list<string>         $catalog
 */
function zone_sync_diag_block(string $title, array $fields, array $catalog): string
{
    $html = '<div class="dm-hist-diag-block"><h4 class="dm-hist-h">' . ui_e($title) . '</h4><dl class="dm-hist-fields">';
    foreach ($catalog as $k) {
        $v = $fields[$k] ?? null;
        if ($v === null || is_array($v)) {
            $val = '<span class="dm-muted">–</span>';
        } elseif (in_array($k, ZONE_SYNC_DIAG_BOOL_FIELDS, true)) {
            $val = ui_e($v === true ? hv_t('yes') : hv_t('no'));
        } elseif ($k === 'observationOrderBasis') {
            $val = '<code class="dm-hist-code">' . ui_e(is_scalar($v) ? (string)$v : '') . '</code> ' . ui_e(hv_label('sync_basis', $v));
        } else {
            $val = '<code class="dm-hist-code">' . ui_e(is_scalar($v) ? (string)$v : '') . '</code>';
        }
        $html .= '<dt>' . ui_e(hv_t('history_sync_diag_' . $k)) . '</dt><dd>' . $val . '</dd>';
    }

    return $html . '</dl></div>';
}

/**
 * Operatives Kennzeichen (changed, bind_dirty) als gespeicherter Wert: 0 = nein, 1 = ja, andere Werte unverändert als
 * Kennzeichenwert, fehlend als „–“. Keine Deutung als Synchronisationsnachweis.
 */
function zone_sync_flag(mixed $v): string
{
    return match (true) {
        $v === 0 => ui_e(hv_t('no')),
        $v === 1 => ui_e(hv_t('yes')),
        is_int($v) => ui_e(hv_tf('history_sync_flag_value', $v)),
        default => '<span class="dm-muted">–</span>',
    };
}

/** Aufklappbare Admin-Diagnose */
function zone_sync_diag(string $inner): string
{
    return '<details class="dm-hist-diag"><summary>' . ui_e(hv_t('history_admin_diagnostics')) . '</summary><div class="dm-hist-diag-body">'
        . $inner . '</div></details>';
}

/**
 * Zustand der Zone (öffentliche Felder; Admin-Diagnose nur über ZONE_SYNC_DIAG_ZONE).
 *
 * @param array<string, mixed> $s Projektion aus getZoneSync()
 */
function zone_sync_zone_card(array $s, bool $isAdmin): string
{
    $html = ui_card_open(hv_t('history_sync_zone_state'));
    $html .= '<dl class="dm-hist-meta">'
        . '<dt>' . ui_e(hv_t('history_sync_state')) . '</dt><dd>' . zone_sync_state_chip($s['state'] ?? null) . '</dd>'
        . '<dt>' . ui_e(hv_t('history_sync_reason')) . '</dt><dd>' . zone_sync_reason($s['reason'] ?? null) . '</dd>'
        . '<dt>' . ui_e(hv_t('history_sync_read_at')) . '</dt><dd>' . hv_time(is_string($s['readAt'] ?? null) ? $s['readAt'] : null) . '</dd>';
    if (($s['deleted'] ?? false) === true) {
        $html .= '<dt>' . ui_e(hv_t('history_sync_deleted_at')) . '</dt><dd>' . hv_time(is_string($s['deletedAt'] ?? null) ? $s['deletedAt'] : null) . '</dd>';
    } else {
        $html .= '<dt>' . ui_e(hv_t('history_sync_changed')) . '</dt><dd>' . zone_sync_flag($s['changed'] ?? null) . '</dd>'
            . '<dt>' . ui_e(hv_t('history_sync_bind_dirty')) . '</dt><dd>' . zone_sync_flag($s['bindDirty'] ?? null) . '</dd>';
    }
    $html .= '</dl>';
    if (($s['deleted'] ?? false) !== true) {
        $html .= '<p class="dm-hist-note">' . ui_e(hv_t('history_sync_flags_note')) . '</p>';
    }
    if ($isAdmin && ($s['deleted'] ?? false) !== true) {
        $html .= zone_sync_diag(zone_sync_diag_block(hv_t('history_sync_zone_state'), $s, ZONE_SYNC_DIAG_ZONE));
    }

    return $html . ui_card_close();
}

/**
 * Stände der Zone: aktueller Head (eigener History-Lesepfad, getrennte Lesesicht) und nachgewiesener veröffentlichter
 * Stand P (Projektion). Kein Vergleich beider Stände in der UI; maßgeblich ist der Zonenzustand des Core.
 *
 * @param array<string, mixed>      $s    Projektion aus getZoneSync()
 * @param array<string, mixed>|null $head Kopf von listZoneRevisions() (isHead) oder null
 */
function zone_sync_states_card(array $s, ?array $head, bool $headRead, bool $isAdmin): string
{
    $zoneId = (int)$s['zoneId'];
    $html = ui_card_open(hv_t('history_sync_versions'));

    $html .= '<h3 class="dm-hist-h3">' . ui_e(hv_t('history_sync_head')) . '</h3>';
    if ($head !== null) {
        $html .= '<dl class="dm-hist-meta"><dt>' . ui_e(hv_t('history_revision')) . '</dt><dd><a href="'
            . ui_e(history_url('revision', ['zone' => $zoneId, 'rev' => (int)$head['revisionNo']])) . '">'
            . ui_e(hv_tf('history_revision_no', (int)$head['revisionNo'])) . '</a> ' . ui_chip(hv_t('history_is_head'), 'accent') . '</dd>'
            . '<dt>' . ui_e(hv_t('history_content_hash')) . '</dt><dd><code class="dm-hist-code">' . ui_e((string)$head['contentHash']) . '</code></dd></dl>';
    } else {
        $html .= '<p class="dm-muted">' . ui_e(hv_t($headRead ? 'history_sync_head_none' : 'history_sync_head_unavailable')) . '</p>';
    }
    $html .= '<p class="dm-hist-note">' . ui_e(hv_t('history_sync_head_note')) . '</p>';

    $html .= '<h3 class="dm-hist-h3">' . ui_e(hv_t('history_sync_published')) . '</h3>';
    $p = $s['published'] ?? null;
    if (!is_array($p)) {
        $html .= '<p>' . ui_e(hv_t('history_sync_published_none')) . '</p>'
            . '<p class="dm-hist-note">' . ui_e(hv_t('history_sync_published_none_note')) . '</p>';
    } else {
        $rev = is_int($p['revisionNo'] ?? null) ? (int)$p['revisionNo'] : null;
        $html .= '<dl class="dm-hist-meta">'
            . '<dt>' . ui_e(hv_t('history_revision')) . '</dt><dd>' . ($rev === null
                ? '<span class="dm-muted">' . ui_e(hv_t('history_sync_published_no_revision')) . '</span>'
                : '<a href="' . ui_e(history_url('revision', ['zone' => $zoneId, 'rev' => $rev])) . '">' . ui_e(hv_tf('history_revision_no', $rev)) . '</a> '
                    . '<span class="dm-hist-note">(' . ui_e(hv_t('history_sync_historic_revision')) . ')</span>') . '</dd>'
            . '<dt>' . ui_e(hv_t('history_content_hash')) . '</dt><dd><code class="dm-hist-code">' . ui_e((string)($p['contentHash'] ?? '')) . '</code></dd>'
            . '<dt>' . ui_e(hv_t('history_sync_soa_serial')) . '</dt><dd><code class="dm-hist-code">' . ui_e(is_scalar($p['soaSerial'] ?? null) ? (string)$p['soaSerial'] : '–') . '</code></dd>'
            . '<dt>' . ui_e(hv_t('history_sync_observed_at')) . '</dt><dd>' . hv_time(is_string($p['observedAt'] ?? null) ? $p['observedAt'] : null) . '</dd>'
            . '<dt>' . ui_e(hv_t('history_sync_run')) . '</dt><dd>' . (is_string($p['runRef'] ?? null) && $p['runRef'] !== ''
                ? '<a href="' . ui_e(history_url('event', ['type' => 'run', 'ref' => $p['runRef']])) . '">' . ui_e(hv_t('history_open_run')) . '</a>'
                : '<span class="dm-muted">–</span>') . '</dd>'
            . '</dl>'
            . '<p class="dm-hist-note">' . ui_e(hv_t('history_sync_published_note')) . '</p>';
        if ($isAdmin) {
            $html .= zone_sync_diag(zone_sync_diag_block(hv_t('history_sync_published'), $p, ZONE_SYNC_DIAG_PUBLISHED));
        }
    }

    return $html . ui_card_close();
}

/**
 * Zielserver: öffentlicher Zustand, Grund und Beobachtungszeitpunkt; Admin-Diagnose je Ziel nur über
 * ZONE_SYNC_DIAG_TARGET.
 *
 * @param list<array<string, mixed>> $targets
 */
function zone_sync_targets_card(array $targets, bool $isAdmin): string
{
    $html = ui_card_open(hv_t('history_sync_targets'), ['actionsHtml' => ui_chip((string)count($targets))]);
    if ($targets === []) {
        return $html . '<p class="dm-muted">' . ui_e(hv_t('history_sync_targets_none')) . '</p>' . ui_card_close();
    }
    $html .= '<div class="table-responsive"><table class="dm-table dm-hist-sync-targets"><thead><tr><th>' . ui_e(hv_t('history_target_server'))
        . '</th><th>' . ui_e(hv_t('history_sync_state')) . '</th><th>' . ui_e(hv_t('history_sync_reason')) . '</th><th>'
        . ui_e(hv_t('history_sync_observed_at')) . '</th></tr></thead><tbody>';
    $diag = '';
    foreach ($targets as $t) {
        $name = (string)($t['serverName'] ?? '');
        $html .= '<tr><td class="dm-mono">' . ui_e($name) . '</td><td>' . zone_sync_target_chip($t['state'] ?? null) . '</td><td>'
            . zone_sync_reason($t['reason'] ?? null) . '</td><td>' . hv_time(is_string($t['observedAt'] ?? null) ? $t['observedAt'] : null) . '</td></tr>';
        if ($isAdmin) {
            $diag .= zone_sync_diag_block($name, $t, ZONE_SYNC_DIAG_TARGET);
        }
    }
    $html .= '</tbody></table></div><p class="dm-hist-note">' . ui_e(hv_t('history_sync_observed_note')) . '</p>';
    if ($isAdmin && $diag !== '') {
        $html .= zone_sync_diag($diag . '<p class="dm-hist-note">' . ui_e(hv_t('history_sync_basis_note')) . '</p>');
    }

    return $html . ui_card_close();
}

/**
 * Rückstände nach der Core-Projektion (Server außerhalb der aktuellen Ziele); mögliche Rückstände als solche
 * gekennzeichnet.
 *
 * @param list<array<string, mixed>> $residues
 */
function zone_sync_residues_card(array $residues): string
{
    $html = ui_card_open(hv_t('history_sync_residues'));
    if ($residues === []) {
        return $html . '<p class="dm-muted">' . ui_e(hv_t('history_sync_residues_none')) . '</p>' . ui_card_close();
    }
    $html .= '<div class="table-responsive"><table class="dm-table"><thead><tr><th>' . ui_e(hv_t('history_target_server')) . '</th><th>'
        . ui_e(hv_t('history_sync_residue_kind')) . '</th><th>' . ui_e(hv_t('history_sync_residue_meaning')) . '</th></tr></thead><tbody>';
    foreach ($residues as $r) {
        $html .= '<tr><td><span class="dm-mono">' . ui_e((string)($r['serverName'] ?? '')) . '</span>'
            . (($r['nameSource'] ?? null) === 'observation' ? ' <span class="dm-hist-note">(' . ui_e(hv_t('history_sync_name_observation')) . ')</span>' : '')
            . '</td><td>' . zone_sync_residue_chip($r['kind'] ?? null) . '</td><td>' . ui_e(hv_label('sync_residue_text', $r['kind'] ?? null)) . '</td></tr>';
    }

    return $html . '</tbody></table></div>' . ui_card_close();
}

/** Schaltflächen der Zonenansichten: History (Zonenfilter) und Synchronisationsdetails */
function zone_history_buttons(int $zoneId, bool $withSync, string $size = ''): string
{
    $cls = 'btn ' . ($size !== '' ? $size . ' ' : '') . 'btn-outline-secondary';
    $html = '<a class="' . $cls . '" href="' . ui_e(zone_history_url($zoneId)) . '">' . ui_icon('list') . ' ' . ui_e(hv_t('menu_history')) . '</a>';
    if ($withSync) {
        $html .= ' <a class="' . $cls . '" href="' . ui_e(zone_sync_url($zoneId)) . '">' . ui_icon('arrow-repeat') . ' ' . ui_e(hv_t('history_sync_title')) . '</a>';
    }

    return $html;
}
