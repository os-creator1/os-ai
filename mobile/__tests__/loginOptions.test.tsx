import React from 'react';
import { Linking, Platform, Text } from 'react-native';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import { AuthProvider, useAuth } from '../src/auth/AuthContext';
import { LoginScreen } from '../src/screens/LoginScreen';
const actualConfig = jest.requireActual('../src/config') as typeof import('../src/config');

jest.mock('expo-secure-store', () => {
  const m = new Map<string, string>();
  return {
    getItemAsync: async (k: string) => m.get(k) ?? null,
    setItemAsync: async (k: string, v: string) => { m.set(k, v); },
    deleteItemAsync: async (k: string) => { m.delete(k); },
    __clear: () => m.clear(),
  };
});
jest.mock('expo-notifications', () => ({}));
jest.mock('expo-device', () => ({ isDevice: false }));
jest.mock('expo-constants', () => ({ __esModule: true, default: { expoConfig: { version: '0.1.0', extra: {} }, deviceName: 'Test phone' } }));
const mockCfg = { origin: 'https://app.example.test', google: {} as { android?: string; web?: string } };
jest.mock('../src/config', () => {
  const actual = jest.requireActual('../src/config');
  return { ...actual, forgotPasswordUrl: () => actual.forgotPasswordUrl(mockCfg.origin), googleClientIds: () => actual.googleClientIds(mockCfg.google) };
});
jest.mock('expo-web-browser', () => ({ maybeCompleteAuthSession: jest.fn() }));

const mockGoogle: { response: any; prompt: jest.Mock } = { response: null, prompt: jest.fn() };
jest.mock('expo-auth-session/providers/google', () => ({
  useIdTokenAuthRequest: () => [{ ready: true }, mockGoogle.response, mockGoogle.prompt],
}));

const business = { workspace_uid: 'ws-1', workspace_name: 'Alpha WS', business_uid: 'biz-1', name: 'Alpha Studio', features: { conversations: true, contacts: true } };
const me = { user: { uid: 'u1', name: 'Pat', email: 'pat@example.test' }, businesses: [business] };
const token = { token: 't-google', token_type: 'Bearer', expires_at: new Date(Date.now() + 1e9).toISOString(), user: me.user };

const fakeApi = (over: Record<string, any> = {}): any => ({
  login: jest.fn(), loginWithGoogle: jest.fn(async () => token), logout: jest.fn(), me: jest.fn(async () => me), registerPush: jest.fn(), ...over,
});

function SignedInProbe() {
  const { signedIn } = useAuth();
  return signedIn ? <Text>signed in</Text> : null;
}

beforeEach(() => {
  (require('expo-secure-store') as { __clear: () => void }).__clear();
  mockCfg.origin = 'https://app.example.test';
  mockCfg.google = {};
  mockGoogle.response = null;
  mockGoogle.prompt = jest.fn();
});

describe('forgot password', () => {
  it('is on the first screen and opens the web reset page for the configured origin', async () => {
    const open = jest.spyOn(Linking, 'openURL').mockResolvedValue(true as never);
    await render(<AuthProvider apiOverride={fakeApi()}><LoginScreen /></AuthProvider>);
    await fireEvent.press(await screen.findByText('Forgot password?'));
    expect(open).toHaveBeenCalledWith('https://app.example.test/password/reset');
    open.mockRestore();
  });

  it('has no link when no backend origin is configured', () => {
    expect(actualConfig.forgotPasswordUrl('')).toBeNull();
    expect(actualConfig.forgotPasswordUrl('https://x.test')).toBe('https://x.test/password/reset');
  });
});

describe('password field', () => {
  it('is masked by default and can be shown and hidden again', async () => {
    await render(<AuthProvider apiOverride={fakeApi()}><LoginScreen /></AuthProvider>);
    const field = await screen.findByLabelText('Password');
    expect(field.props.secureTextEntry).toBe(true);
    await fireEvent.press(screen.getByLabelText('Show password'));
    expect(screen.getByLabelText('Password').props.secureTextEntry).toBe(false);
    await fireEvent.press(screen.getByLabelText('Hide password'));
    expect(screen.getByLabelText('Password').props.secureTextEntry).toBe(true);
  });
});

describe('Google sign-in', () => {
  const realOS = Platform.OS;
  beforeEach(() => { (Platform as any).OS = 'android'; });
  afterEach(() => { (Platform as any).OS = realOS; });

  it('is hidden on iOS even when a client id is configured', async () => {
    (Platform as any).OS = 'ios';
    mockCfg.google = { web: '123-web.apps.googleusercontent.com' };
    await render(<AuthProvider apiOverride={fakeApi()}><LoginScreen /></AuthProvider>);
    await screen.findByText('Forgot password?');
    expect(screen.queryByText('Sign in with Google')).toBeNull();
  });

  it('is hidden until a Google client id is configured', async () => {
    await render(<AuthProvider apiOverride={fakeApi()}><LoginScreen /></AuthProvider>);
    await screen.findByText('Forgot password?');
    expect(screen.queryByText('Sign in with Google')).toBeNull();
  });

  it('only accepts well-formed client ids', () => {
    expect(actualConfig.googleClientIds({ web: 'not-an-id', android: '123-abc.apps.googleusercontent.com' })).toEqual({ android: '123-abc.apps.googleusercontent.com', web: undefined });
  });

  it('starts Google when pressed, then signs in with the ID token Google returns', async () => {
    mockCfg.google = { web: '123-web.apps.googleusercontent.com' };
    const api = fakeApi();
    const view = await render(<AuthProvider apiOverride={api}><LoginScreen /><SignedInProbe /></AuthProvider>);
    await fireEvent.press(await screen.findByText('Sign in with Google'));
    expect(mockGoogle.prompt).toHaveBeenCalledTimes(1);

    mockGoogle.response = { type: 'success', params: { id_token: 'google-id-token' } };
    await view.rerender(<AuthProvider apiOverride={api}><LoginScreen /><SignedInProbe /></AuthProvider>);
    await waitFor(() => expect(api.loginWithGoogle).toHaveBeenCalledWith('google-id-token', expect.objectContaining({ installation_id: expect.any(String) })));
    await waitFor(() => screen.getByText('signed in'));
  });

  it('shows the server refusal and does not sign in when the Google account has no MotionGrove account', async () => {
    mockCfg.google = { web: '123-web.apps.googleusercontent.com' };
    const { ApiError } = require('../src/api/client');
    const api = fakeApi({ loginWithGoogle: jest.fn(async () => { throw new ApiError(401, 'google_no_account', 'No MotionGrove account uses this Google address.', false, null, null); }) });
    mockGoogle.response = { type: 'success', params: { id_token: 'tok' } };
    await render(<AuthProvider apiOverride={api}><LoginScreen /><SignedInProbe /></AuthProvider>);
    await screen.findByText('No MotionGrove account uses this Google address.');
    expect(screen.queryByText('signed in')).toBeNull();
  });
});
