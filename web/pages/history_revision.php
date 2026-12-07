<?php
/**
 * Datei: pages/history_revision.php
 * Zweck: Revisionsansicht der History (H3d, docs/ui/H3D.md): Revisionsidentität, zugehörige Änderungsmenge,
 *        vollständiger historischer Zonensnapshot (Zonenfelder, Serverzuweisungen, Records), Diff zur Vorgängerrevision
 *        und Veröffentlichungen der Revision – ausschließlich über ZoneHistoryReadService::getRevision().
 *
 * - Parameter: zone, rev (positive Ganzzahlen), Rückkehrkontext h_*.
 * - Ein historischer Snapshot ist keine Live-Ansicht; „Head“ gilt zum Lesezeitpunkt. Ein nachgewiesener
 *   veröffentlichter Stand (P) wird nicht dargestellt (kein freigegebener Vertrag in H3d, Abgrenzung H3e).
 * - Nicht vorhanden, nicht berechtigt (fremde bzw. für zoneadmins gelöschte Zone) und ungültige Parameter: einheitlich
 *   404 mit demselben allgemeinen Text.
 */

define('IN_APP', true);
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../inc/web/history_view.php';

requireRole(HISTORY_ROLES);

$actor = actorFromSession();
$context = history_return_context($_GET);
$zoneId = history_positive_int($_GET['zone'] ?? null);
$revNo = history_positive_int($_GET['rev'] ?? null);
$state = 'ok';
$rev = null;

try {
    $svc = history_services($pdo, history_sealer());
    if ($zoneId === null || $revNo === null) {
        $state = 'not_found';
    } else {
        try {
            $rev = $svc['changes']->getRevision($actor, $zoneId, $revNo);
        } catch (InvalidArgumentException) {
            $rev = null;
        }
        if ($rev === null) {
            $state = 'not_found';
        }
    }
} catch (HistoryKeyUnavailable $e) {
    $state = 'unavailable';
    history_log_error('history_revision', $e);
} catch (Throwable $e) {
    $state = 'error';
    history_log_error('history_revision', $e);
}

http_response_code(match ($state) {
    'not_found' => 404,
    'unavailable' => 503,
    'error' => 500,
    default => 200,
});

AssetRegistry::enqueueStyle('css/history.css');
include __DIR__ . '/../templates/layout.php';

if ($state === 'ok') {
    $ctx = history_context_params($context);
    $cs = $rev['changeSet'];
    $actions = hv_back_button($context) . '<a class="btn btn-outline-secondary" href="' . ui_e(history_url('compare', ['zone' => $zoneId]
        + ($rev['predecessorRevisionNo'] !== null ? ['from' => (int)$rev['predecessorRevisionNo'], 'to' => $revNo] : []) + $ctx)) . '">'
        . ui_e(hv_t('history_compare_revisions')) . '</a>';
    echo ui_page_header(hv_tf('history_revision_title_of', (string)$rev['zoneName'], $revNo), ['actionsHtml' => $actions]);
    echo ui_notice('info', hv_t('history_snapshot_not_live_title'), ['text' => hv_t('history_snapshot_not_live_text')]);
    echo hv_time_basis(null);

    $extra = [];
    if (array_key_exists('changeSetId', $cs)) {
        $extra[] = [hv_t('history_change_set_id'), '<span class="dm-mono">' . (int)$cs['changeSetId'] . '</span>'];
    }
    echo ui_card_open(hv_t('history_revision_identity'));
    echo '<dl class="dm-hist-meta">'
        . '<dt>' . ui_e(hv_t('zone')) . '</dt><dd><span class="dm-mono">' . ui_e((string)$rev['zoneName']) . '</span>'
        . ($rev['zoneDeleted'] ? ' ' . ui_chip(hv_t('history_zone_deleted'), 'neutral') : '') . '</dd>'
        . '<dt>' . ui_e(hv_t('history_revision')) . '</dt><dd>' . ui_e(hv_tf('history_revision_no', $revNo)) . ' ' . ui_chip(hv_label('kind', $rev['kind']), 'neutral')
        . ($rev['isHead'] ? ' ' . ui_chip(hv_t('history_is_head'), 'accent') : '') . '</dd>'
        . '<dt>' . ui_e(hv_t('history_predecessor')) . '</dt><dd>' . ($rev['predecessorRevisionNo'] === null ? '<span class="dm-muted">–</span>'
            : '<a href="' . ui_e(history_url('revision', ['zone' => $zoneId, 'rev' => (int)$rev['predecessorRevisionNo']] + $ctx)) . '">'
            . ui_e(hv_tf('history_revision_no', (int)$rev['predecessorRevisionNo'])) . '</a>') . '</dd>'
        . '<dt>' . ui_e(hv_t('history_content_hash')) . '</dt><dd><code class="dm-hist-code">' . ui_e((string)$rev['contentHash']) . '</code></dd>'
        . '</dl>';
    echo '<h3 class="dm-hist-h3">' . ui_e(hv_t('history_change_set')) . '</h3>';
    echo hv_event_meta($cs, $extra);
    echo '<p><a class="btn btn-sm btn-outline-secondary" href="' . ui_e(history_url('event', ['type' => 'cs', 'ref' => (string)$cs['ref']] + $ctx)) . '">'
        . ui_e(hv_t('history_open_change_set')) . '</a></p>';
    echo ui_card_close();

    echo ui_card_open(hv_t('history_diff_to_predecessor'));
    echo '<p class="dm-hist-note">' . ui_e($rev['predecessorRevisionNo'] === null ? hv_t('history_diff_initial')
        : hv_tf('history_diff_against', (int)$rev['predecessorRevisionNo'])) . '</p>';
    echo hv_diff($rev['diff'], false);
    echo ui_card_close();

    echo ui_card_open(hv_t('history_snapshot'));
    echo hv_snapshot($rev['snapshot']);
    echo ui_card_close();

    echo ui_card_open(hv_t('history_publications'));
    echo hv_publications($rev['publications'] ?? [], $context);
    echo ui_card_close();
} elseif ($state === 'not_found') {
    echo ui_page_header(hv_t('history_revision_title'), ['actionsHtml' => hv_back_button($context)]);
    echo hv_not_available($context);
} else {
    echo ui_page_header(hv_t('history_revision_title'), ['actionsHtml' => hv_back_button($context)]);
    echo ui_notice('err', hv_t('history_error_title'), ['role' => 'alert', 'text' => hv_t('history_error_text')]);
}

AssetRegistry::enqueueScript('js/diff.js');
include __DIR__ . '/../templates/layout_footer.php';
