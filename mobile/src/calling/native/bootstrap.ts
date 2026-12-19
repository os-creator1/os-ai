import { AppState, NativeModules, Platform } from 'react-native';
import { createApi } from '../../api/client';
import * as store from '../../auth/storage';
import { apiBaseUrl } from '../../config';
import { createTelnyxClient } from '../telnyxClient';
import { createNativeCallController, type NativeCallController } from './controller';
import { bindIosAudioSession, createCallKeepUi, ensureMicPermission, nativeCallsAvailable, setupCallScreen } from './platform';
import { getNativeToken } from './token';
import { nativeCalls } from './registry';
import type { NativeApi, NativeCtx } from './types';
import { parseWake } from './wake';
import { ambientStep, callStep, loadPersistedTraces, setTraceSink } from '../callTrace';
import { dismissCallNotifications } from '../../notifications/callCleanup';
import { backgroundTimersSupported, installBackgroundTimers } from './backgroundTimers';
import { installSocketTrace } from './socketTrace';

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export const WAKE_TASK = 'motiongrove-call-wake';
/** Upper bound for how long the wake-up task holds the background runtime (Expo's own safety net is 10 minutes). */
export const WAKE_KEEP_ALIVE_MS = 9 * 60 * 1000;
let controller: NativeCallController | null = null;
export const getNativeController = () => controller;

async function loadContext(): Promise<NativeCtx | null> {
  const [session, native] = await Promise.all([store.loadSession(), store.loadNativeContext()]);
  if (!session || !native) return null; // signed out (or no Business selected): a wake-up must never ring
  return { token: session.token, workspaceUid: native.workspaceUid, businessUid: native.businessUid, businessName: native.businessName };
}

function createNativeApi(ctx: NativeCtx): NativeApi {
  const api = createApi({ baseUrl: apiBaseUrl(), getToken: () => ctx.token, onUnauthorized: () => undefined });
  const scope = { workspaceUid: ctx.workspaceUid, businessUid: ctx.businessUid };
  return {
    callSession: () => api.callSession(scope),
    callsIncoming: () => api.callsIncoming(scope),
    answerCall: (uid) => api.answerCall(scope, uid),
    declineCall: (uid) => api.declineCall(scope, uid),
    hangupCall: (uid) => api.hangupCall(scope, uid),
    callDetail: (uid) => api.callDetail(scope, uid),
  };
}

/**
 * Wires native incoming calls. Called once, at module scope of index.ts, BEFORE React starts: a call wake-up can start the JS runtime
 * with no screen at all, and its handlers must already exist. Does nothing (and never throws) when the native modules are not linked.
 */
export function installNativeCalls(): void {
  if (controller || Platform.OS === 'web' || !nativeCallsAvailable()) return;
  // Before anything creates a timer: calls are answered with the app in the background. A timer created while a call is being resolved or
  // is live must be native whatever AppState says: the app can still count as active when the push arrives and pause a moment later.
  try { const m = (NativeModules as any).MGCalls; if (Platform.OS === 'android' && typeof m?.crumb === 'function') setTraceSink((l) => m.crumb(l)); } catch { /* diagnostics only */ }
  ambientStep(`JS runtime started (app state ${AppState.currentState})`);
  if (backgroundTimersSupported()) installBackgroundTimers(globalThis, undefined, () => AppState.currentState === 'active' && !nativeCalls.busy() && (controller?.activeCount() ?? 0) === 0, undefined, (st) => ambientStep(st));
  installSocketTrace();
  const ui = createCallKeepUi();
  controller = createNativeCallController({
    ui, loadContext, createApi: createNativeApi, createClient: createTelnyxClient, pushToken: getNativeToken, ensureMic: ensureMicPermission,
    setTimeout: (f, ms) => setTimeout(f, ms), clearTimeout: (h) => clearTimeout(h as ReturnType<typeof setTimeout>),
    setInterval: (f, ms) => setInterval(f, ms), clearInterval: (h) => clearInterval(h as ReturnType<typeof setInterval>),
    trace: (tid, step, clientId) => { callStep(tid, step, clientId); },
    cleanup: dismissCallNotifications,
  });
  nativeCalls.setActive(true);
  // The app is open and the provider delivered a call on the live socket without a wake-up push: start the native call from the server's
  // own word on what is ringing, so it is shown and rung like any other call.
  let orphanBusy = false;
  nativeCalls.setOrphanHandler(() => {
    if (orphanBusy || !controller) return;
    orphanBusy = true;
    void (async () => {
      try {
        const ctx = await loadContext();
        if (!ctx) return;
        const ringing = (await createNativeApi(ctx).callsIncoming()).filter((c) => !nativeCalls.handles(c.id));
        if (ringing.length !== 1 || !UUID_RE.test(ringing[0].id)) return;
        ambientStep('invitation arrived with no wake-up push: starting the native call from the server');
        await controller.handleWake({ uuid: ringing[0].id.toLowerCase(), number: null, name: null, raw: { metadata: { call_id: ringing[0].id } }, orphan: true });
      } catch { /* the next invitation tries again */ } finally { orphanBusy = false; }
    })();
  });
  void loadPersistedTraces();
  try {
    AppState.addEventListener('change', (st) => { ambientStep(`app state -> ${st}`); controller?.noteAll(`app state -> ${st}`); });
  } catch { /* diagnostics only */ }
  void setupCallScreen();
  bindIosAudioSession(ui);
  const wake = (raw: unknown) => { const p = parseWake(raw); if (p && controller) void controller.handleWake(p); return p; };

  try {
    if (Platform.OS === 'ios') {
      const V = require('react-native-voip-push-notification').default;
      V.addEventListener('notification', (n: unknown) => { const p = wake(n); if (p) V.onVoipNotificationCompleted?.(p.uuid); });
      // Pushes delivered while JS was still starting (app killed) are replayed here.
      V.addEventListener('didLoadWithEvents', (events: Array<{ name: string; data: unknown }> | undefined) => {
        for (const ev of events ?? []) if (ev?.name === 'RNVoipPushRemoteNotificationReceivedEvent') wake(ev.data);
      });
    } else {
      const TaskManager = require('expo-task-manager');
      const Notifications = require('expo-notifications');
      // The task must stay pending for as long as the call is being set up or is live: when it returns, Expo stops keeping the background
      // runtime alive and tears it down about two seconds later, which freezes timers and closes the calling socket mid-call.
      TaskManager.defineTask(WAKE_TASK, async ({ data }: { data: unknown }) => {
        const p = parseWake(data);
        if (!p || !controller) return;
        ambientStep('wake-up task: keeping the background runtime alive until the call is over');
        // Start the call HERE and wait for it: the call only registers once its context has loaded, so waiting for "idle" before that
        // would release the runtime at once.
        const started = controller.handleWake(p);
        await started.catch(() => undefined);
        await controller.untilIdle(WAKE_KEEP_ALIVE_MS);
        ambientStep('wake-up task: call over, releasing the background runtime');
      });
      void Notifications.registerTaskAsync(WAKE_TASK).catch(() => undefined);
    }
  } catch { /* push modules unavailable in this build: foreground ringing still works */ }
}
