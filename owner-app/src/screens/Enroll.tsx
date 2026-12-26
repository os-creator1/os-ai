import React, { useState } from 'react';
import { apiOrigin } from '../api';
import { Button, Field, Notice, Screen, T } from '../components/ui';
import { useSession } from '../session';

export function EnrollScreen() {
  const { signIn } = useSession();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function submit() {
    setBusy(true);
    setError(null);
    try {
      await signIn(email, password, code);
    } catch (e: any) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Screen>
      <T v="big" style={{ marginTop: 48 }}>MotionGrove Owner</T>
      <T v="sub">Register this phone. You need your administrator password and a one-time code made on the server with: php artisan owner-app:access code your@email</T>
      {error ? <Notice tone="bad" text={error} /> : null}
      <Field label="Email" value={email} onChangeText={setEmail} autoCapitalize="none" keyboardType="email-address" autoComplete="email" />
      <Field label="Password" value={password} onChangeText={setPassword} secureTextEntry autoCapitalize="none" />
      <Field label="One-time code" value={code} onChangeText={setCode} autoCapitalize="characters" placeholder="XXXX-XXXX-XXXX" />
      <Button title="Register this phone" onPress={submit} busy={busy} disabled={!email || !password || !code} />
      <T v="small">Server: {apiOrigin || 'not configured in this build'}</T>
    </Screen>
  );
}

export function LockScreen() {
  const { unlock, signOut, problem } = useSession();
  React.useEffect(() => { unlock(); }, [unlock]);
  return (
    <Screen>
      <T v="big" style={{ marginTop: 96, textAlign: 'center' }}>Locked</T>
      {problem ? <Notice text={problem} /> : null}
      <Button title="Unlock" onPress={unlock} />
      <Button title="Sign out of this phone" kind="secondary" onPress={signOut} />
    </Screen>
  );
}
