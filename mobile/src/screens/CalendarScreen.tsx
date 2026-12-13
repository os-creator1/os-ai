import React, { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Animated, Dimensions, type LayoutChangeEvent, PanResponder, Pressable, RefreshControl, ScrollView, StyleSheet, View } from 'react-native';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import type { Appointment } from '../api/calendar';
import { AwaySheet, BlockTimeSheet, QuickAddSheet } from './AvailabilitySheets';
import { useAuth } from '../auth/AuthContext';
import { EmptyState, ErrorState, Icon, IconButton, LargeTitle, Pill, SegmentedControl, SkeletonList, Text } from '../components';
import { addDays, dayOfMonth, deviceZone, longDay, minutesIntoDay, monthName, timeInZone, todayInZone, weekdayShort, weekDays, ymdInZone } from '../format/zone';
import type { RootStack } from '../navigation/types';
import { colors, radius, space } from '../theme';
import { useTopInset } from './ui';

type Mode = 'agenda' | 'day';
const FALLBACK_TZ = 'UTC';

/** Calendar tab (design "Agenda" and "Day"): real appointments across the Locations this person may reach, in the PHONE's own time zone. */
const weekStartOf = (ymd: string) => weekDays(ymd)[0];
export function CalendarScreen() {
  const { api, scope } = useAuth();
  const nav = useNavigation<NativeStackNavigationProp<RootStack>>();
  const top = useTopInset();
  const tz = deviceZone(FALLBACK_TZ);
  const [mode, setMode] = useState<Mode>('agenda');
  const [sheet, setSheet] = useState<'quick' | 'block' | 'away' | null>(null);
  const [selected, setSelected] = useState(() => todayInZone(deviceZone(FALLBACK_TZ)));
  // The week the strip is showing. Swiping moves this; tapping a day moves `selected`.
  const [weekStart, setWeekStart] = useState(() => weekStartOf(todayInZone(deviceZone(FALLBACK_TZ))));
  const [dotDays, setDotDays] = useState<Set<string>>(() => new Set());
  const [dotsKey, setDotsKey] = useState(0);
  const loadedWeeks = useRef(new Set<string>());
  const [items, setItems] = useState<Appointment[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const seq = useRef(0);

  const load = useCallback(async () => {
    if (!scope) return;
    const mine = ++seq.current;
    setError(null);
    try {
      // The week strip is always visible (it needs the week's dots); the agenda also reaches 30 days on from the selected day.
      const week = weekDays(selected);
      // The server reads from/to as BUSINESS-local dates but this screen groups by the phone's day, so ask one day wider each way and filter locally.
      const r = await api.appointments(scope, addDays(week[0], -1), addDays(mode === 'day' ? week[6] : addDays(selected, 30), 1));
      if (mine === seq.current) setItems(r.data);
    } catch (e) {
      if (mine === seq.current) setError(e instanceof Error ? e.message : 'Could not load the calendar.');
    }
  }, [api, scope, mode, selected]);

  useFocusEffect(useCallback(() => { void load(); return () => { seq.current++; }; }, [load]));
  // Coming back to the tab (e.g. after cancelling or moving a booking) drops the cached dots so they are read afresh.
  useFocusEffect(useCallback(() => { resetDots(); }, [])); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { setItems(null); resetDots(); }, [scope?.businessUid]); // eslint-disable-line react-hooks/exhaustive-deps

  function resetDots() { loadedWeeks.current = new Set(); setDotDays(new Set()); setDotsKey((k) => k + 1); }

  // Appointment dots for the week on screen and the weeks either side, fetched only when first needed.
  useEffect(() => {
    if (!scope) return;
    const wanted = [addDays(weekStart, -7), weekStart, addDays(weekStart, 7)].filter((w) => !loadedWeeks.current.has(w));
    if (wanted.length === 0) return;
    const marked = loadedWeeks.current;
    const from = wanted[0];
    const to = addDays(wanted[wanted.length - 1], 6);
    wanted.forEach((w) => marked.add(w));
    api.appointments(scope, addDays(from, -1), addDays(to, 1)).then((r) => {
      if (marked !== loadedWeeks.current) return; // the business changed or the list was refreshed meanwhile
      setDotDays((prev) => { const n = new Set(prev); r.data.filter((a) => a.status !== 'cancelled').forEach((a) => n.add(ymdInZone(a.start_at, tz))); return n; });
    }).catch(() => { wanted.forEach((w) => marked.delete(w)); });
  }, [api, scope, weekStart, tz, dotsKey]);

  const open = (a: Appointment) => nav.navigate('AppointmentDetail', { uid: a.uid, locationUid: a.location_uid });
  const live = (items ?? []).filter((a) => a.status !== 'cancelled');
  const today = todayInZone(tz);
  const dots = new Set([...dotDays, ...live.map((a) => ymdInZone(a.start_at, tz))]);
  const browsing = weekDays(weekStart).includes(selected) ? selected : addDays(weekStart, 3);
  const heading = monthName(browsing) + (browsing.slice(0, 4) === today.slice(0, 4) ? '' : ` ${browsing.slice(0, 4)}`);
  const goToday = () => { setSelected(today); setWeekStart(weekStartOf(today)); };

  return (
    <View testID="calendar-screen" style={[s.wrap, { paddingTop: top + space.sm }]}>
      <View style={s.titleRow}>
        <Text size={28} weight="800" accessibilityRole="header">{heading}</Text>
        <View style={s.headerActions}>
          <IconButton icon="clock" accessibilityLabel="My availability" testID="calendar-availability" onPress={() => nav.navigate('MyAvailability')} style={s.plusBtn} />
          <Pressable accessibilityRole="button" accessibilityLabel="Today" testID="calendar-today" onPress={goToday} style={s.todayBtn}><Text size={15} weight="700">Today</Text></Pressable>
          {mode === 'agenda' ? <IconButton icon="plus" accessibilityLabel="New appointment" testID="new-appointment" onPress={() => nav.navigate('NewAppointment', { date: selected })} style={s.plusBtn} /> : null}
        </View>
      </View>
      <WeekStrip weekStart={weekStart} selected={selected} today={today} onSelect={setSelected} onWeek={setWeekStart} dots={dots} />
      <View style={s.seg}><SegmentedControl<Mode> options={[{ value: 'agenda', label: 'Agenda' }, { value: 'day', label: 'Day' }]} value={mode} onChange={setMode} testID="calendar-mode" /></View>

      {error && items === null ? <ErrorState message={error} onRetry={() => void load()} /> : items === null ? <SkeletonList rows={5} /> : (
        <ScrollView refreshControl={<RefreshControl refreshing={refreshing} onRefresh={async () => { setRefreshing(true); resetDots(); await load(); setRefreshing(false); }} />} contentContainerStyle={s.content}>
          {mode === 'agenda' ? <Agenda items={live.filter((a) => ymdInZone(a.start_at, tz) >= selected)} tz={tz} today={today} onOpen={open} onNew={() => nav.navigate('NewAppointment', { date: today })} /> : <DayView items={live.filter((a) => ymdInZone(a.start_at, tz) === selected)} tz={tz} day={selected} onOpen={open} />}
        </ScrollView>
      )}
      {mode === 'day' ? <IconButton icon="plus" accessibilityLabel="New appointment" testID="new-appointment-fab" filled color={colors.onBrand} size={26} onPress={() => setSheet('quick')} style={s.fab} /> : null}
      {sheet === 'quick' ? <QuickAddSheet onClose={() => setSheet(null)} onNew={() => { setSheet(null); nav.navigate('NewAppointment', { date: selected }); }} onBlock={() => setSheet('block')} onAway={() => setSheet('away')} onHours={() => { setSheet(null); nav.navigate('DayHours', { date: selected }); }} /> : null}
      {sheet === 'block' ? <BlockTimeSheet date={selected} onClose={() => setSheet(null)} onDone={() => { setSheet(null); resetDots(); void load(); }} /> : null}
      {sheet === 'away' ? <AwaySheet date={selected} onClose={() => setSheet(null)} onDone={() => { setSheet(null); resetDots(); void load(); }} /> : null}
    </View>
  );
}

function WeekStrip({ weekStart, selected, onSelect, onWeek, dots }: { weekStart: string; selected: string; today: string; onSelect: (d: string) => void; onWeek: (monday: string) => void; dots: Set<string> }) {
  const [width, setWidth] = useState(() => Dimensions.get('window').width);
  const tx = useRef(new Animated.Value(0)).current;
  const busy = useRef(false);
  const live = useRef({ weekStart, width, onWeek });
  live.current = { weekStart, width, onWeek };
  // Previous, this and next week sit side by side. A swipe slides to the neighbour, the week changes, and the strip re-centres
  // on it, so there is always another week to swipe to, in either direction, across any month or year.
  const pages = [addDays(weekStart, -7), weekStart, addDays(weekStart, 7)];
  useLayoutEffect(() => { tx.setValue(0); busy.current = false; }, [weekStart, tx]);
  const go = (dir: 1 | -1) => live.current.onWeek(addDays(live.current.weekStart, dir * 7));
  const pan = useRef(PanResponder.create({
    onMoveShouldSetPanResponder: (_e, g) => !busy.current && Math.abs(g.dx) > 10 && Math.abs(g.dx) > Math.abs(g.dy) * 1.5,
    onPanResponderTerminationRequest: () => false,
    onPanResponderMove: (_e, g) => { if (!busy.current) tx.setValue(g.dx); },
    onPanResponderRelease: (_e, g) => {
      const w = live.current.width;
      const dir = g.dx < -w * 0.18 || g.vx < -0.45 ? 1 : g.dx > w * 0.18 || g.vx > 0.45 ? -1 : 0;
      if (dir === 0) { Animated.spring(tx, { toValue: 0, useNativeDriver: false }).start(); return; }
      busy.current = true;
      Animated.timing(tx, { toValue: -dir * w, duration: 160, useNativeDriver: false }).start(() => go(dir));
    },
    onPanResponderTerminate: () => { if (!busy.current) Animated.spring(tx, { toValue: 0, useNativeDriver: false }).start(); },
  })).current;
  const onLayout = (e: LayoutChangeEvent) => { const w = Math.round(e.nativeEvent.layout.width); if (w > 0 && w !== width) setWidth(w); };
  return (
    <View testID="week-strip" onLayout={onLayout} style={s.strip} {...pan.panHandlers} accessible={false}
      accessibilityActions={[{ name: 'increment', label: 'Next week' }, { name: 'decrement', label: 'Previous week' }]}
      onAccessibilityAction={(e) => { if (e.nativeEvent.actionName === 'increment') go(1); else if (e.nativeEvent.actionName === 'decrement') go(-1); }}>
      <Animated.View style={{ width: width * 3, marginLeft: -width, flexDirection: 'row', transform: [{ translateX: tx }] }}>
        {pages.map((start) => (
          <View key={start} testID={start === weekStart ? 'week-current' : undefined} style={[s.days, { width }]}>
            {weekDays(start).map((d) => (
              <Pressable key={d} accessibilityRole="button" accessibilityState={{ selected: d === selected }} accessibilityLabel={longDay(d)} onPress={() => onSelect(d)} style={[s.day, d === selected && s.daySel]}>
                <Text size={12} weight="600" color={d === selected ? colors.onBrand : colors.textSecondary}>{weekdayShort(d)}</Text>
                <Text size={20} weight="800" color={d === selected ? colors.onBrand : colors.textPrimary}>{dayOfMonth(d)}</Text>
                <View testID={dots.has(d) ? `dot-${d}` : undefined} style={[s.dot, dots.has(d) ? { backgroundColor: d === selected ? colors.onBrand : colors.brand } : null]} />
              </Pressable>
            ))}
          </View>
        ))}
      </Animated.View>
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
  strip: { flexGrow: 0, overflow: 'hidden' },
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
