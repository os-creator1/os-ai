import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, View } from 'react-native';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import type { Board, DealCard, DealStatus, Pipeline } from '../api/opportunities';
import { useAuth } from '../auth/AuthContext';
import { Avatar, Chip, EmptyState, ErrorState, IconButton, LargeTitle, SearchField, SkeletonList, Text } from '../components';
import type { RootStack } from '../navigation/types';
import { colors, radius, space } from '../theme';
import { useTopInset } from './ui';

const STATUSES: { value: DealStatus | 'all'; label: string }[] = [{ value: 'open', label: 'Open' }, { value: 'won', label: 'Won' }, { value: 'lost', label: 'Lost' }, { value: 'all', label: 'All' }];

/** Pipeline tab (design "Pipeline"): the Business's real CRM board, one stage at a time, with pipeline/status/search filters. */
export function PipelineScreen() {
  const { api, scope } = useAuth();
  const nav = useNavigation<NativeStackNavigationProp<RootStack>>();
  const top = useTopInset();
  const [pipelines, setPipelines] = useState<Pipeline[]>([]);
  const [pipelineUid, setPipelineUid] = useState<string | undefined>();
  const [status, setStatus] = useState<DealStatus | 'all'>('open');
  const [q, setQ] = useState('');
  const [board, setBoard] = useState<Board | null>(null);
  const [stageKey, setStageKey] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const seq = useRef(0);

  useEffect(() => { setBoard(null); setPipelines([]); setPipelineUid(undefined); setStageKey(null); }, [scope?.businessUid]);
  useEffect(() => { if (scope) api.pipelines(scope).then(setPipelines).catch(() => undefined); }, [api, scope]);

  const load = useCallback(async () => {
    if (!scope) return;
    const mine = ++seq.current;
    setError(null);
    try {
      const b = await api.board(scope, pipelineUid, status, q.trim());
      if (mine !== seq.current) return;
      setBoard(b);
      setStageKey((cur) => (cur && b.columns.some((c) => c.key === cur) ? cur : b.columns[0]?.key ?? null));
    } catch (e) { if (mine === seq.current) setError(e instanceof Error ? e.message : 'Could not load the pipeline.'); }
  }, [api, scope, pipelineUid, status, q]);

  useFocusEffect(useCallback(() => { const t = setTimeout(() => void load(), q ? 250 : 0); return () => { clearTimeout(t); seq.current++; }; }, [load, q]));

  const column = board?.columns.find((c) => c.key === stageKey) ?? null;
  return (
    <View testID="pipeline-screen" style={[s.wrap, { paddingTop: top + space.sm }]}>
      <View style={s.titleRow}>
        <LargeTitle>Pipeline</LargeTitle>
        <IconButton icon="plus" accessibilityLabel="New opportunity" filled color={colors.onBrand} onPress={() => nav.navigate('NewOpportunity', { pipelineUid })} testID="new-opportunity" />
      </View>
      <View style={s.pad}><SearchField placeholder="Search opportunities" value={q} onChangeText={setQ} accessibilityLabel="Search opportunities" /></View>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={s.chips} style={s.chipRow}>
        {pipelines.length > 1 ? pipelines.map((p) => <Chip key={p.uid} label={p.name} icon="layers" selected={(pipelineUid ?? board?.pipeline?.uid) === p.uid} onPress={() => { setPipelineUid(p.uid); setStageKey(null); }} />) : null}
        {STATUSES.map((x) => <Chip key={x.value} label={x.label} selected={status === x.value} onPress={() => setStatus(x.value)} />)}
      </ScrollView>

      {error && !board ? <ErrorState message={error} onRetry={() => void load()} /> : !board ? <SkeletonList rows={4} /> : !board.pipeline ? (
        <EmptyState icon="trello" title="No pipeline yet" message="Set up a pipeline in MotionGrove on the web, then your opportunities appear here." />
      ) : (
        <>
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={s.stages} style={s.stageRow}>
            {board.columns.map((c) => (
              <Pressable key={c.key} accessibilityRole="tab" accessibilityState={{ selected: c.key === stageKey }} onPress={() => setStageKey(c.key)} style={[s.stage, c.key === stageKey && s.stageSel]}>
                <Text size={13} weight="700" color={c.key === stageKey ? colors.onBrand : colors.textPrimary} numberOfLines={1}>{c.name}</Text>
                <Text size={12} color={c.key === stageKey ? colors.onBrand : colors.textSecondary}>{c.label}</Text>
              </Pressable>
            ))}
          </ScrollView>
          <ScrollView contentContainerStyle={s.content} refreshControl={<RefreshControl refreshing={refreshing} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}>
            {!column || column.cards.length === 0 ? (
              <EmptyState icon="inbox" title={q ? 'No matches' : 'Nothing here'} message={q ? 'Try another search or status.' : 'No opportunities in this stage.'} />
            ) : column.cards.map((c) => <Card key={c.uid} c={c} onOpen={() => nav.navigate('OpportunityDetail', { uid: c.uid })} />)}
            {column && column.count > column.cards.length ? <Text size={13} color={colors.textSecondary} align="center">Showing the {column.cards.length} most recent of {column.count}. Search to find others.</Text> : null}
          </ScrollView>
        </>
      )}
    </View>
  );
}

function Card({ c, onOpen }: { c: DealCard; onOpen: () => void }) {
  return (
    <Pressable testID={`deal-${c.uid}`} accessibilityRole="button" accessibilityLabel={`${c.title}${c.value ? `, ${c.value}` : ''}`} onPress={onOpen} style={s.card}>
      <Avatar name={c.contact?.name ?? c.contact?.phone ?? c.title} size={40} />
      <View style={{ flex: 1 }}>
        <Text weight="700" numberOfLines={1}>{c.title}</Text>
        <Text size={13.5} color={colors.textSecondary} numberOfLines={1}>{c.contact?.name ?? c.contact?.phone ?? 'No contact'}</Text>
      </View>
      <View style={{ alignItems: 'flex-end' }}>
        {c.value ? <Text weight="700">{c.value}</Text> : null}
        {c.status !== 'open' ? <Text size={12} weight="600" color={c.status === 'won' ? colors.success : colors.danger}>{c.status === 'won' ? 'Won' : 'Lost'}</Text> : null}
      </View>
    </Pressable>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  titleRow: { minHeight: 44, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: space.md },
  pad: { paddingHorizontal: space.md, paddingVertical: space.sm },
  chipRow: { flexGrow: 0 },
  chips: { gap: space.sm, paddingHorizontal: space.md, paddingBottom: space.sm },
  stageRow: { flexGrow: 0 },
  stages: { gap: space.sm, paddingHorizontal: space.md, paddingBottom: space.sm },
  stage: { minWidth: 104, minHeight: 52, paddingHorizontal: space.md, justifyContent: 'center', borderRadius: radius.md, backgroundColor: colors.surface, borderWidth: 1, borderColor: colors.borderSoft },
  stageSel: { backgroundColor: colors.brand, borderColor: colors.brand },
  content: { padding: space.md, gap: space.sm, paddingBottom: space.xl },
  card: { flexDirection: 'row', alignItems: 'center', gap: space.sm, minHeight: 68, padding: space.md, backgroundColor: colors.surface, borderRadius: radius.lg, borderWidth: 1, borderColor: colors.borderSoft },
});
