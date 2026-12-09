# UI-Golden-Basis (U0)

Versionierte Regressionsbasis für die UI-Modernisierung (Pakete U1–U6). Sie hält das Verhalten der Weboberfläche des
Stands `main` `1e37515` fest und weist bei jedem UI-PR nach, dass Web-Verträge und Berechtigungen unverändert bleiben.

## Was geprüft wird

| Bereich | Fälle | Vertrag (Abweichung = Fehler) | Nur informativ |
|---|---|---|---|
| Seiten (GET) je Rolle anonym, admin, zoneadmin | 23 Seiten × 3 Rollen | HTTP-Status, Weiterleitung, Sicherheitsheader, Logzeilen, PHP-Meldungen, **Seitenvertrag**: alle Formulare mit Methode, Ziel, Kodierung (`enctype`; ohne Attribut `application/x-www-form-urlencoded`) und Feldnamen/-typen sowie alle Linkziele (`href` in doppelten oder einfachen Anführungszeichen) | normalisierter Seiteninhalt (Prüfsumme, Zeilenzahl, Titel) |
| Actions | 40 Fälle für alle 20 Actions | Status, Weiterleitung, Header, Toasts, Logzeilen, **Datenbankzustand**, PHP-Meldungen, Fehlertext | – |
| Login/Logout | 7 Fälle | Status, Weiterleitung, Hinweistexte, Session-Benutzername, Folgeanfrage, Logzeilen, Datenbankzustand | – |
| DynDNS-API | 2 Fälle | Status, Antwort (`good`/`badauth`), Logzeilen, Datenbankzustand | – |

Der Seiteninhalt ändert sich mit der Modernisierung beabsichtigt und wird deshalb nur gemeldet. Formularziele,
Formularkodierung, Feldnamen, Linkziele, Zugriffsschutz und das Verhalten der Actions sind dagegen Vertrag: Abweichungen müssen je
Fall-ID in einer Ausnahmedatei freigegeben werden (siehe unten) und sind damit im PR dokumentiert.

**Formulare** werden wie von einem Browser **ohne JavaScript** abgesendet: Felder aus der ausgelieferten Seite
übernehmen (Checkbox/Radio nur angehakt, Select mit gewählter bzw. erster Option, deaktivierte Felder nicht) und nur
die im Fall genannten Werte setzen. Für Fälle ohne zugängliches Formular (fehlende Berechtigung, Löschknöpfe) werden
die Felder direkt mit dem CSRF-Token der Session gesendet. Ein Fall (`record/add_admin_txt`) bildet das Verhalten von
`record_add_form.js` nach; der Gegenfall `record/add_admin_txt_ohne_js` hält den Ist-Zustand ohne JavaScript fest.

## Testumgebung

- **System:** dedizierte Test-VM ns1 (192.168.53.122), als root. Getestet mit PHP 8.5.4 (php-cgi) und MariaDB 11.8.6.
- **Voraussetzungen:** `php`, `php-cgi`, `sudo`, `python3`, `openssl`, `git`, `mariadb` mit Root-Zugriff über den
  Unix-Socket, Lesezugriff auf GitHub, `127.0.0.2:443` und `127.0.0.3:443` frei, für Screenshots zusätzlich
  `127.0.0.1:18601–18603` frei.
- **Isolation:**
  - eigener Klon und `git archive` des zu prüfenden Commits nach `/tmp/dnsmgr-uig/app`;
  - Konfiguration aus `web/config/ui_config-sample.php`;
  - eigene Datenbanken `dnsmgr_uig_tpl`/`dnsmgr_uig_app` und eigener DB-Benutzer `uigweb`;
  - Log in eine Datei, Sprache `de`;
  - die installierte Anwendung unter `/usr/share/dnsmanager`, ihre Datenbank `dnsmanager` und `/etc/dnsmanager` werden nicht berührt.
- **Anpassungen nur in der Testkopie:** Die Update-Quelle (`CurlUpdateFeed`) zeigt auf eine lokale Datei. Agent-Aufrufe
  gehen an Platzhalter auf `127.0.0.2`/`127.0.0.3:443` (`agent_stub.py`, immer Erfolg), nie an echte Agenten.
- **Serverweite Sperre (F7):** Die Publish-/Topologie-Fälle belegen `dnsmanager_publish_all` jeweils nur kurz. `run.sh`
  bricht ab, wenn die Sperre beim Start belegt ist.
- **Testdaten:** `fixture.php` (Dokumentationsbereiche `.test`, `192.0.2.0/24`, `2001:db8::/32`). Passwörter werden je
  Lauf zufällig erzeugt und nur in `/tmp/dnsmgr-uig/creds.php` (0600) abgelegt; sie erscheinen in keinem Ergebnis.
- **Normalisierung:**
  - CSRF-Token, Zeitstempel und Session-Zeiten;
  - Passwort-Hashes, Tokens, SOA-Serials und die Fencing-Domäne (`system_status.fence_domain`, AS4b) nur als „wie Fixture“/„neu“;
  - Zeitstempelspalten entfallen;
  - Asset-Versionen (`?v=`) und Pfade der Testkopie.

  Zwei Läufe desselben Commits sind dadurch identisch.

## Reproduzierbarer Lauf

Harness immer aus einem festen Commit dieses Repositorys verwenden. Die Anwendung wird über ihren vollen SHA
angegeben:

```bash
git clone -q https://github.com/Twilight-Networks/dnsmanager.git /root/dnsmgr-uig-harness
git -C /root/dnsmgr-uig-harness checkout -q --detach <Harness-SHA>
cd /root/dnsmgr-uig-harness/tests/ui

# Basis erzeugen (Ergebnis unter /root/dnsmgr-uig-results/)
bash run.sh record <App-SHA>

# Gegen die versionierte Basis vergleichen (Exit 0 = keine Vertragsabweichung)
bash run.sh compare <App-SHA> baseline/golden-1e37515.json [ausnahmen.json]
```

`run.sh` räumt am Ende vollständig auf: Datenbanken, DB-Benutzer, Platzhalter, `/tmp/dnsmgr-uig`. Die Ergebnisdateien
bleiben unter `OUT_DIR` (Standard `/root/dnsmgr-uig-results`, 0700/0600).

**Ausnahmedatei für beabsichtigte Abweichungen** (je UI-PR, Fall-ID → Liste der freigegebenen Schlüssel):

```json
{ "page/admin/zones": ["contract"], "record/add_admin_txt_ohne_js": ["toasts", "log", "db"] }
```

Jede Ausnahme braucht im PR eine Fall-ID-genaue Begründung und die Freigabe im Review.

**Fencing-Domäne (AS4b):** Ab AS4b startet ein Publish nur mit gesetzter Fencing-Domäne. `UIG_FENCE_DOMAIN=<uuid>` setzt
sie in der Testkopie (`FENCE_DOMAIN` in der Testkonfiguration, `system_status.fence_domain` in der Vorlage); bei Ständen
vor AS4b ist der Eintrag ohne Wirkung. Ohne die Variable endet jeder Publish-Fall fail-closed (beabsichtigt).

## Screenshots

1. Auf ns1: `MAX_MINUTES=30 bash run.sh serve <App-SHA>`.
   - Startet die Testkopie je Rolle mit dem PHP-Entwicklungsserver ausschließlich auf `127.0.0.1`: admin 18601, zoneadmin 18602, anonym 18603.
   - Zusätzlich je Rolle ein Server **ohne JavaScript** (18611–18613): Der Router entfernt alle `<script>`-Elemente (`UIG_NOJS=1`), der Browser rendert die Seite wie mit abgeschaltetem JavaScript. Edge headless erzeugt mit abgeschaltetem JavaScript selbst keine Screenshots.
   - Die Sessions entstehen per regulärem Login. Der Router `serve_router.php` setzt die Session-ID serverseitig, weil das Session-Cookie `Secure` ist.
2. Auf dem Windows-Arbeitsplatz:

   ```bash
   powershell -File tests/ui/screenshots.ps1 -SshTarget root@192.168.53.122 -KeyFile $HOME/.ssh/claude_dnsmanager_test -OutDir docs/ui/screenshots/u0
   ```

   Das Skript nutzt einen SSH-Tunnel und Edge headless mit temporärem Profil. Es gibt keine Anmeldedaten im Browser.
   - `-ColorScheme dark`: Farbschema-Vorgabe des Browsers dunkel (Dateisuffix `-dark`);
   - `-NoJs`: Server ohne JavaScript (Suffix `-nojs`);
   - `-Only name1,name2`: nur ausgewählte Aufnahmen.

   Mobil-Aufnahmen entstehen mit 492 CSS-Pixeln Breite. Das ist die Mindestbreite von Edge headless; schmalere Fenster beschneiden nur das Bild. Die Breite liegt im selben Bootstrap-Bereich (xs, unter 576 px) wie ein 390-px-Telefon. Echte 375 px werden im Browser geprüft.
3. Beenden auf ns1 mit `touch /tmp/dnsmgr-uig/stop`; danach wird wie üblich aufgeräumt.

## Bausteinübersicht und DIFF-Prüfseite (U3)

Im Modus `serve` liefert der Router zusätzlich die Testseiten aus `tests/ui/showcase` unter `/dnsmanager-ui/__ui/` aus
(installiert nach `/tmp/dnsmgr-uig/ui`, nicht Teil der Anwendung, keine Schreibzugriffe):
- `__ui/showcase.php` (`?editor=1` öffnet den Editor-Rahmen): alle UI-Bausteine mit echtem Layout, Stil und Skript.
- `__ui/diff_cases.php`: DIFF-Logik PHP (`ui_diff`) gegen JavaScript (`diff.js`), Einklappen langer Werte; Ergebnis in
  `#dmDiffResults` (`data-pass`/`data-fail`).
- Aufnahmen über `screenshots.ps1 -Only u3-showcase,u3-showcase-editor,…` (Einträge `u3-*`).

## Record-Typ-Matrix (U4-Core)

`bash run.sh matrix <App-SHA>` misst die **tatsächlich gespeicherten** Ergebnisse der Record-Actions je Typ
(`tests/ui/records/`).
- **Fälle** (`matrix_cases.php`): Anlage und Bearbeitung aller Typen als Bedienschritte im bestehenden Formular, auf
  der Golden-Fixture plus `matrix_fixture.sql` (Records aller Typen, auch Altformen).
- **Ohne JS:** Felder des ausgelieferten Formulars, nur benannte Felder gesetzt (Browser-Semantik).
- **Mit JS:** POST-Daten, die die echten Formularskripte senden. Erfasst mit `capture.js` im Serve-Modus
  (`UIG_RECORDS_MATRIX=1 run.sh serve <SHA>`, Fälle unter `/__ui/cases.json`, Ablage über `/__ui/upload`):
  - `js_posts.json`: Formulare und Skripte von `main` (Basis);
  - `js_posts_u4core.json`: Formulare vom U4-Core-Stand, Skripte unverändert (Übergangskombination;
    `UIG_JS_POSTS=… run.sh matrix`).
- **Vergleich:** `php records/matrix_compare.php <basis.json> <ergebnis.json> records/matrix_deviations.json`.
  Jede Abweichung braucht eine Fall-ID, sonst Exit 1.
- **Zusätzlich im selben Lauf:** `unit.php` (TXT-Aufteilung, DKIM-Parameter, verlustfreier Bearbeitungs-Roundtrip aller
  Fixture-Records, BIND-Prüfung mit `named-checkzone`) und `dyndns_flag.php` (isDyndns gegen den DynDNS-Schutz,
  REPEATABLE READ und READ COMMITTED).

## Record-Verwaltung (U4-UI)

- **Matrix mit dem einheitlichen Editorformular:** `matrix_cases.php` bildet die Bedienschritte auf die benannten
  Felder ab (mit und ohne JavaScript dieselben Felder; Anlage ohne JavaScript über `&type=`). Der Formular-Parser in
  `lib.php` sendet wie ein Browser keine Felder aus `<fieldset disabled>`.
  - `js_posts_u4ui.json`: JS-Daten aus dem U4-UI-Formular und `record_editor.js`.
  - Vergleich gegen `main` (U4-Core): `UIG_JS_POSTS=…/js_posts_u4core.json run.sh matrix <main-SHA>` als Basis,
    Abweichungen in `records/matrix_deviations_u4ui.json` (U4U-A1 bis A3).
- **`u4ui.php`** (läuft in `run.sh matrix`, sobald die Anwendung `actions/record_preview.php` enthält):
  - Vorschau-Endpunkt: Methode, CSRF, Rollen, fremde Zonen und Records;
  - keine Schreibzugriffe;
  - Vorschau ↔ tatsächlich erzeugte Zonendatei für alle Matrixfälle, dazu ungültige Eingaben;
  - Roundtrip aller Records;
  - No-JS-Vorschau;
  - Zonenauswahl mit mehr als 500 Zonen.
  - Mit `UIG_BASE_SHA=<main-SHA>` zusätzlich der E3-Bytevergleich der Zonendateien (`u4ui_zonefiles.php`).
- **Golden:** `run.sh compare <SHA> baseline/golden-1e37515.json baseline/exceptions-u4ui.json`.
- **Aufnahmen:** `screenshots.ps1 -Only u4-records,…` (Einträge `u4-*`).

## Zonennamen ohne abschließenden Punkt (E158, Paket E128)

- **`zone_name_e158.php`** (läuft in `run.sh matrix`, sobald `validators.php` den Schlüssel `ERR_ZONE_NAME_TRAILING_DOT`
  enthält): V1 Neuanlage mit abschließendem Punkt abgelehnt ohne Änderung; V1b/V1c Reverse-Präfix (IPv4/IPv6) mit
  abschließendem Punkt über das Formular abgelehnt; V2 Großbuchstaben weiter zulässig; V3
  Altbestand mit Punkt (direkt in der Datenbank) in Liste und Formular erreichbar und ohne Namensänderung bearbeitbar;
  V4 Sprachschlüssel de/en/es; V5 Validator direkt (Neuanlage gegenüber Bearbeitung).
- **Golden:** neue Fall-ID `zone/add_admin_trailing_dot` (Neuanlage `punkt.u0.test.` ⇒ Fehlertoast, keine Änderung).
  Gegen eine Basis ohne E158, aufgezeichnet mit diesem Harness (dort wird die Zone angelegt):
  `run.sh compare <SHA> <basis.json> baseline/exceptions-e158.json` – die Abweichung in `db`, `location`, `log` und
  `toasts` dieses Falls ist beabsichtigt (E158) und je Fall-ID freigegeben.

## CSP Report-Only (U2)

`UIG_CSP_REPORT_ONLY=1 MAX_MINUTES=30 bash run.sh serve <App-SHA>` aktiviert `CSP_REPORT_ONLY` **ausschließlich in der
generierten Konfiguration der Testkopie** unter `/tmp/dnsmgr-uig`; die installierte Anwendung bleibt unberührt.
- Die Seiten senden dann `Content-Security-Policy-Report-Only` mit der Zielrichtlinie, und Verstoßberichte gehen an
  `csp_report.php` der Testkopie (Log `event=csp_violation`).
- Nur im Modus `serve` zulässig; Golden-Läufe (`record`/`compare`) laufen im Standardmodus (ab U6 `enforce`).
- Der Ratenstatus des Endpunkts liegt in `/tmp/dnsmgr-uig/csp-state` (0700, www-data; `CSP_REPORT_STATE_DIR` der
  Testkopie) und wird mit der Testkopie entfernt; andere Dateien im temporären Verzeichnis bleiben unberührt.
- Beim Beenden werden die CSP-Logzeilen nach `$OUT_DIR/csp-<SHA>-<Zeit>.log` gesichert und gezählt.

## CSP-Durchsetzung und 375-px-Prüfung (U6)

- **Modi:** `UIG_CSP_MODE=enforce|report-only|off bash run.sh serve <App-SHA>` setzt `CSP_MODE` nur in der Testkopie
  (ohne Angabe: Standard `enforce`). `report-only` legt zusätzlich den Ratenstatus an und sichert die CSP-Logzeilen.
- **`u6.php`** (über `run.sh matrix`): Zielrichtlinie unverändert; je Konfigurationsvariante (ohne Einstellung,
  `enforce`, `report-only`, `off`, nur `CSP_REPORT_ONLY`, Vorrang von `CSP_MODE`, ungültiger Wert) exakte Headerwerte
  für Seite, Login, Redirects, 403 und DynDNS-API; Report-Endpunkt nur bei `report-only`; Status und Weiterleitungen
  in allen Varianten gleich. Die Konfiguration der Testkopie wird danach wiederhergestellt.
- **Golden:** `run.sh compare <SHA> baseline/golden-1e37515.json baseline/exceptions-u6.json`. Der Schlüssel
  `headers+` gibt nur das Hinzukommen der unter `_headers_added` exakt genannten Headerzeile frei (U6-V1).
- **`layout375.ps1`** (Windows, gegen `run.sh serve`): Edge headless über das DevTools-Protokoll mit Gerätemetrik
  375 × 812. Je Seite: kein seitliches Scrollen, keine überstehenden Elemente außerhalb eines Scroll-Containers,
  Treffertest aller Bedienelemente und der clientseitig geöffneten Bestätigungen (ohne Klick), CSP-Verstöße.
  `-NoJs` nutzt die Ports 1861x, `-ColorScheme dark`, `-Shots all|name,…` mit `-OutDir` speichert Aufnahmen.

## H3d – globale History-Oberfläche

Einzelheiten und Testfallmatrix: [`docs/ui/H3D.md`](../../docs/ui/H3D.md).

- **`run.sh h3d <SHA>`** (mit `UIG_FENCE_DOMAIN`; optional `H3D_BASE=<Basis-SHA>` für den Umfangsnachweis HG04,
  `UIG_H3D_MUTATIONS=1` für die Mutationsproben): `h3d.php` unter RR und RC (Sitzungsisolation der Testkopie über eine
  nur dort wirksame Anpassung von `AppBootstrap::createPdo()`); Testdaten über die echten Schreibpfade
  (`h3d_scenario.php`, Ersatz-Agent ohne Netzwerk), gesichert in `dnsmgr_uig_h3s` und je Gruppe wiederhergestellt.
  `H3D_ONLY=A,B,…` beschränkt. Zählung der Anweisungen je Request (HH01–HH03) mit `h3d_count.php` (nur per
  `auto_prepend_file` in einzelnen Mess-Requests der Testkopie).
- **`h3d_mutations.php`**: MU01–MU16 verändern je eine Stelle der Testkopie, erwarten einen fehlschlagenden Fall und
  stellen die Datei byte-gleich wieder her.
- **Screenshots und Browserprüfung:** `UIG_H3D_DATA=1 run.sh serve <SHA>` (Testkopie mit History-Testdaten), danach
  `powershell -File tests/ui/h3d_browser.ps1 -SshTarget root@192.168.53.122 -KeyFile … -Result … -Width 1440|768|375
  [-ColorScheme dark] [-NoJs] [-OutDir docs/ui/screenshots/h3d -Shots all]` (CDP: Aufklappen, Nachladen, Fehlerzustand,
  Tastatur, Zeitraumfelder, Layout, CSP-Verstöße).
- **Golden:** `run.sh compare <SHA> <basis.json> baseline/exceptions-h3d.json` (nur Feld `contract` der Seiten im Layout
  für admin und zoneadmin) und `php contract_diff.php <basis.json> <ergebnis.json>`: Formulare unverändert, nur das
  Linkziel `pages/history.php` hinzugekommen, nichts entfernt.

## H3e – zonenbezogene History und Synchronisationsstatus

Einzelheiten und Testfallmatrix: [`docs/ui/H3E.md`](../../docs/ui/H3E.md).

- **`run.sh h3e <SHA>`** (mit `UIG_FENCE_DOMAIN`; optional `H3E_BASE=<Basis-SHA>` für den Umfangsnachweis EG06/EG07,
  `UIG_H3E_MUTATIONS=1` für die Mutationsproben ME01–ME09): `h3e.php` unter RR und RC. Testdaten aus `h3d_scenario.php`
  und `h3e_scenario.php` (Ersatz-Agent mit AS5-Antworten observe/enforce/legacy, Monitoring-Beobachtungen über
  `ServerVerificationStore::recordMonitoring()`), gesichert in `dnsmgr_uig_h3e` und je Gruppe wiederhergestellt;
  `H3E_ONLY=A,B,…` beschränkt. Zählung der Anweisungen über `h3d_count.php` (zusätzlich `ZoneSyncReadService`).
- **Browser:** `UIG_H3E_DATA=1 run.sh serve <SHA>`, danach `powershell -File tests/ui/h3e_browser.ps1 -SshTarget … -KeyFile …
  -Result … -Width 1440|768|375 [-ColorScheme dark] [-NoJs] [-OutDir docs/ui/screenshots/h3e -Shots all|name,…]`.
- **Golden:** `run.sh compare <SHA> <basis.json> baseline/exceptions-h3e.json` und
  `php contract_diff.php <basis.json> <ergebnis.json> h3e` (nur Linkpaare History/Synchronisation je berechtigter Zone
  auf Zonen- und Record-Seiten).

## Rollenmatrix

```bash
php matrix.php /root/dnsmgr-uig-results/<ergebnis>.json
```

Die Ausgabe ist die Grundlage von `docs/UI_ROLE_MATRIX.md`.

## Grenzen

- Kein JavaScript: Modals, Offcanvas, clientseitige Prüfungen und dynamische Felder werden nicht ausgeführt. Geprüft
  wird bewusst der serverseitige Rückfall (Vorgabe der UI-Modernisierung). JS-Verhalten wird bei Bedarf wie im
  TXT-Fall ausdrücklich nachgebildet.
- Optik, Layout, Barrierefreiheit und CSP-Verstöße sind nicht Teil dieser Basis. Dafür dienen die Screenshots, die
  Sichtprüfung durch Thomas und die Prüfungen der jeweiligen Pakete (ab U2 CSP Report-Only).
- Keine Nebenläufigkeits- oder Lasttests.
