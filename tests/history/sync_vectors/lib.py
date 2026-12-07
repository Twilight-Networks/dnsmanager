# -*- coding: utf-8 -*-
"""Faktenbaukasten für tests/sync_state_vectors.json (H3c2 Phase A). Nur Fakten – KEINE Erwartungen.

Erzeugt die Rohfakten in der Form von ZoneSyncReadService (H3c1). Die abgeleiteten Faktenteile (runs.as5Marker/
epochPosition, verification.mirrorRefId, conflicts, referenceGaps, adminRefIds, matches, nameVerification) ergänzt
anschließend das freigegebene ZoneSyncFacts::derive() (H3c1) auf ns1.
"""
import hashlib

BASE_DAY = (2026, 12, 1)


def H(label: str) -> str:
    return hashlib.sha256(label.encode()).hexdigest()


def content_hash(c):
    return H('content:' + c)


def render_hash(c):
    return H('render:' + c)


def file_hash(c, serial):
    return H('file:%s:%d' % (c, serial))


class Clock:
    def __init__(self):
        self.m = 0

    def tick(self, minutes=1):
        self.m += minutes
        d, rem = divmod(self.m, 24 * 60)
        h, mi = divmod(rem, 60)
        return '%04d-%02d-%02d %02d:%02d:00.000000' % (BASE_DAY[0], BASE_DAY[1], BASE_DAY[2] + d, 8 + h if 8 + h < 24 else 23, mi)


SERVER_NAMES = {1: 'ns1.sync.test', 2: 'ns2.sync.test', 3: 'ns3.sync.test'}


class Scn:
    """Szenario einer Zone (aktuelle zone_id 12, Name sync.test; frühere zone_id 7 desselben Namens)."""

    def __init__(self, targets=(1, 2), inactive=()):
        self.zone_id = 12
        self.name = 'sync.test'
        self.clock = Clock()
        self.targets = list(targets)
        self.inactive = list(inactive)
        self.attempts = []          # alle Versuche aller Zonen-IDs des Namens
        self.atargets = []          # Zielzeilen (mit zoneId der Versuche)
        self.runs = {}
        self.ver = {}               # (zoneId, serverId) -> Beobachtung
        self.refs = []
        self.epoch = None
        self.markers = []
        self.react = {}
        self.cleanup = []
        self.next_ref = 1000
        self.changed = 0
        self.head = None
        self.current = None
        self.bind_dirty = 0
        self.zone_serial = 0
        self.extra_nt = []

    # ------------------------------------------------------------------ Läufe, Epoche
    def run(self, rid, marker=True, status='finished', alive=False, kind='zone', wm=None, result=None):
        started = self.clock.tick()
        self.runs[rid] = {'id': rid, 'kind': kind, 'status': status,
                          'result': (result if result is not None else 'ok') if status == 'finished' else None,
                          'historyWatermark': wm if wm is not None else rid * 10,
                          'startedAt': started,
                          'finishedAt': None if status == 'running' else self.clock.tick(),
                          'alive': alive}
        if marker:
            self.markers.append(rid)
        return self

    def epoch_at(self, run_key):
        self.epoch = {'id': self._rid(), 'runKey': run_key, 'recordedAt': self.clock.tick()}
        return self

    def _rid(self):
        self.next_ref += 1
        return self.next_ref

    # ------------------------------------------------------------------ Referenzzeilen
    def ref(self, source, sid, run_key, attempt=None, order=1, zone_id=None, **v):
        row = {'id': self._rid(), 'source': source, 'zoneId': zone_id or self.zone_id, 'serverId': sid, 'runKey': run_key,
               'attemptId': attempt, 'orderCertain': order, 'obsState': v.get('obs'), 'reason': v.get('reason'),
               'decision': v.get('decision'), 'code': v.get('code'), 'fileState': v.get('file_state'),
               'servedState': v.get('served_state'), 'fileSerial': v.get('file_serial'),
               'servedSerial': v.get('served_serial'), 'fileHash': v.get('file_hash'),
               'recordedAt': self.clock.tick(), 'sameZone': (zone_id or self.zone_id) == self.zone_id}
        self.refs.append(row)
        return row

    def move_ref_after(self, row, after):
        """Konstruktion verspäteter Speicherung: row wird unmittelbar nach after eingeordnet (gleiche ID-Menge, Zeitpunkt
        von after); die übrigen Zeilen behalten ihre Reihenfolge."""
        ids = sorted(r['id'] for r in self.refs)
        order = sorted(self.refs, key=lambda r: r['id'])
        order.remove(row)
        order.insert(order.index(after) + 1, row)
        row['recordedAt'] = after['recordedAt']
        for r, i in zip(order, ids):
            r['id'] = i
        self.refs = order
        return self

    def admin_refs(self, sid, run_key, file_serial, served_serial, zone_id=None):
        self.ref('admin', sid, run_key, None, 1, zone_id, file_serial=file_serial)
        self.ref('admin', sid, run_key, None, 1, zone_id, served_serial=served_serial)
        return self

    # ------------------------------------------------------------------ Beobachtungen (Verification Store)
    def observe(self, sid, method, run_key, state, attempt=None, served=None, fserial=None, fhash=None, reason=None,
                zone_id=None, mirror=True, order=1, at=None):
        zid = zone_id or self.zone_id
        at = at or self.clock.tick()
        key = (zid, sid)
        prev = self.ver.get(key)
        row = {'zoneId': zid, 'serverId': sid, 'serverName': SERVER_NAMES[sid], 'lastState': state, 'lastReason': reason,
               'lastMethod': method, 'lastServedSerial': served, 'lastFileSerial': fserial, 'lastFileHash': fhash,
               'lastRunId': run_key, 'lastAttemptId': attempt, 'lastObservedAt': at,
               'verifiedSerial': prev['verifiedSerial'] if prev else None,
               'verifiedFileHash': prev['verifiedFileHash'] if prev else None,
               'verifiedRunId': prev['verifiedRunId'] if prev else None,
               'verifiedAt': prev['verifiedAt'] if prev else None}
        if state == 'verified':
            row.update({'verifiedSerial': served, 'verifiedFileHash': fhash, 'verifiedRunId': run_key, 'verifiedAt': at})
        self.ver[key] = row
        if mirror:
            src = 'monitoring' if method == 'zone_verify' else method
            self.ref(src, sid, run_key if run_key is not None else 0, attempt if src == 'conf_sync' else None, order, zid,
                     obs=state, reason=reason, file_serial=fserial, served_serial=served, file_hash=fhash)
        return self

    def monitor(self, w, sid, state, content=None, serial=None, served=None, fhash=None, reason=None, mirror=True,
                order=1, zone_id=None):
        if state in ('verified', 'serial_differs'):
            fserial = serial
            served = served if served is not None else serial
            fhash = fhash or file_hash(content, serial)
        elif state == 'still_served':
            fserial, fhash = None, None
        else:
            fserial = serial if state == 'unknown' else None
            served = served if state == 'unknown' else None
            fhash = fhash if state == 'unknown' else None
        return self.observe(sid, 'zone_verify', w, state, None, served, fserial, fhash, reason, zone_id, mirror, order)

    # ------------------------------------------------------------------ Versuche
    def publish(self, run, aid, content, serial, per_server, basis='head', rev=None, zone_id=None, outcome=None,
                render=None, fhash=None):
        """per_server: sid -> dict(zs, zs_code, proto, effect, fence, fence_code, check, check_code, check_file,
        check_served, check_file_state, check_served_state, check_order, conf, conf_code, verify, verify_served,
        verify_hash, mirror)"""
        zid = zone_id or self.zone_id
        fh = fhash or file_hash(content, serial)
        a = {'id': aid, 'runId': run, 'zoneId': zid, 'revisionNo': rev if basis == 'head' else None,
             'revisionBasis': basis, 'contentHash': content_hash(content), 'renderHash': render or render_hash(content),
             'fileHash': fh, 'soaSerial': serial, 'targetCount': len(per_server), 'generatedAt': self.clock.tick(),
             'outcome': outcome, 'finishedAt': None}
        self.attempts.append(a)
        results = []
        for sid, sp in per_server.items():
            zs = sp.get('zs', 'ok')
            proto = sp.get('proto', 'as2')
            as5 = run in self.markers
            if as5:
                default_check = {'ok': 'accept' if proto == 'as2' else 'no_report', 'unknown': 'no_report',
                                 'failed': 'no_report', 'rejected': 'no_report', 'sending': 'open',
                                 'abandoned': 'open'}[zs]
            else:
                default_check = None          # AS5-fremder Codestand schreibt keine Referenzzeilen
            check = sp.get('check', default_check)
            if check == 'no_report' and 'no_report_reason' not in sp:
                sp = dict(sp, no_report_reason={'ok': 'legacy', 'unknown': 'no_agent_response', 'failed': 'no_agent_response',
                                                'rejected': 'no_serial_check'}.get(zs, 'not_sent'))
            # Write-ahead (intent) vor jedem zone_sync eines AS5-Laufs
            if as5 or sp.get('intent'):
                self.ref('intent', sid, run, aid, 1, zid)
            if check in ('accept', 'would_reject', 'reject'):
                self.ref('agent_check', sid, run, aid, sp.get('check_order', 1), zid, decision=check,
                         code=sp.get('check_code'), file_state=sp.get('check_file_state', 'valid' if sp.get('check_file') is not None else 'missing'),
                         served_state=sp.get('check_served_state', 'served' if sp.get('check_served') is not None else 'not_auth'),
                         file_serial=sp.get('check_file'), served_serial=sp.get('check_served'), file_hash=sp.get('check_hash'))
            elif check == 'no_report':
                self.ref('no_report', sid, run, aid, sp.get('check_order', 1), zid, reason=sp.get('no_report_reason', 'legacy'))
            elif check == 'loss':
                self.ref('loss', sid, run, aid, 1, zid, reason='serial_check_invalid')
            # 'open' / 'defer' / None: (noch) kein Abschluss
            conf = sp.get('conf', 'ok' if zs == 'ok' else 'failed')
            vstate = sp.get('verify', 'verified' if conf == 'ok' and proto == 'as2' else None)
            t = {'attemptId': aid, 'serverId': sid, 'zoneId': zid,
                 'zoneSync': zs, 'zoneSyncAt': None if zs == 'sending' else self.clock.tick(),
                 'zoneErrorCode': sp.get('zs_code', {'failed': 'not_delivered', 'unknown': 'timeout', 'rejected': 'agent_error'}.get(zs)),
                 'zoneProtocol': None if zs in ('failed', 'sending', 'abandoned') else proto,
                 'zoneEffect': sp.get('effect', 'applied') if proto == 'as2' and zs in ('ok', 'unknown', 'rejected') else None,
                 'zoneInstalledSerial': serial if proto == 'as2' and zs == 'ok' else None,
                 'zoneInstalledHash': fh if proto == 'as2' and zs == 'ok' else None,
                 'zoneReload': ('ok' if zs == 'ok' else 'timeout') if proto == 'as2' and zs in ('ok', 'unknown') and sp.get('effect', 'applied') != 'none' else None,
                 'zoneFenceDecision': sp.get('fence', 'accept') if proto == 'as2' and zs in ('ok', 'unknown', 'rejected') else None,
                 'zoneFenceCode': sp.get('fence_code'),
                 'confSync': conf, 'confSyncAt': None if conf == 'sending' else self.clock.tick(),
                 'confErrorCode': sp.get('conf_code', {'failed': 'not_delivered', 'unknown': 'timeout', 'rejected': 'agent_error'}.get(conf)),
                 'confProtocol': None if conf in ('failed', 'sending', 'abandoned') else proto,
                 'confEffect': 'applied' if proto == 'as2' and conf in ('ok', 'unknown', 'rejected') else None,
                 'confReload': 'ok' if proto == 'as2' and conf == 'ok' else None,
                 'confFenceDecision': 'accept' if proto == 'as2' and conf in ('ok', 'unknown', 'rejected') else None,
                 'confFenceCode': None,
                 'confVerifyState': vstate, 'confVerifyReason': sp.get('verify_reason'),
                 'confVerifyFileSerial': None, 'confVerifyFileHash': None, 'confVerifyServedSerial': None}
            if vstate in ('verified', 'serial_differs'):
                vs = sp.get('verify_served', serial)
                vh = sp.get('verify_hash', fh)
                vf = sp.get('verify_file', serial)
                t.update({'confVerifyFileSerial': vf, 'confVerifyFileHash': vh, 'confVerifyServedSerial': vs})
                self.observe(sid, 'conf_sync', run, vstate, aid, vs, vf, vh, None, zid, sp.get('mirror', as5))
            elif vstate == 'unknown':
                t['confVerifyReason'] = sp.get('verify_reason', 'dig_timeout')
                self.observe(sid, 'conf_sync', run, 'unknown', aid, None, None, None, t['confVerifyReason'], zid, sp.get('mirror', as5))
            self.atargets.append(t)
            results.append(t)
        # Versuchsergebnis (operativ, D3) nur informativ
        if outcome is None:
            sts = [x['zoneSync'] for x in results]
            if any(s in ('sending',) for s in sts) and self.runs.get(run, {}).get('status') == 'running':
                a['outcome'] = None
            elif all(s == 'ok' for s in sts):
                a['outcome'] = 'published'
            elif any(s == 'ok' for s in sts):
                a['outcome'] = 'partial'
            elif any(s == 'abandoned' for s in sts):
                a['outcome'] = 'abandoned'
            else:
                a['outcome'] = 'failed'
        if a['outcome'] is not None:
            a['finishedAt'] = self.clock.tick()
        if zid == self.zone_id:
            self.zone_serial = serial
        return self

    def cleanup_result(self, run, sid, status, protocol='as2', effect='applied'):
        self.cleanup.append({'runId': run, 'serverId': sid, 'status': status, 'protocol': protocol,
                             'effect': effect if protocol == 'as2' and status in ('ok', 'partial', 'rejected', 'unknown') else None,
                             'fenceDecision': 'accept' if protocol == 'as2' and status in ('ok', 'partial', 'rejected', 'unknown') else None,
                             'fenceCode': None,
                             'servedAbsentCount': 0 if status in ('ok', 'partial') else None,
                             'servedStillCount': 0 if status in ('ok', 'partial') else None,
                             'servedUnknownCount': (1 if status == 'partial' else 0) if status in ('ok', 'partial') else None,
                             'finishedAt': None if status == 'sending' else self.clock.tick()})
        return self

    def reactivate(self, sid, cs):
        self.react.setdefault(sid, []).append(cs)
        return self

    def zone(self, head_rev=None, head_content=None, changed=0, current=None, bind_dirty=0, head_hash=None):
        if head_rev is None:
            self.head = None
        else:
            self.head = {'revisionNo': head_rev, 'hash': head_hash or content_hash(head_content), 'tracking': 'tracked',
                         'deletedAt': None}
        self.changed = changed
        self.current = content_hash(current) if current is not None else (self.head['hash'] if self.head else None)
        self.bind_dirty = bind_dirty
        return self

    # ------------------------------------------------------------------ Rohfakten
    def raw(self):
        z = self.zone_id
        server_name = SERVER_NAMES
        targets = [{'serverId': s, 'name': server_name[s], 'nameSource': 'current', 'isMaster': s == 1}
                   for s in sorted(self.targets)]
        inactive = [{'serverId': s, 'name': server_name[s], 'nameSource': 'current', 'isMaster': False}
                    for s in sorted(self.inactive)]
        attempts = [{k: v for k, v in a.items() if k != 'zoneId'} for a in sorted(self.attempts, key=lambda a: a['id'])
                    if a['zoneId'] == z]
        my_ids = {a['id'] for a in attempts}
        atargets = [{k: v for k, v in t.items() if k != 'zoneId'}
                    for t in sorted(self.atargets, key=lambda t: (t['attemptId'], t['serverId'])) if t['attemptId'] in my_ids]
        verification = [v for (zid, sid), v in sorted(self.ver.items()) if zid == z]
        name_ver = [v for (zid, sid), v in sorted(self.ver.items()) if zid != z]
        by_attempt = {a['id']: a for a in self.attempts}
        name_targets = [{'attemptId': t['attemptId'], 'runId': by_attempt[t['attemptId']]['runId'], 'zoneId': t['zoneId'],
                         'serverId': t['serverId'], 'soaSerial': by_attempt[t['attemptId']]['soaSerial'],
                         'fileHash': by_attempt[t['attemptId']]['fileHash'], 'zoneSync': t['zoneSync'],
                         'zoneProtocol': t['zoneProtocol'], 'sameZone': t['zoneId'] == z}
                        for t in sorted(self.atargets, key=lambda t: (t['attemptId'], t['serverId']))] + self.extra_nt
        # Cleanup nur zugewiesene Server ab dem kleinsten Beobachtungsschlüssel (wie der Leser)
        assigned = sorted(self.targets + self.inactive)
        keys = []
        for s in assigned:
            o = self.ver.get((z, s))
            keys.append(0 if o is None else (o['lastRunId'] or 0))
        bound = min(keys) if keys else 0
        cleanup = sorted([c for c in self.cleanup if c['serverId'] in assigned and c['runId'] >= bound],
                         key=lambda c: (c['runId'], c['serverId']))
        run_ids = set(a['runId'] for a in attempts) | set(c['runId'] for c in cleanup) \
            | set(v['lastRunId'] for v in verification if v['lastRunId']) \
            | set(v['verifiedRunId'] for v in verification if v['verifiedRunId'])
        runs = {str(r): self.runs[r] for r in sorted(run_ids) if r in self.runs}
        refs = sorted(self.refs, key=lambda r: r['id'])
        return {
            'zoneId': z, 'readAt': '2026-12-07 12:00:00.000000', 'deleted': False,
            'zone': {'id': z, 'name': self.name, 'normName': self.name, 'changed': self.changed,
                     'soaSerial': self.zone_serial, 'deletedAt': None},
            'head': self.head, 'currentHash': self.current, 'bindDirty': self.bind_dirty,
            'targets': targets, 'inactiveAssignments': inactive, 'attempts': attempts, 'attemptTargets': atargets,
            'runs': runs, 'verification': verification, 'serialRefs': refs, 'epoch': self.epoch,
            'runMarkers': sorted(self.markers), 'nameTargets': name_targets,
            'reactivations': {str(k): sorted(v) for k, v in sorted(self.react.items()) if k in assigned},
            'cleanup': cleanup, 'nameVerification': name_ver,
        }


# ---------------------------------------------------------------------- gemeinsame Bausteine
S_X = 2026120101      # Serial des Basisstands X (Lauf 60)
S_Y = 2026120201      # Serial eines Folgestands Y (Lauf 61)
S_Z = 2026120301      # Serial eines dritten Stands Z (Lauf 62/63)

OK = {'zs': 'ok'}


def ok_check(prev_serial=None, prev_content=None):
    d = {'zs': 'ok', 'check': 'accept'}
    if prev_serial is not None:
        d.update({'check_file': prev_serial, 'check_served': prev_serial,
                  'check_hash': file_hash(prev_content, prev_serial) if prev_content else None})
    return d


def base(targets=(1, 2), epoch_run=50, marker60=True, inactive=()):
    """AS5-Normalfall: Epoche an Lauf 50 (erster AS5-Lauf, Laufmarke), Lauf 60 veröffentlicht X (Revision 5) auf
    alle Ziele: intent, agent_check accept, conf_sync verified (gespiegelt)."""
    s = Scn(targets, inactive)
    if epoch_run is not None:
        s.run(epoch_run, marker=True)
        s.epoch_at(epoch_run)
    s.run(60, marker=marker60)
    s.publish(60, 600, 'X', S_X, {t: ok_check() for t in targets}, rev=5)
    s.zone(5, 'X', 0)
    return s
