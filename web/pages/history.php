<?php
/**
 * Datei: pages/history.php
 * Zweck: Globale History (H3d, docs/ui/H3D.md): gemeinsame Ereignisliste aus Änderungsmengen und Publish-Läufen mit
 *        serverseitigen Filtern, Keyset-Paginierung und manueller Aktualisierung.
 *
 * - Zugang: admin und zoneadmin (requireRole); Daten ausschließlich über HistoryEventReadService::listEvents() und
 *   ZoneHistoryReadService::listFilterOptions() mit demselben Bezugszeitpunkt (asOf der Liste).
 * - Zeilen eingeklappt (details/summary), Details erst bei Bedarf: ohne JavaScript über die Ereignisansicht, mit
 *   JavaScript (history.js) als Fragment in der Zeile. Keine Detaildaten im initialen HTML.
 * - Fehler: ungültiger Filter bzw. ungültiger oder nicht mehr passender Cursor ⇒ 400 mit Hinweis, keine Liste;
 *   Referenzschlüssel nicht verfügbar ⇒ 503; unerwarteter Fehler ⇒ 500 (Log ohne Details).
 */

define('IN_APP', true);
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../inc/web/history_view.php';

requireRole(HISTORY_ROLES);

$actor = actorFromSession();
$isAdmin = $actor->isAdmin();
$state = 'ok';
$page = null;
$options = null;
$selectedActor = null;
$params = history_params($_GET, array_merge(HISTORY_FILTER_KEYS, HISTORY_POSITION_KEYS, ['f']));
$cursor = null;

try {
    $svc = history_services($pdo, history_sealer());
    $query = null;
    if ($params === null) {
        $state = 'invalid_filter';
    } else {
        $cursor = ($params['cursor'] ?? '') === '' ? null : $params['cursor'];
        try {
            $query = HistoryQuery::fromInput(history_query_input($params), HISTORY_PAGE_SIZE);
            if ($query->actorRef !== null) {
                $selectedActor = $svc['changes']->openActorRef($actor, $query->actorRef);
            }
        } catch (InvalidArgumentException) {
            $state = 'invalid_filter';
        }
    }
    if ($state === 'ok') {
        try {
            $page = $svc['events']->listEvents($actor, $query, $cursor);
        } catch (InvalidArgumentException) {
            // Filter bereits gültig: Ein Fehler trotz gültiger Abfrage ohne Cursor liegt am Cursor (fremd, manipuliert oder
            // zu einer anderen Filtersemantik); sonst am Filter (z. B. asof in der Zukunft). Keine Fortsetzung.
            $state = 'invalid_filter';
            if ($cursor !== null) {
                try {
                    $svc['events']->listEvents($actor, $query, null);
                    $state = 'invalid_cursor';
                } catch (InvalidArgumentException) {
                    $state = 'invalid_filter';
                }
            }
        }
    }
    if ($state === 'ok') {
        $options = $svc['changes']->listFilterOptions($actor, $query->withAsOf($page['asOf']));
    }
} catch (HistoryKeyUnavailable $e) {
    $state = 'unavailable';
    history_log_error('history', $e);
} catch (Throwable $e) {
    $state = 'error';
    history_log_error('history', $e);
}

http_response_code(match ($state) {
    'invalid_filter', 'invalid_cursor' => 400,
    'unavailable' => 503,
    'error' => 500,
    default => 200,
});

AssetRegistry::enqueueStyle('css/history.css');
include __DIR__ . '/../templates/layout.php';

$filterParams = $params === null ? [] : history_filter_link_params($params);
$refreshUrl = history_url('list', $filterParams);
$actionsHtml = '<a class="btn btn-outline-secondary" href="' . ui_e($refreshUrl) . '">' . ui_icon('arrow-repeat') . ' ' . ui_e(hv_t('history_refresh')) . '</a>'
    . '<a class="btn btn-outline-secondary" href="' . ui_e(history_url('list')) . '">' . ui_e(hv_t('history_reset')) . '</a>';
echo ui_page_header(hv_t('history_title'), ['subtitle' => hv_t('history_subtitle'), 'actionsHtml' => $actionsHtml]);

if ($state === 'invalid_filter') {
    echo ui_notice('err', hv_t('history_invalid_filter_title'), ['role' => 'alert', 'text' => hv_t('history_invalid_filter_text'),
        'actionsHtml' => '<a class="btn btn-sm btn-outline-secondary" href="' . ui_e(history_url('list')) . '">' . ui_e(hv_t('history_reset')) . '</a>']);
} elseif ($state === 'invalid_cursor') {
    echo ui_notice('err', hv_t('history_invalid_cursor_title'), ['role' => 'alert', 'text' => hv_t('history_invalid_cursor_text'),
        'actionsHtml' => '<a class="btn btn-sm btn-outline-secondary" href="' . ui_e($refreshUrl) . '">' . ui_e(hv_t('history_first_page')) . '</a>']);
} elseif ($state === 'unavailable' || $state === 'error') {
    echo ui_notice('err', hv_t('history_error_title'), ['role' => 'alert', 'text' => hv_t('history_error_text')]);
}

if ($state === 'ok') {
    $sel = static fn (string $k, string $default = ''): string => (string)($params[$k] ?? $default);
    $option = static fn (string $value, string $label, bool $selected): string => '<option value="' . ui_e($value) . '"'
        . ($selected ? ' selected' : '') . '>' . ui_e($label) . '</option>';

    // Zeitraum
    $range = $sel('range', '24h');
    $rangeOpts = '';
    foreach (array_merge(array_keys(HistoryTime::RANGES), ['custom']) as $r) {
        $rangeOpts .= $option($r, hv_label('range', $r), $range === $r);
    }
    // Kategorie, Kanal, Ergebnis (öffentliche Kataloge des Core)
    $catOpts = '';
    foreach ($options['categories'] as $c) {
        $catOpts .= $option($c, hv_label('category', $c), $sel('category', 'all') === $c);
    }
    $chanOpts = $option('', hv_t('history_filter_any'), $sel('channel') === '');
    foreach ($options['channels'] as $c) {
        $chanOpts .= $option($c, hv_label('channel', $c), $sel('channel') === $c);
    }
    $resOpts = $option('', hv_t('history_filter_any'), $sel('result') === '');
    foreach (HistoryQuery::PUBLISH_RESULTS as $r) {
        $resOpts .= $option($r, hv_label('result', $r), $sel('result') === $r);
    }
    // Operation (Katalog je Rolle)
    $opOpts = $option('', hv_t('history_filter_any'), $sel('operation') === '');
    foreach ($options['operations'] as $o) {
        $opOpts .= $option($o, hv_label('op', $o), $sel('operation') === $o);
    }
    // Zone (autorisierte Zonen; admin einschließlich gelöschter). Eine gewählte Zone außerhalb der Optionen bleibt als
    // neutrale Auswahl aktiv (keine stille Entfernung, kein Name)
    $zoneSel = $query->zoneId;
    $zoneOpts = $option('', hv_t('history_filter_any'), $zoneSel === null);
    $zoneFound = false;
    foreach ($options['zones'] as $z) {
        $hit = $zoneSel === (int)$z['zoneId'];
        $zoneFound = $zoneFound || $hit;
        $zoneOpts .= $option((string)(int)$z['zoneId'], (string)$z['zoneName'] . ($z['deleted'] ? ' (' . hv_t('history_zone_deleted') . ')' : ''), $hit);
    }
    if ($zoneSel !== null && !$zoneFound) {
        $zoneOpts .= $option((string)$zoneSel, hv_t('history_filter_selected_unavailable'), true);
    }
    // Server (nur admin vom Core geliefert)
    $serverSel = $query->serverId;
    $serverOpts = $option('', hv_t('history_filter_any'), $serverSel === null);
    $serverFound = false;
    foreach ($options['servers'] as $s) {
        $hit = $serverSel === (int)$s['serverId'];
        $serverFound = $serverFound || $hit;
        $serverOpts .= $option((string)(int)$s['serverId'], (string)$s['name'], $hit);
    }
    if ($serverSel !== null && !$serverFound) {
        $serverOpts .= $option((string)$serverSel, hv_t('history_filter_selected_unavailable'), true);
    }
    // Akteur: Referenzen werden je Aufruf neu versiegelt (zufällige Nonce). Die gewählte Referenz ist geöffnet
    // ($selectedActor); die Optionen werden ebenso geöffnet und semantisch verglichen. Nicht enthaltene Auswahl bleibt
    // aktiv (neutraler Eintrag mit der bisherigen Referenz), ohne Name oder ID.
    $actorOpts = $option('', hv_t('history_filter_any'), $selectedActor === null);
    $actorFound = false;
    foreach ($options['actors'] as $a) {
        $hit = false;
        if ($selectedActor !== null) {
            try {
                $hit = $svc['changes']->openActorRef($actor, (string)$a['ref']) === $selectedActor;
            } catch (InvalidArgumentException) {
                $hit = false;
            }
        }
        $actorFound = $actorFound || $hit;
        $label = match ((string)$a['type']) {
            'user' => $a['label'] !== null ? (string)$a['label'] . ' (' . hv_label('label_source', $a['labelSource']) . ')' : hv_t('history_actor_user_unnamed'),
            'dyndns_account' => hv_tf('history_actor_dyndns', (int)$a['dyndnsAccountId']),
            'system' => hv_t('history_actor_system'),
            default => hv_t('history_value_unknown'),
        };
        if (array_key_exists('userId', $a) && $a['userId'] !== null) {
            $label .= ' ' . hv_tf('history_user_id', (int)$a['userId']);
        }
        $actorOpts .= $option((string)$a['ref'], $label, $hit);
    }
    if ($selectedActor !== null && !$actorFound) {
        $actorOpts .= $option((string)$query->actorRef, hv_t('history_filter_actor_unavailable'), true);
    }

    $field = static fn (string $id, string $label, string $control): string => '<div class="dm-hist-field"><label class="form-label" for="' . $id . '">'
        . ui_e($label) . '</label>' . $control . '</div>';
    $select = static fn (string $id, string $name, string $opts): string => '<select class="form-select form-select-sm" id="' . $id . '" name="' . $name . '">' . $opts . '</select>';
    $fromVal = $range === 'custom' ? history_input_time(history_form_time($sel('from'))) : '';
    $toVal = $range === 'custom' ? history_input_time(history_form_time($sel('to'))) : '';

    echo '<form method="get" action="pages/history.php" class="dm-card dm-hist-filters" aria-label="' . ui_e(hv_t('history_filters')) . '">'
        . '<input type="hidden" name="f" value="1">'
        . '<div class="dm-hist-filter-grid">'
        . $field('hfRange', hv_t('history_filter_range'), '<select class="form-select form-select-sm" id="hfRange" name="range" data-dm-hist-range>' . $rangeOpts . '</select>')
        . $field('hfCategory', hv_t('history_filter_category'), $select('hfCategory', 'category', $catOpts))
        . $field('hfZone', hv_t('history_filter_zone'), $select('hfZone', 'zone', $zoneOpts))
        . $field('hfOperation', hv_t('history_filter_operation'), $select('hfOperation', 'operation', $opOpts))
        . $field('hfActor', hv_t('history_filter_actor'), $select('hfActor', 'actor', $actorOpts))
        . $field('hfChannel', hv_t('history_filter_channel'), $select('hfChannel', 'channel', $chanOpts))
        . ($options['servers'] !== [] || $serverSel !== null ? $field('hfServer', hv_t('history_filter_server'), $select('hfServer', 'server', $serverOpts)) : '')
        . $field('hfResult', hv_t('history_filter_result'), $select('hfResult', 'result', $resOpts))
        . '</div>'
        . '<fieldset class="dm-hist-custom" data-dm-hist-custom><legend class="dm-hist-custom-legend">' . ui_e(hv_t('history_filter_custom_legend')) . '</legend>'
        . '<div class="dm-hist-filter-grid">'
        . $field('hfFrom', hv_t('history_filter_from'), '<input type="datetime-local" step="1" class="form-control form-control-sm" id="hfFrom" name="from" value="' . ui_e($fromVal) . '">')
        . $field('hfTo', hv_t('history_filter_to'), '<input type="datetime-local" step="1" class="form-control form-control-sm" id="hfTo" name="to" value="' . ui_e($toVal) . '">')
        . '</div><p class="dm-hist-note">' . ui_e(hv_t('history_filter_custom_hint')) . '</p></fieldset>'
        . '<div class="dm-hist-filter-actions"><button type="submit" class="btn btn-primary btn-sm">' . ui_e(hv_t('history_apply_filters')) . '</button>'
        . '<a class="btn btn-outline-secondary btn-sm" href="' . ui_e(history_url('list')) . '">' . ui_e(hv_t('history_reset')) . '</a></div>'
        . '</form>';

    // Stand und Zeitraum der Liste (Wanduhrzeit der Datenbank, E185)
    echo '<p class="dm-hist-stand">' . ui_e(hv_t('history_stand')) . ' ' . hv_time($page['asOf']) . ' · ' . ui_e(hv_t('history_range_shown')) . ' '
        . hv_time($page['range']['from']) . ' – ' . hv_time($page['range']['to']) . '</p>';
    echo hv_time_basis($page['timeBasis'] ?? null);

    // Kontext der Zeilen: Filter, Bezugszeitpunkt und Position dieser Seite (Rückkehr auf dieselbe Seite)
    $context = $filterParams + ['asof' => (string)$page['asOf']] + ($cursor !== null ? ['cursor' => $cursor] : []);
    echo ui_card_open(hv_t('history_events'), ['flush' => true, 'actionsHtml' => ui_chip(hv_tf('history_page_count', count($page['items'])))]);
    if ($page['items'] === []) {
        echo ui_empty_state(hv_t('history_empty_title'), ['icon' => 'inbox', 'text' => hv_t('history_empty_text'),
            'actionHtml' => '<a class="btn btn-outline-secondary" href="' . ui_e(history_url('list')) . '">' . ui_e(hv_t('history_reset')) . '</a>']);
    } else {
        echo '<div class="dm-hist-head" aria-hidden="true"><span>' . ui_e(hv_t('history_col_time')) . '</span><span>' . ui_e(hv_t('history_col_category'))
            . '</span><span>' . ui_e(hv_t('history_col_operation')) . '</span><span>' . ui_e(hv_t('history_col_zones')) . '</span><span>'
            . ui_e(hv_t('history_col_actor')) . '</span><span>' . ui_e(hv_t('history_col_channel')) . '</span><span>' . ui_e(hv_t('history_col_summary')) . '</span></div>';
        echo '<ol class="dm-hist-list" aria-label="' . ui_e(hv_t('history_events')) . '">';
        foreach ($page['items'] as $item) {
            echo hv_event_row($item, $context);
        }
        echo '</ol>';
    }
    echo ui_card_close();

    // Keyset-Paginierung: nur vorwärts mit nextCursor und demselben asOf; Rückkehr zur ersten Seite desselben Stands
    $nav = '';
    if ($cursor !== null) {
        $nav .= '<a class="btn btn-outline-secondary btn-sm" href="' . ui_e(history_url('list', $filterParams + ['asof' => (string)$page['asOf']])) . '">'
            . ui_e(hv_t('history_first_page')) . '</a>';
    }
    if ($page['hasMore']) {
        $nav .= '<a class="btn btn-outline-primary btn-sm" rel="next" href="' . ui_e(history_url('list', $filterParams
            + ['asof' => (string)$page['asOf'], 'cursor' => (string)$page['nextCursor']])) . '">' . ui_e(hv_t('history_next_page')) . '</a>';
    }
    if ($nav !== '') {
        echo '<nav class="dm-hist-pager" aria-label="' . ui_e(hv_t('history_pagination')) . '">' . $nav . '</nav>';
    }
    echo '<p class="dm-hist-note">' . ui_e(hv_t('history_late_commit_note')) . '</p>';
}

AssetRegistry::enqueueScript('js/diff.js');
AssetRegistry::enqueueScript('js/history.js');
include __DIR__ . '/../templates/layout_footer.php';
