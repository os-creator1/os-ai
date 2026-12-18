import { instrumentPeer } from '../src/calling/telnyxClient';

function fakeCall(wait: () => Promise<unknown>, sdp = 'v=0\na=candidate:1 1 udp 1 10.0.0.2 5000 typ host\n') {
  const peer: any = {
    instance: { iceGatheringState: 'gathering' },
    localDescription: { sdp },
    waitForIceGatheringComplete: wait,
    attachLocalStream: async () => peer,
    createAnswer: async () => peer,
    close: () => undefined,
  };
  return { peer, state: 'connecting', hangup: () => undefined };
}

describe('bounded ICE wait', () => {
  beforeEach(() => jest.useFakeTimers());
  afterEach(() => jest.useRealTimers());

  it('lets the answer proceed when ICE never completes, and records the candidate count', async () => {
    const steps: string[] = [];
    const call = fakeCall(() => new Promise(() => undefined));
    instrumentPeer(call, (s) => steps.push(s), 1000);
    const p = call.peer.waitForIceGatheringComplete();
    jest.advanceTimersByTime(1000);
    await expect(p).resolves.toBe(call.peer);
    expect(steps.some((s) => /incomplete after 1000ms: answering with 1 candidate/.test(s))).toBe(true);
  });

  it('completes from the gathering events without any timer firing', async () => {
    const steps: string[] = [];
    const call = fakeCall(() => new Promise(() => undefined));
    const listeners: Record<string, Array<(e?: any) => void>> = {};
    call.peer.instance = { iceGatheringState: 'gathering', addEventListener: (n: string, f: any) => { (listeners[n] ||= []).push(f); }, removeEventListener: () => undefined };
    instrumentPeer(call, (s) => steps.push(s), 60_000);
    const p = call.peer.waitForIceGatheringComplete();
    call.peer.instance.iceGatheringState = 'complete';
    listeners.icegatheringstatechange.forEach((f) => f());
    await expect(p).resolves.toBe(call.peer);
    expect(steps).toContain('ICE gathering complete (event)');
  });

  it('answers shortly after a public address is found instead of waiting the whole limit', async () => {
    const steps: string[] = [];
    const call = fakeCall(() => new Promise(() => undefined));
    const listeners: Record<string, Array<(e?: any) => void>> = {};
    call.peer.instance = { iceGatheringState: 'gathering', addEventListener: (n: string, f: any) => { (listeners[n] ||= []).push(f); }, removeEventListener: () => undefined };
    instrumentPeer(call, (s) => steps.push(s), 60_000);
    const p = call.peer.waitForIceGatheringComplete();
    listeners.icecandidate.forEach((f) => f({ candidate: { candidate: 'candidate:1 1 udp 1 10.0.0.2 5000 typ host' } }));
    listeners.icecandidate.forEach((f) => f({ candidate: { candidate: 'candidate:2 1 udp 1 1.2.3.4 5000 typ srflx raddr 10.0.0.2' } }));
    jest.advanceTimersByTime(300);
    await expect(p).resolves.toBe(call.peer);
    expect(steps).toContain('ICE gathering complete (public address found)');
  });

  it('does not delay or log a timeout when ICE completes in time', async () => {
    const steps: string[] = [];
    const call = fakeCall(() => Promise.resolve('ok'));
    instrumentPeer(call, (s) => steps.push(s), 1000);
    await call.peer.waitForIceGatheringComplete();
    jest.advanceTimersByTime(5000);
    expect(steps.some((s) => /incomplete/.test(s))).toBe(false);
    expect(steps).toContain('ICE gathering done');
  });
});
