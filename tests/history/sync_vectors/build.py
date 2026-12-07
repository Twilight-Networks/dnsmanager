# -*- coding: utf-8 -*-
"""Baut tests/sync_state_vectors.json: Fakten = Rohfakten + derive() (H3c1, auf ns1 berechnet), Erwartungen aus vectors.py
(handgeschrieben). check_model dient nur der Konsistenzprüfung (Abweichungen ⇒ Abbruch, manuelle Klärung)."""
import json, sys, hashlib
import vectors
try:
    from check_model import evaluate   # nur lokale Konsistenzprüfung (nicht versioniert)
except ImportError:
    evaluate = None

KEYS = ['zoneId', 'readAt', 'deleted', 'zone', 'head', 'currentHash', 'bindDirty', 'targets', 'inactiveAssignments',
        'attempts', 'attemptTargets', 'runs', 'verification', 'serialRefs', 'epoch', 'runMarkers', 'nameTargets',
        'conflicts', 'referenceGaps', 'adminRefIds', 'matches', 'reactivations', 'cleanup', 'nameVerification']
derived = json.load(open('derived.json', encoding='utf-8'))


def obj(x):
    return {} if x == [] else x


def full_facts(v):
    raw = v['facts'] if v['facts'] is not None else v['scn'].raw()
    if raw['deleted']:
        return {k: raw[k] for k in KEYS}
    d = derived[v['id']]
    f = dict(raw)
    f['runs'] = obj(d['runs'])
    f['verification'] = d['verification']
    f['conflicts'] = d['conflicts']
    f['referenceGaps'] = d['referenceGaps']
    f['adminRefIds'] = d['adminRefIds']
    f['matches'] = obj(d['matches'])
    f['nameVerification'] = d['nameVerification']
    f['runs'] = obj(f['runs'])
    f['reactivations'] = obj(f['reactivations'])
    return {k: f[k] for k in KEYS}


def p_details(facts, attempt_id):
    a = next(x for x in facts['attempts'] if x['id'] == attempt_id)
    tids = [t['serverId'] for t in facts['targets']]
    obs = [v['lastObservedAt'] for v in facts['verification'] if v['serverId'] in tids]
    return {'attemptId': a['id'], 'runId': a['runId'], 'revisionBasis': a['revisionBasis'],
            'revisionNo': a['revisionNo'] if a['revisionBasis'] == 'head' else None, 'contentHash': a['contentHash'],
            'renderHash': a['renderHash'], 'fileHash': a['fileHash'], 'soaSerial': a['soaSerial'], 'observedAt': min(obs)}


SEALED_RUN = '<sealed:run:%d>'


def projection(v, facts, exp, role):
    """Erwartete öffentliche Ausgabe nach dem Feldvertrag (Abschnitt 5p) – aus den handgeschriebenen Erwartungen."""
    tb = {'basis': 'db_wallclock', 'zone': None, 'zoneVerified': False}
    if facts['deleted']:
        if role != 'admin':
            return None
        return {'zoneId': facts['zoneId'], 'zoneName': facts['zone']['name'], 'deleted': True,
                'deletedAt': facts['zone']['deletedAt'], 'state': 'deleted', 'reason': 'deleted',
                'readAt': facts['readAt'], 'timeBasis': tb}
    z = exp['zone']
    out = {'zoneId': facts['zoneId'], 'zoneName': facts['zone']['name'], 'deleted': False, 'state': z['state'],
           'reason': z['publicReason'], 'changed': facts['zone']['changed'], 'bindDirty': facts['bindDirty']}
    if role == 'admin':
        out.update({'rule': z['rule'], 'reasonInternal': z['reason']})
    p = exp['p']
    if p is None:
        out['published'] = None
    else:
        out['published'] = {'revisionNo': p['revisionNo'], 'contentHash': p['contentHash'], 'soaSerial': p['soaSerial'],
                            'observedAt': p['observedAt'], 'runRef': SEALED_RUN % p['runId']}
        if role == 'admin':
            out['published'].update({'attemptId': p['attemptId'], 'runId': p['runId'], 'revisionBasis': p['revisionBasis'],
                                     'renderHash': p['renderHash'], 'fileHash': p['fileHash']})
    names = {t['serverId']: t['name'] for t in facts['targets']}
    ver = {x['serverId']: x for x in facts['verification']}
    tl = []
    for t in exp['targets']:
        sid = t['serverId']
        o = ver.get(sid)
        row = {'serverId': sid, 'serverName': names[sid], 'nameSource': 'current', 'state': t['state'],
               'reason': t['publicReason'], 'observedAt': o['lastObservedAt'] if o else None}
        if role == 'admin':
            row.update({'rule': t['rule'], 'reasonInternal': t['reason'], 'evidenceAttemptId': t['evidenceAttemptId'],
                        'lastState': o['lastState'] if o else None, 'lastMethod': o['lastMethod'] if o else None,
                        'observationOrderKey': o['lastRunId'] if o else None,
                        'observationOrderBasis': ({'conf_sync': 'publish_run', 'cleanup': 'cleanup_run'}.get(o['lastMethod'], 'monitoring_watermark')) if o else None,
                        'fenceWouldReject': any(h['serverId'] == sid and h['hint'] == 'fence_would_reject' for h in exp['hints'])})
        tl.append(row)
    out['targets'] = tl
    rl = []
    for r in exp['residues']:
        o = ver.get(r['serverId'])
        ia = {x['serverId']: x['name'] for x in facts['inactiveAssignments']}
        row = {'serverId': r['serverId'], 'serverName': o['serverName'] if o else ia[r['serverId']],
               'nameSource': 'observation' if o else 'current', 'kind': r['kind']}
        rl.append(row)
    out['residues'] = rl
    out['readAt'] = facts['readAt']
    out['timeBasis'] = tb
    return out


def main():
    out_vectors = []
    bad = 0
    for v in vectors.V:
        facts = full_facts(v)
        exp = json.loads(json.dumps(v['expect']))
        if exp['p'] is not None:
            exp['p'] = p_details(facts, exp['p']['attemptId'])
        if evaluate is None:
            m = None
        else:
            m = evaluate(facts)
        got_t = {sid: r for sid, r in m['targets'].items()} if m is not None else None
        want_t = {t['serverId']: (t['rule'], t['state'], t['reason'], t['evidenceAttemptId']) for t in exp['targets']}
        want_z = (exp['zone']['rule'], exp['zone']['state'], exp['zone']['reason'])
        diffs = []
        if m is None:
            got_t = want_t
            m = {'zone': want_z, 'p': exp['p']['attemptId'] if exp['p'] else None, 'residues': exp['residues'], 'hints': exp['hints']}
        if got_t != want_t:
            diffs.append('targets model=%s expected=%s' % (got_t, want_t))
        if m['zone'] != want_z:
            diffs.append('zone model=%s expected=%s' % (m['zone'], want_z))
        if m['p'] != (exp['p']['attemptId'] if exp['p'] else None):
            diffs.append('p model=%s expected=%s' % (m['p'], exp['p'] and exp['p']['attemptId']))
        if m['residues'] != exp['residues']:
            diffs.append('residues model=%s expected=%s' % (m['residues'], exp['residues']))
        if m['hints'] != exp['hints']:
            diffs.append('hints model=%s expected=%s' % (m['hints'], exp['hints']))
        if diffs:
            bad += 1
            print('ABWEICHUNG', v['id'])
            for d in diffs:
                print('   ', d)
        entry = {'id': v['id'], 'rules': v['rules'], 'refs': v['refs'], 'title': v['title'], 'rationale': v['rationale'],
                 'facts': facts, 'expect': exp}
        if v['id'] in vectors.PROJECTION_IDS:
            entry['projection'] = {'admin': projection(v, facts, exp, 'admin'), 'zoneadmin': projection(v, facts, exp, 'zoneadmin')}
        out_vectors.append(entry)
    print('Vektoren:', len(out_vectors), 'Abweichungen:', bad)
    if bad and '--force' not in sys.argv:
        sys.exit(1)
    return out_vectors


if __name__ == '__main__':
    vs = main()
    json.dump(vs, open('built_vectors.json', 'w', encoding='utf-8', newline='\n'), ensure_ascii=False, indent=1)
