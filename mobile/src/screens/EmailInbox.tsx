import React, { useCallback, useEffect, useRef, useState } from 'react';
import { FlatList, Pressable, RefreshControl, StyleSheet, View } from 'react-native';
import type { EmailThreadSummary } from '../api/types';
import { useAuth } from '../auth/AuthContext';
import { Avatar, EmptyState, ErrorState, SkeletonList, Text, UnreadDot } from '../components';
import { listStamp } from '../format/time';
import { colors, space } from '../theme';

/** The Email channel's own list (email never appears in the SMS "All" list). Reads UnifiedEmailInbox through the mobile API. */
export function EmailInbox({ filter, search, onOpen }: { filter: 'all' | 'unread'; search: string; onOpen: (t: EmailThreadSummary) => void }) {
  const { api, scope } = useAuth();
  const [items, setItems] = useState<EmailThreadSummary[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [next, setNext] = useState<number | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const seq = useRef(0);

  const load = useCallback(async () => {
    if (!scope) return;
    const mine = ++seq.current;
    setItems(null);
    setError(null);
    try {
      const r = await api.emailThreads(scope, { filter, search: search.trim() || undefined });
      if (mine !== seq.current) return;
      setItems(r.data);
      setNext(r.meta.next_page);
    } catch (e) {
      if (mine === seq.current) setError(e instanceof Error ? e.message : 'Could not load email.');
    }
  }, [api, scope, filter, search]);

  useEffect(() => { void load(); return () => { seq.current++; }; }, [load]);

  const more = async () => {
    if (!scope || next === null) return;
    const mine = seq.current;
    const r = await api.emailThreads(scope, { filter, search: search.trim() || undefined, page: next }).catch(() => null);
    if (!r || mine !== seq.current) return;
    setItems((p) => [...(p ?? []), ...r.data.filter((t) => !(p ?? []).some((x) => x.key === t.key))]);
    setNext(r.meta.next_page);
  };

  if (items === null) return error ? <ErrorState title="Email didn't load" message={error} retryLabel="Retry" onRetry={() => { void load(); }} /> : <SkeletonList />;
  return (
    <FlatList
      testID="email-list"
      data={items}
      keyExtractor={(t) => t.key}
      onEndReached={() => { void more(); }}
      refreshControl={<RefreshControl tintColor={colors.brand} refreshing={refreshing} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}
      ListEmptyComponent={<EmptyState icon="mail" title={search.trim() ? 'No results' : 'No email yet'} message={search.trim() ? `Nothing matches “${search.trim()}”.` : 'Email from customers shows up here once your mailbox is connected.'} />}
      renderItem={({ item }) => (
        <Pressable accessibilityRole="button" testID={`email-${item.key}`} onPress={() => onOpen(item)} style={({ pressed }) => [s.row, pressed && { backgroundColor: colors.background }]}>
          <Avatar name={item.counterpart} />
          <View style={s.main}>
            <View style={s.line}>
              <Text size={16} weight={item.unread ? '800' : '600'} numberOfLines={1} style={s.flex}>{item.subject}</Text>
              <Text size={13} color={item.unread ? colors.brandPressed : colors.textSecondary}>{listStamp(item.at)}</Text>
            </View>
            <View style={s.line}>
              <Text size={14.5} color={colors.textSecondary} numberOfLines={1} style={s.flex}>{item.direction === 'outbound' ? 'You: ' : ''}{item.preview || item.counterpart}</Text>
              {item.unread ? <UnreadDot /> : null}
            </View>
          </View>
        </Pressable>
      )}
    />
  );
}

const s = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, minHeight: 76, paddingLeft: space.md, backgroundColor: colors.surface },
  main: { flex: 1, minWidth: 0, gap: 3, paddingVertical: 14, paddingRight: space.md, borderBottomWidth: 1, borderBottomColor: colors.divider },
  line: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  flex: { flex: 1, minWidth: 0 },
});
