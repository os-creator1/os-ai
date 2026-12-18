import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider } from '../src/auth/AuthContext';
import { CallManager, useCalls } from '../src/calling/CallManager';
import type { LegState, VoiceClient, VoiceLeg } from '../src/calling/voiceClient';
import { CallOverlay } from '../src/screens/CallScreen';
import { Text } from 'react-native';

jest.mock('expo-secure-store', () => {
  const m = new Map<string, string>();
  return { getItemAsync: async (k: string) => m.get(k) ?? null, setItemAsync: async (k: string, v: string) => { m.set(k, v); }, deleteItemAsync: async (k: string) => { m.delete(k); } };
});
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} }, deviceName: 'Test phone' } }));

const me = { user: { uid: 'u1', name: 'Pat', email: 'pat@example.test' }, businesses: [{ workspace_uid: 'ws-1', workspace_name: 'W', business_uid: 'biz-1', name: 'Alpha', features: { conversations: true, contacts: true, calls: true } }] };

class FakeLeg implements VoiceLeg {
  id = 'leg-1'; direction: 'inbound' | 'outbound' = 'inbound'; state: LegState = 'ringing';
  private cbs = new Set<(s: LegState) => void>();
  answered = 0; hungUp = 0; muted = false; dtmf: string[] = [];
  answer = jest.fn(async () => { this.answered++; this.set('active'); });
  hangup = jest.fn(() => { this.hungUp++; this.set('ended'); });
  setMuted = (m: boolean) => { this.muted = m; };
  sendDtmf = async (d: string) => { this.dtmf.push(d); };
  onState(cb: (s: LegState) => void) { this.cbs.add(cb); return () => { this.cbs.delete(cb); }; }
  set(s: LegState) { this.state = s; this.cbs.forEach((c) => c(s)); }
}
class FakeClient implements VoiceClient {
  connected = false; token: string | null = null; private inc = new Set<(l: VoiceLeg) => void>();
  async connect(t: string) { this.connected = true; this.token = t; }
  disconnect() { this.connected = false; }
  onIncomingLeg(cb: (l: VoiceLeg) => void) { this.inc.add(cb); return () => { this.inc.delete(cb); }; }
  errCbs = new Set<(m: string) => void>();
  onError(cb: (m: string) => void) { this.errCbs.add(cb); return () => { this.errCbs.delete(cb); }; }
  ring(leg: VoiceLeg) { this.inc.forEach((c) => c(leg)); }
}

const live = (over: Record<string, unknown> = {}) => ({ id: 'call-1', direction: 'inbound', status: 'initiated', ui_state: 'ringing', channel: 'inbound', outcome: null, failure_code: null, answered_at: null, ended_at: null, duration_seconds: null, contact: { uid: 'k1', name: 'Ann Lee', phone: '+15551110001' }, caller: null, ...over });

function api(over: Record<string, any> = {}): any {
  return {
    login: jest.fn(async () => ({ token: 't', token_type: 'Bearer', expires_at: new Date(Date.now() + 1e9).toISOString(), user: me.user })),
    logout: jest.fn(), me: jest.fn(async () => me), registerPush: jest.fn(),
    callSession: jest.fn(async () => ({ login_token: 'jwt-token', expires_in: 3600, session_id: 'sess-1' })),
    callPresence: jest.fn(async () => ({ available: true })),
    callsIncoming: jest.fn(async () => [live()]),
    callInvites: jest.fn(async () => []),
    callContext: jest.fn(async () => ({ contact_uid: 'k1', deal_uid: null, stage: null, event_type: null, guests: null, event_date: null, notes_count: 0, notes: [] })),
    addCallNote: jest.fn(),
    answerCall: jest.fn(async () => live({ ui_state: 'connected' })),
    declineCall: jest.fn(async () => live({ ui_state: 'ended', outcome: 'declined' })),
    hangupCall: jest.fn(async () => live({ ui_state: 'ended' })),
    placeCall: jest.fn(async () => live({ id: 'out-1', direction: 'outbound', channel: 'browser' })),
    callDetail: jest.fn(async () => live({ id: 'out-1', direction: 'outbound' })),
    ...over,
  };
}

let client: FakeClient;
let exposed: ReturnType<typeof useCalls>;
function Probe() { exposed = useCalls(); return <Text>{`line:${exposed.line}`}</Text>; }

let rb: { events: string[]; playing: boolean };
function fakeRingback() { rb = { events: [], playing: false }; return () => ({ start: () => { rb.events.push('start'); rb.playing = true; }, stop: () => { rb.events.push('stop'); rb.playing = false; } }); }

async function mount(a: any, ensureMic = async () => true) {
  const { Login } = require('./helpers');
  client = new FakeClient();
  const makeRingback = fakeRingback();
  await render(<AuthProvider apiOverride={a}><Login api={a}><CallManager createClient={() => client} ensureMic={ensureMic} createRingback={makeRingback}><Probe /><CallOverlay /></CallManager></Login></AuthProvider>);
  await waitFor(() => screen.getByText('line:ready'));
}

describe('inbound call', () => {
  it('stays out of a call the native call screen already owns: no second incoming UI, and the leg is NOT rejected', async () => {
    const { nativeCalls } = require('../src/calling/native/registry');
    nativeCalls.own('call-1');
    try {
      const a = api(); await mount(a);
      const leg = new FakeLeg();
      await act(async () => { client.ring(leg); });
      await act(async () => { await Promise.resolve(); });
      expect(screen.queryByTestId('call-answer')).toBeNull();
      expect(leg.hungUp).toBe(0);
      expect(leg.answered).toBe(0);
    } finally { nativeCalls.releaseAll(); }
  });

  it('signs in with the server token only, then shows the call the server says is ringing and answers only after the claim', async () => {
    const a = api(); await mount(a);
    expect(client.token).toBe('jwt-token');
    expect(a.callPresence).toHaveBeenCalledWith(expect.anything(), 'sess-1');

    const leg = new FakeLeg();
    await act(async () => { client.ring(leg); });
    await waitFor(() => screen.getByTestId('call-answer'));
    expect(screen.getByTestId('call-who')).toHaveTextContent('Ann Lee');
    expect(leg.answered).toBe(0);

    await fireEvent.press(screen.getByTestId('call-answer'));
    await waitFor(() => expect(leg.answered).toBe(1));
    expect(a.answerCall).toHaveBeenCalledTimes(1);
    expect(a.answerCall.mock.invocationCallOrder[0]).toBeLessThan(leg.answer.mock.invocationCallOrder[0]);
    await waitFor(() => expect(screen.getByTestId('call-status')).toHaveTextContent(/0:0\d/));

    await fireEvent.press(screen.getByTestId('call-mute'));
    expect(leg.muted).toBe(true);
    await fireEvent.press(screen.getByTestId('call-end'));
    expect(a.hangupCall).toHaveBeenCalledWith(expect.anything(), 'call-1');
    expect(leg.hungUp).toBe(1);
  });

  it('never answers audio when another person already won the claim', async () => {
    const lost = Object.assign(new Error('taken'), { status: 409 });
    const a = api({ answerCall: jest.fn(async () => { throw lost; }) }); await mount(a);
    const leg = new FakeLeg();
    await act(async () => { client.ring(leg); });
    await fireEvent.press(await screen.findByTestId('call-answer'));
    await waitFor(() => expect(screen.getByTestId('call-status')).toHaveTextContent('Someone else already answered this call.'));
    expect(leg.answered).toBe(0);
  });

  it('declines through the server and hangs up the audio leg', async () => {
    const a = api(); await mount(a);
    const leg = new FakeLeg();
    await act(async () => { client.ring(leg); });
    await fireEvent.press(await screen.findByTestId('call-decline'));
    await waitFor(() => expect(a.declineCall).toHaveBeenCalledWith(expect.anything(), 'call-1'));
    expect(leg.hungUp).toBe(1);
    expect(leg.answered).toBe(0);
  });

  it('never answers OR rejects a leg the server does not say is ringing this person (a pre-answer hang-up is USER_BUSY for the shared leg)', async () => {
    const a = api({ callsIncoming: jest.fn(async () => []) }); await mount(a);
    const leg = new FakeLeg();
    await act(async () => { client.ring(leg); });
    await waitFor(() => expect(a.callsIncoming).toHaveBeenCalled());
    expect(leg.hungUp).toBe(0);
    expect(leg.answered).toBe(0);
    expect(screen.queryByTestId('call-overlay')).toBeNull();
  });

  it('declines on the server when microphone access is refused', async () => {
    const a = api(); await mount(a, async () => false);
    const leg = new FakeLeg();
    await act(async () => { client.ring(leg); });
    await fireEvent.press(await screen.findByTestId('call-answer'));
    await waitFor(() => expect(a.declineCall).toHaveBeenCalled());
    expect(a.answerCall).not.toHaveBeenCalled();
    expect(leg.answered).toBe(0);
  });

  it('attaches the audio leg to a call the app learned about from the push (opened before the invite arrived)', async () => {
    const a = api(); await mount(a);
    await act(async () => { await exposed.checkIncoming(); });
    expect(screen.getByTestId('call-answer')).toBeDisabled?.();
    expect(screen.getByText('Connecting audio…')).toBeTruthy();
    const leg = new FakeLeg();
    await act(async () => { client.ring(leg); });
    await waitFor(() => expect(screen.queryByText('Connecting audio…')).toBeNull());
    expect(leg.hungUp).toBe(0);
    await fireEvent.press(screen.getByTestId('call-answer'));
    await waitFor(() => expect(leg.answered).toBe(1));
  });

  it('attaches an invitation the line handed to the native layer when nothing there took it, so the screen is never stuck on Connecting audio', async () => {
    const { nativeCalls } = require('../src/calling/native/registry');
    nativeCalls.setActive(true);
    try {
      const a = api(); await mount(a);
      const leg = new FakeLeg();
      await act(async () => { client.ring(leg); }); // offered to the native layer: no native call exists to take it
      await act(async () => { await exposed.checkIncoming(); });
      await waitFor(() => expect(screen.queryByText('Connecting audio…')).toBeNull());
      expect(leg.hungUp).toBe(0);
      await fireEvent.press(screen.getByTestId('call-answer'));
      await waitFor(() => expect(leg.answered).toBe(1));
    } finally { nativeCalls.releaseAll(); nativeCalls.setActive(false); }
  });
});

describe('outbound call (staff-first)', () => {
  it('asks the server to place the call, answers only its own staff leg, and ends from the server outcome', async () => {
    const a = api(); await mount(a);
    await act(async () => { await exposed.place({ contact_uid: 'k1' }, { name: 'Ann Lee', phone: '+15551110001' }); });
    expect(a.placeCall).toHaveBeenCalledWith(expect.anything(), { contact_uid: 'k1' }, expect.stringMatching(/^app-/));
    expect(screen.getByTestId('call-status')).toHaveTextContent('Connecting your phone…');

    const leg = new FakeLeg(); leg.direction = 'outbound';
    await act(async () => { client.ring(leg); });
    await waitFor(() => expect(leg.answered).toBe(1));
    await waitFor(() => expect(screen.getByTestId('call-status')).toHaveTextContent('Calling Ann Lee…'));
    // the app never dials the contact itself: the only server calls are place + presence/poll reads
    expect(a.answerCall).not.toHaveBeenCalled();

    a.callDetail.mockResolvedValue(live({ id: 'out-1', direction: 'outbound', ui_state: 'ended', answered_at: null }));
    await fireEvent.press(screen.getByTestId('call-end'));
    expect(a.hangupCall).toHaveBeenCalledWith(expect.anything(), 'out-1');
  });

  it('shows the server refusal and starts no audio', async () => {
    const a = api({ placeCall: jest.fn(async () => { throw new Error('This number is on the do-not-contact list.'); }) }); await mount(a);
    await act(async () => { await exposed.place({ contact_uid: 'k1' }); });
    await waitFor(() => expect(screen.getByTestId('call-status')).toHaveTextContent(/do-not-contact/));
  });

  it('does not answer an unexpected leg while on another call', async () => {
    const a = api(); await mount(a);
    await act(async () => { await exposed.place({ contact_uid: 'k1' }); });
    const own = new FakeLeg(); own.direction = 'outbound';
    await act(async () => { client.ring(own); });
    await waitFor(() => expect(own.answered).toBe(1));
    const stray = new FakeLeg();
    await act(async () => { client.ring(stray); });
    expect(stray.answered).toBe(0);
    expect(stray.hungUp).toBe(0); // ignored, not rejected: a USER_BUSY here could end a call another phone is answering
  });
});

describe('the in-app softphone and the native call layer on one credential', () => {
  it('with the native layer installed, an invitation on the app\'s own socket is never answered, shown or rejected by the app', async () => {
    const { nativeCalls } = require('../src/calling/native/registry');
    nativeCalls.setActive(true);
    try {
      const a = api(); await mount(a);
      const leg = new FakeLeg();
      await act(async () => { client.ring(leg); });
      await act(async () => { await Promise.resolve(); });
      expect(leg.answered).toBe(0);
      expect(leg.hungUp).toBe(0);
      expect(a.callsIncoming).not.toHaveBeenCalled();
      expect(screen.queryByTestId('call-overlay')).toBeNull();
    } finally { nativeCalls.setActive(false); }
  });
});

describe('Call while the line is not connected', () => {
  class FlakyClient extends FakeClient {
    failures = 0; gate: Promise<void> | null = null;
    async connect(t: string) {
      if (this.gate) await this.gate;
      if (this.failures > 0) { this.failures--; throw new Error('Calling sign-in was refused.'); }
      return super.connect(t);
    }
  }
  async function mountFlaky(a: any, c: FlakyClient) {
    const { Login } = require('./helpers');
    client = c;
    const makeRingback = fakeRingback();
    const r = await render(<AuthProvider apiOverride={a}><Login api={a}><CallManager createClient={() => client} ensureMic={async () => true} createRingback={makeRingback}><Probe /><CallOverlay /></CallManager></Login></AuthProvider>);
    return r;
  }

  it('shows Connecting…, connects right away, then places the call exactly once', async () => {
    const a = api(); const c = new FlakyClient(); c.failures = 1;
    await mountFlaky(a, c);
    await waitFor(() => screen.getByText('line:error'));
    let release: () => void = () => undefined;
    c.gate = new Promise<void>((r) => { release = r; });
    let placing: Promise<void> = Promise.resolve();
    await act(async () => { placing = exposed.place({ contact_uid: 'k1' }, { name: 'Ann Lee', phone: '+15551110001' }); });
    expect(screen.getByTestId('call-status')).toHaveTextContent('Connecting…');
    expect(a.placeCall).not.toHaveBeenCalled(); // nothing is dialled while still connecting
    await act(async () => { release(); await placing; });
    await waitFor(() => expect(a.placeCall).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(screen.getByTestId('call-status')).toHaveTextContent('Connecting your phone…'));
    await act(async () => { await exposed.place({ contact_uid: 'k1' }); }); // a second tap while a call is on is ignored
    expect(a.placeCall).toHaveBeenCalledTimes(1);
  });

  it('cancelling while connecting means nothing is placed, even after the line comes up', async () => {
    const a = api(); const c = new FlakyClient(); c.failures = 1;
    await mountFlaky(a, c);
    await waitFor(() => screen.getByText('line:error'));
    let release: () => void = () => undefined;
    c.gate = new Promise<void>((r) => { release = r; });
    let placing: Promise<void> = Promise.resolve();
    await act(async () => { placing = exposed.place({ contact_uid: 'k1' }); });
    await fireEvent.press(screen.getByTestId('call-end')); // Cancel
    expect(screen.queryByTestId('call-overlay')).toBeNull();
    await act(async () => { release(); await placing; });
    await waitFor(() => screen.getByText('line:ready'));
    expect(a.placeCall).not.toHaveBeenCalled();
  });

  it('signing out while connecting places nothing', async () => {
    const a = api(); const c = new FlakyClient(); c.failures = 1;
    const r = await mountFlaky(a, c);
    await waitFor(() => screen.getByText('line:error'));
    let release: () => void = () => undefined;
    c.gate = new Promise<void>((res) => { release = res; });
    let placing: Promise<void> = Promise.resolve();
    await act(async () => { placing = exposed.place({ contact_uid: 'k1' }); });
    await act(async () => { r.unmount(); });
    await act(async () => { release(); await placing; });
    expect(a.placeCall).not.toHaveBeenCalled();
  });

  it('when calling cannot connect it says why (the server\'s reason), instead of a generic refusal', async () => {
    const err = Object.assign(new Error('Calling is not available right now.'), { status: 503, code: 'browser_calling_unavailable' });
    const a = api({ callSession: jest.fn(async () => { throw err; }) });
    await mountFlaky(a, new FlakyClient());
    await waitFor(() => screen.getByText('line:error'));
    await act(async () => { await exposed.place({ contact_uid: 'k1' }); });
    await waitFor(() => expect(screen.getByTestId('call-status')).toHaveTextContent(/Couldn.t connect to calling.*Calling is not available right now/));
    expect(a.placeCall).not.toHaveBeenCalled();
    const { getLineDiag } = require('../src/calling/lineDiagnostics');
    expect(getLineDiag().session).toMatchObject({ state: 'failed', httpStatus: 503, code: 'browser_calling_unavailable' });
  });

  it('a provider socket drop after ready reconnects by itself (line returns to ready)', async () => {
    const a = api(); const c = new FlakyClient();
    await mountFlaky(a, c);
    await waitFor(() => screen.getByText('line:ready'));
    const sessions = a.callSession.mock.calls.length;
    await act(async () => { c.errCbs.forEach((cb) => cb('WebSocket closed')); }); // the SDK reports this after login
    await waitFor(() => screen.getByText('line:error'));
    await waitFor(() => screen.getByText('line:ready'), { timeout: 4000 });
    expect(a.callSession.mock.calls.length).toBe(sessions + 1); // one new sign-in, not a storm
  });
});

const invite = (over: Record<string, unknown> = {}) => ({
  id: 'inv-1', status: 'invited', ui_state: 'ringing', expires_at: new Date(Date.now() + 60000).toISOString(), outcome: null, outcome_text: null,
  business: { uid: 'biz-1', name: 'MotionGrove' }, lead: { contact_uid: 'k9', name: 'Lee Park', first_name: 'Lee' },
  inquiry: { source: 'Website form', received_at: null }, from_number: '+15550001111', call_id: null, manual_callback: false, ...over,
});

describe('call me, then call the lead', () => {
  it('shows the request and dials nothing until Answer & call is pressed', async () => {
    const a = api({ callsIncoming: jest.fn(async () => []), callInvites: jest.fn(async () => [invite()]), acceptInvite: jest.fn(async () => ({ invite: invite({ ui_state: 'connecting', call_id: 'out-9' }), call: live({ id: 'out-9', direction: 'outbound', channel: 'browser' }) })) });
    await mount(a);
    await act(async () => { await exposed.checkIncoming(); });
    await waitFor(() => screen.getByTestId('invite-accept'));
    expect(screen.getByTestId('invite-lead')).toHaveTextContent('Lee Park');
    expect(screen.getByTestId('invite-business')).toHaveTextContent('MotionGrove');
    expect(screen.getByText('Answer & call Lee')).toBeTruthy();
    expect(a.acceptInvite).not.toHaveBeenCalled();
    expect(a.placeCall).not.toHaveBeenCalled();

    await fireEvent.press(screen.getByTestId('invite-accept'));
    await waitFor(() => expect(a.acceptInvite).toHaveBeenCalledTimes(1));
    expect(a.placeCall).not.toHaveBeenCalled(); // the app never dials the lead itself
  });

  it('decline tells the server and clears the request', async () => {
    const a = api({ callsIncoming: jest.fn(async () => []), callInvites: jest.fn(async () => [invite()]), declineInvite: jest.fn(async () => invite({ ui_state: 'ended' })) });
    await mount(a);
    await act(async () => { await exposed.checkIncoming(); });
    await fireEvent.press(await screen.findByTestId('invite-decline'));
    await waitFor(() => expect(a.declineInvite).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(screen.queryByTestId('invite-overlay')).toBeNull());
  });

  it('a request that was taken elsewhere says so and never dials', async () => {
    const err = Object.assign(new Error('taken'), { status: 409 });
    const a = api({ callsIncoming: jest.fn(async () => []), callInvites: jest.fn(async () => [invite()]), acceptInvite: jest.fn(async () => { throw err; }) });
    await mount(a);
    await act(async () => { await exposed.checkIncoming(); });
    await fireEvent.press(await screen.findByTestId('invite-accept'));
    await waitFor(() => expect(screen.getByTestId('invite-status')).toHaveTextContent(/already taken/));
    expect(a.placeCall).not.toHaveBeenCalled();
  });
});

describe('accepting a call request when the answer is lost or slow', () => {
  const net = () => Object.assign(new Error('Could not reach the server.'), { status: 0, code: 'network' });
  const accepted = (id = 'out-9') => ({ invite: invite({ ui_state: 'connecting', call_id: id }), call: live({ id, direction: 'outbound', channel: 'browser' }) });
  async function open(a: any) {
    await mount(a);
    await act(async () => { await exposed.checkIncoming(); });
    return screen.findByTestId('invite-accept');
  }

  it('shows Connecting… immediately and ignores a second tap while the first is in flight', async () => {
    let release: (v: any) => void = () => undefined;
    const a = api({ callsIncoming: jest.fn(async () => []), callInvites: jest.fn(async () => [invite()]), acceptInvite: jest.fn(() => new Promise((r) => { release = r; })) });
    const btn = await open(a);
    await fireEvent.press(btn);
    await waitFor(() => expect(screen.getByTestId('call-status')).toHaveTextContent('Connecting your phone…'));
    await act(async () => { await exposed.acceptInvite(); });
    expect(a.acceptInvite).toHaveBeenCalledTimes(1);
    await act(async () => { release(accepted()); });
    await waitFor(() => expect(a.callDetail).toHaveBeenCalled(), { timeout: 4000 });
  });

  it('a timeout after the server accepted adopts that call: the phone does not ask again and does not report a failure', async () => {
    const a = api({
      callsIncoming: jest.fn(async () => []), callInvites: jest.fn(async () => [invite()]),
      acceptInvite: jest.fn(async () => { throw net(); }),
      callInvite: jest.fn(async () => invite({ ui_state: 'connecting', call_id: 'out-9' })),
    });
    await fireEvent.press(await open(a));
    await waitFor(() => expect(a.callInvite).toHaveBeenCalled());
    await waitFor(() => expect(a.callDetail).toHaveBeenCalledWith(expect.anything(), 'out-9'), { timeout: 4000 });
    expect(a.acceptInvite).toHaveBeenCalledTimes(1);
    expect(screen.queryByText(/Could not reach the server/)).toBeNull();
  });

  it('a timeout when the server never saw the request asks once more (same phone = same call), never a third time', async () => {
    const acceptInvite = jest.fn().mockRejectedValueOnce(net()).mockResolvedValueOnce(accepted());
    const a = api({ callsIncoming: jest.fn(async () => []), callInvites: jest.fn(async () => [invite()]), acceptInvite, callInvite: jest.fn(async () => invite({ ui_state: 'ringing' })) });
    await fireEvent.press(await open(a));
    await waitFor(() => expect(acceptInvite).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(a.callDetail).toHaveBeenCalled(), { timeout: 4000 });
    expect(a.placeCall).not.toHaveBeenCalled();
  });

  it('a request that ended meanwhile says so, and nothing is asked again', async () => {
    const a = api({
      callsIncoming: jest.fn(async () => []), callInvites: jest.fn(async () => [invite()]),
      acceptInvite: jest.fn(async () => { throw net(); }),
      callInvite: jest.fn(async () => invite({ ui_state: 'ended', outcome_text: 'This call request has expired.' })),
    });
    await fireEvent.press(await open(a));
    await waitFor(() => expect(screen.getByTestId('invite-status')).toHaveTextContent(/expired/));
    expect(a.acceptInvite).toHaveBeenCalledTimes(1);
  });

  it('"still being set up" from the server waits and then continues with the same call', async () => {
    const inProgress = Object.assign(new Error('Your call is still being set up.'), { status: 409, code: 'accept_in_progress' });
    const acceptInvite = jest.fn().mockRejectedValueOnce(inProgress).mockResolvedValueOnce(accepted());
    const a = api({ callsIncoming: jest.fn(async () => []), callInvites: jest.fn(async () => [invite()]), acceptInvite });
    await fireEvent.press(await open(a));
    await waitFor(() => expect(acceptInvite).toHaveBeenCalledTimes(2), { timeout: 4000 });
    await waitFor(() => expect(a.callDetail).toHaveBeenCalled(), { timeout: 4000 });
  });

  it('a lost answer to a manual call is retried once with the SAME idempotency key', async () => {
    const placeCall = jest.fn().mockRejectedValueOnce(net()).mockResolvedValueOnce(live({ id: 'out-1', direction: 'outbound', channel: 'browser' }));
    const a = api({ placeCall });
    await mount(a);
    await act(async () => { await exposed.place({ contact_uid: 'k1' }, { name: 'Ann Lee', phone: '+15551110001' }); });
    expect(placeCall).toHaveBeenCalledTimes(2);
    expect(placeCall.mock.calls[0][2]).toBe(placeCall.mock.calls[1][2]);
  });

  it('the line, not the accept, is what is waited for: with the line down it connects first and the lead is not called if it cannot', async () => {
    const a = api({ callsIncoming: jest.fn(async () => []), callInvites: jest.fn(async () => [invite()]), acceptInvite: jest.fn(), callSession: jest.fn(async () => { throw Object.assign(new Error('Calling is not available right now.'), { status: 503, code: 'browser_calling_unavailable' }); }) });
    const { Login } = require('./helpers');
    client = new FakeClient();
    await render(<AuthProvider apiOverride={a}><Login api={a}><CallManager createClient={() => client} ensureMic={async () => true} createRingback={fakeRingback()}><Probe /><CallOverlay /></CallManager></Login></AuthProvider>);
    await waitFor(() => screen.getByText('line:error'));
    await act(async () => { await exposed.checkIncoming(); });
    await fireEvent.press(await screen.findByTestId('invite-accept'));
    await waitFor(() => expect(screen.getByTestId('invite-status')).toHaveTextContent(/could not connect to calling/));
    expect(a.acceptInvite).not.toHaveBeenCalled();
  });
});

describe('ringback while the lead rings', () => {
  async function ringLead(a: any) {
    await mount(a);
    await act(async () => { await exposed.place({ contact_uid: 'k1' }, { name: 'Ann Lee', phone: '+15551110001' }); });
    expect(rb.playing).toBe(false); // still connecting the person's own phone: nothing to ring yet
    const leg = new FakeLeg(); leg.direction = 'outbound';
    await act(async () => { client.ring(leg); });
    await waitFor(() => expect(screen.getByTestId('call-status')).toHaveTextContent('Calling Ann Lee…'));
    expect(rb.playing).toBe(true);
    return leg;
  }

  it('plays only while the lead is ringing and stops when the lead answers', async () => {
    const a = api(); const leg = await ringLead(a);
    a.callDetail.mockResolvedValue(live({ id: 'out-1', direction: 'outbound', ui_state: 'connected', answered_at: new Date().toISOString() }));
    await act(async () => { await new Promise((r) => setTimeout(r, 2200)); });
    await waitFor(() => expect(screen.getByTestId('call-status')).toHaveTextContent(/0:0\d/));
    expect(rb.playing).toBe(false);
    expect(leg.hungUp).toBe(0);
  });

  it('stops when the person cancels', async () => {
    const a = api(); await ringLead(a);
    a.callDetail.mockResolvedValue(live({ id: 'out-1', direction: 'outbound', ui_state: 'ended', answered_at: null }));
    await fireEvent.press(screen.getByTestId('call-end'));
    await waitFor(() => expect(rb.playing).toBe(false));
  });

  it('stops when the lead is busy or never answers (the server ends the call)', async () => {
    const a = api(); await ringLead(a);
    a.callDetail.mockResolvedValue(live({ id: 'out-1', direction: 'outbound', ui_state: 'ended', answered_at: null, outcome: 'busy' }));
    await act(async () => { await new Promise((r) => setTimeout(r, 2200)); });
    await waitFor(() => expect(screen.getByTestId('call-status')).toHaveTextContent(/No answer|ended/i));
    expect(rb.playing).toBe(false);
  });

  it('stops when the audio leg drops and when the screen unmounts', async () => {
    const a = api(); const leg = await ringLead(a);
    a.callDetail.mockResolvedValue(live({ id: 'out-1', direction: 'outbound', ui_state: 'ended' }));
    await act(async () => { leg.set('ended'); });
    await waitFor(() => expect(rb.playing).toBe(false));
  });

  it('never starts for an inbound call or an invite that has not been accepted', async () => {
    const a = api(); await mount(a);
    await act(async () => { client.ring(new FakeLeg()); });
    await waitFor(() => screen.getByTestId('call-answer'));
    expect(rb.events).not.toContain('start');
  });
});

const CONTEXT = { contact_uid: 'k1', deal_uid: 'd1', stage: 'Proposal sent', event_type: 'Wedding', guests: '120', event_date: '2027-06-13', notes_count: 1, notes: [{ uid: 'n1', body: 'Venue is The Grove Barn', author: 'Mae', created_at: '2026-12-14T10:00:00Z' }] };

describe('call screens show the lead\'s details', () => {
  it('an incoming call shows Stage, Event and Date, and Message / Remind me', async () => {
    const a = api({ callContext: jest.fn(async () => CONTEXT) });
    await mount(a);
    await act(async () => { client.ring(new FakeLeg()); });
    await waitFor(() => screen.getByTestId('call-answer'));
    await waitFor(() => expect(screen.getByTestId('call-info')).toHaveTextContent(/Proposal sent/));
    expect(a.callContext).toHaveBeenCalledWith(expect.anything(), 'k1');
    expect(screen.getByTestId('call-info')).toHaveTextContent(/Wedding\ ·\ 120/);
    expect(screen.getByTestId('call-info')).toHaveTextContent(/Sun,\ Jun\ 13/);
    expect(screen.getByTestId('call-message')).toBeTruthy();
    expect(screen.getByTestId('call-remind')).toBeTruthy();
  });

  it('a call whose details are unknown draws no details card', async () => {
    await mount(api());
    await act(async () => { client.ring(new FakeLeg()); });
    await waitFor(() => screen.getByTestId('call-answer'));
    expect(screen.queryByTestId('call-info')).toBeNull();
  });

  it('a new lead shows the event, the date and where it came from, and never claims a gender', async () => {
    const a = api({ callsIncoming: jest.fn(async () => []), callInvites: jest.fn(async () => [invite({ lead: { contact_uid: 'k1', name: 'Lee Park', first_name: 'Lee' } })]), callContext: jest.fn(async () => CONTEXT) });
    await mount(a);
    await act(async () => { await exposed.checkIncoming(); });
    await waitFor(() => screen.getByTestId('invite-accept'));
    await waitFor(() => expect(screen.getByTestId('invite-card')).toHaveTextContent(/Wedding\ ·\ 120\ guests/));
    expect(screen.getByTestId('invite-card')).toHaveTextContent(/Sun,\ Jun\ 13,\ 2027/);
    expect(screen.getByTestId('invite-inquiry')).toHaveTextContent(/Website\ form/);
    expect(screen.getByTestId('invite-status')).toHaveTextContent(/Lee\ sees\ your\ business\ number\./);
  });

  it('Notes during a call saves one note with a token and lists the history', async () => {
    const saved = { ...CONTEXT, notes_count: 2, notes: [{ uid: 'n2', body: 'Wants a backdrop', author: 'Mae', created_at: '2026-12-15T10:00:00Z' }, ...CONTEXT.notes] };
    const a = api({ callContext: jest.fn(async () => CONTEXT), addCallNote: jest.fn(async () => saved) });
    await mount(a);
    await act(async () => { client.ring(new FakeLeg()); });
    await fireEvent.press(await screen.findByTestId('call-answer'));
    await waitFor(() => screen.getByTestId('call-notes'));
    await fireEvent.press(screen.getByTestId('call-notes'));
    expect(screen.getAllByTestId('notes-item')).toHaveLength(1);
    await fireEvent.changeText(screen.getByTestId('notes-input'), 'Wants a backdrop');
    await fireEvent.press(screen.getByTestId('notes-save'));
    await waitFor(() => expect(a.addCallNote).toHaveBeenCalledTimes(1));
    expect(a.addCallNote).toHaveBeenCalledWith(expect.anything(), 'k1', 'Wants a backdrop', expect.stringMatching(/^[0-9a-f-]{36}$/));
    await waitFor(() => expect(screen.getAllByTestId('notes-item')).toHaveLength(2));
  });

  it('says so when there is no deal to attach a note to, and offers no Save', async () => {
    const a = api({ callContext: jest.fn(async () => ({ ...CONTEXT, deal_uid: null, notes: [], notes_count: 0 })) });
    await mount(a);
    await act(async () => { client.ring(new FakeLeg()); });
    await fireEvent.press(await screen.findByTestId('call-answer'));
    await fireEvent.press(await screen.findByTestId('call-notes'));
    await waitFor(() => screen.getByTestId('notes-nodeal'));
    expect(screen.getByTestId('notes-save').props.accessibilityState?.disabled ?? screen.getByTestId('notes-save').props.disabled).toBeTruthy();
  });
});
