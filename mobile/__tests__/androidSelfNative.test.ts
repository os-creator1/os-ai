/** Android self-managed calling, JavaScript side: who owns the call, the native bridge, readiness, and the once-only permission prompts. */
const mockStore = new Map<string, string>();
jest.mock('expo-secure-store', () => ({
  getItemAsync: async (k: string) => mockStore.get(k) ?? null,
  setItemAsync: async (k: string, v: string) => { mockStore.set(k, v); },
  deleteItemAsync: async (k: string) => { mockStore.delete(k); },
}));

type Status = { mode?: string; notifications: boolean; microphone: boolean; fullScreen: boolean; account: boolean };
const ALL_OK: Status = { notifications: true, microphone: true, fullScreen: true, account: true };

function load(o: { mode?: 'self' | 'managed' | 'none'; status?: Partial<Status>; statusThrows?: boolean; events?: any[]; setup?: any } = {}) {
  jest.resetModules();
  const RN = require('react-native');
  RN.Platform.OS = 'android';
  Object.defineProperty(RN.Platform, 'Version', { value: 34, configurable: true });
  const status: Status = { ...ALL_OK, ...o.status };
  const M = {
    mode: o.mode === 'managed' ? 'managed' : 'self',
    setContext: jest.fn(async () => o.setup ?? ({ ok: true, verified: 'own-list' })), clearContext: jest.fn(), showIncoming: jest.fn(), setActive: jest.fn(), endCall: jest.fn(),
    drainEvents: jest.fn(async () => o.events ?? []),
    jsReady: jest.fn(),
    getStatus: jest.fn(async () => { if (o.statusThrows) throw new Error('boom'); return status; }),
    openNotificationSettings: jest.fn(), openFullScreenSettings: jest.fn(),
  };
  RN.NativeModules.MGCalls = o.mode === 'none' ? undefined : M;
  const requestMultiple = jest.fn(async () => ({}));
  RN.PermissionsAndroid.requestMultiple = requestMultiple;
  RN.PermissionsAndroid.request = jest.fn(async () => 'granted');
  RN.PermissionsAndroid.check = jest.fn(async () => true);
  const sendIntent = jest.fn(); const openSettings = jest.fn(async () => undefined);
  RN.Linking.sendIntent = sendIntent; RN.Linking.openSettings = openSettings;
  const K = { setup: jest.fn(), addEventListener: jest.fn(() => ({ remove() {} })), displayIncomingCall: jest.fn(), getInitialEvents: jest.fn(async () => []), clearInitialEvents: jest.fn() };
  jest.doMock('react-native-callkeep', () => ({ __esModule: true, default: K }));
  return { M, K, RN, status, requestMultiple, sendIntent, openSettings, platform: () => require('../src/calling/native/platform'), self: () => require('../src/calling/native/androidSelf'), setup: () => require('../src/calling/native/accountSetup') };
}

beforeEach(() => mockStore.clear());

describe('mode', () => {
  it('is self-managed only when the native engine says so; everything else keeps the callkeep implementation', () => {
    expect(load({ mode: 'self' }).self().selfManagedCalls()).toBe(true);
    expect(load({ mode: 'managed' }).self().selfManagedCalls()).toBe(false);
    expect(load({ mode: 'none' }).self().selfManagedCalls()).toBe(false);
    const ios = load(); ios.RN.Platform.OS = 'ios';
    expect(ios.self().selfManagedCalls()).toBe(false);
  });

  it('never registers both: in self mode the callkeep library is not set up and its UI is not built', async () => {
    const t = load({ mode: 'self' });
    await t.platform().setupCallScreen();
    t.platform().createCallKeepUi().onAnswer(() => undefined);
    expect(t.K.setup).not.toHaveBeenCalled();
    expect(t.K.addEventListener).not.toHaveBeenCalled();
  });

  it('in managed mode the callkeep path is unchanged', async () => {
    const t = load({ mode: 'managed' });
    t.platform().createCallKeepUi().onAnswer(() => undefined);
    expect(t.K.addEventListener).toHaveBeenCalled();
  });
});

describe('native bridge adapter', () => {
  it('maps the controller calls onto the native engine', () => {
    const t = load();
    const ui = t.platform().createCallKeepUi();
    ui.displayIncoming('u1', '+14155550100', '+14155550100');
    expect(t.M.showIncoming).toHaveBeenLastCalledWith('u1', '+14155550100', null, null);
    ui.displayIncoming('u1', '+14155550100', 'Jane');
    expect(t.M.showIncoming).toHaveBeenLastCalledWith('u1', '+14155550100', 'Jane', null);
    ui.updateDisplay('u1', '+14155550100', 'Jane · Acme', { name: 'Jane', business: 'Acme' });
    expect(t.M.showIncoming).toHaveBeenLastCalledWith('u1', '+14155550100', 'Jane', 'Acme');
    ui.setCallConnected('u1');
    expect(t.M.setActive).toHaveBeenCalledWith('u1');
    ui.end('u1', 'remote_ended');
    expect(t.M.endCall).toHaveBeenCalledWith('u1', 'remote_ended');
  });

  it('delivers answer / end / mute from native, and acts once on a press seen both live and in the pre-JavaScript queue', async () => {
    const queued = [{ type: 'answer', callId: 'A-1' }, { type: 'end', callId: 'B-2' }];
    const t = load({ events: queued });
    const { DeviceEventEmitter } = t.RN;
    const ui = t.platform().createCallKeepUi();
    const answered: string[] = []; const ended: string[] = []; const muted: Array<[string, boolean]> = [];
    ui.onAnswer((u: string) => answered.push(u));
    ui.onEnd((u: string) => ended.push(u));
    ui.onMute((u: string, m: boolean) => muted.push([u, m]));
    await new Promise((r) => setTimeout(r, 0));
    expect(answered).toEqual(['a-1']);
    expect(ended).toEqual(['b-2']);
    expect(t.M.drainEvents).toHaveBeenCalledTimes(1);
    expect(t.M.jsReady).toHaveBeenCalledTimes(1); // native is told JavaScript is listening, so it stops queueing

    DeviceEventEmitter.emit('MGCallsEvent', { type: 'answer', callId: 'A-1' }); // duplicate of a queued press
    DeviceEventEmitter.emit('MGCallsEvent', { type: 'answer', callId: 'C-3' });
    DeviceEventEmitter.emit('MGCallsEvent', { type: 'mute', callId: 'C-3', muted: true });
    DeviceEventEmitter.emit('MGCallsEvent', { type: 'mute', callId: 'C-3', muted: false });
    expect(answered).toEqual(['a-1', 'c-3']);
    expect(muted).toEqual([['c-3', true], ['c-3', false]]);
  });

  it('a throwing native module never throws into the call logic', () => {
    const t = load();
    t.M.showIncoming.mockImplementation(() => { throw new Error('boom'); });
    t.M.endCall.mockImplementation(() => { throw new Error('boom'); });
    const ui = t.platform().createCallKeepUi();
    expect(() => { ui.displayIncoming('u', '+1', 'x'); ui.end('u', 'failed'); }).not.toThrow();
  });
});

describe('readiness', () => {
  const ready = async (s: Partial<Status>, mode: 'self' | 'managed' | 'none' = 'self') => load({ mode, status: s }).self().getSelfReadiness();

  it('ready only when notifications, microphone, the account and full-screen access are all in place', async () => {
    expect(await ready({})).toEqual({ mode: 'self', status: 'ready', missing: [], fullScreen: true });
  });
  it('full-screen display is a separate optional enhancement: without it calls are still On (banner)', async () => {
    expect(await ready({ fullScreen: false })).toEqual({ mode: 'self', status: 'ready', missing: [], fullScreen: false });
    expect(await ready({})).toMatchObject({ status: 'ready', fullScreen: true });
  });
  it('off when a call could not ring at all, listing what is missing in order', async () => {
    expect(await ready({ notifications: false })).toMatchObject({ status: 'off', missing: ['notifications'] });
    expect(await ready({ microphone: false, fullScreen: false })).toMatchObject({ status: 'off', missing: ['microphone'] });
    expect(await ready({ account: false })).toMatchObject({ status: 'off', missing: ['account'] });
  });
  it('unavailable without the engine, off self mode, or when the OS read fails', async () => {
    expect((await ready({}, 'none')).status).toBe('unavailable');
    expect((await ready({}, 'managed')).status).toBe('unavailable');
    expect((await load({ statusThrows: true }).self().getSelfReadiness()).status).toBe('unavailable');
  });
});

describe('permission prompts (standard Android prompts, once, no settings redirects)', () => {
  it('asks once per install, never opens a settings screen, and never again after a restart', async () => {
    const first = load({ status: { notifications: false, microphone: false } });
    await first.setup().maybeOfferCallSetup();
    expect(first.requestMultiple).toHaveBeenCalledTimes(1);
    const asked = (first.requestMultiple.mock.calls[0] as unknown[][])[0] as string[];
    expect(asked).toEqual(expect.arrayContaining(['android.permission.RECORD_AUDIO', 'android.permission.POST_NOTIFICATIONS']));
    expect(asked.some((p) => /PHONE|CALL_PHONE/.test(p))).toBe(false); // no phone-state permissions: self-managed does not need them
    expect(first.M.openNotificationSettings).not.toHaveBeenCalled();
    expect(first.M.openFullScreenSettings).not.toHaveBeenCalled();
    expect(first.openSettings).not.toHaveBeenCalled();
    expect(first.sendIntent).not.toHaveBeenCalled();

    const restarted = load({ status: { notifications: false, microphone: false } }); // refused earlier, same install
    await restarted.setup().maybeOfferCallSetup();
    expect(restarted.requestMultiple).not.toHaveBeenCalled();
  });

  it('first sign-in with no full-screen access: asks the two standard prompts, registers, and never goes near settings', async () => {
    const t = load({ status: { notifications: false, microphone: false, fullScreen: false } });
    const api = { registerCalls: jest.fn(async () => ({})) };
    jest.doMock('expo-notifications', () => ({ getDevicePushTokenAsync: async () => ({ data: 'fcm-token-1234567890' }) }));
    jest.doMock('../src/auth/storage', () => ({ saveNativeContext: async () => undefined, clearNativeContext: async () => undefined }));
    const { enableNativeCalls } = require('../src/calling/native/register');
    await enableNativeCalls(api, { workspaceUid: 'w', businessUid: 'b' }, 'Acme');
    await new Promise((r) => setTimeout(r, 20));
    expect(t.M.setContext).toHaveBeenCalledTimes(1); // registration is automatic
    expect(t.requestMultiple).toHaveBeenCalledTimes(1); // one standard prompt flow for microphone + notifications
    expect(t.openSettings).not.toHaveBeenCalled();
    expect(t.M.openNotificationSettings).not.toHaveBeenCalled();
    expect(t.M.openFullScreenSettings).not.toHaveBeenCalled();
    // Once permissions are in place the full-screen state alone does not make calling "off" or trigger any prompt.
    t.status.notifications = true; t.status.microphone = true;
    expect((await t.setup().refreshCallReadiness())).toMatchObject({ status: 'ready', fullScreen: false });
    await t.setup().maybeOfferCallSetup();
    expect(t.requestMultiple).toHaveBeenCalledTimes(1);
  });

  it('asks nothing when calling is already ready', async () => {
    const t = load();
    await t.setup().maybeOfferCallSetup();
    expect(t.requestMultiple).not.toHaveBeenCalled();
  });

  it('a refused prompt leaves the app usable (no throw)', async () => {
    const t = load({ status: { microphone: false } });
    t.requestMultiple.mockRejectedValue(new Error('denied'));
    await expect(t.setup().maybeOfferCallSetup()).resolves.toBeUndefined();
  });
});

describe('enable / disable (sign-in / sign-out)', () => {
  it('sign-in tells native the Business, and does not run the per-start microphone prompt', async () => {
    const t = load({ status: { microphone: false } });
    const api = { registerCalls: jest.fn(async () => ({})) };
    jest.doMock('expo-notifications', () => ({ getDevicePushTokenAsync: async () => ({ data: 'fcm-token-1234567890' }) }));
    jest.doMock('../src/auth/storage', () => ({ saveNativeContext: async () => undefined, clearNativeContext: async () => undefined }));
    const { enableNativeCalls } = require('../src/calling/native/register');
    await enableNativeCalls(api, { workspaceUid: 'w', businessUid: 'b' }, 'Acme Plumbing');
    expect(t.M.setContext).toHaveBeenCalledWith('Acme Plumbing');
    expect(t.RN.PermissionsAndroid.request).not.toHaveBeenCalled();
    expect(api.registerCalls).toHaveBeenCalled();
  });

  it('sign-out clears the native side so nothing can ring or stay ongoing', async () => {
    const t = load();
    jest.doMock('../src/auth/storage', () => ({ saveNativeContext: async () => undefined, clearNativeContext: async () => undefined }));
    const { disableNativeCalls } = require('../src/calling/native/register');
    await disableNativeCalls();
    expect(t.M.clearContext).toHaveBeenCalledTimes(1);
  });
});

describe('calling account registration (failure, retry, upgrade)', () => {
  it('reports a failed registration with its sanitized reason instead of swallowing it, and never throws', async () => {
    const t = load({ setup: { ok: false, error: 'register SecurityException: needs MANAGE_OWN_CALLS' } });
    const r = await t.self().selfSetContext('Acme');
    expect(r).toEqual({ ok: false, error: 'register SecurityException: needs MANAGE_OWN_CALLS' });
    t.M.setContext.mockRejectedValueOnce(new Error('bridge down 123456789'));
    const r2 = await t.self().selfSetContext('Acme');
    expect(r2.ok).toBe(false);
    expect(r2.error).toContain('bridge down #'); // long digit runs are stripped
    const t2 = load({ mode: 'none' });
    expect((await t2.self().selfSetContext('Acme')).ok).toBe(false); // no native module in this build
  });

  it('a retry after a failure registers again and the status then reflects the real result (never assumed)', async () => {
    const t = load({ status: { account: false }, setup: { ok: false, error: 'register IllegalArgumentException: x' } });
    expect(await t.self().getSelfReadiness()).toMatchObject({ status: 'off', missing: ['account'] });
    expect((await t.self().retryAccountSetup('Acme')).ok).toBe(false);
    expect(await t.self().getSelfReadiness()).toMatchObject({ status: 'off', missing: ['account'] }); // still honest: not On
    t.M.setContext.mockResolvedValueOnce({ ok: true, verified: 'own-list' });
    expect((await t.self().retryAccountSetup('Acme')).ok).toBe(true);
    t.status.account = true; // the OS now reports it
    expect(await t.self().getSelfReadiness()).toMatchObject({ status: 'ready', missing: [] });
    expect(t.M.setContext).toHaveBeenCalledTimes(2);
  });

  it('upgrade from the managed build: leftover managed-mode flags do not hide a missing account or trigger the sheet', async () => {
    mockStore.set('mg.calls.setup.offered', '1'); // written by the managed build
    const t = load({ status: { account: false } });
    const r = await t.setup().refreshCallReadiness();
    expect(r).toMatchObject({ mode: 'self', status: 'off', missing: ['account'] });
    expect(t.K.setup).not.toHaveBeenCalled(); // callkeep never touched in self mode
    await t.setup().maybeOfferCallSetup();
    const sheet = jest.fn(); t.setup().onCallSetupRequested(sheet);
    expect(sheet).not.toHaveBeenCalled();
    await t.self().selfSetContext('Acme');
    t.status.account = true;
    expect((await t.setup().refreshCallReadiness()).status).toBe('ready');
  });

  it('sign-in waits for the registration to finish before anything reads the calling status', async () => {
    const order: string[] = [];
    const t = load();
    t.M.setContext.mockImplementation(async () => { await new Promise((r) => setTimeout(r, 5)); order.push('registered'); return { ok: true }; });
    t.M.getStatus.mockImplementation(async () => { order.push('status'); return { ...ALL_OK }; });
    const api = { registerCalls: jest.fn(async () => ({})) };
    jest.doMock('expo-notifications', () => ({ getDevicePushTokenAsync: async () => ({ data: 'fcm-token-1234567890' }) }));
    jest.doMock('../src/auth/storage', () => ({ saveNativeContext: async () => undefined, clearNativeContext: async () => undefined }));
    const { enableNativeCalls } = require('../src/calling/native/register');
    await enableNativeCalls(api, { workspaceUid: 'w', businessUid: 'b' }, 'Acme');
    await new Promise((r) => setTimeout(r, 20));
    expect(order.indexOf('registered')).toBeLessThan(order.indexOf('status') === -1 ? 99 : order.indexOf('status'));
  });

  it('diagnostics list mode, Android version, permissions and the last error, and nothing sensitive', async () => {
    const t = load({ status: { account: false, accountError: 'register SecurityException: nope', accountVerified: 'none', sdk: 34, device: 'samsung SM-X', permManageOwnCalls: true, permReadPhoneState: false } as any, setup: { ok: false, error: 'register SecurityException: nope' } });
    await t.self().selfSetContext('Acme Plumbing');
    const lines: string[] = await t.self().getSelfDiagnostics();
    const text = lines.join('\n');
    expect(text).toContain('Calls mode: self');
    expect(text).toContain('Android API: 34');
    expect(text).toContain('NOT registered');
    expect(text).toContain('Account error: register SecurityException: nope');
    expect(text).toContain('MANAGE_OWN_CALLS: yes');
    expect(text).toContain('READ_PHONE_STATE: no');
    expect(text).toContain('Last setup attempt: FAILED');
    expect(text).not.toMatch(/Acme|token|@|\+\d/i); // no Business name, token, email or phone number
  });
});

describe('startup', () => {
  it('installNativeCalls in self mode builds the native UI and never touches callkeep or shows a prompt', async () => {
    const t = load();
    jest.doMock('expo-task-manager', () => ({ defineTask: jest.fn() }));
    jest.doMock('expo-notifications', () => ({ registerTaskAsync: jest.fn(async () => undefined) }));
    require('../src/calling/native/bootstrap').installNativeCalls();
    await new Promise((r) => setTimeout(r, 0));
    expect(t.K.setup).not.toHaveBeenCalled();
    expect(t.requestMultiple).not.toHaveBeenCalled();
    expect(t.M.getStatus).not.toHaveBeenCalled();
  });
});
