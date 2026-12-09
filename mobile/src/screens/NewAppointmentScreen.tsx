import React, { useCallback, useEffect, useRef, useState } from 'react';
import { KeyboardAvoidingView, Pressable, ScrollView, StyleSheet, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { BookingType, CalendarLocation, SlotDay } from '../api/calendar';
import { ApiError } from '../api/client';
import type { ContactHit } from '../api/types';
import { useAuth } from '../auth/AuthContext';
import { Banner, Button, Chip, NavBar, SearchField, Text, TextField } from '../components';
import { ZONE_CHOICES, clockIn, instantInZone, isOddHour, offsetFromYou, zoneForPhone, zoneLabel } from '../format/contactZone';
import { addDays, longDay, todayInZone } from '../format/zone';
import type { RootStack } from '../navigation/types';
import { colors, radius, space } from '../theme';

/**
 * New appointment / reschedule (design "New appointment"). Service = a real booking type (it defines the length); times are the engine's real
 * slots in the business zone; staff is assigned automatically. If the slot is taken the server returns fresh availability and we offer it here.
 */
export function NewAppointmentScreen({ navigation, route }: NativeStackScreenProps<RootStack, 'NewAppointment'>) {
  const { api, scope } = useAuth();
  const p = route.params;
  const reschedule = p?.rescheduleUid ?? null;
  const [tz, setTz] = useState('UTC');
  const [locations, setLocations] = useState<CalendarLocation[]>([]);
  const [locationUid, setLocationUid] = useState<string | null>(p?.locationUid ?? null);
  const [types, setTypes] = useState<BookingType[]>([]);
  const [typeUid, setTypeUid] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [hits, setHits] = useState<ContactHit[]>([]);
  const [contact, setContact] = useState<ContactHit | null>(null);
  const [date, setDate] = useState(p?.date ?? todayInZone('UTC'));
  const [day, setDay] = useState<SlotDay | null>(null);
  const [time, setTime] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ tone: 'warning' | 'error'; text: string } | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const seq = useRef(0);
  // Their time zone: guessed from the phone's area code when a contact is picked, and always changeable.
  const [theirZone, setTheirZone] = useState<string | null>(null);
  const [zoneFromCode, setZoneFromCode] = useState<string | null>(null);
  const [changingZone, setChangingZone] = useState(false);
  // "New contact" for just this meeting.
  const [adding, setAdding] = useState(false);
  const [newName, setNewName] = useState('');
  const [newPhone, setNewPhone] = useState('');
  const [newEmail, setNewEmail] = useState('');
  const [addError, setAddError] = useState<string | null>(null);

  const pickContact = (c: ContactHit | null) => {
    setContact(c);
    const guess = c ? zoneForPhone(c.phone) : null;
    setTheirZone(guess?.zone ?? null);
    setZoneFromCode(guess?.areaCode ?? null);
    setChangingZone(c !== null && guess === null); // unknown area: ask straight away
  };

  // Follow-up from a past meeting: start with that contact already chosen.
  useEffect(() => { if (p?.contact) pickContact(p.contact); // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [p?.contact?.uid]);

  const addContact = async () => {
    if (!scope || !locationUid || busy) return;
    setBusy(true); setAddError(null);
    try {
      const c = await api.createBookableContact(scope, locationUid, { name: newName.trim(), phone: newPhone.trim(), ...(newEmail.trim() ? { email: newEmail.trim() } : {}) });
      pickContact(c);
      setAdding(false); setNewName(''); setNewPhone(''); setNewEmail(''); setSearch('');
    } catch (e) { setAddError(e instanceof Error ? e.message : 'Could not add the contact.'); }
    finally { setBusy(false); }
  };

  useEffect(() => {
    if (!scope) return;
    api.calendarLocations(scope).then((r) => {
      setTz(r.timezone); setLocations(r.locations);
      if (!p?.date) setDate(todayInZone(r.timezone));
      setLocationUid((cur) => cur ?? r.locations.find((l) => l.primary)?.uid ?? r.locations[0]?.uid ?? null);
    }).catch((e) => setLoadError(e instanceof Error ? e.message : 'Could not load locations.'));
  }, [api, scope, p?.date]);

  useEffect(() => {
    if (!scope || !locationUid) return;
    api.bookingTypes(scope, locationUid).then((t) => {
      setTypes(t);
      setTypeUid((cur) => cur ?? (p?.bookingTypeName ? t.find((x) => x.name === p.bookingTypeName)?.uid : undefined) ?? t[0]?.uid ?? null);
    }).catch((e) => setLoadError(e instanceof Error ? e.message : 'Could not load services.'));
  }, [api, scope, locationUid, p?.bookingTypeName]);

  const loadSlots = useCallback(async () => {
    if (!scope || !locationUid || !typeUid) return;
    const mine = ++seq.current;
    setDay(null); setTime(null);
    try { const d = await api.slots(scope, locationUid, typeUid, date); if (mine === seq.current) setDay(d); }
    catch (e) { if (mine === seq.current) setNotice({ tone: 'error', text: e instanceof Error ? e.message : 'Could not load times.' }); }
  }, [api, scope, locationUid, typeUid, date]);
  useEffect(() => { void loadSlots(); return () => { seq.current++; }; }, [loadSlots]);

  useEffect(() => {
    if (!scope || !locationUid || reschedule || search.trim().length < 2) { setHits([]); return; }
    const t = setTimeout(() => { api.bookableContacts(scope, locationUid, search.trim()).then(setHits).catch(() => setHits([])); }, 250);
    return () => clearTimeout(t);
  }, [api, scope, locationUid, search, reschedule]);

  const ready = !!scope && !!locationUid && !!time && (reschedule ? true : !!typeUid && !!contact);
  const save = async () => {
    if (!scope || !locationUid || !time || busy) return;
    setBusy(true); setNotice(null);
    try {
      const a = reschedule
        ? await api.rescheduleAppointment(scope, locationUid, reschedule, { date, time })
        : await api.bookAppointment(scope, locationUid, { booking_type_uid: typeUid!, contact_uid: contact!.uid, date, time });
      navigation.replace('AppointmentDetail', { uid: a.uid, locationUid });
    } catch (e) {
      if (e instanceof ApiError && e.code === 'slot_unavailable') {
        if (e.slots) setDay(e.slots); else void loadSlots();
        setTime(null);
        setNotice({ tone: 'warning', text: 'That time was just taken. Pick another of the times still free.' });
      } else setNotice({ tone: 'error', text: e instanceof Error ? e.message : 'Could not save the appointment.' });
    } finally { setBusy(false); }
  };

  const dates = Array.from({ length: 7 }, (_, i) => addDays(todayInZone(tz), i));
  return (
    <KeyboardAvoidingView style={s.wrap} behavior="padding" testID="new-appointment-screen">
      <NavBar title={reschedule ? 'Reschedule' : 'New appointment'} left="close" onLeft={() => navigation.goBack()} right={{ label: 'Save', onPress: () => void save(), disabled: !ready || busy }} />
      <ScrollView contentContainerStyle={s.content} keyboardShouldPersistTaps="handled">
        {loadError ? <Banner tone="error" title="Could not load" message={loadError} /> : null}
        {notice ? <Banner tone={notice.tone} title={notice.tone === 'warning' ? 'Time no longer free' : 'Not saved'} message={notice.text} testID="appt-notice" /> : null}

        {locations.length > 1 && !reschedule ? (<><Label>Location</Label><View style={s.chips}>{locations.map((l) => <Chip key={l.uid} label={l.name} selected={l.uid === locationUid} onPress={() => { setLocationUid(l.uid); setTypeUid(null); }} />)}</View></>) : null}

        {!reschedule ? (<>
          <Label>Service</Label>
          {types.length === 0 ? <Text size={14} color={colors.textSecondary}>No active services at this location yet. Add one in MotionGrove on the web.</Text>
            : <View style={s.chips}>{types.map((t) => <Chip key={t.uid} label={`${t.name} · ${t.duration_minutes} min`} selected={t.uid === typeUid} onPress={() => setTypeUid(t.uid)} />)}</View>}

          <Label>Contact</Label>
          {contact ? (
            <Pressable accessibilityRole="button" accessibilityLabel="Change contact" onPress={() => { pickContact(null); setSearch(''); }} style={s.picked}>
              <Text weight="600">{contact.name || contact.phone}</Text><Text size={13} color={colors.brandPressed}>Change</Text>
            </Pressable>
          ) : adding ? (
            <View style={s.addBox} testID="new-contact-form">
              <TextField label="Name" value={newName} onChangeText={setNewName} autoCapitalize="words" accessibilityLabel="New contact name" />
              <TextField label="Phone (with country code)" value={newPhone} onChangeText={setNewPhone} keyboardType="phone-pad" placeholder="+1 415 555 2671" accessibilityLabel="New contact phone" />
              <TextField label="Email (optional)" value={newEmail} onChangeText={setNewEmail} keyboardType="email-address" autoCapitalize="none" accessibilityLabel="New contact email" />
              {addError ? <Text size={13} color={colors.danger} accessibilityRole="alert">{addError}</Text> : null}
              <Button title="Add contact" disabled={!newName.trim() || !newPhone.trim()} loading={busy} onPress={() => void addContact()} />
              <Button title="Cancel" variant="plain" onPress={() => { setAdding(false); setAddError(null); }} />
            </View>
          ) : (<>
            <SearchField placeholder="Search contacts" value={search} onChangeText={setSearch} accessibilityLabel="Search contacts" />
            {hits.map((h) => (
              <Pressable key={h.uid} accessibilityRole="button" onPress={() => pickContact(h)} style={s.hit}>
                <Text weight="600">{h.name || h.phone}</Text>{h.name ? <Text size={13} color={colors.textSecondary}>{h.phone}</Text> : null}
              </Pressable>
            ))}
            <Button title="New contact for this meeting" variant="plain" onPress={() => { setAdding(true); if (/^[+\d][\d\s()+-]{5,}$/.test(search.trim())) setNewPhone(search.trim()); else if (search.trim()) setNewName(search.trim()); }} />
          </>)}

          {contact ? (
            <View style={s.zoneBox} testID="their-zone">
              {theirZone ? (<>
                <Text weight="600">{`Their time zone: ${zoneLabel(theirZone)}`}</Text>
                <Text size={13} color={colors.textSecondary}>
                  {`${zoneFromCode ? `Guessed from area code ${zoneFromCode}. ` : ''}It is ${clockIn(theirZone, new Date()).time} for them now, ${offsetFromYou(tz, theirZone)}.`}
                </Text>
              </>) : <Text weight="600">Pick their time zone</Text>}
              <Pressable accessibilityRole="button" accessibilityLabel="Change their time zone" onPress={() => setChangingZone((v) => !v)}>
                <Text size={13} color={colors.brandPressed}>{changingZone ? 'Done' : 'Change'}</Text>
              </Pressable>
              {changingZone ? (
                <View style={s.chips}>
                  {ZONE_CHOICES.map((z) => <Chip key={z.zone} label={z.label} selected={z.zone === theirZone} onPress={() => { setTheirZone(z.zone); setZoneFromCode(null); setChangingZone(false); }} />)}
                </View>
              ) : null}
            </View>
          ) : null}
        </>) : null}

        <Label>Date</Label>
        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={s.chips}>
          {dates.map((d) => <Chip key={d} label={longDay(d)} selected={d === date} onPress={() => setDate(d)} />)}
        </ScrollView>

        <Label>{`Time (${tz})`}</Label>
        {day === null ? <Text size={14} color={colors.textSecondary}>Loading times…</Text>
          : !day.has_staff ? <Text size={14} color={colors.textSecondary}>No staff are assigned to this service yet.</Text>
          : day.slots.length === 0 ? <Text size={14} color={colors.textSecondary} testID="no-slots">Nothing free on this day. Try another date.</Text>
          : <View style={s.chips}>{day.slots.map((sl) => <Chip key={sl.time} label={sl.label} selected={sl.time === time} onPress={() => setTime(sl.time)} />)}</View>}
        {time && theirZone && !reschedule ? (() => {
          const at = instantInZone(date, time, tz);
          const theirs = clockIn(theirZone, at, date, tz);
          const day = theirs.dayShift === 0 ? '' : theirs.dayShift < 0 ? ' (the day before)' : ' (the next day)';
          return (
            <View style={s.zoneBox} testID="their-time">
              <Text weight="600">{`That is ${theirs.time} ${theirs.abbr}${day} for them`}</Text>
              {isOddHour(theirs.hour) || theirs.dayShift !== 0 ? <Text size={13} color={colors.warning}>That may be an awkward hour for them.</Text> : null}
            </View>
          );
        })() : null}
        <Text size={12.5} color={colors.textSecondary}>Staff is assigned automatically to whoever is free.</Text>
        <Button title={reschedule ? 'Move appointment' : 'Book appointment'} disabled={!ready} loading={busy} onPress={() => void save()} />
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

const Label = ({ children }: { children: string }) => <Text size={12} weight="700" color={colors.textSecondary} style={{ marginTop: space.sm, letterSpacing: 0.6 }}>{children.toUpperCase()}</Text>;

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  content: { padding: space.md, gap: space.sm, paddingBottom: space.xl * 2 },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: space.sm },
  picked: { minHeight: 48, flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', padding: space.md, backgroundColor: colors.surface, borderRadius: radius.md, borderWidth: 1, borderColor: colors.borderSoft },
  addBox: { gap: space.sm, padding: space.md, backgroundColor: colors.surface, borderRadius: radius.md, borderWidth: 1, borderColor: colors.borderSoft },
  zoneBox: { gap: 4, padding: space.md, backgroundColor: colors.surface, borderRadius: radius.md, borderWidth: 1, borderColor: colors.borderSoft },
  hit: { minHeight: 52, justifyContent: 'center', paddingHorizontal: space.md, backgroundColor: colors.surface, borderRadius: radius.md },
});
