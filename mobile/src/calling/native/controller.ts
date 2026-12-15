import type { VoiceClient, VoiceLeg } from '../voiceClient';
import { nativeCalls } from './registry';
import type { NativeApi, NativeCtx, NativeDeps, WakePayload } from './types';

const WAIT_FOR_CALL_MS = 30_000;
const WATCH_MS = 2_000;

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
  deadline: unknown;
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
  const entries = new Map<string, Entry>();
  const seen = new Set<string>(); // wake-up ids already handled (a push can be redelivered)
  const earlyEnds = new Set<string>(); // declined on the OS screen before this process read the wake-up
  const earlyAnswers = new Set<string>(); // answered on the OS screen before this process had even read the wake-up (Android cold start)

  const finish = (e: Entry, reason: Parameters<typeof ui.end>[1], opts: { hangupLeg?: boolean } = {}) => {
    if (e.phase === 'done') return;
    e.phase = 'done';
    if (e.watch) deps.clearInterval(e.watch);
    if (e.deadline) deps.clearTimeout(e.deadline);
    e.offLeg?.(); e.offLeg = null;
    if (opts.hangupLeg) { try { e.leg?.hangup(); } catch { /* already gone */ } }
    if (e.callUid) nativeCalls.release(e.callUid);
    ui.end(e.uuid, reason);
    try { e.client?.disconnect(); } catch { /* ignore */ }
    entries.delete(e.uuid);
  };

  const watchServer = (e: Entry) => {
    if (e.watch) deps.clearInterval(e.watch);
    e.watch = deps.setInterval(() => {
      if (!e.callUid || e.phase === 'done') return;
      e.api.callDetail(e.callUid).then((d) => {
        if (e.phase === 'done') return;
        if (d.ui_state === 'ended' || d.ui_state === 'failed') finish(e, e.phase === 'connected' ? 'remote_ended' : 'unanswered', { hangupLeg: true });
        else if (d.ui_state === 'connected' && e.phase === 'ringing') finish(e, 'answered_elsewhere'); // someone else's phone won the claim
      }).catch(() => undefined);
    }, WATCH_MS);
  };

  const doAnswer = async (e: Entry) => {
    if (e.phase === 'done' || e.phase === 'answering' || e.phase === 'connected' || !e.leg || !e.callUid) return;
    e.phase = 'answering';
    if (!(await deps.ensureMic())) { void e.api.declineCall(e.callUid).catch(() => undefined); finish(e, 'failed', { hangupLeg: true }); return; }
    try {
      await e.api.answerCall(e.callUid); // the one-winner claim, BEFORE any audio
    } catch {
      finish(e, 'answered_elsewhere'); // 409 (someone else won) or no longer ringing
      return;
    }
    // Declined / ended on the OS screen while the claim was in flight: the server now thinks THIS phone holds the call. Release it.
    if ((e.phase as Entry['phase']) === 'done') { void e.api.hangupCall(e.callUid).catch(() => undefined); return; }
    try {
      await e.leg.answer();
      if ((e.phase as Entry['phase']) !== 'done') { e.phase = 'connected'; ui.setCallConnected(e.uuid); }
    } catch {
      void e.api.hangupCall(e.callUid).catch(() => undefined);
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
    if (!mine) { finish(e, 'unanswered'); return; } // never answer a leg the server does not say rings this person
    e.leg = leg; e.callUid = mine.id; e.phase = e.phase === 'waking' ? 'ringing' : e.phase;
    nativeCalls.own(mine.id);
    if (e.declineRequested) { void e.api.declineCall(mine.id).catch(() => undefined); finish(e, 'declined_elsewhere', { hangupLeg: true }); return; }
    const number = mine.contact?.phone ?? mine.caller ?? 'Unknown caller';
    const who = mine.contact?.name ?? number;
    ui.updateDisplay(e.uuid, number, e.ctx.businessName ? `${who} · ${e.ctx.businessName}` : who, { name: who, business: e.ctx.businessName });
    e.offLeg = leg.onState((st) => { if (st === 'ended' && (e.phase as Entry['phase']) !== 'done') finish(e, e.phase === 'connected' ? 'remote_ended' : 'unanswered'); });
    watchServer(e);
    if (e.answerRequested) void doAnswer(e);
  };

  const handleWake = async (p: WakePayload): Promise<void> => {
    if (seen.has(p.uuid) || entries.has(p.uuid)) return; // a redelivered push: never a second ring or connection
    seen.add(p.uuid);
    if (seen.size > 50) seen.delete(seen.values().next().value as string);
    nativeCalls.markPending();
    // First paint is immediate and generic; the verified name replaces it.
    ui.displayIncoming(p.uuid, p.number ?? 'Unknown caller', p.name ?? p.number ?? 'MotionGrove call');

    const ctx = await deps.loadContext();
    if (!ctx) { ui.end(p.uuid, 'failed'); return; } // signed out: nothing may ring
    const e: Entry = { uuid: p.uuid, ctx, api: deps.createApi(ctx), client: null, leg: null, callUid: null, phase: 'waking', answerRequested: false, watch: null, deadline: null, offLeg: null };
    entries.set(p.uuid, e);
    if (earlyAnswers.delete(p.uuid)) e.answerRequested = true;
    if (earlyEnds.delete(p.uuid)) e.declineRequested = true;
    e.deadline = deps.setTimeout(() => finish(e, 'unanswered', { hangupLeg: true }), WAIT_FOR_CALL_MS);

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
    if (e.callUid && e.phase === 'connected') void e.api.hangupCall(e.callUid).catch(() => undefined);
    else if (e.callUid && (e.phase === 'ringing' || e.phase === 'answering')) void e.api.declineCall(e.callUid).catch(() => undefined);
    finish(e, 'remote_ended', { hangupLeg: true });
  });

  ui.onMute((uuid, muted) => { entries.get(uuid)?.leg?.setMuted(muted); });

  return {
    handleWake,
    /** Sign-out / account switch: nothing of the previous account may keep ringing. */
    teardown() {
      for (const e of [...entries.values()]) {
        if (e.callUid && (e.phase === 'ringing' || e.phase === 'answering')) void e.api.declineCall(e.callUid).catch(() => undefined);
        else if (e.callUid && e.phase === 'connected') void e.api.hangupCall(e.callUid).catch(() => undefined);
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
