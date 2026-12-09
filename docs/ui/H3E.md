# H3e – Zonenbezogene History-Integration und Synchronisationsstatus

Stand: 08.12.2026. Arbeitspaket H3e (Auftrag vom 08.12.2026), Ausgangsbasis `main` `c745c56` (Tree `fd32851`).
Grundlagen: [`docs/ARCHITECTURE_HISTORY.md`](../ARCHITECTURE_HISTORY.md) Abschnitte 5n–5p (H3a–H3c2),
[`docs/ui/H3D.md`](H3D.md), [`docs/UI_GUIDELINES.md`](../UI_GUIDELINES.md), [`docs/UI_ROLE_MATRIX.md`](../UI_ROLE_MATRIX.md).
H3e ist ein rein lesendes UI- und Web-Adapter-Paket: keine Änderung an Core, Schema, Agent, Fencing, Schreibpfaden oder
den 134 normativen Sync-Vektoren.

## 1. Umfang und Abgrenzung

Enthalten:

- History-Einstiege aus der Zonenliste (Forward und Reverse) und der Record-Ansicht in die zentrale History aus H3d mit
  vorausgewähltem Zonenfilter (`pages/history.php?zone=<id>`).
- Spalte „Synchronisation“ in der Zonenliste mit dem fachlichen Zustand aus der gebündelten Übersicht.
- Synchronisationsdetails einer Zone (`pages/zone_sync.php?zone=<id>`).

Nicht enthalten: keine zweite History-Liste und keine Record-History. Ebenfalls nicht enthalten sind Discard,
Gruppen-Discard, Restore, Retention, Einzelzonen-Publish sowie Änderungen an Agent, Fencing, Schema oder Schreibpfaden.
Auch Deployment und Versionsanhebung gehören nicht dazu.

## 2. Endpunkte, Dateien und Lesedienste

| Datei | Aufgabe |
|---|---|
| `web/inc/web/zone_sync_view.php` (neu) | Web-Adapter und Darstellung: `zone_sync_service()`, `zone_sync_detail()`, `zone_sync_overview_map()`, Kennzeichen, Karten, Admin-Diagnose über feste Feldkataloge `ZONE_SYNC_DIAG_*`; einziger Ort außerhalb des Core mit den Sync-Lesepfaden (Abschnitt 5a) |
| `web/pages/zone_sync.php` (neu) | Synchronisationsdetails; `requireRole(HISTORY_ROLES)` |
| `web/pages/zones.php` | Spalte „Synchronisation“ mit Zustand (Link auf die Details) und darunter dem History-Einstieg der Zone |
| `web/pages/records.php` | Kopfaktionen „History“ und „Synchronisation“ der Zone |
| `web/templates/layout.php` | Navigation „Zonen“ aktiv, Pfad „Zonen / Synchronisation“ |
| `web/lang/de.php`, `en.php`, `es.php` | Schlüssel `history_sync_*`, `history_zone_open` |
| `web/assets/css/components.css`, `history.css` | Stile der Sync-Spalte und der Zieltabelle (nur Variablen `--dm-*`) |

Verwendete öffentliche Lesepfade (keine neue Core-Schnittstelle):

| Zweck | Dienst | Aufrufe je Request |
|---|---|---|
| Zonenliste | `ZoneSyncReadService::listZoneSyncOverview()` | genau einer, Zuordnung nach Zonen-ID; nie `getZoneSync()` je Zeile |
| Synchronisationsdetails | `ZoneSyncReadService::getZoneSync()` | einer |
| aktueller Head in den Details | `ZoneHistoryReadService::listZoneRevisions(actor, zone, null, 1)` (H3b), nur das Element mit `isHead` | einer, eigene Lesesicht |
| Publish-Lauf von P | `pages/history_event.php?type=run&ref=<runRef>` (H3d, `PublishHistoryReadService::getPublishRun()`) | Link |

Der versiegelte Laufverweis `runRef` und alle Dienste nutzen den History-Sitzungsschlüssel aus H3d (`history_sealer()`,
E186). Es gibt keine zweite Schlüsselverwaltung.

## 3. Rollen- und Darstellungsvertrag

| Endpunkt | anonym | admin | zoneadmin |
|---|---|---|---|
| `pages/zone_sync.php?zone=<id>` | 302 → Anmeldung | 200; gelöschte Zone 200 mit Zustand „Gelöscht“ ohne Ziele | 200 nur für zugewiesene, bestehende Zonen |
| ungültige, fremde, gelöschte (zoneadmin) oder nicht vorhandene Zone | 302 → Anmeldung | 404, einheitlicher Text | 404, einheitlicher Text |
| Sitzungsschlüssel ungültig oder Kryptografie fehlt | – | 503 (fail-closed) | 503 |
| `pages/zones.php`, Spalte „Synchronisation“ | – | alle Zonen | zugewiesene Zonen |

Darstellung je Rolle:

- **Ausgegebene Felder:** nur die Felder der Projektion aus `SyncViewPolicy`.
- **zoneadmin:** keine Admin-Diagnose, keine internen Gründe, keine Regeln und keine globalen IDs (Lauf, Versuch, Wasserstand).
- **admin:** zusätzlich die freigegebenen Diagnosefelder aus Abschnitt 5p, ausschließlich über feste Kataloge:
  - Zone: `rule`, `reasonInternal`.
  - P: `attemptId`, `runId`, `revisionBasis`, `renderHash`, `fileHash`.
  - Ziel: `rule`, `reasonInternal`, `evidenceAttemptId`, `lastState`, `lastMethod`, `observationOrderKey`, `observationOrderBasis`, `fenceWouldReject`.
- **Unbekannte Codes:** erscheinen als neutraler Text „unbekannter Wert“, nie roh und nie positiv.
- **Escaping:** alle dynamischen Werte werden mit `ui_e()` kodiert.

Fachlicher Inhalt der Details:

- **Zustand der Zone:**
  - Zustand und öffentlicher Grund.
  - Abfragezeitpunkt und Zeitbasis (E185).
  - Operative Kennzeichen `changed` und `bindDirty` als gespeicherte Werte, ausdrücklich als nicht bestimmend gekennzeichnet.
- **Stände der Zone:**
  - Aktueller Head: Revision und Hash aus dem History-Lesepfad, gekennzeichnet als eigene Abfrage.
  - Nachgewiesener veröffentlichter Stand P: Revision nur, wenn der P-Vertrag eine enthält, gekennzeichnet als „historischer Revisionsstand“.
  - Zu P außerdem Inhalts-Hash, SOA-Serial, Beobachtungszeitpunkt und Link zum Publish-Lauf.
  - Hinweis, dass P nicht der Head sein muss und keine Freigabe zum Verwerfen ist.
  - Fehlt P, erscheint „Kein nachgewiesener veröffentlichter Stand“ mit dem Hinweis, dass das nicht „nie veröffentlicht“ bedeutet.
- **Zielserver:**
  - Zustand, öffentlicher Grund und Beobachtungszeitpunkt.
  - Kein Alter und keine Aussage über die Aktualität.
- **Rückstände:**
  - Art nach Core, mit Bedeutung.
  - `residue_inactive_unobserved` als „Möglicher Rückstand“: Der deaktivierte Server war Ziel eines
    Veröffentlichungsversuchs, das Vorhandensein der Zone ist nicht nachgewiesen (keine behauptete Verteilung).
  - `residue_inactive_server`: Es liegt eine Beobachtung vor, die die Abwesenheit der Zone nicht bestätigt (keine
    behauptete Anwesenheit, der Beobachtungszustand kann auch unbekannt sein).

Zustände unterscheiden sich durch Text und je eigenes Symbol, nicht nur durch Farbe:

- **Zone:**
  - `synced` Synchron
  - `pending_clean` Änderungen ausstehend
  - `partial` Teilweise
  - `unknown` Unbekannt
  - `unverified` Nicht bestätigt
  - `deleted` Gelöscht
- **Ziele:**
  - `in_sync` Synchron
  - `content_equal` Inhalt gleich, Serial abweichend
  - `behind` Älterer Stand
  - `differs` Abweichend
  - `unknown` Unbekannt
  - `never_confirmed` Nie bestätigt

Die UI berechnet nichts selbst: keine Synchronisations-, Serial-, Verifikations- oder Fencing-Regeln, kein Vergleich von
Head und P, keine P-Ermittlung und keine Discard-Voraussetzungen.

## 4. Implementierungsentscheidungen

| # | Entscheidung | Begründung |
|---|---|---|
| D1 | Eigene Detailseite `pages/zone_sync.php` statt eines Abschnitts in der Record-Ansicht | Record-Ansicht bleibt unverändert bis auf die Kopfaktionen; einheitliches 404 wie H3d |
| D2 | Spalte „Synchronisation“ zwischen „Status“ und „Einträge“; der History-Einstieg steht als beschrifteter Link unter dem Zustand statt in der Aktionsspalte | Bei 1440 px war die Tabelle mit einer weiteren Aktionsschaltfläche 140 px breiter als die Karte (Löschen nur über seitliches Scrollen); so bleibt die Aktionsspalte unverändert und die Liste ohne seitliches Scrollen (Browserprüfung, Basis ebenfalls 0 px) |
| D3 | Bezeichnung von `pending_clean`: „Änderungen ausstehend“ (en „Changes pending“, es „Cambios pendientes“) | kürzer als „Veröffentlichung ausstehend“ (Spaltenbreite D2), fachlich gleichbedeutend; öffentlicher Grund weiterhin „Änderungen noch nicht veröffentlicht“ |
| D4 | Head in den Details über `listZoneRevisions(…, 1)` | einziger vorhandener autorisierter Lesepfad mit Head-Kennzeichen; getrennte Lesesicht, deshalb ausdrücklich gekennzeichnet und nicht mit P verglichen |
| D5 | Zonenliste bleibt nutzbar, wenn die Übersicht fehlschlägt (Schlüssel, Lesefehler, `null`): je Zone „nicht verfügbar“ und ein Hinweis | bestehender Vertrag der Zonenliste (Status 200, Formulare, Aktionen) unverändert; nie ein positiver Zustand ohne Projektion |
| D6 | Operative Kennzeichen als gespeicherte Werte: 0 nein, 1 ja, sonst „Kennzeichen n“ | keine Deutung; Hinweis, dass sie den Zustand nicht bestimmen |
| D7 | Beobachtungsbasis `monitoring_watermark` mit Klartext „kein Publish-Lauf dieser Zone“ | Vertrag 5p: Wasserstand ist kein zonenbezogener Lauf |
| D8 | Gelöschte Zone (nur admin): Zustand, Löschzeitpunkt, Hinweis auf die History; keine Ziele, kein Link auf Einträge | Projektion Z0 enthält keine Ziele |

## 5. Testfallmatrix (`tests/ui/h3e.php`, RR und RC)

Testdaten: `h3d_scenario.php` und `h3e_scenario.php` über die echten Schreibpfade. Der Ersatz-Agent liefert AS5-Antworten in den Modi
observe, enforce und legacy; Monitoring-Beobachtungen entstehen über `ServerVerificationStore::recordMonitoring()`.

| Zone | Ablauf | Zustand (Core) |
|---|---|---|
| Reverse-Zone | observe und Monitoring | `synced` (Z9), mit P |
| u0.test | observe und Monitoring, danach Record-Änderung | `pending_clean` (Z10), P = Revision vor dem Head |
| h3e-teil | Server 2 enforce mit fremder Datei | `partial` (Z7) |
| h3e-neu | nie veröffentlicht | `unverified` (Z4) |
| h3e-legacy, other.u0.test | operativ veröffentlicht, Kennzeichen 0, aber legacy | `unknown` (Z6), kein P |
| gelöschte Zone | – | admin Z0 |

Erwartungen: Core-Ausgabe im selben Prozess als Orakel, nicht die Implementierung der Oberfläche.

| Gruppe | Fälle |
|---|---|
| A Einstiege | EA01 je Zone ein History-Einstieg (Forward, Reverse); EA02 je Zone ein Link auf die Details; EA03 zoneadmin nur eigene Zone; EA04 Record-Ansicht Forward, Reverse, zoneadmin; EA05 Zonenfilter vorausgewählt; EA06 Navigation und Pfad; EA07 Rückwege |
| B Berechtigung | EB01 anonym; EB02 fremde, gelöschte, nicht vorhandene Zone und ungültige Parameter einheitlich 404; EB03 keine fremden Namen; EB04 gelöschte Zone admin; EB05 Entzug; EB06 deaktiviertes Konto, Rollenänderung, falsche Sitzungsrolle; EB07 zoneadmin ohne Diagnose, interne Gründe, Regeln, IDs, Render-/Datei-Hash; EB08 admin-Diagnose vorhanden |
| C Darstellung | EC01 Zonenliste = Übersicht (admin, zoneadmin); EC02 alle öffentlichen Zonenzustände mit echten Nachweisen; EC03 Details je Zone (Zustand, Grund, Ziele, Head, P, Laufverweis öffnet den Lauf); EC04 P ≠ Head gekennzeichnet; EC05 zoneadmin und Laufverweis; EC06/EC07 Übersicht nicht verfügbar ⇒ „nicht verfügbar“, nie positiv; EC08 Details ohne Schlüssel 503; EC09 operativ erfolgreicher legacy-Publish mit Kennzeichen 0 bleibt `unknown` ohne P |
| S Sitzungsschlüssel | ES01 ein Schlüssel für Zonenliste, Details und History; ES02 Laufverweis nur in der eigenen Sitzung; ES03 Schlüssel nicht im HTML |
| R Darstellung ohne DB | ER01 alle Zustände, Gründe, Rückstandsarten, Basen in de/en/es; ER02 je Zustand eigenes Symbol; ER03 unbekannter Wert und fehlende Projektion neutral; ER04 Escaping; ER05 Diagnose nur über Kataloge, zoneadmin ohne; ER06 Kataloge = Vertrag 5p; ER07 P ohne Revisionsnummer, Kennzeichen, Wasserstand, möglicher Rückstand, `content_equal`; ER08 kein P ⇒ keine erfundene Veröffentlichung; ER09 Kennzeichen |
| G statisch | EG01 keine Zustandsableitung, kein SQL, keine Schreibpfade; EG02 ein Übersichtsaufruf, kein `getZoneSync()` in der Liste; EG03 Rollenprüfung zuerst, nur `history_sealer()`; EG04 Sprachschlüssel; EG05 keine externen URLs, keine Inline-Skripte/-Stile; EG06 Umfang gegen die Basis (`H3E_BASE`, mit der Ausnahme aus Abschnitt 5a); EG07 Vektoren unverändert |
| H Performance | EH01 genau ein `listZoneSyncOverview()`, gleiche Anweisungszahl bei 1/50 (zoneadmin) und 6/55 Zonen (admin); EH02 Zonenliste gesamt unabhängig von der Zonenzahl (kein N+1); EH03 Details nur `getZoneSync()` und `listZoneRevisions()`; EH04–EH06 keine Schreibanweisungen, Sperren, Tabellenänderungen oder Agent-Aufrufe; EH07 keine PHP-Meldungen |

Mutationsproben `tests/ui/h3e_mutations.php` (ME01–ME09, je eine Stelle der Testkopie, byte-gleich zurückgesetzt):

| Probe | Mutation | erwartete Erkennung |
|---|---|---|
| ME01 | Rollenprüfung entfernt | EG03 |
| ME02 | privilegierter Akteur | EB02, EB07 |
| ME03 | `getZoneSync()` je Zeile | EG02, EH01, EH02 |
| ME04 | fehlende Projektion positiv | ER03, EC06, EC07 |
| ME05 | Servername ohne Escaping | ER04 |
| ME06 | generische Diagnose | ER05 |
| ME07 | Kennzeichen 0 als Nachweis | EC01, EC09 |
| ME08 | zweite Schlüsselverwaltung | EG03 |
| ME09 | fehlendes P als „nie veröffentlicht“ | ER08 |

Browser (`tests/ui/h3e_browser.ps1` gegen `UIG_H3E_DATA=1 run.sh serve`):

- **Abdeckung:** Zonenliste, Details aller Zustände, gelöschte Zone, zoneadmin, Nicht-verfügbar-Antwort, Record-Kopf, Weg in die gefilterte History, Tastatur.
- **Tastatur:** Tab zum Synchronisationslink, sichtbarer Fokus, Enter.
- **Varianten:** 1440, 768 und 375 px, hell und dunkel, ohne JavaScript.
- **Je Schritt geprüft:**
  - kein seitliches Scrollen;
  - Zonentabelle bei 1440 px ohne Überstand;
  - alle Bedienelemente treffbar;
  - keine CSP-Verstöße.

Golden:

- **Freigabe:** Die 16 Zonen- und Record-Seiten für admin und zoneadmin sind nur im Feld `contract` freigegeben (`tests/ui/baseline/exceptions-h3e.json`).
- **Enger Nachweis:** `php contract_diff.php <basis.json> <ergebnis.json> h3e`.
  - Nur die Linkpaare `pages/history.php?zone=N` und `pages/zone_sync.php?zone=N` für Zonen, auf die die Seite bereits verlinkt, kommen hinzu.
  - Formulare sind unverändert, nichts wurde entfernt, alle übrigen Seiten sind unverändert.

## 5a. Gezielte Anpassung bestehender statischer Prüfungen (freigegeben 09.12.2026)

Die statischen Prüfungen SS06 (`tests/history/h3c1_static_test.php`) und SZ04 (`tests/history/h3c2_static_test.php`)
stammen aus der Zeit vor H3e. Sie verboten jede Verwendung von `ZoneSyncReadService`, der Pfade `getZoneSync()` und
`listZoneSyncOverview()` und der Zustandscodes außerhalb des Core. Die formale Regression des ersten H3e-Heads `6166d92`
scheiterte daran. Die Nutzung der öffentlichen Lesepfade durch den Web-Adapter ist mit H3e bestimmungsgemäß; die
Anpassung hat der Maintainer am 09.12.2026 ausdrücklich freigegeben. Fall-IDs und alle übrigen Prüfinvarianten bleiben
unverändert; es gibt keine pauschale Ausnahme einer Datei.

| Prüfung | Anpassung | weiterhin verboten |
|---|---|---|
| SS06 | genau `web/inc/web/zone_sync_view.php` darf `ZoneSyncReadService` verwenden | `ZoneSyncFacts` und `getZoneSyncFacts()` auch dort; der Lesedienst in jeder anderen Datei außerhalb des Core (Seiten, API, Skripte) |
| SZ04 | genau dieser Adapter darf `getZoneSync()`/`listZoneSyncOverview()` aufrufen und die öffentlichen Zustands- und Grundcodes als Schlüssel seiner Darstellungstabellen enthalten | interne Grundnamen (`reference_incomplete`, `serial_decision_conflict`), `ZoneSyncEvaluator`, `SyncViewPolicy`, Ergebnisobjekte (`ZoneSyncResult`, `TargetSyncResult`, `PublishedState`, `SyncResidue`) auch im Adapter; Pfade und Zustandscodes in allen übrigen Dateien |
| EG06 | lässt unter `tests/history/` genau diese beiden Prüfdateien zu | jede andere Änderung an Core, Agent, Schema, Actions, API, Vektoren und History-Suiten |

Dazu verlagert H3e den Aufruf von `getZoneSync()` vollständig in den Adapter (`zone_sync_detail()`); die Seiten
erwähnen den Lesedienst nicht mehr.

Gezielte Prüfung: positiv bestehen SS06 und SZ04 (H3c1 statisch 12/12, H3c2 statisch 8/8). Acht Gegenproben in einer
Kopie werden jeweils erkannt:

| Gegenprobe | erkannt durch |
|---|---|
| G1 `getZoneSyncFacts()` im Adapter | SS06 |
| G2 `ZoneSyncFacts` im Adapter | SS06 |
| G3 interner Grund `reference_incomplete` im Adapter | SZ04 |
| G4 `SyncViewPolicy` im Adapter | SZ04 |
| G5 `ZoneSyncEvaluator` im Adapter | SZ04 |
| G6 `getZoneSync()` in einer Seite | SZ04 |
| G7 `ZoneSyncReadService` in einer Seite | SS06 |
| G8 öffentlicher Zustandscode in einer Seite | SZ04 |

## 6. Bekannte Einschränkungen

- **Head und P aus getrennten Lesesichten:** Head und Synchronisationszustand stammen aus zwei Abfragen. Ein Schreibvorgang
  dazwischen kann den angezeigten Head neuer machen als den Lesestand des Zustands. Die UI zieht daraus keinen Schluss.
  Maßgeblich ist der Zustand des Core.
- **Keine Seitenaufteilung:** Die Übersicht hat wie in H3c2 keine Seitenaufteilung. Die Zonenliste liest weiterhin alle
  sichtbaren Zonen; die Anweisungszahl ist konstant (EH01/EH02), die Datenmenge wächst linear mit der Historie (Abschnitt 5p).
- **Sehr lange Zonennamen:** Sie verbreitern die Zonenliste wie bisher; die Tabelle scrollt dann in ihrem Container.

## 7. Visuelle Nachweise

Aufnahmen unter [`screenshots/h3e`](screenshots/h3e), erzeugt mit `tests/ui/h3e_browser.ps1` gegen
`UIG_H3E_DATA=1 UIG_CSP_MODE=report-only run.sh serve`. Dateisuffixe: Breite in CSS-Pixeln, `-dark` für den dunklen Modus,
`-nojs` für die Ansicht ohne JavaScript.

| Nachweis | Dateien (`h3e-…`) |
|---|---|
| Zonenliste admin und zoneadmin | `zones-1440`, `-1440-dark`, `-1440-nojs`, `-375`, `zones-zoneadmin-1440` |
| Details mit P ≠ Head und Admin-Diagnose | `sync-pending-diag-1440`, `-1440-dark`, `-1440-nojs`, `sync-pending-375`, `-375-dark`, `-375-nojs` |
| synchron, teilweise, nicht bestätigt, unbekannt (legacy), gelöscht | `sync-synced-1440`, `sync-partial-1440`, `-1440-dark`, `-375`, `sync-unverified-1440`, `sync-unknown-legacy-1440`, `sync-deleted-1440` |
| zoneadmin, nicht verfügbar | `sync-zoneadmin-1440`, `sync-not-available-1440` |
| Einstiege: Record-Kopf, gefilterte History | `records-entry-1440`, `-375`, `history-entry-1440` |
