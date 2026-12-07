# -*- coding: utf-8 -*-
# Teil 4 der Vektoren (abschließende Präzisierungen der Freigabe Phase B: B1 verspätete schreibbezogene Lücken,
# B2 Beobachtungsverluste mit Versuchs-ID)

s = base(targets=(1,)).run(61).publish(61, 610, 'Y', S_Y, {1: {'zs': 'ok', 'check': 'loss', 'conf': 'failed'}}, rev=6)
s.admin_refs(1, 61, S_Y, S_Y).run(62).publish(62, 620, 'Z', S_Z, {1: ok_check(S_Y, 'Y')}, rev=7).zone(7, 'Z', 0)
s.move_ref_after(ref_of(s, 'loss', 610), ref_of(s, 'agent_check', 620))
vec('B1-loss-late', ['T13e', 'Z6'], ['B1', 'P-B1'], 'Wie B1-loss-overcome, aber die Verlustmarke aus Lauf 61 wird erst nach dem accept von 620 (vor M_t) gespeichert',
    'Lücke liegt vor O_t (kein T3), aber nicht nachweislich vor dem agent_check von S_t (refId größer) ⇒ trotz kleinerer Lauf-ID und N nicht überwunden ⇒ T13e, kein P.',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 620)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = Scn((1,)).run(50).epoch_at(50).run(60)
s.publish(60, 600, 'X', S_X, {1: {'zs': 'ok', 'check': 'accept', 'conf': 'ok', 'verify': None}}, rev=5)
s.ref('loss', 1, 60, 600, 1, reason='observation_not_stored')
s.zone(5, 'X', 0)
vec('B2-obs-loss-pending', ['T3', 'Z6'], ['B2'], 'Gebundener Abschluss (intent, accept), conf_sync-Beobachtung nicht gespeichert (observation_not_stored mit Versuchs-ID), keine Beobachtung',
    'Ohne M_t liegt die Lücke nicht vor dem letzten Versuch ⇒ T3; kein P.',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = Scn((1,)).run(50).epoch_at(50).run(60)
s.publish(60, 600, 'X', S_X, {1: {'zs': 'ok', 'check': 'accept', 'conf': 'ok', 'verify': None}}, rev=5)
s.ref('loss', 1, 60, 600, 1, reason='observation_not_stored')
s.run(61, kind='all').monitor(61, 1, 'verified', 'X', S_X).zone(5, 'X', 0)
vec('B2-obs-loss-observed', ['T14', 'Z9'], ['B2'], 'Wie B2-obs-loss-pending, danach geordnete Monitoring-Beobachtung W = 61 mit Hash und Serial von 600',
    'Reiner Beobachtungsverlust entwertet den gebundenen Abschluss nicht; die Lücke liegt vor O_t (Beobachtungsbezug) ⇒ in_sync, P = 600, synced.',
    s, [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600))
