import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, View } from 'react-native';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import type { Appointment } from '../api/calendar';
import { AwaySheet, BlockTimeSheet, QuickAddSheet } from './AvailabilitySheets';
import { useAuth } from '../auth/AuthContext';
import { EmptyState, ErrorState, Icon, IconButton, LargeTitle, Pill, SegmentedControl, SkeletonList, Text } from '../components';
import { addDays, dayOfMonth, longDay, minutesIntoDay, monthName, timeInZone, todayInZone, weekdayShort, weekDays, ymdInZone } from '../format/zone';
import type { RootStack } from '../navigation/types';
import { colors, radius, space } from '../theme';
import { useTopInset } from './ui';

type Mode = 'agenda' | 'day';
const FALLBACK_TZ = 'UTC';

/** Calendar tab (design "Agenda" and "Day"): real appointments across the Locations this person may reach, in the BUSINESS time zone. */
export function CalendarScreen() {
  const { api, scope } = useAuth();
  const nav = useNavigation<NativeStackNavigationProp<RootStack>>();
  const top = useTopInset();
  const [tz, setTz] = useState(FALLBACK_TZ);
  const [mode, setMode] = useState<Mode>('agenda');
  const [sheet, setSheet] = useState<'quick' | 'block' | 'away' | null>(null);
  const [selected, setSelected] = useState(() => todayInZone(FALLBACK_TZ));
  const [items, setItems] = useState<Appointment[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const seq = useRef(0);
  const zoned = useRef(false);

  const load = useCallback(async () => {
    if (!scope) return;
    const mine = ++seq.current;
    setError(null);
    try {
      let zone = tz;
      if (!zoned.current) {
        const l = await api.calendarLocations(scope);
        zone = l.timezone || FALLBACK_TZ;
        zoned.current = true;
        if (mine === seq.current) { setTz(zone); setSelected(todayInZone(zone)); }
      }
      // The week strip is always visible (it needs the week's dots); the agenda also reaches 30 days on from the selected day.
      const week = weekDays(selected);
      const r = await api.appointments(scope, week[0], mode === 'day' ? week[6] : addDays(selected, 30));
      if (mine === seq.current) setItems(r.data);
    } catch (e) {
      if (mine === seq.current) setError(e instanceof Error ? e.message : 'Could not load the calendar.');
    }
  }, [api, scope, mode, selected, tz]);

  useFocusEffect(useCallback(() => { void load(); return () => { seq.current++; }; }, [load]));
  useEffect(() => { zoned.current = false; setItems(null); }, [scope?.businessUid]);

  const open = (a: Appointment) => nav.navigate('AppointmentDetail', { uid: a.uid, locationUid: a.location_uid });
  const live = (items ?? []).filter((a) => a.status !== 'cancelled');
  const today = todayInZone(tz);
  const dots = new Set(live.map((a) => ymdInZone(a.start_at, tz)));

  return (
    <View testID="calendar-screen" style={[s.wrap, { paddingTop: top + space.sm }]}>
      <View style={s.titleRow}>
        <Text size={28} weight="800" accessibilityRole="header">{monthName(selected)}</Text>
        <View style={s.headerActions}>
          <IconButton icon="clock" accessibilityLabel="My availability" testID="calendar-availability" onPress={() => nav.navigate('MyAvailability')} style={s.plusBtn} />
          <Pressable accessibilityRole="button" accessibilityLabel="Today" testID="calendar-today" onPress={() => setSelected(today)} style={s.todayBtn}><Text size={15} weight="700">Today</Text></Pressable>
          {mode === 'agenda' ? <IconButton icon="plus" accessibilityLabel="New appointment" testID="new-appointment" onPress={() => nav.navigate('NewAppointment', { date: selected })} style={s.plusBtn} /> : null}
        </View>
      </View>
      <WeekStrip selected={selected} today={today} onSelect={setSelected} dots={dots} />
      <View style={s.seg}><SegmentedControl<Mode> options={[{ value: 'agenda', label: 'Agenda' }, { value: 'day', label: 'Day' }]} value={mode} onChange={setMode} testID="calendar-mode" /></View>

      {error && items === null ? <ErrorState message={error} onRetry={() => void load()} /> : items === null ? <SkeletonList rows={5} /> : (
        <ScrollView refreshControl={<RefreshControl refreshing={refreshing} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />} contentContainerStyle={s.content}>
          {mode === 'agenda' ? <Agenda items={live.filter((a) => ymdInZone(a.start_at, tz) >= selected)} tz={tz} today={today} onOpen={open} onNew={() => nav.navigate('NewAppointment', { date: today })} /> : <DayView items={live.filter((a) => ymdInZone(a.start_at, tz) === selected)} tz={tz} day={selected} onOpen={open} />}
        </ScrollView>
      )}
      {mode === 'day' ? <IconButton icon="plus" accessibilityLabel="New appointment" testID="new-appointment-fab" filled color={colors.onBrand} size={26} onPress={() => setSheet('quick')} style={s.fab} /> : null}
      {sheet === 'quick' ? <QuickAddSheet onClose={() => setSheet(null)} onNew={() => { setSheet(null); nav.navigate('NewAppointment', { date: selected }); }} onBlock={() => setSheet('block')} onAway={() => setSheet('away')} onHours={() => { setSheet(null); nav.navigate('DayHours', { date: selected }); }} /> : null}
      {sheet === 'block' ? <BlockTimeSheet date={selected} onClose={() => setSheet(null)} onDone={() => { setSheet(null); void load(); }} /> : null}
      {sheet === 'away' ? <AwaySheet date={selected} onClose={() => setSheet(null)} onDone={() => { setSheet(null); void load(); }} /> : null}
    </View>
  );
}

function WeekStrip({ selected, today, onSelect, dots }: { selected: string; today: string; onSelect: (d: string) => void; dots: Set<string> }) {
  const days = weekDays(selected);
  return (
    <View style={s.days} testID="week-strip">
      {days.map((d) => (
        <Pressable key={d} accessibilityRole="button" accessibilityState={{ selected: d === selected }} accessibilityLabel={longDay(d)} onPress={() => onSelect(d)} style={[s.day, d === selected && s.daySel]}>
          <Text size={12} weight="600" color={d === selected ? colors.onBrand : colors.textSecondary}>{weekdayShort(d)}</Text>
          <Text size={20} weight="800" color={d === selected ? colors.onBrand : colors.textPrimary}>{dayOfMonth(d)}</Text>
          <View style={[s.dot, dots.has(d) ? { backgroundColor: d === selected ? colors.onBrand : colors.brand } : null]} />
        </Pressable>
      ))}
    </View>
  );
}

function Card({ a, tz, onOpen }: { a: Appointment; tz: string; onOpen: (a: Appointment) => void }) {
  const where = a.meeting?.label ?? a.location_name;
  const who = a.contact?.company || a.contact?.name;
  const title = who ? `${a.title} · ${who}` : a.title;
  return (
    <Pressable testID={`appt-${a.uid}`} accessibilityRole="button" accessibilityLabel={`${a.title}, ${timeInZone(a.start_at, tz)}`} onPress={() => onOpen(a)} style={s.card}>
      <View style={[s.bar, { backgroundColor: a.color ?? colors.brand }]} />
      <View style={{ flex: 1, gap: 3 }}>
        <Text size={13} weight="600" color={colors.textSecondary}>{timeInZone(a.start_at, tz)} – {timeInZone(a.end_at, tz)}</Text>
        <Text size={17} weight="800">{title}</Text>
        {where ? <View style={s.where}><Icon name="map-pin" size={13} color={colors.textSecondary} /><Text size={14} color={colors.textSecondary} numberOfLines={1}>{where}</Text></View> : null}
      </View>
      <Pill label={a.status === 'no_show' ? 'No-show' : a.status === 'completed' ? 'Completed' : 'Confirmed'} tone={a.status === 'no_show' ? 'danger' : 'success'} />
    </Pressable>
  );
}

function Agenda({ items, tz, today, onOpen, onNew }: { items: Appointment[]; tz: string; today: string; onOpen: (a: Appointment) => void; onNew: () => void }) {
  if (items.length === 0) return <EmptyState icon="calendar" title="Nothing scheduled" message="Appointments for the next 30 days will show here." action={{ label: 'New appointment', onPress: onNew }} />;
  const groups = new Map<string, Appointment[]>();
  items.forEach((a) => { const k = ymdInZone(a.start_at, tz); groups.set(k, [...(groups.get(k) ?? []), a]); });
  return (
    <>
      {[...groups.entries()].map(([day, list]) => (
        <View key={day} style={s.group}>
          <Text size={12} weight="700" color={colors.textSecondary} style={s.groupTitle}>{day === today ? `TODAY · ${longDay(day).toUpperCase()}` : longDay(day).toUpperCase()}</Text>
          {list.map((a) => <Card key={a.uid} a={a} tz={tz} onOpen={onOpen} />)}
        </View>
      ))}
    </>
  );
}

const HOUR_H = 56;
function DayView({ items, tz, day, onOpen }: { items: Appointment[]; tz: string; day: string; onOpen: (a: Appointment) => void }) {
  const hours = Array.from({ length: 15 }, (_, i) => i + 7); // 7 AM – 9 PM
  return (
    <View>
      <Text size={13} weight="600" color={colors.textSecondary} style={{ marginBottom: space.sm }}>{longDay(day)}</Text>
      {items.length === 0 ? <Text size={14} color={colors.textSecondary} style={{ marginBottom: space.sm }}>No appointments this day.</Text> : null}
      <View style={{ height: hours.length * HOUR_H }}>
        {hours.map((h, i) => (
          <View key={h} style={[s.hourRow, { top: i * HOUR_H }]}>
            <Text size={11} color={colors.textSecondary} style={s.hourLabel}>{h % 12 === 0 ? 12 : h % 12} {h < 12 ? 'AM' : 'PM'}</Text>
            <View style={s.hourLine} />
          </View>
        ))}
        {items.map((a) => {
          const start = Math.max(minutesIntoDay(a.start_at, tz) - 7 * 60, 0);
          const h = Math.max((a.duration_minutes / 60) * HOUR_H, 30);
          return (
            <Pressable key={a.uid} testID={`appt-${a.uid}`} accessibilityRole="button" accessibilityLabel={`${a.title}, ${timeInZone(a.start_at, tz)}`} onPress={() => onOpen(a)}
              style={[s.block, { top: (start / 60) * HOUR_H, height: h, borderLeftColor: a.color ?? colors.brand }]}>
              <Text size={13} weight="700" numberOfLines={1}>{a.title}</Text>
              <Text size={12} color={colors.textSecondary} numberOfLines={1}>{timeInZone(a.start_at, tz)}{a.contact?.name ? ` · ${a.contact.name}` : ''}</Text>
            </Pressable>
          );
        })}
      </View>
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  titleRow: { minHeight: 48, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: space.md },
  seg: { paddingHorizontal: space.md, paddingVertical: space.sm },
  content: { padding: space.md, paddingBottom: space.xl },
  headerActions: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  todayBtn: { height: 40, paddingHorizontal: 16, borderRadius: 20, borderWidth: 1, borderColor: colors.borderStrong, backgroundColor: colors.surface, alignItems: 'center', justifyContent: 'center' },
  plusBtn: { width: 40, height: 40, borderRadius: 20, borderWidth: 1, borderColor: colors.borderStrong, backgroundColor: colors.surface },
  days: { flexDirection: 'row', justifyContent: 'space-between', paddingHorizontal: space.md, paddingTop: space.sm, paddingBottom: space.sm },
  day: { width: 46, minHeight: 66, alignItems: 'center', justifyContent: 'center', borderRadius: 14, gap: 2 },
  dot: { width: 5, height: 5, borderRadius: 3, backgroundColor: 'transparent' },
  daySel: { backgroundColor: colors.brand },
  group: { marginBottom: space.md, gap: space.sm },
  groupTitle: { letterSpacing: 0.6 },
  card: { flexDirection: 'row', alignItems: 'center', gap: space.sm, minHeight: 64, padding: space.md, backgroundColor: colors.surface, borderRadius: radius.lg, borderWidth: 1, borderColor: colors.borderSoft },
  where: { flexDirection: 'row', alignItems: 'center', gap: 5 },
  fab: { position: 'absolute', right: 20, bottom: 24, width: 56, height: 56, borderRadius: 28, backgroundColor: colors.brand, alignItems: 'center', justifyContent: 'center', shadowColor: '#000', shadowOpacity: 0.2, shadowRadius: 8, shadowOffset: { width: 0, height: 3 }, elevation: 5 },
  bar: { width: 4, alignSelf: 'stretch', borderRadius: 2 },
  hourRow: { position: 'absolute', left: 0, right: 0, height: HOUR_H, flexDirection: 'row' },
  hourLabel: { width: 48, marginTop: -7 },
  hourLine: { flex: 1, borderTopWidth: 1, borderTopColor: colors.divider },
  block: { position: 'absolute', left: 52, right: 0, backgroundColor: colors.surface, borderRadius: radius.md, borderLeftWidth: 4, paddingHorizontal: space.sm, paddingVertical: 4, borderWidth: 1, borderColor: colors.borderSoft },
});
