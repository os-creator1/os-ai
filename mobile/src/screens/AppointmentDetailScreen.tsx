import React, { useCallback, useEffect, useState } from 'react';
import { Alert, ScrollView, StyleSheet, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { Appointment } from '../api/calendar';
import { useAuth } from '../auth/AuthContext';
import { Button, ErrorState, ListGroup, ListRow, NavBar, Pill, SkeletonList, Text } from '../components';
import { longDay, timeInZone, ymdInZone } from '../format/zone';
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

  const active = a?.status === 'scheduled';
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
            <ListRow icon={{ name: 'calendar' }} title={longDay(ymdInZone(a.start_at, tz))} subtitle={`${timeInZone(a.start_at, tz)} – ${timeInZone(a.end_at, tz)} · ${a.duration_minutes} min`} />
            <ListRow icon={{ name: 'user' }} title={a.contact?.name ?? a.contact?.phone ?? 'No contact'} subtitle={a.contact?.name ? a.contact.phone : undefined}
              chevron={!!a.contact} onPress={a.contact ? () => navigation.navigate('ContactProfile', { uid: a.contact!.uid }) : undefined} />
            {a.staff_name ? <ListRow icon={{ name: 'briefcase' }} title={a.staff_name} subtitle="Assigned" /> : null}
            {a.location_name ? <ListRow icon={{ name: 'map-pin' }} title={a.location_name} subtitle={`Times shown in ${tz}`} /> : null}
          </ListGroup>
          {a.cancellation_reason ? <Text size={14} color={colors.textSecondary}>Reason: {a.cancellation_reason}</Text> : null}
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
