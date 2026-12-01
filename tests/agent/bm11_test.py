#!/usr/bin/env python3
# Datei: tests/agent/bm11_test.py
# Zweck: Live-Tests B-M1-1 (E165–E168, docs/ARCHITECTURE_HISTORY.md) gegen die INSTALLIERTE BIND-Instanz einer Test-VM:
#        Vorher-Prüfung von zone_sync während BIND eine große Zone lädt. Agent-Code des Prüfstands als www-data über
#        php -S (Hilfsfunktionen aus as2a_test.py/as2b_test.py), Sicherung von /etc/bind vorher, Rückbau und Nachweis
#        danach (Gruppe Z). Testzonen *.as2b-solo.test (Rückbau über reset_testzones).
#
#   L1  20 kontrollierte Läufe: große Zone (300 000 RR) per rndc reload laden, sofort zone_sync einer unbeteiligten
#       kleinen Zone ⇒ 0 Ablehnungen; Überschneidungen werden gezählt (Ausfälle unbeteiligter Zonen sind nach M1 selten
#       und zeitlich nicht steuerbar)
#   L1b 20 Läufe mit nachweisbarer Überschneidung: große Zone laden, danach ihre Datei atomar durch eine kleine mit
#       derselben Serial ersetzen (BIND lädt den bereits geöffneten großen Inhalt weiter, die Zone antwortet bis zum
#       Ladeende SERVFAIL); sofort zone_sync dieser Zone mit neuerer Serial ⇒ Vorher-Prüfung im Ladefenster:
#       neuer Stand angenommen nach Runden > 1 (ausgelieferte Serial = geladener großer Stand), Gegenprobe 503
#   L2  zone_sync der großen Zone selbst unmittelbar nach ihrem Reload ⇒ korrekte Serial-Entscheidung (Annahme)
#   L3  neue Zone ohne Elternzone während des Ladens (Kontrollabfrage) ⇒ Annahme
#   L4  named gestoppt ⇒ sofort 503, eine Runde
#   L5  Zone dauerhaft SERVFAIL ⇒ 503 nach höchstens 6 s Beobachtung
#   L6  Sperre lange extern gehalten (Restzeit < Reserve) ⇒ eine Runde, keine Fristverletzung
#   L7  veraltete Serial während des Ladens ⇒ 409 stale_serial
#   B99 jeder Aufruf < 25 s
#
# Gegenprobe (--gegenprobe, Agent des Basisstands ohne E165): dieselben Abläufe; erwartet werden Ablehnungen in L1 bzw.
# eine sofortige Ablehnung in L5 (Nachweis, dass das Ladefenster tatsächlich reproduziert wird).
#
# Aufruf (root): bm11_test.py --src <Checkout> --out <Ergebnisse> [--gegenprobe] [--runs 20]

import argparse
import json
import os
import shutil
import subprocess
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import as2a_test as A  # noqa: E402
import as2b_test as B  # noqa: E402
from as2a_test import CONFDIR, check, inc_zone, j, managed, put_managed_raw, rndc_reload, sh, wait_serial, write_inc, zone_text  # noqa: E402

WORK = '/tmp/bm11-run'
BIG = 'bm11big.as2b-solo.test'
SMALL = 'bm11small.as2b-solo.test'
BAD = 'bm11bad.as2b-solo.test'
LOG = []


def log(msg):
    print(msg, flush=True)
    with open(os.path.join(A.OUT, 'bm11_test.log'), 'a') as f:
        f.write(msg + '\n')


A.log = log


def sc(r):
    return j(r, 'serial_check') or {}


def put_big(serial):
    """Große Zone (300 000 RR) mit neuer Serial direkt schreiben (Eigentümer www-data), ohne Reload."""
    put_managed_raw(BIG, B.big_zone(BIG, serial))


def reload_now():
    t = time.time()
    sh(['rndc', 'reload'])
    return t


def row(r, gp):
    s = sc(r)
    rec = {'status': r['status'], 'code': j(r, 'code'), 'row': s.get('row'), 'rounds': s.get('rounds'), 'ms': s.get('elapsed_ms'),
           'served': s.get('served_reason'), 'k': s.get('config_reason'), 'dt': round(r['dt'], 2)}
    LOG.append(rec)
    return rec


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--src', required=True)
    ap.add_argument('--out', required=True)
    ap.add_argument('--gegenprobe', action='store_true')
    ap.add_argument('--runs', type=int, default=20)
    args = ap.parse_args()
    gp = args.gegenprobe
    A.OUT = args.out
    A.SRC = os.path.abspath(args.src)
    A.WORK = WORK
    os.makedirs(A.OUT, exist_ok=True)
    if os.path.exists(WORK):
        shutil.rmtree(WORK)
    os.makedirs(WORK, mode=0o755)
    log(f'### B-M1-1 {time.strftime("%Y-%m-%d %H:%M:%S")} src={A.SRC} gegenprobe={gp} {sh("named -v").stdout.strip()}')
    state = B.backup()
    a = A.Agent('agent', os.path.join(A.SRC, 'agent'))
    G = 'L'
    try:
        A.init_high(a)
        write_inc([])
        local = open(A.LOCAL).read()
        if A.INC not in local:
            with open(A.LOCAL, 'a') as f:
                f.write(f'include "{A.INC}";\n')
        rndc_reload()
        a.config('enforce')
        # Ausgangsbestand: große und kleine Zone über den Agenten installiert und geladen
        serial = 100
        put_big(serial)
        r = a.cs(BIG)
        B.zsn(a, SMALL, 1)
        a.cs(SMALL)
        ok0 = wait_serial(BIG, serial, 12) and wait_serial(SMALL, 1)
        check(G, 'L00 Ausgangsbestand geladen (große Zone 300 000 RR, kleine Zone)', ok0, json.dumps([r['status'], j(r, 'code')]))

        # L1: große Zone laden, sofort zone_sync der unbeteiligten kleinen Zone
        rej, overlap, recs = 0, 0, []
        for i in range(1, args.runs + 1):
            serial += 1
            put_big(serial)
            t_rel = reload_now()
            r = B.zsn(a, SMALL, 1 + i)
            rec = row(r, gp)
            rec['since_reload_ms'] = int((time.time() - t_rel) * 1000)
            recs.append(rec)
            if r['status'] != 200:
                rej += 1
            if (rec['rounds'] or 1) > 1 or rec['served'] in ('dns_timeout', 'process_timeout'):
                overlap += 1
            wait_serial(BIG, serial, 12)
            wait_serial(SMALL, 1 + i, 3)
        log('L1 Läufe: ' + json.dumps(recs))
        log(f'L1 Messung: ablehnungen={rej} ueberschneidungen={overlap} von {args.runs}')
        if not gp:
            check(G, f'L1 {args.runs} Läufe unbeteiligte Zone: 0 Ablehnungen (Überschneidungen {overlap})', rej == 0,
                  f'ablehnungen={rej} ueberschneidungen={overlap}')

        # L1b: nachweisbare Überschneidung – Vorher-Prüfung der ladenden Zone selbst im SERVFAIL-Fenster
        # Eine bereits geladene Zone liefert BIND während des Neuladens im alten Stand aus; SERVFAIL gibt es nur für eine
        # neu hinzukommende Zone (M1, Fall CA). Je Lauf kommt deshalb eine neue große Zone über die Test-Include-Datei hinzu.
        rej_b, ov_b, recs_b = 0, 0, []
        for i in range(1, args.runs + 1):
            name = f'bm11add{i}.as2b-solo.test'
            put_managed_raw(name, B.big_zone(name, 1))
            write_inc([inc_zone(name, managed(name))])
            t_rel = reload_now()
            # bis BIND die neue Zone lädt (SERVFAIL beobachtet), höchstens 1 s
            loading = False
            end = time.time() + 1.0
            while time.time() < end:
                if A.dig(name)['rcode'] == 'SERVFAIL':
                    loading = True
                    break
                time.sleep(0.02)
            tmp = managed(name) + '.bm11.tmp'
            with open(tmp, 'w') as fh:
                fh.write(zone_text(name, 1))
            os.chmod(tmp, 0o644)
            shutil.chown(tmp, 'www-data', 'www-data')
            os.rename(tmp, managed(name))   # gleiche Serial, kleiner Inhalt: die Vorher-Prüfung liest die Datei schnell
            r = a.zs(name, 2, raw=zone_text(name, 2))
            rec = row(r, gp)
            rec['since_reload_ms'] = int((time.time() - t_rel) * 1000)
            rec['servfail_vorher'] = loading
            rec['served_serial'] = sc(r).get('served_serial')
            recs_b.append(rec)
            rej_b += r['status'] != 200
            if loading and ((rec['rounds'] or 1) > 1 or rec['served'] == 'configured_not_served'):
                ov_b += 1
            wait_serial(name, 2 if r['status'] == 200 else 1, 12)
        log('L1b Läufe: ' + json.dumps(recs_b))
        if gp:
            trans = ('configured_not_served', 'dns_timeout', 'process_timeout')
            ktrans = ('zone_count_mismatch', 'rndc_status_timeout', 'checkconf_list_timeout', 'checkconf_print_timeout')
            check(G, f'L1b Gegenprobe: Ladefenster reproduziert – {rej_b}/{args.runs} Ablehnungen ohne Wiederholung (Zeile 3 bzw. 2, vorübergehender Grund)',
                  rej_b >= 1 and all((x['row'] == 3 and x['served'] in trans) or (x['row'] == 2 and x['k'] in ktrans)
                                     for x in recs_b if x['status'] != 200),
                  f'ablehnungen={rej_b} servfail_vorher={sum(1 for x in recs_b if x["servfail_vorher"])}')
        else:
            sf = sum(1 for x in recs_b if x['servfail_vorher'])
            check(G, f'L1b {args.runs} Läufe im Ladefenster: 0 Ablehnungen (davon {sf} mit SERVFAIL unmittelbar vor dem Aufruf), '
                     f'Wiederholung nachgewiesen ({ov_b} Läufe mit Runden > 1)',
                  rej_b == 0 and sf >= 1 and ov_b >= 1 and all(x['status'] == 200 and x['row'] == 10 for x in recs_b),
                  f'ablehnungen={rej_b} servfail_vorher={sf} runden_gt1={ov_b}')

        # L2: zone_sync der großen Zone selbst unmittelbar nach ihrem Reload (neuere Serial)
        serial += 1
        put_big(serial)
        reload_now()
        new = serial + 1
        r = a.zs(BIG, new, raw=B.big_zone(BIG, new))
        rec = row(r, gp)
        check(G, 'L2 große Zone während ihres Ladevorgangs, neuere Serial ⇒ angenommen (Zeile 10, newer gegenüber Datei und Auslieferung)',
              r['status'] == 200 and sc(r).get('cmp_file') == 'newer' and sc(r).get('cmp_served') == 'newer', json.dumps(rec))
        serial = new
        wait_serial(BIG, serial, 12)

        # L7: veraltete Serial während des Ladens
        serial += 1
        put_big(serial)
        reload_now()
        r = a.zs(BIG, serial - 3)
        rec = row(r, gp)
        check(G, 'L7 veraltete Serial während des Ladens ⇒ 409 stale_serial (nie angenommen)', r['status'] == 409 and j(r, 'code') == 'stale_serial',
              json.dumps(rec))
        wait_serial(BIG, serial, 12)

        # L3: neue Zone ohne Elternzone während des Ladens (Kontrollabfrage)
        rej3, ov3, recs3 = 0, 0, []
        for i in range(1, 6):
            serial += 1
            put_big(serial)
            reload_now()
            n = f'bm11new{i}.as2b-solo.test'
            r = B.zsn(a, n, 1)
            rec = row(r, gp)
            recs3.append(rec)
            rej3 += r['status'] != 200
            ov3 += (rec['rounds'] or 1) > 1 or (rec['served'] or '').startswith('control_zone_not_served')
            wait_serial(BIG, serial, 12)
        log('L3 Läufe: ' + json.dumps(recs3))
        if not gp:
            check(G, f'L3 neue Zonen ohne Elternzone während des Ladens ⇒ angenommen (Überschneidungen {ov3})', rej3 == 0, json.dumps(recs3))

        # L5: Zone dauerhaft SERVFAIL (konfiguriert, Datei ungültig, nie geladen)
        put_managed_raw(BAD, 'kaputt\n')
        write_inc([inc_zone(BAD, managed(BAD))])
        rndc_reload()
        r = B.zsn(a, BAD, 1)
        rec = row(r, gp)
        if gp:
            check(G, 'L5 Gegenprobe: dauerhaft SERVFAIL ⇒ sofort 503 (eine Beobachtung)', r['status'] == 503 and r['dt'] < 3, json.dumps(rec))
        else:
            check(G, 'L5 dauerhaft SERVFAIL ⇒ 503 served_state_unknown nach höchstens 6 s Beobachtung, Aufruf < 25 s',
                  r['status'] == 503 and j(r, 'code') == 'served_state_unknown' and (rec['rounds'] or 0) >= 3
                  and 5000 <= (rec['ms'] or 0) <= 6300 and r['dt'] < 25, json.dumps(rec))

        # L6: Sperre lange extern gehalten ⇒ Restzeit nach dem Sperrerwerb < Reserve ⇒ eine Runde
        t = B.hold_lock_for(15.5)
        r = B.zsn(a, BAD, 1)
        t.join()
        rec = row(r, gp)
        if not gp:
            check(G, 'L6 späte Sperre (Restzeit < 10 s Reserve) ⇒ eine Runde, 503, keine Fristverletzung', r['status'] == 503 and rec['rounds'] == 1
                  and r['dt'] < 25, json.dumps(rec))
        write_inc([])
        rndc_reload()

        # L4: named gestoppt ⇒ sofort 503
        sh(['systemctl', 'stop', 'named'])
        try:
            r = B.zsn(a, SMALL, 1000)
        finally:
            sh(['systemctl', 'start', 'named'])
            time.sleep(3)
        rec = row(r, gp)
        if not gp:
            check(G, 'L4 named gestoppt ⇒ sofort 503 (eine Runde), Aufruf < 3 s', r['status'] == 503 and rec['rounds'] == 1 and r['dt'] < 3, json.dumps(rec))
        end = time.time() + 15
        while time.time() < end and A.dig(BIG)['rcode'] != 'NOERROR':
            time.sleep(0.2)
        check(G, 'L4b named wieder aktiv, Zonen geladen', A.named_running() and A.dig(BIG)['rcode'] == 'NOERROR'
              and A.dig(SMALL)['rcode'] == 'NOERROR', '')

        long = [d for d in A.DURATIONS if d[2] >= 25]
        check('B', 'B99 jeder Aufruf < 25 s', not long, f"max={max([d[2] for d in A.DURATIONS] or [0]):.1f} {long}")
    except Exception as e:  # noqa: BLE001
        check(G, 'AUSNAHME', False, repr(e))
    finally:
        try:
            if not A.named_running():
                sh(['systemctl', 'start', 'named'], check_rc=False)
                time.sleep(3)
            B.reset_testzones(a, state)
        except Exception as e:  # noqa: BLE001
            log(f'Cleanup: {e}')
        A.restore(state)
        A.verify_restored(state)
    with open(os.path.join(A.OUT, 'bm11_laeufe.json'), 'w') as f:
        json.dump(LOG, f, indent=1)
    fails = [r for r in A.RESULTS if not r[2]]
    log(f'### Ergebnis: {len(A.RESULTS) - len(fails)} bestanden, {len(fails)} fehlgeschlagen')
    for r in fails:
        log(f'  FAIL {r[0]}/{r[1]} {r[3]}')
    sys.exit(0 if not fails else 1)


if __name__ == '__main__':
    main()
