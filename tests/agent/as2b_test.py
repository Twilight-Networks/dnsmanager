#!/usr/bin/env python3
# Datei: tests/agent/as2b_test.py
# Zweck: Abnahmesuite AS2b (Nachverifikation nach dem Reload, Nachweis der Entfernung, Polling, Zeitbudget) gegen die
#        INSTALLIERTE BIND-Instanz einer Test-VM (CLAUDE.md §5, E112). Wie AS2a läuft der Agent-Code des Prüfstands als
#        www-data über einen temporären PHP-HTTP-Server (php -S) gegen das echte /etc/bind, den echten named und rndc.
#        Hilfsfunktionen (Agent, Sicherung, Rückbau) stammen unverändert aus as2a_test.py. Testzonen tragen das Suffix
#        as2b.test bzw. as2b-solo.test. Vorher wird /etc/bind gesichert; am Ende wird der Ausgangszustand wiederhergestellt
#        und nachgewiesen (Gruppe Z).
#
# Gruppen:
#   V  conf_sync: verified (neue Zone, Änderung, Unterzone, große Zone, nach abgelehntem zone_sync), Antwortvertrag
#   N  conf_sync: nie positiv ohne Nachweis (Datei ungültig/fehlt, andere Serial, SERVFAIL, K strukturell, DNS blockiert,
#      Reload gescheitert, Großbuchstaben)
#   R  zone_cleanup: absent / still_served / unknown (ohne und mit Elternzone, große Zone, weiter konfiguriert, Reload
#      gescheitert, Kontrollzone fehlt, Großbuchstaben, DNS blockiert, viele Zonen), Kontrollabfragen je Runde
#   E  E128: Zonennamen mit Großbuchstaben, abschließendem Punkt, beidem und Reverse mit Großbuchstaben – zone_sync
#      (Erst- und Folgeveröffentlichung, enforce und observe), conf_sync verified, zone_verify verified, Cleanup aufgelöst;
#      abweichende Schreibweise und x.test/x.test. weiter fail-closed; unzulässiger Name weiter 400; Review (E159): Cleanup
#      behält nicht eindeutig zugeordnete bzw. nicht eingebundene Verwaiste vollständig (.conf, db.<base>, Include);
#      Nachreview: Include ohne Herkunftsnachweis (E15), keine Neueinbindung (E16), Pfade mit „..“/„.“ (E17);
#      E160–E164: verschachtelter Include (E18), Include außerhalb von zones.conf (E19), Glob (E20), weitere Anweisung
#      (E21), Symlink (E22), Hardlink (E23), fremder Eigentümer (E24), gemischt mit Runde 2 (E25), Glob über den
#      Wiederherstellungsbereich (E26), Geheimnis gleicher Länge (E27), Wiederherstellung am Endpunkt (E28); Review:
#      relativer file-Pfad (E29), Symlink am Kandidatenpfad (E30)
#   B  Zeitbudget: Eintrittsschwelle des Vorabnachweises knapp unter/über 20 s, größter Verbrauch, späte Sperre, Sperre
#      während der Nachverifikation gehalten, jeder Aufruf < 25 s
#   M  Mutationsproben MV01–MV49 (Live-Szenario und reine Tests gegen die mutierte Kopie)
#   Z  Rückbau
#
# Aufruf (root): as2b_test.py --src <Checkout> --out <Ergebnisverzeichnis> [--groups VNREBM]

import argparse
import base64
import fcntl
import json
import os
import re
import shutil
import subprocess
import sys
import tarfile
import threading
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import as2a_test as A  # noqa: E402

from as2a_test import (CONFDIR, ZONES, ZONESCONF, check, conf_text, dig, j, managed, put_incfile,  # noqa: E402
                       put_managed_raw, rndc_reload, sh, sha, inc_zone, wait_serial, write_inc, zone_text)


def log(msg):
    """Protokoll dieser Suite (as2b_test.log); check() der Basis-Suite verwendet dieselbe Funktion (A.log)."""
    print(msg, flush=True)
    with open(os.path.join(A.OUT, 'as2b_test.log'), 'a') as f:
        f.write(msg + '\n')


A.log = log

WORK = '/tmp/as2b-run'
LOCK = f'{ZONES}/.dnsmanager-agent.lock'
MSG_CS = 'Zonen-Konfiguration übernommen, zones.conf neu geschrieben.'
MSG_CL = 'Verwaiste Zonen entfernt, zones.conf neu geschrieben.'
TIMINGS = []


def v(r):
    return j(r, 'verification') or {}


def zr(r):
    return {x['zone']: x for x in (j(r, 'zones') or [])}


def classify(kind, r):
    php = os.path.join(A.SRC, 'tests', 'agent', 'as2a_classify.php')
    return sh(['php', php, A.SRC, kind, str(r['status']), r['raw'].decode()], check_rc=False).stdout.strip()


def install(a, name, serial, cs=True):
    """Zone über den Agenten installieren (zone_sync, danach conf_sync) und laden."""
    r = a.zs(name, serial)
    if cs:
        r = a.cs(name)
    wait_serial(name, serial)
    return r


def big_zone(name, serial, n=300000):
    lines = [zone_text(name, serial).rstrip('\n')]
    lines += [f'h{i} IN A 10.{(i >> 16) & 255}.{(i >> 8) & 255}.{i & 255}' for i in range(1, n + 1)]
    return '\n'.join(lines) + '\n'


def hold_lock_for(seconds):
    """Agent-Sperre jetzt nehmen und nach `seconds` in einem Thread freigeben (Restzeit beim Sperrerwerb steuern)."""
    fh = open(LOCK, 'r')
    fcntl.flock(fh, fcntl.LOCK_EX)

    def rel():
        time.sleep(seconds)
        fcntl.flock(fh, fcntl.LOCK_UN)
        fh.close()
    t = threading.Thread(target=rel, daemon=True)
    t.start()
    return t


def dns_block():
    sh('iptables -I INPUT -i lo -p udp --dport 53 -j DROP; iptables -I INPUT -i lo -p tcp --dport 53 -j DROP')


def dns_unblock():
    sh('iptables -D INPUT -i lo -p udp --dport 53 -j DROP; iptables -D INPUT -i lo -p tcp --dport 53 -j DROP', check_rc=False)


def slow_lp(seconds):
    """named-checkconf, das nur für -l und -p verzögert (Vorabnachweis), nicht für den Preflight."""
    p = os.path.join(A.WORK, 'as2a-slow-cc-lp')
    with open(p, 'w') as f:
        f.write(f'#!/bin/sh\ncase "$1" in -l|-p) sleep {seconds};; esac\nexec /usr/bin/named-checkconf "$@"\n')
    os.chmod(p, 0o755)
    return p


def slow_preflight(seconds):
    """named-checkconf, das nur den Preflight (ohne -l/-p) verzögert."""
    p = os.path.join(A.WORK, 'as2a-slow-cc-pre')
    with open(p, 'w') as f:
        f.write(f'#!/bin/sh\ncase "$1" in -l|-p) ;; *) sleep {seconds};; esac\nexec /usr/bin/named-checkconf "$@"\n')
    os.chmod(p, 0o755)
    return p


def keep_list(state, extra=()):
    """valid_zones: Ausgangszonen und alle vorhandenen Testzonen außer den zu entfernenden."""
    present = [f[:-5] for f in os.listdir(CONFDIR) if f.endswith('.conf')]
    return sorted(set(state['zones']) | {z for z in present if z not in extra})


def cs_other_spelling(a, name, other, serial):
    """E128: verwaltete Dateien db.<name> und db.<other> (gleiche Zone, gleiche Serial); die Konfiguration von <name>
    verweist auf db.<other>. Die Zone wird ausgeliefert, K für die Anfrage <name> bleibt unbestimmbar."""
    put_managed_raw(name, zone_text(name.rstrip('.').lower(), serial))
    put_managed_raw(other, zone_text(name.rstrip('.').lower(), serial))
    text = f'zone "{name}" {{\n    type master;\n    file "{ZONES}/db.{other}";\n    \n}};'
    return a.cs(name, text=text)


def includes():
    """Include-Liste der aktuellen zones.conf in Reihenfolge."""
    return re.findall(r'^include "([^"]+)";$', open(ZONESCONF).read(), re.M)


def bind_directory():
    """Option directory der installierten BIND-Konfiguration (für relative file-Pfade)."""
    return re.search(r'directory "([^"]+)"', sh(['named-checkconf', '-p']).stdout).group(1)


AREA = f'{ZONES}/.dnsmanager-recovery'   # E160: Wiederherstellungsbereich


def checkconf_ok():
    return sh(['named-checkconf'], check_rc=False).returncode == 0


def put_orphan(name, text=None, db=True, owner=True):
    """Verwaiste .conf ohne den Agenten (nicht in zones.conf) und ggf. db.<name>; Eigentümer www-data bzw. root."""
    if db:
        put_managed_raw(name, zone_text(name, 1))
    p = f'{CONFDIR}/{name}.conf'
    with open(p, 'w') as fh:
        fh.write(conf_text(name) if text is None else text)
    os.chmod(p, 0o644)
    if owner:
        shutil.chown(p, 'www-data', 'www-data')
    return p


def drop(*names):
    for n in names:
        for p in (f'{CONFDIR}/{n}.conf', managed(n)):
            if os.path.lexists(p):
                os.unlink(p)


def crash_state(a, kind, bases=()):
    """E160: Zustand eines abgebrochenen Cleanups mit den Funktionen des Agent-Baums herstellen (als www-data)."""
    php = os.path.join(A.SRC, 'tests', 'agent', 'e160_crash_state.php')
    return sh(['setpriv', '--reuid=www-data', '--regid=www-data', '--init-groups', 'php', php, a.root, a.cfg, kind] + list(bases), check_rc=False)


def recover_as_agent(agent_root, cfg):
    php = os.path.join(A.SRC, 'tests', 'agent', 'e160_recover_cli.php')
    return sh(['setpriv', '--reuid=www-data', '--regid=www-data', '--init-groups', 'php', php, agent_root, cfg], check_rc=False)


def unchanged_since(t0):
    return A.tree_sums() == t0 and not os.path.lexists(AREA) and checkconf_ok()


def secret_checkconf(keyfile, sec1, sec2):
    """named-checkconf, das beim zweiten Aufruf mit -p (Entfernungsnachweis) das Geheimnis eines Schlüssels durch ein
    gleich langes ersetzt (Änderung, die named-checkconf -x nicht zeigt)."""
    cnt = os.path.join(A.WORK, 'e27.count')
    if os.path.exists(cnt):
        os.unlink(cnt)
    p = os.path.join(A.WORK, 'as2b-e27-cc')
    with open(p, 'w') as f:
        f.write(f'#!/bin/sh\nif [ "$1" = "-p" ]; then n=$(cat {cnt} 2>/dev/null || echo 0); n=$((n+1)); echo $n > {cnt}; '
                f'if [ $n -eq 2 ]; then printf \'key "e27k" {{ algorithm hmac-sha256; secret "{sec2}"; }};\\n\' > {keyfile}; fi; fi\n'
                'exec /usr/bin/named-checkconf "$@"\n')
    os.chmod(p, 0o755)
    os.chmod(A.WORK, 0o777)   # Zähler für www-data (Test-Arbeitsverzeichnis)
    return p


def group_e160(a, state, u):
    """E160–E164 (Abschlussreview E159): Entfernungsnachweis am nachgestellten Endzustand gegen das installierte BIND."""
    G = 'E'
    a.config('enforce')
    # E18: verschachtelter Include zones.conf → e18keep.conf → verwaiste .conf ohne Zone bzw. mit fremder Zonenanweisung
    k18, o18a, o18b = 'e18keep.as2b-solo.test', 'e18acl.as2b-solo.test', 'e18frm.as2b-solo.test'
    p25 = 'e25ok.as2b-solo.test'   # für E25 vorab (conf_sync bindet später alle .conf ein)
    for n in (k18, p25):
        zsn(a, n, 1)
        a.cs(n)
        wait_serial(n, 1)
    pa = put_orphan(o18a, text='acl "e18acl" { 192.0.2.18; };\n')
    zf = put_incfile('e18z.as2b-solo.test', 1)
    pb = put_orphan(o18b, text=inc_zone('e18z.as2b-solo.test', zf) + '\n')
    kp = f'{CONFDIR}/{k18}.conf'
    keep_text = open(kp).read()
    with open(kp, 'a') as fh:
        fh.write(f'\ninclude "{pa}";\ninclude "{pb}";\n')
    rndc_reload()
    t0 = A.tree_sums()
    r = a.cl(keep_list(state, [o18a, o18b, u]))
    res = zr(r)
    check(G, 'E18 verschachtelter Include (zones.conf → .conf → verwaiste .conf ohne Zone bzw. mit fremder Zone) ⇒ beide orphan_still_included, nichts verändert, gültig',
          r['status'] == 409 and j(r, 'code') == 'orphan_unresolved' and j(r, 'effect') == 'none'
          and all(res.get(x, {}).get('served_reason') == 'orphan_still_included' and res[x].get('conf') == 'kept' for x in (o18a, o18b))
          and unchanged_since(t0), json.dumps([r['status'], j(r, 'code'), res]))
    # E25: gemischt – verschachtelt eingebundene Verwaiste behalten (E164 zugeordnet), die andere in Runde 2 entfernt
    inc_before = includes()
    r = a.cl(keep_list(state, [o18a, p25, u]))
    res = zr(r)
    check(G, 'E25 gemischt: verschachtelt eingebundene Verwaiste behalten (orphan_still_included), andere in Runde 2 entfernt, Include-Liste ohne den entfernten',
          r['status'] == 500 and j(r, 'code') == 'cleanup_incomplete' and j(r, 'effect') == 'partial'
          and res.get(o18a, {}).get('served_reason') == 'orphan_still_included' and os.path.exists(pa)
          and res.get(p25, {}).get('conf') == 'removed' and res[p25].get('served') == 'absent' and not os.path.exists(managed(p25))
          and includes() == [x for x in inc_before if x != f'{CONFDIR}/{p25}.conf'] and not os.path.lexists(AREA) and checkconf_ok(),
          json.dumps([r['status'], j(r, 'code'), j(r, 'effect'), res]))
    with open(kp, 'w') as fh:
        fh.write(keep_text)
    drop(o18a, o18b)
    rndc_reload()
    # E19: Include außerhalb von zones.conf (named.conf.local → Testdatei → verwaiste .conf)
    o19 = 'e19loc.as2b-solo.test'
    p19 = put_orphan(o19, text='acl "e19acl" { 192.0.2.19; };\n')
    write_inc([f'include "{p19}";'])
    rndc_reload()
    t0 = A.tree_sums()
    r = a.cl(keep_list(state, [o19, u]))
    check(G, 'E19 Include außerhalb von zones.conf ⇒ orphan_still_included, nichts verändert',
          r['status'] == 409 and zr(r).get(o19, {}).get('served_reason') == 'orphan_still_included' and unchanged_since(t0), json.dumps([r['status'], zr(r)]))
    write_inc([])
    drop(o19)
    # E20: Glob-Include erfasst die verwaiste .conf
    o20 = 'e20glob.as2b-solo.test'
    put_orphan(o20, text='acl "e20acl" { 192.0.2.20; };\n')
    write_inc([f'include "{CONFDIR}/e20g*.conf";'])
    rndc_reload()
    t0 = A.tree_sums()
    r = a.cl(keep_list(state, [o20, u]))
    check(G, 'E20 Glob-Include erfasst die verwaiste .conf ⇒ orphan_still_included (Pfad und Trefferbedingung bleiben während der Prüfung), nichts verändert',
          r['status'] == 409 and zr(r).get(o20, {}).get('served_reason') == 'orphan_still_included' and unchanged_since(t0), json.dumps([r['status'], zr(r)]))
    write_inc([])
    drop(o20)
    rndc_reload()
    # E21: eingebundene Verwaiste mit weiterer Anweisung (acl) – Entfernen änderte mehr als die Zone
    o21 = 'e21acl.as2b-solo.test'
    zsn(a, o21, 1)
    a.cs(o21, text=conf_text(o21) + '\nacl "e21acl" { 192.0.2.21; };\n')
    wait_serial(o21, 1)
    t0 = A.tree_sums()
    r = a.cl(keep_list(state, [o21, u]))
    check(G, 'E21 eingebundene Verwaiste mit weiterer Anweisung ⇒ config_change_unexpected (E161), nichts verändert, weiter ausgeliefert',
          r['status'] == 409 and zr(r).get(o21, {}).get('served_reason') == 'config_change_unexpected' and unchanged_since(t0)
          and dig(o21)['serial'] == 1, json.dumps([r['status'], zr(r)]))
    a.cs(o21)
    # E22: fremde Zone nutzt db.<base> über einen Symlink
    o22 = 'e22sym.as2b-solo.test'
    zsn(a, o22, 1)
    a.cs(o22)
    wait_serial(o22, 1)
    os.makedirs(A.INCDIR, exist_ok=True)
    os.chmod(A.INCDIR, 0o755)
    ln = f'{A.INCDIR}/db.e22link'
    os.symlink(managed(o22), ln)
    write_inc([inc_zone('e22ln.as2b-solo.test', ln)])
    rndc_reload()
    t0 = A.tree_sums()
    r = a.cl(keep_list(state, [o22, u]))
    check(G, 'E22 fremde Zone nutzt db.<base> über einen Symlink ⇒ file_identity_shared (E162), nichts verändert',
          r['status'] == 409 and zr(r).get(o22, {}).get('served_reason') == 'file_identity_shared' and unchanged_since(t0), json.dumps([r['status'], zr(r)]))
    write_inc([])
    os.unlink(ln)
    rndc_reload()
    # E23: Hardlink auf db.<base>
    o23 = 'e23hard.as2b-solo.test'
    zsn(a, o23, 1)
    a.cs(o23)
    wait_serial(o23, 1)
    hl = f'{A.INCDIR}/db.e23hard'
    os.link(managed(o23), hl)
    t0 = A.tree_sums()
    r = a.cl(keep_list(state, [o23, u]))
    check(G, 'E23 Hardlink auf db.<base> ⇒ file_identity_shared (E162), nichts verändert',
          r['status'] == 409 and zr(r).get(o23, {}).get('served_reason') == 'file_identity_shared' and unchanged_since(t0), json.dumps([r['status'], zr(r)]))
    os.unlink(hl)
    # E24: fremder Eigentümer (root) – exakte Wiederherstellung nicht möglich
    o24 = 'e24root.as2b-solo.test'
    put_orphan(o24, owner=False)
    t0 = A.tree_sums()
    r = a.cl(keep_list(state, [o24, u]))
    check(G, 'E24 verwaiste .conf eines fremden Eigentümers ⇒ orphan_file_unsupported, nichts verändert',
          r['status'] == 409 and zr(r).get(o24, {}).get('served_reason') == 'orphan_file_unsupported' and unchanged_since(t0), json.dumps([r['status'], zr(r)]))
    drop(o24)
    # E26: Glob über den Wiederherstellungsbereich – Sicherungen sind für BIND ungültig
    dummy = f'{ZONES}/.dnsmanager-e160x'
    os.makedirs(dummy, mode=0o755, exist_ok=True)
    open(f'{dummy}/x.conf', 'w').close()
    write_inc([f'include "{ZONES}/.dnsmanager-*/*";'])
    rndc_reload()
    p26 = 'e26area.as2b-solo.test'
    zsn(a, p26, 1)
    a.cs(p26)
    wait_serial(p26, 1)
    t0 = A.tree_sums()
    r = a.cl(keep_list(state, [p26, u]))
    check(G, 'E26 Glob erfasst den Wiederherstellungsbereich ⇒ Sicherungen ungültig ⇒ Prüfung scheitert, nichts entfernt, alles zurückgeführt',
          r['status'] in (409, 422) and os.path.exists(f'{CONFDIR}/{p26}.conf') and os.path.exists(managed(p26)) and unchanged_since(t0)
          and dig(p26)['serial'] == 1, json.dumps([r['status'], j(r, 'code'), zr(r)]))
    write_inc([])
    shutil.rmtree(dummy)
    rndc_reload()
    # E27: Geheimnis gleicher Länge ändert sich zwischen Vorabnachweis und Entfernungsnachweis (für -x unsichtbar)
    kf = f'{A.INCDIR}/e27key.conf'
    sec1, sec2 = base64.b64encode(b'A' * 32).decode(), base64.b64encode(b'B' * 32).decode()
    with open(kf, 'w') as fh:
        fh.write(f'key "e27k" {{ algorithm hmac-sha256; secret "{sec1}"; }};\n')
    os.chmod(kf, 0o644)
    shutil.chown(kf, 'www-data', 'www-data')
    write_inc([f'include "{kf}";'])
    rndc_reload()
    p27 = 'e27sec.as2b-solo.test'
    zsn(a, p27, 1)
    a.cs(p27)
    wait_serial(p27, 1)
    zc0 = sha(ZONESCONF)
    a.config('enforce', bind_named_checkconf=secret_checkconf(kf, sec1, sec2))
    r = a.cl(keep_list(state, [p27, u]))
    a.config('enforce')
    check(G, 'E27 Geheimnis gleicher Länge geändert (für named-checkconf -x unsichtbar) ⇒ config_change_unexpected (E161), nichts entfernt',
          r['status'] == 409 and zr(r).get(p27, {}).get('served_reason') == 'config_change_unexpected' and os.path.exists(managed(p27))
          and sha(ZONESCONF) == zc0 and not os.path.lexists(AREA) and sec2 in open(kf).read(), json.dumps([r['status'], zr(r)]))
    write_inc([])
    os.unlink(kf)
    rndc_reload()
    # E28: Wiederherstellung am Anfang eines schreibenden Endpunkts (E163)
    o28 = 'e28rec.as2b-solo.test'
    zsn(a, o28, 1)
    a.cs(o28)
    wait_serial(o28, 1)
    t0 = A.tree_sums()
    cst = crash_state(a, 'prepared', [o28])
    mid = (cst.returncode == 0, open(f'{CONFDIR}/{o28}.conf').read().startswith('dnsmanager-e160-sentinel'), os.path.exists(f'{AREA}/journal'),
           f'{CONFDIR}/{o28}.conf' not in includes())
    a.config('off')
    r = zsn(a, k18, 2)
    a.config('enforce')
    t1 = A.tree_sums()
    check(G, 'E28a Abbruch vor dem Festschreibpunkt, nächster zone_sync (Modus off) ⇒ Original, Rechte und bisherige zones.conf zurück, Bereich entfernt',
          all(mid) and r['status'] == 200 and {k: v for k, v in t1.items() if k != managed(k18)} == {k: v for k, v in t0.items() if k != managed(k18)}
          and not os.path.lexists(AREA) and checkconf_ok() and dig(o28)['serial'] == 1, json.dumps([mid, cst.stderr[-200:], r['status'], j(r, 'code')]))
    cst = crash_state(a, 'committed', [o28])
    r = a.cs(k18)
    check(G, 'E28b Abbruch nach dem Festschreibpunkt, nächster conf_sync (enforce) ⇒ Entfernung abgeschlossen (.conf, db.<base>), Bereich entfernt',
          cst.returncode == 0 and r['status'] == 200 and not os.path.exists(f'{CONFDIR}/{o28}.conf') and not os.path.exists(managed(o28))
          and not os.path.lexists(AREA) and checkconf_ok(), json.dumps([cst.stderr[-200:], r['status'], j(r, 'code')]))
    crash_state(a, 'foreign')
    t0 = A.tree_sums()
    r = zsn(a, k18, 3)
    check(G, 'E28c Bereich nicht eindeutig (fremde Datei) ⇒ 500 cleanup_recovery_failed, effect none, keine Änderung',
          r['status'] == 500 and j(r, 'code') == 'cleanup_recovery_failed' and j(r, 'effect') == 'none' and A.tree_sums() == t0
          and dig(k18)['serial'] == 2, json.dumps([r['status'], j(r, 'code'), j(r, 'effect')]))
    shutil.rmtree(AREA)
    rndc_reload()
    # E29 (Review E162): fremde Zone mit RELATIVEM file-Pfad (gegen directory) auf einen Symlink zu db.<base>
    o29 = 'e29rel.as2b-solo.test'
    zsn(a, o29, 1)
    a.cs(o29)
    wait_serial(o29, 1)
    d = bind_directory()
    ln29 = os.path.join(d, 'as2a-e29-link')
    os.symlink(managed(o29), ln29)
    write_inc([inc_zone('e29ln.as2b-solo.test', 'as2a-e29-link')])
    rndc_reload()
    t0 = A.tree_sums()
    r = a.cl(keep_list(state, [o29, u]))
    check(G, 'E29 relativer file-Pfad (gegen directory) über Symlink auf db.<base> ⇒ file_identity_shared, nichts verändert',
          r['status'] == 409 and zr(r).get(o29, {}).get('served_reason') == 'file_identity_shared' and unchanged_since(t0)
          and os.path.exists(managed(o29)), json.dumps([r['status'], zr(r)]))
    write_inc([])
    os.unlink(ln29)
    rndc_reload()
    # E30 (Review E162): Kandidatenpfad ist ein Symlink auf eine fremde Datei (Eigentümer Agent) ⇒ Ziel unangetastet
    o30 = 'e30sym.as2b-solo.test'
    os.makedirs(A.INCDIR, exist_ok=True)
    os.chmod(A.INCDIR, 0o755)
    tgt = f'{A.INCDIR}/e30ziel.conf'
    with open(tgt, 'w') as fh:
        fh.write('acl "e30acl" { 192.0.2.30; };\n')
    shutil.chown(tgt, 'www-data', 'www-data')
    os.symlink(tgt, f'{CONFDIR}/{o30}.conf')
    t0 = A.tree_sums()
    r = a.cl(keep_list(state, [o30, u]))
    check(G, 'E30 Symlink am Kandidatenpfad (Ziel fremd, Eigentümer Agent) ⇒ orphan_file_unsupported, Ziel und Symlink unverändert',
          r['status'] == 409 and zr(r).get(o30, {}).get('served_reason') == 'orphan_file_unsupported' and unchanged_since(t0)
          and os.path.islink(f'{CONFDIR}/{o30}.conf'), json.dumps([r['status'], zr(r)]))
    os.unlink(f'{CONFDIR}/{o30}.conf')
    os.unlink(tgt)


def norm(name):
    return name.rstrip('.').lower()


def zsn(a, name, serial):
    """zone_sync mit Zoneninhalt zum normalisierten Namen (wie der Core: absolute Namen ohne doppelten Punkt)."""
    return a.zs(name, serial, raw=zone_text(norm(name), serial))


def timing(tid, r):
    TIMINGS.append((tid, r['dt'], v(r).get('rounds'), v(r).get('elapsed_ms'), v(r).get('window_ms')))


# ------------------------------------------------------------------------------------------------------------------
# Gruppe E – E128: Identität normalisiert, verwalteter Pfad aus der Schreibweise der Anfrage (E154–E156)
# ------------------------------------------------------------------------------------------------------------------
E_NAMES = [('E1Up.as2b-solo.test', 'Großbuchstaben'), ('e2dot.as2b-solo.test.', 'abschließender Punkt'),
           ('E3Both.as2b-solo.TEST.', 'Großbuchstaben und Punkt'), ('C.B.A.3.ip6.arpa', 'Reverse mit Großbuchstaben')]


def group_e(a, state):
    G = 'E'
    a.config('enforce')
    for i, (n, what) in enumerate(E_NAMES, 1):
        z = norm(n)
        r = zsn(a, n, 1)
        sc = j(r, 'serial_check') or {}
        check(G, f'E{i}a T1 Erstveröffentlichung ({what}, enforce) ⇒ übernommen', r['status'] == 200 and sc.get('decision') == 'accept'
              and os.path.exists(managed(n)), json.dumps([r['status'], j(r, 'code'), sc]))
        r = a.cs(n)
        wait_serial(z, 1)
        vv = v(r)
        check(G, f'E{i}b T5 conf_sync ({what}) ⇒ verified', r['status'] == 200 and vv.get('state') == 'verified' and vv.get('zone') == z
              and vv.get('file_serial') == 1 and vv.get('served_serial') == 1 and vv.get('file_sha256') == sha(managed(n))
              and vv.get('config_state') == 'yes', json.dumps(vv))
        r = zsn(a, n, 2)
        sc = j(r, 'serial_check') or {}
        ok_sync = wait_serial(z, 2)
        check(G, f'E{i}c T2 Folgeveröffentlichung ({what}, enforce, K = ja) ⇒ übernommen, Datei-Serial 1 newer', r['status'] == 200
              and sc.get('decision') == 'accept' and sc.get('file_state') == 'valid' and sc.get('file_serial') == 1 and sc.get('cmp_file') == 'newer'
              and sc.get('config_state') == 'yes' and sc.get('served_serial') == 1 and ok_sync, json.dumps([r['status'], j(r, 'code'), sc]))
        r = a.cs(n)
        check(G, f'E{i}d T5 conf_sync nach Folgeveröffentlichung ({what}) ⇒ verified 2', v(r).get('state') == 'verified'
              and v(r).get('served_serial') == 2, json.dumps(v(r)))
        r = a.req('zones/zone_verify.php', {'zone_name': n})
        vv = v(r)
        check(G, f'E{i}e T6 zone_verify ({what}) ⇒ verified', r['status'] == 200 and vv.get('state') == 'verified' and vv.get('zone') == z
              and vv.get('file_serial') == 2 and vv.get('served_serial') == 2, json.dumps([r['status'], vv]))
    a.config('observe')
    for i, (n, what) in enumerate(E_NAMES[:3], 1):
        r = zsn(a, n, 3)
        sc = j(r, 'serial_check') or {}
        check(G, f'E{i}f T2 Folgeveröffentlichung ({what}, observe) ⇒ übernommen', r['status'] == 200 and sc.get('decision') == 'accept'
              and wait_serial(norm(n), 3), json.dumps([r['status'], j(r, 'code'), sc]))
    a.config('enforce')
    # T3: Anfrage in anderer Schreibweise als die installierte Konfiguration ⇒ fail-closed, nichts geschrieben
    m = 'E4Mis.as2b-solo.test'
    zsn(a, m, 1)
    a.cs(m)
    wait_serial(norm(m), 1)
    before = sha(managed(m))
    r = zsn(a, 'E4MIS.as2b-solo.test', 2)
    check(G, 'E05 T3 abweichende Schreibweise der Anfrage ⇒ 503 served_state_unknown, keine Datei, Bestand unverändert', r['status'] == 503
          and j(r, 'code') == 'served_state_unknown' and not os.path.exists(managed('E4MIS.as2b-solo.test')) and sha(managed(m)) == before
          and dig(norm(m))['serial'] == 1, json.dumps([r['status'], j(r, 'code'), j(r, 'serial_check')]))
    # T4: x.test installiert, Anfrage x.test. ⇒ fail-closed; conf_sync der zweiten Schreibweise ⇒ doppelte Zone, Rollback
    x = 'e6amb.as2b-solo.test'
    zsn(a, x, 1)
    a.cs(x)
    wait_serial(x, 1)
    before = (sha(managed(x)), sha(ZONESCONF))
    r = zsn(a, x + '.', 2)
    check(G, 'E06 T4 x.test installiert, zone_sync x.test. ⇒ 503 served_state_unknown, verwaltete Datei von x.test unverändert', r['status'] == 503
          and j(r, 'code') == 'served_state_unknown' and not os.path.exists(managed(x + '.')) and sha(managed(x)) == before[0]
          and dig(x)['serial'] == 1, json.dumps([r['status'], j(r, 'code')]))
    put_managed_raw(x + '.', zone_text(x, 2))
    r = a.cs(x + '.')
    check(G, 'E07 T4 conf_sync x.test. neben x.test ⇒ abgewiesen (doppelte Zone), zones.conf unverändert, nie verified', r['status'] != 200
          and v(r).get('state') != 'verified' and sha(ZONESCONF) == before[1] and not os.path.exists(f'{CONFDIR}/{x}..conf')
          and dig(x)['serial'] == 1, json.dumps([r['status'], j(r, 'code'), j(r, 'effect'), v(r)]))
    os.unlink(managed(x + '.'))
    # T11: unzulässige Namen weiterhin abgelehnt
    r = zsn(a, 'a..b.as2b-solo.test', 1)
    check(G, 'E08 T11 unzulässiger Name ⇒ 400 zone_name_invalid', r['status'] == 400 and j(r, 'code') == 'zone_name_invalid', json.dumps([r['status'], j(r, 'code')]))
    # T7: Cleanup löst die Namen über die Konfiguration auf und weist die Entfernung nach
    gone = [n for n, _ in E_NAMES] + [m, x]
    r = a.cl(keep_list(state, gone))
    res = zr(r)
    bad = [n for n in gone if res.get(n, {}).get('name') != norm(n) or res.get(n, {}).get('served') != 'absent'
           or os.path.exists(managed(n)) or os.path.exists(f'{CONFDIR}/{n}.conf') or dig(norm(n))['serial'] is not None]
    check(G, 'E09 T7 Cleanup: Namen aufgelöst (Großbuchstaben, Punkt, beides, Reverse, abweichend installiert) ⇒ absent, Dateien entfernt',
          r['status'] == 200 and bad == [], json.dumps([bad, res]))
    # Review E128 (E159): keine Löschung ohne eindeutige Zuordnung – reale Löschentscheidung gegen das installierte BIND
    u = 'E10Mis.as2b-solo.test'
    cs_other_spelling(a, u, 'E10MIS.as2b-solo.test', 1)
    wait_serial(norm(u), 1)
    before = (sha(ZONESCONF), sha(f'{CONFDIR}/{u}.conf'), sha(managed(u)), sha(managed('E10MIS.as2b-solo.test')))
    r = a.cl(keep_list(state, [u]))
    zu = zr(r).get(u, {})
    check(G, 'E10 nicht eindeutig zugeordnet (Anweisung verweist auf andere Schreibweise) ⇒ 409 orphan_unresolved, nichts entfernt, Include bleibt',
          r['status'] == 409 and j(r, 'code') == 'orphan_unresolved' and j(r, 'effect') == 'none' and zu.get('conf') == 'kept' and zu.get('file') == 'kept'
          and zu.get('served_reason') == 'zone_name_unresolved' and (sha(ZONESCONF), sha(f'{CONFDIR}/{u}.conf'), sha(managed(u)), sha(managed('E10MIS.as2b-solo.test'))) == before
          and dig(norm(u))['serial'] == 1, json.dumps([r['status'], j(r, 'code'), j(r, 'effect'), zu]))
    ok11 = 'e11ok.as2b-solo.test'
    zsn(a, ok11, 1)
    a.cs(ok11)
    wait_serial(ok11, 1)
    r = a.cl(keep_list(state, [ok11, u]))
    res = zr(r)
    zc = open(ZONESCONF).read()
    check(G, 'E11 gemischt: eindeutige Verwaiste entfernt, nicht eindeutige behalten (Include bleibt, weiter ausgeliefert) ⇒ cleanup_incomplete, partial',
          r['status'] == 500 and j(r, 'code') == 'cleanup_incomplete' and j(r, 'effect') == 'partial'
          and res.get(ok11, {}).get('conf') == 'removed' and res.get(ok11, {}).get('served') == 'absent' and not os.path.exists(managed(ok11))
          and res.get(u, {}).get('conf') == 'kept' and res.get(u, {}).get('file') == 'kept' and res[u].get('served') == 'unknown'
          and res[u].get('served_reason') == 'zone_name_unresolved' and f'{CONFDIR}/{u}.conf' in zc and os.path.exists(managed(u))
          and dig(norm(u))['serial'] == 1, json.dumps([r['status'], j(r, 'code'), j(r, 'effect'), res]))
    # nicht eingebundene Verwaiste; dieselbe Zone steht als fremde Anweisung (außerhalb der Verwaltung) mit db.<base> in der Konfiguration
    f12 = 'e12inc.as2b-solo.test'
    put_managed_raw(f12, zone_text(f12, 1))
    with open(f'{CONFDIR}/{f12}.conf', 'w') as fh:
        fh.write(conf_text(f12))
    shutil.chown(f'{CONFDIR}/{f12}.conf', 'www-data', 'www-data')
    write_inc([inc_zone(f12, managed(f12))])
    rndc_reload()
    wait_serial(f12, 1)
    before = (sha(ZONESCONF), sha(managed(f12)))
    r = a.cl(keep_list(state, [f12, u]))
    z12 = zr(r).get(f12, {})
    check(G, 'E12 Verwaiste nicht in zones.conf eingebunden, fremde Anweisung nutzt db.<base> ⇒ nichts entfernt (orphan_not_included)',
          r['status'] == 409 and j(r, 'code') == 'orphan_unresolved' and z12.get('conf') == 'kept' and z12.get('served_reason') == 'orphan_not_included'
          and z12.get('name') == f12 and (sha(ZONESCONF), sha(managed(f12))) == before and os.path.exists(f'{CONFDIR}/{f12}.conf')
          and dig(f12)['serial'] == 1, json.dumps([r['status'], j(r, 'code'), zr(r)]))
    write_inc([])
    rndc_reload()
    # Regel b: verwaiste .conf nicht eingebunden, db.<base> von keiner Anweisung referenziert (Rest nach gescheitertem Löschen)
    s14 = 'e14rest.as2b-solo.test'
    put_managed_raw(s14, zone_text(s14, 1))
    with open(f'{CONFDIR}/{s14}.conf', 'w') as fh:
        fh.write(conf_text(s14))
    shutil.chown(f'{CONFDIR}/{s14}.conf', 'www-data', 'www-data')
    before = sha(ZONESCONF)
    r = a.cl(keep_list(state, [s14, u]))
    z14 = zr(r).get(s14, {})
    check(G, 'E14 Regel b: nicht eingebunden und nicht referenziert (Wiederholung nach gescheitertem Löschen) ⇒ entfernt, nicht eindeutige weiter behalten',
          z14.get('conf') == 'removed' and z14.get('file') == 'removed' and not os.path.exists(f'{CONFDIR}/{s14}.conf') and not os.path.exists(managed(s14))
          and zr(r).get(u, {}).get('conf') == 'kept' and j(r, 'code') == 'cleanup_incomplete' and j(r, 'effect') == 'partial',
          json.dumps([r['status'], j(r, 'code'), zr(r)]))
    # Nachreview E159, Punkt 1: foo.conf eingebunden, aber ohne Zonenanweisung; eine fremde Anweisung definiert foo mit
    # db.foo. Der Vorabnachweis findet genau diese Anweisung – erst der Herkunftsnachweis an der effektiven Konfiguration
    # zeigt, dass sie nicht aus foo.conf stammt
    f15 = 'e15org.as2b-solo.test'
    put_managed_raw(f15, zone_text(f15, 1))
    a.cs(f15, text='// ohne Zonenanweisung (Nachreview E159)\n')
    write_inc([inc_zone(f15, managed(f15))])
    rndc_reload()
    wait_serial(f15, 1)
    before = (sha(ZONESCONF), sha(managed(f15)), sha(f'{CONFDIR}/{f15}.conf'))
    inc_before = includes()
    r = a.cl(keep_list(state, [f15, u]))
    z15 = zr(r).get(f15, {})
    check(G, 'E15 Include ohne Herkunft (foo.conf ohne Anweisung, fremde Anweisung nutzt db.foo) ⇒ nichts entfernt, zones.conf wiederhergestellt',
          r['status'] == 409 and j(r, 'code') == 'orphan_unresolved' and z15.get('served_reason') == 'orphan_origin_unproven'
          and z15.get('conf') == 'kept' and z15.get('file') == 'kept' and (sha(ZONESCONF), sha(managed(f15)), sha(f'{CONFDIR}/{f15}.conf')) == before
          and f'{CONFDIR}/{f15}.conf' in inc_before and dig(f15)['serial'] == 1, json.dumps([r['status'], j(r, 'code'), zr(r)]))
    # Rückbau: Include von f15.conf entfernen (conf_sync würde wegen der fehlenden Datei korrekt mit listing_incomplete
    # abbrechen), dann Dateien löschen
    write_inc([])
    keep_inc = [p for p in includes() if p != f'{CONFDIR}/{f15}.conf']
    with open(ZONESCONF, 'w') as fh:
        fh.write(''.join(f'include "{p}";\n' for p in keep_inc))
    os.unlink(f'{CONFDIR}/{f15}.conf')
    os.unlink(managed(f15))
    rndc_reload()
    # Nachreview E159, Punkt 2: gemischt – eine Verwaiste entfernbar, eine nicht eingebunden und fremd referenziert
    ok16 = 'e16ok.as2b-solo.test'
    zsn(a, ok16, 1)
    a.cs(ok16)
    wait_serial(ok16, 1)
    f16 = 'e16frm.as2b-solo.test'
    put_managed_raw(f16, zone_text(f16, 1))
    with open(f'{CONFDIR}/{f16}.conf', 'w') as fh:
        fh.write(conf_text(f16))
    shutil.chown(f'{CONFDIR}/{f16}.conf', 'www-data', 'www-data')
    write_inc([inc_zone(f16, managed(f16))])
    rndc_reload()
    wait_serial(f16, 1)
    inc_before = includes()
    f16_before = sha(managed(f16))
    r = a.cl(keep_list(state, [ok16, f16, u]))
    res = zr(r)
    inc_after = includes()
    check(G, 'E16 gemischt: entfernbare entfernt, nicht eingebundene fremd referenzierte behalten; Include-Liste = bisherige ohne den entfernten, nichts neu eingebunden',
          r['status'] == 500 and j(r, 'code') == 'cleanup_incomplete' and j(r, 'effect') == 'partial'
          and res.get(ok16, {}).get('conf') == 'removed' and res.get(f16, {}).get('conf') == 'kept' and res[f16].get('served_reason') == 'orphan_not_included'
          and inc_after == [p for p in inc_before if p != f'{CONFDIR}/{ok16}.conf'] and f'{CONFDIR}/{f16}.conf' not in inc_after
          and sha(managed(f16)) == f16_before and dig(f16)['serial'] == 1, json.dumps([r['status'], j(r, 'code'), res, inc_before, inc_after]))
    write_inc([])
    rndc_reload()
    # Nachreview E159, Punkt 3: fremde Anweisungen referenzieren db.<base> über Pfade mit „..“ (relativ zu directory) bzw.
    # „/./“; BIND akzeptiert und lädt beide (nachgewiesen über die ausgelieferte Serial)
    r17a, r17b = 'e17rel.as2b-solo.test', 'e17dot.as2b-solo.test'
    rel = os.path.relpath(managed(r17a), bind_directory())
    for n17 in (r17a, r17b):
        put_managed_raw(n17, zone_text(n17, 1))
        with open(f'{CONFDIR}/{n17}.conf', 'w') as fh:
            fh.write(conf_text(n17))
        shutil.chown(f'{CONFDIR}/{n17}.conf', 'www-data', 'www-data')
    write_inc([inc_zone(r17a, rel), inc_zone(r17b, f'{ZONES}/./db.{r17b}')])
    rndc_reload()
    loaded = wait_serial(r17a, 1) and wait_serial(r17b, 1)
    before = (sha(ZONESCONF), sha(managed(r17a)), sha(managed(r17b)))
    r = a.cl(keep_list(state, [r17a, r17b, u]))
    res = zr(r)
    check(G, 'E17 file-Pfade mit „..“ bzw. „/./“ (von BIND geladen) ⇒ Referenzlage unbestimmt ⇒ nichts entfernt (config_refs_unresolved)',
          loaded and '..' in rel and r['status'] == 409 and j(r, 'code') == 'orphan_unresolved'
          and all(res.get(x, {}).get('served_reason') == 'config_refs_unresolved' and res[x].get('conf') == 'kept' for x in (r17a, r17b))
          and (sha(ZONESCONF), sha(managed(r17a)), sha(managed(r17b))) == before and dig(r17a)['serial'] == 1 and dig(r17b)['serial'] == 1,
          json.dumps([loaded, rel, r['status'], j(r, 'code'), res]))
    write_inc([])
    rndc_reload()
    group_e160(a, state, u)
    # Konfiguration nicht eindeutig: Zonenanweisung einer anderen Klasse verweist auf dieselbe verwaltete Datei
    x13 = 'e13amb.as2b-solo.test'
    zsn(a, x13, 1)
    a.cs(x13)
    wait_serial(x13, 1)
    before = (sha(ZONESCONF), sha(managed(x13)))
    write_inc([f'zone "e13ch.as2b-solo.test" CH {{ type master; file "{managed(x13)}"; }};'])
    r = a.cl(keep_list(state, [x13, u]))
    write_inc([])
    z13 = zr(r).get(x13, {})
    check(G, 'E13 weitere Anweisung (Klasse CH) mit derselben Datei bzw. Konfiguration unbestimmbar ⇒ nichts entfernt',
          r['status'] == 409 and j(r, 'code') == 'orphan_unresolved' and z13.get('conf') == 'kept' and z13.get('file') == 'kept'
          and z13.get('served_reason') in ('zone_name_ambiguous', 'config_undeterminable') and (sha(ZONESCONF), sha(managed(x13))) == before
          and dig(x13)['serial'] == 1, json.dumps([r['status'], j(r, 'code'), zr(r), (v(r).get('name_proof') or {})]))
    rndc_reload()


# ------------------------------------------------------------------------------------------------------------------
# Gruppe V – conf_sync verifiziert
# ------------------------------------------------------------------------------------------------------------------
def group_v(a, state):
    G = 'V'
    a.config('enforce')
    v1 = 'v1.as2b-solo.test'
    a.zs(v1, 1)
    r = a.cs(v1)
    vv = v(r)
    timing('V01', r)
    check(G, 'V01 neue Zone ⇒ verified', r['status'] == 200 and vv.get('state') == 'verified' and vv.get('file_serial') == 1
          and vv.get('served_serial') == 1 and vv.get('file_sha256') == sha(managed(v1)) and vv.get('zone') == v1
          and vv.get('config_state') == 'yes', json.dumps(vv))
    check(G, 'V01b Antwortvertrag unverändert (Status, message, effect, reload)', j(r, 'status') == 'success' and j(r, 'message') == MSG_CS
          and j(r, 'effect') == 'applied' and (j(r, 'reload') or {}).get('status') == 'ok' and 'cmp' not in vv)
    check(G, 'V01c Klassifizierer unverändert ⇒ ok', classify('conf_sync', r) == 'ok')
    a.zs(v1, 2)
    r = a.cs(v1)
    timing('V02', r)
    check(G, 'V02 Änderung ⇒ verified mit neuer Serial', v(r).get('state') == 'verified' and v(r).get('served_serial') == 2, json.dumps(v(r)))
    # Unterzone unter konfigurierter Elternzone
    par = 'par.as2b.test'
    write_inc([inc_zone(par, put_incfile(par, 7))])
    rndc_reload()
    sub = 'sub.par.as2b.test'
    a.zs(sub, 1)
    r = a.cs(sub)
    check(G, 'V03 Unterzone ⇒ verified', v(r).get('state') == 'verified', json.dumps(v(r)))
    # große Zone (300 000 RR): Laden dauert ≈ 1,6 s ⇒ mehrere Runden
    big = 'big.as2b-solo.test'
    put_managed_raw(big, big_zone(big, 1))
    r = a.cs(big)
    timing('V04', r)
    # named-checkzone der verwalteten Datei (≈ 1,7 s) überlappt mit dem Laden durch BIND; erste Runde danach
    check(G, 'V04 große Zone ⇒ verified nach Ladeabschluss', v(r).get('state') == 'verified' and (v(r).get('rounds') or 0) >= 1
          and (v(r).get('elapsed_ms') or 0) > 500 and r['dt'] < 25, json.dumps({k: v(r).get(k) for k in ('state', 'rounds', 'elapsed_ms', 'reason')}))
    # conf_sync nach abgelehntem zone_sync: geprüft wird gegen die verwaltete Datei (file_sha256), nicht gegen den Versuch
    rz = a.zs(v1, 1)
    r = a.cs(v1)
    check(G, 'V05 nach abgelehntem zone_sync ⇒ verified gegen verwaltete Datei', rz['status'] == 409 and v(r).get('state') == 'verified'
          and v(r).get('file_serial') == 2 and v(r).get('file_sha256') == sha(managed(v1)), f"zs={rz['status']} {json.dumps(v(r))}")
    a.config('observe')
    r = a.cs(v1)
    check(G, 'V06 observe ⇒ ebenfalls verifiziert', v(r).get('state') == 'verified' and r['status'] == 200)
    a.config('enforce')


# ------------------------------------------------------------------------------------------------------------------
# Gruppe N – conf_sync ohne positiven Nachweis
# ------------------------------------------------------------------------------------------------------------------
def group_n(a, state):
    G = 'N'
    a.config('enforce')
    n1 = 'n1.as2b-solo.test'
    put_managed_raw(n1, 'kaputt\n')
    r = a.cs(n1)
    check(G, 'N01 Datei ungültig ⇒ unknown sofort, HTTP/effect unverändert', r['status'] == 200 and j(r, 'effect') == 'applied'
          and v(r).get('state') == 'unknown' and v(r).get('reason') == 'file_invalid' and v(r).get('rounds') == 1, json.dumps(v(r)))
    n3 = 'n3.as2b-solo.test'
    r = a.cs(n3)
    check(G, 'N02 Datei fehlt ⇒ unknown', v(r).get('state') == 'unknown' and v(r).get('reason') == 'file_missing', json.dumps(v(r)))
    # andere Serial ausgeliefert: neue Datei für named nicht lesbar ⇒ BIND liefert weiter die alte Serial
    n2 = 'n2.as2b-solo.test'
    install(a, n2, 3)
    p = put_managed_raw(n2, zone_text(n2, 4))
    os.chmod(p, 0o600)
    r = a.cs(n2)
    timing('N03', r)
    check(G, 'N03 andere Serial ⇒ serial_differs am Fensterende', v(r).get('state') == 'serial_differs' and v(r).get('served_serial') == 3
          and v(r).get('file_serial') == 4 and 9000 <= (v(r).get('elapsed_ms') or 0) <= 10600 and r['status'] == 200 and r['dt'] < 25,
          json.dumps({k: v(r).get(k) for k in ('state', 'served_serial', 'file_serial', 'rounds', 'elapsed_ms')}))
    os.chmod(p, 0o644)
    rndc_reload()
    # SERVFAIL: neue Zone, Datei für named nicht lesbar ⇒ nie verified
    n8 = 'n8.as2b-solo.test'
    p = put_managed_raw(n8, zone_text(n8, 1))
    os.chmod(p, 0o600)
    r = a.cs(n8)
    check(G, 'N04 SERVFAIL ⇒ unknown (nie positiv)', v(r).get('state') == 'unknown' and v(r).get('reason') == 'last_round_unknown'
          and r['dt'] < 25, json.dumps({k: v(r).get(k) for k in ('state', 'reason', 'last_reason', 'served_rcode', 'rounds')}))
    os.chmod(p, 0o644)
    # K strukturell unbestimmbar (zusätzliche Option)
    n4 = 'n4.as2b-solo.test'
    put_managed_raw(n4, zone_text(n4, 1))
    r = a.cs(n4, text=f'zone "{n4}" {{\n    type master;\n    file "{ZONES}/db.{n4}";\n    notify no;\n}};')
    check(G, 'N05 K strukturell ⇒ unknown sofort', v(r).get('state') == 'unknown' and v(r).get('reason') == 'config_zone_options_unsupported'
          and v(r).get('rounds') == 1, json.dumps(v(r)))
    # DNS blockiert ⇒ Timeouts ⇒ unknown, innerhalb der Frist
    dns_block()
    try:
        r = a.cs(n2)
    finally:
        dns_unblock()
    timing('N06', r)
    check(G, 'N06 DNS blockiert ⇒ unknown, < 25 s', v(r).get('state') == 'unknown' and v(r).get('reason') == 'last_round_unknown'
          and r['dt'] < 25 and r['status'] == 200 and A.orphan_count() == 0, f"dt={r['dt']:.1f} {json.dumps(v(r))}")
    # Reload gescheitert ⇒ keine DNS-Abfrage
    sh('iptables -I INPUT -i lo -p tcp --dport 953 -j DROP')
    try:
        r = a.cs(n2)
    finally:
        sh('iptables -D INPUT -i lo -p tcp --dport 953 -j DROP')
    check(G, 'N07 Reload gescheitert ⇒ unknown ohne Abfrage, Vertrag unverändert', r['status'] == 500 and j(r, 'code') == 'reload_timeout'
          and j(r, 'effect') == 'applied' and v(r).get('state') == 'unknown' and v(r).get('reason') == 'reload_timeout'
          and v(r).get('rounds') == 0, json.dumps(v(r)))
    rndc_reload()
    # E128: Konfiguration verweist auf eine andere Schreibweise der verwalteten Datei ⇒ unknown, nie verified (bis E128 galt
    # das für jede Zone mit Großbuchstaben; deren positiver Nachweis steht jetzt in Gruppe E)
    up = 'Up.as2b-solo.test'
    r = cs_other_spelling(a, up, 'UP.as2b-solo.test', 1)
    check(G, 'N08 abweichende Schreibweise der verwalteten Datei ⇒ unknown (K unbestimmbar)', v(r).get('state') == 'unknown'
          and v(r).get('reason') == 'config_zone_file_mismatch' and dig(up.lower())['serial'] == 1, json.dumps(v(r)))


# ------------------------------------------------------------------------------------------------------------------
# Gruppe R – Cleanup
# ------------------------------------------------------------------------------------------------------------------
def group_r(a, state):
    G = 'R'
    a.config('enforce')
    solo = [f'r{i}.as2b-solo.test' for i in (1, 2, 3)]
    for z in solo:
        install(a, z, 1)
    write_inc([inc_zone('par.as2b.test', put_incfile('par.as2b.test', 7))])
    rndc_reload()
    rp = 'rp.par.as2b.test'
    install(a, rp, 1)
    r = a.cl(keep_list(state, solo + [rp]))
    z = zr(r)
    vv = v(r)
    timing('R01', r)
    check(G, 'R01 vier Zonen ⇒ absent', r['status'] == 200 and all(z.get(x, {}).get('served') == 'absent' for x in solo + [rp])
          and all(z.get(x, {}).get('name') == x for x in solo + [rp]), json.dumps(z))
    check(G, 'R01b Gründe: Kontrollzone bzw. Elternzone', all(z[x]['served_reason'] == 'refused_control_ok' for x in solo)
          and z[rp]['served_reason'] == 'parent_negative')
    check(G, 'R01c eine Runde, eine Kontrollabfrage', vv.get('rounds') == 1 and vv.get('control_queries') == 1
          and (vv.get('name_proof') or {}).get('state') == 'ok', json.dumps(vv))
    check(G, 'R01d Antwortvertrag und Klassifizierung unverändert', j(r, 'message') == MSG_CL and j(r, 'effect') == 'applied'
          and classify('zone_cleanup', r) == 'ok' and all(dig(x)['rcode'] in ('REFUSED', 'NXDOMAIN') for x in solo + [rp]))
    # große Zone
    big = 'rbig.as2b-solo.test'
    put_managed_raw(big, big_zone(big, 1))
    a.cs(big)
    wait_serial(big, 1, timeout=10)
    r = a.cl(keep_list(state, [big]))
    check(G, 'R02 große Zone ⇒ absent', zr(r).get(big, {}).get('served') == 'absent', json.dumps(zr(r)))
    # Zone nach dem Cleanup weiter konfiguriert (eigene Konfiguration verweist auf die verwaltete Datei) ⇒ nie absent.
    # E128 (E159): die verwaiste .conf ist nicht in zones.conf eingebunden ⇒ nichts entfernt (bis E159 wurde db.<base>
    # gelöscht, obwohl die fremde Anweisung sie verwendet)
    rk = 'rk.as2b-solo.test'
    put_managed_raw(rk, zone_text(rk, 1))
    write_inc([inc_zone(rk, managed(rk))])
    rndc_reload()
    with open(f'{CONFDIR}/{rk}.conf', 'w') as f:
        f.write(conf_text(rk))
    shutil.chown(f'{CONFDIR}/{rk}.conf', 'www-data', 'www-data')
    r = a.cl(keep_list(state, [rk]))
    check(G, 'R03 weiter konfiguriert (fremde Anweisung, .conf nicht eingebunden) ⇒ nicht absent, nichts entfernt (E159)', zr(r).get(rk, {}).get('name') == rk
          and zr(r).get(rk, {}).get('served') == 'unknown' and zr(r)[rk]['served_reason'] == 'orphan_not_included' and zr(r)[rk]['conf'] == 'kept'
          and zr(r)[rk]['file'] == 'kept' and os.path.exists(managed(rk)) and dig(rk)['serial'] == 1, json.dumps(zr(r)))
    write_inc([])
    rndc_reload()
    # Reload gescheitert ⇒ still_served bzw. unknown, nie absent; keine Kontrollabfrage. Der Steuerkanal wird erst nach dem
    # Vorabnachweis blockiert (sobald zones.conf ersetzt ist; der Preflight wird dafür um 1 s verzögert)
    r4 = 'r4.as2b-solo.test'
    install(a, r4, 1)
    keep = keep_list(state, [r4])
    new_zc = ''.join(f'include "{os.path.realpath(os.path.join(CONFDIR, z + ".conf"))}";\n'
                     for z in sorted(x for x in keep if os.path.exists(f'{CONFDIR}/{x}.conf')))
    import hashlib
    a.config('enforce', bind_named_checkconf=slow_preflight(1.0))
    t = A.after_change(ZONESCONF, hashlib.sha256(new_zc.encode()).hexdigest(),
                       lambda: sh('iptables -I INPUT -i lo -p tcp --dport 953 -j DROP'))
    try:
        r = a.cl(keep)
    finally:
        t.join(timeout=20)
        sh('iptables -D INPUT -i lo -p tcp --dport 953 -j DROP', check_rc=False)
        a.config('enforce')
    check(G, 'R04 Reload gescheitert ⇒ still_served, nie absent', r['status'] == 500 and j(r, 'code') == 'reload_timeout'
          and zr(r).get(r4, {}).get('served') == 'still_served' and v(r).get('control_queries') == 0 and v(r).get('rounds') == 1
          and r['dt'] < 25, json.dumps([zr(r), v(r)]))
    rndc_reload()
    # Kontrollzone fehlt ⇒ unknown, sofort
    r5 = 'r5.as2b-solo.test'
    install(a, r5, 1)
    a.config('enforce', l3_control_zone='fehlt.as2b-solo.test')
    r = a.cl(keep_list(state, [r5]))
    a.config('enforce')
    check(G, 'R05 Kontrollzone fehlt ⇒ unknown (kein absent aus REFUSED allein), keine Kontrollabfrage gezählt', zr(r).get(r5, {}).get('served') == 'unknown'
          and zr(r)[r5]['served_reason'] == 'control_zone_missing' and v(r).get('rounds') == 1 and v(r).get('control_queries') == 0,
          json.dumps([zr(r), v(r)]))
    # E128: verwaiste .conf, deren Anweisung auf eine andere Schreibweise der Datei verweist ⇒ Name nicht eindeutig ⇒ unknown
    # (keine Ableitung aus dem Dateinamen; Zonen mit Großbuchstaben selbst werden in Gruppe E aufgelöst)
    up = 'Up6.as2b-solo.test'
    cs_other_spelling(a, up, 'UP6.as2b-solo.test', 1)
    r = a.cl(keep_list(state, [up]))
    check(G, 'R06 abweichende Schreibweise ⇒ zone_name_unresolved', zr(r).get(up, {}).get('name') is None
          and zr(r)[up]['served'] == 'unknown' and zr(r)[up]['served_reason'] == 'zone_name_unresolved', json.dumps(zr(r)))
    # DNS blockiert
    r7 = 'r7.as2b-solo.test'
    install(a, r7, 1)
    dns_block()
    try:
        r = a.cl(keep_list(state, [r7]))
    finally:
        dns_unblock()
    timing('R07', r)
    check(G, 'R07 DNS blockiert ⇒ unknown, Dateien entfernt, < 25 s', zr(r).get(r7, {}).get('served') == 'unknown'
          and zr(r)[r7]['conf'] == 'removed' and j(r, 'effect') == 'applied' and r['dt'] < 25, f"dt={r['dt']:.1f} {json.dumps(zr(r))}")
    # viele Zonen bei blockiertem DNS: gemeinsames Fenster
    many = [f'm{i:02d}.as2b-solo.test' for i in range(30)]
    for x in many:
        put_managed_raw(x, zone_text(x, 1))
        with open(f'{CONFDIR}/{x}.conf', 'w') as f:
            f.write(conf_text(x))
        shutil.chown(f'{CONFDIR}/{x}.conf', 'www-data', 'www-data')
    a.cs(many[0])   # zones.conf mit allen Includes neu schreiben und laden
    dns_block()
    try:
        r = a.cl(keep_list(state, many))
    finally:
        dns_unblock()
    timing('R08', r)
    check(G, 'R08 30 Zonen, DNS blockiert ⇒ gemeinsames Fenster, < 25 s', all(zr(r).get(x, {}).get('served') == 'unknown' for x in many)
          and r['dt'] < 25 and (v(r).get('elapsed_ms') or 0) <= (v(r).get('window_ms') or 0) + 1600, f"dt={r['dt']:.1f} {json.dumps(v(r))}")
    rndc_reload()


# ------------------------------------------------------------------------------------------------------------------
# Gruppe B – Zeitbudget
# ------------------------------------------------------------------------------------------------------------------
def group_b(a, state):
    G = 'B'
    a.config('enforce')
    for tid, hold, exp in (('B01 Restzeit ≈ 19,6 s beim Sperrerwerb ⇒ Vorabnachweis übersprungen', 4.5, 'skipped'),
                           ('B02 Restzeit ≈ 20,4 s ⇒ Vorabnachweis', 3.7, 'ok')):
        z = f'b{len(TIMINGS)}.as2b-solo.test'
        install(a, z, 1)
        hold_lock_for(hold)
        r = a.cl(keep_list(state, [z]))
        np_ = v(r).get('name_proof') or {}
        if exp == 'skipped':
            # E159: ohne Vorabnachweis keine Löschung – Verwaiste vollständig behalten, keine Änderung
            ok_b = (r['status'] == 409 and j(r, 'code') == 'orphan_unresolved' and j(r, 'effect') == 'none'
                    and zr(r).get(z, {}).get('conf') == 'kept' and zr(r)[z].get('served_reason') == 'budget_exhausted'
                    and os.path.exists(f'{CONFDIR}/{z}.conf') and os.path.exists(managed(z)) and dig(z)['serial'] == 1)
        else:
            ok_b = zr(r).get(z, {}).get('served') == 'absent' and r['status'] == 200 and j(r, 'effect') == 'applied'
        check(G, tid, np_.get('state') == exp and ok_b, f"status={r['status']} code={j(r, 'code')} name_proof={json.dumps(np_)} zones={json.dumps(zr(r))} dt={r['dt']:.1f}")
        timing(tid[:3], r)
    # größter Verbrauch des Vorabnachweises (-l und -px je 2,9 s) knapp über der Schwelle ⇒ Cleanup unbeeinträchtigt
    z = 'b3.as2b-solo.test'
    install(a, z, 1)
    a.config('enforce', bind_named_checkconf=slow_lp(2.9))
    hold_lock_for(3.7)
    r = a.cl(keep_list(state, [z]))
    a.config('enforce')
    np_ = v(r).get('name_proof') or {}
    check(G, 'B03 größter Verbrauch ⇒ Restzeit danach ≥ 9 s, Preflight und Reload regulär', np_.get('state') == 'ok' and np_.get('ms', 0) > 5500
          and np_.get('remaining_ms', 0) >= 9000 and r['status'] == 200 and (j(r, 'reload') or {}).get('status') == 'ok'
          and zr(r).get(z, {}).get('served') == 'absent' and r['dt'] < 25, f"name_proof={json.dumps(np_)} dt={r['dt']:.1f}")
    timing('B03', r)
    # hängender Vorabnachweis ⇒ Abbruch nach der Obergrenze, Cleanup unbeeinträchtigt
    z = 'b4.as2b-solo.test'
    install(a, z, 1)
    a.config('enforce', bind_named_checkconf=slow_lp(30))
    r = a.cl(keep_list(state, [z]))
    a.config('enforce')
    np_ = v(r).get('name_proof') or {}
    check(G, 'B04 hängender Vorabnachweis ⇒ unknown, Verwaiste behalten (E159), < 25 s', np_.get('state') == 'undeterminable'
          and zr(r).get(z, {}).get('served') == 'unknown' and r['status'] == 409 and j(r, 'code') == 'orphan_unresolved'
          and zr(r)[z]['conf'] == 'kept' and os.path.exists(f'{CONFDIR}/{z}.conf') and r['dt'] < 25 and A.orphan_count() == 0,
          f"status={r['status']} name_proof={json.dumps(np_)} zones={json.dumps(zr(r))} dt={r['dt']:.1f}")
    # späte Sperre in conf_sync ⇒ Fenster durch TW − 1 s begrenzt, Antwort < 25 s
    v1 = 'v1.as2b-solo.test'
    install(a, v1, 1)
    hold_lock_for(15.3)
    dns_block()
    try:
        r = a.cs(v1)
    finally:
        dns_unblock()
    timing('B05', r)
    check(G, 'B05 späte Sperre und DNS blockiert ⇒ Fenster < 10 s, Antwort < 25 s', r['status'] == 200 and (v(r).get('window_ms') or 99999) < 9000
          and r['dt'] < 25 and v(r).get('state') == 'unknown' and v(r).get('reason') == 'last_round_unknown', f"dt={r['dt']:.1f} {json.dumps(v(r))}")
    # Sperre während der Nachverifikation gehalten (E119)
    held = []

    def probe():
        time.sleep(4.0)
        fh = open(LOCK, 'r')
        try:
            fcntl.flock(fh, fcntl.LOCK_EX | fcntl.LOCK_NB)
            held.append(False)
            fcntl.flock(fh, fcntl.LOCK_UN)
        except OSError:
            held.append(True)
        fh.close()
    dns_block()
    t = threading.Thread(target=probe, daemon=True)
    t.start()
    try:
        r = a.cs(v1)
    finally:
        dns_unblock()
        t.join()
    check(G, 'B06 Agent-Sperre während der Nachverifikation gehalten', held == [True] and (v(r).get('elapsed_ms') or 0) > 5000, f"held={held} {json.dumps(v(r))}")


# ------------------------------------------------------------------------------------------------------------------
# Gruppe M – Mutationsproben
# ------------------------------------------------------------------------------------------------------------------
DV = 'agent/inc/dns_verify.php'
DS = 'agent/inc/dns_state.php'
CS = 'agent/api/v1/zones/conf_sync.php'
CL = 'agent/api/v1/zones/zone_cleanup.php'
PROOF = "    $failing = agentRemovalProof($config, $verifyNames['pre'] ?? ['zones' => [], 'directory' => null], $candidates,\n        cleanupIdent($txn, array_keys($candidates)));"
RC = 'agent/inc/cleanup_recovery.php'
MUTATIONS = [
    # B-M1-1 (E165–E168): Vorher-Prüfung in zone_sync
    ('MV42 REFUSED einer konfigurierten Zone als vorübergehend (E166)', DV, "        'configured_not_served' => $d['rcode'] === 'SERVFAIL',",
     "        'configured_not_served' => true,", None, 'PTPQ'),
    ('MV43 Wiederholungsfenster ohne Reserve bis TW (E167)', DV, "    $end = min($start + VERIFY_PRE_WINDOW, $tw - VERIFY_PRE_RESERVE);",
     "    $end = $start + VERIFY_PRE_WINDOW;", None, 'PTPQ'),
    ('MV44 K aus einer früheren Runde als D (E165)', DS, "                [$k, $d] = [$k2, $d2];", "                $d = $d2;", None, 'PQ'),
    ('MV45 Wiederholung trotz eindeutiger Beobachtung bzw. Serial-Entscheidung (E165)', DS,
     "                return !$transient;", "                return false;", None, 'PQ'),
    ('MV46 connection_refused als vorübergehend (E166)', DV, "        'dns_timeout', 'process_timeout' => true,",
     "        'dns_timeout', 'process_timeout', 'connection_refused' => true,", None, 'PTPQ'),
    ('MV47 Wiederholungsrunde ohne frischen Konfigurationsnachweis (E165)', DS, "                [$k2, $d2] = $observe(true);",
     "                [$k2, $d2] = $observe(false);", None, 'PQ'),
    ('MV49 unvollständige bzw. abgeschnittene Runde nicht verworfen (E165)', DS,
     "                if (!verifyPreRoundComplete($k2, $d2) || ($transient && microtime(true) >= $end)) {", "                if (false) {", None, 'PTPQ'),
    ('MV48 rndc status nicht auswertbar (Exit-Code ≠ 0) als vorübergehend (E166)', DV,
     "        return $k['reason'] !== 'rndc_status_unparsable' && verifyConfigTransient($k['reason']);",
     "        return verifyConfigTransient($k['reason']);", None, 'PTPQ'),
    # E160–E164 (Abschlussreview E159)
    ('MV34 ohne Sentinel – Entfernung ohne Nachweis am Endzustand (E160)', CL, "    if (!cleanupPlaceSentinels($txn, array_keys($candidates))) {",
     "    if (false) {", 'mv_e160_nested', None),
    ('MV35 Vergleich mit maskierten Geheimnissen (E161)', [
        (DS, [("$unmasked ? [$checkconf, '-p', $conf] : [$checkconf, '-p', '-x', $conf]", "[$checkconf, '-p', '-x', $conf]")]),
        (DV, [("    $x = agentRunProcess([$checkconf, '-p', $conf], AGENT_CAP_CHECKCONF);", "    $x = agentRunProcess([$checkconf, '-p', '-x', $conf], AGENT_CAP_CHECKCONF);")])],
     None, None, 'mv_e161_secret', None),
    ('MV36 ohne Prüfung der Dateiidentität (E162)', DV, "        } elseif (isset($ident[$base]) && verifyIdentityShared($paths, $ident[$base], $fileId)) {",
     "        } elseif (false) {", 'mv_e162_symlink', 'E'),
    ('MV37 ohne Wiederherstellung am Anfang des Cleanups (E163)', CL, "agentCleanupRecoverOrFail($config, $as2, $releaseLock);", "", 'mv_e163', None),
    ('MV38 Sicherung ohne BIND-ungültige Kopfzeile (E160)', RC, 'CLEANUP_BACKUP_HEAD . "\\n" . json_encode($meta, JSON_UNESCAPED_SLASHES)',
     'json_encode($meta, JSON_UNESCAPED_SLASHES)', None, 'RECOVERY'),
    ('MV39 Symlink-Prüfung nur am aufgelösten Pfad (Review E162)', RC,
     "        $so = @lstat($orig);", "        $so = @lstat($path);", 'mv_e162_link', 'RECOVERY'),
    ('MV41 nicht auflösbare journal-Pfade als vollständig (Nachreview E162)', DV,
     "        foreach ($z[2]['journal'] ?? [] as $f) {", "        foreach ([] as $f) {", None, 'E'),
    ('MV40 relative file-Pfade nicht in der Identitätsprüfung (Review E162)', DV,
     "                if ($r !== null && !in_array($r, $paths, true)) {", "                if (false) {", None, 'E'),
    # E128 (E154–E157)
    ('MV20 K mit dem Pfad aus dem normalisierten Namen (E154/E155)', DS, "    $managed = $managedPath ?? dnsManagedZonePath($config, $zone);",
     "    $managed = dnsManagedZonePath($config, $zone);", 'mv_e128', 'E'),
    ('MV21 Name verwaister Dateien über den normalisierten Pfad (E156)', DV, "dnsZoneConfigState($config, $stmts[0], $proof, $target)",
     "dnsZoneConfigState($config, $stmts[0], $proof)", 'mv_e128_cl', 'E'),
    ('MV22 Pfadprüfung in K entfernt', DS, "    if ($file === null || $file !== $managed || $realDir === false || realpath(dirname($file)) !== $realDir) {",
     "    if ($file === null || $realDir === false) {", 'mv_e128_mis', 'E'),
    ('MV23 Identitätsprüfung des übergebenen Pfads entfernt (E154)', DS,
     "    if ($managedPath !== null && !dnsIsManagedPathOf($config, $managedPath, $zone)) {\n        return ['state' => 'undeterminable', 'reason' => 'zone_file_mismatch', 'ancestor' => null];\n    }\n",
     "", None, 'E'),
    # MV25/MV26/MV29 prüfen die Vorab-Entscheidung isoliert: die zweite Schutzschicht (Herkunftsnachweis) ist dabei mit
    # abgeschaltet, sonst fängt sie die Schwächung ab (MV30–MV33 prüfen diese Schicht)
    ('MV25 Cleanup löscht trotz nicht eindeutiger Zuordnung (E159)', CL, [("        } elseif ($inc || $refs !== 0) {",
     "        } elseif (false) {"), (PROOF, "    $failing = [];")], None, 'mv_e159', None),
    ('MV26 Cleanup löscht nicht eingebundene Verwaiste mit fremder Anweisung (E159)', CL, [("            if (!$inc) {\n                // Anweisung mit db.<base>",
     "            if (false) {\n                // Anweisung mit db.<base>"), (PROOF, "    $failing = [];")], None, 'mv_e159_inc', None),
    ('MV29 fehlender Nachweis wie „nicht referenziert“ (E159)', CL, [("        $refs = $verifyNames['refs'][(string)$base] ?? null;",
     "        $refs = $verifyNames['refs'][(string)$base] ?? 0;"), (PROOF, "    $failing = [];")], None, 'mv_e159_budget', None),
    ('MV27 Eindeutigkeit nur über Klasse IN (Review Punkt 2)', DV, "        foreach ($z[2]['file'] ?? [] as $f) {\n            $resolved = dnsResolveConfPath",
     "        foreach ($z[1] === 'IN' ? ($z[2]['file'] ?? []) : [] as $f) {\n            $resolved = dnsResolveConfPath", None, 'E'),
    ('MV28 mehrere abschließende Punkte als Pfadidentität (Review Punkt 4)', DS, "        && !str_ends_with($x, '..') && dnsNormName($x) === $zone;",
     "        && dnsNormName($x) === $zone;", None, 'E'),
    ('MV30 kein Herkunftsnachweis nach dem Entfernen der Includes (Nachreview E159)', CL,
     PROOF,
     "    $failing = [];", 'mv_e159_origin', None),
    ('MV31 nicht auflösbare file-Pfade als vollständig (Nachreview E159)', DV, "            if ($resolved === null) {\n                $complete = false;",
     "            if ($resolved === null) {\n                $complete = true;", 'mv_e159_dotdot', 'E'),
    ('MV32 zones.conf aus den behaltenen .conf statt aus der bisherigen Include-Liste (Nachreview E159)', CL,
     "    foreach ($as2 ? $oldIncludes : $keepPaths as $path) {", "    foreach ($keepPaths as $path) {", 'mv_e159_mixed', None),
    ('MV33 Vergleich der effektiven Konfiguration im Entfernungsnachweis entfernt (Nachreview E159, E161)', DV,
     "    return $expected === $actual ? [] : $all('config_change_unexpected');", "    return [];", None, 'E'),
    ('MV24 verwaltete Kontrollzone in anderer Schreibweise nicht erkannt (E157)', DS,
     "\n        || dnsIsManagedPathOf($config, $file, $zone) || dnsManagedConfOf($config, $zone)) {", ") {", None, 'E'),
    ('MV01 verified ohne K = ja', DV, [
        ("    if ($k['state'] === 'undeterminable') {\n        return $kTransient", "    if (false) {\n        return $kTransient"),
        ("    if ($k['state'] !== 'yes') {\n        return $r(true, true, 'unknown', 'config_not_configured');", "    if (false) {\n        return $r(true, true, 'unknown', 'config_not_configured');"),
        # beide Aufrufstellen (verifyLoaded, verifyLoadedOnce seit AS4b); der frühere Anker war seit AS4b nicht mehr eindeutig
        ("            }\n            if ($k['state'] === 'yes') {\n                $d = dnsServedState", "            }\n            if (true) {\n                $d = dnsServedState"),
        ("verifyConfigTransient($k['reason']);\n            if ($k['state'] === 'yes') {\n                $d = dnsServedState",
         "verifyConfigTransient($k['reason']);\n            if (true) {\n                $d = dnsServedState")], None, 'mv_upper', 'DL'),
    ('MV02 Serial-Vergleich entfernt', DV, "        return $d['serial'] === $f['serial'] ? $r(true, true, 'verified', null)",
     "        return true ? $r(true, true, 'verified', null)", 'mv_differs', 'DLL'),
    ('MV03 absent ohne erfolgreichen Reload', DV, [
        ("    if ($reloadOk && $k['state'] === 'no' && $d['state'] === 'not_auth') {", "    if ($k['state'] === 'no' && $d['state'] === 'not_auth') {"),
        ("    if ($pending !== [] && !$reloadOk) {", "    if (false) {")], None, 'mv_reloadfail', 'DRL'),
    ('MV04 REFUSED ohne Kontrollzone als not_auth', DS, "        if ($c['state'] === 'ok') {", "        if (true) {", 'mv_control', 'CL'),
    ('MV05 Nachweis nach dem Reload nicht erneuert', DV, "                $proof = dnsConfigProof($config, true);\n                $kTransient = $proof",
     "                $proof = dnsConfigProof($config, false);\n                $kTransient = $proof", 'mv_absent', 'L'),
    ('MV06 serial_differs aus früherer Runde', DV, "        if ($o['complete']) {\n            $last = $o;",
     "        if ($o['complete']) {\n            $last ??= $o;", None, 'L'),
    ('MV07 Kontrollzonen-Speicher über Runden', DV, "            $cache = [];\n", "            static $cache = [];\n", None, 'L'),
    ('MV08 Kontrollabfrage je Zone', DS, "        if ($round !== null && isset($round['control']) && ($round['proof'] ?? null) === $proof) {",
     "        if (false) {", 'mv_absent', 'C'),
    ('MV09 Zonenname aus dem Dateinamen', DV,
     "        $out[$base] = $stmts !== [] && dnsZoneConfigState($config, $stmts[0], $proof, $target)['state'] === 'yes'\n"
     "            ? ['name' => $stmts[0], 'reason' => null] : ['name' => null, 'reason' => 'zone_name_unresolved'];",
     "        $out[$base] = ['name' => dnsNormName($base) ?? $base, 'reason' => null];", 'mv_upper_cl', 'NE'),
    ('MV10 Fenster ohne Grenze', DV, "    return min($reloadEnd + VERIFY_WINDOW, $tw - VERIFY_RESPONSE_RESERVE);",
     "    return $reloadEnd + 60.0;", 'mv_window', 'W'),
    ('MV11 Abfrage nach gescheitertem Reload (conf_sync)', CS, "    $verification = $reload['status'] === 'ok'", "    $verification = true", 'mv_cs_reloadfail', None),
    ('MV12 Nachverifikation ändert den HTTP-Status', CS, "    $releaseLock();\n    $reloadReport = ['status' => $reload['status'], 'exit_code' => $reload['exit_code']];",
     "    $releaseLock();\n    if ($verification['state'] !== 'verified') { $reload['status'] = 'failed'; }\n    $reloadReport = ['status' => $reload['status'], 'exit_code' => $reload['exit_code']];",
     'mv_invalid', None),
    ('MV13 Sperre vor der Nachverifikation freigegeben', CS, "    $reload = agentReloadTimed($config);\n    // AS2b (E119, E121, E122)",
     "    $reload = agentReloadTimed($config);\n    $releaseLock();\n    // AS2b (E119, E121, E122)", 'mv_lock', None),
    ('MV14 Vorabnachweis ohne Eintrittsschwelle', DV, "    if (agentRemaining() < VERIFY_PREPROOF_MIN_REMAINING) {", "    if (false) {", 'mv_threshold', 'BU'),
    ('MV15 SERVFAIL als Nachweis', DV, "    if ($d['state'] === 'served' && is_int($d['serial']) && is_int($f['serial'])) {",
     "    if ($d['rcode'] === 'SERVFAIL') {\n        return $r(true, true, 'verified', null);\n    }\n    if ($d['state'] === 'served' && is_int($d['serial']) && is_int($f['serial'])) {", 'mv_servfail', 'DL'),
    ('MV16 still_served ohne letzte Runde (R4)', DV, "    if (in_array($lastComplete['state'], ['serial_differs', 'still_served'], true)) {",
     "    if (true) {", None, 'FL'),
    # Review R1: still_served bei K = ja bzw. strukturell sofort endgültig (wie vor der Korrektur)
    ('MV17 still_served sofort endgültig (R1)', DV, "        return $r(!$reloadOk, true, 'still_served', $why);",
     "        return $r($settled, true, 'still_served', $why);", None, 'DRF'),
    # Review R2: Kontrollabfrage auch ohne DNS-Abfrage gezählt (wie vor der Korrektur)
    ('MV18 Kontrollabfrage ohne DNS-Abfrage gezählt (R2)', DS, "                if (($c['queried'] ?? false) === true) {",
     "                if (true) {", 'mv_control', 'C'),
    # Review R2 (Nachtrag): nicht gestarteter dig-Prozess als Abfrage gewertet (Zählung über den abgeleiteten Zustand)
    ('MV19 nicht gestartete Kontrollabfrage gezählt (R2)', DS, "'queried' => $r['started'] === true,",
     "'queried' => true,", None, 'C'),
]


def mut_scenarios(a, state, name):
    G = 'MS'
    a.config('enforce')
    if name == 'mv_upper':
        # E128: abweichende Schreibweise der verwalteten Datei (Großbuchstaben selbst sind verifizierbar)
        r = cs_other_spelling(a, 'Mu.as2b-solo.test', 'MU.as2b-solo.test', 1)
        check(G, 'upper', v(r).get('state') == 'unknown', json.dumps(v(r)))
    elif name == 'mv_e128':
        n = 'Me.as2b-solo.test.'
        zsn(a, n, 1)
        a.cs(n)
        wait_serial(norm(n), 1)
        r = zsn(a, n, 2)
        r2 = a.cs(n)
        check(G, 'e128', r['status'] == 200 and v(r2).get('state') == 'verified', json.dumps([r['status'], j(r, 'code'), v(r2)]))
    elif name == 'mv_e128_cl':
        n = 'Mc.as2b-solo.test'
        zsn(a, n, 1)
        a.cs(n)
        wait_serial(norm(n), 1)
        r = a.cl(keep_list(state, [n]))
        check(G, 'e128_cl', zr(r).get(n, {}).get('name') == norm(n) and zr(r)[n]['served'] == 'absent', json.dumps(zr(r)))
    elif name == 'mv_e159':
        n = 'Mg.as2b-solo.test'
        cs_other_spelling(a, n, 'MG.as2b-solo.test', 1)
        r = a.cl(keep_list(state, [n]))
        check(G, 'e159', r['status'] == 409 and os.path.exists(f'{CONFDIR}/{n}.conf') and os.path.exists(managed(n)), json.dumps([r['status'], zr(r)]))
    elif name == 'mv_e159_budget':
        # Vorabnachweis übersprungen (Restzeit), .conf nicht eingebunden ⇒ ohne Nachweis nie entfernen
        n = 'mb.as2b-solo.test'
        put_managed_raw(n, zone_text(n, 1))
        with open(f'{CONFDIR}/{n}.conf', 'w') as fh:
            fh.write(conf_text(n))
        shutil.chown(f'{CONFDIR}/{n}.conf', 'www-data', 'www-data')
        hold_lock_for(4.5)
        r = a.cl(keep_list(state, [n]))
        check(G, 'e159_budget', r['status'] == 409 and os.path.exists(f'{CONFDIR}/{n}.conf') and os.path.exists(managed(n)), json.dumps([r['status'], zr(r), v(r)]))
    elif name == 'mv_e159_origin':
        n = 'mo.as2b-solo.test'
        put_managed_raw(n, zone_text(n, 1))
        a.cs(n, text='// ohne Zonenanweisung\n')
        write_inc([inc_zone(n, managed(n))])
        rndc_reload()
        try:
            r = a.cl(keep_list(state, [n]))
        finally:
            write_inc([])
            rndc_reload()
        check(G, 'e159_origin', r['status'] == 409 and os.path.exists(managed(n)), json.dumps([r['status'], zr(r)]))
    elif name == 'mv_e159_dotdot':
        n = 'md2.as2b-solo.test'
        put_managed_raw(n, zone_text(n, 1))
        with open(f'{CONFDIR}/{n}.conf', 'w') as fh:
            fh.write(conf_text(n))
        shutil.chown(f'{CONFDIR}/{n}.conf', 'www-data', 'www-data')
        write_inc([inc_zone(n, os.path.relpath(managed(n), bind_directory()))])
        rndc_reload()
        try:
            r = a.cl(keep_list(state, [n]))
        finally:
            write_inc([])
            rndc_reload()
        check(G, 'e159_dotdot', r['status'] == 409 and os.path.exists(managed(n)), json.dumps([r['status'], zr(r)]))
    elif name == 'mv_e159_mixed':
        ok = 'mx1.as2b-solo.test'
        zsn(a, ok, 1)
        a.cs(ok)
        keep = 'Mx2.as2b-solo.test'
        cs_other_spelling(a, keep, 'MX2.as2b-solo.test', 1)
        inc_before = includes()
        r = a.cl(keep_list(state, [ok, keep]))
        check(G, 'e159_mixed', includes() == [p for p in inc_before if p != f'{CONFDIR}/{ok}.conf'], json.dumps([inc_before, includes(), zr(r)]))
    elif name == 'mv_e160_nested':
        k, o = 'mnk.as2b-solo.test', 'mno.as2b-solo.test'
        zsn(a, k, 1)
        a.cs(k)
        po = put_orphan(o, text='acl "mnacl" { 192.0.2.30; };\n')
        kp = f'{CONFDIR}/{k}.conf'
        keep_text = open(kp).read()
        with open(kp, 'a') as fh:
            fh.write(f'\ninclude "{po}";\n')
        rndc_reload()
        try:
            r = a.cl(keep_list(state, [o]))
        finally:
            with open(kp, 'w') as fh:
                fh.write(keep_text)
            ok = os.path.exists(po)
            drop(o)
            rndc_reload()
        check(G, 'e160_nested', r['status'] == 409 and ok, json.dumps([r['status'], zr(r)]))
    elif name == 'mv_e161_secret':
        kf = f'{A.INCDIR}/mskey.conf'
        os.makedirs(A.INCDIR, exist_ok=True)
        os.chmod(A.INCDIR, 0o755)
        sec1, sec2 = base64.b64encode(b'C' * 32).decode(), base64.b64encode(b'D' * 32).decode()
        with open(kf, 'w') as fh:
            fh.write(f'key "e27k" {{ algorithm hmac-sha256; secret "{sec1}"; }};\n')
        shutil.chown(kf, 'www-data', 'www-data')
        write_inc([f'include "{kf}";'])
        rndc_reload()
        n = 'ms.as2b-solo.test'
        zsn(a, n, 1)
        a.cs(n)
        try:
            a.config('enforce', bind_named_checkconf=secret_checkconf(kf, sec1, sec2))
            r = a.cl(keep_list(state, [n]))
        finally:
            a.config('enforce')
            write_inc([])
            os.unlink(kf)
            rndc_reload()
        check(G, 'e161_secret', r['status'] == 409 and os.path.exists(managed(n)), json.dumps([r['status'], zr(r)]))
    elif name == 'mv_e162_symlink':
        n = 'mln.as2b-solo.test'
        zsn(a, n, 1)
        a.cs(n)
        os.makedirs(A.INCDIR, exist_ok=True)
        os.chmod(A.INCDIR, 0o755)
        ln = f'{A.INCDIR}/db.mlink'
        os.symlink(managed(n), ln)
        write_inc([inc_zone('mln2.as2b-solo.test', ln)])
        rndc_reload()
        try:
            r = a.cl(keep_list(state, [n]))
        finally:
            ok = os.path.exists(managed(n))
            write_inc([])
            os.unlink(ln)
            rndc_reload()
        check(G, 'e162_symlink', r['status'] == 409 and ok, json.dumps([r['status'], zr(r)]))
    elif name == 'mv_e162_link':
        n = 'mlk.as2b-solo.test'
        os.makedirs(A.INCDIR, exist_ok=True)
        os.chmod(A.INCDIR, 0o755)
        tgt = f'{A.INCDIR}/mlk.conf'
        with open(tgt, 'w') as fh:
            fh.write('acl "mlk" { 192.0.2.31; };\n')
        shutil.chown(tgt, 'www-data', 'www-data')
        os.symlink(tgt, f'{CONFDIR}/{n}.conf')
        try:
            r = a.cl(keep_list(state, [n]))
        finally:
            ok = os.path.exists(tgt) and os.path.islink(f'{CONFDIR}/{n}.conf')
            for x in (f'{CONFDIR}/{n}.conf', tgt):
                if os.path.lexists(x):
                    os.unlink(x)
            if os.path.lexists(AREA):
                recover_as_agent(os.path.join(A.SRC, 'agent'), a.cfg)
        check(G, 'e162_link', r['status'] == 409 and ok, json.dumps([r['status'], zr(r)]))
    elif name == 'mv_e163':
        n = 'mrc.as2b-solo.test'
        zsn(a, n, 1)
        a.cs(n)
        cst = crash_state(a, 'prepared', [n])
        try:
            r = a.cl(keep_list(state, [n]))
        finally:
            if os.path.lexists(AREA):
                recover_as_agent(os.path.join(A.SRC, 'agent'), a.cfg)
        check(G, 'e163', cst.returncode == 0 and r['status'] == 200 and not os.path.exists(f'{CONFDIR}/{n}.conf') and not os.path.lexists(AREA),
              json.dumps([r['status'], zr(r)]))
    elif name == 'mv_e159_inc':
        n = 'mi.as2b-solo.test'
        put_managed_raw(n, zone_text(n, 1))
        with open(f'{CONFDIR}/{n}.conf', 'w') as fh:
            fh.write(conf_text(n))
        shutil.chown(f'{CONFDIR}/{n}.conf', 'www-data', 'www-data')
        write_inc([inc_zone(n, managed(n))])
        rndc_reload()
        try:
            r = a.cl(keep_list(state, [n]))
        finally:
            write_inc([])
            rndc_reload()
        check(G, 'e159_inc', r['status'] == 409 and os.path.exists(managed(n)), json.dumps([r['status'], zr(r)]))
    elif name == 'mv_e128_mis':
        n = 'Mm.as2b-solo.test'
        zsn(a, n, 1)
        a.cs(n)
        wait_serial(norm(n), 1)
        r = zsn(a, 'MM.as2b-solo.test', 2)
        check(G, 'e128_mis', r['status'] == 503 and j(r, 'code') == 'served_state_unknown', json.dumps([r['status'], j(r, 'code')]))
    elif name == 'mv_differs':
        n = 'md.as2b-solo.test'
        install(a, n, 3)
        p = put_managed_raw(n, zone_text(n, 4))
        os.chmod(p, 0o600)
        try:
            r = a.cs(n)
        finally:
            os.chmod(p, 0o644)
        check(G, 'differs', v(r).get('state') == 'serial_differs', json.dumps(v(r)))
    elif name == 'mv_reloadfail':
        n = 'mr.as2b-solo.test'
        install(a, n, 1)
        sh('iptables -I INPUT -i lo -p tcp --dport 953 -j DROP')
        try:
            r = a.cl(keep_list(state, [n]))
        finally:
            sh('iptables -D INPUT -i lo -p tcp --dport 953 -j DROP')
        check(G, 'reloadfail', zr(r).get(n, {}).get('served') != 'absent', json.dumps(zr(r)))
    elif name == 'mv_control':
        n = 'mc.as2b-solo.test'
        install(a, n, 1)
        a.config('enforce', l3_control_zone='fehlt.as2b-solo.test')
        r = a.cl(keep_list(state, [n]))
        check(G, 'control', zr(r).get(n, {}).get('served') == 'unknown' and v(r).get('control_queries') == 0, json.dumps([zr(r), v(r)]))
    elif name == 'mv_absent':
        zs = ['ma1.as2b-solo.test', 'ma2.as2b-solo.test']
        for n in zs:
            install(a, n, 1)
        r = a.cl(keep_list(state, zs))
        check(G, 'absent', all(zr(r).get(n, {}).get('served') == 'absent' for n in zs) and v(r).get('control_queries') == 1, json.dumps([zr(r), v(r)]))
    elif name == 'mv_upper_cl':
        # E128: verwaiste .conf mit Verweis auf eine andere Schreibweise der Datei ⇒ nicht aufgelöst
        up = 'Mu.as2b-solo.test'
        cs_other_spelling(a, up, 'MU.as2b-solo.test', 1)
        r = a.cl(keep_list(state, [up]))
        check(G, 'upper_cl', zr(r).get(up, {}).get('served') == 'unknown', json.dumps(zr(r)))
    elif name == 'mv_window':
        n = 'mw.as2b-solo.test'
        install(a, n, 1)
        dns_block()
        try:
            r = a.cs(n, timeout=40)
        finally:
            dns_unblock()
        check(G, 'window', r['status'] == 200 and r['dt'] < 25, f"dt={r['dt']:.1f}")
    elif name == 'mv_cs_reloadfail':
        n = 'mf.as2b-solo.test'
        install(a, n, 1)
        sh('iptables -I INPUT -i lo -p tcp --dport 953 -j DROP')
        try:
            r = a.cs(n)
        finally:
            sh('iptables -D INPUT -i lo -p tcp --dport 953 -j DROP')
        check(G, 'cs_reloadfail', v(r).get('rounds') == 0, json.dumps(v(r)))
    elif name == 'mv_invalid':
        n = 'mi.as2b-solo.test'
        put_managed_raw(n, 'kaputt\n')
        r = a.cs(n)
        check(G, 'invalid', r['status'] == 200 and j(r, 'effect') == 'applied', f"http={r['status']}")
    elif name == 'mv_lock':
        n = 'ml.as2b-solo.test'
        install(a, n, 1)
        held = []

        def probe():
            time.sleep(4.0)
            fh = open(LOCK, 'r')
            try:
                fcntl.flock(fh, fcntl.LOCK_EX | fcntl.LOCK_NB)
                held.append(False)
                fcntl.flock(fh, fcntl.LOCK_UN)
            except OSError:
                held.append(True)
            fh.close()
        dns_block()
        t = threading.Thread(target=probe, daemon=True)
        t.start()
        try:
            a.cs(n)
        finally:
            dns_unblock()
            t.join()
        check(G, 'lock', held == [True], str(held))
    elif name == 'mv_threshold':
        n = 'mt.as2b-solo.test'
        install(a, n, 1)
        hold_lock_for(4.5)
        r = a.cl(keep_list(state, [n]))
        check(G, 'threshold', (v(r).get('name_proof') or {}).get('state') == 'skipped', json.dumps(v(r)))
    elif name == 'mv_servfail':
        n = 'ms.as2b-solo.test'
        p = put_managed_raw(n, zone_text(n, 1))
        os.chmod(p, 0o600)
        try:
            r = a.cs(n)
        finally:
            os.chmod(p, 0o644)
        check(G, 'servfail', v(r).get('state') == 'unknown', json.dumps(v(r)))


def group_m(state):
    G = 'M'
    for mid, rel, old, new, scen, pure in MUTATIONS:
        dst = os.path.join(A.WORK, 'mut')
        if os.path.exists(dst):
            shutil.rmtree(dst)
        shutil.copytree(A.SRC, dst, ignore=shutil.ignore_patterns('.git'))
        # rel: eine Datei mit einem Paar bzw. Paaren (old als Liste) oder mehrere Dateien [(Datei, Paare), …]
        targets = rel if isinstance(rel, list) else [(rel, old if isinstance(old, list) else [(old, new)])]
        bad = False
        for frel, pairs in targets:
            p = os.path.join(dst, frel)
            txt = open(p).read()
            if any(txt.count(o) != 1 for o, _ in pairs):
                bad = True
                break
            for o, n in pairs:
                txt = txt.replace(o, n)
            with open(p, 'w') as f:
                f.write(txt)
        if bad:
            check(G, mid, False, 'Mutationsstelle nicht eindeutig')
            continue
        before = len([r for r in A.RESULTS if not r[2]])
        killed_by = []
        if pure == 'RECOVERY':
            pr = sh(['php', os.path.join(dst, 'tests', 'agent', 'e160_recovery_test.php'), dst], check_rc=False)
            if pr.returncode != 0:
                killed_by.append('e160_recovery:' + ','.join(l.split()[1] for l in pr.stdout.splitlines() if l.startswith('FAIL'))[:120])
        elif pure:
            pr = sh(['php', os.path.join(dst, 'tests', 'agent', 'as2b_pure_test.php'), dst, pure], check_rc=False)
            if pr.returncode != 0:
                killed_by.append('rein:' + ','.join(l.split()[1] for l in pr.stdout.splitlines() if l.startswith('FAIL'))[:120])
        if scen:
            a = A.Agent('mutagent', os.path.join(dst, 'agent'))
            try:
                mut_scenarios(a, state, scen)
            except Exception as e:  # noqa: BLE001
                log(f'  Mutation {mid}: Ausnahme {e}')
                killed_by.append('Ausnahme')
            if len([r for r in A.RESULTS if not r[2]]) > before:
                killed_by.append('live:' + scen)
        A.RESULTS[:] = [r for r in A.RESULTS if r[0] != 'MS']
        reset_testzones(A.Agent('cleanagent', os.path.join(A.SRC, 'agent')), state)
        check(G, mid, bool(killed_by), ('getötet ' + ' '.join(killed_by)) if killed_by else 'ÜBERLEBT')


# ------------------------------------------------------------------------------------------------------------------
# Sicherung, Testzonen, Ablauf
# ------------------------------------------------------------------------------------------------------------------
def backup():
    A.BK = '/root/as2b-test-' + time.strftime('%Y%m%d-%H%M%S')
    os.makedirs(A.BK, mode=0o700)
    with tarfile.open(os.path.join(A.BK, 'etc-bind.tar'), 'w') as t:
        t.add(A.BIND)
    state = {
        'sums': A.tree_sums(), 'perms': A.perms([A.BIND, A.CACHE]), 'cache': sorted(os.listdir(A.CACHE)),
        'zones': sorted(f[:-5] for f in os.listdir(CONFDIR) if f.endswith('.conf')),
        'iptables': sh(['iptables-save']).stdout.count('--dport'),
    }
    state['serials'] = A.all_serials(state['zones'] + ['localhost'])
    with open(os.path.join(A.BK, 'state.json'), 'w') as f:
        json.dump(state, f, indent=1)
    log(f'Sicherung {A.BK}: {len(state["sums"])} Dateien, Zonen {state["zones"]}')
    return state


def reset_testzones(agent, state):
    """Alle AS2b-Testzonen entfernen (Cleanup des Agenten, Fallback direkt) und Hilfskonfiguration leeren."""
    dns_unblock()
    sh('iptables -D INPUT -i lo -p tcp --dport 953 -j DROP', check_rc=False)
    write_inc([])
    for fn in os.listdir(ZONES):
        p = os.path.join(ZONES, fn)
        if 'as2b' in fn and os.path.isfile(p):
            os.chmod(p, 0o644)
    try:
        agent.config('enforce')
        agent.cl(state['zones'])
    except Exception as e:  # noqa: BLE001
        log(f'  Cleanup über Agent: {e}')
    for d in (ZONES, CONFDIR):
        for fn in os.listdir(d):
            p = os.path.join(d, fn)
            if 'as2b' in fn and (os.path.isfile(p) or os.path.islink(p)):
                os.unlink(p)
    inc = sorted(f for f in os.listdir(CONFDIR) if f.endswith('.conf'))
    with open(ZONESCONF, 'w') as f:
        f.write('\n'.join(f'include "{CONFDIR}/{x}";' for x in inc) + '\n')
    rndc_reload()


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--src', required=True)
    ap.add_argument('--out', required=True)
    ap.add_argument('--groups', default='VNREBM')
    args = ap.parse_args()
    A.OUT = args.out
    A.SRC = os.path.abspath(args.src)
    A.WORK = WORK
    os.makedirs(A.OUT, exist_ok=True)
    if os.path.exists(WORK):
        shutil.rmtree(WORK)
    os.makedirs(WORK, mode=0o755)
    log(f'### AS2b {time.strftime("%Y-%m-%d %H:%M:%S")} src={A.SRC} Gruppen={args.groups} {sh("named -v").stdout.strip()}')
    state = backup()
    a = A.Agent('agent', os.path.join(A.SRC, 'agent'))
    try:
        A.init_high(a)
        write_inc([])
        local = open(A.LOCAL).read()
        if A.INC not in local:
            with open(A.LOCAL, 'a') as f:
                f.write(f'include "{A.INC}";\n')
        rndc_reload()
        for g in args.groups:
            log(f'--- Gruppe {g}')
            A.CURRENT[0] = g
            try:
                {'V': lambda: group_v(a, state), 'N': lambda: group_n(a, state), 'R': lambda: group_r(a, state),
                 'E': lambda: group_e(a, state),
                 'B': lambda: group_b(a, state), 'M': lambda: group_m(state)}[g]()
            except Exception as e:  # noqa: BLE001
                check(g, 'AUSNAHME', False, repr(e))
            finally:
                reset_testzones(a, state)
        long = [d for d in A.DURATIONS if d[0] != 'M' and d[2] >= 25]
        check('B', 'B99 jeder Aufruf in observe/enforce < 25 s', not long,
              f"max={max([d[2] for d in A.DURATIONS if d[0] != 'M'] or [0]):.1f} {long}")
        log('Zeiten (Fall, Gesamt s, Runden, Nachverifikation ms, Fenster ms): ' + json.dumps(TIMINGS))
    finally:
        try:
            reset_testzones(a, state)
        except Exception as e:  # noqa: BLE001
            log(f'Cleanup: {e}')
        A.restore(state)
        A.verify_restored(state)
    fails = [r for r in A.RESULTS if not r[2]]
    log(f'### Ergebnis: {len(A.RESULTS) - len(fails)} bestanden, {len(fails)} fehlgeschlagen')
    for r in fails:
        log(f'  FAIL {r[0]}/{r[1]} {r[3]}')
    sys.exit(0 if not fails else 1)


if __name__ == '__main__':
    main()
