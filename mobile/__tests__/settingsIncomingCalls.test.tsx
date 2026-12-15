import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AppState, Linking, NativeModules, PermissionsAndroid, Platform } from 'react-native';

jest.mock('expo-secure-store', () => ({ getItemAsync: async () => null, setItemAsync: async () => undefined, deleteItemAsync: async () => undefined }));
jest.mock('../src/auth/AuthContext', () => ({
  useAuth: () => ({ me: { user: { name: 'Pat Doe', email: 'pat@example.test' } }, business: { name: 'Alpha Studio', workspace_name: 'WS', features: {} }, clearBusiness: async () => undefined, signOut: async () => undefined }),
}));
const mockCalls: { line: string; reconnect: jest.Mock } = { line: 'ready', reconnect: jest.fn() };
jest.mock('../src/calling/CallManager', () => ({ useOptionalCalls: () => mockCalls }));
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} } } }));
jest.mock('react-native-callkeep', () => ({ __esModule: true, default: {} }));

import { SettingsScreen } from '../src/screens/SettingsScreen';

const os = { status: { notifications: true, microphone: true, fullScreen: true, account: true } };
const native = {
  mode: 'self', getStatus: jest.fn(async () => ({ ...os.status })), setContext: jest.fn(async () => ({ ok: true })), openNotificationSettings: jest.fn(), openFullScreenSettings: jest.fn(),
};
const appState = new Set<(s: string) => void>();
let requestMultiple: jest.Mock;
let openSettings: jest.SpyInstance;

beforeEach(() => {
  Platform.OS = 'android';
  Object.defineProperty(Platform, 'Version', { value: 34, configurable: true });
  os.status = { notifications: true, microphone: true, fullScreen: true, account: true };
  native.getStatus.mockClear(); native.openNotificationSettings.mockClear(); native.openFullScreenSettings.mockClear();
  (NativeModules as any).MGCalls = native;
  requestMultiple = jest.fn(async () => ({}));
  (PermissionsAndroid as any).requestMultiple = requestMultiple;
  openSettings = jest.spyOn(Linking, 'openSettings').mockResolvedValue(undefined as never);
  appState.clear();
  jest.spyOn(AppState, 'addEventListener').mockImplementation(((_: string, cb: (s: string) => void) => { appState.add(cb); return { remove() { appState.delete(cb); } }; }) as never);
});
afterEach(() => jest.restoreAllMocks());

describe('Settings → Incoming calls (self-managed)', () => {
  it('ready: shows On, with nothing to fix', async () => {
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByTestId('settings-incoming-calls'));
    expect(screen.getByText('On')).toBeTruthy();
    expect(screen.getByText(/ring even when MotionGrove is closed/)).toBeTruthy();
    expect(screen.queryByTestId('settings-calls-fix')).toBeNull();
  });

  it('no full-screen access: still On, explains the banner, and only offers the optional link as a row the person can tap', async () => {
    os.status.fullScreen = false;
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByText('On'));
    expect(screen.queryByText('Limited')).toBeNull();
    expect(screen.getByText(/ring with a banner showing Answer and Decline/)).toBeTruthy();
    expect(screen.queryByTestId('settings-calls-fix')).toBeNull(); // not a "fix": nothing is missing
    expect(native.openFullScreenSettings).not.toHaveBeenCalled(); // nothing opens by itself
    expect(requestMultiple).not.toHaveBeenCalled(); // and nothing prompts
    await fireEvent.press(screen.getByText('Show full-screen on lock screen'));
    await waitFor(() => expect(native.openFullScreenSettings).toHaveBeenCalledTimes(1));
  });

  it('with full-screen access the optional row is not shown', async () => {
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByText('On'));
    expect(screen.queryByTestId('settings-calls-fullscreen')).toBeNull();
  });

  it('notifications missing: uses the standard prompt, and opens notification settings only if that could not grant it', async () => {
    os.status.notifications = false;
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByText('Allow notifications'));
    expect(screen.getByText('Off')).toBeTruthy();
    await fireEvent.press(screen.getByText('Allow notifications'));
    await waitFor(() => expect(native.openNotificationSettings).toHaveBeenCalledTimes(1)); // prompt could not grant it (still missing)
    expect(requestMultiple).toHaveBeenCalledTimes(1);

    native.openNotificationSettings.mockClear();
    requestMultiple.mockImplementation(async () => { os.status.notifications = true; return {}; }); // the prompt works this time
    os.status.notifications = false;
    await act(async () => { appState.forEach((f) => f('active')); });
    await waitFor(() => screen.getByText('Allow notifications'));
    await fireEvent.press(screen.getByText('Allow notifications'));
    await waitFor(() => expect(requestMultiple).toHaveBeenCalledTimes(2));
    expect(native.openNotificationSettings).not.toHaveBeenCalled();
  });

  it('microphone missing: standard prompt first, app settings only if still refused', async () => {
    os.status.microphone = false;
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByText('Allow microphone'));
    await fireEvent.press(screen.getByText('Allow microphone'));
    await waitFor(() => expect(openSettings).toHaveBeenCalledTimes(1));
    expect(requestMultiple).toHaveBeenCalledTimes(1);
  });

  it('re-reads the real status when the app returns from Android settings', async () => {
    os.status.notifications = false;
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByText('Off'));
    os.status.notifications = true; // the person turned them on in Android settings
    await act(async () => { appState.forEach((f) => f('active')); });
    await waitFor(() => screen.getByText('On'));
    expect(screen.queryByTestId('settings-calls-fix')).toBeNull();
  });

  it('account missing: the button shows progress, and a failed registration shows the real error and stays Off', async () => {
    os.status.account = false;
    let release: (v: any) => void = () => undefined;
    native.setContext.mockImplementationOnce(() => new Promise((r) => { release = r; }));
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByText('Set up incoming calls'));
    await fireEvent.press(screen.getByText('Set up incoming calls'));
    await waitFor(() => screen.getByText('Setting up…'));
    expect(screen.getByTestId('settings-calls-fixing')).toBeTruthy();
    expect(native.setContext).toHaveBeenCalledWith('Alpha Studio');
    await act(async () => { release({ ok: false, error: 'register SecurityException: denied' }); });
    await waitFor(() => screen.getByTestId('settings-calls-error'));
    expect(screen.getByText('register SecurityException: denied')).toBeTruthy();
    expect(screen.getByText('Off')).toBeTruthy(); // never faked to On
    expect(screen.queryByText('Setting up…')).toBeNull();

    // Retry works: registration succeeds and the OS now reports the account.
    native.setContext.mockImplementationOnce(async () => { os.status.account = true; return { ok: true }; });
    await fireEvent.press(screen.getByText('Set up incoming calls'));
    await waitFor(() => screen.getByText('On'));
    expect(screen.queryByTestId('settings-calls-error')).toBeNull();
  });

  it('diagnostics are hidden normally, and in test builds expand to show status without sensitive data', async () => {
    os.status.account = false;
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByTestId('settings-incoming-calls'));
    expect(screen.queryByTestId('settings-calls-diag-toggle')).toBeNull();
  });
});

describe('Settings → Calling connection (separate from permissions)', () => {
  it('permissions On but the line offline: says Offline, never "Connected", and Reconnect asks the line to reconnect', async () => {
    mockCalls.line = 'error'; mockCalls.reconnect.mockClear();
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByTestId('settings-calls-line'));
    expect(screen.getByText('Offline')).toBeTruthy();
    expect(screen.queryByText('Connected')).toBeNull();
    await fireEvent.press(screen.getByText('Reconnect calling'));
    expect(mockCalls.reconnect).toHaveBeenCalledTimes(1);
    mockCalls.line = 'ready';
  });

  it('connected shows Connected with no reconnect row', async () => {
    mockCalls.line = 'ready';
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByText('Connected'));
    expect(screen.queryByTestId('settings-calls-reconnect')).toBeNull();
  });
});

describe('Settings → Incoming calls diagnostics (test build)', () => {
  const prev = process.env.EXPO_PUBLIC_CALLS_DIAGNOSTICS;
  beforeAll(() => { process.env.EXPO_PUBLIC_CALLS_DIAGNOSTICS = '1'; });
  afterAll(() => { if (prev === undefined) delete process.env.EXPO_PUBLIC_CALLS_DIAGNOSTICS; else process.env.EXPO_PUBLIC_CALLS_DIAGNOSTICS = prev; });

  it('expands to registration status, permissions, mode and Android version; no customer data', async () => {
    os.status = { ...os.status, account: false, accountError: 'register SecurityException: denied', sdk: 34, permManageOwnCalls: true } as any;
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByTestId('settings-calls-diag-toggle'));
    expect(screen.queryByTestId('settings-calls-diag')).toBeNull();
    await fireEvent.press(screen.getByText('Call diagnostics (test build)'));
    await waitFor(() => screen.getByTestId('settings-calls-diag'));
    expect(screen.getByText('Calls mode: self')).toBeTruthy();
    expect(screen.getByText('Account error: register SecurityException: denied')).toBeTruthy();
    expect(screen.getByText('MANAGE_OWN_CALLS: yes')).toBeTruthy();
    expect(screen.getByText(/^Calling line:/)).toBeTruthy();
    expect(screen.getByText(/^Voice session request:/)).toBeTruthy();
    expect(screen.getByText(/^Native push registration:/)).toBeTruthy();
    const { within } = require('@testing-library/react-native');
    expect(within(screen.getByTestId('settings-calls-diag')).queryByText(/Alpha Studio|Pat Doe|pat@example/)).toBeNull();
  });
});
