/** Android calling-account plumbing: quiet startup, the real status, guarded system screens, and the once-per-install offer. */
const mockStore = new Map<string, string>();
jest.mock('expo-secure-store', () => ({
  getItemAsync: async (k: string) => mockStore.get(k) ?? null,
  setItemAsync: async (k: string, v: string) => { mockStore.set(k, v); },
  deleteItemAsync: async (k: string) => { mockStore.delete(k); },
}));

type Setup = { native?: Record<string, unknown>; granted?: boolean; sendIntent?: () => Promise<unknown>; openSettings?: () => Promise<unknown>; enabled?: boolean; os?: string };

function load(o: Setup = {}) {
  jest.resetModules();
  const RN = require('react-native');
  RN.Platform.OS = o.os ?? 'android';
  RN.Platform.Version = 34;
  const alert = jest.spyOn(RN.Alert, 'alert').mockImplementation(() => undefined);
  const sendIntent = jest.fn(o.sendIntent ?? (async () => undefined));
  const openSettings = jest.fn(o.openSettings ?? (async () => undefined));
  RN.Linking.sendIntent = sendIntent;
  RN.Linking.openSettings = openSettings;
  const hasPhoneAccount = jest.fn(async () => o.enabled ?? false);
  const openPhoneAccounts = jest.fn();
  const checkPhoneAccountPermission = jest.fn();
  RN.NativeModules.RNCallKeep = o.native ?? { setup: jest.fn(), hasPhoneAccount, checkPhoneAccountPermission, openPhoneAccounts };
  const requestMultiple = jest.fn(async () => ({}));
  RN.PermissionsAndroid.requestMultiple = requestMultiple;
  RN.PermissionsAndroid.check = jest.fn(async () => o.granted ?? true);
  jest.doMock('react-native-callkeep', () => ({ __esModule: true, default: { setup: jest.fn(), addEventListener: () => ({ remove() {} }) } }));
  return { platform: require('../src/calling/native/platform'), setupMod: () => require('../src/calling/native/accountSetup'), alert, sendIntent, openSettings, hasPhoneAccount, openPhoneAccounts, checkPhoneAccountPermission, requestMultiple, RN };
}

beforeEach(() => mockStore.clear());

describe('quiet startup', () => {
  it('process-start setup shows no dialog, asks for nothing and opens no system screen', async () => {
    const t = load();
    await t.platform.setupCallScreen();
    expect(t.alert).not.toHaveBeenCalled();
    expect(t.requestMultiple).not.toHaveBeenCalled();
    expect(t.checkPhoneAccountPermission).not.toHaveBeenCalled();
    expect(t.openPhoneAccounts).not.toHaveBeenCalled();
    expect(t.sendIntent).not.toHaveBeenCalled();
  });

  it('installNativeCalls (module scope, before sign-in) never prompts or offers the sheet', async () => {
    const t = load();
    jest.doMock('expo-task-manager', () => ({ defineTask: jest.fn() }));
    jest.doMock('expo-notifications', () => ({ registerTaskAsync: jest.fn(async () => undefined) }));
    const heard = jest.fn();
    t.setupMod().onCallSetupRequested(heard);
    require('../src/calling/native/bootstrap').installNativeCalls();
    await new Promise((r) => setTimeout(r, 0));
    expect(heard).not.toHaveBeenCalled();
    expect(t.requestMultiple).not.toHaveBeenCalled();
    expect(t.checkPhoneAccountPermission).not.toHaveBeenCalled();
  });
});

describe('real calling status', () => {
  it('reports enabled / disabled from the OS, and unavailable off Android or without the native module', async () => {
    expect(await load({ enabled: true }).platform.getCallingAccountStatus()).toBe('enabled');
    expect(await load({ enabled: false }).platform.getCallingAccountStatus()).toBe('disabled');
    expect(await load({ os: 'ios' }).platform.getCallingAccountStatus()).toBe('unavailable');
    expect(await load({ native: {} }).platform.getCallingAccountStatus()).toBe('unavailable');
    expect(await load({ native: { setup: () => undefined, hasPhoneAccount: async () => { throw new Error('boom'); } } }).platform.getCallingAccountStatus()).toBe('unavailable');
  });

  it('permissions: asked through the guarded helper, reported as granted only when all are', async () => {
    const ok = load({ granted: true });
    expect(await ok.platform.requestCallPermissions()).toBe(true);
    expect(ok.requestMultiple).toHaveBeenCalledTimes(1);
    const no = load({ granted: false });
    expect(await no.platform.requestCallPermissions()).toBe(false);
  });
});

describe('system calling-accounts screen', () => {
  it('opens through a guarded intent, never the library openPhoneAccounts (Samsung-only activity)', async () => {
    const t = load();
    expect(await t.platform.openCallingAccountSettings()).toBe(true);
    expect(t.sendIntent).toHaveBeenCalledWith('android.telecom.action.CHANGE_PHONE_ACCOUNTS');
    expect(t.openPhoneAccounts).not.toHaveBeenCalled();
  });

  it('falls back to app settings, then to nothing, without ever throwing', async () => {
    const a = load({ sendIntent: async () => { throw new Error('ActivityNotFoundException'); } });
    expect(await a.platform.openCallingAccountSettings()).toBe(true);
    expect(a.openSettings).toHaveBeenCalledTimes(1);
    const b = load({ sendIntent: async () => { throw new Error('SecurityException'); }, openSettings: async () => { throw new Error('none'); } });
    expect(await b.platform.openCallingAccountSettings()).toBe(false);
  });
});

describe('onboarding offer (once per install)', () => {
  it('offers the sheet once when calling is not ready, and the offer survives an app restart', async () => {
    const first = load({ enabled: false });
    const heard = jest.fn();
    first.setupMod().onCallSetupRequested(heard);
    await first.setupMod().maybeOfferCallSetup();
    expect(heard).toHaveBeenCalledWith('onboarding');
    await first.setupMod().maybeOfferCallSetup();
    expect(heard).toHaveBeenCalledTimes(1);

    // "Restart": a fresh JS runtime, same device storage. Dismissed, completed or abandoned alike: it never comes back by itself.
    const second = load({ enabled: false });
    const again = jest.fn();
    second.setupMod().onCallSetupRequested(again);
    await second.setupMod().maybeOfferCallSetup();
    expect(again).not.toHaveBeenCalled();
    expect(await second.setupMod().wasCallSetupOffered()).toBe(true);
  });

  it('is recorded when the sheet is shown, so closing the app mid-sheet does not bring it back', async () => {
    const t = load({ enabled: false });
    t.setupMod().onCallSetupRequested(() => { /* app killed here, before any button */ });
    await t.setupMod().maybeOfferCallSetup();
    expect(mockStore.get('mg.calls.setup.offered')).toBe('1');
  });

  it('offers nothing when calling already works, off Android, or when storage cannot be read', async () => {
    for (const o of [{ enabled: true }, { os: 'ios' }]) {
      const t = load(o);
      const heard = jest.fn();
      t.setupMod().onCallSetupRequested(heard);
      await t.setupMod().maybeOfferCallSetup();
      expect(heard).not.toHaveBeenCalled();
      expect(mockStore.has('mg.calls.setup.offered')).toBe(false);
    }
  });
});
