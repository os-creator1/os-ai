import { ambientStep, newClientId } from './callTrace';
import type { LegState, VoiceClient, VoiceLeg } from './voiceClient';

/**
 * Telnyx's React Native WebRTC SDK behind the VoiceClient seam. Required lazily so Jest and the web preview never load the native
 * WebRTC module. Only a short-lived login token is ever passed to it: no SIP password, API key or provider credential is on the phone.
 *
 * Every client has its own id and records why it was created, connected and closed. Every leg records the SDK's own lifecycle for its
 * peer connection (created / microphone / SDP / ICE / closed and by which SDK function) and the provider's hang-up reason, so a call that
 * "fails to answer" can be told apart from one whose peer was closed underneath it.
 */
function mapState(s: string): LegState {
  switch (s) {
    case 'active': case 'held': return 'active';
    case 'connecting': return 'connecting';
    case 'ended': case 'dropped': return 'ended';
    default: return 'ringing'; // new, ringing
  }
}

const short = (e: unknown) => (e instanceof Error ? e.message : String(e ?? 'error')).replace(/\d{5,}/g, '#').slice(0, 70);

/** Names of the SDK functions that led here (function names only, never arguments or values). */
function who(): string {
  try {
    const lines = String(new Error().stack ?? '').split('\n').slice(3, 7);
    const names = lines.map((l) => /at (?:async )?(?:[\w$]+\.)?([\w$]+)/.exec(l)?.[1]).filter((n): n is string => !!n && n !== 'who' && n !== 'anonymous');
    return names.slice(0, 3).join('<') || 'unknown';
  } catch { return 'unknown'; }
}

type Emit = (step: string) => void;

/** Watches the peer connection of one call without changing what it does. Best effort: observation must never break a call. */
export const ICE_WAIT_MS = 4000;
/** Once a public (server-reflexive or relay) address is known the answer is usable: wait only this long for more, not the full limit. */
export const ICE_GRACE_MS = 250;
/** How long a wake-up login may stay silent before an ordinary login is also tried. */
export const PLAIN_LOGIN_AFTER_MS = 3000;

export function instrumentPeer(call: any, emit: Emit, iceWaitMs: number = ICE_WAIT_MS): void {
  try {
    const peer = call?.peer;
    if (!peer || peer.__mgObserved) return;
    peer.__mgObserved = true;
    emit(`peer present (instance ${peer.instance ? 'created' : 'MISSING'})`);
    const wrap = (name: string, label: string) => {
      const orig = peer[name];
      if (typeof orig !== 'function') return;
      peer[name] = (...args: unknown[]) => {
        emit(`${label} started`);
        let r: unknown;
        try { r = orig(...args); } catch (e) { emit(`${label} threw: ${short(e)}`); throw e; }
        if (r && typeof (r as Promise<unknown>).then === 'function') {
          return (r as Promise<unknown>).then((v) => { emit(`${label} done`); return v; }, (e) => { emit(`${label} failed: ${short(e)}`); throw e; });
        }
        return r;
      };
    };
    wrap('attachLocalStream', 'microphone capture');
    wrap('createAnswer', 'SDP answer creation');
    wrap('waitForIceGatheringComplete', 'ICE gathering');
    // The SDK waits for an ICE-complete signal with no timeout. On a push-woken background client that signal can
    // never arrive, which left the call on "Connecting" until the caller gave up. Bound the wait and answer with the
    // candidates gathered so far; the trace records how many there were.
    const waitIce = peer.waitForIceGatheringComplete;
    if (typeof waitIce === 'function') {
      peer.waitForIceGatheringComplete = () => {
        let timer: ReturnType<typeof setTimeout> | undefined;
        const limit = new Promise<unknown>((resolve) => {
          timer = setTimeout(() => {
            const sdp = String(peer.localDescription?.sdp ?? '');
            const n = (sdp.match(/^a=candidate:/gm) ?? []).length;
            emit(`ICE gathering still incomplete after ${iceWaitMs}ms: answering with ${n} candidate(s) (state ${String(peer.instance?.iceGatheringState ?? 'unknown')})`);
            resolve(peer);
          }, iceWaitMs);
        });
        const done = Promise.resolve(waitIce.call(peer)).finally(() => { if (timer) clearTimeout(timer); });
        // The SDK's own wait finishes through a debounce timer. Resolve from the gathering events themselves as well, so completion never
        // depends on a timer firing (timers can be late or stopped while the app is in the background).
        let offEvents: () => void = () => undefined;
        const viaEvents = new Promise<unknown>((resolve) => {
          const inst = peer.instance;
          if (!inst || typeof inst.addEventListener !== 'function') return;
          const finish = (why: string) => { emit(`ICE gathering complete (${why})`); resolve(peer); };
          if (inst.iceGatheringState === 'complete') { finish('already'); return; }
          const onState = () => { if (inst.iceGatheringState === 'complete') finish('event'); };
          let graceSet = false;
          const onCand = (ev: { candidate?: unknown }) => {
            if (!ev?.candidate) { finish('end of candidates'); return; }
            const text = String((ev.candidate as { candidate?: unknown }).candidate ?? '');
            if (!graceSet && /\btyp (srflx|relay)\b/.test(text)) { graceSet = true; setTimeout(() => finish('public address found'), ICE_GRACE_MS); }
          };
          inst.addEventListener('icegatheringstatechange', onState);
          inst.addEventListener('icecandidate', onCand);
          offEvents = () => { try { inst.removeEventListener?.('icegatheringstatechange', onState); inst.removeEventListener?.('icecandidate', onCand); } catch { /* ignore */ } };
        });
        return Promise.race([done, limit, viaEvents]).finally(() => { offEvents(); if (timer) clearTimeout(timer); });
      };
    }
    const close = peer.close;
    if (typeof close === 'function') {
      peer.close = (...args: unknown[]) => { emit(`peer.close called (state ${String(call.state)}) via ${who()}`); return close(...args); };
    }
    const hangup = call.hangup;
    if (typeof hangup === 'function') {
      call.hangup = (...args: unknown[]) => { emit(`local hangup() called (state ${String(call.state)}) via ${who()}`); return hangup(...args); };
    }
    const dispose = call.disposePeer;
    if (typeof dispose === 'function') {
      call.disposePeer = (...args: unknown[]) => { emit(`disposePeer called via ${who()}`); return dispose(...args); };
    }
  } catch { /* never break a call for diagnostics */ }
}

function wrap(call: any, clientId: string, extra: (cb: Emit) => void): VoiceLeg {
  const listeners = new Set<(s: LegState) => void>();
  const diag = new Set<Emit>();
  const buffered: string[] = [];
  const emit: Emit = (step) => {
    if (buffered.length < 60) buffered.push(step);
    diag.forEach((cb) => { try { cb(step); } catch { /* ignore */ } });
  };
  const onState = (_c: unknown, state: string) => { emit(`sdk call state: ${state}`); listeners.forEach((l) => l(mapState(state))); };
  call.on('telnyx.call.state', onState);
  extra(emit);
  instrumentPeer(call, emit);
  return {
    get id() { return String(call.callId); },
    clientId,
    get direction() { return call.direction === 'outbound' ? 'outbound' as const : 'inbound' as const; },
    get state() { return mapState(call.state); },
    answer: () => {
      emit('sdk answer() called');
      return Promise.resolve(call.answer()).then(() => { emit('sdk answer() resolved (answer signalling acknowledged)'); }, (e) => { emit(`sdk answer() rejected: ${short(e)}`); throw e; });
    },
    hangup: () => { try { call.hangup(); } catch { /* already gone */ } },
    setMuted: (m) => { try { m ? call.mute() : call.unmute(); } catch { /* ignore */ } },
    sendDtmf: (d) => Promise.resolve(call.dtmf(d)),
    onState: (cb) => { listeners.add(cb); return () => { listeners.delete(cb); }; },
    onDiag: (cb) => { buffered.forEach((s) => cb(s)); diag.add(cb); return () => { diag.delete(cb); }; },
  };
}

export function createTelnyxClient(): VoiceClient {
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const { TelnyxRTC } = require('@telnyx/react-native-voice-sdk');
  const id = newClientId();
  const note = (step: string) => ambientStep(step, id);
  let rtc: any = null;
  const incoming = new Set<(leg: VoiceLeg) => void>();
  const errors = new Set<(m: string) => void>();
  const legEmits = new Map<string, Emit>(); // provider call id -> that leg's diagnostics emitter (for client-level events)
  let pendingPush: unknown = null;
  let closeDelay = 0;
  note('client created');

  return {
    id,
    processPush(payload: unknown) { pendingPush = payload; note('wake-up payload handed to this client'); },
    disablePush() { try { rtc?.disablePushNotification?.(); closeDelay = 600; note('push disabled for this phone'); } catch { /* ignore */ } },
    async connect(loginToken: string, opts?: { pushToken?: string | null }) {
      if (rtc) { note('connect: closing the previous socket of this client first'); try { rtc.disconnect?.(); } catch { /* ignore */ } }
      const push = pendingPush; pendingPush = null;
      note(`connecting${push ? ' (with wake-up payload)' : ''}${opts?.pushToken ? ' (push token set)' : ''}`);
      const live = new Set<any>(); // sockets still in play: only these may report events
      const make = (withWakePayload: boolean) => {
        // The wake-up address is passed to Telnyx at login: that is what lets Telnyx push this phone when a call is dialled to it.
        const r = new TelnyxRTC({ login_token: loginToken, ...(opts?.pushToken ? { pushNotificationDeviceToken: opts.pushToken, pushWhenActive: true } : {}) });
        if (withWakePayload && push) r.processVoIPNotification?.(push);
        live.add(r);
        r.on('telnyx.call.incoming', (call: any) => {
          if (!live.has(r)) return;
          note('invitation received');
          const leg = wrap(call, id, (emit) => { legEmits.set(String(call.callId), emit); emit('invitation received on this client'); });
          incoming.forEach((cb) => cb(leg));
        });
        // The provider's own reason when it ends a call underneath us (cause / SIP code), correlated by call: this tells a caller hang-up
        // from a competing socket or the server cancelling the leg.
        r.on('telnyx.call.remoteEnded', (_uuid: unknown, reason: any) => {
          if (!live.has(r)) return;
          const m = `provider ended the call: cause=${String(reason?.cause ?? '?')} code=${String(reason?.causeCode ?? '?')} sip=${String(reason?.sipCode ?? '?')}`;
          note(m);
          legEmits.forEach((emit) => emit(m));
        });
        r.on('telnyx.client.error', (e: unknown) => { if (!live.has(r)) return; note(`client error: ${short(e)}`); errors.forEach((cb) => cb(e instanceof Error ? e.message : 'Calling connection error')); });
        return r;
      };
      const first = make(true);
      rtc = first;
      await new Promise<void>((resolve, reject) => {
        let done = false;
        let pending = 1;
        let grace: ReturnType<typeof setTimeout> | null = null;
        const total = setTimeout(() => { if (!done) { done = true; if (grace) clearTimeout(grace); reject(new Error('Calling did not connect in time.')); } }, 15000);
        const win = (r: any, how: string) => {
          if (done) return;
          done = true; clearTimeout(total); if (grace) clearTimeout(grace);
          note(`socket ready${live.size > 1 ? ` (${how} login answered first)` : ''}`);
          live.forEach((o) => { if (o !== r) { live.delete(o); try { o.disconnect?.(); } catch { /* ignore */ } } });
          rtc = r;
          resolve();
        };
        const lose = (e: unknown) => {
          if (done) return;
          pending -= 1;
          if (pending > 0) { note(`one login failed (${short(e)}); waiting for the other`); return; }
          done = true; clearTimeout(total); if (grace) clearTimeout(grace);
          reject(e instanceof Error ? e : new Error('Calling sign-in was refused.'));
        };
        const watch = (r: any, how: string) => {
          r.on('telnyx.client.ready', () => win(r, how));
          r.on('telnyx.client.error', (e: unknown) => lose(e));
          // connect() rejects when the provider refuses the login (e.g. an expired or invalid token): surface that reason now instead of
          // letting it become an unhandled rejection and a silent 15-second "did not connect in time".
          Promise.resolve(r.connect()).catch((e: unknown) => lose(e));
        };
        watch(first, 'wake-up');
        if (push) {
          // A login that carries the wake-up payload has been seen to get NO reply at all from Telnyx on a swiped-away phone, while an ordinary
          // login answers in about a second. If it is silent, also try the ordinary one and keep whichever answers first.
          grace = setTimeout(() => {
            if (done) return;
            note(`wake-up login got no reply in ${PLAIN_LOGIN_AFTER_MS}ms: also trying an ordinary login`);
            pending += 1;
            watch(make(false), 'ordinary');
          }, PLAIN_LOGIN_AFTER_MS);
        }
      });
    },
    isConnected() { try { return rtc ? rtc.connected !== false : false; } catch { return false; } },
    disconnect(reason?: string) {
      const r = rtc; rtc = null;
      note(`socket closing: ${reason ?? 'no reason given'}`);
      // Give a just-sent "stop waking this phone" frame time to leave before the socket closes.
      const close = () => { try { r?.disconnect(); } catch { /* ignore */ } };
      if (closeDelay > 0) { const t = setTimeout(close, closeDelay); (t as { unref?: () => void }).unref?.(); closeDelay = 0; } else close();
    },
    onIncomingLeg(cb) { incoming.add(cb); return () => { incoming.delete(cb); }; },
    onError(cb) { errors.add(cb); return () => { errors.delete(cb); }; },
  };
}
