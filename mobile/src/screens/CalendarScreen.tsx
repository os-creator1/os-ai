import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, View } from 'react-native';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import type { Appointment } from '../api/calendar';
import { useAuth } from '../auth/AuthContext';
import { EmptyState, ErrorState, IconButton, LargeTitle, Pill, SegmentedControl, SkeletonList, Text } from '../components';
import { addDays, dayOfMonth, longDay, minutesIntoDay, monthName, timeInZone, todayInZone, weekdayShort, weekDays, ymdInZone } from '../format/zone';
import type { RootStack } from '../navigation/types';
import { colors, radius, space } from '../theme';
import { useTopInset } from './ui';

type Mode = 'agenda' | 'day' | 'past';
const FALLBACK_TZ = 'UTC';

/** Calendar tab (design "Agenda" and "Day"): real appointments across the Locations this person may reach, in the BUSINESS time zone. */
export function CalendarScreen() {
  const { api, scope } = useAuth();
  const nav = useNavigation<NativeStackNavigationProp<RootStack>>();
  const top = useTopInset();
  const [tz, setTz] = useState(FALLBACK_TZ);
  const [mode, setMode] = useState<Mode>('agenda');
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
      const base = mode === 'day' ? selected : todayInZone(zone);
      const r = mode === 'past'
        ? await api.appointments(scope, addDays(base, -30), base)
        : await api.appointments(scope, mode === 'day' ? weekDays(base)[0] : base, mode === 'day' ? weekDays(base)[6] : addDays(base, 30));
      if (mine === seq.current) setItems(r.data);
    } catch (e) {
      if (mine === seq.current) setError(e instanceof Error ? e.message : 'Could not load the calendar.');
    }
  }, [api, scope, mode, selected, tz]);

  useFocusEffect(useCallback(() => { void load(); return () => { seq.current++; }; }, [load]));
  useEffect(() => { zoned.current = false; setItems(null); }, [scope?.businessUid]);

  const open = (a: Appointment) => nav.navigate('AppointmentDetail', { uid: a.uid, locationUid: a.location_uid });
  const live = (items ?? []).filter((a) => a.status !== 'cancelled');
  // Past = already ended, newest first. Fetched for the last 30 days.
  const past = live.filter((a) => new Date(a.end_at).getTime() <= Date.now()).sort((x, y) => y.start_at.localeCompare(x.start_at));
  const today = todayInZone(tz);

  return (
    <View testID="calendar-screen" style={[s.wrap, { paddingTop: top + space.sm }]}>
      <View style={s.titleRow}>
        <LargeTitle>Calendar</LargeTitle>
        <IconButton icon="plus" accessibilityLabel="New appointment" filled color={colors.onBrand} onPress={() => nav.navigate('NewAppointment', { date: selected })} testID="new-appointment" />
      </View>
      <View style={s.seg}><SegmentedControl<Mode> options={[{ value: 'agenda', label: 'Agenda' }, { value: 'day', label: 'Day' }, { value: 'past', label: 'Past' }]} value={mode} onChange={setMode} testID="calendar-mode" /></View>

      {mode === 'day' ? <WeekStrip selected={selected} today={today} onSelect={setSelected} /> : null}

      {error && items === null ? <ErrorState message={error} onRetry={() => void load()} /> : items === null ? <SkeletonList rows={5} /> : (
        <ScrollView refreshControl={<RefreshControl refreshing={refreshing} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />} contentContainerStyle={s.content}>
          {mode === 'past' ? <Past items={past} tz={tz} onOpen={open} /> : mode === 'agenda' ? <Agenda items={live} tz={tz} today={today} onOpen={open} onNew={() => nav.navigate('NewAppointment', { date: today })} /> : <DayView items={live.filter((a) => ymdInZone(a.start_at, tz) === selected)} tz={tz} day={selected} onOpen={open} />}
        </ScrollView>
      )}
    </View>
  );
}

function WeekStrip({ selected, today, onSelect }: { selected: string; today: string; onSelect: (d: string) => void }) {
  const days = weekDays(selected);
  return (
    <View style={s.strip}>
      <View style={s.stripHead}>
        <IconButton icon="chevron-left" accessibilityLabel="Previous week" onPress={() => onSelect(addDays(selected, -7))} />
        <Text variant="headline">{monthName(selected)} {selected.slice(0, 4)}</Text>
        <IconButton icon="chevron-right" accessibilityLabel="Next week" onPress={() => onSelect(addDays(selected, 7))} />
      </View>
      <View style={s.days}>
        {days.map((d) => (
          <Pressable key={d} accessibilityRole="button" accessibilityState={{ selected: d === selected }} accessibilityLabel={longDay(d)} onPress={() => onSelect(d)} style={[s.day, d === selected && s.daySel]}>
            <Text size={11} weight="600" color={d === selected ? colors.onBrand : colors.textSecondary}>{weekdayShort(d)}</Text>
            <Text size={17} weight="700" color={d === selected ? colors.onBrand : d === today ? colors.brandPressed : colors.textPrimary}>{dayOfMonth(d)}</Text>
          </Pressable>
        ))}
      </View>
    </View>
  );
}

function Card({ a, tz, onOpen }: { a: Appointment; tz: string; onOpen: (a: Appointment) => void }) {
  return (
    <Pressable testID={`appt-${a.uid}`} accessibilityRole="button" accessibilityLabel={`${a.title}, ${timeInZone(a.start_at, tz)}`} onPress={() => onOpen(a)} style={s.card}>
      <View style={[s.bar, { backgroundColor: a.color ?? colors.brand }]} />
      <View style={{ flex: 1 }}>
        <Text weight="700" numberOfLines={1}>{a.title}</Text>
        <Text size={13.5} color={colors.textSecondary} numberOfLines={1}>{timeInZone(a.start_at, tz)} – {timeInZone(a.end_at, tz)}{a.contact?.name ? ` · ${a.contact.name}` : ''}</Text>
      </View>
      {a.status !== 'scheduled' ? <Pill label={a.status === 'no_show' ? 'No-show' : 'Completed'} tone={a.status === 'no_show' ? 'danger' : 'success'} /> : null}
      {a.status === 'scheduled' && new Date(a.end_at).getTime() <= Date.now() ? <Pill label="Set outcome" tone="warning" /> : null}
    </Pressable>
  );
}

function Past({ items, tz, onOpen }: { items: Appointment[]; tz: string; onOpen: (a: Appointment) => void }) {
  if (items.length === 0) return <EmptyState icon="calendar" title="No past meetings" message="Meetings from the last 30 days will show here." />;
  const groups = new Map<string, Appointment[]>();
  items.forEach((a) => { const k = ymdInZone(a.start_at, tz); groups.set(k, [...(groups.get(k) ?? []), a]); });
  return (
    <>
      {[...groups.entries()].map(([day, list]) => (
        <View key={day} style={s.group}>
          <Text size={12} weight="700" color={colors.textSecondary} style={s.groupTitle}>{longDay(day).toUpperCase()}</Text>
          {list.map((a) => <Card key={a.uid} a={a} tz={tz} onOpen={onOpen} />)}
        </View>
      ))}
    </>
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
  titleRow: { minHeight: 44, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: space.md },
  seg: { paddingHorizontal: space.md, paddingVertical: space.sm },
  content: { padding: space.md, paddingBottom: space.xl },
  strip: { paddingHorizontal: space.md },
  stripHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  days: { flexDirection: 'row', justifyContent: 'space-between', paddingBottom: space.sm },
  day: { width: 44, minHeight: 56, alignItems: 'center', justifyContent: 'center', borderRadius: radius.md, gap: 2 },
  daySel: { backgroundColor: colors.brand },
  group: { marginBottom: space.md, gap: space.sm },
  groupTitle: { letterSpacing: 0.6 },
  card: { flexDirection: 'row', alignItems: 'center', gap: space.sm, minHeight: 64, padding: space.md, backgroundColor: colors.surface, borderRadius: radius.lg, borderWidth: 1, borderColor: colors.borderSoft },
  bar: { width: 4, alignSelf: 'stretch', borderRadius: 2 },
  hourRow: { position: 'absolute', left: 0, right: 0, height: HOUR_H, flexDirection: 'row' },
  hourLabel: { width: 48, marginTop: -7 },
  hourLine: { flex: 1, borderTopWidth: 1, borderTopColor: colors.divider },
  block: { position: 'absolute', left: 52, right: 0, backgroundColor: colors.surface, borderRadius: radius.md, borderLeftWidth: 4, paddingHorizontal: space.sm, paddingVertical: 4, borderWidth: 1, borderColor: colors.borderSoft },
});
