import * as Crypto from 'expo-crypto';
import * as Device from 'expo-device';
import * as Notifications from 'expo-notifications';
import React, { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import { Alert, AppState, Platform } from 'react-native';
import { api } from './api';
import { unlock as unlockDevice } from './lock';

export type Phase = 'starting' | 'signed_out' | 'locked' | 'ready';

/** How long the app may sit in the background before the biometric lock returns. */
export const LOCK_AFTER_MS = 30_000;

type Ctx = {
  phase: Phase;
  problem: string | null;
  signIn: (email: string, password: string, code: string) => Promise<void>;
  unlock: () => Promise<void>;
  signOut: () => Promise<void>;
};

const SessionContext = createContext<Ctx>(null as unknown as Ctx);
export const useSession = () => useContext(SessionContext);

export function SessionProvider({ children }: { children: React.ReactNode }) {
  const [phase, setPhase] = useState<Phase>('starting');
  const [problem, setProblem] = useState<string | null>(null);
  const hiddenAt = useRef<number | null>(null);

  useEffect(() => {
    api.onSignedOut = () => setPhase('signed_out');
    api.hasSession().then((has) => setPhase(has ? 'locked' : 'signed_out')).catch(() => setPhase('signed_out'));
  }, []);

  useEffect(() => {
    const sub = AppState.addEventListener('change', (state) => {
      if (state !== 'active') {
        hiddenAt.current ??= Date.now();
        return;
      }
      if (hiddenAt.current !== null && Date.now() - hiddenAt.current > LOCK_AFTER_MS) {
        setPhase((p) => (p === 'ready' ? 'locked' : p));
      }
      hiddenAt.current = null;
    });
    return () => sub.remove();
  }, []);

  const unlock = useCallback(async () => {
    setProblem(null);
    const result = await unlockDevice();
    if (result === 'ok') setPhase('ready');
    else if (result === 'no_screen_lock') setProblem('Set up a screen lock or fingerprint on this phone to use the app.');
  }, []);

  const signIn = useCallback(async (email: string, password: string, code: string) => {
    // Checked before the server registers the device, so an unprotected phone never gets a session.
    const check = await unlockDevice();
    if (check === 'no_screen_lock') throw new Error('Set up a screen lock or fingerprint on this phone first.');
    if (check !== 'ok') throw new Error('Unlock the phone to continue.');
    await api.enroll({
      email: email.trim(),
      password,
      code: code.trim().toUpperCase(),
      device: {
        installation_id: await api.installationId(() => Crypto.randomUUID()),
        platform: Platform.OS === 'ios' ? 'ios' : 'android',
        name: Device.deviceName ?? Device.modelName ?? 'Phone',
        app_version: '1.0.0',
      },
    });
    setPhase('ready');
  }, []);

  const signOut = useCallback(async () => {
    // Also asks the push service to drop this phone. Needs a connection, like telling the server does.
    await Notifications.unregisterForNotificationsAsync().catch(() => {});
    await api.logout().catch((error: unknown) => {
      // 401: the server has already ended the session. Anything else may have left it active.
      if ((error as { status?: number })?.status !== 401) {
        Alert.alert('Signed out on this phone only', 'The server did not confirm it, so it may still list this phone and keep sending it alerts. Revoke it under Registered devices on another phone, or on the server with owner-app:access revoke-device.');
      }
    });
  }, []);

  return <SessionContext.Provider value={{ phase, problem, signIn, unlock, signOut }}>{children}</SessionContext.Provider>;
}
