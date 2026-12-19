import type { VoiceClient, VoiceLeg } from '../voiceClient';
import { newCallTraceId } from '../callTrace';
import { formatPhone } from '../phone';
import { nativeCalls } from './registry';
import type { NativeApi, NativeCtx, NativeDeps, WakePayload } from './types';

// Until the call is verified and claimed: the 45 s ring window plus slack. Cancelled the moment the person answers, so it can never cut
// off a call that is being answered or already connected.
const WAIT_FOR_CALL_MS = 50_000;
// From Answer to "audio really up and the server confirms the bridge". Bounded: a connection that cannot come up is reported and cleaned
// up (server call released, audio leg closed, OS screen dismissed), never left on "Connecting…".
const ANSWER_MS = 20_000;
const SESSION_ATTEMPT_MS = 6_000;
const WATCH_MS = 2_000;
const WATCH_ANSWERING_MS = 1_000;
const PRIVATE_NAME = 'Private number';
const INCOMING = 'Incoming call';
// When the in-app line is up it already holds the invitation: wait this long for it before opening a second socket of our own.
const LINE_WAIT_MS = 4_000;

type Entry = {
  uuid: string;
  ctx: NativeCtx;
  api: NativeApi;
  client: VoiceClient | null;
  leg: VoiceLeg | null;
  callUid: string | null;
  phase: 'waking' | 'ringing' | 'answering' | 'connected' | 'done';
  answerRequested: boolean;
  declineRequested?: boolean;
  watch: unknown;
  deadline: unknown; // waiting for the verified call (cleared at answer)
  answerTimer: unknown; // Answer -> connected
  hint?: { id: string; contact: { name: string | null; phone: string } | null; caller: string | null }; // the one ringing call the server named at wake-up: lets the invitation match without a second round trip
  identified: boolean; // the server named the caller: nothing later (a duplicate push, a late leg) may overwrite it
  sdkAnswered: boolean;
  serverConnected: boolean;
  claimed: boolean; // the server holds this call for THIS phone
  offLeg: (() => void) | null;
  /** Diagnostics: this call's own trace id and the SDK client it uses (separate from every other call and client). */
  tid: string;
  clientId: string | undefined;
  /** The client was opened for THIS call (closing it ends it) as opposed to the shared in-app line, which a call never closes. */
  ownsClient: boolean;
  heldLine: boolean; // this call is using a leg of the in-app line client: the line must not be closed or reconnected meanwhile
  legEnded: boolean; // the SDK reported the invitation over (its peer connection is closed): it can never be answered
  offDiag: (() => void) | null;
  offOffer: (() => void) | null;
  lineTimer: unknown;
};

/**
 * The one place that turns an OS wake-up into a real, answerable call. Rules it enforces (the server enforces them again):
 *  - the OS call screen is shown IMMEDIATELY (iOS kills an app that takes a VoIP push and shows nothing);
 *  - nothing is answered, declined or hung up unless the SERVER says that call rings this signed-in person for the selected Business;
 *  - the server claim comes BEFORE audio, so exactly one phone wins; a loser's screen is dismissed;
 *  - one wake-up id is one call: a duplicate push, or a second audio leg for the same server call, is ignored;
 *  - every way a call can end (caller hung up, answered elsewhere, expired, declined, sign-out) dismisses the OS call screen.
 */
export function createNativeCallController(deps: NativeDeps) {
  const { ui } = deps;
  const trace = (e: Pick<Entry, 'tid' | 'clientId'> | string, step: string) => {
    try { typeof e === 'string' ? deps.trace?.(e, step) : deps.trace?.(e.tid, step, e.clientId); } catch { /* diagnostics never break a call */ }
  };
  const entries = new Map<string, Entry>();
  const seen = new Set<string>(); // wake-up ids already handled (a push can be redelivered)
  const earlyEnds = new Set<string>(); // declined on the OS screen before this process read the wake-up
  const earlyAnswers = new Set<string>(); // answered on the OS screen before this process had even read the wake-up (Android cold start)

  // Callers waiting for every call to be over (the background wake-up task stays alive until then).
  const idleWaiters = new Set<() => void>();
  let starting = 0; // wake-ups read but not yet registered as calls (the context is still loading)
  const notifyIdle = () => { if (entries.size === 0 && starting === 0 && idleWaiters.size > 0) { const w = [...idleWaiters]; idleWaiters.clear(); w.forEach((f) => f()); } };

  const finish = (e: Entry, reason: Parameters<typeof ui.end>[1], opts: { hangupLeg?: boolean } = {}) => {
    if (e.phase === 'done') return;
    e.phase = 'done';
    if (e.watch) deps.clearInterval(e.watch);
    if (e.deadline) deps.clearTimeout(e.deadline);
    if (e.answerTimer) deps.clearTimeout(e.answerTimer);
    if (e.lineTimer) deps.clearTimeout(e.lineTimer);
    e.watch = e.deadline = e.answerTimer = e.lineTimer = null;
    e.offLeg?.(); e.offLeg = null;
    e.offDiag?.(); e.offDiag = null;
    e.offOffer?.(); e.offOffer = null;
    if (opts.hangupLeg) { try { e.leg?.hangup(); } catch { /* already gone */ } }
    if (e.callUid) nativeCalls.release(e.callUid);
    ui.end(e.uuid, reason);
    // Every presentation of this call goes with it: the OS call screen above and any visible call notification the push drew.
    void Promise.resolve(deps.cleanup?.(e.callUid)).then((n) => trace(e, `notification cleanup removed ${n ?? 0}`)).catch(() => undefined);
    trace(e, `call ended (${reason}); OS call screen dismissed`);
    // Only a client opened for THIS call is closed with it. The in-app line is shared by every call and the next one: a finished call
    // must never disconnect it (that is how an old call's clean-up killed the new call's invitation).
    if (e.ownsClient) { try { e.client?.disconnect(`call ${e.tid} finished (${reason})`); } catch { /* ignore */ } trace(e, 'its own SDK client closed'); }
    else if (e.client) trace(e, 'the shared in-app line client was left open');
    if (e.heldLine) { e.heldLine = false; nativeCalls.releaseLine(); }
    entries.delete(e.uuid);
    notifyIdle();
  };

  /** Shown as connected (and timed) once the server accepted the claim AND the audio leg answered. */
  const maybeConnected = (e: Entry) => {
    if (e.phase !== 'answering' || !e.sdkAnswered || !e.serverConnected) return;
    e.phase = 'connected';
    if (e.answerTimer) { deps.clearTimeout(e.answerTimer); e.answerTimer = null; }
    trace(e, 'connected (claim accepted and audio answered)');
    ui.setCallConnected(e.uuid);
  };

  /** The authenticated server identity of the caller. Applied once: it never comes from the push (whose number is OUR OWN line). */
  const applyIdentity = (e: Entry, c: { contact: { name: string | null; phone: string } | null; caller: string | null }) => {
    if (e.identified || e.phase === 'done') return;
    e.identified = true;
    const number = c.contact?.phone ?? c.caller ?? null;
    const name = c.contact?.name?.trim() || null;
    const formatted = number ? formatPhone(number) : '';
    const shown = name ?? (formatted || PRIVATE_NAME);
    ui.updateDisplay(e.uuid, number ?? '', e.ctx.businessName ? `${shown} · ${e.ctx.businessName}` : shown, { name: name ?? (formatted ? '' : PRIVATE_NAME), business: e.ctx.businessName });
    trace(e, `caller identified from server (${name ? 'saved contact' : formatted ? 'unsaved number' : 'withheld'})`);
  };

  const resolveIdentity = async (e: Entry) => {
    try {
      const ringing = await e.api.callsIncoming();
      const mine = ringing.filter((c) => !nativeCalls.handles(c.id));
      if (mine.length === 1) { e.hint = mine[0] as Entry['hint']; applyIdentity(e, mine[0]); watchServer(e); }
      // Nothing rings for this person any more (the caller hung up, or someone else answered, before this phone finished waking): never
      // leave the phone ringing for a call that is gone.
      else if (ringing.length === 0 && e.phase === 'waking' && !e.leg && !e.answerRequested && !e.declineRequested) {
        trace(e, 'no call is ringing any more: dismissing');
        finish(e, 'unanswered', { hangupLeg: true });
      }
    } catch { /* the leg path resolves it too */ }
  };

  const watchServer = (e: Entry, ms = WATCH_MS) => {
    if (e.watch) deps.clearInterval(e.watch);
    e.watch = deps.setInterval(() => {
      const uid = e.callUid ?? e.hint?.id;
      if (!uid || e.phase === 'done') return;
      e.api.callDetail(uid).then((d) => {
        if (e.phase === 'done') return;
        if (d.ui_state === 'ended' || d.ui_state === 'failed') { trace(e, `server reports the call ${d.ui_state}`); finish(e, e.phase === 'connected' ? 'remote_ended' : e.phase === 'answering' ? 'failed' : 'unanswered', { hangupLeg: true }); }
        else if (d.ui_state === 'connected' && (e.phase === 'ringing' || e.phase === 'waking')) { trace(e, 'server: answered by another phone'); finish(e, 'answered_elsewhere'); } // someone else's phone won the claim
        else if (d.ui_state === 'connected' && e.phase === 'answering') { e.serverConnected = true; maybeConnected(e); }
      }).catch(() => undefined);
    }, ms);
  };

  const doAnswer = async (e: Entry) => {
    if (e.phase === 'done' || e.phase === 'answering' || e.phase === 'connected' || !e.leg || !e.callUid) return;
    e.phase = 'answering';
    trace(e, 'answer received in JavaScript');
    // From here the ring-wait deadline must NOT fire (it would hang up a call that is being answered or already connected).
    if (e.deadline) { deps.clearTimeout(e.deadline); e.deadline = null; }
    const callUid = e.callUid;
    void Promise.resolve(deps.cleanup?.(callUid)).catch(() => undefined); // answering replaces the incoming alert at once
    e.answerTimer = deps.setTimeout(() => {
      if (e.phase !== 'answering') return;
      trace(e, 'answer timed out: audio or bridge did not come up');
      void e.api.hangupCall(callUid).catch(() => undefined); // releases the server call and the caller's leg
      finish(e, 'failed', { hangupLeg: true });
    }, ANSWER_MS);
    watchServer(e, WATCH_ANSWERING_MS);
    if (!(await deps.ensureMic())) { trace(e, 'microphone not allowed'); void e.api.declineCall(callUid).catch(() => undefined); finish(e, 'failed', { hangupLeg: true }); return; }
    // The provider may have ended this invitation while the microphone prompt / the server lookup was pending. Its peer connection is
    // then closed for good (that is exactly "Peer connection not created"): never claim the call, never answer it, never invent a new peer.
    if (e.legEnded || e.leg.state === 'ended') {
      trace(e, 'invitation already ended by the provider: not claimed, not answered');
      void e.api.declineCall(callUid).catch(() => undefined);
      finish(e, 'unanswered');
      return;
    }
    try {
      await e.api.answerCall(callUid); // the one-winner claim, BEFORE any audio
      e.claimed = true;
      trace(e, 'server claim accepted');
    } catch {
      trace(e, 'server claim refused (answered elsewhere or no longer ringing)');
      finish(e, 'answered_elsewhere'); // 409 (someone else won) or no longer ringing
      return;
    }
    // Declined / ended on the OS screen while the claim was in flight: the server now thinks THIS phone holds the call. Release it.
    if ((e.phase as Entry['phase']) === 'done') { void e.api.hangupCall(callUid).catch(() => undefined); return; }
    if (e.legEnded || (e.leg.state as string) === 'ended') {
      trace(e, 'invitation ended while the claim was in flight: releasing the call');
      void e.api.hangupCall(callUid).catch(() => undefined);
      finish(e, 'failed');
      return;
    }
    try {
      trace(e, 'SDK answer attempted');
      await e.leg.answer();
      trace(e, 'SDK answer resolved');
      e.sdkAnswered = true;
      // The server already accepted this phone's claim and the provider acknowledged the answer: the call is live. Waiting for a server poll
      // to say so made the call depend on a timer, which does not run while the app is in the background; the OS then ended a call that was
      // never marked active. The poll still runs and ends the call if the server reports it over.
      e.serverConnected = true;
      maybeConnected(e);
    } catch (err) {
      trace(e, `SDK answer failed: ${err instanceof Error ? err.message.slice(0, 60) : 'error'}`);
      void e.api.hangupCall(callUid).catch(() => undefined);
      finish(e, 'failed', { hangupLeg: true });
    }
  };

  /** Takes ownership of an invitation SYNCHRONOUSLY (state + SDK events subscribed before any await) and then verifies it with the server. */
  const onLeg = async (e: Entry, leg: VoiceLeg) => {
    if (e.phase === 'done' || e.leg) return; // one leg per wake-up
    e.leg = leg;
    if (leg.clientId) e.clientId = leg.clientId;
    if (e.lineTimer) { deps.clearTimeout(e.lineTimer); e.lineTimer = null; }
    e.offOffer?.(); e.offOffer = null;
    e.legEnded = leg.state === 'ended';
    e.offDiag = leg.onDiag ? leg.onDiag((step) => trace(e, `sdk: ${step}`)) : null;
    e.offLeg = leg.onState((st) => {
      trace(e, `provider leg state: ${st}`);
      if (st !== 'ended') return;
      e.legEnded = true; // its peer connection is closed: it can never be answered
      if ((e.phase as Entry['phase']) !== 'done') finish(e, e.phase === 'connected' ? 'remote_ended' : e.phase === 'answering' ? 'failed' : 'unanswered');
    });
    trace(e, `WebRTC invitation received (${leg.state})`);
    if (e.legEnded) { finish(e, 'unanswered'); return; }

    let ringing: Awaited<ReturnType<NativeApi['callsIncoming']>> = [];
    if (e.hint && !nativeCalls.handles(e.hint.id)) {
      ringing = [e.hint as unknown as (typeof ringing)[number]]; // already asked at wake-up and exactly one call was ringing: no second round trip
      trace(e, 'matching the invitation to the call the server named at wake-up');
    } else {
      try { ringing = await e.api.callsIncoming(); } catch { /* treated as not ringing */ }
    }
    if ((e.phase as Entry['phase']) === 'done') return;
    // The server decides which call this is. A call another wake-up (or the in-app softphone) already owns is never taken twice.
    const candidates = ringing.filter((c) => !nativeCalls.handles(c.id));
    trace(e, `${candidates.length} unowned ringing server call(s)`);
    // Never a guess. This client has its OWN calling credential and the server rings a person for at most one inbound call at a time, so
    // exactly one candidate is a certain match. Several would be a contradiction: refuse rather than answer a call that may be another's.
    const mine = candidates.length === 1 ? candidates[0] : undefined;
    if (candidates.length > 1) { trace(e, 'ambiguous: several ringing server calls, refusing to guess'); finish(e, 'unanswered'); return; }
    if (!mine) {
      // Not an incoming customer call. If this phone just placed a call, it is the staff-first audio leg of THAT call: the in-app softphone
      // owns it. Hand it back untouched (never hang it up, never close its client) instead of dismissing it.
      if (!e.ownsClient && nativeCalls.outboundPending()) {
        e.offLeg?.(); e.offLeg = null; e.offDiag?.(); e.offDiag = null;
        if (nativeCalls.handBackToApp(leg)) { trace(e, 'invitation is the outbound staff leg: handed back to the in-app softphone'); e.leg = null; finish(e, 'unanswered'); return; }
      }
      trace(e, 'invitation has no ringing server call for this person');
      finish(e, 'unanswered');
      return; // never answer a leg the server does not say rings this person
    }
    if (e.legEnded) { trace(e, 'invitation ended before the server match finished'); finish(e, 'unanswered'); return; }
    e.callUid = mine.id; e.phase = e.phase === 'waking' ? 'ringing' : e.phase;
    nativeCalls.own(mine.id);
    if (e.declineRequested) { void e.api.declineCall(mine.id).catch(() => undefined); finish(e, 'declined_elsewhere', { hangupLeg: true }); return; }
    trace(e, 'WebRTC invitation matched to the server call');
    applyIdentity(e, mine);
    watchServer(e);
    if (e.answerRequested) void doAnswer(e);
  };

  /** No in-app line to share: this call opens (and later closes) its own SDK client. */
  const openOwnClient = async (e: Entry, p: WakePayload) => {
    try {
      const client = deps.createClient();
      e.client = client; e.ownsClient = true; e.clientId = client.id;
      trace(e, 'own SDK client created');
      client.onIncomingLeg((leg) => { void onLeg(e, leg); });
      client.onError(() => undefined);
      // A phone woken from the background can have no usable network for the first second or two: the request then fails at once.
      // Retry a few times inside the ring window instead of dismissing a call that would have connected a moment later.
      let session: { login_token: string } | null = null;
      let lastErr: unknown = null;
      for (let attempt = 1; attempt <= 4 && !session; attempt++) {
        const began = Date.now();
        let guard: unknown = null;
        try {
          trace(e, `requesting a voice session (attempt ${attempt})`);
          // A request that never answers (a phone woken with no usable network) must not hold the call: give up on it and ask again.
          session = await Promise.race([
            e.api.callSession(),
            new Promise<never>((_, reject) => { guard = deps.setTimeout(() => reject(new Error(`no answer in ${SESSION_ATTEMPT_MS}ms`)), SESSION_ATTEMPT_MS); }),
          ]);
          deps.clearTimeout(guard as never);
          trace(e, `voice session ok (${Date.now() - began}ms)`);
        } catch (err) {
          if (guard !== null) deps.clearTimeout(guard as never);
          lastErr = err;
          trace(e, `voice session request failed (attempt ${attempt}): ${err instanceof Error ? err.message.replace(/\d{5,}/g, '#').slice(0, 50) : 'error'}`);
          if ((e.phase as Entry['phase']) === 'done' || attempt === 4) break;
          await new Promise<void>((resolve) => { deps.setTimeout(() => resolve(), 700 * attempt); });
        }
      }
      if (!session) throw lastErr ?? new Error('no session');
      if ((e.phase as Entry['phase']) === 'done') { client.disconnect('call ended before the socket opened'); return; }
      client.processPush?.(p.raw);
      await client.connect(session.login_token, { pushToken: deps.pushToken() });
    } catch (err) {
      trace(e, `own client could not start: ${err instanceof Error ? err.message.replace(/\d{5,}/g, '#').slice(0, 50) : 'error'}`);
      finish(e, 'failed'); // offline, expired session, calling unavailable: dismiss rather than ring a call that cannot connect
    }
  };

  const handleWake = async (p: WakePayload): Promise<void> => {
    starting += 1;
    try { await handleWakeInner(p); } finally { starting -= 1; notifyIdle(); }
  };
  const handleWakeInner = async (p: WakePayload): Promise<void> => {
    if (seen.has(p.uuid) || entries.has(p.uuid)) return; // a redelivered push: never a second ring or connection
    seen.add(p.uuid);
    if (seen.size > 50) seen.delete(seen.values().next().value as string);
    nativeCalls.markPending();
    const tid = newCallTraceId();
    // First paint is immediate and generic; the verified name replaces it.
    // The push's own number/name are never shown: Telnyx puts OUR line's number there. Neutral until the server names the caller.
    trace(tid, 'native push received');
    ui.displayIncoming(p.uuid, INCOMING, INCOMING);

    const ctx = await deps.loadContext();
    if (!ctx) { ui.end(p.uuid, 'failed'); return; } // signed out: nothing may ring
    const e: Entry = { uuid: p.uuid, ctx, api: deps.createApi(ctx), client: null, leg: null, callUid: null, phase: 'waking', answerRequested: false, watch: null, deadline: null, answerTimer: null, identified: false, sdkAnswered: false, serverConnected: false, claimed: false, offLeg: null, tid, clientId: undefined, ownsClient: false, heldLine: false, legEnded: false, offDiag: null, offOffer: null, lineTimer: null };
    entries.set(p.uuid, e);
    if (earlyAnswers.delete(p.uuid)) e.answerRequested = true;
    if (earlyEnds.delete(p.uuid)) e.declineRequested = true;
    e.deadline = deps.setTimeout(() => { trace(e, 'no verified call within the ring window'); finish(e, 'unanswered', { hangupLeg: true }); }, WAIT_FOR_CALL_MS);
    void resolveIdentity(e); // name the caller now, without waiting for the audio invitation

    const line = nativeCalls.line();
    if (line && line.isConnected?.()) {
      // Telnyx delivers the invitation to every socket on this credential, so the in-app line already holds it. Adopt THAT leg (and its
      // peer) rather than opening a competing second socket whose connect/hang-up could end the shared leg.
      e.client = line; e.clientId = line.id;
      trace(e, 'in-app line is connected: adopting its invitation (no second socket)');
      const take = (orSole: boolean) => {
        if (e.phase === 'done' || e.leg) return true;
        const t = nativeCalls.takeOffered(p.uuid, orSole);
        if (!t) return false;
        e.heldLine = true; nativeCalls.holdLine();
        trace(e, t.byId ? 'line invitation matched by provider call id' : 'line invitation taken (the only one waiting)');
        void onLeg(e, t.leg);
        return true;
      };
      if (!take(p.orphan === true)) {
        e.offOffer = nativeCalls.onOffer(() => { take(false); });
        e.lineTimer = deps.setTimeout(() => {
          e.lineTimer = null;
          if (e.leg || e.phase === 'done') return;
          e.offOffer?.(); e.offOffer = null;
          if (take(true)) return;
          trace(e, 'no invitation on the line: opening its own socket');
          void openOwnClient(e, p);
        }, LINE_WAIT_MS);
      }
      return;
    }
    trace(e, 'no connected in-app line yet: opening its own socket');
    await openOwnClient(e, p);
  };

  ui.onAnswer((uuid) => {
    const e = entries.get(uuid);
    if (!e) { earlyAnswers.add(uuid); if (earlyAnswers.size > 10) earlyAnswers.delete(earlyAnswers.values().next().value as string); return; }
    trace(e, 'native Answer pressed');
    e.answerRequested = true; // the leg may not have arrived yet: answer as soon as it is verified
    void doAnswer(e);
  });

  ui.onEnd((uuid) => {
    const e = entries.get(uuid);
    if (e && !e.callUid && e.phase === 'waking') {
      // Declined before the server confirmed which call this is: close the OS screen now, but keep the connection until the call is
      // verified, then decline it on the server (otherwise the caller keeps ringing until timeout).
      e.declineRequested = true; ui.end(e.uuid, 'declined_elsewhere'); return;
    }
    if (!e) { earlyEnds.add(uuid); if (earlyEnds.size > 10) earlyEnds.delete(earlyEnds.values().next().value as string); return; }
    if (e.callUid && (e.phase === 'connected' || e.claimed)) void e.api.hangupCall(e.callUid).catch(() => undefined);
    else if (e.callUid && (e.phase === 'ringing' || e.phase === 'answering')) void e.api.declineCall(e.callUid).catch(() => undefined);
    finish(e, 'remote_ended', { hangupLeg: true });
  });

  ui.onMute((uuid, muted) => { entries.get(uuid)?.leg?.setMuted(muted); });

  return {
    handleWake,
    /** Sign-out / account switch: nothing of the previous account may keep ringing. */
    teardown() {
      for (const e of [...entries.values()]) {
        if (e.callUid && (e.phase === 'connected' || e.claimed)) void e.api.hangupCall(e.callUid).catch(() => undefined);
        else if (e.callUid && (e.phase === 'ringing' || e.phase === 'answering')) void e.api.declineCall(e.callUid).catch(() => undefined);
        if (e.ownsClient) e.client?.disablePush?.();
        finish(e, 'failed', { hangupLeg: true });
      }
      nativeCalls.releaseAll();
      seen.clear(); earlyAnswers.clear(); earlyEnds.clear();
    },
    activeCount: () => entries.size,
    /**
     * Resolves when no call is left (or after `maxMs`). The Android wake-up task must not return before that: Expo releases the headless
     * runtime shortly after the task returns, which freezes timers and closes the calling socket in the middle of the call.
     */
    untilIdle(maxMs: number): Promise<void> {
      return new Promise<void>((resolve) => {
        if (entries.size === 0 && starting === 0) { resolve(); return; }
        let timer: unknown = null;
        const done = () => { if (timer !== null) deps.clearTimeout(timer as never); idleWaiters.delete(done); resolve(); };
        idleWaiters.add(done);
        timer = deps.setTimeout(done, maxMs);
      });
    },
    /** Records a lifecycle step (e.g. an app-state change) in every active call's own trace. */
    noteAll(step: string) { for (const e of entries.values()) trace(e, step); },
  };
}
export type NativeCallController = ReturnType<typeof createNativeCallController>;
