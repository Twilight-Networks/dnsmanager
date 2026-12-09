#!/bin/bash
# Datei: tests/ui/run.sh
# Zweck: UI-Golden-Basis (U0) auf einem dedizierten Testsystem (ns1) reproduzierbar ausführen.
#
#   run.sh record  <Commit-SHA>                 Ergebnis erzeugen (z. B. neue Basis)
#   run.sh compare <Commit-SHA> <basis.json> [ausnahmen.json]
#                                                Ergebnis erzeugen und mit der Basis vergleichen (Exit 1 bei Vertragsabweichung)
#   run.sh serve   <Commit-SHA>                 Testkopie je Rolle lokal ausliefern (Screenshots, siehe README)
#   UIG_CSP_REPORT_ONLY=1 run.sh serve <SHA>    CSP Report-Only über die U2-Einstellung, nur in der Testkopie (siehe README)
#   UIG_CSP_MODE=<modus> run.sh serve <SHA>     CSP_MODE enforce|report-only|off nur in der Testkopie (U6; ohne: Standard)
#   run.sh matrix  <Commit-SHA>                 Record-Typ-Matrix (U4-Core, tests/ui/records, siehe README)
#   UIG_RECORDS_MATRIX=1 run.sh serve <SHA>     Testkopie zusätzlich mit der Matrix-Fixture (Erfassung der JS-Daten)
#   UIG_EXTRA_SQL=<datei> run.sh …              zusätzliches Schema-SQL nach dem Schema des Commits (H2a: alter Code mit neuem Schema)
#   UIG_FENCE_DOMAIN=<uuid> run.sh …            AS4b: Fencing-Domäne in Testkonfiguration (FENCE_DOMAIN) und Vorlage
#                                                (system_status.fence_domain) setzen; ohne: Publish fail-closed (AS4b)
#   UIG_FENCE_DOMAIN=<uuid> run.sh h3d <SHA>     H3d: History-Oberfläche (tests/ui/h3d.php unter RR und RC; Testdaten über die
#                                                echten Schreibpfade); UIG_H3D_MUTATIONS=1 zusätzlich Mutationsproben MU01–MU16
#   UIG_H3D_DATA=1 run.sh serve <SHA>           H3d: Testkopie zusätzlich mit den History-Testdaten (Screenshots)
#   UIG_FENCE_DOMAIN=<uuid> run.sh h3e <SHA>     H3e: zonenbezogene History und Synchronisationsstatus (tests/ui/h3e.php unter RR
#                                                und RC); UIG_H3E_MUTATIONS=1 zusätzlich Mutationsproben ME01–ME09
#   UIG_H3E_DATA=1 run.sh serve <SHA>           H3e: Testkopie mit History- und Synchronisations-Testdaten (Screenshots)
#
# Ablauf: eigener GitHub-Klon → git archive des Commits nach /tmp/dnsmgr-uig/app; Konfiguration aus
# web/config/ui_config-sample.php (isolierte DB dnsmgr_uig_*, eigener DB-Benutzer, Log in Datei, Sprache de);
# Update-Quelle der Testkopie auf eine lokale Datei umgestellt; Agent-Platzhalter auf 127.0.0.2/127.0.0.3:443.
# Keine Änderung an der installierten Anwendung, ihrer Datenbank oder Konfiguration. Aufräumen am Ende.
# Ergebnisse bleiben unter $OUT_DIR (Standard /root/dnsmgr-uig-results).
set -uo pipefail
MODE=${1:-}; SHA=${2:-}; BASELINE=${3:-}; ALLOW=${4:-}
H=$(cd "$(dirname "$0")" && pwd)
T=/tmp/dnsmgr-uig
OUT_DIR=${OUT_DIR:-/root/dnsmgr-uig-results}
REPO=${REPO:-https://github.com/Twilight-Networks/dnsmanager.git}
[[ "$MODE" =~ ^(record|compare|serve|matrix|h3d|h3e)$ ]] && [[ "$SHA" =~ ^[0-9a-f]{40}$ ]] || { echo "Aufruf: run.sh record|compare|serve|matrix|h3d|h3e <40-stelliger Commit-SHA> [basis.json] [ausnahmen.json]"; exit 2; }
[ "$MODE" = compare ] && [ ! -f "$BASELINE" ] && { echo "Basisdatei fehlt: $BASELINE"; exit 2; }
[ "${UIG_CSP_REPORT_ONLY:-0}" = 1 ] && [ "$MODE" != serve ] && { echo "UIG_CSP_REPORT_ONLY nur im Modus serve (Golden-Läufe im CSP-Standardmodus)"; exit 2; }
CSPM=${UIG_CSP_MODE:-}
[ -z "$CSPM" ] || { [[ "$CSPM" =~ ^(enforce|report-only|off)$ ]] && [ "$MODE" = serve ]; } || { echo "UIG_CSP_MODE nur im Modus serve und nur enforce|report-only|off"; exit 2; }
CSP_RO=0
if [ "$CSPM" = report-only ] || { [ -z "$CSPM" ] && [ "${UIG_CSP_REPORT_ONLY:-0}" = 1 ]; }; then CSP_RO=1; fi
[ "$(id -u)" = 0 ] || { echo "als root ausführen (php-cgi läuft per sudo als www-data)"; exit 2; }

cleanup() {
  [ -f $T/pids ] && kill $(cat $T/pids) 2>/dev/null
  mariadb -e "DROP DATABASE IF EXISTS dnsmgr_uig_tpl; DROP DATABASE IF EXISTS dnsmgr_uig_app; DROP DATABASE IF EXISTS dnsmgr_uig_h3s; DROP DATABASE IF EXISTS dnsmgr_uig_h3e; DROP USER IF EXISTS 'uigweb'@'localhost'" 2>/dev/null
  cd /; rm -rf $T
}

echo "UI-Golden U0 – $MODE $SHA – $(hostname) $(date '+%F %T')"
for ip in 127.0.0.2 127.0.0.3; do ss -ltn | grep -q " $ip:443 " && { echo "ABBRUCH: $ip:443 belegt"; exit 3; }; done
ss -ltn | grep -qE " (\*|0\.0\.0\.0|\[::\]):443 " && { echo "ABBRUCH: Port 443 auf allen Adressen gebunden – Platzhalter würden kollidieren"; exit 3; }
[ "$(mariadb -N -e "SELECT IS_FREE_LOCK('dnsmanager_publish_all')")" = 1 ] || { echo "ABBRUCH: Publish-Sperre belegt (serverweit, F7)"; exit 3; }
rm -rf $T; mkdir -m 711 $T; mkdir -m 700 $T/sess $T/k; chown www-data:www-data $T/sess; mkdir -m 750 $T/feed; chown root:www-data $T/feed
trap cleanup EXIT

git clone -q "$REPO" $T/repo || { echo "ABBRUCH: Klon"; exit 1; }
git -C $T/repo cat-file -e "$SHA^{commit}" || { echo "ABBRUCH: Commit unbekannt"; exit 1; }
mkdir -m 750 $T/app; git -C $T/repo archive "$SHA" | tar -x -C $T/app
echo "Anwendung: Commit $SHA Tree $(git -C $T/repo rev-parse "$SHA^{tree}")"
echo "Harness:   $H ($(git -C "$H" rev-parse HEAD 2>/dev/null || echo 'kein Git'))"

PW=$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')
c=$T/app/web/config/ui_config.php
cp $T/app/web/config/ui_config-sample.php $c
sed -i -E -e "s/define\('DB_NAME', *'[^']*'\)/define('DB_NAME', 'dnsmgr_uig_app')/" -e "s/define\('DB_USER', *'[^']*'\)/define('DB_USER', 'uigweb')/" \
  -e "s/define\('DB_PASS', *'[^']*'\)/define('DB_PASS', '$PW')/" -e "s/define\('LOG_TARGET', *'[^']*'\)/define('LOG_TARGET', 'apache')/" \
  -e "s/define\('DEFAULT_LANGUAGE', *'[^']*'\)/define('DEFAULT_LANGUAGE', 'de')/" $c
for k in "DB_NAME', 'dnsmgr_uig_app" "DB_USER', 'uigweb" "LOG_TARGET', 'apache" "DEFAULT_LANGUAGE', 'de"; do grep -q "define('$k')" $c || { echo "ABBRUCH: Konfiguration ($k)"; exit 1; }; done
FD=${UIG_FENCE_DOMAIN:-}
if [ -n "$FD" ]; then
  # AS4b: Fencing-Domäne nur in der Testkopie (Datenbankteil nach der Fixture)
  [[ "$FD" =~ ^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$ ]] || { echo "ABBRUCH: UIG_FENCE_DOMAIN ungültig"; exit 2; }
  # Stände vor AS4b kennen den Eintrag nicht (ohne Wirkung); dort vor dem abschließenden ?> ergänzt
  if grep -q "^// define('FENCE_DOMAIN'" $c; then sed -i -e "s#^// define('FENCE_DOMAIN', '[^']*');#define('FENCE_DOMAIN', '$FD');#" $c
  else sed -i -e "/^?>\$/i define('FENCE_DOMAIN', '$FD');" $c; fi
  grep -q "^define('FENCE_DOMAIN', '$FD');" $c || { echo "ABBRUCH: FENCE_DOMAIN in der Testkonfiguration"; exit 1; }
fi
if [ -n "$CSPM" ]; then
  # U6: CSP_MODE ausschließlich in dieser Testkopie (generierte Konfiguration), nie in der installierten Anwendung
  sed -i -e "s#^// define('CSP_MODE', 'enforce');#define('CSP_MODE', '$CSPM');#" $c
  grep -q "^define('CSP_MODE', '$CSPM');" $c || { echo "ABBRUCH: CSP_MODE in der Testkonfiguration"; exit 1; }
  echo "CSP_MODE: $CSPM (nur Testkopie $c)"
fi
if [ "${UIG_CSP_REPORT_ONLY:-0}" = 1 ]; then
  # U2: Report-Only-Einstellung ausschließlich in dieser Testkopie, nie in der installierten Anwendung
  sed -i -e "s#^// define('CSP_REPORT_ONLY', true);#define('CSP_REPORT_ONLY', true);#" $c
  grep -q "^define('CSP_REPORT_ONLY', true);" $c || { echo "ABBRUCH: CSP_REPORT_ONLY in der Testkonfiguration"; exit 1; }
fi
if [ $CSP_RO = 1 ]; then
  # Ratenstatus des Endpunkts in einem eigenen Verzeichnis der Testkopie (wird mit $T entfernt)
  install -d -m 700 -o www-data -g www-data $T/csp-state
  sed -i -e "s#^// define('CSP_REPORT_STATE_DIR', '[^']*');#define('CSP_REPORT_STATE_DIR', '$T/csp-state');#" $c
  grep -q "^define('CSP_REPORT_STATE_DIR', '$T/csp-state');" $c || { echo "ABBRUCH: CSP-Ratenstatus in der Testkonfiguration"; exit 1; }
  echo "CSP Report-Only: aktiv (nur Testkopie $c, Ratenstatus $T/csp-state)"
fi
f=$T/app/web/inc/deploy/CurlUpdateFeed.php
sed -i "s#https://www.twilight-networks.com/dnsmanager-update/latest.json#file://$T/feed/latest.json#" $f
grep -q "file://$T/feed/latest.json" $f || { echo "ABBRUCH: Update-Quelle der Testkopie"; exit 1; }
echo '{"version":"1.2.5","release_date":"2026-11-01","download_url":"https://example.test/download","changelog_url":"https://example.test/changelog"}' > $T/feed/latest.json
chmod 640 $T/feed/latest.json; chown root:www-data $T/feed/latest.json
chown -R root:www-data $T/app; chmod -R o-rwx,g-w $T/app; find $T/app -type d -exec chmod g+x {} +
: > $T/app.log; chown www-data:www-data $T/app.log; chmod 640 $T/app.log

grep -vE '^(CREATE DATABASE|USE )' $T/app/sql/dnsmanager_schema.sql > $T/schema.sql
for d in tpl app; do
  mariadb -e "DROP DATABASE IF EXISTS dnsmgr_uig_$d; CREATE DATABASE dnsmgr_uig_$d CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  mariadb dnsmgr_uig_$d < $T/schema.sql
done
if [ -n "${UIG_EXTRA_SQL:-}" ]; then
  # H2a: zusätzliches Schema-SQL nach dem Schema des Commits (z. B. Migration 002 für "alter Code mit neuem Schema")
  [ -f "$UIG_EXTRA_SQL" ] || { echo "ABBRUCH: UIG_EXTRA_SQL fehlt: $UIG_EXTRA_SQL"; exit 1; }
  for d in tpl app; do mariadb dnsmgr_uig_$d < "$UIG_EXTRA_SQL" || { echo "ABBRUCH: UIG_EXTRA_SQL"; exit 1; }; done
  echo "Zusätzliches Schema: $UIG_EXTRA_SQL (sha256 $(sha256sum "$UIG_EXTRA_SQL" | cut -c1-16)…)"
fi
mariadb -e "DROP USER IF EXISTS 'uigweb'@'localhost'; CREATE USER 'uigweb'@'localhost' IDENTIFIED BY '$PW'; GRANT SELECT, INSERT, UPDATE, DELETE ON dnsmgr_uig_app.* TO 'uigweb'@'localhost'"
php $H/fixture.php | mariadb dnsmgr_uig_tpl || { echo "ABBRUCH: Fixture"; exit 1; }
if [ -n "$FD" ]; then
  mariadb dnsmgr_uig_tpl -e "UPDATE system_status SET fence_domain = '$FD' WHERE id = 1" || { echo "ABBRUCH: fence_domain"; exit 1; }
  echo "Fencing-Domäne (AS4b): Testkonfiguration und Vorlage gesetzt"
fi
if [ "$MODE" = matrix ] || [ "${UIG_RECORDS_MATRIX:-0}" = 1 ]; then
  # U4-Core: zusätzliche Records aller Typen (nur Matrix-Läufe und optional Serve zur Erfassung, nie Golden)
  mariadb dnsmgr_uig_tpl < $H/records/matrix_fixture.sql || { echo "ABBRUCH: Matrix-Fixture"; exit 1; }
  echo "Matrix-Fixture: $(mariadb -N -e 'SELECT COUNT(*) FROM dnsmgr_uig_tpl.records') Records in der Vorlage"
fi

openssl req -x509 -newkey rsa:2048 -nodes -keyout $T/k/s.key -out $T/k/s.pem -days 2 -subj "/CN=ui-golden-stub" 2>/dev/null
: > $T/stub.log; : > $T/pids
for ip in 127.0.0.2 127.0.0.3; do python3 $H/agent_stub.py $ip 443 $T/k/s.pem $T/k/s.key $T/stub.log >/dev/null 2>&1 & echo $! >> $T/pids; done
for i in $(seq 1 25); do [ "$(ss -ltn | grep -cE ' 127\.0\.0\.[23]:443 ')" = 2 ] && break; sleep 0.2; done
echo "Agent-Platzhalter: $(ss -ltn | grep -cE ' 127\.0\.0\.[23]:443 ')/2; PHP $(php -r 'echo PHP_VERSION;'); $(mariadb -N -e 'SELECT VERSION()')"

if [ "$MODE" = serve ]; then
  # Screenshot-Modus: je Rolle ein PHP-Entwicklungsserver nur auf 127.0.0.1 (Zugriff per SSH-Tunnel), bis $T/stop
  # existiert oder MAX_MINUTES (Standard 30) abgelaufen sind; danach Aufräumen wie üblich.
  php $H/serve_sessions.php || { echo "ABBRUCH: Sessions"; exit 1; }
  if [ "${UIG_H3D_DATA:-0}" = 1 ]; then
    # H3d: History-Testdaten über die echten Schreibpfade (nach dem Zurücksetzen und den Anmeldungen, ohne Tests)
    H3D_SCENARIO_ONLY=1 php $H/h3d.php "$(cd $H/../.. && pwd)" || { echo "ABBRUCH: H3d-Testdaten"; exit 1; }
  elif [ "${UIG_H3E_DATA:-0}" = 1 ]; then
    # H3e: History- und Synchronisations-Testdaten (H3d-Szenario und H3e-Szenario, ohne Tests)
    H3E_SCENARIO_ONLY=1 php $H/h3e.php "$(cd $H/../.. && pwd)" || { echo "ABBRUCH: H3e-Testdaten"; exit 1; }
  fi
  install -m 644 -o root -g root $H/serve_router.php $T/serve_router.php   # für www-data lesbar (Harness liegt ggf. unter /root)
  install -d -m 755 -o root -g root $T/ui && install -m 644 -o root -g root $H/showcase/* $T/ui/   # U3: Testseiten unter /__ui/
  if [ "${UIG_RECORDS_MATRIX:-0}" = 1 ]; then
    # U4-Core: Fälle und Erfassungsskript der Record-Matrix unter /__ui/, Ablage der Erfassung in $T/upload
    install -m 644 -o root -g root $H/records/capture.js $T/ui/capture.js
    install -m 644 -o root -g root $H/records/preview_race.js $T/ui/preview_race.js   # U4-UI: Browsertest der Live-Vorschau
    php $H/records/matrix.php --cases-json > $T/ui/cases.json && chmod 644 $T/ui/cases.json
    install -d -m 700 -o www-data -g www-data $T/upload
  fi
  # Ports 1860x: normale Darstellung; 1861x: ohne JavaScript (Router entfernt <script>, UIG_NOJS=1)
  declare -A PORT=([admin]=18601 [zoneadmin]=18602 [anon]=18603)
  for role in admin zoneadmin anon; do
    sid=""; [ -f $T/sid_$role ] && sid=$(cat $T/sid_$role)
    for nojs in 0 1; do
      port=$(( ${PORT[$role]} + nojs * 10 ))
      ss -ltn | grep -q " 127.0.0.1:$port " && { echo "ABBRUCH: Port $port belegt"; exit 3; }
      sudo -u www-data env -i PATH=/usr/bin:/bin UIG_SID="$sid" UIG_NOJS=$nojs UIG_UPLOAD="${UIG_RECORDS_MATRIX:-0}" php -d session.save_path=$T/sess -d error_log=$T/app.log -d log_errors=1 -d display_errors=0 \
        -S 127.0.0.1:$port $T/serve_router.php > /dev/null 2>&1 & echo $! >> $T/pids
    done
  done
  sleep 1; echo "Screenshot-Server: $(ss -ltn | grep -cE ' 127\.0\.0\.1:186[01][123] ')/6 (admin 18601/18611, zoneadmin 18602/18612, anonym 18603/18613; 1861x ohne JS) – Stopp: touch $T/stop"
  for i in $(seq 1 $(( ${MAX_MINUTES:-30} * 12 ))); do [ -e $T/stop ] && break; sleep 5; done
  if [ $CSP_RO = 1 ]; then
    mkdir -p -m 700 "$OUT_DIR"; CSPLOG="$OUT_DIR/csp-${SHA:0:7}-$(date +%Y%m%d-%H%M%S).log"
    grep -E 'event=csp_' $T/app.log > "$CSPLOG"; chmod 600 "$CSPLOG"
    echo "CSP-Berichte im Log: $(grep -c 'event=csp_violation' "$CSPLOG") Verstöße, $(grep -c 'event=csp_report_rate_limited' "$CSPLOG") Ratenbegrenzungen → $CSPLOG"
  fi
  PAT='PHP (Fatal error|Warning|Notice|Deprecated|Parse error)|event=php_error'
  echo "PHP-Meldungen im Log: $(grep -cE "$PAT" $T/app.log)"; grep -E "$PAT" $T/app.log | sed -E 's/^\[[^]]+\] //; s/ time="[^"]+"//' | sort | uniq -c | head -10
  echo "Screenshot-Modus beendet"; exit 0
fi

if [ "$MODE" = h3d ]; then
  # H3d (docs/ui/H3D.md): History-Oberfläche unter REPEATABLE READ und READ COMMITTED (Sitzungsisolation der Testkopie);
  # Testdaten einmal je Lauf, Sicherung in dnsmgr_uig_h3s (beim Aufräumen entfernt). H3D_BASE (optional) = Basis-Commit
  # für den Umfangsnachweis HG04. UIG_H3D_MUTATIONS=1: Mutationsproben MU01–MU16 auf der Testkopie.
  [ -f $T/app/web/pages/history.php ] || { echo "ABBRUCH: Commit ohne History-Oberfläche"; exit 1; }
  rc=0
  for iso in RR RC; do echo "--- H3d $iso"; H3D_ISO=$iso php $H/h3d.php "$(cd $H/../.. && pwd)" || rc=1; done
  if [ "${UIG_H3D_MUTATIONS:-0}" = 1 ]; then echo "--- H3d Mutationsproben"; php $H/h3d_mutations.php "$(cd $H/../.. && pwd)" || rc=1; fi
  echo "Publish-Sperre danach frei: $(mariadb -N -e "SELECT IS_FREE_LOCK('dnsmanager_publish_all')"); Arbeitsverzeichnisse www-data übrig: $(find /tmp -maxdepth 1 -name 'dnsmanager-work-*' -user www-data | wc -l)"
  exit $rc
fi

if [ "$MODE" = h3e ]; then
  # H3e (docs/ui/H3E.md): zonenbezogene History-Einstiege und Synchronisationsstatus unter REPEATABLE READ und READ
  # COMMITTED; Testdaten einmal je Lauf (H3d- und H3e-Szenario), Sicherung in dnsmgr_uig_h3e (beim Aufräumen entfernt).
  # H3E_BASE (optional) = Basis-Commit für den Umfangsnachweis EG06. UIG_H3E_MUTATIONS=1: Mutationsproben ME01–ME09.
  [ -f $T/app/web/pages/zone_sync.php ] || { echo "ABBRUCH: Commit ohne Synchronisationsdetails"; exit 1; }
  rc=0
  for iso in RR RC; do echo "--- H3e $iso"; H3E_ISO=$iso php $H/h3e.php "$(cd $H/../.. && pwd)" || rc=1; done
  if [ "${UIG_H3E_MUTATIONS:-0}" = 1 ]; then echo "--- H3e Mutationsproben"; php $H/h3e_mutations.php "$(cd $H/../.. && pwd)" || rc=1; fi
  echo "Publish-Sperre danach frei: $(mariadb -N -e "SELECT IS_FREE_LOCK('dnsmanager_publish_all')"); Arbeitsverzeichnisse www-data übrig: $(find /tmp -maxdepth 1 -name 'dnsmanager-work-*' -user www-data | wc -l)"
  exit $rc
fi

if [ "$MODE" = matrix ]; then
  mkdir -p -m 700 "$OUT_DIR"; OUT="$OUT_DIR/records-matrix-${SHA:0:7}-$(date +%Y%m%d-%H%M%S).json"
  php $H/records/matrix.php "$OUT" "${UIG_JS_POSTS:-$H/records/js_posts.json}"; rc=$?
  chmod 600 "$OUT" 2>/dev/null
  # U4-Core: Builder/Parser/BIND und DynDNS-Kennzeichen (RR und RC) gegen dieselbe Testkopie
  echo "--- Builder/Parser/BIND"; php $H/records/unit.php "$T/app" "$H" || rc=1
  for iso in RR RC; do echo "--- DynDNS-Kennzeichen $iso"; php $H/records/dyndns_flag.php $iso || rc=1; done
  # RRset-TTL-Konsistenz (RFC 2181 §5.2): Zonendatei, Neuaufbau/Reihenfolge, Vorschau und Record-Liste
  echo "--- RRset-TTL"; php $H/rrset_ttl.php "$OUT_DIR/rrsetttl-${SHA:0:7}-$(date +%Y%m%d-%H%M%S)" || rc=1
  # U4-UI: Vorschau-Endpunkt, Rechte, keine Schreibzugriffe, Vorschau ↔ Zonendatei, No-JS-Vorschau, >500 Zonen;
  # E3-Bytevergleich der Zonendateien gegen eine Basis-Anwendung (UIG_BASE_SHA, z. B. main)
  if [ -f $T/app/web/actions/record_preview.php ]; then
    BASE=""
    if [ -n "${UIG_BASE_SHA:-}" ]; then
      [[ "$UIG_BASE_SHA" =~ ^[0-9a-f]{40}$ ]] && git -C $T/repo cat-file -e "$UIG_BASE_SHA^{commit}" || { echo "ABBRUCH: UIG_BASE_SHA"; exit 1; }
      mkdir -m 750 $T/base; git -C $T/repo archive "$UIG_BASE_SHA" | tar -x -C $T/base; BASE=$T/base
      echo "Basis (E3): Commit $UIG_BASE_SHA"
    fi
    echo "--- U4-UI"; php $H/records/u4ui.php "${UIG_JS_POSTS:-$H/records/js_posts.json}" "$BASE" || rc=1
  fi
  # U5a: Dashboard, Zonenliste, Zoneneditor (Rollen, No-JS, S21, >500 Zonen)
  if [ -f $T/app/web/templates/zone_editor_form.php ]; then
    echo "--- U5a"; php $H/u5a.php || rc=1
  fi
  # U5b: Server, DynDNS, Benutzer (Rollen, No-JS-Passwort/Deaktivierung/Reload, Schutzregeln)
  if [ -f $T/app/web/templates/user_editor_form.php ]; then
    echo "--- U5b"; php $H/u5b.php || rc=1
  fi
  # NS am Zonen-Apex und Groß-/Kleinschreibung (PR C): Neuanlage, Neuaufbau, manuelle Apex-Records, Fixture-Zonendateien
  echo "--- NS-Apex"; php $H/ns_apex.php "$OUT_DIR/nsapex-${SHA:0:7}-$(date +%Y%m%d-%H%M%S)" || rc=1
  # DynDNS-Kennzeichnung in der Record-Verwaltung (verwaltet, reserviert/Konflikt, manuell)
  echo "--- DynDNS-Kennzeichnung"; php $H/dyndns_marking.php || rc=1
  # E158 (Paket E128): neue Zonennamen ohne abschließenden Punkt, Altbestand bearbeitbar (nur Stände mit E158)
  if grep -q "ERR_ZONE_NAME_TRAILING_DOT" $T/app/web/inc/validators.php; then
    echo "--- E158 Zonenname"; php $H/zone_name_e158.php || rc=1
  fi
  # U6: CSP-Modi und exakte Headerwerte je Antworttyp (Seite, Login, Redirect, 403, DynDNS-API, Report-Endpunkt)
  if grep -q "CSP_MODE" $T/app/web/inc/web/csp.php; then
    echo "--- U6"; php $H/u6.php || rc=1
  fi
  # SOA-MNAME: Neuanlage/Änderung Forward und Reverse, erzeugte Zonendatei, unabhängige Auswertung (für jeden Stand)
  SOA_OUT="$OUT_DIR/soa-${SHA:0:7}-$(date +%Y%m%d-%H%M%S)"
  echo "--- SOA-MNAME"; php $H/soa_mname.php "$SOA_OUT" || rc=1
  # SOA-Konsistenz (PR B): Übernahme, Masterwechsel, Umbenennung, Rollback, Nebenläufigkeit (RR und RC)
  if [ -f $T/app/web/inc/app/zones/SoaMname.php ]; then
    for iso in RR RC; do echo "--- SOA-Konsistenz $iso"; php $H/soa_consistency.php $iso || rc=1; done
  fi
  echo "Publish-Sperre danach frei: $(mariadb -N -e "SELECT IS_FREE_LOCK('dnsmanager_publish_all')")"
  exit $rc
fi

php $H/cases.php $T/result.json "$SHA"; rc=$?
[ $rc = 0 ] || { echo "ABBRUCH: Fälle (Exit $rc)"; exit 1; }
echo "--- Agent-Platzhalter-Aufrufe:"; sort $T/stub.log | uniq -c
mkdir -p -m 700 "$OUT_DIR"
OUT="$OUT_DIR/ui-golden-${SHA:0:7}-$(date +%Y%m%d-%H%M%S).json"
cp $T/result.json "$OUT"; chmod 600 "$OUT"; echo "Ergebnis: $OUT"
rc=0
if [ "$MODE" = compare ]; then php $H/compare.php "$BASELINE" "$OUT" ${ALLOW:+"$ALLOW"}; rc=$?; fi
echo "Publish-Sperre danach frei: $(mariadb -N -e "SELECT IS_FREE_LOCK('dnsmanager_publish_all')"); Arbeitsverzeichnisse www-data übrig: $(find /tmp -maxdepth 1 -name 'dnsmanager-work-*' -user www-data | wc -l)"
exit $rc
