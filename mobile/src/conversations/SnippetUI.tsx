import React, { useEffect, useRef, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, TextInput, View } from 'react-native';
import type { ConversationSnippet, SnippetBooking } from '../api/snippets';
import { useAuth } from '../auth/AuthContext';
import { Button, Icon, Pill, SearchField, Sheet, Text } from '../components';
import { SegmentText } from '../snippets/Highlight';
import type { MissingInfo } from '../snippets/useSnippetDraft';
import { colors, radius } from '../theme';
import { fontFamilyFor } from '../theme';

/** "/dep" suggestions above the message box (design "Snippets · type in a message"). */
export function SlashSuggestions({ items, onPick }: { items: ConversationSnippet[]; onPick: (s: ConversationSnippet) => void }) {
  if (items.length === 0) return null;
  return (
    <View style={s.slash} testID="slash-suggestions">
      <Text size={11.5} weight="700" color={colors.textSecondary} style={s.cap}>SNIPPETS</Text>
      {items.map((it, i) => (
        <Pressable key={it.uid} testID={`slash-${it.shortcut}`} accessibilityRole="button" accessibilityLabel={`${it.name}, /${it.shortcut}`} onPress={() => onPick(it)} style={[s.slashRow, i === 0 && s.slashFirst]}>
          <View style={s.docTile}><Icon name="file-text" size={16} color={colors.brandPressed} /></View>
          <View style={{ flex: 1, gap: 2 }}>
            <View style={s.titleLine}>
              <Text weight="800" numberOfLines={1} style={{ flexShrink: 1 }}>{it.name}</Text>
              <Text size={13} weight="600" color={colors.brandPressed} style={s.mono}>{`/${it.shortcut}`}</Text>
            </View>
            <SegmentText segments={it.preview.segments} size={14} color={colors.textSecondary} lines={1} />
          </View>
        </Pressable>
      ))}
    </View>
  );
}

/** The Snippets sheet (design "Snippets sheet in a conversation"): search, preview for THIS contact, Insert. */
export function SnippetsSheet({ uid, contactName, bookingUid, onInsert, onManage, onClose }: {
  uid: string; contactName?: string | null; bookingUid?: string; onInsert: (snippetUid: string) => void; onManage: () => void; onClose: () => void;
}) {
  const { api, scope } = useAuth();
  const [q, setQ] = useState('');
  const [rows, setRows] = useState<ConversationSnippet[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [picked, setPicked] = useState<string | null>(null);
  const ticket = useRef(0);
  const first = (contactName ?? '').trim().split(/\s+/)[0] || null;

  useEffect(() => {
    if (!scope) return;
    const mine = ++ticket.current;
    const t = setTimeout(() => {
      api.conversationSnippets(scope, uid, { q: q.trim() || undefined, booking: bookingUid })
        .then((r) => { if (mine === ticket.current) { setRows(r.snippets); setError(null); setPicked((p) => p ?? r.snippets[0]?.uid ?? null); } })
        .catch((e) => { if (mine === ticket.current) setError(e instanceof Error ? e.message : 'Could not load snippets.'); });
    }, 150);
    return () => clearTimeout(t);
  }, [api, scope, uid, q, bookingUid]);
  useEffect(() => () => { ticket.current++; }, []);

  return (
    <Sheet title="Snippets" onClose={onClose} scrollable>
      <View style={s.searchRow}>
        <View style={{ flex: 1 }}><SearchField placeholder="Search snippets" value={q} onChangeText={setQ} autoCorrect={false} /></View>
        <Pill label="SMS" tone="info" icon="message-circle" />
      </View>
      {error ? <Text size={13.5} color={colors.danger} accessibilityRole="alert">{error}</Text> : null}
      <ScrollView style={s.list} keyboardShouldPersistTaps="handled">
        {rows === null && !error ? <Text color={colors.textSecondary} style={{ padding: 14 }}>Loading…</Text> : null}
        {rows?.length === 0 ? <Text color={colors.textSecondary} style={{ padding: 14 }}>{q ? 'No snippets match.' : 'No text snippets yet. Add one in Settings.'}</Text> : null}
        {rows?.map((it, i) => {
          const on = picked === it.uid;
          const gaps = it.preview.unresolved.map((u) => u.label);
          return (
            <Pressable key={it.uid} testID={`snippet-row-${it.shortcut}`} accessibilityRole="button" accessibilityState={{ selected: on }} accessibilityLabel={`${it.name}, /${it.shortcut}`} onPress={() => setPicked(it.uid)} style={[s.row, i > 0 && s.rowTop, on && s.rowOn]}>
              <View style={s.titleLine}>
                <Text weight="800" size={16} numberOfLines={1} style={{ flexShrink: 1 }}>{it.name}</Text>
                <Text size={13} weight="600" color={colors.brandPressed} style={s.mono}>{`/${it.shortcut}`}</Text>
              </View>
              <SegmentText segments={it.preview.segments} lines={on ? 4 : 2} color={on ? colors.textPrimary : colors.textSecondary} />
              {on ? (
                <View style={s.rowFoot}>
                  <View style={s.status}>
                    <Icon name={gaps.length === 0 ? 'check' : 'alert-circle'} size={15} color={gaps.length === 0 ? colors.success : colors.warning} />
                    <Text size={13} weight="700" color={gaps.length === 0 ? colors.success : colors.warning} style={{ flexShrink: 1 }}>
                      {gaps.length === 0 ? (first ? `Filled for ${first}` : 'No values to fill') : `Missing ${gaps.join(', ')}`}
                    </Text>
                  </View>
                  <Button title="Insert" compact testID="snippet-insert" onPress={() => onInsert(it.uid)} />
                </View>
              ) : null}
            </Pressable>
          );
        })}
      </ScrollView>
      <View style={s.foot}>
        <Text size={13} color={colors.textSecondary}>Tip: type / in the message box</Text>
        <Pressable accessibilityRole="button" accessibilityLabel="Manage snippets" onPress={onManage} hitSlop={8}><Text size={14} weight="700" color={colors.brandPressed}>Manage</Text></Pressable>
      </View>
    </Sheet>
  );
}

/**
 * Above the message box while the draft still holds a "{{variable}}" (design "Snippet inserted · missing value"). Send stays disabled until
 * every one is filled. Type the value, or, if the contact has several bookings, choose which one the values are about.
 */
export function MissingBar({ info, contactName, bookings, booking, onFill, onChooseBooking, onOpenBooking }: {
  info: MissingInfo; contactName?: string | null; bookings: SnippetBooking[]; booking: SnippetBooking | null;
  onFill: (value: string) => void; onChooseBooking: (b: SnippetBooking) => void; onOpenBooking: (b: SnippetBooking) => void;
}) {
  const [value, setValue] = useState('');
  const first = (contactName ?? '').trim().split(/\s+/)[0] || null;
  useEffect(() => { setValue(''); }, [info.token]);
  // Only until a booking is chosen: a value that is still ambiguous afterwards (e.g. two payment documents) cannot be fixed by choosing again, so it is typed in.
  const choose = info.reason === 'ambiguous' && bookings.length > 1 && !booking;
  return (
    <View style={s.miss} testID="missing-bar">
      <View style={s.missHead}>
        <Icon name="alert-circle" size={17} color={colors.warning} />
        <Text size={14} color="#4A3A1C" style={{ flex: 1 }} testID="missing-label">
          {choose ? 'Which booking? ' : 'Missing '}<Text size={14} weight="800" color="#4A3A1C">{choose ? '' : info.label.toLowerCase()}</Text>{first ? ` for ${first}` : ''}
        </Text>
      </View>
      {choose ? (
        <View style={{ gap: 6 }}>
          {bookings.map((b) => (
            <Pressable key={b.uid} testID={`choose-booking-${b.uid}`} accessibilityRole="button" accessibilityLabel={`Use booking ${b.label}`} onPress={() => onChooseBooking(b)} style={s.bookingRow}>
              <Icon name="calendar" size={16} color={colors.textInk} />
              <Text weight="600" style={{ flex: 1 }}>{b.label}</Text>
            </Pressable>
          ))}
        </View>
      ) : (
        <View style={s.fillRow}>
          <TextInput
            testID="missing-input"
            accessibilityLabel={`Value for ${info.label}`}
            value={value}
            onChangeText={setValue}
            placeholder={info.amount ? '$ amount' : info.label}
            placeholderTextColor={colors.placeholder}
            keyboardType={info.amount ? 'decimal-pad' : 'default'}
            returnKeyType="done"
            onSubmitEditing={() => onFill(value)}
            style={[s.fillInput, fontFamilyFor('400')]}
          />
          <Button title="Fill in" variant="secondary" compact testID="missing-fill" disabled={value.trim() === ''} onPress={() => onFill(value)} />
          {booking?.location_uid ? <Button title="Open booking" variant="secondary" compact testID="open-booking" onPress={() => onOpenBooking(booking)} /> : null}
        </View>
      )}
    </View>
  );
}

const s = StyleSheet.create({
  slash: { marginHorizontal: 10, marginBottom: 6, backgroundColor: colors.surface, borderRadius: 14, borderWidth: 1, borderColor: colors.borderStrong, paddingBottom: 4, overflow: 'hidden' },
  cap: { letterSpacing: 0.6, paddingHorizontal: 14, paddingTop: 10, paddingBottom: 4 },
  slashRow: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 12, paddingVertical: 9, minHeight: 56 },
  slashFirst: { backgroundColor: colors.brandSoft },
  docTile: { width: 34, height: 34, borderRadius: 10, backgroundColor: colors.brandSoft, alignItems: 'center', justifyContent: 'center' },
  titleLine: { flexDirection: 'row', alignItems: 'baseline', gap: 8 },
  mono: { fontFamily: 'monospace' },
  searchRow: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  list: { maxHeight: 360, borderRadius: 14, borderWidth: 1, borderColor: colors.borderSoft },
  row: { paddingHorizontal: 14, paddingVertical: 12, gap: 6 },
  rowTop: { borderTopWidth: 1, borderTopColor: colors.divider },
  rowOn: { backgroundColor: colors.brandSoft, borderLeftWidth: 3, borderLeftColor: colors.brand },
  rowFoot: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 8, marginTop: 4 },
  status: { flexDirection: 'row', alignItems: 'center', gap: 6, flex: 1 },
  foot: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: 4 },
  miss: { marginHorizontal: 10, marginBottom: 8, padding: 12, borderRadius: 14, backgroundColor: '#FFFBF2', borderWidth: 1, borderColor: '#F0DDB4', gap: 8 },
  missHead: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  fillRow: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  fillInput: { flex: 1, minHeight: 42, borderRadius: radius.md, borderWidth: 1, borderColor: '#D9A441', backgroundColor: colors.surface, paddingHorizontal: 12, fontSize: 16, color: colors.textPrimary },
  bookingRow: { flexDirection: 'row', alignItems: 'center', gap: 8, minHeight: 44, paddingHorizontal: 12, borderRadius: radius.md, borderWidth: 1, borderColor: '#F0DDB4', backgroundColor: colors.surface },
});
