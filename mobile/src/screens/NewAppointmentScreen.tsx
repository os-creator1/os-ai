import React, { useEffect, useRef, useState } from 'react';
import { KeyboardAvoidingView, Pressable, ScrollView, StyleSheet, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { CalendarLocation } from '../api/calendar';
import { ApiError } from '../api/client';
import type { ContactHit } from '../api/types';
import { useAuth } from '../auth/AuthContext';
import { Avatar, Banner, Button, Chip, DatePickerSheet, Icon, NavBar, SearchField, Sheet, Text, TextField, TimePickerSheet, clock12 } from '../components';
import { ZONE_CHOICES, clockIn, instantInZone, isOddHour, zoneForPhone, zoneLabel } from '../format/contactZone';
import { deviceZone, todayInZone, ymdInZone } from '../format/zone';
import { uuidv4 } from '../conversations/uuid';
import type { RootStack } from '../navigation/types';
import { colors, radius, space } from '../theme';
import { useBottomInset } from '../theme/insets';

/** The next :00 or :30 that has not passed yet. */
function nextHalfHour(now = Date.now()): Date { return new Date(Math.ceil((now + 60_000) / 1_800_000) * 1_800_000); }
/** A time already behind us moves to the next free half hour, so a date never opens on "already passed". */
const notPast = (d: Date): Date => (d.getTime() <= Date.now() ? nextHalfHour() : d);

const LENGTHS = [{ m: 15, label: '15 min' }, { m: 30, label: '30 min' }, { m: 60, label: '1 hr' }];

/** "HH:mm" of an instant on the wall clock of `zone`. */
const hhmmIn = (at: Date, zone: string) => new Intl.DateTimeFormat('en-GB', { timeZone: zone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(at);
const dayLabel = (at: Date, zone: string) => new Intl.DateTimeFormat('en-US', { timeZone: zone, weekday: 'short', month: 'short', day: 'numeric' }).format(at);
const firstName = (n: string | null | undefined) => (n ?? '').trim().split(/\s+/)[0] || 'They';

/**
 * New appointment / reschedule (design "New appointment · time zones"). The customer's time zone comes from their phone's area code and can
 * be changed; the time can be entered in either person's zone with both clocks shown; Review shows what the customer will be texted.
 * The booking itself still runs through the real calendar engine (staff, hours, conflicts), in the business zone.
 */
export function NewAppointmentScreen({ navigation, route }: NativeStackScreenProps<RootStack, 'NewAppointment'>) {
  const bottom = useBottomInset();
  const { api, scope, business } = useAuth();
  const p = route.params;
  const reschedule = p?.rescheduleUid ?? null;
  const [bizTz, setBizTz] = useState('UTC');
  const myZone = deviceZone(bizTz);
  const [locations, setLocations] = useState<CalendarLocation[]>([]);
  const [locationUid, setLocationUid] = useState<string | null>(p?.locationUid ?? null);
  const [contact, setContact] = useState<ContactHit | null>(null);
  const [search, setSearch] = useState('');
  const [hits, setHits] = useState<ContactHit[]>([]);
  const [theirZone, setTheirZone] = useState<string | null>(null);
  const [zoneNote, setZoneNote] = useState<string | null>(null);
  const [title, setTitle] = useState(p?.bookingTypeName && !reschedule ? '' : '');
  const [length, setLength] = useState(30);
  // The chosen moment is the source of truth; the form shows it in whichever zone "When" is set to.
  const [at, setAt] = useState<Date>(() => nextHalfHour());
  const [mode, setMode] = useState<'mine' | 'theirs'>('mine');
  const [picker, setPicker] = useState<null | 'date' | 'time' | 'zone' | 'review'>(null);
  const [adding, setAdding] = useState(false);
  const [newName, setNewName] = useState('');
  const [newPhone, setNewPhone] = useState('');
  const [addError, setAddError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ tone: 'warning' | 'error'; text: string } | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [zoneSearch, setZoneSearch] = useState('');
  const confirmKey = useRef(uuidv4());

  const pickContact = (c: ContactHit | null) => {
    setContact(c);
    const guess = c ? zoneForPhone(c.phone) : null;
    setTheirZone(guess?.zone ?? null);
    setZoneNote(guess ? `From the ${guess.areaCode} area code` : null);
    if (c && !guess) setPicker('zone');
  };
  useEffect(() => { if (p?.contact) pickContact(p.contact); // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [p?.contact?.uid]);

  useEffect(() => {
    if (!scope) return;
    api.calendarLocations(scope).then((r) => {
      setBizTz(r.timezone); setLocations(r.locations);
      setLocationUid((cur) => cur ?? r.locations.find((l) => l.primary)?.uid ?? r.locations[0]?.uid ?? null);
      if (p?.date) setAt(notPast(instantInZone(p.date, '10:00', deviceZone(r.timezone))));
    }).catch((e) => setLoadError(e instanceof Error ? e.message : 'Could not load locations.'));
  }, [api, scope, p?.date]);

  useEffect(() => {
    if (!scope || !locationUid || reschedule || search.trim().length < 2) { setHits([]); return; }
    const t = setTimeout(() => { api.bookableContacts(scope, locationUid, search.trim()).then(setHits).catch(() => setHits([])); }, 250);
    return () => clearTimeout(t);
  }, [api, scope, locationUid, search, reschedule]);

  const formZone = mode === 'theirs' && theirZone ? theirZone : myZone;
  const setDatePart = (d: string) => setAt(notPast(instantInZone(d, hhmmIn(at, formZone), formZone)));
  const setTimePart = (t: string) => setAt(instantInZone(ymdInZone(at, formZone), t, formZone));
  const name1 = firstName(contact?.name);
  const mine = { time: clock12(hhmmIn(at, myZone)), day: `${dayLabel(at, myZone)} · ${zoneLabel(myZone)}` };
  const theirs = theirZone ? { time: clock12(hhmmIn(at, theirZone)), day: `${dayLabel(at, theirZone)} · ${zoneLabel(theirZone)}`, parts: clockIn(theirZone, at, ymdInZone(at, myZone), myZone) } : null;
  const ready = !!scope && !!locationUid && (reschedule ? true : !!contact && !!title.trim());
  const past = at.getTime() <= Date.now();

  const warning = (() => {
    if (!theirs || !contact) return null;
    const diffDay = theirs.parts.dayShift !== 0;
    const odd = isOddHour(theirs.parts.hour);
    if (!diffDay && !odd) return null;
    const hr = clock12(hhmmIn(at, theirZone!));
    return `${diffDay ? `Different day for ${name1}${odd ? ', and ' : '.'}` : ''}${odd ? `${hr} is ${theirs.parts.hour < 8 ? 'early' : 'late'} for them.` : ''} Double-check before sending.`;
  })();

  const book = async () => {
    if (!scope || !locationUid || busy) return;
    setBusy(true); setNotice(null);
    const date = ymdInZone(at, bizTz);
    const time = hhmmIn(at, bizTz);
    try {
      const a = reschedule
        ? await api.rescheduleAppointment(scope, locationUid, reschedule, { date, time })
        : await api.bookAppointment(scope, locationUid, { contact_uid: contact!.uid, date, time, title: title.trim(), duration_minutes: length });
      let textFailed = false;
      if (!reschedule && contact && theirZone) {
        // "Confirm & send": the same text the review showed, through the normal messaging path (consent, STOP list, balance all apply).
        try {
          const senders = await api.senders(scope);
          if (senders[0]) await api.startConversation(scope, { contact_uid: contact.uid, from: senders[0].number, body: confirmationText() }, confirmKey.current);
          else textFailed = true;
        } catch { textFailed = true; }
      }
      navigation.replace('AppointmentDetail', { uid: a.uid, locationUid, ...(textFailed ? { textFailed: true } : {}) });
    } catch (e) {
      setPicker(null);
      if (e instanceof ApiError && e.code === 'slot_unavailable') setNotice({ tone: 'warning', text: 'That time is not free (busy, or outside working hours). Pick another time.' });
      else setNotice({ tone: 'error', text: e instanceof Error ? e.message : 'Could not save the appointment.' });
    } finally { setBusy(false); }
  };

  function confirmationText() {
    const z = theirZone!;
    const when = `${dayLabel(at, z)} at ${clock12(hhmmIn(at, z))} ${zoneLabel(z)}`;
    return `Hi ${name1}, you're booked for ${when}${business ? ` with ${business.name}` : ''}.`;
  }

  const addContact = async () => {
    if (!scope || !locationUid || busy) return;
    setBusy(true); setAddError(null);
    try {
      const c = await api.createBookableContact(scope, locationUid, { name: newName.trim(), phone: newPhone.trim() });
      pickContact(c); setAdding(false); setNewName(''); setNewPhone(''); setSearch('');
    } catch (e) { setAddError(e instanceof Error ? e.message : 'Could not add the contact.'); }
    finally { setBusy(false); }
  };

  const zones = ZONE_CHOICES.filter((z) => !zoneSearch.trim() || `${z.label} ${z.zone}`.toLowerCase().includes(zoneSearch.trim().toLowerCase()));

  return (
    <KeyboardAvoidingView style={s.wrap} behavior="padding" testID="new-appointment-screen">
      <NavBar title={reschedule ? 'Reschedule' : 'New appointment'} left="close" onLeft={() => navigation.goBack()} />
      <ScrollView contentContainerStyle={s.content} keyboardShouldPersistTaps="handled">
        {loadError ? <Banner tone="error" title="Could not load" message={loadError} /> : null}
        {notice ? <Banner tone={notice.tone} title={notice.tone === 'warning' ? 'Time not available' : 'Not saved'} message={notice.text} testID="appt-notice" /> : null}
        {locations.length > 1 && !reschedule ? (<><Label>Location</Label><View style={s.chips}>{locations.map((l) => <Chip key={l.uid} label={l.name} selected={l.uid === locationUid} onPress={() => setLocationUid(l.uid)} />)}</View></>) : null}

        {!reschedule ? (<>
          <Label>Customer</Label>
          {contact ? (
            <View style={s.customer} testID="customer-card">
              <Avatar name={contact.name ?? contact.phone} size={40} />
              <View style={{ flex: 1 }}><Text weight="800">{contact.name || contact.phone}</Text>{contact.name ? <Text size={13} color={colors.textSecondary}>{contact.phone}</Text> : null}</View>
              <Pressable accessibilityRole="button" accessibilityLabel="Clear customer" onPress={() => { pickContact(null); setSearch(''); }} hitSlop={8}><Icon name="x" size={18} color={colors.textSecondary} /></Pressable>
            </View>
          ) : adding ? (
            <View style={s.addBox} testID="new-contact-form">
              <TextField label="Name" value={newName} onChangeText={setNewName} autoCapitalize="words" accessibilityLabel="New contact name" />
              <TextField label="Phone (with country code)" value={newPhone} onChangeText={setNewPhone} keyboardType="phone-pad" placeholder="+1 415 555 2671" accessibilityLabel="New contact phone" />
              {addError ? <Text size={13} color={colors.danger} accessibilityRole="alert">{addError}</Text> : null}
              <Button title="Add customer" disabled={!newName.trim() || !newPhone.trim()} loading={busy} onPress={() => void addContact()} />
              <Button title="Cancel" variant="plain" onPress={() => { setAdding(false); setAddError(null); }} />
            </View>
          ) : (<>
            <SearchField placeholder="Search customers" value={search} onChangeText={setSearch} accessibilityLabel="Search contacts" />
            {hits.map((h) => (
              <Pressable key={h.uid} accessibilityRole="button" onPress={() => pickContact(h)} style={s.hit}>
                <Text weight="600">{h.name || h.phone}</Text>{h.name ? <Text size={13} color={colors.textSecondary}>{h.phone}</Text> : null}
              </Pressable>
            ))}
            <Button title="New contact for this meeting" variant="plain" onPress={() => { setAdding(true); if (/^[+\d][\d\s()+-]{5,}$/.test(search.trim())) setNewPhone(search.trim()); else if (search.trim()) setNewName(search.trim()); }} />
          </>)}

          {contact ? (
            <View style={s.zoneBanner} testID="their-zone">
              <Icon name="globe" size={18} color={colors.info} />
              <View style={{ flex: 1 }}>
                <Text weight="800">{theirZone ? `${name1} is in ${zoneLabel(theirZone)} Time` : `Pick ${name1}'s time zone`}</Text>
                {zoneNote ? <Text size={13} color={colors.textTertiary}>{zoneNote}</Text> : null}
              </View>
              <Pressable accessibilityRole="button" accessibilityLabel="Change their time zone" onPress={() => setPicker('zone')} hitSlop={8}><Text weight="800" color={colors.info}>Change</Text></Pressable>
            </View>
          ) : null}

          <Label>Title</Label>
          <TextField value={title} onChangeText={setTitle} placeholder="e.g. Booth setup call" accessibilityLabel="Title" />
        </>) : null}

        <View style={s.whenHead}>
          <Label>When</Label>
          {!reschedule && theirZone ? (
            <View style={s.seg} accessibilityRole="tablist">
              {(['mine', 'theirs'] as const).map((m) => (
                <Pressable key={m} accessibilityRole="tab" accessibilityState={{ selected: mode === m }} onPress={() => setMode(m)} style={[s.segItem, mode === m && s.segOn]}>
                  <Text size={13} weight={mode === m ? '800' : '600'}>{m === 'mine' ? 'My time' : `${name1}'s time`}</Text>
                </Pressable>
              ))}
            </View>
          ) : null}
        </View>
        <View style={s.whenRow}>
          <Pressable accessibilityRole="button" accessibilityLabel="Date" onPress={() => setPicker('date')} style={s.field}><Icon name="calendar" size={17} color={colors.textSecondary} /><Text weight="500">{dayLabel(at, formZone)}</Text></Pressable>
          <Pressable accessibilityRole="button" accessibilityLabel="Time" onPress={() => setPicker('time')} style={s.field}><Icon name="clock" size={17} color={colors.textSecondary} /><Text weight="500">{clock12(hhmmIn(at, formZone))}</Text></Pressable>
        </View>

        {theirs ? (
          <View style={s.clocks} testID="their-time">
            <View style={[s.clock, mode === 'mine' && s.clockOn]}>
              <Text size={11} weight="800" color={colors.textTertiary} style={s.cap}>YOUR TIME</Text>
              <Text size={26} weight="800">{mine.time}</Text><Text size={12.5} color={colors.textSecondary}>{mine.day}</Text>
            </View>
            <View style={[s.clock, mode === 'theirs' && s.clockOn, { borderLeftWidth: 1, borderLeftColor: colors.borderSoft }]}>
              <Text size={11} weight="800" color={colors.textTertiary} style={s.cap}>{`${name1.toUpperCase()}'S TIME`}</Text>
              <Text size={26} weight="800">{theirs.time}</Text><Text size={12.5} color={colors.textSecondary}>{theirs.day}</Text>
            </View>
          </View>
        ) : null}

        {!reschedule ? (<>
          <Label>Length</Label>
          <View style={s.chips}>{LENGTHS.map((l) => <Chip key={l.m} label={l.label} selected={length === l.m} onPress={() => setLength(l.m)} />)}</View>
        </>) : null}
        {past ? <Text size={13} color={colors.danger}>That time has already passed. Choose a time in the future.</Text> : null}
      </ScrollView>
      <View style={[s.footer, { paddingBottom: space.md + bottom }]}>
        <Button title={reschedule ? 'Move appointment' : 'Review appointment'} disabled={!ready || past} loading={busy && !picker} onPress={() => (reschedule ? void book() : setPicker('review'))} />
      </View>

      {picker === 'date' ? <DatePickerSheet title="Pick a date" value={ymdInZone(at, formZone)} min={todayInZone(formZone)} onPick={setDatePart} onClose={() => setPicker(null)} /> : null}
      {picker === 'time' ? <TimePickerSheet title="Pick a time" value={hhmmIn(at, formZone)} onPick={setTimePart} onClose={() => setPicker(null)} /> : null}

      {picker === 'zone' ? (
        <Sheet title={`${name1}'s time zone`} onClose={() => setPicker(null)} scrollable>
          <SearchField placeholder="Search a city or time zone" value={zoneSearch} onChangeText={setZoneSearch} accessibilityLabel="Search time zones" />
          {zoneNote ? <Text size={13} color={colors.textSecondary} style={{ marginVertical: space.sm }}>{`${zoneNote}. People keep their number when they move, so check if unsure.`}</Text> : null}
          <ScrollView style={{ maxHeight: 360 }}>
            {zones.map((z) => (
              <Pressable key={z.zone} accessibilityRole="button" accessibilityState={{ selected: z.zone === theirZone }} onPress={() => { setTheirZone(z.zone); setZoneNote(null); setPicker(null); }} style={s.zoneRow}>
                <View style={{ flex: 1 }}><Text weight="700">{z.label}</Text><Text size={12.5} color={colors.textSecondary}>{z.zone.replace(/_/g, ' ')}</Text></View>
                <Text color={colors.textSecondary}>{clock12(hhmmIn(at, z.zone))}</Text>
                {z.zone === theirZone ? <Icon name="check" size={18} color={colors.brand} /> : null}
              </Pressable>
            ))}
          </ScrollView>
        </Sheet>
      ) : null}

      {picker === 'review' && contact && theirs ? (
        <Sheet title="Confirm appointment" onClose={() => setPicker(null)}>
          <View style={s.reviewHead}><Avatar name={contact.name ?? contact.phone} size={36} /><View><Text weight="800">{`${title.trim()} · ${LENGTHS.find((l) => l.m === length)?.label}`}</Text><Text size={13} color={colors.textSecondary}>{`${contact.name ?? ''} ${contact.name ? '· ' : ''}${contact.phone}`}</Text></View></View>
          <View style={s.clocks}>
            <View style={[s.clock, s.clockOn]}><Text size={11} weight="800" color={colors.textTertiary} style={s.cap}>YOUR TIME</Text><Text size={24} weight="800">{mine.time}</Text><Text size={12.5} color={colors.textSecondary}>{mine.day}</Text></View>
            <View style={[s.clock, { borderLeftWidth: 1, borderLeftColor: colors.borderSoft }]}><Text size={11} weight="800" color={colors.textTertiary} style={s.cap}>{`${name1.toUpperCase()}'S TIME`}</Text><Text size={24} weight="800">{theirs.time}</Text><Text size={12.5} color={colors.textSecondary}>{theirs.day}</Text></View>
          </View>
          {warning ? <Banner tone="warning" title="Check the time" message={warning} testID="different-day-warning" /> : null}
          <Label>{`${name1.toUpperCase()} WILL GET`}</Label>
          <View style={s.preview}><Text>{`"${confirmationText()}"`}</Text></View>
          <Text size={13} weight="600" color={colors.success}>✓ The text uses their time zone</Text>
          <View style={s.reviewBtns}>
            <View style={{ flex: 1 }}><Button title="Edit" variant="secondary" onPress={() => setPicker(null)} /></View>
            <View style={{ flex: 1.6 }}><Button title="Confirm & send" loading={busy} onPress={() => void book()} /></View>
          </View>
        </Sheet>
      ) : null}
    </KeyboardAvoidingView>
  );
}

const Label = ({ children }: { children: string }) => <Text size={13.5} weight="700" color={colors.textInk} style={{ marginTop: space.sm }}>{children}</Text>;

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.surface },
  content: { padding: space.md, gap: space.sm, paddingBottom: space.xl },
  footer: { padding: space.md, borderTopWidth: 1, borderTopColor: colors.borderSoft, backgroundColor: colors.surface },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: space.sm },
  customer: { flexDirection: 'row', alignItems: 'center', gap: space.sm, padding: space.md, borderRadius: radius.lg, borderWidth: 1, borderColor: colors.borderStrong, backgroundColor: colors.surface },
  addBox: { gap: space.sm, padding: space.md, borderRadius: radius.md, borderWidth: 1, borderColor: colors.borderSoft },
  hit: { minHeight: 52, justifyContent: 'center', paddingHorizontal: space.md, borderRadius: radius.md, backgroundColor: colors.background },
  zoneBanner: { flexDirection: 'row', alignItems: 'center', gap: space.sm, padding: space.md, borderRadius: radius.lg, backgroundColor: colors.infoSoft },
  whenHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  seg: { flexDirection: 'row', backgroundColor: colors.fill, borderRadius: radius.md, padding: 2 },
  segItem: { paddingHorizontal: 12, paddingVertical: 6, borderRadius: radius.md - 2 },
  segOn: { backgroundColor: colors.surface },
  whenRow: { flexDirection: 'row', gap: space.sm },
  field: { flex: 1, minHeight: 50, flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 14, borderRadius: radius.field, borderWidth: 1, borderColor: colors.borderStrong, backgroundColor: colors.surface },
  clocks: { flexDirection: 'row', borderRadius: radius.lg, borderWidth: 1, borderColor: colors.borderSoft, overflow: 'hidden', backgroundColor: colors.surface },
  clock: { flex: 1, padding: space.md, gap: 2 },
  clockOn: { backgroundColor: colors.brandSoft },
  cap: { letterSpacing: 0.6 },
  zoneRow: { flexDirection: 'row', alignItems: 'center', gap: space.sm, minHeight: 56, borderBottomWidth: 1, borderBottomColor: colors.divider },
  reviewHead: { flexDirection: 'row', alignItems: 'center', gap: space.sm, marginBottom: space.sm },
  preview: { padding: space.md, borderRadius: radius.md, backgroundColor: colors.background },
  reviewBtns: { flexDirection: 'row', gap: space.sm, marginTop: space.sm },
});
