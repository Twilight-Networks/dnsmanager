# -*- coding: utf-8 -*-
"""Vektoren H3c2 (Phase A). Erwartungen sind HANDGESCHRIEBEN (Regel, Zustand, Grund, Nachweisversuch, P, Rückstände);
der Generator ergänzt nur Faktenwerte (Hashes, Zeitpunkte) nachschlagend aus den Fakten."""
from lib import *

# Öffentliche Gründe (Vertrag, Abschnitt 5o Spalte „Grund öffentlich“; Z-Gründe: Vorschlag Phase A, Abschnitt 5p)
PUB_T = {
    'publish_in_progress': 'publication_running', 'publish_interrupted': 'publication_running',
    'never_published_to_target': 'never_published_to_target', 'reference_incomplete': 'verification_pending',
    'server_reactivated': 'target_confirmation_pending', 'legacy_only': 'verification_pending',
    'no_observation': 'verification_pending', 'observation_outdated': 'verification_pending',
    'stale_rejection': 'verification_pending', 'cleanup_after_observation': 'verification_pending',
    'observation_unmirrored': 'verification_pending', 'served_file_unknown': 'verification_failed',
    'not_served': 'not_served', 'serial_differs': 'serial_mismatch', 'contradicting_evidence': 'verification_failed',
    'ambiguous_file_match': 'verification_failed', 'unknown_file': 'unknown_file',
    'serial_decision_conflict': 'verification_pending', 'pre_epoch_evidence': 'verification_pending',
    'serial_divergent': 'serial_divergent', 'older_publication': 'older_publication', None: None,
}
PUB_Z = {
    'publish_in_progress': 'publication_running', 'publish_interrupted': 'publication_running', 'no_head': 'no_head',
    'unrecorded_change': 'unrecorded_change', 'no_targets': 'no_targets', 'never_published': 'never_published',
    'targets_diverge': 'targets_diverge', 'serial_divergent': 'serial_divergent',
    'published_without_revision': 'published_without_revision', 'pending': 'pending',
    'pending_flag_only': 'pending_flag_only', 'head_differs_without_pending': 'head_differs_without_pending',
    'deleted': 'deleted', None: None,
}


def pub_t(reason):
    if reason is not None and reason.startswith('observation_unknown:'):
        return 'verification_failed'
    return PUB_T[reason]


def T(sid, rule, state, reason=None, ev=None):
    return {'serverId': sid, 'rule': rule, 'state': state, 'reason': reason, 'publicReason': pub_t(reason),
            'evidenceAttemptId': ev}


def Z(rule, state, reason=None, target_reason=None):
    """Z6: Grund des Ziels (intern und öffentlich wie beim Ziel)"""
    if rule == 'Z6':
        return {'rule': rule, 'state': state, 'reason': target_reason, 'publicReason': pub_t(target_reason)}
    return {'rule': rule, 'state': state, 'reason': reason, 'publicReason': PUB_Z[reason]}


IN_SYNC = lambda sid, ev: T(sid, 'T14', 'in_sync', None, ev)

V = []


def vec(vid, rules, refs, title, why, scn, targets, zone, p=None, residues=(), hints=(), projection=None, facts=None):
    V.append({'id': vid, 'rules': rules, 'refs': refs, 'title': title, 'rationale': why, 'scn': scn, 'facts': facts,
              'expect': {'zone': zone, 'targets': targets, 'p': p, 'residues': list(residues), 'hints': list(hints)},
              'projection': projection})


def P(attempt):
    return {'attemptId': attempt}


def two(f):
    return {1: dict(f), 2: dict(f)}


# ============================================================================ Grundfälle
s = base()
vec('SZ-BASE', ['T14', 'Z9'], ['P-Vertrag'], 'AS5-Normalfall: X auf beiden Zielen verifiziert, Head = X, changed = 0',
    'Vollständiger Nachweis je Ziel (Laufmarke, intent, agent_check accept, gespiegelte conf_sync-Beobachtung mit Hash und Serial von S_t = A_eff).',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z9', 'synced'), P(600))

# ============================================================================ SZ-B1 (verbindlich)
s = base().run(61).publish(61, 610, 'Y', S_Y, two({'zs': 'failed'}), rev=6).zone(6, 'Y', 1)
vec('SZ-B1', ['T14', 'Z10'], ['SZ-B1', 'P-Vertrag'], 'Lauf 60 verifiziert, Lauf 61 failed ⇒ P = Lauf 60, pending_clean',
    'Lauf 61 ist auf keinem Kanal möglicherweise wirksam (failed) und damit nicht relevant: R_t = 60 = last_run_id, A_eff = 600 = S_t. Ein sicher unwirksamer Versuch ändert P nicht.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z10', 'pending_clean', 'pending'), P(600))

s = base().run(61).publish(61, 610, 'Y', S_Y, two({'zs': 'unknown'}), rev=6).zone(6, 'Y', 1)
vec('SZ-B1b', ['T6', 'Z6'], ['SZ-B1', 'E77'], 'Wie SZ-B1, aber Timeout in Lauf 61 (zone_sync unknown)',
    'Timeout ⇒ unknown ⇒ möglicherweise wirksam und relevant: R_t = 61 > last_run_id = 60 ⇒ T6. Kein P; der Nachweis zu Lauf 60 ist entwertet, bis eine neuere Beobachtung vorliegt.',
    s, [T(1, 'T6', 'unknown', 'observation_outdated'), T(2, 'T6', 'unknown', 'observation_outdated')],
    Z('Z6', 'unknown', target_reason='observation_outdated'))

s = base().run(61).publish(61, 610, 'Y', S_Y, two({'zs': 'rejected', 'conf': 'rejected'}), rev=6).zone(6, 'Y', 1)
vec('SZ-B1c', ['T14', 'Z10'], ['SZ-B1'], 'Wie SZ-B1, aber Lauf 61 vom Agenten abgelehnt (agent_error, kein Fencing-/Serial-Code)',
    'rejected ⇒ Bestand unverändert; ohne Code stale_fence|stale_serial|serial_conflict|serial_undefined nicht relevant ⇒ P = 600 bleibt.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z10', 'pending_clean', 'pending'), P(600))

fence_rej = {'zs': 'rejected', 'zs_code': 'stale_fence', 'effect': 'none', 'fence': 'reject', 'fence_code': 'stale_fence',
             'conf': 'rejected', 'conf_code': 'stale_fence'}
s = base().run(61).publish(61, 610, 'Y', S_Y, two(fence_rej), rev=6).zone(6, 'Y', 1)
vec('SZ-B1d', ['T6', 'Z6'], ['SZ-B1', 'I-A4'], 'Wie SZ-B1, aber Lauf 61 mit stale_fence abgelehnt',
    'Abgelehnt mit Fencing-Code ⇒ relevant, aber nicht wirksam: R_t = 61 > last_run_id = 60 ⇒ T6 mit internem Grund stale_rejection (alle relevanten Versuche nach der Beobachtung sind nur abgelehnt).',
    s, [T(1, 'T6', 'unknown', 'stale_rejection'), T(2, 'T6', 'unknown', 'stale_rejection')],
    Z('Z6', 'unknown', target_reason='stale_rejection'))

s = base().run(61, status='abandoned').publish(61, 610, 'Y', S_Y, two({'zs': 'abandoned', 'conf': 'abandoned'}), rev=6).zone(6, 'Y', 1)
vec('SZ-B1e', ['T3', 'Z6'], ['SZ-B1', 'J6', 'B1'], 'Wie SZ-B1, aber Lauf 61 abgebrochen (J6: abandoned)',
    'abandoned ⇒ möglicherweise wirksam (T6 erfüllt), zusätzlich bleibt das intent des AS5-Laufs ohne Abschluss (Lücke open_intent nach M_t). T3 steht vor T6 ⇒ reference_incomplete.',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete'), T(2, 'T3', 'unknown', 'reference_incomplete')],
    Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base().run(61).publish(61, 610, 'Y', S_Y, {1: ok_check(S_X, 'X'), 2: {'zs': 'failed'}}, rev=6).zone(6, 'Y', 1)
vec('SZ-B1f', ['T14', 'Z7'], ['SZ-B1'], 'Teilverteilung: Lauf 61 auf Ziel 1 verifiziert, auf Ziel 2 failed',
    'Ziel 1 in_sync zu 610, Ziel 2 in_sync zu 600 (610 für Ziel 2 nicht relevant). Unterschiedliche S_t ⇒ Z7 serial_divergent, kein P.',
    s, [IN_SYNC(1, 610), IN_SYNC(2, 600)], Z('Z7', 'partial', 'serial_divergent'))

s = base().run(61).publish(61, 610, 'Y', S_Y, two(fence_rej), rev=6)
s.monitor(61, 1, 'verified', 'X', S_X).monitor(61, 2, 'verified', 'X', S_X).zone(6, 'Y', 1)
vec('SZ-B1g', ['T14', 'Z10'], ['SZ-B1', 'I-A4'], 'Wie SZ-B1d (stale_fence), danach geordnete Monitoring-Beobachtung W = 61 zeigt X',
    'Neuere Beobachtung (last_run_id = 61 = R_t) hebt T6 auf; abgelehnter Versuch ist nicht wirksam ⇒ A_eff = 600 = S_t ⇒ P = 600.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z10', 'pending_clean', 'pending'), P(600))

s = base().run(61, status='running', alive=False).publish(61, 610, 'Y', S_Y, two({'zs': 'sending', 'conf': 'sending'}), rev=6).zone(6, 'Y', 2)
vec('SZ-B1h', ['T1', 'Z1'], ['SZ-B1', 'J5'], 'Lauf 61 im Lesestand running, aber tot (J5); zone_sync sending, changed = 2',
    'T1 (Lauf running mit Versuch für t) greift vor jeder anderen Regel; toter Lauf ⇒ interner Grund publish_interrupted. Zone Z1.',
    s, [T(1, 'T1', 'unknown', 'publish_interrupted'), T(2, 'T1', 'unknown', 'publish_interrupted')],
    Z('Z1', 'unknown', 'publish_interrupted'))

# ============================================================================ SZ-A1 (verbindlich, ein Ziel, observe)
def a1_base():
    s = base(targets=(1,))
    # Y mit derselben Serial s und anderem Inhalt (nur über V1/V2-Verletzung erreichbar), observe: would_reject/serial_conflict, übernommen
    s.run(61).publish(61, 610, 'Y', S_X, {1: {'zs': 'ok', 'check': 'would_reject', 'check_code': 'serial_conflict',
                                               'check_file': S_X, 'check_served': S_X, 'check_hash': file_hash('X', S_X)}}, rev=6)
    return s


s = a1_base().zone(6, 'Y', 0)
vec('SZ-A1a', ['T13c', 'Z6'], ['SZ-A1a', 'D1', 'KR'], 'observe: Y mit gleicher Serial s und anderem Inhalt (would_reject/serial_conflict, applied), Beobachtung verified s/hy',
    'K = {610}, S_t = A_eff = 610, aber nicht aufgelöster Serial-Konflikt des Paars ⇒ T13c; A1 gilt nicht. Nicht in_sync zu Y.',
    s, [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 610)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))

s = a1_base().run(63).publish(63, 630, 'Z', S_Z, {1: ok_check(S_X, 'Y')}, rev=7).zone(7, 'Z', 0)
vec('SZ-A1b', ['T14', 'Z9', 'KR'], ['SZ-A1b', 'KR1-KR4'], 'Wie SZ-A1a, danach Versuch Z (accept, Serial z newer als s) verifiziert mit Hash und Serial von Z',
    'KR1 geordneter accept ohne Code, KR2 z newer als neue Serial, Datei- und ausgelieferte Serial des Konflikts, KR3 B = S_t, KR4 aktuell und ohne T3 ⇒ aufgelöst ⇒ in_sync zu 630.',
    s, [IN_SYNC(1, 630)], Z('Z9', 'synced'), P(630))

s = a1_base().run(63).publish(63, 630, 'Z', S_Z, {1: dict(ok_check(S_X, 'Y'), verify='unknown')}, rev=7)
s.monitor(63, 1, 'verified', 'Y', S_X).zone(7, 'Z', 0)
vec('SZ-A1c1', ['T13c', 'Z6', 'KR'], ['SZ-A1c', 'KR3', 'M3'], 'Wie SZ-A1b, aber die Beobachtung zeigt weiter Serial s und Hash hy',
    'S_t = 610 (nicht Z); Z kann nicht auflösen (KR3). T13c steht vor T16 ⇒ unknown/serial_decision_conflict (Präzisierung M3 zur Formulierung „T16 bzw. T13“).',
    s, [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 610)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))

s = a1_base().run(63).publish(63, 630, 'Z', S_Z, {1: dict(ok_check(S_X, 'Y'), verify='unknown')}, rev=7)
s.monitor(63, 1, 'verified', serial=S_X, fhash=H('foreign-file')).zone(7, 'Z', 0)
vec('SZ-A1c2', ['T13', 'Z7'], ['SZ-A1c', 'M3'], 'Wie SZ-A1b, aber die Beobachtung zeigt Serial s mit fremdem Dateiinhalt',
    'Kein Hash-Treffer ⇒ T13 differs/unknown_file (T13 vor T13c). Nicht aufgelöst, nicht positiv.',
    s, [T(1, 'T13', 'differs', 'unknown_file')], Z('Z7', 'partial', 'targets_diverge'))

s = a1_base().run(63).publish(63, 630, 'Y', S_X, {1: dict(ok_check(S_X, 'Y'), effect='unchanged')}, rev=6).zone(6, 'Y', 0)
vec('SZ-A1d', ['T13c', 'Z6', 'KR'], ['SZ-A1d', 'KR2'], 'Wie SZ-A1a, danach Versuch mit Serial = s und Inhalt wie Y (unchanged, accept)',
    'K = {610, 630} gleichartig ⇒ S_t = 630 (höchste ID). KR2: s equal s ⇒ keine Auflösung ⇒ T13c.',
    s, [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 630)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))

s = base(targets=(1,))
s.run(61).publish(61, 610, 'Y', S_X, {1: {'zs': 'rejected', 'zs_code': 'serial_conflict', 'effect': 'none', 'check': 'reject',
                                           'check_code': 'serial_conflict', 'check_file': S_X, 'check_served': S_X,
                                           'conf': 'rejected'}}, rev=6)
s.monitor(61, 1, 'verified', 'X', S_X).zone(6, 'Y', 1)
vec('SZ-A1e', ['T14', 'Z10'], ['SZ-A1e', 'D1', 'S2'], 'enforce: Y mit reject/serial_conflict; spätere Beobachtung (W = 61) zeigt X',
    'reject ist kein Konflikt nach T13c (Bestand unverändert); 610 ist relevant (Code serial_conflict), durch last_run_id = 61 aber nicht T6 ⇒ in_sync zu 600, P = 600.',
    s, [IN_SYNC(1, 600)], Z('Z10', 'pending_clean', 'pending'), P(600))

s = base(targets=(1,))
s.run(61).publish(61, 610, 'Y', S_X, {1: {'zs': 'ok', 'check': 'would_reject', 'check_code': 'serial_conflict', 'check_order': 0,
                                           'check_file': S_X, 'check_served': S_X, 'conf': 'unknown'}}, rev=6).zone(6, 'Y', 1)
vec('SZ-A1f', ['T3', 'Z6'], ['SZ-A1f', 'B1'], 'Konfliktzeile mit order_certain = 0 nach M_t',
    'Ungeordnete agent_check-Zeile nach der Spiegelzeile der Beobachtung ⇒ T3 reference_incomplete (vor T6 und T13c).',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))


def pre_epoch_x():
    s = Scn((1,))
    s.run(52, marker=False).publish(52, 520, 'X', S_X, {1: {'zs': 'ok'}}, rev=5)   # AS4b-Stand, gespiegelt nicht
    return s


s = pre_epoch_x().run(55).epoch_at(55).zone(5, 'X', 0)
vec('SZ-A1g', ['T13d', 'Z6'], ['SZ-A1g', 'S1', 'B1'], 'Ausgelieferter Versuch vor der AS5-Epoche (Beobachtung vor der Epoche, ungespiegelt)',
    'S_t = 520 in Lauf 52 < Epoche 55 ⇒ S1 greift nicht ⇒ T13d pre_epoch_evidence. Beobachtung vor der Epoche ⇒ kein T8.',
    s, [T(1, 'T13d', 'unknown', 'pre_epoch_evidence', 520)], Z('Z6', 'unknown', target_reason='pre_epoch_evidence'))

s = pre_epoch_x().run(55).epoch_at(55)
s.monitor(55, 1, 'verified', 'X', S_X).zone(5, 'X', 0)
vec('SZ-A1g2', ['T13d', 'Z6'], ['SZ-A1g', 'B1'], 'Wie SZ-A1g, aber aktuelle Beobachtung aus AS5-Monitoring nach der Epoche (gespiegelt, W = 55)',
    'Auch eine gespiegelte Beobachtung nach der Epoche hebt T13d nicht auf: der maßgebliche Versuch 520 liegt vor der Epoche.',
    s, [T(1, 'T13d', 'unknown', 'pre_epoch_evidence', 520)], Z('Z6', 'unknown', target_reason='pre_epoch_evidence'))

# ============================================================================ T1–T13 je Regel
s = base().run(61, status='running', alive=True).publish(61, 610, 'Y', S_Y, two({'zs': 'sending', 'conf': 'sending'}), rev=6).zone(6, 'Y', 2)
vec('T1a', ['T1', 'Z1'], ['J5'], 'Lauf 61 läuft (lebendig) mit Versuch für beide Ziele',
    'T1 publish_in_progress; Zone Z1 publish_in_progress.', s,
    [T(1, 'T1', 'unknown', 'publish_in_progress'), T(2, 'T1', 'unknown', 'publish_in_progress')], Z('Z1', 'unknown', 'publish_in_progress'))

s = base()
s.targets.append(3)
s.zone(6, 'X+ns3', 1)
vec('T2', ['T2', 'Z6'], [], 'Neu zugewiesenes Ziel 3 ohne registrierten Versuch',
    'Kein Versuch von z hat Ziel 3 je registriert ⇒ never_confirmed. Zone Z6 mit dem Grund des Ziels (vor Z7).', s,
    [IN_SYNC(1, 600), IN_SYNC(2, 600), T(3, 'T2', 'never_confirmed', 'never_published_to_target')],
    Z('Z6', 'unknown', target_reason='never_published_to_target'))

s = base(targets=(1,))
s.ref('loss', 1, 60, None, 0, reason='monitoring_not_stored')
vec('T3a', ['T3', 'Z6'], ['B1'], 'Verlustmarke (Monitoring nicht gespeichert) nach M_t', 'Lücke nach der Spiegelzeile ⇒ T3.',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,))
s.ref('loss', 1, 60, None, 0, reason='monitoring_not_stored')
s.admin_refs(1, 60, S_X, S_X)
vec('T3b', ['T3', 'Z6'], ['B1', 'E145'], 'Wie T3a, danach administrative Erfassung von F und D',
    'Eine administrative Referenz hebt die Synchronisationslücke nicht auf (B1) ⇒ weiterhin T3.',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,)).run(61)
s.publish(61, 610, 'Y', S_Y, {1: {'zs': 'failed', 'zs_code': 'run_lock_lost', 'check': 'no_report', 'no_report_reason': 'not_sent',
                                   'check_order': 0}}, rev=6).zone(6, 'Y', 1)
vec('T3c', ['T3', 'Z6'], ['B1', 'D22'], 'Ungeordnete Abschlusszeile ohne Werte (no_report/not_sent, order_certain = 0) nach M_t',
    'Ungeordnete Zeilen sind auch ohne Serial-Werte relevant ⇒ T3 (obwohl Versuch 610 sicher nicht zugestellt wurde).',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,))
s.ref('monitoring', 1, 60, None, 0, obs='unknown', reason='dig_timeout')
vec('T3d', ['T3', 'Z6'], ['B1'], 'Ungeordnete Monitoring-Beobachtung ohne Werte nach M_t (nicht angenommen, Verification Store unverändert)',
    'Zeitliche Einordnung gegenüber M_t nicht möglich ⇒ T3.',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,)).run(61, marker=False)
s.publish(61, 610, 'Y', S_Y, {1: {'zs': 'ok'}}, rev=6).zone(6, 'Y', 0)
vec('T3e', ['T3', 'Z6'], ['B1', 'Rückfall'], 'Rückfall: Lauf 61 nach der Epoche ohne Laufmarke (as2), Beobachtung des Rückfalllaufs ungespiegelt',
    'Kein M_t; Lücken fallback_run (61) ab dem letzten Versuch für t ⇒ T3 (vor T8).',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base().reactivate(1, 700)
vec('T4', ['T4', 'Z6'], ['E70'], 'Reaktivierung von Ziel 1 mit Änderungsmengen-ID 700 > Wasserstand 600 des Laufs last_run_id = 60',
    'T4 server_reactivated (öffentlich target_confirmation_pending); Ziel 2 unberührt.', s,
    [T(1, 'T4', 'unknown', 'server_reactivated'), IN_SYNC(2, 600)], Z('Z6', 'unknown', target_reason='server_reactivated'))

s = base().reactivate(1, 500)
vec('T4b', ['T14', 'Z9'], ['E70'], 'Reaktivierung vor dem Wasserstand (500 ≤ 600)', 'Gegenprobe: ältere Reaktivierung wirkt nicht.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z9', 'synced'), P(600))

s = Scn((1,)).run(50).epoch_at(50).run(60).publish(60, 600, 'X', S_X, {1: {'zs': 'ok', 'conf': 'failed'}}, rev=5)
s.reactivate(1, 700).zone(5, 'X', 0)
vec('T4c', ['T4', 'Z6'], ['E70'], 'Reaktivierung ohne Beobachtung: Bezug ist der Wasserstand von R_t',
    'Ohne O_t gilt der Wasserstand von R_t = 60 (600); 700 > 600 ⇒ T4 vor T5.',
    s, [T(1, 'T4', 'unknown', 'server_reactivated')], Z('Z6', 'unknown', target_reason='server_reactivated'))

s = Scn((1,)).run(40, marker=False).publish(40, 400, 'X', S_X, {1: {'zs': 'ok', 'proto': 'legacy', 'conf': 'ok'}}, rev=5).zone(5, 'X', 0)
vec('T5a', ['T5', 'Z6'], ['L2', 'I-A5'], 'Nur legacy bestätigt, keine Beobachtung', 'Kein O_t, L2 nur legacy ⇒ T5 legacy_only.',
    s, [T(1, 'T5', 'unknown', 'legacy_only')], Z('Z6', 'unknown', target_reason='legacy_only'))

s = Scn((1,)).run(50).epoch_at(50).run(60).publish(60, 600, 'X', S_X, {1: {'zs': 'ok', 'conf': 'failed'}}, rev=5).zone(5, 'X', 0)
vec('T5b', ['T5', 'Z6'], [], 'AS5-Versuch zugestellt (accept), aber keine Beobachtung (conf_sync failed)', 'T5 no_observation.',
    s, [T(1, 'T5', 'unknown', 'no_observation')], Z('Z6', 'unknown', target_reason='no_observation'))

s = base(targets=(1,)).run(61)
s.publish(61, 610, 'W', 2026110101, {1: {'zs': 'rejected', 'zs_code': 'stale_serial', 'effect': 'none', 'check': 'reject',
                                         'check_code': 'stale_serial', 'check_file': S_X, 'check_served': S_X, 'conf': 'rejected'}},
          rev=6).zone(6, 'W', 1)
vec('T6b', ['T6', 'Z6'], ['S2'], 'enforce: Lauf 61 mit reject/stale_serial abgelehnt, keine neuere Beobachtung',
    'Abgelehnt mit Serial-Code ⇒ relevant, nicht wirksam; kein T13c (reject) ⇒ T6 stale_rejection.',
    s, [T(1, 'T6', 'unknown', 'stale_rejection')], Z('Z6', 'unknown', target_reason='stale_rejection'))

s = base(targets=(1,)).run(61).publish(61, 610, 'Y', S_Y, {1: {'zs': 'failed', 'conf': 'unknown'}}, rev=6).zone(6, 'Y', 1)
vec('T6c', ['T6', 'Z6'], ['M2'], 'Lauf 61: zone_sync failed, conf_sync unknown (Timeout)',
    'Relevanz über beide Kanäle: conf_sync möglicherweise wirksam ⇒ R_t = 61 > 60 ⇒ T6 observation_outdated.',
    s, [T(1, 'T6', 'unknown', 'observation_outdated')], Z('Z6', 'unknown', target_reason='observation_outdated'))

s = base(targets=(1,)).run(61, kind='all').cleanup_result(61, 1, 'partial')
vec('T7a', ['T7', 'Z6'], ['E92'], 'Cleanup partial in Lauf 61 > last_run_id = 60',
    'Nachgelagerter Cleanup mit möglicher Wirkung ⇒ T7 cleanup_after_observation.',
    s, [T(1, 'T7', 'unknown', 'cleanup_after_observation')], Z('Z6', 'unknown', target_reason='cleanup_after_observation'))

s = Scn((1,)).run(50).epoch_at(50).run(60, kind='all')
s.publish(60, 600, 'X', S_X, {1: ok_check()}, rev=5).cleanup_result(60, 1, 'unknown').zone(5, 'X', 0)
vec('T7b', ['T7', 'Z6'], ['E92'], 'Cleanup unknown im selben Lauf wie die conf_sync-Beobachtung',
    'R = last_run_id und last_method = conf_sync ⇒ T7 (Cleanup kann nach der Nachverifikation gewirkt haben).',
    s, [T(1, 'T7', 'unknown', 'cleanup_after_observation')], Z('Z6', 'unknown', target_reason='cleanup_after_observation'))

s = base(targets=(1,)).run(61, kind='all').cleanup_result(61, 1, 'ok')
vec('T7c', ['T14', 'Z9'], ['E92'], 'Cleanup ok in Lauf 61', 'Gegenprobe: erfolgreicher Cleanup wirkt nicht über T7.',
    s, [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600))

s = base(targets=(1,)).run(61, kind='all', status='running', alive=False).cleanup_result(61, 1, 'sending')
vec('T7d', ['T7', 'Z6'], ['E92', 'J5'], 'Cleanup sending in einem toten Lauf ohne Versuch der Zone',
    'sending (toter Lauf) ⇒ T7; kein T1/Z1, weil der Lauf keinen Versuch von z enthält.',
    s, [T(1, 'T7', 'unknown', 'cleanup_after_observation')], Z('Z6', 'unknown', target_reason='cleanup_after_observation'))

s = base(targets=(1,)).monitor(60, 1, 'verified', 'X', S_X, mirror=False)
vec('T8', ['T8', 'Z6'], ['B1'], 'Aktuelle Beobachtung nach der Epoche ohne Spiegelzeile',
    'Die eigene nicht gespiegelte Beobachtung (Lücke unmirrored_observation der aktuellen Zone) ist T8, nicht T3.',
    s, [T(1, 'T8', 'unknown', 'observation_unmirrored')], Z('Z6', 'unknown', target_reason='observation_unmirrored'))

s = base(targets=(1,)).monitor(60, 1, 'unknown', reason='dig_timeout')
vec('T9', ['T9', 'Z6'], ['E171', 'verified-historisch'], 'Aktuelle Beobachtung unknown (dig_timeout); verified_* zeigt noch X',
    'last_* ist maßgeblich; verified_* (historisch) überstimmt nie eine unbekannte Beobachtung ⇒ T9.',
    s, [T(1, 'T9', 'unknown', 'observation_unknown:dig_timeout')], Z('Z6', 'unknown', target_reason='observation_unknown:dig_timeout'))

s = base(targets=(1,)).monitor(60, 1, 'still_served', served=S_X)
vec('T10', ['T10', 'Z6'], [], 'Beobachtung still_served', 'Ausgeliefert ohne lesbare Datei ⇒ T10 served_file_unknown.',
    s, [T(1, 'T10', 'unknown', 'served_file_unknown')], Z('Z6', 'unknown', target_reason='served_file_unknown'))

s = base(targets=(1,)).monitor(60, 1, 'absent')
vec('T11', ['T11', 'Z7'], ['E171', 'verified-historisch'], 'Beobachtung absent; verified_* zeigt noch X',
    'Nachgewiesene Abweichung ⇒ differs/not_served; verified_* ändert daran nichts.',
    s, [T(1, 'T11', 'differs', 'not_served')], Z('Z7', 'partial', 'targets_diverge'))

s = base(targets=(1,)).monitor(60, 1, 'serial_differs', 'Y', S_Y, served=S_X)
vec('T12', ['T12', 'Z7'], ['E171', 'verified-historisch'], 'Beobachtung serial_differs (Datei S_Y, ausgeliefert S_X); verified_* zeigt X',
    'T12 differs/serial_differs (öffentlich serial_mismatch).',
    s, [T(1, 'T12', 'differs', 'serial_differs')], Z('Z7', 'partial', 'targets_diverge'))

s = base(targets=(1,)).monitor(60, 1, 'verified', serial=S_X + 5, fhash=file_hash('X', S_X))
vec('T13a1', ['T13a', 'Z6'], ['B2'], 'Hash-Treffer ohne Serial-Gleichheit (B2)',
    'hashMatches = {600}, K leer ⇒ T13a contradicting_evidence – kein gewöhnlicher Fall unbekannter Datei (T13a vor T13).',
    s, [T(1, 'T13a', 'unknown', 'contradicting_evidence')], Z('Z6', 'unknown', target_reason='contradicting_evidence'))

s = base(targets=(1,)).run(61).publish(61, 610, 'X2', S_X, {1: ok_check(S_X, 'X')}, rev=6, fhash=file_hash('X', S_X))
s.monitor(61, 1, 'verified', 'X', S_X).zone(6, 'X2', 0)
vec('T13a2', ['T13a', 'Z6'], ['B2'], 'K mehrdeutig: zwei Versuche mit gleicher Datei (Hash und Serial), verschiedenem content_hash',
    'K = {600, 610} mit verschiedenem content_hash/revision_no ⇒ T13a ambiguous_file_match.',
    s, [T(1, 'T13a', 'unknown', 'ambiguous_file_match')], Z('Z6', 'unknown', target_reason='ambiguous_file_match'))

s = base(targets=(1,)).run(61).publish(61, 610, 'X', S_X, {1: dict(ok_check(S_X, 'X'), effect='unchanged')}, rev=5)
s.zone(5, 'X', 0)
vec('T13a3', ['T14', 'Z9'], ['B2', 'M7'], 'K mit zwei gleichartigen Versuchen (idempotente Wiederholung: gleicher Inhalt, gleiche Revision, gleiche Datei)',
    'Gleichartige Kandidaten sind nicht mehrdeutig; S_t = höchste ID 610 = A_eff ⇒ in_sync, P = 610.',
    s, [IN_SYNC(1, 610)], Z('Z9', 'synced'), P(610))

s = base(targets=(1,)).monitor(60, 1, 'verified', serial=S_X, fhash=H('foreign-file'))
vec('T13', ['T13', 'Z7'], [], 'verified mit unbekanntem Dateiinhalt', 'Kein Hash-Treffer ⇒ T13 differs/unknown_file.',
    s, [T(1, 'T13', 'differs', 'unknown_file')], Z('Z7', 'partial', 'targets_diverge'))

s = base(targets=(1,)).run(61).publish(61, 610, 'Y', S_Y, {1: {'zs': 'failed'}}, rev=6)
s.monitor(61, 1, 'verified', 'Y', S_Y).zone(6, 'Y', 1)
vec('T13b', ['T13b', 'Z6'], ['M2'], 'Beobachtung zeigt die Datei eines sicher nicht zugestellten Versuchs (zone_sync failed)',
    'S_t = 610 ist für t nicht möglicherweise wirksam ⇒ T13b contradicting_evidence.',
    s, [T(1, 'T13b', 'unknown', 'contradicting_evidence', 610)], Z('Z6', 'unknown', target_reason='contradicting_evidence'))

# ============================================================================ T14–T16, P
s = base().run(61).publish(61, 610, 'X', S_Y, two({'zs': 'unknown'}), rev=5)
s.monitor(61, 1, 'verified', 'X', S_X).monitor(61, 2, 'verified', 'X', S_X).zone(5, 'X', 1)
vec('T15', ['T15', 'Z11'], ['P-Vertrag'], 'Gleicher Inhalt erneut veröffentlicht (neue Serial), Timeout; Beobachtung zeigt weiter 600',
    'A_eff = 610, S_t = 600, gleicher render_hash ⇒ content_equal. Gleiches S_t auf allen Zielen ⇒ P = 600; P = Head, changed = 1 ⇒ Z11 pending_flag_only.',
    s, [T(1, 'T15', 'content_equal', 'serial_divergent', 600), T(2, 'T15', 'content_equal', 'serial_divergent', 600)],
    Z('Z11', 'unknown', 'pending_flag_only'), P(600))

s = base().run(61).publish(61, 610, 'Y', S_Y, two({'zs': 'unknown'}), rev=6)
s.monitor(61, 1, 'verified', 'X', S_X).monitor(61, 2, 'verified', 'X', S_X).zone(6, 'Y', 1)
vec('T16', ['T16', 'Z10'], ['P-Vertrag'], 'Y möglicherweise wirksam (Timeout), neuere Beobachtung zeigt X',
    'S_t = 600 älter als A_eff = 610, anderer Inhalt ⇒ behind. P = 600 (behind gehört zum P-Vertrag) ⇒ Z10.',
    s, [T(1, 'T16', 'behind', 'older_publication', 600), T(2, 'T16', 'behind', 'older_publication', 600)],
    Z('Z10', 'pending_clean', 'pending'), P(600))

s = base().run(61).publish(61, 610, 'Y', S_Y, two({'zs': 'failed', 'conf': 'ok', 'verify': 'verified', 'verify_served': S_X,
                                                    'verify_file': S_X, 'verify_hash': file_hash('X', S_X)}), rev=6).zone(6, 'Y', 1)
vec('M2-conf', ['T14', 'Z10'], ['M2'], 'Lauf 61: zone_sync failed, conf_sync ok mit Nachverifikation von X',
    'Relevanz über conf_sync (R_t = 61 = last_run_id), Inhaltswirkung nur über zone_sync ⇒ A_eff = 600 = S_t ⇒ in_sync zu 600.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z10', 'pending_clean', 'pending'), P(600))

s = base()
s.monitor(60, 2, 'verified', 'X', S_X)
vec('P-oldest', ['T14', 'Z9'], ['P-Vertrag'], 'P mit ältestem Beobachtungszeitpunkt der Ziele',
    'Ziel 1 zuletzt per conf_sync, Ziel 2 später per Monitoring beobachtet ⇒ observedAt = Zeitpunkt von Ziel 1.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z9', 'synced'), P(600))

s = Scn((1, 2)).run(50).epoch_at(50).run(60).publish(60, 600, 'X', S_X, two({'zs': 'ok', 'proto': 'legacy', 'conf': 'ok'}), rev=5)
s.zone(5, 'X', 0)
vec('P-operational', ['T5', 'Z6'], ['P-Vertrag', 'D3'], 'Operativ erfolgreicher Publish (outcome published) ohne Beobachtung',
    'P nie aus einem operativen Ergebnis: ohne Beobachtung T5 ⇒ kein P.',
    s, [T(1, 'T5', 'unknown', 'legacy_only'), T(2, 'T5', 'unknown', 'legacy_only')], Z('Z6', 'unknown', target_reason='legacy_only'))

# ============================================================================ Zonenmatrix
from copy import deepcopy
VEC_Z0 = {'zoneId': 12, 'readAt': '2026-12-07 12:00:00.000000', 'deleted': True,
          'zone': {'id': 12, 'name': 'sync.test', 'deletedAt': '2026-12-06 09:00:00.000000'}, 'head': None,
          'currentHash': None, 'bindDirty': None, 'targets': [], 'inactiveAssignments': [], 'attempts': [],
          'attemptTargets': [], 'runs': {}, 'verification': [], 'serialRefs': [], 'epoch': None, 'runMarkers': [],
          'nameTargets': [], 'conflicts': [], 'referenceGaps': [], 'adminRefIds': [], 'matches': {}, 'reactivations': {},
          'cleanup': [], 'nameVerification': []}
vec('Z0', ['Z0'], ['Z0', 'E10'], 'Gelöschte Zone (Faktenmenge „gelöscht“, nur admin)',
    'Kein Sync-Zustand, keine Ziele, kein P.', None, [], Z('Z0', 'deleted', 'deleted'), facts=VEC_Z0)

s = base().zone(5, 'X', 2)
vec('Z1', ['T14', 'Z1'], [], 'changed = 2 ohne laufenden Lauf', 'Z1 publish_interrupted; Ziele unverändert in_sync, P informativ.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z1', 'unknown', 'publish_interrupted'), P(600))

s = base().zone(None, current='X')
vec('Z2', ['T14', 'Z2'], [], 'Kein Head', 'Z2 no_head.', s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z2', 'unknown', 'no_head'), P(600))

s = base().zone(5, 'X', 0, current='X-drift')
vec('Z3', ['T14', 'Z3'], ['Drift'], 'Nicht erfasste Änderung: aktueller zs1-Hash ≠ head_hash', 'Z3 unrecorded_change.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z3', 'unknown', 'unrecorded_change'), P(600))

s = Scn(()).zone(1, 'E', 1)
vec('Z5-B4', ['Z5'], ['B4'], 'Leere Zielmenge ohne jeden Versuch', 'Z5 vor Z4 ⇒ unknown/no_targets.',
    s, [], Z('Z5', 'unknown', 'no_targets'))

s = base(targets=(1, 2))
s.targets, s.inactive = [], [1, 2]
s.zone(5, 'X', 0)
vec('Z5b', ['Z5'], ['B4', 'Rückstand'], 'Alle zugewiesenen Server deaktiviert (Versuche vorhanden)',
    'Z5 no_targets; Beobachtungen der deaktivierten Server sind Rückstände ohne Zustandswirkung.',
    s, [], Z('Z5', 'unknown', 'no_targets'), residues=[{'serverId': 1, 'kind': 'residue_inactive_server'},
                                                       {'serverId': 2, 'kind': 'residue_inactive_server'}])

s = Scn((1, 2)).run(50).epoch_at(50).zone(1, 'N', 1)
vec('Z4', ['T2', 'Z4'], [], 'Zone mit Zielen, nie veröffentlicht', 'Z4 never_published (vor Z6); Ziele never_confirmed.',
    s, [T(1, 'T2', 'never_confirmed', 'never_published_to_target'), T(2, 'T2', 'never_confirmed', 'never_published_to_target')],
    Z('Z4', 'unverified', 'never_published'))

s = base().monitor(60, 1, 'unknown', reason='dig_timeout').monitor(60, 2, 'absent')
vec('Z6a', ['T9', 'T11', 'Z6'], ['5o Zonenmatrix'], 'Ziel 1 unknown, Ziel 2 differs',
    'unknown eines Ziels hat Vorrang vor der nachgewiesenen Teilabweichung ⇒ Z6 mit dem Grund von Ziel 1.',
    s, [T(1, 'T9', 'unknown', 'observation_unknown:dig_timeout'), T(2, 'T11', 'differs', 'not_served')],
    Z('Z6', 'unknown', target_reason='observation_unknown:dig_timeout'))

s = base().monitor(60, 1, 'absent').reactivate(2, 700)
vec('Z6b', ['T11', 'T4', 'Z6'], ['M6'], 'Ziel 1 differs, Ziel 2 unknown (Reaktivierung)',
    'Z6 vor Z7; Grund des ersten Ziels (kleinste Server-ID) im Zustand unknown/never_confirmed = Ziel 2.',
    s, [T(1, 'T11', 'differs', 'not_served'), T(2, 'T4', 'unknown', 'server_reactivated')],
    Z('Z6', 'unknown', target_reason='server_reactivated'))

s = base().run(61).publish(61, 610, 'Y', S_Y, two({'zs': 'unknown'}), rev=6).reactivate(2, 700).zone(6, 'Y', 1)
vec('Z6c', ['T6', 'T4', 'Z6'], ['M6'], 'Zwei Ziele unknown mit verschiedenen Gründen', 'Grund des Ziels mit kleinster Server-ID.',
    s, [T(1, 'T6', 'unknown', 'observation_outdated'), T(2, 'T4', 'unknown', 'server_reactivated')],
    Z('Z6', 'unknown', target_reason='observation_outdated'))

s = base().monitor(60, 2, 'absent')
vec('Z7a', ['T14', 'T11', 'Z7'], [], 'Ein Ziel in_sync, ein Ziel differs', 'Z7 targets_diverge, kein P.',
    s, [IN_SYNC(1, 600), T(2, 'T11', 'differs', 'not_served')], Z('Z7', 'partial', 'targets_diverge'))

s = base().run(61).publish(61, 610, 'X', S_Y, {1: {'zs': 'failed'}, 2: ok_check(S_X, 'X')}, rev=5).zone(5, 'X', 1)
vec('Z7c', ['T14', 'Z7'], ['P-Vertrag'], 'Gleicher Inhalt auf verschiedenen nachgewiesenen Versuchen (600 bzw. 610)',
    'Gleiche Inhalte auf verschiedenen Versuchen genügen nicht für P ⇒ Z7 serial_divergent.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 610)], Z('Z7', 'partial', 'serial_divergent'))

s = Scn((1, 2)).run(50).epoch_at(50).run(60)
s.publish(60, 600, 'X', S_X, two(ok_check()), basis='head_mismatch').zone(5, 'X', 0)
vec('Z8', ['T14', 'Z8'], ['P-Vertrag'], 'P aus einem Versuch mit revision_basis = head_mismatch',
    'Z8 published_without_revision; P.revisionNo = null.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z8', 'unknown', 'published_without_revision'), P(600))

s = base().zone(5, 'X', 1)
vec('Z11', ['T14', 'Z11'], [], 'P = Head, aber changed = 1', 'Widersprüchliches Pending-Flag ⇒ unknown/pending_flag_only (nie Discard-fähig).',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z11', 'unknown', 'pending_flag_only'), P(600))

s = base().zone(6, 'Y', 0)
vec('Z12', ['T14', 'Z12'], [], 'P ≠ Head, changed = 0', 'unknown/head_differs_without_pending.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z12', 'unknown', 'head_differs_without_pending'), P(600))

# ============================================================================ Prioritäten
s = base(targets=(1,)).zone(None, current='X')
s.changed = 2
vec('PR-Z1-Z2', ['Z1'], [], 'changed = 2 und kein Head', 'Z1 vor Z2.', s, [IN_SYNC(1, 600)], Z('Z1', 'unknown', 'publish_interrupted'), P(600))

s = base(targets=(1,))
s.head = None
s.current = content_hash('X-drift')
vec('PR-Z2-Z3', ['Z2'], [], 'Kein Head und abweichender aktueller Inhalt', 'Z2 vor Z3.', s, [IN_SYNC(1, 600)], Z('Z2', 'unknown', 'no_head'), P(600))

s = Scn(()).zone(1, 'E', 1, current='E-drift')
vec('PR-Z3-Z5', ['Z3'], [], 'Drift und leere Zielmenge', 'Z3 vor Z5.', s, [], Z('Z3', 'unknown', 'unrecorded_change'))

s = Scn((1,)).run(50).epoch_at(50).run(60).publish(60, 600, 'X', S_X, {1: ok_check()}, rev=5).monitor(60, 1, 'absent')
s.run(61).publish(61, 610, 'X', S_X + 1, {1: {'zs': 'ok', 'check': 'accept', 'conf': 'failed'}}, rev=5, basis='head_mismatch')
s.monitor(61, 1, 'absent').zone(5, 'X', 0)
vec('PR-Z7-Z8', ['T11', 'Z7'], [], 'Ziel differs; letzter Versuch mit head_mismatch', 'Z7 vor Z8 (ohne P keine Z8-Prüfung).',
    s, [T(1, 'T11', 'differs', 'not_served')], Z('Z7', 'partial', 'targets_diverge'))

s = base(targets=(1,))
s.ref('loss', 1, 60, None, 0, reason='monitoring_not_stored')
s.reactivate(1, 700)
vec('PR-T3-T4', ['T3'], [], 'Lücke nach M_t und Reaktivierung', 'T3 vor T4.', s, [T(1, 'T3', 'unknown', 'reference_incomplete')],
    Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,)).run(61).publish(61, 610, 'Y', S_Y, {1: {'zs': 'unknown'}}, rev=6).cleanup_result(61, 1, 'partial').zone(6, 'Y', 1)
vec('PR-T6-T7', ['T6'], [], 'Veraltete Beobachtung und späterer Cleanup partial', 'T6 vor T7.',
    s, [T(1, 'T6', 'unknown', 'observation_outdated')], Z('Z6', 'unknown', target_reason='observation_outdated'))

s = base(targets=(1,)).monitor(60, 1, 'unknown', reason='dig_timeout', mirror=False)
vec('PR-T8-T9', ['T8'], [], 'Ungespiegelte Beobachtung unknown nach der Epoche', 'T8 vor T9.',
    s, [T(1, 'T8', 'unknown', 'observation_unmirrored')], Z('Z6', 'unknown', target_reason='observation_unmirrored'))

s = a1_base().monitor(61, 1, 'absent').zone(6, 'Y', 0)
vec('PR-T11-T13c', ['T11'], ['D1'], 'Nicht aufgelöster Konflikt, aktuelle Beobachtung absent', 'T11 vor T13c ⇒ differs/not_served.',
    s, [T(1, 'T11', 'differs', 'not_served')], Z('Z7', 'partial', 'targets_diverge'))

s = pre_epoch_x().run(55).epoch_at(55).zone(5, 'X', 0)
s.reactivate(1, 900)
vec('PR-T4-T13d', ['T4'], [], 'Vor-Epochen-Nachweis und spätere Reaktivierung', 'T4 vor T13d.',
    s, [T(1, 'T4', 'unknown', 'server_reactivated')], Z('Z6', 'unknown', target_reason='server_reactivated'))

import os as _os
exec(open(_os.path.join(_os.path.dirname(_os.path.abspath(__file__)), 'vectors_b.py'), encoding='utf-8').read())
