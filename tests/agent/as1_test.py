#!/usr/bin/env python3
# Datei: tests/agent/as1_test.py
# Zweck: Abnahmesuite AS1 (Agent-Fencing, dauerhafte Persistenz). Führt den ECHTEN Agent-Code des geprüften Commits
#        über den eingebauten PHP-Webserver (HTTP-SAPI) in einer Sandbox aus. Alle verwalteten BIND-Dateien liegen auf
#        einem ext4-Dateisystem über dm-flakey (Loop-Image in der Sandbox), damit fsync wirksam ist und Stromausfälle
#        simuliert werden können. /etc/bind, die installierte BIND-Instanz und die installierten Agenten werden nicht
#        berührt; rndc ist ein Platzhalter.
#
# Gruppen:
#   F  Funktion (Modi off/observe/enforce, alle Ablehnungsgründe, drei Endpunkte, CLI, Reihenfolge nach flock)
#   S  strace-Nachweis der vollständigen Syscall-Reihenfolge (zone_sync, conf_sync, zone_cleanup)
#   I  Fehlerinjektion (strace inject) für jeden einzelnen Persistenz- und Dateischritt der drei Endpunkte
#   C  Absturzsimulation (strace SIGKILL vor jedem Schritt + dm-flakey drop_writes) und Stromausfall nach Abschluss
#   G  off gegenüber dem bisherigen Agenten (Referenz-Checkout) beobachtbar identisch
#   L  Vollständigkeit der Verzeichnisauflistung (getdents-Teilauflistung in beiden Durchläufen, verkürztes Lesen von
#      zones.conf, verwaiste Include-Zeilen, Gegenproben ohne Fehlalarm) – E98
#   X  nicht prüfbare Existenz (stat/access-Fehler) von Fehlermarke, H und Sicherungsdateien – E99; fehlende
#      PHP-Erweiterung posix – E100; verkürzter Read von H mit gültigem Präfix (Review AS1)
#   M  Mutationsproben (jede Mutation muss mindestens einen Test scheitern lassen)
#   I und C laufen für alle Modi (off, observe, enforce; Einschränkung mit --modes).
#
# Aufruf (root, Test-VM): as1_test.py --src <Checkout> --ref <Referenz-Checkout> --out <Ergebnisverzeichnis> [--groups FSICLXGM]
# Voraussetzungen: php (CLI), strace, named-checkzone, named-checkconf, losetup, mkfs.ext4, dmsetup, dm_flakey.

import argparse
import fcntl
import hashlib
import http.client
import json
import os
import re
import shutil
import socket
import struct
import subprocess
import sys
import tempfile
import threading
import time

DOMAIN = '3f1c2a5e-7b4d-4c1e-9a2f-0d6b8e4c1a77'
OTHER = '9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d'
TOKEN = 'AS1TOKEN-0123456789abcdef0123456789abcdef0123456789abcdef01234567'
PERSIST_SYSCALLS = ['openat', 'read', 'write', 'fsync', 'rename', 'unlink', 'flock']
INJECT_ERR = {'openat': 'EIO', 'read': 'EIO', 'write': 'ENOSPC', 'fsync': 'EIO', 'rename': 'EIO', 'unlink': 'EIO', 'flock': 'ENOLCK'}

RESULTS = []          # (gruppe, id, ok, detail)
OUT = None
STOP_ON_FAIL = False  # Mutationsläufe: beim ersten Fehlschlag beenden (Mutation getötet)
SCENARIOS = None      # Einschränkung der Szenarien (Mutationsläufe)
# Strengster ext4-Fall und deterministische Absturztests: keine Datenzuteilung beim rename (noauto_da_alloc) und
# kein periodischer Journal-Commit innerhalb eines Falls (commit=300) – dauerhaft ist nur, was fsync festschreibt.
MOUNT_OPTS = 'noauto_da_alloc,commit=300'
MODES = ['enforce', 'observe', 'off']   # Modi für I und C (E97: Persistenz- und Integritätssicherung in jedem Modus)
AREA = '.dnsmanager-recovery'          # E160: Wiederherstellungsbereich des Cleanups (zone_data_dir)
E160_S = False                         # Gruppe S: Reihenfolge des Festschreibpunkts prüfen (as2b-Variante, --e160)


def log(msg):
    print(msg, flush=True)
    with open(os.path.join(OUT, 'as1_test.log'), 'a') as f:
        f.write(msg + '\n')


def check(group, tid, ok, detail=''):
    RESULTS.append((group, tid, bool(ok), detail))
    log(f"{'PASS' if ok else 'FAIL'} {group}/{tid} {detail}")
    if STOP_ON_FAIL and not ok:
        raise StopIteration('erster Fehlschlag')
    return ok


def sh(cmd, check_rc=True, **kw):
    p = subprocess.run(cmd, shell=isinstance(cmd, str), capture_output=True, text=True, **kw)
    if check_rc and p.returncode != 0:
        raise RuntimeError(f"Befehl fehlgeschlagen ({p.returncode}): {cmd}\n{p.stdout}\n{p.stderr}")
    return p


def sha(path):
    with open(path, 'rb') as f:
        return hashlib.sha256(f.read()).hexdigest()


def php_lit(v):
    if isinstance(v, dict):
        return '[' + ', '.join(f"{php_lit(k)} => {php_lit(x)}" for k, x in v.items()) + ']'
    if isinstance(v, list):
        return '[' + ', '.join(php_lit(x) for x in v) + ']'
    if isinstance(v, bool):
        return 'true' if v else 'false'
    if isinstance(v, int):
        return str(v)
    return "'" + str(v).replace('\\', '\\\\').replace("'", "\\'") + "'"


def zone_text(name, serial, txt='v'):
    return (f"$TTL 3600\n@ IN SOA ns1.{name}. hostmaster.{name}. ( {serial} 3600 1800 1209600 86400 )\n"
            f"@ IN NS ns1.{name}.\nns1 IN A 192.0.2.1\ninfo IN TXT \"{txt}\"\n")


# ------------------------------------------------------------------------------------------------------------------
# Dateisystem: ext4 über dm-flakey
# ------------------------------------------------------------------------------------------------------------------
class Flakey:
    NAME = 'as1flakey'

    def __init__(self, root):
        self.img = os.path.join(root, 'ext4.img')
        self.mnt = os.path.join(root, 'mnt')
        os.makedirs(self.mnt)
        sh(['truncate', '-s', '256M', self.img])
        self.loop = sh(['losetup', '-f', '--show', self.img]).stdout.strip()
        sh(['mkfs.ext4', '-q', '-F', self.loop])
        self.sec = sh(['blockdev', '--getsz', self.loop]).stdout.strip()
        self.loaded_module = sh('lsmod | grep -c "^dm_flakey"', check_rc=False).stdout.strip() == '0'
        sh(['modprobe', 'dm_flakey'])
        if os.path.exists(f'/dev/mapper/{self.NAME}'):
            raise RuntimeError('dm-Gerät as1flakey existiert bereits')
        sh(['dmsetup', 'create', self.NAME, '--table', self.table('ok')])
        sh(['mount', '-o', MOUNT_OPTS, f'/dev/mapper/{self.NAME}', self.mnt])

    def table(self, kind):
        return {'ok': f"0 {self.sec} flakey {self.loop} 0 1 0",
                'drop': f"0 {self.sec} flakey {self.loop} 0 0 1 1 drop_writes"}[kind]

    def settable(self, kind):
        sh(['dmsetup', 'suspend', '--nolockfs', self.NAME])
        sh(['dmsetup', 'load', self.NAME, '--table', self.table(kind)])
        sh(['dmsetup', 'resume', self.NAME])

    def power_loss(self):
        """Alles nicht dauerhaft Geschriebene verwerfen (Stromausfall), danach neu einhängen (Journal-Replay)."""
        self.settable('drop')
        sh(['umount', self.mnt])
        self.settable('ok')
        sh(['mount', '-o', MOUNT_OPTS, f'/dev/mapper/{self.NAME}', self.mnt])

    def close(self):
        sh(['umount', self.mnt], check_rc=False)
        sh(['dmsetup', 'remove', self.NAME], check_rc=False)
        sh(['losetup', '-d', self.loop], check_rc=False)
        if self.loaded_module:
            sh(['rmmod', 'dm_flakey'], check_rc=False)


# ------------------------------------------------------------------------------------------------------------------
# Agent-Sandbox
# ------------------------------------------------------------------------------------------------------------------
class Box:
    def __init__(self, root, src, name, bindbase, agent_tree=None):
        self.d = os.path.join(root, name)
        os.makedirs(self.d)
        self.src = src
        self.agent = os.path.join(self.d, 'agent')
        shutil.copytree(agent_tree or os.path.join(src, 'agent'), self.agent, symlinks=False)
        self.cli = os.path.join(src, 'scripts', 'agent_fence-cli.php')
        self.bind = os.path.join(bindbase, name)
        self.zones = os.path.join(self.bind, 'zones')
        self.confdir = os.path.join(self.zones, 'conf')
        self.zonesconf = os.path.join(self.zones, 'zones.conf')
        self.rndclog = os.path.join(self.d, 'rndc.log')
        self.phplog = os.path.join(self.d, 'php.log')
        self.cfgpath = os.path.join(self.agent, 'config', 'api_config.php')
        with open(os.path.join(self.d, 'rndc'), 'w') as f:
            f.write(f"#!/bin/sh\necho \"$*\" >> {self.rndclog}\n"
                    "if [ \"$1\" = status ]; then echo 'server is up and running'; else echo 'server reload successful'; fi\n")
        os.chmod(os.path.join(self.d, 'rndc'), 0o700)
        with open(os.path.join(self.agent, 'config', 'api_tokens.php'), 'w') as f:
            f.write(f"<?php\nreturn ['{TOKEN}'];\n")
        self.reset()
        self.config('off')   # E118: off nur ausdrücklich; config(None) = Schlüssel fehlt (Fehlkonfiguration)

    def reset(self):
        if os.path.exists(self.bind):
            shutil.rmtree(self.bind)
        os.makedirs(self.confdir)
        with open(self.zonesconf, 'w') as f:
            f.write('')
        open(os.path.join(self.zones, '.dnsmanager-agent.lock'), 'w').close()  # wie im Betrieb vorhanden
        with open(os.path.join(self.bind, 'named.conf'), 'w') as f:
            f.write(f'include "{self.zonesconf}";\n')
        open(self.rndclog, 'w').close()
        sh('sync')

    def config(self, mode=None, domain=DOMAIN):
        cfg = {
            'api_allowed_ips': [], 'zone_conf_dir': self.confdir, 'zone_data_dir': self.zones,
            'zones_conf_file': self.zonesconf, 'bind_named_conf_path': os.path.join(self.bind, 'named.conf'),
            'token_file': os.path.join(self.agent, 'config', 'api_tokens.php'),
            'bind_named_checkzone': '/usr/bin/named-checkzone', 'bind_named_checkconf': '/usr/bin/named-checkconf',
            'bind_rndc': os.path.join(self.d, 'rndc'),
        }
        if mode is not None:
            cfg['fencing_mode'] = mode
        if domain is not None and mode is not None:
            cfg['fence_domain'] = domain
        php = "<?php\nreturn " + php_lit(cfg) + ";\n"
        with open(self.cfgpath, 'w') as f:
            f.write(php)

    # ---- Zustand ----
    def tree(self, normalize=False):
        out = {}
        for base, _, files in os.walk(self.bind):
            for fn in files:
                p = os.path.join(base, fn)
                if os.path.islink(p):
                    out[os.path.relpath(p, self.bind)] = 'LINK'
                    continue
                data = open(p, 'rb').read()
                if normalize:
                    data = data.replace(self.bind.encode(), b'<B>')
                out[os.path.relpath(p, self.bind)] = hashlib.sha256(data).hexdigest()
        return out

    def rndc_calls(self):
        with open(self.rndclog) as f:
            return f.read().count('reload')

    def high(self):
        p = os.path.join(self.zones, '.dnsmanager-fence')
        if not os.path.exists(p):
            return None
        m = re.match(r'^dnsmanager-fence v1 domain=([0-9a-f-]{36}) high=([0-9]+)\n$', open(p).read())
        return (m.group(1), int(m.group(2))) if m else 'INVALID'

    def latch(self):
        return os.path.lexists(os.path.join(self.zones, '.dnsmanager-fence.fault'))

    def write_high_raw(self, content, durable=True):
        p = os.path.join(self.zones, '.dnsmanager-fence')
        tmp = p + '.raw.tmp'
        with open(tmp, 'w') as f:
            f.write(content)
            f.flush()
            os.fsync(f.fileno())
        os.rename(tmp, p)
        if durable:
            fd = os.open(self.zones, os.O_RDONLY)
            os.fsync(fd)
            os.close(fd)

    def cli_run(self, *args, user=None):
        cmd = ['php', self.cli, f'--config={self.cfgpath}', *args]
        if user:
            cmd = ['runuser', '-u', user, '--'] + cmd
        p = sh(cmd, check_rc=False)
        try:
            data = json.loads((p.stdout or p.stderr).strip().splitlines()[-1])
        except Exception:
            data = {'raw': p.stdout + p.stderr}
        return p.returncode, data

    def init_high(self, value, domain=DOMAIN):
        rc, data = self.cli_run('init', f'--domain={domain}', f'--high={value}')
        if rc != 0:
            raise RuntimeError(f'CLI init fehlgeschlagen: {data}')

    # ---- Bestand ----
    def put_zone(self, name, serial, txt='v'):
        with open(os.path.join(self.zones, f'db.{name}'), 'w') as f:
            f.write(zone_text(name, serial, txt))
        with open(os.path.join(self.confdir, f'{name}.conf'), 'w') as f:
            f.write(self.conf_text(name))
        self.rebuild_zonesconf()

    def conf_text(self, name):
        return f'zone "{name}" {{ type master; file "{self.zones}/db.{name}"; }};\n'

    def expected_zonesconf(self):
        """zones.conf wie der Agent sie aus dem Konfigurationsverzeichnis erzeugt (glob-Reihenfolge)."""
        inc = sorted(os.path.join(self.confdir, f) for f in os.listdir(self.confdir) if f.endswith('.conf'))
        return '\n'.join(f'include "{os.path.realpath(p)}";' for p in inc) + '\n'

    def rebuild_zonesconf(self):
        inc = sorted(os.path.join(self.confdir, f) for f in os.listdir(self.confdir) if f.endswith('.conf'))
        with open(self.zonesconf, 'w') as f:
            f.write(''.join(f'include "{os.path.realpath(p)}";\n' for p in inc) or '\n')


# ------------------------------------------------------------------------------------------------------------------
# PHP-Webserver je Anfrage (optional unter strace)
# ------------------------------------------------------------------------------------------------------------------
def free_port():
    s = socket.socket()
    s.bind(('127.0.0.1', 0))
    p = s.getsockname()[1]
    s.close()
    return p


class Server:
    def __init__(self, box, strace=None, php_args=None):
        self.port = free_port()
        cmd = ['php', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', f'error_log={box.phplog}'] + (php_args or []) \
            + ['-S', f'127.0.0.1:{self.port}', '-t', box.agent]
        if strace:
            cmd = ['strace'] + (['-f'] if strace.get('follow') else []) + ['-y', '-qq', '-o', strace['out'], '-e', 'trace=' + ','.join(strace.get('trace', PERSIST_SYSCALLS))] \
                + [a for inj in ([strace['inject']] if isinstance(strace.get('inject'), str) else strace.get('inject', []))
                   for a in ('-e', inj)] \
                + [a for path in strace.get('paths', []) for a in ('-P', path)] + cmd
        # eigene Prozessgruppe: strace und PHP werden gemeinsam beendet (kein verwaister Server)
        self.p = subprocess.Popen(cmd, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
        end = time.time() + 10
        while time.time() < end:
            try:
                socket.create_connection(('127.0.0.1', self.port), timeout=0.2).close()
                return
            except OSError:
                time.sleep(0.03)
        raise RuntimeError('PHP-Webserver nicht gestartet')

    def request(self, ep, body=None, method='POST', token=TOKEN, timeout=60):
        c = http.client.HTTPConnection('127.0.0.1', self.port, timeout=timeout)
        headers = {'Content-Type': 'application/json'}
        if token is not None:
            headers['Authorization'] = f'Bearer {token}'
        data = json.dumps(body).encode() if body is not None else None
        try:
            c.request(method, f'/api/v1/{ep}', body=data, headers=headers)
            r = c.getresponse()
            raw = r.read()
            try:
                js = json.loads(raw)
            except ValueError:
                js = None
            return {'status': r.status, 'ctype': r.getheader('Content-Type'), 'raw': raw, 'json': js}
        except (OSError, http.client.HTTPException) as e:
            return {'status': None, 'error': str(e), 'json': None, 'raw': b'', 'ctype': None}
        finally:
            c.close()

    def stop(self):
        import signal
        for sig in (signal.SIGTERM, signal.SIGKILL):
            try:
                os.killpg(self.p.pid, sig)
            except ProcessLookupError:
                pass
            try:
                self.p.wait(timeout=5)
                break
            except subprocess.TimeoutExpired:
                continue
        # Gruppe vollständig beendet?
        end = time.time() + 5
        while time.time() < end:
            try:
                os.killpg(self.p.pid, 0)
                time.sleep(0.05)
            except ProcessLookupError:
                return
        raise RuntimeError('PHP-Webserver-Prozessgruppe nicht beendet')


def call(box, ep, body=None, method='POST', token=TOKEN, strace=None, php_args=None):
    s = Server(box, strace, php_args)
    try:
        return s.request(ep, body, method, token)
    finally:
        s.stop()


def fz(name, serial, txt='v', token=None, domain=DOMAIN):
    b = {'zone_id': 1, 'zone_name': name, 'zone_data': __import__('base64').b64encode(zone_text(name, serial, txt).encode()).decode()}
    if token is not None:
        b['fence_token'] = token
        b['fence_domain'] = domain
    return b


def fc(box, name, token=None, domain=DOMAIN):
    b = {'zone_name': name, 'conf_data': __import__('base64').b64encode(box.conf_text(name).encode()).decode()}
    if token is not None:
        b['fence_token'] = token
        b['fence_domain'] = domain
    return b


def fcl(valid, token=None, domain=DOMAIN, allow_empty=None):
    b = {'valid_zones': valid}
    if allow_empty is not None:
        b['allow_empty'] = allow_empty
    if token is not None:
        b['fence_token'] = token
        b['fence_domain'] = domain
    return b


def code(r):
    return (r['json'] or {}).get('code')


# ------------------------------------------------------------------------------------------------------------------
# Gruppe F – Funktion
# ------------------------------------------------------------------------------------------------------------------
def group_f(box):
    G = 'F'
    # F01 enforce ohne H ⇒ fence_uninitialized, Bestand unverändert, kein Reload (alle drei Endpunkte)
    box.reset(); box.config('enforce'); box.put_zone('a.as1.test', 1); sh('sync')
    for ep, body in [('zones/zone_sync.php', fz('a.as1.test', 2, token=5)), ('zones/conf_sync.php', fc(box, 'b.as1.test', 5)),
                     ('zones/zone_cleanup.php', fcl([], 5, allow_empty=True))]:
        t0, n0 = box.tree(), box.rndc_calls()
        r = call(box, ep, body)
        check(G, f'F01 {ep}', r['status'] == 409 and code(r) == 'fence_uninitialized' and box.tree() == t0 and box.rndc_calls() == n0
              and (r['json'] or {}).get('fence', {}).get('decision') == 'reject', f"status={r['status']} code={code(r)}")
    # F02 CLI init, Status
    rc, d = box.cli_run('init', f'--domain={DOMAIN}', '--high=10')
    check(G, 'F02 CLI init', rc == 0 and box.high() == (DOMAIN, 10) and not box.latch(), f'rc={rc} {d}')
    rc, d = box.cli_run('init', f'--domain={DOMAIN}', '--high=20')
    check(G, 'F02b CLI init nur ohne H', rc == 2 and box.high() == (DOMAIN, 10), f'rc={rc}')
    rc, d = box.cli_run('raise', '--high=10')
    check(G, 'F02c CLI raise nie gleich/niedriger', rc == 2 and box.high() == (DOMAIN, 10), f'rc={rc}')
    rc, d = box.cli_run('raise', '--high=9')
    check(G, 'F02d CLI raise nie senken', rc == 2 and box.high() == (DOMAIN, 10), f'rc={rc}')
    rc, d = box.cli_run('status', user='nobody')
    check(G, 'F02e CLI nur als Eigentümer', rc == 2, f'rc={rc}')
    # F03 Token-Fehler je Endpunkt
    cases = [('fehlend', None, DOMAIN, 400, 'fence_token_missing'), ('null', 0, DOMAIN, 400, 'fence_token_invalid'),
             ('negativ', -3, DOMAIN, 400, 'fence_token_invalid'), ('fuehrende_null', '011', DOMAIN, 400, 'fence_token_invalid'),
             ('text', 'abc', DOMAIN, 400, 'fence_token_invalid'), ('float', 11.5, DOMAIN, 400, 'fence_token_invalid'),
             ('zu_gross', '99999999999999999999', DOMAIN, 400, 'fence_token_invalid'),
             ('domain_ungueltig', 11, 'ABC', 400, 'fence_token_invalid'), ('domain_fremd', 11, OTHER, 409, 'fence_domain_mismatch'),
             ('stale', 9, DOMAIN, 409, 'stale_fence')]
    for name, tok, dom, st, cd in cases:
        for ep, mk in [('zones/zone_sync.php', lambda t, d: fz('a.as1.test', 2, 'x', t, d)),
                       ('zones/conf_sync.php', lambda t, d: fc(box, 'c.as1.test', t, d)),
                       ('zones/zone_cleanup.php', lambda t, d: fcl([], t, d, True))]:
            body = mk(tok, dom)
            if tok is None:
                body['fence_domain'] = DOMAIN
            t0, n0 = box.tree(), box.rndc_calls()
            r = call(box, ep, body)
            check(G, f'F03 {name} {ep}', r['status'] == st and code(r) == cd and box.tree() == t0 and box.rndc_calls() == n0
                  and box.high() == (DOMAIN, 10), f"status={r['status']} code={code(r)}")
    # F04 t == H: Annahme ohne Schreiben von H; t > H: H := t
    t0 = box.tree()
    r = call(box, 'zones/zone_sync.php', fz('a.as1.test', 2, 'gleich', 10))
    check(G, 'F04 t==H angenommen', r['status'] == 200 and box.high() == (DOMAIN, 10) and r['json']['fence']['high_after'] == 10
          and box.tree()['zones/.dnsmanager-fence'] == t0['zones/.dnsmanager-fence'], f"status={r['status']}")
    r = call(box, 'zones/conf_sync.php', fc(box, 'c.as1.test', 12))
    check(G, 'F04b t>H angenommen, H fortgeschrieben', r['status'] == 200 and box.high() == (DOMAIN, 12) and not box.latch()
          and r['json']['fence'] == {'mode': 'enforce', 'decision': 'accept', 'code': None, 'token': 12, 'high_before': 10, 'high_after': 12},
          f"{r['json']}")
    r = call(box, 'zones/zone_cleanup.php', fcl(['a.as1.test', 'c.as1.test'], '12'))
    check(G, 'F04c Token als Zeichenkette', r['status'] == 200 and box.high() == (DOMAIN, 12), f"status={r['status']}")
    r = call(box, 'zones/zone_sync.php', fz('a.as1.test', 3, 'x', 11))
    check(G, 'F04d nach Erhöhung älteres Token abgelehnt', r['status'] == 409 and code(r) == 'stale_fence', f"status={r['status']}")
    # F05 Fehlermarke ⇒ fence_fault (fail-closed), Aufhebung nur per CLI mit passendem H
    with open(os.path.join(box.zones, '.dnsmanager-fence.fault'), 'w') as f:
        f.write('test\n')
    t0 = box.tree()
    for ep, body in [('zones/zone_sync.php', fz('a.as1.test', 4, 'x', 13)), ('zones/conf_sync.php', fc(box, 'd.as1.test', 13)),
                     ('zones/zone_cleanup.php', fcl([], 13, allow_empty=True))]:
        r = call(box, ep, body)
        check(G, f'F05 Fehlermarke {ep}', r['status'] == 503 and code(r) == 'fence_fault' and box.tree() == t0 and box.high() == (DOMAIN, 12), f"status={r['status']}")
    rc, d = box.cli_run('clear-fault', '--expect-high=11')
    check(G, 'F05b clear-fault mit falschem H abgelehnt', rc == 2 and box.latch(), f'rc={rc}')
    rc, d = box.cli_run('clear-fault', '--expect-high=12')
    check(G, 'F05c clear-fault', rc == 0 and not box.latch() and box.high() == (DOMAIN, 12), f'rc={rc}')
    rc, d = box.cli_run('raise', '--high=12')
    check(G, 'F05d raise gleich abgelehnt', rc == 2, f'rc={rc}')
    # F06 H ungültig / fremde Domäne / Symlink / Verzeichnis
    for name, content in [('format', 'kaputt\n'), ('leer', ''), ('ohne_lf', f'dnsmanager-fence v1 domain={DOMAIN} high=12'),
                          ('fuehrende_null', f'dnsmanager-fence v1 domain={DOMAIN} high=012\n')]:
        box.write_high_raw(content)
        r = call(box, 'zones/zone_sync.php', fz('a.as1.test', 4, 'x', 13))
        check(G, f'F06 H {name}', r['status'] == 503 and code(r) == 'fence_invalid', f"status={r['status']} code={code(r)}")
    box.write_high_raw(f'dnsmanager-fence v1 domain={OTHER} high=12\n')
    r = call(box, 'zones/zone_sync.php', fz('a.as1.test', 4, 'x', 13))
    check(G, 'F06b H fremde Domäne', r['status'] == 409 and code(r) == 'fence_domain_mismatch', f"status={r['status']}")
    hp = os.path.join(box.zones, '.dnsmanager-fence')
    os.unlink(hp)
    with open(os.path.join(box.d, 'h_echt'), 'w') as f:
        f.write(f'dnsmanager-fence v1 domain={DOMAIN} high=12\n')
    os.symlink(os.path.join(box.d, 'h_echt'), hp)
    r = call(box, 'zones/zone_sync.php', fz('a.as1.test', 4, 'x', 13))
    check(G, 'F06c H als Symlink', r['status'] == 503 and code(r) == 'fence_invalid', f"status={r['status']}")
    os.unlink(hp)
    os.mkdir(hp)
    r = call(box, 'zones/zone_sync.php', fz('a.as1.test', 4, 'x', 13))
    check(G, 'F06d H als Verzeichnis', r['status'] == 503 and code(r) == 'fence_invalid', f"status={r['status']}")
    os.rmdir(hp)
    box.write_high_raw(f'dnsmanager-fence v1 domain={DOMAIN} high=12\n')
    # F07 Fehlkonfiguration
    box.config('enforce', domain=None)
    r = call(box, 'zones/zone_sync.php', fz('a.as1.test', 4, 'x', 13))
    check(G, 'F07 Domäne nicht konfiguriert', r['status'] == 503 and code(r) == 'fence_misconfigured', f"status={r['status']}")
    box.config('enforce', domain='KEINE-UUID')
    r = call(box, 'zones/zone_sync.php', fz('a.as1.test', 4, 'x', 13))
    check(G, 'F07b Domäne ungültig', r['status'] == 503 and code(r) == 'fence_misconfigured', f"status={r['status']}")
    box.config('enforced')
    r = call(box, 'zones/zone_sync.php', fz('a.as1.test', 4, 'x', 13))
    check(G, 'F07c unbekannter Modus fail-closed', r['status'] == 503 and code(r) == 'fence_misconfigured', f"status={r['status']}")
    box.config('enforce', domain=OTHER)
    r = call(box, 'zones/zone_sync.php', fz('a.as1.test', 4, 'x', 13, OTHER))
    check(G, 'F07d konfigurierte Domäne ≠ gespeicherte', r['status'] == 409 and code(r) == 'fence_domain_mismatch', f"status={r['status']}")
    # F08 observe: nie ablehnen, Bericht would_reject, H fortschreiben
    box.config('observe')
    for name, body, exp_code, exp_high in [
            ('ohne_token', fz('a.as1.test', 5, 'o1'), 'fence_token_missing', 12),
            ('stale', fz('a.as1.test', 6, 'o2', 3), 'stale_fence', 12),
            ('fremd', fz('a.as1.test', 7, 'o3', 13, OTHER), 'fence_domain_mismatch', 12),
            ('hoeher', fz('a.as1.test', 8, 'o4', 15), None, 15)]:
        n0 = box.rndc_calls()
        r = call(box, 'zones/zone_sync.php', body)
        fe = (r['json'] or {}).get('fence', {})
        check(G, f'F08 observe {name}', r['status'] == 200 and fe.get('code') == exp_code
              and fe.get('decision') == ('would_reject' if exp_code else 'accept') and box.high() == (DOMAIN, exp_high)
              and box.rndc_calls() == n0 + 1, f"status={r['status']} fence={fe}")
    with open(os.path.join(box.zones, '.dnsmanager-fence.fault'), 'w') as f:
        f.write('test\n')
    r = call(box, 'zones/conf_sync.php', fc(box, 'e.as1.test', 20))
    fe = (r['json'] or {}).get('fence', {})
    check(G, 'F08b observe mit Fehlermarke: abgelehnt (E97), H unverändert', r['status'] == 503 and code(r) == 'fence_fault'
          and fe.get('decision') == 'reject' and box.high() == (DOMAIN, 15)
          and not os.path.exists(os.path.join(box.confdir, 'e.as1.test.conf')), f"status={r['status']} fence={fe}")
    os.unlink(os.path.join(box.zones, '.dnsmanager-fence.fault'))
    # F09 system/status je Modus und Zustand
    box.config('off')
    r = call(box, 'system/status.php', method='GET')
    check(G, 'F09 status off ohne Zusatzfelder', 'fencing' not in (r['json'] or {}) and 'capabilities' not in (r['json'] or {}), '')
    for mode in ['observe', 'enforce']:
        box.config(mode)
        r = call(box, 'system/status.php', method='GET')
        js = r['json'] or {}
        # AS2a: capabilities wird um serial_rule/state_check ergänzt (additiv); die AS1-Angaben bleiben unverändert
        caps = js.get('capabilities') or {}
        check(G, f'F09 status {mode}', {k: caps.get(k) for k in ('fencing', 'durable_writes')} == {'fencing': 1, 'durable_writes': 1}
              and js.get('fencing') == {'mode': mode, 'domain': DOMAIN, 'state': 'ok', 'high': 15, 'fault': False}, f"{js.get('fencing')}")
    with open(os.path.join(box.zones, '.dnsmanager-fence.fault'), 'w') as f:
        f.write('x\n')
    r = call(box, 'system/status.php', method='GET')
    check(G, 'F09b status fault', (r['json'] or {}).get('fencing', {}).get('state') == 'fault', '')
    os.unlink(os.path.join(box.zones, '.dnsmanager-fence.fault'))
    box.config('enforce', domain=OTHER)
    r = call(box, 'system/status.php', method='GET')
    check(G, 'F09c status domain_mismatch', (r['json'] or {}).get('fencing', {}).get('state') == 'domain_mismatch', '')
    box.config('enforce')
    os.unlink(os.path.join(box.zones, '.dnsmanager-fence'))
    r = call(box, 'system/status.php', method='GET')
    check(G, 'F09d status uninitialized', (r['json'] or {}).get('fencing', {}).get('state') == 'uninitialized', '')
    box.config('foo')
    r = call(box, 'system/status.php', method='GET')
    check(G, 'F09e status misconfigured', (r['json'] or {}).get('fencing', {}).get('state') == 'misconfigured', '')
    # F09f (E118): fehlender fencing_mode ⇒ fail-closed in system/status und allen schreibenden Endpunkten, ohne
    # Änderung und ohne Reload (kein stiller Rückfall auf off)
    box.config(None)
    t0, n0 = box.tree(), box.rndc_calls()
    for ep, body, method in [('system/status.php', None, 'GET'), ('zones/zone_sync.php', fz('a.as1.test', 99), 'POST'),
                             ('zones/conf_sync.php', fc(box, 'z.as1.test'), 'POST'),
                             ('zones/zone_cleanup.php', fcl([], allow_empty=True), 'POST')]:
        r = call(box, ep, body, method)
        check(G, f'F09f fehlender fencing_mode {ep}', r['status'] == 503 and code(r) == 'fence_misconfigured'
              and box.tree() == t0 and box.rndc_calls() == n0, f"status={r['status']} code={code(r)}")
    # F10 Prüfung erst nach dem flock: ältere Anfrage wartet auf den Lock, während ein neuerer Stand H erhöht
    box.reset(); box.config('enforce'); box.put_zone('a.as1.test', 1); sh('sync'); box.init_high(4)
    lockf = open(os.path.join(box.zones, '.dnsmanager-agent.lock'), 'a+')
    fcntl.flock(lockf, fcntl.LOCK_EX)
    srv = Server(box)
    res = {}
    th = threading.Thread(target=lambda: res.update(srv.request('zones/zone_sync.php', fz('a.as1.test', 2, 'alt', 5))))
    th.start()
    time.sleep(1.5)
    box.write_high_raw(f'dnsmanager-fence v1 domain={DOMAIN} high=6\n')
    fcntl.flock(lockf, fcntl.LOCK_UN)
    lockf.close()
    th.join(30)
    srv.stop()
    check(G, 'F10 Prüfung nach flock (verspätete Anfrage)', res.get('status') == 409 and code(res) == 'stale_fence'
          and open(os.path.join(box.zones, 'db.a.as1.test')).read() == zone_text('a.as1.test', 1), f"status={res.get('status')} code={code(res)}")
    # F11 CLI wartet auf den Lock (kein Schreiben ohne flock)
    lockf = open(os.path.join(box.zones, '.dnsmanager-agent.lock'), 'a+')
    fcntl.flock(lockf, fcntl.LOCK_EX)
    p = subprocess.Popen(['php', box.cli, f'--config={box.cfgpath}', 'raise', '--high=7'], stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    time.sleep(1.0)
    waited = p.poll() is None and box.high() == (DOMAIN, 6)
    fcntl.flock(lockf, fcntl.LOCK_UN)
    lockf.close()
    p.wait(40)
    check(G, 'F11 CLI unter dem Agent-flock', waited and p.returncode == 0 and box.high() == (DOMAIN, 7), f'rc={p.returncode}')
    # F12 Cleanup unter enforce: entfernt nur mit gültigem Token
    box.put_zone('b.as1.test', 1); sh('sync')
    r = call(box, 'zones/zone_cleanup.php', fcl(['a.as1.test'], 6))
    check(G, 'F12 Cleanup mit veraltetem Token entfernt nichts', r['status'] == 409 and os.path.exists(os.path.join(box.confdir, 'b.as1.test.conf')), '')
    r = call(box, 'zones/zone_cleanup.php', fcl(['a.as1.test'], 8))
    check(G, 'F12b Cleanup mit gültigem Token', r['status'] == 200 and not os.path.exists(os.path.join(box.confdir, 'b.as1.test.conf'))
          and box.high() == (DOMAIN, 8), f"{r['json']}")
    # F13 (E97): Eine Fehlermarke sperrt in JEDEM Modus alle drei schreibenden Endpunkte – ohne Änderung, ohne Reload
    latchp = os.path.join(box.zones, '.dnsmanager-fence.fault')
    for mode in ['off', 'observe', 'enforce']:
        box.reset(); box.config('enforce'); box.put_zone('a.as1.test', 1); box.put_zone('b.as1.test', 1); sh('sync')
        box.init_high(10)
        box.config(mode)
        with open(latchp, 'w') as f:
            f.write('test\n')
        for ep, body in [('zones/zone_sync.php', fz('a.as1.test', 2, 'x', 11)), ('zones/conf_sync.php', fc(box, 'c.as1.test', 11)),
                         ('zones/zone_cleanup.php', fcl(['a.as1.test'], 11))]:
            t0, n0 = box.tree(), box.rndc_calls()
            r = call(box, ep, body)
            check(G, f'F13 Fehlermarke {mode} {ep}', r['status'] == 503 and code(r) == 'fence_fault' and box.tree() == t0
                  and box.rndc_calls() == n0 and box.high() == (DOMAIN, 10), f"status={r['status']} code={code(r)}")
        r = call(box, 'system/status.php', method='GET')
        fs = (r['json'] or {}).get('fencing') or {}
        check(G, f'F13b status {mode} meldet Fehlermarke', fs.get('state') == 'fault' and fs.get('fault') is True and fs.get('mode') == mode, f'{fs}')
        rc, d = box.cli_run('clear-fault', '--expect-high=10')
        r = call(box, 'zones/zone_sync.php', fz('a.as1.test', 2, 'x', 11))
        check(G, f'F13c {mode} nach clear-fault wieder schreibbar', rc == 0 and r['status'] == 200 and not box.latch(), f"rc={rc} status={r['status']}")
    # F15 (E97): Ein ungültiger bzw. nicht lesbarer Höchststand ist ein Integritätsfehler – auch observe bricht ab
    for ep, mk in [('zones/zone_sync.php', lambda: fz('a.as1.test', 2, 'x', 12)), ('zones/conf_sync.php', lambda: fc(box, 'c.as1.test', 12)),
                   ('zones/zone_cleanup.php', lambda: fcl(['a.as1.test'], 12))]:
        for label, content in [('ungültig', 'kaputt\n'), ('leer', '')]:
            box.reset(); box.config('observe'); box.put_zone('a.as1.test', 1); box.put_zone('b.as1.test', 1)
            box.write_high_raw(content); sh('sync')
            t0, n0 = box.tree(), box.rndc_calls()
            r = call(box, ep, mk())
            check(G, f'F15 observe H {label} bricht ab {ep}', r['status'] == 503 and code(r) == 'fence_invalid' and box.tree() == t0
                  and box.rndc_calls() == n0, f"status={r['status']} code={code(r)}")
    # F14 (E97): Scheitert das dauerhafte Fortschreiben von H (Verzeichnis unveränderlich), bricht auch observe ab
    for ep, mk in [('zones/conf_sync.php', lambda: fc(box, 'c.as1.test', 12)), ('zones/zone_cleanup.php', lambda: fcl(['a.as1.test'], 12))]:
        box.reset(); box.config('enforce'); box.put_zone('a.as1.test', 1); box.put_zone('b.as1.test', 1); sh('sync')
        box.init_high(10)
        box.config('observe')
        t0, n0 = box.tree(), box.rndc_calls()
        sh(['chattr', '+i', box.zones])
        try:
            r = call(box, ep, mk())
        finally:
            sh(['chattr', '-i', box.zones])
        fe = (r['json'] or {}).get('fence', {})
        check(G, f'F14 observe Persistenzfehler bricht ab {ep}', r['status'] == 503 and code(r) == 'fence_persist_failed'
              and fe.get('decision') == 'reject' and box.tree() == t0 and box.rndc_calls() == n0 and box.high() == (DOMAIN, 10),
              f"status={r['status']} fence={fe}")


# ------------------------------------------------------------------------------------------------------------------
# Szenarien für S/I/C: Ausgangsbestand dauerhaft, dann eine Anfrage mit t > H (enforce)
# ------------------------------------------------------------------------------------------------------------------
def scenarios(box, mode='enforce'):
    def base():
        box.reset(); box.config('enforce'); box.put_zone('a.as1.test', 1, 'alt'); box.put_zone('b.as1.test', 1, 'alt')
        sh('sync'); box.init_high(10); box.config(mode); sh('sync')
    all_ = {
        'zone_sync': (base, 'zones/zone_sync.php', lambda: fz('a.as1.test', 2, 'neu', 11)),
        'conf_sync': (base, 'zones/conf_sync.php', lambda: fc(box, 'c.as1.test', 11)),
        'zone_cleanup': (base, 'zones/zone_cleanup.php', lambda: fcl(['a.as1.test'], 11)),
    }
    return {k: v for k, v in all_.items() if SCENARIOS is None or k in SCENARIOS}


def expected_new(box, name):
    """Inhalte des vollständig übernommenen Zustands je Szenario."""
    z = box.zones
    if name == 'zone_sync':
        return {'zones/db.a.as1.test': hashlib.sha256(zone_text('a.as1.test', 2, 'neu').encode()).hexdigest()}
    if name == 'conf_sync':
        return {'zones/conf/c.as1.test.conf': hashlib.sha256(box.conf_text('c.as1.test').encode()).hexdigest()}
    return {'zones/conf/b.as1.test.conf': None, 'zones/db.b.as1.test': None}


def state_kind(box, name, t_old, t_now):
    """old | new | mixed – bezogen auf die von der Anfrage betroffenen Dateien."""
    exp = expected_new(box, name)
    rel = [k for k in exp]
    cur = {k: t_now.get(k) for k in rel}
    old = {k: t_old.get(k) for k in rel}
    if cur == old:
        return 'old'
    if cur == exp:
        return 'new'
    return 'mixed'


def other_files_ok(box, name, t_old, t_now, kind):
    """Nicht betroffene Dateien: unverändert; zones.conf: alt oder neu passend; keine fremden Dateien außer Fencing/Temp."""
    ignore = re.compile(r'(\.dnsmanager-fence(\.fault)?$|\.dnsmanager-fence\.[0-9a-f]+\.tmp$|\.tmp$|\.dnsmanager-agent\.lock$)')
    for k in set(t_old) | set(t_now):
        if ignore.search(k) or k in expected_new(box, name) or k == 'zones/zones.conf':
            continue
        if t_old.get(k) != t_now.get(k):
            return False, k
    return True, None


def trace_lines(path, bind):
    out = []
    with open(path) as f:
        for ln in f:
            m = re.match(r'^(?:(\d+)\s+)?(\w+)\((.*)$', ln)
            if not m:
                continue
            out.append({'pid': m.group(1), 'name': m.group(2), 'args': m.group(3).rstrip(), 'line': ln.rstrip(),
                        'rel': bind in m.group(3)})
    return out


# ------------------------------------------------------------------------------------------------------------------
# Gruppe S – strace-Reihenfolge
# ------------------------------------------------------------------------------------------------------------------
def short(box, l):
    s = l['line'].replace(box.bind, '<B>')
    return re.sub(r'^\d+\s+', '', s)


def group_s(box):
    G = 'S'
    for name, (base, ep, mk) in scenarios(box).items():
        base()
        tr = os.path.join(OUT, f'strace_{name}.txt')
        r = call(box, ep, mk(), strace={'out': tr, 'trace': PERSIST_SYSCALLS + ['execve'], 'follow': True})
        lines = [l for l in trace_lines(tr, box.bind) if l['rel'] or l['name'] == 'execve' and 'rndc' in l['args']]
        with open(os.path.join(OUT, f'strace_{name}_relevant.txt'), 'w') as f:
            f.write('\n'.join(short(box, l) for l in lines) + '\n')
        seq = [short(box, l) for l in lines]

        def idx(pat, start=0):
            for i in range(start, len(seq)):
                if re.search(pat, seq[i]):
                    return i
            return -1
        # AS2a (E117): Sperre in observe/enforce nicht blockierend mit Frist (LOCK_EX|LOCK_NB)
        steps = [r'flock\(\d+<<B>/zones/\.dnsmanager-agent\.lock>, LOCK_EX(?:\|LOCK_NB)?\)',
                 r'openat\(.*\.dnsmanager-fence\.fault", O_WRONLY\|O_CREAT\|O_EXCL',
                 r'write\(\d+<<B>/zones/\.dnsmanager-fence\.fault>',
                 r'fsync\(\d+<<B>/zones/\.dnsmanager-fence\.fault>\)',
                 r'openat\(AT_FDCWD[^,]*, "<B>/zones", O_RDONLY',
                 r'fsync\(\d+<<B>/zones>\)',
                 r'openat\(.*\.dnsmanager-fence\.[0-9a-f]+\.tmp", O_WRONLY\|O_CREAT\|O_EXCL',
                 r'write\(\d+<<B>/zones/\.dnsmanager-fence\.[0-9a-f]+\.tmp>',
                 r'fsync\(\d+<<B>/zones/\.dnsmanager-fence\.[0-9a-f]+\.tmp>\)',
                 r'rename\(".*\.dnsmanager-fence\.[0-9a-f]+\.tmp", "<B>/zones/\.dnsmanager-fence"\)',
                 r'fsync\(\d+<<B>/zones>\)',
                 r'unlink\("<B>/zones/\.dnsmanager-fence\.fault"\)',
                 r'fsync\(\d+<<B>/zones>\)']
        change = {'zone_sync': [r'rename\(".*/\.db\.a\.as1\.test\.[0-9a-f]+\.tmp", "<B>/zones/db\.a\.as1\.test"\)', r'fsync\(\d+<<B>/zones>\)'],
                  'conf_sync': [r'fsync\(\d+<<B>/zones/conf/c\.as1\.test\.conf\.[0-9a-f]+\.tmp>\)', r'rename\(".*c\.as1\.test\.conf\.[0-9a-f]+\.tmp", "<B>/zones/conf/c\.as1\.test\.conf"\)',
                                r'fsync\(\d+<<B>/zones/zones\.conf\.[0-9a-f]+\.tmp>\)', r'rename\(".*zones\.conf\.[0-9a-f]+\.tmp", "<B>/zones/zones\.conf"\)',
                                r'fsync\(\d+<<B>/zones/conf>\)', r'fsync\(\d+<<B>/zones>\)'],
                  'zone_cleanup': [r'fsync\(\d+<<B>/zones/zones\.conf\.[0-9a-f]+\.tmp>\)', r'rename\(".*zones\.conf\.[0-9a-f]+\.tmp", "<B>/zones/zones\.conf"\)']
                                  # Review E160 (observe/enforce): Verzeichnis der zones.conf dauerhaft, BEVOR das Journal festgeschrieben wird
                                  + ([r'fsync\(\d+<<B>/zones>\)', r'openat\(.*/\.dnsmanager-recovery/journal\.[0-9a-f]{16}\.tmp"']
                                     if E160_S else [])
                                  + [r'unlink\("<B>/zones/db\.b\.as1\.test"\)', r'unlink\("<B>/zones/conf/b\.as1\.test\.conf"\)',
                                   r'fsync\(\d+<<B>/zones/conf>\)', r'fsync\(\d+<<B>/zones>\)']}[name]
        pos, ok, missing = 0, True, None
        for pat in steps + change + [r'execve\(.*rndc']:
            i = idx(pat, pos)
            if i < 0:
                ok, missing = False, pat
                break
            pos = i + 1
        # Keine Änderung vor dem Fencing: vor der Entfernung der Marke kein rename/unlink außerhalb der Fencing-Dateien
        latch_rm = idx(r'unlink\("<B>/zones/\.dnsmanager-fence\.fault"\)')
        early = [s for s in seq[:latch_rm] if re.search(r'^(rename|unlink)\(', s) and '.dnsmanager-fence' not in s
                 and not re.search(r'\.db\.a\.as1\.test\.[0-9a-f]+\.tmp"\)$', s)]
        check(G, f'S01 {name} Syscall-Reihenfolge', ok and not early and r['status'] == 200,
              f"fehlend={missing} frueh={early[:2]} status={r['status']} (Mitschnitt strace_{name}_relevant.txt)")


# ------------------------------------------------------------------------------------------------------------------
# Gruppe I – Fehlerinjektion je Schritt
# ------------------------------------------------------------------------------------------------------------------
def persist_points(box, name, base, ep, mk):
    base()
    tr = os.path.join(OUT, f'baseline_{name}.txt')
    call(box, ep, mk(), strace={'out': tr})
    lines = trace_lines(tr, box.bind)
    counts, pts = {}, []
    for l in lines:
        counts[l['name']] = counts.get(l['name'], 0) + 1
        if l['rel'] and l['name'] in PERSIST_SYSCALLS:
            pts.append({'name': l['name'], 'when': counts[l['name']], 'line': short(box, l)})
    return pts


def step_key(line):
    """Syscall-Name und erstes Argument; Dateideskriptor-Nummern und Zufallsteile normalisiert."""
    m = re.match(r'^(?:\d+\s+)?(\w+)\((.*)$', line)
    if not m:
        return None
    rest = m.group(2).replace(' <unfinished ...>', '')
    args = re.split(r'\) = ', rest, maxsplit=1)[0].rstrip(')').split(', ')
    # openat: Pfad und Flags (das erste Argument ist nur AT_FDCWD<Arbeitsverzeichnis>)
    parts = args[1:3] if m.group(1) == 'openat' else args[:1]
    key = ', '.join(parts)
    key = re.sub(r'(^|, )\d+<', r'\1<', key)
    key = re.sub(r'\.[0-9a-f]{16}\.tmp', '.X.tmp', key)
    key = re.sub(r'(^|/)[0-9a-f]{32}\.', r'\1OP.', key)   # E160: Vorgangskennung in Namen des Wiederherstellungsbereichs
    return m.group(1) + '(' + key


def area_path(box):
    return os.path.join(box.zones, AREA)


def recover(box, strace=None):
    """E163: Wiederherstellung des Agent-Baums der Box (Testhilfe e160_recover_cli.php, unter der Agent-Sperre)."""
    cmd = ['php', os.path.join(box.src, 'tests', 'agent', 'e160_recover_cli.php'), box.agent, box.cfgpath]
    if strace:
        cmd = ['strace', '-y', '-qq', '-o', strace['out'], '-e', 'trace=' + ','.join(PERSIST_SYSCALLS)] \
            + (['-e', strace['inject']] if strace.get('inject') else []) + cmd
    p = sh(cmd, check_rc=False)
    try:
        return json.loads(p.stdout.strip().splitlines()[-1])
    except Exception:  # noqa: BLE001
        return {'state': 'abgebrochen', 'rc': p.returncode}


def settle(box, problems, flagged=None):
    """E160/E163: Liegt ein Wiederherstellungsbereich vor, wird er wie beim nächsten Aufruf eines schreibenden Endpunkts
    wiederhergestellt; danach muss er verschwunden und eine zweite Wiederherstellung wirkungslos sein. Mit Journal (also
    nach einer Änderung) muss die Antwort die Änderung gekennzeichnet haben (flagged)."""
    if not os.path.lexists(area_path(box)):
        return
    journal = os.path.exists(os.path.join(area_path(box), 'journal'))
    if flagged is not None and journal and not flagged:
        problems.append('Wiederherstellungsjournal ohne gekennzeichnete Antwort')
    r1, r2 = recover(box), recover(box)
    if r1.get('state') not in ('recovered', 'clean') or r2.get('state') != 'clean' or os.path.lexists(area_path(box)):
        problems.append(f'Wiederherstellung {r1} {r2}')


def verify_after(box, name, t_old, r, label, G, post_crash=False, mode='enforce'):
    js0 = r.get('json') or {}
    pre_problems = []
    flagged0 = (js0.get('rollback') == 'failed' or (name == 'zone_cleanup' and 'rndc' in js0)
                or js0.get('effect') in ('applied', 'partial', 'unknown'))
    settle(box, pre_problems, None if post_crash else flagged0)
    t_now = box.tree()
    kind = state_kind(box, name, t_old, t_now)
    h = box.high()
    latch = box.latch()
    ok_other, bad = other_files_ok(box, name, t_old, t_now, kind)
    js = r.get('json') or {}
    status = r.get('status')
    problems = []
    new_h = (DOMAIN, 10) if mode == 'off' else (DOMAIN, 11)   # off: H wird weder gelesen noch geschrieben
    if mode == 'off':
        if h != (DOMAIN, 10):
            problems.append(f'H={h} (off darf H nicht ändern)')
        if latch:
            problems.append('Fehlermarke in off entstanden')
    else:
        if h not in [(DOMAIN, 10), (DOMAIN, 11)]:
            problems.append(f'H={h}')
        if kind == 'new' and h != (DOMAIN, 11):
            problems.append('Änderung ohne dauerhaftes Token')
    # E160: In observe/enforce führt die Wiederherstellung jeden Cleanup-Zwischenzustand auf alt oder neu zurück; nur im
    # Modus off bleibt der bisherige Zwischenzustand (db entfernt, .conf als Merker) zulässig
    if kind == 'mixed' and not (name == 'zone_cleanup' and h == new_h and mode == 'off'):
        problems.append('Mischzustand')
    problems += pre_problems
    if not ok_other:
        problems.append(f'fremde Datei verändert: {bad}')
    zc = t_now.get('zones/zones.conf')
    if not post_crash:
        if status == 200:
            if not (kind == 'new' and h == new_h and not latch):
                problems.append('200 ohne vollständigen Zustand')
            if open(box.zonesconf).read() != box.expected_zonesconf():
                problems.append('zones.conf bindet nicht genau die vorhandenen .conf-Dateien ein')
        else:
            # AS2a (E104): in observe/enforce kennzeichnet effect (applied/partial/unknown) eine eingetretene bzw. nicht
            # ausschließbare Änderung; rollback = failed nur noch bei tatsächlich versuchtem Rollback
            flagged = (js.get('rollback') == 'failed' or (name == 'zone_cleanup' and 'rndc' in js)
                       or js.get('effect') in ('applied', 'partial', 'unknown'))
            if kind != 'old' and not flagged:
                problems.append(f'Fehler {status} mit Änderung ohne Kennzeichnung')
            if kind == 'old' and box.rndc_calls() > 0 and not flagged:
                problems.append('Reload trotz Fehler ohne Änderung')
            if not flagged and kind == 'old' and t_now.get('zones/zones.conf') != t_old.get('zones/zones.conf'):
                problems.append('zones.conf verändert ohne Kennzeichnung')
            # Ausnahme: Erst der Verzeichnis-fsync nach dem Entfernen der Marke ist gescheitert – H ist dann bereits
            # dauerhaft (high_dir_sync erfolgreich); die Marke kann nach einem Absturz nur wieder erscheinen.
            step = (js.get('fence') or {}).get('step')
            if mode != 'off' and js.get('code') == 'fence_persist_failed' and not latch and h == (DOMAIN, 11) and step != 'latch_unlink_dir_sync':
                problems.append('H erhöht, aber keine Fehlermarke')
    if zc is not None and post_crash:
        # zones.conf muss vollständig und gültig sein
        if sh(['named-checkconf', os.path.join(box.bind, 'named.conf')], check_rc=False).returncode != 0:
            problems.append('zones.conf ungültig')
    return problems, kind, h, latch


def group_i(box):
    G = 'I'
    for mode, name, (base, ep, mk) in [(m, n, v) for m in MODES for n, v in scenarios(box, m).items()]:
        pts = persist_points(box, name, base, ep, mk)
        log(f'I {mode} {name}: {len(pts)} Schritte')
        for p in pts:
            err = INJECT_ERR[p['name']]
            # Socket-Reads des HTTP-Servers (TCP-Segmentierung) können die Ordnungszahl von read verschieben: bei einem
            # Fehltreffer bis zu zweimal wiederholen; gewertet wird nur ein nachgewiesener Treffer am erwarteten Schritt.
            for attempt in range(3):
                base()
                t_old = box.tree()
                tr = os.path.join(OUT, 'inj.txt')
                r = call(box, ep, mk(), strace={'out': tr, 'inject': f"inject={p['name']}:error={err}:when={p['when']}"})
                inj = [l.replace(box.bind, '<B>') for l in open(tr) if '(INJECTED)' in l]
                # Treffer am erwarteten Schritt: gleicher Syscall und Pfad UND gleiche Ordnungszahl unter allen Aufrufen
                same_name = [l for l in trace_lines(tr, box.bind) if l['name'] == p['name']]
                ordinal = next((i + 1 for i, l in enumerate(same_name) if '(INJECTED)' in l['line']), None)
                same_path = len(inj) == 1 and step_key(inj[0]) == step_key(p['line']) and ordinal == p['when']
                if same_path:
                    break
                log(f"I {name} {p['name']}#{p['when']}: Fehltreffer (Versuch {attempt + 1}), wiederhole")
            problems, kind, h, latch = verify_after(box, name, t_old, r, p['line'], G, mode=mode)
            # Nach einem Fehler mit Fehlermarke muss die nächste Anfrage fail-closed sein (in jedem Modus, E97)
            if latch:
                r2 = call(box, ep, mk())
                if not (r2['status'] == 503 and code(r2) == 'fence_fault'):
                    problems.append('nach Fehlermarke nicht fail-closed')
            check(G, f"I {mode} {name} {p['name']}#{p['when']} {err}", same_path and not problems,
                  f"{p['line'][:110]} ⇒ status={r.get('status')} code={code(r)} zustand={kind} H={h} marke={latch} {problems}"
                  + ('' if same_path else ' INJEKTION NICHT AM ERWARTETEN SCHRITT'))


# ------------------------------------------------------------------------------------------------------------------
# Gruppe C – Absturz vor jedem Schritt + Stromausfall
# ------------------------------------------------------------------------------------------------------------------
def group_c(box, flakey):
    G = 'C'
    for mode, name, (base, ep, mk) in [(m, n, v) for m in MODES for n, v in scenarios(box, m).items()]:
        pts = persist_points(box, name, base, ep, mk)
        for p in pts + [None]:
            # Pipe- und Socket-Reads können die Ordnungszahl von read verschieben: bei einem Fehltreffer (zuletzt begonnener
            # Syscall ≠ erwarteter Schritt) bis zu zweimal wiederholen; gewertet wird nur ein Treffer am erwarteten Schritt.
            for attempt in range(3):
                base()
                t_old = box.tree()
                if p is None:
                    r = call(box, ep, mk())
                    label = 'nach Abschluss (Antwort 200)'
                    break
                tr = os.path.join(OUT, 'crash.txt')
                r = call(box, ep, mk(), strace={'out': tr, 'inject': f"inject={p['name']}:signal=SIGKILL:when={p['when']}"})
                label = f"SIGKILL vor {p['name']}#{p['when']} {p['line'][:90]}"
                tl = trace_lines(tr, box.bind)
                last = tl[-1] if tl else None
                hit = last is not None and last['name'] == p['name'] \
                    and sum(1 for l in tl if l['name'] == last['name']) == p['when'] \
                    and step_key(last['line'].replace(box.bind, '<B>')) == step_key(p['line'])
                if hit:
                    break
                log(f"C {mode} {name} {p['name']}#{p['when']}: Fehltreffer (Versuch {attempt + 1}), wiederhole")
            flakey.power_loss()
            problems, kind, h, latch = verify_after(box, name, t_old, {'status': None}, label, G, post_crash=True, mode=mode)
            new_h = (DOMAIN, 10) if mode == 'off' else (DOMAIN, 11)
            if p is None:
                if not (r['status'] == 200 and kind == 'new' and h == new_h and not latch):
                    problems.append(f"bestätigte Änderung nicht dauerhaft (status={r['status']} zustand={kind} H={h} marke={latch})")
                if open(box.zonesconf).read() != box.expected_zonesconf():
                    problems.append('bestätigte zones.conf nicht dauerhaft')
            elif r.get('status') is not None:
                problems.append('Prozess wurde nicht beendet')
            if p is not None:
                # Der zuletzt begonnene Syscall muss der erwartete Schritt sein (gleicher Name, Pfad, Ordnungszahl)
                tl = trace_lines(tr, box.bind)
                last = tl[-1] if tl else None
                ordn = sum(1 for l in tl if last and l['name'] == last['name'])
                if not (last and last['name'] == p['name'] and ordn == p['when']
                        and step_key(last['line'].replace(box.bind, '<B>')) == step_key(p['line'])):
                    problems.append(f"Abbruch nicht am erwarteten Schritt ({last['line'][:80] if last else '-'})")
            check(G, f"C {mode} {name} {label[:60]}", not problems, f"{label} ⇒ zustand={kind} H={h} marke={latch} {problems}")


# ------------------------------------------------------------------------------------------------------------------
# Gruppe R – Abbruch während der Wiederherstellung (E160/E163)
# ------------------------------------------------------------------------------------------------------------------
def group_r(box, flakey):
    """Je Modus observe/enforce zwei Cleanup-Zwischenzustände mit Journal: vor dem Festschreibpunkt (Sentinel gesetzt) und
    danach (vor dem Löschen von db.<base>). Für jeden Systemaufruf der Wiederherstellung: Zustand herstellen, Wiederherstellung
    dort mit SIGKILL abbrechen, Stromausfall, erneut wiederherstellen ⇒ eindeutiger Endzustand (vorher: alt mit bisheriger
    zones.conf; danach: neu), Bereich entfernt, Konfiguration gültig, dritte Wiederherstellung wirkungslos."""
    G = 'R'
    for mode in [m for m in MODES if m != 'off']:
        sc = scenarios(box, mode)
        if 'zone_cleanup' not in sc:
            continue
        base, ep, mk = sc['zone_cleanup']
        pts = persist_points(box, 'zone_cleanup', base, ep, mk)
        jt = [i for i, p in enumerate(pts) if p['name'] == 'openat' and re.search(r'/' + re.escape(AREA) + r'/journal\.[0-9a-f]{16}\.tmp"', p['line'])]
        dbu = [i for i, p in enumerate(pts) if re.search(r'unlink\("<B>/zones/db\.b\.as1\.test"\)', p['line'])]
        targets = [('vor dem Festschreibpunkt', pts[jt[1]] if len(jt) > 1 else None, 'old'), ('nach dem Festschreibpunkt', pts[dbu[0]] if dbu else None, 'new')]
        for label, p, want in targets:
            if p is None:
                check(G, f'R {mode} {label}: Abbruchpunkt im Ablauf gefunden', False, f'{len(pts)} Schritte')
                continue

            def make_state():
                base()
                t0 = box.tree()
                call(box, ep, mk(), strace={'out': os.path.join(OUT, 'rcrash.txt'), 'inject': f"inject={p['name']}:signal=SIGKILL:when={p['when']}"})
                flakey.power_loss()
                return t0
            make_state()
            journal = os.path.exists(os.path.join(area_path(box), 'journal'))
            tr = os.path.join(OUT, 'rec_base.txt')
            recover(box, strace={'out': tr})
            counts, rpts = {}, []
            for l in trace_lines(tr, box.bind):
                counts[l['name']] = counts.get(l['name'], 0) + 1
                if l['rel'] and l['name'] in PERSIST_SYSCALLS:
                    rpts.append({'name': l['name'], 'when': counts[l['name']], 'line': short(box, l)})
            check(G, f'R {mode} {label}: Zustand mit Journal ({len(rpts)} Schritte der Wiederherstellung)', journal and len(rpts) > 0)
            # Nachreview E160: nach dem Festschreibpunkt bestätigt die Wiederaufnahme zuerst dessen Dauerhaftigkeit
            # (Verzeichnis-fsync des Bereichs); scheitert er, keine Löschung, Journal und Sicherungen bleiben
            af = next((q for q in rpts if q['name'] == 'fsync' and q['line'].startswith('fsync(') and f'/zones/{AREA}>' in q['line']), None)
            if want == 'new':
                make_state()
                r1 = recover(box, strace={'out': os.path.join(OUT, 'rec_eio.txt'), 'inject': f"inject=fsync:error=EIO:when={af['when']}"}) if af else {}
                kept = (os.path.exists(os.path.join(box.zones, 'db.b.as1.test')) and os.path.exists(os.path.join(box.confdir, 'b.as1.test.conf'))
                        and os.path.exists(os.path.join(area_path(box), 'journal')))
                r2 = recover(box)
                t_old = box.tree()
                check(G, f'R {mode} {label}: Verzeichnis-fsync des Journals scheitert bei der Wiederaufnahme ⇒ keine Löschung, danach Abschluss',
                      af is not None and r1.get('state') == 'failed' and kept and r2.get('state') == 'recovered'
                      and not os.path.exists(os.path.join(box.zones, 'db.b.as1.test')) and not os.path.lexists(area_path(box)),
                      f"{af and af['line'][:80]} {r1} kept={kept} {r2}")
            for q in rpts:
                t_old = make_state()
                recover(box, strace={'out': os.path.join(OUT, 'rec_kill.txt'), 'inject': f"inject={q['name']}:signal=SIGKILL:when={q['when']}"})
                flakey.power_loss()
                r2, r3 = recover(box), recover(box)
                t_now = box.tree()
                kind = state_kind(box, 'zone_cleanup', t_old, t_now)
                problems = []
                if kind != want:
                    problems.append(f'zustand={kind} statt {want}')
                if r2.get('state') not in ('recovered', 'clean') or r3.get('state') != 'clean':
                    problems.append(f'Wiederherstellung {r2} {r3}')
                if os.path.lexists(area_path(box)):
                    problems.append('Bereich bleibt')
                if want == 'old' and t_now.get('zones/zones.conf') != t_old.get('zones/zones.conf'):
                    problems.append('zones.conf nicht zurückgeführt')
                if want == 'new' and open(box.zonesconf).read() != box.expected_zonesconf():
                    problems.append('zones.conf nicht neu')
                if sh(['named-checkconf', os.path.join(box.bind, 'named.conf')], check_rc=False).returncode != 0:
                    problems.append('Konfiguration ungültig')
                ok_other, bad = other_files_ok(box, 'zone_cleanup', t_old, t_now, kind)
                if not ok_other:
                    problems.append(f'fremde Datei verändert: {bad}')
                check(G, f"R {mode} {label} SIGKILL vor {q['name']}#{q['when']} {q['line'][:70]}", not problems, f'{problems}')


# ------------------------------------------------------------------------------------------------------------------
# Gruppe L – Vollständigkeit der Verzeichnisauflistung (E98)
# ------------------------------------------------------------------------------------------------------------------
L_ZONES = 2000   # so viele Einträge, dass jeder Verzeichnisdurchlauf mehrere getdents64-Aufrufe braucht


def group_l(box_main):
    G = 'L'
    # Zweite Agentkopie, in der die erste Schicht (Abgleich scandir/glob in listConfFiles, S43) neutralisiert ist: so wird
    # nachgewiesen, dass der Vollständigkeitsnachweis (E98) eine gleichartig verkürzte Auflistung allein abfängt.
    nocheck_tree = os.path.join(os.path.dirname(box_main.d), 'nocheck-agent')
    shutil.copytree(box_main.agent, nocheck_tree)
    fu = os.path.join(nocheck_tree, 'inc', 'file_utils.php')
    t = open(fu).read()
    t = t.replace('    return $expected === $got ? $glob : false;', '    return $glob;')
    open(fu, 'w').write(t)
    box_nocheck = Box(os.path.dirname(box_main.d), box_main.src, 'lnocheck', os.path.dirname(box_main.bind), nocheck_tree)
    box = box_main

    def base_many(orphan):
        box.reset(); box.config('off')
        for i in range(L_ZONES):
            with open(os.path.join(box.confdir, f'z{i:04d}.as1.test.conf'), 'w') as f:
                f.write(box.conf_text(f'z{i:04d}.as1.test'))
        if orphan:
            box.put_zone('orph.as1.test', 1)
        box.rebuild_zonesconf()
        sh('sync')

    def base_few():
        box.reset(); box.config('off'); box.put_zone('a.as1.test', 1); box.put_zone('b.as1.test', 1); sh('sync')

    def passes(tr):
        """Verzeichnisdurchläufe und Aufrufe je Durchlauf aus einem getdents64-Mitschnitt (jeder Durchlauf endet mit = 0)."""
        tl = trace_lines(tr, box.bind)
        p = sum(1 for l in tl if re.search(r'\) +=\s*0$', l['line']))
        return p, (len(tl) // p if p else 0), len(tl)

    def partial_listing(ep, body, label):
        """getdents64 auf dem Konfigurationsverzeichnis: in JEDEM Durchlauf den 2. Aufruf mit EIO beantworten."""
        tr = os.path.join(OUT, 'l_base.txt')
        call(box, ep, body(), strace={'out': tr, 'trace': ['getdents64'], 'paths': [box.confdir]})
        p, k, n = passes(tr)
        if p not in (1, 2) or k < 3 or n != p * k:
            check(G, f'{label} Grundlage', False, f'getdents64: {n} Aufrufe, {p} Durchläufe (erwartet je ≥ 3 Aufrufe)')
            return None
        # Unter Injektion endet ein Durchlauf nach seinem 2. Aufruf; der nächste beginnt deshalb mit Aufruf 3 und wird mit
        # seinem 2. Aufruf (= 4) verkürzt.
        return ('inject=getdents64:error=EIO:when=2..4+2' if p == 2 else 'inject=getdents64:error=EIO:when=2'), k, p

    names = [f'z{i:04d}.as1.test' for i in range(L_ZONES)]
    # L1 conf_sync / L2 zone_cleanup: beide Durchläufe verkürzt ⇒ Abbruch, bisherige Konfiguration bleibt, kein Reload.
    # Variante a: vollständiger Agent (welche Schicht greift, ist zufallsabhängig – beide führen zu 500 ohne Änderung);
    # Variante b: Abgleich neutralisiert ⇒ der Vollständigkeitsnachweis muss allein greifen (code listing_incomplete).
    for variant, vbox in [('a', box_main), ('b', box_nocheck)]:
        box = vbox
        for lid, ep, mk, orphan in [('L1', 'zones/conf_sync.php', lambda: fc(box, 'neu.as1.test'), False),
                                    ('L2', 'zones/zone_cleanup.php', lambda: fcl(names), True)]:
            base_many(orphan)
            inj = partial_listing(ep, mk, f'{lid}{variant}')
            if not inj:
                continue
            base_many(orphan)
            t0, n0 = box.tree(), box.rndc_calls()
            tr = os.path.join(OUT, 'l_inj.txt')
            r = call(box, ep, mk(), strace={'out': tr, 'trace': ['getdents64'], 'paths': [box.confdir], 'inject': inj[0]})
            hits = sum(1 for l in open(tr) if '(INJECTED)' in l)
            code_ok = code(r) == 'listing_incomplete' if variant == 'b' else True
            check(G, f'{lid}{variant} {ep} Teilauflistung (getdents, alle Durchläufe)', hits == inj[2] and r['status'] == 500 and code_ok
                  and box.tree() == t0 and box.rndc_calls() == n0,
                  f"Injektionen={hits} je Durchlauf {inj[1]} Aufrufe status={r['status']} code={code(r)} {(r['json'] or {}).get('message', '')[:80]}")
    box = box_main
    # L3/L4 verkürztes Lesen der bisherigen zones.conf (read EIO) ⇒ Abbruch ohne Änderung
    for lid, ep, mk in [('L3', 'zones/conf_sync.php', lambda: fc(box, 'c.as1.test')),
                        ('L4', 'zones/zone_cleanup.php', lambda: fcl(['a.as1.test']))]:
        base_few()
        t0, n0 = box.tree(), box.rndc_calls()
        tr = os.path.join(OUT, 'l_read.txt')
        r = call(box, ep, mk(), strace={'out': tr, 'trace': ['read'], 'paths': [box.zonesconf], 'inject': 'inject=read:error=EIO:when=1'})
        hits = sum(1 for l in open(tr) if '(INJECTED)' in l)
        check(G, f'{lid} {ep} zones.conf verkürzt gelesen', hits == 1 and r['status'] == 500 and box.tree() == t0
              and box.rndc_calls() == n0, f"Injektionen={hits} status={r['status']} {(r['json'] or {}).get('message', '')[:80]}")
    # L5 verwaiste Include-Zeile (Datei fehlt) ⇒ nicht zweifelsfrei vollständig ⇒ fail-closed (E98)
    for ep, mk in [('zones/conf_sync.php', lambda: fc(box, 'c.as1.test')), ('zones/zone_cleanup.php', lambda: fcl(['a.as1.test']))]:
        base_few()
        with open(box.zonesconf, 'a') as f:
            f.write(f'include "{box.confdir}/weg.as1.test.conf";\n')
        sh('sync')
        t0, n0 = box.tree(), box.rndc_calls()
        r = call(box, ep, mk())
        check(G, f'L5 verwaiste Include-Zeile {ep}', r['status'] == 500 and code(r) == 'listing_incomplete' and box.tree() == t0
              and box.rndc_calls() == n0, f"status={r['status']} code={code(r)}")
    # L7/L8 (S43-Schicht): .conf-Dateien, die zones.conf noch nicht einbindet (z. B. nach einem Abbruch zwischen dem
    # Schreiben der .conf und der zones.conf), und nur der glob-Durchlauf verkürzt. Der Vollständigkeitsnachweis besteht
    # (alle bisherigen Includes bleiben erhalten); nur der Abgleich scandir/glob erkennt, dass die neue zones.conf nicht
    # alle vorhandenen .conf-Dateien einbinden würde ⇒ 500 ohne Änderung, kein Reload.
    def base_unincluded():
        box.reset(); box.config('off')
        for i in range(L_ZONES):
            with open(os.path.join(box.confdir, f'z{i:04d}.as1.test.conf'), 'w') as f:
                f.write(box.conf_text(f'z{i:04d}.as1.test'))
        # Erste Datei in Verzeichnisreihenfolge (liegt im ersten getdents-Block jedes Durchlaufs) als einzige eingebundene
        # die zweite (ebenfalls im ersten Block) aktualisiert L7 per conf_sync – unabhängig von der Hash-Reihenfolge
        order = [n[:-len('.conf')] for n in os.listdir(box.confdir) if not n.startswith('.')]
        with open(box.zonesconf, 'w') as f:
            f.write(f'include "{os.path.realpath(os.path.join(box.confdir, order[0] + ".conf"))}";\n')
        sh('sync')
        return order[0], order[1]

    for lid, ep, mk_fn in [('L7', 'zones/conf_sync.php', lambda fs: fc(box, fs[1])),
                           ('L8', 'zones/zone_cleanup.php', lambda fs: fcl([n for n in names if n != fs[0]]))]:
        first = base_unincluded()
        tr = os.path.join(OUT, 'l_base.txt')
        call(box, ep, mk_fn(first), strace={'out': tr, 'trace': ['getdents64'], 'paths': [box.confdir]})
        npass, k, n = passes(tr)
        first = base_unincluded()
        t0, n0 = box.tree(), box.rndc_calls()
        tr = os.path.join(OUT, 'l_inj.txt')
        # nur der letzte Durchlauf (glob) wird mit seinem 2. Aufruf verkürzt
        r = call(box, ep, mk_fn(first), strace={'out': tr, 'trace': ['getdents64'], 'paths': [box.confdir],
                                              'inject': f'inject=getdents64:error=EIO:when={(npass - 1) * k + 2}'})
        hits = sum(1 for l in open(tr) if '(INJECTED)' in l)
        check(G, f'{lid} {ep} nur glob verkürzt, nicht eingebundene .conf vorhanden', npass >= 1 and n == npass * k and k >= 3 and hits == 1
              and r['status'] == 500 and box.tree() == t0 and box.rndc_calls() == n0,
              f"{npass} Durchläufe je {k} Aufrufe Injektionen={hits} status={r['status']} code={code(r)} {(r['json'] or {}).get('message', '')[:70]}")

    # L6 Gegenproben ohne Injektion: kein Fehlalarm, zones.conf vollständig
    base_many(False)
    r = call(box, 'zones/conf_sync.php', fc(box, 'neu.as1.test'))
    check(G, 'L6 conf_sync mit 2000 Zonen ohne Fehler', r['status'] == 200 and open(box.zonesconf).read() == box.expected_zonesconf()
          and box.rndc_calls() == 1, f"status={r['status']}")
    base_many(True)
    r = call(box, 'zones/zone_cleanup.php', fcl(names))
    check(G, 'L6b zone_cleanup mit 2000 Zonen und einer verwaisten', r['status'] == 200
          and not os.path.exists(os.path.join(box.confdir, 'orph.as1.test.conf'))
          and open(box.zonesconf).read() == box.expected_zonesconf() and box.rndc_calls() == 1, f"{(r['json'] or {}).get('removed_conf')}")


# ------------------------------------------------------------------------------------------------------------------
# Gruppe X – nicht prüfbare Existenz (E99)
# ------------------------------------------------------------------------------------------------------------------
STAT_TRACE = ['access', 'faccessat', 'faccessat2', 'newfstatat', 'statx']
STAT_EIO = ['inject=access,faccessat,faccessat2:error=EIO', 'inject=newfstatat,statx:error=EIO']


def group_x(box):
    G = 'X'
    latchp = os.path.join(box.zones, '.dnsmanager-fence.fault')
    highp = os.path.join(box.zones, '.dnsmanager-fence')

    def base(mode, latch=False):
        box.reset(); box.config('enforce'); box.put_zone('a.as1.test', 1); box.put_zone('b.as1.test', 1); sh('sync')
        box.init_high(10)
        box.config(mode)
        if latch:
            with open(latchp, 'w') as f:
                f.write('test\n')
        sh('sync')

    def stat_eio(path, ep, body):
        tr = os.path.join(OUT, 'x.txt')
        r = call(box, ep, body, strace={'out': tr, 'trace': STAT_TRACE, 'paths': [path], 'inject': STAT_EIO})
        hits = sum(1 for l in open(tr) if '(INJECTED)' in l)
        return r, hits

    eps = [('zones/zone_sync.php', lambda: fz('a.as1.test', 2, 'x', 11)), ('zones/conf_sync.php', lambda: fc(box, 'c.as1.test', 11)),
           ('zones/zone_cleanup.php', lambda: fcl(['a.as1.test'], 11))]
    # X1: Fehlermarke vorhanden, Existenz nicht prüfbar ⇒ in jedem Modus gesperrt
    # X2: Fehlermarke nicht vorhanden, Existenz nicht prüfbar ⇒ ebenfalls gesperrt (nur ENOENT gilt als "fehlt")
    for xid, latch in [('X1', True), ('X2', False)]:
        for mode in ['off', 'observe', 'enforce']:
            for ep, mk in eps:
                base(mode, latch)
                t0, n0 = box.tree(), box.rndc_calls()
                r, hits = stat_eio(latchp, ep, mk())
                check(G, f'{xid} Fehlermarke {"vorhanden" if latch else "fehlt"}, nicht prüfbar, {mode} {ep}', hits >= 1 and r['status'] == 503
                      and code(r) == 'fence_fault' and box.tree() == t0 and box.rndc_calls() == n0 and box.high() == (DOMAIN, 10),
                      f"Injektionen={hits} status={r['status']} code={code(r)}")
    # X3: H nicht prüfbar ⇒ Integritätsfehler auch in observe (enforce ohnehin)
    for mode in ['observe', 'enforce']:
        for ep, mk in eps:
            base(mode)
            t0, n0 = box.tree(), box.rndc_calls()
            r, hits = stat_eio(highp, ep, mk())
            check(G, f'X3 H nicht prüfbar {mode} {ep}', hits >= 1 and r['status'] == 503 and code(r) == 'fence_invalid'
                  and box.tree() == t0 and box.rndc_calls() == n0, f"Injektionen={hits} status={r['status']} code={code(r)}")
    # X4: conf_sync – bestehende <zone>.conf bzw. zones.conf nicht prüfbar ⇒ keine Änderung (alle Modi gleich, hier off)
    for label, path in [('<zone>.conf', os.path.join(box.confdir, 'a.as1.test.conf')), ('zones.conf', box.zonesconf)]:
        base('off')
        t0, n0 = box.tree(), box.rndc_calls()
        r, hits = stat_eio(path, 'zones/conf_sync.php', fc(box, 'a.as1.test'))
        check(G, f'X4 conf_sync {label} nicht prüfbar', hits >= 1 and r['status'] == 500 and box.tree() == t0 and box.rndc_calls() == n0,
              f"Injektionen={hits} status={r['status']} {(r['json'] or {}).get('message', '')[:70]}")
    # X5: zone_cleanup – zones.conf nicht prüfbar ⇒ keine Änderung; verwaiste db.<zone> nicht prüfbar ⇒ .conf bleibt Marker
    base('off')
    t0, n0 = box.tree(), box.rndc_calls()
    r, hits = stat_eio(box.zonesconf, 'zones/zone_cleanup.php', fcl(['a.as1.test']))
    check(G, 'X5 zone_cleanup zones.conf nicht prüfbar', hits >= 1 and r['status'] == 500 and box.tree() == t0 and box.rndc_calls() == n0,
          f"Injektionen={hits} status={r['status']}")
    base('off')
    r, hits = stat_eio(os.path.join(box.zones, 'db.b.as1.test'), 'zones/zone_cleanup.php', fcl(['a.as1.test']))
    js = r['json'] or {}
    check(G, 'X5b verwaiste Zonendatei nicht prüfbar: .conf bleibt Marker', hits >= 1 and r['status'] == 500 and 'rndc' in js
          and os.path.exists(os.path.join(box.confdir, 'b.as1.test.conf')) and os.path.exists(os.path.join(box.zones, 'db.b.as1.test'))
          and js.get('removed_conf') == [], f"Injektionen={hits} status={r['status']} removed={js.get('removed_conf')} {js.get('errors')}")
    # X7 (E100): ohne ext-posix in jedem Modus kein schreibender Aufruf, kein Rückfall auf file_exists()
    noposix = ['-d', 'disable_functions=posix_access,posix_get_last_error,posix_geteuid']
    for mode in ['off', 'observe', 'enforce']:
        for ep, mk in eps:
            base(mode)
            t0, n0 = box.tree(), box.rndc_calls()
            r = call(box, ep, mk(), php_args=noposix)
            check(G, f'X7a ohne posix {mode} {ep}', r['status'] == 503 and code(r) == 'agent_requirement_missing' and box.tree() == t0
                  and box.rndc_calls() == n0 and box.high() == (DOMAIN, 10), f"status={r['status']} code={code(r)}")
        r = call(box, 'system/status.php', method='GET', php_args=noposix)
        fs = (r['json'] or {}).get('fencing') or {}
        check(G, f'X7b status ohne posix {mode}', fs.get('state') == 'requirement_missing' and fs.get('mode') == mode, f'{fs}')
    p = sh(['php'] + noposix + [box.cli, f'--config={box.cfgpath}', 'status'], check_rc=False)
    check(G, 'X7c CLI ohne posix verweigert', p.returncode == 2 and 'posix' in (p.stdout + p.stderr), f'rc={p.returncode}')
    fu = os.path.join(box.agent, 'inc', 'file_utils.php')
    probe = (f'require "{fu}"; echo pathState("{box.zonesconf}"), " ", pathState("{box.zones}/gibt-es-nicht"), " ", '
             f'(int)agentPosixAvailable();')
    p = sh(['php'] + noposix + ['-r', probe], check_rc=False)
    check(G, 'X7d pathState ohne posix: nicht prüfbar (kein Rückfall)', p.stdout.strip() == 'error error 0', f'ausgabe={p.stdout.strip()!r}')
    p = sh(['php', '-r', probe], check_rc=False)
    check(G, 'X7e pathState mit posix (Gegenprobe)', p.stdout.strip() == 'present absent 1', f'ausgabe={p.stdout.strip()!r}')

    # X8 (Review AS1): verkürzter Read von H mit syntaktisch gültigem Präfix. H enthält eine gültige Zeile (high=10), fstat
    # desselben Deskriptors meldet per strace-poke 3 Bytes mehr – der Read liefert also weniger als die Datei lang ist.
    # Ohne Längenprüfung würde das gültige Präfix akzeptiert und H auf 11 fortgeschrieben.
    def short_read(ep, body, method='POST'):
        s = os.stat(highp)
        pre = struct.pack('<QQQIIIIQq', s.st_dev, s.st_ino, s.st_nlink, s.st_mode, s.st_uid, s.st_gid, 0, s.st_rdev, s.st_size + 3)
        tr = os.path.join(OUT, 'x.txt')
        r = call(box, ep, body, method=method, strace={'out': tr, 'trace': ['fstat'], 'paths': [highp],
                                                       'inject': f'inject=fstat:poke_exit=@arg2={pre.hex()}'})
        hits = sum(1 for l in open(tr) if 'INJECTED' in l)
        return r, hits
    for mode in ['observe', 'enforce']:
        for ep, mk in eps:
            base(mode)
            t0, n0 = box.tree(), box.rndc_calls()
            r, hits = short_read(ep, mk())
            check(G, f'X8a H verkürzt gelesen {mode} {ep}', hits >= 1 and r['status'] == 503 and code(r) == 'fence_invalid'
                  and box.tree() == t0 and box.rndc_calls() == n0 and box.high() == (DOMAIN, 10),
                  f"Injektionen={hits} status={r['status']} code={code(r)} high={box.high()}")
        base(mode)
        r, hits = short_read('system/status.php', None, method='GET')
        fs = (r['json'] or {}).get('fencing') or {}
        check(G, f'X8b status {mode} H verkürzt gelesen', hits >= 1 and fs.get('state') == 'invalid' and fs.get('high') is None, f'{fs}')
        # Gegenprobe: dieselbe H-Datei ohne Injektion wird angenommen und fortgeschrieben
        base(mode)
        r = call(box, 'zones/zone_sync.php', fz('a.as1.test', 2, 'x', 11))
        check(G, f'X8c Gegenprobe {mode} vollständiger Read', r['status'] == 200 and box.high() == (DOMAIN, 11), f"status={r['status']} high={box.high()}")

    # X6 Gegenprobe: ohne Injektion unverändertes Verhalten in off
    base('off')
    r = call(box, 'zones/zone_cleanup.php', fcl(['a.as1.test']))
    check(G, 'X6 Gegenprobe Cleanup off', r['status'] == 200 and not os.path.exists(os.path.join(box.confdir, 'b.as1.test.conf')), f"status={r['status']}")


# ------------------------------------------------------------------------------------------------------------------
# Gruppe G – off gegenüber dem bisherigen Agenten
# ------------------------------------------------------------------------------------------------------------------
def golden_run(box, explicit_off=True, with_fence_fields=False, missing_key=False):
    box.reset()
    # Referenz (Basis-Commit): ohne Schlüssel = off (E82 alt); Prüfstand: off nur ausdrücklich (E118)
    box.config(None if (missing_key or not explicit_off) else 'off')
    ff = (lambda b: {**b, 'fence_token': 7, 'fence_domain': DOMAIN}) if with_fence_fields else (lambda b: b)
    steps = [
        ('GET', 'system/status.php', None, TOKEN),
        ('POST', 'zones/zone_sync.php', ff(fz('a.as1.test', 1)), TOKEN),
        ('POST', 'zones/conf_sync.php', ff(fc(box, 'a.as1.test')), TOKEN),
        ('POST', 'zones/zone_sync.php', ff(fz('b.as1.test', 1)), TOKEN),
        ('POST', 'zones/conf_sync.php', ff(fc(box, 'b.as1.test')), TOKEN),
        ('POST', 'zones/zone_sync.php', ff({'zone_id': 1, 'zone_name': 'a.as1.test', 'zone_data': __import__('base64').b64encode(b'kaputt').decode()}), TOKEN),
        ('POST', 'zones/zone_sync.php', ff({'zone_name': 'a.as1.test'}), TOKEN),
        ('POST', 'zones/conf_sync.php', ff({'zone_name': 'x'}), TOKEN),
        ('POST', 'zones/conf_sync.php', ff({'zone_name': 'kaputt.as1.test', 'conf_data': __import__('base64').b64encode(b'zone "k" { kaputt; };').decode()}), TOKEN),
        ('POST', 'zones/zone_check.php', {'zone_name': 'a.as1.test'}, TOKEN),
        ('GET', 'zones/conf_check.php', None, TOKEN),
        ('POST', 'zones/zone_cleanup.php', ff(fcl(['a.as1.test', 'b.as1.test'])), TOKEN),
        ('POST', 'zones/zone_cleanup.php', ff(fcl([])), TOKEN),
        ('POST', 'zones/zone_cleanup.php', ff(fcl(['a.as1.test'])), TOKEN),
        ('POST', 'zones/zone_cleanup.php', ff(fcl([], allow_empty=True)), TOKEN),
        ('POST', 'system/control.php', {'action': 'reload-bind'}, TOKEN),
        ('POST', 'system/control.php', {'action': 'unbekannt'}, TOKEN),
        ('POST', 'zones/zone_sync.php', ff(fz('a.as1.test', 2)), None),
        ('POST', 'zones/zone_sync.php', ff(fz('a.as1.test', 2)), 'falsch'),
    ]
    out = []
    for method, ep, body, tok in steps:
        r = call(box, ep, body, method, tok)
        raw = r['raw']
        if ep == 'system/status.php' and r['json']:
            j = dict(r['json'])
            j['uptime_seconds'] = 'X'
            j['load_average'] = 'X'
            raw = json.dumps(j, sort_keys=True).encode()
        out.append({'ep': ep, 'status': r['status'], 'ctype': r['ctype'],
                    # Zufallsteil der Temp-Datei (named-checkzone-Ausgabe) normalisieren
                    'body': re.sub(r'\.[0-9a-f]{16}\.tmp', '.X.tmp',
                                   raw.decode(errors='replace').replace(box.bind.replace('/', '\\/'), '<B>').replace(box.bind, '<B>')),
                    'tree': box.tree(normalize=True), 'rndc': box.rndc_calls()})
    return out


def group_g(src_box, ref_box):
    G = 'G'
    ref = golden_run(ref_box, explicit_off=False)   # Basis-Commit: bisheriges Verhalten (Schlüssel fehlt = off)
    # E118: ohne Schlüssel ist der Prüfstand fail-closed – beabsichtigte, einzeln geprüfte Abweichung (G02)
    miss = golden_run(src_box, missing_key=True)
    with open(os.path.join(OUT, 'golden_ohne_Fencing-Schluessel_E118.json'), 'w') as f:
        json.dump({'ref': ref, 'new': miss}, f, indent=1, ensure_ascii=False)
    four = ('system/status.php', 'zones/zone_sync.php', 'zones/conf_sync.php', 'zones/zone_cleanup.php')
    bad = []
    for i, (a2, b2) in enumerate(zip(ref, miss)):
        prev = miss[i - 1] if i else {'tree': miss[0]['tree'], 'rndc': 0}
        if b2['ep'] in four and a2['status'] not in (401, 403):   # Authentifizierung vor der Modusprüfung
            if not (b2['status'] == 503 and '"fence_misconfigured"' in b2['body'] and b2['rndc'] == prev['rndc']
                    and b2['tree'] == prev['tree']):
                bad.append((i, b2['ep'], b2['status'], b2['body'][:120]))
        elif a2['status'] in (401, 403) and (b2['status'], b2['body']) != (a2['status'], a2['body']):
            bad.append((i, b2['ep'], 'Authentifizierung abweichend'))
        elif '"fence_misconfigured"' in b2['body']:
            bad.append((i, b2['ep'], 'nicht betroffener Endpunkt abgelehnt'))
    check(G, 'G02 ohne Fencing-Schlüssel fail-closed (E118)', not bad and len(ref) == len(miss), f'Abweichungen={bad[:3]}')
    for label, kw in [('fencing_mode=off', {'explicit_off': True}),
                      ('off mit fence_token im Body', {'with_fence_fields': True})]:
        new = golden_run(src_box, **kw)
        diffs = []
        for i, (a2, b2) in enumerate(zip(ref, new)):
            for fld in ['status', 'ctype', 'body', 'rndc', 'tree']:
                if a2[fld] != b2[fld]:
                    diffs.append((i, a2['ep'], fld, str(a2[fld])[:160], str(b2[fld])[:160]))
        with open(os.path.join(OUT, f"golden_{label.replace(' ', '_').replace('=', '-')}.json"), 'w') as f:
            json.dump({'ref': ref, 'new': new}, f, indent=1, ensure_ascii=False)
        check(G, f'G01 off identisch ({label})', not diffs and len(ref) == len(new), f'{len(ref)} Schritte, Abweichungen={diffs[:3]}')


# ------------------------------------------------------------------------------------------------------------------
# Gruppe M – Mutationsproben
# ------------------------------------------------------------------------------------------------------------------
MUTATIONS = [
    ('M01 t<H angenommen', 'inc/fence.php', "if ($token < $h['high']) {", "if ($token < 0) {", 'F'),
    ('M02 H nie fortgeschrieben', 'inc/fence.php', "$r['raise'] = $token > $h['high'];", "$r['raise'] = false;", 'F'),
    ('M03 ohne Write-ahead-Marke', 'inc/fence.php', "    if (!writeFileDurable($p['latch'], $latch)) {\n        return ['ok' => false, 'step' => 'latch_write'];\n    }\n    if (!syncDirectory($p['dir'])) {\n        return ['ok' => false, 'step' => 'latch_dir_sync'];\n    }\n", "", 'I', 'zone_sync'),
    ('M04 ohne Verzeichnis-fsync nach rename von H', 'inc/fence.php', "    if (!syncDirectory($p['dir'])) {\n        return ['ok' => false, 'step' => 'high_dir_sync'];\n    }\n", "", 'CI', 'zone_sync', 'equivalent'),
    ('M05 ohne Datei-fsync', 'inc/file_utils.php', "$ok = @fflush($fh) && @fsync($fh);", "$ok = @fflush($fh);", 'C', 'zone_sync'),
    ('M06 Prüfung vor dem flock', 'api/v1/zones/zone_sync.php', None, None, 'F'),
    ('M07 fehlendes H angenommen', 'inc/fence.php', "    if ($h['state'] === 'missing') {\n", "    if ($h['state'] === 'missing') { $h = ['state' => 'ok', 'domain' => $domain, 'high' => 1, 'detail' => null]; }\n    if (false) {\n", 'F'),
    ('M08 Fehlermarke ignoriert', 'inc/fence.php', "    return pathState(fencePaths($config)['latch']) !== 'absent';", "    return false;", 'F'),
    ('M09 Anfrage-Domäne nicht geprüft', 'inc/fence.php', "if (!hash_equals($domain, $in['fence_domain'])) {", "if (false) {", 'F'),
    ('M10 Marke vor Persistenz entfernt', 'inc/fence.php', "    // 2. Neuen Wert dauerhaft schreiben\n", "    @unlink($p['latch']);\n    // 2. Neuen Wert dauerhaft schreiben\n", 'I', 'zone_sync'),
    ('M11 zone_sync ohne Verzeichnis-fsync', 'api/v1/zones/zone_sync.php', "if (!syncDirectory($zoneDir)) {", "if (false) {", 'C', 'zone_sync'),
    ('M12 conf_sync ohne Verzeichnis-fsync', 'api/v1/zones/conf_sync.php', "if (!syncDirectories($syncDirs)) {\n    $failWithRollback", "if (false) {\n    $failWithRollback", 'C', 'conf_sync'),
    ('M13 Cleanup ohne Verzeichnis-fsync', 'api/v1/zones/zone_cleanup.php', "if (!syncDirectories([$confDir, $zoneDir, dirname($zonesConfPath)])) {", "if (false) {", 'C', 'zone_cleanup'),
    ('M14 observe lehnt ab', 'inc/fence.php', "$reject = $e['code'] !== null && ($mode !== 'observe' || $integrity);", "$reject = $e['code'] !== null;", 'F'),
    ('M16 conf_sync ohne Lesefehlererkennung (S43)', 'api/v1/zones/conf_sync.php', '$confFiles = listConfFiles($confDir);', '$confFiles = glob("$confDir/*.conf");', 'L'),
    ('M17 Cleanup ohne Lesefehlererkennung (S43)', 'api/v1/zones/zone_cleanup.php', '$confFiles = listConfFiles($confDir);', '$confFiles = glob("$confDir/*.conf");', 'L'),
    ('M18 Abgleich scandir/glob entfernt (S43)', 'inc/file_utils.php', '    return $expected === $got ? $glob : false;', '    return $glob;', 'L'),
    ('M19 conf_sync ohne Vollständigkeitsnachweis (E98)', 'api/v1/zones/conf_sync.php', "if ($missingIncludes !== [] || $ownConf === false || !in_array($ownConf, $includedPaths, true)) {", "if (false) {", 'L'),
    ('M20 Cleanup ohne Vollständigkeitsnachweis (E98)', 'api/v1/zones/zone_cleanup.php', "if ($missingIncludes === null || $missingIncludes !== []) {", "if (false) {", 'L'),
    ('M21 Lesen ohne Längenprüfung (E98)', 'inc/file_utils.php', "    if (!is_string($data) || $st === false || strlen($data) !== (int)$st['size']) {", "    if (!is_string($data) || $st === false) {", 'L'),
    ('M22 Fehlermarke nur in enforce (E97)', 'inc/fence.php', "    if (fenceLatchPresent($config)) {\n        $report = ['mode' => $mode, 'decision' => 'reject', 'code' => 'fence_fault',", "    if (false) {\n        $report = ['mode' => $mode, 'decision' => 'reject', 'code' => 'fence_fault',", 'F'),
    ('M23 observe übergeht Integritätsfehler (E97)', 'inc/fence.php', "$reject = $e['code'] !== null && ($mode !== 'observe' || $integrity);", "$reject = $e['code'] !== null && $mode !== 'observe';", 'F'),
    ('M24 observe übergeht ungültiges H (E97)', 'inc/fence.php', "const AGENT_FENCE_INTEGRITY_CODES = ['fence_fault', 'fence_invalid', 'fence_persist_failed'];", "const AGENT_FENCE_INTEGRITY_CODES = ['fence_fault', 'fence_persist_failed'];", 'F'),
    ('M25 Prüffehler als "nicht vorhanden" (E99)', 'inc/file_utils.php', "    return posix_get_last_error() === 2 ? 'absent' : 'error';   // 2 = ENOENT", "    return 'absent';", 'X'),
    ('M26 ohne ausdrückliche posix-Prüfung (E100)', 'inc/fence.php', "    if (!agentPosixAvailable()) {\n        error_log(", "    if (false) {\n        error_log(", 'X'),
    ('M27 Rückfall auf file_exists() (E100)', 'inc/file_utils.php', "        return 'error';   // E100: kein Rückfall auf file_exists()", "        return file_exists($path) ? 'present' : 'absent';", 'X'),
    ('M28 H ohne Vollständigkeitsprüfung gelesen', 'inc/fence.php', "$raw = readFileComplete($path, AGENT_FENCE_MAX_BYTES);", "$raw = @file_get_contents($path, false, null, 0, AGENT_FENCE_MAX_BYTES + 1);", 'X'),
    ('M29 fehlender fencing_mode als off (E118)', 'inc/fence.php',
     "        return 'invalid';   // E118: fehlender Schlüssel ⇒ Fehlkonfiguration, nie stillschweigend off",
     "        return 'off';", 'FG'),
    # E160/E163 (nur as2b-Variante, dort laufen Journal und Wiederherstellung)
    ('M30 Cleanup ohne Festschreibpunkt (E160)', 'api/v1/zones/zone_cleanup.php', "    $commit = cleanupCommit($txn, array_keys($candidates), $zonesConfPath);",
     "    $commit = 'ok';", 'C', 'zone_cleanup'),
    ('M32 Festschreibpunkt ohne Verzeichnis-fsync der zones.conf (Review E160)', 'inc/cleanup_recovery.php',
     "    $dirs = [dirname($zonesConfPath) => true];", "    $dirs = [];", 'S', 'zone_cleanup'),
    ('M33 Wiederaufnahme ohne dauerhafte Bestätigung des Festschreibpunkts (Nachreview E160)', 'inc/cleanup_recovery.php',
     "    if (!syncDirectories(array_keys($durDirs))) {", "    if (false) {", 'R', 'zone_cleanup'),
    ('M31 Rückführung ohne bisherige zones.conf (E163)', 'inc/cleanup_recovery.php', "    if ($ok && $zcAction === 'restore') {", "    if (false) {", 'R', 'zone_cleanup'),
    ('M15 off liest H', 'inc/fence.php', "    if ($mode === 'off') {\n        return ['allow' => true, 'http' => 200, 'body' => null];\n    }\n\n    $e = fenceEvaluate", "    $e = fenceEvaluate", 'G'),
]


def mutate(src_agent, dst, mut):
    shutil.copytree(src_agent, dst)
    f, old, new = mut[1], mut[2], mut[3]
    path = os.path.join(dst, f)
    s = open(path).read()
    if old is None:  # M06: Fencing-Block vor den Lock verschieben
        blk_start = s.index('// === AS1: Fencing-Prüfung unter dem Lock')
        blk_end = s.index('// === named-checkconf-Preflight')
        blk = s[blk_start:blk_end]
        s = s[:blk_start] + s[blk_end:]
        anchor = s.index('// === Globalen exklusiven Lock erwerben')
        blk = blk.replace("    flock($lockHandle, LOCK_UN);\n    fclose($lockHandle);\n", '')
        s = s[:anchor] + blk + s[anchor:]
    else:
        if s.count(old) != 1:
            raise RuntimeError(f'Mutation {mut[0]}: Muster {s.count(old)}x gefunden')
        s = s.replace(old, new)
    open(path, 'w').write(s)


# ------------------------------------------------------------------------------------------------------------------
def main():
    global OUT
    ap = argparse.ArgumentParser()
    ap.add_argument('--src', required=True)
    ap.add_argument('--ref')
    ap.add_argument('--out', required=True)
    ap.add_argument('--groups', default='FSICLXGM')
    ap.add_argument('--modes')
    ap.add_argument('--mutant')
    ap.add_argument('--stop-on-fail', action='store_true')
    ap.add_argument('--scenario')
    ap.add_argument('--e160', action='store_true', help='Cleanup mit E160 (as2b-Variante): Reihenfolge des Festschreibpunkts in S')
    a = ap.parse_args()
    global STOP_ON_FAIL, SCENARIOS, MODES, E160_S
    E160_S = a.e160
    STOP_ON_FAIL = a.stop_on_fail
    SCENARIOS = a.scenario.split(',') if a.scenario else None
    if a.modes:
        MODES = a.modes.split(',')
    OUT = a.out
    os.makedirs(OUT, exist_ok=True)
    if os.geteuid() != 0:
        sys.exit('als root ausführen (Loop/dm-flakey, sudo-Platzhalter)')
    root = tempfile.mkdtemp(prefix='as1-', dir='/tmp')
    os.chmod(root, 0o711)
    log(f'Sandbox {root}')
    flakey = Flakey(root)
    try:
        bindbase = flakey.mnt
        agent_tree = None
        if a.mutant:
            mut = [m for m in MUTATIONS if m[0].startswith(a.mutant + ' ')][0]
            agent_tree = os.path.join(root, 'mutant-agent')
            mutate(os.path.join(a.src, 'agent'), agent_tree, mut)
        box = Box(root, a.src, 'new', bindbase, agent_tree)
        if 'F' in a.groups:
            group_f(box)
        if 'S' in a.groups:
            group_s(box)
        if 'I' in a.groups:
            group_i(box)
        if 'C' in a.groups:
            group_c(box, flakey)
        if 'R' in a.groups:
            group_r(box, flakey)
        if 'L' in a.groups:
            group_l(box)
        if 'X' in a.groups:
            group_x(box)
        if 'G' in a.groups:
            ref_box = Box(root, a.ref, 'ref', bindbase)
            group_g(box, ref_box)
    except StopIteration:
        log('Abbruch nach erstem Fehlschlag (--stop-on-fail)')
    finally:
        flakey.close()
        shutil.rmtree(root, ignore_errors=True)
    if 'M' in a.groups and not a.mutant:
        for mut in MUTATIONS:
            sub_out = os.path.join(OUT, 'mut_' + mut[0].split()[0])
            p = subprocess.run([sys.executable, __file__, '--src', a.src, '--ref', a.ref or a.src, '--out', sub_out,
                                '--groups', mut[4], '--mutant', mut[0].split()[0], '--stop-on-fail'] + (['--e160'] if E160_S else [])
                               + (['--scenario', mut[5]] if len(mut) > 5 else []), capture_output=True, text=True)
            fails = len(re.findall(r'^FAIL ', p.stdout, re.M))
            if len(mut) > 6 and mut[6] == 'equivalent':
                # Auf ext4 äquivalent: der Verzeichnis-fsync nach dem Entfernen der Marke schreibt das Journal in
                # Reihenfolge fest und macht damit auch das rename von H dauerhaft (Abschnitt 5e). Ausgewiesen, nicht verschwiegen.
                check('M', mut[0], True, f'getötet durch {fails} Fehlschläge' if fails else
                      f'überlebt – auf ext4 äquivalenter Mutant (Journal-Reihenfolge), Verzeichnis-fsync bleibt als dateisystemunabhängige Absicherung (rc={p.returncode})')
                continue
            check('M', mut[0], fails > 0, f'getötet durch {fails} Fehlschläge in Gruppe {mut[4]}' if fails else f'NICHT getötet (rc={p.returncode}) {p.stderr[-300:]}')
    total = len(RESULTS)
    failed = [r for r in RESULTS if not r[2]]
    summary = {g: sum(1 for r in RESULTS if r[0] == g) for g in sorted({r[0] for r in RESULTS})}
    log(f'ERGEBNIS {total - len(failed)}/{total} bestanden; je Gruppe {summary}; Fehlschläge {len(failed)}')
    sys.exit(1 if failed else 0)


if __name__ == '__main__':
    main()
