import { PermissionsAndroid, Platform } from 'react-native';
import type { EndReason, NativeCallUi } from './types';

/**
 * Real adapters for the OS call screen and the wake-up tokens. Native modules are required lazily and every call is guarded, so Jest, the
 * web preview and a build made before the native modules were linked never crash: they simply have no native calling.
 */
const lazy = <T,>(load: () => T): T | null => { try { return load(); } catch { return null; } };

export const callKeepAvailable = (): boolean => lazy(() => require('react-native-callkeep').default) !== null;

const REASON: Record<EndReason, number> = { failed: 1, remote_ended: 2, unanswered: 3, answered_elsewhere: 4, declined_elsewhere: 5 };

let setupDone: Promise<unknown> | null = null;

export function setupCallScreen(): Promise<unknown> {
  const K = lazy(() => require('react-native-callkeep').default);
  if (!K) return Promise.resolve(false);
  try {
  setupDone ??= Promise.resolve(K.setup({
    ios: { appName: 'MotionGrove', supportsVideo: false, maximumCallGroups: '1', maximumCallsPerCallGroup: '1', includesCallsInRecents: true },
    android: {
      alertTitle: 'Allow MotionGrove to show calls', alertDescription: 'MotionGrove needs a calling account so business calls can ring on your lock screen.', cancelButton: 'Not now', okButton: 'Allow',
      additionalPermissions: [],
      foregroundService: { channelId: 'calls', channelName: 'Incoming calls', notificationTitle: 'MotionGrove call in progress' },
    },
  })).catch(() => false);
  } catch { setupDone = Promise.resolve(false); }
  return setupDone as Promise<unknown>;
}

export function createCallKeepUi(): NativeCallUi {
  const K = lazy(() => require('react-native-callkeep').default);
  const subs: Array<{ remove(): void }> = [];
  const answerCbs: Array<(u: string) => void> = [];
  const endCbs: Array<(u: string) => void> = [];
  const on = (event: string, cb: (a: any) => void) => {
    const s = K?.addEventListener(event, cb);
    if (s) subs.push(s);
    return () => { try { s?.remove(); } catch { /* ignore */ } };
  };
  // Answer/decline pressed on the lock screen BEFORE this JS runtime existed are queued natively: replay them once.
  let replayed = false;
  const replayInitial = () => {
    if (replayed || !K?.getInitialEvents) return;
    replayed = true;
    Promise.resolve(K.getInitialEvents()).then((events: Array<{ name: string; data?: { callUUID?: string } }> | undefined) => {
      for (const ev of events ?? []) {
        const u = String(ev?.data?.callUUID ?? '').toLowerCase();
        if (!u) continue;
        if (ev.name === 'RNCallKeepPerformAnswerCallAction') answerCbs.forEach((f) => f(u));
        else if (ev.name === 'RNCallKeepPerformEndCallAction') endCbs.forEach((f) => f(u));
      }
      try { K.clearInitialEvents(); } catch { /* ignore */ }
    }).catch(() => undefined);
  };
  return {
    // Android: the calling account must be registered BEFORE a call is shown, and in a headless wake-up setup() may still be running.
    // iOS already showed the call natively (PushKit handler), so this is a no-op there if setup is late.
    displayIncoming(uuid, handle, name) { void setupCallScreen().then(() => { try { K?.displayIncomingCall(uuid, handle, name, 'number', false); } catch { /* already shown by the native push handler */ } }); },
    updateDisplay(uuid, handle, name) { try { K?.updateDisplay(uuid, name, handle); } catch { /* ignore */ } },
    end(uuid, reason) { try { K?.reportEndCallWithUUID(uuid, REASON[reason]); K?.endCall(uuid); } catch { /* already ended */ } },
    setCallConnected(uuid) { try { K?.setCurrentCallActive(uuid); } catch { /* ignore */ } },
    onAnswer: (cb) => { answerCbs.push(cb); replayInitial(); return on('answerCall', (a) => cb(String(a?.callUUID).toLowerCase())); },
    onEnd: (cb) => { endCbs.push(cb); return on('endCall', (a) => cb(String(a?.callUUID).toLowerCase())); },
    onMute: (cb) => on('didPerformSetMutedCallAction', (a) => cb(String(a?.callUUID).toLowerCase(), !!a?.muted)),
    onAudioSession: (cb) => {
      const a = on('didActivateAudioSession', () => cb(true));
      const b = on('didDeactivateAudioSession', () => cb(false));
      return () => { a(); b(); };
    },
  };
}

/** iOS hands WebRTC the audio session CallKit activated; without this there is no audio on a CallKit-answered call. */
export function bindIosAudioSession(ui: NativeCallUi): () => void {
  if (Platform.OS !== 'ios') return () => undefined;
  return ui.onAudioSession((active) => {
    const A = lazy(() => require('react-native-webrtc').RTCAudioSession);
    try { active ? A?.audioSessionDidActivate() : A?.audioSessionDidDeactivate(); } catch { /* ignore */ }
  });
}

/** Mic access is requested when native calling is switched on, because a lock-screen answer cannot show a permission prompt. */
export async function ensureMicPermission(): Promise<boolean> {
  try {
    if (Platform.OS === 'android') {
      if (await PermissionsAndroid.check(PermissionsAndroid.PERMISSIONS.RECORD_AUDIO)) return true;
      return (await PermissionsAndroid.request(PermissionsAndroid.PERMISSIONS.RECORD_AUDIO)) === PermissionsAndroid.RESULTS.GRANTED;
    }
    const A = require('expo-audio');
    const cur = await A.getRecordingPermissionsAsync();
    if (cur.granted) return true;
    return !!(await A.requestRecordingPermissionsAsync()).granted;
  } catch { return false; }
}

/** The OS wake-up address for this phone: iOS PushKit VoIP token, Android FCM token. Null when unavailable (simulator, no Firebase file, permission denied). */
let lastVoip: string | null = null;
let voipSubscribed = false;
const voipWaiters: Array<(t: string | null) => void> = [];

export async function getWakeToken(): Promise<{ provider: 'apns_voip' | 'fcm'; token: string; environment: 'debug' | 'production' } | null> {
  const environment = __DEV__ ? 'debug' : 'production';
  try {
    if (Platform.OS === 'ios') {
      const V = require('react-native-voip-push-notification').default;
      return await new Promise((resolve) => {
        const done = (token: string | null) => resolve(token ? { provider: 'apns_voip', token, environment } : null);
        if (lastVoip) { done(lastVoip); return; }
        voipWaiters.push(done);
        if (!voipSubscribed) {
          voipSubscribed = true; // ONE listener for the life of the process; it also keeps the latest token (the OS can rotate it)
          V.addEventListener('register', (token: string) => { lastVoip = token || null; voipWaiters.splice(0).forEach((w) => w(lastVoip)); });
        }
        const t = setTimeout(() => { const i = voipWaiters.indexOf(done); if (i >= 0) voipWaiters.splice(i, 1); done(null); }, 8000);
        (t as { unref?: () => void }).unref?.();
        V.registerVoipToken(); // native re-sends the last token when it has already registered at launch
      });
    }
    const N = require('expo-notifications');
    const t = await N.getDevicePushTokenAsync();
    return typeof t?.data === 'string' && t.data ? { provider: 'fcm', token: t.data, environment } : null;
  } catch { return null; }
}
