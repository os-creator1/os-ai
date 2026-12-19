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
const KEYS: Array<[string, string]> = [['1', ''], ['2', 'ABC'], ['3', 'DEF'], ['4', 'GHI'], ['5', 'JKL'], ['6', 'MNO'], ['7', 'PQRS'], ['8', 'TUV'], ['9', 'WXYZ'], ['*', ''], ['0', '+'], ['#', '']];
/** A US number without its +1, so it reads and formats like the rest of the typing; other numbers keep their +. */
export const nationalDigits = (phone: string) => { const d = phone.replace(/\D/g, ''); return phone.trim().startsWith('+1') && d.length === 11 ? d.slice(1) : phone.replace(/[^\d+]/g, ''); };
/** Shows what has been typed the way a US number reads as you go: (512) 555-01. Anything else is shown as typed. */
export function dialFormat(raw: string): string {
  const d = raw.replace(/[^\d]/g, '');
  if (raw.startsWith('+') || /[*#]/.test(raw) || d.length > 10) return raw;
  if (d.length <= 3) return d;
  if (d.length <= 6) return `(${d.slice(0, 3)}) ${d.slice(3)}`;
  return `(${d.slice(0, 3)}) ${d.slice(3, 6)}-${d.slice(6)}`;
}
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
  // The keypad shrinks to fit short screens so the call button is never hidden behind the tab bar.
  const [padH, setPadH] = useState(0);
  const ks = padH ? Math.max(54, Math.min(74, Math.floor((padH - 235) / 5))) : 74;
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
  // A saved contact whose number starts with what is typed, offered as a one-tap "Use".
  const [hit, setHit] = useState<{ name: string | null; phone: string } | null>(null);
  useEffect(() => {
    const digits = dial.replace(/\D/g, '');
    if (!scope || tab !== 'keypad' || digits.length < 4) { setHit(null); return; }
    let live = true;
    const t = setTimeout(() => {
      api.searchContacts(scope, digits).then((r) => {
        if (!live) return;
        const m = r.find((c) => c.phone && c.phone.replace(/\D/g, '').replace(/^1(?=\d{10}$)/, '').startsWith(digits.replace(/^1(?=\d{10}$)/, '')) && c.phone.replace(/\D/g, '') !== digits);
        setHit(m ? { name: m.name, phone: m.phone } : null);
      }).catch(() => { if (live) setHit(null); });
    }, 250);
    return () => { live = false; clearTimeout(t); };
  }, [api, scope, dial, tab]);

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
        <View style={s.pad} onLayout={(e) => setPadH(Math.round(e.nativeEvent.layout.height))}>
          {cap && !cap.available ? <Banner tone="info" title="Calling isn't set up here" message={cap.reason ?? 'Calling is not available for this business.'} /> : null}
          <View style={s.displayWrap}>
            <View style={s.displayRow}>
              <Text testID="dial-display" size={34} weight="600" numberOfLines={1} style={s.display}>{dialFormat(dial)}</Text>
              <View style={s.caret} />
            </View>
            {hit ? (
              <Pressable accessibilityRole="button" accessibilityLabel={`Use ${hit.name ?? hit.phone}`} testID="dial-suggestion" onPress={() => setDial(nationalDigits(hit.phone))} style={s.suggest}>
                <Avatar name={hit.name ?? hit.phone} size={26} />
                <Text size={14} color={colors.textInk} numberOfLines={1} style={{ flexShrink: 1 }}>{hit.name ? `${hit.name} · ` : ''}{formatPhone(hit.phone)}</Text>
                <Text size={14} weight="700" color={colors.brandPressed} style={{ paddingHorizontal: 6 }}>Use</Text>
              </Pressable>
            ) : valid ? (
              <Pressable accessibilityRole="button" accessibilityLabel="Add contact" onPress={() => nav.navigate('AddContact', { phone: dial })} style={s.suggest}>
                <Icon name="user-plus" size={15} color={colors.brandPressed} /><Text size={14} weight="700" color={colors.brandPressed}>Add contact</Text>
              </Pressable>
            ) : <View style={{ height: 34 }} />}
          </View>
          <View style={s.keys}>
            {KEYS.map(([k, letters]) => (
              <View key={k} style={s.cell}>
                <Pressable accessibilityRole="button" accessibilityLabel={k} onPress={() => press(k)} onLongPress={k === '0' ? () => press('+') : undefined} style={[s.key, { width: ks, height: ks, borderRadius: ks / 2 }]}>
                  <Text size={30} weight="500" style={{ lineHeight: 34 }}>{k}</Text>
                  <Text size={10} weight="700" color="#8A817C" style={s.letters}>{letters}</Text>
                </Pressable>
              </View>
            ))}
          </View>
          <View style={s.bottomRow}>
            <View style={s.side}>
              <Pressable accessibilityRole="button" accessibilityLabel="Message" disabled={!valid} onPress={() => nav.navigate('NewConversation', { phone: dial })} style={[s.sideBtn, !valid && { opacity: 0.4 }]}>
                <Icon name="message-circle" size={24} color={colors.textPrimary} /><Text size={12} weight="600" color={colors.textTertiary}>Text</Text>
              </Pressable>
            </View>
            <View style={s.cell}>
              <Pressable accessibilityRole="button" accessibilityLabel="Call" accessibilityState={{ disabled: !valid }} disabled={!valid} onPress={() => void dialNumber()} style={[s.callBtn, { width: ks, height: ks, borderRadius: ks / 2 }, !valid && { opacity: 0.4 }]}>
                <Icon name="phone" size={30} color={colors.onBrand} />
              </Pressable>
            </View>
            <View style={s.side}>
              <Pressable accessibilityRole="button" accessibilityLabel="Delete digit" disabled={!dial} onPress={() => setDial((d) => d.slice(0, -1))} onLongPress={() => setDial('')} style={[s.sideBtn, !dial && { opacity: 0.4 }]}>
                <Icon name="delete" size={26} color={colors.textPrimary} />
              </Pressable>
            </View>
          </View>
          {numbers.length > 0 ? (
            <View style={s.from}><Text size={13.5} weight="600" color={colors.textTertiary}>Calling from {formatPhone(numbers.find((n) => n.primary)?.number ?? numbers[0].number)}</Text></View>
          ) : null}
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
  pad: { flex: 1, paddingHorizontal: space.md },
  displayWrap: { alignItems: 'center', gap: 8, paddingTop: 22 },
  displayRow: { flexDirection: 'row', alignItems: 'center', gap: 12, minHeight: 44 },
  display: { letterSpacing: 0.3 },
  caret: { width: 2, height: 34, backgroundColor: colors.brand },
  suggest: { flexDirection: 'row', alignItems: 'center', gap: 8, height: 34, paddingLeft: 4, paddingRight: 6, borderRadius: 17, backgroundColor: colors.surface, borderWidth: 1, borderColor: '#ECE6E0', maxWidth: '100%', alignSelf: 'center', paddingVertical: 0 },
  keys: { flexDirection: 'row', flexWrap: 'wrap', paddingTop: 18, paddingHorizontal: 18, rowGap: 10 },
  cell: { width: '33.33%', alignItems: 'center' },
  key: { width: 74, height: 74, borderRadius: 37, backgroundColor: colors.surface, alignItems: 'center', justifyContent: 'center', borderBottomWidth: 1, borderBottomColor: '#E6E0DA' },
  letters: { height: 12, marginTop: 3, letterSpacing: 1.4 },
  bottomRow: { flexDirection: 'row', alignItems: 'center', paddingTop: 12, paddingHorizontal: 18 },
  side: { width: '33.33%', alignItems: 'center' },
  sideBtn: { width: 64, height: 64, borderRadius: 32, alignItems: 'center', justifyContent: 'center', gap: 2 },
  callBtn: { width: 74, height: 74, borderRadius: 37, backgroundColor: '#2FA36B', alignItems: 'center', justifyContent: 'center' },
  from: { alignSelf: 'center', marginTop: 14, paddingHorizontal: 14, height: 34, borderRadius: 17, backgroundColor: colors.fill, justifyContent: 'center' },
  link: { flexDirection: 'row', alignItems: 'center', gap: 6, minHeight: 44, marginTop: space.sm },
});
