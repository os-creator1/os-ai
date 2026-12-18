import { installBackgroundTimers } from '../src/calling/native/backgroundTimers';

function rig(foreground: boolean) {
  const started: Array<{ id: number; ms: number }> = [];
  const cancelled: number[] = [];
  const native = { startTimer: (id: number, ms: number) => { if (id !== 999_999_999) started.push({ id, ms }); }, cancelTimer: (id: number) => { cancelled.push(id); } };
  const calls: string[] = [];
  const g: any = {
    setTimeout: (f: any, ms: number) => { calls.push(`orig-set ${ms}`); return 7; },
    clearTimeout: (id: any) => { calls.push(`orig-clear ${id}`); },
    setInterval: (f: any, ms: number) => { calls.push(`orig-int ${ms}`); return 8; },
    clearInterval: (id: any) => { calls.push(`orig-clearint ${id}`); },
  };
  let fire: (id: number) => void = () => undefined;
  const state = { foreground };
  jest.isolateModules(() => {
    const m = require('../src/calling/native/backgroundTimers');
    m.installBackgroundTimers(g, native, () => state.foreground, (cb: (id: number) => void) => { fire = cb; });
  });
  return { g, started, cancelled, calls, fire: (id: number) => fire(id), state };
}

describe('background timers', () => {
  it('does nothing without the native module', () => {
    expect(installBackgroundTimers({}, null, () => false, () => undefined)).toBe(false);
  });

  it('uses the normal timers while the app is in the foreground', () => {
    const r = rig(true);
    expect(r.g.setTimeout(() => undefined, 1000)).toBe(7);
    expect(r.started).toHaveLength(0);
  });

  it('runs a timeout natively in the background, once, and can cancel it', () => {
    const r = rig(false);
    const fn = jest.fn();
    const id = r.g.setTimeout(fn, 1500, 'x');
    expect(r.started).toEqual([{ id, ms: 1500 }]);
    r.fire(id);
    expect(fn).toHaveBeenCalledWith('x');
    r.fire(id);
    expect(fn).toHaveBeenCalledTimes(1);
    const fn2 = jest.fn();
    const id2 = r.g.setTimeout(fn2, 10);
    r.g.clearTimeout(id2);
    expect(r.cancelled).toEqual([id2]);
    r.fire(id2);
    expect(fn2).not.toHaveBeenCalled();
  });

  it('repeats an interval natively until cleared', () => {
    const r = rig(false);
    const fn = jest.fn();
    const id = r.g.setInterval(fn, 500);
    r.fire(id); r.fire(id);
    expect(fn).toHaveBeenCalledTimes(2);
    expect(r.started.filter((s) => s.id === id)).toHaveLength(3);
    r.g.clearInterval(id);
    r.fire(id);
    expect(fn).toHaveBeenCalledTimes(2);
  });

  it('clears a foreground timer with the original clear function', () => {
    const r = rig(true);
    const id = r.g.setTimeout(() => undefined, 1000);
    r.g.clearTimeout(id);
    expect(r.calls).toContain('orig-clear 7');
  });
});

describe('native side of the background timers', () => {
  it('is in the Kotlin template that every build is generated from (the android/ folder is ignored and regenerated)', () => {
    const fs = require('fs'); const path = require('path');
    const src = fs.readFileSync(path.resolve('plugins', 'android-calls', 'kotlin', 'MgCallsModule.kt'), 'utf8');
    expect(src).toMatch(/fun startTimer\(id: Int, ms: Double\)/);
    expect(src).toMatch(/fun cancelTimer\(id: Int\)/);
    expect(src).toContain('"MGCallsTimer"');
    expect(src).toMatch(/fun getExitReasons\(promise: Promise\)/);
  expect(src).toMatch(/fun setSpeaker\(on: Boolean\)/);
    expect(src).toContain('Crumbs.all(rc)');
    expect(fs.existsSync(path.resolve('plugins', 'android-calls', 'kotlin', 'Crumbs.kt'))).toBe(true);
  });
});

it('the Android wake-up task is async and holds the background runtime until the call is over (Expo tears it down ~2s after a task returns)', () => {
  const fs = require('fs'); const path = require('path');
  const src = fs.readFileSync(path.resolve('src', 'calling', 'native', 'bootstrap.ts'), 'utf8');
  expect(src).toMatch(/defineTask\(WAKE_TASK, async/);
  expect(src).toMatch(/await controller\.untilIdle\(WAKE_KEEP_ALIVE_MS\)/);
  expect(src).toMatch(/controller\.handleWake\(p\)/);
});
