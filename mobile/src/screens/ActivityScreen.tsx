import React, { useCallback, useEffect, useRef, useState } from 'react';
import { FlatList, Pressable, RefreshControl, ScrollView, StyleSheet, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { ActivityCategory, ActivityItem } from '../api/activity';
import { useAuth } from '../auth/AuthContext';
import { Chip, EmptyState, ErrorState, Icon, NavBar, SkeletonList, Text, UnreadDot, type IconName } from '../components';
import { listStamp } from '../format/time';
import type { RootStack } from '../navigation/types';
import { colors, space } from '../theme';

const CATEGORIES: { value: ActivityCategory | 'all'; label: string }[] = [
  { value: 'all', label: 'All' }, { value: 'automations', label: 'Automations' }, { value: 'bookings', label: 'Bookings' },
  { value: 'payments', label: 'Payments' }, { value: 'leads', label: 'Leads' }, { value: 'failures', label: 'Failures' },
];
const TILE: Record<ActivityCategory, { bg: string; fg: string }> = {
  automations: { bg: colors.brandSoft, fg: colors.brandPressed }, bookings: { bg: colors.infoSoft, fg: colors.info },
  payments: { bg: colors.successSoft, fg: colors.success }, leads: { bg: colors.violetSoft, fg: colors.violet }, failures: { bg: colors.dangerSoft, fg: colors.danger },
};

/** Activity centre (design "Activity centre"): real records, per-person read state, tap opens the record after the server re-checks access. */
export function ActivityScreen({ navigation }: NativeStackScreenProps<RootStack, 'Activity'>) {
  const { api, scope } = useAuth();
  const [category, setCategory] = useState<ActivityCategory | 'all'>('all');
  const [items, setItems] = useState<ActivityItem[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const seq = useRef(0);

  const load = useCallback(async () => {
    if (!scope) return;
    const mine = ++seq.current;
    setError(null);
    try {
      const r = await api.activity(scope, category === 'all' ? undefined : category);
      if (mine === seq.current) setItems(r.data);
    } catch (e) {
      if (mine === seq.current) setError(e instanceof Error ? e.message : 'Could not load activity.');
    }
  }, [api, scope, category]);

  useEffect(() => { setItems(null); void load(); return () => { seq.current++; }; }, [load]);

  const readAll = async () => {
    if (!scope || !items?.some((i) => i.unread)) return;
    setItems((p) => p?.map((i) => ({ ...i, unread: false })) ?? p);
    try { await api.markActivityRead(scope, { all: true }); } catch { void load(); }
  };

  const open = async (item: ActivityItem) => {
    if (!scope) return;
    if (item.unread) {
      setItems((p) => p?.map((i) => (i.key === item.key ? { ...i, unread: false } : i)) ?? p);
      api.markActivityRead(scope, { key: item.key }).catch(() => undefined);
    }
    const t = item.target;
    if (!t) return;
    if (t.type === 'conversation') navigation.navigate('ConversationDetail', { uid: t.uid, title: 'Conversation' });
    else if (t.type === 'contact') navigation.navigate('ContactProfile', { uid: t.uid });
    else if (t.type === 'appointment') navigation.navigate('AppointmentDetail', { uid: t.uid, locationUid: t.location_uid });
  };

  return (
    <View style={s.wrap} testID="activity-screen">
      <NavBar title="Activity" onLeft={() => navigation.goBack()} right={{ label: 'Read all', onPress: () => { void readAll(); } }} white />
      <View>
        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={s.chips}>
          {CATEGORIES.map((c) => <Chip key={c.value} label={c.label} selected={category === c.value} onPress={() => setCategory(c.value)} />)}
        </ScrollView>
      </View>
      {items === null ? (error ? <ErrorState title="Activity didn't load" message={error} retryLabel="Retry" onRetry={() => { void load(); }} /> : <SkeletonList />) : (
        <FlatList
          data={items}
          keyExtractor={(i) => i.key}
          refreshControl={<RefreshControl tintColor={colors.brand} refreshing={refreshing} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}
          ListEmptyComponent={<EmptyState icon="bell" title="Nothing yet" message="Bookings, payments, new leads and failed messages show up here as they happen." />}
          renderItem={({ item }) => {
            const tone = TILE[item.category];
            return (
              <Pressable accessibilityRole="button" testID={`activity-${item.key}`} onPress={() => { void open(item); }}
                style={({ pressed }) => [s.row, pressed && { backgroundColor: colors.background }]}>
                <View style={[s.tile, { backgroundColor: tone.bg }]}><Icon name={item.icon as IconName} size={18} color={tone.fg} /></View>
                <View style={s.flex}>
                  <Text size={16} weight={item.unread ? '800' : '600'} numberOfLines={1}>{item.title}</Text>
                  <Text size={13.5} color={colors.textSecondary} numberOfLines={1}>{item.subtitle}</Text>
                </View>
                <View style={s.meta}><Text size={12.5} color={colors.textSecondary}>{listStamp(item.at)}</Text>{item.unread ? <UnreadDot /> : null}</View>
              </Pressable>
            );
          }}
        />
      )}
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.surface },
  chips: { gap: space.sm, paddingHorizontal: space.md, paddingVertical: space.sm },
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, minHeight: 64, paddingHorizontal: space.md, paddingVertical: 10, borderBottomWidth: 1, borderBottomColor: colors.divider },
  tile: { width: 40, height: 40, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  flex: { flex: 1, minWidth: 0, gap: 2 },
  meta: { alignItems: 'flex-end', gap: 6 },
});
