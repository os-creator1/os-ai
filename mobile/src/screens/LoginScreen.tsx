import React, { useState } from 'react';
import * as Google from 'expo-auth-session/providers/google';
import * as WebBrowser from 'expo-web-browser';
import { Linking, KeyboardAvoidingView, Platform, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { ApiError } from '../api/client';
import type { TwoFactorChallenge, TwoFactorMethod } from '../api/types';
import { useAuth } from '../auth/AuthContext';
import { forgotPasswordUrl, googleClientIds } from '../config';
import { colors, space } from '../theme';
import { Button } from './ui';

WebBrowser.maybeCompleteAuthSession();

const message = (e: unknown) => (e instanceof ApiError ? e.message : 'Something went wrong.');

// Google sign-in is Android-only until an iOS OAuth client is configured.
const googleConfigured = () => Platform.OS === 'android' && Boolean(googleClientIds().android || googleClientIds().web);

export function LoginScreen() {
  const { signIn } = useAuth();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [challenge, setChallenge] = useState<TwoFactorChallenge | null>(null);

  async function submit() {
    setBusy(true);
    setError(null);
    try {
      const outcome = await signIn(email, password);
      if (outcome.status === 'two_factor') {
        setPassword('');
        setChallenge(outcome.challenge);
      }
    } catch (e) {
      setError(message(e));
    } finally {
      setBusy(false);
    }
  }

  function backToLogin(reason: string | null) {
    setChallenge(null);
    setError(reason);
  }

  return (
    <KeyboardAvoidingView style={s.wrap} behavior="padding">
      <Text style={s.title}>MotionGrove</Text>
      {challenge ? (
        <TwoFactorStep challenge={challenge} onBack={backToLogin} />
      ) : (
        <View style={s.form}>
          <TextInput style={s.input} placeholder="Email" placeholderTextColor={colors.muted} accessibilityLabel="Email" autoCapitalize="none" autoCorrect={false}
            keyboardType="email-address" textContentType="username" value={email} onChangeText={setEmail} />
          <View style={s.pwRow}>
            <TextInput style={[s.input, s.pwInput]} placeholder="Password" placeholderTextColor={colors.muted} accessibilityLabel="Password" secureTextEntry={!showPassword}
              autoCapitalize="none" autoCorrect={false} textContentType="password" value={password} onChangeText={setPassword} onSubmitEditing={submit} />
            <Pressable accessibilityRole="button" accessibilityLabel={showPassword ? 'Hide password' : 'Show password'} onPress={() => setShowPassword((v) => !v)} hitSlop={8} style={s.pwToggle}>
              <Text style={s.pwToggleText}>{showPassword ? 'Hide' : 'Show'}</Text>
            </Pressable>
          </View>
          {error ? <Text style={s.error} accessibilityRole="alert">{error}</Text> : null}
          <Button title={busy ? 'Signing in…' : 'Sign in'} onPress={submit} disabled={busy || !email || !password} />
          <Button title="Forgot password?" variant="plain" onPress={() => { const u = forgotPasswordUrl(); if (u) void Linking.openURL(u); }} disabled={busy} />
          {googleConfigured() ? (
            <GoogleSignIn disabled={busy} onChallenge={(c) => { setPassword(''); setChallenge(c); }} onError={setError} />
          ) : null}
        </View>
      )}
    </KeyboardAvoidingView>
  );
}

/** "Sign in with Google": the system browser returns a Google ID token, which the server verifies; no password is typed or stored. */
function GoogleSignIn({ disabled, onChallenge, onError }: { disabled: boolean; onChallenge: (c: TwoFactorChallenge) => void; onError: (m: string | null) => void }) {
  const { signInWithGoogle } = useAuth();
  const ids = googleClientIds();
  const [request, response, prompt] = Google.useIdTokenAuthRequest({ androidClientId: ids.android, webClientId: ids.web, clientId: ids.web ?? ids.android });
  const [busy, setBusy] = useState(false);

  React.useEffect(() => {
    if (!response) return;
    if (response.type === 'success') {
      const idToken = response.params?.id_token ?? response.authentication?.idToken;
      if (!idToken) { onError('Google did not return a sign-in token.'); return; }
      setBusy(true);
      onError(null);
      signInWithGoogle(idToken)
        .then((outcome) => { if (outcome.status === 'two_factor') onChallenge(outcome.challenge); })
        .catch((e) => onError(message(e)))
        .finally(() => setBusy(false));
    } else if (response.type === 'error') {
      onError('Google sign-in failed. Try again.');
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [response]);

  return <Button title={busy ? 'Signing in…' : 'Sign in with Google'} variant="plain" onPress={() => { onError(null); void prompt(); }} disabled={disabled || busy || !request} />;
}

/** Second sign-in step for a two-factor account: the 6-digit code sent by email/SMS, or one of the backup codes. */
function TwoFactorStep({ challenge, onBack }: { challenge: TwoFactorChallenge; onBack: (reason: string | null) => void }) {
  const { completeTwoFactor, resendTwoFactor } = useAuth();
  const [method, setMethod] = useState<TwoFactorMethod>('code');
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const backupAllowed = challenge.methods.includes('backup_code');
  const ready = /^\d{6}$/.test(code);

  function failed(e: unknown) {
    // The challenge is gone (expired, used up, account disabled): only a fresh sign-in can continue.
    if (e instanceof ApiError && e.code === 'two_factor_challenge_invalid') {
      onBack(e.message);
      return;
    }
    setCode('');
    setError(message(e));
  }

  async function verify() {
    if (!ready || busy) return;
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      await completeTwoFactor(challenge, code, method);
    } catch (e) {
      failed(e);
    } finally {
      setBusy(false);
    }
  }

  async function resend() {
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      await resendTwoFactor(challenge);
      setCode('');
      setNotice('A new code is on its way. The previous code no longer works.');
    } catch (e) {
      failed(e);
    } finally {
      setBusy(false);
    }
  }

  function switchMethod() {
    setMethod((m) => (m === 'code' ? 'backup_code' : 'code'));
    setCode('');
    setError(null);
    setNotice(null);
  }

  const isBackup = method === 'backup_code';

  return (
    <View style={s.form}>
      <Text style={s.heading} accessibilityRole="header">Two-step verification</Text>
      <Text style={s.body}>
        {isBackup
          ? 'Enter one of your 6-digit backup codes. Each backup code works once.'
          : 'Enter the 6-digit code we sent to your email or phone. It expires in 10 minutes.'}
      </Text>
      <TextInput
        style={[s.input, s.code]}
        placeholder="123456" placeholderTextColor={colors.muted}
        accessibilityLabel={isBackup ? 'Backup code' : 'Verification code'}
        keyboardType="number-pad"
        inputMode="numeric"
        textContentType="oneTimeCode"
        autoComplete={isBackup ? 'off' : 'one-time-code'}
        maxLength={6}
        autoFocus
        value={code}
        onChangeText={(t) => setCode(t.replace(/\D/g, '').slice(0, 6))}
        onSubmitEditing={verify}
      />
      {error ? <Text style={s.error} accessibilityRole="alert">{error}</Text> : null}
      {notice ? <Text style={s.body} accessibilityLiveRegion="polite">{notice}</Text> : null}
      <Button title={busy ? 'Verifying…' : 'Verify'} onPress={verify} disabled={busy || !ready} />
      {!isBackup ? <Button title="Send a new code" variant="plain" onPress={resend} disabled={busy} /> : null}
      {backupAllowed ? (
        <Button title={isBackup ? 'Use the code we sent instead' : 'Use a backup code'} variant="plain" onPress={switchMethod} disabled={busy} />
      ) : null}
      <Button title="Back to sign in" variant="plain" onPress={() => onBack(null)} disabled={busy} />
    </View>
  );
}

const s = StyleSheet.create({
  wrap: { flex: 1, justifyContent: 'center', padding: space.lg, backgroundColor: colors.bg },
  title: { fontSize: 32, fontWeight: '700', color: colors.brand, textAlign: 'center', marginBottom: space.lg },
  form: { gap: space.md },
  heading: { fontSize: 20, fontWeight: '600', color: colors.text },
  body: { color: colors.muted, fontSize: 15 },
  input: { backgroundColor: colors.card, borderColor: colors.line, borderWidth: 1, borderRadius: 10, padding: 12, fontSize: 16, color: colors.text },
  pwRow: { justifyContent: 'center' },
  pwInput: { paddingRight: 64 },
  pwToggle: { position: 'absolute', right: 14, paddingVertical: 6 },
  pwToggleText: { color: colors.brand, fontWeight: '600', fontSize: 15 },
  code: { fontSize: 22, letterSpacing: 6, textAlign: 'center' },
  error: { color: colors.danger },
});
