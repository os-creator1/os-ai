import * as Crypto from 'expo-crypto';
import React, { useEffect, useState } from 'react';
import { View } from 'react-native';
import { api, ApiError, query } from '../api';
import { actionSpecs, buildArgs, FieldSpec } from '../actions';
import { Button, Card, Chips, Field, Notice, Row, Screen, T } from '../components/ui';
import { timezone } from '../format';

export type Preview = { action: string; title: string; lines: { label: string; value: string }[]; warnings: string[]; requires_step_up: boolean; fingerprint: string; proposal?: { uid: string; token: string } };

export function ActionScreen({ navigation, route }: any) {
  const { action, fixed = {}, defaults = {}, subject, quick } = route.params;
  const spec = actionSpecs[action];
  const [values, setValues] = useState<Record<string, string>>(() => Object.fromEntries(Object.entries(defaults).map(([k, v]) => [k, String(v)])));
  const [confirm, setConfirm] = useState<{ preview: Preview; args: Record<string, unknown> } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  if (!spec) return <Screen><Notice tone="bad" text="This version of the app does not know that action." /></Screen>;

  async function review() {
    const { args, missing } = buildArgs(spec, values, action === 'owner_set_trial' ? { ...fixed, timezone: timezone() } : fixed);
    if (missing) return setError(`Fill in: ${missing}`);
    setBusy(true);
    setError(null);
    try {
      const preview = await api.request<Preview>(`actions/${action}/preview`, { method: 'POST', body: { args } });
      setConfirm({ preview, args });
    } catch (e: any) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }

  // A shortcut with nothing left to fill in goes straight to its preview. Nothing is changed by previewing.
  const autoReview = quick && spec && spec.fields.every((f) => f.optional || fixed[f.name] !== undefined || values[f.name]);
  useEffect(() => {
    if (autoReview) review();
  }, []);

  return (
    <Screen>
      {subject ? <T v="title">{subject}</T> : null}
      {error ? <Notice tone="bad" text={error} /> : null}
      {confirm ? (
        <Confirm preview={confirm.preview} args={confirm.args} onBack={(message) => { setConfirm(null); setError(message ?? null); }} onDone={() => navigation.goBack()} />
      ) : (
        <>
          {spec.fields.filter((f) => fixed[f.name] === undefined).map((f) => <FieldInput key={f.name} field={f} value={values[f.name] ?? ''} onChange={(v) => setValues((s) => ({ ...s, [f.name]: v }))} />)}
          <Button title="Review" onPress={review} busy={busy} />
          <T v="small">Nothing changes until you confirm the preview.</T>
        </>
      )}
    </Screen>
  );
}

/**
 * The preview the server built, then an explicit confirmation. One idempotency key per preview: tapping twice or
 * retrying after a dropped connection cannot apply the change twice.
 */
export function Confirm({ preview, args, onBack, onDone }: { preview: Preview; args: Record<string, unknown>; onBack: (message?: string) => void; onDone: () => void }) {
  const [key] = useState(() => Crypto.randomUUID());
  const [password, setPassword] = useState('');
  const [askPassword, setAskPassword] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function apply() {
    setBusy(true);
    setError(null);
    try {
      if (askPassword) {
        await api.request('auth/step-up', { method: 'POST', body: { password } });
        setPassword('');
        setAskPassword(false);
      }
      // A proposal is Grove's own single-use confirmation; otherwise the preview fingerprint and idempotency key.
      const result = preview.proposal
        ? await api.request<{ message: string }>(`ai/proposals/${preview.proposal.uid}/confirm`, { method: 'POST', body: { token: preview.proposal.token } })
        : await api.request<{ message: string }>(`actions/${preview.action}/execute`, {
          method: 'POST',
          body: { args, fingerprint: preview.fingerprint, idempotency_key: key },
        });
      setDone(result.message);
    } catch (e: any) {
      if (e instanceof ApiError && e.code === 'step_up_required') setAskPassword(true);
      else if (e instanceof ApiError && e.code === 'stale_preview') onBack(e.message);
      else setError(e.message);
    } finally {
      setBusy(false);
    }
  }

  if (done) {
    return (
      <>
        <Notice tone="ok" text={done} />
        <Button title="Done" onPress={onDone} />
      </>
    );
  }

  return (
    <>
      <Card title="Preview">
        <Row label={preview.title} />
        {preview.lines.map((l, i) => <Row key={i} label={l.label} sub={l.value} last={i === preview.lines.length - 1} />)}
      </Card>
      {preview.warnings.map((w) => <Notice key={w} text={w} />)}
      {askPassword ? <Field label="Your password, to confirm" value={password} onChangeText={setPassword} secureTextEntry autoCapitalize="none" /> : null}
      {error ? <Notice tone="bad" text={error} /> : null}
      <Button title="Confirm" onPress={apply} busy={busy} disabled={askPassword && !password} />
      <Button title="Back" kind="secondary" onPress={() => onBack()} disabled={busy} />
    </>
  );
}

function FieldInput({ field, value, onChange }: { field: FieldSpec; value: string; onChange: (v: string) => void }) {
  if (field.type === 'choice') {
    return (
      <View style={{ gap: 6 }}>
        <T v="small">{field.label}</T>
        <Chips options={field.options} value={value} onChange={(v) => onChange(v === value && field.optional ? '' : v)} />
      </View>
    );
  }
  if (field.type === 'account') return <AccountPicker label={field.label} value={value} onChange={onChange} />;
  if (field.type === 'when') return <Field label={`${field.label} (YYYY-MM-DD HH:MM, your time)`} value={value} onChangeText={onChange} />;
  return <Field label={field.label} value={value} onChangeText={onChange} multiline={field.type === 'reason'} keyboardType={field.type === 'number' ? 'numbers-and-punctuation' : 'default'} />;
}

function AccountPicker({ label, value, onChange }: { label: string; value: string; onChange: (uid: string) => void }) {
  const [term, setTerm] = useState('');
  const [results, setResults] = useState<any[]>([]);
  const [chosen, setChosen] = useState('');
  async function search(text: string) {
    setTerm(text);
    if (text.trim().length < 2) return setResults([]);
    const page = await api.request<any>(`accounts${query({ q: text.trim(), filter: 'agencies' })}`).catch(() => ({ items: [] }));
    setResults(page.items.slice(0, 5));
  }
  return (
    <View style={{ gap: 6 }}>
      <Field label={label} value={term} onChangeText={search} />
      {value ? <Notice tone="ok" text={`Selected: ${chosen}`} /> : null}
      {results.length > 0 ? (
        <Card>
          {results.map((r) => <Row key={r.uid} label={r.name} sub={r.owner.email} onPress={() => { onChange(r.uid); setChosen(r.name); setResults([]); setTerm(''); }} />)}
        </Card>
      ) : null}
    </View>
  );
}
