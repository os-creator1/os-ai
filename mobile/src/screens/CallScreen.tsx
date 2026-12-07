import React, { useEffect, useState } from 'react';
import { Pressable, StyleSheet, View } from 'react-native';
import { Avatar, Button, Icon, Text } from '../components';
import { useOptionalCalls } from '../calling/CallManager';
import { colors, radius, space } from '../theme';
import { useBottomInset, useTopInset } from './ui';

const mmss = (s: number) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
const KEYS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'];

/**
 * Full-screen call UI over the whole app: incoming (Answer / Decline), connecting, ringing the contact (Cancel), connected (mute, keypad,
 * End), and the outcome. Rendered by App above the navigator so a ringing call is reachable from any screen.
 */
export function CallOverlay() {
  const calls = useOptionalCalls();
  const top = useTopInset();
  const bottom = useBottomInset();
  const [now, setNow] = useState(Date.now());
  const [keypad, setKeypad] = useState(false);
  const [typed, setTyped] = useState('');
  const call = calls?.call ?? null;

  useEffect(() => {
    if (call?.phase !== 'connected') return;
    const t = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(t);
  }, [call?.phase]);
  useEffect(() => { if (call?.phase !== 'connected') { setKeypad(false); setTyped(''); } }, [call?.phase]);

  if (!calls || !call) return null;
  const who = call.name ?? call.phone ?? 'Unknown caller';
  const status = {
    idle: '', incoming: 'Incoming call', answering: 'Answering…', dialing: 'Connecting your phone…', ringing: `Calling ${call.name ?? call.phone ?? ''}…`,
    connected: call.connectedAt ? mmss(Math.max(0, Math.floor((now - call.connectedAt) / 1000))) : 'On call', ended: call.message ?? 'Call ended',
  }[call.phase];

  return (
    <View testID="call-overlay" accessibilityViewIsModal style={[s.wrap, { paddingTop: top + space.lg, paddingBottom: bottom + space.lg }]}>
      <View style={s.center}>
        <Avatar name={who} size={96} />
        <Text variant="title" align="center" testID="call-who">{who}</Text>
        {call.name && call.phone ? <Text size={15} color={colors.textSecondary}>{call.phone}</Text> : null}
        <Text size={16} weight="600" color={call.phase === 'ended' ? colors.textSecondary : colors.brandPressed} testID="call-status">{status}</Text>
        {call.phase === 'incoming' && !call.legReady ? <Text size={13} color={colors.textSecondary}>Connecting audio…</Text> : null}
      </View>

      {call.phase === 'connected' && keypad ? (
        <View style={s.pad}>
          <Text size={22} align="center" style={{ minHeight: 32 }}>{typed}</Text>
          <View style={s.keys}>{KEYS.map((k) => (
            <Pressable key={k} accessibilityRole="button" accessibilityLabel={`Key ${k}`} onPress={() => { setTyped((x) => x + k); void calls.sendDtmf(k); }} style={s.key}><Text size={24}>{k}</Text></Pressable>
          ))}</View>
        </View>
      ) : null}

      {call.phase === 'incoming' ? (
        <View style={s.row}>
          <Pressable testID="call-decline" accessibilityRole="button" accessibilityLabel="Decline" onPress={() => void calls.decline()} style={[s.round, { backgroundColor: colors.danger }]}><Icon name="phone-off" size={28} color={colors.onBrand} /></Pressable>
          <Pressable testID="call-answer" accessibilityRole="button" accessibilityLabel="Answer" accessibilityState={{ disabled: !call.legReady }} disabled={!call.legReady} onPress={() => void calls.answer()} style={[s.round, { backgroundColor: call.legReady ? colors.success : colors.placeholder }]}><Icon name="phone" size={28} color={colors.onBrand} /></Pressable>
        </View>
      ) : call.phase === 'ended' ? (
        <Button title="Close" onPress={calls.dismiss} testID="call-close" />
      ) : (
        <View style={s.row}>
          {call.phase === 'connected' ? (<>
            <Pressable testID="call-mute" accessibilityRole="button" accessibilityLabel={call.muted ? 'Unmute' : 'Mute'} accessibilityState={{ selected: call.muted }} onPress={() => calls.setMuted(!call.muted)} style={[s.ctl, call.muted && { backgroundColor: colors.brandSoft }]}><Icon name={call.muted ? 'mic-off' : 'mic'} size={24} /></Pressable>
            <Pressable testID="call-keypad" accessibilityRole="button" accessibilityLabel="Keypad" onPress={() => setKeypad((k) => !k)} style={s.ctl}><Icon name="grid" size={24} /></Pressable>
          </>) : null}
          <Pressable testID="call-end" accessibilityRole="button" accessibilityLabel={call.phase === 'connected' ? 'End call' : 'Cancel'} onPress={() => void calls.hangup()} style={[s.round, { backgroundColor: colors.danger }]}><Icon name="phone-off" size={28} color={colors.onBrand} /></Pressable>
        </View>
      )}
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, backgroundColor: colors.background, justifyContent: 'space-between', paddingHorizontal: space.lg, zIndex: 1000, elevation: 1000 },
  center: { alignItems: 'center', gap: space.sm, marginTop: space.xl },
  row: { flexDirection: 'row', justifyContent: 'space-evenly', alignItems: 'center', minHeight: 88 },
  round: { width: 72, height: 72, borderRadius: radius.pill, alignItems: 'center', justifyContent: 'center' },
  ctl: { width: 56, height: 56, borderRadius: radius.pill, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.surface, borderWidth: 1, borderColor: colors.borderSoft },
  pad: { gap: space.sm },
  keys: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'center' },
  key: { width: '33.33%', height: 52, alignItems: 'center', justifyContent: 'center' },
});
