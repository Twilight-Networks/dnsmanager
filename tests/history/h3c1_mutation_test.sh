#!/bin/bash
# Datei: tests/history/h3c1_mutation_test.sh
# Zweck: H3c1 – Mutationsproben MC01–MC37 für die sicherheits- und fachrelevanten Regeln der Publish History und des
#        Faktenlesers. Jede Probe ändert genau eine Stelle einer Kopie der Anwendung (exakter Textersatz, sonst Abbruch)
#        und muss von der angegebenen Suite erkannt werden (Exitcode ≠ 0). Grundlage ist ein grüner Lauf der Suiten auf
#        der unveränderten Kopie.
#
#   bash h3c1_mutation_test.sh <App-Verzeichnis>
set -uo pipefail
APP="${1:-}"
[ -d "$APP/web/inc/app/publish" ] || { echo "Aufruf: bash h3c1_mutation_test.sh <App-Verzeichnis>"; exit 2; }
W="$(mktemp -d /tmp/dnsmgr-h3c1-mut.XXXXXX)"; chmod 700 "$W"
trap 'rm -rf "$W"' EXIT
RC=0

# mutate <ID> <Datei relativ> <alt> <neu> <Suite: static|db:<Gruppen>|dbrc:<Gruppen>> <Beschreibung>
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
        static) out="$(php "$m/tests/history/h3c1_static_test.php" "$m" 2>&1)"; rc=$? ;;
        db:*) out="$(H3C1_ONLY="${suite#db:}" php "$m/tests/history/h3c1_test.php" "$m" RR 2>&1)"; rc=$? ;;
        dbrc:*) out="$(H3C1_ONLY="${suite#dbrc:}" php "$m/tests/history/h3c1_test.php" "$m" RC 2>&1)"; rc=$? ;;
    esac
    if [ "$rc" -ne 0 ]; then
        local why
        why="$(echo "$out" | grep -oE 'FAIL [A-Z0-9.-]+' | head -3 | tr '\n' ' ' | sed 's/ $//')"
        [ -n "$why" ] || why="Abbruch: $(echo "$out" | grep -oE 'Uncaught [A-Za-z]+(Exception|Error): [^ ]+( [^ ]+){0,8}' | head -1)"
        echo "  ok   $id erkannt: $desc ($why)"
    else
        echo "  FAIL $id NICHT erkannt: $desc"; RC=1
    fi
    rm -rf "$m"
}

P=web/inc/app/publish/PublishHistoryReadService.php
S=web/inc/app/publish/ZoneSyncReadService.php
F=web/inc/app/publish/ZoneSyncFacts.php
echo "== Mutationsproben H3c1"
mutate MC01 "$P" "\" WHERE a.run_id IN (\$in) AND \" . \$v['sql'] . ' ORDER BY a.run_id, a.zone_id, a.id'" \
    "\" WHERE a.run_id IN (\$in) AND (1 = 1 OR \" . \$v['sql'] . ') ORDER BY a.run_id, a.zone_id, a.id'" db:PA \
    'Versuche eines Laufs ohne Zonenberechtigung (fremde Zone im Publish All)'
mutate MC02 "$P" "        if (\$actor->isAdmin() && \$zoneId === null && \$result === null && \$serverId === null) {
            return \$this->adminOnly(\$actor);" "        if (\$zoneId === null && \$result === null && \$serverId === null) {
            return \$this->actorAccess->activeCondition(\$actor);" db:PA 'Laufsichtbarkeit wie admin für alle Rollen'
mutate MC03 "$P" "' AND EXISTS (SELECT 1 FROM zone_publish_targets vt WHERE vt.attempt_id = va.id AND vt.server_id = ?)'" \
    "' AND EXISTS (SELECT 1 FROM zone_publish_targets vt JOIN zone_publish_attempts vb ON vb.id = vt.attempt_id WHERE vb.run_id = va.run_id AND vt.server_id = ?)'" db:PA \
    'Serverfilter nicht an denselben Versuch gebunden'
mutate MC04 "$P" "\"(\$column IS NULL OR \$column = 'abandoned')\"" "\"\$column IS NULL\"" db:PA 'D3: abandoned nicht als unknown'
mutate MC05 "$P" "        if (\$actor->isAdmin()) {
            \$row['runId'] = (int)\$r['id'];" "        if (true) {
            \$row['runId'] = (int)\$r['id'];" db:PA 'Lauf-ID, Status, Ergebnis, Korrelation, Cleanup für zoneadmin'
mutate MC06 "$P" "            if (\$actor->isAdmin()) {
                \$view += [" "            if (true) {
                \$view += [" db:PA 'Kanaldaten und Fehlertexte für zoneadmin'
mutate MC07 "$P" "return \$actorType === 'dyndns_account' ? 'publish.dyndns' : 'publish.zone';" "return 'publish.zone';" db:PA \
    'Operation publish.dyndns nicht abgeleitet'
mutate MC08 "$P" "        \$snapshot->assertActiveOn(\$this->pdo);
        if (\$max < 1" "        if (\$max < 1" db:SC 'Publish-Quelle liest ohne geprüfte Lesesicht'
mutate MC09 web/inc/app/publish/ServerVerificationStore.php "\" WHERE z.id = ? AND (\$sql) ORDER BY v.server_id\"" \
    "\" WHERE z.id = ? AND (\$sql OR 1 = 1) ORDER BY v.server_id\"" db:SF 'readForZone ohne Berechtigung'
mutate MC10 web/inc/app/publish/SerialReferenceStore.php "\" WHERE z.id = ? AND (\$sql) ORDER BY r.id\"" \
    "\" WHERE z.id = ? AND (\$sql OR 1 = 1) ORDER BY r.id\"" db:SF 'syncRowsForZone ohne Berechtigung'
# H3c2 (M12): Die Fakten lesen über die gebündelten Store-Methoden; MC11/MC14/MC19/MC21/MC26 zielen deshalb auf deren
# Fundstellen (gleiche Semantik), MC31 auf die unveränderte Einzelmethode (eindeutig mit der Folgezeile; erkannt über SF01b).
mutate MC11 web/inc/app/publish/SerialReferenceStore.php "' USING ascii) COLLATE ascii_bin'
            . \" WHERE (\$sql)\"" "' USING ascii) COLLATE ascii_bin AND r.zone_id = z.id'
            . \" WHERE (\$sql)\"" db:SF \
    'B3: Referenzen früherer Zonen-IDs desselben Namens fehlen'
mutate MC12 "$F" "'newSerial' => \$known ? \$hit[0]['soaSerial'] : null, 'newSerialKnown' => \$known," \
    "'newSerial' => \$known ? \$hit[0]['soaSerial'] : \$r['fileSerial'], 'newSerialKnown' => true," db:SF \
    'B3: nicht bestimmbarer Journal-Bezug als bekannt (unbegründete Auflösung)'
mutate MC27 "$F" " || \$hit[0]['runId'] !== \$r['runKey'] => 'contradicting'," " => 'contradicting'," db:SF \
    'R3: Lauf-ID des Journal-Bezugs nicht geprüft'
mutate MC28 "$F" "\$hit[0]['zoneId'] !== \$r['zoneId'] || \$hit[0]['runId']" "\$hit[0]['runId']" db:SF \
    'R3: Zonen-ID des Journal-Bezugs nicht geprüft'
mutate MC13 "$F" "} elseif (\$r['source'] === 'loss') {" \
    "} elseif (\$r['source'] === 'loss' && !in_array(\$r['serverId'], array_column(array_filter(\$raw['serialRefs'], static fn (array \$x): bool => \$x['source'] === 'admin'), 'serverId'), true)) {" \
    db:SF 'B1: administrative Referenz hebt Verlust auf'
mutate MC14 web/inc/app/publish/SerialReferenceStore.php "\" WHERE (\$sql)\" . (\$zoneId === null ? '' : ' AND z.id = ?') . ' ORDER BY z.id, r.id'" \
    "\" WHERE (\$sql) AND (r.order_certain = 1 OR r.file_serial IS NOT NULL OR r.served_serial IS NOT NULL)\" . (\$zoneId === null ? '' : ' AND z.id = ?') . ' ORDER BY z.id, r.id'" db:SF \
    'ungeordnete Beobachtungen ohne Werte entfallen'
mutate MC15 "$S" "\$runMarkers = array_keys(\$store->runMarkers(0));" "\$runMarkers = array_keys(\$store->runMarkers(\$epoch['runKey'] ?? 0));" db:SF \
    'B1: Laufmarke des Epochenlaufs fehlt'
mutate MC25 "$S" "\$runMarkers = array_keys(\$store->runMarkers(0));" "\$runMarkers = \$epoch === null ? [] : array_keys(\$store->runMarkers(0));" db:SF \
    'R4: Laufmarken bei fehlender Epoche verworfen'
mutate MC26 "$S" "foreach (\$zsv->readHistoricForNames(\$acc, \$zoneId) as \$v) {" "foreach ([] as \$v) {" db:SF \
    'R2: Beobachtungen früherer Zonen-IDs fehlen'
mutate MC29 "$P" "        if (\$snapshot !== null && !\$snapshot->usesConnection(\$pdo)) {
            throw new InvalidArgumentException('Lesesicht gehört zu einer anderen Verbindung.');
        }
        if (\$journal" "        if (\$journal" db:SC 'R1: fremde Lesesicht in der Publish History angenommen'
mutate MC30 "$P" "        if (\$journal !== null && !\$journal->usesConnection(\$pdo)) {" "        if (false) {" db:SC \
    'R1: Journal-Leser einer fremden Verbindung angenommen'
mutate MC31 web/inc/app/publish/ServerVerificationStore.php " AND v.zone_id <> z.id\"
            . \" WHERE z.id = ? AND (\$sql) ORDER BY v.zone_id, v.server_id\");" "\"
            . \" WHERE z.id = ? AND (\$sql) ORDER BY v.zone_id, v.server_id\");" db:SF \
    'R2: aktuelle Zone zusätzlich als historische Beobachtung (Vermischung)'
mutate MC32 web/inc/app/history/ZoneHistoryReadService.php "        if (\$publications !== null && !\$publications->usesConnection(\$pdo)) {" "        if (false) {" db:SC \
    'R1: Veröffentlichungsquelle einer fremden Verbindung im Revisionspfad angenommen'
mutate MC16 "$F" "return \$runId < \$epoch['runKey'] ? 'before'" "return \$runId <= \$epoch['runKey'] ? 'before'" db:SF 'B1: Lauf an der Epochengrenze als vor der Epoche'
mutate MC17 web/inc/app/publish/PublishJournalReader.php "\$locks[\"r\$i\"], \$locks['m'])" "\$locks[\"r\$i\"], \$locks[\"r\$i\"])" db:PE \
    'J5: Lebendigkeit ohne Publish-Lock'
mutate MC18 "$F" "if (\$v['lastServedSerial'] !== null && \$v['lastFileSerial'] !== null && \$a['soaSerial'] === \$v['lastServedSerial']
                    && \$a['soaSerial'] === \$v['lastFileSerial']) {" "if (true) {" db:SF 'B2: Kandidaten ohne Serial-Gleichheit'
mutate MC19 web/inc/app/publish/PublishJournalReader.php "            if (self::isReactivation((string)\$row['changes'])) {
                \$out[(int)\$row['zone_id']]" "            if (true) {
                \$out[(int)\$row['zone_id']]" db:SF 'Deaktivierung als Reaktivierung'
mutate MC20 "$F" "                    && \$r['runKey'] === (\$v['lastRunId'] ?? 0) && \$r['orderCertain'] === 1" \
    "                    && \$r['orderCertain'] === 1" db:SF 'M_t ohne Laufschlüssel'
mutate MC21 "$S" "' FROM zones z LEFT JOIN zone_history_state h ON h.zone_id = z.id WHERE (' . \$acc['sql'] . \")\$zf ORDER BY z.id\"" \
    "' FROM zones z LEFT JOIN zone_history_state h ON h.zone_id = z.id WHERE (1 = 1 OR ' . \$acc['sql'] . \"))\$zf ORDER BY z.id\"" db:SF \
    'Fakten einer fremden Zone'
mutate MC22 "$S" "        if (!\$actor->isAdmin()) {
            return null;
        }
        \$adm" "        if (false) {
            return null;
        }
        \$adm" db:SF 'gelöschte Zone für zoneadmin'
mutate MC23 "$P" "        return HistoryCursor::RANK_PUBLISH_RUN;" "        return HistoryCursor::RANK_CHANGE_SET;" db:PE \
    'Keyset: Publish-Quelle mit falschem Rang'
# R5 (Freigabe 07.12.2026): Zonen-Läufe ohne Versuch beim reinen Admin-Zonenfilter
mutate MC33 "$P" " AND NOT EXISTS (SELECT 1 FROM zone_publish_attempts vn WHERE vn.run_id = \$runColumn) AND \" . \$adm['sql']" \
    " AND \" . \$adm['sql']" db:PA 'R5: requested_zone_id als alternative Trefferbedingung auch für Läufe mit Versuchen'
mutate MC34 "$P" "        if (\$actor->isAdmin() && \$zoneId !== null && \$result === null && \$serverId === null) {
            \$adm = \$this->adminOnly(\$actor);" "        if (\$zoneId !== null && \$result === null && \$serverId === null) {
            \$adm = \$this->actorAccess->activeCondition(\$actor);" db:PA 'R5: zusätzliche Sichtbarkeit für zoneadmins'
mutate MC35 "$P" "        if (\$actor->isAdmin() && \$zoneId !== null && \$result === null && \$serverId === null) {
            \$adm" "        if (\$actor->isAdmin() && \$zoneId !== null) {
            \$adm" db:PA 'R5: Lauf ohne Versuch trotz Ergebnis- oder Serverfilter'
mutate MC36 "$P" "            \$row['requestedZoneId'] = \$r['requested_zone_id'] === null ? null : (int)\$r['requested_zone_id'];
            \$row['cleanup'] =" "            \$row['cleanup'] =" db:PA 'R5: requestedZoneId fehlt in der Admin-Laufzeile'
mutate MC37 "$P" "WHERE vn.run_id = \$runColumn) AND \" . \$adm['sql'] . '))';
                \$params = array_merge(\$params, [\$zoneId], \$adm['params']);" "WHERE vn.run_id = \$runColumn)\" . '))';
                \$params = array_merge(\$params, [\$zoneId]);" db:PA 'R5: Pfad ohne Prüfung der aktiven Admin-Rolle in der Anweisung'
mutate MC24 "$P" " AND NOT EXISTS (SELECT 1 FROM zone_history_state zd_pub WHERE zd_pub.zone_id = \$column\"
                . ' AND zd_pub.deleted_at IS NOT NULL))'" "\"
                . ')'" static 'zoneadmin ohne Wächter „gelöschte Zone“ (Publish History)'

echo "ERGEBNIS h3c1_mutation: $([ $RC = 0 ] && echo 'alle Mutationen erkannt' || echo 'FEHLER')"
exit $RC
