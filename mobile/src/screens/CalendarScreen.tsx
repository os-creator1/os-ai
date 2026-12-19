import React, { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Animated, Dimensions, type LayoutChangeEvent, PanResponder, Pressable, RefreshControl, ScrollView, StyleSheet, View } from 'react-native';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import type { Appointment, Window } from '../api/calendar';
import { AwaySheet, BlockTimeSheet, QuickAddSheet } from './AvailabilitySheets';
import { useAuth } from '../auth/AuthContext';
import { useOptionalCalls } from '../calling/CallManager';
import { DatePickerSheet, ErrorState, Icon, SkeletonList, Text, clock12 } from '../components';
import { addDays, dayOfMonth, deviceZone, longDay, minutesIntoDay, monthName, timeInZone, todayInZone, weekdayShort, weekDays, ymdInZone } from '../format/zone';
import type { RootStack } from '../navigation/types';
import { colors, space } from '../theme';
import { useTopInset } from './ui';

type Mode = 'agenda' | 'day';
const FALLBACK_TZ = 'UTC';

/** "30 min", "1 hr", "1 hr 30 min". */
export function durationLabel(min: number): string {
  if (min < 60) return `${min} min`;
  const h = Math.floor(min / 60); const m = min % 60;
  return m === 0 ? `${h} hr` : `${h} hr ${m} min`;
}
const hhmmToMin = (t: string) => { const [h, m] = t.split(':').map(Number); return h * 60 + (m || 0); };
/** "10 AM – 6 PM" from a day's opening windows (first start to last end). */
export function hoursLabel(w: Window[]): string | null {
  if (w.length === 0) return null;
  const short = (t: string) => clock12(t).replace(':00', '');
  return `${short(w[0].start)} – ${short(w[w.length - 1].end)}`;
}
/** Soft tint of an appointment's own colour for its day-view block. */
const tint = (c: string | null) => (c && /^#[0-9a-f]{6}$/i.test(c) ? `${c}1F` : '#FBEDEA');

/** Calendar tab (design "Agenda" and "Day"): real appointments across the Locations this person may reach, in the PHONE's own time zone. */
const weekStartOf = (ymd: string) => weekDays(ymd)[0];
export function CalendarScreen() {
  const { api, scope } = useAuth();
  const nav = useNavigation<NativeStackNavigationProp<RootStack>>();
  const calls = useOptionalCalls();
  const top = useTopInset();
  const tz = deviceZone(FALLBACK_TZ);
  const [mode, setMode] = useState<Mode>('agenda');
  const [sheet, setSheet] = useState<'quick' | 'block' | 'away' | 'month' | null>(null);
  const [selected, setSelected] = useState(() => todayInZone(deviceZone(FALLBACK_TZ)));
  // The week the strip is showing. Swiping moves this; tapping a day moves `selected`.
  const [weekStart, setWeekStart] = useState(() => weekStartOf(todayInZone(deviceZone(FALLBACK_TZ))));
  // uid → the day it falls on, for every booking seen in the weeks around the strip; the dots under each day count these (up to three).
  const [dotAppts, setDotAppts] = useState<Map<string, string>>(() => new Map());
  const [dotsKey, setDotsKey] = useState(0);
  const loadedWeeks = useRef(new Set<string>());
  const [items, setItems] = useState<Appointment[] | null>(null);
  const [hours, setHours] = useState<Window[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const seq = useRef(0);

  const load = useCallback(async () => {
    if (!scope) return;
    const mine = ++seq.current;
    setError(null);
    try {
      // The week strip is always visible (it needs the week's dots); both views also reach 30 days on from the selected day ("Next up").
      const week = weekDays(selected);
      // The server reads from/to as BUSINESS-local dates but this screen groups by the phone's day, so ask one day wider each way and filter locally.
      const r = await api.appointments(scope, addDays(week[0], -1), addDays(selected > week[6] ? selected : addDays(selected, 30), 1));
      if (mine === seq.current) setItems(r.data);
    } catch (e) {
      if (mine === seq.current) setError(e instanceof Error ? e.message : 'Could not load the calendar.');
    }
  }, [api, scope, selected]);

  useFocusEffect(useCallback(() => { void load(); return () => { seq.current++; }; }, [load]));
  // Coming back to the tab (e.g. after cancelling or moving a booking) drops the cached dots so they are read afresh.
  useFocusEffect(useCallback(() => { resetDots(); }, [])); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { setItems(null); setHours(null); resetDots(); }, [scope?.businessUid]); // eslint-disable-line react-hooks/exhaustive-deps

  // The selected day's opening hours: "open 10 AM – 6 PM" and the shaded "outside your hours" on the day view. Silent if unavailable.
  useEffect(() => {
    if (!scope || typeof api.availabilityDays !== 'function') return;
    let live = true;
    setHours(null);
    Promise.resolve(api.availabilityDays(scope, selected, selected)).then((d) => { if (live && Array.isArray(d)) setHours(d[0]?.windows ?? []); }).catch(() => undefined);
    return () => { live = false; };
  }, [api, scope, selected, dotsKey]);

  function resetDots() { loadedWeeks.current = new Set(); setDotAppts(new Map()); setDotsKey((k) => k + 1); }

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
      setDotAppts((prev) => { const n = new Map(prev); r.data.filter((a) => a.status !== 'cancelled').forEach((a) => n.set(a.uid, ymdInZone(a.start_at, tz))); return n; });
    }).catch(() => { wanted.forEach((w) => marked.delete(w)); });
  }, [api, scope, weekStart, tz, dotsKey]);

  const open = (a: Appointment) => nav.navigate('AppointmentDetail', { uid: a.uid, locationUid: a.location_uid });
  const callContact = (a: Appointment) => { if (a.contact && calls) void calls.place({ contact_uid: a.contact.uid }, { name: a.contact.name, phone: a.contact.phone }); };
  const live = (items ?? []).filter((a) => a.status !== 'cancelled');
  const today = todayInZone(tz);
  const dots = new Map<string, number>();
  new Map([...dotAppts, ...live.map((a) => [a.uid, ymdInZone(a.start_at, tz)] as [string, string])]).forEach((day) => dots.set(day, (dots.get(day) ?? 0) + 1));
  const browsing = weekDays(weekStart).includes(selected) ? selected : addDays(weekStart, 3);
  const heading = monthName(browsing) + (browsing.slice(0, 4) === today.slice(0, 4) ? '' : ` ${browsing.slice(0, 4)}`);
  const goToday = () => { setSelected(today); setWeekStart(weekStartOf(today)); };
  const onDay = live.filter((a) => ymdInZone(a.start_at, tz) === selected);
  const next = live.filter((a) => ymdInZone(a.start_at, tz) > selected).sort((a, b) => a.start_at.localeCompare(b.start_at))[0] ?? null;
  const open_ = hours ? hoursLabel(hours) : null;
  const dayTitle = (selected === today ? 'Today, ' : '') + longDay(selected);

  return (
    <View testID="calendar-screen" style={[s.wrap, { paddingTop: top + space.sm }]}>
      <View style={s.titleRow}>
        <Pressable accessibilityRole="button" accessibilityLabel="Pick a date" testID="calendar-month" onPress={() => setSheet('month')} style={s.month}>
          <Text size={26} weight="800" accessibilityRole="header">{heading}</Text>
          <Icon name="chevron-down" size={20} color="#8A817C" />
        </Pressable>
        <Pressable accessibilityRole="button" accessibilityLabel="My availability" testID="calendar-availability" onPress={() => nav.navigate('MyAvailability')} style={s.pill}><Icon name="clock" size={16} /><Text size={14.5} weight="600">Hours</Text></Pressable>
        <Pressable accessibilityRole="button" accessibilityLabel="Today" testID="calendar-today" onPress={goToday} style={s.pill}><Text size={14.5} weight="600">Today</Text></Pressable>
      </View>
      <WeekStrip weekStart={weekStart} selected={selected} today={today} onSelect={setSelected} onWeek={setWeekStart} dots={dots} />
      <View style={s.dh}>
        <Text size={17} weight="700" style={{ flex: 1 }} numberOfLines={1}>
          {mode === 'agenda' ? 'Agenda' : dayTitle}
          {mode === 'day' && onDay.length > 0 ? <Text size={14} weight="500" color="#8A817C">{`  · ${onDay.length}`}</Text> : null}
        </Text>
        <View style={s.seg} testID="calendar-mode">
          {(['agenda', 'day'] as Mode[]).map((m) => (
            <Pressable key={m} accessibilityRole="button" accessibilityState={{ selected: mode === m }} onPress={() => setMode(m)} style={[s.segBtn, mode === m && s.segOn]}>
              <Text size={13} weight="600" color={mode === m ? colors.textPrimary : colors.textTertiary}>{m === 'agenda' ? 'Agenda' : 'Day'}</Text>
            </Pressable>
          ))}
        </View>
      </View>

      {error && items === null ? <ErrorState message={error} onRetry={() => void load()} /> : items === null ? <SkeletonList rows={5} /> : mode === 'day' && onDay.length === 0 ? (
        <ScrollView refreshControl={<RefreshControl refreshing={refreshing} onRefresh={async () => { setRefreshing(true); resetDots(); await load(); setRefreshing(false); }} />} contentContainerStyle={s.emptyDay}>
          <EmptyDay hours={open_} onNew={() => nav.navigate('NewAppointment', { date: selected })} onBlock={() => setSheet('block')} next={next} tz={tz} onOpenNext={open} />
        </ScrollView>
      ) : (
        <ScrollView refreshControl={<RefreshControl refreshing={refreshing} onRefresh={async () => { setRefreshing(true); resetDots(); await load(); setRefreshing(false); }} />} contentContainerStyle={s.content}>
          {mode === 'agenda'
            ? <Agenda items={live.filter((a) => ymdInZone(a.start_at, tz) >= selected)} tz={tz} today={today} selected={selected} hours={open_} onOpen={open} onCall={callContact} canCall={!!calls} />
            : <DayView items={onDay} tz={tz} hours={hours} onOpen={open} />}
        </ScrollView>
      )}
      <Pressable testID="new-appointment-fab" accessibilityRole="button" accessibilityLabel="New appointment" onPress={() => setSheet('quick')} style={s.fab}><Icon name="plus" size={26} color={colors.onBrand} /></Pressable>
      {sheet === 'month' ? <DatePickerSheet title="Go to a date" value={selected} onClose={() => setSheet(null)} onPick={(d) => { setSelected(d); setWeekStart(weekStartOf(d)); }} /> : null}
      {sheet === 'quick' ? <QuickAddSheet onClose={() => setSheet(null)} onNew={() => { setSheet(null); nav.navigate('NewAppointment', { date: selected }); }} onBlock={() => setSheet('block')} onAway={() => setSheet('away')} onHours={() => { setSheet(null); nav.navigate('DayHours', { date: selected }); }} /> : null}
      {sheet === 'block' ? <BlockTimeSheet date={selected} onClose={() => setSheet(null)} onDone={() => { setSheet(null); resetDots(); void load(); }} /> : null}
      {sheet === 'away' ? <AwaySheet date={selected} onClose={() => setSheet(null)} onDone={() => { setSheet(null); resetDots(); void load(); }} /> : null}
    </View>
  );
}

function WeekStrip({ weekStart, selected, onSelect, onWeek, dots }: { weekStart: string; selected: string; today: string; onSelect: (d: string) => void; onWeek: (monday: string) => void; dots: Map<string, number> }) {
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
  const todayYmd = todayInZone(deviceZone(FALLBACK_TZ));
  return (
    <View testID="week-strip" onLayout={onLayout} style={s.strip} {...pan.panHandlers} accessible={false}
      accessibilityActions={[{ name: 'increment', label: 'Next week' }, { name: 'decrement', label: 'Previous week' }]}
      onAccessibilityAction={(e) => { if (e.nativeEvent.actionName === 'increment') go(1); else if (e.nativeEvent.actionName === 'decrement') go(-1); }}>
      <Animated.View style={{ width: width * 3, marginLeft: -width, flexDirection: 'row', transform: [{ translateX: tx }] }}>
        {pages.map((start) => (
          <View key={start} testID={start === weekStart ? 'week-current' : undefined} style={[s.days, { width }]}>
            {weekDays(start).map((d) => {
              const on = d === selected;
              return (
                <Pressable key={d} accessibilityRole="button" accessibilityState={{ selected: on }} accessibilityLabel={longDay(d)} onPress={() => onSelect(d)} style={[s.day, on && s.daySel]}>
                  <Text size={12} weight="600" color={on ? 'rgba(255,255,255,0.7)' : '#8A817C'}>{weekdayShort(d)}</Text>
                  <Text size={19} weight="700" color={on ? '#FFFFFF' : d === todayYmd ? colors.brand : colors.textPrimary}>{dayOfMonth(d)}</Text>
                  <View testID={dots.has(d) ? `dot-${d}` : undefined} style={s.dots}>
                    {Array.from({ length: Math.min(dots.get(d) ?? 0, 3) }, (_, i) => <View key={i} style={[s.dot, { backgroundColor: on ? '#F6D27A' : colors.brand }]} />)}
                  </View>
                </Pressable>
              );
            })}
          </View>
        ))}
      </Animated.View>
    </View>
  );
}

const split = (iso: string, tz: string): [string, string] => { const [t, ap] = timeInZone(iso, tz).split(/\s+/); return [t, ap ?? '']; };

function AgendaItem({ a, tz, onOpen, onCall, canCall }: { a: Appointment; tz: string; onOpen: (a: Appointment) => void; onCall: (a: Appointment) => void; canCall: boolean }) {
  const [t, ap] = split(a.start_at, tz);
  const name = a.contact?.name || a.contact?.company || a.title;
  const sub = [name === a.title ? null : a.title, durationLabel(a.duration_minutes), a.status === 'no_show' ? 'No-show' : a.status === 'completed' ? 'Completed' : null].filter(Boolean).join(' · ');
  return (
    <View testID={`appt-${a.uid}`} style={s.agi}>
      <Pressable accessibilityRole="button" accessibilityLabel={`${a.title}, ${timeInZone(a.start_at, tz)}`} onPress={() => onOpen(a)} style={s.agiMain}>
        <View style={s.tm}><Text size={14} weight="700" style={s.tabular}>{t}</Text><Text size={12} weight="500" color="#8A817C">{ap}</Text></View>
        <View style={[s.bar, { backgroundColor: a.color ?? colors.brand }]} />
        <View style={{ flex: 1, gap: 2 }}>
          <Text size={15.5} weight="700" numberOfLines={1}>{name}</Text>
          <Text size={13.5} color={colors.textSecondary} numberOfLines={1}>{sub}</Text>
        </View>
      </Pressable>
      {a.contact && canCall ? <Pressable accessibilityRole="button" accessibilityLabel={`Call ${a.contact.name ?? a.contact.phone}`} onPress={() => onCall(a)} style={s.callBtn}><Icon name="phone" size={17} /></Pressable> : null}
    </View>
  );
}

function Agenda({ items, tz, today, selected, hours, onOpen, onCall, canCall }: { items: Appointment[]; tz: string; today: string; selected: string; hours: string | null; onOpen: (a: Appointment) => void; onCall: (a: Appointment) => void; canCall: boolean }) {
  const groups = new Map<string, Appointment[]>();
  items.forEach((a) => { const k = ymdInZone(a.start_at, tz); groups.set(k, [...(groups.get(k) ?? []), a]); });
  const label = (day: string) => (day === today ? `TODAY · ${longDay(day).slice(0, 3).toUpperCase()} ${Number(day.slice(8))}` : longDay(day).toUpperCase());
  return (
    <View style={{ gap: 16 }}>
      {!groups.has(selected) ? (
        <View style={s.group}>
          <Text size={13} weight="700" color={colors.textSecondary} style={s.groupTitle}>{label(selected)}</Text>
          <View style={s.nothing} testID="agenda-nothing"><Text size={14} color={colors.textSecondary}>Nothing booked{hours ? ` · open ${hours}` : ''}</Text></View>
        </View>
      ) : null}
      {[...groups.entries()].map(([day, list]) => (
        <View key={day} style={s.group}>
          <Text size={13} weight="700" color={colors.textSecondary} style={s.groupTitle}>{label(day)}</Text>
          {list.map((a) => <AgendaItem key={a.uid} a={a} tz={tz} onOpen={onOpen} onCall={onCall} canCall={canCall} />)}
        </View>
      ))}
    </View>
  );
}

function EmptyDay({ hours, onNew, onBlock, next, tz, onOpenNext }: { hours: string | null; onNew: () => void; onBlock: () => void; next: Appointment | null; tz: string; onOpenNext: (a: Appointment) => void }) {
  return (
    <>
      <View style={s.emptyCard} testID="day-empty">
        <View style={s.emptyTop}>
          <View style={s.checkTile}><Icon name="check" size={22} color={colors.success} /></View>
          <View style={{ gap: 2, flex: 1 }}>
            <Text size={17} weight="700">Nothing booked</Text>
            <Text size={14} color={colors.textSecondary}>{hours ? `You're open ${hours}` : 'No appointments this day'}</Text>
          </View>
        </View>
        <View style={{ flexDirection: 'row', gap: 8 }}>
          <Pressable accessibilityRole="button" accessibilityLabel="Add appointment" onPress={onNew} style={[s.cta, { backgroundColor: colors.brand }]}><Icon name="plus" size={17} color={colors.onBrand} /><Text size={15} weight="700" color={colors.onBrand}>Appointment</Text></Pressable>
          <Pressable accessibilityRole="button" accessibilityLabel="Block time" onPress={onBlock} style={[s.cta, { backgroundColor: colors.surface, borderWidth: 1, borderColor: colors.borderStrong }]}><Icon name="slash" size={16} /><Text size={15} weight="700">Block time</Text></Pressable>
        </View>
      </View>
      {next ? (
        <Pressable accessibilityRole="button" accessibilityLabel="Next appointment" testID="day-next" onPress={() => onOpenNext(next)} style={s.nextCard}>
          <View style={{ flex: 1, gap: 2 }}>
            <Text size={12.5} weight="700" color={colors.textSecondary} style={{ letterSpacing: 0.6 }}>NEXT UP</Text>
            <Text size={15} weight="700">{longDay(ymdInZone(next.start_at, tz)).replace(/^\w+/, (w) => w.slice(0, 3))} · {timeInZone(next.start_at, tz)}</Text>
            <Text size={13.5} color={colors.textInk} numberOfLines={1}>{next.contact?.name ? `${next.contact.name} · ${next.title}` : next.title}</Text>
          </View>
          <Icon name="chevron-right" size={20} color={colors.textSecondary} />
        </Pressable>
      ) : null}
    </>
  );
}

const HOUR_H = 64;
function DayView({ items, tz, hours, onOpen }: { items: Appointment[]; tz: string; hours: Window[] | null; onOpen: (a: Appointment) => void }) {
  // 7 AM – 9 PM, widened to take in any appointment (or opening window) outside that.
  const mins = items.map((a) => minutesIntoDay(a.start_at, tz));
  const ends = items.map((a, i) => mins[i] + a.duration_minutes);
  const winStart = (hours ?? []).map((w) => hhmmToMin(w.start));
  const winEnd = (hours ?? []).map((w) => hhmmToMin(w.end));
  const first = Math.max(0, Math.min(7, Math.floor(Math.min(...mins, ...winStart) / 60)));
  const last = Math.min(24, Math.max(21, Math.ceil(Math.max(...ends, ...winEnd) / 60)));
  const hrs = Array.from({ length: last - first + 1 }, (_, i) => first + i);
  const y = (m: number) => ((m - first * 60) / 60) * HOUR_H + 8;
  const total = (last - first) * HOUR_H + 16;
  // Closed stretches: before the first window, between windows, after the last (the whole day when there are none).
  const gaps: Array<[number, number]> = [];
  if (hours) {
    const w = hours.map((x) => [hhmmToMin(x.start), hhmmToMin(x.end)] as [number, number]).sort((a, b) => a[0] - b[0]);
    let cur = first * 60;
    w.forEach(([a, b]) => { if (a > cur) gaps.push([cur, a]); cur = Math.max(cur, b); });
    if (cur < last * 60) gaps.push([cur, last * 60]);
  }
  return (
    <View style={{ height: total }}>
      {hrs.map((h) => (
        <View key={h} style={[s.hr, { top: y(h * 60) }]}>
          <Text size={12} color="#8A817C" style={s.hrLabel}>{h % 12 === 0 ? 12 : h % 12} {h < 12 || h === 24 ? 'AM' : 'PM'}</Text>
          <View style={s.hrLine} />
        </View>
      ))}
      {gaps.map(([a, b], i) => (
        <View key={i} style={[s.off, { top: y(a), height: y(b) - y(a) }]}>
          {b - a >= 60 ? <Text size={12.5} weight="600" color="#8A817C" style={{ marginLeft: 8, marginTop: 10 }}>{hours && hours.length === 0 ? 'Closed' : 'Outside your hours'}</Text> : null}
        </View>
      ))}
      {items.map((a, i) => {
        const h = Math.max((a.duration_minutes / 60) * HOUR_H - 3, 29);
        const [t] = split(a.start_at, tz);
        const name = a.contact?.name ?? a.title;
        const color = a.color ?? colors.brand;
        const small = h < 44;
        return (
          <Pressable key={a.uid} testID={`appt-${a.uid}`} accessibilityRole="button" accessibilityLabel={`${a.title}, ${timeInZone(a.start_at, tz)}`} onPress={() => onOpen(a)}
            style={[s.evb, { top: y(mins[i]) + 1, height: h, backgroundColor: tint(a.color), borderLeftColor: color }]}>
            {small
              ? <Text size={13.5} weight="700" numberOfLines={1}>{name}<Text size={13.5} weight="500" style={{ opacity: 0.75 }}>{` · ${t} · ${a.title}`}</Text></Text>
              : <>
                <Text size={14.5} weight="700" numberOfLines={1}>{name}</Text>
                <Text size={12.5} numberOfLines={1}>{`${t} · ${a.title} · ${durationLabel(a.duration_minutes)}`}</Text>
              </>}
          </Pressable>
        );
      })}
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  titleRow: { minHeight: 48, flexDirection: 'row', alignItems: 'center', gap: 8, paddingHorizontal: space.md },
  month: { flex: 1, flexDirection: 'row', alignItems: 'center', gap: 6 },
  pill: { height: 40, paddingHorizontal: 14, borderRadius: 20, borderWidth: 1, borderColor: '#E6E0DA', backgroundColor: colors.surface, flexDirection: 'row', alignItems: 'center', gap: 7 },
  dh: { flexDirection: 'row', alignItems: 'center', gap: 8, paddingHorizontal: space.md, paddingTop: 16, paddingBottom: 6 },
  seg: { flexDirection: 'row', padding: 3, borderRadius: 10, backgroundColor: colors.fill },
  segBtn: { height: 30, paddingHorizontal: 12, borderRadius: 8, alignItems: 'center', justifyContent: 'center' },
  segOn: { backgroundColor: colors.surface, shadowColor: '#1F1A19', shadowOpacity: 0.12, shadowRadius: 3, shadowOffset: { width: 0, height: 1 }, elevation: 1 },
  content: { paddingHorizontal: space.md, paddingTop: 4, paddingBottom: 110 },
  emptyDay: { paddingBottom: 110 },
  strip: { flexGrow: 0, overflow: 'hidden' },
  days: { flexDirection: 'row', justifyContent: 'space-between', paddingHorizontal: 12, paddingTop: 14 },
  day: { flex: 1, marginHorizontal: 2, alignItems: 'center', borderRadius: 14, gap: 3, paddingTop: 8, paddingBottom: 7 },
  daySel: { backgroundColor: '#1F1A19' },
  dots: { flexDirection: 'row', gap: 3, height: 5 },
  dot: { width: 5, height: 5, borderRadius: 3 },
  group: { gap: 8 },
  groupTitle: { letterSpacing: 0.5, paddingHorizontal: 2 },
  nothing: { paddingVertical: 12, paddingHorizontal: 14, borderRadius: 14, borderWidth: 1, borderStyle: 'dashed', borderColor: '#D6CFC8' },
  agi: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: colors.surface, borderWidth: 1, borderColor: '#ECE6E0', borderRadius: 16, paddingVertical: 12, paddingHorizontal: 14 },
  agiMain: { flex: 1, flexDirection: 'row', alignItems: 'center', gap: 12 },
  tm: { width: 58 },
  tabular: { fontVariant: ['tabular-nums'] },
  bar: { width: 4, alignSelf: 'stretch', borderRadius: 2 },
  callBtn: { width: 38, height: 38, borderRadius: 19, borderWidth: 1, borderColor: '#E6E0DA', backgroundColor: colors.surface, alignItems: 'center', justifyContent: 'center' },
  emptyCard: { marginHorizontal: 16, marginTop: 10, backgroundColor: colors.surface, borderWidth: 1, borderColor: '#ECE6E0', borderRadius: 20, paddingVertical: 20, paddingHorizontal: 18, gap: 14 },
  emptyTop: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  checkTile: { width: 44, height: 44, borderRadius: 14, backgroundColor: colors.successSoft, alignItems: 'center', justifyContent: 'center' },
  cta: { flex: 1, height: 46, borderRadius: 13, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6 },
  nextCard: { marginHorizontal: 16, marginTop: 10, flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 14, paddingHorizontal: 16, borderRadius: 16, backgroundColor: colors.fill },
  fab: { position: 'absolute', right: 16, bottom: 20, width: 58, height: 58, borderRadius: 29, backgroundColor: colors.brand, alignItems: 'center', justifyContent: 'center', shadowColor: colors.brand, shadowOpacity: 0.35, shadowRadius: 12, shadowOffset: { width: 0, height: 8 }, elevation: 6 },
  hr: { position: 'absolute', left: 0, right: 0, flexDirection: 'row', alignItems: 'flex-start', gap: 10 },
  hrLabel: { width: 44, marginTop: -7 },
  hrLine: { flex: 1, height: 1, backgroundColor: '#E6E0DA' },
  off: { position: 'absolute', left: 54, right: 0, borderRadius: 10, backgroundColor: '#EEE9E4', opacity: 0.85 },
  evb: { position: 'absolute', left: 54, right: 0, borderRadius: 12, paddingVertical: 7, paddingHorizontal: 12, justifyContent: 'center', gap: 1, overflow: 'hidden', borderLeftWidth: 4 },
});
