import type { VoiceClient, VoiceLeg } from '../voiceClient';
import { formatPhone } from '../phone';
import { nativeCalls } from './registry';
import type { NativeApi, NativeCtx, NativeDeps, WakePayload } from './types';

// Until the call is verified and claimed: the 45 s ring window plus slack. Cancelled the moment the person answers, so it can never cut
// off a call that is being answered or already connected.
const WAIT_FOR_CALL_MS = 50_000;
// From Answer to "audio really up and the server confirms the bridge". Bounded: a connection that cannot come up is reported and cleaned
// up (server call released, audio leg closed, OS screen dismissed), never left on "Connecting…".
const ANSWER_MS = 20_000;
const WATCH_MS = 2_000;
const WATCH_ANSWERING_MS = 1_000;
const PRIVATE_NAME = 'Private number';
const INCOMING = 'Incoming call';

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
  identified: boolean; // the server named the caller: nothing later (a duplicate push, a late leg) may overwrite it
  sdkAnswered: boolean;
  serverConnected: boolean;
  claimed: boolean; // the server holds this call for THIS phone
  offLeg: (() => void) | null;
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
  const trace = (step: string) => { try { deps.trace?.(step); } catch { /* diagnostics never break a call */ } };
  const entries = new Map<string, Entry>();
  const seen = new Set<string>(); // wake-up ids already handled (a push can be redelivered)
  const earlyEnds = new Set<string>(); // declined on the OS screen before this process read the wake-up
  const earlyAnswers = new Set<string>(); // answered on the OS screen before this process had even read the wake-up (Android cold start)

  const finish = (e: Entry, reason: Parameters<typeof ui.end>[1], opts: { hangupLeg?: boolean } = {}) => {
    if (e.phase === 'done') return;
    e.phase = 'done';
    if (e.watch) deps.clearInterval(e.watch);
    if (e.deadline) deps.clearTimeout(e.deadline);
    if (e.answerTimer) deps.clearTimeout(e.answerTimer);
    e.watch = e.deadline = e.answerTimer = null;
    e.offLeg?.(); e.offLeg = null;
    if (opts.hangupLeg) { try { e.leg?.hangup(); } catch { /* already gone */ } }
    if (e.callUid) nativeCalls.release(e.callUid);
    ui.end(e.uuid, reason);
    // Every presentation of this call goes with it: the OS call screen above and any visible call notification the push drew.
    void Promise.resolve(deps.cleanup?.(e.callUid)).then((n) => trace(`notification cleanup removed ${n ?? 0}`)).catch(() => undefined);
    trace(`call ended (${reason}); OS call screen dismissed`);
    try { e.client?.disconnect(); } catch { /* ignore */ }
    entries.delete(e.uuid);
  };

  /** Only when BOTH the audio leg answered and the server says the caller is bridged is the call shown as connected (and timed). */
  const maybeConnected = (e: Entry) => {
    if (e.phase !== 'answering' || !e.sdkAnswered || !e.serverConnected) return;
    e.phase = 'connected';
    if (e.answerTimer) { deps.clearTimeout(e.answerTimer); e.answerTimer = null; }
    trace('connected (audio answered and server confirmed the bridge)');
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
    trace(`caller identified from server (${name ? 'saved contact' : formatted ? 'unsaved number' : 'withheld'})`);
  };

  const resolveIdentity = async (e: Entry) => {
    try {
      const ringing = await e.api.callsIncoming();
      const mine = ringing.filter((c) => !nativeCalls.handles(c.id));
      if (mine.length === 1) applyIdentity(e, mine[0]);
    } catch { /* the leg path resolves it too */ }
  };

  const watchServer = (e: Entry, ms = WATCH_MS) => {
    if (e.watch) deps.clearInterval(e.watch);
    e.watch = deps.setInterval(() => {
      if (!e.callUid || e.phase === 'done') return;
      e.api.callDetail(e.callUid).then((d) => {
        if (e.phase === 'done') return;
        if (d.ui_state === 'ended' || d.ui_state === 'failed') { trace(`server reports the call ${d.ui_state}`); finish(e, e.phase === 'connected' ? 'remote_ended' : e.phase === 'answering' ? 'failed' : 'unanswered', { hangupLeg: true }); }
        else if (d.ui_state === 'connected' && e.phase === 'ringing') { trace('server: answered by another phone'); finish(e, 'answered_elsewhere'); } // someone else's phone won the claim
        else if (d.ui_state === 'connected' && e.phase === 'answering') { e.serverConnected = true; maybeConnected(e); }
      }).catch(() => undefined);
    }, ms);
  };

  const doAnswer = async (e: Entry) => {
    if (e.phase === 'done' || e.phase === 'answering' || e.phase === 'connected' || !e.leg || !e.callUid) return;
    e.phase = 'answering';
    trace('answer received in JavaScript');
    // From here the ring-wait deadline must NOT fire (it would hang up a call that is being answered or already connected).
    if (e.deadline) { deps.clearTimeout(e.deadline); e.deadline = null; }
    const callUid = e.callUid;
    void Promise.resolve(deps.cleanup?.(callUid)).catch(() => undefined); // answering replaces the incoming alert at once
    e.answerTimer = deps.setTimeout(() => {
      if (e.phase !== 'answering') return;
      trace('answer timed out: audio or bridge did not come up');
      void e.api.hangupCall(callUid).catch(() => undefined); // releases the server call and the caller's leg
      finish(e, 'failed', { hangupLeg: true });
    }, ANSWER_MS);
    watchServer(e, WATCH_ANSWERING_MS);
    if (!(await deps.ensureMic())) { trace('microphone not allowed'); void e.api.declineCall(callUid).catch(() => undefined); finish(e, 'failed', { hangupLeg: true }); return; }
    try {
      await e.api.answerCall(callUid); // the one-winner claim, BEFORE any audio
      e.claimed = true;
      trace('server claim accepted');
    } catch {
      trace('server claim refused (answered elsewhere or no longer ringing)');
      finish(e, 'answered_elsewhere'); // 409 (someone else won) or no longer ringing
      return;
    }
    // Declined / ended on the OS screen while the claim was in flight: the server now thinks THIS phone holds the call. Release it.
    if ((e.phase as Entry['phase']) === 'done') { void e.api.hangupCall(callUid).catch(() => undefined); return; }
    try {
      trace('SDK answer attempted');
      await e.leg.answer();
      trace('SDK answer resolved');
      e.sdkAnswered = true;
      maybeConnected(e);
    } catch (err) {
      trace(`SDK answer failed: ${err instanceof Error ? err.message.slice(0, 60) : 'error'}`);
      void e.api.hangupCall(callUid).catch(() => undefined);
      finish(e, 'failed', { hangupLeg: true });
    }
  };

  const onLeg = async (e: Entry, leg: VoiceLeg) => {
    if (e.phase === 'done' || e.leg) return; // one leg per wake-up
    let ringing: Awaited<ReturnType<NativeApi['callsIncoming']>> = [];
    try { ringing = await e.api.callsIncoming(); } catch { /* treated as not ringing */ }
    if ((e.phase as Entry['phase']) === 'done') return;
    // The server decides which call this is. A call another wake-up (or the in-app softphone) already owns is never taken twice.
    const mine = ringing.find((c) => !nativeCalls.handles(c.id));
    if (!mine) { trace('invitation has no ringing server call for this person'); finish(e, 'unanswered'); return; } // never answer a leg the server does not say rings this person
    e.leg = leg; e.callUid = mine.id; e.phase = e.phase === 'waking' ? 'ringing' : e.phase;
    nativeCalls.own(mine.id);
    if (e.declineRequested) { void e.api.declineCall(mine.id).catch(() => undefined); finish(e, 'declined_elsewhere', { hangupLeg: true }); return; }
    trace('WebRTC invitation matched to the server call');
    applyIdentity(e, mine);
    e.offLeg = leg.onState((st) => {
      trace(`provider leg state: ${st}`);
      if (st === 'ended' && (e.phase as Entry['phase']) !== 'done') finish(e, e.phase === 'connected' ? 'remote_ended' : e.phase === 'answering' ? 'failed' : 'unanswered');
    });
    watchServer(e);
    if (e.answerRequested) void doAnswer(e);
  };

  const handleWake = async (p: WakePayload): Promise<void> => {
    if (seen.has(p.uuid) || entries.has(p.uuid)) return; // a redelivered push: never a second ring or connection
    seen.add(p.uuid);
    if (seen.size > 50) seen.delete(seen.values().next().value as string);
    nativeCalls.markPending();
    // First paint is immediate and generic; the verified name replaces it.
    // The push's own number/name are never shown: Telnyx puts OUR line's number there. Neutral until the server names the caller.
    trace('native push received');
    ui.displayIncoming(p.uuid, INCOMING, INCOMING);

    const ctx = await deps.loadContext();
    if (!ctx) { ui.end(p.uuid, 'failed'); return; } // signed out: nothing may ring
    const e: Entry = { uuid: p.uuid, ctx, api: deps.createApi(ctx), client: null, leg: null, callUid: null, phase: 'waking', answerRequested: false, watch: null, deadline: null, answerTimer: null, identified: false, sdkAnswered: false, serverConnected: false, claimed: false, offLeg: null };
    entries.set(p.uuid, e);
    if (earlyAnswers.delete(p.uuid)) e.answerRequested = true;
    if (earlyEnds.delete(p.uuid)) e.declineRequested = true;
    e.deadline = deps.setTimeout(() => { trace('no verified call within the ring window'); finish(e, 'unanswered', { hangupLeg: true }); }, WAIT_FOR_CALL_MS);
    void resolveIdentity(e); // name the caller now, without waiting for the audio invitation

    try {
      const client = deps.createClient();
      e.client = client;
      client.onIncomingLeg((leg) => { void onLeg(e, leg); });
      client.onError(() => undefined);
      const session = await e.api.callSession();
      if ((e.phase as Entry['phase']) === 'done') { client.disconnect(); return; }
      client.processPush?.(p.raw);
      await client.connect(session.login_token, { pushToken: deps.pushToken() });
    } catch {
      finish(e, 'failed'); // offline, expired session, calling unavailable: dismiss rather than ring a call that cannot connect
    }
  };

  ui.onAnswer((uuid) => {
    const e = entries.get(uuid);
    if (!e) { earlyAnswers.add(uuid); if (earlyAnswers.size > 10) earlyAnswers.delete(earlyAnswers.values().next().value as string); return; }
    trace('native Answer pressed');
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
        e.client?.disablePush?.();
        finish(e, 'failed', { hangupLeg: true });
      }
      nativeCalls.releaseAll();
      seen.clear(); earlyAnswers.clear(); earlyEnds.clear();
    },
    activeCount: () => entries.size,
  };
}
export type NativeCallController = ReturnType<typeof createNativeCallController>;
