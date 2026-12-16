import { AppState, DeviceEventEmitter, NativeModules, Platform } from 'react-native';

/**
 * React Native stops JavaScript timers while no activity is resumed (a call answered from the call screen or lock screen, or a runtime
 * started by a push). The Telnyx SDK finishes ICE gathering and its own deadlines with setTimeout, so in that state an answer waits
 * forever. While the app is not in the foreground, timers are therefore run by a native handler that wakes JavaScript with an event.
 * In the foreground the original timers are used unchanged.
 */
type Native = { startTimer(id: number, ms: number): void; cancelTimer(id: number): void };
type Fn = (...a: unknown[]) => void;

const FIRST_ID = 1_000_000_000;
let installed = false;

export function installBackgroundTimers(g: any = globalThis, nativeArg?: Native | null, foreground: () => boolean = () => AppState.currentState === 'active', onFire: (cb: (id: number) => void) => void = (cb) => { DeviceEventEmitter.addListener('MGCallsTimer', cb); }, note: (s: string) => void = () => undefined): boolean {
  const native: Native | null = nativeArg === undefined ? ((NativeModules as any).MGCalls ?? null) : nativeArg;
  if (installed || !native || typeof native.startTimer !== 'function') return false;
  installed = true;
  const orig = { setTimeout: g.setTimeout, clearTimeout: g.clearTimeout, setInterval: g.setInterval, clearInterval: g.clearInterval };
  const live = new Map<number, { fn: Fn; every: number | null }>();
  let next = FIRST_ID;
  const SELF_TEST = FIRST_ID - 1;
  let traced = 0;
  const startedAt = new Map<number, number>();
  onFire((id: number) => {
    if (id === SELF_TEST) { note('native timers: self-test fired'); return; }
    const t = live.get(id);
    if (!t) return;
    if (traced <= 30) note(`native timer fired (${Date.now() - (startedAt.get(id) ?? Date.now())}ms after start)`);
    startedAt.delete(id);
    if (t.every === null) live.delete(id); else native.startTimer(id, t.every);
    try { t.fn(); } catch (e) { setImmediate(() => { throw e; }); }
  });
  const start = (fn: Fn, ms: number | undefined, every: boolean, args: unknown[]) => {
    const id = next++;
    const wait = Math.max(0, Number(ms) || 0);
    live.set(id, { fn: () => fn(...args), every: every ? Math.max(1, wait) : null });
    native.startTimer(id, wait);
    if (++traced <= 30) { startedAt.set(id, Date.now()); note(`native timer started (${wait}ms, ${every ? 'repeating' : 'once'})`); }
    return id;
  };
  const cancel = (id: unknown, origFn: (i: any) => void) => {
    if (typeof id === 'number' && live.has(id)) { live.delete(id); native.cancelTimer(id); return; }
    origFn.call(g, id);
  };
  g.setTimeout = (fn: Fn, ms?: number, ...args: unknown[]) => (foreground() ? orig.setTimeout.call(g, fn, ms, ...args) : start(fn, ms, false, args));
  g.setInterval = (fn: Fn, ms?: number, ...args: unknown[]) => (foreground() ? orig.setInterval.call(g, fn, ms, ...args) : start(fn, ms, true, args));
  g.clearTimeout = (id: unknown) => cancel(id, orig.clearTimeout);
  g.clearInterval = (id: unknown) => cancel(id, orig.clearInterval);
  note('native timers: installed');
  try { native.startTimer(SELF_TEST, 1500); } catch { note('native timers: self-test could not start'); }
  return true;
}

export const backgroundTimersSupported = () => Platform.OS === 'android' && !!(NativeModules as any).MGCalls?.startTimer;
