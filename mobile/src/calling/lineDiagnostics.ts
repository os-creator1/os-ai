/**
 * Support snapshot of the calling LINE (the connection to the calling provider), separate from permissions. Holds only statuses, counters,
 * timestamps and sanitized messages: never a token, session id, phone number, name or Business detail.
 */
export type LineDiag = {
  status: 'off' | 'connecting' | 'ready' | 'error';
  session: { state: 'idle' | 'pending' | 'ok' | 'failed'; httpStatus?: number; code?: string; message?: string; at?: number };
  provider: { state: 'none' | 'connecting' | 'connected' | 'closed' | 'error'; error?: string; at?: number };
  lastHeartbeat: { ok: boolean; at: number; code?: string } | null;
  reconnect: { attempts: number; total: number; nextInMs: number | null; reason?: string };
  nativePush: { state: 'unknown' | 'no-token' | 'registered' | 'failed'; error?: string; at?: number };
  /** How the most recent call ended, as the server reports it (provider reason codes only). */
  lastCall: { state: string; outcome?: string | null; failure?: string | null; hangupCause?: string | null; secsSinceDial?: number; at: number } | null;
};

const blank = (): LineDiag => ({
  status: 'off', session: { state: 'idle' }, provider: { state: 'none' }, lastHeartbeat: null,
  reconnect: { attempts: 0, total: 0, nextInMs: null }, nativePush: { state: 'unknown' }, lastCall: null,
});

let snapshot: LineDiag = blank();

/**
 * Step-by-step trace of the LAST incoming call on this phone (test-build diagnostics): which step ran and how many milliseconds after
 * the wake-up. Step names and elapsed times only: never a number, name, id, token or Business detail.
 */
let trace: { startedAt: number; steps: Array<{ ms: number; step: string }> } = { startedAt: 0, steps: [] };
export function traceIncoming(step: string, now = Date.now()): void {
  if (step === 'native push received') trace = { startedAt: now, steps: [] };
  if (trace.startedAt === 0) trace.startedAt = now;
  if (trace.steps.length < 40) trace.steps.push({ ms: now - trace.startedAt, step: step.replace(/\d{5,}/g, '#').slice(0, 90) });
}
export function incomingTraceLines(): string[] {
  return trace.steps.length === 0 ? ['Incoming call trace: no incoming call yet'] : ['Incoming call trace (last call):', ...trace.steps.map((t) => `  +${t.ms}ms ${t.step}`)];
}
export function resetIncomingTrace(): void { trace = { startedAt: 0, steps: [] }; }

export function setLineDiag(patch: Partial<LineDiag>): void { snapshot = { ...snapshot, ...patch }; }
export function resetLineDiag(): void { const push = snapshot.nativePush; snapshot = { ...blank(), nativePush: push }; }
export function getLineDiag(): LineDiag { return snapshot; }

/** Short, safe text for a failure: class/message only, long digit runs and token-looking strings removed. */
export function sanitizeLineError(e: unknown): string {
  const raw = e instanceof Error ? `${e.name}: ${e.message}` : typeof e === 'string' ? e : 'unknown error';
  return raw.replace(/\d{5,}/g, '#').replace(/[A-Za-z0-9_-]{28,}/g, '…').replace(/\s+/g, ' ').trim().slice(0, 160);
}

const ago = (t?: number) => (t ? `${Math.max(0, Math.round((Date.now() - t) / 1000))}s ago` : 'never');

/** One line each, for the test-build diagnostics screen. */
export function lineDiagLines(d: LineDiag = snapshot): string[] {
  return [
    `Calling line: ${d.status}`,
    `Voice session request: ${d.session.state}${d.session.httpStatus ? ` (HTTP ${d.session.httpStatus}${d.session.code ? ` ${d.session.code}` : ''})` : d.session.code ? ` (${d.session.code})` : ''}${d.session.message ? ` — ${d.session.message}` : ''} ${d.session.at ? ago(d.session.at) : ''}`.trim(),
    `Provider connection: ${d.provider.state}${d.provider.error ? ` — ${d.provider.error}` : ''}`,
    `Last heartbeat: ${d.lastHeartbeat ? `${d.lastHeartbeat.ok ? 'ok' : `FAILED${d.lastHeartbeat.code ? ` ${d.lastHeartbeat.code}` : ''}`} ${ago(d.lastHeartbeat.at)}` : 'none yet'}`,
    `Reconnect attempts: ${d.reconnect.attempts} (total ${d.reconnect.total})${d.reconnect.nextInMs != null ? `, next in ${Math.round(d.reconnect.nextInMs / 1000)}s` : ''}${d.reconnect.reason ? `, last reason: ${d.reconnect.reason}` : ''}`,
    `Last call: ${d.lastCall ? `${d.lastCall.state}${d.lastCall.outcome ? ` outcome=${d.lastCall.outcome}` : ''}${d.lastCall.failure ? ` failure=${d.lastCall.failure}` : ''}${d.lastCall.hangupCause ? ` cause=${d.lastCall.hangupCause}` : ''}${d.lastCall.secsSinceDial != null ? ` after ${d.lastCall.secsSinceDial}s` : ''}` : 'none yet'}`,
    `Native push registration: ${d.nativePush.state}${d.nativePush.error ? ` — ${d.nativePush.error}` : ''}`,
    ...incomingTraceLines(),
  ];
}
