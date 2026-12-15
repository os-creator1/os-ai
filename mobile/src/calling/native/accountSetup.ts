import { useCallback, useEffect, useState } from 'react';
import { AppState, Platform } from 'react-native';
import * as SecureStore from 'expo-secure-store';
import { getCallReadiness, type CallingAccountStatus, type Readiness } from './platform';
import { requestSelfPermissions, selfManagedCalls } from './androidSelf';

/**
 * Android "Incoming calls" onboarding: when to offer it, remembering that it was offered, and the live status.
 * The system settings screens it leads to can only be completed by the person, so the REAL status is re-read whenever the app comes back.
 */

const OFFERED_KEY = 'mg.calls.setup.offered';

/** True once the onboarding sheet has been shown on this install (dismissed, completed or abandoned alike): it never auto-repeats. */
export async function wasCallSetupOffered(): Promise<boolean> {
  try { return (await SecureStore.getItemAsync(OFFERED_KEY)) === '1'; } catch { return true; /* if unreadable, never nag */ }
}
async function markCallSetupOffered(): Promise<void> {
  try { await SecureStore.setItemAsync(OFFERED_KEY, '1'); } catch { /* nothing more to do */ }
}

export type SetupReason = 'onboarding' | 'manual';
type Listener = (reason: SetupReason) => void;
const sheetListeners = new Set<Listener>();

/** Asks the mounted <CallSetupSheetHost/> to open. */
export function requestCallSetupSheet(reason: SetupReason): void { sheetListeners.forEach((f) => f(reason)); }
export function onCallSetupRequested(f: Listener): () => void { sheetListeners.add(f); return () => { sheetListeners.delete(f); }; }

const PERMS_ASKED_KEY = 'mg.calls.perms.asked';

let offering = false;
/**
 * Called once calling is enabled for the signed-in person (Android only).
 *
 * Self-managed (default): no sheet and no settings redirect. The two standard Android prompts (notifications on Android 13+, microphone)
 * are shown AT MOST ONCE per install; if they are refused the app stays fully usable and Settings -> Incoming calls offers the fix.
 *
 * Managed fallback: the "Never miss a call" sheet, shown at most once per install and only if calling is not ready.
 * In both modes the "asked" flag is stored when the prompt is SHOWN, so closing the app mid-prompt never brings it back.
 */
export async function maybeOfferCallSetup(): Promise<void> {
  if (Platform.OS !== 'android' || offering) return;
  offering = true;
  try {
    if (selfManagedCalls()) {
      if ((await SecureStore.getItemAsync(PERMS_ASKED_KEY).catch(() => '1')) === '1') return;
      if ((await getCallReadiness()).status === 'ready') return;
      await SecureStore.setItemAsync(PERMS_ASKED_KEY, '1').catch(() => undefined);
      await requestSelfPermissions();
      await refreshCallReadiness();
      return;
    }
    if (await wasCallSetupOffered()) return;
    if ((await getCallReadiness()).status !== 'off') return;
    await markCallSetupOffered();
    requestCallSetupSheet('onboarding');
  } catch { /* the app is fully usable without it */ } finally { offering = false; }
}

// --- live readiness shared by Settings and the (managed-mode) sheet ---
let current: Readiness | null = null;
const readinessListeners = new Set<(r: Readiness) => void>();

export async function refreshCallReadiness(): Promise<Readiness> {
  const next = await getCallReadiness();
  current = next;
  readinessListeners.forEach((f) => f(next));
  return next;
}

/** Managed-mode sheet: the calling account is enabled (limited counts: calls ring). */
export async function refreshCallingAccountStatus(): Promise<CallingAccountStatus> {
  const r = await refreshCallReadiness();
  return r.status === 'unavailable' ? 'unavailable' : r.status === 'off' ? 'disabled' : 'enabled';
}

/** The actual readiness, re-read on mount and every time the app returns to the foreground (e.g. from Android settings). */
export function useCallReadiness(): { readiness: Readiness | null; refresh: () => Promise<Readiness> } {
  const [readiness, setReadiness] = useState<Readiness | null>(current);
  const refresh = useCallback(() => refreshCallReadiness(), []);
  useEffect(() => {
    readinessListeners.add(setReadiness);
    void refresh();
    const sub = AppState.addEventListener?.('change', (state) => { if (state === 'active') void refresh(); });
    return () => { readinessListeners.delete(setReadiness); sub?.remove?.(); };
  }, [refresh]);
  return { readiness, refresh };
}
