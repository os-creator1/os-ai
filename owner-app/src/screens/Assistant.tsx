import React, { useState } from 'react';
import { api } from '../api';
import { Button, Field, Notice, Screen, T } from '../components/ui';
import { Confirm, Preview } from './ActionForm';

/** Shown only when the server says an AI engine is connected. It can propose a preview; it cannot execute. */
export function AssistantScreen({ navigation }: any) {
  const [text, setText] = useState('');
  const [answer, setAnswer] = useState<{ reply: string; args: Record<string, unknown> | null; preview: Preview | null } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function ask() {
    setBusy(true);
    setError(null);
    setAnswer(null);
    try {
      setAnswer(await api.request('ai/requests', { method: 'POST', body: { request: text.trim() } }));
    } catch (e: any) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Screen>
      <Field label="What do you want to do?" value={text} onChangeText={setText} multiline />
      <Button title="Prepare" onPress={ask} busy={busy} disabled={!text.trim()} />
      {error ? <Notice tone="bad" text={error} /> : null}
      {answer?.reply ? <T>{answer.reply}</T> : null}
      {answer?.preview ? <Confirm preview={answer.preview} args={answer.args ?? {}} onBack={(m) => { setAnswer(null); setError(m ?? null); }} onDone={() => navigation.goBack()} /> : null}
    </Screen>
  );
}
