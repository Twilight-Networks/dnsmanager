# -*- coding: utf-8 -*-
# Teil 2 der Vektoren (wird von vectors.py eingelesen): KR/B3, B1, Rückstände, Projektion

# ============================================================================ KR / B3 (Konfliktauflösung)
S_HI = 4294967290
s = Scn((1,)).run(50).epoch_at(50).run(60).publish(60, 600, 'X', S_HI, {1: ok_check()}, rev=5)
s.run(61).publish(61, 610, 'Y', S_HI, {1: {'zs': 'ok', 'check': 'would_reject', 'check_code': 'serial_conflict',
                                            'check_file': S_HI, 'check_served': S_HI}}, rev=6)
s.run(63).publish(63, 630, 'Z', 5, {1: ok_check(S_HI, 'Y')}, rev=7).zone(7, 'Z', 0)
vec('KR-wrap', ['T14', 'Z9'], ['KR2', 'E102'], 'Konflikt bei Serial 4294967290, Auflösung durch Serial 5 (RFC-1982-Umlauf)',
    'compare(5, 4294967290) = newer ⇒ KR2 erfüllt ⇒ aufgelöst ⇒ in_sync zu 630.',
    s, [IN_SYNC(1, 630)], Z('Z9', 'synced'), P(630))

s = Scn((1,)).run(50).epoch_at(50).run(60).publish(60, 600, 'X', 100, {1: ok_check()}, rev=5)
s.run(61).publish(61, 610, 'Y', 100, {1: {'zs': 'ok', 'check': 'would_reject', 'check_code': 'serial_conflict',
                                          'check_file': 100, 'check_served': 100}}, rev=6)
s.run(63).publish(63, 630, 'Z', 2147483748, {1: {'zs': 'ok', 'check': 'accept'}}, rev=7).zone(7, 'Z', 0)
vec('KR-undefined', ['T13c', 'Z6'], ['KR2', 'E102'], 'Auflösungsversuch mit Serial im Abstand genau 2^31 (undefined)',
    'compare(2147483748, 100) = undefined ⇒ nicht eindeutig neuer ⇒ keine Auflösung ⇒ T13c.',
    s, [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 630)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))

s = a1_base()
next(r for r in s.refs if r['source'] == 'agent_check' and r['attemptId'] == 610)['runKey'] = 62
s.run(63).publish(63, 630, 'Z', S_Z, {1: ok_check(S_X, 'Y')}, rev=7).zone(7, 'Z', 0)
vec('KR-journal-contradicting', ['T13c', 'Z6'], ['B3', 'R3'], 'Konfliktreferenz mit widersprüchlichem Journal-Bezug (Lauf-ID weicht ab)',
    'newSerial = null (journalRef contradicting) ⇒ KR2 nicht prüfbar ⇒ keine Auflösung, obwohl Z neuer ist als Datei- und ausgelieferte Serial.',
    s, [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 630)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))

s = a1_base()
s.extra_nt.append({'attemptId': 610, 'runId': 61, 'zoneId': 12, 'serverId': 1, 'soaSerial': S_X, 'fileHash': file_hash('Y', S_X),
                   'zoneSync': 'ok', 'zoneProtocol': 'as2', 'sameZone': True})
s.run(63).publish(63, 630, 'Z', S_Z, {1: ok_check(S_X, 'Y')}, rev=7).zone(7, 'Z', 0)
vec('KR-journal-ambiguous', ['T13c', 'Z6'], ['B3', 'R3'], 'Konfliktreferenz mit mehrdeutigem Journal-Bezug (zwei Zielzeilen)',
    'newSerial = null (journalRef ambiguous) ⇒ keine Auflösung.',
    s, [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 630)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))


def former_conflict(s, serial):
    """Frühere Zone 7 desselben Namens (gelöscht): Lauf 58 mit would_reject/serial_conflict auf Server 1."""
    s.run(57).publish(57, 570, 'V', serial, {1: ok_check()}, rev=1, zone_id=7)
    s.run(58).publish(58, 580, 'V2', serial, {1: {'zs': 'ok', 'check': 'would_reject', 'check_code': 'serial_conflict',
                                                  'check_file': serial, 'check_served': serial}}, rev=2, zone_id=7)
    return s


s = former_conflict(Scn((1,)).run(50).epoch_at(50), 2026113001)
s.run(60).publish(60, 600, 'X', S_X, {1: ok_check(2026113001, 'V2')}, rev=5).zone(5, 'X', 0)
vec('KR-former-zone', ['T14', 'Z9'], ['D1', 'B3'], 'Konflikt einer gelöschten früheren Zone desselben Namens, aufgelöst durch den ersten Versuch der neuen Zone',
    'Konflikt paarweise (Name × Server) auch über Zonen-IDs; 600 erfüllt KR1–KR4 ⇒ in_sync.',
    s, [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600))

s = former_conflict(Scn((1,)).run(50).epoch_at(50), 2026121501)
s.run(60).publish(60, 600, 'X', S_X, {1: ok_check(2026121501, 'V2')}, rev=5).zone(5, 'X', 0)
vec('KR-former-zone-open', ['T13c', 'Z6'], ['D1', 'B3', 'E186'], 'Konflikt einer gelöschten früheren Zone, neue Serial nicht newer',
    'S_X ist gegenüber 2026121501 older ⇒ KR2 verletzt ⇒ T13c. Die zoneadmin-Projektion enthält weder Zone 7 noch Lauf-/Versuchs-IDs oder Konfliktwerte.',
    s, [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 600)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))


def multi(b_serial):
    s = former_conflict(Scn((1,)).run(50).epoch_at(50), 4000000000)
    s.run(60).publish(60, 600, 'X', S_X, {1: ok_check()}, rev=5)
    s.run(61).publish(61, 610, 'Y', S_X, {1: {'zs': 'ok', 'check': 'would_reject', 'check_code': 'serial_conflict',
                                              'check_file': S_X, 'check_served': S_X}}, rev=6)
    s.run(63).publish(63, 630, 'Z', b_serial, {1: ok_check(S_X, 'Y')}, rev=7).zone(7, 'Z', 0)
    return s


vec('KR-multi-open', ['T13c', 'Z6'], ['KR2'], 'Zwei unabhängige Konflikte auf einem Ziel; Z ist nur gegenüber einem newer',
    'Konflikt aus Lauf 61 (Serial S_X) aufgelöst, Konflikt der früheren Zone (4000000000) nicht ⇒ T13c.',
    multi(S_Z), [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 630)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))
vec('KR-multi-resolved', ['T14', 'Z9'], ['KR2'], 'Zwei unabhängige Konflikte; Z (4000000100) ist gegenüber beiden newer',
    'Beide Konflikte aufgelöst ⇒ in_sync zu 630.', multi(4000000100), [IN_SYNC(1, 630)], Z('Z9', 'synced'), P(630))

s = base().run(61).publish(61, 610, 'Y', S_X, {1: {'zs': 'failed'}, 2: {'zs': 'ok', 'check': 'would_reject', 'check_code': 'serial_conflict',
                                                                       'check_file': S_X, 'check_served': S_X}}, rev=6).zone(6, 'Y', 1)
vec('KR-pair', ['T14', 'T13c', 'Z6'], ['D1'], 'Konflikt nur auf Ziel 2', 'Konflikte gelten paarweise: Ziel 1 in_sync zu 600, Ziel 2 T13c.',
    s, [IN_SYNC(1, 600), T(2, 'T13c', 'unknown', 'serial_decision_conflict', 610)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))

s = a1_base().admin_refs(1, 61, S_X, S_X).zone(6, 'Y', 0)
vec('KR-admin', ['T13c', 'Z6'], ['KR', 'E145'], 'Wie SZ-A1a, danach administrative Erfassung von F und D',
    'Eine administrative Referenz löst den Synchronisationskonflikt nicht auf.',
    s, [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 610)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))

s = a1_base().run(63).publish(63, 630, 'Z', S_Z, {1: dict(ok_check(S_X, 'Y'), check_order=0)}, rev=7).zone(7, 'Z', 0)
vec('KR-uncertain-B', ['T3', 'Z6'], ['KR1', 'B1'], 'Auflösender Versuch mit ungeordnetem agent_check (verspätete Antwort)',
    'KR1 verlangt einen geordneten agent_check; die ungeordnete Zeile liegt im Lauf der Beobachtung ⇒ zeitlich nicht einordenbar ⇒ T3.',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = Scn((1,)).run(50).epoch_at(50).run(60)
s.publish(60, 600, 'X', S_X, {1: dict(ok_check(), fence='would_reject', fence_code='stale_fence')}, rev=5).zone(5, 'X', 0)
vec('KR-fence-hint', ['T14', 'Z9'], ['L2', 'E169'], 'Fencing-would_reject beim ausgelieferten Versuch (observe)',
    'Kein Serial-Konflikt; nur L2-Hinweis fence_would_reject (admin).',
    s, [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600), hints=[{'serverId': 1, 'hint': 'fence_would_reject'}])

S_W = 2026113001


def late_conflict(run_key_override=None):
    s = Scn((1,)).run(50).epoch_at(50).run(58)
    s.publish(58, 580, 'W', S_W, {1: {'zs': 'ok', 'check': 'would_reject', 'check_code': 'serial_conflict', 'check_order': 0,
                                      'check_file': S_W, 'check_served': S_W, 'conf': 'failed', 'conf_code': 'run_lock_lost'}}, rev=4)
    if run_key_override:
        next(r for r in s.refs if r['source'] == 'agent_check')['runKey'] = run_key_override
    s.run(60).publish(60, 600, 'X', S_X, {1: ok_check(S_W, 'W')}, rev=5).zone(5, 'X', 0)
    return s


vec('SZ-A1f2', ['T14', 'Z9'], ['SZ-A1f', 'B1', 'M4'], 'Ungeordnete Konfliktzeile aus Lauf 58 vor dem vollständigen Nachweis von Lauf 60',
    'Lücke zeitlich vor O_t und vor dem Lauf von S_t; Konflikt nach KR aufgelöst (600 später, accept, newer) ⇒ in_sync.',
    late_conflict(), [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600))
vec('SZ-A1f3', ['T13c', 'Z6'], ['SZ-A1f', 'B3', 'M4'], 'Wie SZ-A1f2, aber Journal-Bezug der Konfliktzeile widersprüchlich',
    'Lücke vor O_t (kein T3), Konflikt nicht auflösbar (newSerial null) ⇒ T13c.',
    late_conflict(59), [T(1, 'T13c', 'unknown', 'serial_decision_conflict', 600)], Z('Z6', 'unknown', target_reason='serial_decision_conflict'))

# ============================================================================ B1 (Epoche, Laufmarken, Rückfall, Lücken)
s = Scn((1,)).run(60, marker=False).publish(60, 600, 'X', S_X, {1: {'zs': 'ok'}}, rev=5).zone(5, 'X', 0)
vec('B1-noepoch', ['T13d', 'Z6'], ['B1', 'M1'], 'Keine AS5-Epoche (AS4b-Stand), Beobachtung verified X',
    'Fehlende Epoche verhindert jeden positiven Nachweis ⇒ T13d pre_epoch_evidence (S1 greift nicht).',
    s, [T(1, 'T13d', 'unknown', 'pre_epoch_evidence', 600)], Z('Z6', 'unknown', target_reason='pre_epoch_evidence'))

s = Scn((1,)).run(60, marker=True).publish(60, 600, 'X', S_X, {1: ok_check()}, rev=5).zone(5, 'X', 0)
vec('B1-noepoch-marker', ['T13d', 'Z6'], ['B1', 'R4', 'M1'], 'AS5-Laufmarke und Referenzzeilen vorhanden, aber keine Epoche',
    'Laufmarken ersetzen die Epoche nicht ⇒ T13d.',
    s, [T(1, 'T13d', 'unknown', 'pre_epoch_evidence', 600)], Z('Z6', 'unknown', target_reason='pre_epoch_evidence'))

s = Scn((1,)).run(55, marker=False).publish(55, 550, 'X', S_X, {1: {'zs': 'ok'}}, rev=5).epoch_at(55)
s.monitor(55, 1, 'verified', 'X', S_X).zone(5, 'X', 0)
vec('B1-at-epoch', ['T13e', 'Z6'], ['B1'], 'Maßgeblicher Versuch im Lauf an der Epoche ohne Laufmarke (Epoche aus Monitoring)',
    'Lage at ohne AS5-Laufmarke ⇒ T13e reference_incomplete (Voraussetzung des maßgeblichen Versuchs fehlt).',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 550)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,)).run(61, marker=False).publish(61, 610, 'Y', S_Y, {1: {'zs': 'ok'}}, rev=6)
s.admin_refs(1, 61, S_Y, S_Y).run(62, kind='all')
s.ref('loss', 1, 61, None, 1, reason='unmirrored_observation')
s.monitor(62, 1, 'verified', 'Y', S_Y).zone(6, 'Y', 0)
vec('B1-fallback-own', ['T13e', 'Z6'], ['B1', 'E145'], 'Rückfalllauf 61 liefert den maßgeblichen Versuch; später gespiegelte Beobachtung, administrative Erfassung',
    'Lücken liegen vor O_t (kein T3), aber S_t = 610 stammt aus einem Lauf nach der Epoche ohne Laufmarke ⇒ T13e. Weder Laufmarke eines späteren Laufs noch administrative Referenz ersetzen den Nachweis.',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 610)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,)).run(61, marker=False).publish(61, 610, 'Y', S_Y, {1: {'zs': 'ok'}}, rev=6)
s.admin_refs(1, 61, S_Y, S_Y).run(62)
s.ref('loss', 1, 61, None, 1, reason='unmirrored_observation')
s.publish(62, 620, 'Z', S_Z, {1: ok_check(S_Y, 'Y')}, rev=7).zone(7, 'Z', 0)
vec('B1-fallback-overcome', ['T14', 'Z9'], ['B1', 'M4'], 'Rückfalllauf 61, danach vollständiger AS5-Nachweis in Lauf 62',
    'Lücken (fallback_run, Verlust der überschriebenen Beobachtung) liegen vor O_t und vor dem Lauf von S_t; S_t vollständig (Laufmarke, geordneter accept) ⇒ überwunden ⇒ in_sync.',
    s, [IN_SYNC(1, 620)], Z('Z9', 'synced'), P(620))

s = base(targets=(1,)).run(61).publish(61, 610, 'Y', S_Y, {1: {'zs': 'ok', 'check': 'loss', 'conf': 'failed'}}, rev=6)
s.admin_refs(1, 61, S_Y, S_Y).run(62).publish(62, 620, 'Z', S_Z, {1: ok_check(S_Y, 'Y')}, rev=7).zone(7, 'Z', 0)
vec('B1-loss-overcome', ['T14', 'Z9'], ['B1', 'M4'], 'Verlust des Berichts in Lauf 61, administrative Erfassung, vollständiger Nachweis in Lauf 62',
    'Schreibbezogene Lücke vor dem Lauf von S_t ⇒ überwunden ⇒ in_sync.',
    s, [IN_SYNC(1, 620)], Z('Z9', 'synced'), P(620))

s = base(targets=(1,)).run(61).publish(61, 610, 'Y', S_Y, {1: {'zs': 'ok', 'check': 'loss', 'conf': 'failed'}}, rev=6)
s.monitor(61, 1, 'verified', 'Y', S_Y).zone(6, 'Y', 0)
vec('B1-loss-same-run', ['T3', 'Z6'], ['B1'], 'Verlust des Berichts in Lauf 61; Monitoring W = 61 zeigt Y',
    'Verlustmarke im Lauf der Beobachtung ⇒ nicht nachweislich vor O_t ⇒ T3.',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,)).run(61).publish(61, 610, 'Y', S_Y, {1: {'zs': 'ok', 'check': 'loss', 'conf': 'failed'}}, rev=6)
s.run(62, kind='all').monitor(62, 1, 'verified', 'Y', S_Y).zone(6, 'Y', 0)
vec('B1-loss-own', ['T13e', 'Z6'], ['B1'], 'Wie B1-loss-same-run, Beobachtung erst W = 62',
    'Lücke vor O_t, aber S_t = 610 fehlt der geordnete accept (eigene Voraussetzung) ⇒ T13e.',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 610)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,)).run(61, status='abandoned').publish(61, 610, 'Y', S_Y, {1: {'zs': 'abandoned', 'conf': 'abandoned'}}, rev=6)
s.admin_refs(1, 61, S_Y, S_Y).run(62).publish(62, 620, 'Z', S_Z, {1: ok_check(S_X, 'X')}, rev=7).zone(7, 'Z', 0)
vec('B1-intent-overcome', ['T14', 'Z9'], ['B1', 'M4'], 'Offenes intent aus Lauf 61 (abgebrochen), vollständiger Nachweis in Lauf 62',
    'Offenes intent vor dem Lauf von S_t ⇒ überwunden ⇒ in_sync.',
    s, [IN_SYNC(1, 620)], Z('Z9', 'synced'), P(620))

s = base(targets=(1,))
s.observe(1, 'zone_verify', 58, 'verified', None, S_W, S_W, file_hash('V', S_W), zone_id=7, mirror=False)
vec('B1-historic-overcome', ['T3', 'Z6'], ['B1', 'R2', 'A1'], 'Nicht gespiegelte Beobachtung der früheren Zone 7 mit Laufschlüssel 58, aber gespeichertem Zeitpunkt NACH der aktuellen Beobachtung',
    'Geändert nach Review A1: Laufschlüssel (58 < 60) und gespeicherte Wanduhrzeit (nach O_t) widersprechen sich ⇒ Lage vor O_t nicht nachgewiesen ⇒ T3. Positivfall: B1-historic-older.',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = base(targets=(1,))
s.observe(1, 'zone_verify', None, 'verified', None, S_W, S_W, file_hash('V', S_W), zone_id=7, mirror=False)
vec('B1-historic-undeterminable', ['T3', 'Z6'], ['B1', 'R2'], 'Wie B1-historic-overcome, aber ohne Laufschlüssel',
    'Zeitliche Einordnung nicht möglich ⇒ T3.',
    s, [T(1, 'T3', 'unknown', 'reference_incomplete')], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = Scn((1,)).run(50).epoch_at(50).run(58)
s.publish(58, 580, 'W', S_W, {1: {'zs': 'ok', 'check': 'accept', 'check_order': 0, 'conf': 'failed', 'conf_code': 'run_lock_lost'}}, rev=4)
s.run(60).publish(60, 600, 'X', S_X, {1: ok_check(S_W, 'W')}, rev=5).zone(5, 'X', 0)
vec('B1-uncertain-overcome', ['T14', 'Z9'], ['B1', 'M4'], 'Verspätete (ungeordnete) Agent-Prüfung aus Lauf 58 vor dem Nachweis in Lauf 60',
    'Schreibbezogene Lücke vor O_t und vor dem Lauf von S_t ⇒ überwunden.',
    s, [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600))

s = base(targets=(1,))
s.ref('monitoring', 1, 60, None, 0, obs='verified', file_serial=S_X, served_serial=S_X, file_hash=file_hash('X', S_X))
s.run(61, kind='all').monitor(61, 1, 'verified', 'X', S_X)
vec('B1-uncertain-observation', ['T14', 'Z9'], ['B1', 'M4'], 'Ungeordnet gespeicherte Monitoring-Beobachtung (W = 60), danach geordnete Beobachtung W = 61',
    'Beobachtungsbezogene Lücke vor O_t ⇒ durch die spätere geordnete Beobachtung überwunden (kein Dauerblock nach Monitoring-Überschneidungen).',
    s, [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600))

s = base(targets=(1,)).run(61).publish(61, 610, 'Y', S_Y, {1: {'zs': 'unknown', 'check': 'accept', 'check_order': 0,
                                                                 'check_file': S_X, 'check_served': S_X}}, rev=6)
s.run(62, kind='all').monitor(62, 1, 'verified', 'X', S_X).zone(6, 'Y', 1)
vec('B1-uncertain-between', ['T13e', 'Z6'], ['B1', 'M4'], 'Ungeordnete Agent-Prüfung aus Lauf 61 zwischen S_t (Lauf 60) und Beobachtung (W = 62)',
    'Schreibbezogene Lücke vor O_t, aber nicht vor dem Lauf von S_t ⇒ nicht nachweislich überwunden ⇒ T13e.',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 600)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

s = Scn((1,)).run(50).epoch_at(50).run(60).publish(60, 600, 'X', S_X, {1: {'zs': 'ok', 'check': 'no_report', 'no_report_reason': 'no_serial_check'}}, rev=5)
s.zone(5, 'X', 0)
vec('B1-no-accept', ['T13e', 'Z6'], ['B1', 'M5'], 'S_t ohne geordneten accept (no_report), sonst vollständig',
    'Der maßgebliche Versuch braucht einen geordneten agent_check mit accept (Vorschlag M5) ⇒ T13e.',
    s, [T(1, 'T13e', 'unknown', 'reference_incomplete', 600)], Z('Z6', 'unknown', target_reason='reference_incomplete'))

# ============================================================================ Rückstände
s = base().monitor(60, 3, 'verified', 'X', S_X)
vec('RES-residue', ['T14', 'Z9'], ['Rückstand'], 'Nicht zugewiesener Server 3 hält X (verified)', 'residue ohne Zustandswirkung.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z9', 'synced'), P(600), residues=[{'serverId': 3, 'kind': 'residue'}])

s = base()
s.targets, s.inactive = [1], [2]
vec('RES-inactive', ['T14', 'Z9'], ['Rückstand'], 'Zugewiesener, deaktivierter Server 2 mit Beobachtung',
    'residue_inactive_server; Zone aus Ziel 1 bewertet.', s, [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600),
    residues=[{'serverId': 2, 'kind': 'residue_inactive_server'}])

s = base().monitor(60, 3, 'unknown', reason='dig_timeout')
vec('RES-unknown', ['T14', 'Z9'], ['Rückstand'], 'Nicht zugewiesener Server 3 mit Beobachtung unknown', 'residue_unknown.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z9', 'synced'), P(600), residues=[{'serverId': 3, 'kind': 'residue_unknown'}])

s = base().monitor(60, 3, 'absent')
vec('RES-absent', ['T14', 'Z9'], ['Rückstand'], 'Nicht zugewiesener Server 3 mit Beobachtung absent', 'Kein Rückstand.',
    s, [IN_SYNC(1, 600), IN_SYNC(2, 600)], Z('Z9', 'synced'), P(600))

s = Scn((1, 2)).run(50).epoch_at(50).run(60).publish(60, 600, 'X', S_X, {1: ok_check(), 2: {'zs': 'ok', 'check': 'accept', 'conf': 'failed'}}, rev=5)
s.targets, s.inactive = [1], [2]
s.zone(5, 'X', 0)
vec('RES-inactive-unobserved', ['T14', 'Z9'], ['Rückstand', 'M8', 'A5'], 'Deaktivierter zugewiesener Server 2 ohne Beobachtung, früher beliefert',
    'Geändert nach Review A5: möglicher Rückstand ohne Beobachtung als eigene Art residue_inactive_unobserved (kein Nachweis, dass die Zone dort vorhanden ist); Name aus der Zuweisung (nameSource current).',
    s, [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600), residues=[{'serverId': 2, 'kind': 'residue_inactive_unobserved'}])

s = base().monitor(60, 2, 'absent')
s.targets, s.inactive = [1], [2]
vec('RES-inactive-absent', ['T14', 'Z9'], ['Rückstand'], 'Deaktivierter Server 2 mit Beobachtung absent', 'absent ⇒ kein Rückstand.',
    s, [IN_SYNC(1, 600)], Z('Z9', 'synced'), P(600))

s = base().monitor(60, 3, 'verified', 'X', S_X).monitor(60, 2, 'absent')
vec('RES-no-effect', ['T14', 'T11', 'Z7'], ['Rückstand'], 'Rückstand auf Server 3 bei abweichendem Ziel 2',
    'Rückstände verändern den Zonenzustand nicht: Z7 aus den aktuellen Zielen; residue zusätzlich.',
    s, [IN_SYNC(1, 600), T(2, 'T11', 'differs', 'not_served')], Z('Z7', 'partial', 'targets_diverge'),
    residues=[{'serverId': 3, 'kind': 'residue'}])

s = base().run(61).publish(61, 610, 'X', S_Y, two({'zs': 'unknown'}), rev=5)
s.monitor(61, 1, 'verified', 'X', S_X).monitor(61, 2, 'verified', 'X', S_X).zone(5, 'X', 0)
vec('T15-synced', ['T15', 'Z9'], ['P-Vertrag', 'M16'], 'Wie T15, aber changed = 0 (Head = P)',
    'Folge des P-Vertrags aus 5o (content_equal gehört zu P): alle Ziele mit identischem S_t ⇒ P = 600 = Head ⇒ Z9 synced. Abweichend von Abschnitt 10 („inhaltsgleich nie synced“); zur Entscheidung M16.',
    s, [T(1, 'T15', 'content_equal', 'serial_divergent', 600), T(2, 'T15', 'content_equal', 'serial_divergent', 600)],
    Z('Z9', 'synced'), P(600))

# Projektion (Rollen): ausgewählte Vektoren erhalten die vollständige erwartete Ausgabe je Rolle (build.py)
PROJECTION_IDS = ['SZ-BASE', 'SZ-B1', 'T1a', 'T9', 'Z0', 'Z8', 'KR-former-zone-open', 'KR-fence-hint', 'RES-residue',
                  'Z5-B4', 'RES-inactive-unobserved', 'RES-inactive']

import os as _os2
exec(open(_os2.path.join(_os2.path.dirname(_os2.path.abspath(__file__)) if '__file__' in dir() else '.', 'vectors_c.py'), encoding='utf-8').read())
