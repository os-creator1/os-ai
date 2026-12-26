import React, { useEffect, useState } from 'react';
import { View } from 'react-native';
import { api } from '../api';
import { Badge, Button, Card, Chips, Empty, Field, Notice, Row, Screen, T } from '../components/ui';
import { localDate, when, words } from '../format';
import { useLoad } from '../useLoad';

export function AnnouncementsScreen({ navigation }: any) {
  const load = useLoad<any[]>('announcements');
  return (
    <Screen load={load}>
      <Button title="New announcement" onPress={() => navigation.navigate('AnnouncementEdit', {})} />
      {load.data ? (
        load.data.length === 0 ? <Empty text="No announcements yet." /> : (
          <Card>
            {load.data.map((a, i) => (
              <Row key={a.uid} label={a.title} sub={`${a.channels.map(words).join(', ')} · ${a.publish_at ? when(a.publish_at) : 'not scheduled'}`}
                right={<Badge text={words(a.status)} tone={a.status === 'published' ? 'ok' : a.status === 'scheduled' ? 'warn' : 'neutral'} />}
                onPress={() => navigation.navigate('AnnouncementEdit', { uid: a.uid })} last={i === load.data!.length - 1} />
            ))}
          </Card>
        )
      ) : null}
    </Screen>
  );
}

const KINDS = [
  { value: 'everyone', label: 'Everyone' }, { value: 'tiers', label: 'By plan' }, { value: 'trial', label: 'Trials' },
  { value: 'workspace_owners', label: 'Account owners' }, { value: 'business_owners', label: 'Business owners' },
  { value: 'businesses', label: 'Businesses' }, { value: 'users', label: 'People' },
];
const CHANNELS = ['banner', 'notification', 'email', 'push'];
const PLANS = ['core', 'growth', 'agency'];

type Ref = { uid: string; label: string };

export function AnnouncementEditScreen({ navigation, route }: any) {
  const [uid, setUid] = useState<string | null>(route.params?.uid ?? null);
  const [status, setStatus] = useState('draft');
  const [title, setTitle] = useState('');
  const [body, setBody] = useState('');
  const [severity, setSeverity] = useState('info');
  const [channels, setChannels] = useState<string[]>(['banner']);
  const draft = route.params?.draft;
  const [kind, setKind] = useState(draft?.audience.kind ?? 'everyone');
  const [tiers, setTiers] = useState<string[]>(draft?.audience.tiers ?? []);
  const [refs, setRefs] = useState<Ref[]>([]);
  const [expires, setExpires] = useState('');
  const [delivery, setDelivery] = useState<any[]>([]);
  const [dirty, setDirty] = useState(!route.params?.uid);
  const [reach, setReach] = useState<{ recipients: number; sample: string[] } | null>(null);
  const [message, setMessage] = useState<{ text: string; tone: 'ok' | 'bad' } | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!route.params?.uid) return;
    api.request<any>(`announcements/${route.params.uid}`).then((a) => {
      setTitle(a.title); setBody(a.body); setSeverity(a.severity); setChannels(a.channels); setStatus(a.status);
      setKind(a.audience.kind); setTiers(a.audience.tiers ?? []);
      setRefs((a.audience.refs ?? []).map((r: string) => ({ uid: r, label: r })));
      setExpires(a.expires_at ? localDate(a.expires_at) : '');
      setDelivery(a.delivery ?? []);
    }, (e) => setMessage({ text: e.message, tone: 'bad' }));
  }, [route.params?.uid]);

  const edit = <V,>(set: (v: V) => void) => (v: V) => { set(v); setDirty(true); setReach(null); };
  const toggle = (list: string[], v: string) => (list.includes(v) ? list.filter((x) => x !== v) : [...list, v]);
  const audience = { kind, ...(kind === 'tiers' ? { tiers } : {}), ...(kind === 'users' || kind === 'businesses' ? { refs: refs.map((r) => r.uid) } : {}) };
  const editable = status === 'draft' || status === 'scheduled';

  async function run(work: () => Promise<void>) {
    setBusy(true);
    setMessage(null);
    try {
      await work();
    } catch (e: any) {
      setMessage({ text: e.message, tone: 'bad' });
    } finally {
      setBusy(false);
    }
  }

  const check = () => run(async () => setReach(await api.request('announcements/audience', { method: 'POST', body: { audience } })));

  const save = () => run(async () => {
    const payload = { title, body, severity, channels, audience, expires_at: expires ? new Date(`${expires}T23:59:00`).toISOString() : null };
    const saved = await api.request<any>(uid ? `announcements/${uid}` : 'announcements', { method: uid ? 'PUT' : 'POST', body: payload });
    setUid(saved.uid);
    setStatus(saved.status);
    setDirty(false);
    setMessage({ text: status === 'scheduled' ? 'Saved as a draft. Review and schedule it again; the old schedule is cancelled.' : 'Draft saved. Nothing has been sent.', tone: 'ok' });
  });

  return (
    <Screen>
      {message ? <Notice tone={message.tone} text={message.text} /> : null}
      <Field label="Title" value={title} onChangeText={edit(setTitle)} autoCorrect editable={editable} />
      <Field label="Message" value={body} onChangeText={edit(setBody)} multiline autoCorrect editable={editable} />
      <T v="small">Style</T>
      <Chips options={['info', 'success', 'warning', 'critical'].map((v) => ({ value: v, label: words(v) }))} value={severity} onChange={edit(setSeverity)} />
      <T v="small">Shown as (tap to toggle)</T>
      <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
        {CHANNELS.map((c) => <Button key={c} title={words(c)} kind={channels.includes(c) ? 'primary' : 'secondary'} onPress={() => edit(setChannels)(toggle(channels, c))} />)}
      </View>
      <T v="small">Audience</T>
      <Chips options={KINDS} value={kind} onChange={(v) => { edit(setKind)(v); setRefs([]); }} />
      {kind === 'tiers' ? (
        <View style={{ flexDirection: 'row', gap: 8 }}>
          {PLANS.map((p) => <Button key={p} title={words(p)} kind={tiers.includes(p) ? 'primary' : 'secondary'} onPress={() => edit(setTiers)(toggle(tiers, p))} />)}
        </View>
      ) : null}
      {kind === 'users' || kind === 'businesses' ? <RefPicker kind={kind} refs={refs} onChange={edit(setRefs)} /> : null}
      <Field label="Expires on (YYYY-MM-DD, optional)" value={expires} onChangeText={edit(setExpires)} />

      <Card title="Preview">
        <Row label={title || 'Title'} sub={body || 'Message'} right={<Badge text={words(severity)} tone={severity === 'critical' ? 'bad' : severity === 'warning' ? 'warn' : 'ok'} />} last />
      </Card>

      <Button title="Who receives this?" kind="secondary" onPress={check} busy={busy} />
      {reach ? <Notice tone="neutral" text={`${reach.recipients} recipient(s)${reach.sample.length ? `, including ${reach.sample.join(', ')}` : ''}`} /> : null}
      {editable ? <Button title="Save draft" onPress={save} busy={busy} disabled={!title || !body || channels.length === 0 || !dirty} /> : null}
      {uid ? (
        <Button title={editable ? 'Review and send' : 'Cancel announcement'} kind={editable ? 'primary' : 'danger'} disabled={dirty && editable}
          onPress={() => navigation.navigate('Action', { action: 'owner_announcement', fixed: editable ? { announcement: uid } : { announcement: uid, op: 'cancel' }, subject: title })} />
      ) : null}
      {delivery.length > 0 ? (
        <Card title="Delivery">
          {delivery.map((d, i) => <Row key={d.channel} label={words(d.channel)} value={d.channel === 'push' ? `${d.delivered} of ${d.targeted} people reached` : `${d.delivered} of ${d.targeted} delivered · ${d.acknowledged} dismissed`} last={i === delivery.length - 1} />)}
        </Card>
      ) : null}
      <T v="small">Push reaches only people signed in to the MotionGrove phone app with notifications allowed. Save the draft, then use Review and send to test, send or schedule.</T>
    </Screen>
  );
}

function RefPicker({ kind, refs, onChange }: { kind: string; refs: Ref[]; onChange: (r: Ref[]) => void }) {
  const [term, setTerm] = useState('');
  const [results, setResults] = useState<Ref[]>([]);

  async function search(text: string) {
    setTerm(text);
    if (text.trim().length < 2) return setResults([]);
    const q = encodeURIComponent(text.trim());
    if (kind === 'users') {
      const page = await api.request<any>(`users?q=${q}`).catch(() => ({ items: [] }));
      return setResults(page.items.slice(0, 5).map((u: any) => ({ uid: u.uid, label: u.email })));
    }
    // Businesses are found through their account.
    const page = await api.request<any>(`accounts?q=${q}`).catch(() => ({ items: [] }));
    const details = await Promise.all(page.items.slice(0, 3).map((a: any) => api.request<any>(`accounts/${a.uid}`).catch(() => null)));
    setResults(details.flatMap((d: any) => (d ? d.businesses.map((b: any) => ({ uid: b.uid, label: b.name })) : [])).slice(0, 6));
  }

  return (
    <View style={{ gap: 6 }}>
      <Field label={kind === 'users' ? 'Add a person' : 'Add a business'} value={term} onChangeText={search} autoCapitalize="none" />
      {results.length > 0 ? (
        <Card>{results.map((r) => <Row key={r.uid} label={r.label} onPress={() => { if (!refs.some((x) => x.uid === r.uid)) onChange([...refs, r]); setResults([]); setTerm(''); }} />)}</Card>
      ) : null}
      {refs.length > 0 ? (
        <Card title="Selected (tap to remove)">{refs.map((r) => <Row key={r.uid} label={r.label} onPress={() => onChange(refs.filter((x) => x.uid !== r.uid))} />)}</Card>
      ) : null}
    </View>
  );
}
