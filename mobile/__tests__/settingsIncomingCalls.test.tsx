import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AppState, Linking, NativeModules, PermissionsAndroid, Platform } from 'react-native';

jest.mock('expo-secure-store', () => ({ getItemAsync: async () => null, setItemAsync: async () => undefined, deleteItemAsync: async () => undefined }));
jest.mock('../src/auth/AuthContext', () => ({
  useAuth: () => ({ me: { user: { name: 'Pat Doe', email: 'pat@example.test' } }, business: { name: 'Alpha Studio', workspace_name: 'WS', features: {} }, clearBusiness: async () => undefined, signOut: async () => undefined }),
}));
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} } } }));
jest.mock('react-native-callkeep', () => ({ __esModule: true, default: {} }));

import { SettingsScreen } from '../src/screens/SettingsScreen';

const os = { status: { notifications: true, microphone: true, fullScreen: true, account: true } };
const native = {
  mode: 'self', getStatus: jest.fn(async () => ({ ...os.status })), openNotificationSettings: jest.fn(), openFullScreenSettings: jest.fn(),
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

  it('limited (no full-screen access): says so plainly and offers the one step, only when tapped', async () => {
    os.status.fullScreen = false;
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByText('Limited'));
    expect(screen.getByText(/not letting MotionGrove take over a locked screen/)).toBeTruthy();
    expect(native.openFullScreenSettings).not.toHaveBeenCalled(); // nothing opens by itself
    await fireEvent.press(screen.getByText('Allow full-screen calls'));
    await waitFor(() => expect(native.openFullScreenSettings).toHaveBeenCalledTimes(1));
    expect(requestMultiple).not.toHaveBeenCalled();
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
});
