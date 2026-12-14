import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { Platform } from 'react-native';
import Constants from 'expo-constants';
import { createApi, type Api } from '../api/client';
import type { Business, LoginResult, Me, Scope, TwoFactorChallenge, TwoFactorMethod } from '../api/types';
import { apiBaseUrl, assertSecureOrigin } from '../config';
import { registerForPush } from '../notifications/registerDevice';
import { disableNativeCalls } from '../calling/native/register';
import * as store from './storage';

type State = {
  ready: boolean;
  restoreError: string | null;
  retryRestore: () => Promise<void>;
  discardStoredSession: () => Promise<void>;
  signedIn: boolean;
  me: Me | null;
  scope: Scope | null;
  business: Business | null;
  api: Api;
  /** Resolves to a challenge when the account uses two-factor sign-in (no session yet); otherwise signs in. */
  signIn: (email: string, password: string) => Promise<SignInOutcome>;
  signInWithGoogle: (idToken: string) => Promise<SignInOutcome>;
  /** Second step: exchanges the challenge and a code (emailed/SMS, or a backup code) for the session. */
  completeTwoFactor: (challenge: TwoFactorChallenge, code: string, method?: TwoFactorMethod) => Promise<void>;
  resendTwoFactor: (challenge: TwoFactorChallenge) => Promise<void>;
  signOut: () => Promise<void>;
  selectBusiness: (b: Business) => Promise<void>;
  clearBusiness: () => Promise<void>;
  /** Re-asks the SERVER which Businesses this person may open right now (used before honouring a notification tap). */
  refreshAccess: () => Promise<Me | null>;
};

export type SignInOutcome = { status: 'signed_in' } | { status: 'two_factor'; challenge: TwoFactorChallenge };

const isChallenge = (r: LoginResult | TwoFactorChallenge): r is TwoFactorChallenge =>
  (r as TwoFactorChallenge).two_factor_required === true;

const Ctx = createContext<State | null>(null);
export const useAuth = () => {
  const v = useContext(Ctx);
  if (!v) throw new Error('useAuth outside AuthProvider');
  return v;
};

export function AuthProvider({ children, apiOverride }: { children: React.ReactNode; apiOverride?: Api }) {
  const tokenRef = useRef<string | null>(null);
  // Bumped on every sign-in and every wipe (sign-out, 401, lock). A request that started under an earlier session must
  // not apply its result to a later one.
  const sessionEpoch = useRef(0);
  const [ready, setReady] = useState(false);
  const [restoreError, setRestoreError] = useState<string | null>(null);
  const [me, setMe] = useState<Me | null>(null);
  const [scope, setScope] = useState<Scope | null>(null);

  const wipe = useCallback(async () => {
    sessionEpoch.current++;
    tokenRef.current = null;
    setMe(null);
    setScope(null);
    setRestoreError(null);
    await store.clearSession();
    await disableNativeCalls().catch(() => undefined); // nothing of the previous account may keep ringing this phone
  }, []);

  const api = useMemo<Api>(() => {
    if (apiOverride) return apiOverride;
    const base = apiBaseUrl();
    return createApi({ baseUrl: base, getToken: () => tokenRef.current, onUnauthorized: () => { void wipe(); } });
  }, [apiOverride, wipe]);

  const hydrate = useCallback(async () => {
    const next = await api.me();
    setMe(next);
    // Restore the last business only if the server still lists it for this person.
    const saved = await store.loadScope();
    if (saved && next.businesses.some((b) => b.business_uid === saved.businessUid && b.workspace_uid === saved.workspaceUid)) setScope(saved);
    void registerForPush(api, Constants.expoConfig?.version).catch(() => undefined);
  }, [api]);

  const retryRestore = useCallback(async () => {
    setRestoreError(null);

    try {
      if (!apiOverride) assertSecureOrigin(apiBaseUrl());
      const saved = await store.loadSession();

      if (saved) {
        tokenRef.current = saved.token;
        await hydrate();
      } else {
        tokenRef.current = null;
        setScope(null);
        setMe(null);
      }
    } catch (error) {
      // The API's 401 handler also clears the token. Keep that behavior for
      // genuine revocations/expired credentials, including test API overrides.
      if (error instanceof Error && 'status' in error && error.status === 401) {
        await wipe();
      } else {
        // A timeout, offline startup, or server 5xx is NOT a logout. Keep
        // SecureStore untouched and show a retry state instead of Login.
        setRestoreError('Could not connect to MotionGrove. Check your connection and try again.');
      }
    } finally {
      setReady(true);
    }
  }, [apiOverride, hydrate, wipe]);

  useEffect(() => {
    void retryRestore();
  }, [retryRestore]);

  const adopt = useCallback(async (res: LoginResult) => {
    sessionEpoch.current++;
    tokenRef.current = res.token;
    await store.saveSession(res.token, res.expires_at);
    await hydrate();
  }, [hydrate]);

  const signIn = useCallback(async (email: string, password: string): Promise<SignInOutcome> => {
    const res = await api.login(email.trim(), password, {
      installation_id: await store.installationId(),
      platform: Platform.OS === 'ios' ? 'ios' : 'android',
      name: Constants.deviceName ?? undefined,
      app_version: Constants.expoConfig?.version,
    });
    // The challenge is held only in the login screen's memory, never persisted: leaving the screen abandons it.
    if (isChallenge(res)) return { status: 'two_factor', challenge: res };
    await adopt(res);
    return { status: 'signed_in' };
  }, [api, adopt]);

  const signInWithGoogle = useCallback(async (idToken: string): Promise<SignInOutcome> => {
    const res = await api.loginWithGoogle(idToken, {
      installation_id: await store.installationId(),
      platform: Platform.OS === 'ios' ? 'ios' : 'android',
      name: Constants.deviceName ?? undefined,
      app_version: Constants.expoConfig?.version,
    });
    if (isChallenge(res)) return { status: 'two_factor', challenge: res };
    await adopt(res);
    return { status: 'signed_in' };
  }, [api, adopt]);

  const completeTwoFactor = useCallback(async (challenge: TwoFactorChallenge, code: string, method: TwoFactorMethod = 'code') => {
    await adopt(await api.verifyTwoFactor(challenge.challenge, code.trim(), method));
  }, [api, adopt]);

  const resendTwoFactor = useCallback(async (challenge: TwoFactorChallenge) => {
    await api.resendTwoFactor(challenge.challenge);
  }, [api]);

  const signOut = useCallback(async () => {
    try { await api.logout(); } catch { /* the token is dropped locally either way */ }
    await wipe();
  }, [api, wipe]);

  const selectBusiness = useCallback(async (b: Business) => {
    const next = { workspaceUid: b.workspace_uid, businessUid: b.business_uid };
    setScope(next);
    await store.saveScope(next);
  }, []);

  const clearBusiness = useCallback(async () => { setScope(null); }, []);

  const refreshAccess = useCallback(async (): Promise<Me | null> => {
    const epoch = sessionEpoch.current;
    try {
      const next = await api.me();
      // Signed out (or a different account signed in) while this was in flight: discard, never resurrect the old session.
      if (epoch !== sessionEpoch.current) return null;
      setMe(next);
      // A Business that is no longer listed must stop being the active scope immediately.
      setScope((cur) => (cur && next.businesses.some((b) => b.business_uid === cur.businessUid && b.workspace_uid === cur.workspaceUid) ? cur : null));
      return next;
    } catch {
      return null;
    }
  }, [api]);

  const business = me?.businesses.find((b) => scope && b.business_uid === scope.businessUid && b.workspace_uid === scope.workspaceUid) ?? null;

  const value: State = {
    ready, restoreError, retryRestore, discardStoredSession: wipe,
    signedIn: me !== null, me, scope, business, api, signIn, signInWithGoogle, completeTwoFactor, resendTwoFactor, signOut, selectBusiness, clearBusiness, refreshAccess,
  };
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}
