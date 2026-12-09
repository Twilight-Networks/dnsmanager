# DNS Manager – Änderungshistorie, Versionsstände, Discard und Restore: Architektur

Stand: 07.12.2026 · Architektur AP1/H1 (Basis `6e8133c`) · umgesetzt bis Meilenstein H2d (Basis `14a4018`) · AS0 geprüft, AS1 (Agent-Fencing) umgesetzt, AS2a (Serial-Regel, Zustandsprüfung) umgesetzt, AS2b (Nachverifikation, Nachweis der Entfernung) umgesetzt, AS3 (Migration 006) umgesetzt, AS4a (Migration 007, Kompatibilitätsbrücke) umgesetzt, AS4b umgesetzt, AS5 (Serial-Strategie, Migration 008) umgesetzt und in allen Stufen abgenommen, E128 und B-M1-1 umgesetzt, AS6 (gestufte Einführung bis `enforce`) abgenommen 04.12.2026, AS7 (Abschlussdokumentation) · Meilenstein AS (Agent-Sicherheit) mit der Abnahme von AS7 abgeschlossen · H3a (Konzeption) abgeschlossen, H3b (History Read Services) umgesetzt, H3c1 (Faktenleser und Publish History) umgesetzt, H3c2 (Synchronisationsevaluator, rollenbezogene Projektion, gebündelte Übersicht) umgesetzt

## 0. Status und Geltung

- **Dieses Dokument beschreibt eine freigegebene Architekturentscheidung.** Umgesetzt sind die Meilensteine **H2a**
  (Abschnitt 5a: History-Grundtabellen mit Migration 002, `SchemaCheck`-Erweiterung,
  `ZoneStateSnapshot`/`ZoneSnapshotDiff`/`ZoneSnapshotReader`, Baseline-Initialisierung) und **H2b** (Abschnitt 5b:
  `ZoneHistoryRecorder` in allen DNS-relevanten Schreibpfaden, Drift, Lazy-Baseline, Zonenlöschung,
  `history_dependencies` mit Migration 003) und **H2c** (Abschnitt 5c: `audit_events` mit Migration 004,
  `AuditPolicy`/`AuditRecorder` in allen Verwaltungspfaden) und **H2d** (Abschnitt 5d: Publish-Journal mit Migration 005,
  `PublishLedger`, Hash-Verträge, strukturierte Zielergebnisse) sowie aus Meilenstein AS das Arbeitspaket **AS1**
  (Abschnitt 5e: Agent-Fencing mit Höchststand, Write-ahead-Fehlermarke, Fencing-Domäne, Modi off/observe/enforce,
  lokale CLI, dauerhafte Dateioperationen) und **AS2a** (Abschnitt 5f: RFC-1982-Serial-Regel, Konfigurations- und
  DNS-Zustandsprüfung vor der Übernahme, Fristen, Wirkungsangabe `effect`, Klassifizierung im Core) und **AS2b**
  (Abschnitt 5g: Nachverifikation nach dem Reload in `conf_sync`, Nachweis der Entfernung im Cleanup, Polling mit
  Zeitbudget), **AS3** (Abschnitt 5h: Migration 006), **AS4a** (Abschnitt 5i: Migration 007) und **AS4b** (Abschnitt 5j:
  Fencing-Domäne und -Token im Core, Laufprüfung vor jedem Agent-Aufruf, Restore-Abgleich, Auswertung der Agent-Antworten,
  `zone_server_verification`, `zone_verify` im Monitoring) und **AS5** (Abschnitt 5k: RFC-1982-Serial-Strategie im
  Core, Serial-Referenzen mit Migration 008, Write-ahead, administrative Referenzen), dazu E128 (Abschnitt 5l) und
  B-M1-1. Die betriebliche Einführung bis `enforce` auf beiden Agenten der Testinstallation ist mit **AS6** abgenommen
  und mit **AS7** dokumentiert (Abschnitt 5m); damit ist der Meilenstein AS abgeschlossen. Aus H3 ist **H3b**
  umgesetzt (Abschnitt 5n: History Read Services ohne Oberfläche) und **H3c1** (Abschnitt 5o: Faktenleser und Publish
  History ohne Oberfläche und ohne Zustandsableitung). **H3c2** ist umgesetzt (Abschnitt 5p: Synchronisationsevaluator,
  rollenbezogene Projektion und gebündelte Übersicht ohne Oberfläche). **H3d** (globale History-Oberfläche, Web-Adapter
  und Seiten ohne Core-Änderung, Abschnitt 5n „H3d“ und [`docs/ui/H3D.md`](ui/H3D.md)) ist umgesetzt und gemergt.
  **H3e** (zonenbezogene History-Einstiege und Synchronisationsstatus, rein lesend, ohne Core-Änderung,
  [`docs/ui/H3E.md`](ui/H3E.md)) ist umgesetzt und zur Prüfung vorgelegt. Alle übrigen hier beschriebenen Klassen und
  Abläufe (H3f, H4, H4b, H5 und R) existieren im Code noch nicht.
- Freigabe: AP1/H1 am 18.11.2026 durch Thomas – Variante C (Hybridmodell aus Audit-Historie, unveränderlichen
  Zonenrevisionen mit Snapshots und separatem Publish-Journal) einschließlich der im H1-Review vereinbarten Korrekturen
  (Abschnitte 8–13) und der Entscheidungen E8, E10 und E17. Zu E15/E16 ist nur die Anforderung festgelegt, 32-Bit-Serials
  ohne Vorzeichen zu unterstützen; Serial-Strategie und Migration der bestehenden Spalte `zones.soa_serial` werden im
  Meilenstein AS entschieden.
- **Verbindlich** sind Begriffe, Zustandsdefinitionen, Invarianten (I-…, F-…, R-…) und die Meilensteinfolge.
  Tabellen- und Spaltennamen, Schnittstellensignaturen und Codes sind **Entwurf** und werden im jeweiligen Meilenstein
  festgelegt. Ausdrücklich offene Punkte sind mit **[offen]** gekennzeichnet und in Abschnitt 20 gesammelt.
- Jede Abweichung von einer Invariante in einem späteren Meilenstein erfordert eine dokumentierte, freigegebene
  Änderung dieses Dokuments.
- Bezug: Core-Architektur und Lock-Regeln in [`ARCHITECTURE_CORE.md`](ARCHITECTURE_CORE.md); Agent-TLS in
  [`AGENT_TLS.md`](AGENT_TLS.md).

## 1. Ziele und Nicht-Ziele

**Ziele**
- Lückenlose, atomar mit der Fachänderung gespeicherte Historie aller fachlich relevanten Änderungen.
- Unveränderliche Versionsstände (Revisionen) des DNS-Inhalts je Zone.
- Nachvollziehbarer Veröffentlichungsstand je Zone und je Zielserver, ohne dass ein veralteter Publish-Erfolg einen
  neueren Stand als veröffentlicht ausweist.
- Discard: Verwerfen des gesamten, nachweislich unveröffentlichten Stands einer Zone ohne erneutes Publish.
- Restore: Wiederherstellen eines historischen Inhalts als neue Revision mit anschließender Veröffentlichung.

**Nicht-Ziele**
- Vollständiges Event-Sourcing (Zustand nur aus Ereignissen rekonstruiert).
- Änderung bestehender Web-Verträge, Publish-Semantik (`changed`/`bind_dirty`) oder Lock-Reihenfolge außerhalb der
  hier beschriebenen Erweiterungen.
- Automatische Löschung historischer Daten (E8; Retention ist eine spätere Erweiterung).
- Wiederherstellung gelöschter Zonen (E11).

## 2. Ausgangslage (Code-Stand `6e8133c`, Analyse H1)

- Es gibt weder Historie noch persistierten Veröffentlichungsstand. Der Publish-Zustand besteht aus
  `zones.changed` und `system_status.bind_dirty` (0/1/2, `PublishService.php`). Die Tabelle `deployments` ist im
  Schema vorhanden, wird aber nirgends verwendet.
- Jede DNS-relevante Mutation läuft in einer Transaktion unter `zones … FOR UPDATE` und endet mit
  `ZoneBuildBackend::validateAndFlag()` bzw. `rebuildNsGlueAndFlag()` (`changed = 1`); Ausnahme `deleteZone`
  (`bind_dirty = 1`). Schreibstellen: `ZoneService`, `RecordService` (inkl. AutoPTR in eigener Transaktion T2),
  `ServerService::updateServer`, `DyndnsAccountService::updateAccount/deleteAccount`, `DyndnsUpdateService::update`,
  `BindZoneBuildBackend`.
- Der Generator liest die Zone in eigener Transaktion unter Zonensperre und schreibt die SOA-Serial **vor** der
  Verteilung fest (`bind_file_generator.php`). Die Verteilung läuft im Autocommit je Server; Ergebnisse je Server
  werden nur als Fehlertexte gemeldet.
- Agent: `zone_sync` übernimmt die Datei nach `named-checkzone` und `named-checkconf`-Preflight atomar per `rename()`
  und führt `rndc reload` aus; das Reload-Ergebnis wird **nicht** ausgewertet, die Antwort ist immer `success`.
  Weder Serial noch Ordnungsmerkmal werden übertragen oder geprüft.
- Systemrecords (`records.server_id IS NOT NULL`) werden bei jedem NS-/Glue-Neuaufbau gelöscht und neu angelegt
  (instabile IDs). Zonenlöschung entfernt `records`, `zone_servers`, `user_zones`, `dyndns_accounts` per FK-Cascade.

## 3. Begriffe

| Begriff | Definition |
|---|---|
| **Änderungsmenge** (change set) | Eine committete Fachtransaktion mit Akteur, Kanal und Operation. Kann mehrere Zonen betreffen (z. B. Serverumbenennung, DynDNS-Zonenwechsel). |
| **Revision** | Unveränderlicher, vollständiger DNS-relevanter Zustand einer Zone nach dem Commit einer Änderungsmenge, die diesen Zustand geändert hat. Identität `(zone_id, revision_no)`, `revision_no` je Zone monoton. |
| **Snapshot** | Kanonische, vollständige Darstellung des DNS-Inhalts einer Revision; inhaltsadressiert über `content_hash`. |
| **DNS-Inhalt** | Zonenfelder `name`, `type`, `ttl`, `prefix_length`, `soa_ns`, `soa_mail`, `soa_refresh`, `soa_retry`, `soa_expire`, `soa_minimum`; alle Records (`name`, `type`, `content`, `ttl`, Systemkennzeichen/Serverbezug); Serverzuweisung (`server_id`, `is_master`). **Nicht** enthalten: `soa_serial`, `changed`, `created_at`, Beschreibung, `allow_dyndns`. |
| **Audit-Ereignis** | Fachlich relevante, committete Änderung mit oder ohne DNS-Wirkung (Entität, Aktion, geschwärzte Feldänderungen). |
| **Publish-Lauf** | Ein Aufruf von Publish All bzw. Publish Zone unter dem Advisory-Lock; seine ID ist der Fencing-Token. |
| **Publish-Versuch** | Generierung einer Zone innerhalb eines Laufs (Revision, Hashes, Serial) samt Ergebnissen je Zielserver. |
| **Zielserver** | Aktuell aktiver und der Zone zugewiesener Server. |
| `content_hash` | Hash des Snapshots (fachliche Gleichheit, Historie). |
| `render_hash` | Hash der vom Generator erzeugten Zonendatei mit maskierter SOA-Serial. |
| `file_hash` | Hash der erzeugten Zonendatei einschließlich Serial (Byte-Gleichheit). |
| `conf_hash` | Hash der je Server erzeugten Zonenkonfiguration. |

Alle Hashes sind SHA-256 über einen versionierten, kanonischen Vertrag (Muster `ZoneEditVersion`). Eine Änderung der
Kanonisierung erfordert eine neue Vertragskennung.

## 4. Architekturentscheidung

**Variante C (Hybrid), freigegeben.** Je Zone und Änderungsmenge entsteht eine Revision mit vollständigem,
inhaltsadressiertem Snapshot und berechnetem Diff; fachliche Ereignisse ohne DNS-Wirkung werden als Audit-Ereignisse
gespeichert; ein separates Publish-Journal hält Läufe, Versuche und Ergebnisse je Zielserver fest.

Verworfen:
- **A – Audit-Log mit Snapshots ohne Deduplizierung/Journal:** löst Veröffentlichungsstand und Discard nicht.
- **B – Ereignisbasierte Rekonstruktion:** Erfassung an jeder Schreibstelle inkl. Cascades und Neuaufbau nötig;
  eine Lücke verfälscht alle Folgezustände; Restore/Discard nur per Replay.

Begründung: generische Erfassung unabhängig vom Aufrufpfad, Discard/Restore ohne Replay, überprüfbare Verbindung von
Revision und Veröffentlichung über Hashes. Erhobene Datenmengen auf der Testumgebung (18.11.2026): 6 Zonen mit 2–14
Records, höchstens etwa 1 KB je Zone – vollständige Snapshots sind unkritisch.

## 5. Datenmodell (Entwurf)

Grundsätze:
- Historientabellen haben **keine FK-Cascade auf `zones`**; die Historie gelöschter Zonen bleibt erhalten.
  Zonen-IDs werden nicht wiederverwendet (persistentes `AUTO_INCREMENT`, MariaDB 11.8).
- Keine Geheimnisse: Snapshots und Audit-Ereignisse werden ausschließlich über Spalten-Whitelists gebildet.
- Serial-Spalten in neuen Tabellen nehmen den vollen 32-Bit-Bereich ohne Vorzeichen auf (`INT UNSIGNED`);
  Fencing-Token/Lauf-IDs `BIGINT UNSIGNED` (Vorgabe für H2a, Detail E15/E16).
- Keine automatische Löschung (E8).

| Tabelle | Zweck | Wichtige Spalten / Schlüssel |
|---|---|---|
| `history_change_sets` | Klammer je Fachtransaktion | id, created_at (µs), operation, actor_type (user / dyndns_account / system), actor_user_id, actor_label (Benutzername zum Zeitpunkt), actor_dyndns_account_id, channel, correlation_id; IDX(created_at), IDX(actor_user_id, created_at) |
| `zone_snapshots` | inhaltsadressierte Snapshots | PK hash, contract, payload (kanonisches JSON), record_count |
| `zone_revisions` | Revisionen | id, zone_id, zone_name, revision_no, change_set_id, kind (baseline / create / change / discard / restore / delete / drift), snapshot_hash, content_hash, source_revision_no, diff_summary; UNIQUE(zone_id, revision_no) |
| `zone_history_state` | Head je Zone | PK zone_id, head_revision_no, head_hash, tracking (tracked / baseline_unverified), deleted_at; nur unter `zones X` geändert |
| `history_dependencies` | zonenübergreifende Abhängigkeiten | (change_set_id, zone_id, record_key) → (dep_change_set_id, dep_zone_id, dep_record_key), kind (auto_ptr, …) |
| `audit_events` | fachliche Ereignisse | id, change_set_id, entity_type, entity_id, entity_label, action, changes (JSON, geschwärzt) |
| `publish_runs` | Läufe (= Fencing-Token) | id, kind (all / zone), full_rebuild, connection_id, started_at, finished_at, status |
| `zone_publish_attempts` | Versuche | id, run_id, zone_id, revision_no, content_hash, render_hash, file_hash, soa_serial, generated_at, outcome (NULL = offen) |
| `zone_publish_targets` | Ergebnis je Ziel | PK(attempt_id, server_id), server_name, zone_sync / conf_sync (sending / ok / failed / rejected), conf_hash, agent_serial, agent_file_hash, reload_ok, error_code, error_detail (gekürzt, bereinigt) |
| `publish_cleanup_results` | Cleanup je Server | run_id, server_id, status |
| `zone_server_verification` | geladener Stand (L3, nach AS) | umgesetzt mit AS3, endgültige Struktur Abschnitt 5h |

`record_key` ist der Inhaltsschlüssel `(name, type, content)`, nie die Record-ID.

## 5a. Festlegungen H2a (umgesetzt)

**Umfang (E18):** Migration 002 legt nur `history_change_sets`, `zone_snapshots`, `zone_revisions` und
`zone_history_state` an. `history_dependencies` folgt mit H2b, `audit_events` mit H2c, das Publish-Journal mit H2d,
`zone_server_verification` mit AS – jeweils mit eigener Migration. Keine Serial-Spalten (E15/E16 bleiben offen).

**Tabellen (E19, E20)** – maßgeblich sind `sql/migrations/002_history_foundation.sql` und die Strukturerwartung in
`web/inc/app/SchemaCheck.php`:

| Tabelle | Festlegung |
|---|---|
| `history_change_sets` | `id` BIGINT UNSIGNED; `created_at` DATETIME(6); `operation` VARCHAR(64) ascii; `actor_type` ENUM(user, dyndns_account, system); `actor_user_id`, `actor_dyndns_account_id` INT NULL; `actor_label` VARCHAR(64) NULL; `channel` VARCHAR(16) ascii; `correlation_id` CHAR(36) NULL; CHECK Akteurart ↔ Akteurfelder (DynDNS-Konto ohne Label, §16); IDX `created_at`, `(actor_user_id, created_at)`, `correlation_id` |
| `zone_snapshots` | PK `content_hash` CHAR(64) ascii_bin (= `content_hash` aus Abschnitt 3; eine separate `snapshot_hash`-Spalte entfällt); `contract`; `payload` LONGTEXT utf8mb4_bin mit CHECK `JSON_VALID`; `record_count` INT UNSIGNED; CHECK Hashformat |
| `zone_revisions` | `id` BIGINT UNSIGNED; `zone_id` INT (Typ von `zones.id`, ohne FK); `zone_name`; `revision_no` INT UNSIGNED ≥ 1; FK `change_set_id`, FK `content_hash` → `zone_snapshots`; `kind` ENUM(baseline, create, change, discard, restore, delete, drift); `source_revision_no`; `diff_summary` (JSON, nur Feldnamen und Zähler); UNIQUE `(zone_id, revision_no)` |
| `zone_history_state` | PK `zone_id`; `head_revision_no`, `head_hash`; `tracking` ENUM(tracked, baseline_unverified); `deleted_at`; FK `(zone_id, head_revision_no, head_hash)` → `zone_revisions (zone_id, revision_no, content_hash)`: Head und Hash sind damit konsistent erzwungen |

Fremdschlüssel nur innerhalb der Historie, alle `RESTRICT`; keine Fremdschlüssel auf Fachtabellen.

**Snapshot-Vertrag `zs1` (E21)** – `ZoneStateSnapshot`, rein:
- Kanonisches JSON mit fester Schlüsselreihenfolge: `contract`; `zone` (`name`, `type`, `ttl`, `prefix_length`,
  `soa_ns`, `soa_mail`, `soa_refresh`, `soa_retry`, `soa_expire`, `soa_minimum`); `servers` als Paare
  `[server_id, is_master]` aufsteigend; `records` als Tupel `[name, type, content, ttl, server_id]`.
- `json_encode` mit `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`, ohne Leerraum; `content_hash` = SHA-256 (hex,
  klein) über die Payload-Bytes.
- Records als Multimenge (Duplikate bleiben), Sortierung nach Bytes über `name`, `type`, `content`, dann `ttl` und
  `server_id` (NULL zuerst). Werte wie gespeichert (kein Trimmen, keine Änderung der Schreibweise); NULL, "" und 0
  unterscheidbar; Ganzzahlen streng geprüft; ungültiges UTF-8 ist ein Fehler.
- Whitelist: nur die genannten Felder. Nicht enthalten sind Zonen-ID (Deduplizierung), `soa_serial`, `changed`,
  `created_at`, Beschreibung, `allow_dyndns`, Record-IDs, Servernamen und -adressen, DynDNS-Bezug.
- `fromPayload()` akzeptiert nur exakt kanonische Payloads. Der Vertrag ist über einen eingefrorenen Testvektor
  gesichert; jede Änderung erfordert eine neue Kennung.

**Diff (E22)** – `ZoneSnapshotDiff`, rein: Zonenfelder, Serverzuweisung (hinzugefügt, entfernt, Master geändert) und
Records über den Inhaltsschlüssel `(name, type, content)` als Multimenge: zuerst exakt gleiche Einträge paarweise
entfernt, verbleibende Einträge desselben Schlüssels in kanonischer Reihenfolge als `changed` (TTL/Serverbezug)
zugeordnet, Überschuss als `added`/`removed`. Deterministisch; `summary()` nur mit Feldnamen und Zählern.

**Leser (E23)** – `ZoneSnapshotReader::lockAndRead()`: nur in offener Transaktion; `zones … FOR UPDATE`, danach
Serverzuweisung und Records ausschließlich sperrend (`LOCK IN SHARE MODE`). Sperrende Lesevorgänge erzeugen keinen
Read-View und sehen den neuesten bestätigten Stand; das Ergebnis ist unter REPEATABLE READ mit
`innodb_snapshot_isolation = 1` und unter READ COMMITTED gleich, Fehler 1020 kann aus ihnen nicht entstehen.

**Baseline (E24)** – `HistoryBaselineService` und `web/scripts/history_baseline-cli.php` (`--check`, `--dry-run`,
`--apply`): Schema fail-closed → Advisory-Try-Lock `dnsmanager_publish_all` → je Zone (aufsteigend) eigene Transaktion:
`zones` X → Snapshot sperrend lesen → `zone_history_state` nicht sperrend lesen (nur unter der Zonensperre geändert;
keine Gap-Sperre auf fehlende Zeilen) → vorhandener Head: überspringen; Revisionen ohne Head: Abbruch → Snapshot
inhaltsadressiert speichern (vorhandener Payload muss byte-identisch sein) → Änderungsmenge `migration.baseline`
(Akteur `system`, Kanal `cli`, Lauf-UUID als `correlation_id`) → Revision 1 `baseline` → Head `baseline_unverified` →
Commit. Keine Schreibvorgänge an Fachtabellen, Serials, `changed`, `bind_dirty` oder Agenten; ein ausstehender Stand
bleibt ausstehend. Abbruch rollt die laufende Zone vollständig zurück; ein erneuter Lauf setzt fort.

**SchemaCheck (E25)** – prüft zusätzlich die vier Tabellen vollständig (Tabellenart, Engine, Spalten, Indizes,
Fremdschlüssel, CHECK-Bedingungen mit normalisiertem Ausdruck) und ist fail-closed für Login und Session-Revalidierung. Dieselbe
Erwartung nutzt das Migrationsskript; es gibt nur eine Definition.

**Migration (E26, E27, E28)** – siehe `sql/migrations/README.md`: vollständiger Struktur-Preflight aller vorhandenen
History-Tabellen vor der ersten DDL (Abweichung ⇒ Exit 2 ohne Änderung); technischer Abbruch während der DDL ⇒ Exit 3,
angelegte Tabellen bleiben, Wiederanlauf deterministisch. Ein Code-Rollback löscht keine History-Daten; `DROP TABLE` nur
als freigegebene, datenverlustbehaftete Sondermaßnahme mit Sicherung. Reihenfolge: Migration → Code → Baseline (die
Initialisierungs-CLI ist Teil des Codes; H2a nutzt die Historie zur Laufzeit nicht).

## 5b. Festlegungen H2b (umgesetzt)

**Bausteine (E29, E30)** – `web/inc/app/history/`:
- `ZoneHistoryRecorder`, eine Instanz je Fachtransaktion. Ablauf im Service: `ensureHeads()` **vor** der Transaktion
  → Transaktion mit Berechtigungs- und **allen** Zonensperren → `open()` → `beginZones()` bzw. `zoneCreated()` →
  Fachänderung (`zoneDeleting()` vor `DELETE FROM zones`) → `finish()` unmittelbar vor `commit()` → `close()` im
  `finally`.
- `HistoryContext`: Akteurart (`user`, `dyndns_account`, `system`), Benutzer- bzw. Konto-ID, Kanal (`Actor::$channel`,
  DynDNS-API `api`, CLI `cli`), Operation und Korrelation (UUIDv4 je Service-Aufruf). `actor_label` liest der Recorder
  in der Transaktion aus der dort bereits S-gesperrten `users`-Zeile (Name zum Zeitpunkt, nicht aus der Session).
  Kontext und Recorder erzeugen die Services selbst; Konstruktoren und Web-Adapter bleiben unverändert. Abweichend vom
  Plan gibt es keine Test-Factory: Fehlerinjektion erfolgt über Trigger in isolierten Testdatenbanken.
- `HistoryWriter` (gemeinsame Schreibbausteine, auch für die CLI-Baseline) und `ZoneSnapshotStore` (E33).

**Schreibpfade und Operationen (E31):**

| Pfad | Operation | Revisionen |
|---|---|---|
| `ZoneService::createZone` | `zone.create` | Revision 1 `create`, `tracking = tracked` |
| `ZoneService::updateZone` | `zone.update` | `change` bei geändertem DNS-Inhalt (auch Serverzuweisung) |
| `ZoneService::deleteZone` | `zone.delete` | `delete` mit dem Inhalt vor dem DELETE, `deleted_at` |
| `RecordService::createRecord` / `updateRecord` / `deleteRecords` | `record.create` / `record.update` / `record.delete` | `change` je Zone; `deleteRecords` mehrzonig |
| `RecordService::createAutoPtr` (T2) | `record.auto_ptr` | `change` der Reverse-Zone, Korrelation von T1, `history_dependencies` |
| `ServerService::updateServer` (Name/DNS-IP) | `server.update` | `change` je zugewiesener Zone, eine Änderungsmenge |
| `DyndnsAccountService::updateAccount` / `deleteAccount` | `dyndns_account.update` / `dyndns_account.delete` | `change`; bei Zonenwechsel in beiden Zonen |
| `DyndnsUpdateService::update` | `dyndns.api_update` | `change`; Akteur `dyndns_account` (nur Konto-ID), Kanal `api` |

Ohne Revision, weil der DNS-Inhalt nach `zs1` unverändert bleibt: Beschreibung und `allow_dyndns` von Zonen,
DynDNS-Kontoanlage und Passwortänderung, Serveranlage, Serveränderungen nur an `active`, `api_ip`, Token oder
`is_local`, Benutzer- und Rechteverwaltung, Publish und Generator (`soa_serial`, `changed`, `bind_dirty`). Die
Verwaltungsvorgänge erfasst H2c als Audit-Ereignisse (Abschnitt 5c); Publish und Generator gehören zum
Publish-Journal (H2d) und erzeugen keine Audit-Ereignisse (E43). `deleteServer` ist nur ohne Zuweisung zulässig; ein Cascade auf
`records.server_id` träfe nur Altdaten, die die Invariante verletzen, und erschiene als Drift.

**Änderungsmengen und Revisionen (E31, E32):** Änderungsmengen entstehen erst mit der ersten Revision. Je
Fachtransaktion höchstens eine Änderungsmenge des Akteurs und eine `history.drift` (Akteur `system`), beide mit
derselben Korrelation; die Lazy-Baseline (`history.baseline_lazy`) läuft in eigener Transaktion. Je Zone in dieser
Reihenfolge: `drift` (Vorher-Hash ≠ Head) → `change` (Nachher-Hash ≠ Head) bzw. `delete`. `diff_summary` =
`ZoneSnapshotDiff::summary()` gegenüber der Vorgängerrevision (Anlage gegen leer, Löschung `NULL`);
`source_revision_no` bleibt `NULL`. `tracking` bestehender Heads ändert H2b nicht.

**Sperr- und Lesereihenfolge (E34, Präzisierung von R-H2 und R-H9):**
1. Advisory-Lock (wo bisher) → Transaktion → `users` (S) → `user_zones` (S bzw. X bei Zonenlöschung) → **alle**
   betroffenen `zones` (X, aufsteigend) → `zone_history_state` (X, aufsteigend, nur vorhandene Zeilen, Satzsperre) →
   Vorher-Snapshot (`zone_servers`/`records` S) → Fachtabellen → `finish()` (History-INSERTs, Head-UPDATE) → Commit.
2. **Kein nicht sperrendes Lesen vor dem Ende von `beginZones()`**; `beginZones()` selbst liest ausschließlich
   sperrend. Nachweis auf MariaDB 11.8 (`innodb_snapshot_isolation = 1`): Ein sperrendes Lesen, ein Schreiben oder eine
   Fremdschlüsselprüfung auf eine Zeile, die nach dem Read-View der Transaktion bestätigt wurde, ergibt Fehler 1020,
   und der Server setzt dann die **gesamte** Transaktion zurück (`PDO::inTransaction()` bleibt dennoch `true`). Ein
   Read-View in `beginZones()` würde z. B. das nachfolgende `dyndns_accounts … FOR UPDATE` gegen eine parallele
   Passwortänderung (ohne Zonensperre) scheitern lassen (Test N03, Mutationsprobe M03).
3. `ServerService::updateServer` ermittelt die zugewiesenen Zonen deshalb **vor** der Transaktion unter dem
   Topologie-Lock (alle Schreiber von `zone_servers` halten ihn; das Ergebnis ist bis zum Commit stabil). Bisher legte
   dieses einfache Lesen den Read-View vor den Zonensperren fest (Test N02, Mutationsprobe M04). Alle übrigen Pfade
   erfüllen die Reihenfolge unverändert.
4. READ COMMITTED: Read-View je Anweisung, keine Gap-Sperren, kein 1020; die Reihenfolge gilt einheitlich.

**Zonen ohne Head (E35, Präzisierung von R-H2):** Fehlende Heads legt `ensureHeads()` vor der Fachtransaktion an –
je Zone in einer eigenen, kurzen Transaktion nach dem Muster der H2a-Baseline: `zones` X → Snapshot sperrend lesen →
Head **nicht sperrend** prüfen (der Read-View entsteht erst nach der Zonensperre; Heads werden nur unter ihr angelegt)
→ Baseline → Commit. Es entsteht keine Gap-Sperre; zwei Zonen ohne Head blockieren sich unter keiner Isolationsstufe
(Test N04). Gegenprobe: `FOR UPDATE` auf die fehlende Zeile führt unter REPEATABLE READ zum Deadlock 1213, unter
READ COMMITTED nicht (N04b, Mutationsprobe M10). In der Fachtransaktion sperrt `beginZones()` nur vorhandene Heads;
fehlt ein Head dort (nur bei einer Zonenanlage durch Code ohne Historie zwischen Vorprüfung und Transaktion), folgen
`RuntimeException` und vollständiger Rollback, ohne auf eine Gap-Sperre zu warten (D06). Die Zonenanlage legt ihren
Head ohne vorheriges Lesen per INSERT an. Die Lazy-Baseline ist ein Systemvorgang und bleibt bestehen, auch wenn die
anschließende Fachänderung abgelehnt wird oder scheitert (D04).

**Snapshot-Ablage (E33):** Existenzprüfung nicht sperrend (Snapshots sind unveränderlich), sonst einfaches INSERT – keine
Gap-Sperre im gemeinsamen Hash-Raum. Duplicate-Key-Pfad: Nach jedem Fehler wird `@@in_transaction` geprüft. Bei 1062
mit bestehender Transaktion wird der vorhandene Eintrag sperrend gelesen und byte-genau verglichen (identisch ⇒ Erfolg,
abweichend ⇒ `RuntimeException`). Bei 1020 (REPEATABLE READ mit Snapshot-Isolation, Eintrag jünger als der Read-View)
hat der Server die Transaktion bereits zurückgesetzt; der Store bricht ohne weitere Anweisung ab (nie Weiterarbeit im
Autocommit). Fachlich ist dieser Fall nicht erreichbar: Gleicher Inhalt bedeutet gleichen Zonennamen, also dieselbe
Zonensperre, und der Read-View entsteht erst nach ihr; ein solcher Eintrag ist stets sichtbar (S03c). Tests S01–S05.

**Abgleich gelöschter Zonen (E36):** `history_baseline-cli.php --reconcile-dry-run|--reconcile` unter dem
Advisory-Lock; je Zone eigene Transaktion: Head `FOR UPDATE` (vorhandene Zeile) → Zone weiterhin nicht vorhanden →
Revision `delete` mit dem letzten bekannten Hash (`history.reconcile_deleted`, Akteur `system`, Kanal `cli`) →
`deleted_at`. Wiederholbar.

**Abhängigkeiten (E37, E38):** Migration 003 legt `history_dependencies` an (Record-Schlüssel `(name, type, content)`
beider Seiten, Änderungsmenge und Revision beider Seiten, `kind = auto_ptr`; Fremdschlüssel nur auf
`history_change_sets` und `zone_revisions (zone_id, revision_no)`, alle `RESTRICT`). Ein Eintrag entsteht nur bei
`ptrOutcome = created` in T2, nicht bei `exists`, `skipped`, `failed` oder einem Prozessende zwischen T1 und T2.

**Wächter (E39):** `BindZoneBuildBackend::validateAndFlag()` und `rebuildNsGlueAndFlag()` verlangen eine offene,
nicht abgeschlossene Erfassung derselben Verbindung, die die Zone erfasst. Die Bindung an die laufende Transaktion wird
in der Datenbank nachgewiesen: `open()` legt einen Savepoint an, der Wächter prüft ihn per `RELEASE SAVEPOINT` /
`SAVEPOINT`. Savepoints enden mit Commit oder Rollback; eine frühere Klammer autorisiert damit keine spätere
Transaktion, auch ohne `close()` (G02, G03). Zusätzlich: Freigabe durch `finish()` und `close()` (im `finally` jedes
Pfads), Register je Verbindung (`WeakReference`), eine neue Klammer entwertet die vorherige. Ergänzend statische Prüfung
aller Schreibstellen (`tests/history/static_rh8_test.php`).

**Fehlerverhalten (E40):** Jeder Fehler der Historie ist eine Exception in der Fachtransaktion und erscheint als
bisheriger Fehlercode des Pfads (`zone.*.failed`, `record.*.db_save_failed`, `record.delete.failed`,
`record.create.ptr_db_failed`, `server.update.failed`, `dyndns.*.failed`, `dyndns.api.exception`). Keine neuen Codes,
Sprachschlüssel, HTTP-Status oder Redirects; im Fehlerfall enthält das bisherige `detail` einen Text „History: …“ ohne
Geheimnisse. Bekannte Grenze: Ein Fehler 1062 aus der Historie würde in `DyndnsAccountService` wie bisher jeder
Duplicate-Key-Fehler als `duplicate_username` gemeldet; der Recorder erzeugt 1062 nur bei inkonsistenten Daten
(Wiederverwendung einer Zonen-ID nach einem Datenbank-Restore).

**Web-Golden (E41):** `tests/ui` leert die History-Tabellen je Fall (sofern im Schema vorhanden); der Vergleich bleibt
auf die Fachtabellen beschränkt. Die History-Erwartungen je Pfad prüft `tests/history/recorder_test.php`
(Abweichung vom Plan: keine History-Zusammenfassung je Golden-Fall).

**Betrieb (E42):** Mutierende Pfad-, Drift-, AutoPTR-, Rollback- und Nebenläufigkeitstests ausschließlich in isolierten
Datenbanken. Auf ns1 Migration 003, Code per SHA, `--check` und `--reconcile`; Testzonen in der installierten
Anwendung nur mit festgelegtem Rückbau, ohne Publish All. Historieneinträge gelöschter Testzonen bleiben erhalten (E8).
ns2 unverändert.

## 5c. Festlegungen H2c (umgesetzt)

**Umfang (E43)** – Audit-Ereignisse entstehen nur für committete Änderungen gegenüber dem **gesperrten** Stand; `unchanged`,
Ablehnungen (`access_denied`, `invalid_*`, `not_found`, `last_admin` …) und Fehler erzeugen keinen Eintrag. Abgelehnte
Zugriffe bleiben wie bisher ausschließlich im Syslog.

| Pfad | Operation (Änderungsmenge) | Ereignis |
|---|---|---|
| `ZoneService::createZone` / `updateZone` / `deleteZone` | `zone.create` / `zone.update` / `zone.delete` | `zone`: `description`, `allow_dyndns`; Löschung zusätzlich Kaskadenzähler (E53). Reine DNS-Änderungen ohne Ereignis |
| `ServerService::createServer` / `updateServer` / `deleteServer` | `server.create` / `server.update` / `server.delete` | `server`: `name`, `dns_ip4`, `dns_ip6`, `api_ip`, `is_local`, `active`; `api_token` nur als Kennzeichen. Ein impliziter Wechsel des bisherigen lokalen Servers ist ein eigenes Ereignis derselben Änderungsmenge |
| `ServerService::reloadBind` | `server.reload` | `server`, Aktion `reload`, nur `result` (`ok`/`failed`), nicht transaktional (E51) |
| `DyndnsAccountService::createAccount` / `updateAccount` / `changePassword` / `deleteAccount` | `dyndns_account.create` / `.update` / `.password` / `.delete` | `dyndns_account`: `hostname`, `zone_id`; `username` und `password` nur als Kennzeichen; Label = Hostname |
| `UserService::createUser` / `updateUser` / `deleteUser` / `changePassword` / `setActive` | `user.create` / `.update` / `.delete` / `.password` / `.disable` / `.enable` | `user`: `username`, `role`, `active`, `zones` (hinzugefügt/entfernt; „alle Zonen“ als `mode = all` mit tatsächlicher Anzahl, Q4); `password` nur als Kennzeichen |

Ohne Audit-Ereignis: Record-Pfade und AutoPTR (reiner DNS-Inhalt, Revision), DynDNS-API (`current_ipv4/6` sind
Client-IPs; DNS-Wirkung als Revision), Publish und Generator (H2d), Login, Session-Revalidierung, Monitoring,
Baseline-/Reconcile-CLI (eigene Systemänderungsmengen).

**Abgrenzung (E44)** – Revisionen bilden den DNS-Inhalt nach `zs1` ab, Audit-Ereignisse Verwaltungsfelder außerhalb
davon und Entitäten ohne Snapshot. DNS-Inhalt wird nicht im Audit wiederholt (z. B. Serverumbenennung: Name im
Ereignis, NS/Glue nur in den Revisionen).

**Tabelle `audit_events` (E45)** – maßgeblich `sql/migrations/004_audit_events.sql` und `SchemaCheck`: `id`;
`change_set_id` (FK → `history_change_sets`, `RESTRICT`); `seq` SMALLINT UNSIGNED **NOT NULL** ≥ 1 mit UNIQUE
`(change_set_id, seq)`; `entity_type` ENUM(zone, server, dyndns_account, user); `entity_id` ≥ 1 (ohne FK);
`entity_label` NOT NULL, nicht leer; `zone_id` (Zone: **NOT NULL und = `entity_id`**, DynDNS-Konto: NOT NULL,
Server/Benutzer: NULL); `action` ENUM(create, update, delete, reload; `reload` nur für Server); `changes` JSON-Objekt,
nicht leer, höchstens 16384 Bytes. MariaDB weist eine Zeile nur bei FALSE zurück, UNKNOWN gilt als erfüllt; alle
CHECK-Bedingungen sind deshalb NULL-sicher formuliert (explizite `IS [NOT] NULL` vor Vergleichen). Keine FKs auf
Fachtabellen, keine Kaskaden, append-only (E8). Die Zeit ergibt sich aus `history_change_sets.created_at`.

**Migration (E46)** – `scripts/migrate_004_audit_events.sh` nach dem Muster von 003 (Preflight aller Grundtabellen und
von `audit_events` vor der DDL ⇒ Exit 2; Abbruch während der DDL ⇒ Exit 3, Wiederanlauf; Sicherung). Reihenfolge
Migration → Code; alter Code läuft mit dem neuen Schema, neuer Code mit altem Schema ist fail-closed (503).

**`AuditRecorder` (E47)** – eine Instanz je Fachtransaktion: `open()` nach der Akteurssperre liest den Akteursnamen
sperrend (**Stand zu Beginn des Vorgangs**, auch bei Selbstlöschung und Selbstumbenennung; ein Lesen erst beim Commit
würde die Selbstlöschung scheitern lassen); `record()` puffert und prüft nur (keine Datenbankanweisung, kein
Read-View); `finish()` unmittelbar vor dem Commit; `close()` im `finally`. Bindung an die Transaktion über einen eigenen
Savepoint (Muster E39); bei einer Mischoperation gilt die Bindung des `ZoneHistoryRecorder` (dessen spätere
Savepoint-Prüfungen würden einen jüngeren Savepoint auflösen). Der `ZoneHistoryRecorder` erhält nur die lesenden
Ergänzungen `isFinished()` und `assertCurrentTransaction()`; seine Semantik bleibt unverändert.

**`AuditPolicy` (E48)** – verbindliche Feld-Whitelist je Entitätstyp mit Feldklassen (`name`, `ip`, `bool`, `id`,
`role`, `text`, `zones`, `secret`, `count`, `result`); unbekannte, verbotene oder falsch typisierte Felder sind ein
Programmfehler (`LogicException` ⇒ Rollback). Geheimnisse gelangen nie als Wert in den Recorder, nur als Kennzeichen
`set`/`changed`/`rotated`/`cleared`. Bezeichner ohne Leerraum, Steuerzeichen, `$`, Anführungszeichen und Backslash
(schließt Hashes aus), höchstens 255 Zeichen. Freitext (Zonenbeschreibung) ist nicht automatisch geheimnisfrei: höchstens
500 Zeichen (`…_truncated`), bei Geheimnismuster (bcrypt/argon2/crypt-Hash, privater Schlüssel, Token-ähnliche
Zeichenfolge ≥ 32 Zeichen) vollständig geschwärzt (Wert `null`, `…_redacted`). Kein Agent-Antworttext. Ausgabe
deterministisch in Whitelist-Reihenfolge; Infrastruktur-IP-Adressen der Server sind zulässig (Q1), Client-IPs nie.

**Änderungsmengen und Korrelation (E49)** – Mischoperationen (Revision und Ereignis) verwenden **exakt dieselbe**
Änderungsmenge (gleicher `HistoryContext`, gleiche Korrelation); reine Verwaltungsänderungen legen genau eine neue an.
Drift bleibt eine eigene Systemänderungsmenge derselben Korrelation. Ereignisse einer Änderungsmenge tragen `seq` 1..n.

**Konsistenz paralleler Serveränderungen (E50)** – `updateServer` bestimmt DNS-Relevanz (Name/DNS-IP) und Änderung von
`active` zunächst ungesperrt (Lock-Entscheidung, Zonenliste) und wiederholt beides nach `servers … FOR UPDATE`. Ergibt
erst der gesperrte Stand eine DNS-relevante Änderung (ohne Topologie-Lock, Zonenliste, Rebuild und Revision) oder eine
Änderung von `active` ohne gehaltenen Topologie-Lock, endet der Vorgang ohne Schreibzugriff mit dem bestehenden Code
`server.update.topology_locked` (wie bei belegtem Lock; erneut versuchen). Die Reaktivierung (`bind_dirty`) richtet sich
nach dem gesperrten Stand. Der bisherige lokale Server wird vor dem bestehenden `UPDATE … SET is_local = 0` per
`SELECT … FOR UPDATE` bestimmt (dieselben Zeilen sperrt das UPDATE ohnehin). Alle Vorher-Werte stammen aus gesperrten
Zeilen (R-A5); ebenso bei Server- und Benutzerlöschung.

**BIND-Reload (E51)** – nach dem Agentenaufruf eigene kurze Transaktion (`users` S für den Namen; fehlt der Akteur
inzwischen, bleibt das Label leer) mit Änderungsmenge `server.reload` und Ergebnis. Scheitert der Nachtrag, bleibt das
Ergebnis unverändert; die Meldung trägt zusätzlich `audit = failed` und `auditDetail`, der Adapter schreibt eine
Protokollzeile (Q2 b); Toast, Redirect und HTTP-Status sind unverändert. Bekannte Grenze: Endet der Prozess zwischen
Reload und Nachtrag, fehlt das Ereignis (Syslog bleibt).

**Fehlerverhalten (E52)** – wie E40: Jeder Audit-Fehler ist eine Exception in der Fachtransaktion und erscheint als
bisheriger Fehlercode des Pfads (`*.failed`) mit `detail`; keine neuen Codes, Sprachschlüssel, HTTP-Status oder
Redirects. Ein 1062 aus `audit_events` würde in `DyndnsAccountService` als `duplicate_username` erscheinen; er entsteht
nur bei einem Programmfehler (doppeltes `seq`).

**Kaskade der Zonenlöschung (E53)** – Zähler `dyndns_accounts_removed` (sperrend nach der Zonensperre gezählt, Reihenfolge
`zones → dyndns_accounts` wie `DyndnsAccountService`; das kaskadierende DELETE sperrt dieselben Zeilen) und
`user_assignments_removed` (aus der bestehenden `user_zones`-Sperre); keine Kontonamen.

**Tests (E54)** – `tests/history/audit_test.php` (RR und RC), `migration004_test.sh`, statischer Nachweis R05–R09 in
`static_rh8_test.php`, Mutationsproben MA01–MA13; Einzelheiten `tests/history/README.md`.

## 5d. Festlegungen H2d (umgesetzt)

**Umfang (E55)** – Migration 005 legt nur `publish_runs`, `zone_publish_attempts`, `zone_publish_targets` und
`publish_cleanup_results` an. Nicht enthalten: `zone_server_verification` und Agent-Verifikationsfelder (Agent-Serial,
Agent-Dateihash, Reload-Ergebnis; Q6 – erst mit AS). Keine Agent- oder Protokolländerung, kein Eingriff in
`generate_next_serial()` oder `zones.soa_serial` (E15/E16 bleiben offen). `deployments` bleibt unberührt.

**Tabellen (E56)** – maßgeblich `sql/migrations/005_publish_journal.sql` und `SchemaCheck` (NULL-sichere CHECKs wie E45,
Fremdschlüssel nur innerhalb von Historie und Journal, `RESTRICT`, append-only):

| Tabelle | Festlegung |
|---|---|
| `publish_runs` | `id` BIGINT UNSIGNED (künftiger Fencing-Token); `kind` all/zone mit `requested_zone_id`; `full_rebuild`; `connection_id`; `history_watermark` (E70); Akteurskontext `actor_type`, `actor_user_id`, `actor_dyndns_account_id`, `channel`, `correlation_id` (Q2, CHECK wie `history_change_sets`); `started_at`; Lebenszyklus `status` running → finished (mit `result` = Service-Status) bzw. abandoned, `finished_at` |
| `zone_publish_attempts` | `run_id`; `zone_id`, `zone_name`; `revision_no` und `revision_basis` head/head_mismatch/no_head (FK `(zone_id, revision_no, content_hash)` → `zone_revisions`, bei NULL nicht erzwungen); `content_hash` (zs1), `render_hash` (rh1), `file_hash`, Vertragskennungen; `soa_serial` INT UNSIGNED; `target_count`; `generated_at`; Lebenszyklus `outcome` published/partial/failed bzw. abandoned; UNIQUE `(run_id, zone_id)` |
| `zone_publish_targets` | PK `(attempt_id, server_id)`; `server_name` zum Zeitpunkt; `agent_protocol` = legacy; je Kanal `zone_sync`/`conf_sync` sending → ok/failed/rejected/unknown bzw. abandoned mit Zeitpunkt, HTTP-Status, Fehlercode und bereinigtem Fehlertext (≤ 500 Zeichen); `conf_hash` |
| `publish_cleanup_results` | PK `(run_id, server_id)`; `server_name`; `agent_protocol`; `status` sending → ok/partial/failed/rejected/unknown bzw. abandoned; nur Zähler (`valid_zone_count`, `removed_conf_count`, `removed_zone_file_count`, Q5), HTTP-Status, Fehlercode/-text |

**Ledger (E57)** – `PublishLedger` ist der einzige Schreiber der Journaltabellen (statisch R10/R11). Autocommit-Rolle:
`abandonStale` (J6), `registerRun` (J1), `recordZoneTarget`/`recordConfTarget`/`finishAttempt`/`registerCleanup`/
`recordCleanup`/`finishRun` (J4) – jede weist eine offene Transaktion ab und verlangt den Publish-Lock dieser Verbindung
(J6/J1). Transaktionale Rolle: ausschließlich `registerAttempt` (J2), nur in der offenen Generator-Transaktion, nur mit
einem offenen Lauf-Token desselben Ledgers (`PublishRun`, nur unter dem Lock ausgegeben), nur solange dieselbe
Verbindung Publish-Lock und Laufsperre hält, nur lesende Anweisungen und INSERTs. Die Generator-Transaktion ist eine
Publish-, keine Fachtransaktion; Fachservices erhalten nie ein Token und kennen das Journal nicht (R-H9).

**Laufbeginn (E58, Q7)** – Lock → J6 → `bind_dirty` und Wasserstand lesen (unter dem Lock stabil: alle Schreiber von
`bind_dirty` und `zone_servers` halten ihn) → J1 → laufeigene Sperre → erst dann Übernahme von `bind_dirty`/`changed`.
Scheitert J6 oder J1: bestehender Status `exception` („Publish-Journal: …“), keine Flag-Änderung, kein Backend-Aufruf.
Der übernommene Full-Rebuild-Zustand muss der Registrierung entsprechen (sonst Exception mit bestehendem
Wiederherstellungspfad). Scheitert nach der Registrierung die Bindung an das Backend (`bindJournal`), schließt
`openJournal()` den Lauf mit `exception` ab und gibt seine laufeigene Sperre frei, bevor der Abbruch wie bei J1 erfolgt;
auf derselben Verbindung bleibt keine Laufsperre zurück (Review S1, Tests S01–S06, Mutationsprobe MJ15).

**Versuch atomar mit der Serial (E59)** – `generate_zone_file()` ruft im Modus `publish` nach `named-checkzone` und vor dem
Serial-Update den Journal-Hook auf (statisch R13). Der Ledger liest in derselben Transaktion nach der Zonensperre
Zuweisung, Zielserver (`zone_servers ⋈ servers WHERE active = 1`) und Head nicht sperrend (unter RR derselbe Read-View wie
die gerenderten Zeilen) und legt Versuch und Zielzeilen (beide Kanäle `sending`) an. Fehler ⇒ Rollback, Datei gelöscht,
keine Serial, kein Agentaufruf, Zone 2 → 1 (bestehender Pfad `generation_failed`). Serial verbraucht ⇔ Versuch registriert;
eine erzeugte Datei ohne Versuch bricht den Lauf vor der Verteilung ab.

**Hash-Verträge (E60)** – `content_hash` = zs1 aus **genau den gerenderten Zeilen** (nie aus `head_hash`); `file_hash` =
SHA-256 der geschriebenen und gesendeten Bytes (vor dem Senden geprüft, Abweichung ⇒ keine Übertragung,
`file_hash_mismatch`); `render_hash` (rh1) = SHA-256 der Ausgabe von `zone_file_render()` mit Platzhalter `@SERIAL@`,
gleichwertig: in der Datei das einzige Vorkommen von `"\n" + 12 Leerzeichen + Serial + "   ; Serial\n"` maskiert
(`PublishHashContract`, eingefrorener Vektor mit `sha256sum`); `conf_hash` = SHA-256 der je Server gesendeten
Konfiguration. `zone_file_render()` ist eine reine, byte-identische Extraktion aus dem Generator (Nachweis gegen den
Basis-Commit, B01).

**Revisionsbezug (E61)** – `revision_basis = head` nur bei nicht gelöschtem Head mit `head_hash = content_hash`; sonst
`head_mismatch` bzw. `no_head` ohne Revision. Publish schreibt keine Historie. Ein späterer Head ändert den Versuch nie
(„Revision N mit Datei X verteilt“, J3/J4a).

**Zielmenge (E62)** – Zone- und Conf-Verteilung beliefern ausschließlich die registrierte Zielmenge (unter dem Lock
identisch mit der aktuellen). Ein registriertes, nicht mehr aktiv zugewiesenes Ziel (nur bei Invariantenbruch,
z. B. Lock-Verlust) wird nicht beliefert und als `failed`/`target_changed` eingetragen. Null Ziele ⇒ Versuch `failed`
(heute fataler Verteilungsfehler, Serial bereits verbraucht).

**Einordnung (E63, Q3)** – `PublishTargetClassifier`, je Endpunkt getestet: `ok` = HTTP 200 mit Agent-JSON `success`;
`rejected` = Agent-JSON `error` mit HTTP ≠ 200 ohne `rollback = failed` (Bestand unverändert); `failed` = sicher nicht
zugestellt (TLS-Konfiguration, Namensauflösung, Verbindungsaufbau, TLS-Handshake, lokaler Fehler vor dem Senden);
`unknown` = Zustellung möglich, Ergebnis unbestimmt (Zeitüberschreitung auch beim Verbindungsaufbau, Abbruch, Antwort
ohne Agent-JSON, `rollback = failed`); Cleanup zusätzlich `partial` (Fehler nach einer Änderung: entfernte Dateien
oder – im Praxistest auf ns2 festgestellt – `zones.conf` neu geschrieben und neu geladen ohne entfernte Datei, erkennbar
am Schlüssel `rndc` der Fehlerantwort; nie `rejected`). Fehlertexte ohne
Steuerzeichen, tokenähnliche Folgen geschwärzt, ≤ 500 Zeichen. Die Einordnung ist reines Journalwissen: die operative
Auswertung (HTTP 200 = Erfolg), `changed`/`bind_dirty`, Meldungen und Web-Verträge bleiben unverändert (J8).

**Operatives Ergebnis ≠ Bestätigung (E65, Präzisierung 4 der Freigabe)** – `outcome` des Versuchs spiegelt den operativen
Ausgang von `processZone()` (published/partial/failed); eine Exception lässt ihn offen. `published` bedeutet nur, dass
alle Agenten operativ mit HTTP 200 geantwortet haben; es ist **keine** L2-/L3-Bestätigung. Vor AS sind alle
Zielbestätigungen `legacy` (`agent_protocol`): ohne Agent-Serial, Agent-Dateihash oder Reload-Nachweis, die das Journal
auch nicht ableitet. Ein Ziel mit `unknown`, ohne Bestätigung oder mit einer veralteten Bestätigung (E70) gilt nie als
synchron, unabhängig vom Gesamtstatus des Versuchs (Test O03: operativ veröffentlicht, Ziel `unknown`).

**J4 (E64, Q4)** – Das Backend meldet jede Agentenantwort unmittelbar nach ihrem Eingang (`PublishJournal`). Schreibfehler
ändern das operative Ergebnis nicht; sie erscheinen im Bericht unter `journal` (`writeFailures`, `errors`) und je Fehler
in einer Logzeile „[publish] Journal: …“. Der Vorgang bleibt offen (J5 `unknown`, J6 `abandoned`).

**Cleanup (E66)** – Vor dem ersten `zone_cleanup` werden alle aktiven Server mit einer Anweisung als `sending`
registriert; scheitert das, wird kein Cleanup ausgeführt (bestehender Weg: Cleanup-Warnung, `bind_dirty = 1`).

**Unveränderlichkeit (E67, Q8)** – nur bedingte Übergänge aus dem offenen Zustand; kein UPDATE berührt
Registrierungsdaten; kein DELETE; kein DB-Trigger. Nachweis statisch (R12–R12d) und dynamisch (J07–J13).

**J5 und Datenbankneustart (E68, E73, Präzisierung 3 der Freigabe)** – Nach der Registrierung hält die Laufverbindung
zusätzlich die **laufeigene Advisory-Sperre** `dnsmanager_run_<12 Hex des Datenbanknamens>_<Lauf-ID>`. Lebendig ist ein
Lauf ausschließlich, wenn er `running` ist und dieselbe Verbindung (`connection_id`) Publish-Lock **und** Laufsperre hält
(`PublishJournalReader`). Advisory-Sperren enden mit der Verbindung und mit jedem Neustart des Datenbankservers; eine
nach einem Neustart wiederverwendete Verbindungs-ID hält die Laufsperre nie, weil nur der registrierte Lauf sie bezieht.
Ist ein Lauf nicht eindeutig lebendig, gilt sein offener Zustand konservativ als `unknown`; J6 markiert ihn später als
`abandoned` und verweigert die Markierung, solange irgendeine Verbindung seine Laufsperre hält. Kein Heartbeat.
Nachweise: Verbindungsabbruch per `KILL` (L01), Prozessende per SIGKILL (L02), wiederverwendete Verbindungs-ID mit
Positivkontrolle und fremder Laufsperre (L03), J6 gegen gehaltene Laufsperre (L04), Zustand ohne Sperren wie nach einem
Neustart (L05). Ein echter Neustart von MariaDB auf ns1 wurde nicht ausgeführt (installierte Testinstanz); er entspricht
dem geprüften Zustand „alle Advisory-Sperren frei“.

**Laufabschluss und Wiederanlauf (E69)** – J6 in einer eigenen kurzen Transaktion (Ziele → Cleanup → Versuche → Läufe),
wiederholbar. Der Lauf wird mit dem Service-Status abgeschlossen; danach Freigabe von Laufsperre und Publish-Lock.

**Reaktivierung ohne Journal-Schreibzugriff aus der Fachtransaktion (E70, Präzisierung von Abschnitt 9)** – Abschnitt 9
(„Aktivierung setzt alle Zonen des Servers … auf unknown“) wird **abgeleitet**, nicht geschrieben (R-H9): Die
Reaktivierung ist ein Audit-Ereignis `server`/`update` mit `active` false → true (H2c) und hält den Publish-Lock; jeder
Lauf speichert `history_watermark` = höchste Änderungsmengen-ID bei seiner Registrierung unter dem Lock. Eine Bestätigung
ist für einen Server veraltet (`unknown`), wenn eine Reaktivierung dieses Servers eine größere Änderungsmengen-ID hat als
der Wasserstand ihres Laufs (ohne Uhrzeit; `PublishJournalReader`, Tests R01–R03). Die Anzeige folgt mit H3.

**Abgrenzung AS (E71)** – `publish_runs.id` wird vor dem ersten Agentaufruf dauerhaft vergeben (F5-fähig), aber nicht an
Agenten gesendet. Keine Fencing-Regeln, keine Protokolländerung, keine L3-Prüfung, kein Abbruch der Verteilung bei
Lock-Verlust (§ 11 bleibt Restrisiko bis AS).

**Akteurskontext (Präzisierung 2 der Freigabe)** – Publish All: Akteur `user` mit Kanal des Actors (`web`), neue
Korrelation. DynDNS: derselbe `HistoryContext` wie die Fachänderung (Konto-ID, Kanal `api`, dieselbe Korrelation); bei
einer reinen Wiederholung ohne Änderung entsteht keine Änderungsmenge, der Lauf trägt nur die Korrelation des Aufrufs.
`publishZone($zoneId, $lockWaitSeconds = 5, ?HistoryContext $context = null)` bleibt kompatibel; ohne Kontext
Systemakteur, Kanal `system`.

**Web-Verträge (E72)** – Im Normalfall identisch (Web-Golden gegen den Basis-Commit). Abweichungen nur unter
Fehlerinjektion: J1/J6 ⇒ `exception`; J2 ⇒ `generation_failed`; Cleanup-Registrierung ⇒ Cleanup-Warnung;
Datei-Hash-Abweichung bzw. nicht mehr zugewiesenes Ziel ⇒ Verteilungsfehler; J4-Fehler ⇒ zusätzliche Logzeile. Die
Berichte enthalten additiv `runId` und `journal`; die Verteilfunktionen additiv `targets`, `BindAgentClient` additiv
`curlErrno`/`tlsConfigError`.

**Testumgebung (Präzisierung 1 der Freigabe, Q1)** – Vollständige Szenarien (Erfolg, Teilerfolg, Abbruch,
Cleanup-Fehler, Full Rebuild, Zeitüberschreitung, Kill) laufen gegen eine **isolierte Zweiserver-Umgebung**: isolierte
Datenbank `dnsmgr_t21_*` und zwei Testagenten auf 127.0.0.4/127.0.0.5 (`tests/history/journal_agent.py`), die den
**echten Agent-Code** des geprüften Commits mit Sandbox-Konfiguration ausführen (Zonen, Konfiguration, `zones.conf`,
`named.conf` und rndc-Platzhalter unter `/tmp`). `/etc/bind/zones` wird vorher/nachher byte-gleich nachgewiesen (Z01).
Auf ns1/ns2 kein Publish All des installierten Bestands, solange dessen Wirkung auf die ausstehende Zone `example.test`
nicht gesondert freigegeben ist; keine manuellen Statuskorrekturen. Reale Ende-zu-Ende-Läufe gegen die installierten
Agenten sind damit als ausstehend dokumentiert (PR-Bericht).

**Praxistest ns1/ns2 (18.11.2026, nach Aufhebung von Q1 b durch den Maintainer)** – gegen die installierten Agenten,
über die Core-Services der installierten Anwendung: (E1) Publish All mit dem ausstehenden Stand von `example.test`;
(E2) Testzone anlegen und Publish Zone; (E3) Ablehnung durch den ns2-Agenten (`named-checkzone`-Fehler) ⇒ `rejected`,
operativ `partial`, Bestand auf ns2 unverändert; (E4) Prüfung auf ns2 länger als das Client-Timeout ⇒ `unknown`/`timeout`,
ns2 übernimmt die Datei danach nachweislich (sha256 = `file_hash`); (E5) SIGKILL des Publish-Prozesses während der
Verteilung ⇒ Lauf nicht lebendig, offene Ziele `unknown`, nächster Lauf J6 `abandoned` und Neuveröffentlichung;
(E6/E7) Zonenlöschung, Full Rebuild mit nicht löschbarer verwaister Datei auf ns2 ⇒ Cleanup-Warnung und `bind_dirty = 1`,
danach Full Rebuild mit vollständigem Cleanup. Endzustand: alle Zonen DB = Datei = geladen auf ns1 und ns2, keine offenen
Vorgänge, keine Rückstände. Befund: Der Cleanup-Fehler nach Reload wurde zunächst als `rejected` eingeordnet; korrigiert
auf `partial` (Abschnitt E63 oben, Test C20b, Mutationsprobe MJ16) und auf ns2 erneut bestätigt.

**Tests (E73)** – `tests/history`: `journal_pure_test.php` (rh1-Vektor, Einordnung, Bereinigung, Lese-Regeln),
`journal_test.php` (RR/RC: K Constraints, P Pfade/Hashes/Akteurskontext, O Endpunkte, F Fehlerinjektion, J Ledger/J4a,
L Lebendigkeit, N Nebenläufigkeit, R Reaktivierung, X Stress, B Byte-Gleichheit, Z Schutz), `migration005_test.sh`,
statisch R10–R14, Mutationsproben MJ01–MJ15; Web-Golden mit Reset der Journaltabellen. Die einzige informative
Web-Golden-Abweichung (`page/admin/system_health`) besteht ausschließlich aus den Dateirechte-Zeilen der sechs neuen
Dateien unter `web/inc/app/publish/` (Rechteprüfung der Testkopie) und dem entsprechend erhöhten Fehlerzähler; ohne sie
ist der normalisierte Seiteninhalt byte-identisch zur Basis (Review S2).

## 5e. Festlegungen AS0/AS1 (AS1 umgesetzt)

**AS0 – technische Vorprüfung (19.11.2026, Sandbox auf ns2, installierter Bestand unverändert):**
- PHP 8.5 synchronisiert Verzeichnisse mit `fopen($dir, 'r')` + `fsync()` (strace: `openat(…, O_RDONLY)`, `fsync`).
  `opendir()`-Handles sind ungeeignet. uutils-`sync <pfad>` ruft nur das globale `sync()` auf und ist **kein** Ersatz (E89).
- Absturzsimulation mit dm-flakey (`drop_writes`): Nur die vollständige Folge (Datei-`fsync`, `rename`,
  Verzeichnis-`fsync`) erhält den neuen Wert. Ohne Verzeichnis-`fsync` bzw. ohne `fsync` bleibt der alte Wert.
- Nach einem `fsync`-Fehler (dm-flakey `error_writes`) zeigt der Seitencache den neuen Wert, die Platte nicht; PHP
  meldet den Fehler nur über den Rückgabewert (E90).
- `rndc reload` kehrt vor dem Laden der Zonen zurück (≈ 25 ms; Zone mit 300 000 RR nach 1,65 s geladen), rc 0 auch bei
  ungültiger oder fehlender Zonendatei. BIND lädt rückwärts gehende und gleiche Serials (I-A1 nur im Agenten
  durchsetzbar). `dig` liefert rc 0 auch bei `REFUSED`; belastbar ist nur Status + `aa` + Owner (E91).
  `named-checkzone`: rc 0/1, fehlende, unlesbare und ungültige Dateien nur am Text unterscheidbar (E94). Diese
  Punkte setzt AS2 um.

**Höchststand H (F1–F4)** – `<zone_data_dir>/.dnsmanager-fence`, eine Zeile
`dnsmanager-fence v1 domain=<uuid> high=<n>` (Ganzzahl 1 … 2⁶³−1, ohne führende Null, LF). Jede andere Form, ein
Symlink oder ein Nicht-Dateieintrag ist ungültig. H gilt für `zone_sync`, `conf_sync` und `zone_cleanup` gemeinsam;
Annahme ⇔ t ≥ H, danach H := t (Gleichheit ohne Schreibvorgang). Kein API-Weg setzt H oder senkt ihn.
`system/control reload` bleibt ohne Fencing unter demselben `flock` (E75).

**Write-ahead-Fehlermarke (E90, Präzisierung 1 der AS1-Freigabe)** – `<zone_data_dir>/.dnsmanager-fence.fault`.
Fortschreiben von H unter dem `flock`:
1. Marke exklusiv anlegen, schreiben, `fsync`; Verzeichnis-`fsync`;
2. neuer Wert in Temp-Datei, `fsync`, `rename` auf H, Verzeichnis-`fsync`;
3. erst danach Marke entfernen, Verzeichnis-`fsync`.

Jeder Fehler bricht ab; eine angelegte Marke bleibt bestehen. Jede vorhandene Marke sperrt **in jedem Modus**
(`off`, `observe`, `enforce`; E97) alle drei schreibenden Endpunkte (`fence_fault`, HTTP 503, keine Änderung, kein
Reload), bis ein Administrator sie lokal per CLI nach Prüfung von H aufhebt.
Gleichwertigkeitsargument: Jeder Zeitraum, in dem Seitencache und Platte bei H auseinanderfallen können (ab dem ersten
Schreibvorgang an H bis zu dessen bestätigtem Verzeichnis-`fsync`), liegt innerhalb eines Zeitraums, in dem die Marke
dauerhaft existiert; sie wird schon vor diesem Zeitraum dauerhaft geschrieben, nicht erst nach einem erkannten Fehler.
Nach einem Absturz oder `fsync`-Fehler bleibt der Agent daher gesperrt, statt einem nur im Cache erhöhten H zu
vertrauen. Scheitert erst der Verzeichnis-`fsync` nach dem Entfernen der Marke, ist H bereits dauerhaft; die Marke kann
nach einem Absturz wieder erscheinen (sicherer Richtung). Die Anfrage wird in diesem Fall dennoch ohne Änderung
abgelehnt (`fence_persist_failed`).

**Fencing-Domäne (E74, Präzisierung 3)** – Der Agent prüft selbst gegen seine lokal konfigurierte Domäne
(`fence_domain`, UUID): Anfrage-Domäne und gespeicherte Domäne von H müssen ihr entsprechen; fehlt sie oder ist sie
ungültig, ist der Agent fehlkonfiguriert (`fence_misconfigured`). Die Core-Prüfung zwischen Datenbank und
Web-Konfiguration (AS4) ist eine zusätzliche, keine ersetzende Prüfung.

| Szenario | Erkannt durch |
|---|---|
| Test-Datenbank bzw. neu angelegte Installation (eigene Domäne) spricht fremde Agenten an | Agent: `fence_domain_mismatch` |
| Agent einer anderen Installation zugeordnet (falsche `fence_domain` oder H einer anderen Domäne) | Agent: `fence_domain_mismatch` / `fence_misconfigured` |
| Datenbank geklont, Web-Konfiguration nicht (AS4) | Core: Domäne in DB ≠ Web-Konfiguration |
| Datenbank-Restore derselben Installation (Lauf-IDs fallen) | Agent: `stale_fence`; Abgleich nach E81 (AS4) |
| **vollständiger Installationsklon** (Datenbank, Web-Konfiguration, Agent-Konfiguration und H) | **nicht** durch das Fencing; nur organisatorisch sowie durch `api_allowed_ips` (Quell-IP) und eigene Agent-Token je Installation |

**Modi (E82, Klarstellung E97 nach Review AS1, geändert durch E118)** – Die Modi steuern ausschließlich die
**Fencing-Prüfung**, nie die Persistenz- und Integritätssicherung. `fencing_mode` ist eine Pflichtangabe (E118, ersetzt
„`fencing_mode` fehlt ⇒ `off`“): Fehlt der Schlüssel oder ist der Wert unbekannt, brechen `zone_sync`, `conf_sync`,
`zone_cleanup` und `system/status` vor jeder Prüfung, jedem externen Prozess und jeder Änderung mit
`fence_misconfigured` (503) ab. Ausdrücklich `off`: keine Fencing-Prüfung, Fencing-Felder werden
ignoriert, die schreibenden Endpunkte lesen und schreiben H nicht; Antworten sind unverändert, solange `posix` vorhanden
ist und keine Fehlermarke vorliegt. `observe`: Prüfung und
Fortschreiben von H wie `enforce`, Fencing-Gründe (Token, Domäne, Höchststand) werden nicht abgelehnt; jede Antwort nach
der Prüfung enthält zusätzlich `fence` (`mode`, `decision` accept/would_reject/reject, `code`, `token`, `high_before`,
`high_after`), Gründe zusätzlich im PHP-Log `[fence]`. `enforce`: fail-closed. Fehlender Schlüssel oder unbekannter
Wert ⇒ `fence_misconfigured` (fail-closed, E118). **In jedem Modus** gilt (E97): eine vorhandene Fehlermarke sperrt
(`fence_fault`); in den Modi, die H verwenden (`observe`, `enforce`), brechen außerdem ein nicht lesbarer oder ungültiger
Höchststand (`fence_invalid`) und ein gescheitertes dauerhaftes Fortschreiben von H (`fence_persist_failed`) die Anfrage
ohne Änderung ab – das sind Integritätsfehler des gespeicherten Zustands, keine Fencing-Gründe; `fsync`-Fehler der Bestandsdateien führen modusunabhängig in die Fehlerpfade
der Endpunkte (E95). Ohne PHP-Erweiterung `posix` lehnt der Agent in jedem Modus jeden schreibenden Aufruf ab, noch
vor der Fehlermarke (`agent_requirement_missing`, E100). `system/status` meldet beides auch in `off` (siehe unten).

**Endpunkte (F3)** – Prüfung unmittelbar nach dem Erwerb des `flock` und vor jeder Änderung; Anfragefelder
`fence_token` (JSON-Zahl oder Dezimalzeichenkette) und `fence_domain`. Ablehnungen lassen den Bestand unverändert (kein
Reload; die vor dem Lock geschriebene Temp-Datei von `zone_sync` wird entfernt). Codes:

| Code | HTTP | Bedeutung |
|---|---|---|
| `fence_misconfigured` | 503 | Modus unbekannt, `fence_domain` fehlt oder ungültig |
| `agent_requirement_missing` | 503 | PHP-Erweiterung `posix` fehlt (E100); in jedem Modus, vor allen anderen Prüfungen |
| `fence_fault` | 503 | Fehlermarke vorhanden oder ihre Existenz nicht prüfbar (E97, E99); in jedem Modus |
| `fence_token_missing` / `fence_token_invalid` | 400 | Token oder Domäne fehlt bzw. ungültig |
| `fence_domain_mismatch` | 409 | Anfrage- oder gespeicherte Domäne ≠ konfigurierte Domäne |
| `fence_uninitialized` | 409 | H fehlt (Initialisierung nur per CLI) |
| `fence_invalid` | 503 | H unlesbar oder ungültig |
| `stale_fence` | 409 | t < H |
| `fence_persist_failed` | 503 | H nicht dauerhaft schreibbar (Bericht nennt den Schritt) |
| `listing_incomplete` | 500 | `conf_sync`/`zone_cleanup`: Verzeichnisauflistung nicht zweifelsfrei vollständig (E98); bisherige Konfiguration erhalten, kein Reload |
| `persist_unconfirmed` | 500 | nur `zone_sync`: Zonendatei ersetzt, Verzeichnis-`fsync` gescheitert; kein Reload, `rollback = failed` |

Die heutige Einordnung (E63) ordnet alle Fencing-Codes als `rejected` (Bestand unverändert) und `persist_unconfirmed`
wegen `rollback = failed` als `unknown` ein; eigene Codes im Journal folgen mit AS4.

**Dauerhaftigkeit des Bestands (E84, E95)** – In allen Modi, auch `off`: Zonen-Temp-Datei und alle atomar ersetzten
Dateien (`<zone>.conf`, `zones.conf`) werden vor dem `rename` mit `fsync` geschrieben; die betroffenen Verzeichnisse
werden vor dem Reload synchronisiert (`conf_sync` mit Rollback bei Fehler, `zone_cleanup` als unvollständiger Cleanup mit
`rndc`). E95: Ausdrücklich `off` ist im Normalbetrieb und in allen bisherigen Fehlerpfaden beobachtbar identisch zum
bisherigen Agenten (Golden G01, E118: der bisherige Agent ohne Schlüssel bzw. mit `off`; ein fehlender Schlüssel ist
seit E118 eine Fehlkonfiguration, Golden G02); abweichend ausschließlich in Fehler- bzw. Inkonsistenzfällen, und zwar abschließend:
gescheitertes `fsync` (E95; der bisherige Agent meldete dort einen nicht dauerhaften Erfolg), Lesefehler des
Konfigurationsverzeichnisses (E96), vorhandene oder nicht prüfbare Fehlermarke (E97, E99), unvollständige Auflistung,
verkürzt gelesene `zones.conf` und verwaiste Include-Zeile (E98), nicht prüfbare Existenz einer Sicherungs- oder
Bestandsdatei (E99), fehlende PHP-Erweiterung `posix` (E100).

**Befund S43 (behoben mit AS1)** – Die Fehlerinjektion zeigte, dass `glob()` bei einem Lesefehler des
Konfigurationsverzeichnisses eine leere Liste liefert: `conf_sync` hätte `zones.conf` ohne Includes geschrieben und
geladen (Antwort 200), `zone_cleanup` „keine verwaisten Zonen“ gemeldet. `GLOB_ERR` hilft unter PHP 8.5 nicht (auch
damit leere Liste, nachgewiesen); Behebung: `listConfFiles()` – Liste weiter per `glob()` (Reihenfolge und Inhalt wie
bisher), Lesefehler über `scandir()` und Abgleich beider Ergebnisse. Einzelheiten `ARCHITECTURE_CORE.md`, Abschnitt 6.
Die Suite prüft nach jedem Erfolg, dass `zones.conf` genau die vorhandenen `.conf`-Dateien einbindet (Mutationsproben
M16–M18).

**Nicht prüfbare Existenz (E99, Nachtrag Review AS1)** – `file_exists()`/`is_file()` liefern bei jedem `stat`-Fehler
„nicht vorhanden“; auf ns2 nachgewiesen: vorhandene Fehlermarke, `stat`/`access` mit EIO ⇒ `file_exists() = false`, die
Marke wäre in jedem Modus übergangen worden. `pathState()` (`posix_access()` mit `errno`) wertet nur ENOENT als „nicht
vorhanden“; jeder andere Fehler ist „nicht prüfbar“ und fail-closed: Fehlermarke gilt als vorhanden (`fence_fault`, alle
Modi), H als ungültig (`fence_invalid`, `observe`/`enforce`), die Sicherung von `<zone>.conf` bzw. `zones.conf` bricht ohne
Änderung ab, und im Rollback sowie beim Entfernen verwaister Dateien gilt eine Datei nie als entfernt, solange das nicht
nachgewiesen ist. Nachweise: Gruppe X (X1–X6), Mutationsprobe M25. Grenze: Ohne PHP-Erweiterung `posix` (auf ns1/ns2
vorhanden, Bestandteil von Ubuntu `php-common`) gibt es keinen Rückfall (E100): `pathState()` meldet „nicht prüfbar“,
`agentFenceCheck()` lehnt in jedem Modus jeden schreibenden Aufruf mit `agent_requirement_missing` (503) ab, noch vor der
Fehlermarke; `system/status` meldet `requirement_missing` auch in `off`; die CLI verweigert. Nachweis: X7, M26/M27.

**Vollständigkeit der Auflistung (E98, Nachtrag Review AS1)** – Nachgewiesen auf ns2: Ein `getdents64`-Fehler mitten im
Durchlauf verkürzt `scandir()` und `glob()` stillschweigend (z. B. 820 statt 2003 bzw. 818 statt 2001 Einträge); trifft
er beide Durchläufe gleich, besteht der Abgleich von S43 (Gruppe L1a/L2a: beide Listen gleich verkürzt). Ebenso liefert
`file_get_contents()` bei einem `read`-Fehler eine leere Zeichenkette statt `false` – die Sicherung der bisherigen
`zones.conf` wäre leer, ein Rollback hätte eine leere `zones.conf` geschrieben. Zusätzliche, unabhängige
fail-closed-Absicherung:
1. Die bisherige `zones.conf` (und die bisherige `<zone>.conf`) wird nur verwendet, wenn sie nachweislich vollständig
   gelesen wurde (`readFileComplete()`: gelesene Länge = `fstat`-Größe desselben Deskriptors); sonst Abbruch ohne
   Änderung. Ebenso wird der Höchststand H gelesen (`fenceReadHigh()`, zusätzlich Obergrenze `AGENT_FENCE_MAX_BYTES`):
   Ein verkürzter Read gilt als ungültiger Höchststand (`fence_invalid`), auch wenn das gelesene Präfix syntaktisch
   gültig ist (Review PR #103; Nachweis X8, M28).
2. Vollständigkeitsnachweis: Jedes bisherige `include` muss in der neuen `zones.conf` wieder enthalten sein
   (`conf_sync` fügt nur hinzu bzw. ersetzt und entfernt nie; zusätzlich muss die eigene Datei enthalten sein);
   `zone_cleanup` darf nur die von ihm selbst als verwaist erkannten Dateien weglassen. Fehlt ein Include oder ist ein
   Pfad nicht auflösbar, gilt die Auflistung als nicht zweifelsfrei vollständig: `listing_incomplete`, bisherige
   Konfiguration bleibt (Rollback der eigenen `.conf`), kein Reload; bei `zone_cleanup` auch kein No-op-Erfolg.

Folge für Inkonsistenzen: Eine `include`-Zeile auf eine nicht (mehr) vorhandene Datei („verwaiste Include-Zeile“) ist
nicht von einer unvollständigen Auflistung unterscheidbar und sperrt `conf_sync` und `zone_cleanup` dieses Agenten
fail-closed (`zone_sync` scheitert dann ohnehin am bestehenden `named-checkconf`-Preflight); BIND bedient währenddessen
den zuletzt geladenen Stand. Wiederherstellung nach `AGENT_FENCING.md`, Abschnitt 6: benötigte Zone durch erneute
Veröffentlichung (`conf_sync` dieser Zone schreibt die fehlende Datei, die Auflistung ist danach vollständig) bzw. über die
Vorlage, nicht benötigte Zone durch Entfernen der Zeile unter der Agent-Sperre.
Bisher wurde eine solche Zeile beim nächsten `conf_sync` stillschweigend verworfen. Der Agent erzeugt solche Zeilen
nicht selbst (`zone_cleanup` schreibt `zones.conf` vor dem Entfernen der Dateien). Nachweise: Gruppe L (L1–L8;
L1b/L2b mit neutralisiertem Abgleich: der Nachweis greift allein; L7/L8: nicht eingebundene `.conf`-Dateien und nur ein
Durchlauf verkürzt – hier greift allein der Abgleich von S43), Mutationsproben M16–M21. Beide Schichten sind damit
jeweils einzeln nachgewiesen.

**`system/status` (I-A5, Teil AS1)** – zusätzlich `capabilities` (`fencing`, `durable_writes`) und `fencing` (`mode`,
`domain`, `state`, `high`, `fault`): in `observe`/`enforce` immer; in `off` nur, wenn Schreibvorgänge gesperrt sind –
bei vorhandener oder nicht prüfbarer Fehlermarke (`state = fault`) oder fehlender PHP-Erweiterung `posix`
(`state = requirement_missing`); sonst ist die Antwort in `off` unverändert. `state` in dieser Rangfolge:
`requirement_missing` (`high` und `fault` dann `null`), `fault`, `misconfigured`, `uninitialized`, `invalid`,
`domain_mismatch`, `ok`. Zur Anzeige liest `system/status` H, auch in `off`, wenn eine Fehlermarke gemeldet wird; die
schreibenden Endpunkte lesen H in `off` nie. HTTP-Status und BIND-Auswertung unverändert.

**Lokale CLI (E81)** – `scripts/agent_fence-cli.php` (außerhalb des per Apache erreichbaren Agent-Baums), nur als
Eigentümer des Zonenverzeichnisses, unter demselben `flock`: `status`; `init --domain --high` (nur ohne H und ohne
Marke, Domäne = konfigurierte Domäne); `raise --high` (nur N > H, nie senken); `clear-fault --expect-high=N|missing`
(nur bei passendem H: erneuter `fsync` von H und Verzeichnis, Temp-Reste entfernen, Marke entfernen). Betrieb:
[`AGENT_FENCING.md`](AGENT_FENCING.md).

**Timeout (E77, Präzisierung 2; Umsetzung AS2/AS4)** – Eine Zeitüberschreitung (Agent-Aufruf oder L3-Abfrage) ist
immer `unknown`, nie `not_loaded` oder `rejected`. Die Zone bleibt unbestätigt und ausstehend, bis eine tatsächliche
Verifikation vorliegt.

**Grenzen von AS1** – Der Core sendet noch kein Token (AS4); vorher ist `enforce` auf installierten Agenten nicht
einsetzbar (jede Verteilung würde mit `fence_token_missing` abgelehnt), zulässig sind `off` und `observe`. Keine
Serial-Regel und keine L3-Prüfung (AS2), keine Schemaänderung (AS3).

**Stufentest auf dem installierten ns2 (19.11.2026, Code `d7f3e95` bzw. zuvor `48ffd6b`)** – Sicherung unter
`/root/as1-stage-20261119`; Verteilung über den installierten Core auf ns1 (`PublishService::publishZone()`,
`zone.example.test`): (1) `off`: Ziele `ok/ok`, Datei auf ns2 byte-gleich mit `file_hash`, geladene Serial auf ns1 und
ns2 gleich, `system/status` unverändert; (2) `observe` mit eigener Domäne und H = höchste Lauf-ID (CLI `init`):
Verteilung unverändert erfolgreich, Bericht `would_reject`/`fence_token_missing` im Apache-Log (der Core sendet noch
kein Token), Monitoring-Cron `ok`; (3) kurzes `enforce`-Fenster nur mit Ablehnungsproben (ohne Token 400, veraltetes
Token 409 `stale_fence`, fremde Domäne 409): Zonendatei byte-gleich, kein BIND-Reload, H unverändert; (4) `observe` und
`off` auf dem Endstand erneut erfolgreich, H in `off` nachweislich weder gelesen noch geschrieben. Rückbau: Code
`7cdd9a8`, Konfiguration byte-gleich (`0640 root:www-data`), H-Datei entfernt; einzige Abweichung unter `/etc/bind` ist
`db.zone.example.test` mit regulär fortgeschriebener Serial (`2026111904`); alle Zonen DB = Datei = geladen auf ns1 und
ns2.

**Stufentests Review AS1 auf dem installierten ns2 (19.11.2026)** – Verteilung jeweils über den installierten Core auf
ns1 (`zone.example.test`), Rückbau auf `7cdd9a8`. (1) E97, Code `8bfb52b`: `off` mit Fehlermarke ⇒ ns2 lehnt `zone_sync`
und `conf_sync` mit 503 `fence_fault` ab, Datei unverändert, Zone bleibt ausstehend; nach `clear-fault` reguläre
Verteilung. (2) E98-Wiederherstellungsweg, Code `214a0e3`, Befehle unmittelbar aus `AGENT_FENCING.md` Abschnitt 6:
Fall 4b (verwaiste Zeile einer nicht existierenden Zone): ns2 lehnt ab (422 Preflight, 500), alle Zonen weiter mit
unveränderter Serial ausgeliefert, Schritte 2/3 erkennen und klassifizieren die Zeile, Bereinigung nach 4b, danach
reguläre Verteilung; Fall 4a (fehlende `.conf` der benötigten Zone): erste Veröffentlichung teilweise (`zone_sync` 422,
`conf_sync` stellt die Datei wieder her), zweite vollständig; Vorlage erzeugt eine mit dem Generator byte-gleiche Datei.
Die Zone wurde in keinem Schritt entladen. Endzustand: alle Zonen DB = geladen auf ns1 und ns2.

**Tests (AS1)** – `tests/agent/as1_test.py`, Einzelheiten `tests/agent/README.md`: F Funktion, S strace-Reihenfolge,
I Fehlerinjektion je Syscall (strace `inject`), C Absturz vor jedem Schritt plus Stromausfall (dm-flakey,
`noauto_da_alloc,commit=300`: dauerhaft ist nur, was `fsync` festschreibt), G `off` gegen den bisherigen Agenten, L Vollständigkeit der Auflistung, X nicht prüfbare Existenz, fehlendes `ext-posix` und verkürzter Read von H, M Mutationsproben M01–M28; I und C für alle drei
Modi (E97), F13–F15 Fehlermarke, Persistenzfehler und ungültiges H je Modus und Endpunkt. M04 (Verzeichnis-`fsync` nach
dem `rename` von H entfernt) ist auf ext4 äquivalent: Der Verzeichnis-`fsync` nach dem Entfernen der Marke schreibt das
Journal in Reihenfolge fest und macht das `rename` mit dauerhaft; der Schritt bleibt als dateisystemunabhängige
Absicherung.

## 5f. Festlegungen AS2 (AS2a umgesetzt)

**Umfang und Abgrenzung (E111)** – AS2a: RFC-1982-Arithmetik, gemeinsamer DNS-Zustandsbaustein, Konfigurationsnachweis
K, Vorher-Prüfung nach E103, Reparaturkennzeichen, Exit-Codes von `named-checkzone` und `rndc`, Fristen, Wirkungsangabe
`effect` und die Klassifizierung im Core (E113). AS2b (erst nach Abnahme von AS2a): Polling und Nachverifikation nach
`conf_sync`, Nachweis der Entfernung im Cleanup (E92), ausschließlich mit den Bausteinen aus AS2a. E109 (`zone_verify`)
folgt mit AS4, E110 (RFC-1982-Klasse im Core) mit AS5. Keine Schemaänderung (AS3), keine Core-Integration (AS4).

**Verantwortung Core / Agent** – Der Agent liefert technische Fakten und setzt nur definierte Sicherheitsinvarianten
durch: Fencing F1–F5 (AS1), Monotonie I-A1 gegenüber der lokalen Referenz (Datei und ausgelieferte Serial), kein
Überschreiben unbestimmbarer oder unlesbarer Zustände (E80), Dauerhaftigkeit. Der Core entscheidet fachlich: Wahl der
Serial (E78, AS5), Veröffentlichen, Wiederholung, Discard und Restore, Bewertung eines Ergebnisses (E77, AS4) und die
Freigabe einer Reparatur (Admin-Operation, AS4). Jede Ablehnung enthält die Rohwerte (`serial_check`: Serial der neuen
Datei, Dateizustand mit Serial und sha256, Konfigurationszustand mit Grund, ausgelieferter Zustand mit Serial und
Antwortcode, Vergleichsergebnisse); der Core rechnet die Annahmeregel nie nach.

**Modi (E101)** – Die AS2a-Prüfungen und -Angaben gelten nur in `observe` und `enforce`. In `off` sind Antwortformat,
HTTP-Status, Reload-Verhalten, Fehler- und Timeoutpfade bei **ausdrücklich** gesetztem `off` unverändert (E95, E118,
Golden G01–G13): keine Prozessfristen, keine
Zustandsprüfung, keine neuen Felder, `persist_unconfirmed` weiterhin mit `rollback = failed`. In `observe` werden
Serial-Gründe (`stale_serial`, `serial_conflict`, `serial_undefined`) nur gemeldet (`serial_check.decision =
would_reject`, Übernahme erfolgt); Zustandsfehler (`zone_state_unreadable`, `zone_state_invalid` ohne passendes
Kennzeichen, `repair_mismatch`, `served_state_unknown`) werden in beiden Modi abgelehnt. Ohne PHP-Erweiterung `posix`
lehnt `zone_sync` wie bisher mit `agent_requirement_missing` ab, noch vor der ersten Prüfung (E100).

**RFC 1982 (E102)** – `serialParse()`: JSON-Ganzzahl 0 … 4294967295 oder Dezimalzeichenkette ohne Vorzeichen und ohne
führende Null, sonst ungültig. `serialCompare(a, b)` (Lage von a gegenüber b): `equal`; `newer` für (a − b) mod 2³² ∈
[1, 2³¹ − 1]; `older` für [2³¹ + 1, 2³² − 1]; `undefined` für genau 2³¹ – nie als älter oder neuer gewertet; ungültige
Werte ⇒ Exception. Normativ ist zusätzlich die Vektordatei `tests/rfc1982_vectors.json` (`rfc1982-v1`); AS5 (E110) muss
dieselben Vektoren bestehen. Die Serial einer Zonendatei liefert `named-checkzone` mit Exit-Code 0 und genau einer Zeile
`zone <name>/IN: loaded serial <N>` (E94).

**Konfigurationsnachweis K (E115)** – `named-checkconf -l` (Zonenliste `name class view type`) und `named-checkconf -px`
(Struktur; `-x` maskiert Schlüssel, `-p` ohne `-x` wird nie verwendet; Ausgaben werden weder gespeichert noch
protokolliert), beide als www-data mit Exit-Code 0 innerhalb der Frist. K ist für alle Zonen **unbestimmbar**, wenn eine
View außer `_default`, eine `view`-, `dlz`- oder `in-view`-Anweisung, `catalog-zones` oder `allow-new-zones yes`
vorkommt, wenn `directory` nicht eindeutig auflösbar ist, wenn im `directory` oder einem (auch relativen)
`new-zones-directory` eine Datei `*.nzd`, `*.nzf` oder `*.nzd-lock` liegt oder das Verzeichnis nicht lesbar ist
(Messung: eine liegen gebliebene NZD-Datei wird nach erneutem Setzen von `allow-new-zones yes` allein durch einen Reload
wieder aktiv), oder wenn N − A aus `rndc status` (`number of zones: N (A automatic)`; die Hint-Zone zählt mit) nicht
der Zeilenzahl von `-l` entspricht. Die Zonenzahl ist nur ein **schwacher Widerspruchsindikator**: Übereinstimmung ist nie
ein Nachweis (gemessen: Konfiguration ohne Reload geändert, 9 = 9 bei unterschiedlichen Zonen). Je Zone: **K = ja** bei
genau einer Zeile `IN _default master|primary`, genau einer Zonenanweisung nur mit `type` und `file` (Format des
Generators) und einem eindeutig aufgelösten Dateipfad (absolut bzw. relativ zu `directory`; Bestandteile `""`, `.` und
`..` unzulässig), der exakt der verwalteten Datei `zone_data_dir/db.<safeName>` entspricht (zusätzlich `realpath` des
Verzeichnisses). Gemessen: Zeigt `file` auf eine andere Datei mit gleicher Serial und anderem Inhalt, liefert BIND diese
aus – ohne die Pfadprüfung wäre eine reine Serial-Prüfung irreführend. **K = nein**, wenn keine Zeile für die Zone
existiert. Sonst unbestimmbar mit Grund (`zone_type_unsupported`, `zone_options_unsupported`, `zone_file_mismatch`, …).
K beschreibt die Konfiguration auf der Platte; deshalb muss die DNS-Antwort D immer zu K passen.

**Ausgelieferter Zustand D (E105)** – je Zone eine Abfrage `dig +norec +time=1 +tries=1 +nocookie +noall +comments
+answer +authority @127.0.0.1 <zone> SOA`, strenger Parser (genau ein Header mit Opcode QUERY, Flags mit `qr`, QUERY = 1,
Abschnittszahlen gleich den gelesenen Datensätzen, Klasse IN; der Exit-Code von `dig` unterscheidet nur Timeout und
Verbindungsfehler, E91). **served(s)**: NOERROR, `aa`, genau ein Antwortdatensatz SOA mit Owner = Zone. **not_auth** nur
bei K = nein: mit konfigurierter Elternzone P (nächster Vorfahr aus `-l`) muss die Antwort aus P stammen – NXDOMAIN bzw.
NODATA mit `aa` und SOA von P oder ein Referral unterhalb von P; REFUSED ⇒ unknown (Eltern-ACL). Ohne Elternzone: REFUSED
und erfolgreiche Kontrollabfrage (E116). **unknown**: alles andere, insbesondere SERVFAIL (kein Nachweis „nicht
geladen“; `rndc zonestatus` ist ohne sudoers-Erweiterung nicht verfügbar), Timeout, Verbindungsfehler, Parse-Fehler und
jede Antwort, die K widerspricht.

**Kontrollzone (E116)** – Konfiguration `l3_control_zone` (Standard `localhost`). Anforderungen: genau eine Zeile
`IN _default master|primary`, keine eigene `allow-query`/`allow-query-on` (dieselbe globale ACL wie ein nicht
konfigurierter Name; gemessen: eine Zone mit eigener ACL `any` antwortet auch bei globalem Ausschluss von 127.0.0.1), nicht
vom DNS-Manager verwaltet, Antwort NOERROR mit `aa`. `system/status` meldet in `observe`/`enforce`
`verification.control_zone` (`ok`, `missing`, `own_acl`, `managed`, `not_served`, `unverifiable`) und
`verification.config`. Fehlt sie, ist REFUSED ohne Elternzone `unknown` – sichtbar, auch für die erste Zone eines Servers
(Installationsanforderung in README und `AGENT_FENCING.md`).

**Vorher-Prüfung (E103)** – in `zone_sync` unter dem Agent-`flock`, nach dem Fencing und vor jeder Änderung; erste
zutreffende Zeile gilt. N = Serial der neuen Datei; `repair = {expect_file: sha256, expect_served: <serial> | "not_auth"}`
muss exakt passen (Kennzeichen aus einer Admin-Operation des Core, AS4).

| # | Datei | K | D | Aktion | Ablehnung (HTTP) | `repair` |
|---|---|---|---|---|---|---|
| 1 | unlesbar, nicht prüfbar, Symlink, keine reguläre Datei, Prüfung ohne Ergebnis | beliebig | – | – | `zone_state_unreadable` (503) | nein |
| 2 | sonst | unbestimmbar | – | – | `served_state_unknown` (503) | nein |
| 3 | sonst | ja/nein | unknown (auch SERVFAIL) | – | `served_state_unknown` (503) | nein |
| 4 | sonst | nein | served | – (Widerspruch) | `served_state_unknown` (503) | nein |
| 5 | sonst | ja | nicht served | – (Widerspruch) | `served_state_unknown` (503) | nein |
| 6 | fehlt | nein | not_auth | Neuinstallation | – | – |
| 7 | gültig (f) | nein | not_auth | N `newer` f; N = f mit identischen Bytes idempotent | `stale_serial`/`serial_conflict`/`serial_undefined` (409) | nein |
| 8 | ungültig, lesbar (h) | nein | not_auth | nur mit `repair` (h, `not_auth`) | `zone_state_invalid` bzw. `repair_mismatch` (409) | ja |
| 9 | fehlt | ja | served(s) | N `newer` s | wie #7 (`equal` ⇒ `serial_conflict`, keine Datei zum Vergleich) | nein |
| 10 | gültig (f) | ja | served(s) | N `newer` f und s; N = f = s mit identischen Bytes idempotent | wie #7 | nein |
| 11 | ungültig, lesbar (h) | ja | served(s) | nur mit `repair` (h, s) und N `newer` s | wie #8; `stale_serial` | ja |

Ein Reparaturkennzeichen in den Zeilen 6, 7, 9 und 10 wird abgelehnt (`repair_mismatch`); es hebt nie Fencing,
Unlesbarkeit, Unbestimmbarkeit oder die Monotonie gegenüber einer ausgelieferten Serial auf. Idempotent heißt: keine
Übernahme (`effect = unchanged`), Reload wie bisher. Gemessen (Fall B): Nach dem Löschen der Datei liefert BIND die Zone
weiter aus (auch nach einem Reload, „not loaded due to errors“), und eine ältere Datei wird danach ohne Einwand geladen
(„zone serial (50/100) has gone backwards“, DNS liefert Serial und Inhalt der älteren Datei) – deshalb Zeile 9.
**Wiederholte Beobachtung bei vorübergehenden Ladezuständen (B-M1-1, E165–E168)** – Während BIND eine große Zone lädt,
bleiben Abfragen vereinzelt aus, auch für unbeteiligte Zonen (Messung M1: Timeouts 100–345 ms nach dem Reload, die
ladende Zone SERVFAIL bis ≈ 1,6 s bei 300 000 RR). Die Matrix oben bleibt unverändert; geändert ist nur, wie oft
beobachtet wird. **E165:** Endet die erste Runde (K, D) in Zeile 2 oder 3 mit einem vorübergehenden Grund, wird mit der
Rundenfolge des AS2b-Pollings (`verifyPoll`: sofort, dann 50, 100, 200, 400, 500 ms) erneut beobachtet. Jede weitere
Runde ermittelt K mit einem frischen Nachweis und D mit einer eigenen Abfrage (ggf. eigener Kontrollabfrage); nichts
wird aus früheren Runden übernommen. Entschieden wird ausschließlich mit K und D derselben, letzten Runde; das Polling
endet, sobald sie nicht mehr vorübergehend ist (eindeutige Beobachtung, Serial-Entscheidung oder dauerhafter Grund) –
eine nachgewiesene Serial-Ablehnung wird nie wiederholt. Eine unvollständige Runde (Schritt wegen der Frist nicht
gestartet) bzw. eine an der Abschnittsfrist abgeschnittene, weiter vorübergehende Runde wird verworfen; es gilt die letzte
vollständige Runde – weiterhin unbestimmt, also Ablehnung mit ihrem eigentlichen Grund (z. B. `configured_not_served`,
SERVFAIL), nie eine Annahme. Der Dateizustand wird einmal bestimmt. **E166** (abschließend vorübergehend): K unbestimmbar mit `zone_count_mismatch`, `*_timeout`,
`*_not_started`, `*_error`; D `dns_timeout`/`process_timeout`; `configured_not_served` nur bei SERVFAIL;
`control_zone_not_served` nur bei Timeout bzw. SERVFAIL der Kontrollabfrage. Nicht vorübergehend (sofort wie bisher):
`rndc_status_unparsable` (umfasst `rndc status` mit Exit-Code ≠ 0, BIND nicht erreichbar; während eines Ladevorgangs
liefert `rndc status` nach M1 stets eine auswertbare Antwort), `*_rc`, `connection_refused`, REFUSED einer konfigurierten
Zone, strukturelle Gründe der Kontrollzone, Elternzonen-Gründe, unerwartete Antworten, Zeilen 1, 4, 5 und alle
Serial-Entscheidungen. **E167:** Fenster min(Beginn der Beobachtung + 6 s, TW − 10 s) – die 10 s Reserve decken Preflight
3 s, Reload 5 s, Antwort 1 s und Nachlauf 1 s; die erste Runde läuft unverändert, die Wiederholungen unter einer
Abschnittsfrist bis zum Fensterende (kein Prozess darüber hinaus); reicht die Restzeit nicht, bleibt es bei einer Runde.
Prozess-, Agent- und Core-Timeouts unverändert. Die Wiederholung läuft unter der Agent-Sperre (wie die Nachverifikation
von `conf_sync`). **E168:** `serial_check` enthält zusätzlich `rounds` und `elapsed_ms` (additiv; der Core prüft nur die
Pflichtfelder). Modus `off` (keine Vorher-Prüfung), observe-/enforce-Semantik, Codes und HTTP-Status unverändert.

**Monotonie ohne lokale Referenz** (Zeilen 6 und 8): Der Agent belegt nur, dass lokal weder Konfiguration noch eine
ausgelieferte Zone existiert, und verhindert über Fencing verspätete Läufe; die Serial einer ungültigen Datei verwendet er
nicht. Die Serial-Verantwortung liegt dann allein beim Core (E78: höher als DB-Serial und alle bestätigten, verifizierten
und gemeldeten Serials unter diesem Zonennamen); ein Fehler des Core ist für den Agenten nicht erkennbar.

**Reload, Wirkung und Rollback (E104)** – `effect` beschreibt ausschließlich die nachgewiesene lokale Datei- bzw.
Konfigurationswirkung: `none` (Bestand unverändert, kein Reload), `unchanged` (Anfrage erfüllt, Bestand unverändert),
`applied`, `partial`, `unknown` (nicht feststellbar, ob eine Änderung eingetreten ist). Ein erfolgreicher Reload (Exit-Code
0, E93) ist kein Nachweis, dass BIND die neue Serial geladen hat. `rollback` bezeichnet nur einen tatsächlich versuchten
Rollback (`ok`/`failed`); `not_attempted` bzw. ein fehlendes Feld: keiner. **Vorwärtsstrategie:** Nach einem
Reload-Versuch gibt es keinen Rollback (ein abgebrochener `rndc` kann den Reload ausgelöst haben; eine zurückgelegte ältere
Datei würde beim nächsten Reload einen Downgrade bewirken). `zone_sync`: Ablehnung bzw. Frist vor dem `rename` ⇒
`effect = none`; gescheiterter Verzeichnis-`fsync` ⇒ 500 `persist_unconfirmed`, `rollback = not_attempted`,
`effect = unknown`; Reload mit Exit-Code ≠ 0 bzw. abgebrochen ⇒ 500 `reload_failed`/`reload_timeout`,
`effect = applied`, `bind_state = unknown`, die Datei bleibt; Erfolg ⇒ 200 mit `reload` (Status, Exit-Code) und
`installed` (Serial, sha256). `conf_sync`: der bestehende Rollback vor dem Reload bleibt (gelungen ⇒ `effect = none`,
gescheitert ⇒ `effect = unknown`); danach wie `zone_sync`. `zone_cleanup`: Ergebnis je Zone (`zones`: `conf`/`file` =
`removed`/`absent`/`kept`/`unknown`) und Vorrangregel für den Gesamtwert: nachgewiesene Änderung (`zones.conf` ersetzt
oder eine Datei entfernt) mit Rest (`kept`/`unknown`) ⇒ `partial`; ohne Rest ⇒ `applied`; keine nachgewiesene Änderung,
aber `unknown` ⇒ `unknown`; sonst `none`; ohne Verwaiste ⇒ `unchanged`. Ein eingetretener Teilzustand ist nie `none`.

**Restore** – Restore ist eine fachliche Operation des Core (E85, Abschnitt 13): Ein historischer Inhalt wird als neue
Revision gespeichert und regulär mit einer neuen, höheren Serial (E78) veröffentlicht. Eine frühere DNS-Serial wird nie
zurückgeschrieben. Für den Agenten ist ein Restore eine gewöhnliche Vorwärtsänderung; der Verzicht auf einen
Agent-Rollback schränkt H5 nicht ein.

**Fristen (E117)** – Arbeitsende TW = Anfragebeginn + 24 s (harte Grenze 25 s, Core-Timeout 30 s). Jeder externe Prozess
läuft ohne Shell in einer eigenen Prozessgruppe (`setsid`) mit min(Obergrenze, TW − jetzt): `named-checkzone` 8 s,
`named-checkconf` 3 s, `rndc status` 3 s, `rndc reload` 5 s, `dig` 1,5 s; reicht die Restzeit nicht, wird er nicht
gestartet. Bei Ablauf SIGTERM an die Gruppe (sudo mit `use_pty` leitet ihn an `rndc` weiter), nach 0,5 s SIGKILL; danach
keine verwaisten Prozesse (gemessen: blockierter Steuerkanal, Abbruch nach etwa 5 s, kein `rndc` und kein `sudo` mehr). Die
Agent-Sperre wird nicht blockierend mit Wiederholung angefordert; **vor jedem Sperrversuch** wird geprüft, ob noch mehr
als die Reserve (8 s) bis TW verbleibt – sonst `lock_timeout` (503, `effect = none`), auch wenn die Sperre frei wäre
(Review AS2a). Nach einer möglicherweise wirksamen Änderung erzeugt eine Frist nie `effect = none` und nie einen
angeblichen Rollback. **`system/status`** führt in `observe`/`enforce` auch `pgrep` (2 s), `rndc status` (3 s) und `dig`
(`+time=1 +tries=1`, 1,5 s) über den Prozess-Runner aus (Review AS2a); ein nicht abgeschlossener Prozess (auch im
Konfigurationsnachweis) ergibt 503 mit `code = status_timeout` und `bind.timeouts`. Die DNS-Testabfrage gilt nur bei
Exit-Code 0 und einer Antwortzeile ohne `;` als erfolgreich (gemessen: `dig +short` schreibt die Timeout-Meldung auf
stdout). Nur der ausdrücklich konfigurierte Modus `off` verwendet den bisherigen Ablauf; `observe`/`enforce` ohne
PHP-Erweiterung `posix` antworten mit 503 `agent_requirement_missing`, ein fehlender oder unbekannter `fencing_mode`
(E118) mit 503 `fence_misconfigured` – jeweils früh und ohne externen Prozess, mit dem `fencing`-Zustand. In
`off` ist `system/status` unverändert (Golden G11, ohne `posix` G12). **Außerhalb des AS2a-Umfangs** bestehen weiterhin
unbeschränkte Prozessaufrufe in `system/control` (`reload-bind`), `zones/conf_check` und `zones/zone_check` sowie im
Modus `off` aller Endpunkte; die DNS-Testabfrage von `system/status` in `off` wertet eine `dig`-Fehlermeldung als
Erfolg. Behebung nur nach gesonderter Entscheidung.

**Klassifizierung (E113)** – `PublishTargetClassifier` ordnet Antworten mit `effect` nach HTTP-Status × Agent-Status ×
`effect` ein: 200/success mit `applied`/`unchanged` ⇒ `ok`; 200/success mit `partial` ⇒ Cleanup `partial`, sonst
`unknown`; 200/success mit `none`/`unknown` ⇒ `unknown` (Widerspruch); Fehler mit `none` ⇒ `rejected`; Fehler mit
`unchanged` ⇒ `unknown`; Fehler mit `applied`/`partial` ⇒ Cleanup `partial`, sonst `unknown`; Fehler mit `unknown` ⇒
`unknown`; unbekannter Wert oder 200/error bzw. ≠ 200/success ⇒ `unknown`. Ohne `effect` (Agenten in `off`) gilt E63
unverändert. Die operative Auswertung (HTTP 200 = Erfolg, `changed`/`bind_dirty`, Meldungen) bleibt unverändert (J8);
auch `ok` ist kein Nachweis des geladenen Stands.

**Tests (AS2a)** – `tests/agent/as2a_pure_test.php` (R RFC-1982-Vektoren, Z `named-checkzone`, P dig-Parser mit
Ausgaben von BIND 9.20, K `-px`-Parser und Pfadauflösung, A Vorrangregel, KL Klassifizierer einschließlich unveränderter
Einordnung ohne `effect`) und `tests/agent/as2a_test.py` gegen die installierte BIND-Instanz (E Matrix nach E103, K
Konfigurationsnachweis, D ausgelieferter Zustand, O `observe`, C Reload/Effekt/Rollback und Cleanup-Teilzustand, T
Fristen, G `off` gegen den Basis-Commit einschließlich Fehler- und Timeoutpfaden, M Mutationsproben, Z Rückbau).
Einzelheiten `tests/agent/README.md`. Die AS1-Regression läuft unverändert; da ihre Datei-Sandbox keinen passenden BIND
hat, ersetzt sie ausschließlich `agentPreTransferGate()` in ihrer Sandbox-Kopie des Agenten (`tests/agent/as2a_as1_regression.sh`);
der Produktionscode enthält keinen Schalter, der die Prüfung abschaltet.

## 5g. Festlegungen AS2b (umgesetzt)

**Umfang (E111)** – Polling und Nachverifikation nach dem Reload in `conf_sync`, Nachweis der Entfernung im Cleanup
(E92), rundenbezogener Speicher der Kontrollzone, zusätzliche Antwortfelder. Ausschließlich mit den AS2a-Bausteinen
(`dnsQuery`/strenger Parser, `dnsConfigProof`/`dnsZoneConfigState`, `dnsServedState`, `dnsZoneFileState`, Prozessfristen);
neuer Baustein `agent/inc/dns_verify.php`. Unverändert: `zone_sync` (E108), `system/status`, Core, `web/`, Schema, Modus
`off` (E101). E109 (`zone_verify`) und E110 (RFC-1982-Klasse im Core) bleiben zurückgestellt.

**Messung M1 (20.11.2026, ns2, installierter `named` 9.20.24)** – 240 Läufe (Hinzufügen/Entfernen ohne und mit
Elternzone, Zone mit 300 000 RR, Reload ohne Änderung; je zwei Messmodi): `rndc reload` kehrt nach 32–40 ms zurück; die
Zonenzahl aus `rndc status` war in allen Läufen bei der ersten Beobachtung korrekt, K nach dem Reload nie unbestimmbar;
kleine Zonen sind in der ersten Runde ausgeliefert bzw. entfernt (D nach ≈ 0,05–0,12 s), eine Zone mit 300 000 RR nach
1,53–1,70 s (davor SERVFAIL bzw. DNS-Timeout); während des Ladens blockiert `rndc status` bis 1,59 s und Abfragen an
unbeteiligte Zonen fielen vereinzelt aus (Befund **B-M1-1**). Keine Rückfälle, Rückbau nachgewiesen. Rohdaten unter
`/root/as2b-m1-20261120-135113` auf ns2.

**Polling und Zeitbudget (E106, E119, E120)** – unter der Agent-Sperre (die Sperre wird erst nach der Nachverifikation
freigegeben). Erste Runde unmittelbar nach dem Reload, danach Wartezeiten 50, 100, 200, 400 ms, dann 500 ms; Fensterende
min(Reload-Ende + 10 s, TW − 1 s); keine Runde beginnt und keine Wartezeit endet nach dem Fensterende. Die Verifikation
läuft mit dieser Abschnittsfrist (`agentWithSectionDeadline()` in `proc.php`): Jeder externe Prozess erhält höchstens
die Restzeit des Abschnitts und wird nicht gestartet, wenn sie nicht für die Mindestlaufzeit reicht; TW bleibt die
absolute Grenze, ohne Abschnitt ist `proc.php` unverändert. **Vorabnachweis im Cleanup** (für E123): nur mit mindestens
20 s Restzeit; er läuft mit der Abschnittsfrist TW − 10 s (Preflight 3 s + Reload 5 s + Antwortreserve 1 s + Nachlauf
eines abgebrochenen Prozesses 1 s), sodass die AS2a-Schritte danach ihr Budget behalten; nach dem Nachweis wird die
Restzeit erneut geprüft (mindestens 9 s, sonst Ergebnis verworfen). Reicht die Zeit nicht: `unknown`/`budget_exhausted`,
kein Ersatznachweis. Mit den heutigen Obergrenzen (9 s für den Nachweis) begrenzt bereits die Eintrittsschwelle; die
Abschnittsfrist ist eine zweite, unabhängige Sicherung (rein getestet, Gruppe S).

**Prüfsequenz und Endergebnis (R1–R4)** – R1: Ein Ergebnis entsteht nur aus einem Tupel derselben Runde (Reload dieses
Aufrufs, K aus einem nach dem Reload erzeugten Nachweis, Datei F einmal unter der Sperre, D nach K dieser Runde). R2: Keine
DNS-Beobachtung und kein Kontrollzonen-Ergebnis wird in eine spätere Runde übernommen; K und F werden nur bei
vorübergehendem Grund erneut ermittelt (`zone_count_mismatch`, `rndc_status_unparsable`, `*_timeout`, `*_not_started`,
`*_error` bzw. abgebrochenes `named-checkzone`). R3: `verified` und `absent` beenden die Prüfung der Zone (Konfiguration
und Datei bleiben unter der Sperre unverändert; `system/control reload` nutzt dieselbe Sperre). R4: `serial_differs` und
`still_served` nur aus der letzten vollständigen Runde; ist sie unbekannt ⇒ `unknown` (`last_round_unknown`); eine
unvollständige Runde (Schritt wegen der Frist nicht gestartet) ersetzt die letzte vollständige nicht; ohne vollständige
Runde ⇒ `unknown` (`budget_exhausted`).

**`conf_sync` (E107, E121)** – Zone = `zone_name` der Anfrage (normalisiert); geprüft wird ausschließlich diese Zone.

| F (verwaltete Datei) | K | D | Ergebnis |
|---|---|---|---|
| Prüfung abgebrochen | – | – | Runde unvollständig |
| fehlt / ungültig / unlesbar | – | – | `unknown` (`file_*`), fest |
| gültig (f) | vorübergehend unbestimmbar | – | weiter |
| gültig | strukturell unbestimmbar / nein | – | `unknown` (`config_*`), fest |
| gültig | ja | served(s), s = f | **`verified`**, fest |
| gültig | ja | served(s), s ≠ f | weiter; letzte Runde ⇒ `serial_differs` |
| gültig | ja | SERVFAIL, Timeout, sonst | weiter; letzte Runde ⇒ `unknown` |

Nach gescheitertem Reload keine DNS-Abfrage (`unknown`, `reload_<status>`, E122). Geprüft wird gegen die verwaltete
Datei, nicht gegen den Publish-Versuch (auch nach abgelehntem `zone_sync`); `file_sha256` erlaubt dem Core ab AS4 die
Zuordnung. Antwortfeld `verification`: `state`, `reason` (ggf. `last_reason`), `zone`, `file_serial`, `file_sha256`,
`served_serial`, `served_rcode`, `served_reason`, `config_state`, `config_reason`, `rounds`, `elapsed_ms`, `window_ms`,
`observations` (vollständige Runden, Anzahl `serial_differs`/`unknown`, zuletzt ausgelieferte Serial). Kein Feld
`cmp`/`serialCompare` (Freigabe AS2b).

**Cleanup (E92, E122–E124)** – Zonennamen nur aus dem Vorabnachweis: Kandidat ist jede Zone mit K = ja, deren
verwaltete Datei genau `<zone_data_dir>/db.<base>` ist; nur bei genau einem Kandidaten (sonst `zone_name_unresolved`
bzw. `zone_name_ambiguous`, keine Ableitung aus dem Dateinamen). Seit E128 (E156): Name aus der einzigen Zonenanweisung,
deren `file` genau auf `<zone_data_dir>/db.<base>` auflöst, mit K = ja gegen genau diesen Pfad (Abschnitt 5l). Geprüft werden alle Verwaisten (auch mit verbliebener
Datei, da `zones.conf` sie nicht mehr einbindet).

| Reload | K (nach Reload) | D (gleiche Runde) | Ergebnis |
|---|---|---|---|
| ≠ ok | – | autoritative SOA (eine Runde, nur SOA-Abfrage) | `still_served` |
| ≠ ok | – | sonst | `unknown`, nie `absent` |
| ok | nein | not_auth (Elternzone bzw. REFUSED mit Kontrollzone `ok` derselben Runde) | **`absent`**, fest |
| ok | ja / strukturell unbestimmbar | served | weiter; letzte Runde ⇒ `still_served` (R4) |
| ok | ja / strukturell unbestimmbar | sonst | `unknown`, fest (`absent` in diesem Aufruf ausgeschlossen) |
| ok | nein | `control_zone_missing`/`own_acl`/`managed`, `refused_with_parent` | `unknown`, fest |
| ok | nein / vorübergehend | served | weiter; letzte Runde ⇒ `still_served` |
| ok | nein / vorübergehend | sonst | weiter; letzte Runde ⇒ `unknown` |

Fest werden damit nur `absent` (R3) und `unknown`; `still_served` entsteht – außer nach gescheitertem Reload (E122, genau
eine Runde) – ausschließlich aus der letzten vollständigen Runde (R4, Review PR #105, Befund R1).
Zusätzlich je Zone `zones[].name`, `served`, `served_reason`; `verification` mit `rounds`, `elapsed_ms`, `window_ms`,
`control_queries` (tatsächlich gestartete dig-Prozesse der Kontrollabfrage, auch mit Timeout oder fehlerhafter Antwort;
Grundlage ist `dnsQuery()['started']` aus dem Prozessstatus, im Abfragepfad durchgereicht als
`dnsControlZoneState()['queried']`, die übrigen Rückgaben von `dnsControlZoneState()` bleiben unverändert; nicht
gezählt werden `missing`, `own_acl`, `managed` und `unverifiable` ohne Abfrage sowie nicht gestartete bzw. nicht startbare
Prozesse `dig_not_started`/`dig_error` – Review PR #105, Befund R2) und `name_proof` (`state`, `reason`, `ms`,
`remaining_ms`). **Kontrollzonen-Speicher (E124):**
wiederverwendet nur innerhalb derselben Runde, nur für denselben Konfigurationsnachweis (Vergleich in
`dnsServedState()`), nur auf dem Pfad „keine Elternzone, REFUSED ohne `aa`, leere Abschnitte“ und unter der Agent-Sperre;
ohne Speicher (`zone_sync`) unverändert je Aufruf.

**Antwortvertrag (E125)** – nur zusätzliche Felder; HTTP-Status, `status`, `message`, `effect`, `rollback`, `code` und
die Klassifizierung im Core (E113) bleiben unverändert. PHP-Log `[verify]` nur ohne positiven Nachweis.

**Grenzen** – `verified` belegt Serial-, nicht Inhaltsgleichheit (E107). Die Herkunft einer Zonenanweisung ist aus
`named-checkconf -px` keiner Datei zuzuordnen: Steht dieselbe Zone mit der verwalteten Datei auch anderswo in der
Konfiguration, kann `verified` dennoch zutreffen (Fakt über die verwaltete Datei). Zonennamen mit Großbuchstaben oder
abschließendem Punkt waren bis E128 in AS2a/AS2b nicht verifizierbar; seit E128 gelten sie wie kanonische Namen
(Abschnitt 5l). Ende-zu-Ende-Reserve: Der Agent
startet nach TW keinen Prozess mehr; ob Verbindungsaufbau, TLS und Upload zusammen mit 24 s Arbeitszeit sicher unter dem
cURL-Timeout des Core (30 s) bleiben, ist nicht garantiert und wird im Stufentest gemessen (Risiko, keine Änderung).

**Stufentest über den installierten Core (20.11.2026, ns2 auf `ceef51f` in `observe`, Core ns1 auf `6bb229d`)** –
Werkzeug `tests/agent/as2b_stage.php` (PublishService wie die Web-Adapter; Einzelaufrufe mit den cURL-Einstellungen des
Core und Teilzeiten). Direktes `conf_sync`: 218–220 ms gesamt (Verbindung 0,4 ms, TLS ≈ 11 ms), `verified` in Runde 1
(143 ms); bisheriger Agent (`off`): 65–98 ms. Cleanup einer fremden Zone: `absent` in Runde 1, eine Kontrollabfrage,
230 ms. Publish Zone 0,73 s; Publish All mit Full Rebuild (6 Zonen) 4,38 s (bisher in `off` 2,69 s; die Differenz
enthält auch die AS2a-Prüfungen in `observe`). Nahe am Timeout (Agent-Sperre 15,3 s gehalten, DNS blockiert): 22,6 s
gesamt, Fenster auf 7,9 s gekürzt, 7,4 s Reserve zum cURL-Timeout, Einordnung `ok`. Publish All mit blockiertem DNS auf
ns2: 69,4 s (je Zone `zone_sync` fail-closed abgelehnt nach AS2a und `conf_sync` mit 10,16 s Nachverifikation ⇒ alle
Zonen `partial`, `bind_dirty = 1`); ein gleichzeitiger Publish Zone mit 5 s Sperr-Wartezeit (DynDNS-Pfad) endete nach
5,0 s mit `locked`, die Zone blieb ausstehend; der nächste reguläre Lauf (4,39 s) stellte den konsistenten Zustand her.
Rückbau: ns2 auf `6bb229d`, Konfiguration byte-gleich (`0640 root:www-data`, `off`), H entfernt; einzige Abweichung
unter `/etc/bind` sind die regulär fortgeschriebenen Serials (Datenbank = Datei = DNS auf ns1 und ns2).

**Tests (AS2b)** – `tests/agent/as2b_pure_test.php` (B Rundenfolge, W Fensterende, P Polling-Steuerung mit simulierter
Uhr, DL/DR Entscheidungsmatrizen, F R3/R4, N Zonennamen; mit Ersatzprogrammen statt BIND: C Kontrollzonen-Speicher, S
Abschnittsfrist, L Abläufe mit Antwortfolgen, BU Eintrittsschwelle und größter Verbrauch des Vorabnachweises),
`tests/agent/as2b_test.py` gegen die installierte BIND-Instanz (V, N, R, B, M, Z) und `tests/agent/as2b_as1_regression.sh`.
Einzelheiten `tests/agent/README.md`.

## 5h. Festlegungen AS3 (umgesetzt)

**Umfang** – reines Schema-Paket (Migration 006): `zones.soa_serial` → `INT UNSIGNED` (E79) und die Tabelle
`zone_server_verification` (E87), dazu `SchemaCheck`, Neuinstallationsschema, Migrationsskript, Tests und Dokumentation.
Unverändert: `generate_next_serial()` und die Serial-Strategie (AS5), Generator, Publish-Ablauf und -Journal, Historie
(Snapshots enthalten keine Serial, Heads und Revisionen ändern sich durch Serial-Änderungen nicht), Agent,
Core-Verifikation (AS4), Web-Adapter und Oberfläche. Die neue Tabelle wird bis AS4 weder gelesen noch geschrieben.
Grenze bis AS5: Eine Veröffentlichung mit Serial 4294967295 endet mit `error` (Rollback, keine Datei, keine Serial
verbraucht; die nächste Serial 4294967296 weist bereits `named-checkzone` zurück, die Spalte würde sie ebenfalls
ablehnen); bisher galt dasselbe bei 2147483647 (Wertebereich der Spalte).

**Spalte (E79)** – `soa_serial INT UNSIGNED NOT NULL DEFAULT 2025010101`; `SchemaCheck` erwartet
`int(10) unsigned`/`NO`/`2025010101`. PDO liefert Werte über 2³¹−1 unverfälscht (PHP mit 64-Bit-Ganzzahlen).

**Tabelle `zone_server_verification` (E87)** – Primärschlüssel `(zone_id, server_id)`, je Paar höchstens eine Zeile;
Indizes auf `zone_name` und `server_id`. **Keine Fremdschlüssel** (retentionsfest: Zeilen überdauern das Löschen von
Zone oder Server; `zone_name` und `server_name` halten den Namen zum Zeitpunkt der Beobachtung fest). Zwei Teile:

| Teil | Spalten | Bedeutung |
|---|---|---|
| letzte Beobachtung | `last_state` (`verified`, `serial_differs`, `still_served`, `absent`, `unknown`), `last_reason` (Grundcode `[a-z0-9_:]{1,64}` oder NULL), `last_method` (`conf_sync`, `cleanup`, `zone_verify`, `monitoring`), `last_served_serial`, `last_file_serial`, `last_file_hash`, `last_run_id`, `last_attempt_id`, `last_observed_at` | wird bei jeder Beobachtung vollständig ersetzt |
| letzter positiver Nachweis | `verified_serial`, `verified_file_hash`, `verified_at`, `verified_run_id` | nur bei `verified` gesetzt; bleibt bei späteren negativen oder unbestimmten Beobachtungen erhalten |

Serials sind `INT UNSIGNED`, Hashes `CHAR(64)` aus `[0-9a-f]`, Lauf- und Versuchsnummern `BIGINT UNSIGNED` (wie
`publish_runs.id`/`zone_publish_attempts.id`, ohne Fremdschlüssel), Zeitpunkte `DATETIME(6)`.

**CHECK-Bedingungen und NULL-Semantik** – MariaDB wertet eine CHECK-Bedingung mit Ergebnis UNKNOWN (NULL) als erfüllt.
Jede Bedingung ist deshalb so formuliert, dass jeder Zweig mit `IS NULL`/`IS NOT NULL` abgesichert ist und für jede
Belegung TRUE oder FALSE ergibt; Vergleiche stehen nur hinter `IS NOT NULL`-Wächtern.

| CHECK | Regel |
|---|---|
| `chk_zsv_target` | `zone_id ≥ 1`, `server_id ≥ 1`, Namen nicht leer |
| `chk_zsv_reason` | `last_reason` NULL oder Grundcode |
| `chk_zsv_hashes` | beide Hashes NULL oder 64 Kleinbuchstaben-Hex |
| `chk_zsv_last_state` | `verified`: ausgelieferte = Datei-Serial, Dateihash gesetzt; `serial_differs`: beide Serials gesetzt und verschieden; `still_served`: ausgelieferte Serial gesetzt; `absent`: keine ausgelieferte Serial; `unknown`: keine Bedingung |
| `chk_zsv_verified_bundle` | `verified_serial`, `verified_file_hash` und `verified_at` gemeinsam gesetzt oder gemeinsam NULL; `verified_run_id` darf NULL sein (Nachweis ohne Lauf, z. B. künftiges Monitoring), ist ohne Nachweis aber NULL |
| `chk_zsv_verified_order` | `verified_at ≤ last_observed_at` |
| `chk_zsv_verified_current` | bei `last_state = verified` entspricht der positive Nachweis genau der letzten Beobachtung (Serial, Dateihash, Zeitpunkt) |

**Datenvertrag für AS4** – Schreibregeln (Upsert, Reihenfolge, Sperren, Quelle je Methode) legt AS4 fest. Verbindlich
aus AS3: Eine Beobachtung ersetzt nur den Teil „letzte Beobachtung“; der positive Nachweis wird nur durch eine neue
Beobachtung `verified` ersetzt und nie unbeabsichtigt entfernt (ein teilweises Löschen weisen die CHECKs ab). `verified`
belegt Serial-Übereinstimmung, nicht Inhaltsgleichheit (E107). Retention (Meilenstein R) muss die letzten positiven
Nachweise erhalten.

**Migration 006** – zwei atomare Schritte (a: Tabelle, b: Spalte), ausgeführt nur über
`scripts/migrate_006_zone_serial_verification.sh` in genau einer Datenbanksitzung: strikter `sql_mode` und
`lock_wait_timeout = 10` auf der DDL-Verbindung, `GET_LOCK('dnsmanager_publish_all', 0)` mit Besitznachweis vor und nach
jeder DDL, Preflight unter dem Lock, nur fehlende Schritte, Zeilenzahl und Serial-Kennwerte vorher = nachher; keine
Abschaltung von Fremdschlüssel- oder CHECK-Prüfungen. Exitcodes, Teilzustände, Wiederanlauf, Rollout-Voraussetzungen
(ruhiges Zeitfenster; der Publish-Lock schließt andere Fachtransaktionen nicht aus, deren Metadatensperre begrenzt
`lock_wait_timeout`) und der eingeschränkte Rückweg: `sql/migrations/README.md`, Abschnitt 006.

**Tests (AS3)** – `tests/history/migration006_test.sh` (Q01–Q16: fehlende Vorgänger, Grundablauf mit Sitzungsparametern
und Lock auf derselben Verbindung, keine DDL bei vollständigem Schema, beide Teilzustände, abweichende Spalte und
Tabelle, negative Serial, belegter Lock, Lock-Besitz während des Wartens auf die Metadatensperre, Abbruch nach
`lock_wait_timeout` mit Wiederanlauf, Zustandsänderung und Lock-Verlust in Mutationskopien, Neuinstallation = Migration,
frühere Skripte, Rückweg) und `tests/history/as3_test.php` unter RR und RC (C Datenvertrag, S 32-Bit-Serials mit dem
echten Generator, O altes Schema, K alter Code mit neuem Schema, T statische Unverändertheit).

## 5i. Festlegungen AS4a (umgesetzt)

**Umfang:** reines Schema- und Kompatibilitätspaket. Es umfasst Migration 007, die Kompatibilitätsbrücke im
`SchemaCheck`, das Neuinstallationsschema, das Migrationsskript, Tests und Doku. Unverändert bleiben Publish,
Journal-Schreibpfade, Monitoring, Agent, Web-Adapter und Oberfläche. Die neuen Spalten werden erst ab AS4b geschrieben.
Planungsgrundlage und Entscheidungen O1–O10 sowie K1–K3: Freigabe vom 21.11.2026.

**Journal-Ergebnisfelder (J4a, Migration 007a/007b):**
- Je Kanal speichert `zone_publish_targets` das tatsächlich verwendete Protokoll (`zone_protocol`/`conf_protocol`:
  `legacy` ohne `effect`, `as2` mit `effect`), `effect`, Reload-Ergebnis und Fencing-Entscheidung mit Code. Für
  `zone_sync` kommt der installierte Stand hinzu (`zone_installed_serial`/`zone_installed_hash`, siehe unten), für
  `conf_sync` das L3-Ergebnis (`conf_verify_state` verified/serial_differs/unknown, Grund, Datei-Serial, Datei-Hash,
  ausgelieferte Serial).
- `publish_cleanup_results` speichert Protokoll, `effect`, Fencing und **nur Zähler** des Entfernungsnachweises
  (absent, still_served, unknown, nicht eindeutig zuordenbar; Q5).
- Die Felder werden einmal zusammen mit dem Endzustand des Kanals geschrieben, nie danach (J4a).
- `agent_protocol` bleibt unverändert. Es bezeichnet **nur den Registrierungszustand** (J2) und sagt nichts über die
  spätere Agent-Antwort (K3).

**Fencing-Domäne (E74, O2, 007c):** `system_status.fence_domain` (UUID in Kleinbuchstaben, NULL = nicht
initialisiert). AS4b initialisiert sie per Admin-CLI und prüft sie **vor J6/J1** gegen die Web-Konfiguration (K2).

**CHECKs (K1):**
- MariaDB wertet UNKNOWN als erfüllt. Deshalb steht jeder Vergleich einer NULL-fähigen Spalte in seinem AND-Zweig
  hinter `<spalte> IS NOT NULL`, und jede Belegung ergibt TRUE oder FALSE.
- `chk_zpt_zone_agent`/`chk_zpt_conf_agent`/`chk_pcr_agent`: Protokoll nur mit Antwort (`ok`/`rejected`/`unknown`);
  Legacy ohne AS2-Felder; `as2` mit `effect`; ohne Protokoll keine AS2-Felder.
- `chk_zpt_zone_installed` (Review PR #107, R1): Serial und Hash gemeinsam, nur mit nachgewiesener Dateiübernahme
  (`zone_protocol = as2`, `zone_effect` applied/unchanged) und Reload-Bericht des Agenten. Zulässig bei
  `zone_sync = ok` mit `zone_reload = ok` (HTTP 200) und bei `zone_sync = unknown` mit `zone_reload`
  failed/timeout/not_started: `zone_sync` liefert `installed` auch bei gescheitertem Reload (HTTP 500), nach E113
  `unknown`. Der installierte Stand ist ein **technischer Rohwert** der Antwort, nie selbst eine L2- oder
  L3-Bestätigung. Ohne Agentenantwort (Transport-Timeout), bei `effect` none/partial/unknown, bei `rejected`/`failed`
  und bei widersprüchlicher Kombination (z. B. `unknown` mit Reload `ok`) werden keine Werte gespeichert. Die
  operative Einordnung und die Flags bleiben unverändert (E113, J8).
- `chk_*_fence`: Code nur mit Entscheidung.
- `chk_zpt_conf_verify`: `verified` nur mit gleichen Serials, Datei-Hash und `conf_sync = ok`; `serial_differs` mit
  beiden, verschiedenen Serials; ohne Zustand keine Werte.
- `chk_pcr_served`: Zähler gemeinsam und nur bei `as2`.
- `chk_ss_fence_domain`: UUID-Form.
- Negativtests decken widersprüchliche NULL-Kombinationen ab, z. B. `zone_protocol` NULL bei gesetztem `zone_effect`
  (`tests/history/as4a_test.php`, Gruppe C). Zur Gegenprobe akzeptiert die NULL-unsichere Form diese Kombination
  (K06).

**Kompatibilitätsbrücke:**
- `SchemaCheck::HISTORY_TABLES_007` enthält die exakte Signatur der zwei Journaltabellen nach 007.
- `evaluateHistory()` akzeptiert für genau diese Tabellen je Tabelle die bisherige **oder** diese Signatur, auch
  gemischt (Teilzustände). Alle übrigen Tabellen und jede andere Struktur bleiben strikt; `HISTORY_TABLES` und
  `REQUIRED` sind unverändert.
- Die Skripte 002–006 bewerten über denselben `SchemaCheck`.
- Der AS3-Code ist nach 007 nicht mehr zulässig (fail-closed).
- AS4b ersetzt die Einträge durch die 007-Signatur, entfernt die Brücke und nimmt `system_status.fence_domain` in
  `REQUIRED` auf.
- Rollout und Rückfall: `sql/migrations/README.md`, Abschnitt 007.

**Ordnungs- und Schreibvertrag für AS4b** (festgelegt, nicht Teil von AS4a):
- `zone_server_verification` bleibt unverändert (O7).
- `last_run_id` ist „Lauf, auf den sich die Beobachtung bezieht“: für Publish der erzeugende Lauf, für Monitoring der
  zuletzt abgeschlossene Lauf vor Beginn der Beobachtung (Wasserstand).
- Bei gleichem Schlüssel gilt die ausdrückliche Rangfolge (K3):
  - Publish `conf_sync` < Publish `cleanup` desselben Laufs < Monitoring mit gleichem Wasserstand;
  - Monitoring nach Monitoring desselben Wasserstands gilt als später;
  - keine alphabetische und keine ENUM-Reihenfolge, nie die Serial.

**Tests (AS4a):**
- `tests/history/migration007_test.sh` (R01–R14): fehlende Vorgänger, Grundablauf mit Sitzungsparametern, Lock und
  Kennwerten, keine DDL bei vollständigem Schema, **alle Teilzustände** mit nur den fehlenden Schritten, abweichende
  Strukturen (auch die NULL-unsichere CHECK-Form), belegter Lock, Lock-Besitz während des Wartens, Abbruch nach
  `lock_wait_timeout` mit Wiederanlauf, Zustandsänderung und Lock-Verlust in Mutationskopien, Neuinstallation =
  Migration, frühere Skripte vor und nach 007, Notfall-Rückbau.
- `tests/history/as4a_test.php` unter RR und RC: G Brücke, C CHECK-Vertrag, K Code × Schema, V unveränderter
  Journalablauf vor/nach 007, S statische Nachweise.

## 5j. Festlegungen AS4b (umgesetzt)

**Umfang:** Core-Integration der Agent-Sicherheit und L3-Verifikation auf dem Schema nach Migration 007. Grundlage:
AS4-Plan Abschnitt 6 mit O1–O10, K1–K3 und R1, Freigabe vom 21.11.2026. Nicht enthalten: AS5 (Serial-Strategie im
Core, E110), AS6 (Aktivierung `enforce`), History-UI, Discard und Restore. Fencing bleibt in der Auslieferung `off`; der
Code aktiviert nichts von selbst. Datenbankschema unverändert (keine Migration 008, keine neue Spalte).

**Schema (E):**
- Der Code verlangt 007 strikt: `SchemaCheck::HISTORY_TABLES` enthält für `zone_publish_targets` und
  `publish_cleanup_results` die Signatur nach 007, `REQUIRED` zusätzlich `system_status.fence_domain`. Vor oder während
  007 ist der Login fail-closed (genau die Befunde der offenen Schritte).
- Die Brücke aus AS4a bleibt nur als Sicht des Migrationswerkzeugs: `HISTORY_TABLES_PRE007` mit der Signatur vor 007 und
  `evaluateHistory($rows, acceptPre007: true)` in `schema_history-cli.php evaluate`. Die Skripte 005–007 erkennen damit
  weiterhin beide Stände.
- Operativer Rückfall ist der AS4a-Code (`17241fb`) auf dem Schema nach 007; der Notfall-Rückbau von 007 setzt den
  AS4a-Code voraus (`sql/migrations/README.md`, Abschnitt 007).

**Fencing im Core (A, E74, E83, F5):**
- `FenceContext`: Vor jedem Lauf, unter dem Publish-Lock und **vor J6/J1** (K2), müssen `system_status.fence_domain` und
  die Web-Konfiguration (`FENCE_DOMAIN` in `ui_config.php`) gesetzt, gültig (UUID in Kleinbuchstaben) und gleich sein.
  Sonst Ergebnis `exception` mit „Fencing: …“, ohne Journal-Eintrag, ohne Agent-Aufruf, Flags unverändert. Das gilt für
  Publish All, Publish Zone und den DynDNS-Publish.
- Token ist die registrierte Lauf-ID (J1). `zone_sync`, `conf_sync` und `zone_cleanup` erhalten `fence_token` und
  `fence_domain`; andere Endpunkte (`system/status`, `zone_verify`) nie. Agenten in `off` ignorieren die Felder (E95).
- `PublishJournal::beforeAgentCall()` prüft unmittelbar vor **jedem** Agent-Aufruf Publish-Lock und laufeigene Sperre
  (`PublishLedger::assertRunAlive`). Bei Verlust: Ziel `failed` mit lokalem Code `run_lock_lost` (sicher nicht
  gesendet), Ausnahme `RunLockLost`, kein weiterer Request; der Lauf endet als `exception`, die Flags gehen 2 → 1.
- **Restore-Abgleich (E81, O3):** Vor J6/J1 fragt der Core `system/status` aller aktiven Server ab
  (`FenceStatusProvider`, Frist 5 s). Meldet ein Agent in `observe`/`enforce` einen Höchststand H ≥ nächster Lauf-ID
  (`GREATEST(MAX(id) + 1, AUTO_INCREMENT)`), startet kein Lauf. Agenten in `off`, Legacy-Agenten und nicht erreichbare
  Agenten blockieren nicht und stehen im Bericht. Behoben wird ein Konflikt nur über die Admin-CLI.
- **Admin-CLI** `web/scripts/fence_admin-cli.php` (`FenceAdminService`, nur CLI):
  - `status`: Domänen, nächste Lauf-ID, Agentenstatus, Restore-Bewertung;
  - `init-domain --domain=<uuid>`: einmalig, nur wenn NULL und gleich `FENCE_DOMAIN`;
  - `raise-runs --above=<n>`: nächste Lauf-ID auf n + 1 anheben, nie senken (Recht `ALTER` auf `publish_runs`).
  - Schreibende Befehle nur unter dem Publish-Lock (Try-Lock). Kein automatischer Abgleich.
- **Betriebsvoraussetzung** (vor dem Update auf AS4b): `FENCE_DOMAIN` in `ui_config.php` setzen und
  `fence_admin-cli.php init-domain` ausführen. Ohne beides startet nach dem Update kein Publish (fail-closed).

**Antworten und Journal (B, E113, J4a, R1):**
- `AgentResponseParser` ist die einzige Auswertung der AS2-Felder. Die operative Einordnung bleibt beim unveränderten
  `PublishTargetClassifier` (E113); der Parser ändert weder Status noch Flags.
- Protokoll: ohne verwertbares JSON NULL, ohne `effect` `legacy`, mit gültigem `effect` `as2`; ein ungültiges `effect`
  macht das Protokoll unbestimmt (keine AS2-Felder). Jedes Feld wird einzeln streng geprüft (Wertemengen, Serial
  0…2³²−1 als Zahl oder Ziffernfolge, sha256 in Kleinbuchstaben, Gründe `[a-z0-9_:]{1,64}`); ungültige Felder werden
  nicht gespeichert.
- **Installierter Stand (R1):** Serial und Hash nur gemeinsam, nur bei `effect` applied/unchanged mit Reload-Bericht und
  nur in den zwei Fällen aus `chk_zpt_zone_installed`: `ok` mit Reload `ok`, `unknown` mit Reload
  failed/timeout/not_started. Er ist ein Rohwert und erzeugt nie einen Nachweis; das Ziel bleibt `unknown`, die Zone
  ausstehend.
- **Verifikation aus `conf_sync`:** `verified` nur bei Einordnung `ok`, gleichen Serials und Datei-Hash; sonst Herabstufung
  zu `unknown` mit Grund `verification_invalid`. `serial_differs` nur mit beiden, verschiedenen Serials.
- **Zonenidentität (Review R2):** Das Verifikationsobjekt muss die angefragte Zone nennen (`verification.zone`).
  Verglichen wird nach der verbindlichen DNS-Namensnormalisierung des Agenten (`dnsNormName`: Kleinbuchstaben, ohne
  abschließenden Punkt, gültige Namensform; im Core `AgentResponseParser::zoneName`). `conf_sync` prüft gegen die Zone
  des registrierten Versuchs, `zone_verify` gegen die im Monitoring angefragte Zone. Fehlende, ungültige oder
  abweichende Zone gilt für jeden Zustand als ungültig und ergibt nie `verified`.
- **Ungültiges Verifikationsobjekt (Review R3):** Ein fehlendes, ungültiges, unvollständiges oder widersprüchliches Objekt
  ist kein Messergebnis. Dazu zählen auch vorhandene, aber fehlerhaft geformte Serials, Hashes oder Gründe.
  - Vollständig heißt: Alle sechs Felder des Grundschemas (`state`, `reason`, `zone`, `file_serial`, `file_sha256`,
    `served_serial`) sind vorhanden; nicht verfügbare Messwerte sind ausdrücklich `null`. Ein fehlendes Feld wird nicht
    mit `null` gleichgesetzt. Bei `state = unknown` ist ein gültiger Grund Pflicht. `verified` und `serial_differs`
    behalten ihre Zustandsbedingungen.
  - Im Publish-Pfad wird es nach E77 sicher eingeordnet: Journal und Beobachtung `unknown`/`verification_invalid`,
    `verified_*` bleibt unverändert, die operative Einordnung bleibt.
  - Im rein lesenden Monitoring wird es verworfen: `last_*` und `verified_*` bleiben unverändert, der Bericht
    (`l3.invalid`, `l3.invalidPairs`) weist es aus.
  - Ein gültiges Ergebnis mit `state = unknown` ist dagegen eine Beobachtung und wird gespeichert.
- Die Felder werden im selben bedingten Endzustands-UPDATE wie der Kanal geschrieben (`PublishLedger::AGENT_FIELDS` als
  Whitelist), also genau einmal (J4a). `agent_protocol` bleibt Registrierungszustand (K3).
- Cleanup: Journal nur mit Zählern (absent, still_served, unknown, nicht zuordenbar).

**Matrix E77/J8 (operativ unverändert):**

| Agent-Antwort (`conf_sync`) | Journal `conf_sync` | Flags | Beobachtung `zone_server_verification` |
|---|---|---|---|
| nicht zugestellt | `failed` | ausstehend | keine |
| Zeitüberschreitung | `unknown` | ausstehend | `unknown`/`agent_timeout` |
| Ablehnung (z. B. `stale_fence`) | `rejected` | ausstehend | keine |
| Reload gescheitert | `unknown` | ausstehend | `unknown` mit Grund |
| Legacy bzw. AS2a ohne Verifikation | `ok` | veröffentlicht | keine |
| `verified` | `ok` | veröffentlicht | `verified`, positiver Nachweis |
| `serial_differs` / `unknown` | `ok` | veröffentlicht (E107: L3 ändert die operative Einordnung nicht) | `serial_differs` bzw. `unknown` |

**Persistenz (C, E87, K3):**
- `ServerVerificationStore` ist der einzige Schreiber und Leser von `zone_server_verification`.
- Letzte Beobachtung (`last_*`) und letzter positiver Nachweis (`verified_*`) sind getrennt. `verified_*` wird nur bei
  `verified` geschrieben (gleich dieser Beobachtung, `verified_run_id` = Lauf bzw. NULL beim Monitoring) und von
  negativen oder unbekannten Beobachtungen nie überschrieben oder gelöscht.
- Je Paar eine eigene kurze Transaktion: `SELECT … FOR UPDATE`, Ordnungsprüfung, `last_observed_at` monoton
  (`GREATEST(NOW(6), bisheriger Wert)`), INSERT oder UPDATE. Bei 1020/1213 genau eine Wiederholung.
- **Ordnungsvertrag:** Schlüssel (`last_run_id`, Quelle). Publish verwendet den Lauf R, Monitoring den Wasserstand W. Ein
  größerer Schlüssel gewinnt. Bei gleichem Schlüssel gilt nur die ausdrückliche Rangfolge `conf_sync` → `cleanup` →
  `monitoring` sowie `monitoring` → `monitoring`; nie die Serial.
- Publish-Beobachtungen prüfen in ihrer Transaktion zusätzlich die Laufsperre; ohne Laufberechtigung wird nichts
  gespeichert (stale).
- Schreibfehler ändern weder das operative Ergebnis noch das Journal: Rollback, Logzeile „[publish] Verifikation: …“,
  Zähler im Laufbericht (`journal.verification`).
- **Cleanup:** Eine Beobachtung wird nur gespeichert, wenn der gemeldete Zonenname für den Server genau eine Zeile in
  `zone_server_verification` hat und die Zone dem Server nicht mehr zugewiesen ist. Sonst zählt sie als nicht
  zuordenbar; es entsteht keine Zeile. `still_served` ohne `served_serial` wird `unknown`/`still_served_no_serial`.
- AS3-CHECKs unverändert.

**Agent und Monitoring (D, E76, E109):**
- Lesender Endpunkt `zones/zone_verify.php`: genau eine Runde der AS2b-Nachverifikation (`verifyLoadedOnce`, dieselben
  Bausteine, kein Polling) unter der gemeinsamen Agent-Sperre (`LOCK_SH` mit Frist). In `off` 409
  `verification_disabled`, ohne `posix` 503, ungültiger Zonenname 400. `system/status` meldet
  `capabilities.zone_verify = 1` in `observe`/`enforce`.
- Cleanup meldet bei `still_served` zusätzlich `served_serial` aus der entscheidenden DNS-Beobachtung (additiv, E125).
- Monitoring (`MonitoringService::observeL3`) fragt nur Server mit dieser Fähigkeit; Diagnosen und Benachrichtigungen
  bleiben unverändert. Ablauf:
  - Publish-Lock (0 s) holen, W = `MAX(publish_runs.id)` lesen, Lock freigeben (belegt ⇒ `publish_active`, keine Abfrage);
  - Abfragen ohne Lock;
  - Speicherung erneut unter dem Publish-Lock, nur wenn `MAX(id)` noch W ist (sonst `discarded`);
  - ungültige Antworten (falsche oder fehlende Zone, unvollständig, widersprüchlich) verworfen und gezählt (R2/R3).
- Lock-Reihenfolge: `dnsmanager_monitoring` vor `dnsmanager_publish_all` (`ARCHITECTURE_CORE.md`, Abschnitt 1).
- **Mischbetrieb:** Legacy-Agenten liefern weder AS2-Felder noch Beobachtungen; AS2a-Agenten ohne `verification`
  liefern Journalfelder, aber keine Beobachtung. Ältere Agenten ohne `zone_verify` (404) werden im Monitoring nicht
  abgefragt.

**Tests (AS4b):**
- `tests/history/as4b_test.php` unter RR und RC mit dem Ersatz-Agenten `as4b_fake_agent.php` (`AgentClient`, kein
  Netzwerk, kein `named`). Gruppen:
  - F Domäne und Token;
  - R Restore-Abgleich und Admin-Dienst;
  - L Lock-Verlust (RELEASE_LOCK, KILL);
  - P Parser;
  - J Journal und Matrix E77/J8, R1, Mischbetrieb;
  - O Ordnungsvertrag, Nachweiserhalt, Stresslauf;
  - C Cleanup-Zuordnung;
  - M Monitoring-Wasserstand und Konkurrenz;
  - E Fehlerinjektion;
  - X Code × Schema;
  - S statisch.
- `tests/history/as4b_mutation_test.sh` mit 23 Mutationsproben (B17–B23 für R2/R3).
- `tests/agent/as4b_zone_verify_test.php` (Z00–Z09): Der echte Endpunkt `zones/zone_verify.php` läuft in einem eigenen
  `php-cgi`-Prozess als `www-data` gegen den installierten `named` und das echte Zonenverzeichnis, rein lesend.
  - Ohne Ersatzfunktion, ohne Ersatz-Agent und ohne `auto_prepend`; der Endpunkt lädt seine Abhängigkeiten selbst.
  - Nachgewiesen werden: HTTP 200 mit vollständigem Grundschema und `verified`, Übernahme durch `parseZoneVerify`, 400
    bei ungültigem Namen, 409 in `off`, Zonenverzeichnis einschließlich H-Datei byte-gleich.
  - Mutationsprobe `tests/agent/as4b_zone_verify_mutation.sh`: ohne die Einbindung von `bind_utils.php` rot.
  - Harness-Sicherheit (Review PR #109): keine Übernahme von `agent/config/` (installierte Checkouts verweisen dort auf
    `/etc/dnsmanager/`), nur selbst angelegte reguläre Dateien (0750/0640, root:www-data), Preflight-Abbruch bei
    Symlinks; Nachweise mit Symlinks auf isolierte Dummy-Dateien (ZM02, ZM03).

**Befund der realen E2E-Abnahme (25.11.2026, ns1 `3db5041`):**
- **Publish:** Der Publish in `observe` (Lauf 31, Testzone `as4b-e2e.example.test`) bestand vollständig; dieser
  Abnahmeteil bleibt gültig. Abgenommen sind Fencing-Token und Domäne, H 30 → 31, Journal-Rohwerte, R1, `verified` mit
  Hash des Versuchs, positiver Nachweis, Legacy auf ns2 und die Flags.
- **Monitoring:** Jeder `zone_verify`-Aufruf endete mit HTTP 500 („Call to undefined function `safeZoneName()`“), weil
  `zone_verify.php` `inc/bind_utils.php` nicht einband; alle anderen Endpunkte binden sie ein.
  - Der Core verhielt sich fail-safe: 500 bedeutet keine Beobachtung, gespeichert wurde nichts, der Nachweis aus
    Lauf 31 blieb unverändert.
- **Testlücke:** `as2b_pure_test.php` definiert `safeZoneName()` für die reinen Tests selbst, und `as4b_test.php`
  verwendet einen Ersatz-Agenten. Keine Suite rief den Endpunkt als eigenständiges Skript auf.
- **Korrektur:** fehlende Einbindung ergänzt; Endpunkt-Test ohne Polyfill. Gegen den Fehlerstand war er rot (Z01–Z06),
  mit der Korrektur ist er grün. Offen blieb nur der Monitoring-Teil der E2E-Abnahme; er ist mit AS6 nachgeholt
  (Abschnitt 5m).
- Angepasst: Migrationstests 002–007 (strikte Befunde vor 007, Werkzeugsicht), `as3_test.php`, `as4a_test.php`,
  `static_rh8_test.php`.

## 5k. Festlegungen AS5 (umgesetzt)

**Umfang:** RFC-1982-konforme Serial-Strategie im Core auf Grundlage des Konzepts, der Architekturpräzisierung und des
abschließenden Nachtrags (Entscheidungen D1–D25, Register E129–E153, Freigabe vom 27.11.2026). Bestandteile:
`SerialNumber` (E110), `SerialPolicy`, `SerialReferenceStore`, `SerialReferenceReader`, `SerialReferenceAdminService` mit
`web/scripts/serial_admin-cli.php`, Migration 008 (`zone_serial_references`), Integration in Generator, `PublishJournal`,
`AgentResponseParser`, `PublishLedger`, `ServerVerificationStore` und Monitoring. Nicht enthalten: Agent, Fencing-Modi
(AS6), E128, B-M1-1, Rollout. Fencing-Token, Höchststand H und Lauf-IDs bleiben von der Serial vollständig getrennt.

**Arithmetik (E110, E131):** `SerialNumber::compare()` mit vier Ergebnissen wie der Agent (E102), nur echte Ganzzahlen;
dieselben Vektoren `rfc1982-v1`. Serial 0 ist gültig.

**Auswahl (E130, E138, E139):** Kandidaten sind der Kalenderkandidat K = `Ymd·100 + 1` (Uhr des Webservers) und
(r + 1) mod 2³² für jedes r ∈ R. Gültig ist ein Kandidat nur, wenn er gegenüber **jeder** Referenz ausdrücklich
`newer` ist; K hat Vorrang, sonst der (höchstens eine) gültige Nachfolger, sonst `serial_unresolvable`. Keine
Sortierung, kein numerisches Maximum; eine abschließende Prüfung gegen alle Referenzen (mehr als ein gültiger
Nachfolger oder ein ungültiges Ergebnis ⇒ `LogicException`). Bei R = {c} ist das Ergebnis für c ∈ [0, K + 2³¹] gleich
der bisherigen Regel; darüber RFC-Wrap auf K statt des bisherigen Abbruchs bei 4294967295 (bewusste Änderung der
AS3-Grenze, Abschnitt 5h). Vektoren: `tests/serial_policy_vectors.json` (`serial-policy-v1`, V1–V30).

**Referenzmenge (E129, E133, E147):** R = {DB-Serial, Serial des zuletzt registrierten Versuchs unter demselben
normalisierten Zonennamen (über alle Zonen-IDs, D19)} ∪ Ref_F ∪ Ref_D je Paar (normalisierter Name × Server) mit
**aktuellem oder ehemaligem** Zielserver (D5). Ehemalige Ziele sind alle Server, für die unter demselben normalisierten
Namen Journal-Ziele, Referenzzeilen oder Zeilen des Verification Store bestehen – auch über gelöschte Vorgänger gleichen
Namens. Ihre Werte bleiben **bindend** (ein früher ausgelieferter Stand kann bei Wiederzuweisung, über sekundäre
Nameserver oder Caches wieder sichtbar werden). Sperren (offenes intent, Verlustmarke, Lücke) wirken dagegen nur für
**aktuelle** Ziele: Ein offener Block eines ehemaligen Ziels hält keine Zone an, die dort nicht mehr veröffentlicht wird;
bei Wiederzuweisung wird er wieder wirksam. `serial_admin-cli.php status` kennzeichnet solche Paare als „ehemaliges Ziel
(bindend, D5)“; Paare anderer Namen ohne aktuelle Zone bleiben ruhend (gespeichert, nicht bindend).

| Quelle | Ereignis (Phase) | F | D |
|---|---|---|---|
| `zone_serial_references.agent_check` (1) | `file_state` valid/missing; `served_state` served bzw. not_auth **nur** bei K = nein | Anker {f} bzw. ∅ | Anker {s} bzw. ∅ |
| dto., `reject`/`would_reject` mit `stale_serial`/`serial_conflict`/`serial_undefined` | Konfliktreferenz je Bestandteil | {f} | {s} |
| Journal `zone_sync` (2) | `ok` as2 mit installiertem Stand / `unknown` mit installiertem Stand (R1, gescheiterter Reload) | Anker {i} | möglich {i} |
| dto. | `ok` legacy | Anker {x} | angenommen {x} (D18) |
| dto. | `sending`/`unknown`/`abandoned`, as2 ohne installierten Stand | möglich {x} | möglich {x} |
| Journal bzw. Referenz `conf_sync` (3), `cleanup` (4), `monitoring` (5) | `verified`/`serial_differs` | Anker {file} | Anker {served} |
| dto. | `still_served` / `absent` (Cleanup, E92) | – | Anker {served} / ∅ |
| dto. | `unknown` mit gültigen Rohwerten | additiv | additiv |
| `admin` (6) | erfasste Datei- bzw. ausgelieferte Serial | admin | admin |
| jede Zeile mit `order_certain = 0` | verspätete Antwort, verworfener Wasserstand | ungeordnet | ungeordnet |
| Verification Store, nicht gespiegelt | `last_*` wie Beobachtung; `verified_*` mit Lauf als Anker, ohne Lauf ungeordnet | | |

Ablöseregeln (Review AS5, Punkt 1; Ordnung über (Lauf, Phase, Folge), nie über die Serial): **S1** Ein früherer bindender
Wert v – gleich welcher Art (Anker, möglich, additiv, angenommen, Konflikt, Admin, ungeordnet) – wird nur abgelöst durch
einen **späteren gemessenen Anker desselben Bestandteils** mit einem Wert w, für den `compare(w, v) = newer` gilt.
**S2** `equal`: der Wert bleibt einmal enthalten, ohne zusätzliche Referenzwirkung; `older`: der frühere Wert bleibt
bindend; `undefined` (Abstand genau 2^31): beide bleiben bindend. **S3** Ein leerer Anker (Datei fehlt, nicht
ausgeliefert, `absent`) löst nichts ab; F und D sind unabhängig. Für ungeordnete Werte gilt „später“ nach dem
Aufzeichnungszeitpunkt. **S4/E144** Nicht sicher geordnete Ereignisse lösen nie ab. **D18** Eine Annahme wird außerdem
durch eine spätere Annahme mit `newer`-Wert abgelöst; gemessene D-Anker lösen nach S1 ab. Folge: Die Policy liefert nie
einen Kandidaten, der nicht `newer` als jeder noch bindende frühere Wert ist (z. B. F/D 4.000.000.000, später gemessen
3.000.000.000 ⇒ beide bindend ⇒ 4.000.000.001). Die Werte zwischen zwei Ankern werden nicht verdichtet (RFC 1982 ist
nicht transitiv). Dieselbe Implementierung (`SerialReferenceReader`) dient Auswahl, Status und künftigem
Retentionsschutz (`contributors`).

**Persistenz (E148, Migration 008):** `zone_serial_references` ist nur anhängend; einziger Schreiber und Leser ist
`SerialReferenceStore` (statisch nachgewiesen). Quellen `epoch`, `run`, `intent`, `agent_check`, `no_report`, `loss`,
`conf_sync`, `cleanup`, `monitoring`, `admin`; NULL-sichere CHECKs je Quelle (K1). `ServerVerificationStore` schreibt
jede angenommene Beobachtung in **derselben** Transaktion zusätzlich als Referenzzeile; eine nicht gespiegelte
Vorgängerzeile wird vor dem Überschreiben gesichert, nach der Epoche zusätzlich mit Verlustmarke
`unmirrored_observation`. Deduplizierung nur für eine unmittelbar vorangehende, geordnete Monitoring-Zeile des Paars
mit gleichem Wasserstand und gleichen Werten – jede Zwischenzeile (Journal-Lauf ⇒ neuer Wasserstand, Admin, Verlust,
Ordnungswechsel) verhindert sie. Nicht angenommene Beobachtungen (veralteter Ordnungsschlüssel, Lock-Verlust in der
Transaktion) werden ungeordnet festgehalten; das Ergebnis geht an den Aufrufer (Review AS5, Befund 1): `stale`
(gespeichert), `failed` (nicht gespeichert, Verlustmarke `uncertain_not_stored` gespeichert) bzw. `lost` (auch die
Marke fehlt). `recordMonitoring()` zählt entsprechend, `PublishJournal::stopOnLoss()` beendet den Lauf bei `failed`
und `lost`, das Monitoring meldet `serial_reference_lost`. Der Verification Store wird für die Referenzermittlung ausschließlich über
`ServerVerificationStore::rowsForName()` gelesen (E87).

**Write-ahead und Persistenzfehler (E150, E151):**
- `openJournal()` schreibt nach J1 die Laufmarke (und beim ersten AS5-Schreibvorgang die Epoche). Scheitert das, endet
  der Lauf ohne Agent-Aufruf (wie eine gescheiterte Backend-Bindung).
- `PublishJournal::beforeZoneSync()` schreibt vor **jedem** `zone_sync` ein `intent`; scheitert das, unterbleibt der
  Aufruf (Ziel `failed`/`serial_intent_failed`, Lauf `exception`, Flags 2 → 1). Reihenfolge (E83, Review AS5 Punkt 4):
  Laufprüfung → intent → **erneute** Laufprüfung → Agent-Aufruf. Geht die Laufberechtigung zwischen intent und Aufruf
  verloren, unterbleibt der Aufruf (`run_lock_lost`); das intent wird mit `no_report`/`not_sent` (`order_certain = 0`)
  abgeschlossen, soweit möglich, sonst bleibt es offen (Sperre).
- Die Antwort schließt das intent ab: gültiger `serial_check` ⇒ `agent_check` (Rohwerte, nie ein Nachweis); kein
  Bericht ⇒ `no_report` (`legacy`, `no_agent_response`, `no_serial_check`, `not_sent`); vorhandener, aber ungültiger
  Bericht ⇒ Verlustmarke `serial_check_invalid`. Gültig ist ein Bericht nur, wenn er in sich stimmig ist (Review AS5,
  Befund 2; keine eigene Annahmeregel im Core): gesetzte Vergleiche `cmp_file`/`cmp_served` haben eine der vier
  RFC-Ausprägungen und entsprechen dem Vergleich von `new_serial` mit der gelieferten Datei- bzw. ausgelieferten
  Serial; bei einem Serial-Grund liegt zu jeder vorhandenen Datei- bzw. ausgelieferten Serial der Vergleich vor
  (Nachreview AS5; fehlend oder `null` ⇒ ungültig), und der Grund folgt aus ihnen wie beim Agenten (`serialReject`): `serial_undefined` ⇔ ein Vergleich
  `undefined`, sonst `stale_serial` ⇔ ein Vergleich `older`, sonst `serial_conflict` ⇔ ein Vergleich `equal` – für
  `reject` und `would_reject` gleichermaßen. `order_certain` ist 1 nur, wenn der Lauf nach der Antwort noch beide
  Sperren hält (sonst verspätete Antwort, D23).
- Scheitert die Speicherung des Abschlusses bzw. einer Beobachtung, wird eine Verlustmarke geschrieben und der Lauf nach
  dem J4-Eintrag beendet (`SerialReferenceLost`, bewusste Abweichung von E64 nur im Fehlerfall). Scheitert auch die
  Marke, bleibt das intent ohne Abschluss – der Verlust ist dauerhaft erkennbar (Prozessabbruch, Verbindungsverlust,
  Datenbankneustart und Lock-Verlust wirken gleich).
- Sperren: Verlustmarke, intent ohne Abschluss, Lauf nach der Epoche ohne Laufmarke mit `as2`-zone_sync (Rückfall auf
  AS4b), nicht gespiegelte Beobachtung nach der Epoche. Aufgelöst **nur** durch administrative Erfassung beider
  Bestandteile nach dem sperrenden Ereignis – nie durch eine automatische Messung; der verlorene historische Wert gilt
  dadurch nicht als wiederhergestellt.

**Monitoring-Persistenz (Review AS5, Punkt 3; Abschlusskorrekturen 1 und 2):** Die Epoche entsteht bereits bei der
Wasserstandsermittlung: `watermarkUnderPublishLock()` bezieht den Publish-Lock, ermittelt W, ruft `ensureEpoch(W)` und
gibt den Lock (auch bei Ausnahmen) frei; erst danach werden die Agenten abgefragt. Scheitert die Epoche, unterbleibt die
Abfrage (L3-Status `error`). `MonitoringService::storeUnderPublishLock()` bezieht den Publish-Lock erneut und ruft
`ensureEpoch` – sofern bezogen – vor beiden Zweigen idempotent als zusätzliche Absicherung. Gilt der Wasserstand W noch
(`MAX(publish_runs.id) = W`), werden die Messungen geordnet gespeichert (`recordMonitoring`, je Zeile mit Verlustmarke bei
Fehlschlag). Sonst (Lock nicht bezogen oder neuer Lauf seit W, etwa ein paralleler AS4b-Lauf) werden sie ungeordnet
gespeichert (`recordUncertain`, nie verworfen). Scheitert diese Speicherung, wird je Zeile eine Verlustmarke
`monitoring_not_stored` geschrieben (Sperre des Paars bis zur Admin-Erfassung). Scheitert auch die Marke, meldet der Lauf
`monitoring.serial_reference_lost` (Fehler-Log mit Anzahl gespeicherter und fehlender Marken); der Wert ist dann
verloren, der Verlust aber gemeldet. Diese Meldung (ebenso ein L3-Status `error`, etwa eine gescheiterte Epoche) lässt
den **Gesamtlauf fehlschlagen**: `monitoring.result` mit Status `error`, `ServiceResult->ok = false`, Adapter
`runMonitoringWithLog()` Exit-Code 1 mit Abschlusszeile „Monitoring-Run fehlgeschlagen – Serial-Referenzen nicht
zuverlässig gespeichert“ (Systemstatus-Seite: Fehlertoast über den bestehenden Exit-Code-Pfad). Bereinigung und
Benachrichtigungen laufen trotzdem; bei zusätzlichem E-Mail-Fehler bleiben beide Meldungen erhalten, der Status ist
`error` (nicht `mail_error`). Fehler einzelner Server- und Zonendiagnosen sowie reine E-Mail-Fehler behalten ihr
bisheriges Verhalten. Tests MM01–MM06 (MM04: zweite Verbindung übernimmt den Publish-Lock während der Agentenabfrage und
hält ihn bis nach der Speicherung ⇒ Epoche mit W vorhanden, Messung ungeordnet gespeichert, keine Lücke). Ein zusätzliches Write-ahead im Monitoring entfällt: Monitoring ändert keinen
Zustand; der nächste ändernde Zugriff (`zone_sync`) misst unter Write-ahead erneut (Vorher-Prüfung des Agenten).

**Übergang (Ergänzung 3.3):** AS4-Historie vor der Epoche sperrt nie (sie fließt als Referenz ein). Antworten ohne
`serial_check` (Legacy, Ablehnung vor der Vorher-Prüfung) sind legitim (`no_report`). AS5-Publishes ohne Abschluss sind
Verluste. Läufe nach der Epoche ohne Laufmarke stammen von einem anderen Codestand: nur `as2`-Ziele sperren (dort fehlt
ein möglicher Bericht); deren Beobachtungen sind über die Spiegelungsprüfung erkannt.

**Generator und Journal (E136, E137):** `generate_zone_file(…, 'publish')` verlangt den Journal-Hook (G1), das Backend
ein gebundenes Journal (G2); die Auswahl (`SerialReferenceReader::selectSerial()`) läuft in der Generator-Transaktion
nach `zones … FOR UPDATE`, nur lesend. `serial_unresolvable`, `serial_reference_lost` und `serial_reference_gap` enden
mit `status = error` vor der Datei (Rollback, kein Versuch, keine Serial, kein Aufruf; Publish All wie bisher bei
Generierungsfehlern, E134). `registerAttempt()` weist eine Serial ab, die nicht `newer` als die gesperrte DB-Serial ist
(D9). `generate_next_serial()` und `web/inc/soa_serial.php` entfallen.

**Administrative Referenzen (E145, E135):** `serial_admin-cli.php status` (lesend; Entscheidung, Referenzen, Sperren,
ehemalige Ziele (bindend, D5), ruhende Paare, Publish-Sperre) und `record` (nur hinzufügend, Publish-Try-Lock, Zonen- und Serveridentität über ID und
Namen, genau F oder D, strenges Parsen, Herkunftsangabe ohne Geheimnismuster, Audit-Ereignis `zone`/`update` mit den
Fakten `serial_reference_*` in derselben Transaktion, Operation `serial.reference_record`, Kanal `cli`). Keine Änderung
der DB-Serial, kein Löschen, kein L3-Nachweis, kein Publish; `serial_unresolvable` bleibt bestehen.

**Publish-Sperre (E152):** Betriebsverfahren in [`AGENT_FENCING.md`](AGENT_FENCING.md) Abschnitt 10.

**Erhaltene Verträge:** E57 (Ledger unverändert Autocommit, `registerAttempt` einzige transaktionale Methode), J1–J8
(Laufmarke nach J1, Auswahl vor J2, keine neuen Journalspalten, J4a, Ordnung nur über IDs, Flags unverändert), E74/E81/E83
(Fencing unabhängig), E76/E77 (`unknown` ⇒ möglich), E87 (einziger Schreiber und Leser des Verification Store), E109,
R1 (installierter Stand nur Referenz), R2/R3 (nur gültige Berichte), E113 (Klassifizierung unverändert).

**Bewusste Abweichungen:** (1) RFC-Wrap statt Abbruch bei 4294967295 (AS3-Grenze, `as3_test.php` S02/S03 angepasst);
(2) im Fehlerfall Laufabbruch bei nicht speicherbaren Serial-Referenzen (E64); (3) neuer lokaler Zielcode
`serial_intent_failed`; (4) neuer Ausgabetext „Serial: keine sichere Auswahl …“ in der bestehenden Meldung
`publish.zone_generation_failed`; (5) G1: `generate_zone_file()` im Modus publish ohne Journal wird abgewiesen
(Testaufrufe verwenden einen eigenen Hook). Normale Serials und Web-Verträge sind unverändert.

**Schutzgrenzen:** Agenten in `off` prüfen keine Serial und liefern weder Bericht noch L3; ihr Auslieferungsstand ist nur
angenommen (D18). In `observe` ist eine einmalige Regression möglich, aber dauerhaft belegt. Monitoring bietet keinen
garantierten Korrekturzeitpunkt. Scheitern Abschluss und Verlustmarke gleichzeitig, ist ein fremder Wert dieser Antwort
verloren; erkennbar bleibt der Verlust (offenes intent). Scheitern im Monitoring Speicherung und Verlustmarke, ist der
Messwert verloren und nur über den fehlgeschlagenen Monitoring-Lauf (Status `error`, Exit-Code 1), Fehlermeldung und Log erkennbar (keine dauerhafte Sperre); er ist ein Beobachtungswert
ohne Zustandsänderung und wird beim nächsten `zone_sync` erneut gemessen. Ein Datenbank-Restore ist nur bei Agenten in `observe`/`enforce`
über E81 erkennbar; sonst gilt das Verfahren in `AGENT_FENCING.md` Abschnitt 10. Während eines Rückfalls auf AS4b
überschriebene Zwischenbeobachtungen sind nur als Lücke erkennbar, ihr Wert ist verloren.

**Retention (E143):** Meilenstein R ermittelt die geschützte Menge über `SerialReferenceReader` (RET-S1: R(z) und alle
Ref_c(n, s) vor und nach einer Bereinigung identisch); zusätzlich bleiben alle Zeilen von `zone_serial_references`, deren
Lauf-, Versuchs- und Änderungsmengenbezüge (Fremdschlüssel RESTRICT) und der jüngste Versuch je Name erhalten.

**Tests (Stufe 1):** `as5_pure_test.php` (R, V, B Brute-Force 8 Bit vollständig |R| ≤ 2, 6 Bit vollständig |R| = 3,
zufällig 8 Bit |R| ≤ 6; M Referenzmodell, E Ereignisabbildung, P Parser, A Audit, C Policy),
`as5_test.php` unter RR und RC (G, W, P, L, X, N, A, S, C), `migration008_test.sh` (T01–T08), `as5_mutation_test.sh`
(C01–C31); angepasst: `as3_test.php`, `journal_worker.php`, `as4b_mutation_test.sh` (B16), Generator-Aufrufe in `tests/ui`.

## 5l. Festlegungen E128 (umgesetzt): Zonenidentität und verwalteter Pfad

**Ursache** – Der Agent bildete den verwalteten Pfad aus der Schreibweise der Anfrage (`zone_sync`: `db.<Name>`,
`safeZoneName()` ist für DNS-Namen die Identität), verglich in `dnsZoneConfigState()` aber mit dem Pfad aus dem
normalisierten Namen. Für Namen mit Großbuchstaben bzw. abschließendem Punkt verweist die vom Core erzeugte
Zonenanweisung (`file "<BIND_BASE_DIR>/zones/db.<Name>"`) auf die Datei in der Schreibweise der Datenbank: K wurde
`zone_file_mismatch` (unbestimmbar). Folgen: `zone_sync` jeder Folgeveröffentlichung in `observe`/`enforce` 503
`served_state_unknown` (E103 Zeile 2), Nachverifikation und `zone_verify` nie `verified`, Cleanup `zone_name_unresolved`.

**Entscheidung (Variante A′)** – Identität normalisiert (`dnsNormName()`: K, D, Abfragen, `verification.zone`, R2 im
Core, Serial-Referenzen); der verwaltete Pfad bleibt der aus der gelieferten Schreibweise. Keine Änderung im Core, an
der Datenbank, an Dateinamen oder vorhandenen Dateien; keine Migration. Fencing-, Serial- und Antwortverträge
unverändert.
- **E154** `dnsZoneConfigState($config, $zone, $proof, ?$managedPath)`: K vergleicht `file` mit dem übergebenen Pfad.
  Dieser muss ein verwalteter Pfad derselben Zone sein (`dnsIsManagedPathOf()`: unmittelbar in `zone_data_dir`,
  Dateiname `db.<X>`, `dnsNormName(X)` = Zone, höchstens ein abschließender Punkt in X), sonst `zone_file_mismatch` –
  geprüft vor der Auswertung der Einträge, also auch für eine noch nicht konfigurierte Zone. `dnsNormName()` selbst bleibt
  unverändert. Ohne Angabe gilt der bisherige Pfad aus dem normalisierten Namen. Alle übrigen Bedingungen (genau ein Eintrag und eine Anweisung, Typ, Optionen, Verzeichnis per
  `realpath`) unverändert.
- **E155** `dnsPreTransferCheck()`, `verifyLoaded()` und `verifyLoadedOnce()` berechnen den Pfad einmal aus der Anfrage
  und verwenden ihn für Dateizustand und K derselben Prüfsequenz.
- **E156** Namen verwaister `.conf` (Cleanup, E123 bleibt): genau eine Zonenanweisung – über alle Klassen und Namen
  einschließlich der Wurzel –, deren `file` auf `<zone_data_dir>/db.<base>` auflöst (mehrere ⇒ `zone_name_ambiguous`),
  und K mit genau diesem Pfad = ja (sonst `zone_name_unresolved`; K verlangt Klasse IN und genau einen Eintrag des
  Namens über alle Klassen). Die Nachweisrunde nach dem Reload prüft K ebenfalls mit diesem Pfad. Keine Ableitung des
  Namens aus dem Dateinamen; eine Anweisung einer fremden Zone, die auf `db.<base>` verweist, wird nicht verwendet.
- **E159** (Review, Nachreview) Cleanup fail-closed (`observe`/`enforce`; `off` unverändert). Ein Include ist kein
  Herkunftsnachweis (`named-checkconf -px` ordnet Anweisungen keiner Quelldatei zu, siehe 5g „Grenzen“). Ablauf unter der
  Agent-Sperre:
  1. Vorabnachweis vor jeder Änderung (E156): Name und Referenzen je Verwaister. Referenzen sind nur vollständig, wenn
     jeder `file`-Pfad aller Anweisungen eindeutig auflösbar ist; Pfade mit `.`, `..`, `//` oder relativ ohne
     `directory` – von BIND akzeptiert und geladen (Live-Test E17) – machen die Referenzlage unbestimmt
     (`config_refs_unresolved`, `refs = null`), nie „keine Referenz“.
  2. Kandidat ist eine Verwaiste nur, wenn (a) ihr Name eindeutig nachgewiesen und ihre `.conf` in der bisherigen
     `zones.conf` eingebunden ist, oder (b) ihre `.conf` nicht eingebunden ist und bei vollständigem Nachweis keine
     Anweisung irgendeiner Klasse `db.<base>` referenziert (Wiederholung nach gescheitertem Löschen). Sonst behalten.
  3. Die neue `zones.conf` entsteht aus der bisherigen Include-Liste: nur Includes der Kandidaten entfallen, alle übrigen
     bleiben an ihrer Position, nicht eingebundene Dateien werden nie neu eingebunden.
  4. Nach Schreiben und Preflight: Entfernungsnachweis am nachgestellten Endzustand (E160–E164). `named-checkconf -p`
     ordnet Anweisungen keiner Quelldatei zu und wird nie als Herkunftsnachweis verwendet; geprüft wird stattdessen genau
     der Zustand, den das Entfernen herstellt. Nicht bestätigte Kandidaten werden behalten (Original und Include zurück,
     zweite Runde); bleibt keiner oder scheitert auch die zweite Runde, wird der Vorgang vollständig zurückgeführt.
  5. Erst nach dem Festschreibpunkt (E160) Löschen und Reload. Behaltene melden `served = unknown` mit dem Grund
     (`zone_name_unresolved`, `zone_name_ambiguous`, `config_undeterminable`, `config_refs_unresolved`, `budget_exhausted`,
     `orphan_not_included`, `orphan_origin_unproven`, `orphan_still_referenced`, `orphan_still_included`,
     `config_change_unexpected`, `file_identity_shared`, `orphan_file_unsupported`, `zone_file_unverifiable`,
     `recovery_area_unavailable`, `recovery_io_failed`, `removal_proof_incomplete`).
  Alle behalten ⇒ 409 `orphan_unresolved`, `effect none` (Core: `rejected`); sonst `cleanup_incomplete`, `effect partial`
  (Core: `partial`).
- **E160** (Abschlussreview E159) Sentinel am ursprünglichen Pfad: Vor dem Löschen wird jede Kandidaten-`.conf` dauerhaft
  gesichert und ihr Pfad atomar durch einen Sentinel ersetzt (`dnsmanager-e160-sentinel v1 op=… base=…; /*` –
  unbekanntes Schlüsselwort und nicht geschlossener Kommentar, mit BIND 9.20.24 in jedem Include-Kontext `options`,
  `zone`, `view`, `logging`, `key` und auf oberster Ebene ungültig; in Listen ist `include` nie zulässig). Der Pfad und
  damit die Trefferbedingung jedes direkten, verschachtelten oder Glob-Includes bleibt erhalten; bindet irgendetwas die
  Datei noch ein, scheitert `named-checkconf`. Eine Quarantäne unter anderem Namen ist verworfen (ein Glob wie `conf/.*`
  kann den neuen Namen erfassen). Wiederherstellungsbereich `<zone_data_dir>/.dnsmanager-recovery` (Eigentümer Agent,
  0700, vor jeder Verwendung geprüft: kein Symlink, für andere nicht zugänglich; das einzige dauerhafte, für den Agenten
  beschreibbare Verzeichnis – `/tmp` ist tmpfs): Journal und Sicherungen beginnen mit einer für BIND ungültigen
  Kopfzeile, erfasst ein Glob den Bereich, scheitert die Prüfung (Live-Test E26); leere Temp-Dateien gelten nicht als
  ungültig und werden nur über ihren Namen erkannt. Ablauf: Voraussetzungen je Kandidat (E162; Eigentümer und Gruppe
  wiederherstellbar) → Sicherungen, Journal `prepared` (Datei-fsync, rename, Verzeichnis-fsync) → `zones.conf`,
  Preflight → Sentinels (Rechte, Gruppe und Eigentümer des Originals, Verzeichnis-fsync) → Nachweis →
  Verzeichnis-fsync der endgültigen `zones.conf` und der Kandidaten (`writeTextFileAtomic` synchronisiert nur die Datei;
  scheitert er, keine Festschreibung, vollständige Rückführung) → **Festschreibpunkt**: Journal `committed` mit den
  endgültig zu entfernenden Basisnamen und der Prüfsumme der endgültigen `zones.conf`, dauerhaft (bei nicht
  bestätigtem Verzeichnis-fsync: 500 `cleanup_incomplete`, `effect unknown`, nichts gelöscht, Abschluss bzw. Rückführung
  beim nächsten Aufruf) → `db.<base>` und Sentinel entfernen (E99: scheitert das Löschen der Zonendatei bzw. wurde sie
  nach dem Nachweis ersetzt, kehrt die Original-`.conf` als Merker zurück) → Sicherungen, Journal (zuletzt) und Bereich
  entfernen. Vor jeder Löschung – im Aufruf wie in der Wiederherstellung – wird der Festschreibpunkt erneut dauerhaft
  bestätigt (Verzeichnis-fsync des Bereichs mit dem Journal sowie der Verzeichnisse von `zones.conf` und Kandidaten; auch
  bei Wiederaufnahme nach zuvor unbestätigtem fsync) und muss die `zones.conf` im festgeschriebenen Stand vorliegen; sonst
  keine Löschung, Sicherungen und Journal bleiben (fail-closed). Sicherungen in getrennten Namensräumen
  (`<op>.global.zones.conf.bak`, `<op>.cand.<base>.conf.bak`; eine Verwaiste mit Basisname `zones` kollidiert nicht).
  Modus `off` unverändert.
- **E161** Vollständiger Vergleich ohne Maskierung: Vorabnachweis (Cleanup) und Entfernungsnachweis laufen mit
  `named-checkconf -p` ohne `-x` (`-x` maskiert Geheimnisse längenerhaltend, eine Änderung gleicher Länge bliebe
  unsichtbar; Live-Test E27). Bestätigt nur, wenn alle Anweisungen der obersten Ebene textgleich und in derselben
  Reihenfolge wie vorher sind, abzüglich genau der Zonenanweisungen der Kandidaten nach Regel a (je genau eine; IN, Name,
  `file` = `db.<base>`) – erfasst ACL, Key, Logging, Controls, Optionen und Unterblöcke bestehender Zonen. Die Ausgabe
  bleibt im Speicher (`dnsConfigProof(…, unmasked: true)` wird nicht zwischengespeichert); Gründe sind feste Kennungen,
  weder Ausgabe noch Anweisungstexte gelangen in Logs, Antworten oder Fehlermeldungen (`agentRunProcess` protokolliert
  keine Ausgabe; der Preflight gibt wie bisher nur Fehlermeldungen von `named-checkconf` zurück).
- **E162** Dateiidentität: Vor dem Ersetzen werden Gerät/Inode von `.conf` und `db.<base>` ermittelt; der ursprüngliche
  Kandidatenpfad der Auflistung wird vor der Auflösung geprüft (`lstat`; der realpath muss dieselbe Datei sein) – ein
  Symlink am Kandidatenpfad wird nie ersetzt oder gelöscht, auch nicht sein Ziel. Ein Hardlink (Linkzahl > 1), ein
  Symlink, ein fremder Eigentümer bzw. eine nicht setzbare Gruppe ⇒ behalten (`file_identity_shared` bzw.
  `orphan_file_unsupported`). Im Nachweis verweist keine Pfadangabe der Konfiguration – absolut oder als relativer
  `file`-/`journal`-Pfad nach Auflösung gegen `directory` – direkt, über einen Symlink (`realpath`) oder als Hardlink
  (Gerät/Inode) auf `.conf` oder `db.<base>`; nicht auflösbare `file`- und `journal`-Pfade machen die Referenzlage
  unbestimmt (`config_refs_unresolved`, fail-closed).
- **E163** Wiederherstellung unter der Agent-Sperre am Anfang von `zone_sync`, `conf_sync`, `zone_cleanup` (nach der
  Fencing-Prüfung) und `system/control reload` (mit ext-posix), in allen Modi einschließlich `off` (ohne Bereich nur eine
  Existenzprüfung). Zuerst vollständige Prüfung, Änderung nur bei eindeutig rekonstruierbarem Zustand: vor dem
  Festschreibpunkt Originale (Inhalt, Rechte, Gruppe, Eigentümer) dauerhaft zurück, danach die bisherige `zones.conf`
  (nur wenn sie der bisherige oder ein eigener Stand ist: Generatorformat, bisherige Liste ohne eine Teilmenge der
  Kandidaten); nach dem Festschreibpunkt Entfernung abschließen (`db.<base>` nur bei unveränderter Identität). Ein fehlender
  Originalpfad gilt nur nach dem Festschreibpunkt und ohne verbliebene Zonendatei als Abschluss. Konflikte (fremder
  Inhalt, fehlendes Original vor dem Festschreibpunkt, beschädigte Sicherung, unbekannte Datei, unsicherer Bereich,
  unlesbares Journal) ⇒ keine Änderung, Protokoll, Sicherungen bleiben, Endpunkt 500 `cleanup_recovery_failed`
  (`effect none` bzw. `unknown` nach Teiländerung). Idempotent; ein erneuter Abbruch während der Wiederherstellung wird
  beim nächsten Aufruf fortgesetzt (Journal wird zuletzt entfernt). Mehrere Kandidaten gehören zu genau einem Vorgang
  (ein Journal); ein Fehler beim Schreiben der zweiten Runde führt auch die Änderungen der ersten Runde zurück.
- **E164** Zuordnung: Scheitert die Prüfung, werden die Fehlerzeilen (`<datei>:<zeile>: …`) den Sentinels zugeordnet;
  nur wenn jede Zeile auf eine Kandidaten-`.conf` auflöst, werden genau diese Kandidaten behalten
  (`orphan_still_included`) und die übrigen in Runde 2 geprüft, sonst alle (`config_undeterminable`).
- **Betriebsgrenze (E160)**: Lädt oder startet jemand BIND außerhalb der Agent-Sperre neu, während ein Sentinel gesetzt
  ist (Prüffenster ≤ 3 s, bzw. nach einem Abbruch bis zum nächsten schreibenden Aufruf des Agenten), und bindet die
  Konfiguration die Datei tatsächlich noch ein (genau der Fall, der behalten wird), lädt BIND die Konfiguration nicht
  (Reload: laufende Konfiguration bleibt; Neustart: scheitert). Abhilfe: einen schreibenden Agent-Aufruf auslösen (stellt
  wieder her) bzw. bei `cleanup_recovery_failed` den Bereich prüfen. Keine Hintergrunddienste, keine zusätzlichen
  Rechte; nur die unterstützte DNSManager-Architektur (kein allgemeiner BIND-Konfigurationsmanager).
- **E158** (getrennt von E128, Web-Vertrag) `validateZoneInput()` lehnt bei der Neuanlage Zonennamen mit abschließendem
  Punkt ab, bei Reverse-Zonen auch ein Präfix mit Punkt am Ende vor dem Suffix (`ERR_ZONE_NAME_TRAILING_DOT`, de/en/es); Großbuchstaben bleiben zulässig. Bearbeitungen bestehender Zonen
  prüfen den unveränderlichen Namen nicht (`requirePrefix = false`), Altbestände mit Punkt bleiben bearbeitbar und
  veröffentlichbar. Verhindert künftig `x.test` neben `x.test.` (die Collation der Datenbank verhindert bereits Namen,
  die sich nur in der Schreibweise unterscheiden). Bewusste Abweichung: neue Golden-Fall-ID
  `zone/add_admin_trailing_dot`.

**Fail-closed unverändert** – Konfiguration verweist auf eine andere Schreibweise als die Anfrage ⇒ `zone_file_mismatch`
(`zone_sync` 503 `served_state_unknown`, Verifikation `unknown`); `x.test` und `x.test.` zugleich ⇒ doppelte Zone in
BIND (`named-checkconf` weist `conf_sync` ab, Rollback) bzw. `zone_ambiguous`; zwei Anweisungen mit derselben
verwalteten Datei ⇒ `zone_name_ambiguous`; unzulässige Namen weiter 400 `zone_name_invalid`.

**Kompatibilität** – Agent mit älterem Core: unverändert, da der Core dieselben Anfragen sendet. Älterer Agent mit diesem
Stand: Verhalten wie bisher (`unknown`). Vorhandene Dateien und Konfigurationen bleiben unberührt.

**Tests** – `as2b_pure_test.php` Gruppe E (E01–E28: Pfadidentität, K mit Pfad, Namensauflösung, Kontrollzone, Klassen
CH/HS, mehrere abschließende Punkte), `as2b_test.py` Gruppe E (T1–T7, T11 je Namensform: Großbuchstaben, abschließender
Punkt, beides, Reverse mit Großbuchstaben; enforce und observe; E10–E13 Cleanup-Negativfälle mit realer
Löschentscheidung, E14 Regel b, E15 Include ohne Herkunft, E16 keine Neueinbindung, E17 Pfade mit „..“/„/./“; E160–E164:
E18 verschachtelter Include, E19 Include außerhalb von zones.conf, E20 Glob, E21 weitere Anweisung, E22 Symlink, E23
Hardlink, E24 fremder Eigentümer, E25 gemischt mit Runde 2, E26 Glob über den Wiederherstellungsbereich, E27 Geheimnis
gleicher Länge, E28 Wiederherstellung am Endpunkt einschließlich `off` und Konflikt, E29 relativer `file`-Pfad über
Symlink, E30 Symlink am Kandidatenpfad), N08/R06 auf abweichende Schreibweise
umgestellt, R03/B01/B04 auf E159 (bewusst: kein Löschen ohne eindeutige Zuordnung bzw. ohne Vorabnachweis), Mutationen
MV09 (angepasst), MV20–MV41; Pure E01–E48; `e160_recovery_test.php` (R01–R30: jeder Zwischenzustand, Idempotenz,
erneuter Abbruch, Konflikte, Rechte, Symlink am Kandidatenpfad, Basisname `zones`, zones.conf nicht im festgeschriebenen
Stand); AS1-Regression (`as2b_as1_regression.sh`): Ersatz von `agentCleanupNames` meldet
nachgewiesene Namen, damit der Löschpfad geprüft bleibt; Journal, Sentinels, Festschreibpunkt und Wiederherstellung laufen
in der Sandbox und werden an jedem Abbruchpunkt (Gruppen I, C) und bei einem Abbruch der Wiederherstellung selbst
(Gruppe R) geprüft, Gruppe S prüft den Verzeichnis-fsync der zones.conf vor dem Festschreibpunkt, Wiederaufnahme mit scheiterndem Verzeichnis-fsync des Journals ⇒ keine Löschung (Gruppe R), Mutationen M30–M33;
`tests/ui/zone_name_e158.php` (V1–V5, V1b/V1c Reverse) und Golden-Fall `zone/add_admin_trailing_dot`.

## 5m. Betriebliche Einführung AS6 (abgeschlossen) und Abschluss AS7

**Umfang und Geltung:** AS6 ist die gestufte betriebliche Einführung der Agent-Sicherheitsarchitektur (AS1–AS5, E128,
B-M1-1) auf der Testinstallation ns1/ns2 (Abschnitt 19), durchgeführt vom 01.12. bis 04.12.2026 in den Stufen S0–S9
mit gesonderter Freigabe und Abnahme jeder Stufe durch den Maintainer. AS7 dokumentiert den Abschluss ohne Code- oder
Schemaänderung. Dieser Abschnitt ist ein **Betriebsnachweis**: Lauf-IDs, Höchststände H, Serials und Referenzzahlen sind
Abnahmewerte dieser Installation, keine Vorgaben für andere Installationen. Die Architektur selbst steht in den
Abschnitten 5e–5l und 11, das allgemeine Einführungsverfahren für andere Installationen in
[`AGENT_FENCING.md`](AGENT_FENCING.md) Abschnitt 11.

**Ausgangsstand (S0):** ns1 Code `156f934`, Agent `off`, H = 31 (aus der AS4b-E2E-Abnahme); ns2 Code `6bb229d`, Agent
`off`; Schema 007 (22 Tabellen); 7 Zonen, je Paar Datei-, ausgelieferte und DB-Serial gleich.

**Stufen und Abnahmeergebnisse:**

| Stufe | Inhalt | Ergebnis |
|---|---|---|
| S0 | Sicherungen beider Server (Datenbank-Dump, `/etc/bind`, `/etc/dnsmanager`, Fencing-Belege, Prüfsummen; Verzeichnisse 0700, Dateien 0600) | abgenommen |
| S1 | Globale Publish-Sperre nach E152 einschließlich Auffrischen des Web-OPcache; Nachweis aus der CLI und aus dem Webkontext (Publish All abgewiesen, kein Lauf, kein schreibender Agent-Aufruf), Wartefrist für laufende Veröffentlichungen | abgenommen |
| S2 | Migration 008 mit dem Skript des Zielstands (`--check` 1 → Anwendung 0 → `--check` 0); 23 Tabellen, die 22 bestehenden laut `CHECKSUM TABLE` unverändert, `zone_serial_references` leer | abgenommen |
| S3 | Code beider Server auf `c42b4f2` (Tree `7b56205`, detached); Sperre im Web erneut nachgewiesen; **AS5-Abnahmestufe 2**: Schattenrechnung für alle 7 Zonen gleich der Altregel, keine Referenzen, keine Epoche; Monitoring wieder aktiv | abgenommen |
| S4 | Erster Publish mit AS5 (Lauf 32, Publish All einschließlich Cleanup, beide Agenten `off`, Protokoll `legacy`); **AS5-Abnahmestufe 3**: Epoche angelegt, Referenzen geschrieben, Kalender-Serial wie bisher; danach Sperre erneut gesetzt | abgenommen |
| S5 | Unter der Sperre: Domäne auf ns2 eingetragen, H(ns2) mit der höchsten vergebenen Lauf-ID initialisiert (32), beide Agenten `observe` (ns1 mit vorhandenem H = 31); Monitoring: alle 14 Paare `verified` | abgenommen |
| S6 | Sperre aufgehoben; `observe`/`observe` mit allen Veröffentlichungspfaden und **AS5-Abnahmestufe 4** (Serial-Konflikt, administrative Referenz, simulierter Restore-Abgleich); Stabilitätsphase | abgenommen |
| S7 | `enforce` auf ns2 (ns1 `observe`); alle Veröffentlichungspfade; gezielte Ablehnungsprobe `stale_fence`; Stabilitätsphase | abgenommen |
| S8 | `enforce` auf ns1 (`enforce`/`enforce`); alle Veröffentlichungspfade; gezielte Ablehnungsprobe `stale_fence`; Stabilitätsphase | abgenommen |
| S9 | End-to-End-Auswertung, Cleanup-Nachweis unter `enforce`/`enforce`, fachlicher Rückbau der Testdaten, Betriebsnachweis | abgenommen (AS6 gesamt am 04.12.2026) |

**AS5-Abnahme (E141):** Stufe 1 mit den Tests von AS5 (Abschnitt 5k), Stufen 2–4 in S3, S4 und S6. Die ursprünglich
für Stufe 3 vorgesehene Restore-Simulation wurde als AS6-Fall in S6 geprüft. AS5 ist damit vollständig abgenommen.
Ebenso abgeschlossen ist der in Abschnitt 5j offen gebliebene Monitoring-Teil der AS4b-E2E-Abnahme (`zone_verify` im
regulären Monitoring-Cron seit S5).

**Funktionale Nachweise:**
- **Veröffentlichungspfade** in jeder Modus-Kombination (`observe`/`observe`, `observe`/`enforce`,
  `enforce`/`enforce`): Publish All über die Weboberfläche, Einzelzonen-Publish über
  `docs/agent-tls/s42-publish-zone.php` (`PublishService::publishZone()`) und DynDNS über den regulären API-Endpunkt.
  Je Lauf: Fencing-Entscheidung `accept` beider Agenten, H monoton auf den Lauf fortgeschrieben, Serial nach E130
  (Kalenderkandidat bei neuem Tag, sonst RFC-Nachfolger), vollständige Agent-Berichte, `intent` und `agent_check` je Ziel,
  Nachverifikation `conf_sync` `verified`, History- und Journalzuordnung über den Wasserstand, autoritative Auslieferung
  auf beiden Servern (`dig +norec`, `aa`).
- **Zonenanlage, -löschung und Orphan-Cleanup** in `observe` (S6) und in `enforce`/`enforce` (S9): Cleanup `applied`
  auf beiden Servern, je eine `.conf` und eine Zonendatei entfernt, `served_absent` 1, Referenzen `cleanup`
  `absent`/`parent_negative`, NXDOMAIN mit `aa` auf beiden Servern, keine Datei oder Konfigurationszeile unter
  `/etc/bind` verweist mehr auf die Zone; übrige Zonen inhaltlich unverändert (gleiche Revision und gleicher
  `content_hash` wie bei ihrer letzten Veröffentlichung).
- **Serial-Konflikt (S6):** Auf ns2 wurde unter der Agent-Sperre eine höhere Datei-Serial gesetzt und geladen. Der
  nächste Lauf meldet im `agent_check` von ns2 `would_reject`/`stale_serial`. Das ist die Entscheidung der
  Serial-Prüfung; der Agent in `observe` hat die Zone **dennoch übernommen** (`zone_effect = applied`, Fencing `accept`).
  Die Strategie hat den gemeldeten Stand als Referenz aufgenommen; der Folgelauf wählte den RFC-Nachfolger und verteilte
  konfliktfrei.
- **Administrative Referenz (S6):** `serial_admin-cli.php record` mit Nachweistext erzeugt eine Referenz `admin`, eine
  eigene Änderungsmenge (`serial.reference_record`, Kanal `cli`) und ein Audit-Ereignis, ohne Lauf und ohne Änderung der
  DB-Serial (E145).
- **Restore-Abgleich (S6, simuliert):** H eines Agenten wurde mit `raise` über die nächste Lauf-ID angehoben;
  `fence_admin-cli.php` meldet den Restore-Befund, der Core startet keinen Lauf (E81), es gibt keinen schreibenden
  Agent-Aufruf; nach dem Fencing-Lauf-ID-Abgleich mit `raise-runs` folgt ein regulärer Lauf. Es wurde **kein**
  tatsächlicher Datenbank-Restore und keine Probe-Wiederherstellung des S0-Dumps durchgeführt; das Verfahren in
  `AGENT_FENCING.md` Abschnitt 10 ist damit nur in seinem Fencing-Teil praktisch belegt.
- **`enforce`-Negativnachweis (S7 ns2, S8 ns1):** direkte `zone_sync`-Anfrage mit eindeutig veraltetem Token und
  byte-gleichem Inhalt: HTTP 409 `stale_fence`, `decision = reject`, `effect = none`; alle Dateien unter `/etc/bind`
  unverändert (Hash, Größe, mtime), kein Reload, H und ausgelieferte Serial unverändert, im Core weder Lauf noch Journal-
  oder Referenzeintrag (Probe am Core vorbei).

**Stabilitätsnachweise:** 738 erfolgreiche Monitoring-Läufe ohne Fehlschlag in den dokumentierten Fenstern –
`observe`/`observe` 13 (Abnahmefenster S6) und 538 (Zwischenbetrieb), `observe`/`enforce` 13 (Abnahmefenster S7) und 7,
`enforce`/`enforce` 13 (Abnahmefenster S8), 153 (Zwischenbetrieb) und 1 (nach dem Rückbau). In allen Fenstern: alle
zugewiesenen Paare `verified`, keine unerwarteten Ablehnungen, keine Verluste, Lücken, offenen Intents, Fehlermarken oder
Recovery-Bereiche, `serial_admin-cli.php status` und `fence_admin-cli.php status` Exit 0, `named-checkconf` Exit 0.

**End-to-End-Konsistenz (S9):** Lesende Auswertung über `history_change_sets`, `zone_revisions`, `zone_history_state`,
`audit_events`, `publish_runs`, `zone_publish_attempts`, `zone_publish_targets`, `publish_cleanup_results`,
`zone_serial_references` und `zone_server_verification`:
- Wasserstand monoton und nie über der höchsten Änderungsmenge.
- Jeder Versuch verweist auf die Revision mit gleichem `content_hash`; keine Revision liegt über dem Wasserstand ihres
  Laufs.
- Zielzahl = `target_count`; je Ziel genau ein `intent` und ein Abschluss; `conf_sync`-Referenz = Ziel-Serial.
- Je Lauf genau eine Laufreferenz; Referenz-IDs lückenlos.
- Head = höchste Revision mit gleichem Hash; jede Revision und jedes Audit-Ereignis gehört zu einer Änderungsmenge.
- Zuletzt veröffentlichte Revision = Head je Zone.

Vertragsgemäße Besonderheiten: Lauf 32 (S4) lief vor der Fencing-Initialisierung mit Protokoll `legacy` (Referenzen
`no_report`, keine Nachverifikation, Cleanup `legacy`); Verifikationszeilen aus dem Monitoring tragen
`verified_run_id = NULL` (Abschnitt 5j); gelöschte Zonen behalten ihren letzten positiven Nachweis und stehen auf
`absent`.

**Rückbau (S9):** Die für AS6 angelegten Records, das DynDNS-Testkonto (mit seinem Record) und die beiden Testzonen
wurden über die regulären Anwendungspfade gelöscht und regulär veröffentlicht. Danach sind die ID-Mengen von
`records`, `dyndns_accounts`, `users`, `zones`, `zone_servers` und `servers` identisch mit dem S0-Dump, und der Inhalt
(`head_hash`) aller 7 Zonen ist identisch mit dem Stand zu S0; nur die Serials liegen regulär höher. Es gab keine
Wiederherstellung von Zonendateien, keine Rücksetzung von Serials oder H und keine direkte SQL-Bereinigung. History-,
Audit-, Journal- und Serial-Referenzdaten der Testobjekte und ihrer Löschung bleiben als Abnahmenachweis vollständig
erhalten.

**Endzustand der Testinstallation (04.12.2026):** beide Server Code `c42b4f2` (Tree `7b56205`), Schema 008 (23
Tabellen), beide Agenten `enforce` mit derselben Domäne, H = 55 auf beiden, nächste Lauf-ID 56; alle 14 Paare `verified`;
Datei-, ausgelieferte und DB-Serial je Zone gleich; keine ausstehenden Änderungen; Monitoring-Cron und Publish-Betrieb
regulär verfügbar (Publish-Sperre nicht gesetzt). Die Lauf-IDs 40–45 sind durch die Restore-Simulation bewusst
übersprungen.

**Abschließende Kennzahlen AS6:** 18 registrierte Publish-Läufe (Lauf-IDs 32–39 und 46–55), 291 Serial-Referenzen (IDs
1–291 lückenlos), keine Referenzverluste (`loss` 0), keine offenen Intents.

**Betriebshinweise und akzeptierte Grenzen** (keine neuen Entscheidungen):
- `would_reject` in einem `agent_check` ist die Entscheidung der Serial-Prüfung des Agenten; in `observe` wird die Zone
  trotzdem übernommen, maßgeblich für die Wirkung sind `zone_effect` und die Fencing-Entscheidung. Erst `enforce` lehnt
  ab (`stale_serial`, `serial_conflict`, `serial_undefined`; `AGENT_FENCING.md` Abschnitt 8).
- Läufe vor der Aktivierung von `observe`/`enforce` (hier Lauf 32) sind `legacy`: kein Fencing-Bericht, keine
  Nachverifikation, Referenz `no_report` (E146/D18).
- Jede Zonenlöschung setzt `bind_dirty`; der nächste Publish All baut alle Zonen neu auf und erhöht dabei regulär alle
  Serials ohne inhaltliche Änderung.
- Die Publish-Sperre nach E152 gilt global für alle Zonen und alle Veröffentlichungspfade. Ihre Wirksamkeit ist im
  tatsächlich genutzten Web-SAPI nachzuweisen: Web-OPcache auffrischen, Nachweis aus dem Webkontext, und erst nach Ende
  laufender Veröffentlichungen gilt sie als wirksam (`AGENT_FENCING.md` Abschnitt 10).
- H wird nur monoton fortgeschrieben. Der Fencing-Lauf-ID-Abgleich nach einem Restore erfolgt ausschließlich über
  `fence_admin-cli.php raise-runs`; der vollständige Restore-Abgleich umfasst zusätzlich den Serial-Abgleich und die
  Publish-Sperre nach E152 (`AGENT_FENCING.md` Abschnitt 10).
- Weiterhin gilt die Betriebsgrenze externer BIND-Reloads außerhalb der Agent-Sperre während gesetzter Sentinels
  (E160, `AGENT_FENCING.md` Abschnitt 8a).
- Die Weboberfläche bietet keinen Einzelzonen-Publish; der Einzelzonenpfad steht nur über das Administratorskript
  `docs/agent-tls/s42-publish-zone.php` zur Verfügung (Hinweis, keine Roadmap-Erweiterung).
- Der zusätzliche Dateivergleich ohne SOA-Zeile im Cleanup-Nachweis von S9 war wegen eines fehlerhaften Filters nicht
  verwertbar (dokumentierte Einschränkung); maßgeblich ist der `content_hash`-Vergleich.

## 5n. H3 – History UI: Festlegungen H3b (umgesetzt) und vorgesehene Festlegungen H3c

**Grundlage:** H3a-Konzept, Nachreview zu B1–B6 und Freigabe H3b mit den Entscheidungen R1–R4 (06.12.2026). Freigegebene
UI-Entscheidungen (zentrale History-Seite, Menüpunkt „History“, aufklappbare Zeilen, Diff mit `ui_diff`, Filter,
Seitengröße 50, keine automatische Aktualisierung) sind verbindlich, werden aber erst mit H3d/H3e umgesetzt. H3b enthält
keine Oberfläche, keine Änderung an Navigation, Templates, Diff-Komponenten, bestehenden Seiten, Schreibpfaden, Schema,
Agent oder der installierten Anwendung.

**Bausteine (H3b, `web/inc/app/history/`):**

| Baustein | Aufgabe |
|---|---|
| `ZoneHistoryReadService` | Quelle „Änderungsmengen“ der Ereignisliste; `getChangeSet`, `getRevision`, `compareRevisions`, `listZoneRevisions`, `listFilterOptions`, `openActorRef` |
| `HistoryEventReadService` | gemeinsame Ereignisliste: Lesesicht, `asOf`, Fingerabdruck, Keyset, Zusammenführung der Quellen (`HistoryEventSource`; Publish-Läufe ab H3c) |
| `HistoryQuery` | Filter mit strenger Validierung (`fromInput` für den späteren Web-Adapter) |
| `HistoryCursor` | Keyset-Position, Nachfolgerbedingung je Quelle, Ordnung, Fingerabdruck |
| `HistoryRefSealer` | versiegelte, sitzungs- und akteursgebundene Verweise und Cursor (R1) |
| `ReadSnapshot` | explizite Lesesicht je Lesevorgang (E180) |
| `HistoryTime` | Zeitvertrag (E185), zentrale Konstanten für das Beobachtungsalter (R2) |

**Sichtbarkeit (E10, Q7, §16):**
- Jede Anweisung, die zonenbezogene Daten liefert, enthält die Bedingung aus `ZoneAccess::readableZoneCondition()` auf
  die Zonenspalte; für zoneadmins zusätzlich „Zone nicht gelöscht“ (`zone_history_state.deleted_at IS NULL`; ergänzt die
  CASCADE-Wirkung von `user_zones`). Inhalte nur für admin (Audit-Ereignisse `server`, `user`, `dyndns_account`) über
  `ActorAccess::activeCondition()` mit Rolle admin. Andere Rollen und deaktivierte Konten erhalten nichts.
- Eine Änderungsmenge ist sichtbar, wenn mindestens ein Bestandteil sichtbar ist (Revision einer berechtigten Zone bzw.
  für zoneadmins ein `zone`-Ereignis einer berechtigten Zone). Ausgegeben werden nur sichtbare Bestandteile; Kategorien
  (`dns`, `audit`), Filtertreffer, Zähler und Zonenlisten entstehen nur aus ihnen. Keine Anzahl, Namen oder IDs
  verdeckter Zonen oder Ereignisse.
- Abhängigkeiten erscheinen nur, wenn beide Seiten sichtbar sind; Verknüpfungen (gleiche Korrelation: Drift, AutoPTR)
  nur zu sichtbaren Änderungsmengen. Die Korrelations-ID selbst nur für admin.
- Akteur: Name zum Zeitpunkt (`actor_label`, E10), DynDNS nur Konto-ID, System ohne Namen; Benutzer-ID nur für admin.
- Nicht vorhanden, nicht berechtigt und ungültige Referenz ergeben identisch `null`.

**Referenzen und Cursor (R1, E186):** zoneadmins erhalten keine globalen IDs (Änderungsmengen; ab H3c Läufe und Versuche)
in Ausgaben, Verknüpfungen oder Cursor. Jeder Verweis (`ref`, `otherChangeSetRef`, Akteursfilter) und jeder Cursor ist
mit libsodium `crypto_secretbox` (XSalsa20-Poly1305, zufällige Nonce) versiegelt; der Klartext bindet Zweck, Benutzer-ID
und Rolle. Der Schlüssel (32 Byte) gehört zur Sitzung: Der Web-Adapter (H3d) erzeugt ihn mit
`HistoryRefSealer::generateKey()` je Sitzung und hält ihn nur dort. Revisionen werden über (Zone, Revisionsnummer)
referenziert. Eine Referenz ersetzt nie die Berechtigung in der Abfrage. Voraussetzung: PHP-Erweiterung `sodium`
(Bestandteil von PHP; auf ns1 mit PHP 8.5.4 vorhanden), ohne sie scheitert der Baustein (fail-closed). admin erhält
zusätzlich die numerischen IDs (`changeSetId`, `correlationId`, `userId`). **Feste Tokenlänge (Review PR #114, B2):** Der
Klartext wird vor der Verschlüsselung mit `sodium_pad()` (ISO/IEC 7816-4) auf genau `HistoryRefSealer::PLAIN_BLOCK` =
256 Byte aufgefüllt; jeder Verweis und jeder Cursor ist damit gleich lang (Nonce + MAC + 256 Byte, 395 Zeichen
base64url), unabhängig von Stellenzahl der IDs, Zweck, Zeitpunkt, Akteur und Rolle. Ein längerer Klartext ist ein
Programmfehler (`LogicException`); beim Öffnen werden Länge, MAC und Auffüllung geprüft.

**Lesesicht (E180):** `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ` (nur nächste Transaktion) und
`START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT` je Lesevorgang, danach `COMMIT`. Alle Anweisungen eines Vorgangs
sehen denselben bestätigten Stand – auch unter einer READ-COMMITTED-Sitzung; die Sitzungseinstellung bleibt unverändert.
Nur nicht sperrende Lesevorgänge: keine Sperren, kein Warten auf Schreibtransaktionen, kein Fehler 1020. Eine bereits
offene Transaktion (PDO oder `@@in_transaction`) ergibt `LogicException`. Bezugszeitpunkt ist `readAt` (`NOW(6)` in der
Lesesicht). Die Berechtigung wird in derselben Lesesicht ausgewertet; ein Entzug wirkt ab dem nächsten Lesevorgang.
**Interner Quellenvertrag (Review PR #114, B3):** `HistoryEventSource::fetchEvents()` ist eine interne Core-Schnittstelle
(einziger Aufrufer `HistoryEventReadService`). Sie verlangt die aktive Lesesicht derselben Verbindung
(`ReadSnapshot::assertActiveOn()`: Lesesicht aktiv, gleiche PDO-Verbindung, `@@in_transaction` = 1), sonst
`LogicException`; die Quelle öffnet keine eigene Transaktion. `HistoryEventReadService` weist eine Lesesicht einer anderen
Verbindung bereits im Konstruktor ab. Die Sortierschlüssel `ts`, `rank` und `id` der Quellen bleiben in der Komposition;
ausgegeben werden nur die rollenbezogenen Zeilen und der versiegelte Cursor.

**Ereignisliste und Keyset (E182–E184):** Eine Zeile je Änderungsmenge (Drift und AutoPTR als eigene, verknüpfte
Änderungsmengen). Ordnung `(ts DESC, rank ASC, id DESC)` mit `rank` 0 = Änderungsmenge, 1 = Publish-Lauf (H3c).
Nachfolgerbedingung einer Quelle mit Rang r zur Position c: `r = c.rank` ⇒ `ts < c.ts OR (ts = c.ts AND id < c.id)`;
`r > c.rank` ⇒ `ts <= c.ts`; `r < c.rank` ⇒ `ts < c.ts`. Jede Quelle liefert höchstens `limit + 1` Zeilen; die
Zusammenführung bildet die Seite und `hasMore`. `asOf` = `NOW(6)` des ersten Aufrufs, als Parameter weitergegeben,
Obergrenze und Bezug relativer Zeiträume; ein `asOf` in der Zukunft wird abgewiesen. Der Cursor trägt den
Fingerabdruck (SHA-256) der normalisierten Abfragesemantik einschließlich `asOf`, aufgelöstem Zeitraum und geöffnetem
Akteursfilter; ein anderer Filter weist ihn ab. Der Fingerabdruck ist kein Sicherheitsmerkmal. Neue Ereignisse nach
`asOf` erscheinen erst nach erneutem Laden. **Grenze:** `created_at` entsteht beim INSERT kurz vor dem Commit; eine
später committete Änderungsmenge mit älterem Zeitstempel erscheint auf Folgeseiten nur, wenn ihr Schlüssel im noch
nicht durchlaufenen Bereich liegt, sonst erst nach erneutem Laden. Duplikate sind ausgeschlossen; weitergehende
Garantien bestehen nicht. Filter: Zeitraum (1 h, 12 h, 24 h Standard, 7 d, 30 d, benutzerdefiniert), Kategorie, Zone,
Operation (fester Katalog je Rolle), Akteur (versiegelte Referenz aus den Filteroptionen), Kanal, Server (in H3b nur
Server-Audit für admin), Publish-Ergebnis (ab H3c; die Änderungsmengen-Quelle liefert dafür nichts).

**Zeitvertrag (E185):** Lesende Erhebung auf ns1 am 06.12.2026: `@@global.time_zone` = `@@session.time_zone` = `SYSTEM`,
`@@system_time_zone` = `CET`, Systemzeitzone Europe/Berlin (NTP synchron), `NOW(6) − UTC_TIMESTAMP(6)` = +01:00; die
Anwendung setzt keine Sitzungszeitzone (`AppBootstrap::createPdo()`), die Web-Konfiguration verwendet
`date_default_timezone_set('Europe/Berlin')`, die CLI-Skripte UTC. Der aktuelle Wert belegt nicht die Zeitzone
historischer Zeitstempel. Vertrag: Zeitpunkte werden als gespeicherte Wanduhrzeit der Datenbank ausgegeben und als
`timeBasis = {basis: db_wallclock, zone: null, zoneVerified: false}` gekennzeichnet; keine Umrechnung, keine Annahme
der PHP-Zeitzone. Relative Zeiträume und Filter rechnen als Kalenderarithmetik in derselben Wanduhrzeit (exakt ohne
Zeitumstellung im Zeitraum; sonst um die Umstellung verschoben). Ordnung und Paginierung bleiben deterministisch. Das
Monitoring-Intervall von 5 Minuten ist auf ns1 bestätigt (`/etc/cron.d/dnsmanager_monitoring`); der Hinweis zum Alter
einer Beobachtung gilt ab 10 Minuten (`HistoryTime::OBSERVATION_AGE_NOTICE_SECONDS`, Verwendung ab H3c, keine
Herabstufung, kein berechnetes Alter ohne belastbare Zeitbasis).

**Rückgabeverträge (H3b):**
- Ereigniszeile: `type`, `ref`, `occurredAt`, `operation`, `channel`, `categories`, `actor`
  {`type`, `label`, `labelSource`, `dyndnsAccountId`[, `userId`]}, `zones` [{`zoneId`, `zoneName`, `deleted`}],
  `revisions` [{`zoneId`, `zoneName`, `revisionNo`, `kind`, `contentHash`, `isHead`, `zoneDeleted`, `diffSummary`}],
  `auditEvents` [{`seq`, `entityType`, `entityId`, `entityLabel`, `zoneId`, `action`}]; admin zusätzlich `changeSetId`,
  `correlationId`. Seite: `items`, `hasMore`, `nextCursor`, `asOf`, `range`, `readAt`, `limit`, `timeBasis`.
- `seq` (Review PR #114, B1): admin erhält die gespeicherte Sequenznummer (über alle Ereignisse der Änderungsmenge
  vergeben, `AuditRecorder`); andere Rollen eine Nummerierung 1..n ausschließlich der sichtbaren Ereignisse in
  gespeicherter Reihenfolge – in Liste und Detail gleich. Position und Anzahl verdeckter Ereignisse sind nicht erkennbar.
- `getChangeSet`: Zeile + je Revision `predecessorRevisionNo` und `diff`, Audit-Ereignisse mit `changes` (wie von
  `AuditPolicy` gespeichert), `dependencies` (beide Seiten sichtbar), `related`.
- `getRevision`: Revision, `changeSet`, `snapshot` (Zonenfelder, Server mit `currentName`/`nameSource = current`,
  Records, `recordCount`, `contentHash`), `diff` zur Vorgängerrevision. `compareRevisions`: `from`, `to`, `identical`,
  `diff`. Diffs ausschließlich über `ZoneSnapshotDiff::between()` (E22) mit `summary` und `empty`.
- `listZoneRevisions`: absteigend, versiegelter Cursor je Zone. `listFilterOptions`: Zonen (admin einschließlich
  gelöschter), Operationen, Kanäle, Kategorien, Akteure sichtbarer Ereignisse im Zeitraum, Server (nur admin).
- Fehler: ungültige Eingaben, Cursor und Akteursreferenzen ⇒ `InvalidArgumentException`; unbekannte bzw. fremde
  Objekte und ungültige Verweise ⇒ `null`; inkonsistenter gespeicherter Snapshot ⇒ `RuntimeException`.

**Tests (H3b):** `tests/history/h3b_pure_test.php` (Referenzen, Filter, Zeitvertrag, Keyset mit gleichen Zeitstempeln
beider Ränge), `h3b_test.php` unter RR und RC (A Berechtigung und Abfluss, R Referenzen, L Geheimnisse und
Ausgabeschlüssel, G Keyset, D Snapshot und Diff, C Lesekonsistenz mit deterministischen Interleavings und Sperrfreiheit),
`h3b_static_test.php` (ST01–ST08) und `h3b_mutation_test.sh` (MH01–MH23; MH18–MH23 aus dem Review von PR #114);
Einzelheiten `tests/history/README.md`.

**H3d (umgesetzt, zur Prüfung, 07.12.2026):** Globale History-Oberfläche als reines UI- und Web-Adapter-Paket
(Einzelheiten, Verträge, Testfallmatrix und Nachweise: [`docs/ui/H3D.md`](ui/H3D.md)). Menüpunkt „History“ (admin,
zoneadmin), Seiten `pages/history.php` (Ereignisliste mit Filtern, Keyset-Paginierung, manueller Aktualisierung),
`history_event.php` (Änderungsmenge bzw. Publish-Lauf, auch als Fragment für aufklappbare Zeilen), `history_revision.php`
(Snapshot, Diff, Veröffentlichungen) und `history_compare.php` (beliebiger Revisionsvergleich über `listZoneRevisions`).
Komposition: `PublishHistoryReadService` (Quelle Rang 1 und `PublicationHistorySource`), `ZoneHistoryReadService`
(Quelle Rang 0) und `HistoryEventReadService` auf einer Verbindung (`web/inc/web/history_adapter.php`). E186 im Web:
Schlüssel je Anmeldung mit `HistoryRefSealer::generateKey()`, nur in der PHP-Session, gebunden an Benutzer-ID, Rolle,
Sitzungsgeneration und Anmeldezeitpunkt; `login_user()` verwirft ihn bei jeder Anmeldung; ungültiger Eintrag oder
fehlende Kryptografie ⇒ 503 (fail-closed). E185 unverändert (Anzeige der gespeicherten Wanduhrzeit, gekennzeichnet).
D3 unverändert („veröffentlicht (operativ)“, Hinweis „Veröffentlicht heißt nicht synchron“). Kein nachgewiesener
Stand P, keine Sync-Übersicht (H3e). Keine Änderung an Core, Schema, Agent oder Schreibpfaden.

**H3e (umgesetzt, zur Prüfung; [`docs/ui/H3E.md`](ui/H3E.md)):** History-Einstiege aus Zonenliste und Record-Ansicht in
die zentrale Liste (`pages/history.php?zone=<id>`), Spalte „Synchronisation“ der Zonenliste über genau einen Aufruf von
`ZoneSyncReadService::listZoneSyncOverview()` (Zuordnung nach Zonen-ID, konstante Anweisungszahl), Synchronisationsdetails
`pages/zone_sync.php` über `getZoneSync()`; der aktuelle Head getrennt über `ZoneHistoryReadService::listZoneRevisions()`
(eigene Lesesicht, gekennzeichnet, kein Vergleich mit P). Darstellung ausschließlich der Projektion der `SyncViewPolicy`
(öffentliche Kataloge, Admin-Diagnose über feste Feldkataloge nach 5p); keine Zustandsableitung im Web-Adapter, P keine
Discard-Freigabe, E185/E186 unverändert (Sitzungsschlüssel aus H3d). Keine Änderung an Core, Schema, Agent, Fencing,
Schreibpfaden oder Vektoren.

**H3c:** Synchronisationsmodell, bestätigte Grundlagen (A1/A6/A7, KR, D1–D3, B1–B4) und der umgesetzte Teil H3c1
(Faktenleser und Publish History) stehen in Abschnitt 5o. Die Prüfauflage aus H3a (L3-Präzisierung) ist dort mit
Abschnitt „Sicherheitsannahmen“ erledigt; R4 ist mit `SerialReferenceStore::syncRowsForZone()` aufgelöst. E85 bleibt
unverändert.

## 5o. H3c – Synchronisationsmodell: bestätigte Grundlagen und Festlegungen H3c1 (umgesetzt)

**Freigabe (06.12.2026):** Thomas und das externe Review haben die H3c-Übergabe ausgewertet. Bestätigt als Grundlage der
weiteren Implementierung: die Architektur des Synchronisationsmodells (E169–E178, E181), die bedingten
Sicherheitsannahmen A1/A6/A7, die Konfliktauflösung KR1–KR4, die Entscheidungen D1–D3 und die Auflösung von R4.
**H3c1 (Faktenleser und Publish History) ist freigegeben und umgesetzt** mit den verbindlichen Ergänzungen B1–B4.
**H3c2 (fachliche Zustandsableitung, `ZoneSyncEvaluator`, `SyncViewPolicy`)** ist mit der Präzisierung in Abschnitt 5p
freigegeben und umgesetzt; die Matrizen unten bleiben die bestätigte Grundlage.

### Sicherheitsannahmen (A1 als bedingte betriebliche Annahme)

1. **Beobachtete Fakten (gespeichert, gemessen)**
   - F1: Mit `last_state = verified` lieferte BIND zum Zeitpunkt `last_observed_at` genau die Serial der verwalteten Datei
     aus (CHECK `chk_zsv_last_state`). Inhaltsgleichheit ist damit nicht belegt (E107).
   - F2: `last_file_hash` ist der SHA-256 der verwalteten Datei zum selben Beobachtungszeitpunkt (Agent-Vertrag AS2b/AS4b).
   - F3: Zu jedem Versuch sind `file_hash` und `soa_serial` gespeichert (Registrierung J2, unveränderlich).
   - F4: Agent-Berichte je Anfrage: `effect`, Reload-Ergebnis, installierter Stand und Fencing-Entscheidung im Journal; die
     Serial-Entscheidung (`agent_check`: `decision`, `code`) nur in den Serial-Referenzen. Ein erfolgreicher Reload belegt
     nicht, welcher Inhalt geladen wurde.
2. **Durch AS5 und die Agent-Regeln gestützte Schlussfolgerungen**
   - S1: Jeder Versuch nach der AS5-Epoche erhält eine Serial, die nach RFC 1982 neuer ist als jede bindende Referenz des
     normalisierten Namens (E130, zonenweite Referenz D19); innerhalb dieser Referenzmenge wird eine Serial nicht für
     anderen Inhalt wiederverwendet – nicht über einen Serial-Umlauf im 32-Bit-Raum hinweg, nicht für Stände vor der
     Epoche, nicht nach einem Datenbank-Restore ohne Restore-Abgleich, nicht für verlorene Referenzen (A7).
   - S2: In `enforce` lehnt der Agent gleiche Serial mit anderem Inhalt (`serial_conflict`) und ältere Serial
     (`stale_serial`) ab; in `observe` meldet er beides nur als `would_reject` und übernimmt trotzdem (E101/E103,
     `agent/inc/dns_state.php`, `serialReject()`).
   - S3: Der Agent lädt nach jedem Schreibvorgang unter seiner Sperre neu und prüft in `conf_sync` (as2) erneut die
     ausgelieferte Serial.
3. **Betriebliche Voraussetzungen:** V1 keine Änderungen an Zonendateien oder BIND-Konfiguration außerhalb des Agenten,
   keine externen Reloads während gesetzter Sentinels (E160); V2 kein Datenbank-Restore ohne den Abgleich nach
   `AGENT_FENCING.md` §10; V3 die Agenten gehören zur eigenen Installation (E74); V4 die bindenden Serials einer Zone
   liegen innerhalb des RFC-1982-Fensters.
4. **Nicht belegbare Annahmen**
   - A1 (bedingt): Liefert BIND die Serial der verwalteten Datei aus (F1) und gibt es weder einen Serial-Konflikt (T13c)
     noch einen Verstoß gegen S1 oder V1–V4, dann entspricht der geladene Inhalt dem Dateiinhalt (F2). Unter einem
     Serial-Konflikt in `observe` gilt A1 ausdrücklich nicht.
   - A6: Nach der Beobachtung wird keine verspätete Anfrage eines älteren Laufs mehr wirksam – abgesichert nur in
     `enforce` (F1/F2 des Fencings); ein `accept` belegt den Modus nicht.
   - A7: Eine Beobachtung, deren Speicherung mit `lost` endete, hinterlässt keine Spur (AS5-Grenze).

Positive Aussagen beziehen sich immer auf ihren Beobachtungszeitpunkt und diese Voraussetzungen.

### Begriffe je Zone z und aktuellem Ziel t (Grundlage H3c2)

- T = aktuelle Ziele (`zone_servers ⋈ servers`, `active = 1`). Kanal möglicherweise wirksam: `ok`, `unknown`,
  `abandoned`, `sending` (toter Lauf ⇒ `unknown`, J5); `failed` = sicher nicht zugestellt; `rejected` = Bestand
  unverändert. Versuch relevant für t: `zone_sync` oder `conf_sync` möglicherweise wirksam oder abgelehnt mit
  (Fencing-)Code `stale_fence|stale_serial|serial_conflict|serial_undefined`.
- A_reg(t): neuester Versuch von z mit t registriert; A_eff(t): davon neuester möglicherweise wirksamer; R_t: höchste
  Lauf-ID der für t relevanten Versuche; O_t: aktuelle Beobachtung (`last_*`; `verified_*` nur historisch, E171);
  M_t: ID der geordneten Spiegelzeile von O_t in den Serial-Referenzen (Quelle = `last_method`, `zone_verify` ≙
  `monitoring`, `run_key = last_run_id`, gleiche Werte, `order_certain = 1`, höchste ID).
- K: Versuche von z, die t registriert haben, mit `file_hash = last_file_hash` und
  `soa_serial = last_served_serial = last_file_serial`; S_t = höchste ID in K.
- Konflikt: `agent_check` des Paars (normalisierter Name × t) mit `decision = would_reject` und Serial-Code; aufgelöst
  nur nach KR. Epoche: erste Referenzzeile `source = epoch`.

### Zielmatrix (erster Treffer gilt; Prüfreihenfolge = Tabellenreihenfolge)

| # | Bedingung | Zustand | Grund intern | Grund öffentlich |
|---|---|---|---|---|
| T1 | im Lesestand ein Lauf `running` mit Versuch von z, der t registriert hat | `unknown` | `publish_in_progress` / `publish_interrupted` | `publication_running` |
| T2 | kein Versuch von z hat t je registriert | `never_confirmed` | `never_published_to_target` | `never_published_to_target` |
| T3 | nach M_t (ohne M_t: nach dem letzten Versuch für t) für (Name, t): Verlustmarke, `intent` ohne Abschluss, Beobachtung oder `agent_check` mit `order_certain = 0` (auch ohne Serial-Werte); eine administrative Referenz hebt das nicht auf | `unknown` | `reference_incomplete` | `verification_pending` |
| T4 | Reaktivierung von t mit Änderungsmengen-ID > `history_watermark` des Laufs `last_run_id` (ohne O_t: > Wasserstand von R_t) | `unknown` | `server_reactivated` | `target_confirmation_pending` |
| T5 | kein O_t | `unknown` | `legacy_only` / `no_observation` | `verification_pending` |
| T6 | `last_run_id < R_t` | `unknown` | `observation_outdated` / `stale_rejection` | `verification_pending` |
| T7 | Cleanup auf t mit `partial`, `unknown`, `abandoned` oder `sending` (toter Lauf) in Lauf R mit R > `last_run_id` oder (R = `last_run_id` und `last_method = conf_sync`) | `unknown` | `cleanup_after_observation` | `verification_pending` |
| T8 | O_t ohne Spiegelzeile und `last_observed_at` nach der Epoche | `unknown` | `observation_unmirrored` | `verification_pending` |
| T9 | `last_state = unknown` | `unknown` | `observation_unknown:<last_reason>` | `verification_failed` |
| T10 | `last_state = still_served` | `unknown` | `served_file_unknown` | `verification_failed` |
| T11 | `last_state = absent` | `differs` | `not_served` | `not_served` |
| T12 | `last_state = serial_differs` | `differs` | `serial_differs` | `serial_mismatch` |
| T13a | Hash-Treffer ohne Serial-Gleichheit oder K mehrdeutig (verschiedene `content_hash`/`revision_basis`/`revision_no`) – **vor T13** (B2) | `unknown` | `contradicting_evidence` / `ambiguous_file_match` | `verification_failed` |
| T13 | `verified`, K leer (kein Hash-Treffer) | `differs` | `unknown_file` | `unknown_file` |
| T13b | S_t für t nicht möglicherweise wirksam | `unknown` | `contradicting_evidence` | `verification_failed` |
| T13c | nicht aufgelöster Serial-Konflikt des Paars (D1), unabhängig vom Versuch, bei dem er auftrat | `unknown` | `serial_decision_conflict` | `verification_pending` |
| T13d | S_t vor der AS5-Epoche registriert (S1 greift nicht) | `unknown` | `pre_epoch_evidence` | `verification_pending` |
| T14 | S_t = A_eff(t) | `in_sync` | – | – |
| T15 | S_t ≠ A_eff(t), gleicher `render_hash` | `content_equal` | `serial_divergent` | `serial_divergent` |
| T16 | S_t älter als A_eff(t) | `behind` | `older_publication` | `older_publication` |

Zu T3 (B1): Die Fakten enthalten zusätzlich Referenzlücken durch AS5-fremde Läufe (Rückfall) und fehlende Epoche bzw.
Laufmarken; ihre Einordnung in die Matrix wird mit der H3c2-Freigabe festgelegt (keine Aufhebung durch administrative
Referenzen). T14–T16 sind Information; die Zone wertet S_t aus. Fencing-`would_reject` beim ausgelieferten Versuch ist nur
L2-Hinweis (`fence_would_reject`, admin). Rückstände ohne Zustandswirkung: Server ∉ T mit O in
`verified|serial_differs|still_served` ⇒ `residue`; zugewiesener deaktivierter Server ⇒ `residue_inactive_server`;
`unknown` ⇒ `residue_unknown`; `absent` ⇒ kein Rückstand.

**Konfliktauflösung KR:** Ein Konflikt K ist aufgelöst, wenn KR1 ein späterer Versuch B für dasselbe Ziel einen
geordneten `agent_check` mit `decision = accept` ohne Serial-Code hat; KR2 `B.soa_serial` nach RFC 1982 `newer` ist als
jede Serial von K (neue Serial des konfliktbehafteten Versuchs, Datei- und ausgelieferte Serial seines `agent_check`);
KR3 die aktuelle Beobachtung `verified` mit Hash und Serial von B ist (B = S_t); KR4 die Beobachtung aktuell (T6) und
ohne T3-Befund ist. Gleiche oder nicht eindeutig neuere Serial löst nichts auf; eine nicht bestimmbare neue Serial von K
(fehlender oder mehrdeutiger Journal-Bezug, B3) löst nichts auf. Ein `reject` (enforce) ist kein Konflikt im Sinn von
T13c; er hat den Bestand nicht verändert und wirkt nur über T6.

### Zonenmatrix (erster Treffer gilt; genau fünf Zustände und gelöscht)

| # | Bedingung | Zustand | Grund |
|---|---|---|---|
| Z0 | Zone gelöscht | gelöscht (nur admin, kein Sync-Zustand) | `deleted` |
| Z1 | Lauf `running` mit Versuch von z im Lesestand oder `changed = 2` | `unknown` | `publish_in_progress` / `publish_interrupted` |
| Z2 | kein Head | `unknown` | `no_head` |
| Z3 | aktueller `zs1`-Hash (nicht sperrend im Lesestand) ≠ `head_hash` | `unknown` | `unrecorded_change` |
| Z5 | T = ∅ – **vor Z4**, auch ohne jeden Versuch (B4) | `unknown` | `no_targets` |
| Z4 | kein Versuch für diese `zone_id` | `unverified` | `never_published` |
| Z6 | ein Ziel `unknown` oder `never_confirmed` | `unknown` | Grund des Ziels |
| Z7 | ein Ziel `differs` oder S_t nicht identisch | `partial` | `targets_diverge` / `serial_divergent` |
| Z8 | P mit `revision_basis ≠ head` | `unknown` | `published_without_revision` |
| Z9 | `P.content_hash = head_hash` ∧ `changed = 0` | `synced` | – |
| Z10 | `P.content_hash ≠ head_hash` ∧ `changed = 1` | `pending_clean` | `pending` |
| Z11 | `P.content_hash = head_hash` ∧ `changed = 1` | `unknown` | `pending_flag_only` |
| Z12 | `P.content_hash ≠ head_hash` ∧ `changed = 0` | `unknown` | `head_differs_without_pending` |

`changed` (0/1/2) und `bind_dirty` werden zusätzlich als eigenständige operative Information ausgegeben, nie aus dem
Sync-Zustand abgeleitet; kein sechster Zustand; `pending_flag_only` ist nie Discard-fähig.

**P-Vertrag:** P existiert ⇔ T ≠ ∅ ∧ alle t ∈ T in {`in_sync`, `content_equal`, `behind`} ∧ alle S_t identisch; P := S_t.
Ausgabe: Versuch, Lauf, `revision_basis`, `revision_no` (nur `head`), `content_hash`, `render_hash`, `file_hash`,
`soa_serial`, ältester `last_observed_at` der Ziele. Nur nachweislich wirksame Versuche (S_t) begründen P; Hash UND
Serial; mehrdeutig ⇒ kein P; kein Abfragefenster; nie gespeichert; nie aus Revisionsnummern. Ein späterer, für alle Ziele
nicht wirksamer Versuch ändert P nicht; ein möglicherweise wirksamer Versuch wirkt über T6, bis eine neuere Beobachtung
vorliegt.

**Verbindliche Vektoren (H3c2):** SZ-B1 (Lauf 60 verifiziert, Lauf 61 `failed` ⇒ P = Lauf 60, `pending_clean`) mit
SZ-B1b–h (Timeout, `rejected`, `stale_fence`, `abandoned`, Teilverteilung) und:

| Vektor | Ausgangslage | Erwartet |
|---|---|---|
| SZ-A1a | observe; Versuch X (Serial s, Hash hx) verifiziert; danach Versuch Y mit derselben Serial s und anderem Inhalt (nur über V1/V2-Verletzung erreichbar), `agent_check` `would_reject/serial_conflict`, `effect = applied`; Beobachtung `verified`, Serial s, Hash hy | Ziel `unknown` (`serial_decision_conflict`), nicht `in_sync` zu Y |
| SZ-A1b | wie a, danach Versuch Z mit `accept`, Serial z `newer` als s, verifiziert mit Hash und Serial von Z | `in_sync` zu Z (Konflikt aufgelöst) |
| SZ-A1c | wie b, Beobachtung zeigt weiter Serial s bzw. Hash hy | nicht aufgelöst; T16 bzw. T13: `unknown` oder `differs` |
| SZ-A1d | späterer Versuch mit Serial = s, Inhalt wie Y (`unchanged`) | nicht aufgelöst (KR2), `unknown` |
| SZ-A1e | enforce: Y mit `reject/serial_conflict`; spätere Beobachtung zeigt X, Lauf aktuell | kein T13c; `in_sync` zu X, sofern T6 erfüllt |
| SZ-A1f | Konfliktzeile mit `order_certain = 0` | T3: `unknown` (`reference_incomplete`) |
| SZ-A1g | ausgelieferter Versuch vor der AS5-Epoche | T13d: `unknown` (`pre_epoch_evidence`) |

Zusätzlich für H3c2: je Regel T1–T16, T13a–d und Z0–Z12 mindestens ein Vektor, insbesondere T13a vor T13 (Hash-Treffer
ohne Serial-Gleichheit, B2) und Z5 vor Z4 (leere Zielmenge ohne Versuch, B4).

### Entscheidungen D1–D3

- **D1:** Serial-`would_reject` ⇒ `unknown`/`serial_decision_conflict`, bis KR1–KR4 erfüllt sind (T13c, paarweise).
- **D2:** Angezeigt wird nur der gespeicherte Beobachtungszeitpunkt, gekennzeichnet nach E185; kein numerisches Alter und
  kein Schwellenhinweis, solange die Zeitbasis nicht belegt ist (`timeBasis.zoneVerified = false`). Die Konstante
  `HistoryTime::OBSERVATION_AGE_NOTICE_SECONDS` = 600 bleibt für eine spätere, belegte Zeitbasis bestehen. E185
  unverändert.
- **D3:** Filter „Publish-Ergebnis“ und angezeigte Ergebnisbezeichnung je Versuch verwenden für beide Rollen dieselbe
  Kategorie, gebildet nur aus dem gespeicherten `outcome` autorisierter Versuche in der Lesesicht, ohne Live-Sperrabfrage:
  `published` („veröffentlicht (operativ)“ – nie „synchron“), `partial` („teilweise“), `failed` („fehlgeschlagen“),
  `unknown` („Offen / Unbekannt“ = `outcome` NULL oder `abandoned`; Wert aus `HistoryQuery::PUBLISH_RESULTS`, H3b
  unverändert). Nur admin erhält zusätzlich den Laufstatus nach J5 (`running`, `unknown`, `finished`, `abandoned`, mit
  Live-Sperrprüfung) und `publish_runs.result` – eigene Felder, keine Filtergrundlage.

### Verbindliche Ergänzungen der H3c1-Freigabe (B1–B4)

- **B1 – AS5-Laufmarken und Epoche:** Der Faktenvertrag bildet fehlende Epoche, Versuche vor/an/nach der Epochengrenze,
  fehlende Laufmarke, AS5-fremden Lauf bzw. Rückfall (as2-`zone_sync` nach der Epoche ohne Laufmarke, Regel des
  `SerialReferenceReader`) und fehlende oder unvollständige Referenzdaten ab. Eine administrative Referenz ersetzt keinen
  fehlenden Synchronisationsnachweis. Serial-Auswahl und Ablöseregeln unverändert.
- **B2 – Priorität T13a vor T13:** Ein Hash-Treffer ohne Serial-Übereinstimmung wird nicht durch „K leer“ abgefangen; die
  Fakten (`hashMatches` neben `candidates`) stellt H3c1 bereit, Auswertung und Vektor folgen mit H3c2.
- **B3 – Historische Konfliktreferenzen:** Für KR2 stehen die neue Serial des konfliktbehafteten Versuchs (über den
  Journal-Bezug `attempt_id` × `server_id` mit übereinstimmender Zonen- und Lauf-ID, auch für frühere Zonen-IDs
  desselben normalisierten Namens) sowie dessen Datei- und ausgelieferte Serial intern bereit; fehlt der Bezug, ist er
  mehrdeutig oder widersprüchlich, ist die neue Serial `null` (keine Auflösung; Review PR #115, R3). Keine Offenlegung früherer Zonen-IDs, Versuche oder interner Fakten gegenüber zoneadmins.
- **B4 – Leere Zielmenge:** `unknown`/`no_targets` auch ohne jeden Versuch; Z5 vor Z4.

### H3c1 – umgesetzte Bausteine

| Baustein | Aufgabe |
|---|---|
| `PublishHistoryReadService` (neu, `web/inc/app/publish/`) | Quelle „Publish-Läufe“ (Rang 1) der gemeinsamen Ereignisliste; `getPublishRun`, `listAttemptsForRevision`; `PublicationHistorySource` (Veröffentlichungen einer Revision, Publish-Akteure und -Operationen für die Filteroptionen) |
| `ZoneSyncReadService` (neu, intern) | nur `getZoneSyncFacts(Actor, zoneId)`: alle Fakten in einer Lesesicht |
| `ZoneSyncFacts` (neu, intern) | unveränderliche Fakten und rein abgeleitete Faktenteile (Laufmerkmale, M_t, Konflikte, Referenzlücken, Treffer) – keine Zustandsableitung |
| `PublicationHistorySource` (neu, `web/inc/app/history/`) | interne Schnittstelle: die History-Lesepfade kennen das Journal nicht (R11) |
| `ServerVerificationStore::readForZone()`, `readHistoricForName()` | Beobachtungen der Zone bzw. (R2) früherer Zonen-IDs desselben normalisierten Namens als interne Namensfakten, feste Spalten, Berechtigung auf die aktuelle Zone in der Anweisung (E178; einziger Leser bleibt) |
| `SerialReferenceStore::syncRowsForZone()` | alle Referenzzeilen des normalisierten Namens (auch frühere Zonen-IDs, ungeordnete Zeilen ohne Werte, Verlust, offene intents, Admin), feste Spalten `SYNC_COLUMNS`, Berechtigung in der Anweisung (R4) |
| `PublishJournalReader::aliveRuns()`, `reactivationsForZone()` | gebündelte J5-Lebendigkeit (E181); Reaktivierungen der zugewiesenen Server (E70) mit Berechtigung |
| `ZoneSnapshotReader::readInSnapshot()` | aktueller Inhalt nicht sperrend in der Lesesicht, gleiche Spalten und `fromRows` wie `lockAndRead()` (Z3) |
| `ZoneHistoryReadService` | `getRevision` liefert `publications`; `listFilterOptions` ergänzt Publish-Operationen und -Akteure (über `PublicationHistorySource`, gleiche Lesesicht) |

**Publish History – Verträge:**
- Sichtbarkeit: admin über `ActorAccess::activeCondition()` (Rolle admin); zoneadmin nur Läufe mit mindestens einem
  sichtbaren Versuch (`ZoneAccess::readableZoneCondition()` auf `zone_id` des Versuchs, zusätzlich „Zone nicht
  gelöscht“). Ausgegeben werden nur sichtbare Versuche; Zähler (`counts` je D3-Kategorie) nur über sie.
- Kombinierte Filter: Zone, Ergebnis (D3) und Zielserver gelten für denselben sichtbaren Versuch (und dessen Zielzeile);
  ein Lauf trifft nur, wenn ein einzelner Versuch alle Kriterien erfüllt. **R5 (E184):** Nur für admin (aktive
  DB-Rolle admin in derselben Anweisung) trifft beim reinen Zonenfilter – ohne Ergebnis- und Zielserverfilter –
  zusätzlich ein Zonen-Lauf **ohne registrierten Versuch** über `requested_zone_id` (z. B. vor J2 gescheitert). Läufe mit
  Versuchen treffen ausschließlich über ihre Versuche; Ergebnis- und Serverfilter bleiben an registrierte, autorisierte
  Versuche gebunden; zoneadmins erhalten keine zusätzliche Sichtbarkeit. Ein solcher Lauf erscheint mit `zones = []`,
  allen `counts` = 0 und ohne Ergebniskategorie; es werden keine Versuche, Revisionsbezüge oder Ziele erzeugt. Weitere
  Filter: Zeitraum (`started_at`),
  Operation, Kanal, Akteur, Kategorie (`all`/`publish`). Nachfolger nach `successorCondition(1, pr.started_at, pr.id)`.
- Operation (nicht gespeichert, abgeleitet): `kind = all` ⇒ `publish.all`; `kind = zone` mit DynDNS-Akteur ⇒
  `publish.dyndns`; sonst `publish.zone`. Die Verknüpfung DynDNS-Änderung ↔ Lauf ist die Korrelation (nur admin).
- Laufzeile zoneadmin: `type`, `ref`, `occurredAt`, `operation`, `channel`, `categories`, `actor`, `zones`
  [{`zoneId`, `zoneName`, `revisionNo`, `result`}], `counts`. admin zusätzlich `runId`, `correlationId`, `status` (J5),
  `result`, `fullRebuild`, `requestedZoneId` (R5; `null` bei Publish All), `cleanup`; in `zones` zusätzlich `attemptId`, `revisionBasis`, `zoneDeleted`, `targetCount`.
  Akteur: aktueller Benutzername mit `labelSource = current` (Publish-Läufe speichern keinen Namen, E179), DynDNS nur
  Konto-ID, Benutzer-ID nur admin.
- Detail (`getPublishRun`): zoneadmin je sichtbarem Versuch Ziele mit `serverId`, `serverName` (historisch), `state`
  (`running|delivered|failed|rejected|unknown`) und öffentlichem `reason` – keine Fehlertexte, HTTP-Status, Agent- oder
  Fencing-Felder. admin vollständig: Kanäle (gespeichert und wirksam nach J5), `*_error_detail`, HTTP-Status,
  Agent-Felder, Fencing-Codes, Verifikationswerte, L2 nach E169 (`confirmed|legacy|not_confirmed`, nur Anzeige),
  Cleanup, Wasserstand, angefragte Zone.
- Revisionen: `getRevision` liefert `publications` (Versuche mit `revision_basis = head` dieser Revision) mit versiegelter
  Laufreferenz; admin zusätzlich Lauf- und Versuchs-ID.

**Faktenleser – Verträge:** Eine Lesesicht, feste Lesereihenfolge (Phasen `zone`, `content`, `assignments`, `attempts`,
`targets`, `verification`, `serial_refs`, `name_journal`, `cleanup`, `runs`, `reactivations`, `system`). Jede
zonenbezogene Anweisung verbindet `zones z` mit der Bedingung aus `ZoneAccess::readableZoneCondition()` auf `z.id`;
ausgenommen sind nur installationsweite AS5-Marken (`epoch()`, `runMarkers()`) und die Lebendigkeit bereits berechtigt
gelesener Läufe. Gelöschte Zone: nur admin erhält „gelöscht“ (Z0), sonst `null`. Inhalt: Zone, Head, `changed`,
`bind_dirty`, aktueller `zs1`-Hash, Ziele und deaktivierte Zuweisungen, alle Versuche und Zielzeilen der `zone_id`,
Beobachtungen mit `mirrorRefId` (M_t), Referenzzeilen (frühere Zonen-IDs mit `sameZone = false`), Epoche und
Laufmarken, Journal-Zielzeilen des normalisierten Namens, Läufe mit Status, Wasserstand, J5, AS5-Laufmarke und
Epochenlage (`before|at|after|none`), Konflikte mit `newSerial`/`newSerialKnown` (B3), Referenzlücken
(`fallback_run`, `open_intent`, `loss`, `uncertain_order`, `unmirrored_observation`; B1, ohne Admin-Aufhebung) und
`adminRefIds` getrennt, Treffer je Server (`hashMatches`, `candidates`; B2), Reaktivierungen, Cleanup-Ergebnisse ab dem
kleinsten Beobachtungsschlüssel der zugewiesenen Server (T7). Nicht aus Adaptern aufrufbar (statisch geprüft).
**Grenzen:** Die Lebendigkeit ist der Live-Sperrzustand zum Lesezeitpunkt (ein nach Beginn der Lesesicht beendeter Lauf
gilt als nicht lebendig, konservativ `unknown`); die Ableitung ist eine Lese-Sicht, H4 prüft unter Sperren erneut.

**Nachbesserungen aus dem Review von PR #115 (R1–R6):**
- **R1 – Verbindungsidentität (E180):** `PublishHistoryReadService` weist im Konstruktor eine Lesesicht oder einen
  `PublishJournalReader` einer anderen Verbindung ab (`InvalidArgumentException`); ebenso `ZoneHistoryReadService` für
  Lesesicht und `PublicationHistorySource` (Revisionspfad). `ZoneSyncReadService` prüft seine Lesesicht bereits; Quellen
  der Ereignisliste prüfen zur Laufzeit `assertActiveOn()`.
- **R2 – Historische Beobachtungen:** `ServerVerificationStore::readHistoricForName()` liefert Beobachtungen früherer
  Zonen-IDs desselben normalisierten Namens (nie der aktuellen Zone), Berechtigung auf die aktuelle Zone in derselben
  Anweisung. Sie stehen nur als interne Namensfakten in `nameVerification` (mit `mirrorRefId`) und begründen, wenn sie
  nach der Epoche nicht gespiegelt sind, die Lücke `unmirrored_observation` mit `zoneId`/`sameZone = false` – analog zur
  Referenzlückenregel des `SerialReferenceReader` (`rowsForName()`). Sie sind nie aktuelle Beobachtung O_t und gehen
  nicht in `matches` ein. Serial-Auswahl und Ablöseregeln unverändert.
- **R3 – Journal-Bezug:** `newSerialKnown` nur, wenn genau eine Zielzeile zu `attempt_id` × `server_id` des
  normalisierten Namens existiert und ihre Zonen-ID und Lauf-ID mit der Referenz übereinstimmen; sonst `newSerial = null`
  mit `journalRef` = `missing` | `ambiguous` | `contradicting`. Keine Konfliktauflösung (H3c2).
- **R4 – Laufmarken ohne Epoche:** `runMarkers` enthält alle AS5-Laufmarken unabhängig von der Epoche; eine fehlende
  Epoche wird nicht mit fehlenden Laufmarken gleichgesetzt (`as5Marker` bleibt, Lage `none`).
- **R5 – Admin-Zonenfilter ohne Versuch:** freigegeben am 07.12.2026 und umgesetzt (Vertrag oben unter „Kombinierte
  Filter“, E184). Begründung: Administratoren müssen auch zonenbezogene Publish-Läufe finden, die vor der Registrierung
  eines Versuchs gescheitert sind. D3, E180, E183 und E186 unverändert.
- **R6 – Beobachtung in `INNODB_TRX`:** Ursache bestimmt. Die Informationstabellen `INNODB_TRX`, `INNODB_LOCKS` und
  `INNODB_LOCK_WAITS` werden aus einem gemeinsamen Zwischenspeicher gelesen, der nur aufgefrischt wird, wenn er älter als
  0,1 s ist. Fragt eine andere Verbindung eine dieser Tabellen ab, während eine Read-only-Lesesicht offen ist, enthält der
  Speicher deren Eintrag (`trx_id 0`, read-only, ohne Sperren); Abfragen innerhalb von 0,1 s danach – auch nach dem
  `COMMIT` – zeigen ihn weiter an, bei ununterbrochener Folge solcher Abfragen dauerhaft. Gemessen über eine getrennte
  Verbindung: keine offene Transaktion (`@@in_transaction` = 0), keine Sperren, keine gehaltene Read View (History List
  Length fällt auf 0). Kein Fehler der Anwendung; als Messeffekt der Informationstabellen reproduziert (Test SC06,
  anwendungsunabhängig). SC01/SC05 prüfen wieder streng über `INNODB_TRX` (selbst und fremd), mit mehr als 0,1 s Abstand.


**Tests (H3c1):** `tests/history/h3c1_test.php` unter RR und RC mit Daten aus dem echten `PublishService` und dem
Ersatz-Agenten (legacy/observe): PA Berechtigung und Informationsabfluss (PA13–PA19: R5 Läufe ohne Versuch; Liste, Detail, Revisionen, Filteroptionen,
kombinierte Filter, DynDNS, Fehlertexte, gelöschte Zone, Entzug, Referenzen, D3), PE gemeinsame Ereignisliste
(Seitengrößen, Ties beider Ränge mit überlappenden IDs, Kategorien, laufender Lauf nach J5), SF Fakten (Berechtigung der
Lesemethoden, Drift, M_t, ungeordnete Beobachtung ohne Werte, Verlust trotz Admin-Referenz, Cleanup, Reaktivierung,
B1 Epoche/Laufmarken/Rückfall, B2 Treffer, B3 historische Konfliktreferenzen; Review: SF08e Laufmarken ohne Epoche,
SF09d widersprüchliche Journal-Bezüge, SF09e/SF09f historische nicht gespiegelte Beobachtung), SC Lesekonsistenz
(nebenläufiger Publish während der Lesesicht ohne Lock-Wait, Liste und Detail, Lesesicht-Vertrag; Review: SC04f–SC04j
Verbindungsidentität, SC06 Zwischenspeicher der Informationstabellen); `h3c1_static_test.php` (SS01–SS11) und
`h3c1_mutation_test.sh` (MC01–MC37; MC33–MC37 zu R5).

## 5p. H3c2 – Vertragspräzisierung, Testvektoren und Umsetzung

**Status (07.12.2026):** Phase A des Auftrags H3c2 (Synchronisationsevaluator und rollenbezogene Zustandsprojektion).
Dieser Abschnitt präzisiert die in Abschnitt 5o bestätigten Matrizen zu einem prüfbaren Vertrag und bindet ihn an die
normative Vektordatei [`tests/sync_state_vectors.json`](../tests/sync_state_vectors.json). Phase B (Umsetzung von
`ZoneSyncEvaluator`, `SyncViewPolicy`, `getZoneSync()`, `listZoneSyncOverview()` und der Lesererweiterungen) ist am Ende
dieses Abschnitts beschrieben. Das unabhängige Review von PR #116 (Stand `4d40a59`) hat die Architektur
bestätigt; die Nachbesserungen A1–A6 sind unten eingearbeitet (Abschnitt „Nachbesserung nach dem Review“). Mit dem
zweiten Review sind M1–M16 und A1–A6 bestätigt und Phase B ist nach den abschließenden Präzisierungen B1/B2 (unten)
freigegeben. Abschnitt 5o,
AS5-Serial-Auswahl, Ablöseregeln, Agent-Regeln, Fencing, E85, Schema und Schreibpfade bleiben unverändert.

### Vektordatei (Vertrag `sync-state-v1`)

| Merkmal | Wert |
|---|---|
| Datei | `tests/sync_state_vectors.json` (UTF-8, LF, deterministisch erzeugt) |
| SHA-256 | `6ebf9dd0dc59da7aad509aa9ac67e1640c07fe048b30c3df64eaf138fd75c17d` (**eingefroren** mit der Freigabe von Phase B; ab diesem Stand unveränderlich) |
| Umfang | 134 Vektoren, davon 12 mit vollständiger Rollenprojektion (admin, zoneadmin) |
| Fakten | Form von `ZoneSyncFacts::toArray()` (H3c1, Stand `6632e96`); die abgeleiteten Teile wurden mit `ZoneSyncFacts::derive()` desselben Stands berechnet (Blob SHA-256 `c3edb8e1…a716a10fa`, PHP 8.5.4 auf ns1, nur Temp-Verzeichnis) |
| Erwartungen | handgeschrieben: Regel (erster Treffer), Zustand, interner und öffentlicher Grund, S_t, P, Rückstände, Hinweise |
| Kataloge | `ruleOrder`, `ruleCatalog` (zulässige Zustände und interne Gründe je Regel), öffentliche Gründe, Rückstandsarten, Hinweise |
| Erzeugung | Review-Hilfe [`tests/history/sync_vectors/`](../tests/history/sync_vectors/README.md) (kein Test, kein Orakel; reproduziert die Datei byte-gleich) |

Die Prüfsumme gilt für die Bytes im Repository (`git show <commit>:tests/sync_state_vectors.json | sha256sum`). Phase B
prüft sie in `tests/history/run.sh` und in der statischen Prüfung; eine geänderte Datei ist ein Befund, keine Anpassung.
Nicht durch Vektoren abgedeckt, sondern Phase-B-Tests vorbehalten: Validierung gegen `ruleCatalog` und unbekannte
interne Gründe (M14), Determinismus und Unveränderlichkeit der Eingabe, Berechtigung, Entzug, Lesesicht und Bündelung.

### Begriffe (präzisiert)

Ergänzend zu Abschnitt 5o „Begriffe“; t ist ein aktuelles Ziel (Server-ID), z die aktuelle Zone, n ihr normalisierter
Name. „Referenzzeile“ meint eine Zeile von `serialRefs`, ihre Ordnung ist die fortlaufende ID (nur anhängend, E148).

- **Wirksamer Kanalzustand (J5):** gespeichert `sending` ⇒ `sending`, wenn der Lauf lebendig ist, sonst `unknown`;
  sonst der gespeicherte Wert. **Möglicherweise wirksam:** `ok`, `unknown`, `abandoned`, `sending`.
- **Relevanter Versuch für t:** Versuch von z, der t registriert hat, mit `zone_sync` **oder** `conf_sync` möglicherweise
  wirksam oder `rejected` mit Code (`zone_error_code` bzw. `conf_error_code`) aus
  `stale_fence|stale_serial|serial_conflict|serial_undefined`. R_t = höchste Lauf-ID der relevanten Versuche.
- **A_eff(t)** = höchste Versuchs-ID unter den registrierten Versuchen mit **`zone_sync`** möglicherweise wirksam; T13b
  prüft S_t ebenfalls über `zone_sync` (M2).
- **O_t** = Zeile des Verification Store für (z, t) (`last_*`); `verified_*` nie. **M_t** = `mirrorRefId` von O_t, die
  Referenzzeile M_t hat den Zeitpunkt `recordedAt(M_t)`. `last_run_id` = `lastRunId` (fehlend ⇒ 0) ist der
  **Ordnungsschlüssel der Beobachtung**: bei `conf_sync` der Publish-Lauf des Versuchs, bei `cleanup` der Lauf des
  Cleanups, bei `zone_verify` der installationsweite Monitoring-Wasserstand W (höchste Lauf-ID; der Lauf betrifft die Zone
  nicht notwendig).
- **K, S_t** unverändert (`matches[t].candidates`, S_t = höchste ID). K ist mehrdeutig, wenn die Kandidaten sich in
  `content_hash`, `revision_basis` oder `revision_no` unterscheiden; gleichartige Kandidaten sind nicht mehrdeutig (M7).
- **Lückenmenge G(t):** alle `referenceGaps` mit `serverId = t` (alle Zonen-IDs von n), **ohne** die Lücke
  `unmirrored_observation` der aktuellen Zone – das ist O_t selbst und wird von T8 bzw. T13e bewertet.
- **Lückenart (M4):** *Beobachtungsbezug* haben `unmirrored_observation` (frühere Zonen-IDs), `loss` mit Grund
  `monitoring_not_stored`, `observation_not_stored`, `uncertain_not_stored` oder `unmirrored_observation` sowie
  `uncertain_order` aus den Quellen `monitoring`, `conf_sync`, `cleanup`. Alle übrigen haben *Schreibbezug*
  (`fallback_run`, `open_intent`, `loss` mit `serial_check_invalid`, `report_not_stored` oder unbekanntem Grund,
  `uncertain_order` aus `agent_check`/`no_report`). Grund und Quelle stammen aus der Referenzzeile `refId`. Die Gründe
  `observation_not_stored` und `uncertain_not_stored` schreibt ausschließlich `ServerVerificationStore` beim Speichern einer
  **Beobachtung** (`conf_sync`, `cleanup`, `zone_verify`); die zugehörige Schreibwirkung (`conf_sync`, Cleanup) steht
  unabhängig davon im Journal und wirkt über T6/T7. Die Marke trägt aber nicht die Methode: mit Versuchs-ID stammt sie aus
  `conf_sync`, ohne Versuchs-ID aus dem Monitoring **oder** einem Cleanup (nicht unterscheidbar). Nur `monitoring_not_stored`
  und `uncertain_order` mit Quelle `monitoring` sind eindeutig dem Monitoring-Zyklus zuzuordnen (A4).
- **Lage vor O_t (nachweislich; A1, A4):** nur mit M_t; alle vorhandenen Ordnungsmerkmale müssen übereinstimmen,
  widersprüchliche oder fehlende Merkmale gelten als „nicht nachweislich vor O_t“ (Fall 1/3).
  - `fallback_run`: `runKey < last_run_id` oder (`runKey = last_run_id` und `last_method = zone_verify`; das Monitoring
    bestimmt W unter dem Publish-Lock erst nach Ende aller Läufe ≤ W).
  - zeilenbezogene Lücken (`open_intent`, `loss`, `uncertain_order`): `refId < M_t` **und** `at ≤ recordedAt(M_t)` **und**
    entweder `runKey < last_run_id` oder (A4) `runKey = last_run_id`, `last_method = zone_verify` und die Lücke stammt
    nachweislich aus dem Monitoring (`uncertain_order` mit Quelle `monitoring` oder `loss` mit `monitoring_not_stored`).
    Begründung A4: `MonitoringService::run()` hält den Advisory-Lock `dnsmanager_monitoring` über Messung und Speicherung
    eines Zyklus; Zyklen sind damit serialisiert, je Paar entsteht höchstens eine Zeile je Zyklus, und die
    Referenz-ID ordnet die Zyklen. Für alle anderen Lücken bleibt es bei gleichem Schlüssel bei T3 (dokumentierte
    Einschränkung: bis zu einer Beobachtung mit höherem Schlüssel, d. h. praktisch bis nach dem nächsten Lauf).
  - historische `unmirrored_observation` (A1): `runKey` vorhanden **und** `runKey < last_run_id` **und** gespeicherter
    Beobachtungszeitpunkt `< last_observed_at` von O_t. Die Wanduhrzeit allein belegt keine Ordnung (E185); sie dient nur
    als zweites, widerspruchsfreies Merkmal.
- **Gebundener Abschluss eines Versuchs B für t (A3):** genau eine `intent`-Zeile und genau eine `agent_check`-Zeile mit
  `attemptId = B`, `serverId = t`, `zoneId = z`, `runKey` = Lauf von B; beide `orderCertain = 1`; `agent_check` mit
  `decision = accept`, `code = null`; `refId(intent) < refId(agent_check) < M_t` und `recordedAt(agent_check) ≤
  recordedAt(M_t)`; keine `no_report`-Zeile und keine Verlustmarke mit Schreibbezug oder unbekanntem Grund für (B, t).
  Reine Beobachtungsverluste zum Versuch (`observation_not_stored`, `uncertain_not_stored`, `monitoring_not_stored`,
  `unmirrored_observation`) entwerten den Abschluss nicht; sie wirken nur als Lücke über T3/T13e (Präzisierung B2). Grundlage: AS5 schreibt vor jedem `zone_sync` ein
  `intent` (E150) und je (Versuch, Server, Quelle) höchstens eine Zeile (`uq_zsr_report`); eine fehlende intent-Zeile,
  ein fremder Lauf-/Zonenbezug, eine Mehrfach- oder Widerspruchsreferenz (Abschluss und Verlust) oder ein Abschluss nach
  M_t ist kein Nachweis.
- **Neuheitsnachweis N(B, t) (A2):** aus den Rohwerten des gebundenen `agent_check` und `B.soa_serial` (der Bericht
  enthält keine `cmp_*`-Werte, sie werden mit `SerialNumber::compare()` nachgebildet): Datei `valid` ⇒
  `compare(B.soa_serial, file_serial) = newer`; Datei `missing` ⇒ nachgewiesene Abwesenheit (erfüllt); `invalid` oder
  `unreadable` ⇒ nicht bestimmbar (nicht erfüllt). Auslieferung `served` ⇒ `compare(B.soa_serial, served_serial) =
  newer`; `not_auth` ⇒ nachgewiesene Abwesenheit (erfüllt); `unknown` ⇒ nicht erfüllt. Ein idempotenter `accept`
  (`agent/inc/dns_state.php`: gleiche Serial und identische Bytes gegenüber jeder vorhandenen Referenz) erfüllt N nicht.

### Zielmatrix (präzisiert, erster Treffer)

Reihenfolge T1, T2, T3, T4, T5, T6, T7, T8, T9, T10, T11, T12, T13a, T13, T13b, T13c, T13d, **T13e**, T14, T15, T16.
Zustände, Gründe und öffentliche Gründe wie in 5o; neu ist nur die Regel T13e ohne neuen Grund und ohne neuen
öffentlichen Wert (M13). Zulässige Kombinationen: `ruleCatalog` der Vektordatei.

| # | Präzisierung |
|---|---|
| T1 | Ein Lauf mit Status `running` (Lesestand) enthält einen Versuch von z, der t registriert hat. Grund `publish_in_progress`, wenn einer dieser Läufe lebendig ist (J5), sonst `publish_interrupted`. |
| T2 | Kein Versuch von z hat t registriert. |
| T3 | Mit M_t: eine Lücke aus G(t) liegt nicht nachweislich vor O_t. Ohne M_t: eine Lücke aus G(t) hat keinen Laufschlüssel oder `runKey ≥` Lauf von A_reg(t). Eine administrative Referenz hebt nichts auf. |
| T4 | Reaktivierung (Änderungsmengen-ID) > Bezugswasserstand W: mit O_t und bekanntem Lauf `last_run_id` dessen `history_watermark`, ohne O_t der von R_t; ohne Bezug W = 0 (jede Reaktivierung). |
| T5 | Kein O_t. Grund `legacy_only`, wenn ein registrierter Versuch für t `zone_sync = ok` mit Protokoll `legacy` oder ohne Protokollangabe hat, sonst `no_observation` (M6). |
| T6 | `last_run_id < R_t`. Grund `stale_rejection`, wenn kein relevanter Versuch mit Lauf > `last_run_id` einen möglicherweise wirksamen Kanal hat (nur Ablehnungen), sonst `observation_outdated`. |
| T7 | Cleanup-Ergebnis für t mit Status `partial`, `unknown`, `abandoned` oder `sending` in nicht lebendigem Lauf, im Lauf R > `last_run_id` oder (R = `last_run_id` und `last_method = conf_sync`). |
| T8 | M_t fehlt, Epoche vorhanden, `last_observed_at` nach `epoch.recordedAt` (Vergleich der gespeicherten Wanduhrzeit wie H3c1). Ein widersprüchlicher Zeitpunkt (vor der Epoche) umgeht T8, aber nicht T13e (d). |
| T9–T12 | nach `last_state` wie 5o; T9 intern `observation_unknown:<last_reason>`. |
| T13a | `hashMatches` nicht leer und K leer ⇒ `contradicting_evidence`; K mehrdeutig ⇒ `ambiguous_file_match` (B2, vor T13). |
| T13 | K leer (und kein Hash-Treffer). |
| T13b | `zone_sync` von S_t für t nicht möglicherweise wirksam. |
| T13c | Ein Konflikt des Paars (n, t) mit `decision = would_reject` (alle Zonen-IDs, geordnet oder nicht) ist nicht nach KR aufgelöst (unten). `reject` zählt nicht. |
| T13d | Keine Epoche (M1) oder Lauf von S_t mit Lage `before`. |
| **T13e** | B1-Nachweisvollständigkeit (M4, M5; A2, A3): (a) Lauf von S_t mit Lage `at` oder `after` ohne AS5-Laufmarke; (b) kein M_t; (c) kein gebundener Abschluss von S_t für t; (d) eine Lücke mit Schreibbezug aus G(t), für die nicht gilt: `runKey` vorhanden, `runKey <` Lauf von S_t, N(S_t, t) **und** – bei Lücken mit Referenzzeile – `refId(Lücke) < refId(agent_check von S_t)` mit `at ≤ recordedAt(agent_check)` (Präzisierung B1; `fallback_run` ohne Referenzzeile unverändert). Lücken mit Beobachtungsbezug vor O_t gelten durch M_t als überwunden. |
| T14–T16 | wie 5o; „älter“ über die Versuchs-ID (S_t ≤ A_eff folgt aus T13b). |

**Drei Fälle des idempotenten `accept` (A2):** (1) Regulärer vollständiger Nachweis eines idempotenten Versuchs ohne
ungelöste schreibbezogene Lücke ⇒ positiv (Vektor T13a3); idempotente Versuche werden nicht entwertet. (2) Überwindung
einer früheren schreibbezogenen Lücke durch einen neuen vollständigen Versuch mit N ⇒ positiv (B1-loss-overcome,
B1-absent-overcome). (3) Idempotenter `accept` oder nicht bestimmbarer vorgefundener Wert nach einer schreibbezogenen
Lücke ⇒ T13e (B1-idempotent-gap, B1-undeterminable-file).

**Konfliktauflösung (KR, präzisiert; M11, A3):** Ein Konflikt c ist aufgelöst, wenn für B = S_t gilt: KR1 Lauf von B >
`c.runKey`, gebundener Abschluss von B für t mit N(B, t) und `refId(c) < refId(agent_check von B)` (ein später
gespeicherter Konflikt ist gegenüber dem accept nicht eingeordnet); KR2 `c.newSerialKnown` und `SerialNumber::compare(
B.soaSerial, x) = newer` für die neue Serial des Konflikts, die Datei-Serial bei `file_state = valid` und die ausgelieferte
Serial bei `served_state = served`; `missing` bzw. `not_auth` sind bekannte fehlende Werte (kein Vergleich),
`invalid`/`unreadable` bzw. `unknown` sind nicht bestimmbar ⇒ keine Auflösung; KR3 ist mit B = S_t erfüllt; KR4 ergibt
sich aus der Regelreihenfolge. Die Auflösung gilt nur relativ zum aktuellen S_t. Keine numerischen Vergleiche.

**B1 – Einordnung der vier Fälle des Auftrags:** (1) Lücke nach dem maßgeblichen Beobachtungsnachweis ⇒ T3;
(3) zeitlich nicht eindeutig einordenbare Lücke ⇒ T3; (2) ältere Lücke: mit Beobachtungsbezug durch M_t überwunden, mit
Schreibbezug nur, wenn sie vor dem Lauf von S_t liegt, S_t gebunden abgeschlossen ist und N(S_t, t) gilt, sonst T13e;
(4) fehlende Voraussetzungen von S_t ⇒ T13d (vor der Epoche, ohne Epoche) bzw. T13e (Laufmarke, M_t, gebundener
Abschluss). Begründung für (2): Liegt eine schreibbezogene Lücke vor dem Lauf von S_t, hat der Agent S_t gegen die
tatsächlich vorgefundene Datei und Auslieferung geprüft; N belegt, dass S_t nach RFC 1982 neuer war als jeder vorhandene
Stand (oder kein Stand vorhanden war), und die geordnete Beobachtung zeigt Hash und Serial von S_t – damit gilt A1 wieder
(unter A6). Ein `accept` allein genügt nicht (A2). Eine spätere Laufmarke, eine höhere Lauf-ID oder eine administrative
Referenz allein heben keine Lücke auf (T3b, KR-admin, B1-fallback-own).

### Zonenmatrix und P (präzisiert)

Reihenfolge Z0, Z1, Z2, Z3, Z5, Z4, Z6–Z12 (B4). Z1: Grund `publish_in_progress`, wenn ein lebendiger Lauf `running`
einen Versuch von z enthält, sonst `publish_interrupted` (auch bei `changed = 2` ohne laufenden Lauf, M6). Z3: ein
fehlender aktueller Hash gilt als abweichend. Z6: Grund (intern und öffentlich) des ersten Ziels in Server-ID-Reihenfolge
mit `unknown` oder `never_confirmed` (M6). Z7: `targets_diverge`, wenn ein Ziel `differs` ist, sonst `serial_divergent`.

**P (M16 entschieden: P-Vertrag aus 5o maßgeblich):** P existiert, wenn T ≠ ∅, alle Ziele in `in_sync`,
`content_equal` oder `behind` (relativ zu A_eff) und alle S_t identisch sind; P := S_t. Damit ist bei P = Head und
`changed = 0` auch mit `content_equal`- oder `behind`-Zielen Z9 `synced` möglich (Vektor T15-synced). Verschiedene S_t
ergeben nie einen gemeinsamen P und bleiben `partial` (`serial_divergent`), auch bei gleichem `render_hash` (Z7c,
SZ-B1f). P wird unabhängig von der Zonenregel bestimmt und ausgegeben (M9); P allein ist keine Discard-Freigabe (H4 prüft
unter Sperren erneut). `observedAt` ist der kleinste `last_observed_at` der Ziele (Zeichenkettenvergleich der
normalisierten Wanduhrzeit, keine Umrechnung). P bleibt intern und flüchtig (keine Spalte, kein Zeitfenster).

**Rückstände (M8, A5):** je Server ∉ T mit O (aktuelle Zone): `absent` ⇒ kein Rückstand; zugewiesen und deaktiviert ⇒
`residue_inactive_server`; `unknown` ⇒ `residue_unknown`; sonst `residue`. Ein zugewiesener deaktivierter Server **ohne**
O, den ein Versuch von z registriert hat, ist `residue_inactive_unobserved` („möglicher Rückstand, nicht beobachtet“ –
kein Nachweis, dass die Zone dort vorhanden ist). Ordnung nach Server-ID; keine Zustandswirkung. **Hinweise:**
`fence_would_reject` für t, wenn bei T14–T16 die Zielzeile von S_t `zone_fence_decision = would_reject` hat (L2, nur admin).

### Interner Ergebnisvertrag (`ZoneSyncEvaluator`)

Reine statische Auswertung `evaluate(ZoneSyncFacts): ZoneSyncResult` (unveränderliche Werteobjekte, keine I/O, keine
Zeit, keine Sitzung). `ZoneSyncResult`: `zoneId`, `deleted`, `rule` (`Z0`–`Z12`), `state`, `reason` (intern),
`targets` (Liste nach Server-ID: `serverId`, `rule`, `state`, `reason` (intern), `evidenceAttemptId` (= S_t bei
T13b–T16), `registeredAttemptId` (A_reg), `effectiveAttemptId` (A_eff), `relevantRunId` (R_t), `observationOrderKey`
(`last_run_id`) mit `observationOrderBasis`, `hints`), `p` (null oder P-Vertrag), `residues`, `changed`, `bindDirty`,
`readAt`. Kein `toArray()`/`jsonSerialize()`; einziger Abnehmer ist `SyncViewPolicy`.

### Öffentlicher Feld- und Wertevertrag (`SyncViewPolicy`, M10, A5)

Explizite Feldlisten, keine generische Serialisierung. Gründe nur über die Kataloge der Vektordatei
(`publicTargetReasons`, Präfix `observation_unknown:` ⇒ `verification_failed`, `publicZoneReasons`).
**Fail-closed (M14, A5):** Die Projektion prüft jedes Ziel- und Zonenergebnis gegen `ruleCatalog` (Regel bekannt, Zustand
und interner Grund zulässig, S_t genau bei T13b–T16). Ein unbekannter interner Grund oder eine unzulässige Kombination
macht das betroffene Ziel zu `unknown`/`verification_pending`; die Zone wird dann `unknown`/`verification_pending` ohne
`published` projiziert – nie ein positiver Zustand.

| Feld | zoneadmin | admin zusätzlich |
|---|---|---|
| Zone | `zoneId`, `zoneName`, `deleted` (false), `state`, `reason` (öffentlich), `changed`, `bindDirty`, `readAt`, `timeBasis` (E185) | `rule`, `reasonInternal` |
| `published` (P oder null) | `revisionNo` (nur `head`), `contentHash`, `soaSerial`, `observedAt`, `runRef` (versiegelter Laufverweis, E186, feste Länge) | `attemptId`, `runId`, `revisionBasis`, `renderHash`, `fileHash` |
| `targets[]` | `serverId`, `serverName` (aktuell), `nameSource` = `current`, `state`, `reason` (öffentlich), `observedAt` (gespeichert, D2, kein Alter) | `rule`, `reasonInternal` (einschließlich `last_reason`), `evidenceAttemptId`, `lastState`, `lastMethod`, `observationOrderKey`, `observationOrderBasis` (`publish_run` bei `conf_sync`, `cleanup_run` bei `cleanup`, `monitoring_watermark` bei `zone_verify`), `fenceWouldReject` |
| `residues[]` | `serverId`, `serverName`, `nameSource` (`observation` = Name der Beobachtung, E179; `current` = aktueller Name aus der Zuweisung, wenn keine Beobachtung besteht), `kind` | – |
| gelöscht (Z0) | `null` | `zoneId`, `zoneName`, `deleted` = true, `deletedAt`, `state` = `reason` = `deleted`, `readAt`, `timeBasis` |

`observationOrderKey` ist **kein** der Zone zugeordneter Publish-Lauf, wenn die Basis `monitoring_watermark` ist (W
kann auf einen Lauf ohne Bezug zur Zone verweisen). Nicht ausgegeben (beide Rollen): Faktenstrukturen, Referenz- und
Konfliktzeilen, Lückenlisten, frühere Zonen-IDs, Versuchs- und Lauf-IDs anderer Zonen, Agent-Rohwerte, Fehlertexte,
Zähler über verdeckte Daten. zoneadmin erhält keine globalen IDs (Lauf, Versuch, Referenz, Wasserstand) und keine
internen Gründe. Andere Rollen und deaktivierte Konten erhalten `null`; nicht vorhanden und nicht berechtigt ergeben
identisch `null`.

**Rückgabeverträge (Review PR #116, R1):**

| Fall | `getZoneSync(actor, zoneId)` | `listZoneSyncOverview(actor)` |
|---|---|---|
| aktives Konto, zugelassene und in der Datenbank übereinstimmende Rolle | Projektion der Zone; `null`, wenn die Zone nicht vorhanden oder nicht berechtigt ist; gelöschte Zone nur admin (Z0) | reguläre Übersicht `{readAt, timeBasis, items}`, ggf. `items = []` (z. B. zoneadmin ohne Zuweisung) |
| deaktiviertes Konto | `null` | `null` |
| nicht vorhandenes Konto | `null` | `null` |
| abweichende Datenbankrolle (behauptet admin, in der DB zoneadmin bzw. umgekehrt) | `null` | `null` |
| nicht zugelassene Rolle (weder admin noch zoneadmin) | `null` | `null` |

Die Übersicht prüft das aktive Konto mit übereinstimmender Rolle über `ActorAccess::activeCondition()` als eigene
Anweisung in derselben Lesesicht; die Berechtigungsbedingung jeder Datenabfrage (`ZoneAccess::readableZoneCondition()`)
bleibt unverändert bestehen. Der Einzelpfad erhält dasselbe Ergebnis über die Bedingungen der Datenabfragen selbst
(`readableZoneCondition()` prüft Rolle und Aktivität in der Anweisung; gelöschte Zone über `activeCondition()`).

### `getZoneSync()` und `listZoneSyncOverview()` – technisches Konzept (M12)

- **Ort:** `ZoneSyncReadService` (Core, `web/inc/app/publish/`): `getZoneSync(Actor, zoneId): ?array` und
  `listZoneSyncOverview(Actor): array{readAt, timeBasis, items}`; beide: autorisierter Faktenleser → `ZoneSyncEvaluator`
  → `SyncViewPolicy` in **einer** Lesesicht (E180). Der versiegelte Laufverweis nutzt den Sitzungsschlüssel wie H3c1.
- **Bündelung:** Ein gemeinsamer Faktenleser `readFacts(Actor, ?zoneIds)` liest jede Phase (zone, content, assignments,
  attempts, targets, verification, serial_refs, name_journal, cleanup, runs, reactivations, system) mit **einer**
  Anweisung für alle autorisierten Zonen (`FROM zones z … WHERE <readableZoneCondition auf z.id>` statt `z.id = ?`) und
  ordnet die Zeilen in PHP den Zonen zu; `getZoneSyncFacts()` und `getZoneSync()` verwenden denselben Pfad mit genau einer
  Zone. Erforderliche lesende Erweiterungen mit Berechtigung in der Anweisung und festen Spalten:
  `ServerVerificationStore::readForZones()`/`readHistoricForNames()`, `SerialReferenceStore::syncRowsForZones()`,
  `PublishJournalReader::reactivationsForZones()`, `ZoneSnapshotReader::readManyInSnapshot()`. `ZoneSyncFacts::derive()`,
  M_t-, Lücken-, Konflikt- und Trefferregeln bleiben unverändert und werden je Zone angewendet.
- **Phase-B-Auflagen:** keine Parameterlisten proportional zur Zonenzahl, wo die Berechtigungsbedingung als Verbund
  genügt (Parametergrenzen); vollständige Historie ohne Zeitfenster (Datenmenge linear, Speicher messen); Cleanup-Zeilen
  eines Servers können mehreren Zonen zugeordnet sein (eine Anweisung ab dem kleinsten Beobachtungsschlüssel, Zuordnung
  je Zone in PHP ohne Verlust); J5 über ein gebündeltes `aliveRuns()`.
- **Abfragekomplexität (gemessen, SP und SK):** konstante Zahl von Anweisungen unabhängig von Zonen, Zielen, Versuchen und
  Referenzen – Übersicht 24 (einschließlich der Kontoprüfung R1), Einzelpfad 23, gezählt über die MariaDB-Statusvariable
  `Questions` bei 10–105 Zonen, 1–3 Zielen und 1–3 Läufen; Übersicht = Einzelauswertung im selben Lesestand. Kein Aufruf
  von `getZoneSync()` in einer Schleife.
- **Umfang der Übersicht:** nur bestehende, autorisierte Zonen (gelöschte nur über `getZoneSync()`, admin), Ordnung nach
  Zonenname und ID, keine Seitenaufteilung in H3c2.

### Entscheidungen M1–M16

Review PR #116: bestätigt M1, M2, M3, M6, M7, M9, M12, M13, M14, M15; grundsätzlich bestätigt mit Präzisierung M4, M5,
M8, M10, M11 (eingearbeitet, A1–A5); M16 zugunsten des P-Vertrags aus 5o entschieden (A6). Die präzisierte Fassung liegt
erneut zur Freigabe vor.

| # | Inhalt (abgebildet in den Vektoren) | Stand |
|---|---|---|
| M1 | Fehlende Epoche ⇒ T13d `pre_epoch_evidence`, auch bei vorhandenen Laufmarken | bestätigt |
| M2 | A_eff und T13b nur über `zone_sync`; Relevanz (R_t, T6) über beide Kanäle | bestätigt |
| M3 | SZ-A1c als SZ-A1c1 (T13c `unknown`) und SZ-A1c2 (T13 `differs`) | bestätigt |
| M4 | B1-Überwindung: Lage vor O_t mit übereinstimmenden Ordnungsmerkmalen, Lückenarten, Monitoring-Gleichschlüssel, Schreibbezug nur mit gebundenem Abschluss und N, Regel T13e | präzisiert (A1, A2, A4) |
| M5 | S_t verlangt einen gebundenen Abschluss (intent und geordneter accept, eindeutig, vor M_t) und M_t | präzisiert (A3) |
| M6 | Grundwahl Z1, Z6, T5, T6 | bestätigt |
| M7 | Gleichartige Kandidaten in K nicht mehrdeutig, S_t = höchste ID | bestätigt |
| M8 | Rückstandsregel; ohne Beobachtung eigene Art `residue_inactive_unobserved` | präzisiert (A5) |
| M9 | P unabhängig von der Zonenregel; keine Discard-Freigabe | bestätigt |
| M10 | Öffentlicher Feldvertrag; Beobachtungsschlüssel mit Basis statt `observationRunId`; Namensherkunft der Rückstände | präzisiert (A5) |
| M11 | KR relativ zu S_t, gebundener Abschluss mit N, Konfliktzeile vor dem accept, bekannte vs. nicht bestimmbare Werte | präzisiert (A3) |
| M12 | Gebündelter Faktenleser für Einzel- und Übersichtspfad | bestätigt (Auflagen Phase B) |
| M13 | Regel-ID T13e ohne neuen Grund und öffentlichen Wert | bestätigt |
| M14 | Unbekannter interner Grund ⇒ `verification_pending`; Validierung gegen `ruleCatalog`, nie positiv | bestätigt, präzisiert (A5) |
| M15 | Zuordnung SZ-B1b–h | bestätigt |
| M16 | P-Vertrag aus 5o maßgeblich; Abschnitte 9 und 10 bereinigt | entschieden (A6) |

### Nachbesserung nach dem Review (A1–A6)

- **Geänderte Erwartungen (2):** `B1-historic-overcome` T14/Z9 ⇒ T3/Z6 (A1: Laufschlüssel 58 < 60, aber gespeicherter
  Zeitpunkt nach O_t – widersprüchlich); `RES-inactive-unobserved` `residue_inactive_server` ⇒
  `residue_inactive_unobserved` (A5). Fakten aller 112 bisherigen Vektoren unverändert.
- **Geänderte Projektionen:** admin-Ziele mit `observationOrderKey`/`observationOrderBasis` statt `observationRunId`
  (SZ-BASE, SZ-B1, T1a, T9, Z8, KR-former-zone-open, KR-fence-hint, RES-residue); zoneadmin-Projektionen unverändert.
  Neu mit Projektion: RES-inactive, RES-inactive-unobserved.
- **Neue Vektoren (19):** A1 B1-historic-older, B1-historic-time-only; A2 B1-idempotent-gap, B1-absent-overcome,
  B1-undeterminable-file; A3 A3-check-wrong-run, A3-check-wrong-zone, A3-check-after-mirror, A3-no-intent,
  A3-check-and-loss, A3-no-mirror-time, KR-late-conflict, KR-late-conflict-before, KR-unbound-resolver,
  KR-undeterminable, KR-known-absent; A4 A4-same-key-monitoring, A4-same-key-monitoring-loss, A4-same-key-ambiguous-loss.
- **Dokumentierte Einschränkung (A4):** Eine Lücke, die nicht nachweislich aus dem Monitoring stammt (z. B.
  `observation_not_stored` ohne Versuchs-ID), wird bei gleichem Schlüssel erst durch eine Beobachtung mit höherem
  Schlüssel überwunden; bis dahin `unknown`.

### Abschließende Präzisierungen der Freigabe Phase B (B1, B2)

- **B1 – verspätete schreibbezogene Referenzlücken:** Eine Lücke mit Schreibbezug und Referenzzeile ist nur überwunden,
  wenn sie zusätzlich vor dem gebundenen `agent_check` von S_t gespeichert wurde (`refId` kleiner, gespeicherter
  Zeitpunkt nicht widersprechend). Eine kleinere Lauf-ID genügt nicht, wenn die Verlustmarke oder ungeordnete
  Referenz erst nach dem accept gespeichert wurde. Vektor **B1-loss-late** (aus B1-loss-overcome, Verlustmarke nach dem
  accept von 620 und vor M_t ⇒ T13e, Z6, kein P); B1-loss-overcome bleibt unverändert.
- **B2 – Beobachtungsverluste mit Versuchs-ID:** Der gebundene Abschluss unterscheidet den Verlust des Agent-Berichts
  (schreibbezogen, Ausschluss) vom Verlust einer Beobachtung (kein Ausschluss, Bewertung nur über T3/T13e). Vektoren
  **B2-obs-loss-pending** (keine Beobachtung ⇒ T3, kein P) und **B2-obs-loss-observed** (spätere geordnete
  Monitoring-Beobachtung W = 61 ⇒ T14, Z9, P = 600).
- Die 131 Vektoren des Stands `fc956bd` sind byte-identisch erhalten; die Review-Hilfe reproduziert die Datei.

**Matrixabdeckung (erste Treffer in den Erwartungen):** T1 4, T2 3, T3 16, T4 5, T5 4, T6 8, T7 3, T8 2, T9 2, T10 1,
T11 7, T12 1, T13a 2, T13 2, T13b 1, T13c 14, T13d 4, T13e 14, T14 68, T15 4, T16 2; Z0 1, Z1 4, Z2 2, Z3 2, Z5 2, Z4 1,
Z6 72, Z7 10, Z8 1, Z9 30, Z10 6, Z11 2, Z12 1. Verbindliche Vektoren: SZ-A1a, SZ-A1b, SZ-A1c (c1/c2), SZ-A1d–g
(zusätzlich SZ-A1f2/f3, SZ-A1g2), SZ-B1, SZ-B1b–h.

### H3c2 Phase B – umgesetzte Bausteine

**Freigabe (07.12.2026):** Thomas hat nach dem zweiten Review M1–M16, A1–A6 und die Präzisierungen B1/B2 bestätigt und
Phase B freigegeben; die Vektordatei ist seit Commit `bf01060` eingefroren (SHA-256 oben). Abschnitt 5o und dieser
Abschnitt sind der verbindliche Vertrag; die Kataloge der Vektordatei sind der Testmaßstab (zur Laufzeit liest die
Anwendung keine Datei unter `tests/`).

| Baustein | Aufgabe |
|---|---|
| `ZoneSyncEvaluator` (neu, `web/inc/app/publish/`) | reine statische Auswertung `evaluate(ZoneSyncFacts): ZoneSyncResult` nach Ziel- und Zonenmatrix (First-Match `TARGET_RULES`/`ZONE_RULES`), P, Rückstände, Hinweise; keine Datenbank, kein I/O, keine Zeit, keine Sitzung; Serial-Vergleiche nur über `SerialNumber::compare()` |
| `ZoneSyncResult.php` (neu) | unveränderliche Ergebnisobjekte `ZoneSyncResult`, `TargetSyncResult`, `PublishedState`, `SyncResidue` ohne generische Serialisierung; tragen die Anzeigewerte (Namen, Beobachtungszeitpunkte), damit die Projektion die Fakten nicht kennt |
| `SyncViewPolicy` (neu) | explizite Feldlisten je Rolle, Grund- und Regelkataloge (`RULE_CATALOG`, `PUBLIC_TARGET_REASONS`, `PUBLIC_ZONE_REASONS`, Rückfallgrund), fail-closed-Validierung, versiegelter Laufverweis (`PublishHistoryReadService::REF_RUN`, feste Länge) |
| `ZoneSyncReadService` (geändert) | gemeinsamer gebündelter Faktenleser `readFacts()` (je Phase eine Anweisung für alle betroffenen Zonen, Lauf-IDs in Blöcken zu `RUN_CHUNK` = 1000); `getZoneSyncFacts()` (H3c1-Vertrag unverändert), neu `getZoneSync()` und `listZoneSyncOverview()` (Sitzungsschlüssel erforderlich, sonst `LogicException`) |
| Store-Erweiterungen (nur lesend) | `ServerVerificationStore::readForZones()`/`readHistoricForNames()`, `SerialReferenceStore::syncRowsForZones()`, `PublishJournalReader::reactivationsForZones()`, `ZoneSnapshotReader::readManyInSnapshot()`; Berechtigung in jeder Anweisung, feste Spalten, nicht sperrend; die bestehenden Einzelzonenmethoden und alle Schreibpfade sind unverändert |
| `PublishHistoryReadService` (geändert) | nur `REF_RUN` öffentlich (gleicher Zweck für Laufverweise aus der Zustandsprojektion) |

**Klarstellung beim Umsetzen (keine Vertragsänderung):** Das Monitoring speichert Beobachtungen im aktuellen Code mit
`last_method = monitoring`, ältere Stände mit `zone_verify`. Abschnitt 5o setzt beide gleich (`zone_verify` ≙
`monitoring`, ebenso `ZoneSyncFacts::derive()`); die in 5p für das Monitoring genannten Regeln (`fallback_run` bei
gleichem Schlüssel, A4-Gleichschlüssel, Basis `monitoring_watermark`) gelten daher für beide Werte. Die Vektoren verwenden
`zone_verify`; die Integrationstests belegen `monitoring` (SI03).

**Tests (H3c2):**
- `tests/history/h3c2_pure_test.php` (ohne Datenbank): VI Prüfsumme, Vertrag und Kataloge = Konstanten des Codes; VF
  Faktenkonsistenz aller Vektoren über `derive()`; VE alle 134 Vektoren gegen den Evaluator (Regel, Zustand, Gründe, S_t,
  P, Rückstände, Hinweise); VP zwölf vollständige Rollenprojektionen einschließlich Schlüsselreihenfolge und versiegeltem
  Laufverweis; VD Determinismus und Unveränderlichkeit; VX fail-closed; VZ nicht normative Zusatzfälle aus
  Vektorfakten, die je eine Bedingung von T13e isoliert prüfen (Laufmarke, Lauf- und Zonenbezug, Lage des `agent_check` zu
  M_t nach ID und Zeitpunkt; die Vektordatei bleibt unverändert); VC Abdeckung aller Regeln.
- `tests/history/h3c2_test.php` unter RR und RC über den echten `PublishService` und den Ersatz-Agenten: SI Kette
  (legacy, observe, Monitoring, enforce-Ablehnung, Serial-Konflikt und Auflösung, J5 laufend/unterbrochen, gelöschte und
  neu angelegte Zone mit paarweisem Konflikt), SA Berechtigung und Informationsschutz, SO Einzel- = Übersichtsauswertung
  (auch gebündelte Fakten = Einzelfakten im selben Lesestand), SC Lesekonsistenz mit nebenläufigem Publish, Monitoring und
  Verlustmarke (R6-Abstand), SR gebündelte Store-Methoden, SP gemessene Anweisungszahl (MariaDB-Statusvariable
  `Questions`) bei 10–105 Zonen, 1–3 Zielen und 1–3 Läufen mit Laufzeit und Speicher, SK Blockgrenze `RUN_CHUNK` bei
  1000/1001/2001 Läufen (Review PR #116).
- `tests/history/h3c2_static_test.php` SZ01–SZ09 (reiner Evaluator, Projektion ohne Serialisierung, `last_*` und
  RFC 1982, Zustandsableitung nur im Core, gebündelte Leser, eine Lesesicht und keine Anweisung je Zone, Feldlisten,
  Vektorintegrität, Umfang mit `H3C2_SCOPE=1`).
- `tests/history/h3c2_mutation_test.sh` mit `h3c2_mutations.php` (MZ01–MZ45).
- **Gezielte Anpassungen bestehender H3c1-Prüfungen** (gleiche IDs und Semantik, keine Abschwächung): SS06 erlaubt den
  Evaluator als einzigen weiteren Core-Abnehmer der Fakten; SS09 prüft statt „kein Evaluator“ nun „Evaluator und
  Projektion nur als eigene Dateien, keine Zustandsableitung in den H3c1-Lesepfaden“; MC11, MC14, MC19, MC21, MC26 zielen
  auf die Fundstellen des gebündelten Lesers, MC31 auf die unveränderte Einzelmethode (eindeutig mit der Folgezeile).
  `H3C1_SCOPE=1` (SS11) gilt wie `H3B_SCOPE=1` nur für den Stand des jeweiligen PR.

**Blockgrenze und J5 (Review PR #116):** Lauf-IDs werden in Blöcken zu `RUN_CHUNK` = 1000 gelesen; die gebündelte
J5-Lebendigkeit (`PublishJournalReader::aliveRuns()`, unverändert) wird ebenfalls blockweise über die Läufe im Status
`running` aufgerufen. Begründung der Grenze: `aliveRuns()` bindet je laufendem Lauf zwei Parameter-Positionen (Status-
und Sperrabfrage); nach dem Laufvertrag bleibt durch J6 höchstens der zuletzt unterbrochene Lauf bis zum nächsten
Laufbeginn `running`, die Blockbildung sichert die Parametergrenze aber unabhängig von dieser Invariante. Nachweis SK:
vollständige Fakten, J5 je Lauf, Cleanup-Zuordnung und unveränderte Auswertung bei 1000, 1001 und 2001 Läufen; je
weiterem Block genau eine Lauf- und zwei J5-Anweisungen, nie eine Anweisung je Zone.

**Grenzen:** Die Zahl der Anweisungen ist konstant, solange die Zahl verschiedener referenzierter Läufe unter
`RUN_CHUNK` liegt (darüber blockweise, nie je Zone). Die Datenmenge wächst linear mit der vollständigen
Historie (kein Zeitfenster, keine Begrenzung von Nachweisen). Die Einschränkungen aus A4 und die Voraussetzungen A1, A6,
A7, V1–V4 gelten unverändert; P und die Zustände sind keine Discard-Freigabe (H4 prüft unter Sperren erneut).

## 6. Atomare History-Erfassung

| ID | Regel |
|---|---|
| R-H1 | Revisionen und Audit-Ereignisse werden **in derselben Transaktion** wie die Fachänderung geschrieben. Rollback der Fachänderung ⇒ keine Historienzeilen; ein Fehler der Historienerfassung ⇒ Rollback der Fachänderung. |
| R-H2 | Erfassung je betroffener Zone **nach** der Zonensperre (`zones X`) und vor dem Commit; `zone_history_state` wird unmittelbar nach der Zonensperre und **vor dem ersten nicht sperrenden Lesen** der Transaktion gesperrt (MariaDB 11.8 mit `innodb_snapshot_isolation = 1`, Fehler 1020). |
| R-H3 | Vorher-Prüfung (E7): Nach der Sperre wird der Hash des aktuellen DB-Stands mit dem Head verglichen; Abweichung ⇒ zuerst Revision `drift` (Akteur `system`), damit fremde Änderungen nie dem nächsten Akteur zugeschrieben werden. |
| R-H4 | Nach der Mutation wird der Snapshot gelesen (explizite Spalten); gleicher `content_hash` wie Head ⇒ keine Revision. |
| R-H5 | Zonenlöschung: Revision `delete` mit Snapshot **vor** dem `DELETE`. |
| R-H6 | Mehrzonen-Transaktionen bilden eine Änderungsmenge mit je einer Revision pro Zone; Zonen in aufsteigender ID-Reihenfolge (wie bestehend). |
| R-H7 | AutoPTR (T2) erhält eine eigene Änderungsmenge mit `correlation_id` auf T1 und einen Eintrag in `history_dependencies` (Forward-Record ↔ PTR). |
| R-H8 | Jede Schreibstelle mit `validateAndFlag`, `rebuildNsGlueAndFlag` oder `DELETE FROM zones` hat einen Recorder-Aufruf; statisch und dynamisch geprüft (Muster Paket 6). |
| R-H9 | Lock-Reihenfolge (Ziel): Advisory-Lock (wo bisher) → Transaktion → users (S) → user_zones (S) → zones (X, aufsteigend) → zone_history_state (X) → Fachtabellen → Historien-INSERTs. Publish-Journaltabellen werden **nie** aus Fachtransaktionen geändert. |

**Audit-Ereignisse (H2c, E47–E53):**

| ID | Regel |
|---|---|
| R-A1 | Audit-Ereignisse entstehen in derselben Transaktion wie die Fachänderung (Rollback ⇒ kein Ereignis; Fehler der Erfassung ⇒ Rollback der Fachänderung). |
| R-A2 | Nur committete Änderungen; Ablehnungen, `unchanged` und Fehler erzeugen keine Datenbankeinträge (Syslog wie bisher). |
| R-A3 | Inhalte ausschließlich über die Feld-Whitelist der `AuditPolicy` (Typprüfung, deterministisch, Längengrenzen); Abweichung ⇒ Rollback. |
| R-A4 | Keine Passwörter, Passwort-Hashes, Tokens, DynDNS-Kontonamen, Client-IPs oder Agent-Antworttexte; Geheimnisse nur als Kennzeichen; Freitext gekürzt bzw. geschwärzt. |
| R-A5 | Vorher-Werte nur aus in der Transaktion gesperrten Zeilen. |
| R-A6 | Je Fachtransaktion genau eine Änderungsmenge des Akteurs für Revisionen und Ereignisse; `seq` lückenlos 1..n. |
| R-A7 | Nicht transaktionale Vorgänge (BIND-Reload) danach in eigener kurzer Transaktion; Ergebnis des Vorgangs unverändert. |
| R-A8 | Lock-Reihenfolge wie R-H9, ergänzt um: … → Historien-INSERTs → `audit_events`-INSERTs → Commit. Bis `finish()` nur sperrendes Lesen des Akteursnamens (kein Read-View). |

**Präzisierung H2b (E34, E35):** R-H2 gilt für **vorhandene** Heads: Sie werden nach **allen** Zonensperren der
Transaktion mit `FOR UPDATE` (Satzsperre) gesperrt, und bis zum Ende von `beginZones()` findet kein nicht sperrendes
Lesen statt. Ein **fehlender** Head wird nicht in der Fachtransaktion gesperrt oder angelegt, sondern vorher in eigener
Transaktion ohne Gap-Sperre (Lazy-Baseline); fehlt er dennoch in der Fachtransaktion, wird sie zurückgerollt. Die
Zonenanlage legt ihren Head ohne vorheriges Lesen an. R-H9 lautet damit: … → zones (X, alle, aufsteigend) →
zone_history_state (X, vorhandene, aufsteigend) → Vorher-Snapshot (S) → Fachtabellen → Historien-INSERTs. Einzelheiten
und Nachweise: Abschnitt 5b.

## 7. Audit-Ereignisse

- **Umgesetzt mit H2c (Abschnitt 5c, R-A1–R-A8).** Discard und Restore folgen mit H4/H5.
- Getrennt von Revisionen; beide verweisen auf dieselbe Änderungsmenge. Eine Operation kann Audit-Ereignis und
  Revision erzeugen.
- Ursprünglich vorgesehener Umfang (in H2c festgelegt, siehe 5c; Publish gehört zum Journal H2d): Zonen-Metadaten (Beschreibung, `allow_dyndns` – setzen heute
  kein `changed`), Server (Anlage, Änderung, Aktivierung/Deaktivierung, `api_ip`, Token-Rotation, Löschung, BIND-Reload),
  DynDNS-Konten (Anlage, Umbenennung, Passwortänderung, Löschung), Benutzer- und Rechteänderungen, Discard, Restore.
- Geheime Felder ausschließlich als Kennzeichen (`{"api_token":"rotated"}`, `{"password":"changed"}`), nie mit Wert.
  Keine Client-IP (E9).
- Atomar mit der Fachänderung; Operationen ohne Transaktion (Reload) danach im Autocommit mit Ergebnis.
- Abgelehnte Zugriffe bleiben im Syslog wie bisher; die Datenbank-Historie enthält nur committete Änderungen.

## 8. Publish-Journal

| ID | Regel |
|---|---|
| J1 | **Lauf registrieren vor jedem Seiteneffekt:** `publish_runs` im Autocommit unter dem Advisory-Lock, mit `connection_id`. Scheitert die Registrierung, endet der Lauf ohne Seiteneffekt (Flags wie heute). |
| J2 | **Versuch atomar mit der Serial:** In der Generator-Transaktion werden vor dem Serial-Commit `zone_publish_attempts` (Revision, Hashes, Serial, Lauf) und je Zielserver `zone_publish_targets` mit `sending` angelegt. Serial verbraucht ⇔ Versuch registriert. Scheitert die Registrierung: Rollback, keine Datei, kein Agent-Aufruf, Zone bleibt ausstehend (2 → 1). |
| J3 | Revision und Hashes werden im Generator unter der Zonensperre bestimmt; der Versuch meldet „Revision N mit Datei X verteilt“, nie „aktueller Stand verteilt“. |
| J4 | Ergebnisse nach jeder Agentenantwort eintragen. Diese Schreibvorgänge sind nicht sicherheitsrelevant; scheitern sie, bleibt der Vorgang offen. |
| J4a | **Unveränderlich** sind die Registrierungsdaten: Lauf (ID, Art, Full-Rebuild, `connection_id`, Start), Versuch (Lauf, Zone, Revision, `content_hash`, `render_hash`, `file_hash`, Serial, Generierungszeit) und Zielzeile (Versuch, Server, Servername zum Zeitpunkt). **Aktualisiert** werden ausschließlich die Lebenszyklusfelder – Lauf: Ende und Status; Versuch: `outcome`; Ziel: `zone_sync`/`conf_sync` und die Ergebnisangaben (`conf_hash`, Agent-Serial, Agent-Dateihash, Reload-Ergebnis, Fehlercode/-text) – und zwar nur einmal vom offenen in einen Endzustand (Ergebnis nach J4 oder `abandoned` nach J6). Ein Endzustand und die mit ihm gespeicherten Ergebnisse werden nie mehr geändert. |
| J5 | **Lese-Regel:** Zielzeile `sending` oder Versuch ohne `outcome` ⇒ Ziel `unknown`, sobald der zugehörige Lauf den Advisory-Lock nicht mehr hält (`IS_USED_LOCK` ≠ registrierte `connection_id`). Kein zusätzlicher Schreibvorgang nötig. |
| J6 | **Wiederanlauf:** Jeder neue Lauf und jedes Discard markiert offene Vorgänge beendeter Läufe unter dem Advisory-Lock als `abandoned` (nur Lesbarkeit). Scheitert die Markierung, bricht der neue Vorgang vor dem ersten Seiteneffekt ab. |
| J7 | Ordnung von Bestätigungen ausschließlich über Lauf-/Versuchs-IDs (DB-vergeben, monoton, Läufe serialisiert) – nie über die Serial. |
| J8 | `changed`/`bind_dirty` und ihre Abschlussregeln bleiben unverändert. |

## 9. Veröffentlichungsebenen und Zustände

| Ebene | Bedeutung |
|---|---|
| **L1 Versuche** | was erzeugt und gesendet wurde; Registrierungsdaten unveränderlich, Lebenszyklusfelder nur einmal vom offenen in einen Endzustand (J4a) |
| **L2 Agent-bestätigt** | letzter vom Agenten angenommener Stand je Server (Datei übernommen, Konfiguration geprüft); vor AS ohne Reload-Nachweis und als `legacy` gekennzeichnet |
| **L3 Verifiziert** | tatsächlich geladener Stand; nach AS über autoritative SOA-Abfrage an den lokalen BIND (E17) |
| **L4 Synchronisation** | abgeleitet aus aktueller Zielmenge, Head und L2 (optional L3); nur berechnet |

**Zustand je Zielserver (L4; verbindliche Matrix in Abschnitt 5o, präzisiert in 5p):** `in_sync` (vollständig
synchron), `content_equal` (nachgewiesener Stand S_t ≠ A_eff, gleicher `render_hash`),
`behind`/`differs`, `unknown`, `never_confirmed`. Zusätzlich je Server und Zone `residue`: Server ist kein Ziel mehr,
hält die Zone aber noch (Zuweisung entzogen und Cleanup noch nicht gelaufen; deaktivierter Server – der Cleanup
erfasst nur aktive Server). Rückstände sind Warnungen und beeinflussen den Zonenzustand nicht.

**Zustand je Zone:**

| Zustand | Bedingung |
|---|---|
| `synced` | alle Ziele weisen denselben nachgewiesenen Stand P auf (Ziele `in_sync`, `content_equal` oder `behind` relativ zu A_eff mit identischem S_t, P-Vertrag Abschnitt 5o), P = Head, `changed = 0` |
| `pending_clean` | Head ≠ P; alle Ziele mit **demselben** nachgewiesenen Stand P (P-Vertrag); `changed = 1`; kein offener oder unbekannter Vorgang |
| `partial` | Ziele mit verschiedenen nachgewiesenen Ständen S_t (auch bei gleichem `render_hash`) oder ein Ziel weicht nachweislich ab (`differs`) |
| `unknown` | offener/abgebrochener Vorgang, reaktivierter Server, nur `legacy`-Bestätigung, Ablehnung `stale_*` |
| `unverified` | Baseline ohne Ausgangsbestimmung (Abschnitt 15) |

**Topologie:** Aktivierung setzt alle Zonen des Servers auf `unknown` (zusätzlich zum bestehenden `bind_dirty = 1`) –
abgeleitet über das Audit-Ereignis der Reaktivierung und den Wasserstand der Läufe, ohne Journal-Schreibzugriff aus der
Fachtransaktion (E70, Abschnitt 5d); Zuweisungsänderungen sind Inhaltsänderungen (neue Revision); Deaktivierung entfernt den
Server aus der Zielmenge ohne Revision.

`changed ≠ 0` bleibt das operative Pending-Kennzeichen. **`Head > P` ist keine gültige Pending-Definition**:
Synchronität wird ausschließlich über Hashes und Bestätigungen bestimmt, nie über Revisionsnummern.

## 10. Gleichheit, SOA-Serial und RFC 1982

- **Vollständig synchron** = bestätigte bzw. verifizierte Datei byte-identisch (`file_hash`, inkl. Serial) mit der
  Referenzveröffentlichung, und alle Ziele haben denselben `file_hash`.
- **Inhaltsgleich** (`render_hash` gleich, Serial abweichend): Weisen die Ziele **verschiedene** nachgewiesene Stände
  S_t auf, gilt die Zone als `partial` (`serial_divergent`), auch bei gleichem `render_hash`. Ein Ziel `content_equal`
  relativ zu A_eff mit demselben S_t wie alle anderen Ziele gehört dagegen zum gemeinsamen Stand P (P-Vertrag, Abschnitt
  5o; Entscheidung M16 in Abschnitt 5p); mit P = Head und `changed = 0` ist dann `synced` möglich.
- `render_hash` ist nötig, weil die Zonendatei auch vom Generator-Code abhängt (z. B. RRset-TTL-Vereinheitlichung,
  PR #95): derselbe Snapshot kann je Codestand verschiedene Dateien ergeben.
- **SOA-Serial wird nie zurückgesetzt** (auch nicht bei Discard/Restore); sie gehört zur Veröffentlichung, nicht zur
  Revision.
- **RFC 1982** (32 Bit ohne Vorzeichen) gilt für die Serial-Regel des Agenten (I-A1) und die Wahl der nächsten Serial:
  s1 < s2 ⇔ (i1 < i2 ∧ i2 − i1 < 2³¹) ∨ (i1 > i2 ∧ i1 − i2 > 2³¹); Abstand genau 2³¹ ist undefiniert und gilt als
  „nicht größer“. Gleiche Serial nur bei byte-identischer Datei (idempotente Wiederholung).
- Die nächste Serial muss nach RFC 1982 größer sein als die DB-Serial und als jede zuletzt bestätigte Serial aller
  aktuellen Ziele (auch aus Vorgängen unter demselben Zonennamen); existiert kein solcher Wert, wird gesperrt.
  Umgesetzt in AS5 (Abschnitt 5k): Referenzmenge je Zone und Zielserver, RFC-Nachfolger ohne Sortierung, 0 gültig,
  Sperre `serial_unresolvable`. Der Spaltentyp `zones.soa_serial` ist seit AS3 `INT UNSIGNED` (E79, Abschnitt 5h).
- Testumgebung: kein AXFR (`allow-transfer { none; }`), keine externen Secondaries; Serial-Regeln dienen dort dem
  Agent-Schutz.

## 11. Agent-Sicherheit und Fencing (Meilenstein AS)

**Risiko:** Der Advisory-Lock gehört zur DB-Verbindung. Geht sie verloren (Abbruch, `KILL`, MariaDB-Neustart), verteilt
der PHP-Prozess die laufende Zone weiter (`distribute_zone_file()` greift nach dem Laden der Server nicht mehr auf die
DB zu; bis 30 s je Server). Ein zweiter Lauf kann inzwischen eine neuere Serial verteilen; eine verspätete ältere Datei,
Konfiguration oder ein Cleanup mit veralteter Zonenliste überschreibt bzw. entfernt dann neuere Stände.

**Getrennte Token je Zone und für Cleanup genügen nicht** (Gegenbeispiel: verspäteter Cleanup eines älteren Laufs
entfernt eine von einem neueren Lauf angelegte Zone, wenn der neuere Lauf keinen Cleanup ausgeführt hat).

| ID | Invariante |
|---|---|
| F1 | **Ein** Fencing-Höchststand H je Agent für alle schreibenden Endpunkte: `zone_sync`, `conf_sync`, `zone_cleanup` (`system/control reload` ohne Fencing, E75). |
| F2 | Annahme ⇔ Token t ≥ H; danach H := t. Gleichheit zulässig (ein Lauf sendet mehrere Anfragen nacheinander). |
| F3 | Prüfen, dauerhaft Fortschreiben und Ausführen unter dem exklusiven `flock` des Agenten; Prüfung von t **nach** Erwerb des `flock`. Reihenfolge: `flock` → H lesen → ablehnen oder H per Temp-Datei, `fsync` der Datei, `rename`, `fsync` des Verzeichnisses schreiben → erst danach ändern → Reload. Schlägt einer dieser Persistenzschritte fehl, wird die Anfrage ohne Änderung abgelehnt (fail-closed). |
| F4 | H liegt dauerhaft im Zonenverzeichnis des Agenten (neben `.dnsmanager-agent.lock`, ext4). **Absturzsicherheit:** Der persistierte Höchststand darf auch nach einem Systemabsturz oder Stromausfall nie auf einen Wert unterhalb eines bereits akzeptierten Tokens zurückfallen; eine Änderung wird erst ausgeführt, wenn H dauerhaft geschrieben ist. Fehlt H, ist H unlesbar oder ungültig, oder schlägt eine Datei- bzw. Verzeichnisoperation fehl ⇒ im Erzwingungsmodus alle Schreibvorgänge abgelehnt (`fence_uninitialized` bzw. Persistenzfehler); Initialisierung nur ausdrücklich durch Admin mit Wert ≥ höchster vergebener Lauf-ID. Dauerhaftigkeit der Datei- und Verzeichnisoperationen und fail-closed-Verhalten sind in AS nachzuweisen. |
| F5 | Token = `publish_runs.id`, dauerhaft vergeben vor dem ersten Agent-Aufruf (J1); dieselbe Folge für Publish All und Publish Zone. |
| I-A1 | Serial-Regel: Zonendatei nur ersetzen, wenn neue Serial nach RFC 1982 größer als die vorhandene; gleiche Serial nur bei byte-identischem Inhalt. |
| I-A3 | Antwort enthält übernommene Serial, `sha256` der installierten Datei und ausgewerteten Reload-Exit-Code; Reload-Fehler ist ein eigener Status. |
| I-A4 | Ablehnung lässt den Bestand unverändert, eigener Code (`stale_fence`, `stale_serial`, `fence_uninitialized`); der Core setzt das Ziel auf `unknown`, ohne automatische Wiederholungsschleife. |
| I-A5 | Neue Felder optional, Fähigkeitsmeldung über `system/status`; Bestätigungen von Agenten ohne Schutz sind `legacy` und erlauben kein Discard. |

**Restrisiko:** Zurückgespieltes DB-Backup kann `AUTO_INCREMENT` unter H senken ⇒ Agenten lehnen ab (fail-closed,
erkennbar); Abhilfe durch Anheben des `AUTO_INCREMENT`.

**L3 (E17):** geladene SOA-Serial per autoritativer DNS-Abfrage an den lokalen BIND (`allow-query` umfasst
127.0.0.1); keine Erweiterung der sudoers-Rechte (heute nur `rndc reload` und `rndc status`).
Umgesetzt im Agenten (bisher als **[offen]** geführt): Die Abfrage per `dig +norec @127.0.0.1` erfolgt in der
Zustandsprüfung vor der Übernahme (AS2a, Abschnitt 5f), in der Nachverifikation von `conf_sync` und im Nachweis der
Entfernung im Cleanup (AS2b, Abschnitt 5g). Das Monitoring fragt nicht selbst per DNS ab, sondern ruft den lesenden
Agent-Endpunkt `zones/zone_verify` auf (AS4b, E109) und speichert das Ergebnis in `zone_server_verification`. Die
sudoers-Rechte sind unverändert. Im Betrieb mit AS6 abgenommen (Abschnitt 5m).

**Einführung:** (1) Agent zeichnet nur auf, (2) Web sendet Token und Hashes, (3) Erzwingen, zuerst ns2. Auf der
Testinstallation in AS6 (S0–S9) so durchgeführt und abgenommen (Abschnitt 5m); allgemeines Verfahren für weitere
Installationen in [`AGENT_FENCING.md`](AGENT_FENCING.md) Abschnitt 11.

**Umsetzung:** AS2a (Serial-Regel I-A1, Zustandsprüfung, Fristen, `effect`) siehe Abschnitt 5f; AS2b (L3 nach dem Reload: Nachverifikation und Nachweis der Entfernung im Agenten, E17/E76) siehe Abschnitt 5g. AS1 (Agent) siehe Abschnitt 5e und [`AGENT_FENCING.md`](AGENT_FENCING.md); Präzisierungen der Freigabe:
Write-ahead-Fehlermarke (E90), Timeout ⇒ `unknown` (E77), Domänenprüfung im Agenten mit dokumentierter Schutzgrenze
gegenüber vollständigen Installationsklonen (E74).

## 12. Discard

**Definition:** Verwirft den gesamten ausstehenden Stand einer Zone und stellt den letzten vollständig
veröffentlichten Stand P wieder her – **ohne** erneutes Publish. Bloßes Zurücksetzen von `changed`/`bind_dirty` ist
unzulässig.

**Zulässig nur aus `pending_clean`.** Gesperrt (mit Grund) bei:
- `partial`, `unknown`, `unverified`; Bestätigungen nur `legacy` (vor AS ist Discard daher immer gesperrt);
- ausstehenden Revisionen aus Änderungsmengen der Art Server, Zuweisung oder DynDNS (Konto oder API);
- Abhängigkeiten nach Abschnitt 14;
- gelöschter Zone; nie veröffentlichter Zone (kein P);
- abweichendem erwartetem Head (`conflict`).

**Ablauf:** Advisory-Try-Lock → Wiederanlauf J6 → Transaktion: users (S) → user_zones (S) → zones (X) →
zone_history_state (X) → Prüfung erwarteter Head und Sperrgründe → Benutzer-Records und Zonenfelder (ohne Serial,
`soa_ns` abgeleitet) auf P → Systemrecords aus aktueller Zuweisung ableiten → Schutzregeln (Glue, NS, DynDNS) →
Prüf-Rendering ohne Flag → nur wenn `render_hash` = `render_hash` von P und alle Ziele mit P vollständig synchron:
`changed = 0`, Revision `discard` (`source_revision_no = P`), Audit → Commit. Andernfalls Abbruch ohne Änderung
(`not_discardable`) mit Verweis auf „Wiederherstellen und neu verteilen“.

**Plan-Methode:** liefert vorab `allowed`, Sperrgründe und betroffene Zonen, ohne zu schreiben.

**[offen – E4]**: Berechtigung (Empfehlung zunächst nur admin; alternativ Schreibrecht nach `ZoneAccess`).

## 13. Restore sowie „Wiederherstellen und neu verteilen“

- **Restore (H5):** setzt einen historischen Inhalt als neue Revision `restore`; Serial unverändert weiterlaufend;
  Ergebnis ausstehend (`changed = 1`), keine automatische Veröffentlichung. `plan()` (Vorschau und Prüfung) und
  `apply(expectedHead, revision)`.
- Wiederhergestellt werden Benutzer-Records und DNS-Zonenfelder. **Nicht**: Systemrecords (aus aktueller Zuweisung
  abgeleitet), `soa_ns` (vom Master abgeleitet), DynDNS-verwaltete Records (Konflikt ⇒ Sperre), Serverzuweisung
  (E11), Serial.
- Jeder wiederhergestellte Record wird erneut mit `validateDnsRecord` geprüft, zusätzlich `named-checkzone`.
  Diff nach Inhaltsschlüssel, damit unveränderte Records ihre IDs behalten.
- **Wiederherstellen und neu verteilen** (H5, admin): fachlich vom Discard getrennter Vorgang für `partial`/`unknown`;
  setzt eine Zielrevision (Standard: letzter vollständig veröffentlichter Stand) als Revision `restore`,
  `changed = 1`, danach ausdrücklicher Publish. Eigene Audit-Operation `zone.restore_republish`.

**Zustandsübergänge:**

| Von | Vorgang | Nach |
|---|---|---|
| `pending_clean` | Discard (Bedingungen erfüllt) | `synced` |
| `pending_clean` | Discard (Rendering weicht ab) | unverändert, gesperrt |
| `partial` / `unknown` / `unverified` | Discard | gesperrt |
| beliebig | Restore / Wiederherstellen und neu verteilen | Pending (`changed = 1`) |
| beliebig | Publish | `synced`, `partial` oder `unknown` |

## 14. Zonenübergreifende Abhängigkeiten

| Fall | Regel |
|---|---|
| Forward-Discard, zugehöriger AutoPTR existiert im aktuellen Head der Reverse-Zone | gesperrt (`linked_record_present`), mit Nennung von Zone und Record |
| Reverse-Discard entfernt einen AutoPTR, dessen Forward-Record im Head noch existiert | gesperrt (symmetrisch) |
| Mehrzonen-Änderungsmenge (Server, Zuweisung, DynDNS) | gesperrt |
| AutoPTR `exists` / `skipped` / `failed`, Prozessende zwischen T1 und T2 | keine Abhängigkeit |
| Manuell angelegter PTR zu neuem A-Record | keine erfasste Abhängigkeit (bekannte Grenze) |

Die Sperre richtet sich nach dem Inhalt im Head, nicht nach dem Publish-Zustand. **Gruppen-Discard** (Meilenstein
H4b): alle Zonen der Abhängigkeitshülle in einer Transaktion (aufsteigende Zonensperre), jede einzeln zulässig,
Vorschau aller betroffenen Zonen und Änderungen, Berechtigung für alle Zonen.

## 15. Migration und Baseline

1. Migration `sql/migrations/002_…` mit Skript nach dem Muster von 001 (Preflight, Sicherung, `--check`,
   wiederholbar). Reihenfolge: Migration → Initialisierung → Code. `SchemaCheck` wird um die neuen Tabellen erweitert
   (fail-closed). **Umgesetzt in H2a (Abschnitt 5a, E28):** Migration → Code → Initialisierung, weil die
   Initialisierungs-CLI Teil des Codes ist; gleichwertig, da H2a die Historie zur Laufzeit nicht nutzt. Vor dem
   Ausrollen von H2b muss die Initialisierung abgeschlossen sein (oder der Recorder legt die Baseline lazy an, Punkt 4).
2. Initialisierung per CLI unter dem Advisory-Lock: je Zone Revision `baseline` (`migration.baseline`, Akteur
   `system`), `tracking = baseline_unverified`, alle Ziele `never_confirmed`. **Keine** konstruierte frühere Historie,
   **kein** angenommener Veröffentlichungsstand.
3. Discard bleibt gesperrt, bis die Zone einmal `synced` war. Wege zur Ausgangsbestimmung:
   - **lazy (Standard):** erster regulärer Publish der Zone nach der Migration;
   - **Full Rebuild (optional, admin):** `bind_dirty = 1`, Publish All; erhöht alle Serials, je Zone und Server zwei
     vollständige `rndc reload`;
   - **Abgleich ohne Republish (nach AS):** Agent meldet Serial und Hash der vorhandenen Datei; Baseline wird mit
     dieser Serial gerendert und verglichen; bei Dateien eines älteren Generator-Stands Rückfall auf die anderen Wege.
4. Fehlt ein Head (z. B. Code ohne Initialisierung), legt der Recorder lazy eine Baseline `baseline_unverified` an
   (H2b: vor der Fachtransaktion, E35). Lief nach der Migration wieder alter Code, erkennt die Vorher-Prüfung (R-H3)
   die ungetrackten Änderungen; Heads zwischenzeitlich gelöschter Zonen kennzeichnet `--reconcile` (E36).

## 16. Berechtigung und Datenschutz

- Lesen über `ZoneAccess` in derselben SQL-Anweisung; Nichtvorhandensein und fehlende Berechtigung identisch.
- **E10:** zoneadmins sehen Akteursnamen für Änderungen innerhalb ihrer berechtigten Zonen, keine Informationen aus
  fremden Zonen (auch nicht über zonenübergreifende Änderungsmengen oder Abhängigkeiten). Historie gelöschter Zonen nur
  für admin.
- Keine Passworthashes, Agent-Token oder DynDNS-Benutzernamen (nur Konto-ID) in Snapshots, Audit oder Journal; keine
  Client-IP; Agent-Fehlertexte gekürzt und bereinigt. Suchtest auf Hash-/Token-Muster ist Abnahmebestandteil.
- **Leserechte der Audit-Ereignisse (Vorgabe für H3, Q7):** Ereignisse der Typen `server`, `user` und `dyndns_account`
  nur für admin; zoneadmin sieht nur `zone`-Ereignisse seiner berechtigten Zonen (Prüfung über `ZoneAccess` in derselben
  Anweisung, E10), nie Ereignisse anderer Typen derselben Änderungsmenge. Ereignisse gelöschter Zonen nur für admin.
  H2c enthält keinen Lesepfad; umgesetzt mit H3b (Abschnitt 5n).
- **Leserecht nach aktueller Zuweisung (H3):** Die Berechtigung richtet sich nach der aktuellen Zuweisung (`ZoneAccess`)
  und umfasst die gesamte bisherige Historie der Zone. Globale IDs (Änderungsmengen, Publish-Läufe, Versuche) werden
  zoneadmins nicht offengelegt; Verweise und Cursor sind sitzungsgebunden versiegelt (E186).
- **Publish History und Synchronisationsfakten (H3c1, Abschnitt 5o):** zoneadmins sehen Publish-Läufe nur über sichtbare
  Versuche berechtigter, nicht gelöschter Zonen – ohne Laufstatus, Laufergebnis, Cleanup, Agent- und Fehlerdaten, Lauf-
  und Versuchs-IDs oder Korrelation. Die internen Synchronisationsfakten verlassen den Core nicht.
- **Synchronisationszustand (H3c2, Abschnitt 5p):** `getZoneSync()`/`listZoneSyncOverview()` liefern nur die explizite
  Projektion der `SyncViewPolicy`: zoneadmins Zustand, öffentlichen Grund, P ohne IDs (Lauf nur als versiegelter
  Verweis), Ziele und Rückstände ohne Regeln, interne Gründe, Agent-Rohwerte, Lauf-, Versuchs- oder frühere Zonen-IDs;
  admin zusätzlich die freigegebenen Diagnosefelder; andere Rollen und deaktivierte Konten nichts; gelöschte Zonen nur
  admin (Z0). Unbekannte Gründe oder unzulässige Kombinationen werden fail-closed zu `unknown`/`verification_pending`.

## 17. Core-Services (Zuständigkeiten, Entwurf)

| Baustein | Zuständigkeit |
|---|---|
| `ZoneStateSnapshot` (rein) | Kanonisierung, `contentHash()`, Diff nach Inhaltsschlüssel |
| `ZoneHistoryRecorder` | `beginZone()` (Head sperren, Vorher-Prüfung/Drift), `commitZone()`, `recordZoneDeletion()`, `linkDependency()`; nur in offener Transaktion bei gehaltener Zonensperre, sonst `LogicException` |
| `AuditRecorder` | `record()` mit Pflicht-Schwärzung über Feld-Whitelist |
| `PublishLedger` | Lauf-/Versuchsregistrierung (J1/J2), Ergebnisse (J4), Wiederanlauf (J6); Autocommit, Aufruf in offener Transaktion wird abgewiesen |
| `ZoneHistoryReadService` (H3b, umgesetzt) | Änderungsmengen (Quelle der Ereignisliste), Details, Revisionen paginiert, Revision mit Snapshot, Diff, Vergleich beliebiger Revisionen, Abhängigkeiten, Verknüpfungen, Audit-Lesepfad, Filteroptionen (Abschnitt 5n) |
| `HistoryEventReadService` (H3b, umgesetzt) | gemeinsame Ereignisliste: Lesesicht, Keyset-Paginierung, Zusammenführung der Quellen (Abschnitt 5n) |
| `PublishHistoryReadService` (H3c1, umgesetzt) | Quelle „Publish-Läufe“ der Ereignisliste, Laufdetails, Veröffentlichungen je Revision, Publish-Filteroptionen (Abschnitt 5o) |
| `ZoneSyncReadService` (H3c1/H3c2, umgesetzt) | gemeinsamer gebündelter Faktenleser; intern `getZoneSyncFacts()` (H3c1); `getZoneSync()` und `listZoneSyncOverview()` als Kette Faktenleser → `ZoneSyncEvaluator` → `SyncViewPolicy` in einer Lesesicht (Abschnitt 5p) |
| `ZoneSyncEvaluator` (H3c2, umgesetzt) | reine Zustandsableitung T1–T16, Z0–Z12, P, Rückstände, Hinweise (Abschnitte 5o, 5p) |
| `SyncViewPolicy` (H3c2, umgesetzt) | rollenbezogene Projektion mit expliziten Feldlisten, Grundkatalogen und fail-closed-Validierung (Abschnitt 5p) |
| `ZoneDiscardService` (H4) | `plan()`, `discard(actor, zoneId, expectedHead)` |
| `ZoneRestoreService` (H5) | `plan()`, `apply()`, Wiederherstellen und neu verteilen |

Schnittstellenerweiterungen (additiv, bestehende Ergebnisfelder unverändert):
- `ZoneBuildBackend::validate(zoneId)` – Prüf-Rendering ohne Flag mit `renderHash`; `validateAndFlag()` bleibt.
- `PublishBackend::generateZone()` liefert zusätzlich `revisionNo`, `contentHash`, `renderHash`, `fileHash`, `serial`.
- `distributeZone()`, `distributeZoneConf()`, `cleanupOrphans()` liefern zusätzlich strukturierte Ergebnisse je
  `serverId`.
- Aufrufkontext (`HistoryContext`): Actor oder DynDNS-Konto-ID oder `system`, Operation, Kanal, Korrelation. Web-Adapter
  bleiben unverändert.

## 18. Meilensteine

| MS | Inhalt | Abnahmekriterien |
|---|---|---|
| **H1** | Bestandsaufnahme, Architektur (dieses Dokument) | Freigabe 18.11.2026; Merge dieses Dokuments |
| **H2a** | Schema, Migration 002 mit Skript, `SchemaCheck`, `ZoneStateSnapshot`, Baseline-CLI – **umgesetzt** (Abschnitt 5a, Tests `tests/history`) | Migration wiederholbar inkl. `--check`; alter Code mit neuem Schema lauffähig; Web-Golden identisch; keine Laufzeitänderung |
| **H2b** | `ZoneHistoryRecorder` in allen Schreibpfaden, Drift, Zonenlöschung, `history_dependencies` – **umgesetzt** (Abschnitt 5b, Migration 003, Tests `tests/history`) | R-H1–R-H9 nachgewiesen; Rollback ohne Rückstände; REPEATABLE READ (mit Snapshot-Isolation) und READ COMMITTED; Web-Golden identisch |
| **H2c** | `audit_events` für Operationen ohne DNS-Wirkung – **umgesetzt** (Abschnitt 5c, Migration 004, Tests `tests/history`) | keine Geheimnisse (Suchtest); atomar mit Fachänderung; RR und RC; Web-Golden identisch |
| **H2d** | Publish-Journal J1–J8, Hashes, strukturierte Zielergebnisse, `unknown` bei Reaktivierung – **umgesetzt** (Abschnitt 5d, Migration 005, Tests `tests/history`) | Fehlerinjektion (Registrierung, Ergebniseintrag, Prozessende); vollständige Publish-Regression auf ns1/ns2 (ok, partial, Abbruch, Cleanup-Fehler, Full Rebuild); `changed`/`bind_dirty` unverändert |
| **AS** | Fencing F1–F5, I-A1–I-A5, L3 nach E17, Serial-Wahl (E15/E16); Arbeitspakete AS0 (Vorprüfung, geprüft), AS1 (Agent-Fencing, umgesetzt, Abschnitt 5e), AS2 (Serial-Regel, L3), AS3 (Migration 006, umgesetzt, Abschnitt 5h), AS4 (AS4a Migration 007, umgesetzt, Abschnitt 5i; AS4b Core-Integration, umgesetzt, Abschnitt 5j), AS5 (Serial-Strategie, umgesetzt, Abschnitt 5k), AS6 (Einführung, abgenommen 04.12.2026, Abschnitt 5m), AS7 (Doku, Abschnitt 5m) – **abgeschlossen** mit der Abnahme von AS7 | Lock-Verlust mit zwei Verbindungen; veraltete Konfiguration/Cleanup; Neuanlage gleichen Namens; Agent-Neustart; Absturzsicherheit von H (F4) und fail-closed bei Persistenzfehlern (Fehlerinjektion je Datei- und Verzeichnisoperation); gestufte Einführung |
| **H3** | Historienoberfläche: Core-Read-Services (`ZoneHistoryReadService`, `ZoneSyncReadService`) **und** Weboberfläche mit Historienliste, Filtern, Detailansichten, Vorher-/Nachher-Vergleich, Berechtigungen und Paginierung. Arbeitspakete: H3a Konzeption (abgeschlossen), **H3b History Read Services (umgesetzt, Abschnitt 5n)**, **H3c1 Faktenleser und Publish History (umgesetzt, Abschnitt 5o)**, **H3c2 fachliche Zustandsableitung (umgesetzt, Abschnitt 5p)**, **H3d globale History-Oberfläche (umgesetzt, Abschnitt 5n, `docs/ui/H3D.md`)**, **H3e zonenbezogene Integration und Synchronisationsstatus (umgesetzt, zur Prüfung, `docs/ui/H3E.md`)**, H3f Abschlussabnahme | Berechtigung in derselben Anweisung, E10, Pagination, keine Geheimnisse; Oberfläche nach `docs/UI_GUIDELINES.md` und `docs/UI_ROLE_MATRIX.md`, Web-Golden für bestehende Seiten unverändert |
| **H4** | `ZoneDiscardService` unter Verwendung der lesenden Zustandsableitung aus H3c mit autoritativer Prüfung unter den vorgesehenen Sperren (E85 unverändert; eine Verschärfung braucht eine eigene Freigabe) | alle Sperrgründe; Race-Tests (Lock-Wait, Gegenprobe, Mutationsprobe); Discard nur aus `pending_clean` |
| **H4b** | Gruppen-Discard | Abhängigkeitshülle, Vorschau, Berechtigung für alle Zonen |
| **H5** | `ZoneRestoreService`, Wiederherstellen und neu verteilen | Serial monoton; DynDNS-/Systemrecords geschützt; Revalidierung; Rollback |

| **R** | Retention (eigener Meilenstein nach H5, nicht Teil von AS): drei unabhängig konfigurierbare Fristen für DNS-Revisionen mit Snapshots, Audit-Historie und Publish-Journal; Konfiguration und administrative Bereinigung ausschließlich für Admins über einen Core-Service | erhalten bleiben aktuelle Heads und nötige Snapshots, die letzten verifizierten Agent-Zustände, alle für die Serial-Strategie (E78) nötigen Referenzen (AS5, E143: Ermittlung über `SerialReferenceReader`, RET-S1; `zone_serial_references` vollständig) und die monotone Fencing-Token-Folge (`publish_runs` nie per `TRUNCATE`); Web, MCP und CLI nur als Adapter |

Reihenfolge: H2a → H2b → H2c (parallel zu H2b möglich) → H2d → AS → H3 → H4 → H4b → H5 → R.

Stand 08.12.2026: H2a–H2d und AS sind abgeschlossen; aus H3 sind H3a (Konzeption) abgeschlossen sowie H3b, H3c1, H3c2
und H3d umgesetzt; H3e ist umgesetzt und zur Prüfung vorgelegt. Verbleibende Roadmap unverändert: H3 (H3f nach gesonderter Freigabe),
H4 (Discard), H4b (Gruppen-Discard), H5 (Restore), R (Retention). Hinweis ohne Roadmap-Erweiterung: Die Weboberfläche
bietet keinen Einzelzonen-Publish (Abschnitt 5m).

## 19. Testumgebung und Teststrategie

- **ns1** (192.168.53.122: Oberfläche, MariaDB, BIND, Agent) und **ns2** (192.168.53.125: BIND, Agent) sind dedizierte
  Entwicklungs- und Testmaschinen des Projekts, keine externen Produktivsysteme. Kontrollierte schreibende Tests,
  Migrationen und Fehlersimulationen sind im freigegebenen Auftragsrahmen zulässig; vorher Sicherung und Rückbau
  festlegen.
- Lesend erhobener Stand 18.11.2026: MariaDB 11.8.6, `transaction_isolation = REPEATABLE-READ`,
  `innodb_snapshot_isolation = 1`, `wait_timeout = 28800`; BIND 9.20.24, beide Server `type master`,
  `allow-transfer { none; }`; Zonendateien beider Server byte-identisch, Datei-, geladene und DB-Serial je Zone
  gleich; Agent-sudoers nur `rndc reload` und `rndc status`.
- Teststufen: rein (Kanonisierung, Hash-Verträge, Diff, Sperrgründe, RFC 1982) → isolierte Datenbanken unter beiden
  Isolationsstufen → Fehlerinjektion → deterministische Nebenläufigkeit mit nachgewiesenem Lock-Wait, Gegenprobe und
  Mutationsprobe → Web-Golden (`tests/ui`) → Integration auf ns1/ns2.

## 20. Entscheidungsregister

| ID | Entscheidung | Status |
|---|---|---|
| E1 | Variante C (Hybrid) | freigegeben (H1) |
| E2 | additive Erweiterung `PublishBackend`/`ZoneBuildBackend` | freigegeben (H1) |
| E3 | Baseline `unverified`; Ausgangsbestimmung lazy, Full Rebuild optional, Abgleich nach AS | freigegeben (H1) |
| E4 | Berechtigung Discard/Restore | entschieden 19.11.2026: Admin alle Zonen; zoneadmin Discard und normales Restore nur bei Schreibrecht; Gruppen-Discard nur bei Schreibrecht für alle Zonen; Wiederherstellen und neu verteilen bei `partial`/`unknown` nur Admin; Prüfung im Core (Präzisierung E85) |
| E5 | Gruppen-Discard als eigener Meilenstein H4b | freigegeben (H1) |
| E6 | Discard nur mit AS-geschützten Bestätigungen (kein `legacy`) | freigegeben (H1) |
| E7 | Vorher-Prüfung in jeder Fachtransaktion | freigegeben (H1) |
| E8 | keine automatische Löschung; Retention später | entschieden 18.11.2026 |
| E9 | keine Client-IP in Historie, Audit und Journal | freigegeben (H1) |
| E10 | Akteursnamen für zoneadmin nur in berechtigten Zonen | entschieden 18.11.2026 |
| E11 | Restore ohne Serverzuweisung; keine Wiederherstellung gelöschter Zonen | freigegeben (H1) |
| E12 | Journal: Registrierung vor Seiteneffekt, Lese-Regel `unknown` (ersetzt „unrecorded“) | freigegeben (H1) |
| E13 | AS vor Freischaltung von Discard | freigegeben (H1) |
| E14 | Discard bei Server-, Zuweisungs- und DynDNS-Änderungen gesperrt | freigegeben (H1) |
| E15/E16 | Serial-Strategie und Migration der Spalte `zones.soa_serial` | entschieden 19.11.2026 als E78/E79 (Umsetzung AS5/AS3) |
| E17 | L3 über autoritative SOA-Abfrage an den lokalen BIND, keine sudoers-Erweiterung | entschieden 18.11.2026 |
| E18 | Migration 002 nur mit den vier Grundtabellen; weitere Tabellen in den zugehörigen Meilensteinen | freigegeben (H2a) |
| E19 | Spaltentypen der Grundtabellen (Abschnitt 5a), keine FKs auf Fachtabellen | freigegeben (H2a) |
| E20 | `content_hash` als Primärschlüssel der Snapshots, keine separate `snapshot_hash`-Spalte | freigegeben (H2a) |
| E21 | Snapshot-Vertrag `zs1` | freigegeben (H2a) |
| E22 | Diff über Inhaltsschlüssel als Multimenge | freigegeben (H2a) |
| E23 | Snapshot-Leser mit ausschließlich sperrenden Lesevorgängen nach `zones` X | freigegeben (H2a) |
| E24 | Baseline-CLI: Try-Lock, je Zone eigene Transaktion, wiederholbar, ohne angenommenen Veröffentlichungsstand | freigegeben (H2a) |
| E25 | `SchemaCheck` prüft die Grundtabellen vollständig, fail-closed für Login | freigegeben (H2a) |
| E26 | Migrationsskript: vollständiger Struktur-Preflight vor der ersten DDL; technischer Abbruch mit deterministischem Wiederanlauf | freigegeben (H2a, mit Präzisierung) |
| E27 | Rückweg: Code-Rollback ohne Löschen der History-Daten; `DROP TABLE` nur als freigegebene Sondermaßnahme | freigegeben (H2a, mit Präzisierung) |
| E28 | ns1: Migration und Baseline nach isolierten Tests, mit Sicherung und Rückweg; ns2 unverändert | freigegeben (H2a) |
| E29 | Recorder in zwei Phasen: `beginZones()` nur sperrend lesend, `finish()` schreibt unmittelbar vor dem Commit; `close()` im `finally` | freigegeben (H2b) |
| E30 | `HistoryContext` (Akteur, Kanal, Operation, Korrelation); Label aus der gesperrten `users`-Zeile; Services erzeugen Kontext und Recorder, Konstruktoren unverändert | freigegeben (H2b) |
| E31 | Änderungsmengen erst mit der ersten Revision; Akteur und `history.drift` je Transaktion, gleiche Korrelation | freigegeben (H2b) |
| E32 | Revisionsregeln `create`/`change`/`delete`/`drift`, `diff_summary`, `tracking` unverändert | freigegeben (H2b) |
| E33 | `ZoneSnapshotStore`: nicht sperrende Existenzprüfung; Duplicate-Key-Pfad mit Payload-Vergleich, nach 1020 fail-closed ohne Weiterarbeit | freigegeben (H2b, mit Präzisierung) |
| E34 | Sperr- und Lesereihenfolge (Abschnitt 5b); Zonenliste der Serveränderung vor der Transaktion | freigegeben (H2b) |
| E35 | Lazy-Baseline vor der Fachtransaktion ohne Gap-Sperre; fehlender Head in der Fachtransaktion ⇒ Rollback; Präzisierung R-H2 | freigegeben (H2b, mit Präzisierung) |
| E36 | Abgleich gelöschter Zonen per CLI (`--reconcile`) | freigegeben (H2b) |
| E37 | Migration 003 `history_dependencies` | freigegeben (H2b) |
| E38 | AutoPTR: eigene Änderungsmenge mit Korrelation; Abhängigkeit nur bei `created` | freigegeben (H2b) |
| E39 | Wächter im `ZoneBuildBackend`, Bindung an Verbindung und Transaktion per Savepoint, explizite Freigabe; statische Prüfung | freigegeben (H2b, mit Präzisierung) |
| E40 | Fehler der Historie als bisherige Fehlercodes, keine neuen Web-Verträge | freigegeben (H2b) |
| E41 | Web-Golden mit Reset der History-Tabellen; History-Erwartungen in der Pfadsuite | freigegeben (H2b) |
| E42 | Tests in isolierten Datenbanken; ns1 mit festgelegtem Rückbau, ohne Publish All; Historie append-only (E8); ns2 unverändert | freigegeben (H2b, mit Präzisierung) |
| E43 | Audit-Umfang: Zonenmetadaten, Server (inkl. Reload), DynDNS-Konten, Benutzer und Zuweisungen; nicht: Records, DynDNS-API, Publish, Login, Monitoring | freigegeben (H2c) |
| E44 | Abgrenzung Revision (DNS-Inhalt `zs1`) und Audit (Verwaltungsfelder); kein doppelter DNS-Inhalt | freigegeben (H2c) |
| E45 | Tabelle `audit_events` mit NULL-sicheren CHECKs, `seq` NOT NULL und UNIQUE je Änderungsmenge | freigegeben (H2c, mit Präzisierung) |
| E46 | Migration 004 mit Skript, `SchemaCheck` fail-closed | freigegeben (H2c) |
| E47 | `AuditRecorder`: Name beim Öffnen, Pufferung, `finish()` vor Commit, Savepoint-Bindung bzw. die des `ZoneHistoryRecorder` | freigegeben (H2c, mit Präzisierung) |
| E48 | `AuditPolicy`: Whitelist, Typprüfung, Kennzeichen, Längengrenzen, Schwärzung von Freitext; Infrastruktur-IPs zulässig (Q1) | freigegeben (H2c, mit Präzisierung) |
| E49 | Gemeinsame Änderungsmenge bei Mischoperationen, genau eine neue bei reinen Verwaltungsänderungen | freigegeben (H2c, mit Präzisierung) |
| E50 | Vorher-Werte und DNS-Relevanz von Serveränderungen aus gesperrtem Stand; kontrollierter Abbruch `topology_locked` | freigegeben (H2c, mit Präzisierung) |
| E51 | BIND-Reload: Nachtrag in eigener Transaktion, Ergebnis unverändert, Kennzeichen `audit = failed` und Protokollzeile (Q2 b) | freigegeben (H2c) |
| E52 | Audit-Fehler als bisherige Fehlercodes, keine neuen Web-Verträge | freigegeben (H2c) |
| E53 | Kaskadenzähler der Zonenlöschung (sperrend gezählt) | freigegeben (H2c, Q3) |
| E54 | Invarianten R-A1–R-A8; Tests RR/RC, Fehlerinjektion, Mutationsproben, Web-Golden; ns1 ohne echten BIND-Reload als Pflicht (Q6) | freigegeben (H2c) |
| E55 | Migration 005 nur mit den vier Journaltabellen; keine Agent-Verifikationsfelder vor AS (Q6) | freigegeben (H2d) |
| E56 | Tabellen des Journals mit NULL-sicheren CHECKs, Revisionsbezug per FK auf `zone_revisions`, Akteurskontext (Q2) | freigegeben (H2d) |
| E57 | `PublishLedger` mit Autocommit-Rolle und genau einer transaktionalen Methode (`registerAttempt`, Lauf-Token, Sperrennachweis) | freigegeben (H2d) |
| E58 | J6 und J1 unter dem Lock vor jedem Seiteneffekt; Fehler als bestehender Status `exception` (Q7) | freigegeben (H2d) |
| E59 | Versuch und Zielzeilen in der Generator-Transaktion vor dem Serial-Commit | freigegeben (H2d) |
| E60 | Hash-Verträge zs1/rh1/file/conf; `zone_file_render()` als byte-identische Extraktion | freigegeben (H2d) |
| E61 | Revisionsbezug nur bei identischem Head-Inhalt (head/head_mismatch/no_head) | freigegeben (H2d) |
| E62 | Verteilung an die registrierte Zielmenge, Datei nur mit registriertem `file_hash` | freigegeben (H2d) |
| E63 | Einordnung ok/rejected/failed/unknown (Cleanup partial), Timeout ⇒ unknown (Q3); operative Auswertung unverändert | freigegeben (H2d) |
| E64 | J4 je Antwort; Schreibfehler nur im Bericht und als Logzeile (Q4) | freigegeben (H2d) |
| E65 | Versuchsergebnis = operativer Ausgang, keine L2/L3-Bestätigung; vor AS nur `legacy` | freigegeben (H2d, Präzisierung 4) |
| E66 | Cleanup-Vorregistrierung; Fehler ⇒ kein Cleanup (bestehender Wiederholungsweg); nur Zähler (Q5) | freigegeben (H2d) |
| E67 | J4a über bedingte Übergänge, statisch und dynamisch nachgewiesen; kein Trigger (Q8) | freigegeben (H2d) |
| E68 | Lese-Regel J5: nicht nachweisbar lebendig ⇒ unknown | freigegeben (H2d, Präzisierung 3) |
| E69 | J6 in eigener kurzer Transaktion, nie für einen Lauf mit gehaltener Laufsperre | freigegeben (H2d) |
| E70 | Reaktivierung über Audit-Ereignis und Wasserstand statt Journal-Schreibzugriff aus der Fachtransaktion | freigegeben (H2d) |
| E71 | Lauf-ID als künftiger Fencing-Token, keine AS-Vorwegnahme | freigegeben (H2d) |
| E72 | Web-Verträge unverändert; Abweichungen nur unter Fehlerinjektion | freigegeben (H2d) |
| E73 | Laufeigene Advisory-Sperre als Identitätsnachweis (Neustart, Verbindungs-ID-Wiederverwendung); Testumgebung isoliert (Q1) | umgesetzt (H2d, Präzisierungen 1 und 3) – zur Bestätigung im Review |
| E74 | Eigene Fencing-Domäne je Installation; der Agent prüft Anfrage- und gespeicherte Domäne gegen seine lokal konfigurierte Domäne; Core-Prüfung DB ↔ Web-Konfiguration zusätzlich (AS4); Schutzgrenze: vollständiger Installationsklon nicht erkennbar (Abschnitt 5e) | umgesetzt (Agent AS1; Core AS4b, Abschnitt 5j: vor J6/J1, Admin-CLI `init-domain`) |
| E75 | `system/control reload` ohne Fencing, unter demselben `flock` | entschieden (AS1) |
| E76 | L3 im Agenten nach dem Reload mit begrenztem Polling, zusätzlich periodisch im Monitoring | entschieden; Polling umgesetzt (AS2b: nur `conf_sync` und `zone_cleanup`, Fenster 10 s, gemeinsames Budget je Cleanup); Monitoring umgesetzt (AS4b, `zone_verify`, Abschnitt 5j) |
| E77 | Reload-Fehler oder `not_loaded` ⇒ Ziel nicht veröffentlicht, Zone bleibt ausstehend; **Timeout ⇒ immer `unknown`** (nie `not_loaded`/`rejected`), Zone unbestätigt und ausstehend bis zur tatsächlichen Verifikation | entschieden, Umsetzung AS2/AS4 |
| E78 | Serial-Wahl nach RFC 1982 vollständig (Abstand 2³¹ undefiniert ⇒ nicht größer), Referenzmenge aus DB-Serial, bestätigten, zuletzt verifizierten und gemeldeten Serials je Zone und Server; keine numerische Sortierung; sonst Sperre `serial_unresolvable` | entschieden (= E15); umgesetzt (AS5, Abschnitt 5k, präzisiert durch E129–E153) |
| E79 | `zones.soa_serial` → `INT UNSIGNED` | umgesetzt (AS3, Abschnitt 5h) |
| E80 | Agent: fehlende Zonendatei ⇒ Installation unter gültigem Fencing; lesbar, aber ungültig ⇒ kontrollierter Reparaturpfad (nur mit ausdrücklichem Kennzeichen aus einer Admin-Core-Operation); nicht lesbar ⇒ fail-closed; kein Überschreiben unbekannter Zustände | umgesetzt (AS2a, präzisiert durch E103: fehlende Datei nur bei nachweislich nicht konfigurierter und nicht ausgelieferter Zone bzw. gegenüber der ausgelieferten Serial) |
| E81 | Agent senkt H nie; kein API-Reset; lokale CLI nur `init` (ohne H) und `raise`; nach DB-Restore kontrollierter Abgleich durch den Core (AS4) | umgesetzt (CLI AS1; Core-Abgleich vor J6/J1 und `fence_admin-cli.php raise-runs` AS4b, Abschnitt 5j) |
| E82 | Modi `off` → `observe` → `enforce`, unbekannter Wert fail-closed; Einführung zuerst auf ns2. **Geändert durch E118:** `off` nur noch ausdrücklich, kein Standardwert | entschieden; umgesetzt (AS1); geändert (AS2a, E118) |
| E83 | Core prüft vor jedem Agentaufruf Publish-Lock und Laufsperre, sonst Abbruch | umgesetzt (AS4b, `PublishJournal::beforeAgentCall`, Ziel `run_lock_lost`, Abschnitt 5j) |
| E84 | `fsync` auch für Zonen- und Konfigurationsdateien | entschieden; umgesetzt (AS1) |
| E85 | Discard unveröffentlichter Änderungen (Admin; zoneadmin nur berechtigte Zonen; ohne L3, sofern seit P kein möglicherweise verteilter Versuch existiert) und Restore veröffentlichter oder möglicherweise verteilter Revisionen (Admin alle, zoneadmin berechtigte Zonen; `partial`/`unknown` nur Admin) sind getrennte Core-Vorgänge; Restore veröffentlicht nie selbst und löst nie Publish All aus (ersetzt die Empfehlung zu E4) | entschieden, Umsetzung H4/H5 |
| E86 | Absturztests per dm-flakey | entschieden; umgesetzt (AS1) |
| E87 | `zone_server_verification` als retentionsfeste Tabelle des letzten Stands | umgesetzt (AS3, Abschnitt 5h; Schreibregeln und Ordnungsvertrag AS4b, `ServerVerificationStore`, Abschnitte 5i/5j) |
| E88 | AS-PRs nacheinander | entschieden |
| E89 | Verzeichnis-`fsync` nativ in PHP (`fopen($dir, 'r')`), kein `sync`-Ersatz | entschieden (AS0); umgesetzt (AS1) |
| E90 | Write-ahead-Fehlermarke: dauerhaft vor jeder Änderung von H, Entfernen erst nach vollständiger Persistenz; Aufheben nur lokal per CLI | entschieden (Präzisierung AS1); umgesetzt |
| E91 | L3-Auswertung über Status, `aa` und Owner, nie über den Exit-Code von `dig` | umgesetzt (AS2a, E105) |
| E92 | Nachweis der Entfernung (AS2b): `still_served` ⇔ autoritative SOA der Zone; `absent` ⇔ Reload im selben Aufruf mit Exit-Code 0, K = nein (E115) und D = not_auth (E105: Antwort aus der konfigurierten Elternzone bzw. REFUSED mit erfolgreicher Kontrollabfrage, E116); sonst `unknown`. REFUSED allein ist kein Nachweis (gemessen: `allow-query` einer geladenen Zone liefert REFUSED wie eine entfernte) | umgesetzt (AS2b, Abschnitt 5g) |
| E93 | Globales `rndc reload`; dessen Exit-Code nur für Befehlskanal und Konfiguration | entschieden (AS0) |
| E94 | `named-checkzone` mit Exit-Code; Existenz und Lesbarkeit vorher in PHP | umgesetzt (AS2a, `observe`/`enforce`; `off` unverändert) |
| E95 | `fsync` in allen Modi. Ausdrücklich `off` (seit E118; vorher auch ein fehlender Schlüssel) ist im Normalbetrieb und in allen bisherigen Fehlerpfaden beobachtbar identisch zum bisherigen Agenten (Golden G01); abweichend ausschließlich in Fehler- bzw. Inkonsistenzfällen, und zwar abschließend: gescheitertes `fsync` (E95), Lesefehler des Konfigurationsverzeichnisses (E96), vorhandene oder nicht prüfbare Fehlermarke (E97, E99), unvollständige Auflistung, verkürzt gelesene `zones.conf` und verwaiste Include-Zeile (E98), nicht prüfbare Existenz einer Sicherungs- oder Bestandsdatei (E99), fehlende PHP-Erweiterung `posix` (E100) | umgesetzt (AS1) – akzeptiert |
| E96 | Befund S43: `listConfFiles()` (glob-Liste, Lesefehlererkennung über `scandir()` und Abgleich) in `conf_sync` und `zone_cleanup`; Lesefehler des Konfigurationsverzeichnisses führen in die bestehenden Fehlerpfade statt zu einer leeren Liste (Verhaltensänderung nur im Fehlerfall); ergänzt durch E98 (gleichartige Verkürzung beider Durchläufe), einzeln nachgewiesen durch L7/L8 | umgesetzt (AS1) – akzeptiert |
| E97 | Klarstellung E90/E95 (Review AS1): Modi steuern nur die Fencing-Prüfung; Fehlermarke sperrt alle drei schreibenden Endpunkte in jedem Modus (auch `off`); Integritätsfehler von H (unlesbar/ungültig/nicht prüfbar, Persistenzfehler) brechen auch in `observe` ab; in `off` lesen und schreiben die schreibenden Endpunkte H nicht, geprüft wird nur die Fehlermarke (`system/status` liest H in `off` nur zur Anzeige bei gemeldeter Fehlermarke); `fsync`-Fehler modusunabhängig; `system/status` meldet die Marke auch in `off` | umgesetzt (AS1, Nachtrag) |
| E98 | Vollständigkeit der Auflistung (Review AS1, S43-Ergänzung): bisherige `zones.conf` nur vollständig gelesen (Länge = `fstat`), jedes bisherige Include muss erhalten bleiben (Cleanup: außer selbst erkannten Verwaisten), sonst `listing_incomplete` ohne Änderung und Reload. Verwaiste Include-Zeilen sperren `conf_sync` und `zone_cleanup` fail-closed (`zone_sync` scheitert dann bereits am bestehenden `named-checkconf`-Preflight), bis sie nach `AGENT_FENCING.md` Abschnitt 6 bereinigt sind: benötigte Zone durch erneute Veröffentlichung (Selbstheilung über `conf_sync` dieser Zone) bzw. Vorlage, nicht benötigte Zone durch Entfernen der Zeile unter der Agent-Sperre; BIND bedient währenddessen den zuletzt geladenen Stand | umgesetzt (AS1, Nachtrag) – akzeptiert |
| E99 | Nicht prüfbare Existenz (Review AS1, Nachtrag): `file_exists()` liefert bei jedem `stat`-Fehler „nicht vorhanden“ (nachgewiesen). `pathState()` unterscheidet über `posix_access()` und `errno` vorhanden / nicht vorhanden (nur ENOENT) / nicht prüfbar; „nicht prüfbar“ gilt fail-closed: Fehlermarke ⇒ vorhanden (alle Modi), H ⇒ `fence_invalid`, Sicherung von `<zone>.conf`/`zones.conf` ⇒ Abbruch ohne Änderung, Rollback und Entfernen verwaister Dateien ⇒ nie als entfernt gewertet; ohne `posix` kein Rückfall (E100) | umgesetzt (AS1, Nachtrag) – akzeptiert |
| E100 | `ext-posix` ist verbindliche Agent-Voraussetzung (Abnahme AS1): ohne sie lehnt `agentFenceCheck()` in jedem Modus jeden schreibenden Aufruf mit `agent_requirement_missing` (503) ab, `pathState()` liefert „nicht prüfbar“ (kein Rückfall auf `file_exists()`), `system/status` meldet `requirement_missing` auch in `off`, die CLI verweigert; README und `AGENT_FENCING.md` nennen die Voraussetzung | umgesetzt (AS1, Abnahme) |
| E101 | Modi: AS2-Prüfungen und -Angaben nur in `observe`/`enforce`; `off` unverändert (E95); in `observe` Serial-Gründe `would_reject`, Zustandsfehler abgelehnt | umgesetzt (AS2a) |
| E102 | RFC 1982 mit vier Ergebnissen `newer`/`older`/`equal`/`undefined` (Abstand 2³¹ nie älter oder neuer), strenges Parsen, Vektordatei `tests/rfc1982_vectors.json` als normative Ergänzung | umgesetzt (AS2a) |
| E103 | Vorher-Prüfung in `zone_sync` nach der Matrix in Abschnitt 5f (Datei × K × D), Reparaturkennzeichen nur für ungültige lesbare Dateien (Zeilen 8, 11), nie über SERVFAIL | umgesetzt (AS2a) |
| E104 | `effect` = nachgewiesene lokale Wirkung; `rollback` nur bei versuchtem Rollback; Vorwärtsstrategie ohne Rollback nach einem Reload-Versuch; Cleanup-Ergebnis je Zone mit Vorrangregel | umgesetzt (AS2a) |
| E105 | Ausgelieferter Zustand über `dig` mit strengem Parser; served / not_auth (Elternzone bzw. REFUSED mit Kontrollabfrage) / unknown (SERVFAIL, Timeout, Widerspruch zu K) | umgesetzt (AS2a) |
| E106 | Polling nur in `conf_sync` (10 s) und `zone_cleanup` (10 s gemeinsam), nacheinander, höchstens eine Kontrollabfrage je Runde | umgesetzt (AS2b) |
| E107 | `verified` = autoritative SOA mit der Serial der verwalteten Datei bei K = ja; belegt Serial-Übereinstimmung, nicht Inhaltsgleichheit; ändert nie den HTTP-Status | umgesetzt (AS2b) |
| E108 | `zone_sync` ohne Polling; Nachverifikation einer neuen Zone über `conf_sync` | umgesetzt (AS2b) |
| E109 | Lesender Endpunkt `zone_verify` | umgesetzt (AS4b: eine Runde ohne Polling unter `LOCK_SH`, nur `observe`/`enforce`, Abschnitt 5j) |
| E110 | RFC-1982-Klasse im Core | umgesetzt (AS5, `SerialNumber`, Vektoren `rfc1982-v1`) |
| E111 | Aufteilung AS2a (Grundlage, Schutz) / AS2b (Polling, Nachverifikation, E92); AS2b nur mit AS2a-Bausteinen | entschieden |
| E112 | Tests gegen die installierten BIND-Instanzen und Agenten auf ns1/ns2; keine zusätzliche BIND-Testumgebung; Fixtures ohne eigenen DNS-Server zulässig (`CLAUDE.md` §5) | entschieden |
| E113 | Klassifizierung nach HTTP × Agent-Status × `effect` (Tabelle Abschnitt 5f); ohne `effect` unverändert E63; operative Auswertung unverändert | umgesetzt (AS2a) |
| E114 | Fehlerinjektion mit dem Agent-Code des Commits (`php -S`, `strace`) gegen das echte `/etc/bind` und den installierten `named` | umgesetzt (AS2a-Tests) |
| E115 | Konfigurationsnachweis K über `named-checkconf -l` und `-px` (nie `-p` ohne `-x`); nicht unterstützte Kontexte (Views, `allow-new-zones`, NZD/NZF in `directory` und `new-zones-directory`, Catalog-Zonen, DLZ, `in-view`) und abweichende Zonenzahl ⇒ unbestimmbar; Zonenzahl nur Widerspruchsindikator; verwalteter Dateipfad eindeutig | umgesetzt (AS2a) |
| E116 | Kontrollzone (`l3_control_zone`, Standard `localhost`) als Betriebsvoraussetzung, Anzeige in `system/status` | umgesetzt (AS2a) |
| E117 | Absolute Frist je Agent-Aufruf (TW = Beginn + 24 s), Obergrenzen je Prozess, eigene Prozessgruppe, SIGTERM/SIGKILL ohne verwaiste Prozesse, Sperre mit Frist (Reserve vor jedem Sperrversuch geprüft); gilt in `observe`/`enforce` für `zone_sync`, `conf_sync`, `zone_cleanup` und `system/status` (`status_timeout`) | umgesetzt (AS2a, Review-Korrektur) |
| E118 | `fencing_mode` ist Pflichtangabe: nur ein ausdrücklich gesetztes `off` erlaubt den bisherigen Ablauf; ein fehlender Schlüssel oder ein unbekannter Wert ⇒ `zone_sync`, `conf_sync`, `zone_cleanup` und `system/status` brechen früh mit 503 `fence_misconfigured` ab (Vorrang wie bisher: `agent_requirement_missing`, `fence_fault`), ohne externen Prozess und ohne Änderung; kein stiller Rückfall. Ändert E82 und E95. Upgrade: bestehende Installationen setzen **vor** dem Update `'fencing_mode' => 'off'` (README, `AGENT_FENCING.md` Abschnitt 9) | entschieden (Maintainer, Option B), umgesetzt (AS2a) |
| E119 | Polling und Nachverifikation unter der Agent-Sperre; Freigabe erst danach | umgesetzt (AS2b) |
| E120 | Fenster min(Reload-Ende + 10 s, TW − 1 s); Runden sofort, dann 50 ms verdoppelt bis 500 ms; Abschnittsfrist für jeden Prozess der Verifikation; Vorabnachweis im Cleanup nur ab 20 s Restzeit mit Abschnittsfrist TW − 10 s und erneuter Prüfung (≥ 9 s) danach, sonst `budget_exhausted`; Sperrreserve (8 s) und Prozessobergrenzen unverändert; Ende-zu-Ende-Reserve zum cURL-Timeout als Risiko dokumentiert | umgesetzt (AS2b; 20 s nach Freigabe statt vorgeschlagener 18 s) |
| E121 | `conf_sync`: Matrix Abschnitt 5g mit R1–R4; K und F nur bei vorübergehendem Grund erneut (M1: Zonenzahl nach dem Reload sofort korrekt); `file_sha256` und Rohwerte; kein Feld `cmp` | umgesetzt (AS2b) |
| E122 | Gescheiterter Reload: `conf_sync` ohne DNS-Abfrage; Cleanup eine Runde nur mit SOA-Abfrage (`still_served` möglich, `absent` nie, keine Kontrollabfrage) | umgesetzt (AS2b) |
| E123 | Zonennamen im Cleanup nur aus eindeutigem Konfigurationsnachweis vor der Änderung; keine Ableitung aus dem Dateinamen | umgesetzt (AS2b) |
| E124 | Cleanup-Matrix Abschnitt 5g; `absent` endgültig (R3); Kontrollzonen-Speicher nur in derselben Runde und für denselben Nachweis | umgesetzt (AS2b) |
| E125 | Antwortvertrag nur additiv; HTTP-Status, `message`, `effect`, Klassifizierung unverändert; Core wertet erst ab AS4 aus | umgesetzt (AS2b) |
| E126 | Tests: rein, Ersatzprogramme ohne BIND, Live gegen den installierten `named` auf ns2, Mutationsproben, AS1-/AS2a-Regression, `off`-Vergleich, Stufentest über den installierten Core | umgesetzt (AS2b) |
| E127 | Messung M1 (Verzögerung von Zonenzahl, K und D nach dem Reload) vor der Implementierung | durchgeführt 20.11.2026 (Abschnitt 5g) |
| E128 | Folgepaket: AS2a-`zone_sync` (und AS2b) lehnen Zonennamen mit Großbuchstaben bzw. abschließendem Punkt fail-closed ab bzw. verifizieren sie nicht (normalisierter Name ↔ verwalteter Pfad) | umgesetzt (Abschnitt 5l, E154–E157) |
| E129 | (D1) Referenzmodell je Paar (normalisierter Name × Server) mit Bestandteilen F/D, Klassen Anker/möglich/Konflikt/additiv/angenommen/Admin/ungeordnet und Ablöseregeln S1–S5; verbindlich nur für aktuelle Ziele zuzüglich zonenweiter Referenz | umgesetzt (AS5, Abschnitt 5k) |
| E130 | (D2) Auswahl K → RFC-Nachfolger → `serial_unresolvable`, ohne Sortierung, abschließende Prüfung gegen jede Referenz | umgesetzt (AS5) |
| E131 | (D3) Serial 0 gültig, nie übersprungen | umgesetzt (AS5) |
| E132 | (D4) keine Live-Abfrage vor dem Publish; Schutzgrenzen und Abgleichverfahren | umgesetzt (AS5; Verfahren `AGENT_FENCING.md` Abschnitt 10) |
| E133 | (D5) Werte ehemaliger Zielserver desselben normalisierten Namens bleiben bindend; Sperren (offene Blöcke) nur für aktuelle Ziele, bei Wiederzuweisung wieder wirksam; Paare ohne aktuelle Zone ruhend; `absent` setzt nur D = ∅ (präzisiert im Review AS5, Punkt 2: zuvor „Nicht-Ziele ruhend“) | umgesetzt (AS5) |
| E134 | (D6) Sperren als bestehender `generation_failed` | umgesetzt (AS5) |
| E135 | (D7) Admin-Status lesend, Erfassung nach E145 | umgesetzt (AS5) |
| E136 | (D8) zentraler Auswahlpunkt im Generator; Publish nur mit Journal (G1/G2) | umgesetzt (AS5) |
| E137 | (D9) `registerAttempt` weist nicht neuere Serial ab | umgesetzt (AS5) |
| E138 | (D10) Vektordatei `serial-policy-v1`, `rfc1982-v1` unverändert | umgesetzt (AS5) |
| E139 | (D11) Kalenderdatum aus der Uhr des Webservers | umgesetzt (AS5) |
| E140 | (D12, revidiert) Migration 008 mit genau einer neuen Tabelle; bestehende Tabellen unverändert | umgesetzt (AS5) |
| E141 | (D13) Abnahmestufen 1–4; Stufen 2–4 gesondert freizugeben | Stufe 1 umgesetzt (AS5); Stufen 2–4 in AS6 abgenommen (S3, S4, S6; Abschnitt 5m) |
| E142 | (D14) E128 und B-M1-1 außerhalb von AS5 | entschieden |
| E143 | (D15) Retentionsschutz über `SerialReferenceReader` (RET-S1) | entschieden, Umsetzung Meilenstein R |
| E144 | (D16) nicht sicher geordnete Ereignisse lösen nie ab, auch bei unbestimmbarem Messzeitpunkt | umgesetzt (AS5) |
| E145 | (D17) administrative Referenzen nur hinzufügend mit Audit; kein Override | umgesetzt (AS5) |
| E146 | (D18) Legacy-Auslieferung nur angenommen; Ablösung nach D18 | umgesetzt (AS5) |
| E147 | (D19) zonenweite Referenz: DB-Serial und zuletzt registrierter Versuch unter dem Namen | umgesetzt (AS5) |
| E148 | (D20) `zone_serial_references` mit Spiegelung in der Store-Transaktion und Deduplizierung nur ohne Zwischenereignis | umgesetzt (AS5) |
| E149 | (D21) Rohwerte aus `unknown` additiv, R1 bei gescheitertem Reload als F-Anker, S3 je Bestandteil, `not_auth` nur bei K = nein | umgesetzt (AS5) |
| E150 | (D22) Write-ahead (Laufmarke, intent), Verlustmarke, Laufabbruch, Lückenerkennung | umgesetzt (AS5) |
| E151 | (D23) `order_certain` für verspätete bzw. verworfene Messungen | umgesetzt (AS5) |
| E152 | (D24) betriebliche Publish-Sperre über fehlende `FENCE_DOMAIN` | umgesetzt (AS5, `AGENT_FENCING.md` Abschnitt 10) |
| E153 | (D25) Umsetzung von D17 und D18 nach dem abschließenden Nachtrag | umgesetzt (AS5) |
| E154 | (E128) `dnsZoneConfigState()` prüft gegen den übergebenen verwalteten Pfad derselben Zone (`dnsIsManagedPathOf`) | umgesetzt (E128) |
| E155 | (E128) Ein verwalteter Pfad je Prüfsequenz (Dateizustand und K) in `dnsPreTransferCheck`, `verifyLoaded`, `verifyLoadedOnce` | umgesetzt (E128) |
| E156 | (E128) Namen verwaister Dateien über genau eine Zonenanweisung mit `file` = `db.<base>` und K gegen diesen Pfad; E123 bleibt | umgesetzt (E128) |
| E157 | (E128) Verwaltete Kontrollzone unabhängig von Schreibweise und abschließendem Punkt erkannt; Konfigurationsverzeichnis nicht lesbar ⇒ verwaltet | umgesetzt (E128) |
| E158 | Neue Zonennamen ohne abschließenden Punkt (`validateZoneInput`, nur Neuanlage, auch Reverse-Präfix); Großbuchstaben zulässig; Altbestand unverändert | umgesetzt (E128-PR, getrennt dokumentiert) |
| E159 | (E128, Review, Nachreview) Cleanup in observe/enforce: Kandidaten nach Vorabnachweis (Regeln a/b, unvollständige Referenzen ⇒ behalten), zones.conf aus der bisherigen Include-Liste, Entfernungsnachweis am nachgestellten Endzustand (E160–E164); sonst alles behalten (409 `orphan_unresolved` bzw. `cleanup_incomplete`) | umgesetzt (E128) |
| E160 | Sentinel am ursprünglichen Pfad, Wiederherstellungsbereich mit BIND-ungültigen Sicherungen und Journal, Festschreibpunkt vor dem Löschen | umgesetzt (E128-PR) |
| E161 | Vollständiger Vergleich der effektiven Konfiguration ohne Maskierung, nur im Speicher | umgesetzt (E128-PR) |
| E162 | Dateiidentität (Symlink, Hardlink, Eigentümer) vor dem Ersetzen ermittelt und im Nachweis geprüft | umgesetzt (E128-PR) |
| E163 | Wiederherstellung unterbrochener Cleanups unter der Agent-Sperre in allen Modi, fail-closed bei nicht eindeutigem Zustand | umgesetzt (E128-PR) |
| E164 | Kandidatenbezogene Zuordnung eindeutiger Sentinel-Fehler, sonst alle behalten | umgesetzt (E128-PR) |
| E165 | (B-M1-1) Begrenzte erneute Beobachtung der Vorher-Prüfung von `zone_sync` bei vorübergehendem Grund (AS2b-Polling, frischer Nachweis und eigene Abfrage je Runde, Entscheidung aus derselben letzten Runde, Matrix E103 unverändert) | umgesetzt (B-M1-1) |
| E166 | (B-M1-1) Abschließende Liste vorübergehender Gründe (Abschnitt 5f); `rndc status` nicht auswertbar bzw. Exit-Code ≠ 0, `connection_refused`, Serial-Entscheidungen nie | umgesetzt (B-M1-1) |
| E167 | (B-M1-1) Fenster min(Beginn + 6 s, TW − 10 s), Abschnittsfrist für die Wiederholungen, sonst eine Runde | umgesetzt (B-M1-1) |
| E168 | (B-M1-1) `serial_check.rounds` und `serial_check.elapsed_ms` (additiv) | umgesetzt (B-M1-1) |
| B-M1-1 | Befund: Während BIND eine große Zone lädt, können Abfragen an unbeteiligte Zonen ausbleiben; AS2a-`zone_sync` kann dann nach E103 Zeile 3 mit `served_state_unknown` ablehnen (fail-closed, Teilverteilung) | behoben (E165–E168, vor AS6) |
| E169–E178, E181 | (H3c) Synchronisationsmodell L1–L4 nach AS: L2, aktueller L3-Nachweis, letzte Beobachtung vs. positiver Nachweis, Ziel- und Zonenmatrix, P, `unverified` ohne `tracking`, `ZoneSyncEvaluator`, R11 + 2 Dateien, `ServerVerificationStore::readForZone`, `SerialReferenceStore::syncRowsForZone`, `PublishJournalReader::aliveRuns` (Abschnitt 5o) | **als Grundlage bestätigt (06.12.2026)**; H3c1-Anteil umgesetzt (E177, E178, E181, Faktenleser aus E176, L2-Anzeige E169); Evaluator und Matrix (E170, E172–E176) mit H3c2 umgesetzt (Abschnitt 5p) |
| A1, A6, A7 | (H3c) Bedingte Sicherheitsannahmen mit den Ebenen Fakten F1–F4, Schlussfolgerungen S1–S3, Voraussetzungen V1–V4 (Abschnitt 5o) | bestätigt (06.12.2026) |
| KR1–KR4 | (H3c) Auflösung eines Serial-Konflikts; T13c paarweise, T13d `pre_epoch_evidence`; `reject` kein Konflikt im Sinn von T13c; Vektoren SZ-A1a–g | bestätigt (06.12.2026); umgesetzt (H3c2, präzisiert in 5p) |
| D1 | (H3c) Serial-`would_reject` ⇒ `unknown`/`serial_decision_conflict` bis KR1–KR4 | bestätigt; umgesetzt (H3c2) |
| D2 | (H3c) Nur gespeicherter Beobachtungszeitpunkt (E185), kein numerisches Alter, kein Schwellenhinweis ohne belegte Zeitbasis; Konstante bleibt | bestätigt; H3c1 gibt kein Alter aus |
| D3 | (H3c) Publish-Ergebniskategorie je Versuch aus gespeichertem `outcome` in der Lesesicht, Filter und Anzeige gleich (`unknown` = NULL oder `abandoned`); Laufstatus J5 und `publish_runs.result` nur admin als eigene Felder | bestätigt, umgesetzt (H3c1, `PublishHistoryReadService`) |
| B1–B4 | (H3c1-Freigabe) B1 AS5-Laufmarken und Epoche im Faktenvertrag, Admin-Referenz ersetzt keinen Nachweis; B2 T13a vor T13; B3 historische Konfliktreferenzen über den Journal-Bezug, keine unbegründete Auflösung; B4 Z5 vor Z4 | verbindlich; Fakten umgesetzt (H3c1), Auswertung B2/B4 mit H3c2 |
| E179 | (H3) Servernamen: belegter Name zum Zeitpunkt (Journal, Verifikation, Audit), sonst Server-ID mit ausdrücklich als aktuell gekennzeichnetem Namen; Snapshots (`zs1`) enthalten nur `server_id` | freigegeben (H3b); umgesetzt für Snapshots und Diffs (H3b), Journal-Namen (historisch) und Akteure der Publish-Läufe (aktuell gekennzeichnet) mit H3c1 |
| E180 | (H3) Explizite Lesesicht je Lesevorgang (`REPEATABLE READ`, `READ ONLY`, `WITH CONSISTENT SNAPSHOT`), unabhängig von der Sitzungsisolation; Lesestand `readAt`; keine Einbettung in offene Transaktionen | freigegeben, umgesetzt (H3b, `ReadSnapshot`) |
| E182 | (H3) Ereignisliste: eine Zeile je Änderungsmenge bzw. Publish-Lauf; Drift, AutoPTR und DynDNS-Lauf als verknüpfte eigene Zeilen | freigegeben; Änderungsmengen umgesetzt (H3b), Publish-Läufe umgesetzt (H3c1) |
| E183 | (H3) Keyset-Vertrag: Ordnung (ts DESC, rank ASC, id DESC), Nachfolgerbedingung je Quelle, fixiertes `asOf`, versiegelter Cursor mit Fingerabdruck der Abfragesemantik, dokumentierte Grenze später Commits | freigegeben, umgesetzt (H3b, `HistoryCursor`, `HistoryEventReadService`) |
| E184 | (H3) Serverseitige Filter (Zeitraum, Kategorie, Zone, Operation, Akteur, Kanal, Server, Publish-Ergebnis) mit rollenbezogener Anwendung; Seitengröße 50 (1–100). Publish-Läufe: Zone, Ergebnis und Server auf denselben autorisierten Versuch; **R5 (07.12.2026):** für admin beim reinen Zonenfilter zusätzlich Zonen-Läufe ohne registrierten Versuch über `requested_zone_id` (nur ohne Ergebnis-/Serverfilter, nie für Läufe mit Versuchen, keine zusätzliche Sichtbarkeit für zoneadmins); `requestedZoneId` in der Admin-Laufzeile | freigegeben; umgesetzt für Änderungsmengen (H3b) und Publish-Läufe (H3c1 einschließlich R5) |
| E185 | (H3) Zeitvertrag: gespeicherte Wanduhrzeit der Datenbank ohne Umrechnung und ohne Annahme der PHP-Zeitzone, gekennzeichnet; relative Zeiträume als Kalenderarithmetik; Hinweis zum Beobachtungsalter ab 2 × Monitoring-Intervall (R2, Verwendung ab H3c) | freigegeben, umgesetzt (H3b, `HistoryTime`) |
| E186 | (H3) Rollenbezogene Ausgabe mit festen Feldern; keine globalen IDs für zoneadmins (Änderungsmengen, Läufe, Versuche) in HTML, URL, JSON, Verknüpfungen und Cursor; Verweise und Cursor sitzungs- und akteursgebunden versiegelt (libsodium `crypto_secretbox`, R1) mit fester Tokenlänge (`sodium_pad`); Audit-`seq` für zoneadmins nur über sichtbare Ereignisse; Revisionen über (Zone, Revisionsnummer) | freigegeben; umgesetzt für die History-Lesepfade (H3b) und die Publish History (H3c1); interne Fakten verlassen den Core nicht, `SyncViewPolicy` mit H3c2 |
| E187 | **freigegeben (07.12.2026, einschließlich A1–A6, B1, B2), umgesetzt (H3c2)** |
| E188 | **freigegeben (07.12.2026, einschließlich A1–A6, B1, B2), umgesetzt (H3c2)** |
| E189 | **bestätigt (Review PR #116), umgesetzt (H3c2; Anweisungszahl gemessen, SP)** |
| E190 | **freigegeben (07.12.2026), eingefroren; automatisiert gesichert (h3c2_pure_test VI01, h3c2_static_test SZ08, run.sh V03)** |

**Weitere offene Implementierungsdetails:** genaue Tabellen-/Spaltennamen und Codes;
Einbeziehung `system/control reload` in das Fencing; Aufteilung des
Generators für `render_hash`; Entfernung der ungenutzten Tabelle `deployments` (gesonderte Entscheidung).

## 21. Änderungsprotokoll

| Datum | Änderung |
|---|---|
| 09.12.2026 | H3e: gezielte Anpassung der statischen Prüfungen SS06 (H3c1) und SZ04 (H3c2) nach Freigabe – ausschließlich der Web-Adapter `web/inc/web/zone_sync_view.php` darf die öffentlichen Sync-Lesepfade und Zustandscodes verwenden; Fakten, interne Gründe, Evaluator, Projektion und Ergebnisobjekte bleiben außerhalb des Core verboten; Fall-IDs unverändert, Gegenproben G1–G8 (`docs/ui/H3E.md` Abschnitt 5a) |
| 08.12.2026 | H3e umgesetzt (zur Prüfung): History-Einstiege aus Zonenliste und Record-Ansicht, Spalte „Synchronisation“ (ein Aufruf von `listZoneSyncOverview()`), Synchronisationsdetails `pages/zone_sync.php` (`getZoneSync()`, Head getrennt über `listZoneRevisions()`), Tests `tests/ui/h3e.php` (A, B, C, S, R, G, H unter RR/RC), Mutationsproben ME01–ME09, Browserprüfung `h3e_browser.ps1`, Golden-Ausnahme `exceptions-h3e.json` mit engem Vertragsdiff (Modus `h3e`); keine Core-Änderung; `docs/ui/H3E.md` |
| 08.12.2026 | Review PR #117 (H3d): R1 Listenkontext auch in der Fragment-URL; R2 leere Revisionsfolgeseite eines gültigen Cursors (Entzug, Löschung) im Web-Adapter als nicht verfügbar (404), Core unverändert; R3 feste Feldkataloge der Admin-Diagnose, Versuchsdiagnose auch ohne Zielzeilen; Tests HA17/HA18/HC22/HD23/HR01–HR05/HF08, Mutationsproben MU13–MU16 (`docs/ui/H3D.md` Abschnitt 8a) |
| 07.12.2026 | H3d umgesetzt (zur Prüfung): globale History-Oberfläche (Menüpunkt, Liste, Ereignis-, Revisions- und Vergleichsansicht), Web-Integration E186 (Sitzungsschlüssel, Verwerfen bei Anmeldung), Tests `tests/ui/h3d.php` (A–H, RR/RC), Mutationsproben MU01–MU12, Browserprüfung `h3d_browser.ps1`, Golden-Ausnahme `exceptions-h3d.json` mit engem Vertragsdiff; keine Core-Änderung; Abschnitt 5n und `docs/ui/H3D.md` |
| 07.12.2026 | Review PR #116 (H3c2 Abschluss): R1 Rückgabevertrag der Übersicht (`null` für deaktiviertes, nicht vorhandenes Konto, abweichende DB-Rolle, nicht zugelassene Rolle; Kontoprüfung über `ActorAccess::activeCondition()` in derselben Lesesicht); R2 Mutationsprobe für den gebündelten historischen Leser (MZ42); Blockgrenze `RUN_CHUNK` und blockweise J5 mit Nachweis SK; Mutationsproben MZ01–MZ45; Vektoren unverändert |
| 07.12.2026 | H3c2 Phase B umgesetzt: `ZoneSyncEvaluator`, Ergebnisobjekte, `SyncViewPolicy`, `getZoneSync()`, `listZoneSyncOverview()`, gemeinsamer gebündelter Faktenleser mit lesenden Store-Erweiterungen, `REF_RUN` öffentlich; Tests h3c2_pure/h3c2 (RR, RC)/h3c2_static/h3c2_mutation (MZ01–MZ45), gezielte Anpassung H3c1 SS06/SS09 und MC11/MC14/MC19/MC21/MC26/MC31; Klarstellung `monitoring` ≙ `zone_verify`; eingefrorene Vektoren unverändert |
| 07.12.2026 | H3c2 Phase A abgeschlossen: M1–M16 und A1–A6 bestätigt; abschließende Präzisierungen B1 (schreibbezogene Lücke vor dem agent_check von S_t) und B2 (Beobachtungsverlust mit Versuchs-ID kein Ausschluss des gebundenen Abschlusses); Vektoren 134 (3 neu, 131 unverändert), SHA-256 `6ebf9dd0…c17d`, eingefroren; Phase B freigegeben |
| 07.12.2026 | Review PR #116 (H3c2 Phase A): A1 Lage historischer Beobachtungen nur mit übereinstimmenden Ordnungsmerkmalen; A2 Neuheitsnachweis N statt bloßem accept, idempotenter accept überwindet keine schreibbezogene Lücke; A3 gebundener Abschluss (intent, geordneter accept, vor M_t) und M_t als Voraussetzung, KR mit Konfliktzeile vor dem accept und bekannten vs. nicht bestimmbaren Werten; A4 Monitoring-Gleichschlüssel; A5 `residue_inactive_unobserved`, Beobachtungsschlüssel mit Basis, fail-closed-Projektion; A6 M16 entschieden, Abschnitte 9/10 bereinigt; Vektoren 131 (2 Erwartungen geändert, 19 neu), SHA-256 `e5c6eb54…7b96`; Erzeugung als Review-Hilfe |
| 07.12.2026 | H3c2 Phase A: Abschnitt 5p (präzisierte Ziel- und Zonenmatrix mit B1-Einordnung und Regel T13e, KR relativ zu S_t, P und Rückstände, interner Ergebnis- und öffentlicher Feldvertrag, Konzept der gebündelten Übersicht, Entscheidungsvorschläge M1–M16), normative Vektoren `tests/sync_state_vectors.json` (112, SHA-256 `d4230ecd…694b1b`), Register E187–E190 (vorgeschlagen); keine Implementierung |
| 07.12.2026 | R5 freigegeben und umgesetzt: Admin-Zonenfilter findet Zonen-Läufe ohne registrierten Versuch über `requested_zone_id` (nur reiner Zonenfilter, nur Läufe ohne Versuch, Ergebnis-/Serverfilter weiter an Versuche gebunden, zoneadmins unverändert), `requestedZoneId` in der Admin-Laufzeile; E184 und Abschnitt 5o nachgeführt; Tests PA13–PA19, Mutationsproben MC33–MC37 |
| 07.12.2026 | Review PR #115: R1 Verbindungsidentität (Publish History, Journal-Leser, Revisionspfad); R2 historische Beobachtungen früherer Zonen-IDs als interne Namensfakten (`readHistoricForName`, `nameVerification`); R3 Journal-Bezug mit Zonen- und Lauf-ID (`journalRef`); R4 Laufmarken unabhängig von der Epoche; R5 als offene Entscheidung bewertet; R6 Ursache des `INNODB_TRX`-Eintrags (Zwischenspeicher der Informationstabellen) bestimmt; Tests SF08e, SF09d–f, SC04f–j, SC06, Mutationsproben MC25–MC32 (Abschnitt 5o) |
| 06.12.2026 | H3c1 umgesetzt: Abschnitt 5o (bestätigte Grundlagen A1/A6/A7, Ziel- und Zonenmatrix mit T13c/T13d, KR, P-Vertrag, Vektoren SZ-A1a–g, D1–D3, Ergänzungen B1–B4; Publish History als Quelle Rang 1, Faktenleser, gekapselte Lesemethoden, Tests); Abschnitt 5n (Verweis), 0, 16, 17, 18 und Register (E169–E178/E181, A1/A6/A7, KR, D1–D3, B1–B4, E179, E182, E184, E186) nachgeführt; H3c2 nicht freigegeben |
| 06.12.2026 | Review PR #114: B1 – Audit-`seq` für zoneadmins nur über sichtbare Ereignisse; B2 – feste Tokenlänge versiegelter Verweise und Cursor (`sodium_pad`); B3 – interner Quellenvertrag mit geprüfter Lesesicht derselben Verbindung; Tests HA22/HA23, RA07, RP13–RP19, HC-I07–HC-I12, Mutationsproben MH18–MH23 |
| 06.12.2026 | H3b umgesetzt: Abschnitt 5n (History Read Services: Sichtbarkeit, versiegelte Referenzen, Lesesicht, Keyset, Filter, Zeitvertrag, Rückgabeverträge, Tests); Register E179, E180, E182–E186 (H3b-Anteil freigegeben), E169–E178 und E181 als vorgesehen und nicht freigegeben (H3c); Abschnitte 0, 16, 17 und 18 nachgeführt |
| 04.12.2026 | Review PR #113: `AGENT_FENCING.md` Abschnitt 11 um Geltungsbereich und Voraussetzungen (E152 ab AS4b, E118 vor Agent-Updates, keine Fachänderungen und ausgesetztes Monitoring während Migration und Code-Update, kein Moduswechsel während laufender Veröffentlichungen), die Freigabebedingungen vor der Wiederaufnahme des Publish-Betriebs sowie Abbruch und Rückfall ergänzt; Abschnitt 11 (L3) auf den umgesetzten Stand gebracht; in 5m die Publish-Sperre und den Fencing-Lauf-ID-Abgleich präzisiert und die abschließenden Kennzahlen ergänzt; keine neuen Entscheidungen |
| 04.12.2026 | AS7: Abschnitt 5m (betriebliche Einführung AS6 mit den Stufen S0–S9, AS5-Abnahmestufen 2–4 nach E141, funktionale Nachweise, Stabilitätsphasen, End-to-End-Konsistenz, Rückbau, Endzustand der Testinstallation, Betriebshinweise); Abschnitte 0, 5j, 11, 18 und Register E141 nachgeführt; Meilenstein AS abgeschlossen; keine neuen Entscheidungen |
| 01.12.2026 | B-M1-1 behoben: begrenzte erneute Beobachtung der Vorher-Prüfung von `zone_sync` bei vorübergehenden Ladezuständen (E165–E168), Matrix E103, Serial-Prüfung und Fristen unverändert |
| 02.12.2026 | Nachreview E160/E162: Festschreibpunkt vor jeder Löschung auch in der Wiederherstellung dauerhaft bestätigt (sonst keine Löschung); nicht auflösbare journal-Pfade ⇒ Referenzlage unbestimmt |
| 01.12.2026 | Review E160–E164: Verzeichnis-fsync der endgültigen zones.conf vor dem Festschreibpunkt, Prüfsumme der endgültigen zones.conf im Journal und Prüfung vor jeder Löschung; Symlink-Prüfung am ursprünglichen Kandidatenpfad, relative file-Pfade in der Identitätsprüfung; getrennte Namensräume der Sicherungen |
| 30.11.2026 | Abschlussreview E159: E160–E164 – Sentinel am ursprünglichen Pfad mit Wiederherstellungsbereich und Journal, Festschreibpunkt, vollständiger Vergleich ohne Maskierung, Dateiidentität, Wiederherstellung in allen Modi, Zuordnung der Sentinel-Fehler; Betriebsgrenze dokumentiert |
| 29.11.2026 | Nachreview E159: Herkunftsnachweis an der effektiven Konfiguration nach dem Entfernen der Includes (Include allein kein Nachweis, verschachtelte Includes fail-closed), zones.conf aus der bisherigen Include-Liste ohne Neueinbindung, nicht auflösbare file-Pfade ⇒ Referenzlage unbestimmt |
| 28.11.2026 | Review E128: Cleanup fail-closed bei nicht eindeutiger Zuordnung bzw. nicht eingebundener `.conf` (E159), Eindeutigkeit über alle Klassen, höchstens ein abschließender Punkt in der Pfadidentität, E158 auch für Reverse-Präfixe |
| 28.11.2026 | E128 umgesetzt (Abschnitt 5l): Zonenidentität normalisiert, verwalteter Pfad aus der Schreibweise der Anfrage (E154–E157); E158 neue Zonennamen ohne abschließenden Punkt; Register E128 umgesetzt |
| 28.11.2026 | Nachreview AS5: Serial-Gründe im `serial_check` nur mit Vergleich zu jeder vorhandenen Roh-Serial gültig (P09, Mutation C44) |
| 28.11.2026 | Review AS5 vor der Freigabe: Ergebnis der ungeordneten Speicherung (`stale`/`failed`/`lost`) wird an Monitoring und `stopOnLoss` weitergereicht; `serial_check` nur gültig, wenn Vergleiche zu Rohwerten und Serial-Grund passen; `serial_admin-cli.php status` Exit-Code 1 bei aktiver Publish-Sperre (Restore-Verfahren angepasst); Tests U01–U09, W08b/c, P06–P08, K01/K02, Mutationen C40–C43 |
| 28.11.2026 | Abschlusskorrekturen AS5: nicht zuverlässig gespeicherte Serial-Referenzen lassen den Monitoring-Gesamtlauf fehlschlagen (Status `error`, Exit-Code 1); Epoche bereits bei der Wasserstandsermittlung unter dem Publish-Lock (Speicherpfad idempotent abgesichert); Tests MM03–MM06, Mutationen C37 (neu ausgerichtet) und C39 |
| 28.11.2026 | Review AS5: Ablösung nur durch späteren gemessenen Anker mit RFC-`newer`-Wert (S1–S4, D18 präzisiert), ehemalige Zielserver bindend (D5, Sperren nur für aktuelle Ziele), Monitoring-Persistenz (Epoche vor beiden Zweigen, Verlustmarke `monitoring_not_stored`, Meldung `monitoring.serial_reference_lost`), E83-Reihenfolge im Write-ahead; Publish-Sperre: Web-OPcache und Nachweis aus dem Webkontext (`AGENT_FENCING.md` Abschnitt 10); Write-ahead für alle Agent-Modi einschließlich `off` bestätigt |
| 27.11.2026 | AS5 umgesetzt: Abschnitt 5k (SerialNumber, SerialPolicy, Serial-Referenzen mit Migration 008, Write-ahead, Verlustmarken, Lückenerkennung, administrative Referenzen, Publish-Sperre); E78 und E110 umgesetzt, E129–E153; Abschnitte 0, 10 und 18 nachgeführt |
| 25.11.2026 | E2E-Befund AS4b: `zone_verify.php` band `inc/bind_utils.php` nicht ein (HTTP 500 im Monitoring), verdeckt durch Polyfill bzw. Ersatz-Agent in den Tests; Einbindung ergänzt, Endpunkt-Test `tests/agent/as4b_zone_verify_test.php` mit Mutationsprobe; Publish-Abnahme (Lauf 31) bleibt gültig, Monitoring-Teil wird nach Rollout wiederholt (Abschnitt 5j) |
| 23.11.2026 | Review PR #108, R3-Nachtrag: Vollständigkeit des Verifikationsobjekts (alle sechs Grundfelder vorhanden, fehlend ≠ `null`, `unknown` nur mit gültigem Grund); `conf_sync` unverändert nach E77; Tests P34–P43, Mutationen B22/B23 |
| 23.11.2026 | Review PR #108: R2 – Zonenidentität des Verifikationsnachweises (`conf_sync` gegen die Zone des Versuchs, `zone_verify` gegen die angefragte Zone, DNS-Namensnormalisierung; fehlend/ungültig/abweichend nie `verified`); R3 – ungültige Monitoring-Verifikation wird verworfen statt als `unknown` gespeichert, vorhandene fehlerhaft geformte Rohwerte machen das Objekt ungültig; Abschnitt 5j, Tests P17–P33, J13/J14, M07–M09, Mutationen B17–B21 |
| 21.11.2026 | AS4b umgesetzt: Abschnitt 5j (Fencing-Domäne vor J6/J1, Lauf-ID als Token an `zone_sync`/`conf_sync`/`zone_cleanup`, Laufprüfung vor jedem Agent-Aufruf, Restore-Abgleich und Admin-CLI, `AgentResponseParser` mit R1, Journal-Ergebnisfelder, `ServerVerificationStore` mit Ordnungsvertrag und Nachweiserhalt, Cleanup-Zuordnung, `zone_verify` und Monitoring mit Wasserstand, Code verlangt 007 strikt); E74, E76, E81, E83, E87, E109 umgesetzt; Abschnitte 0 und 18 nachgeführt |
| 21.11.2026 | Review PR #107, R1: `chk_zpt_zone_installed` erlaubt den vom Agenten gemeldeten installierten Stand auch bei `zone_sync = unknown` nach gescheitertem Reload (as2, effect applied/unchanged, Reload failed/timeout/not_started), weiterhin nur gemeinsam und nie als L2-/L3-Bestätigung; Tests C06b–d, C29b, C30–C30h |
| 21.11.2026 | AS4a umgesetzt: Abschnitt 5i (Migration 007 mit Agent-Ergebnisfeldern in `zone_publish_targets`/`publish_cleanup_results` und `system_status.fence_domain`, NULL-sichere CHECKs K1, Kompatibilitätsbrücke `HISTORY_TABLES_007`, `agent_protocol` als Registrierungszustand K3, Reihenfolge Domänenprüfung vor J6/J1 K2, Ordnungsvertrag für AS4b); Publish, Journal-Schreibpfade, Monitoring, Agent und Oberfläche unverändert |
| 20.11.2026 | AS3 umgesetzt: Abschnitt 5h (Migration 006 mit `zones.soa_serial` als `INT UNSIGNED` und Tabelle `zone_server_verification`, Datenvertrag und NULL-sichere CHECKs, Migration unter dem Publish-Lock in einer Sitzung), E79 und E87 umgesetzt; Abschnitte 5 und 10 nachgeführt; Serial-Strategie, Publish, Historie, Agent und Oberfläche unverändert |
| 20.11.2026 | Review PR #105, Nachtrag R2: `control_queries` zählt nur tatsächlich gestartete dig-Prozesse der Kontrollabfrage (`dnsQuery()['started']`, `dnsControlZoneState()['queried']`), nicht `dig_not_started`/`dig_error`; Zustände und Nachweislogik unverändert; Tests C09–C13, Mutation MV19 |
| 20.11.2026 | Review PR #105: R1 – Cleanup meldet `still_served` auch bei K = ja bzw. strukturell unbestimmbarem K nur aus der letzten vollständigen Runde (Abschnitt 5g an R4 und die freigegebene Matrix angeglichen); R2 – `control_queries` zählt nur tatsächlich ausgeführte DNS-Abfragen der Kontrollzone; Tests F08/F09, DR04–DR04c, C06–C10, Mutationen MV17/MV18 |
| 20.11.2026 | AS2b umgesetzt: Abschnitt 5g (Polling unter der Agent-Sperre, Nachverifikation in `conf_sync`, Nachweis der Entfernung im Cleanup, Vorabnachweis der Zonennamen, Zeitbudget mit Abschnittsfrist, Kontrollzonen-Speicher je Runde, R1–R4), Messung M1, E92/E106–E108 umgesetzt, E119–E127, Folgepaket E128, Befund B-M1-1 |
| 19.11.2026 | E118 (Option B): `fencing_mode` ist Pflichtangabe; fehlender Schlüssel ⇒ `fence_misconfigured` in `zone_sync`, `conf_sync`, `zone_cleanup` und `system/status`; E82 und E95 entsprechend geändert; Upgrade-Hinweis |
| 19.11.2026 | Review AS2a (letzte Korrektur): `system/status` fail-closed ohne externen Prozess bei fehlendem `posix` in `observe`/`enforce` (`agent_requirement_missing`) und bei unbekanntem `fencing_mode` (`fence_misconfigured`); nur `off` verwendet den bisherigen Ablauf |
| 19.11.2026 | Review AS2a: `system/status` mit Prozessfristen in `observe`/`enforce` (`status_timeout`, DNS-Testabfrage über Exit-Code und Antwortzeile), Reserveprüfung vor jedem Sperrversuch; Befund außerhalb des Umfangs (unbeschränkte Aufrufe in `system/control`, `conf_check`, `zone_check` und im Modus `off`) dokumentiert |
| 19.11.2026 | AS2a umgesetzt: Abschnitt 5f (Verantwortung Core/Agent, RFC 1982 mit Vektordatei, Konfigurationsnachweis K, ausgelieferter Zustand D, Kontrollzone, Vorher-Prüfung E103, `effect`/`rollback`, Vorwärtsstrategie, Restore-Abgrenzung, Fristen, Klassifizierung); E92 neu gefasst; E101–E117; Messungen auf ns1/ns2 (BIND 9.20.24) |
| 18.11.2026 | Erstfassung nach Abschluss AP1/H1 (Bestandsaufnahme, Review-Nachträge, lesende Inspektion ns1/ns2, Entscheidungen E8, E10, E17; zu E15/E16 nur die 32-Bit-Anforderung, Strategie und Spaltenmigration offen für AS) |
| 18.11.2026 | Review PR #97: H3 umfasst ausdrücklich auch die Weboberfläche; E15/E16 als offen gekennzeichnet; F3/F4 um Absturzsicherheit und fail-closed bei Persistenzfehlern ergänzt; Unveränderlichkeit und Lebenszyklus der Journaldaten (J4, L1) präzisiert |
| 18.11.2026 | H2a umgesetzt: Abschnitt 5a (endgültige Grundtabellen, Vertrag `zs1`, Diff, Leser, Baseline, `SchemaCheck`, Migration), Entscheidungen E18–E28, Reihenfolge Migration → Code → Initialisierung (Abschnitt 15) |
| 18.11.2026 | Review PR #99: S1 – `SchemaCheck` und Migrationsskript prüfen CHECK-Bedingungen einschließlich normalisiertem Ausdruck (Abschnitt 5a); S2 – Testressourcen mit Lauf-Kennung und Eigentumsregister (`tests/history/owned.sh`) |
| 19.11.2026 | Review PR #103: H wird nur nach nachweislich vollständigem Read akzeptiert (`readFileComplete()` mit Obergrenze `AGENT_FENCE_MAX_BYTES`; X8, M28); `AGENT_FENCING.md` Abschnitt 1 (Fehlermarke sperrt in jedem Modus) und Testaufruf `FSICLXGM` korrigiert |
| 19.11.2026 | Abnahme AS1, Bereinigung nach Preflight: Abschnitt 5e (Modi, Codetabelle mit `agent_requirement_missing`, Dauerhaftigkeit/E95, `system/status`) und Register E95/E97 an das umgesetzte Verhalten angeglichen; nur Dokumentation und Kommentare |
| 19.11.2026 | Abnahme AS1: E100 (`ext-posix` verbindlich, kein Rückfall, Prüfung bei jedem schreibenden Aufruf; X7, M26/M27) |
| 19.11.2026 | Abnahmevorbereitung AS1: E99 (nicht prüfbare Existenz fail-closed, Gruppe X, M25), E95 abschließend präzisiert, E98 um Wiederherstellungsweg ergänzt (`AGENT_FENCING.md` Abschnitt 6, auf ns2 nachgewiesen), Register numerisch geordnet |
| 19.11.2026 | Review AS1: E97 (Fehlermarke und Persistenzfehler in jedem Modus, `off` deaktiviert nur die Fencing-Prüfung) und E98 (Vollständigkeitsnachweis der Verzeichnisauflistung, vollständiges Lesen von `zones.conf`); Restgrenze von S43 geschlossen; Gruppe L, Mutationen M19–M24 |
| 19.11.2026 | AS0 (technische Vorprüfung) und AS1 umgesetzt: Abschnitt 5e (Agent-Fencing, Write-ahead-Fehlermarke, Domäne und Schutzgrenze, Modi, CLI, dauerhafte Dateioperationen), Entscheidungen E74–E96 einschließlich E4 und E15/E16, Befund S43, Retention als Meilenstein R (Abschnitt 18), Betrieb in `AGENT_FENCING.md` |
| 18.11.2026 | H2d umgesetzt: Abschnitt 5d (Publish-Journal, Migration 005), Präzisierung von Abschnitt 9 (Reaktivierung abgeleitet, E70), Entscheidungen E55–E73 mit den Präzisierungen der Freigabe (isolierte Testumgebung, Akteurskontext, J5/Neustart über laufeigene Sperre, operatives Ergebnis ≠ Bestätigung) |
| 18.11.2026 | H2c umgesetzt: Abschnitt 5c (Audit-Ereignisse, Migration 004), Regeln R-A1–R-A8 (Abschnitt 6), Leserechte für H3 (Abschnitt 16), Entscheidungen E43–E54 mit den Präzisierungen aus dem Plan-Review (NULL-sichere CHECKs und `seq`, Serverstand unter Sperre, gemeinsame Änderungsmenge, strikte Policy); Korrektur in 5b (Publish gehört zu H2d) |
| 18.11.2026 | H2b umgesetzt: Abschnitt 5b, Präzisierung von R-H2/R-H9 (Abschnitt 6), Entscheidungen E29–E42 mit den Präzisierungen aus dem Plan-Review (E33 Duplicate-Key-Pfad, E35 fehlende Heads ohne Gap-Sperre, E39 Bindung des Wächters an Verbindung und Transaktion, E42 Schutz von ns1), Migration 003 |
