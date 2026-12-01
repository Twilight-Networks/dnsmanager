# Agent-Tests (Meilenstein AS)

## AS1 – `as1_test.py`

Abnahmesuite für das Agent-Fencing (`docs/ARCHITECTURE_HISTORY.md`, Abschnitt 5e). Sie führt den echten Agent-Code
des geprüften Commits über den eingebauten PHP-Webserver (`php -S`, HTTP-SAPI) aus. Alle verwalteten BIND-Dateien
liegen in einer Sandbox unter `/tmp/as1-*` auf einem ext4-Dateisystem (Loop-Image über dm-flakey, eingehängt mit
`noauto_da_alloc,commit=300`: strengster Fall, nur `fsync` schreibt fest), damit `fsync` wirksam ist und Stromausfälle simuliert werden können. `rndc` ist
ein Platzhalter; `/etc/bind`, die installierte BIND-Instanz und die installierten Agenten werden nicht berührt.

Voraussetzungen (Test-VM, root): `php` (CLI), `strace`, `named-checkzone`, `named-checkconf`, `losetup`,
`mkfs.ext4`, `dmsetup`, Kernelmodul `dm_flakey` (wird bei Bedarf geladen und danach wieder entladen).

```bash
python3 tests/agent/as1_test.py --src <Checkout des Prüfstands> --ref <Checkout des Basis-Commits> --out <Ergebnisse> [--groups FSICLXGM]
```

Ohne `--groups` laufen alle Gruppen `FSICLXGM`; das schließt L (Vollständigkeit der Verzeichnisauflistung, E98) und
X (nicht prüfbare Existenz, E99; fehlende PHP-Erweiterung `posix`, E100; verkürzter Read von H) ein.

| Gruppe | Inhalt |
|---|---|
| F | Modi `off`/`observe`/`enforce`; F13–F15: Fehlermarke (jeder Modus), Persistenzfehler und ungültiges H (`observe`) sperren alle drei Endpunkte (E97); alle Ablehnungsgründe an allen drei schreibenden Endpunkten ohne Bestandsänderung und ohne Reload; t = H ohne Schreibvorgang, t > H fortgeschrieben; Fehlermarke; ungültiges H (Format, leer, Symlink, Verzeichnis); Domäne; `system/status` je Zustand; Prüfung erst nach dem `flock` (verspätete Anfrage gegen inzwischen erhöhtes H); CLI unter dem `flock`, nie senken, nur als Eigentümer |
| S | strace-Nachweis der Syscall-Reihenfolge (`flock` → Marke → Verzeichnis-`fsync` → H-Temp → `fsync` → `rename` → Verzeichnis-`fsync` → Marke entfernen → Verzeichnis-`fsync` → Änderung → `fsync` → Reload) je Endpunkt; Mitschnitte `strace_*_relevant.txt` |
| I | für alle drei Modi: Fehlerinjektion (`strace -e inject=…:error=…:when=N`) an **jedem** Datei-Syscall (`openat`, `read`, `write`, `fsync`, `rename`, `unlink`, `flock`) im Verzeichnisbaum je Endpunkt; Nachweis, dass die Injektion genau den erwarteten Schritt trifft; Invarianten: H nie gesenkt, keine Änderung ohne dauerhaftes Token, Erfolg nur bei vollständigem Zustand, Fehler mit Änderung nur gekennzeichnet (`rollback = failed` bzw. Cleanup mit `rndc`), nach Persistenzfehler Fehlermarke und fail-closed |
| C | für alle drei Modi: Absturz vor jedem dieser Schritte (`inject=…:signal=SIGKILL`) mit anschließendem Stromausfall (dm-flakey `drop_writes`, Neu-Einhängen) sowie Stromausfall nach bestätigtem Abschluss; Invarianten: H ∈ {alt, neu}, sichtbare Änderung ⇒ H dauerhaft ≥ Token, keine Mischzustände, `named.conf`/`zones.conf` gültig, bestätigte Änderung dauerhaft |
| G | G01: ausdrücklich `off` (mit und ohne Fencing-Felder im Body) gegenüber dem Agenten des Basis-Commits: HTTP-Status, Content-Type, Body, Dateibaum und Reload-Aufrufe je Schritt identisch; G02 (E118): ohne `fencing_mode` antworten `system/status`, `zone_sync`, `conf_sync` und `zone_cleanup` mit 503 `fence_misconfigured` ohne Änderung und ohne Reload, Authentifizierung und die übrigen Endpunkte unverändert. F09f: dasselbe in Gruppe F; Mutation M29 (fehlend = `off`) |
| L | Vollständigkeit der Verzeichnisauflistung (E98): 2000 Zonen, `getdents64`-Fehler im jeweils 2. Aufruf **beider** Durchläufe (`strace -P` auf das Verzeichnis) für `conf_sync` und `zone_cleanup` – a mit vollständigem Agenten, b mit neutralisiertem `scandir`/`glob`-Abgleich (der Vollständigkeitsnachweis muss allein greifen); verkürztes Lesen der bisherigen `zones.conf` (`read` EIO); verwaiste Include-Zeile; L7/L8: nicht eingebundene `.conf`-Dateien und nur der `glob`-Durchlauf verkürzt (hier greift allein der Abgleich `scandir`/`glob`, S43); Gegenproben ohne Fehlalarm |
| X | nicht prüfbare Existenz (E99): `stat`/`access` mit EIO (`strace -P`) auf Fehlermarke (vorhanden und fehlend, alle Modi × alle Endpunkte), H (`observe`/`enforce`), bestehende `<zone>.conf`/`zones.conf` und verwaiste Zonendatei im Cleanup; X7 ohne `ext-posix` (E100: alle Modi × Endpunkte, Status, CLI, `pathState()` ohne Rückfall); X8 verkürzter Read von H mit syntaktisch gültigem Präfix (`fstat` per `strace` `poke_exit` um 3 Bytes größer als der Inhalt; `observe`/`enforce` × alle Endpunkte und `system/status`, Gegenprobe ohne Injektion); Gegenprobe |
| M | Mutationsproben M01–M28; jede wird in einem eigenen Lauf mit den zugeordneten Gruppen ausgeführt und muss mindestens einen Fehlschlag erzeugen |

Ergebnisse: `as1_test.log` (eine Zeile je Fall), Mitschnitte und Golden-Daten im Ausgabeverzeichnis. Laufzeit auf ns2
etwa 30–60 Minuten für alle Gruppen.

## AS2a – `as2a_pure_test.php`, `as2a_test.py`, `as2a_as1_regression.sh`

Abnahme der Serial-Regel und der Zustandsprüfung vor der Übernahme (`docs/ARCHITECTURE_HISTORY.md`, Abschnitt 5f).

**Reine Tests** (ohne BIND, ohne Netzwerk):

```bash
php tests/agent/as2a_pure_test.php <Checkout>
```

| Gruppe | Inhalt |
|---|---|
| R | RFC-1982-Vektoren aus `tests/rfc1982_vectors.json` (Parsen, `newer`/`older`/`equal`/`undefined`, ungültige Werte mit Exception) |
| Z | Serial aus der Ausgabe von `named-checkzone` (genau eine Zeile) |
| P | strenger `dig`-Parser mit Ausgaben von BIND 9.20 (NOERROR/NXDOMAIN/REFUSED/Referral, Timeout, Verbindungsfehler, abgeschnittene und widersprüchliche Ausgaben) |
| K | Parser für `named-checkconf -px` und eindeutige Pfadauflösung (`..`, `.`, `//`, relativ ohne `directory`) |
| A | Vorrangregel der aggregierten Cleanup-Wirkung (Beispiel 3 entfernt / 1 bleibt / 1 unbekannt ⇒ `partial`) |
| L | Sperrfrist: Anfragebeginn 20 s zurück, Sperre frei ⇒ `timeout` ohne Sperrversuch, keine Sperre gehalten |
| KL | Klassifizierer im Core (E113) einschließlich aller widersprüchlichen Kombinationen und der unveränderten Einordnung ohne `effect` |

**Live-Suite** gegen die **installierte** BIND-Instanz einer Test-VM (root; kein zusätzlicher `named`, kein eigener
DNS-Port). Der Agent-Code des Prüfstands läuft als www-data über `php -S` mit einer Testkonfiguration auf das echte
`/etc/bind`; Testzonen tragen das Suffix `as2a.test` bzw. `as2a-solo.test`, Konfigurationsvarianten liegen in
`/etc/bind/named.conf.as2a`. Vorher wird `/etc/bind` unter `/root/as2a-test-<Zeit>/` gesichert; am Ende stellt die Suite
den Ausgangszustand wieder her und weist ihn nach (Gruppe Z).

```bash
python3 tests/agent/as2a_test.py --src <Checkout des Prüfstands> --ref <Checkout des Basis-Commits> --out <Ergebnisse> [--groups EKDOCTGM]
```

Die Gruppen laufen in der angegebenen Reihenfolge; K, O, C und T setzen den Bestand aus E voraus (Gruppen G und M sind
eigenständig).

| Gruppe | Inhalt |
|---|---|
| E | Matrix nach E103, Zeilen 1–11: Neuinstallation, `newer`, idempotent (kein `rename`, ein Reload), `serial_conflict`, `stale_serial`, `serial_undefined`, Datei neuer als ausgeliefert, Fall B (Datei gelöscht, Zone geladen), Rest einer gelöschten Zone, ungültige Datei mit und ohne passendes Reparaturkennzeichen, Symlink/Verzeichnis/nicht lesbar, SERVFAIL ohne Reparaturmöglichkeit; jede Ablehnung mit Nachweis „Datei, Konfiguration und DNS-Antwort unverändert“ |
| K | Konfigurationsnachweis: fremder Dateipfad mit gleicher Serial, relativer Pfad, `secondary`, zusätzliche Option, eigene `allow-query`, Pfad mit `..`, Zonenzahl weicht ab (Konfiguration ohne Reload), Widerspruch Zeile 4, `allow-new-zones` und die danach liegen gebliebene NZD-Datei, NZD im `directory`, NZF im (auch relativen) `new-zones-directory`, Views, maskierter Schlüssel nicht in Antwort oder Log |
| D | ausgelieferter Zustand: Elternzone NXDOMAIN, Delegation, Eltern-ACL (REFUSED ⇒ unknown), Kontrollzone fehlt bzw. mit eigener ACL, `system/status`, DNS-Timeout |
| O | `observe`: Serial-Gründe `would_reject` mit Übernahme, Zustandsfehler weiter abgelehnt |
| C | named vor der Prüfung gestoppt (keine Änderung), `reload_failed` und `reload_timeout` nach der Übernahme (Fenster per verzögertem `rename`; Datei bleibt, nächster Reload lädt vorwärts, keine verwaisten Prozesse), Steuerkanal vor der Prüfung blockiert, `persist_unconfirmed` mit `rollback = not_attempted`, `conf_sync`-Rollback ⇒ `effect = none`, `conf_sync` mit `reload_timeout`, Cleanup mit fünf Zonen (unveränderlich bzw. `stat` EIO) ⇒ `partial` je Zone und im Klassifizierer |
| T | Fristen: langsames `named-checkconf` (Nachweis und Preflight mit Rollback), langsames `named-checkzone` (8 s), belegte Agent-Sperre (`lock_timeout` nach etwa 16 s), T05 Reserve unterschritten bei **freier** Sperre (erster `fsync` per `strace` um 17 s verzögert ⇒ `lock_timeout`), T06–T10 `system/status` regulär, mit blockiertem `rndc`-Steuerkanal, blockiertem DNS, beidem und verzögertem `named-checkconf` (⇒ 503 bzw. `status_timeout` innerhalb der Frist), T16–T19 (E118) fehlender `fencing_mode`: alle vier Endpunkte 503 `fence_misconfigured` ohne externen Prozess, ohne Änderung und ohne Reload, T20 danach regulär, T11–T15 `system/status` fail-closed: `observe`/`enforce` ohne `posix` (`-d disable_functions=…` nur für `php -S`, wie AS1 X7) ⇒ `agent_requirement_missing`, unbekannter `fencing_mode` ⇒ `fence_misconfigured`, jeweils ohne gestarteten externen Prozess (`strace -f -e trace=execve`; T11 Gegenprobe), keine verwaisten Prozesse, jeder Aufruf in `observe`/`enforce` < 25 s |
| G | Modus `off` gegenüber dem Agenten des Basis-Commits: Neuinstallation, `conf_sync`, ungültige Zone, ältere Serial, Preflight-Fehler mit Rollback, Cleanup, Steuerkanal blockiert (ohne Frist), named gestoppt, langsames `named-checkconf`, `persist_unconfirmed` (`rollback = failed` wie bisher), `system/status` (G11), `system/status` ohne `posix` (G12, bisheriger Ablauf; G13 startet weiterhin externe Programme) – HTTP-Status, Body und Dateien identisch |
| M | Mutationsproben M01–M17 (M17 fehlender `fencing_mode` als `off`; M13 `system/status` mit unbeschränktem `rndc status`, M14 Reserve erst nach dem Sperrversuch geprüft, M15/M16 `system/status` ohne fail-closed bei unbekanntem Modus bzw. fehlendem `posix`; Halbkreis als `newer`, Vorher-Prüfung entfernt, Pfadprüfung entfernt, NZD-Prüfung entfernt, Zonenzahl ignoriert, SERVFAIL als nicht geladen, REFUSED der Elternzone akzeptiert, Rollback nach Reload-Fehler, Teilzustand als `none`, `rndc` ohne Frist, Kontrollzone mit eigener ACL akzeptiert, Reparatur ohne Hashprüfung); jede muss mindestens einen Fehlschlag erzeugen |
| Z | Rückbau: `/etc/bind` sha256- und rechtegleich, `/var/cache/bind` ohne Reste, Serials, `iptables`, `named-checkconf`, keine verwaisten Prozesse, keine Fencing-Dateien |

Hinweise aus den Messungen: `strace -P` erfasst `rename` nicht über den Zielpfad (deshalb `-e trace=rename,…`); schon
das Setzen von `allow-new-zones yes` legt `_default.nzd` an, die nach dem Abschalten liegen bleibt.

**AS1-Regression** gegen den AS2a-Prüfstand (unveränderte AS1-Suite; nur `agentPreTransferGate()` wird in einer Kopie
neutralisiert, weil die Datei-Sandbox keinen passenden BIND hat):

```bash
bash tests/agent/as2a_as1_regression.sh <Prüfstand> <Referenz-Checkout Basis> <Ergebnisse> [FSICLXGM]
```

## AS4b – `as4b_zone_verify_test.php`, `as4b_zone_verify_mutation.sh`

Endpunkt-Test für `zones/zone_verify.php` (E109).
- **Aufbau:** Der echte Endpunkt des Prüfstands läuft in einem eigenen `php-cgi`-Prozess als `www-data`. Grundlage ist
  eine Kopie von `agent/` mit Test-Konfiguration: Kopie der installierten `api_config.php` mit `fencing_mode`
  `observe` bzw. `off`, eigenem Token, ohne IP-Filter.
- **Umgebung:** gegen den installierten `named` und das echte Zonenverzeichnis, rein lesend. Kein zusätzlicher `named`,
  keine Änderung an `/etc/dnsmanager`.
- **Keine Hilfen des Harness:** keine Ersatzfunktion (`safeZoneName()`), kein Ersatz-Agent, kein `auto_prepend`. So wird
  der E2E-Befund vom 25.11.2026 erkannt, eine fehlende Einbindung von `inc/bind_utils.php`.

```bash
php tests/agent/as4b_zone_verify_test.php <Checkout> [<Zone>]       # root, z. B. ns1
bash tests/agent/as4b_zone_verify_mutation.sh <Checkout>            # Mutation und Harness-Sicherheit (ZM00–ZM03)
```

**Harness-Sicherheit (Review PR #109):**
- Installierte Checkouts verweisen mit `agent/config/api_config.php` und `api_tokens.php` per Symlink auf
  `/etc/dnsmanager/`. Der Harness übernimmt `agent/config/` daher nie und kopiert kein `cp -a`.
- Er legt nur reguläre Dateien exklusiv an (`fopen(…, 'x')`, Ersetzen über eine Temporärdatei mit `rename`) und bricht
  bei jedem anderen Symlink oder jeder Sonderdatei im Checkout vor der ersten Schreiboperation ab.
- Aus der installierten `api_config.php` werden nur ausgewählte, geheimnisfreie Pfad- und Werkzeugangaben gelesen; die
  installierte Token-Datei wird nie gelesen.
- Das Mutationsskript prüft dazu: ZM02 Symlinks auf isolierte Dummy-Dateien (Ziele byte-genau, Rechte, mtime, Inode
  unverändert), ZM03 Symlink in `agent/inc` ⇒ Preflight-Abbruch.

| Fall | Inhalt |
|---|---|
| Z00a | Sandbox nur aus regulären Dateien und Verzeichnissen (root:www-data, 0750/0640); `agent/config/` des Checkouts wird nie übernommen; Test-Konfiguration und Token sind eigene reguläre Dateien |
| Z00 | Harness definiert kein `safeZoneName()` und bindet keine Agent-Datei ein |
| Z01–Z05 | HTTP 200, kein PHP-Fehler, vollständiges Grundschema (6 Felder), Verifikationslogik erreicht (eine Runde, Konfigurationsnachweis, angefragte Zone), `verified` mit Datei-Serial = ausgelieferter Serial und Hash der verwalteten Datei |
| Z06 | Core übernimmt die Antwort als gültige Beobachtung (`AgentResponseParser::parseZoneVerify`) |
| Z07, Z08 | ungültiger Zonenname ⇒ 400 `zone_name_invalid`; Modus `off` ⇒ 409 `verification_disabled` |
| Z09 | Zonenverzeichnis (einschließlich H-Datei und Sperrdatei) byte-gleich, keine Fehlermarke |

## AS2b – `as2b_pure_test.php`, `as2b_test.py`, `as2b_as1_regression.sh`

Abnahme der Nachverifikation nach dem Reload und des Nachweises der Entfernung (`docs/ARCHITECTURE_HISTORY.md`,
Abschnitt 5g).

**Reine Tests** (ohne BIND; die Gruppen C, S, L und BU verwenden kleine Ersatzprogramme für `dig`, `named-checkconf`,
`named-checkzone` und `rndc` in einem temporären Verzeichnis und brauchen Linux, root, `setsid` und `ext-posix`):

```bash
php tests/agent/as2b_pure_test.php <Checkout> [Gruppen]
```

| Gruppe | Inhalt |
|---|---|
| B, W, P | Rundenfolge (50 ms verdoppelt bis 500 ms), Fensterende min(Reload-Ende + 10 s, TW − 1 s), Polling-Steuerung mit simulierter Uhr (keine Runde und keine Wartezeit nach dem Fensterende) |
| DL, DR | Entscheidungsmatrizen `conf_sync` und Cleanup (SERVFAIL, Timeout und Unbestimmtes nie positiv; `absent` nur mit Reload-Erfolg, K = nein und not_auth) |
| F | Endergebnis nach R3/R4 (letzte vollständige Runde; unvollständige Runde ersetzt sie nicht; `still_served` bei K = ja nie aus Runde 1) |
| N | Zonennamen aus dem Konfigurationsnachweis (eindeutig, Großbuchstaben, Punkt am Ende, fremder Pfad, unbestimmbar) |
| E | E128: `dnsIsManagedPathOf`, K mit dem Pfad der Anfrage (Großbuchstaben, Punkt, beides; abweichende Schreibweise, fremde Zone, fremdes Verzeichnis, doppelter Eintrag), Namen verwaister Dateien (aufgelöst, abweichend, zwei Anweisungen auf dieselbe Datei, fremde Zone), verwaltete Kontrollzone in anderer Schreibweise (E01–E21); Review: Klassen CH/HS mit derselben Datei, eindeutige IN-Zuordnung, mehrere abschließende Punkte, ungültige Pfadidentität einer nicht konfigurierten Zone (E22–E28); Nachreview E159: Referenzzählung, nicht auflösbare `file`-Pfade (`..`, `.`, `//`, relativ ohne `directory`) ⇒ unvollständig, Entfernungsnachweis `verifyRemovalDecide` (E29–E38); E160–E164: vollständiger Vergleich ohne Maskierung (ACL, Key, Logging, Geheimnis gleicher Länge, Zonenoption, Reihenfolge), Sentinel-Zuordnung, Dateiidentität, Anweisungstexte (E39–E45), relativer `file`-Pfad gegen `directory` (E46), nicht auflösbare `journal`-Pfade (E47/E48) |
| C | Kontrollzonen-Speicher: eine Abfrage je Runde für mehrere Zonen, neue Runde bzw. anderer Nachweis ⇒ neue Abfrage, ohne Speicher wie bisher; `control_queries` zählt nur tatsächlich gestartete dig-Prozesse der Kontrollabfrage (Kontrollzone fehlt, eigene ACL, verwaltet bzw. nicht prüfbar ⇒ keine Abfrage, 0; Prozess wegen der Frist nicht gestartet ⇒ 0; gestartet mit Zeitüberschreitung ⇒ 1) |
| S | Abschnittsfrist in `proc.php` (Prozessabbruch, Verschachtelung, Wiederherstellung, nie über TW) |
| L | Abläufe `verifyLoaded()`/`verifyRemoved()` mit Antwortfolgen (mehrere Runden, R4, K vorübergehend, kein Übertrag über Runden, Reload gescheitert) |
| BU | Vorabnachweis: Restzeit knapp unter/über 20 s, größter Verbrauch innerhalb der Obergrenzen, hängender Nachweis, späte Sperre; Restzeit danach ≥ 9 s |
| PT | B-M1-1 (rein): vorübergehende Gründe der Vorher-Prüfung (E166, abschließende Vektoren) und Fensterende (E167) |
| PQ | B-M1-1: `dnsPreTransferCheck()` mit deterministischen Antwortfolgen (Ersatz-`dig`/-`rndc`, eigener Prozess mit gesteuerter Restzeit): Annahme erst nach eindeutiger Runde, dauerhaftes SERVFAIL ⇒ 503 am Fensterende mit Reserve, `connection refused` bzw. `rndc status` ≠ 0 ⇒ sofort 503, Serial-Entscheidung beendet das Polling (409 ohne weitere Runde), Normalfall eine Runde, neue Zone mit eigener Kontrollabfrage je Runde, K mit frischem Nachweis, Restzeit zu knapp ⇒ eine Runde, unvollständige Runde ⇒ keine Annahme, observe-Semantik |

**Live-Suite** gegen die installierte BIND-Instanz (wie AS2a über `php -S` mit dem Agent-Code des Prüfstands; Hilfsfunktionen
aus `as2a_test.py`; Testzonen `*.as2b.test`/`*.as2b-solo.test`; Sicherung unter `/root/as2b-test-<Zeit>/`):

```bash
python3 tests/agent/as2b_test.py --src <Checkout des Prüfstands> --out <Ergebnisse> [--groups VNREBM]
```

| Gruppe | Inhalt |
|---|---|
| V | `conf_sync` ⇒ `verified`: neue Zone, Änderung, Unterzone, Zone mit 300 000 RR (nach Ladeabschluss), nach abgelehntem `zone_sync` (gegen die verwaltete Datei), `observe`; Antwortvertrag und Klassifizierung unverändert |
| N | ohne positiven Nachweis: Datei ungültig bzw. fehlt, andere Serial (`serial_differs` am Fensterende), SERVFAIL, K strukturell, DNS blockiert, Reload gescheitert (keine Abfrage), abweichende Schreibweise der verwalteten Datei (N08, seit E128) |
| E | E128: je Namensform (Großbuchstaben, abschließender Punkt, beides, Reverse mit Großbuchstaben) Erst- und Folgeveröffentlichung über `zone_sync` (enforce, observe), `conf_sync` und `zone_verify` ⇒ `verified`; abweichende Schreibweise der Anfrage und `x.test`/`x.test.` weiter fail-closed (503 `served_state_unknown`, `conf_sync` abgewiesen); unzulässiger Name 400; Cleanup löst die Namen auf ⇒ `absent`; E10–E13 (E159): nicht eindeutig zugeordnet, gemischt, nicht eingebunden mit fremder Anweisung, weitere Anweisung der Klasse CH ⇒ nichts entfernt (409 `orphan_unresolved` bzw. `cleanup_incomplete`); E14: nicht eingebunden und nicht referenziert ⇒ entfernt (Regel b); E15: eingebundene `.conf` ohne Anweisung, fremde Anweisung nutzt `db.<base>` ⇒ nichts entfernt, `zones.conf` wiederhergestellt; E16: gemischt, Include-Liste = bisherige ohne den entfernten, keine Neueinbindung; E17: fremde Anweisungen mit `file`-Pfad über `..` bzw. `/./` (von BIND geladen) ⇒ nichts entfernt; E18–E28 (E160–E164): verschachtelter Include, Include außerhalb von zones.conf, Glob ⇒ `orphan_still_included`; weitere Anweisung, Geheimnis gleicher Länge ⇒ `config_change_unexpected`; Symlink, Hardlink ⇒ `file_identity_shared`; fremder Eigentümer ⇒ `orphan_file_unsupported`; gemischt mit Runde 2; Glob über den Wiederherstellungsbereich; Wiederherstellung am Endpunkt (vor/nach dem Festschreibpunkt, Modus off, Konflikt); E29 relativer `file`-Pfad über Symlink ⇒ `file_identity_shared`; E30 Symlink am Kandidatenpfad ⇒ `orphan_file_unsupported`, Ziel unverändert |
| R | Cleanup: `absent` ohne/mit Elternzone (eine Runde, eine Kontrollabfrage), große Zone, Zone weiter konfiguriert, Reload gescheitert (`still_served`, nie `absent`), Kontrollzone fehlt (keine Kontrollabfrage gezählt), abweichende Schreibweise ⇒ `zone_name_unresolved` (R06, seit E128; vorher Großbuchstaben), DNS blockiert, 30 Zonen mit gemeinsamem Fenster |
| B | Zeitbudget: Restzeit beim Sperrerwerb knapp unter/über 20 s (Sperre extern gehalten), größter Verbrauch des Vorabnachweises, hängender Vorabnachweis, späte Sperre mit blockiertem DNS, Sperre während der Nachverifikation gehalten; B99 jeder Aufruf < 25 s |
| M | Mutationsproben MV01–MV49 (B-M1-1: MV42 REFUSED vorübergehend, MV43 Fenster ohne Reserve, MV44 K aus früherer Runde, MV45 Polling trotz Entscheidung, MV46 `connection_refused` vorübergehend, MV47 Wiederholung ohne frischen Nachweis, MV48 `rndc status` nicht auswertbar vorübergehend, MV49 unvollständige Runde nicht verworfen; E160–E164: MV34 ohne Sentinel, MV35 maskierter Vergleich, MV36 ohne Dateiidentität, MV37 ohne Wiederherstellung am Anfang, MV38 Sicherung ohne Kopfzeile, MV39 Symlink-Prüfung nur am aufgelösten Pfad, MV40 ohne relative `file`-Pfade, MV41 nicht auflösbare `journal`-Pfade als vollständig; E128: MV20 K mit normalisiertem Pfad, MV21 Namensauflösung ohne Pfad, MV22 Pfadprüfung entfernt, MV23 Identitätsprüfung entfernt, MV24 Kontrollzone, MV25 Löschen trotz nicht eindeutiger Zuordnung, MV26 Löschen nicht eingebundener Verwaister, MV27 Eindeutigkeit nur über IN, MV28 mehrere abschließende Punkte, MV29 fehlender Nachweis wie „nicht referenziert“, MV30 ohne Herkunftsnachweis, MV31 unvollständige Referenzen als vollständig, MV32 zones.conf aus den behaltenen .conf, MV33 ohne Vergleich der effektiven Konfiguration; MV25/MV26/MV29 schalten den Herkunftsnachweis mit ab, damit die Vorab-Entscheidung isoliert geprüft wird; MV09 an E156 angepasst); je Mutation das zugeordnete Live-Szenario und die zugeordneten reinen Gruppen gegen die mutierte Kopie; mindestens ein Fehlschlag erforderlich |
| Z | Rückbau wie AS2a (Z01–Z08) |

**AS1-Regression** gegen den AS2b-Prüfstand: wie AS2a, zusätzlich werden die AS2b-Einstiegspunkte (`agentVerifyLoaded`,
`agentCleanupNames`, `agentVerifyRemoved`) in der Kopie ersetzt („unknown ohne Abfrage“; seit E159 bildet der Ersatz von
`agentCleanupNames` den Nachweis der Sandbox nach: eingebundene `.conf` ⇒ Name, nicht eingebundene ⇒ unreferenziert;
`agentRemovalProof` meldet „bestätigt“, da der Entfernungsnachweis den echten BIND voraussetzt; Journal, Sicherungen,
Sentinels, Festschreibpunkt und Wiederherstellung (E160/E163) laufen dagegen unverändert: Nach jedem Abbruch bzw. Fehler
führt der Harness die Wiederherstellung wie der nächste Agent-Aufruf aus (`e160_recover_cli.php`) und verlangt in
observe/enforce einen eindeutigen alten oder neuen Zustand; Gruppe R bricht die Wiederherstellung selbst an jedem
Systemaufruf ab; Gruppe S prüft mit `--e160` den Verzeichnis-fsync der zones.conf vor dem Festschreibpunkt; Mutationen
M30 ohne Festschreibpunkt, M31 Rückführung ohne zones.conf, M32 ohne Verzeichnis-fsync vor dem Festschreibpunkt, M33
Wiederaufnahme ohne dauerhafte Bestätigung des Festschreibpunkts; Gruppe R prüft dazu einen scheiternden Verzeichnis-fsync
des Journals bei der Wiederaufnahme).
`as2a_as1_regression.sh` ersetzt nur `agentPreTransferGate`; gegen einen Stand ab E159 behält deren Cleanup in der
Sandbox ohne BIND alle Verwaisten – für AS2b-Stände ist `as2b_as1_regression.sh` maßgeblich:

```bash
bash tests/agent/as2b_as1_regression.sh <Prüfstand> <Referenz-Checkout Basis> <Ergebnisse> [FSICRLXGM]
```

Die AS2a-Live-Suite läuft unverändert gegen den AS2b-Prüfstand (`--ref` = Basis-Commit für den `off`-Vergleich G). Für die
AS1-Gruppe G (und die darüber erkannten Mutationen M15/M29) muss die Referenz ein Stand **vor** E118 sein (fehlender
`fencing_mode` = `off`, z. B. `81ccd70`); mit einer Referenz ab E118 weicht bereits der Referenzlauf ab.

**B-M1-1-Live-Tests** (`bm11_test.py`, root, gegen die installierte BIND-Instanz; Sicherung und Rückbau wie AS2b): L1 20
kontrollierte Läufe – große Zone (300 000 RR) per `rndc reload` laden, sofort `zone_sync` einer unbeteiligten Zone ⇒ 0
Ablehnungen (Ausfälle unbeteiligter Zonen sind nach M1 selten; Überschneidungen werden gezählt); L1b 20 Läufe mit
nachweisbarer Überschneidung – neue große Zone hinzufügen, SERVFAIL abwarten, Datei durch eine kleine mit derselben Serial
ersetzen (BIND lädt den geöffneten Inhalt weiter), sofort `zone_sync` dieser Zone ⇒ 0 Ablehnungen, Runden > 1; L2 große
Zone selbst während ihres Neuladens (BIND liefert dabei den alten Stand aus); L3 neue Zonen ohne Elternzone; L4 `named`
gestoppt ⇒ sofort 503; L5 dauerhaft SERVFAIL ⇒ 503 nach ≤ 6 s; L6 späte Sperre ⇒ eine Runde; L7 veraltete Serial ⇒ 409;
B99 < 25 s. Mit `--gegenprobe` gegen den Basisstand: Ablehnungen in L1b (Zeile 3, vorübergehender Grund) bzw. sofortige
Ablehnung in L5 (Nachweis der Reproduktion):

```bash
python3 tests/agent/bm11_test.py --src <Prüfstand> --out <Ergebnisse> [--gegenprobe] [--runs 20]
```

**E160/E163-Funktionstest** ohne BIND (Temp-Verzeichnis, root): Beginn und Voraussetzungen, jeder Zwischenzustand vor und
nach dem Festschreibpunkt, Idempotenz, erneuter Abbruch, Konflikte (fail-closed ohne Änderung), Rechte und Gruppe, Format
der Hilfsdateien, Symlink am Kandidatenpfad, Basisname `zones`, zones.conf nicht im festgeschriebenen Stand (R01–R30):

```bash
php tests/agent/e160_recovery_test.php <Checkout>
```

Testhilfen (kein Bestandteil des Agenten): `e160_recover_cli.php` führt die Wiederherstellung eines Agent-Baums unter
der Agent-Sperre aus (AS1-Harness, Live-Rückbau), `e160_crash_state.php` stellt den Zustand eines abgebrochenen Cleanups
vor bzw. nach dem Festschreibpunkt her (Live-Tests E28, MV37).

**Stufentest** über den installierten Core (`as2b_stage.php`, als www-data auf dem Core-System):

```bash
php tests/agent/as2b_stage.php /usr/share/dnsmanager publish-all
php tests/agent/as2b_stage.php /usr/share/dnsmanager publish-zone <Zone> [Sperr-Wartezeit]
php tests/agent/as2b_stage.php /usr/share/dnsmanager conf-sync <Servername> <Zone>
php tests/agent/as2b_stage.php /usr/share/dnsmanager cleanup <Servername>
```
