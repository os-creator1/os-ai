import React, { useState } from 'react';
import { api } from '../api';
import { Button, Card, Field, Notice, Row, Screen, T } from '../components/ui';
import { timezone } from '../format';
import { Confirm, Preview } from './ActionForm';

type Answer = {
  reply: string;
  args: Record<string, unknown> | null;
  preview: Preview | null;
  results: { title: string; items: { uid: string | null; title: string; detail: string }[] } | null;
  draft_announcement: { audience: { kind: string; tiers?: string[] } } | null;
};

/** It answers from the platform's records and can propose a preview. It cannot execute anything by itself. */
export function AssistantScreen({ navigation, route }: any) {
  const account: string | undefined = route.params?.account;
  const [text, setText] = useState('');
  const [answer, setAnswer] = useState<Answer | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function ask() {
    setBusy(true);
    setError(null);
    setAnswer(null);
    try {
      setAnswer(await api.request<Answer>('ai/requests', { method: 'POST', body: { request: text.trim(), account: account ?? null, timezone: timezone() } }));
    } catch (e: any) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Screen>
      {route.params?.name ? <T v="sub">About: {route.params.name}</T> : null}
      <Field label="What do you want to know or do?" value={text} onChangeText={setText} multiline />
      <Button title="Ask" onPress={ask} busy={busy} disabled={!text.trim()} />
      {error ? <Notice tone="bad" text={error} /> : null}
      {answer?.reply ? <T>{answer.reply}</T> : null}
      {answer?.results && answer.results.items.length > 0 ? (
        <Card title={answer.results.title}>
          {answer.results.items.map((i, n, all) => (
            <Row key={`${i.uid}-${n}`} label={i.title} sub={i.detail} last={n === all.length - 1}
              onPress={i.uid ? () => navigation.navigate('Account', { uid: i.uid, name: i.title }) : undefined} />
          ))}
        </Card>
      ) : null}
      {answer?.draft_announcement ? (
        <Button title="Write the announcement" onPress={() => navigation.navigate('AnnouncementEdit', { draft: answer.draft_announcement })} />
      ) : null}
      {answer?.preview ? <Confirm preview={answer.preview} args={answer.args ?? {}} onBack={(m) => { setAnswer(null); setError(m ?? null); }} onDone={() => navigation.goBack()} /> : null}
    </Screen>
  );
}
