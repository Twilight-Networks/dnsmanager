# Erzeugung von `tests/sync_state_vectors.json` (Review-Hilfe H3c2)

Nachvollziehbare Konstruktion der normativen Vektoren `sync-state-v1` (docs/ARCHITECTURE_HISTORY.md Abschnitt 5p).
**Keine Testsuite und kein Orakel:** Die Skripte werden von keinem Test ausgeführt. Normativ ist allein die versionierte
Vektordatei mit ihrer SHA-256-Prüfsumme; diese Skripte belegen nur, wie ihre Faktenbasis entstanden ist.

- `lib.py` baut die **Rohfakten** einer Zone wie `ZoneSyncReadService` (H3c1) aus Ereignissen (Läufe, Versuche,
  Referenzzeilen, Beobachtungen, Cleanup, Reaktivierungen). Es enthält keine Bewertung.
- `vectors.py`, `vectors_b.py`, `vectors_c.py`, `vectors_d.py` enthalten je Vektor die Szenario-Konstruktion und die **handgeschriebenen
  Erwartungen** (Regel, Zustand, Gründe, S_t, P als Versuchs-ID, Rückstände, Hinweise). Sie werden nie aus einem
  Evaluator erzeugt.
- `derive.php` berechnet die abgeleiteten Faktenteile mit dem unveränderten `ZoneSyncFacts::derive()` des Stands
  `6632e96` (Datei `ZoneSyncFacts.php` daneben ablegen).
- `build.py` setzt Fakten und Erwartungen zusammen; P-Felder und Rollenprojektionen werden aus den handgeschriebenen
  Erwartungen und den Faktenwerten nach dem Feldvertrag aus Abschnitt 5p nachgeschlagen. `emit.py` schreibt die Datei
  deterministisch (UTF-8, LF).

Ablauf (Python 3, PHP 8.5; Temp-Verzeichnis außerhalb des Repositorys):

```bash
cp tests/history/sync_vectors/* "$T"/ && cd "$T"
git -C <repo> show 6632e96:web/inc/app/publish/ZoneSyncFacts.php > ZoneSyncFacts.php
python3 export_raw.py                 # raw.json
php derive.php raw.json > derived.json
python3 build.py && python3 emit.py sync_state_vectors.json
sha256sum sync_state_vectors.json     # = Prüfsumme aus Abschnitt 5p
```

Während der Erstellung wurden die Erwartungen zusätzlich mit einem nicht versionierten Wegwerf-Prüfmodell auf
Konstruktionsfehler der Fakten geprüft (`build.py` bindet es nur ein, wenn `check_model.py` vorhanden ist).
Abweichungen wurden manuell geklärt; Erwartungen wurden nie aus dem Modell übernommen.
