import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, View } from 'react-native';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import type { Board, DealCard, DealStatus, Pipeline } from '../api/opportunities';
import { useAuth } from '../auth/AuthContext';
import { useOptionalCalls } from '../calling/CallManager';
import { Avatar, EmptyState, ErrorState, Icon, SearchField, SkeletonList, Text } from '../components';
import type { RootStack } from '../navigation/types';
import { colors, space } from '../theme';
import { useBottomInset, useTopInset } from './ui';

const STATUSES: { value: DealStatus | 'all'; label: string }[] = [{ value: 'open', label: 'Open' }, { value: 'won', label: 'Won' }, { value: 'lost', label: 'Lost' }, { value: 'all', label: 'All' }];
/** Stage colours from the approved design, handed out in stage order. */
const STAGE_COLORS = ['#8A817C', '#2F6FA8', '#B4514A', '#B7791F', '#1F8A55'];
export const stageColor = (i: number) => STAGE_COLORS[i % STAGE_COLORS.length];
const DAY = 86_400_000;

/** "2 days here" / "1 week here" from the moment the deal entered its stage; null when unknown. Five days or more counts as stale (amber). */
export function timeHere(iso: string | null, now = Date.now()): { text: string; stale: boolean } | null {
  if (!iso) return null;
  const t = Date.parse(iso);
  if (!Number.isFinite(t)) return null;
  const days = Math.max(0, Math.floor((now - t) / DAY));
  const plural = (n: number, w: string) => `${n} ${w}${n === 1 ? '' : 's'} here`;
  const text = days < 1 ? 'Today' : days < 7 ? plural(days, 'day') : days < 30 ? plural(Math.floor(days / 7), 'week') : plural(Math.floor(days / 30), 'month');
  return { text, stale: days >= 5 };
}

export function money(minor: number, currency: string | null): string {
  const major = minor / 100;
  try { return major.toLocaleString('en-US', { style: 'currency', currency: currency || 'USD', maximumFractionDigits: major % 1 === 0 ? 0 : 2 }); } catch { return `$${Math.round(major).toLocaleString('en-US')}`; }
}

/** Count and value of a board; the value is only given when every card is on hand (a stage can be cut short). */
export function boardSummary(b: Board): { count: number; value: string | null } {
  const complete = b.columns.every((c) => c.cards.length >= c.count);
  const minor = b.columns.reduce((n, c) => n + c.cards.reduce((m, d) => m + d.value_minor, 0), 0);
  return { count: b.total, value: complete && minor > 0 ? money(minor, b.currency) : null };
}

/** Pipeline tab (design "Pipeline"): the Business's real CRM board, one stage at a time, with pipeline/status/search filters. */
export function PipelineScreen() {
  const { api, scope } = useAuth();
  const nav = useNavigation<NativeStackNavigationProp<RootStack>>();
  const calls = useOptionalCalls();
  const top = useTopInset();
  const [pipelines, setPipelines] = useState<Pipeline[]>([]);
  const [pipelineUid, setPipelineUid] = useState<string | undefined>();
  const [status, setStatus] = useState<DealStatus | 'all'>('open');
  const [q, setQ] = useState('');
  const [searching, setSearching] = useState(false);
  const [board, setBoard] = useState<Board | null>(null);
  const [stageKey, setStageKey] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const [sheet, setSheet] = useState<'pipelines' | 'filter' | null>(null);
  const [moving, setMoving] = useState<DealCard | null>(null);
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
  const colorOf = (key: string) => stageColor(Math.max(0, board?.columns.findIndex((c) => c.key === key) ?? 0));
  const summary = board?.pipeline ? boardSummary(board) : null;
  const pipelineName = board?.pipeline?.name ?? pipelines.find((p) => p.uid === pipelineUid)?.name ?? 'Pipeline';
  const activePipeline = pipelineUid ?? board?.pipeline?.uid;
  const call = (c: DealCard) => { if (c.contact && calls) void calls.place({ contact_uid: c.contact.uid }, { name: c.contact.name, phone: c.contact.phone }); };

  return (
    <View testID="pipeline-screen" style={[s.wrap, { paddingTop: top + space.sm }]}>
      <View style={s.head}>
        <Pressable accessibilityRole="button" accessibilityLabel={`Pipeline: ${pipelineName}. Switch pipeline`} testID="pipeline-switch" disabled={pipelines.length < 2} onPress={() => setSheet('pipelines')} style={s.switcher}>
          <Text size={26} weight="800" numberOfLines={1} style={{ flexShrink: 1 }}>{pipelineName}</Text>
          {pipelines.length > 1 ? <Icon name="chevron-down" size={22} color={colors.textPrimary} /> : null}
        </Pressable>
        <View style={{ flex: 1 }} />
        <Pressable accessibilityRole="button" accessibilityLabel="Search" testID="pipeline-search" onPress={() => { if (searching) setQ(''); setSearching((v) => !v); }} style={s.round}><Icon name="search" size={19} /></Pressable>
        <Pressable accessibilityRole="button" accessibilityLabel="Filter" testID="pipeline-filter" onPress={() => setSheet('filter')} style={s.round}><Icon name="sliders" size={19} color={status === 'open' ? colors.textPrimary : colors.brand} /></Pressable>
      </View>
      {searching ? <View style={s.search}><SearchField placeholder="Search opportunities" value={q} onChangeText={setQ} accessibilityLabel="Search opportunities" /></View> : null}

      {error && !board ? <ErrorState message={error} onRetry={() => void load()} /> : !board ? <SkeletonList rows={4} /> : !board.pipeline ? (
        <EmptyState icon="trello" title="No pipeline yet" message="Set up a pipeline in MotionGrove on the web, then your opportunities appear here." />
      ) : (
        <>
          <Text size={14} color={colors.textSecondary} style={s.sum} testID="pipeline-summary">
            {summary!.count} {status === 'open' ? 'open' : status === 'all' ? 'deals' : status}{summary!.value ? ' · ' : ''}{summary!.value ? <Text size={14} weight="800">{summary!.value}</Text> : null}
          </Text>
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={s.stages} style={s.stageRow}>
            {board.columns.map((c) => {
              const on = c.key === stageKey;
              return (
                <Pressable key={c.key} accessibilityRole="tab" accessibilityState={{ selected: on }} onPress={() => setStageKey(c.key)} style={[s.stage, on && s.stageOn]}>
                  <Text size={14.5} weight="600" color={on ? colors.onBrand : '#2E2826'} numberOfLines={1}>{c.name}</Text>
                  <View style={[s.count, on && s.countOn]}><Text size={12.5} weight="700" color={on ? colors.onBrand : colors.textInk}>{c.count}</Text></View>
                </Pressable>
              );
            })}
          </ScrollView>
          <View style={s.bar}>
            {board.columns.map((c) => <View key={c.key} style={{ flex: Math.max(c.count, 0.4), height: 5, borderRadius: 3, backgroundColor: colorOf(c.key), opacity: c.key === stageKey ? 1 : 0.35 }} />)}
          </View>
          <ScrollView contentContainerStyle={s.content} refreshControl={<RefreshControl refreshing={refreshing} onRefresh={async () => { setRefreshing(true); await load(); setRefreshing(false); }} />}>
            {!column || column.cards.length === 0 ? (
              <EmptyState icon="inbox" title={q ? 'No matches' : 'Nothing here'} message={q ? 'Try another search or status.' : 'No opportunities in this stage.'} />
            ) : column.cards.map((c) => (
              <Card key={c.uid} c={c} onOpen={() => nav.navigate('OpportunityDetail', { uid: c.uid })} onCall={() => call(c)} canCall={!!calls && !!c.contact}
                onText={() => c.contact && nav.navigate('NewConversation', { phone: c.contact.phone })} onMove={() => setMoving(c)} />
            ))}
            {column && column.count > column.cards.length ? <Text size={13} color={colors.textSecondary} align="center">Showing the {column.cards.length} most recent of {column.count}. Search to find others.</Text> : null}
          </ScrollView>
          <Pressable testID="new-opportunity" accessibilityRole="button" accessibilityLabel="New opportunity" onPress={() => nav.navigate('NewOpportunity', { pipelineUid })} style={s.fab}>
            <Icon name="plus" size={20} color={colors.onBrand} /><Text size={16} weight="700" color={colors.onBrand}>New</Text>
          </Pressable>
        </>
      )}

      {sheet === 'pipelines' ? <PipelineSheet pipelines={pipelines} active={activePipeline} onClose={() => setSheet(null)} onPick={(uid) => { setPipelineUid(uid); setStageKey(null); setBoard(null); setSheet(null); }} /> : null}
      {sheet === 'filter' ? <FilterSheet status={status} onClose={() => setSheet(null)} onPick={(v) => { setStatus(v); setStageKey(null); setSheet(null); }} /> : null}
      {moving && board ? <MoveSheet deal={moving} board={board} pipelines={pipelines} colorOf={colorOf} onClose={() => setMoving(null)} onDone={() => { setMoving(null); void load(); }} /> : null}
    </View>
  );
}

function Card({ c, onOpen, onCall, onText, onMove, canCall }: { c: DealCard; onOpen: () => void; onCall: () => void; onText: () => void; onMove: () => void; canCall: boolean }) {
  const who = c.contact?.name ?? c.contact?.phone ?? c.title;
  const here = timeHere(c.stage_entered_at);
  // The only reply-related fact the board carries: nobody has been in touch with this lead yet.
  const notContacted = c.status === 'open' && c.contact_status === 'no_contact';
  return (
    <View testID={`deal-${c.uid}`} style={s.card}>
      <Pressable accessibilityRole="button" accessibilityLabel={`${c.title}${c.value ? `, ${c.value}` : ''}`} onPress={onOpen} style={{ gap: 10 }}>
        <View style={s.cardTop}>
          <Avatar name={who} size={44} />
          <View style={{ flex: 1, gap: 2 }}>
            <Text size={16.5} weight="700" numberOfLines={1}>{c.contact?.name ?? c.contact?.phone ?? 'No contact'}</Text>
            <Text size={14} color={colors.textSecondary} numberOfLines={1}>{c.title}</Text>
          </View>
          {c.value ? <Text size={16} weight="800">{c.value}</Text> : <Text size={16} weight="800" color="#A39A94">—</Text>}
        </View>
        {here || c.status !== 'open' || notContacted ? (
          <View style={s.meta}>
            {c.status !== 'open' ? <View style={[s.tag, { backgroundColor: c.status === 'won' ? colors.successSoft : colors.dangerSoft }]}><Text size={12.5} weight="600" color={c.status === 'won' ? colors.success : colors.danger}>{c.status === 'won' ? 'Won' : 'Lost'}</Text></View> : null}
            {notContacted ? <View style={[s.tag, s.tagWarn]} testID={`no-contact-${c.uid}`}><Icon name="message-circle" size={13} color={colors.warning} /><Text size={12.5} weight="600" color={colors.warning}>Not contacted yet</Text></View> : null}
            {here ? <View style={[s.tag, here.stale && s.tagWarn]}><Icon name="clock" size={13} color={here.stale ? colors.warning : colors.textInk} /><Text size={12.5} weight="600" color={here.stale ? colors.warning : colors.textInk}>{here.text}</Text></View> : null}
          </View>
        ) : null}
      </Pressable>
      <View style={s.qa}>
        <Pressable accessibilityRole="button" accessibilityLabel="Call" disabled={!canCall} onPress={onCall} style={[s.qaBtn, !canCall && { opacity: 0.45 }]}><Icon name="phone" size={16} color="#2E2826" /><Text size={14} weight="600" color="#2E2826">Call</Text></Pressable>
        <Pressable accessibilityRole="button" accessibilityLabel="Text" disabled={!c.contact} onPress={onText} style={[s.qaBtn, !c.contact && { opacity: 0.45 }]}><Icon name="message-circle" size={16} color="#2E2826" /><Text size={14} weight="600" color="#2E2826">Text</Text></Pressable>
        <Pressable accessibilityRole="button" accessibilityLabel={`Move ${c.title}`} onPress={onMove} style={[s.qaBtn, s.qaMove]}><Text size={14} weight="600" color={colors.brandPressed}>Move</Text><Icon name="arrow-right" size={16} color={colors.brandPressed} /></Pressable>
      </View>
    </View>
  );
}

function Shell({ title, lead, onClose, children }: { title: string; lead?: React.ReactNode; onClose: () => void; children: React.ReactNode }) {
  const bottom = useBottomInset();
  return (
    <View style={s.fill} pointerEvents="box-none" testID="sheet">
      <Pressable accessibilityLabel="Close" accessibilityRole="button" style={s.dim} onPress={onClose} />
      <View style={[s.sheet, { paddingBottom: 20 + bottom }]} accessibilityViewIsModal>
        <View style={s.grab} />
        <View style={s.sheetHead}>
          {lead}
          <Text size={lead ? 18 : 19} weight="800" style={{ flex: 1 }} accessibilityRole="header" numberOfLines={1}>{title}</Text>
          <Pressable accessibilityRole="button" accessibilityLabel="Close sheet" onPress={onClose} style={s.closeBtn}><Icon name="x" size={18} /></Pressable>
        </View>
        {children}
      </View>
    </View>
  );
}

function PipelineSheet({ pipelines, active, onPick, onClose }: { pipelines: Pipeline[]; active: string | undefined; onPick: (uid: string) => void; onClose: () => void }) {
  const { api, scope } = useAuth();
  const [info, setInfo] = useState<Record<string, string>>({});
  useEffect(() => {
    if (!scope) return;
    let live = true;
    pipelines.forEach((p) => {
      api.board(scope, p.uid, 'open', '').then((b) => {
        const sm = boardSummary(b);
        if (live) setInfo((x) => ({ ...x, [p.uid]: `${sm.count} open${sm.value ? ` · ${sm.value}` : ''}` }));
      }).catch(() => undefined);
    });
    return () => { live = false; };
  }, [api, scope, pipelines]);
  return (
    <Shell title="Pipelines" onClose={onClose}>
      {pipelines.map((p) => (
        <Pressable key={p.uid} accessibilityRole="button" accessibilityState={{ selected: p.uid === active }} accessibilityLabel={p.name} testID={`pipeline-option-${p.uid}`} onPress={() => onPick(p.uid)} style={[s.opt, p.uid === active && s.optOn]}>
          <View style={{ flex: 1, gap: 2 }}>
            <Text size={16} weight="700">{p.name}</Text>
            {info[p.uid] ? <Text size={13} color={colors.textSecondary}>{info[p.uid]}</Text> : null}
          </View>
          {p.uid === active ? <Icon name="check" size={20} color={colors.brand} /> : null}
        </Pressable>
      ))}
    </Shell>
  );
}

function FilterSheet({ status, onPick, onClose }: { status: DealStatus | 'all'; onPick: (v: DealStatus | 'all') => void; onClose: () => void }) {
  return (
    <Shell title="Show" onClose={onClose}>
      {STATUSES.map((x) => (
        <Pressable key={x.value} accessibilityRole="button" accessibilityState={{ selected: status === x.value }} accessibilityLabel={x.label} onPress={() => onPick(x.value)} style={[s.opt, status === x.value && s.optOn]}>
          <Text size={16} weight="600" style={{ flex: 1 }}>{x.label}</Text>
          {status === x.value ? <Icon name="check" size={20} color={colors.brand} /> : null}
        </Pressable>
      ))}
    </Shell>
  );
}

function MoveSheet({ deal, board, pipelines, colorOf, onDone, onClose }: { deal: DealCard; board: Board; pipelines: Pipeline[]; colorOf: (key: string) => string; onDone: () => void; onClose: () => void }) {
  const { api, scope } = useAuth();
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const now = board.columns.find((c) => c.cards.some((d) => d.uid === deal.uid))?.key;
  const known = pipelines.find((p) => p.uid === board.pipeline?.uid)?.stages.map((st) => st.uid);
  const stages = board.columns.filter((c) => (known ? known.includes(c.key) : true));
  const who = deal.contact?.name ?? deal.title;
  const run = async (fn: () => Promise<unknown>) => {
    if (!scope || busy) return;
    setBusy(true); setErr(null);
    try { await fn(); onDone(); } catch (e) { setErr(e instanceof Error ? e.message : 'Could not move that.'); setBusy(false); }
  };
  return (
    <Shell title={`Move ${who}`} lead={<Avatar name={who} size={36} />} onClose={onClose}>
      {stages.map((c) => (
        <Pressable key={c.key} accessibilityRole="button" accessibilityLabel={c.name} accessibilityState={{ selected: c.key === now }} disabled={busy || c.key === now} testID={`move-${c.key}`}
          onPress={() => void run(() => api.moveDeal(scope!, deal.uid, c.key, now))} style={[s.opt, c.key === now && s.optOn]}>
          <View style={[s.dot, { backgroundColor: colorOf(c.key) }]} />
          <Text size={16} weight="600" style={{ flex: 1 }}>{c.name}</Text>
          {c.key === now ? <Text size={13} weight="700" color={colors.brandPressed}>Now</Text> : null}
        </Pressable>
      ))}
      {err ? <Text size={13.5} color={colors.danger} testID="move-error">{err}</Text> : null}
      <View style={{ flexDirection: 'row', gap: 10, marginTop: 4 }}>
        <Pressable accessibilityRole="button" accessibilityLabel="Lost" disabled={busy} onPress={() => void run(() => api.dealAction(scope!, deal.uid, 'lost'))} style={[s.end, { flex: 1, backgroundColor: colors.surface, borderWidth: 1, borderColor: colors.borderStrong }]}><Text size={16} weight="700">Lost</Text></Pressable>
        <Pressable accessibilityRole="button" accessibilityLabel="Won" disabled={busy} onPress={() => void run(() => api.dealAction(scope!, deal.uid, 'won'))} style={[s.end, { flex: 1.4, backgroundColor: '#1F8A55' }]}><Icon name="award" size={18} color={colors.onBrand} /><Text size={16} weight="700" color={colors.onBrand}>Won</Text></Pressable>
      </View>
    </Shell>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  head: { flexDirection: 'row', alignItems: 'center', gap: 8, paddingHorizontal: space.md, minHeight: 46 },
  switcher: { flexDirection: 'row', alignItems: 'center', gap: 6, flexShrink: 1 },
  round: { width: 42, height: 42, borderRadius: 21, borderWidth: 1, borderColor: '#E6E0DA', backgroundColor: colors.surface, alignItems: 'center', justifyContent: 'center' },
  search: { paddingHorizontal: space.md, paddingTop: space.sm },
  sum: { paddingHorizontal: space.md, paddingTop: 4 },
  stageRow: { flexGrow: 0, flexShrink: 0, height: 56 },
  stages: { gap: 8, paddingHorizontal: space.md, paddingTop: 14, paddingBottom: 2 },
  stage: { flexDirection: 'row', alignItems: 'center', gap: 8, height: 40, paddingHorizontal: 14, borderRadius: 20, borderWidth: 1, borderColor: '#E6E0DA', backgroundColor: colors.surface },
  stageOn: { backgroundColor: '#1F1A19', borderColor: '#1F1A19' },
  count: { minWidth: 22, height: 22, paddingHorizontal: 6, borderRadius: 11, backgroundColor: '#F1EDE9', alignItems: 'center', justifyContent: 'center' },
  countOn: { backgroundColor: '#B4514A' },
  bar: { flexDirection: 'row', gap: 3, marginHorizontal: 16, marginTop: 12, flexShrink: 0 },
  content: { paddingHorizontal: space.md, paddingTop: 14, gap: 10, paddingBottom: 100 },
  card: { backgroundColor: colors.surface, borderWidth: 1, borderColor: '#ECE6E0', borderRadius: 18, paddingVertical: 12, paddingHorizontal: 14, gap: 10 },
  cardTop: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  meta: { flexDirection: 'row', alignItems: 'center', gap: 6, flexWrap: 'wrap' },
  tag: { flexDirection: 'row', alignItems: 'center', gap: 5, height: 26, paddingHorizontal: 9, borderRadius: 13, backgroundColor: '#F4F0EC' },
  tagWarn: { backgroundColor: '#FDF1DC' },
  qa: { flexDirection: 'row', gap: 8, paddingTop: 10, borderTopWidth: 1, borderTopColor: '#F2EDE8' },
  qaBtn: { flex: 1, height: 36, borderRadius: 12, backgroundColor: '#F6F2EE', flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 7 },
  qaMove: { backgroundColor: '#FBF0EE' },
  fab: { position: 'absolute', right: 16, bottom: 20, height: 56, minWidth: 112, paddingLeft: 16, paddingRight: 20, borderRadius: 28, backgroundColor: '#B4514A', flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, shadowColor: '#B4514A', shadowOpacity: 0.35, shadowRadius: 12, shadowOffset: { width: 0, height: 8 }, elevation: 6 },
  fill: { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, justifyContent: 'flex-end' },
  dim: { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, backgroundColor: colors.scrim },
  sheet: { backgroundColor: colors.surface, borderTopLeftRadius: 24, borderTopRightRadius: 24, paddingTop: 8, paddingHorizontal: 16, gap: 12 },
  grab: { width: 38, height: 5, borderRadius: 3, backgroundColor: colors.grabber, alignSelf: 'center' },
  sheetHead: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  closeBtn: { width: 36, height: 36, borderRadius: 18, borderWidth: 1, borderColor: '#E6E0DA', alignItems: 'center', justifyContent: 'center' },
  opt: { flexDirection: 'row', alignItems: 'center', gap: 12, minHeight: 58, paddingHorizontal: 14, borderRadius: 14, borderWidth: 1, borderColor: '#ECE6E0' },
  optOn: { borderWidth: 1.5, borderColor: '#B4514A', backgroundColor: '#FBF0EE' },
  dot: { width: 10, height: 10, borderRadius: 5 },
  end: { height: 52, borderRadius: 14, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8 },
});
