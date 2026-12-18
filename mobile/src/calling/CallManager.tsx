import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { AppState, PermissionsAndroid, Platform } from 'react-native';
import { LineSupervisor } from './lineSupervisor';
import { getLineDiag, resetLineDiag, setLineDiag } from './lineDiagnostics';
import { createDeviceRingback, type RingbackFactory } from './ringback';
import type { CallInvite, LiveCall, PlaceTarget } from '../api/voice';
import { useAuth } from '../auth/AuthContext';
import type { LegState, VoiceClient, VoiceClientFactory, VoiceLeg } from './voiceClient';
import { nativeCalls } from './native/registry';
import { ambientStep } from './callTrace';
import { dismissCallNotifications } from '../notifications/callCleanup';
import { getNativeToken } from './native/token';
import { enableNativeCalls } from './native/register';

export type Phase = 'idle' | 'connecting' | 'incoming' | 'answering' | 'dialing' | 'ringing' | 'connected' | 'ended';
export type CallView = {
  phase: Phase; direction: 'inbound' | 'outbound'; callUid: string | null; name: string | null; phone: string | null; contactUid?: string | null;
  muted: boolean; connectedAt: number | null; message: string | null; legReady: boolean;
  /** After a lead that did not connect: place a manual (never automatic) call back to this contact. */
  callback?: { contact_uid: string; name: string | null } | null;
};
export type LineStatus = 'off' | 'connecting' | 'ready' | 'error';

type Ctx = {
  line: LineStatus; call: CallView | null;
  /** Reconnect the calling line now (Settings, or after the line dropped). */
  reconnect: () => void;
  place: (target: PlaceTarget, label?: { name: string | null; phone: string | null }) => Promise<void>;
  answer: () => Promise<void>; decline: () => Promise<void>; hangup: () => Promise<void>;
  setMuted: (m: boolean) => void; sendDtmf: (d: string) => Promise<void>; dismiss: () => void;
  /** Re-asks the server whether a call is ringing this phone (called when a call push opens the app). */
  checkIncoming: () => Promise<void>;
  /** "Call me, then call the lead": the open request, if any. Nothing is dialled until acceptInvite(). */
  invite: CallInvite | null;
  acceptInvite: () => Promise<void>; declineInvite: () => Promise<void>; dismissInvite: () => void;
};

const CallCtx = createContext<Ctx | null>(null);
export const useCalls = () => { const v = useContext(CallCtx); if (!v) throw new Error('useCalls outside CallManager'); return v; };
export const useOptionalCalls = () => useContext(CallCtx);

const POLL_MS = 2_000;
// The phone's audio leg may take the whole ring window (waking the app, push, WebRTC sign-in): never shorter than the server's 45 s.
const PENDING_OUT_MS = 60_000;

async function defaultEnsureMic(): Promise<boolean> {
  if (Platform.OS !== 'android') return true;
  const r = await PermissionsAndroid.request(PermissionsAndroid.PERMISSIONS.RECORD_AUDIO);
  return r === PermissionsAndroid.RESULTS.GRANTED;
}

let keySeq = 0;
const newKey = () => `app-${Date.now().toString(36)}-${(keySeq++).toString(36)}-${Math.random().toString(36).slice(2, 8)}`;

/**
 * The phone's softphone state machine. Safety rules it enforces (the server enforces them again):
 *  - it answers an audio leg only for a call the SERVER says is ringing this person, or one this person just asked to place;
 *  - an inbound call is claimed with the server FIRST (one winner), and only then is audio answered;
 *  - it never dials anyone: the server dials the contact once this phone's leg has answered.
 */
export function CallManager({ children, createClient, ensureMic = defaultEnsureMic, createRingback = createDeviceRingback }: { children: React.ReactNode; createClient: VoiceClientFactory; ensureMic?: () => Promise<boolean>; createRingback?: RingbackFactory }) {
  const { api, scope, business, signedIn } = useAuth();
  const enabled = signedIn && !!scope && business?.features.calls === true;
  const [line, setLine] = useState<LineStatus>('off');
  const [call, setCall] = useState<CallView | null>(null);
  const [invite, setInvite] = useState<CallInvite | null>(null);
  const inviteRef = useRef<CallInvite | null>(null);
  // Ringback while (and only while) the lead's phone is ringing. Every other phase — connected, ended (busy / timeout / cancel / hang-up),
  // idle — stops it, and so does leaving the call manager.
  const ringbackRef = useRef<ReturnType<RingbackFactory> | null>(null);
  const ringbackPhase = call?.phase;
  useEffect(() => {
    if (ringbackPhase === 'ringing') { (ringbackRef.current ??= createRingback()).start(); } else { ringbackRef.current?.stop(); }
  }, [ringbackPhase, createRingback]);
  useEffect(() => () => { ringbackRef.current?.stop(); }, []);
  inviteRef.current = invite;

  const clientRef = useRef<VoiceClient | null>(null);
  const legRef = useRef<VoiceLeg | null>(null);
  const sessionRef = useRef<string | null>(null);
  const pendingOutRef = useRef<{ at: number; uid: string } | null>(null);
  const callRef = useRef<CallView | null>(null);
  const pollRef = useRef<ReturnType<typeof setInterval> | null>(null);
  const legOff = useRef<(() => void) | null>(null);
  const cancelWaitRef = useRef<(() => void) | null>(null);
  const dialedAtRef = useRef<number | null>(null);
  callRef.current = call;
  const enabledRef = useRef(enabled);
  enabledRef.current = enabled;

  const patch = useCallback((p: Partial<CallView>) => setCall((c) => (c ? { ...c, ...p } : c)), []);
  const stopPoll = () => { if (pollRef.current) { clearInterval(pollRef.current); pollRef.current = null; } };

  const finish = useCallback((message: string | null, callback: CallView['callback'] = null) => {
    stopPoll();
    legOff.current?.(); legOff.current = null;
    try { legRef.current?.hangup(); } catch { /* already ended */ }
    legRef.current = null;
    pendingOutRef.current = null;
    if (callRef.current?.direction === 'inbound') void dismissCallNotifications(callRef.current.callUid ?? null); // an over call leaves no alert behind
    setCall((c) => (c ? { ...c, phase: 'ended', message: message ?? c.message, legReady: false, callback } : c));
  }, []);

  const applyServer = useCallback((s: LiveCall) => {
    const cur = callRef.current;
    if (!cur || cur.callUid !== s.id) return;
    if (s.ui_state === 'connected' && cur.phase !== 'connected') patch({ phase: 'connected', connectedAt: Date.now(), message: null });
    else if (s.ui_state === 'ended' || s.ui_state === 'failed') {
      setLineDiag({ lastCall: { state: s.ui_state, outcome: s.outcome, failure: s.failure_code, hangupCause: s.hangup_cause ?? null, secsSinceDial: dialedAtRef.current ? Math.round((Date.now() - dialedAtRef.current) / 1000) : undefined, at: Date.now() } });
      const out = s.ui_state === 'failed' ? 'The call could not be completed.' : s.outcome === 'declined' ? 'Declined.' : s.answered_at ? 'Call ended.' : s.direction === 'inbound' ? 'Missed call.' : 'No answer.';
      const inv = inviteRef.current;
      if (inv && scope) {
        // An automation call explains its own outcome (declined, no answer, lead busy…) and offers a manual call back.
        api.callInvite(scope, inv.id).then((i) => finish(i.outcome_text ?? out, i.manual_callback && i.lead.contact_uid ? { contact_uid: i.lead.contact_uid, name: i.lead.name } : null)).catch(() => finish(out));
      } else finish(out);
    }
  }, [api, scope, finish, patch]);

  const startPoll = useCallback((uid: string) => {
    stopPoll();
    pollRef.current = setInterval(() => {
      if (!scope) return;
      api.callDetail(scope, uid).then(applyServer).catch(() => undefined);
    }, POLL_MS);
  }, [api, scope, applyServer]);

  const bindLeg = useCallback((leg: VoiceLeg) => {
    legOff.current?.();
    legRef.current = leg;
    legOff.current = leg.onState((st: LegState) => {
      if (st === 'active') {
        const cur = callRef.current;
        // An inbound call is connected once this leg is live; an outbound one only rings the contact now (the server bridges on answer).
        if (cur?.direction === 'inbound') patch({ phase: 'connected', connectedAt: Date.now(), message: null });
        else if (cur && cur.phase === 'dialing') patch({ phase: 'ringing' });
      } else if (st === 'ended') {
        const cur = callRef.current;
        if (cur && cur.phase !== 'ended') {
          if (cur.callUid && scope) api.callDetail(scope, cur.callUid).then(applyServer).catch(() => finish('Call ended.'));
          else finish('Call ended.');
        }
      }
    });
    patch({ legReady: true });
  }, [api, scope, applyServer, finish, patch]);

  const onIncomingLeg = useCallback(async (leg: VoiceLeg) => {
    const cur0 = callRef.current;
    const ignored = (why: string) => { ambientStep(`invitation ignored by the app: ${why}`, clientRef.current?.id); };
    const placingNow = !!pendingOutRef.current && Date.now() - pendingOutRef.current.at < PENDING_OUT_MS;
    if (nativeCalls.isActive() && !placingNow) {
      // With the OS call layer installed it owns every incoming call, so the leg goes to it FIRST, before anything below can swallow it. (A
      // swiped-away phone receives the invitation on the in-app line a few seconds after the push; it must never be dropped on the floor.)
      nativeCalls.offerLeg(leg);
      ambientStep('invitation on the in-app line offered to the native call layer', clientRef.current?.id);
      // A call this screen shows that the native layer does not own is waiting for audio: give it the leg now.
      if (cur0 && cur0.phase === 'incoming' && !legRef.current && !nativeCalls.handles(cur0.callUid)) {
        const t = nativeCalls.takeOffered(null, true);
        if (t) {
          legRef.current = t.leg;
          legOff.current = t.leg.onState((st) => { if (st === 'ended' && callRef.current?.phase === 'incoming') finish('Missed call.'); });
          patch({ legReady: true });
        }
      }
      return;
    }
    if (cur0 && cur0.phase === 'incoming' && !legRef.current) {
      // The app was opened from the call push and already knows (from the server) that this call rings: attach the audio leg to it.
      legRef.current = leg;
      legOff.current = leg.onState((st) => { if (st === 'ended' && callRef.current?.phase === 'incoming') finish('Missed call.'); });
      patch({ legReady: true });
      return;
    }
    // Busy with another call: never reject from here. On the provider a pre-answer hang-up is a USER_BUSY for the SHARED call leg, which
    // would end it for the phone that is really answering it. The server rings out; this socket just ignores the invitation.
    if (cur0 && cur0.phase !== 'ended' && cur0.phase !== 'idle' && !pendingOutRef.current) { ignored(`busy with another call (${cur0.phase})`); return; }
    const out = pendingOutRef.current;
    if (out && Date.now() - out.at < PENDING_OUT_MS) {
      // The staff-first leg of a call THIS person just placed: answer it so the server can dial the contact.
      if (!(await ensureMic())) { leg.hangup(); finish('Microphone access was blocked. Allow it in Settings to place calls.'); return; }
      if (leg.state === 'ended') { finish('Could not connect your phone audio. Try again.'); return; } // the provider ended it while the microphone prompt was open
      bindLeg(leg);
      pendingOutRef.current = null; // ONE leg per placed call: anything else that rings meanwhile is busy, never auto-answered
      try { await leg.answer(); } catch { finish('Could not connect your phone audio. Try again.'); }
      return;
    }
    if (!scope) { ignored('no business selected'); return; }
    // The OS call screen (CallKit / Telecom) is resolving this very call: it owns the audio. Stay out WITHOUT rejecting: a reject from this
    // socket could end the call for the native one too.
    // With the OS call layer installed it owns every incoming call (answer, audio, ring, timers): this second socket on the same credential
    // must not also present or answer it. (The poll in checkIncoming remains the fallback when no wake-up ever arrives.)
    if (nativeCalls.isActive()) { nativeCalls.offerLeg(leg); ambientStep('invitation on the in-app line offered to the native call layer', clientRef.current?.id); return; }
    if (nativeCalls.busy()) { ignored('a native call is being resolved'); return; }
    let ringing: LiveCall[] = [];
    try { ringing = await api.callsIncoming(scope); } catch { /* treated as not ringing */ }
    const first = ringing[0];
    if (!first) { ignored('the server does not say a call is ringing'); return; } // never answer (or reject: that is a USER_BUSY for the shared leg) an invitation the server does not say rings this person
    if (nativeCalls.handles(first.id)) { ignored('the native layer already owns this call'); return; }
    legRef.current = leg;
    setCall({ phase: 'incoming', direction: 'inbound', callUid: first.id, name: first.contact?.name ?? null, contactUid: first.contact?.uid ?? null, phone: first.contact?.phone ?? first.caller, muted: false, connectedAt: null, message: null, legReady: true });
    legOff.current = leg.onState((st) => { if (st === 'ended' && callRef.current?.phase === 'incoming') finish('Missed call.'); });
  }, [api, scope, ensureMic, bindLeg, finish, patch]);

  // ---- the signed-in line
  const supRef = useRef<LineSupervisor | null>(null);
  const placeSeq = useRef(0); // bumps on cancel / sign-out / Business switch: a place() that is still waiting for the line must then do nothing
  useEffect(() => {
    if (!enabled || !scope) { setLine('off'); return; }
    resetLineDiag();
    const client = createClient();
    clientRef.current = client;
    const sup = new LineSupervisor({
      client,
      getSession: () => api.callSession(scope),
      heartbeat: (id) => api.callPresence(scope, id),
      pushToken: () => getNativeToken(),
      onStatus: (s) => setLine(s),
      isBusy: () => (!!callRef.current && callRef.current.phase !== 'ended') || nativeCalls.busy(),
      parkInBackground: Platform.OS === 'android',
      startInBackground: Platform.OS === 'android' && AppState.currentState !== 'active',
      hasPendingInvitation: () => nativeCalls.hasFreshOffers(),
    });
    supRef.current = sup;
    nativeCalls.setLine(client);
    nativeCalls.setOutbound({
      pending: () => !!pendingOutRef.current && Date.now() - pendingOutRef.current.at < PENDING_OUT_MS,
      adopt: (leg) => { if (!pendingOutRef.current || Date.now() - pendingOutRef.current.at >= PENDING_OUT_MS) return false; void onIncomingLeg(leg); return true; },
    });
    const offIn = client.onIncomingLeg((leg) => { void onIncomingLeg(leg); });
    const offErr = client.onError((m) => sup.onProviderError(m));
    // App resume / network back: reconnect right away instead of waiting for a backoff timer.
    const appSub = AppState.addEventListener?.('change', (st) => { ambientStep(`app state -> ${st}`, client.id); sup.setForeground(st === 'active'); });
    let offNet: (() => void) | null = null;
    try {
      // eslint-disable-next-line @typescript-eslint/no-require-imports
      const NetInfo = require('@react-native-community/netinfo').default;
      let wasUp: boolean | null = null;
      offNet = NetInfo?.addEventListener?.((st: { isConnected: boolean | null; isInternetReachable: boolean | null }) => {
        const up = st.isConnected !== false && st.isInternetReachable !== false;
        if (up && wasUp === false && sup.status !== 'ready') void sup.reconnect('network back');
        wasUp = up;
      }) ?? null;
    } catch { /* no network listener in this environment: resume and timers still reconnect */ }

    // Native incoming calls (closed-app ringing): registers this phone's wake-up address. Never blocks or fails the line.
    void enableNativeCalls(api, scope, business?.name ?? null).catch(() => undefined);
    sup.start();

    return () => {
      placeSeq.current += 1; // cancels any call that was waiting for this line
      sup.stop();
      appSub?.remove?.(); try { offNet?.(); } catch { /* ignore */ }
      offIn(); offErr();
      // Leaving calling (sign-out, calls off): this phone stops being woken. A Business switch keeps it: the next login re-registers it.
      if (!enabledRef.current) { try { client.disablePush?.(); } catch { /* ignore */ } }
      nativeCalls.setLine(null); nativeCalls.setOutbound(null);
      // Never close the socket that carries a live native call's invitation/peer: wait until that call lets go.
      nativeCalls.whenLineFree(() => { try { client.disconnect('in-app line stopped (sign-out, Business switch or calling turned off)'); } catch { /* ignore */ } });
      supRef.current = null; clientRef.current = null; sessionRef.current = null;
      stopPoll(); legOff.current?.(); legOff.current = null; legRef.current = null; pendingOutRef.current = null;
      setCall(null); setInvite(null); setLine('off');
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [enabled, scope?.businessUid, scope?.workspaceUid, api]);

  const reconnect = useCallback(() => { void supRef.current?.reconnect('requested'); }, []);

  const place = useCallback<Ctx['place']>(async (target, label) => {
    if (!scope) return;
    if (callRef.current && callRef.current.phase !== 'ended') return;
    const sup = supRef.current;
    const mine = ++placeSeq.current;
    if (!sup) return;
    if (sup.status !== 'ready' || clientRef.current?.isConnected?.() === false) {
      // Not connected (yet): connect now and show it, then place THIS call exactly once if it connects in time. Cancel, sign-out and a
      // Business switch all bump placeSeq, so a late connection can never place a call for someone who walked away.
      setCall({ phase: 'connecting', direction: 'outbound', callUid: null, name: label?.name ?? null, phone: label?.phone ?? null, muted: false, connectedAt: null, message: null, legReady: false });
      const wait = sup.ensure();
      cancelWaitRef.current = wait.cancel;
      const r = await wait.result;
      cancelWaitRef.current = null;
      if (placeSeq.current !== mine || supRef.current !== sup) return; // cancelled, or the account / Business changed meanwhile
      if (r !== 'ready') {
        const d = getLineDiag();
        const why = d.session.state === 'failed' ? (d.session.message || d.session.code) : d.provider.error;
        finish(r === 'timeout' ? "Couldn't connect to calling. Check your connection and try again." : `Couldn't connect to calling.${why ? ` (${why})` : ''}`);
        return;
      }
    }
    setCall({ phase: 'dialing', direction: 'outbound', callUid: null, name: label?.name ?? null, phone: label?.phone ?? null, muted: false, connectedAt: null, message: null, legReady: false });
    pendingOutRef.current = { at: Date.now(), uid: '' };
    dialedAtRef.current = Date.now();
    const key = newKey();
    try {
      // A lost answer is not a failed call: ask again with the SAME key (the server treats it as the same call), once.
      const placed = await api.placeCall(scope, target, key).catch((e: { code?: string }) => (e?.code === 'network' ? api.placeCall(scope, target, key) : Promise.reject(e)));
      if (pendingOutRef.current) pendingOutRef.current = { at: Date.now(), uid: placed.id }; // not if the staff leg already arrived and consumed it
      patch({ callUid: placed.id, contactUid: placed.contact?.uid ?? ('contact_uid' in target ? target.contact_uid : null), name: placed.contact?.name ?? label?.name ?? null, phone: placed.contact?.phone ?? label?.phone ?? null });
      startPoll(placed.id);
    } catch (e) {
      pendingOutRef.current = null;
      finish(e instanceof Error ? e.message : 'The call could not be started.');
    }
  }, [api, scope, line, patch, startPoll, finish]);

  const answer = useCallback(async () => {
    const cur = callRef.current; const leg = legRef.current;
    if (!scope || !cur || cur.phase !== 'incoming' || !cur.callUid || !leg) return;
    patch({ phase: 'answering' });
    if (!(await ensureMic())) { void api.declineCall(scope, cur.callUid).catch(() => undefined); finish('Microphone access was blocked. Allow it in Settings to answer calls.'); return; }
    try {
      await api.answerCall(scope, cur.callUid); // the one-winner claim, BEFORE any audio
    } catch (e) {
      finish((e as { status?: number })?.status === 409 ? 'Someone else already answered this call.' : 'This call is no longer ringing.');
      return;
    }
    bindLeg(leg);
    startPoll(cur.callUid);
    try { await leg.answer(); } catch { void api.hangupCall(scope, cur.callUid).catch(() => undefined); finish('Could not connect your phone audio.'); }
  }, [api, scope, ensureMic, bindLeg, startPoll, patch, finish]);

  const decline = useCallback(async () => {
    const cur = callRef.current;
    if (scope && cur?.callUid && cur.phase === 'incoming') await api.declineCall(scope, cur.callUid).catch(() => undefined);
    finish('Declined.'); setCall(null);
  }, [api, scope, finish]);

  const hangup = useCallback(async () => {
    const cur = callRef.current;
    if (cur?.phase === 'connecting') { // cancelled while still connecting: nothing was placed, and nothing will be
      placeSeq.current += 1; cancelWaitRef.current?.(); cancelWaitRef.current = null; setCall(null); return;
    }
    if (scope && cur?.callUid && cur.phase !== 'ended') await api.hangupCall(scope, cur.callUid).catch(() => undefined);
    finish('Call ended.');
  }, [api, scope, finish]);

  const setMuted = useCallback((m: boolean) => { legRef.current?.setMuted(m); patch({ muted: m }); }, [patch]);
  const sendDtmf = useCallback(async (d: string) => { await legRef.current?.sendDtmf(d); }, []);
  const dismiss = useCallback(() => setCall(null), []);

  const checkIncoming = useCallback(async () => {
    if (!scope || (callRef.current && callRef.current.phase !== 'ended')) return;
    // Surfaces only what the server says is ringing; the audio leg arrives from the client's own invite.
    if (!inviteRef.current) {
      const offers = await api.callInvites(scope).catch(() => [] as CallInvite[]);
      const open = offers.find((o) => o.ui_state === 'ringing');
      if (open) { setInvite(open); return; }
    }
    const ringing = await api.callsIncoming(scope).catch(() => [] as LiveCall[]);
    if (ringing[0] && !callRef.current && !nativeCalls.handles(ringing[0].id) && !nativeCalls.busy()) {
      const c = ringing[0];
      // The in-app line may already have received this call's invitation and handed it to the native layer, which never took it (its own
      // wake-up failed or was dismissed). Nothing owns that leg now, so attach it here: otherwise the screen waits for audio forever.
      if (!legRef.current) {
        const t = nativeCalls.takeOffered(null, true);
        if (t) {
          const leg = t.leg;
          legRef.current = leg;
          legOff.current = leg.onState((st) => { if (st === 'ended' && callRef.current?.phase === 'incoming') finish('Missed call.'); });
        }
      }
      setCall({ phase: 'incoming', direction: 'inbound', callUid: c.id, name: c.contact?.name ?? null, contactUid: c.contact?.uid ?? null, phone: c.contact?.phone ?? c.caller, muted: false, connectedAt: null, message: null, legReady: legRef.current !== null });
    }
  }, [api, scope, finish]);

  // ---- "Call me, then call the lead" ---------------------------------------------------------------------------------------------
  const acceptingRef = useRef(false);
  const acceptInvite = useCallback(async () => {
    const inv = inviteRef.current;
    if (!scope || !inv || inv.ui_state !== 'ringing' || acceptingRef.current) return; // one accept at a time: a second tap is the first one
    if (callRef.current && callRef.current.phase !== 'ended') { setInvite({ ...inv, ui_state: 'ended', outcome_text: 'Finish your current call first. The lead was not called.' }); return; }
    acceptingRef.current = true;
    const mine = ++placeSeq.current; // sign-out / Business switch bump this: nothing below may act for someone who left
    const stillMine = () => placeSeq.current === mine && supRef.current !== null;
    const fail = (text: string) => { pendingOutRef.current = null; stopPoll(); setCall(null); setInvite({ ...inv, ui_state: 'ended', outcome_text: text }); };
    try {
      // Show "Connecting…" at once; everything slow happens behind it.
      setCall({ phase: 'dialing', direction: 'outbound', callUid: null, name: inv.lead.name, contactUid: inv.lead.contact_uid, phone: null, muted: false, connectedAt: null, message: null, legReady: false });
      const sup = supRef.current;
      if (sup?.status !== 'ready') {
        // Try to connect right now (the lead is not called unless this phone's line comes up).
        const r = await (sup?.ensure(10_000).result ?? Promise.resolve('failed' as const));
        if (!stillMine()) return;
        if (r !== 'ready' || supRef.current?.status !== 'ready') { fail('Your phone could not connect to calling. Check your connection and try again. The lead was not called.'); return; }
      }
      if (!(await ensureMic())) { if (stillMine()) fail('Microphone access is off. Allow it in Settings to take calls. The lead was not called.'); return; }
      if (!stillMine()) return;
      pendingOutRef.current = { at: Date.now(), uid: '' };
      dialedAtRef.current = Date.now();

      const adopt = (callUid: string, next: CallInvite) => {
        if (pendingOutRef.current) pendingOutRef.current = { at: Date.now(), uid: callUid };
        setInvite(next);
        patch({ callUid });
        startPoll(callUid);
      };

      let attempts = 0;
      for (;;) {
        attempts += 1;
        try {
          const res = await api.acceptInvite(scope, inv.id); // the ONLY thing that starts the call
          if (stillMine()) adopt(res.call.id, res.invite);
          return;
        } catch (e) {
          if (!stillMine()) return;
          const err = e as { status?: number; code?: string };
          if (err?.code === 'accept_in_progress') { await new Promise((r) => setTimeout(r, 1500)); if (!stillMine()) return; continue; }
          if (err?.code !== 'network' && err?.status !== 0) {
            fail(err?.status === 409 ? 'This call request was already taken or has ended.' : e instanceof Error ? e.message : 'The call could not be started.');
            return;
          }
          // The phone could not read the answer, but the server may well have accepted. Find out BEFORE anything is tried again: asking
          // again blindly could ring twice, and giving up could leave a call connecting that the person is told failed.
          let verdict: 'adopted' | 'retry' | 'unknown' = 'unknown';
          for (let i = 0; i < 8 && verdict === 'unknown'; i++) {
            const now = await api.callInvite(scope, inv.id).catch(() => null);
            if (!stillMine()) return;
            if (now?.call_id) { adopt(now.call_id, now); verdict = 'adopted'; }
            else if (now && (now.ui_state === 'ended')) { fail(now.outcome_text ?? 'This call request has ended. The lead was not called.'); return; }
            else if (now?.ui_state === 'ringing') verdict = 'retry'; // the server never claimed it: asking again is safe (same phone = same call)
            else await new Promise((r) => setTimeout(r, 2000));
          }
          if (verdict === 'adopted') return;
          if (verdict === 'retry' && attempts < 2) continue;
          fail("Couldn't confirm the call with the server. It may still connect. Check your recent calls before trying again.");
          return;
        }
      }
    } finally {
      acceptingRef.current = false;
    }
  }, [api, scope, ensureMic, patch, startPoll]);

  const declineInvite = useCallback(async () => {
    const inv = inviteRef.current;
    if (scope && inv) await api.declineInvite(scope, inv.id).catch(() => undefined);
    setInvite(null);
  }, [api, scope]);
  const dismissInvite = useCallback(() => setInvite(null), []);

  const value = useMemo<Ctx>(() => ({ line, call, reconnect, place, answer, decline, hangup, setMuted, sendDtmf, dismiss, checkIncoming, invite, acceptInvite, declineInvite, dismissInvite }), [line, call, reconnect, place, answer, decline, hangup, setMuted, sendDtmf, dismiss, checkIncoming, invite, acceptInvite, declineInvite, dismissInvite]);
  return <CallCtx.Provider value={value}>{children}</CallCtx.Provider>;
}
