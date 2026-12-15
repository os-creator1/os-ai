import { disableNativeCalls, enableNativeCalls } from '../src/calling/native/register';
import { getNativeToken } from '../src/calling/native/token';
import * as store from '../src/auth/storage';

const mockMem = new Map<string, string>();
jest.mock('expo-secure-store', () => ({
  getItemAsync: async (k: string) => mockMem.get(k) ?? null,
  setItemAsync: async (k: string, v: string) => { mockMem.set(k, v); },
  deleteItemAsync: async (k: string) => { mockMem.delete(k); },
}));
const mockWake: { value: any } = { value: { provider: 'fcm', token: 'fcm-token-aaaaaaaaaaaaaaaa', environment: 'production' } };
jest.mock('../src/calling/native/platform', () => ({
  setupCallScreen: async () => true,
  promptForCallingAccount: async () => undefined,
  ensureMicPermission: async () => true,
  getWakeToken: async () => mockWake.value,
}));

const scope = { workspaceUid: 'ws-0001-aaaa', businessUid: 'biz-0001-aaaa' };
const fakeApi = () => ({ registerCalls: jest.fn(async () => ({ calls_registered: true })) }) as any;

beforeEach(() => { mockMem.clear(); });

describe('native call registration', () => {
  it('registers this phone\'s wake-up address with the server and remembers the Business a wake-up must verify against', async () => {
    const api = fakeApi();
    expect(await enableNativeCalls(api, scope, 'Acme Plumbing')).toBe(true);
    expect(api.registerCalls).toHaveBeenCalledWith('fcm', 'fcm-token-aaaaaaaaaaaaaaaa', 'production', 'biz-0001-aaaa');
    expect(getNativeToken()).toBe('fcm-token-aaaaaaaaaaaaaaaa');
    expect(await store.loadNativeContext()).toEqual({ ...scope, businessName: 'Acme Plumbing' });
  });

  it('a refresh (every start, every Business switch) re-registers and follows the new Business', async () => {
    const api = fakeApi();
    await enableNativeCalls(api, scope, 'Acme Plumbing');
    mockWake.value = { provider: 'apns_voip', token: 'voip-token-bbbbbbbbbbbbbbbb', environment: 'debug' };
    await enableNativeCalls(api, { workspaceUid: 'ws-0002-bbbb', businessUid: 'biz-0002-bbbb' }, 'Beta Co');
    expect(api.registerCalls).toHaveBeenLastCalledWith('apns_voip', 'voip-token-bbbbbbbbbbbbbbbb', 'debug', 'biz-0002-bbbb');
    expect((await store.loadNativeContext())?.businessUid).toBe('biz-0002-bbbb');
  });

  it('with no wake-up address (simulator, no Firebase file, permission refused) nothing is registered and the in-app line keeps working', async () => {
    mockWake.value = null;
    const api = fakeApi();
    expect(await enableNativeCalls(api, scope, 'Acme')).toBe(false);
    expect(api.registerCalls).not.toHaveBeenCalled();
    expect(getNativeToken()).toBeNull();
  });

  it('signing out clears the stored Business and the address, so a later wake-up has nothing to ring', async () => {
    mockWake.value = { provider: 'fcm', token: 'fcm-token-aaaaaaaaaaaaaaaa', environment: 'production' };
    await enableNativeCalls(fakeApi(), scope, 'Acme');
    await disableNativeCalls();
    expect(await store.loadNativeContext()).toBeNull();
    expect(getNativeToken()).toBeNull();
  });
});

describe('session restore trusts the server on expiry', () => {
  it('keeps a stored session whose sign-in-time expiry has passed (the server may have extended it); a dead token just gets a 401', async () => {
    await store.saveSession('tok-1', new Date(Date.now() - 86_400_000).toISOString());
    expect(await store.loadSession()).toEqual({ token: 'tok-1', expiresAt: expect.any(String) });
  });
});
