describe('call screen adapter (Android cold start)', () => {
  it('registers the calling account BEFORE showing a call when a headless wake-up arrives first', async () => {
    jest.resetModules();
    const order: string[] = [];
    let release: (v: boolean) => void = () => undefined;
    jest.doMock('react-native-callkeep', () => ({
      __esModule: true,
      default: {
        setup: () => new Promise((r) => { release = (v) => { order.push('setup-done'); r(v); }; order.push('setup-start'); }),
        displayIncomingCall: () => { order.push('display'); },
        addEventListener: () => ({ remove() {} }), getInitialEvents: async () => [], clearInitialEvents() {},
      },
    }));
    const { setupCallScreen, createCallKeepUi } = require('../src/calling/native/platform');
    void setupCallScreen(); // installNativeCalls starts setup at process start
    createCallKeepUi().displayIncoming('0b1f6a40-5b7e-4c1e-9a53-7c9d3b2f1a11', '+1415', 'Jane');
    await Promise.resolve();
    expect(order).toEqual(['setup-start']); // not shown yet
    release(true);
    await new Promise((r) => setTimeout(r, 0));
    expect(order).toEqual(['setup-start', 'setup-done', 'display']);
  });

  it('replays an answer pressed before JS existed (queued natively) to the controller', async () => {
    jest.resetModules();
    jest.doMock('react-native-callkeep', () => ({
      __esModule: true,
      default: {
        setup: async () => true, addEventListener: () => ({ remove() {} }), clearInitialEvents() {},
        getInitialEvents: async () => [{ name: 'RNCallKeepPerformAnswerCallAction', data: { callUUID: '0B1F6A40-5B7E-4C1E-9A53-7C9D3B2F1A11' } }],
      },
    }));
    const { createCallKeepUi } = require('../src/calling/native/platform');
    const got: string[] = [];
    createCallKeepUi().onAnswer((u: string) => got.push(u));
    await new Promise((r) => setTimeout(r, 0));
    expect(got).toEqual(['0b1f6a40-5b7e-4c1e-9a53-7c9d3b2f1a11']);
  });
});
