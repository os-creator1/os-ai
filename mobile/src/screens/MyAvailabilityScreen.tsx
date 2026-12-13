import React, { useCallback, useState } from 'react';
import { Alert, Pressable, RefreshControl, ScrollView, StyleSheet, View } from 'react-native';
import { useFocusEffect } from '@react-navigation/native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { Availability, AvailabilityChange } from '../api/calendar';
import { useAuth } from '../auth/AuthContext';
import { ErrorState, Icon, IconButton, NavBar, SkeletonList, Text, clock12 } from '../components';
import { shortDay } from '../format/zone';
import type { RootStack } from '../navigation/types';
import { colors, radius, space } from '../theme';
import { useBottomInset } from '../theme/insets';
import { hoursSummary } from './DayHoursScreen';

const NAMES = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
const t12 = (t: string) => clock12(t).replace(':00', '');

/** What a change reads as in the list: "9 AM – 2 PM, 7 – 9 PM", "Blocked 2 – 6 PM · Kid's recital", "Away", "Day off". */
export function describeChange(c: AvailabilityChange): { title: string; sub: string } {
  const range = c.end_date !== c.date ? `${shortDay(c.date).replace(/^\w+, /, '')} – ${shortDay(c.end_date).replace(/^\w+, \w+ /, '')}` : shortDay(c.date);
  if (c.kind === 'hours') return { title: range, sub: hoursSummary(c.windows ?? []) };
  if (c.kind === 'block') return { title: range, sub: `Blocked ${t12(c.start_time ?? '00:00')} – ${t12(c.end_time ?? '00:00')}${c.note ? ` · ${c.note}` : ''}` };
  return { title: range, sub: c.kind === 'away' ? (c.note ?? 'Away') : (c.note ?? 'Day off') };
}

/** "My availability" (design): upcoming changes (tap the bin to remove) and the usual weekly hours (tap a day to edit). */
export function MyAvailabilityScreen({ navigation }: NativeStackScreenProps<RootStack, 'MyAvailability'>) {
  const bottom = useBottomInset();
  const { api, scope } = useAuth();
  const [data, setData] = useState<Availability | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const load = useCallback(async () => {
    if (!scope) return;
    setError(null);
    try { setData(await api.availability(scope)); } catch (e) { setError(e instanceof Error ? e.message : 'Could not load your availability.'); }
  }, [api, scope]);
  useFocusEffect(useCallback(() => { void load(); }, [load]));

  const remove = (c: AvailabilityChange) => Alert.alert('Remove this change?', describeChange(c).sub, [
    { text: 'Keep it', style: 'cancel' },
    { text: 'Remove', style: 'destructive', onPress: async () => {
      if (!scope) return;
      try { if (c.type === 'hours') await api.resetDayHours(scope, c.date); else await api.removeTimeOff(scope, c.id); await load(); }
      catch (e) { Alert.alert('Could not remove', e instanceof Error ? e.message : 'Try again.'); }
    } },
  ]);

  const icon = (c: AvailabilityChange) => (c.kind === 'hours' ? { name: 'clock' as const, bg: colors.successSoft, fg: colors.success }
    : c.kind === 'block' ? { name: 'x' as const, bg: colors.dangerSoft, fg: colors.danger } : { name: 'moon' as const, bg: colors.violetSoft, fg: colors.violet });

  return (
    <View style={s.wrap} testID="my-availability">
      <NavBar title="My availability" onLeft={() => navigation.goBack()} />
      {error && !data ? <ErrorState message={error} onRetry={() => void load()} /> : !data ? <SkeletonList rows={5} /> : (
        <ScrollView contentContainerStyle={[s.content, { paddingBottom: space.xl + bottom }]} refreshControl={<RefreshControl refreshing={refreshing} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}>
          <View style={s.headRow}>
            <Text size={12} weight="700" color={colors.textSecondary} style={s.cap}>UPCOMING CHANGES</Text>
            <IconButton icon="plus" accessibilityLabel="Add a change" onPress={() => navigation.navigate('DayHours', { date: new Date().toISOString().slice(0, 10) })} style={s.plus} />
          </View>
          <View style={s.group}>
            {data.changes.length === 0 ? <Text color={colors.textSecondary} style={{ padding: space.md }}>Nothing coming up. Your usual hours apply.</Text> : data.changes.map((c, i) => {
              const d = describeChange(c); const ic = icon(c);
              return (
                <View key={c.id} style={[s.row, i > 0 && s.rowTop]}>
                  <View style={[s.tile, { backgroundColor: ic.bg }]}><Icon name={ic.name} size={17} color={ic.fg} /></View>
                  <View style={{ flex: 1 }}><Text weight="800">{d.title}</Text><Text size={14} color={colors.textSecondary}>{d.sub}</Text></View>
                  <Pressable accessibilityRole="button" accessibilityLabel={`Remove ${d.title}`} onPress={() => remove(c)} hitSlop={10}><Icon name="trash-2" size={18} color={colors.textSecondary} /></Pressable>
                </View>
              );
            })}
          </View>

          <Text size={12} weight="700" color={colors.textSecondary} style={[s.cap, { marginTop: space.md }]}>USUAL WEEKLY HOURS</Text>
          <View style={s.group}>
            {data.weekly.map((d, i) => (
              <Pressable key={d.day} accessibilityRole="button" accessibilityLabel={`Edit ${NAMES[i]} hours`} onPress={() => navigation.navigate('DayHours', { weekday: d.day })} style={[s.row, i > 0 && s.rowTop]}>
                <Text weight="800" style={{ width: 56 }}>{NAMES[i]}</Text>
                <Text style={{ flex: 1 }} color={d.windows.length ? colors.textPrimary : colors.textSecondary}>{hoursSummary(d.windows)}</Text>
                <Icon name="chevron-right" size={18} color={colors.textSecondary} />
              </Pressable>
            ))}
          </View>
          <Text size={12.5} color={colors.textSecondary}>{`Times are in ${data.timezone}, your business's time zone.`}</Text>
        </ScrollView>
      )}
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  content: { padding: space.md, gap: space.sm, paddingBottom: space.xl * 2 },
  headRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  cap: { letterSpacing: 0.6, marginLeft: 4 },
  plus: { width: 44, height: 44, borderRadius: 22, borderWidth: 1, borderColor: colors.borderStrong, backgroundColor: colors.surface },
  group: { backgroundColor: colors.surface, borderRadius: radius.lg, borderWidth: 1, borderColor: colors.borderSoft, overflow: 'hidden' },
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, padding: 14, minHeight: 56 },
  rowTop: { borderTopWidth: 1, borderTopColor: colors.divider },
  tile: { width: 38, height: 38, borderRadius: 10, alignItems: 'center', justifyContent: 'center' },
});
