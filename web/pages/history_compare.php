<?php
/**
 * Datei: pages/history_compare.php
 * Zweck: Vergleich beliebiger Revisionen derselben Zone (H3d, docs/ui/H3D.md) über
 *        ZoneHistoryReadService::listZoneRevisions() (paginierte Auswahl, versiegelter Cursor) und compareRevisions().
 *
 * - Parameter: zone, optional from und to (Revisionsnummern; Richtung from → to), rcursor (Position der
 *   Revisionsliste), Rückkehrkontext h_*.
 * - Auswahl ohne JavaScript: Zahlenfelder plus paginierte Revisionsliste mit „als Von/Bis setzen“; keine Vorabladung
 *   aller Revisionen, keine Begrenzung auf die ersten Seiten.
 * - Zone nicht sichtbar (fremd, für zoneadmins gelöscht, nicht vorhanden), Revision fehlt oder ungültige Nummern:
 *   einheitlich 404. Ungültiger Revisionslisten-Cursor: 400 mit Hinweis (eigener Cursorvertrag).
 * - Review R2: listZoneRevisions() liefert mit einem gültigen Cursor nach Entzug der Berechtigung (bzw. nach Löschung
 *   der Zone für zoneadmins) eine leere Seite statt null. Ein Cursor wird nur ausgegeben, wenn ältere Revisionen
 *   existieren, und Revisionen sind unveränderlich; eine leere Folgeseite bedeutet daher „nicht verfügbar“ und wird
 *   wie null behandelt (404, keine Auswahl, keine Metadaten).
 */

define('IN_APP', true);
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../inc/web/history_view.php';

requireRole(HISTORY_ROLES);

$actor = actorFromSession();
$context = history_return_context($_GET);
$zoneId = history_positive_int($_GET['zone'] ?? null);
$p = history_params($_GET, ['from', 'to', 'rcursor']);
$fromRaw = $p['from'] ?? '';
$toRaw = $p['to'] ?? '';
$from = history_positive_int($fromRaw);
$to = history_positive_int($toRaw);
$rcursor = ($p['rcursor'] ?? '') === '' ? null : $p['rcursor'];
$state = 'ok';
$list = null;
$cmp = null;

try {
    $svc = history_services($pdo, history_sealer());
    if ($zoneId === null || $p === null || ($fromRaw !== '' && $from === null) || ($toRaw !== '' && $to === null)) {
        $state = 'not_found';
    } else {
        try {
            $list = $svc['changes']->listZoneRevisions($actor, $zoneId, $rcursor, HISTORY_REVISIONS_PAGE_SIZE);
        } catch (InvalidArgumentException) {
            $state = 'invalid_cursor';
        }
        if ($state === 'ok' && ($list === null || ($rcursor !== null && $list['items'] === []))) {
            $state = 'not_found';
        }
        if ($state === 'ok' && $from !== null && $to !== null) {
            try {
                $cmp = $svc['changes']->compareRevisions($actor, $zoneId, $from, $to);
            } catch (InvalidArgumentException) {
                $cmp = null;
            }
            if ($cmp === null) {
                $state = 'not_found';
            }
        }
    }
} catch (HistoryKeyUnavailable $e) {
    $state = 'unavailable';
    history_log_error('history_compare', $e);
} catch (Throwable $e) {
    $state = 'error';
    history_log_error('history_compare', $e);
}

http_response_code(match ($state) {
    'not_found' => 404,
    'invalid_cursor' => 400,
    'unavailable' => 503,
    'error' => 500,
    default => 200,
});

AssetRegistry::enqueueStyle('css/history.css');
include __DIR__ . '/../templates/layout.php';

$ctx = history_context_params($context);
if ($state === 'ok') {
    $zoneName = $cmp !== null ? (string)$cmp['to']['zoneName'] : (string)($list['items'][0]['zoneName'] ?? '');
    echo ui_page_header(hv_t('history_compare_title'), ['subtitle' => $zoneName, 'actionsHtml' => hv_back_button($context)]);
    echo hv_time_basis($list['timeBasis'] ?? null);

    // Auswahl (GET, ohne JavaScript bedienbar)
    $base = ['zone' => $zoneId] + $ctx;
    echo '<form method="get" action="pages/history_compare.php" class="dm-card dm-hist-filters" aria-label="' . ui_e(hv_t('history_compare_select')) . '">'
        . '<input type="hidden" name="zone" value="' . (int)$zoneId . '">';
    foreach ($ctx as $k => $v) {
        echo '<input type="hidden" name="' . ui_e($k) . '" value="' . ui_e($v) . '">';
    }
    echo '<div class="dm-hist-filter-grid dm-hist-compare-grid">'
        . '<div class="dm-hist-field"><label class="form-label" for="hcFrom">' . ui_e(hv_t('history_compare_from')) . '</label>'
        . '<input type="number" min="1" step="1" inputmode="numeric" class="form-control form-control-sm" id="hcFrom" name="from" value="' . ($from ?? '') . '" required></div>'
        . '<div class="dm-hist-field"><label class="form-label" for="hcTo">' . ui_e(hv_t('history_compare_to')) . '</label>'
        . '<input type="number" min="1" step="1" inputmode="numeric" class="form-control form-control-sm" id="hcTo" name="to" value="' . ($to ?? '') . '" required></div>'
        . '</div><div class="dm-hist-filter-actions"><button type="submit" class="btn btn-primary btn-sm">' . ui_e(hv_t('history_compare_apply')) . '</button>';
    if ($from !== null && $to !== null) {
        echo '<a class="btn btn-outline-secondary btn-sm" href="' . ui_e(history_url('compare', ['zone' => $zoneId, 'from' => $to, 'to' => $from] + $ctx)) . '">'
            . ui_e(hv_t('history_compare_swap')) . '</a>';
    }
    echo '</div></form>';

    if ($cmp !== null) {
        echo ui_card_open(hv_tf('history_compare_direction', (int)$cmp['from']['revisionNo'], (int)$cmp['to']['revisionNo']));
        echo '<dl class="dm-hist-meta">';
        foreach (['from' => 'history_compare_from', 'to' => 'history_compare_to'] as $k => $label) {
            $r = $cmp[$k];
            echo '<dt>' . ui_e(hv_t($label)) . '</dt><dd><a href="' . ui_e(history_url('revision', ['zone' => $zoneId, 'rev' => (int)$r['revisionNo']] + $ctx)) . '">'
                . ui_e(hv_tf('history_revision_no', (int)$r['revisionNo'])) . '</a> · <span class="dm-mono">' . ui_e((string)$r['zoneName']) . '</span> · '
                . hv_time((string)$r['occurredAt']) . ' ' . ui_chip(hv_label('kind', $r['kind']), 'neutral') . '</dd>';
        }
        echo '</dl>';
        echo '<p class="dm-hist-note">' . ui_e(hv_t('history_compare_direction_note')) . '</p>';
        if ($cmp['identical']) {
            echo ui_notice('ok', hv_t('history_compare_identical'));
        }
        echo hv_diff($cmp['diff'], false);
        echo ui_card_close();
    }

    // Paginierte Revisionsliste (neueste zuerst)
    echo ui_card_open(hv_t('history_revisions'), ['flush' => true]);
    echo '<div class="table-responsive"><table class="dm-table dm-hist-revlist"><thead><tr><th>' . ui_e(hv_t('history_revision')) . '</th><th>'
        . ui_e(hv_t('history_col_time')) . '</th><th>' . ui_e(hv_t('history_col_operation')) . '</th><th>' . ui_e(hv_t('history_col_actor')) . '</th><th>'
        . ui_e(hv_t('history_revision_kind')) . '</th><th class="dm-col-actions">' . ui_e(hv_t('history_compare_select')) . '</th></tr></thead><tbody>';
    foreach ($list['items'] as $r) {
        $no = (int)$r['revisionNo'];
        $keep = ($rcursor !== null ? ['rcursor' => $rcursor] : []);
        echo '<tr' . ($no === $from || $no === $to ? ' class="dm-current"' : '') . '><td><a href="' . ui_e(history_url('revision', ['zone' => $zoneId, 'rev' => $no] + $ctx)) . '">'
            . ui_e(hv_tf('history_revision_no', $no)) . '</a>' . ($r['isHead'] ? ' ' . ui_chip(hv_t('history_is_head'), 'accent') : '') . '</td><td>'
            . hv_time((string)$r['changeSet']['occurredAt']) . '</td><td>' . ui_e(hv_label('op', $r['changeSet']['operation'])) . '</td><td>'
            . hv_actor($r['changeSet']['actor']) . '</td><td>' . ui_chip(hv_label('kind', $r['kind']), 'neutral') . '</td><td class="dm-col-actions">'
            . '<a class="btn btn-sm btn-outline-secondary" href="' . ui_e(history_url('compare', ['zone' => $zoneId] + ['from' => $no] + ($to !== null ? ['to' => $to] : []) + $keep + $ctx)) . '">'
            . ui_e(hv_t('history_compare_set_from')) . '<span class="visually-hidden"> ' . ui_e(hv_tf('history_revision_no', $no)) . '</span></a> '
            . '<a class="btn btn-sm btn-outline-secondary" href="' . ui_e(history_url('compare', ['zone' => $zoneId] + ($from !== null ? ['from' => $from] : []) + ['to' => $no] + $keep + $ctx)) . '">'
            . ui_e(hv_t('history_compare_set_to')) . '<span class="visually-hidden"> ' . ui_e(hv_tf('history_revision_no', $no)) . '</span></a>'
            . '</td></tr>';
    }
    echo '</tbody></table></div>';
    echo ui_card_close();
    $nav = '';
    $sel = ($from !== null ? ['from' => $from] : []) + ($to !== null ? ['to' => $to] : []);
    if ($rcursor !== null) {
        $nav .= '<a class="btn btn-outline-secondary btn-sm" href="' . ui_e(history_url('compare', ['zone' => $zoneId] + $sel + $ctx)) . '">'
            . ui_e(hv_t('history_revisions_newest')) . '</a>';
    }
    if ($list['hasMore']) {
        $nav .= '<a class="btn btn-outline-primary btn-sm" rel="next" href="' . ui_e(history_url('compare', ['zone' => $zoneId] + $sel
            + ['rcursor' => (string)$list['nextCursor']] + $ctx)) . '">' . ui_e(hv_t('history_revisions_older')) . '</a>';
    }
    if ($nav !== '') {
        echo '<nav class="dm-hist-pager" aria-label="' . ui_e(hv_t('history_pagination')) . '">' . $nav . '</nav>';
    }
} elseif ($state === 'invalid_cursor') {
    echo ui_page_header(hv_t('history_compare_title'), ['actionsHtml' => hv_back_button($context)]);
    echo ui_notice('err', hv_t('history_invalid_cursor_title'), ['role' => 'alert', 'text' => hv_t('history_invalid_cursor_text'),
        'actionsHtml' => '<a class="btn btn-sm btn-outline-secondary" href="' . ui_e(history_url('compare', ['zone' => (int)$zoneId] + $ctx)) . '">'
            . ui_e(hv_t('history_revisions_newest')) . '</a>']);
} elseif ($state === 'not_found') {
    echo ui_page_header(hv_t('history_compare_title'), ['actionsHtml' => hv_back_button($context)]);
    echo hv_not_available($context);
} else {
    echo ui_page_header(hv_t('history_compare_title'), ['actionsHtml' => hv_back_button($context)]);
    echo ui_notice('err', hv_t('history_error_title'), ['role' => 'alert', 'text' => hv_t('history_error_text')]);
}

AssetRegistry::enqueueScript('js/diff.js');
include __DIR__ . '/../templates/layout_footer.php';
