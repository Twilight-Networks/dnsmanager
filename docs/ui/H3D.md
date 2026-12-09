# H3d – Globale History-Oberfläche

Stand: 07.12.2026. Arbeitspaket H3d (Auftrag vom 07.12.2026), Ausgangsbasis `main` `52965b0` (Tree `26c8f68`).
Fachliche Grundlage: [`docs/ARCHITECTURE_HISTORY.md`](../ARCHITECTURE_HISTORY.md) Abschnitte 5n–5p (H3a–H3c2),
Leitfaden [`docs/UI_GUIDELINES.md`](../UI_GUIDELINES.md). H3d ist ein reines UI- und Web-Adapter-Paket: keine Änderung an
Core-Verträgen, Schema, Agent, Schreibpfaden, Serial-Strategie, Fencing oder Verifikation.

## 1. Umfang und Abgrenzung

Enthalten: ein Menüpunkt „History“ (admin, zoneadmin), die globale History-Seite mit serverseitigen Filtern, gemeinsamer
Ereignisliste (Änderungsmengen und Publish-Läufe), Keyset-Paginierung und manueller Aktualisierung, unabhängig
aufklappbaren Zeilen mit bedarfsgerecht geladenen Details, Ereignis-, Revisions- und Vergleichsansicht sowie die
Web-Integration des Sitzungsschlüssels (E186).

Nicht enthalten (spätere Pakete): History-Einstiege aus Zonen- oder Record-Ansichten, Synchronisationsstatus und
zonenbezogene Sync-Ansichten (H3e, umgesetzt in [`H3E.md`](H3E.md)), Discard, Restore, Retention, MCP, Deployment.

## 2. Architektur

| Schicht | Datei | Aufgabe |
|---|---|---|
| Core (unverändert) | `web/inc/app/history/*`, `web/inc/app/publish/PublishHistoryReadService.php` | Daten, Autorisierung, Filtersemantik, Diffs, D3 |
| Web-Adapter | `web/inc/web/history_adapter.php` | Sitzungsschlüssel, Service-Komposition, Request-Aufbereitung, Rückkehrkontext, Fehlerabbildung |
| Darstellung | `web/inc/web/history_view.php` | reine Darstellungsfunktionen (escapt, rollenbezogen nur über die gelieferten Felder) |
| Seiten | `web/pages/history.php`, `history_event.php`, `history_revision.php`, `history_compare.php` | dünne Einstiegspunkte |
| JavaScript | `web/assets/js/history.js` | Progressive Enhancement: Nachladen in aufgeklappten Zeilen, Zeitraumfelder |
| Stil | `web/assets/css/history.css` | seitenbezogene Stile (Variablen `--dm-*`, beide Farbmodi) |

**Service-Komposition** (eine PDO-Verbindung je Request, `history_services()`):

```
$sealer   = new HistoryRefSealer(<Sitzungsschlüssel>)
$publish  = new PublishHistoryReadService($pdo, ZoneAccess, ActorAccess, $sealer)          // Quelle Rang 1 und PublicationHistorySource
$changes  = new ZoneHistoryReadService($pdo, ZoneAccess, ActorAccess, $sealer, null, $publish)
$events   = new HistoryEventReadService($pdo, $sealer, $changes, [$changes, $publish])
```

Genutzt werden ausschließlich die öffentlichen Lesemethoden `listEvents`, `listFilterOptions`, `openActorRef`,
`getChangeSet`, `getRevision`, `listZoneRevisions`, `compareRevisions` und `getPublishRun`, dazu die öffentlichen
Kataloge `HistoryQuery::CATEGORIES|CHANNELS|PUBLISH_RESULTS`, `HistoryTime::RANGES`, `AuditPolicy::FIELDS` und
`PublishHistoryReadService::PUBLIC_TARGET_STATES|PUBLIC_TARGET_REASONS`. Kein `fetchEvents()`, keine Fakten-,
Journal-, Verifikations- oder Serial-Referenz-Leser, kein SQL, keine Transaktion im Adapter (statisch geprüft, G).

## 3. Endpunkte und Verträge

Alle Endpunkte: `common.php` (Login-Pflicht, Session-Revalidierung, Sicherheits- und No-Cache-Header, CSP), danach
`requireRole(['admin', 'zoneadmin'])`, Akteur nur über `actorFromSession()`. Nur GET; keine Schreibzugriffe.

| Pfad | Parameter | Antwort |
|---|---|---|
| `pages/history.php` | Filter `range`, `from`, `to`, `category`, `zone`, `operation`, `actor`, `channel`, `server`, `result`; Position `asof`, `cursor`; Formularkennung `f=1` | 200 Liste; 400 ungültiger Filter (Hinweis, Zurücksetzen); 400 ungültiger oder nicht mehr passender Cursor (Hinweis, erste Seite mit denselben Filtern) |
| `pages/history_event.php` | `type` = `cs` \| `run`, `ref`; optional `fragment=1`; Rückkehrkontext `h_*` | 200 Detail (Seite bzw. Fragment); 404 einheitlich für nicht vorhanden, nicht berechtigt, ungültige Referenz oder ungültiger Typ |
| `pages/history_revision.php` | `zone`, `rev`; `h_*` | 200 Revision mit Snapshot, Diff und Veröffentlichungen; 404 einheitlich |
| `pages/history_compare.php` | `zone`; optional `from`, `to`, `rcursor`; `h_*` | 200 Auswahl bzw. Vergleich; 404 einheitlich für Zone/Revision, auch für eine leere Folgeseite eines gültigen Cursors (Entzug, Löschung; Review R2); 400 ungültiger Revisionslisten-Cursor |

- **Fehlerantworten** enthalten nie Ausnahmetexte, SQL, Pfade, Referenzinhalte oder Objektbezeichnungen. Unerwartete
  Fehler: 500 mit allgemeinem Text, Log `event=history_error` nur mit Endpunkt und Ausnahmeklasse.
- **Fragment** (`fragment=1`): nur der Detailbereich ohne Layout, Wurzel mit `data-dm-hist-fragment`; 404 liefert ein
  Fragment mit demselben allgemeinen Text. Ein abgelaufener Login antwortet wie jede Seite mit 302 zur Anmeldung; das
  Skript erkennt die fehlende Fragmentkennung und bittet um Neuladen.
- **Rückkehrkontext** `h_range`, `h_from`, `h_to`, `h_asof`, `h_category`, `h_zone`, `h_operation`, `h_actor`,
  `h_channel`, `h_server`, `h_result`, `h_cursor`: nur Zeichenketten der festen Schlüssel, Ziel immer
  `pages/history.php` (kein frei wählbares Ziel). Ein Kontext mit falschem Typ (Array) wird insgesamt verworfen
  (Rückkehr zur Standardansicht); der Listen-Endpunkt validiert die Werte wie jede Eingabe.

## 4. Sitzungsschlüssel (E186)

- `history_sealer()` erzeugt beim ersten History-Zugriff einer authentifizierten Sitzung mit
  `HistoryRefSealer::generateKey()` einen Schlüssel und legt ihn in `$_SESSION['history_ref_key']` zusammen mit der
  Bindung (Benutzer-ID, Rolle, Sitzungsgeneration, Anmeldezeitpunkt) ab. Folge-Requests derselben Sitzung nutzen ihn
  weiter.
- Abweichende Bindung (andere Anmeldung in derselben PHP-Session) ⇒ neuer Schlüssel. Zusätzlich verwirft
  `login_user()` (`web/inc/auth.php`) den Eintrag bei jeder erfolgreichen Anmeldung (einzige Änderung außerhalb der
  History-Dateien; Begründung: `session_regenerate_id()` behält Sessiondaten, eine erneute Anmeldung in derselben
  PHP-Session darf keinen Schlüssel erben). Logout, Ablauf und Widerruf verwerfen die gesamte Session (bestehend).
- Nie in Datenbank, Konfiguration, Cookie, Browser-Speicher, HTML oder Log. Nicht aus Benutzer-ID, Session-ID oder
  CSRF-Token abgeleitet.
- Fail-closed: fehlende Kryptografie (`RuntimeException`) oder ein vorhandener, aber ungültiger Eintrag ⇒ HTTP 503
  mit allgemeinem Text, Log ohne Schlüssel; ein ungültiger Eintrag wird entfernt.

## 5. Filter, Paginierung, Akteursfilter

- Eingaben gehen unverändert an `HistoryQuery::fromInput()` (strenge Validierung im Core). Der Adapter prüft nur die
  technische Form: bekannte Schlüssel, Zeichenkette (Array oder verschachtelter Parameter ⇒ ungültiger Filter, nie
  stillschweigend ignoriert), Länge. `datetime-local` (`YYYY-MM-DDTHH:MM[:SS]`) wird ohne Zeitzonenumrechnung in
  `YYYY-MM-DD HH:MM:SS` umgeschrieben. Vom Filterformular (`f=1`) gesendete Beginn-/Endfelder werden nur beim
  benutzerdefinierten Zeitraum übernommen (Formularaufbereitung; Links und direkte Aufrufe bleiben streng).
- Standard: 24 h, Kategorie „alle“, 50 Ereignisse. `listEvents()` liefert `asOf`; die Filteroptionen werden mit
  demselben `asOf` gelesen (zwei getrennte Lesesichten, keine gemeinsame Transaktion).
- Weiter: `asof` + `nextCursor` + unveränderte Filter. Aktualisieren: Filter ohne `asof`/`cursor`. Zurücksetzen:
  `pages/history.php` ohne Parameter. Ein Filterwechsel über das Formular sendet nie `asof`/`cursor`.
- Ungültiger oder fremder Cursor: Hinweis, keine Fortsetzung, Link auf die erste Seite derselben Filter.
- Akteursfilter: Die gewählte Referenz wird mit `openActorRef()` geöffnet und mit den ebenso geöffneten Referenzen der
  Optionen verglichen (Typ und ID bleiben serverseitig). Ist der Akteur nicht unter den Optionen (Zeitraum, Grenze von
  200 Optionen), bleibt der Filter aktiv und erscheint als „Ausgewählter Akteur (nicht in der aktuellen Auswahl)“ ohne
  Namen oder ID. Eine ungültige Referenz ist ein ungültiger Filter.

## 6. Darstellung

- Eine Zeile je Änderungsmenge oder Publish-Lauf in Core-Ordnung; Zeilen sind `details`/`summary`, alle eingeklappt,
  unabhängig. Das initiale HTML enthält keine Detaildaten; der aufgeklappte Bereich enthält ohne JavaScript nur einen
  Link zur Ereignisansicht, mit JavaScript lädt `history.js` das Fragment (bei jedem Öffnen neu, kein Zwischenspeicher).
- Zeitpunkte: gespeicherte Wanduhrzeit der Datenbank (E185), nur sprachabhängig umgestellt (Ziffern unverändert),
  ohne Umrechnung, Zeitzone oder Alter; Kennzeichnung „Zeitbasis: Datenbank-Wanduhrzeit (Zeitzone nicht belegt)“.
- Publish: Ergebnis nach D3 je Versuch („veröffentlicht (operativ)“, nie „synchron“), Hinweis „Veröffentlicht heißt
  operativ verteilt, nicht nachgewiesen synchron“. Laufstatus und Laufergebnis (nur admin) getrennt von den Zonen-
  ergebnissen. R5: Lauf ohne registrierten Versuch mit Hinweis und angefragter Zone (nur admin, als ID bzw. Name aus
  den Admin-Filteroptionen), keine erfundenen Versuche, Ziele oder Ergebnisse.
- Diffs ausschließlich aus den Core-Diffs mit `ui_diff` (Paare alt/neu, Kennzeichen „+“/„−“ und Text, nicht nur Farbe).
  Lange Werte klappt `diff.js` ein; vollständige Werte stehen ohne JavaScript im HTML.

## 7. Implementierungsentscheidungen ohne ausdrückliche Vorgabe

| ID | Entscheidung | Begründung |
|---|---|---|
| D-1 | Symbol `list` aus dem vorhandenen Sprite | Das lokale Sprite enthält kein Uhr-/History-Symbol; Ergänzung des Sprites wäre eine gestalterische Erweiterung |
| D-2 | Ereignisliste als Liste von `details`-Elementen mit Rasterzeilen statt `table` | `details` in Tabellenzeilen ist nicht zulässig; Zellen mit sichtbarer bzw. vorgelesener Spaltenbezeichnung |
| D-3 | Detail-Nachladen als serverseitig gerendertes HTML-Fragment (`DOMParser`, Knoten übernehmen) | ein Darstellungspfad für mit und ohne JavaScript; keine Daten in DOM-Senken, Inhalte bereits serverseitig escapt |
| D-4 | 404 für alle Detailfehler derselben Fallgruppe, 400 für ungültige Filter/Cursor | einheitliche äußere Behandlung; Filter-/Cursorfehler eigener Vertrag |
| D-5 | Vergleichsauswahl über Zahlenfelder plus paginierte Revisionsliste mit „als Von/Bis setzen“ | ohne JavaScript bedienbar, keine Vorabladung aller Revisionen |
| D-6 | Navigation in Gruppe „DNS“ nach DynDNS | fachliche Nähe; beide Rollen |

## 8. Testfallmatrix

Fixture: Golden-Fixture `tests/ui/fixture.php` (u0admin, u0zone nur `u0.test`, Zonen `u0.test`, `other.u0.test`,
Reverse `2.0.192.in-addr.arpa`) plus History aus echten Schreibpfaden (`tests/ui/h3d.php`). Sentinel-Werte:
`H3D-FREMD-SENTINEL` (nur in `other.u0.test`), `H3D-GEHEIM-SENTINEL` (Fehlertext eines Zielservers),
`<script>H3D-XSS</script>` und `"'&<>` in historischen Werten. Erwartungen sind aus den Verträgen abgeleitet, nicht
aus der Implementierung.

### A – Navigation und Autorisierung

| ID | Fall | Erwartung |
|---|---|---|
| HA01 | Menü admin | genau ein Link `pages/history.php` in der Sidebar |
| HA02 | Menü zoneadmin | genau ein Link `pages/history.php` |
| HA03 | anonym, alle vier Endpunkte (auch `fragment=1`) | 302 zur Anmeldung, kein Inhalt |
| HA04 | unbekannte Rolle in der Datenbank | Session widerrufen (302 Anmeldung), kein Inhalt |
| HA05 | nicht zugelassene Rolle in der Session (Rolle der Session ≠ admin/zoneadmin, Revalidierung abweichend) | kein Inhalt (Widerruf) |
| HA06 | deaktiviertes Konto mit bestehender Session | 302 Anmeldung (Widerruf), kein Inhalt |
| HA07 | widerrufene Sitzung (session_epoch erhöht) | 302 Anmeldung |
| HA08 | Rollenänderung admin → zoneadmin während der Sitzung | Widerruf; nach Neuanmeldung nur zoneadmin-Sicht |
| HA09 | Entzug der Zone zwischen Liste und Detail (zoneadmin) | Detail 404 wie nicht vorhanden; Fragment 404 |
| HA10 | zoneadmin mit berechtigter Zone | sieht nur `u0.test`-Ereignisse |
| HA11 | zoneadmin ohne Zonenzuweisung | 200, Leerzustand, keine Optionen außer Katalogen |
| HA12 | zoneadmin: Zonenfilter fremde Zone (`zone=2`) | 200, leer, kein fremder Name |
| HA13 | zoneadmin: Revision/Vergleich fremde Zone | 404 identisch zu nicht vorhandener Zone |
| HA14 | gelöschte Zone: admin Revision lesbar, zoneadmin 404 | wie Vertrag |
| HA15 | Darstellung ≠ Autorisierung: direkter Aufruf aller Detailpfade mit gültig aussehenden Parametern ohne Recht | 404 |
| HA16 | Breadcrumb und aktive Navigation auf allen vier Endpunkten | „History“ aktiv |
| HA17 | Review R2: zoneadmin, Revisionsliste > 50, tatsächlich ausgegebener Cursor, danach Entzug der Zone | Folgeseite (auch mit `from`/`to`) 404 mit demselben Text wie nicht vorhandene Zone, keine Auswahl, keine Metadaten |
| HA18 | Review R2: Revisionscursor nach Löschung der Zone (echter Löschpfad) | zoneadmin 404 wie nicht vorhanden; admin liest die gelöschte Zone weiter (200) |

### B – Referenzen und Sitzungsschlüssel

| ID | Fall | Erwartung |
|---|---|---|
| HB01 | Schlüssel stabil über mehrere Requests | Session-Eintrag unverändert, Referenz aus Request 1 in Request 3 gültig |
| HB02 | Referenz derselben Sitzung | Detail 200 |
| HB03 | andere Sitzung desselben Benutzers | 404 |
| HB04 | anderer Benutzer | 404 |
| HB05 | abweichende Rolle (Referenz eines admin in zoneadmin-Sitzung) | 404 |
| HB06 | falscher Zweck (Änderungsmengen-Referenz als Lauf, Lauf als Änderungsmenge, Akteursreferenz als Ereignis) | 404 |
| HB07 | manipulierte Referenz (Bitflip, gekürzt, verlängert, leer, Nicht-base64) | 404 |
| HB08 | manipulierter Cursor | 400 Cursor-Hinweis, keine Liste |
| HB09 | fremder Cursor (andere Sitzung) | 400 |
| HB10 | fehlender Schlüssel ⇒ neu erzeugt; ungültiger Schlüsseleintrag ⇒ 503, Eintrag entfernt, nächster Request 200 | fail-closed |
| HB11 | Logout ⇒ alte Referenz ungültig; erneuter Login ⇒ neuer Schlüssel; Widerruf ⇒ neue Session ohne Schlüssel | wie Vertrag |
| HB12 | Login in derselben PHP-Session (ohne Logout) | Schlüssel verworfen, alte Referenz 404 |
| HB13 | Schlüssel nie im HTML, Fragment, Log, Cookie; keine Referenz-Klartexte | Suchtest (Rohbytes, base64, hex) |
| HB14 | Tokenlänge aller ausgegebenen Referenzen und Cursor | 395 Zeichen |

### C – Filter und Paginierung

| ID | Fall | Erwartung |
|---|---|---|
| HC01 | Standard | 24 h, alle Kategorien, ≤ 50 Zeilen, Formular mit Standardwerten |
| HC02 | 1h, 12h, 24h, 7d, 30d | jeweils 200, Auswahl markiert |
| HC03 | benutzerdefiniert per Formular (`datetime-local`) ohne JavaScript | 200, Zeitraum wie eingegeben (keine Umrechnung) |
| HC04 | ungültiges Datum (31.02., Text), vertauschte Grenzen | 400 ungültiger Filter, kein Listeninhalt |
| HC05 | kombinierte Filter (Kategorie + Zone + Operation + Kanal + Ergebnis) | Ergebnis = Core-Ergebnis derselben Abfrage |
| HC06 | Optionen admin | Zonen inkl. gelöschter (gekennzeichnet), Server vorhanden |
| HC07 | Optionen zoneadmin | nur `u0.test`, keine Server |
| HC08 | unzulässige Werte (Kategorie, Kanal, Ergebnis, Operation außerhalb des Katalogs, Zone `0`/`-1`/`1e3`) | 400 |
| HC09 | Arrays/verschachtelte Parameter (`zone[]=1`, `range[a]=1`, `cursor[]=`) | 400 |
| HC10 | leere Ergebnismenge | Leerzustand mit Zurücksetzen |
| HC11 | Zurücksetzen | Link `pages/history.php` ohne Parameter |
| HC12 | Paginierung über mehrere Seiten (Seitengröße 50, > 100 Ereignisse) | vollständig, ohne Duplikate, Ordnung = Core |
| HC13 | gleiche Zeitstempel in beiden Quellen | Reihenfolge Änderungsmenge vor Lauf, keine Duplikate |
| HC14 | `asof` bleibt über Folgeseiten erhalten | Links tragen denselben `asof` |
| HC15 | Filterwechsel mit Cursor | Formular sendet keinen Cursor/asof; manueller Cursor + anderer Filter ⇒ 400 |
| HC16 | Aktualisieren | Link mit Filtern, ohne `asof`/`cursor` |
| HC17 | Rückkehr aus Detail/Revision/Vergleich | Zurück-Link = Liste mit identischem Filter- und Positionskontext |
| HC18 | Akteursfilter mit neu versiegelter Referenz (Folgeseite, Rückkehr) | Akteur erkannt und ausgewählt |
| HC19 | Akteur nicht (mehr) in den Optionen | Filter aktiv, neutrale Bezeichnung, kein Name/keine ID |
| HC20 | manipulierte Akteursreferenz | 400 ungültiger Filter |
| HC21 | `asof` in der Zukunft | 400 |
| HC22 | Review R1: gefilterte Folgeseite mit Akteursfilter; Fragment über die tatsächliche `data-dm-hist-src` der Liste | alle Fragmentlinks tragen den vollständigen `h_*`-Kontext (Filter, Akteur, `asof`, Cursor); Ereignis-, Revisions-, Vergleichs- und Verknüpfungsziel führen zur selben Seite zurück; Ereignisidentitäten vor und nach der Rückkehr gleich |

### D – Fachliche Darstellung

| ID | Fall | Erwartung |
|---|---|---|
| HD01 | Änderungsmenge eine Zone | Zone, Revision, Zusammenfassung, kompakter Diff |
| HD02 | zonenübergreifend (AutoPTR) | beide Zonen (admin); zoneadmin nur sichtbare, keine Anzahl verdeckter |
| HD03 | mehrere Änderungen in einer Revision | alle Paare im Diff |
| HD04 | DNS und Audit in derselben Änderungsmenge | beide Kategorien |
| HD05 | Audit Vorher/Nachher, Geheimnis-Kennzeichen, Fakten | Werte wie gespeichert, Kennzeichen lokalisiert, kein Geheimnis |
| HD06 | AutoPTR- und Drift-Verknüpfungen | „Verknüpfte Änderungsmengen“ mit Links |
| HD07 | Abhängigkeiten sichtbar/nicht sichtbar | admin sieht, zoneadmin nicht (fremde Zone) |
| HD08 | Publish published/partial/failed/unknown | lokalisierte D3-Bezeichnung je Zone, Zähler |
| HD09 | Lauf ohne registrierten Versuch (R5) | admin: Hinweis, angefragte Zone, keine Versuche; zoneadmin: nicht sichtbar |
| HD10 | kombinierte Zone/Server/Ergebnisfilter | Ergebnis = Core |
| HD11 | Publish-Diagnosen | admin: Kanäle, Fehlercodes/-texte, L2, Cleanup; zoneadmin: nur Zustand und öffentlicher Grund |
| HD12 | historische vs. aktuelle Namen | Zielserver „historisch“, Snapshot-Server „aktuell“, Akteur Publish „aktuell“, Akteur Änderung „zum Zeitpunkt“ |
| HD13 | vollständiger Snapshot | Zonenfelder, Server, alle Records |
| HD14 | Diff zur Vorgängerrevision; erste Revision | vollständig bzw. alles hinzugefügt |
| HD15 | beliebiger Vergleich beide Richtungen | Richtung angezeigt, Diff gespiegelt |
| HD16 | identische Revisionen / leerer Diff | Hinweis „identisch“ bzw. „keine Unterschiede“ |
| HD17 | lange/spezielle Inhalte (DKIM, mehrteiliger TXT, Anführungszeichen, Leerzeichen, Unicode, HTML) | im HTML vollständig und byte-gleich (nach Dekodierung) |
| HD18 | Zeitbasis | Wanduhrzeit unverändert, Kennzeichnung sichtbar, keine Zeitzone/kein Alter |
| HD19 | Publish ≠ Synchronisation | kein Wort „synchron“ als Ergebnis; Hinweis vorhanden |
| HD20 | Vergleich: fehlende Revision, Revisionsliste > 100 mit Paginierung | 404 bzw. alle Revisionen über Folgeseiten erreichbar |
| HD23 | Review R3: registrierter Zonenversuch ohne Zielzeilen (`target_count` 0; einziger Server vorübergehend inaktiv) | admin: Versuchsdiagnose sichtbar, „Keine Zielserver registriert“, kein erfundenes Ziel; zoneadmin ohne Diagnose |

### E – Informationsabfluss und sichere Ausgabe

| ID | Fall | Erwartung |
|---|---|---|
| HE01 | zoneadmin: alle Antworten (Liste, Fragmente, Detail, Revision, Vergleich, Fehler) | kein `H3D-FREMD-SENTINEL`, kein `other.u0.test`, keine Reverse-Zone |
| HE02 | zoneadmin: keine globalen IDs | keine Felder/Attribute/Parameter mit Änderungsmengen-, Lauf-, Versuchs-ID, Korrelation, Benutzer-ID |
| HE03 | zoneadmin: keine Fehlertexte, HTTP-Status, Agent-/Fencing-Felder, Cleanup | `H3D-GEHEIM-SENTINEL` fehlt |
| HE04 | HTML-/Script-Inhalte in historischen Werten | nur escapt, kein ausführbares Markup |
| HE05 | reflektierte Parameter (Filter, `h_*`, `ref`) | escapt; keine fremden Ziele in Links |
| HE06 | Fehlerantworten | ohne Ausnahmetext, SQL, Pfade |
| HE07 | Header aller neuen Antworten | CSP, nosniff, X-Frame-Options, Referrer-Policy, Cache-Control no-store |
| HE08 | admin: keine Geheimnisse (Passwort-Hash, API-Token) | Suchtest |
| HE09 | Fragment-, `data-*`- und JSON-Ausgaben | nur Diff-Paare der angeforderten Änderung |

### F – Progressive Enhancement und Interaktion

| ID | Fall | Erwartung |
|---|---|---|
| HF01 | Zeilen initial eingeklappt | kein `details` mit `open` |
| HF02 | keine Detaildaten im initialen HTML | keine Diff-Daten, keine Snapshot-/Audit-Inhalte |
| HF03 | ohne JavaScript: Filter, Paginierung, Detail, Revision, Vergleich, lange Werte | per HTTP-Folge erreichbar (Golden-Semantik) |
| HF04 | mit JavaScript: mehrere Zeilen gleichzeitig offen, kein Accordion | Browserprüfung |
| HF05 | Nachladen nur beim Öffnen; Fehlerzustand bei 404/Netzfehler; erneutes Öffnen lädt neu | Browserprüfung |
| HF06 | Tastatur, sichtbarer Fokus, `aria-expanded`/`details` | Browserprüfung |
| HF07 | CSP enforce und report-only | keine Verstöße |
| HF08 | Review R1, Browser mit JavaScript (`h3d_browser.ps1`, Schritt `context-flow`): Akteursfilter über das Formular, Folgeseite, Zeile aufklappen, aus dem Fragment Vollansicht bzw. Revision öffnen, „Zurück zur History“ | Fragmentlinks mit Kontext, Ziel mit Kontext, Rückkehr auf dieselbe URL-Semantik und dieselben Zeilen |

### R – Darstellung der Admin-Diagnose (Review R3, ohne Datenbank)

| ID | Fall | Erwartung |
|---|---|---|
| HR01 | synthetischer Lauf im Vertragsformat von `getPublishRun()` | alle Felder der Kataloge Versuch, Zonenkanal, Konfigurationskanal (mit Verifikation) und Cleanup mit eigener Bezeichnung, keine Rückfallbezeichnung |
| HR02 | unbekanntes zusätzliches Feld mit Sentinel in Lauf, Versuch, Ziel, Kanälen und Cleanup | nicht ausgegeben |
| HR03 | Diagnosewerte mit HTML/Script, Servername mit HTML | escapt |
| HR04 | Versuch ohne Zielzeilen | versuchsbezogene Admin-Diagnose sichtbar |
| HR05 | Lauf in zoneadmin-Form | keine Diagnosebereiche, nur öffentlicher Zustand und Grund |

### G – Statisch

| ID | Prüfung |
|---|---|
| HG01 | keine SQL-Schlüsselwörter/`->query`/`->prepare`/`->exec`/Transaktionen in neuen Adaptern, Seiten, Templates |
| HG02 | kein `fetchEvents`, `getZoneSyncFacts`, `ZoneSyncReadService`, `ZoneSyncFacts`, `PublishJournalReader`, `ServerVerificationStore`, `SerialReferenceStore`, `ZoneSyncEvaluator` |
| HG03 | kein `ZoneSnapshotDiff`, keine eigene Diff-/Statusableitung (kein `resultCategory`, `publicTarget`, `l2`) |
| HG04 | Umfang: geänderte Dateien nur die freigegebenen; Core, Schema, Agent, Schreibpfade unverändert |
| HG05 | keine Inline-Skripte/-Handler/`style=` in neuen Dateien, kein `eval`/`new Function`/`innerHTML` |
| HG06 | Sprachschlüssel: alle verwendeten Schlüssel in de/en/es; Schlüsselmengen gleich bzw. keine neue Differenz |
| HG07 | keine externen URLs/Assets |
| HG08 | jede History-Seite ruft `requireRole(HISTORY_ROLES)` vor Akteur und Diensten auf |

### H – Performance und Schreibfreiheit

| ID | Prüfung |
|---|---|
| HH01 | Liste mit 1 und mit 50 Ereignissen: gleiche Anzahl Anweisungen (Layout und History getrennt), keine Detailaufrufe |
| HH02 | Detail-Fragment: genau ein Core-Detailaufruf |
| HH03 | keine Schreibanweisungen und kein `GET_LOCK` durch History-Requests |
| HH04 | Fachtabellen und History-Tabellen nach allen History-Requests unverändert |
| HH05 | keine Agent-Aufrufe durch History-Requests (Platzhalter-Log unverändert) |

### I – Mutationsproben (`tests/ui/h3d_mutation_test.sh`)

| ID | Mutation | erkannt durch |
|---|---|---|
| MU01 | `requireRole` im Ereignis-Endpunkt entfernt | HG08 (Rollen außer admin/zoneadmin sind durch Schema und Revalidierung nicht erzeugbar, siehe HA04/HA05) |
| MU02 | Liste verweist per numerischer ID statt versiegelter Referenz | HB14 |
| MU03 | Revisionspfad liest mit privilegiertem Akteur statt der Sitzung (fehlende Autorisierung eines Detailpfads) | HA13, HE01 |
| MU04 | fehlendes Escaping eines historischen Werts | HE04 |
| MU05 | Schlüssel je Request neu erzeugt | HB01 |
| MU06 | Schlüssel nicht an die Anmeldung gebunden (kein Verwerfen) | HB12 |
| MU07 | Rückkehrkontext verloren | HC17 |
| MU08 | Cursor-Link ohne `asof` | HC14/HC12 |
| MU09 | Filterformular überträgt Cursor | HC15 |
| MU10 | Vorabladung der Details in der Liste | HF02, HH01 |
| MU11 | Publish „published“ als „synchron“ bezeichnet | HD19 |
| MU12 | Akteursfilter still entfernt, wenn nicht in Optionen | HC19 |
| MU13 | Fragment-URL ohne Listenkontext (Review R1) | HC22 |
| MU14 | leere Revisionsseite mit gültigem Cursor als verfügbar behandelt (Review R2) | HA17, HA18 |
| MU15 | Admin-Diagnose generisch statt über den Feldkatalog (Review R3) | HR02 |
| MU16 | Versuchsdiagnose nur bei vorhandenen Zielzeilen (Review R3) | HR04, HD23 |

## 8a. Nachbesserungen nach dem Review von PR #117 (Head `1b9f890`)

| Befund | Ursache | Korrektur | Nachweis |
|---|---|---|---|
| R1 – Kontextverlust beim Nachladen | `hv_event_row()` gab der Fragment-URL keinen `h_*`-Kontext mit; Links im nachgeladenen Detail führten zur Standardliste | Fragment-URL mit `history_context_params($context)` (feste `h_*`-Parameter, festes Ziel) | HC22, HF08, MU13 |
| R2 – Entzug zwischen Revisionsseiten | `listZoneRevisions()` liefert mit gültigem Cursor nach Entzug eine leere Seite statt `null` (Core-Vertrag unverändert) | Web-Adapter: leere Folgeseite mit Cursor ⇒ 404 wie nicht vorhanden (Cursor nur bei vorhandenen älteren Revisionen, Revisionen unveränderlich) | HA17, HA18, MU14 |
| R3 – generische Admin-Diagnose | Iteration über alle skalaren Felder mit Ausschlussliste und Rückfallbezeichnung; Versuchsdiagnose nur mit Zielzeilen | feste Kataloge `HISTORY_DIAG_ATTEMPT`, `…_ZONE_CHANNEL`, `…_CONF_CHANNEL`, `…_CLEANUP`; Rückfallbezeichnung entfernt; Versuchsdiagnose auch ohne Zielzeilen | HR01–HR05, HD23, MU15, MU16 |

Keine Core-Änderung erforderlich. Gegen den unveränderten Stand `1b9f890` schlugen die neuen Fälle erwartungsgemäß fehl
(HA17, HA18, HC22, HD23, HR01, HR02, HR04 unter RR und RC); HR03 und HR05 bestätigten das bereits korrekte Escaping bzw.
die rollenbezogene Darstellung.

## 9. Visuelle Nachweise

Aufnahmen unter [`screenshots/h3d`](screenshots/h3d), erzeugt mit `tests/ui/h3d_browser.ps1` gegen
`UIG_H3D_DATA=1 UIG_CSP_MODE=report-only run.sh serve` des H3d-Commits (Testdaten aus `h3d_scenario.php`; Dateisuffix
Breite in CSS-Pixeln, `-dark` dunkler Modus, `-nojs` ohne JavaScript; 375 px mit Gerätemetrik, nicht 492 px).

| Nachweis | Dateien (`h3d-…`) |
|---|---|
| Standardansicht, kombinierte Filter | `list-1440`, `list-filtered-1440` |
| mehrere aufgeklappte Ereignisse (Publish ohne Versuch, Publish All, Record) | `list-expanded-1440`, `-768`, `-375`, `-1440-dark`, `-375-dark` |
| Audit-Ereignisse aufgeklappt, Audit-Detail | `list-expanded-audit-1440`, `event-audit-1440` |
| DNS-Diff (aufgeklappt und Detail) | `list-expanded-dns-1440`, `-1440-dark`, `-375`, `event-dns-diff-1440` |
| Sonderzeichen (Unicode, Anführungszeichen, HTML), lange mehrteilige DKIM-Werte | `event-special-1440`, `event-long-dkim-375` |
| Publish-Detail mit Admin-Diagnose, Lauf ohne registrierten Versuch (R5) | `event-publish-1440`, `-1440-dark`, `event-run-no-attempt-1440` |
| vollständiger Snapshot, Revisionsvergleich | `revision-snapshot-1440`, `compare-1440`, `-1440-dark`, `-375` |
| zoneadmin | `zoneadmin-list-1440`, `zoneadmin-expanded-1440` |
| leere History, Fehlerzustände (ungültiger Filter, Nachladen 404) | `empty-1440`, `error-filter-1440`, `error-fragment-1440` |
| ohne JavaScript | `list-1440-nojs`, `list-375-nojs`, `event-dns-diff-1440-nojs`, `event-dns-diff-375-nojs`, `compare-1440-nojs`, `compare-375-nojs` |

Die visuelle Abnahme erfolgt durch Thomas.
