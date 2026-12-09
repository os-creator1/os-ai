import React, { useCallback, useEffect, useState } from 'react';
import { Alert, Linking, ScrollView, StyleSheet, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { Appointment } from '../api/calendar';
import { useAuth } from '../auth/AuthContext';
import { Button, ErrorState, ListGroup, ListRow, NavBar, Pill, SkeletonList, Text } from '../components';
import { deviceZone, longDay, timeInZone, ymdInZone } from '../format/zone';
import type { RootStack } from '../navigation/types';
import { colors, space } from '../theme';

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
            <Text variant="title">{a.title}</Text>
            <Pill label={a.status === 'scheduled' ? 'Scheduled' : a.status === 'cancelled' ? 'Cancelled' : a.status === 'completed' ? 'Completed' : 'No-show'} tone={a.status === 'scheduled' ? 'success' : a.status === 'cancelled' ? 'danger' : 'neutral'} />
          </View>
          <ListGroup>
            <ListRow icon={{ name: 'calendar' }} title={longDay(ymdInZone(a.start_at, me))} subtitle={`${timeInZone(a.start_at, me)} – ${timeInZone(a.end_at, me)} · ${a.duration_minutes} min`} />
            <ListRow icon={{ name: 'user' }} title={a.contact?.name ?? a.contact?.phone ?? 'No contact'} subtitle={a.contact?.name ? a.contact.phone : undefined}
              chevron={!!a.contact} onPress={a.contact ? () => navigation.navigate('ContactProfile', { uid: a.contact!.uid }) : undefined} />
            {a.meeting ? <ListRow icon={{ name: 'video' }} title={a.meeting.label} subtitle={a.meeting.type === 'zoom' && active ? (joinUrl ? 'Ready to join' : a.meeting.zoom_state === 'failed' ? 'The Zoom meeting could not be created. Retry it from the web.' : 'Creating the Zoom meeting… check back in a moment.') : undefined} /> : null}
            {a.staff_name ? <ListRow icon={{ name: 'briefcase' }} title={a.staff_name} subtitle="Assigned" /> : null}
            {a.location_name ? <ListRow icon={{ name: 'map-pin' }} title={a.location_name} subtitle="Times shown in your time zone" /> : null}
          </ListGroup>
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
  actions: { gap: space.sm },
});
