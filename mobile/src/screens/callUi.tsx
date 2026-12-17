import React, { useCallback, useEffect, useRef, useState } from 'react';
import { KeyboardAvoidingView, Platform, Pressable, ScrollView, StyleSheet, TextInput, View, type StyleProp, type ViewStyle } from 'react-native';
import { Icon, Text, type IconName } from '../components';
import { useAuth } from '../auth/AuthContext';
import { uuidv4 } from '../conversations/uuid';
import type { CallContext } from '../api/voice';

/** The call screens' own palette: the approved call designs (dark call, red new-lead), kept here so they cannot drift into the app theme. */
export const call = {
  dark: '#1E1413', darkMid: '#2A1A18', darkGlow: '#4A2724',
  red: '#B4514A', redDeep: '#8F3B35', redGlow: '#D46E64',
  hang: '#E0473B', accept: '#2FA36B', online: '#7FD1AE', yellow: '#F6D27A', yellowInk: '#4A3205',
  glass: 'rgba(255,255,255,.12)', card: 'rgba(255,255,255,.08)', rule: 'rgba(255,255,255,.1)',
  soft: 'rgba(255,255,255,.7)', softer: 'rgba(255,255,255,.85)',
} as const;

const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** "2027-06-13" → "Sat, Jun 13" (or "Sat, Jun 13, 2027"). Read as a calendar date, never shifted by the phone's time zone. */
export function formatEventDate(iso: string | null | undefined, withYear = false): string | null {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso ?? '');
  if (!m) return null;
  const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
  if (Number.isNaN(d.getTime())) return null;
  return `${DAYS[d.getUTCDay()]}, ${MONTHS[d.getUTCMonth()]} ${d.getUTCDate()}${withYear ? `, ${m[1]}` : ''}`;
}

/** "Wedding · 120" (or "Wedding · 120 guests"), whichever parts are known. */
export function formatEvent(ctx: Pick<CallContext, 'event_type' | 'guests'> | null, withGuestWord = false): string | null {
  if (!ctx) return null;
  const guests = ctx.guests ? (withGuestWord ? `${ctx.guests} guests` : ctx.guests) : null;
  return [ctx.event_type, guests].filter(Boolean).join(' · ') || null;
}

export const mmss = (s: number) => `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;

export function agoText(iso: string | null | undefined, now = Date.now()): string | null {
  const t = iso ? Date.parse(iso) : NaN;
  if (Number.isNaN(t)) return null;
  const min = Math.max(0, Math.round((now - t) / 60000));
  return min < 1 ? 'just now' : min < 60 ? `${min} min ago` : min < 1440 ? `${Math.round(min / 60)} h ago` : `${Math.round(min / 1440)} d ago`;
}

/** The deal details for the person on the call. Loaded once per contact; `addNote` saves one and refreshes the list. */
export function useCallContext(contactUid: string | null | undefined) {
  const { api, scope } = useAuth();
  const [ctx, setCtx] = useState<CallContext | null>(null);
  const [noteError, setNoteError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const token = useRef<{ body: string; id: string } | null>(null);

  useEffect(() => {
    setCtx(null);
    setNoteError(null);
    if (!contactUid || !scope) return;
    let live = true;
    api.callContext(scope, contactUid).then((c) => { if (live) setCtx(c); }).catch(() => undefined);
    return () => { live = false; };
  }, [api, scope, contactUid]);

  const addNote = useCallback(async (body: string): Promise<boolean> => {
    const text = body.trim();
    if (!text || !contactUid || !scope || saving) return false;
    // The same text retried keeps its token, so a double tap or a retry after a lost reply saves ONE note.
    if (token.current?.body !== text) token.current = { body: text, id: uuidv4() };
    setSaving(true);
    setNoteError(null);
    try {
      setCtx(await api.addCallNote(scope, contactUid, text, token.current.id));
      token.current = null;
      return true;
    } catch (e) {
      setNoteError(e instanceof Error && e.message ? e.message : 'Couldn’t save the note. Try again.');
      return false;
    } finally { setSaving(false); }
  }, [api, scope, contactUid, saving]);

  return { ctx, addNote, saving, noteError };
}

/** The dark (or red, for a new lead) call background: a soft glow at the top fading to the base colour, built from stacked circles. */
export function CallBackdrop({ lead, children, testID }: { lead?: boolean; children: React.ReactNode; testID?: string }) {
  const glow = lead ? [[call.red, 460], [call.redGlow, 300]] as const : [[call.darkMid, 520], [call.darkGlow, 320]] as const;
  return (
    <View testID={testID} accessibilityViewIsModal style={[s.screen, { backgroundColor: lead ? call.redDeep : call.dark }]}>
      {glow.map(([color, size], i) => (
        <View key={i} pointerEvents="none" style={{ position: 'absolute', top: -size * 0.62, left: '50%', marginLeft: -size / 2, width: size, height: size, borderRadius: size / 2, backgroundColor: color, opacity: i === 0 ? 1 : 0.75 }} />
      ))}
      {children}
    </View>
  );
}

export function LinePill({ name }: { name: string }) {
  return (
    <View style={s.line} testID="call-line">
      <Icon name="phone" size={14} color={call.softer} />
      <Text size={13.5} weight="600" color={call.softer} numberOfLines={1}>{name}</Text>
    </View>
  );
}

export function Initials({ name, size, bg = call.red, fg = '#FFFFFF', rings }: { name: string | null; size: number; bg?: string; fg?: string; rings?: boolean }) {
  const words = (name ?? '').trim().split(/\s+/).filter((w) => /\p{L}/u.test(w[0] ?? ''));
  const text = words.length === 0 ? '' : (words[0][0] + (words.length > 1 ? words[words.length - 1][0] : '')).toUpperCase();
  return (
    <View style={{ width: size, height: size, borderRadius: size / 2, backgroundColor: bg, alignItems: 'center', justifyContent: 'center' }}>
      {rings ? (<>
        <View pointerEvents="none" style={[s.ring, { top: -14, left: -14, right: -14, bottom: -14, borderRadius: (size + 28) / 2, borderColor: 'rgba(255,255,255,.18)' }]} />
        <View pointerEvents="none" style={[s.ring, { top: -30, left: -30, right: -30, bottom: -30, borderRadius: (size + 60) / 2, borderColor: 'rgba(255,255,255,.09)' }]} />
      </>) : null}
      {text ? <Text size={size * 0.345} weight="800" color={fg}>{text}</Text> : <Icon name="user" size={size * 0.4} color={fg} />}
    </View>
  );
}

export type InfoRow = { icon: IconName; label: string; value: string; color?: string };

/** The frosted card of Stage / Event / Date / Came from rows. Rows with nothing to show are left out; with none at all the card is not drawn. */
export function InfoCard({ rows, testID }: { rows: (InfoRow | null)[]; testID?: string }) {
  const shown = rows.filter((r): r is InfoRow => r !== null);
  if (shown.length === 0) return null;
  return (
    <View testID={testID} style={s.info}>
      {shown.map((r, i) => (
        <View key={r.label} style={[s.infoRow, i < shown.length - 1 && { borderBottomWidth: 1, borderBottomColor: call.rule }]}>
          <Icon name={r.icon} size={18} color={r.color ?? call.yellow} />
          <Text size={14} color={call.soft} style={{ flex: 1 }}>{r.label}</Text>
          <Text size={15} weight="700" color="#FFFFFF" numberOfLines={1} style={{ flexShrink: 1 }}>{r.value}</Text>
        </View>
      ))}
    </View>
  );
}

/** Round glass control (Mute / Keypad / Speaker / Message / Remind me) with its label underneath. `on` fills it white. */
export function Ctl({ icon, label, on, onPress, testID, disabled }: { icon: IconName; label: string; on?: boolean; onPress: () => void; testID?: string; disabled?: boolean }) {
  return (
    <View style={s.labelled}>
      <Pressable testID={testID} accessibilityRole="button" accessibilityLabel={label} accessibilityState={{ selected: !!on, disabled: !!disabled }} disabled={disabled} onPress={onPress} style={[s.ctl, on && { backgroundColor: '#FFFFFF' }, disabled && { opacity: 0.4 }]}>
        <Icon name={icon} size={24} color={on ? call.dark : '#FFFFFF'} />
      </Pressable>
      <Text size={13} weight="600" color="rgba(255,255,255,.8)">{label}</Text>
    </View>
  );
}

/** The 76px Answer / Decline / End button with its label. */
export function BigButton({ kind, label, icon, onPress, testID, disabled }: { kind: 'red' | 'green'; label: string; icon: IconName; onPress: () => void; testID: string; disabled?: boolean }) {
  const bg = kind === 'red' ? call.hang : call.accept;
  return (
    <View style={s.bigWrap}>
      <Pressable testID={testID} accessibilityRole="button" accessibilityLabel={label} accessibilityState={{ disabled: !!disabled }} disabled={disabled} onPress={onPress}
        style={[s.big, { backgroundColor: disabled ? 'rgba(255,255,255,.25)' : bg, shadowColor: bg }]}>
        <Icon name={icon} size={30} color="#FFFFFF" />
      </Pressable>
      <Text size={14} weight="600" color={call.softer}>{label}</Text>
    </View>
  );
}

/** A flat glass button (Notes / Contact), with an optional yellow count badge. */
export function GlassButton({ icon, title, badge, onPress, testID, style }: { icon: IconName; title: string; badge?: number; onPress: () => void; testID?: string; style?: StyleProp<ViewStyle> }) {
  return (
    <Pressable testID={testID} accessibilityRole="button" accessibilityLabel={badge ? `${title}, ${badge}` : title} onPress={onPress} style={[s.glassBtn, style]}>
      <Icon name={icon} size={18} color="#FFFFFF" />
      <Text size={15} weight="600" color="#FFFFFF">{title}</Text>
      {badge ? <View style={s.badgeCount}><Text size={12} weight="800" color={call.yellowInk}>{badge}</Text></View> : null}
    </Pressable>
  );
}

/** "Notes on Daniel": the bottom sheet over the call. Saves to the contact's deal without leaving the call. */
export function NotesSheet({ first, ctx, elapsed, saving, error, onSave, onClose, onOpenContact }: {
  first: string; ctx: CallContext | null; elapsed: string | null; saving: boolean; error: string | null;
  onSave: (body: string) => Promise<boolean>; onClose: () => void; onOpenContact: () => void;
}) {
  const [text, setText] = useState('');
  const save = async () => { if (await onSave(text)) setText(''); };
  const noDeal = ctx !== null && ctx.deal_uid === null;
  return (
    <View style={StyleSheet.absoluteFill} testID="notes-sheet">
      <Pressable accessibilityLabel="Close notes" style={[StyleSheet.absoluteFill, { backgroundColor: 'rgba(10,5,4,.45)' }]} onPress={onClose} />
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={s.sheetWrap} pointerEvents="box-none">
        <View style={s.sheet}>
          <View style={s.grab} />
          <View style={{ flexDirection: 'row', alignItems: 'center', gap: 10, marginBottom: 6 }}>
            <Text size={19} weight="800" style={{ flex: 1 }}>Notes on {first}</Text>
            {elapsed ? <View style={s.onCall}><Text size={12.5} weight="700" color="#17693F">● On call {elapsed}</Text></View> : null}
          </View>
          <View style={{ flexDirection: 'row', gap: 8, alignItems: 'center', marginTop: 8, marginBottom: 4 }}>
            <TextInput testID="notes-input" value={text} onChangeText={setText} placeholder="Add a note…" placeholderTextColor="#7A716C" multiline maxLength={2000}
              accessibilityLabel="New note" style={s.noteInput} editable={!noDeal} />
            <Pressable testID="notes-save" accessibilityRole="button" accessibilityLabel="Save note" disabled={saving || !text.trim() || noDeal} onPress={() => void save()}
              style={[s.save, (saving || !text.trim() || noDeal) && { opacity: 0.5 }]}>
              <Text size={15} weight="700" color="#FFFFFF">{saving ? 'Saving…' : 'Save'}</Text>
            </Pressable>
          </View>
          {error ? <Text testID="notes-error" size={13} color="#A3352A">{error}</Text> : null}
          {noDeal ? <Text testID="notes-nodeal" size={13} color="#6B625E">No deal exists for {first} yet, so there is nowhere to save a note.</Text> : null}
          <ScrollView style={{ maxHeight: 260 }} keyboardShouldPersistTaps="handled">
            {(ctx?.notes ?? []).map((n) => (
              <View key={n.uid} testID="notes-item" style={s.noteRow}>
                <Text size={12.5} weight="600" color="#8A817C">{[shortDate(n.created_at), n.author].filter(Boolean).join(' · ')}</Text>
                <Text size={15} style={{ lineHeight: 21 }}>{n.body}</Text>
              </View>
            ))}
          </ScrollView>
          <Pressable testID="notes-open-contact" accessibilityRole="button" accessibilityLabel="Open full contact" onPress={onOpenContact} style={s.openContact}>
            <Icon name="user" size={18} />
            <Text size={15} weight="600">Open full contact</Text>
          </Pressable>
        </View>
      </KeyboardAvoidingView>
    </View>
  );
}

function shortDate(iso: string | null): string | null {
  const t = iso ? new Date(iso) : null;
  return t && !Number.isNaN(t.getTime()) ? `${MONTHS[t.getMonth()]} ${t.getDate()}` : null;
}

const s = StyleSheet.create({
  screen: { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, zIndex: 1000, elevation: 1000, overflow: 'hidden', alignItems: 'center', paddingHorizontal: 24 },
  line: { flexDirection: 'row', alignItems: 'center', gap: 8, height: 34, paddingHorizontal: 14, borderRadius: 17, backgroundColor: call.glass, maxWidth: '100%' },
  ring: { position: 'absolute', borderWidth: 2 },
  info: { width: '100%', borderRadius: 20, backgroundColor: call.card, paddingHorizontal: 16, paddingVertical: 4 },
  infoRow: { flexDirection: 'row', alignItems: 'center', gap: 12, minHeight: 50 },
  labelled: { alignItems: 'center', gap: 8 },
  ctl: { width: 66, height: 66, borderRadius: 33, backgroundColor: call.glass, alignItems: 'center', justifyContent: 'center' },
  bigWrap: { alignItems: 'center', gap: 10 },
  big: { width: 76, height: 76, borderRadius: 38, alignItems: 'center', justifyContent: 'center', shadowOffset: { width: 0, height: 10 }, shadowOpacity: 0.35, shadowRadius: 12, elevation: 8 },
  glassBtn: { flex: 1, height: 50, borderRadius: 14, backgroundColor: call.glass, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8 },
  badgeCount: { minWidth: 22, height: 22, paddingHorizontal: 5, borderRadius: 11, backgroundColor: call.yellow, alignItems: 'center', justifyContent: 'center' },
  sheetWrap: { flex: 1, justifyContent: 'flex-end' },
  sheet: { backgroundColor: '#FFFFFF', borderTopLeftRadius: 24, borderTopRightRadius: 24, paddingTop: 8, paddingHorizontal: 20, paddingBottom: 34 },
  grab: { width: 38, height: 5, borderRadius: 3, backgroundColor: '#D9D2CB', alignSelf: 'center', marginBottom: 12 },
  onCall: { height: 28, paddingHorizontal: 10, borderRadius: 14, backgroundColor: '#E3F3EA', alignItems: 'center', justifyContent: 'center' },
  noteInput: { flex: 1, minHeight: 48, maxHeight: 110, borderRadius: 12, borderWidth: 1.5, borderColor: call.red, paddingHorizontal: 14, paddingVertical: 12, fontSize: 15, color: '#1F1A19' },
  save: { height: 48, paddingHorizontal: 16, borderRadius: 12, backgroundColor: call.red, alignItems: 'center', justifyContent: 'center' },
  noteRow: { gap: 3, paddingVertical: 12, borderTopWidth: 1, borderTopColor: '#F0EBE6' },
  openContact: { marginTop: 6, height: 48, borderRadius: 12, borderWidth: 1, borderColor: '#E1DBD5', flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8 },
});
