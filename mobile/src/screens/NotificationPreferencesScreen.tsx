import React, { useEffect, useState } from 'react';
import { ScrollView, StyleSheet, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { PrefKey, Preferences } from '../api/activity';
import { useAuth } from '../auth/AuthContext';
import { Banner, ErrorState, ListGroup, NavBar, SectionHeader, ToggleRow } from '../components';
import type { RootStack } from '../navigation/types';
import { colors, space } from '../theme';
import { useBottomInset } from '../theme/insets';
import { Loading } from './ui';

const GROUPS: { title: string; rows: { key: PrefKey; title: string; sub?: string }[] }[] = [
  { title: 'Messages', rows: [
    { key: 'new_messages', title: 'New messages', sub: 'Texts and emails from contacts' },
    { key: 'only_assigned', title: 'Only assigned to me', sub: 'Skip chats assigned to teammates' }] },
  { title: 'Automations', rows: [
    { key: 'automation_activity', title: 'Automation activity', sub: 'Follow-ups, reminders, review requests' },
    { key: 'failures', title: 'Failures', sub: "When a text or email doesn't send" }] },
  { title: 'Business', rows: [
    { key: 'new_bookings', title: 'New bookings' }, { key: 'payments', title: 'Payments & deposits' }, { key: 'new_leads', title: 'New leads', sub: 'From forms, website and ads' }] },
];

/** Stored per person per business. Today the push sender honours "New messages" and "Only assigned to me"; the rest are saved for the senders that follow. */
export function NotificationPreferencesScreen({ navigation }: NativeStackScreenProps<RootStack, 'NotificationPreferences'>) {
  const bottom = useBottomInset();
  const { api, scope } = useAuth();
  const [prefs, setPrefs] = useState<Preferences | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saveError, setSaveError] = useState<string | null>(null);

  const load = () => { if (scope) api.notificationPreferences(scope).then((r) => setPrefs(r.preferences)).catch((e) => setError(e instanceof Error ? e.message : 'Could not load.')); };
  useEffect(load, [api, scope]); // eslint-disable-line react-hooks/exhaustive-deps

  const toggle = async (key: PrefKey, value: boolean) => {
    if (!scope || !prefs) return;
    const before = prefs;
    setPrefs({ ...prefs, [key]: value });
    setSaveError(null);
    try { setPrefs((await api.updateNotificationPreferences(scope, { [key]: value })).preferences); }
    catch (e) { setPrefs(before); setSaveError(e instanceof Error ? e.message : 'Could not save that change.'); }
  };

  return (
    <View style={s.wrap} testID="notification-preferences">
      <NavBar title="Notifications" onLeft={() => navigation.goBack()} />
      {error && !prefs ? <ErrorState title="Preferences didn't load" message={error} retryLabel="Retry" onRetry={load} /> : !prefs ? <Loading /> : (
        <ScrollView contentContainerStyle={[s.content, { paddingBottom: space.xl + bottom }]}>
          {saveError ? <Banner tone="error" message={saveError} /> : null}
          {GROUPS.map((g) => (
            <View key={g.title} style={s.section}>
              <SectionHeader title={g.title} />
              <ListGroup>{g.rows.map((r) => <ToggleRow key={r.key} title={r.title} sub={r.sub} value={prefs[r.key]} onChange={(v) => { void toggle(r.key, v); }} />)}</ListGroup>
            </View>
          ))}
        </ScrollView>
      )}
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  content: { paddingHorizontal: space.md, paddingBottom: space.lg, gap: 20 },
  section: { gap: space.sm },
});
