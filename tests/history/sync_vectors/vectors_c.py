# -*- coding: utf-8 -*-
# Teil 3 der Vektoren (Nachbesserung nach dem Review von PR #116: A1–A5)


def ref_of(s, source, attempt):
    return next(r for r in s.refs if r['source'] == source and r['attemptId'] == attempt)


# ============================================================================ A1 – historische Beobachtungen
s = Scn((1,)).run(50).epoch_at(50)
s.observe(1, 'zone_verify', 58, 'verified', None, S_W, S_W, file_hash('V', S_W), zone_id=7, mirror=False)
s.run(60).publish(60, 600, 'X', S_X, {1: ok_check()}, rev=5).zone(5, 'X', 0)
vec('B1-historic-older', ['T14', 'Z9'], ['B1', 'R2', 'A1'], 'Nicht gespiegelte Beobachtung der früheren Zone 7: Laufschlüssel 58 < 60 UND gespeicherter Zeitpunkt vor O_t',
    'Beide Ordnungsmerkmale belegen übereinstimmend die Lage vor O_t ⇒ Lücke mit Beobachtungsbezug überwunden ⇒ in_sync.',
    s, [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600))

s = Scn((1,)).run(50).epoch_at(50)
s.observe(1, 'zone_verify', 61, 'verified', None, S_W, S_W, file_hash('V', S_W), zone_id=7, mirror=False)
s.run(60).publish(60, 600, 'X', S_X, {1: ok_check()}, rev=5).zone(5, 'X', 0)
vec('B1-historic-time-only', ['T3', 'Z6'], ['B1', 'R2', 'A1'], 'Historische Beobachtung mit früherem Zeitpunkt, aber Laufschlüssel 61 > last_run_id 60',
    'Wanduhrzeit allein ist kein Ordnungsnachweis; widersprüchliche Merkmale ⇒ T3.',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))

# ============================================================================ A2 – schreibbezogene Lücken und idempotenter accept
s = base(targets=(1,)).run(61).publish(61, 610, 'Y', S_Y, {1: {'zs': 'ok', 'check': 'loss', 'conf': 'failed'}}, rev=6)
s.admin_refs(1, 61, S_Y, S_Y).run(62)
s.publish(62, 620, 'Y', S_Y, {1: dict(ok_check(S_Y, 'Y'), effect='unchanged')}, rev=6).zone(6, 'Y', 0)
vec('B1-idempotent-gap', ['T13e', 'Z6'], ['B1', 'A2'], 'Berichtsverlust in Lauf 61; Lauf 62 überträgt idempotent (gleiche Serial, gleicher Inhalt, accept)',
    'Ein idempotenter accept belegt keine neuere Serial gegenüber dem vorgefundenen Stand ⇒ die schreibbezogene Lücke ist nicht überwunden ⇒ T13e. (Gegenfall mit neuerer Serial: B1-loss-overcome; idempotenter Nachweis ohne Lücke: T13a3.)',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 620)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,)).run(61).publish(61, 610, 'Y', S_Y, {1: {'zs': 'ok', 'check': 'loss', 'conf': 'failed'}}, rev=6)
s.admin_refs(1, 61, S_Y, S_Y).run(62).publish(62, 620, 'Z', S_Z, {1: ok_check()}, rev=7).zone(7, 'Z', 0)
vec('B1-absent-overcome', ['T14', 'Z9'], ['B1', 'A2'], 'Berichtsverlust in Lauf 61; Lauf 62 findet Datei fehlend und Zone nicht ausgeliefert vor (nachgewiesene Abwesenheit)',
    'file_state missing und served_state not_auth sind nachgewiesene Abwesenheit ⇒ Neuheitsnachweis erfüllt ⇒ überwunden ⇒ in_sync.',
    s, [IN_SYNC(1, 620)], Z('Z9', 'synced'), P(620))

s = base(targets=(1,)).run(61).publish(61, 610, 'Y', S_Y, {1: {'zs': 'ok', 'check': 'loss', 'conf': 'failed'}}, rev=6)
s.admin_refs(1, 61, S_Y, S_Y).run(62)
s.publish(62, 620, 'Z', S_Z, {1: {'zs': 'ok', 'check': 'accept', 'check_file_state': 'invalid', 'check_served': S_Y}}, rev=7).zone(7, 'Z', 0)
vec('B1-undeterminable-file', ['T13e', 'Z6'], ['B1', 'A2'], 'Wie B1-absent-overcome, aber vorgefundene Datei ungültig (Serial nicht bestimmbar, Reparaturpfad)',
    'Ein nicht bestimmbarer Wert ist keine Abwesenheit ⇒ kein Neuheitsnachweis ⇒ Lücke nicht überwunden ⇒ T13e.',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 620)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

# ============================================================================ A3 – Identität und Vollständigkeit des Nachweises
s = base(targets=(1,))
ref_of(s, 'agent_check', 600)['runKey'] = 59
vec('A3-check-wrong-run', ['T13e', 'Z6'], ['A3'], 'agent_check des maßgeblichen Versuchs mit abweichendem Laufschlüssel',
    'Widersprüchlicher Bezug ist kein positiver Nachweis ⇒ T13e.',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 600)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,))
r = ref_of(s, 'agent_check', 600)
r['zoneId'], r['sameZone'] = 7, False
vec('A3-check-wrong-zone', ['T13e', 'Z6'], ['A3'], 'agent_check des maßgeblichen Versuchs mit fremder Zonen-ID',
    'Widersprüchlicher Bezug ⇒ T13e.',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 600)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,))
r = ref_of(s, 'agent_check', 600)
r['id'], r['recordedAt'] = 1500, '2026-12-01 09:00:00.000000'
vec('A3-check-after-mirror', ['T13e', 'Z6'], ['A3'], 'agent_check erst nach der Spiegelzeile M_t gespeichert',
    'Der Nachweis muss nachweislich vor der maßgeblichen Beobachtung liegen ⇒ T13e.',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 600)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,))
s.refs.remove(ref_of(s, 'intent', 600))
vec('A3-no-intent', ['T13e', 'Z6'], ['A3', 'E150'], 'Maßgeblicher AS5-Versuch ohne intent-Zeile',
    'AS5 schreibt vor jedem zone_sync ein intent; ohne intent ist der Schreibvertrag verletzt ⇒ T13e.',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 600)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,)).run(61, kind='all')
s.ref('loss', 1, 60, 600, 1, reason='report_not_stored')
s.monitor(61, 1, 'verified', 'X', S_X)
vec('A3-check-and-loss', ['T13e', 'Z6'], ['A3'], 'agent_check und Verlustmarke für denselben Versuch und Server',
    'Widersprüchliche Mehrfachreferenz (Abschluss und Verlust) ⇒ kein positiver Nachweis ⇒ T13e.',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 600)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,))
s.observe(1, 'zone_verify', 60, 'verified', None, S_X, S_X, file_hash('X', S_X), mirror=False, at='2026-12-01 08:00:30.000000')
vec('A3-no-mirror-time', ['T13e', 'Z6'], ['A3', 'B1'], 'Ungespiegelte aktuelle Beobachtung mit gespeichertem Zeitpunkt vor der Epoche, maßgeblicher Versuch nach der Epoche',
    'Widersprüchliche Zeitangabe umgeht T8; ein positiver AS5-Nachweis setzt M_t voraus ⇒ T13e.',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 600)], Z('Z6', 'unknown', target_reason='reference_incomplete'))


def late_conflict_scn(before):
    s = base(targets=(1,))
    s.run(61).publish(61, 610, 'Y', S_X, {1: {'zs': 'ok', 'check': 'defer', 'conf': 'failed'}}, rev=6)

    def conflict():
        s.ref('agent_check', 1, 61, 610, 0, decision='would_reject', code='serial_conflict', file_state='valid',
              served_state='served', file_serial=S_X, served_serial=S_X)
    if before:
        conflict()
    s.run(63).publish(63, 630, 'Z', S_Z, {1: dict(ok_check(S_X, 'Y'), conf='failed')}, rev=7)
    if not before:
        conflict()
    s.monitor(63, 1, 'verified', 'Z', S_Z).zone(7, 'Z', 0)
    return s


vec('KR-late-conflict', ['T13c', 'Z6'], ['KR', 'A3'], 'Verspätet gespeicherter Konflikt (order_certain = 0) nach dem agent_check des auflösenden Versuchs',
    'Die Konfliktzeile ist gegenüber dem accept nicht nachweislich früher ⇒ keine Auflösung ⇒ T13c.',
    late_conflict_scn(False), [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 630)],
    Z('Z6', 'unknown', target_reason='serial_decision_conflict'))
vec('KR-late-conflict-before', ['T14', 'Z9'], ['KR', 'A3'], 'Wie KR-late-conflict, aber Konfliktzeile vor dem agent_check des auflösenden Versuchs gespeichert',
    'KR1–KR4 erfüllt, Neuheitsnachweis erfüllt, schreibbezogene Lücke vor dem Lauf von S_t ⇒ in_sync.',
    late_conflict_scn(True), [IN_SYNC(1, 630)], Z('Z9', 'synced'), P(630))

s = a1_base().run(63).publish(63, 630, 'Z', S_Z, {1: ok_check(S_X, 'Y')}, rev=7).zone(7, 'Z', 0)
ref_of(s, 'agent_check', 630)['runKey'] = 62
vec('KR-unbound-resolver', ['T13c', 'Z6'], ['KR1', 'A3'], 'Auflösender accept mit abweichendem Laufschlüssel',
    'KR1 verlangt einen eindeutig an S_t gebundenen agent_check ⇒ keine Auflösung ⇒ T13c.',
    s, [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 630)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))


def a1_file(file_state):
    s = base(targets=(1,))
    sp = {'zs': 'ok', 'check': 'would_reject', 'check_code': 'serial_conflict', 'check_served': S_X}
    if file_state:
        sp['check_file_state'] = file_state
    s.run(61).publish(61, 610, 'Y', S_X, {1: sp}, rev=6)
    s.run(63).publish(63, 630, 'Z', S_Z, {1: ok_check(S_X, 'Y')}, rev=7).zone(7, 'Z', 0)
    return s


vec('KR-undeterminable', ['T13c', 'Z6'], ['KR2', 'A3'], 'Konfliktzeile mit nicht bestimmbarer Datei-Serial (Datei ungültig), Z newer als neue und ausgelieferte Serial',
    'Ein nicht bestimmbarer Wert ist kein bekannter fehlender Wert ⇒ KR2 nicht vollständig prüfbar ⇒ T13c.',
    a1_file('invalid'), [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 630)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))
vec('KR-known-absent', ['T14', 'Z9'], ['KR2', 'A3'], 'Konfliktzeile mit nachgewiesen fehlender Datei (missing), Z newer als neue und ausgelieferte Serial',
    'missing ist nachgewiesene Abwesenheit (kein Wert zu vergleichen) ⇒ KR erfüllt ⇒ in_sync.',
    a1_file(None), [IN_SYNC(1, 630)], Z('Z9', 'synced'), P(630))

# ============================================================================ A4 – gleicher Laufschlüssel
s = base(targets=(1,))
s.ref('monitoring', 1, 60, None, 0, obs='verified', file_serial=S_X, served_serial=S_X, file_hash=file_hash('X', S_X))
s.monitor(60, 1, 'verified', 'X', S_X)
vec('A4-same-key-monitoring', ['T14', 'Z9'], ['B1', 'A4'], 'Ungeordnete Monitoring-Beobachtung W = 60, danach geordnete Monitoring-Beobachtung mit demselben W',
    'Beide Zeilen stammen nachweislich aus dem Monitoring; Zyklen sind über den Advisory-Lock dnsmanager_monitoring (Messung und Speicherung) serialisiert, die Referenz-ID ordnet sie ⇒ vor O_t ⇒ überwunden.',
    s, [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600))

s = base(targets=(1,))
s.ref('loss', 1, 60, None, 0, reason='monitoring_not_stored')
s.monitor(60, 1, 'verified', 'X', S_X)
vec('A4-same-key-monitoring-loss', ['T14', 'Z9'], ['B1', 'A4'], 'Verlustmarke monitoring_not_stored W = 60, danach geordnete Monitoring-Beobachtung mit demselben W',
    'Grund monitoring_not_stored stammt nur aus dem Monitoring-Zyklus ⇒ Nachordnung belegt ⇒ überwunden.',
    s, [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600))

s = base(targets=(1,))
s.ref('loss', 1, 60, None, 1, reason='observation_not_stored')
s.monitor(60, 1, 'verified', 'X', S_X)
vec('A4-same-key-ambiguous-loss', ['T3', 'Z6'], ['B1', 'A4'], 'Verlustmarke observation_not_stored ohne Versuchsbezug W = 60, danach geordnete Monitoring-Beobachtung mit demselben W',
    'Ohne Versuchsbezug kann die Marke aus dem Monitoring oder einem Cleanup stammen; die Nachordnung ist bei gleichem Schlüssel nicht belegt ⇒ T3 (bis zu einer Beobachtung mit höherem Schlüssel).',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))

import os as _os3
exec(open(_os3.path.join(_os3.path.dirname(_os3.path.abspath(__file__)), 'vectors_d.py'), encoding='utf-8').read())
