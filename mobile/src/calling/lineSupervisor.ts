import type { VoiceClient } from './voiceClient';
import { ambientStep } from './callTrace';
import type { VoiceSession } from '../api/voice';
import { getLineDiag, sanitizeLineError, setLineDiag } from './lineDiagnostics';

export type LineStatus = 'off' | 'connecting' | 'ready' | 'error';
export type EnsureResult = 'ready' | 'failed' | 'timeout' | 'cancelled';

export const BACKOFF_MS = [1_000, 2_000, 4_000, 8_000, 15_000, 30_000] as const;
export const HEARTBEAT_MS = 30_000;
const MAX_HEARTBEAT_FAILURES = 3;

type Opts = {
  client: VoiceClient;
  getSession: () => Promise<VoiceSession>;
  heartbeat: (sessionId: string) => Promise<unknown>;
  pushToken: () => string | null;
  onStatus: (s: LineStatus) => void;
  /** True while a call is live: the line is never torn down underneath one. */
  isBusy?: () => boolean;
  /** Android: close the socket cleanly while the app is in the background, so the provider rings this phone by push instead of into a dead socket. */
  parkInBackground?: boolean;
  /** The app process was started in the background (a push wake-up). Do not log in on the shared credential: the provider would punt the wake-up's own client and hang up the call. */
  startInBackground?: boolean;
  /** True while the line holds an invitation nobody has taken yet: closing the socket then would destroy the call that is ringing. */
  hasPendingInvitation?: () => boolean;
  random?: () => number;
};

/**
 * Owns the connection to the calling provider for one signed-in Business: session request -> provider login -> heartbeat, with bounded
 * exponential-backoff reconnection. One attempt at a time, one heartbeat timer, and every asynchronous step checks that this supervisor has
 * not been stopped (sign-out, calls off, Business switch) so nothing late can act for a previous account.
 */
export class LineSupervisor {
  status: LineStatus = 'off';
  private stopped = false;
  private foreground = true;
  private parked = false;
  private parkTimer: ReturnType<typeof setTimeout> | null = null;
  private attempt: Promise<boolean> | null = null;
  private retryTimer: ReturnType<typeof setTimeout> | null = null;
  private beatTimer: ReturnType<typeof setInterval> | null = null;
  private failures = 0;
  private beatFailures = 0;
  private sessionId: string | null = null;
  private connectedAt = 0;
  private flaps = 0; // drops that came soon after connecting
  private waiters = new Set<(r: EnsureResult) => void>();

  constructor(private o: Opts) {}

  /** Begin connecting (idempotent). */
  start(): void {
    if (this.stopped) return;
    if (this.o.parkInBackground && this.o.startInBackground) {
      this.foreground = false; this.parked = true;
      ambientStep('app started in the background: not logging in on the shared credential (the push wake-up owns it)', this.o.client.id);
      this.set('off');
      return;
    }
    void this.connectNow('start');
  }

  private set(s: LineStatus) {
    if (this.status === s) return;
    this.status = s;
    setLineDiag({ status: s });
    this.o.onStatus(s);
  }

  private clearRetry() { if (this.retryTimer) { clearTimeout(this.retryTimer); this.retryTimer = null; } setLineDiag({ reconnect: { ...getLineDiag().reconnect, nextInMs: null } }); }
  private clearBeat() { if (this.beatTimer) { clearInterval(this.beatTimer); this.beatTimer = null; } }

  private delay(): number {
    const base = BACKOFF_MS[Math.min(Math.max(0, this.failures - 1), BACKOFF_MS.length - 1)]; // first retry = 1s
    const jitter = 1 + ((this.o.random?.() ?? Math.random()) - 0.5) * 0.4; // +-20% so many phones do not retry in lockstep
    return Math.round(base * jitter);
  }

  private scheduleRetry(reason: string) {
    if (this.stopped || !this.foreground || this.retryTimer) return;
    const ms = this.delay();
    const r = getLineDiag().reconnect;
    setLineDiag({ reconnect: { ...r, attempts: this.failures, nextInMs: ms, reason } });
    this.retryTimer = setTimeout(() => { this.retryTimer = null; void this.connectNow(reason); }, ms);
  }

  /** Connect now (or join the attempt already running). Resolves true when the line is ready. */
  connectNow(reason: string): Promise<boolean> {
    if (this.stopped) return Promise.resolve(false);
    if (this.attempt) return this.attempt;
    this.clearRetry();
    const run = this.run(reason).finally(() => { this.attempt = null; });
    this.attempt = run;
    return run;
  }

  private async run(reason: string): Promise<boolean> {
    this.set('connecting');
    this.clearBeat();
    const d = getLineDiag();
    setLineDiag({ reconnect: { ...d.reconnect, total: d.reconnect.total + (reason === 'start' ? 0 : 1), reason, nextInMs: null }, session: { state: 'pending', at: Date.now() }, provider: { state: 'connecting', at: Date.now() } });
    try {
      let s: VoiceSession;
      try {
        s = await this.o.getSession();
      } catch (e) {
        const err = e as { status?: number; code?: string };
        setLineDiag({ session: { state: 'failed', httpStatus: err?.status, code: err?.code, message: sanitizeLineError((e as Error)?.message ?? ''), at: Date.now() }, provider: { state: 'none', error: sanitizeLineError(e), at: Date.now() } });
        throw e;
      }
      if (this.stopped) return false;
      setLineDiag({ session: { state: 'ok', at: Date.now() } });
      this.sessionId = s.session_id;
      await this.o.client.connect(s.login_token, { pushToken: this.o.pushToken() });
      if (this.stopped) return false;
      this.failures = this.flaps; this.beatFailures = 0; this.connectedAt = Date.now();
      setLineDiag({ provider: { state: 'connected', at: Date.now() }, reconnect: { ...getLineDiag().reconnect, attempts: 0, nextInMs: null } });
      this.set('ready');
      this.startBeat();
      this.resolveWaiters('ready');
      return true;
    } catch (e) {
      if (this.stopped) return false;
      this.failures += 1;
      setLineDiag({ provider: { state: 'error', error: sanitizeLineError(e), at: Date.now() } });
      this.set('error');
      this.resolveWaiters('failed');
      this.scheduleRetry(sanitizeLineError(e));
      return false;
    }
  }

  private startBeat() {
    this.clearBeat();
    const beat = () => {
      const id = this.sessionId;
      if (this.stopped || !id) return;
      this.o.heartbeat(id).then(() => {
        if (this.stopped) return;
        this.beatFailures = 0;
        setLineDiag({ lastHeartbeat: { ok: true, at: Date.now() } });
      }).catch((e: { code?: string; status?: number }) => {
        if (this.stopped) return;
        this.beatFailures += 1;
        setLineDiag({ lastHeartbeat: { ok: false, at: Date.now(), code: e?.code ?? (e?.status ? String(e.status) : 'error') } });
        // The server no longer knows this session (expired / replaced): sign in again, once, unless a call is live.
        const expired = e?.code === 'browser_session_required' || e?.status === 409;
        // Never within seconds of a fresh sign-in: a server that refuses presence right after issuing a session must not cause a tight
        // sign-in loop. The next beat (30 s later) decides.
        const fresh = Date.now() - this.connectedAt < 10_000;
        if ((expired || this.beatFailures >= MAX_HEARTBEAT_FAILURES) && !this.o.isBusy?.() && !fresh) this.reconnect(expired ? 'session expired' : 'heartbeat failing');
      });
    };
    beat();
    this.beatTimer = setInterval(beat, HEARTBEAT_MS);
  }

  /** The provider connection dropped or errored after it was ready: mark it, then reconnect quickly (first retry is immediate-ish). */
  onProviderError(message: string) {
    if (this.stopped || this.attempt || this.parked) return; // an attempt in flight reports its own failure; a parked socket was closed on purpose
    setLineDiag({ provider: { state: 'closed', error: sanitizeLineError(message), at: Date.now() } });
    // A line that was healthy for a while and drops reconnects at the shortest delay. One that drops right after connecting (two phones
    // signing into the same calling account can displace each other) keeps its growing backoff, so they cannot ping-pong.
    this.flaps = Date.now() - this.connectedAt >= 30_000 ? 0 : this.flaps + 1;
    this.failures = Math.max(1, this.flaps);
    this.set('error');
    this.clearBeat();
    this.scheduleRetry(sanitizeLineError(message));
  }

  /** Drop what we have and connect again now (app resume, network back, user tapped Reconnect). */
  reconnect(reason: string): Promise<boolean> {
    if (this.stopped) return Promise.resolve(false);
    if (this.attempt) return this.attempt;
    // A healthy line that carries a live call (or a call being answered) is never torn down: connect() closes the socket first, and that
    // would destroy the invitation's peer connection under the person answering it.
    if (this.status === 'ready' && this.o.client.isConnected?.() !== false && this.o.isBusy?.()) {
      ambientStep(`reconnect (${reason}) deferred: the line carries a live call`, this.o.client.id);
      return Promise.resolve(true);
    }
    this.clearRetry(); this.clearBeat();
    return this.connectNow(reason);
  }

  /**
   * A socket the OS has silently frozen still looks registered to the provider, which then delivers an incoming call into it and never to
   * the phone the push wakes. Closing it cleanly while nothing is using it makes the push the only way in. Never while a call or an
   * untaken invitation is on it: it is retried until the line is idle.
   */
  private maybePark(): void {
    if (!this.o.parkInBackground || this.foreground || this.stopped || this.parked || this.attempt) return;
    if (this.o.client.isConnected?.() === false) return;
    if (this.o.isBusy?.() || this.o.hasPendingInvitation?.()) {
      if (!this.parkTimer) this.parkTimer = setTimeout(() => { this.parkTimer = null; this.maybePark(); }, 8_000);
      return;
    }
    this.parked = true;
    this.clearBeat();
    ambientStep('app in background: closing the in-app socket so the push wake-up is the only way in', this.o.client.id);
    try { this.o.client.disconnect('app in background (the push wakes this phone)'); } catch { /* ignore */ }
    this.set('off');
  }

  /** App went to the background / came back. Backgrounded apps do not hammer the server; foreground resumes immediately. */
  setForeground(fg: boolean) {
    this.foreground = fg;
    if (!fg) { this.clearRetry(); this.maybePark(); return; }
    if (this.parkTimer) { clearTimeout(this.parkTimer); this.parkTimer = null; }
    if (this.stopped) return;
    if (this.parked) { this.parked = false; this.failures = 0; void this.reconnect('app resumed'); return; }
    if (this.status !== 'ready' || this.o.client.isConnected?.() === false) { this.failures = Math.min(this.failures, 1); void this.reconnect('app resumed'); }
    else if (this.sessionId) { /* healthy: the next heartbeat tick confirms it */ }
  }

  /**
   * Called when the person taps Call. Resolves 'ready' as soon as the line is usable (reconnecting right now if it is not), or why not.
   * Cancelling the returned token resolves 'cancelled' and the caller must then not place anything.
   */
  ensure(timeoutMs = 15_000): { result: Promise<EnsureResult>; cancel: () => void } {
    if (this.stopped) return { result: Promise.resolve('cancelled'), cancel: () => undefined };
    if (this.status === 'ready' && this.o.client.isConnected?.() !== false) return { result: Promise.resolve('ready'), cancel: () => undefined };
    let done: (r: EnsureResult) => void = () => undefined;
    let timer: ReturnType<typeof setTimeout> | null = null;
    const result = new Promise<EnsureResult>((resolve) => {
      done = (r) => { if (timer) { clearTimeout(timer); timer = null; } this.waiters.delete(done); resolve(r); };
      this.waiters.add(done);
      timer = setTimeout(() => done('timeout'), timeoutMs);
    });
    void this.reconnect('call requested');
    return { result, cancel: () => done('cancelled') };
  }

  private resolveWaiters(r: EnsureResult) { for (const w of [...this.waiters]) w(r); }

  /** Sign-out, calls turned off, Business switch: nothing may connect, retry, beat or place a call afterwards. */
  stop() {
    if (this.parkTimer) { clearTimeout(this.parkTimer); this.parkTimer = null; }
    this.stopped = true;
    this.clearRetry(); this.clearBeat();
    this.resolveWaiters('cancelled');
    this.sessionId = null;
    this.set('off');
  }
}
