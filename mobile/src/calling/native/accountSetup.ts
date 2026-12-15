import { useCallback, useEffect, useState } from 'react';
import { AppState, Platform } from 'react-native';
import * as SecureStore from 'expo-secure-store';
import { getCallingAccountStatus, type CallingAccountStatus } from './platform';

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

let offering = false;
/**
 * Called once calling is enabled for the signed-in person. Shows the onboarding sheet at most once per install, and only if calling
 * really is not ready yet. The flag is stored when the sheet is SHOWN, so closing the app mid-sheet, "Maybe later" and finishing are
 * all final: from then on the Settings screen is the only way back in.
 */
export async function maybeOfferCallSetup(): Promise<void> {
  if (Platform.OS !== 'android' || offering) return;
  offering = true;
  try {
    if (await wasCallSetupOffered()) return;
    if ((await getCallingAccountStatus()) !== 'disabled') return;
    await markCallSetupOffered();
    requestCallSetupSheet('onboarding');
  } catch { /* the app is fully usable without it */ } finally { offering = false; }
}

// --- live status shared by Settings and the sheet ---
let current: CallingAccountStatus | null = null;
const statusListeners = new Set<(s: CallingAccountStatus) => void>();

export async function refreshCallingAccountStatus(): Promise<CallingAccountStatus> {
  const next = await getCallingAccountStatus();
  current = next;
  statusListeners.forEach((f) => f(next));
  return next;
}

/** The actual enabled/disabled state, re-read on mount and every time the app returns to the foreground (e.g. from Android settings). */
export function useCallingAccountStatus(): { status: CallingAccountStatus | null; refresh: () => Promise<CallingAccountStatus> } {
  const [status, setStatus] = useState<CallingAccountStatus | null>(current);
  const refresh = useCallback(() => refreshCallingAccountStatus(), []);
  useEffect(() => {
    statusListeners.add(setStatus);
    void refresh();
    const sub = AppState.addEventListener?.('change', (state) => { if (state === 'active') void refresh(); });
    return () => { statusListeners.delete(setStatus); sub?.remove?.(); };
  }, [refresh]);
  return { status, refresh };
}
