import { nativeCalls, ORPHAN_AFTER_MS } from '../src/calling/native/registry';
import type { VoiceLeg } from '../src/calling/voiceClient';

const leg = (state: string = 'ringing') => ({ id: 'leg-1', state } as unknown as VoiceLeg);

describe('an invitation on the open line with no wake-up push', () => {
  beforeEach(() => { jest.useFakeTimers(); nativeCalls.releaseAll(); });
  afterEach(() => { nativeCalls.setOrphanHandler(null); jest.useRealTimers(); });

  it('is handed to the app to start the native call when no wake-up shows up', () => {
    const h = jest.fn(); nativeCalls.setOrphanHandler(h);
    nativeCalls.offerLeg(leg());
    jest.advanceTimersByTime(ORPHAN_AFTER_MS + 10);
    expect(h).toHaveBeenCalledTimes(1);
  });

  it('is left alone while a wake-up push is being resolved', () => {
    const h = jest.fn(); nativeCalls.setOrphanHandler(h);
    nativeCalls.markPending();
    nativeCalls.offerLeg(leg());
    jest.advanceTimersByTime(ORPHAN_AFTER_MS + 10);
    expect(h).not.toHaveBeenCalled();
  });

  it('is left alone once somebody has taken it', () => {
    const h = jest.fn(); nativeCalls.setOrphanHandler(h);
    nativeCalls.offerLeg(leg());
    expect(nativeCalls.takeOffered(null, true)).not.toBeNull();
    jest.advanceTimersByTime(ORPHAN_AFTER_MS + 10);
    expect(h).not.toHaveBeenCalled();
  });

  it('is left alone when the provider already ended it', () => {
    const h = jest.fn(); nativeCalls.setOrphanHandler(h);
    const l = leg(); nativeCalls.offerLeg(l);
    (l as unknown as { state: string }).state = 'ended';
    jest.advanceTimersByTime(ORPHAN_AFTER_MS + 10);
    expect(h).not.toHaveBeenCalled();
  });
});
