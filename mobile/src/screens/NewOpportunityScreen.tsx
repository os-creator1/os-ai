import React, { useEffect, useState } from 'react';
import { KeyboardAvoidingView, Pressable, ScrollView, StyleSheet, View } from 'react-native';
import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { Pipeline } from '../api/opportunities';
import type { ContactHit } from '../api/types';
import { useAuth } from '../auth/AuthContext';
import { Banner, Button, Chip, NavBar, SearchField, Text, TextField } from '../components';
import type { RootStack } from '../navigation/types';
import { colors, radius, space } from '../theme';
import { useBottomInset } from '../theme/insets';

/** New opportunity (design "New opportunity"): a real contact, a real pipeline and stage, an optional value. */
export function NewOpportunityScreen({ navigation, route }: NativeStackScreenProps<RootStack, 'NewOpportunity'>) {
  const bottom = useBottomInset();
  const { api, scope } = useAuth();
  const [pipelines, setPipelines] = useState<Pipeline[]>([]);
  const [pipelineUid, setPipelineUid] = useState<string | null>(route.params?.pipelineUid ?? null);
  const [stageUid, setStageUid] = useState<string | null>(null);
  const [title, setTitle] = useState('');
  const [value, setValue] = useState('');
  const [search, setSearch] = useState('');
  const [hits, setHits] = useState<ContactHit[]>([]);
  const [contact, setContact] = useState<ContactHit | null>(route.params?.contact ?? null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!scope) return;
    api.pipelines(scope).then((p) => { setPipelines(p); setPipelineUid((cur) => cur ?? p[0]?.uid ?? null); }).catch((e) => setError(e instanceof Error ? e.message : 'Could not load pipelines.'));
  }, [api, scope]);

  useEffect(() => {
    if (!scope || contact || search.trim().length < 2) { setHits([]); return; }
    const t = setTimeout(() => { api.searchContacts(scope, search.trim()).then(setHits).catch(() => setHits([])); }, 250);
    return () => clearTimeout(t);
  }, [api, scope, search, contact]);

  const pipeline = pipelines.find((p) => p.uid === pipelineUid);
  const ready = !!scope && !!pipeline && !!contact && title.trim().length > 0 && !busy;
  const save = async () => {
    if (!ready || !scope) return;
    setBusy(true); setError(null);
    try {
      const d = await api.createDeal(scope, { title: title.trim(), contact_uid: contact!.uid, pipeline_uid: pipeline!.uid, stage_uid: stageUid ?? undefined, value: value.trim() || undefined });
      navigation.replace('OpportunityDetail', { uid: d.uid });
    } catch (e) { setError(e instanceof Error ? e.message : 'Could not create the opportunity.'); } finally { setBusy(false); }
  };

  return (
    <KeyboardAvoidingView style={s.wrap} behavior="padding" testID="new-opportunity-screen">
      <NavBar title="New opportunity" left="close" onLeft={() => navigation.goBack()} right={{ label: 'Create', onPress: () => void save(), disabled: !ready }} />
      <ScrollView contentContainerStyle={[s.content, { paddingBottom: space.xl + bottom }]} keyboardShouldPersistTaps="handled">
        {error ? <Banner tone="error" title="Not created" message={error} testID="deal-error" /> : null}
        <TextField label="Title" value={title} onChangeText={setTitle} placeholder="e.g. Corporate gala booth" maxLength={150} />
        <TextField label="Value (optional)" value={value} onChangeText={setValue} keyboardType="decimal-pad" placeholder="0.00" />
        <Text size={12} weight="700" color={colors.textSecondary} style={s.label}>CONTACT</Text>
        {contact ? (
          <Pressable accessibilityRole="button" accessibilityLabel="Change contact" onPress={() => { setContact(null); setSearch(''); }} style={s.picked}>
            <Text weight="600">{contact.name || contact.phone}</Text><Text size={13} color={colors.brandPressed}>Change</Text>
          </Pressable>
        ) : (<>
          <SearchField placeholder="Search contacts" value={search} onChangeText={setSearch} accessibilityLabel="Search contacts" />
          {hits.map((h) => <Pressable key={h.uid} accessibilityRole="button" onPress={() => setContact(h)} style={s.hit}><Text weight="600">{h.name || h.phone}</Text>{h.name ? <Text size={13} color={colors.textSecondary}>{h.phone}</Text> : null}</Pressable>)}
        </>)}
        {pipelines.length > 1 ? (<><Text size={12} weight="700" color={colors.textSecondary} style={s.label}>PIPELINE</Text>
          <View style={s.chips}>{pipelines.map((p) => <Chip key={p.uid} label={p.name} selected={p.uid === pipelineUid} onPress={() => { setPipelineUid(p.uid); setStageUid(null); }} />)}</View></>) : null}
        {pipeline ? (<><Text size={12} weight="700" color={colors.textSecondary} style={s.label}>STAGE</Text>
          <View style={s.chips}>{pipeline.stages.map((st, i) => <Chip key={st.uid} label={st.name} selected={stageUid ? st.uid === stageUid : i === 0} onPress={() => setStageUid(st.uid)} />)}</View></>) : null}
        <Button title="Create opportunity" onPress={() => void save()} disabled={!ready} loading={busy} />
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.background },
  content: { padding: space.md, gap: space.sm, paddingBottom: space.xl * 2 },
  label: { marginTop: space.sm, letterSpacing: 0.6 },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: space.sm },
  picked: { minHeight: 48, flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', padding: space.md, backgroundColor: colors.surface, borderRadius: radius.md, borderWidth: 1, borderColor: colors.borderSoft },
  hit: { minHeight: 52, justifyContent: 'center', paddingHorizontal: space.md, backgroundColor: colors.surface, borderRadius: radius.md },
});
