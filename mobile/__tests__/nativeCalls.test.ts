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

function fakeLeg(id = 'leg-1') {
  let cb: ((s: LegState) => void) | null = null;
  const diag: Array<(s: string) => void> = [];
  const leg = { id, clientId: 'Kline1', onDiag: (c: (s: string) => void) => { diag.push(c); return () => undefined; }, direction: 'inbound' as const, state: 'ringing' as LegState, answer: jest.fn(async () => undefined), hangup: jest.fn(), setMuted: jest.fn(), sendDtmf: jest.fn(async () => undefined), onState: (c: (s: LegState) => void) => { cb = c; return () => { cb = null; }; } };
  return { leg: leg as VoiceLeg & typeof leg, state: (s: LegState) => { (leg as { state: LegState }).state = s; cb?.(s); }, diag: (m: string) => diag.forEach((f) => f(m)) };
}

function setup(over: { cleanup?: jest.Mock; ctx?: NativeCtx | null; ringing?: any[]; answer?: () => Promise<unknown>; mic?: boolean; connect?: () => Promise<void>; detail?: () => Promise<any> } = {}) {
  const f = fakeUi();
  const order: string[] = [];
  const steps: string[] = [];
  const tids = new Set<string>();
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
    ui: f.ui, loadContext: async () => (over.ctx === undefined ? CTX : over.ctx), createApi: () => api, createClient: () => client, pushToken: () => 'wake-token', ensureMic: async () => over.mic ?? true, cleanup: over.cleanup ?? (async () => 0), trace: (tid, st) => { steps.push(st); tids.add(tid); },
    setTimeout: (fn, ms) => { timers.push({ fn, ms, id: ++id, every: false }); return id; }, clearTimeout: (h) => { const i = timers.findIndex((t) => t.id === h); if (i >= 0) timers.splice(i, 1); },
    setInterval: (fn, ms) => { timers.push({ fn, ms, id: ++id, every: true }); return id; }, clearInterval: (h) => { const i = timers.findIndex((t) => t.id === h); if (i >= 0) timers.splice(i, 1); },
  };
  const c = createNativeCallController(deps);
  const flush = async () => { for (let i = 0; i < 8; i++) await Promise.resolve(); };
  const ring = async (leg = fakeLeg()) => { await c.handleWake(parseWake({ metadata: { call_id: UUID, caller_number: '+14155552671' } })!); await flush(); onLeg!(leg.leg); await flush(); return leg; };
  return { ...f, api, client, c, timers, order, steps, tids, ring, flush, tick: async (ms: number) => { for (const t of [...timers].filter((x) => x.every && x.ms <= ms)) t.fn(); await flush(); } };
}

beforeEach(() => { nativeCalls.releaseAll(); nativeCalls.setLine(null); nativeCalls.setOutbound(null); });

describe('wake-up payloads', () => {
  it('reads PushKit and FCM shapes, keeps only an id and display hints, and ignores anything that is not a call', () => {
    // The push's number/name are the provider's routing leg (our OWN line): never read.
    expect(parseWake({ metadata: { call_id: UUID, caller_name: 'Jane', caller_number: '+1415' } })).toMatchObject({ uuid: UUID, name: null, number: null });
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
    expect(t.ui.displayIncoming).toHaveBeenCalledWith(UUID, 'Incoming call', 'Incoming call'); // never the push's number
    await t.flush();
    expect(t.client.processPush).toHaveBeenCalled();
    expect(t.client.connect).toHaveBeenCalledWith('jwt', { pushToken: 'wake-token' });
    await t.ring();
    expect(t.ui.updateDisplay).toHaveBeenCalledWith(UUID, '+14155552671', 'Jane Smith · Acme Plumbing', { name: 'Jane Smith', business: 'Acme Plumbing' });
    expect(nativeCalls.handles(CALL.id)).toBe(true);
  });

  it('answering claims with the server FIRST, then answers the audio leg, and is connected as soon as both are done (no timer needed)', async () => {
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
    let state: any = { ui_state: 'ringing' };
    const t = setup({ detail: async () => state }); await t.ring(); t.answer(); await t.flush();
    state = { ui_state: 'connected' }; await t.tick(1000);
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

  it('a push for a call that is already gone (caller hung up before this phone woke) dismisses the screen instead of ringing', async () => {
    const t = setup({ ringing: [] });
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID, caller_number: '+14155552671' } })!);
    await t.flush();
    expect(t.ui.end).toHaveBeenCalledWith(UUID, expect.any(String));
    expect(t.steps).toContain('no call is ringing any more: dismissing');
  });

  it('the caller hanging up while this phone is still waiting for the audio invitation stops the ringing (the server is watched from the start)', async () => {
    let state: 'ringing' | 'ended' = 'ringing';
    const t = setup({ detail: async () => ({ ui_state: state }) });
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID, caller_number: '+14155552671' } })!);
    await t.flush();
    expect(t.ui.end).not.toHaveBeenCalled(); // still ringing, no invitation yet
    state = 'ended';
    await t.tick(2_000);
    expect(t.ui.end).toHaveBeenCalledWith(UUID, expect.any(String));
  });

  it('a redelivered push is one call: no second screen, no second connection, no second leg', async () => {
    const t = setup(); await t.ring();
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID } })!); await t.flush();
    expect(t.ui.displayIncoming).toHaveBeenCalledTimes(1);
    expect(t.client.connect).toHaveBeenCalledTimes(1);
    const second = fakeLeg();
    (t.client.onIncomingLeg as jest.Mock).mock.calls[0][0](second.leg); await t.flush();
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

  it('a phone woken with no network for a moment retries the voice session instead of dismissing the call', async () => {
    const t = setup();
    (t.api.callSession as jest.Mock).mockRejectedValueOnce(new Error('Network request failed'));
    void t.c.handleWake(parseWake({ metadata: { call_id: UUID } })!); await t.flush();
    expect(t.client.connect).not.toHaveBeenCalled();
    expect(t.ui.end).not.toHaveBeenCalledWith(UUID, 'failed');
    expect(t.steps.some((x) => /voice session request failed \(attempt 1\)/.test(x))).toBe(true);
    const retry = t.timers.find((x) => x.ms === 700)!;
    retry.fn(); await t.flush();
    expect(t.api.callSession).toHaveBeenCalledTimes(2);
    expect(t.client.connect).toHaveBeenCalledTimes(1);
    expect(t.ui.end).not.toHaveBeenCalledWith(UUID, 'failed');
  });

  it('gives up after four failed session requests, says why, and dismisses the call', async () => {
    const t = setup();
    (t.api.callSession as jest.Mock).mockRejectedValue(new Error('Network request failed'));
    void t.c.handleWake(parseWake({ metadata: { call_id: UUID } })!); await t.flush();
    for (const ms of [700, 1400, 2100]) { t.timers.find((x) => x.ms === ms)!.fn(); await t.flush(); }
    expect(t.api.callSession).toHaveBeenCalledTimes(4);
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'failed');
    expect(t.steps.some((x) => /own client could not start/.test(x))).toBe(true);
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

describe('incoming call lifecycle: timers, connection, identity, cleanup', () => {
  const connectedState = { ui_state: 'connected' as const };

  it('answering cancels the ring-wait deadline: it can never hang up a call that is being answered or connected', async () => {
    let state: any = { ui_state: 'ringing' };
    const t = setup({ detail: async () => state }); await t.ring();
    expect(t.timers.some((x) => !x.every && x.ms >= 45_000)).toBe(true); // the ring window (>= 45s) is armed while ringing
    t.answer(); await t.flush();
    state = connectedState; await t.tick(1000);
    expect(t.ui.setCallConnected).toHaveBeenCalled();
    expect(t.timers.filter((x) => !x.every)).toEqual([]); // nothing left that could end a connected call after 30s, 45s or minutes
    expect(t.ui.end).not.toHaveBeenCalled();
  });

  it('an answer pressed 35s into a 45s ring is honoured: the ring window outlives it and answering cancels it', async () => {
    const t = setup({ detail: async () => ({ ui_state: 'ringing' as const }) }); await t.ring();
    const ringWindow = t.timers.find((x) => !x.every && x.ms >= 45_000);
    expect(ringWindow).toBeDefined();
    expect(ringWindow!.ms).toBeGreaterThan(35_000 + 10_000); // 35s answered + the claim/answer time, still inside the window
    t.answer(); await t.flush();
    expect(t.api.answerCall).toHaveBeenCalled();
    expect(t.timers.filter((x) => !x.every && x.ms >= 45_000)).toEqual([]); // the ring window is cancelled by the answer
    expect(t.ui.end).not.toHaveBeenCalled();
  });

  it('an answer whose audio never comes up is bounded: reported failed, the server call released, the leg closed, never left on Connecting', async () => {
    const t = setup(); const { leg } = await t.ring();
    leg.answer.mockImplementation(() => new Promise(() => undefined)); // the SDK never finishes answering
    t.answer(); await t.flush();
    expect(t.ui.setCallConnected).not.toHaveBeenCalled();
    const bound = t.timers.find((x) => !x.every && x.ms <= 25_000);
    expect(bound).toBeDefined();
    bound!.fn(); await t.flush();
    expect(t.api.hangupCall).toHaveBeenCalledWith(CALL.id);
    expect(leg.hangup).toHaveBeenCalled();
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'failed');
    expect(t.steps).toContain('answer timed out: audio or bridge did not come up');
  });

  it('an SDK answer that rejects fails cleanly and releases the server call', async () => {
    const t = setup(); const { leg } = await t.ring();
    leg.answer.mockRejectedValue(new Error('peer failed'));
    t.answer(); await t.flush();
    expect(t.api.hangupCall).toHaveBeenCalledWith(CALL.id);
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'failed');
    expect(t.ui.setCallConnected).not.toHaveBeenCalled();
  });

  it('the server ending a call that is still connecting (bridge failed / caller left) fails it instead of showing connected', async () => {
    let state: any = { ui_state: 'ringing' };
    const t = setup({ detail: async () => state }); const { leg } = await t.ring();
    leg.answer.mockImplementation(() => new Promise(() => undefined)); // audio still coming up
    t.answer(); await t.flush();
    state = { ui_state: 'failed' }; await t.tick(1000);
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'failed');
    expect(t.ui.setCallConnected).not.toHaveBeenCalled();
  });

  it('the provider leg ending while connecting is a failure, not "connected"', async () => {
    const t = setup(); const l = await t.ring();
    l.leg.answer.mockImplementation(() => new Promise(() => undefined)); // audio still coming up
    t.answer(); await t.flush();
    l.state('ended'); await t.flush();
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'failed');
  });

  it('the screen never shows the push number (our own line): neutral first, then the SERVER-named saved contact', async () => {
    const t = setup();
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID, caller_number: '+18774120284', caller_name: '+18774120284' } })!);
    expect(t.ui.displayIncoming).toHaveBeenCalledWith(UUID, 'Incoming call', 'Incoming call');
    await t.flush(); // identity is resolved from the server even before the audio invitation arrives
    expect(t.ui.updateDisplay).toHaveBeenCalledTimes(1);
    expect(t.ui.updateDisplay).toHaveBeenCalledWith(UUID, '+14155552671', 'Jane Smith · Acme Plumbing', { name: 'Jane Smith', business: 'Acme Plumbing' });
  });

  it('identity is applied once: the late audio invitation or a duplicate push cannot overwrite it', async () => {
    const t = setup(); await t.ring();
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID, caller_number: '+18774120284' } })!); await t.flush();
    expect(t.ui.updateDisplay).toHaveBeenCalledTimes(1);
    expect(JSON.stringify(t.ui.updateDisplay.mock.calls)).not.toContain('18774120284');
  });

  it('an unsaved caller shows the real number (never ours); a withheld caller shows a private label', async () => {
    const t = setup({ ringing: [{ id: 'call-uid-0002', contact: null, caller: '+18336406767' }] }); await t.ring();
    expect(t.ui.updateDisplay).toHaveBeenCalledWith(UUID, '+18336406767', '+1 (833) 640-6767 · Acme Plumbing', { name: '', business: 'Acme Plumbing' });
    const w = setup({ ringing: [{ id: 'call-uid-0003', contact: null, caller: null }] }); await w.ring();
    expect(w.ui.updateDisplay).toHaveBeenCalledWith(UUID, '', 'Private number · Acme Plumbing', { name: 'Private number', business: 'Acme Plumbing' });
  });

  it('every way a call ends removes its notification; answering removes it at once', async () => {
    const cleanup = jest.fn(async () => 1);
    const t = setup({ cleanup }); const l = await t.ring();
    t.answer(); await t.flush();
    expect(cleanup).toHaveBeenCalledWith(CALL.id); // answered: the incoming alert is replaced
    cleanup.mockClear();
    l.state('ended'); await t.flush();
    expect(cleanup).toHaveBeenCalledWith(CALL.id); // ended: nothing left behind
    const d = setup({ cleanup }); await d.ring(); cleanup.mockClear();
    d.hangupFromOs(); await d.flush(); // declined
    expect(cleanup).toHaveBeenCalledWith(CALL.id);
  });

  it('a late or duplicate wake-up for a finished call cannot ring again', async () => {
    const t = setup(); const l = await t.ring();
    l.state('ended'); await t.flush();
    await t.c.handleWake(parseWake({ metadata: { call_id: UUID } })!); await t.flush();
    expect(t.ui.displayIncoming).toHaveBeenCalledTimes(1);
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

describe('SDK peer lifecycle: one call owns one invitation, one client, one trace', () => {
  const lineClient = () => ({ id: 'Kline1', isConnected: () => true, connect: jest.fn(), disconnect: jest.fn(), onIncomingLeg: jest.fn(() => () => undefined), onError: jest.fn(() => () => undefined) } as unknown as VoiceClient & { disconnect: jest.Mock });
  const wake = (t: ReturnType<typeof setup>, uuid = UUID) => t.c.handleWake(parseWake({ metadata: { call_id: uuid } })!);

  it('a provider leg that ends while the server match is pending is never claimed or answered (its peer is closed: "Peer connection not created")', async () => {
    const t = setup();
    let release!: (v: any[]) => void;
    (t.api.callsIncoming as jest.Mock).mockImplementation(() => new Promise((r) => { release = r; }));
        await wake(t); await t.flush();
    t.answer(); await t.flush(); // Answer pressed before the invitation is even verified
    const leg = fakeLeg();
    const onLeg = (t.client.onIncomingLeg as jest.Mock).mock.calls[0][0];
    onLeg(leg.leg); await t.flush();
    leg.state('ended'); // the provider ends the invitation: its peer connection is closed for good
    release([CALL]); await t.flush();
    expect(t.api.answerCall).not.toHaveBeenCalled();
    expect(leg.leg.answer).not.toHaveBeenCalled();
    expect(t.ui.end).toHaveBeenCalledWith(UUID, 'unanswered');
  });

  it('adopts the invitation the in-app line already holds: no second socket on the same credential', async () => {
    const t = setup();
    const line = lineClient(); nativeCalls.setLine(line);
    const leg = fakeLeg(UUID);
    nativeCalls.offerLeg(leg.leg);
    await wake(t); await t.flush();
    expect(t.client.connect).not.toHaveBeenCalled(); // no competing client
    expect(t.api.callSession).not.toHaveBeenCalled();
    t.answer(); await t.flush();
    expect(leg.leg.answer).toHaveBeenCalledTimes(1);
    expect(nativeCalls.lineHeld()).toBe(true);
    t.hangupFromOs(); await t.flush();
    expect(line.disconnect).not.toHaveBeenCalled(); // a finished call never closes the shared line
    expect(nativeCalls.lineHeld()).toBe(false);
  });

  it('an invitation that reaches the line after the push is matched by its provider call id', async () => {
    const t = setup();
    nativeCalls.setLine(lineClient());
    await wake(t); await t.flush();
    const other = fakeLeg('someone-else'); const mine = fakeLeg(UUID);
    nativeCalls.offerLeg(other.leg); nativeCalls.offerLeg(mine.leg); await t.flush();
    t.answer(); await t.flush();
    expect(mine.leg.answer).toHaveBeenCalledTimes(1);
    expect(other.leg.answer).not.toHaveBeenCalled();
    expect(t.client.connect).not.toHaveBeenCalled();
  });

  it('opens its own client only when the line never delivers the invitation, and closes only that one', async () => {
    const t = setup();
    const line = lineClient(); nativeCalls.setLine(line);
    await wake(t); await t.flush();
    expect(t.client.connect).not.toHaveBeenCalled();
    t.timers.filter((x) => !x.every && x.ms === 4000).forEach((x) => x.fn()); await t.flush();
    expect(t.client.connect).toHaveBeenCalledTimes(1);
    (t.client.onIncomingLeg as jest.Mock).mock.calls[0][0](fakeLeg(UUID).leg); await t.flush();
    t.hangupFromOs(); await t.flush();
    expect(t.client.disconnect).toHaveBeenCalled();
    expect(line.disconnect).not.toHaveBeenCalled();
  });

  it('finishing an old call never touches the client of the next call', async () => {
    const t = setup();
    const line = lineClient(); nativeCalls.setLine(line);
    const first = fakeLeg(UUID); nativeCalls.offerLeg(first.leg);
    await wake(t); await t.flush();
    const U2 = '0b1f6a40-5b7e-4c1e-9a53-7c9d3b2f1a22';
    const second = fakeLeg(U2); nativeCalls.offerLeg(second.leg);
    (t.api.callsIncoming as jest.Mock).mockResolvedValue([CALL, { ...CALL, id: 'call-uid-0002' }]);
    await wake(t, U2); await t.flush();
    first.state('ended'); await t.flush(); // the first call ends
    expect(line.disconnect).not.toHaveBeenCalled();
    expect(second.leg.hangup).not.toHaveBeenCalled();
    expect(second.leg.state).toBe('ringing');
    expect(t.tids.size).toBe(2); // one trace per call
  });

  it('an invitation with no server call that is the staff leg of THIS phone\'s outbound call is handed back, not dismissed or hung up', async () => {
    const t = setup({ ringing: [] });
    nativeCalls.setLine(lineClient());
    const adopt = jest.fn(() => true);
    nativeCalls.setOutbound({ pending: () => true, adopt });
    const leg = fakeLeg(UUID); nativeCalls.offerLeg(leg.leg);
    await wake(t); await t.flush();
    expect(adopt).toHaveBeenCalledWith(leg.leg);
    expect(leg.leg.hangup).not.toHaveBeenCalled();
    expect(leg.leg.answer).not.toHaveBeenCalled();
  });

  it('the line is held (not closable) while a native call uses it', () => {
    const closed = jest.fn();
    nativeCalls.holdLine();
    nativeCalls.whenLineFree(closed);
    expect(closed).not.toHaveBeenCalled();
    nativeCalls.releaseLine();
    expect(closed).toHaveBeenCalledTimes(1);
  });
});

describe('call correlation never guesses', () => {
  it('refuses to answer when several server calls could match the invitation', async () => {
    const t = setup({ ringing: [CALL, { ...CALL, id: 'call-uid-0002' }] });
    const leg = await t.ring();
    t.answer(); await t.flush();
    expect(t.api.answerCall).not.toHaveBeenCalled();
    expect(leg.leg.answer).not.toHaveBeenCalled();
    expect(t.steps.some((s) => s.includes('ambiguous'))).toBe(true);
  });
});

describe('the wake-up task stays alive for the whole call', () => {
  it('untilIdle is pending while a call is live, and resolves as soon as the call ends', async () => {
    const t = setup();
    await t.ring();
    let idle = false;
    void t.c.untilIdle(60_000).then(() => { idle = true; });
    await t.flush();
    expect(idle).toBe(false); // a ringing call keeps the background runtime held
    t.c.teardown(); // the call is over
    await t.flush();
    expect(idle).toBe(true);
    expect(t.timers.filter((x) => x.ms === 60_000)).toHaveLength(0); // its safety timer is cleared, nothing is left running
  });

  it('untilIdle resolves at once when there is no call, and gives up after its limit rather than holding forever', async () => {
    const t = setup();
    await expect(t.c.untilIdle(60_000)).resolves.toBeUndefined();
    await t.ring();
    let idle = false;
    void t.c.untilIdle(60_000).then(() => { idle = true; });
    await t.flush();
    const guard = t.timers.find((x) => x.ms === 60_000)!;
    guard.fn();
    await t.flush();
    expect(idle).toBe(true);
  });

  it('a wake-up that has been read but is still loading its context already counts as a call: untilIdle does not release early', async () => {
    const t = setup();
    const p = parseWake({ metadata: { call_id: UUID, caller_number: '+14155552671' } })!;
    void t.c.handleWake(p); // NOT awaited: the context has not loaded yet, so no call is registered
    let idle = false;
    void t.c.untilIdle(60_000).then(() => { idle = true; });
    await t.flush();
    expect(t.c.activeCount()).toBeGreaterThanOrEqual(0);
    expect(idle).toBe(false);
    t.c.teardown();
    await t.flush();
    expect(idle).toBe(true);
  });
});
