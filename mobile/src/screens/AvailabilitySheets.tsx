import React, { useState } from 'react';
import { Pressable, StyleSheet, View } from 'react-native';
import { useAuth } from '../auth/AuthContext';
import { Button, Icon, MonthGrid, Sheet, TextField, Text, TimePickerSheet, ToggleRow, clock12 } from '../components';
import type { IconName } from '../components/Icon';
import { colors, radius } from '../theme';

type Props = { date: string; onClose: () => void; onDone: () => void };

/** Day FAB menu: what to add for this day. */
export function QuickAddSheet({ onNew, onBlock, onAway, onHours, onClose }: { onNew: () => void; onBlock: () => void; onAway: () => void; onHours: () => void; onClose: () => void }) {
  const rows: Array<{ k: string; icon: IconName; label: string; sub: string; on: () => void }> = [
    { k: 'quick-new', icon: 'calendar', label: 'New appointment', sub: 'Book someone in', on: onNew },
    { k: 'quick-block', icon: 'x', label: 'Block time', sub: 'Hold a slot so nobody can book it', on: onBlock },
    { k: 'quick-hours', icon: 'clock', label: 'Change hours for this day', sub: 'Open late, leave early', on: onHours },
    { k: 'quick-away', icon: 'moon', label: 'Away for a few days', sub: 'Holiday, sick days', on: onAway },
  ];
  return (
    <Sheet title="Add to calendar" onClose={onClose}>
      {rows.map((r) => (
        <Pressable key={r.k} testID={r.k} accessibilityRole="button" accessibilityLabel={r.label} onPress={r.on} style={s.row}>
          <View style={s.tile}><Icon name={r.icon} size={18} color={colors.textPrimary} /></View>
          <View style={{ flex: 1 }}><Text weight="800">{r.label}</Text><Text size={13.5} color={colors.textSecondary}>{r.sub}</Text></View>
          <Icon name="chevron-right" size={18} color={colors.textSecondary} />
        </Pressable>
      ))}
    </Sheet>
  );
}

const PRESETS: Array<[string, string, string]> = [['Lunch', '12:00', '13:00'], ['Morning', '09:00', '12:00'], ['Afternoon', '13:00', '17:00']];

/** Block time sheet (design): presets, custom start/end, note, repeat weekly. */
export function BlockTimeSheet({ date, onClose, onDone }: Props) {
  const { api, scope } = useAuth();
  const [start, setStart] = useState('12:00');
  const [end, setEnd] = useState('13:00');
  const [note, setNote] = useState('');
  const [weekly, setWeekly] = useState(false);
  const [pick, setPick] = useState<'start' | 'end' | null>(null);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const bad = end <= start;
  const save = async () => {
    if (!scope || bad) return;
    setBusy(true); setErr(null);
    try { await api.addTimeOff(scope, { kind: 'block', start_date: date, start_time: start, end_time: end, ...(note.trim() ? { note: note.trim() } : {}), ...(weekly ? { repeat_weeks: 12 } : {}) }); onDone(); }
    catch (e) { setErr(e instanceof Error ? e.message : 'Could not block that time.'); setBusy(false); }
  };
  return (
    <>
      <Sheet title="Block time" onClose={onClose}>
        <View style={s.chips}>{PRESETS.map(([l, a, b]) => (
          <Pressable key={l} accessibilityRole="button" accessibilityLabel={l} onPress={() => { setStart(a); setEnd(b); }} style={[s.chip, start === a && end === b && s.chipOn]}><Text size={14} weight="700">{l}</Text></Pressable>
        ))}</View>
        <View style={s.times}>
          <Pressable testID="block-start" accessibilityRole="button" accessibilityLabel={`From ${clock12(start)}`} onPress={() => setPick('start')} style={s.time}><Text size={12} color={colors.textSecondary}>From</Text><Text weight="800">{clock12(start)}</Text></Pressable>
          <Pressable testID="block-end" accessibilityRole="button" accessibilityLabel={`To ${clock12(end)}`} onPress={() => setPick('end')} style={s.time}><Text size={12} color={colors.textSecondary}>To</Text><Text weight="800">{clock12(end)}</Text></Pressable>
        </View>
        <TextField label="Note (only you see it)" value={note} onChangeText={setNote} placeholder="Lunch, school run…" />
        <ToggleRow title="Repeat every week" sub="For the next 12 weeks" value={weekly} onChange={setWeekly} />
        {bad ? <Text color={colors.danger} size={13.5}>The end time must be after the start.</Text> : null}
        {err ? <Text color={colors.danger} size={13.5}>{err}</Text> : null}
        <Button title="Block this time" onPress={() => void save()} disabled={bad} loading={busy} fullWidth testID="block-save" />
      </Sheet>
      {pick ? <TimePickerSheet title={pick === 'start' ? 'Start time' : 'End time'} value={pick === 'start' ? start : end} onPick={(t) => { if (pick === 'start') setStart(t); else setEnd(t); setPick(null); }} onClose={() => setPick(null)} /> : null}
    </>
  );
}

/** Away sheet (design): pick a range of days; bookings already in them are kept, not cancelled. */
export function AwaySheet({ date, onClose, onDone }: Props) {
  const { api, scope } = useAuth();
  const [from, setFrom] = useState<string | null>(date);
  const [to, setTo] = useState<string | null>(null);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<string | null>(null);
  const pickDay = (d: string) => { if (!from || to) { setFrom(d); setTo(null); } else if (d < from) { setFrom(d); } else setTo(d); };
  const save = async () => {
    if (!scope || !from) return;
    setBusy(true); setMsg(null);
    try {
      const r = await api.addTimeOff(scope, { kind: 'away', start_date: from, end_date: to ?? from, ...(note.trim() ? { note: note.trim() } : {}) });
      if (r.existing_bookings > 0) { setMsg(`Done. ${r.existing_bookings} existing booking${r.existing_bookings === 1 ? '' : 's'} in those days stay on your calendar. Move or cancel them yourself.`); setBusy(false); setTimeout(onDone, 0); return; }
      onDone();
    } catch (e) { setMsg(e instanceof Error ? e.message : 'Could not save.'); setBusy(false); }
  };
  return (
    <Sheet title="Away for a few days" onClose={onClose} scrollable>
      <MonthGrid start={from} end={to} onPick={pickDay} />
      <TextField label="Note (optional)" value={note} onChangeText={setNote} placeholder="Holiday" />
      <Text size={13} color={colors.textSecondary}>Nobody can book you on these days. Bookings you already have are not cancelled.</Text>
      {msg ? <Text size={13.5} color={colors.danger}>{msg}</Text> : null}
      <Button title="Mark me away" onPress={() => void save()} disabled={!from} loading={busy} fullWidth testID="away-save" />
    </Sheet>
  );
}

const s = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 12, minHeight: 56 },
  tile: { width: 40, height: 40, borderRadius: 12, backgroundColor: colors.fill, alignItems: 'center', justifyContent: 'center' },
  chips: { flexDirection: 'row', gap: 8, flexWrap: 'wrap' },
  chip: { paddingHorizontal: 14, minHeight: 40, borderRadius: 20, borderWidth: 1, borderColor: colors.borderStrong, justifyContent: 'center' },
  chipOn: { backgroundColor: colors.fill, borderColor: colors.brand },
  times: { flexDirection: 'row', gap: 10 },
  time: { flex: 1, borderWidth: 1, borderColor: colors.borderStrong, borderRadius: radius.md, padding: 12, gap: 2 },
});
