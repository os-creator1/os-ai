import React, { useCallback, useEffect, useState } from 'react';
import { Alert, Linking, Pressable, ScrollView, StyleSheet, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { Appointment } from '../api/calendar';
import { useAuth } from '../auth/AuthContext';
import { Avatar, Banner, Button, ErrorState, Icon, NavBar, Pill, SkeletonList, Text } from '../components';
import { deviceZone, shortDay, timeInZone, ymdInZone } from '../format/zone';
import type { RootStack } from '../navigation/types';
import { colors, space } from '../theme';

const lengthLabel = (m: number) => (m % 60 === 0 ? `${m / 60} hour${m === 60 ? '' : 's'}` : `${m} min`);

/** Appointment detail (design "Appointment"): real record, reschedule/cancel through the existing booking engine. */
export function AppointmentDetailScreen({ navigation, route }: NativeStackScreenProps<RootStack, 'AppointmentDetail'>) {
  const { api, scope } = useAuth();
  const { uid, locationUid } = route.params;
  const [a, setA] = useState<Appointment | null>(null);
  const [tz, setTz] = useState('UTC');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    if (!scope) return;
    setError(null);
    try {
      const [appt, locs] = await Promise.all([api.appointment(scope, locationUid, uid), api.calendarLocations(scope)]);
      setA(appt); setTz(appt.timezone ?? locs.timezone);
    } catch (e) { setError(e instanceof Error ? e.message : 'Could not load this appointment.'); }
  }, [api, scope, uid, locationUid]);
  useEffect(() => { void load(); }, [load]);

  const cancel = () => Alert.alert('Cancel this appointment?', 'The contact is not notified automatically.', [
    { text: 'Keep it', style: 'cancel' },
    { text: 'Cancel appointment', style: 'destructive', onPress: async () => {
      if (!scope) return;
      setBusy(true);
      try { setA(await api.cancelAppointment(scope, locationUid, uid)); } catch (e) { Alert.alert('Could not cancel', e instanceof Error ? e.message : 'Try again.'); } finally { setBusy(false); }
    } },
  ]);

  // Always show the appointment in the phone's own time zone (the zone the user lives in), not the business's.
  const me = deviceZone(tz);
  const place = a ? (a.address || a.location_name || null) : null;
  const active = a?.status === 'scheduled';
  const started = !!a && new Date(a.start_at).getTime() <= Date.now();
  const outcome = async (kind: 'complete' | 'no_show') => {
    if (!scope || busy) return;
    setBusy(true);
    try { setA(kind === 'complete' ? await api.completeAppointment(scope, locationUid, uid) : await api.noShowAppointment(scope, locationUid, uid)); }
    catch (e) { Alert.alert('Could not update', e instanceof Error ? e.message : 'Try again.'); }
    finally { setBusy(false); }
  };
  // Only ever hand a Zoom participant link to the system (Zoom app or browser): https, a zoom host, nothing else.
  const joinUrl = active && a?.meeting?.type === 'zoom' && /^https:\/\/([a-z0-9-]+\.)*zoom\.(us|com)\/j\/\d{9,12}/i.test(a.meeting.join_url ?? '') ? a.meeting.join_url! : null;
  const joinZoom = () => { if (joinUrl) void Linking.openURL(joinUrl).catch(() => Alert.alert('Could not open Zoom', 'Try again, or open the link from the web.')); };
  return (
    <View testID="appointment-detail" style={s.wrap}>
      <NavBar title="Appointment" onLeft={() => navigation.goBack()} />
      {error ? <ErrorState message={error} onRetry={() => void load()} /> : !a ? <SkeletonList rows={4} /> : (
        <ScrollView contentContainerStyle={s.content}>
          <View style={s.head}>
            <Pill label={a.status === 'scheduled' ? 'Confirmed' : a.status === 'cancelled' ? 'Cancelled' : a.status === 'completed' ? 'Completed' : 'No-show'} icon={a.status === 'scheduled' ? 'check' : undefined} tone={a.status === 'scheduled' ? 'success' : a.status === 'cancelled' ? 'danger' : 'neutral'} />
            <Text variant="title">{a.title}</Text>
            <Text size={15} color={colors.textSecondary}>{[a.service && a.service !== a.title ? a.service : null, lengthLabel(a.duration_minutes)].filter(Boolean).join(' · ')}</Text>
          </View>
          {route.params.textFailed ? <Banner tone="warning" title="Confirmation text not sent" message="The appointment is booked, but the confirmation could not be texted. Send it from the conversation." /> : null}
          <View style={s.card}>
            <View style={s.row}>
              <View style={[s.tile, { backgroundColor: colors.brandSoft }]}><Icon name="clock" size={17} color={colors.brand} /></View>
              <Text weight="600" style={{ flex: 1 }}>{`${shortDay(ymdInZone(a.start_at, me))} · ${timeInZone(a.start_at, me)} – ${timeInZone(a.end_at, me)}`}</Text>
            </View>
            {place ? (
              <Pressable accessibilityRole="button" accessibilityLabel="Directions" onPress={() => void Linking.openURL(`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(place)}`).catch(() => undefined)} style={[s.row, s.rowTop]}>
                <View style={[s.tile, { backgroundColor: colors.infoSoft }]}><Icon name="map-pin" size={17} color={colors.info} /></View>
                <Text weight="600" style={{ flex: 1 }}>{place}</Text>
                <Text color={colors.textSecondary}>Directions</Text><Icon name="chevron-right" size={18} color={colors.textSecondary} />
              </Pressable>
            ) : null}
            {a.meeting ? (
              <View style={[s.row, s.rowTop]}>
                <View style={[s.tile, { backgroundColor: colors.infoSoft }]}><Icon name="video" size={17} color={colors.info} /></View>
                <View style={{ flex: 1 }}>
                  <Text weight="600">{a.meeting.label}</Text>
                  {a.meeting.type === 'zoom' && active ? <Text size={13} color={colors.textSecondary}>{joinUrl ? 'Ready to join' : a.meeting.zoom_state === 'failed' ? 'The Zoom meeting could not be created. Retry it from the web.' : 'Creating the Zoom meeting… check back in a moment.'}</Text> : null}
                </View>
              </View>
            ) : null}
          </View>
          {a.contact ? (<>
            <Text size={12} weight="700" color={colors.textSecondary} style={s.cap}>CONTACT</Text>
            <Pressable accessibilityRole="button" onPress={() => navigation.navigate('ContactProfile', { uid: a.contact!.uid })} style={[s.card, s.row, { padding: space.md }]}>
              <Avatar name={a.contact.name ?? a.contact.phone} size={40} />
              <View style={{ flex: 1 }}><Text weight="800">{a.contact.name ?? a.contact.phone}</Text>{a.contact.name ? <Text size={13} color={colors.textSecondary}>{a.contact.phone}</Text> : null}</View>
              <View style={s.msgBtn}><Icon name="message-circle" size={18} /></View>
            </Pressable>
          </>) : null}
          {a.notes ? (<>
            <Text size={12} weight="700" color={colors.textSecondary} style={s.cap}>NOTES</Text>
            <View style={[s.card, { padding: space.md }]}><Text>{a.notes}</Text></View>
          </>) : null}
          {a.staff_name ? <Text size={13} color={colors.textSecondary}>{`Assigned to ${a.staff_name}`}</Text> : null}
          {a.cancellation_reason ? <Text size={14} color={colors.textSecondary}>Reason: {a.cancellation_reason}</Text> : null}
          {joinUrl ? <Button title="Join Zoom meeting" onPress={joinZoom} /> : null}
          {started && a.status !== 'cancelled' ? (
            <View style={s.actions}>
              {active ? <Button title="Mark as completed" disabled={busy} onPress={() => void outcome('complete')} /> : null}
              {active ? <Button title="Mark as no-show" variant="secondary" disabled={busy} onPress={() => void outcome('no_show')} /> : null}
              {a.contact ? <Button title="Book a follow-up" variant="secondary" disabled={busy} onPress={() => navigation.navigate('NewAppointment', { locationUid, bookingTypeName: a.title, contact: a.contact! })} /> : null}
            </View>
          ) : null}
          {active ? (
            <View style={s.actions}>
              <Button title="Reschedule" variant="secondary" disabled={busy} onPress={() => navigation.navigate('NewAppointment', { rescheduleUid: a.uid, locationUid, bookingTypeName: a.title, date: ymdInZone(a.start_at, tz) })} />
              <Button title="Cancel appointment" variant="destructive" loading={busy} onPress={cancel} />
            </View>
          ) : null}
        </ScrollView>
      )}
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  content: { padding: space.md, gap: space.md, paddingBottom: space.xl },
  head: { gap: space.xs, alignItems: 'flex-start' },
  card: { backgroundColor: colors.surface, borderRadius: 16, borderWidth: 1, borderColor: colors.borderSoft },
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, padding: 14 },
  rowTop: { borderTopWidth: 1, borderTopColor: colors.divider },
  tile: { width: 32, height: 32, borderRadius: 9, alignItems: 'center', justifyContent: 'center' },
  cap: { letterSpacing: 0.6, marginBottom: -6, marginLeft: 4 },
  msgBtn: { width: 40, height: 40, borderRadius: 20, borderWidth: 1, borderColor: colors.borderStrong, alignItems: 'center', justifyContent: 'center' },
  actions: { gap: space.sm },
});
