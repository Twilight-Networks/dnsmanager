# -*- coding: utf-8 -*-
"""Schreibt tests/sync_state_vectors.json (deterministisch, LF, UTF-8) aus built_vectors.json."""
import json, sys, hashlib, collections
from vectors import PUB_T, PUB_Z

V = json.load(open('built_vectors.json', encoding='utf-8'))

T_RULES = ['T1', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'T9', 'T10', 'T11', 'T12', 'T13a', 'T13', 'T13b', 'T13c',
           'T13d', 'T13e', 'T14', 'T15', 'T16']
Z_RULES = ['Z0', 'Z1', 'Z2', 'Z3', 'Z5', 'Z4', 'Z6', 'Z7', 'Z8', 'Z9', 'Z10', 'Z11', 'Z12']

RULE_CATALOG = {
    'T1': ['unknown', ['publish_in_progress', 'publish_interrupted']], 'T2': ['never_confirmed', ['never_published_to_target']],
    'T3': ['unknown', ['reference_incomplete']], 'T4': ['unknown', ['server_reactivated']],
    'T5': ['unknown', ['legacy_only', 'no_observation']], 'T6': ['unknown', ['observation_outdated', 'stale_rejection']],
    'T7': ['unknown', ['cleanup_after_observation']], 'T8': ['unknown', ['observation_unmirrored']],
    'T9': ['unknown', ['observation_unknown:*']], 'T10': ['unknown', ['served_file_unknown']], 'T11': ['differs', ['not_served']],
    'T12': ['differs', ['serial_differs']], 'T13a': ['unknown', ['contradicting_evidence', 'ambiguous_file_match']],
    'T13': ['differs', ['unknown_file']], 'T13b': ['unknown', ['contradicting_evidence']],
    'T13c': ['unknown', ['serial_decision_conflict']], 'T13d': ['unknown', ['pre_epoch_evidence']],
    'T13e': ['unknown', ['reference_incomplete']], 'T14': ['in_sync', [None]], 'T15': ['content_equal', ['serial_divergent']],
    'T16': ['behind', ['older_publication']],
    'Z0': ['deleted', ['deleted']], 'Z1': ['unknown', ['publish_in_progress', 'publish_interrupted']], 'Z2': ['unknown', ['no_head']],
    'Z3': ['unknown', ['unrecorded_change']], 'Z5': ['unknown', ['no_targets']], 'Z4': ['unverified', ['never_published']],
    'Z6': ['unknown', ['<Grund des Ziels>']], 'Z7': ['partial', ['targets_diverge', 'serial_divergent']],
    'Z8': ['unknown', ['published_without_revision']], 'Z9': ['synced', [None]], 'Z10': ['pending_clean', ['pending']],
    'Z11': ['unknown', ['pending_flag_only']], 'Z12': ['unknown', ['head_differs_without_pending']],
}

header = {
    'contract': 'sync-state-v1',
    'description': ('Normative Testvektoren der Synchronisationsbewertung H3c2 (docs/ARCHITECTURE_HISTORY.md Abschnitte 5o '
                    'und 5p): ZoneSyncEvaluator (Ziel- und Zonenmatrix, P, Rückstände, Hinweise) und SyncViewPolicy '
                    '(rollenbezogene Projektion). Erwartungen sind fachlich festgelegt und unabhängig von einer '
                    'Implementierung; die Datei ist an ihre SHA-256-Prüfsumme gebunden (Abschnitt 5p).'),
    'facts': ('facts entspricht ZoneSyncFacts::toArray() (H3c1, Stand 6632e96): Rohfakten wie ZoneSyncReadService; die '
              'abgeleiteten Teile (runs.as5Marker/epochPosition, verification.mirrorRefId, conflicts, referenceGaps, '
              'adminRefIds, matches, nameVerification) wurden mit ZoneSyncFacts::derive() des Stands 6632e96 berechnet. '
              'JSON-Objekte mit Zahlenschlüsseln (runs, matches, reactivations) sind nach Server- bzw. Lauf-ID '
              'geschlüsselt. Aktuelle Zone 12 (sync.test), frühere Zone 7 desselben Namens, Server 1–3.'),
    'expect': ('zone {rule, state, reason (intern), publicReason}; targets in Reihenfolge der Server-ID {serverId, rule, '
               'state, reason (intern), publicReason, evidenceAttemptId (= S_t, nur bei T13b–T16, sonst null)}; p '
               '(P-Vertrag oder null); residues {serverId, kind} nach Server-ID; hints {serverId, hint}. rule ist die '
               'erste zutreffende Regel (First-Match in der Reihenfolge ruleOrder).'),
    'projection': ('Nur bei ausgewählten Vektoren: vollständige erwartete Ausgabe von getZoneSync() je Rolle (admin, '
                   'zoneadmin; null = keine Information). Platzhalter <sealed:run:N> = versiegelter Laufverweis '
                   '(HistoryRefSealer, Zweck des Publish-Laufs, feste Länge 395 Zeichen), der für denselben Akteur und '
                   'dieselbe Sitzung den Lauf N öffnet. Andere Rollen und deaktivierte Konten erhalten null.'),
    'ruleOrder': {'target': T_RULES, 'zone': Z_RULES},
    'catalog': {
        'targetStates': ['in_sync', 'content_equal', 'behind', 'differs', 'unknown', 'never_confirmed'],
        'zoneStates': ['synced', 'pending_clean', 'partial', 'unknown', 'unverified', 'deleted'],
        'publicTargetReasons': {k: v for k, v in PUB_T.items() if k is not None},
        'publicTargetReasonPrefix': {'observation_unknown:': 'verification_failed'},
        'publicZoneReasons': {k: v for k, v in PUB_Z.items() if k is not None},
        'publicFallbackReason': 'verification_pending',
        'residueKinds': ['residue', 'residue_inactive_server', 'residue_unknown', 'residue_inactive_unobserved'],
        'ruleCatalog': RULE_CATALOG,
        'hints': ['fence_would_reject'],
    },
}

order = {r: i for i, r in enumerate(T_RULES)}


def compact(o):
    return json.dumps(o, ensure_ascii=False, separators=(', ', ': '))


def emit_value(o, ind, depth, out, key=None):
    pad = ' ' * ind
    # Zeilen (Listen von Objekten) und kleine Objekte kompakt
    if isinstance(o, list):
        if not o:
            out.append('[]'); return
        if all(not isinstance(x, (dict, list)) for x in o):
            out.append(compact(o)); return
        out.append('[\n')
        for i, x in enumerate(o):
            out.append(pad + ' ')
            if depth >= 4 or (isinstance(x, dict) and depth >= 3 and key not in ('vectors',)):
                out.append(compact(x))
            else:
                emit_value(x, ind + 1, depth + 1, out)
            out.append(',\n' if i < len(o) - 1 else '\n')
        out.append(pad + ']')
        return
    if isinstance(o, dict):
        if not o:
            out.append('{}'); return
        if depth >= 5 or (depth == 4 and key not in ('admin', 'zoneadmin', 'runs', 'matches', 'reactivations'))                 or (depth >= 3 and key in ('zone', 'head', 'epoch', 'p')):
            out.append(compact(o)); return
        out.append('{\n')
        items = list(o.items())
        for i, (k, v) in enumerate(items):
            out.append(pad + ' ' + json.dumps(k, ensure_ascii=False) + ': ')
            emit_value(v, ind + 1, depth + 1, out, k)
            out.append(',\n' if i < len(items) - 1 else '\n')
        out.append(pad + '}')
        return
    out.append(json.dumps(o, ensure_ascii=False))


doc = dict(header)
doc['vectors'] = V
parts = []
emit_value(doc, 0, 0, parts)
text = ''.join(parts) + '\n'
# Rundlauf: identischer Inhalt
assert json.loads(text) == json.loads(json.dumps(doc))
path = sys.argv[1]
open(path, 'w', encoding='utf-8', newline='\n').write(text)
print(path, len(text.encode()), 'Bytes', text.count('\n'), 'Zeilen', hashlib.sha256(text.encode()).hexdigest())
cov_t = collections.Counter(); cov_z = collections.Counter()
for v in V:
    for t in v['expect']['targets']:
        cov_t[t['rule']] += 1
    cov_z[v['expect']['zone']['rule']] += 1
print('Zielregeln:', {r: cov_t[r] for r in T_RULES})
print('Zonenregeln:', {r: cov_z[r] for r in Z_RULES})
print('mit Projektion:', sum(1 for v in V if 'projection' in v))
