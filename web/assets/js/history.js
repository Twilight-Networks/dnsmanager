/**
 * Datei: assets/js/history.js
 * Zweck: Progressive Enhancement der globalen History (H3d, docs/ui/H3D.md).
 *
 * - Ereigniszeilen (details[data-dm-hist-src]): Beim Öffnen wird der Detailbereich als serverseitig gerendertes
 *   HTML-Fragment geladen (pages/history_event.php?…&fragment=1). Jede Zeile ist unabhängig; mehrere Zeilen können
 *   offen sein (kein Accordion). Beim Schließen wird der Inhalt verworfen; erneutes Öffnen lädt neu (erneute
 *   Autorisierung, keine Zwischenspeicherung).
 * - Das Fragment wird mit DOMParser (inert, keine Skriptausführung) gelesen und als Knoten übernommen; Inhalte sind
 *   serverseitig kodiert. Kein innerHTML, kein eval (CSP, U2). Fehlt die Fragmentkennung (z. B. Anmeldeseite nach
 *   abgelaufener Sitzung), erscheint ein Hinweis zum Neuladen.
 * - Zeitraum: Beginn/Ende nur beim benutzerdefinierten Zeitraum sichtbar und aktiv (ohne JavaScript immer sichtbar;
 *   der Server übernimmt sie dann nur bei „benutzerdefiniert“).
 * - Ohne JavaScript bleibt alles über normale Links und Formulare bedienbar.
 */
(function () {
    'use strict';

    // Sprachtexte aus dem seitenbezogenen JSON-Block (inc/js_lang_keys.php); keine fest eingebauten Texte
    function t(key) {
        return typeof lang === 'function' ? lang(key) : key;
    }

    function message(body, text, isError) {
        const p = document.createElement('p');
        p.className = isError ? 'dm-hist-load-error' : 'dm-hist-loading';
        p.setAttribute('role', isError ? 'alert' : 'status');
        p.textContent = text;
        body.replaceChildren(p);
    }

    function enhanceRow(details) {
        const body = details.querySelector('[data-dm-hist-body]');
        const src = details.getAttribute('data-dm-hist-src');
        if (!body || !src) {
            return;
        }
        // Platzhalter ohne JavaScript (Link zur Ereignisansicht) für das Schließen aufbewahren
        const placeholder = Array.from(body.childNodes).map(function (n) { return n.cloneNode(true); });
        let seq = 0;

        details.addEventListener('toggle', function () {
            seq++;
            const mine = seq;
            if (!details.open) {
                body.removeAttribute('aria-busy');
                body.replaceChildren.apply(body, placeholder.map(function (n) { return n.cloneNode(true); }));
                return;
            }
            body.setAttribute('aria-busy', 'true');
            message(body, t('history_js_loading'), false);
            fetch(src, {credentials: 'same-origin', cache: 'no-store', headers: {'Accept': 'text/html'}})
                .then(function (resp) {
                    return resp.text().then(function (text) {
                        return {status: resp.status, text: text};
                    });
                })
                .then(function (res) {
                    if (mine !== seq || !details.open) {
                        return;
                    }
                    body.removeAttribute('aria-busy');
                    const doc = new DOMParser().parseFromString(res.text, 'text/html');
                    const frag = doc.querySelector('[data-dm-hist-fragment]');
                    if (!frag) {
                        message(body, t('history_js_session'), true);
                        return;
                    }
                    if (res.status !== 200) {
                        message(body, res.status === 404 ? t('history_js_not_available') : t('history_js_failed'), true);
                        return;
                    }
                    const node = document.importNode(frag, true);
                    body.replaceChildren(node);
                    if (typeof DmDiff !== 'undefined') {
                        DmDiff.enhanceAll(node);
                    }
                })
                .catch(function () {
                    if (mine !== seq || !details.open) {
                        return;
                    }
                    body.removeAttribute('aria-busy');
                    message(body, t('history_js_failed'), true);
                });
        });
    }

    function enhanceRange(select) {
        const form = select.form;
        const custom = form ? form.querySelector('[data-dm-hist-custom]') : null;
        if (!custom) {
            return;
        }
        const update = function () {
            const on = select.value === 'custom';
            custom.hidden = !on;
            custom.disabled = !on;
        };
        select.addEventListener('change', update);
        update();
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('details[data-dm-hist-src]').forEach(enhanceRow);
        document.querySelectorAll('select[data-dm-hist-range]').forEach(enhanceRange);
    });
})();
