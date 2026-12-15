import { AppState, DeviceEventEmitter, NativeModules, PermissionsAndroid, Platform } from 'react-native';
import type { EndReason, NativeCallUi } from './types';

/**
 * JavaScript face of the Android self-managed call engine (plugins/android-calls). Native shows and owns the call screen, ringtone,
 * notifications and Telecom state, and works before any JavaScript exists; JavaScript verifies the call with the server and tells native
 * when it is over. The build decides the mode (native constant), so JS and native can never disagree about who owns the call.
 */

type NativeStatus = { mode: string; notifications: boolean; microphone: boolean; fullScreen: boolean; account: boolean };
type NativeEvent = { type: 'answer' | 'end' | 'mute'; callId: string; muted?: boolean };
type Native = {
  mode?: string;
  setContext(business: string | null): void;
  clearContext(): void;
  showIncoming(callId: string, number: string | null, name: string | null, business: string | null): void;
  setActive(callId: string): void;
  endCall(callId: string, reason: string): void;
  drainEvents(): Promise<NativeEvent[]>;
  jsReady(): void;
  getStatus(): Promise<NativeStatus>;
  openNotificationSettings(): void;
  openFullScreenSettings(): void;
};

/** The controller's placeholder when a wake-up carried neither a name nor a number: not a name worth showing. */
const GENERIC_NAME = 'MotionGrove call';

const mod = (): Native | null => (Platform.OS === 'android' ? ((NativeModules.MGCalls as Native | undefined) ?? null) : null);

/** 'self' only on an Android build that includes the native engine and was built in self-managed mode (the default). */
export const selfManagedCalls = (): boolean => mod()?.mode === 'self';

export function selfSetContext(business: string | null): void { try { mod()?.setContext(business); } catch { /* ignore */ } }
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
    displayIncoming(uuid, handle, name) { try { mod()?.showIncoming(uuid, handle, name === handle || name === GENERIC_NAME ? null : name, null); } catch { /* ignore */ } },
    updateDisplay(uuid, handle, name, info) { try { mod()?.showIncoming(uuid, handle, info ? info.name : name, info?.business ?? null); } catch { /* ignore */ } },
    end(uuid, reason: EndReason) { try { mod()?.endCall(uuid, reason); } catch { /* ignore */ } },
    setCallConnected(uuid) { try { mod()?.setActive(uuid); } catch { /* ignore */ } },
    onAnswer: (cb) => on('answer', (e) => cb(e.callId.toLowerCase())),
    onEnd: (cb) => on('end', (e) => cb(e.callId.toLowerCase())),
    onMute: (cb) => on('mute', (e) => cb(e.callId.toLowerCase(), !!e.muted)),
    onAudioSession: () => () => undefined,
  };
}

export type MissingStep = 'notifications' | 'microphone' | 'fullscreen' | 'account';
export type Readiness = { mode: 'self' | 'managed'; status: 'ready' | 'limited' | 'off' | 'unavailable'; missing: MissingStep[] };

/**
 * What is really needed for a call to ring, read from the OS now. "limited" means calls still ring (heads-up with Answer/Decline) but
 * Android will not let MotionGrove take over a locked screen.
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
    const hard = missing.length > 0;
    if (!s.fullScreen) missing.push('fullscreen');
    return { mode: 'self', status: hard ? 'off' : missing.length ? 'limited' : 'ready', missing };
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
