/**
 * Per-call diagnostics for the calling stack (test builds). Every incoming call gets its OWN trace id, every SDK client its own client
 * id, and every step is stored under the call it belongs to, so two overlapping attempts (a late event of the last call, a second push,
 * the in-app line) can never be read as one story. Steps that belong to no call (app state, line reconnects, a client closing) go to a
 * separate "line events" list tagged with the client id. The last 5 call traces persist across app restarts.
 *
 * Only step names, short provider reason codes, ids local to this app and elapsed milliseconds are stored: never a phone number, name,
 * token, SIP credential, session id or provider call id.
 */
export type TraceEvent = { ms: number; client?: string; step: string };
export type CallTraceRec = { id: string; startedAt: number; events: TraceEvent[] };
type Ambient = { at: number; client?: string; step: string };

const MAX_TRACES = 5;
const MAX_EVENTS = 90;
const MAX_AMBIENT = 60;
const STORE_KEY = 'mg.calltrace.v1';

let traces: CallTraceRec[] = [];
let ambient: Ambient[] = [];
let seq = 0;
let clientSeq = 0;
const salt = Math.random().toString(36).slice(2, 5);

export const newCallTraceId = (): string => `C${salt}${++seq}`;
export const newClientId = (): string => `K${salt}${++clientSeq}`;

const clean = (s: string) => s.replace(/\d{5,}/g, '#').replace(/[A-Za-z0-9_-]{28,}/g, '…').replace(/\s+/g, ' ').trim().slice(0, 110);

let sink: ((line: string) => void) | null = null;
/** Mirrors every step to a store that outlives any one JavaScript runtime (native storage on Android). Diagnostics only: never throws. */
export function setTraceSink(f: ((line: string) => void) | null): void { sink = f; }
const mirror = (line: string) => { try { sink?.(line); } catch { /* diagnostics only */ } };

export function beginCallTrace(id: string, now = Date.now()): void {
  if (traces.some((t) => t.id === id)) return;
  traces.push({ id, startedAt: now, events: [] });
  if (traces.length > MAX_TRACES) traces = traces.slice(-MAX_TRACES);
  persist();
}

export function callStep(id: string, step: string, client?: string, now = Date.now()): void {
  let t = traces.find((x) => x.id === id);
  if (!t) { beginCallTrace(id, now); t = traces.find((x) => x.id === id); if (!t) return; }
  if (t.events.length < MAX_EVENTS) t.events.push({ ms: now - t.startedAt, ...(client ? { client } : {}), step: clean(step) });
  mirror(`${id} ${client ?? ''} ${clean(step)}`);
  persist();
}

/** A step that belongs to no particular call: app state, line (re)connects, a client being created or closed. */
export function ambientStep(step: string, client?: string, now = Date.now()): void {
  ambient.push({ at: now, ...(client ? { client } : {}), step: clean(step) });
  if (ambient.length > MAX_AMBIENT) ambient = ambient.slice(-MAX_AMBIENT);
  mirror(`${client ?? '-'} ${clean(step)}`);
  persist();
}

export const getCallTraces = (): CallTraceRec[] => traces;
export function resetCallTraces(): void { traces = []; ambient = []; seq = 0; clientSeq = 0; }

const ago = (ms: number) => (ms < 90_000 ? `${Math.round(ms / 1000)}s` : `${Math.round(ms / 60_000)}m`);

/** Lines for the diagnostics screen: the last 5 calls (newest first), then recent line events. */
export function callTraceLines(now = Date.now()): string[] {
  if (traces.length === 0 && ambient.length === 0) return ['Incoming call traces: none yet'];
  const out: string[] = [];
  for (const t of [...traces].reverse()) {
    out.push(`Call ${t.id} (${ago(now - t.startedAt)} ago):`);
    for (const e of t.events) out.push(`  +${e.ms}ms${e.client ? ` [${e.client}]` : ''} ${e.step}`);
  }
  if (ambient.length) {
    out.push('Line events (no call):');
    for (const a of ambient.slice(-25)) out.push(`  -${ago(now - a.at)}${a.client ? ` [${a.client}]` : ''} ${a.step}`);
  }
  return out;
}

// ---- persistence (best effort: diagnostics must never affect a call, and the storage module may be absent in tests / web) ----
type Store = { getItem(k: string): Promise<string | null>; setItem(k: string, v: string): Promise<void> };
let store: Store | null | undefined;
const storage = (): Store | null => {
  if (store !== undefined) return store;
  try {
    // eslint-disable-next-line @typescript-eslint/no-require-imports
    const m = require('@react-native-async-storage/async-storage');
    store = (m?.default ?? m) as Store;
  } catch { store = null; }
  return store;
};
export function setTraceStoreForTests(s: Store | null | undefined): void { store = s; }

let writing = false;
let dirty = false;
function persist(): void {
  dirty = true;
  if (writing) return;
  const s = storage();
  if (!s) return;
  writing = true;
  void Promise.resolve().then(async () => {
    try {
      while (dirty) { dirty = false; await s.setItem(STORE_KEY, JSON.stringify({ traces, ambient: ambient.slice(-30) })); }
    } catch { /* diagnostics never break anything */ }
    writing = false;
  });
}

/** Called once at start-up: brings back the traces of earlier runs (this run's own calls stay in front). */
export async function loadPersistedTraces(): Promise<void> {
  try {
    const raw = await storage()?.getItem(STORE_KEY);
    if (!raw) return;
    const p = JSON.parse(raw) as { traces?: CallTraceRec[]; ambient?: Ambient[] };
    const old = (p.traces ?? []).filter((t) => t && typeof t.id === 'string' && Array.isArray(t.events) && !traces.some((x) => x.id === t.id));
    traces = [...old, ...traces].slice(-MAX_TRACES);
    ambient = [...(p.ambient ?? []), ...ambient].slice(-MAX_AMBIENT);
  } catch { /* corrupt or unavailable: start clean */ }
}
