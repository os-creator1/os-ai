import { LineSupervisor, BACKOFF_MS, HEARTBEAT_MS } from '../src/calling/lineSupervisor';
import { getLineDiag, lineDiagLines, resetLineDiag } from '../src/calling/lineDiagnostics';

type Err = Error & { status?: number; code?: string };
const apiErr = (status: number, code: string, msg = 'nope'): Err => Object.assign(new Error(msg), { status, code });

function make(over: { session?: jest.Mock; connect?: jest.Mock; heartbeat?: jest.Mock; busy?: () => boolean; connected?: () => boolean; park?: boolean; bg?: boolean; pending?: () => boolean } = {}) {
  const statuses: string[] = [];
  const client: any = {
    connect: over.connect ?? jest.fn(async () => undefined),
    disconnect: jest.fn(), onIncomingLeg: () => () => undefined, onError: () => () => undefined,
    isConnected: over.connected ?? (() => true),
  };
  const getSession = over.session ?? jest.fn(async () => ({ login_token: 'jwt-secret-token-value-123456789012345', expires_in: 3600, session_id: 'sess-1' }));
  const heartbeat = over.heartbeat ?? jest.fn(async () => ({ available: true }));
  const sup = new LineSupervisor({ client, getSession, heartbeat, pushToken: () => 'push-token-abc', onStatus: (s) => statuses.push(s), isBusy: over.busy, parkInBackground: over.park, startInBackground: over.bg, hasPendingInvitation: over.pending, random: () => 0.5 });
  return { sup, client, getSession, heartbeat, statuses };
}
const flush = async () => { for (let i = 0; i < 6; i++) await Promise.resolve(); };

beforeEach(() => { jest.useFakeTimers(); resetLineDiag(); });
afterEach(() => jest.useRealTimers());

describe('connecting', () => {
  it('requests a session, logs in with the push token, goes ready and starts exactly one heartbeat', async () => {
    const t = make();
    t.sup.start(); await flush();
    expect(t.sup.status).toBe('ready');
    expect(t.client.connect).toHaveBeenCalledWith(expect.any(String), { pushToken: 'push-token-abc' });
    expect(t.heartbeat).toHaveBeenCalledTimes(1);
    await jest.advanceTimersByTimeAsync(HEARTBEAT_MS * 3);
    expect(t.heartbeat).toHaveBeenCalledTimes(4); // one timer: one beat per interval
    expect(getLineDiag().lastHeartbeat?.ok).toBe(true);
    expect(getLineDiag().session.state).toBe('ok');
    expect(getLineDiag().provider.state).toBe('connected');
  });

  it('joins an attempt already running instead of starting a second connection', async () => {
    const t = make();
    t.sup.start(); t.sup.start(); void t.sup.reconnect('x'); void t.sup.ensure();
    await flush();
    expect(t.getSession).toHaveBeenCalledTimes(1);
    expect(t.client.connect).toHaveBeenCalledTimes(1);
  });

  it('reconnecting after ready never leaves two heartbeat timers', async () => {
    const t = make();
    t.sup.start(); await flush();
    await t.sup.reconnect('again'); await flush();
    await t.sup.reconnect('and again'); await flush();
    t.heartbeat.mockClear();
    await jest.advanceTimersByTimeAsync(HEARTBEAT_MS);
    expect(t.heartbeat).toHaveBeenCalledTimes(1);
  });
});

describe('failure and bounded exponential backoff', () => {
  it('retries a failed session request with growing, capped delays, records the real error, and recovers', async () => {
    const session = jest.fn(async () => { throw apiErr(503, 'browser_calling_unavailable', 'Calling is not available right now.'); });
    const t = make({ session });
    t.sup.start(); await flush();
    expect(t.sup.status).toBe('error');
    expect(getLineDiag().session).toMatchObject({ state: 'failed', httpStatus: 503, code: 'browser_calling_unavailable' });
    const seen: number[] = [];
    for (let i = 0; i < BACKOFF_MS.length + 2; i++) {
      seen.push(getLineDiag().reconnect.nextInMs ?? -1);
      await jest.advanceTimersByTimeAsync(getLineDiag().reconnect.nextInMs ?? 0); await flush();
    }
    expect(seen[0]).toBe(1000);
    expect(seen.slice(0, 4)).toEqual([1000, 2000, 4000, 8000]);
    expect(Math.max(...seen)).toBe(30_000); // bounded
    expect(session.mock.calls.length).toBeGreaterThan(BACKOFF_MS.length);
    session.mockResolvedValue({ login_token: 'x', expires_in: 3600, session_id: 's2' } as never);
    await jest.advanceTimersByTimeAsync(30_000); await flush();
    expect(t.sup.status).toBe('ready');
    expect(getLineDiag().reconnect.attempts).toBe(0);
  });

  it('a provider login refusal is surfaced (sanitized), not swallowed', async () => {
    const connect = jest.fn(async () => { throw new Error('Login failed. token=abcdefghijklmnopqrstuvwxyz0123456789 call 123456789'); });
    const t = make({ connect });
    t.sup.start(); await flush();
    const e = getLineDiag().provider.error ?? '';
    expect(e).toContain('Login failed');
    expect(e).not.toMatch(/abcdefghijklmnopqrstuvwxyz0123456789|123456789/); // no token-like strings or long numbers
    expect(lineDiagLines().join('\n')).not.toMatch(/jwt-secret|push-token-abc|sess-1/);
  });

  it('a dropped provider connection after ready reconnects on its own', async () => {
    const t = make();
    t.sup.start(); await flush();
    t.sup.onProviderError('WebSocket closed');
    expect(t.sup.status).toBe('error');
    await jest.advanceTimersByTimeAsync(1100); await flush();
    expect(t.sup.status).toBe('ready');
    expect(t.getSession).toHaveBeenCalledTimes(2);
  });

  it('two phones displacing each other cannot ping-pong: a drop right after connecting keeps growing the backoff', async () => {
    const t = make();
    t.sup.start(); await flush();
    const delays: number[] = [];
    for (let i = 0; i < 3; i++) {
      t.sup.onProviderError('WebSocket closed'); // dropped seconds after connecting
      delays.push(getLineDiag().reconnect.nextInMs ?? -1);
      await jest.advanceTimersByTimeAsync(delays[i] + 50); await flush();
    }
    expect(delays[1]).toBeGreaterThan(delays[0]);
    expect(delays[2]).toBeGreaterThan(delays[1]);
    await jest.advanceTimersByTimeAsync(31_000); // healthy for a while, then a drop: shortest delay again
    t.sup.onProviderError('WebSocket closed');
    expect(getLineDiag().reconnect.nextInMs).toBe(1000);
  });

  it('does not retry while the app is in the background, and reconnects immediately on resume', async () => {
    const session = jest.fn(async () => { throw apiErr(0, 'network', 'Could not reach the server.'); });
    const t = make({ session });
    t.sup.start(); await flush();
    t.sup.setForeground(false);
    const n = session.mock.calls.length;
    await jest.advanceTimersByTimeAsync(120_000); await flush();
    expect(session.mock.calls.length).toBe(n);
    session.mockResolvedValue({ login_token: 'x', expires_in: 3600, session_id: 's2' } as never);
    t.sup.setForeground(true); await flush();
    expect(t.sup.status).toBe('ready');
  });
});

describe('parking in the background (Android)', () => {
  it('closes the socket cleanly when the app goes to the background, ignores that close, and reconnects on resume', async () => {
    const t = make({ park: true });
    t.sup.start(); await flush();
    t.sup.setForeground(false);
    t.client.isConnected = () => false; // a disconnected client, as the real one reports after disconnect()
    expect(t.client.disconnect).toHaveBeenCalledTimes(1);
    expect(t.sup.status).toBe('off');
    t.sup.onProviderError('WebSocket closed'); // the close we caused
    await jest.advanceTimersByTimeAsync(120_000); await flush();
    expect(t.getSession).toHaveBeenCalledTimes(1);
    expect(t.heartbeat).toHaveBeenCalledTimes(1);
    t.sup.setForeground(true); await flush();
    expect(t.getSession).toHaveBeenCalledTimes(2);
    expect(t.sup.status).toBe('ready');
  });

  it('never closes a socket that carries a live call', async () => {
    const t = make({ park: true, busy: () => true });
    t.sup.start(); await flush();
    t.sup.setForeground(false);
    expect(t.client.disconnect).not.toHaveBeenCalled();
    expect(t.sup.status).toBe('ready');
  });

  it('never closes the socket while an untaken invitation is ringing on it, and parks once the line is idle', async () => {
    let pending = true;
    const t = make({ park: true, pending: () => pending });
    t.sup.start(); await flush();
    t.sup.setForeground(false);
    expect(t.client.disconnect).not.toHaveBeenCalled();
    await jest.advanceTimersByTimeAsync(8_000);
    expect(t.client.disconnect).not.toHaveBeenCalled();
    pending = false;
    await jest.advanceTimersByTimeAsync(8_000);
    expect(t.client.disconnect).toHaveBeenCalledTimes(1);
    expect(t.sup.status).toBe('off');
  });

  it('coming back to the foreground cancels a pending park', async () => {
    const t = make({ park: true, pending: () => true });
    t.sup.start(); await flush();
    t.sup.setForeground(false);
    t.sup.setForeground(true);
    await jest.advanceTimersByTimeAsync(30_000);
    expect(t.client.disconnect).not.toHaveBeenCalled();
  });

  it('does nothing unless parking is switched on', async () => {
    const t = make();
    t.sup.start(); await flush();
    t.sup.setForeground(false);
    expect(t.client.disconnect).not.toHaveBeenCalled();
  });
});

describe('expired sessions', () => {
  it('a heartbeat that says the session is gone signs in again (once)', async () => {
    const heartbeat = jest.fn(async () => ({ available: true }));
    const t = make({ heartbeat });
    t.sup.start(); await flush();
    heartbeat.mockRejectedValueOnce(apiErr(409, 'browser_session_required'));
    await jest.advanceTimersByTimeAsync(HEARTBEAT_MS); await flush();
    expect(t.getSession).toHaveBeenCalledTimes(2);
    expect(t.sup.status).toBe('ready');
    expect(getLineDiag().reconnect.total).toBe(1);
  });

  it('never tears the line down underneath a live call', async () => {
    let busy = true;
    const heartbeat = jest.fn(async () => ({ available: true }));
    const t = make({ heartbeat, busy: () => busy });
    t.sup.start(); await flush();
    heartbeat.mockRejectedValueOnce(apiErr(409, 'browser_session_required')).mockRejectedValueOnce(apiErr(409, 'browser_session_required'));
    await jest.advanceTimersByTimeAsync(HEARTBEAT_MS * 2); await flush();
    expect(t.getSession).toHaveBeenCalledTimes(1);
    busy = false;
    heartbeat.mockRejectedValueOnce(apiErr(409, 'browser_session_required'));
    await jest.advanceTimersByTimeAsync(HEARTBEAT_MS); await flush();
    expect(t.getSession).toHaveBeenCalledTimes(2);
  });

  it('a server that refuses presence right after issuing a session does not cause a tight sign-in loop', async () => {
    const heartbeat = jest.fn(async () => { throw apiErr(409, 'browser_session_required'); });
    const t = make({ heartbeat });
    t.sup.start(); await flush();
    await jest.advanceTimersByTimeAsync(HEARTBEAT_MS); await flush();
    expect(t.getSession.mock.calls.length).toBeLessThanOrEqual(2); // at most one re-sign-in per heartbeat interval
  });
});

describe('ensure() for a tapped Call', () => {
  it('is immediate when the line is up', async () => {
    const t = make(); t.sup.start(); await flush();
    await expect(t.sup.ensure().result).resolves.toBe('ready');
    expect(t.getSession).toHaveBeenCalledTimes(1);
  });

  it('connects right now when it is not up and resolves ready once, without waiting for the backoff timer', async () => {
    const session = jest.fn().mockRejectedValueOnce(apiErr(0, 'network')).mockResolvedValue({ login_token: 'x', expires_in: 3600, session_id: 's' });
    const t = make({ session });
    t.sup.start(); await flush();
    expect(t.sup.status).toBe('error');
    const w = t.sup.ensure(); await flush();
    await expect(w.result).resolves.toBe('ready');
    expect(session).toHaveBeenCalledTimes(2);
  });

  it('times out, and can be cancelled', async () => {
    const connect = jest.fn(() => new Promise<void>(() => undefined)); // never connects
    const t = make({ connect });
    t.sup.start(); await flush();
    const w = t.sup.ensure(15_000);
    await jest.advanceTimersByTimeAsync(15_001);
    await expect(w.result).resolves.toBe('timeout');
    const w2 = t.sup.ensure(15_000);
    w2.cancel();
    await expect(w2.result).resolves.toBe('cancelled');
  });

  it('stop() (sign-out / Business switch) cancels waiters and silences every timer', async () => {
    const connect = jest.fn(() => new Promise<void>(() => undefined));
    const t = make({ connect });
    t.sup.start(); await flush();
    const w = t.sup.ensure();
    t.sup.stop();
    await expect(w.result).resolves.toBe('cancelled');
    expect(t.sup.status).toBe('off');
    const n = t.getSession.mock.calls.length;
    await jest.advanceTimersByTimeAsync(120_000); await flush();
    expect(t.getSession.mock.calls.length).toBe(n);
    await expect(t.sup.ensure().result).resolves.toBe('cancelled');
  });
});

describe('a healthy line that carries a live call is never torn down', () => {
  it('an app-resume / network / heartbeat reconnect is deferred while busy, and runs when the call is over', async () => {
    let busy = true;
    const t = make({ busy: () => busy });
    t.sup.start(); await flush();
    expect(t.client.connect).toHaveBeenCalledTimes(1);
    await t.sup.reconnect('network back'); await flush();
    expect(t.client.connect).toHaveBeenCalledTimes(1); // connect() would close the socket first, destroying the invitation's peer
    busy = false;
    await t.sup.reconnect('network back'); await flush();
    expect(t.client.connect).toHaveBeenCalledTimes(2);
  });
});

describe('started by a push wake-up (background launch)', () => {
  it('does not log in on the shared credential, then connects when the app comes to the front', async () => {
    const t = make({ park: true, bg: true });
    t.sup.start(); await flush();
    expect(t.getSession).not.toHaveBeenCalled();
    expect(t.client.connect).not.toHaveBeenCalled();
    t.sup.setForeground(true); await flush();
    expect(t.client.connect).toHaveBeenCalledTimes(1);
    expect(t.sup.status).toBe('ready');
  });
  it('still connects at once when the app starts in front', async () => {
    const t = make({ park: true, bg: false });
    t.sup.start(); await flush();
    expect(t.client.connect).toHaveBeenCalledTimes(1);
  });
});
