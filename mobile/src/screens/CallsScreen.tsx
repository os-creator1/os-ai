import { formatPhone, toE164 } from '../calling/phone';
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Linking, Pressable, RefreshControl, ScrollView, StyleSheet, View } from 'react-native';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import type { CallNumber, CallRow } from '../api/calls';
import type { CallingCapability } from '../api/types';
import { useOptionalCalls } from '../calling/CallManager';
import { useAuth } from '../auth/AuthContext';
import { Avatar, Banner, Button, EmptyState, ErrorState, Icon, LargeTitle, SegmentedControl, SkeletonList, Text } from '../components';
import { apiBaseUrl } from '../config';
import { listStamp } from '../format/time';
import type { RootStack } from '../navigation/types';
import { colors, radius, space } from '../theme';
import { useTopInset } from './ui';

type Tab = 'recents' | 'keypad' | 'voicemail';
const KEYS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'];
const duration = (s: number | null) => (s == null ? '' : s < 60 ? `${s}s` : `${Math.floor(s / 60)}m ${s % 60}s`);

/**
 * Calls tab. Recents is the real call log. Keypad and the number picker are real and validated, but a call cannot be PLACED from this build:
 * the existing calling stack is a browser WebRTC softphone (or a server dial with no agent audio), and audio on the phone needs a native
 * calling client plus provisioned credentials on a physical device. That is stated plainly rather than faked. Voicemail has no backend yet.
 */
export function CallsScreen() {
  const { api, scope, business } = useAuth();
  const nav = useNavigation<NativeStackNavigationProp<RootStack>>();
  const top = useTopInset();
  const [tab, setTab] = useState<Tab>('recents');
  const [rows, setRows] = useState<CallRow[] | null>(null);
  const [numbers, setNumbers] = useState<CallNumber[]>([]);
  const [cap, setCap] = useState<CallingCapability | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const [dial, setDial] = useState('');
  const [notice, setNotice] = useState<string | null>(null);
  const calls = useOptionalCalls();
  const canCall = business?.features.calls === true && !!calls;
  const seq = useRef(0);

  const load = useCallback(async () => {
    if (!scope) return;
    const mine = ++seq.current;
    setError(null);
    try {
      const [h, c] = await Promise.all([api.callHistory(scope), api.callingCapability(scope).catch(() => null)]);
      if (mine !== seq.current) return;
      setRows(h); setCap(c);
      api.callNumbers(scope).then((n) => { if (mine === seq.current) setNumbers(n); }).catch(() => undefined);
    } catch (e) {
      // An older server (or a person without calling permission) has no call log: Recents then says so instead of failing.
      if (mine === seq.current) { setRows([]); setError(e instanceof Error && /not found/i.test(e.message) ? null : e instanceof Error ? e.message : 'Could not load calls.'); }
    }
  }, [api, scope]);
  useFocusEffect(useCallback(() => { void load(); return () => { seq.current++; }; }, [load]));
  useEffect(() => { setRows(null); setNumbers([]); setCap(null); setDial(''); }, [scope?.businessUid]);

  const web = apiBaseUrl();
  const dialNumber = async () => {
    setNotice(null);
    if (!scope) return;
    if (!canCall) { setNotice('Calling from the app is not available for this business or on this version.'); return; }
    // Any valid number can be called: the server recognises a saved contact by its number and otherwise dials the number as typed,
    // through the same permission, billing, opt-out and abuse checks as a contact call.
    const e164 = toE164(dial);
    void calls!.place({ number: e164 }, { name: null, phone: e164 });
  };
  const press = (k: string) => setDial((d) => (d.length < 20 ? d + k : d));
  const valid = /^\+?[0-9]{7,15}$/.test(dial.replace(/[\s()-]/g, ''));

  return (
    <View testID="calls-screen" style={[s.wrap, { paddingTop: top + space.sm }]}>
      <View style={s.titleRow}><LargeTitle>Calls</LargeTitle></View>
      <View style={s.seg}><SegmentedControl<Tab> options={[{ value: 'recents', label: 'Recents' }, { value: 'keypad', label: 'Keypad' }, { value: 'voicemail', label: 'Voicemail' }]} value={tab} onChange={setTab} testID="calls-tab" /></View>

      {tab === 'recents' ? (
        error ? <ErrorState message={error} onRetry={() => void load()} /> : rows === null ? <SkeletonList rows={5} /> : (
          <ScrollView contentContainerStyle={s.content} refreshControl={<RefreshControl refreshing={refreshing} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}>
            {rows.length === 0 ? <EmptyState icon="phone" title="No calls yet" message="Calls made or received for this business will be listed here." /> : rows.map((r) => <Row key={r.id} r={r} onText={(phone) => nav.navigate('NewConversation', { phone })} onContact={(uid) => nav.navigate('ContactProfile', { uid })} onAdd={(phone) => nav.navigate('AddContact', { phone })} />)}
          </ScrollView>
        )
      ) : tab === 'keypad' ? (
        <View style={s.pad}>
          {cap && !cap.available ? <Banner tone="info" title="Calling isn't set up here" message={cap.reason ?? 'Calling is not available for this business.'} /> : null}
          <Text testID="dial-display" variant="title" align="center" style={s.display} numberOfLines={1}>{dial || ' '}</Text>
          {numbers.length > 0 ? <Text size={13} color={colors.textSecondary} align="center">From {numbers.find((n) => n.primary)?.number ?? numbers[0].number}</Text> : null}
          <View style={s.keys}>
            {KEYS.map((k) => <Pressable key={k} accessibilityRole="button" accessibilityLabel={k} onPress={() => press(k)} style={s.key}><Text size={26} weight="500">{k}</Text></Pressable>)}
          </View>
          <View style={s.actions}>
            <Button title="Call" icon="phone" disabled={!valid} onPress={() => void dialNumber()} style={{ flex: 1 }} />
            <Button title="Message" variant="secondary" disabled={!valid} onPress={() => nav.navigate('NewConversation', { phone: dial })} />
            <Button title="Add" variant="secondary" disabled={!valid} onPress={() => nav.navigate('AddContact', { phone: dial })} />
            <Pressable accessibilityRole="button" accessibilityLabel="Delete digit" disabled={!dial} onPress={() => setDial((d) => d.slice(0, -1))} style={s.back}><Icon name="delete" size={22} color={dial ? colors.textPrimary : colors.placeholder} /></Pressable>
          </View>
          {notice ? <Banner tone="warning" title="Can't call that number" message={notice} testID="call-unavailable" action={valid ? { label: 'Text instead', onPress: () => nav.navigate('NewConversation', { phone: dial }) } : undefined} /> : null}
        </View>
      ) : (
        <EmptyState icon="voicemail" title="Voicemail is coming" message="Voicemail isn't recorded for this business yet, so there is nothing to play here." testID="voicemail-empty">
          {web ? <Pressable accessibilityRole="link" onPress={() => { void Linking.openURL(web); }} style={s.link} hitSlop={6}><Text size={15} weight="700" color={colors.brandPressed}>Open MotionGrove on the web</Text><Icon name="external-link" size={15} color={colors.brandPressed} /></Pressable> : null}
        </EmptyState>
      )}
    </View>
  );
}

function Row({ r, onText, onContact, onAdd }: { r: CallRow; onText: (phone: string) => void; onContact: (uid: string) => void; onAdd: (phone: string) => void }) {
  const phone = r.contact?.phone ?? r.number;
  const title = r.contact?.name ?? (phone ? formatPhone(phone) : 'Unknown number');
  const sub = `${r.direction === 'inbound' ? (r.missed ? 'Missed' : 'Incoming') : r.ui_state === 'failed' ? 'Failed' : 'Outgoing'}${r.duration_seconds ? ` · ${duration(r.duration_seconds)}` : ''}`;
  return (
    <Pressable testID={`call-${r.id}`} accessibilityRole="button" accessibilityLabel={`${title}, ${sub}`} onPress={() => (r.contact ? onContact(r.contact.uid) : phone ? onText(phone) : undefined)}
      onLongPress={() => (!r.contact && phone ? onAdd(phone) : undefined)} style={s.row}>
      <Avatar name={title} size={42} />
      <View style={{ flex: 1 }}>
        <Text weight="700" color={r.missed ? colors.danger : colors.textPrimary} numberOfLines={1}>{title}</Text>
        <View style={s.sub}><Icon name={r.direction === 'inbound' ? 'phone-incoming' : 'phone-outgoing'} size={13} color={r.missed ? colors.danger : colors.textSecondary} /><Text size={13.5} color={colors.textSecondary}>{sub}</Text></View>
      </View>
      <Text size={12.5} color={colors.textSecondary}>{listStamp(r.at)}</Text>
    </Pressable>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  titleRow: { minHeight: 44, justifyContent: 'center', paddingHorizontal: space.md },
  seg: { paddingHorizontal: space.md, paddingVertical: space.sm },
  content: { padding: space.md, gap: space.sm, paddingBottom: space.xl },
  row: { flexDirection: 'row', alignItems: 'center', gap: space.sm, minHeight: 64, padding: space.md, backgroundColor: colors.surface, borderRadius: radius.lg, borderWidth: 1, borderColor: colors.borderSoft },
  sub: { flexDirection: 'row', alignItems: 'center', gap: 4 },
  pad: { flex: 1, paddingHorizontal: space.md, gap: space.sm },
  display: { minHeight: 44, marginTop: space.sm },
  keys: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'center' },
  key: { width: '33.33%', height: 58, alignItems: 'center', justifyContent: 'center' },
  actions: { flexDirection: 'row', alignItems: 'center', gap: space.sm },
  back: { width: 52, height: 52, alignItems: 'center', justifyContent: 'center' },
  link: { flexDirection: 'row', alignItems: 'center', gap: 6, minHeight: 44, marginTop: space.sm },
});
