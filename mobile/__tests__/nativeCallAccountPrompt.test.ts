/** Regression: tapping "Allow" on the calling-account dialog crashed the Android app (Samsung) before sign-in. */
type Setup = { native?: Record<string, unknown>; granted?: boolean; sendIntent?: () => Promise<unknown>; openSettings?: () => Promise<unknown>; needs?: boolean };

function load(o: Setup = {}) {
  jest.resetModules();
  const RN = require('react-native');
  RN.Platform.OS = 'android';
  RN.Platform.Version = 34;
  const alert = jest.spyOn(RN.Alert, 'alert').mockImplementation(() => undefined);
  const sendIntent = jest.fn(o.sendIntent ?? (async () => undefined));
  const openSettings = jest.fn(o.openSettings ?? (async () => undefined));
  RN.Linking.sendIntent = sendIntent;
  RN.Linking.openSettings = openSettings;
  const checkAccount = jest.fn(async () => o.needs ?? true);
  const openPhoneAccounts = jest.fn();
  RN.NativeModules.RNCallKeep = o.native ?? { setup: jest.fn(), checkPhoneAccountPermission: checkAccount, openPhoneAccounts };
  const requestMultiple = jest.fn(async () => ({}));
  RN.PermissionsAndroid.requestMultiple = requestMultiple;
  RN.PermissionsAndroid.check = jest.fn(async () => o.granted ?? true);
  jest.doMock('react-native-callkeep', () => ({ __esModule: true, default: { setup: jest.fn(), addEventListener: () => ({ remove() {} }) } }));
  const platform = require('../src/calling/native/platform');
  const pressed = async (label: string) => {
    await new Promise((r) => setTimeout(r, 0));
    const buttons = alert.mock.calls[0]?.[2] as Array<{ text: string; onPress?: () => void }> | undefined;
    buttons?.find((b) => b.text === label)?.onPress?.();
    await new Promise((r) => setTimeout(r, 0));
  };
  return { platform, alert, sendIntent, openSettings, checkAccount, openPhoneAccounts, requestMultiple, pressed, RN };
}

describe('calling account prompt (Android)', () => {
  it('process-start setup shows no dialog, asks for nothing and opens no system screen', async () => {
    const t = load();
    await t.platform.setupCallScreen();
    expect(t.alert).not.toHaveBeenCalled();
    expect(t.requestMultiple).not.toHaveBeenCalled();
    expect(t.checkAccount).not.toHaveBeenCalled();
    expect(t.openPhoneAccounts).not.toHaveBeenCalled();
    expect(t.sendIntent).not.toHaveBeenCalled();
  });

  it('Allow opens the calling-accounts screen through a guarded intent, never the library openPhoneAccounts', async () => {
    const t = load();
    const done = t.platform.promptForCallingAccount();
    await t.pressed('Allow');
    await done;
    expect(t.alert).toHaveBeenCalledTimes(1);
    expect(t.sendIntent).toHaveBeenCalledWith('android.telecom.action.CHANGE_PHONE_ACCOUNTS');
    expect(t.openPhoneAccounts).not.toHaveBeenCalled();
  });

  it('Allow does not crash when the system screen is missing: falls back to app settings, then to nothing', async () => {
    const a = load({ sendIntent: async () => { throw new Error('ActivityNotFoundException'); } });
    const p1 = a.platform.promptForCallingAccount();
    await a.pressed('Allow');
    await expect(p1).resolves.toBeUndefined();
    expect(a.openSettings).toHaveBeenCalledTimes(1);

    const b = load({ sendIntent: async () => { throw new Error('SecurityException'); }, openSettings: async () => { throw new Error('none'); } });
    const p2 = b.platform.promptForCallingAccount();
    await b.pressed('Allow');
    await expect(p2).resolves.toBeUndefined();
  });

  it('"Not now" opens nothing and does not ask again in the same run', async () => {
    const t = load();
    const p = t.platform.promptForCallingAccount();
    await t.pressed('Not now');
    await p;
    expect(t.sendIntent).not.toHaveBeenCalled();
    const again = t.platform.promptForCallingAccount();
    await new Promise((r) => setTimeout(r, 0));
    await again;
    expect(t.alert).toHaveBeenCalledTimes(1);
  });

  it('shows nothing when the account is already enabled', async () => {
    const t = load({ needs: false });
    await t.platform.promptForCallingAccount();
    expect(t.alert).not.toHaveBeenCalled();
  });

  it('never calls the library check when a phone permission was refused (its own request path is unguarded)', async () => {
    const t = load({ granted: false });
    await t.platform.promptForCallingAccount();
    expect(t.checkAccount).not.toHaveBeenCalled();
    expect(t.alert).not.toHaveBeenCalled();
  });

  it('an unlinked or throwing native module never throws', async () => {
    const a = load({ native: {} });
    await expect(a.platform.promptForCallingAccount()).resolves.toBeUndefined();
    const b = load({ native: { setup: () => { throw new Error('boom'); }, checkPhoneAccountPermission: async () => { throw new Error('boom'); } } });
    await expect(b.platform.promptForCallingAccount()).resolves.toBeUndefined();
  });
});

describe('startup order', () => {
  it('installNativeCalls (module scope, before sign-in) sets up quietly and never prompts', async () => {
    const t = load();
    jest.doMock('expo-task-manager', () => ({ defineTask: jest.fn() }));
    jest.doMock('expo-notifications', () => ({ registerTaskAsync: jest.fn(async () => undefined) }));
    require('../src/calling/native/bootstrap').installNativeCalls();
    await new Promise((r) => setTimeout(r, 0));
    expect(t.alert).not.toHaveBeenCalled();
    expect(t.checkAccount).not.toHaveBeenCalled();
    expect(t.requestMultiple).not.toHaveBeenCalled();
  });

  it('enableNativeCalls (after sign-in) asks for the account without waiting on the dialog', async () => {
    const t = load();
    jest.doMock('../src/auth/storage', () => ({ saveNativeContext: async () => undefined, clearNativeContext: async () => undefined }));
    jest.spyOn(t.RN.PermissionsAndroid, 'request').mockResolvedValue('granted');
    jest.doMock('expo-notifications', () => ({ getDevicePushTokenAsync: async () => ({ data: 'fcm-token-1234567890' }) }));
    const { enableNativeCalls } = require('../src/calling/native/register');
    const api = { registerCalls: jest.fn(async () => undefined) };
    await enableNativeCalls(api, { workspaceUid: 'w', businessUid: 'b' }, 'Biz'); // resolves although the dialog is still open
    await new Promise((r) => setTimeout(r, 0));
    expect(t.alert).toHaveBeenCalledTimes(1);
    expect(api.registerCalls).toHaveBeenCalled();
  });
});
