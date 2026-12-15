import { createNativeCallController } from '../src/calling/native/controller';
import { nativeCalls } from '../src/calling/native/registry';
import { parseWake } from '../src/calling/native/wake';
import type { NativeApi, NativeCallUi, NativeCtx, NativeDeps } from '../src/calling/native/types';
import type { LegState, VoiceClient, VoiceLeg } from '../src/calling/voiceClient';

const UUID = '0b1f6a40-5b7e-4c1e-9a53-7c9d3b2f1a11';
const CTX: NativeCtx = { token: 'tok', workspaceUid: 'ws-0001-aaaa', businessUid: 'biz-0001-aaaa', businessName: 'Acme Plumbing' };
const CALL = { id: 'call-uid-0001', contact: { name: 'Jane Smith', phone: '+14155552671' }, caller: '+14155552671' };

function fakeUi() {
  const l: Record<string, Array<(...a: any[]) => void>> = { answer: [], end: [], mute: [], audio: [] };
  const sub = (k: string) => (cb: (...a: any[]) => void) => { l[k].push(cb); return () => undefined; };
  const ui = {
    displayIncoming: jest.fn(), updateDisplay: jest.fn(), end: jest.fn(), setCallConnected: jest.fn(),
    onAnswer: sub('answer'), onEnd: sub('end'), onMute: sub('mute'), onAudioSession: sub('audio'),
  } as unknown as NativeCallUi & { displayIncoming: jest.Mock; updateDisplay: jest.Mock; end: jest.Mock; setCallConnected: jest.Mock };
  return { ui, answer: (u = UUID) => l.answer.forEach((f) => f(u)), hangupFromOs: (u = UUID) => l.end.forEach((f) => f(u)), mute: (m: boolean) => l.mute.forEach((f) => f(UUID, m)) };
}

function fakeLeg() {
  let cb: ((s: LegState) => void) | null = null;
  const leg = { id: 'leg-1', direction: 'inbound' as const, state: 'ringing' as LegState, answer: jest.fn(async () => undefined), hangup: jest.fn(), setMuted: jest.fn(), sendDtmf: jest.fn(async () => undefined), onState: (c: (s: LegState) => void) => { cb = c; return () => { cb = null; }; } };
  return { leg: leg as VoiceLeg & typeof leg, state: (s: LegState) => cb?.(s) };
}

function setup(over: { ctx?: NativeCtx | null; ringing?: any[]; answer?: () => Promise<unknown>; mic?: boolean; connect?: () => Promise<void>; detail?: () => Promise<any> } = {}) {
  const f = fakeUi();
  const order: string[] = [];
  const api: NativeApi & Record<string, jest.Mock> = {
    callSession: jest.fn(async () => ({ login_token: 'jwt' })),
    callsIncoming: jest.fn(async () => over.ringing ?? [CALL]),
    answerCall: jest.fn(async () => { order.push('claim'); return over.answer ? over.answer() : {}; }),
    declineCall: jest.fn(async () => ({})), hangupCall: jest.fn(async () => ({})),
    callDetail: jest.fn(over.detail ?? (async () => ({ ui_state: 'ringing' as const }))),
  } as any;
  let onLeg: ((l: VoiceLeg) => void) | null = null;
  const client: VoiceClient & Record<string, jest.Mock> = {
    connect: jest.fn(over.connect ?? (async () => undefined)), disconnect: jest.fn(), processPush: jest.fn(), disablePush: jest.fn(),
    onIncomingLeg: jest.fn((cb: (l: VoiceLeg) => void) => { onLeg = cb; return () => undefined; }), onError: jest.fn(() => () => undefined),
  } as any;
  const timers: Array<{ fn: () => void; ms: number; id: number; every: boolean }> = [];
  let id = 0;
  const deps: NativeDeps = {
    ui: f.ui, loadContext: async () => (over.ctx === undefined ? CTX : over.ctx), createApi: () => api, createClient: () => client, pushToken: () => 'wake-token', ensureMic: async () => over.mic ?? true,
    setTimeout: (fn, ms) => { timers.push({ fn, ms, id: ++id, every: false }); return id; }, clearTimeout: (h) => { const i = timers.findIndex((t) => t.id === h); if (i >= 0) timers.splice(i, 1); },
    setInterval: (fn, ms) => { timers.push({ fn, ms, id: ++id, every: true }); return id; }, clearInterval: (h) => { const i = timers.findIndex((t) => t.id === h); if (i >= 0) timers.splice(i, 1); },
  };
  const c = createNativeCallController(deps);
  const flush = async () => { for (let i = 0; i < 8; i++) await Promise.resolve(); };
  const ring = async (leg = fakeLeg()) => { await c.handleWake(parseWake({ metadata: { call_id: UUID, caller_number: '+14155552671' } })!); await flush(); onLeg!(leg.leg); await flush(); return leg; };
  return { ...f, api, client, c, timers, order, ring, flush, tick: async (ms: number) => { for (const t of [...timers].filter((x) => x.every && x.ms <= ms)) t.fn(); await flush(); } };
}

beforeEach(() => nativeCalls.releaseAll());

describe('wake-up payloads', () => {
  it('reads PushKit and FCM shapes, keeps only an id and display hints, and ignores anything that is not a call', () => {
    expect(parseWake({ metadata: { call_id: UUID, caller_name: 'Jane', caller_number: '+1415' } })).toMatchObject({ uuid: UUID, name: 'Jane', number: '+1415' });
    expect(parseWake({ data: { metadata: JSON.stringify({ call_id: UUID, caller_number: '+1415' }) } })).toMatchObject({ uuid: UUID });
    expect(parseWake({ dataString: JSON.stringify({ metadata: { call_id: UUID } }) })).toMatchObject({ uuid: UUID });
    expect(parseWake({ metadata: { call_id: 'not-a-uuid' } })).toBeNull(); // the iOS shim reports-and-ends such a push; JS never invents an id
    expect(parseWake({ title: 'New message', data: { t: 'message' } })).toBeNull();
    expect(parseWake(null)).toBeNull();
    expect(parseWake({ metadata: { caller_number: '+1' } })).toBeNull();
    const raw = parseWake({ metadata: { call_id: UUID, secret: 'x' }, apiKey: 'leak' })!.raw as any;
    expect(raw.apiKey).toBeUndefined();
  });
});

describe('native incoming call controller', () => {
  it('shows the call screen immediately, then names the caller and Business from the SERVER, and connects Telnyx with the wake address', async () => {
    const t = setup();
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID, caller_number: '+14155552671' } })!);
    expect(t.ui.displayIncoming).toHaveBeenCalledWith(UUID, '+14155552671', '+14155552671');
    await t.flush();
    expect(t.client.processPush).toHaveBeenCalled();
    expect(t.client.connect).toHaveBeenCalledWith('jwt', { pushToken: 'wake-token' });
    await t.ring();
    expect(t.ui.updateDisplay).toHaveBeenCalledWith(UUID, '+14155552671', 'Jane Smith · Acme Plumbing', { name: 'Jane Smith', business: 'Acme Plumbing' });
    expect(nativeCalls.handles(CALL.id)).toBe(true);
  });

  it('answering claims with the server FIRST, then answers the audio leg, and reports connected', async () => {
    const t = setup(); const { leg } = await t.ring();
    leg.answer.mockImplementation(async () => { t.order.push('audio'); });
    t.answer(); await t.flush();
    expect(t.order).toEqual(['claim', 'audio']);
    expect(t.ui.setCallConnected).toHaveBeenCalledWith(UUID);
    t.mute(true); expect(leg.setMuted).toHaveBeenCalledWith(true);
  });

  it('answering before the invite has arrived waits for the verified call, then answers once', async () => {
    const t = setup();
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID } })!); await t.flush();
    t.answer(); await t.flush();
    expect(t.api.answerCall).not.toHaveBeenCalled();
    const leg = fakeLeg();
    (t.client.onIncomingLeg as jest.Mock).mock.calls[0][0](leg.leg); await t.flush();
    expect(t.api.answerCall).toHaveBeenCalledTimes(1);
    expect(leg.leg.answer).toHaveBeenCalledTimes(1);
  });

  it('an answer pressed before the wake-up was even read (Android cold start) is honoured once the call is verified', async () => {
    const t = setup();
    t.answer(); await t.flush(); // OS screen answered; no entry yet
    expect(t.api.answerCall).not.toHaveBeenCalled();
    await t.ring();
    expect(t.api.answerCall).toHaveBeenCalledTimes(1);
  });

  it('a decline pressed on the OS screen before the wake-up was read is honoured: the call is declined on the server, never re-shown as ringing', async () => {
    const t = setup();
    t.hangupFromOs(); await t.flush();
    await t.ring();
    expect(t.api.declineCall).toHaveBeenCalledWith(CALL.id);
    expect(t.api.answerCall).not.toHaveBeenCalled();
  });

  it('a decline while the call is still being verified is declined on the server once it is, not dropped', async () => {
    const t = setup();
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID } })!); await t.flush();
    t.hangupFromOs(); await t.flush();
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'declined_elsewhere');
    expect(t.client.disconnect).not.toHaveBeenCalled();
    (t.client.onIncomingLeg as jest.Mock).mock.calls[0][0](fakeLeg().leg); await t.flush();
    expect(t.api.declineCall).toHaveBeenCalledWith(CALL.id);
    expect(t.api.answerCall).not.toHaveBeenCalled();
  });

  it('a decline that lands while the answer claim is in flight releases the claim instead of answering audio', async () => {
    let release: () => void = () => undefined;
    const t = setup({ answer: () => new Promise((r) => { release = () => r({}); }) });
    const { leg } = await t.ring();
    t.answer(); await t.flush();
    t.hangupFromOs(); await t.flush();
    release(); await t.flush();
    expect(leg.answer).not.toHaveBeenCalled();
    expect(t.api.hangupCall).toHaveBeenCalledWith(CALL.id);
  });

  it('never answers a leg the server does not say is ringing this person (e.g. another Business, expired, not authorized)', async () => {
    const t = setup({ ringing: [] }); const { leg } = await t.ring();
    t.answer(); await t.flush();
    expect(t.api.answerCall).not.toHaveBeenCalled();
    expect(leg.answer).not.toHaveBeenCalled();
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'unanswered');
  });

  it('signed out: the screen is dismissed and no API is touched, so a previous account can never ring', async () => {
    const t = setup({ ctx: null });
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID } })!); await t.flush();
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'failed');
    expect(t.api.callSession).not.toHaveBeenCalled();
    expect(t.client.connect).not.toHaveBeenCalled();
  });

  it('a call another phone already answered (409) dismisses this screen and never answers audio', async () => {
    const t = setup({ answer: async () => { throw Object.assign(new Error('x'), { status: 409 }); } }); const { leg } = await t.ring();
    t.answer(); await t.flush();
    expect(leg.answer).not.toHaveBeenCalled();
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'answered_elsewhere');
  });

  it('answered elsewhere is also noticed while ringing, by watching the server', async () => {
    let state: any = { ui_state: 'ringing' };
    const t = setup({ detail: async () => state }); await t.ring();
    state = { ui_state: 'connected' };
    await t.tick(2000);
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'answered_elsewhere');
    expect(t.api.answerCall).not.toHaveBeenCalled();
  });

  it('declining from the lock screen tells the server and hangs the leg up', async () => {
    const t = setup(); const { leg } = await t.ring();
    t.hangupFromOs(); await t.flush();
    expect(t.api.declineCall).toHaveBeenCalledWith(CALL.id);
    expect(leg.hangup).toHaveBeenCalled();
    expect(t.api.answerCall).not.toHaveBeenCalled();
  });

  it('hanging up a connected call ends it on the server', async () => {
    const t = setup(); await t.ring(); t.answer(); await t.flush();
    t.hangupFromOs(); await t.flush();
    expect(t.api.hangupCall).toHaveBeenCalledWith(CALL.id);
    expect(t.api.declineCall).not.toHaveBeenCalled();
  });

  it('the caller hanging up dismisses the call screen immediately', async () => {
    const t = setup(); const l = await t.ring();
    l.state('ended'); await t.flush();
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'unanswered');
    expect(nativeCalls.handles(CALL.id)).toBe(false);
  });

  it('a server-side end (expired / caller left) dismisses the screen even if the leg event is lost', async () => {
    let state: any = { ui_state: 'ringing' };
    const t = setup({ detail: async () => state }); await t.ring();
    state = { ui_state: 'ended' };
    await t.tick(2000);
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'unanswered');
  });

  it('a redelivered push is one call: no second screen, no second connection, no second leg', async () => {
    const t = setup(); await t.ring();
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID } })!); await t.flush();
    expect(t.ui.displayIncoming).toHaveBeenCalledTimes(1);
    expect(t.client.connect).toHaveBeenCalledTimes(1);
    const second = fakeLeg();
    (t.client.onIncomingLeg as jest.Mock).mock.calls[0][0](second.leg); await t.flush();
    expect(t.api.callsIncoming).toHaveBeenCalledTimes(1);
    t.answer(); await t.flush();
    expect(t.api.answerCall).toHaveBeenCalledTimes(1);
  });

  it('a call already owned (by another wake-up or the in-app softphone) is never taken twice', async () => {
    nativeCalls.own(CALL.id);
    const t = setup(); const { leg } = await t.ring();
    t.answer(); await t.flush();
    expect(leg.answer).not.toHaveBeenCalled();
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'unanswered');
  });

  it('a call that never arrives (offline, expired) is dismissed after the wait, not left ringing', async () => {
    const t = setup();
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID } })!); await t.flush();
    t.timers.find((x) => !x.every)!.fn();
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'unanswered');
    expect(t.client.disconnect).toHaveBeenCalled();
  });

  it('cannot reach the server or Telnyx: the screen is dismissed rather than ringing a call that cannot connect', async () => {
    const t = setup({ connect: async () => { throw new Error('offline'); } });
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID } })!); await t.flush();
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'failed');
  });

  it('microphone refused: declines on the server instead of answering a silent call', async () => {
    const t = setup({ mic: false }); const { leg } = await t.ring();
    t.answer(); await t.flush();
    expect(t.api.declineCall).toHaveBeenCalledWith(CALL.id);
    expect(t.api.answerCall).not.toHaveBeenCalled();
    expect(leg.answer).not.toHaveBeenCalled();
  });

  it('sign-out / account switch tears down every call and stops Telnyx waking this phone', async () => {
    const t = setup(); await t.ring();
    t.c.teardown(); await t.flush();
    expect(t.api.declineCall).toHaveBeenCalledWith(CALL.id);
    expect(t.client.disablePush).toHaveBeenCalled();
    expect(t.ui.end).toHaveBeenCalled();
    expect(t.c.activeCount()).toBe(0);
    expect(nativeCalls.busy()).toBe(false);
  });
});

describe('the in-app softphone stays out of native calls', () => {
  it('is busy while a wake-up is resolving or owns a call, and free afterwards', () => {
    expect(nativeCalls.busy()).toBe(false);
    nativeCalls.markPending(1000);
    expect(nativeCalls.busy(1000 + 5000)).toBe(true);
    expect(nativeCalls.busy(1000 + 13000)).toBe(false);
    nativeCalls.own('c1');
    expect(nativeCalls.handles('c1')).toBe(true);
    nativeCalls.release('c1');
    expect(nativeCalls.handles('c1')).toBe(false);
  });
});
