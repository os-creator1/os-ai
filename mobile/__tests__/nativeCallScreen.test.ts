describe('call screen adapter (Android cold start)', () => {
  it('registers the calling account BEFORE showing a call when a headless wake-up arrives first', async () => {
    jest.resetModules();
    const order: string[] = [];
    const RN = require('react-native');
    RN.Platform.OS = 'android';
    RN.NativeModules.RNCallKeep = { setup: () => { order.push('setup'); }, checkPhoneAccountPermission: jest.fn(), openPhoneAccounts: jest.fn() };
    jest.doMock('react-native-callkeep', () => ({
      __esModule: true,
      default: {
        setup: jest.fn(), // the library's own setup() (it pops an alert and opens a Samsung-only screen) must never be used on Android
        displayIncomingCall: () => { order.push('display'); },
        addEventListener: () => ({ remove() {} }), getInitialEvents: async () => [], clearInitialEvents() {},
      },
    }));
    const { setupCallScreen, createCallKeepUi } = require('../src/calling/native/platform');
    void setupCallScreen(); // installNativeCalls starts setup at process start
    createCallKeepUi().displayIncoming('0b1f6a40-5b7e-4c1e-9a53-7c9d3b2f1a11', '+1415', 'Jane');
    await new Promise((r) => setTimeout(r, 0));
    expect(order).toEqual(['setup', 'display']);
    expect(require('react-native-callkeep').default.setup).not.toHaveBeenCalled();
    expect(RN.NativeModules.RNCallKeep.checkPhoneAccountPermission).not.toHaveBeenCalled();
    expect(RN.NativeModules.RNCallKeep.openPhoneAccounts).not.toHaveBeenCalled();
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
