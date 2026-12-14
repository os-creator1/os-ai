import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, View } from 'react-native';
import { useFocusEffect } from '@react-navigation/native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { SnippetRow } from '../api/snippets';
import { useAuth } from '../auth/AuthContext';
import { EmptyState, ErrorState, Icon, NavBar, Pill, SearchField, SegmentedControl, SkeletonList, Text } from '../components';
import type { RootStack } from '../navigation/types';
import { TokenText } from '../snippets/Highlight';
import { colors, radius, space } from '../theme';
import { useBottomInset } from '../theme/insets';

type Channel = 'all' | 'sms' | 'email';

/** Settings → Email & SMS snippets (design "Settings · Email & SMS snippets"): the same saved snippets the website shows. */
export function SnippetsScreen({ navigation }: NativeStackScreenProps<RootStack, 'Snippets'>) {
  const bottom = useBottomInset();
  const { api, scope } = useAuth();
  const [rows, setRows] = useState<SnippetRow[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [q, setQ] = useState('');
  const [channel, setChannel] = useState<Channel>('all');
  const [refreshing, setRefreshing] = useState(false);
  const ticket = useRef(0);

  const load = useCallback(async () => {
    if (!scope) return;
    const mine = ++ticket.current; // only the newest request may apply (search keeps changing)
    setError(null);
    try {
      const r = await api.snippets(scope, { channel: channel === 'all' ? undefined : channel, q: q.trim() || undefined });
      if (mine === ticket.current) setRows(r.snippets);
    } catch (e) {
      if (mine === ticket.current) setError(e instanceof Error ? e.message : 'Could not load your snippets.');
    }
  }, [api, scope, channel, q]);

  useFocusEffect(useCallback(() => { void load(); }, [load]));
  useEffect(() => { const t = setTimeout(() => { void load(); }, 250); return () => clearTimeout(t); }, [q]); // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <View style={s.wrap} testID="snippets-screen">
      <NavBar title="Snippets" onLeft={() => navigation.goBack()} right={{ icon: 'plus', label: 'New snippet', onPress: () => navigation.navigate('SnippetEdit', {}) }} />
      <View style={s.head}>
        <SearchField placeholder="Search snippets" value={q} onChangeText={setQ} autoCorrect={false} />
        <SegmentedControl<Channel> testID="snippets-channel" options={[{ value: 'all', label: 'All' }, { value: 'sms', label: 'SMS' }, { value: 'email', label: 'Email' }]} value={channel} onChange={setChannel} />
      </View>
      {error && rows === null ? <ErrorState message={error} onRetry={() => void load()} /> : rows === null ? <SkeletonList rows={5} /> : (
        <ScrollView contentContainerStyle={[s.content, { paddingBottom: space.xl + bottom }]} keyboardShouldPersistTaps="handled"
          refreshControl={<RefreshControl refreshing={refreshing} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}>
          {rows.length === 0 ? (
            <EmptyState icon="file-text" title={q || channel !== 'all' ? 'No snippets match' : 'No snippets yet'} message={q || channel !== 'all' ? 'Try a different search.' : 'Save the messages you send again and again, then insert them with /shortcut.'} />
          ) : (
            <View style={s.group}>
              {rows.map((r, i) => (
                <Pressable key={r.uid} testID={`snippet-${r.shortcut}`} accessibilityRole="button" accessibilityLabel={`${r.name}, /${r.shortcut}`} onPress={() => navigation.navigate('SnippetEdit', { uid: r.uid })} style={[s.row, i > 0 && s.rowTop]}>
                  <View style={{ flex: 1, gap: 5 }}>
                    <View style={s.titleLine}>
                      <Text weight="800" size={16} numberOfLines={1} style={{ flexShrink: 1 }}>{r.name}</Text>
                      <Text size={13} color={colors.textSecondary} style={s.mono} numberOfLines={1}>{`/${r.shortcut}`}</Text>
                    </View>
                    <TokenText text={r.preview || 'No text yet'} lines={1} color={r.preview ? colors.textSecondary : colors.placeholder} />
                    <View style={s.pills}>
                      {r.sms ? <Pill label="SMS" tone="info" icon="message-circle" /> : null}
                      {r.email ? <Pill label="Email" tone="brand" icon="mail" /> : null}
                      {r.draft ? <Pill label="Draft" tone="warning" /> : null}
                    </View>
                  </View>
                  <Icon name="chevron-right" size={18} color={colors.textSecondary} />
                </Pressable>
              ))}
            </View>
          )}
        </ScrollView>
      )}
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  head: { paddingHorizontal: space.md, gap: 12, paddingBottom: space.sm },
  content: { paddingHorizontal: space.md, paddingBottom: space.xl * 2 },
  group: { backgroundColor: colors.surface, borderRadius: radius.lg, borderWidth: 1, borderColor: colors.borderSoft, overflow: 'hidden' },
  row: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 14, paddingVertical: 14, minHeight: 76 },
  rowTop: { borderTopWidth: 1, borderTopColor: colors.divider },
  titleLine: { flexDirection: 'row', alignItems: 'baseline', gap: 8 },
  mono: { fontFamily: 'monospace' },
  pills: { flexDirection: 'row', gap: 6, flexWrap: 'wrap' },
});
