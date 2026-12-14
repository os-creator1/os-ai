import React, { useCallback, useEffect, useState } from 'react';
import { Alert, ScrollView, StyleSheet, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { Deal } from '../api/opportunities';
import { useAuth } from '../auth/AuthContext';
import { Banner, Button, Chip, ErrorState, ListGroup, ListRow, NavBar, Pill, SkeletonList, Text, TextField } from '../components';
import { listStamp } from '../format/time';
import type { RootStack } from '../navigation/types';
import { colors, space } from '../theme';
import { useBottomInset } from '../theme/insets';

/** Opportunity detail (design "Opportunity"): real deal, stage moves and won/lost/reopen through the same rules as the web board. */
export function OpportunityDetailScreen({ navigation, route }: NativeStackScreenProps<RootStack, 'OpportunityDetail'>) {
  const bottom = useBottomInset();
  const { api, scope } = useAuth();
  const { uid } = route.params;
  const [deal, setDeal] = useState<Deal | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [editing, setEditing] = useState(false);
  const [title, setTitle] = useState('');
  const [value, setValue] = useState('');

  const load = useCallback(async () => {
    if (!scope) return;
    setError(null);
    try { const d = await api.deal(scope, uid); setDeal(d); setTitle(d.title); setValue(d.value_input); }
    catch (e) { setError(e instanceof Error ? e.message : 'Could not load this opportunity.'); }
  }, [api, scope, uid]);
  useEffect(() => { void load(); }, [load]);

  const run = async (fn: () => Promise<Deal>) => {
    setBusy(true); setNotice(null);
    try { const d = await fn(); setDeal(d); setTitle(d.title); setValue(d.value_input); setEditing(false); }
    catch (e) {
      setNotice(e instanceof Error ? e.message : 'That did not go through.');
      if ((e as { code?: string }).code === 'stage_conflict') void load();
    } finally { setBusy(false); }
  };

  const lost = () => Alert.alert('Mark as lost?', 'You can reopen it later.', [{ text: 'Keep open', style: 'cancel' }, { text: 'Mark lost', style: 'destructive', onPress: () => void run(() => api.dealAction(scope!, uid, 'lost')) }]);

  return (
    <View testID="opportunity-detail" style={s.wrap}>
      <NavBar title="Opportunity" onLeft={() => navigation.goBack()} right={deal ? { label: editing ? 'Save' : 'Edit', disabled: busy || (editing && !title.trim()), onPress: () => (editing ? void run(() => api.updateDeal(scope!, uid, { title: title.trim(), value: value.trim() || undefined })) : setEditing(true)) } : undefined} />
      {error ? <ErrorState message={error} onRetry={() => void load()} /> : !deal ? <SkeletonList rows={4} /> : (
        <ScrollView contentContainerStyle={[s.content, { paddingBottom: space.xl + bottom }]} keyboardShouldPersistTaps="handled">
          {notice ? <Banner tone="error" title="Not saved" message={notice} testID="deal-notice" /> : null}
          {editing ? (<>
            <TextField label="Title" value={title} onChangeText={setTitle} />
            <TextField label={`Value${deal.currency ? ` (${deal.currency})` : ''}`} value={value} onChangeText={setValue} keyboardType="decimal-pad" />
          </>) : (
            <View style={{ gap: space.xs, alignItems: 'flex-start' }}>
              <Text variant="title">{deal.title}</Text>
              <View style={s.row}>{deal.value ? <Text variant="headline">{deal.value}</Text> : null}<Pill label={deal.status === 'open' ? 'Open' : deal.status === 'won' ? 'Won' : 'Lost'} tone={deal.status === 'open' ? 'info' : deal.status === 'won' ? 'success' : 'danger'} /></View>
              {deal.lost_reason ? <Text size={14} color={colors.textSecondary}>Reason: {deal.lost_reason}</Text> : null}
            </View>
          )}

          <ListGroup>
            {deal.contact ? <ListRow icon={{ name: 'user' }} title={deal.contact.name ?? deal.contact.phone} subtitle={deal.contact.name ? deal.contact.phone : undefined} chevron onPress={() => navigation.navigate('ContactProfile', { uid: deal.contact!.uid })} /> : null}
            <ListRow icon={{ name: 'layers' }} title={deal.pipeline?.name ?? 'Pipeline'} subtitle={`In ${deal.stage?.name ?? 'unknown stage'}${deal.stage_entered_at ? ` since ${listStamp(deal.stage_entered_at)}` : ''}`} />
          </ListGroup>

          {deal.status === 'open' ? (<>
            <Text size={12} weight="700" color={colors.textSecondary} style={{ letterSpacing: 0.6 }}>MOVE TO STAGE</Text>
            <View style={s.chips}>{deal.stages.map((st) => (
              <Chip key={st.uid} label={st.name} selected={st.uid === deal.stage?.uid} onPress={() => { if (st.uid !== deal.stage?.uid && !busy) void run(() => api.moveDeal(scope!, uid, st.uid, deal.stage?.uid)); }} />
            ))}</View>
            <View style={s.row}>
              <Button title="Mark won" onPress={() => void run(() => api.dealAction(scope!, uid, 'won'))} disabled={busy} style={{ flex: 1 }} />
              <Button title="Mark lost" variant="secondary" onPress={lost} disabled={busy} style={{ flex: 1 }} />
            </View>
          </>) : <Button title="Reopen" variant="secondary" onPress={() => void run(() => api.dealAction(scope!, uid, 'reopen'))} loading={busy} />}

          {deal.history.length > 0 ? (<>
            <Text size={12} weight="700" color={colors.textSecondary} style={{ letterSpacing: 0.6 }}>HISTORY</Text>
            <ListGroup>{deal.history.map((h, i) => (
              <ListRow key={i} title={h.to_stage && h.from_stage ? `${h.from_stage} → ${h.to_stage}` : h.event.replace(/_/g, ' ')} subtitle={`${h.actor ?? 'System'} · ${listStamp(h.at)}`} />
            ))}</ListGroup>
          </>) : null}
        </ScrollView>
      )}
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  content: { padding: space.md, gap: space.md, paddingBottom: space.xl * 2 },
  row: { flexDirection: 'row', alignItems: 'center', gap: space.sm },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: space.sm },
});
