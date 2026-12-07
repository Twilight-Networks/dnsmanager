<?php
/**
 * Datei: pages/history_event.php
 * Zweck: Details eines History-Ereignisses (H3d, docs/ui/H3D.md): Änderungsmenge (getChangeSet) oder Publish-Lauf
 *        (getPublishRun) über die versiegelte Referenz der Ereignisliste.
 *
 * - Parameter: type = cs | run, ref (versiegelt, sitzungsgebunden), optional fragment=1 (nur der Detailbereich ohne
 *   Layout für das Nachladen in der aufgeklappten Zeile, history.js), Rückkehrkontext h_*.
 * - Zugang: admin und zoneadmin (requireRole); jede Anfrage liest erneut über den autorisierten Core-Lesepfad.
 * - Nicht vorhanden, nicht berechtigt, ungültige oder fremde Referenz und ungültiger Typ: einheitlich 404 mit demselben
 *   allgemeinen Text (Seite bzw. Fragment), ohne Objektangaben.
 */

define('IN_APP', true);
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../inc/web/history_view.php';

requireRole(HISTORY_ROLES);

$actor = actorFromSession();
$fragment = ($_GET['fragment'] ?? null) === '1';
$context = history_return_context($_GET);
$p = history_params($_GET, ['type', 'ref']);
$type = $p['type'] ?? '';
$ref = $p['ref'] ?? '';
$state = 'ok';
$data = null;

try {
    $svc = history_services($pdo, history_sealer());
    if ($p === null || $ref === '' || !in_array($type, ['cs', 'run'], true)) {
        $state = 'not_found';
    } else {
        $data = $type === 'cs' ? $svc['changes']->getChangeSet($actor, $ref) : $svc['publish']->getPublishRun($actor, $ref);
        if ($data === null) {
            $state = 'not_found';
        }
    }
} catch (HistoryKeyUnavailable $e) {
    $state = 'unavailable';
    history_log_error('history_event', $e);
} catch (Throwable $e) {
    $state = 'error';
    history_log_error('history_event', $e);
}

http_response_code(match ($state) {
    'not_found' => 404,
    'unavailable' => 503,
    'error' => 500,
    default => 200,
});

if ($fragment) {
    // Fragment ohne Layout; Sicherheits-, No-Cache- und CSP-Header setzen common.php und die Session (nocache)
    echo '<div class="dm-hist-fragment" data-dm-hist-fragment data-dm-hist-state="' . ($state === 'ok' ? 'ok' : 'error') . '">';
    if ($state === 'ok') {
        echo $type === 'cs' ? hv_change_set_detail($data, $context, true) : hv_run_detail($data, $context, true);
    } elseif ($state === 'not_found') {
        echo '<p class="dm-hist-load-error" role="alert">' . ui_e(hv_t('history_not_available_text')) . '</p>';
    } else {
        echo '<p class="dm-hist-load-error" role="alert">' . ui_e(hv_t('history_error_text')) . '</p>';
    }
    echo '</div>';
    exit;
}

AssetRegistry::enqueueStyle('css/history.css');
include __DIR__ . '/../templates/layout.php';

if ($state === 'ok') {
    $title = $type === 'cs' ? hv_t('history_event_change_set') : hv_t('history_event_publish_run');
    echo ui_page_header($title, ['subtitle' => hv_time_text((string)$data['occurredAt']), 'actionsHtml' => hv_back_button($context)]);
    echo hv_time_basis($data['timeBasis'] ?? null);
    echo ui_card_open(hv_t('history_event_details'));
    echo $type === 'cs' ? hv_change_set_detail($data, $context, false) : hv_run_detail($data, $context, false);
    echo ui_card_close();
} elseif ($state === 'not_found') {
    echo ui_page_header(hv_t('history_event_title'), ['actionsHtml' => hv_back_button($context)]);
    echo hv_not_available($context);
} else {
    echo ui_page_header(hv_t('history_event_title'), ['actionsHtml' => hv_back_button($context)]);
    echo ui_notice('err', hv_t('history_error_title'), ['role' => 'alert', 'text' => hv_t('history_error_text')]);
}

AssetRegistry::enqueueScript('js/diff.js');
include __DIR__ . '/../templates/layout_footer.php';
