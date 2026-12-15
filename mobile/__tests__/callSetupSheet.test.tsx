import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AppState } from 'react-native';

const mockPlatform = {
  getCallingAccountStatus: jest.fn(async () => 'disabled'),
  hasCallPermissions: jest.fn(async () => true),
  requestCallPermissions: jest.fn(async () => true),
  openCallingAccountSettings: jest.fn(async () => true),
};
jest.mock('../src/calling/native/platform', () => ({
  getCallingAccountStatus: () => mockPlatform.getCallingAccountStatus(),
  getCallReadiness: async () => {
    const s = await mockPlatform.getCallingAccountStatus();
    return { mode: 'managed', status: s === 'enabled' ? 'ready' : s === 'disabled' ? 'off' : 'unavailable', missing: s === 'disabled' ? ['account'] : [] };
  },
  hasCallPermissions: () => mockPlatform.hasCallPermissions(),
  requestCallPermissions: () => mockPlatform.requestCallPermissions(),
  openCallingAccountSettings: () => mockPlatform.openCallingAccountSettings(),
  setupCallScreen: async () => true,
  callKeepAvailable: () => true,
}));
jest.mock('expo-secure-store', () => ({ getItemAsync: async () => null, setItemAsync: async () => undefined, deleteItemAsync: async () => undefined }));
jest.mock('../src/auth/AuthContext', () => ({
  useAuth: () => ({ me: { user: { name: 'Pat Doe', email: 'pat@example.test' } }, business: { name: 'Alpha Studio', workspace_name: 'WS', features: {} }, clearBusiness: async () => undefined, signOut: async () => undefined }),
}));
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} } } }));

import { CallSetupSheetHost } from '../src/calling/CallSetupSheet';
import { requestCallSetupSheet } from '../src/calling/native/accountSetup';
import { SettingsScreen } from '../src/screens/SettingsScreen';

const appStateCbs = new Set<(s: string) => void>();
const appStateCb = (state: string) => appStateCbs.forEach((f) => f(state));
beforeEach(() => {
  appStateCbs.clear();
  jest.spyOn(AppState, 'addEventListener').mockImplementation(((_: string, cb: (s: string) => void) => { appStateCbs.add(cb); return { remove() { appStateCbs.delete(cb); } }; }) as never);
  mockPlatform.getCallingAccountStatus.mockResolvedValue('disabled');
  mockPlatform.hasCallPermissions.mockResolvedValue(true);
  mockPlatform.requestCallPermissions.mockResolvedValue(true);
  mockPlatform.openCallingAccountSettings.mockClear();
  mockPlatform.requestCallPermissions.mockClear();
});
afterEach(() => jest.restoreAllMocks());

const openSheet = async () => { await render(<CallSetupSheetHost />); await act(async () => { requestCallSetupSheet('onboarding'); }); };

describe('Never miss a call sheet', () => {
  it('shows the branded copy, explains the Samsung steps and never touches the SIM — before leaving the app', async () => {
    await openSheet();
    expect(screen.getByText('Never miss a call')).toBeTruthy();
    expect(screen.getByText('Receive business calls even when MotionGrove is closed or your phone is locked.')).toBeTruthy();
    expect(screen.getByText('Enable incoming calls')).toBeTruthy();
    expect(screen.getByText('Maybe later')).toBeTruthy();
    expect(screen.getByText(/Active calling accounts/)).toBeTruthy();
    expect(screen.getByText(/Turn on MotionGrove/)).toBeTruthy();
    expect(screen.getByText(/SIM and preferred calling settings are not changed/)).toBeTruthy();
    expect(mockPlatform.openCallingAccountSettings).not.toHaveBeenCalled(); // nothing opens until the person taps
  });

  it('Maybe later closes it and opens nothing', async () => {
    await openSheet();
    await fireEvent.press(screen.getByTestId('call-setup-later'));
    expect(screen.queryByTestId('call-setup-sheet')).toBeNull();
    expect(mockPlatform.requestCallPermissions).not.toHaveBeenCalled();
    expect(mockPlatform.openCallingAccountSettings).not.toHaveBeenCalled();
  });

  it('Enable asks for permissions, opens Calling accounts, and on return re-reads the real status: success', async () => {
    await openSheet();
    await fireEvent.press(screen.getByTestId('call-setup-enable'));
    await waitFor(() => expect(mockPlatform.openCallingAccountSettings).toHaveBeenCalledTimes(1));
    expect(mockPlatform.requestCallPermissions).toHaveBeenCalledTimes(1);

    mockPlatform.getCallingAccountStatus.mockResolvedValue('enabled'); // the person switched MotionGrove on
    await act(async () => { appStateCb('active'); });
    await waitFor(() => screen.getByText('Incoming calls are on'));
    await fireEvent.press(screen.getByTestId('call-setup-done'));
    expect(screen.queryByTestId('call-setup-sheet')).toBeNull();
  });

  it('returning without enabling it guides the person again instead of pretending it worked', async () => {
    await openSheet();
    await fireEvent.press(screen.getByTestId('call-setup-enable'));
    await waitFor(() => expect(mockPlatform.openCallingAccountSettings).toHaveBeenCalledTimes(1));
    await act(async () => { appStateCb('active'); }); // status still disabled
    await waitFor(() => screen.getByText('Almost there'));
    await fireEvent.press(screen.getByText('Open Calling accounts'));
    await waitFor(() => expect(mockPlatform.openCallingAccountSettings).toHaveBeenCalledTimes(2));
  });

  it('refused phone permission explains how to allow it and opens no calling-accounts screen', async () => {
    mockPlatform.requestCallPermissions.mockResolvedValue(false);
    mockPlatform.hasCallPermissions.mockResolvedValue(false);
    await openSheet();
    await fireEvent.press(screen.getByTestId('call-setup-enable'));
    await waitFor(() => screen.getByText('Phone access is needed'));
    expect(screen.getByTestId('call-setup-app-settings')).toBeTruthy();
    expect(mockPlatform.openCallingAccountSettings).not.toHaveBeenCalled();
  });
});

describe('Settings → Incoming calls', () => {
  it('shows Off with a setup button that opens the same sheet', async () => {
    await render(<><SettingsScreen /><CallSetupSheetHost /></>);
    await waitFor(() => screen.getByTestId('settings-incoming-calls'));
    expect(screen.getByText('Off')).toBeTruthy();
    await fireEvent.press(screen.getByTestId('settings-calls-setup'));
    await waitFor(() => screen.getByText('Never miss a call'));
  });

  it('shows On (from the real status) with a way to manage the calling account, and re-reads it on return', async () => {
    mockPlatform.getCallingAccountStatus.mockResolvedValue('enabled');
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByText('On'));
    expect(screen.getByTestId('settings-calls-manage')).toBeTruthy();

    mockPlatform.getCallingAccountStatus.mockResolvedValue('disabled'); // switched off in Android settings meanwhile
    await act(async () => { appStateCb('active'); });
    await waitFor(() => screen.getByText('Off'));
  });

  it('is hidden where there is nothing to set up (iOS, web, no native module)', async () => {
    mockPlatform.getCallingAccountStatus.mockResolvedValue('unavailable');
    await render(<SettingsScreen />);
    await waitFor(() => screen.getByText('Push notifications'));
    expect(screen.queryByTestId('settings-incoming-calls')).toBeNull();
  });
});
