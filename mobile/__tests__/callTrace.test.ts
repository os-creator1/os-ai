import { beginCallTrace, callStep, ambientStep, callTraceLines, getCallTraces, loadPersistedTraces, newCallTraceId, resetCallTraces, setTraceStoreForTests } from '../src/calling/callTrace';

const flush = async () => { for (let i = 0; i < 10; i++) await Promise.resolve(); };
function memStore() { const m: Record<string, string> = {}; return { m, getItem: async (k: string) => m[k] ?? null, setItem: async (k: string, v: string) => { m[k] = v; } }; }

beforeEach(() => { resetCallTraces(); setTraceStoreForTests(null); });

describe('per-call diagnostics', () => {
  it('keeps each call\'s steps separate: a late event of an earlier call never lands in the new call', () => {
    const a = newCallTraceId(); const b = newCallTraceId();
    callStep(a, 'native push received', 'K1', 1000);
    callStep(b, 'native push received', 'K2', 2000);
    callStep(a, 'SDK answer failed: late', 'K1', 2016);
    const [ta, tb] = getCallTraces();
    expect(ta.events.map((e) => e.step)).toEqual(['native push received', 'SDK answer failed: late']);
    expect(tb.events.map((e) => e.step)).toEqual(['native push received']);
    expect(ta.events[0].client).toBe('K1'); expect(tb.events[0].client).toBe('K2');
  });

  it('keeps only the last 5 calls and sanitizes numbers and long tokens', () => {
    for (let i = 0; i < 7; i++) callStep(newCallTraceId(), `call ${i} from +14155552671 token ${'a'.repeat(40)}`);
    expect(getCallTraces()).toHaveLength(5);
    const text = callTraceLines().join('\n');
    expect(text).not.toMatch(/14155552671/); expect(text).not.toMatch(/a{28}/);
  });

  it('persists the last traces and restores them after a restart', async () => {
    const st = memStore(); setTraceStoreForTests(st);
    const id = newCallTraceId();
    beginCallTrace(id, 5); callStep(id, 'native push received', 'K1', 5); ambientStep('app state -> background', 'K1', 6);
    await flush();
    expect(st.m['mg.calltrace.v1']).toContain('native push received');
    resetCallTraces(); setTraceStoreForTests(st);
    expect(getCallTraces()).toHaveLength(0);
    await loadPersistedTraces();
    expect(getCallTraces()[0].events[0].step).toBe('native push received');
  });
});

describe('mirror sink', () => {
  it('copies every call step and line event to the sink, and a failing sink never breaks tracing', () => {
    const { setTraceSink, callStep, ambientStep, resetCallTraces } = require('../src/calling/callTrace');
    resetCallTraces();
    const got: string[] = [];
    setTraceSink((l: string) => got.push(l));
    callStep('Ca1', 'native push received');
    ambientStep('JS runtime started', 'Kx1');
    expect(got).toEqual(['Ca1  native push received', 'Kx1 JS runtime started']);
    setTraceSink(() => { throw new Error('boom'); });
    expect(() => callStep('Ca1', 'next step')).not.toThrow();
    setTraceSink(null);
  });
});
