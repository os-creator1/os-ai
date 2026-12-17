import { AppState, DeviceEventEmitter, NativeModules, PermissionsAndroid, Platform } from 'react-native';
import type { EndReason, NativeCallUi } from './types';

/**
 * JavaScript face of the Android self-managed call engine (plugins/android-calls). Native shows and owns the call screen, ringtone,
 * notifications and Telecom state, and works before any JavaScript exists; JavaScript verifies the call with the server and tells native
 * when it is over. The build decides the mode (native constant), so JS and native can never disagree about who owns the call.
 */

type NativeStatus = {
  mode: string; notifications: boolean; microphone: boolean; fullScreen: boolean; account: boolean;
  accountVerified?: string; accountError?: string | null; accountDetail?: string | null; sdk?: number; device?: string;
  permManageOwnCalls?: boolean; permReadPhoneState?: boolean; permPostNotifications?: boolean; contextSaved?: boolean;
};
export type AccountResult = { ok: boolean; error?: string | null; detail?: string | null; verified?: string };
type NativeEvent = { type: 'answer' | 'end' | 'mute'; callId: string; muted?: boolean };
type Native = {
  mode?: string;
  setContext(business: string | null): Promise<AccountResult> | undefined;
  clearContext(): void;
  showIncoming(callId: string, number: string | null, name: string | null, business: string | null): void;
  setActive(callId: string): void;
  setSpeaker?(on: boolean): void;
  endCall(callId: string, reason: string): void;
  drainEvents(): Promise<NativeEvent[]>;
  jsReady(): void;
  getStatus(): Promise<NativeStatus>;
  getExitReasons?(): Promise<string[]>;
  openNotificationSettings(): void;
  openFullScreenSettings(): void;
};

/** The controller's placeholder when a wake-up carried neither a name nor a number: not a name worth showing. */
const GENERIC_NAME = 'MotionGrove call';
const GENERIC_INCOMING = 'Incoming call';

const mod = (): Native | null => (Platform.OS === 'android' ? ((NativeModules.MGCalls as Native | undefined) ?? null) : null);

/** 'self' only on an Android build that includes the native engine and was built in self-managed mode (the default). */
export const selfManagedCalls = (): boolean => mod()?.mode === 'self';

/** The last registration attempt, kept for the diagnostics screen. Never holds anything but a status and a sanitized message. */
let lastAccountAttempt: (AccountResult & { at: number }) | null = null;

/**
 * Registers the self-managed calling account on this device and reports what happened. Never throws: a failure is returned (and kept
 * for diagnostics) so the UI can say so instead of silently staying "off".
 */
export async function selfSetContext(business: string | null): Promise<AccountResult> {
  let r: AccountResult;
  try {
    const out = await mod()?.setContext(business);
    r = out ?? { ok: false, error: 'Calling module not available in this build' };
  } catch (e) {
    r = { ok: false, error: `setContext: ${sanitizeError(e)}` };
  }
  lastAccountAttempt = { ...r, at: Date.now() };
  return r;
}

/** Message-only, short, with long digit runs and token-looking strings removed. */
export function sanitizeError(e: unknown): string {
  const raw = e instanceof Error ? `${e.name}: ${e.message}` : String(e ?? 'unknown');
  return raw.replace(/\d{5,}/g, '#').replace(/[A-Za-z0-9_-]{28,}/g, '…').replace(/\s+/g, ' ').trim().slice(0, 160);
}
export function selfClearContext(): void { try { mod()?.clearContext(); } catch { /* ignore */ } }

export function createSelfManagedUi(): NativeCallUi {
  const subs: Array<{ remove(): void }> = [];
  const handlers: Record<'answer' | 'end' | 'mute', Array<(e: NativeEvent) => void>> = { answer: [], end: [], mute: [] };
  const seen = new Set<string>();
  let listening = false;

  const dispatch = (e: NativeEvent) => {
    if (!e || typeof e.callId !== 'string') return;
    // The same press can arrive both live and from the "before JavaScript existed" queue: act once.
    const key = `${e.type}:${e.callId}:${e.muted ? 1 : 0}`;
    if (e.type !== 'mute') { if (seen.has(key)) return; seen.add(key); }
    handlers[e.type]?.forEach((f) => f(e));
  };
  const listen = () => {
    if (listening) return;
    listening = true;
    subs.push(DeviceEventEmitter.addListener('MGCallsEvent', (e: NativeEvent) => dispatch(e)));
    // Tell native we are listening (before this it queues presses instead of emitting into the void), then read what queued earlier.
    try { mod()?.jsReady?.(); } catch { /* ignore */ }
    // Presses made while the app was in the background are read again whenever it returns to the foreground.
    const app = AppState.addEventListener?.('change', (st) => { if (st === 'active') drain(); });
    if (app) subs.push(app);
    drain(); // safe to repeat later: dispatch() ignores a press it has already acted on
  };
  const drain = () => {
    Promise.resolve(mod()?.drainEvents()).then((events) => { for (const e of events ?? []) dispatch(e); }).catch(() => undefined);
  };
  const on = (type: 'answer' | 'end' | 'mute', cb: (e: NativeEvent) => void) => {
    handlers[type].push(cb);
    listen();
    return () => { handlers[type] = handlers[type].filter((f) => f !== cb); };
  };

  return {
    displayIncoming(uuid, handle, name) { try { mod()?.showIncoming(uuid, handle === GENERIC_INCOMING ? '' : handle, name === handle || name === GENERIC_NAME || name === GENERIC_INCOMING ? null : name, null); } catch { /* ignore */ } },
    updateDisplay(uuid, handle, name, info) { try { mod()?.showIncoming(uuid, handle, info ? info.name : name, info?.business ?? null); } catch { /* ignore */ } },
    end(uuid, reason: EndReason) { try { mod()?.endCall(uuid, reason); } catch { /* ignore */ } },
    setCallConnected(uuid) { try { mod()?.setActive(uuid); } catch { /* ignore */ } },
    onAnswer: (cb) => on('answer', (e) => cb(e.callId.toLowerCase())),
    onEnd: (cb) => on('end', (e) => cb(e.callId.toLowerCase())),
    onMute: (cb) => on('mute', (e) => cb(e.callId.toLowerCase(), !!e.muted)),
    onAudioSession: () => () => undefined,
  };
}

/** Registers the account again after a failure and re-reads the real state (never assumes success). */
export async function retryAccountSetup(business: string | null): Promise<AccountResult> {
  const r = await selfSetContext(business);
  return r;
}

/**
 * Temporary support text for test builds: what the app believes, one line each, with no credentials, tokens, phone numbers, names or
 * Business details. Safe to screenshot.
 */
export async function getSelfDiagnostics(): Promise<string[]> {
  const { lineDiagLines } = require('../lineDiagnostics') as typeof import('../lineDiagnostics');
  const M = mod();
  const lines: string[] = [`Calls mode: ${M?.mode ?? 'none (native module missing)'}`, `Android API: ${String(Platform.Version)}`];
  if (!M) return lines;
  try {
    const s = await M.getStatus();
    lines.push(`Device: ${s.device ?? '?'}`, `Calling account: ${s.account ? 'registered' : 'NOT registered'} (${s.accountVerified ?? '?'})`);
    if (s.accountError) lines.push(`Account error: ${s.accountError}`);
    if (s.accountDetail) lines.push(`Account note: ${s.accountDetail}`);
    lines.push(
      `Notifications allowed: ${yn(s.notifications)}`, `POST_NOTIFICATIONS: ${yn(s.permPostNotifications)}`, `Microphone: ${yn(s.microphone)}`,
      `Full-screen calls: ${yn(s.fullScreen)}`, `MANAGE_OWN_CALLS: ${yn(s.permManageOwnCalls)}`, `READ_PHONE_STATE: ${yn(s.permReadPhoneState)}`,
      `Calling context saved: ${yn(s.contextSaved)}`,
    );
  } catch (e) { lines.push(`Status unreadable: ${sanitizeError(e)}`); }
  if (lastAccountAttempt) lines.push(`Last setup attempt: ${lastAccountAttempt.ok ? 'ok' : 'FAILED'}${lastAccountAttempt.error ? ` — ${lastAccountAttempt.error}` : ''}${lastAccountAttempt.detail ? ` (${lastAccountAttempt.detail})` : ''}`);
  else lines.push('Last setup attempt: none yet this session');
  lines.push(...lineDiagLines()); // actual calling connectivity, separate from permissions above
  try { if (M.getExitReasons) { const r = await M.getExitReasons(); lines.push(...r.filter((x) => !x.startsWith('Native: ')), ...r.filter((x) => x.startsWith('Native: ')).slice(-60)); } } catch { /* diagnostics only */ }
  return lines;
}
const yn = (v: boolean | undefined) => (v === undefined ? '?' : v ? 'yes' : 'no');

export type MissingStep = 'notifications' | 'microphone' | 'fullscreen' | 'account';
/**
 * `status` says whether a call can ring at all. `fullScreen` is a SEPARATE optional enhancement (the lock-screen takeover): without it
 * calls still ring as a high-priority banner with Answer and Decline, so it never changes `status`. 'limited' is no longer produced here.
 */
export type Readiness = { mode: 'self' | 'managed'; status: 'ready' | 'limited' | 'off' | 'unavailable'; missing: MissingStep[]; fullScreen?: boolean };

/**
 * What is really needed for a call to ring, read from the OS now: notifications, microphone and the calling account. Full-screen display on
 * the lock screen is reported separately (`fullScreen`) and is optional: Android 14+ may not grant it, and calls still ring as a banner.
 */
export async function getSelfReadiness(): Promise<Readiness> {
  const M = mod();
  if (!M || M.mode !== 'self') return { mode: 'self', status: 'unavailable', missing: [] };
  try {
    const s = await M.getStatus();
    const missing: MissingStep[] = [];
    if (!s.notifications) missing.push('notifications');
    if (!s.microphone) missing.push('microphone');
    if (!s.account) missing.push('account');
    return { mode: 'self', status: missing.length ? 'off' : 'ready', missing, fullScreen: !!s.fullScreen };
  } catch { return { mode: 'self', status: 'unavailable', missing: [] }; }
}

/** Standard Android permission prompts only: notifications (Android 13+) and the microphone. Never opens a settings screen. */
export async function requestSelfPermissions(): Promise<void> {
  try {
    const P = PermissionsAndroid.PERMISSIONS;
    const wanted: string[] = [P.RECORD_AUDIO ?? 'android.permission.RECORD_AUDIO'];
    // Android 13+ has a runtime notification permission; before that notifications are on by default.
    if ((Platform.Version as number) >= 33) wanted.push(P.POST_NOTIFICATIONS ?? 'android.permission.POST_NOTIFICATIONS');
    await PermissionsAndroid.requestMultiple(wanted as never);
  } catch { /* the app stays usable */ }
}

export function openNotificationSettings(): void { try { mod()?.openNotificationSettings(); } catch { /* ignore */ } }
export function openFullScreenSettings(): void { try { mod()?.openFullScreenSettings(); } catch { /* ignore */ } }

/** Whether this build can route a live call to the loudspeaker from the call screen (the Android native engine). */
export const speakerSupported = (): boolean => selfManagedCalls() && typeof mod()?.setSpeaker === 'function';
/** Loudspeaker on/off for the call the native engine is holding. A no-op where unsupported. */
export function setSpeakerphone(on: boolean): void {
  try { mod()?.setSpeaker?.(on); } catch { /* the toggle just does nothing */ }
}
