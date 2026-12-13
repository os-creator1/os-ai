import React, { useEffect, useMemo, useState } from 'react';
import { Alert, Pressable, ScrollView, StyleSheet, Switch, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { Appointment, Window } from '../api/calendar';
import { useAuth } from '../auth/AuthContext';
import { Banner, DatePickerSheet, Icon, NavBar, SkeletonList, Text, TimePickerSheet, clock12 } from '../components';
import { shortDay, weekdayShort } from '../format/zone';
import type { RootStack } from '../navigation/types';
import { colors, radius, space } from '../theme';
import { useBottomInset } from '../theme/insets';

const DAYS = ['Sundays', 'Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays'];
const DOW_LONG = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
const mins = (t: string) => { const [h, m] = t.split(':').map(Number); return h * 60 + m; };
const hhmm = (n: number) => `${String(Math.floor(n / 60)).padStart(2, '0')}:${String(n % 60).padStart(2, '0')}`;
const label = (t: string) => (t === '24:00' ? '12:00 AM' : clock12(t));
const summary = (w: Window[]) => (w.length === 0 ? 'Closed' : w.map((x) => `${label(x.start).replace(':00', '')} – ${label(x.end).replace(':00', '')}`).join(', '));
export { summary as hoursSummary };

type Edit = { index: number; side: 'start' | 'end' } | null;

/**
 * "Change hours for one day" (design). With a `date` it edits that one date (or, with "Every <weekday>", the usual weekly hours for that
 * weekday). With a `weekday` (from My availability) it edits the usual weekly hours directly. Booked appointments are never moved or
 * cancelled; the ones that end up outside the new hours are counted and the person is told they stay booked.
 */
export function DayHoursScreen({ navigation, route }: NativeStackScreenProps<RootStack, 'DayHours'>) {
  const bottom = useBottomInset();
  const { api, scope } = useAuth();
  // The day being edited can be changed from this screen: pick another date, or (for the usual weekly hours) another weekday.
  const [date, setDate] = useState<string | undefined>(route.params.date);
  const [weekdayPick, setWeekdayPick] = useState<number | undefined>(route.params.weekday);
  const [picking, setPicking] = useState(false);
  const dow = date ? new Date(`${date}T00:00:00Z`).getUTCDay() : (weekdayPick ?? 0);
  const [usual, setUsual] = useState<Window[] | null>(null);
  const [weekly, setWeekly] = useState<Record<number, Window[]>>({});
  const [windows, setWindows] = useState<Window[]>([]);
  const [open, setOpen] = useState(true);
  const [applies, setApplies] = useState<'day' | 'weekday'>(date ? 'day' : 'weekday');
  const [appts, setAppts] = useState<Appointment[]>([]);
  const [tz, setTz] = useState('UTC');
  const [edit, setEdit] = useState<Edit>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!scope) return;
    let live = true;
    setUsual(null); setError(null);
    (async () => {
      try {
        const av = await api.availability(scope);
        if (!live) return;
        const w: Record<number, Window[]> = {};
        av.weekly.forEach((d) => { w[d.day] = d.windows; });
        setWeekly(w); setUsual(w[dow] ?? []); setTz(av.timezone);
        let start = w[dow] ?? [];
        if (date) {
          const days = await api.availabilityDays(scope, date, date);
          if (days[0]?.changed || days[0]?.windows) start = days[0]?.windows ?? start;
          const r = await api.appointments(scope, date, date);
          if (live) setAppts(r.data.filter((a) => a.status === 'scheduled'));
        }
        if (!live) return;
        setWindows(start.length ? start : []); setOpen(start.length > 0);
      } catch (e) { if (live) setError(e instanceof Error ? e.message : 'Could not load your hours.'); }
    })();
    return () => { live = false; };
  }, [api, scope, date, dow]);

  const outside = useMemo(() => {
    if (!open && windows.length === 0 && usual === null) return [];
    const eff = open ? windows : [];
    return appts.filter((a) => {
      const f = new Intl.DateTimeFormat('en-GB', { timeZone: tz, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
      const s = mins(f.format(new Date(a.start_at))); const e0 = mins(f.format(new Date(a.end_at))); const e = e0 === 0 ? 1440 : e0;
      return !eff.some((w) => s >= mins(w.start) && e <= mins(w.end));
    });
  }, [appts, windows, open, tz, usual]);

  const setW = (i: number, side: 'start' | 'end', v: string) => setWindows((w) => w.map((x, k) => (k === i ? { ...x, [side]: v } : x)));
  const addHours = () => setWindows((w) => {
    const lastEnd = w.length ? mins(w[w.length - 1].end) : 9 * 60;
    const start = Math.min(lastEnd + 60, 22 * 60);
    return [...w, { start: hhmm(start), end: hhmm(Math.min(start + 120, 1440)) }];
  });
  const quick = (k: 'later' | 'early' | 'evening' | 'usual') => {
    if (k === 'usual') { setWindows(usual ?? []); setOpen((usual ?? []).length > 0); return; }
    setOpen(true);
    setWindows((w) => {
      const base = w.length ? w : (usual?.length ? usual : [{ start: '09:00', end: '17:00' }]);
      if (k === 'evening') return [...base, { start: '19:00', end: '21:00' }];
      if (k === 'later') return base.map((x, i) => (i === 0 ? { ...x, start: hhmm(Math.min(mins(x.start) + 60, mins(x.end) - 30)) } : x));
      return base.map((x, i) => (i === base.length - 1 ? { ...x, end: hhmm(Math.max(mins(x.end) - 60, mins(x.start) + 30)) } : x));
    });
  };

  const valid = !open || windows.every((w) => mins(w.end) > mins(w.start));
  const save = async () => {
    if (!scope || busy) return;
    const final = open ? [...windows].sort((a, b) => mins(a.start) - mins(b.start)) : [];
    for (let i = 1; i < final.length; i++) if (mins(final[i].start) < mins(final[i - 1].end)) { setError('Hours must not overlap.'); return; }
    setBusy(true); setError(null);
    try {
      if (date && applies === 'day') await api.setDayHours(scope, date, final);
      else {
        await api.setWeek(scope, Object.fromEntries(Object.entries({ ...weekly, [dow]: final }).map(([k, v]) => [k, v])));
        if (date) await api.resetDayHours(scope, date).catch(() => undefined);
      }
      navigation.goBack();
    } catch (e) { setError(e instanceof Error ? e.message : 'Could not save.'); }
    finally { setBusy(false); }
  };

  const title = date ? shortDay(date) : DAYS[dow];
  const pickerSheet = picking && date ? <DatePickerSheet title="Change day" value={date} onPick={(d) => { setDate(d); setPicking(false); }} onClose={() => setPicking(false)} /> : null;
  return (
    <View style={s.wrap} testID="day-hours-screen">
      <NavBar title={title} left="close" onLeft={() => navigation.goBack()} right={{ label: 'Save', onPress: () => void save(), disabled: busy || !valid || usual === null }} />
      {usual === null && !error ? <SkeletonList rows={3} /> : (
        <ScrollView contentContainerStyle={[s.content, { paddingBottom: space.xl + bottom }]}>
          {error ? <Banner tone="error" title="Not saved" message={error} /> : null}
          {date ? (
            <Pressable testID="change-day" accessibilityRole="button" accessibilityLabel="Change day" onPress={() => setPicking(true)} style={s.dayRow}>
              <Icon name="calendar" size={18} color={colors.brand} />
              <Text weight="800" style={{ flex: 1 }}>{shortDay(date)}</Text>
              <Text weight="800" color={colors.brand}>Change day</Text>
            </Pressable>
          ) : (
            <View style={s.chips}>{DAYS.map((d, i) => (
              <Pressable key={d} testID={`weekday-${i}`} accessibilityRole="tab" accessibilityLabel={d} accessibilityState={{ selected: dow === i }} onPress={() => setWeekdayPick(i)} style={[s.chip, dow === i && s.chipOn]}><Text weight={dow === i ? '800' : '600'}>{d.slice(0, 3)}</Text></Pressable>
            ))}</View>
          )}
          <View style={s.card}>
            <View style={{ flex: 1 }}>
              <Text weight="800" size={16}>{date ? 'Available this day' : `Available on ${DAYS[dow]}`}</Text>
              <Text size={13} color={colors.textSecondary}>{`Usually ${summary(usual ?? [])}`}</Text>
            </View>
            <Switch accessibilityLabel="Available this day" value={open} onValueChange={(v) => { setOpen(v); if (v && windows.length === 0) setWindows(usual?.length ? usual : [{ start: '09:00', end: '17:00' }]); }} trackColor={{ true: colors.brand }} />
          </View>

          {open ? (<>
            <Text size={12} weight="700" color={colors.textSecondary} style={s.cap}>HOURS</Text>
            {windows.map((w, i) => (
              <View key={i} style={s.winRow}>
                <Pressable accessibilityRole="button" accessibilityLabel={`Opens ${i + 1}`} onPress={() => setEdit({ index: i, side: 'start' })} style={s.time}><Text weight="800" size={17}>{label(w.start)}</Text></Pressable>
                <Text color={colors.textSecondary}>–</Text>
                <Pressable accessibilityRole="button" accessibilityLabel={`Closes ${i + 1}`} onPress={() => setEdit({ index: i, side: 'end' })} style={s.time}><Text weight="800" size={17}>{label(w.end)}</Text></Pressable>
                <Pressable accessibilityRole="button" accessibilityLabel={`Remove hours ${i + 1}`} onPress={() => { const n = windows.filter((_, k) => k !== i); setWindows(n); if (n.length === 0) setOpen(false); }} hitSlop={8}><Icon name="x" size={18} color={colors.textSecondary} /></Pressable>
              </View>
            ))}
            <Pressable accessibilityRole="button" accessibilityLabel="Add hours" onPress={addHours} style={s.add}><Icon name="plus" size={18} color={colors.brand} /><Text weight="800" color={colors.brand}>Add hours</Text></Pressable>
          </>) : null}

          <Text size={12} weight="700" color={colors.textSecondary} style={s.cap}>QUICK</Text>
          <View style={s.chips}>
            {([['later', 'Start 1 hr later'], ['early', 'Finish early'], ['evening', 'Add evening'], ['usual', 'Same as usual']] as const).map(([k, l]) => (
              <Pressable key={k} accessibilityRole="button" onPress={() => quick(k)} style={s.chip}><Text weight="600">{l}</Text></Pressable>
            ))}
          </View>

          {date ? (<>
            <Text size={12} weight="700" color={colors.textSecondary} style={s.cap}>APPLIES TO</Text>
            <View style={s.seg}>
              {([['day', `Just ${shortDay(date).replace(/^\w+, /, '')}`], ['weekday', `Every ${DOW_LONG[dow]}`]] as const).map(([k, l]) => (
                <Pressable key={k} accessibilityRole="tab" accessibilityState={{ selected: applies === k }} onPress={() => setApplies(k)} style={[s.segItem, applies === k && s.segOn]}><Text weight={applies === k ? '800' : '600'}>{l}</Text></Pressable>
              ))}
            </View>
          </>) : null}

          {outside.length > 0 ? (
            <View style={s.warn} testID="outside-warning">
              <Icon name="alert-circle" size={18} color={colors.warning} />
              <Text style={{ flex: 1 }} color={colors.warning}>
                <Text weight="800" color={colors.warning}>{outside.length === 1 ? `1 booking at ${clock12(new Intl.DateTimeFormat('en-GB', { timeZone: tz, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date(outside[0].start_at)))}` : `${outside.length} bookings`}</Text>
                {` ${outside.length === 1 ? 'is' : 'are'} outside these hours. ${outside.length === 1 ? 'It stays' : 'They stay'} booked. `}
                <Text weight="800" color={colors.warning} onPress={() => Alert.alert('Bookings outside these hours', outside.map((a) => `${a.title} · ${new Intl.DateTimeFormat('en-US', { timeZone: tz, hour: 'numeric', minute: '2-digit' }).format(new Date(a.start_at))}`).join('\n'))}>Review</Text>
              </Text>
            </View>
          ) : null}
        </ScrollView>
      )}
      {pickerSheet}
      {edit ? <TimePickerSheet title={edit.side === 'start' ? 'Opens at' : 'Closes at'} value={windows[edit.index][edit.side] === '24:00' ? '23:55' : windows[edit.index][edit.side]} onPick={(v) => setW(edit.index, edit.side, v)} onClose={() => setEdit(null)} /> : null}
    </View>
  );
}

const s = StyleSheet.create({
  dayRow: { flexDirection: 'row', alignItems: 'center', gap: 10, minHeight: 52, paddingHorizontal: 14, borderRadius: radius.lg, borderWidth: 1, borderColor: colors.borderStrong, backgroundColor: colors.surface },
  wrap: { flex: 1, backgroundColor: colors.surface },
  content: { padding: space.md, gap: space.sm, paddingBottom: space.xl * 2 },
  card: { flexDirection: 'row', alignItems: 'center', padding: space.md, borderRadius: radius.lg, borderWidth: 1, borderColor: colors.borderSoft },
  cap: { letterSpacing: 0.6, marginTop: space.sm },
  winRow: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  time: { flex: 1, minHeight: 54, alignItems: 'center', justifyContent: 'center', borderRadius: radius.field, borderWidth: 1, borderColor: colors.borderStrong },
  add: { flexDirection: 'row', alignItems: 'center', gap: 8, paddingVertical: 8 },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: space.sm },
  chip: { paddingHorizontal: 16, minHeight: 42, borderRadius: 21, borderWidth: 1, borderColor: colors.borderStrong, alignItems: 'center', justifyContent: 'center' },
  seg: { flexDirection: 'row', backgroundColor: colors.fill, borderRadius: radius.md, padding: 3 },
  segItem: { flex: 1, minHeight: 40, alignItems: 'center', justifyContent: 'center', borderRadius: radius.md - 2 },
  chipOn: { backgroundColor: colors.fill, borderColor: colors.brand },
  segOn: { backgroundColor: colors.surface },
  warn: { flexDirection: 'row', gap: 10, padding: space.md, borderRadius: radius.lg, backgroundColor: colors.warningSoft },
});
