<?php
/**
 * Datei: pages/zone_sync.php
 * Zweck: Synchronisationsdetails einer Zone (H3e, docs/ui/H3E.md): fachlicher Zustand, öffentlicher Grund, Lesezeitpunkt
 *        und Zeitbasis, nachgewiesener veröffentlichter Stand P mit Link zum Publish-Lauf, Zielserver, Rückstände und die
 *        freigegebenen Admin-Diagnosefelder – ausschließlich über ZoneSyncReadService::getZoneSync().
 *
 * - Parameter: zone (positive Ganzzahl).
 * - Aktueller Head: getrennt über den vorhandenen autorisierten History-Lesepfad ZoneHistoryReadService::
 *   listZoneRevisions() (eigene Lesesicht) und ausdrücklich als solcher gekennzeichnet; keine Ableitung aus P und kein
 *   Vergleich von Head und P in der UI.
 * - Zugang: admin und zoneadmin (requireRole); die Berechtigung prüft der Core-Lesepfad. Nicht vorhanden, nicht
 *   berechtigt (fremde bzw. für zoneadmins gelöschte Zone) und ungültige Parameter: einheitlich 404 mit demselben
 *   allgemeinen Text.
 * - Rein lesend; der versiegelte Laufverweis nutzt den History-Sitzungsschlüssel aus H3d (E186).
 */

define('IN_APP', true);
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../inc/web/zone_sync_view.php';

requireRole(HISTORY_ROLES);

$actor = actorFromSession();
$isAdmin = $actor->isAdmin();
$zoneId = history_positive_int($_GET['zone'] ?? null);
$state = 'ok';
$sync = null;
$head = null;
$headRead = false;

try {
    $sealer = history_sealer();
    if ($zoneId === null) {
        $state = 'not_found';
    } else {
        try {
            $sync = zone_sync_service($pdo, $sealer)->getZoneSync($actor, $zoneId);
        } catch (InvalidArgumentException) {
            $sync = null;
        }
        if ($sync === null) {
            $state = 'not_found';
        } elseif (($sync['deleted'] ?? false) !== true) {
            // Aktueller Head über den History-Lesepfad (getrennte Lesesicht); ein Lesefehler lässt die Sync-Ansicht bestehen
            try {
                $list = history_services($pdo, $sealer)['changes']->listZoneRevisions($actor, $zoneId, null, 1);
                $headRead = true;
                $first = $list['items'][0] ?? null;
                $head = is_array($first) && ($first['isHead'] ?? false) === true ? $first : null;
            } catch (Throwable $e) {
                history_log_error('zone_sync_head', $e);
            }
        }
    }
} catch (HistoryKeyUnavailable $e) {
    $state = 'unavailable';
    history_log_error('zone_sync', $e);
} catch (Throwable $e) {
    $state = 'error';
    history_log_error('zone_sync', $e);
}

http_response_code(match ($state) {
    'not_found' => 404,
    'unavailable' => 503,
    'error' => 500,
    default => 200,
});

AssetRegistry::enqueueStyle('css/history.css');
include __DIR__ . '/../templates/layout.php';

$backButton = '<a class="btn btn-outline-secondary" href="pages/zones.php">' . ui_icon('arrow-left') . ' ' . ui_e(hv_t('history_sync_back_to_zones')) . '</a>';

if ($state === 'ok') {
    $deleted = ($sync['deleted'] ?? false) === true;
    $actions = $backButton . ' ' . zone_history_buttons($zoneId, false);
    if (!$deleted) {
        $actions .= ' <a class="btn btn-outline-secondary" href="pages/records.php?zone_id=' . $zoneId . '">' . ui_e(hv_t('records')) . '</a>';
    }
    echo ui_page_header(hv_tf('history_sync_title_of', (string)$sync['zoneName']), ['actionsHtml' => $actions]);
    echo ui_notice('info', hv_t('history_sync_intro_title'), ['text' => hv_t('history_sync_intro_text')]);
    echo hv_time_basis(is_array($sync['timeBasis'] ?? null) ? $sync['timeBasis'] : null);
    echo zone_sync_zone_card($sync, $isAdmin);
    if ($deleted) {
        echo ui_notice('info', hv_t('history_sync_deleted_title'), ['text' => hv_t('history_sync_deleted_text')]);
    } else {
        echo zone_sync_states_card($sync, $head, $headRead, $isAdmin);
        echo zone_sync_targets_card(is_array($sync['targets'] ?? null) ? $sync['targets'] : [], $isAdmin);
        echo zone_sync_residues_card(is_array($sync['residues'] ?? null) ? $sync['residues'] : []);
    }
} elseif ($state === 'not_found') {
    echo ui_page_header(hv_t('history_sync_title'), ['actionsHtml' => $backButton]);
    echo ui_card_open('') . ui_empty_state(hv_t('history_not_available_title'), [
        'icon' => 'inbox', 'text' => hv_t('history_not_available_text'), 'actionHtml' => $backButton,
    ]) . ui_card_close();
} else {
    echo ui_page_header(hv_t('history_sync_title'), ['actionsHtml' => $backButton]);
    echo ui_notice('err', hv_t('history_error_title'), ['role' => 'alert', 'text' => hv_t('history_error_text')]);
}

include __DIR__ . '/../templates/layout_footer.php';
