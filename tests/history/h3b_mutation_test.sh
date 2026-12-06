#!/bin/bash
# Datei: tests/history/h3b_mutation_test.sh
# Zweck: H3b – Mutationsproben MH01–MH17 für die sicherheitsrelevanten Regeln der History-Lesepfade. Jede Probe ändert
#        genau eine Stelle einer Kopie der Anwendung (exakter Textersatz, sonst Abbruch) und muss von der angegebenen
#        Suite erkannt werden (Exitcode ≠ 0). Grundlage ist ein grüner Lauf der Suiten auf der unveränderten Kopie.
#
#   bash h3b_mutation_test.sh <App-Verzeichnis>
set -uo pipefail
APP="${1:-}"
[ -d "$APP/web/inc/app/history" ] || { echo "Aufruf: bash h3b_mutation_test.sh <App-Verzeichnis>"; exit 2; }
H="$(cd "$(dirname "$0")" && pwd)"
W="$(mktemp -d /tmp/dnsmgr-h3b-mut.XXXXXX)"; chmod 700 "$W"
trap 'rm -rf "$W"' EXIT
RC=0

# mutate <ID> <Datei relativ> <alt> <neu> <Suite: pure|static|db:<Gruppen>> <Beschreibung>
mutate() {
    local id="$1" file="$2" old="$3" new="$4" suite="$5" desc="$6" m="$W/$1"
    rm -rf "$m"; cp -a "$APP" "$m"
    if ! php -r '
        [$f, $o, $n] = [$argv[1], $argv[2], $argv[3]];
        $s = file_get_contents($f); $c = substr_count($s, $o);
        if ($c !== 1) { fwrite(STDERR, "Fundstelle $c-mal\n"); exit(1); }
        file_put_contents($f, str_replace($o, $n, $s));' "$m/$file" "$old" "$new"; then
        echo "  FAIL $id Mutation nicht anwendbar ($desc)"; RC=1; return
    fi
    php -l "$m/$file" >/dev/null || { echo "  FAIL $id Mutation syntaktisch ungültig"; RC=1; return; }
    local out rc
    case "$suite" in
        pure) out="$(php "$m/tests/history/h3b_pure_test.php" "$m" 2>&1)"; rc=$? ;;
        static) out="$(php "$m/tests/history/h3b_static_test.php" "$m" 2>&1)"; rc=$? ;;
        db:*) out="$(H3B_ONLY="${suite#db:}" php "$m/tests/history/h3b_test.php" "$m" RR 2>&1)"; rc=$? ;;
        dbrc:*) out="$(H3B_ONLY="${suite#dbrc:}" php "$m/tests/history/h3b_test.php" "$m" RC 2>&1)"; rc=$? ;;
    esac
    if [ "$rc" -ne 0 ]; then
        local why
        why="$(echo "$out" | grep -oE 'FAIL [A-Z0-9.-]+' | head -3 | tr '\n' ' ' | sed 's/ $//')"
        # ohne FAIL-Zeile: Abbruch der Suite durch eine Ausnahme (z. B. Schutzprüfung) – Ursache ausweisen
        [ -n "$why" ] || why="Abbruch: $(echo "$out" | grep -oE 'Uncaught [A-Za-z]+(Exception|Error): [^ ]+( [^ ]+){0,8}' | head -1)"
        echo "  ok   $id erkannt: $desc ($why)"
    else
        echo "  FAIL $id NICHT erkannt: $desc"; RC=1
    fi
    rm -rf "$m"
}

S=web/inc/app/history/ZoneHistoryReadService.php
echo "== Mutationsproben H3b"
mutate MH01 "$S" " WHERE a.change_set_id IN (\$in) AND a.entity_type = 'zone' AND " " WHERE a.change_set_id IN (\$in) AND " db:A \
    'Q7: zoneadmin sieht Audit-Ereignisse anderer Typen'
mutate MH02 "$S" "WHERE av.change_set_id = \$csColumn AND av.entity_type = 'zone'\"" "WHERE av.change_set_id = \$csColumn\"" db:A \
    'Sichtbarkeit über verdeckte Audit-Ereignisse (Typ nicht geprüft)'
mutate MH03 "$S" "\$a = \$this->zoneVisible(\$actor, 'd.zone_id');" "\$a = \$this->zoneVisible(\$actor, 'd.dep_zone_id');" db:A \
    'Abhängigkeit nur einseitig geprüft'
mutate MH04 "$S" "' AND cs.id <> ? AND ' . \$visible['sql']" "' AND cs.id <> ? AND (1 = 1 OR ' . \$visible['sql'] . ')'" db:A \
    'Verknüpfungen (Korrelation) ohne Sichtbarkeit'
mutate MH05 "$S" "\" WHERE r.change_set_id IN (\$in) AND \" . \$v['sql']" "\" WHERE r.change_set_id IN (\$in) AND (1 = 1 OR \" . \$v['sql'] . ')'" db:A \
    'Revisionen einer Änderungsmenge ohne Zonenberechtigung'
mutate MH06 "$S" "        if (\$actor->isAdmin()) {
            \$row['changeSetId']" "        if (true) {
            \$row['changeSetId']" db:R,L 'globale ID und Korrelation für zoneadmin (R1)'
mutate MH07 web/inc/app/history/ReadSnapshot.php "\$this->pdo->exec('START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT');" "\$this->pdo->exec('DO 0');" db:C \
    'keine explizite Lesesicht (Einzelanweisungen)'
mutate MH08 web/inc/app/history/HistoryCursor.php "(\$tsColumn = ? AND \$idColumn < ?)" "(\$tsColumn = ? AND \$idColumn <= ?)" db:G \
    'Keyset: Cursorzeile erneut geliefert'
mutate MH09 web/inc/app/history/HistoryCursor.php "(\$d['f'] ?? null) !== \$fingerprint || " "" db:G \
    'Cursor ohne Prüfung des Fingerabdrucks'
mutate MH10 web/inc/app/history/HistoryRefSealer.php "|| (\$v['u'] ?? null) !== \$actor->userId
            || (\$v['r'] ?? null) !== \$actor->role " "" db:R \
    'Referenz ohne Bindung an den Akteur'
mutate MH11 "$S" " AND NOT EXISTS (SELECT 1 FROM zone_history_state zd_read WHERE zd_read.zone_id = \$column\"
                . ' AND zd_read.deleted_at IS NOT NULL))'" "\"
                . ')'" static 'zoneadmin ohne Wächter „gelöschte Zone“'
mutate MH12 web/inc/app/history/ReadSnapshot.php "if (\$this->active || \$this->pdo->inTransaction() || (int)\$this->pdo->query('SELECT @@in_transaction')->fetchColumn() !== 0) {" "if (\$this->active) {" db:C \
    'Lesesicht hängt sich in offene Transaktion ein'
mutate MH13 "$S" "foreach (\$this->all('SELECT z.id, z.name FROM zones z WHERE ' . \$acc['sql'] . ' ORDER BY z.name, z.id', \$acc['params']) as \$z) {" "foreach (\$this->all('SELECT z.id, z.name FROM zones z WHERE (1 = 1 OR ' . \$acc['sql'] . ') ORDER BY z.name, z.id', \$acc['params']) as \$z) {" db:A \
    'Filteroption Zone ohne Berechtigung'
mutate MH14 "$S" "' FROM history_change_sets cs WHERE cs.created_at >= ? AND cs.created_at <= ? AND ' . \$visible['sql']" "' FROM history_change_sets cs WHERE cs.created_at >= ? AND cs.created_at <= ? AND (1 = 1 OR ' . \$visible['sql'] . ')'" db:A \
    'Filteroption Akteur ohne Sichtbarkeit'
mutate MH15 web/inc/app/history/HistoryEventReadService.php "'hasMore' => count(\$rows) > \$limit" "'hasMore' => count(\$rows) >= \$limit" db:G \
    'hasMore an der Seitengrenze falsch'
mutate MH16 "$S" "            if (\$actor->isAdmin()) {
                \$adm = \$this->adminOnly(\$actor);
                if (\$adm !== null) {
                    \$p = [];" "            if (true) {
                \$adm = \$this->actorAccess->activeCondition(\$actor);
                if (\$adm !== null) {
                    \$p = [];" db:A 'Audit-Sichtbarkeit wie admin für alle Rollen'
mutate MH17 "$S" "            'labelSource' => \$type === 'user' && \$r['actor_label'] !== null ? 'historical' : null," "            'labelSource' => \$type === 'user' && \$r['actor_label'] !== null ? 'historical' : null, 'username' => \$r['actor_label'] ?? null, 'dyn' => \$r['actor_dyndns_account_id'] ?? null," db:L \
    'zusätzliche, nicht freigegebene Ausgabeschlüssel'

# Review PR #114
mutate MH18 "$S" "'seq' => \$actor->isAdmin() ? (int)\$a['seq'] : \$visibleSeq" "'seq' => (int)\$a['seq']" db:A \
    'B1: gespeicherte Audit-Sequenznummer für zoneadmin'
mutate MH19 web/inc/app/history/HistoryRefSealer.php "\$padded = sodium_pad(\$plain, self::PLAIN_BLOCK);" "\$padded = \$plain;" pure \
    'B2: Token ohne feste Länge'
mutate MH20 "$S" "        \$snapshot->assertActiveOn(\$this->pdo);
" "" db:C 'B3: Quelle liest ohne geprüfte Lesesicht'
mutate MH21 web/inc/app/history/HistoryEventReadService.php "if (\$snapshot !== null && !\$snapshot->usesConnection(\$pdo)) {" "if (false) {" db:C \
    'B3: Lesesicht einer fremden Verbindung angenommen'
# Lesesicht ohne die B3-Schutzprüfung zu berühren: Bestandteile einzeln entfernt
mutate MH22 web/inc/app/history/ReadSnapshot.php "'START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT'" "'START TRANSACTION READ ONLY'" db:C \
    'Lesesicht erst mit der ersten Anweisung (ohne WITH CONSISTENT SNAPSHOT)'
mutate MH23 web/inc/app/history/ReadSnapshot.php "\$this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');" "" dbrc:C \
    'Lesesicht übernimmt READ COMMITTED der Sitzung (Lesesicht je Anweisung)'

echo "ERGEBNIS h3b_mutation: $([ $RC = 0 ] && echo 'alle Mutationen erkannt' || echo 'FEHLER')"
exit $RC
