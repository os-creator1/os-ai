import { Platform } from 'react-native';
import type { Api } from '../../api/client';
import * as store from '../../auth/storage';
import { getNativeController } from './bootstrap';
import { ensureMicPermission, getWakeToken, setupCallScreen } from './platform';
import { maybeOfferCallSetup } from './accountSetup';
import { selfClearContext, selfManagedCalls, selfSetContext } from './androidSelf';
import { setNativeToken } from './token';
import { sanitizeLineError, setLineDiag } from '../lineDiagnostics';

/**
 * Turns native incoming calls on for the signed-in person's selected Business: remembers what a wake-up needs to verify a call,
 * asks for the microphone now (a lock-screen answer cannot prompt), and registers this phone's OS wake-up address with the server.
 * Safe to call repeatedly (every start, every Business switch): it refreshes the same registration.
 */
export async function enableNativeCalls(api: Api, scope: { workspaceUid: string; businessUid: string }, businessName: string | null): Promise<boolean> {
  if (Platform.OS === 'web') return false;
  await store.saveNativeContext({ ...scope, businessName });
  await setupCallScreen();
  if (Platform.OS === 'android' && selfManagedCalls()) {
    // Native remembers the Business (a call can name it before JavaScript runs) and that calling is on. The standard permission prompts
    // are shown at most once, from maybeOfferCallSetup; nothing here prompts on every start.
    await selfSetContext(businessName); // finished (and its result recorded) before anything reads the calling status
  } else {
    await ensureMicPermission();
  }
  void maybeOfferCallSetup(); // Android, after sign-in, at most once per install; never awaited (registration must not wait on a sheet)
  const wake = await getWakeToken();
  if (!wake) { setNativeToken(null); setLineDiag({ nativePush: { state: 'no-token', at: Date.now() } }); return false; }
  setNativeToken(wake.token);
  try {
    await api.registerCalls(wake.provider, wake.token, wake.environment, scope.businessUid);
    setLineDiag({ nativePush: { state: 'registered', at: Date.now() } });
  } catch (e) {
    setLineDiag({ nativePush: { state: 'failed', error: sanitizeLineError(e), at: Date.now() } });
    throw e;
  }
  return true;
}

/** Sign-out / session wipe: nothing of this account may ring this phone any more. */
export async function disableNativeCalls(): Promise<void> {
  getNativeController()?.teardown();
  selfClearContext(); // native: dismiss any ring / ongoing call and stop ringing for this phone
  setNativeToken(null);
  await store.clearNativeContext().catch(() => undefined);
}
