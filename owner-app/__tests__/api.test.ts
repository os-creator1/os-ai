import { api, ApiError, OwnerApi, resolveOrigin } from '../src/api';
import { storage } from '../src/storage';

jest.mock('../src/storage', () => {
  const memory = new Map<string, string>();
  return {
    storage: {
      get: jest.fn(async (k: string) => memory.get(k) ?? null),
      set: jest.fn(async (k: string, v: string) => { memory.set(k, v); }),
      remove: jest.fn(async (k: string) => { memory.delete(k); }),
    },
    memory,
  };
});
const memory: Map<string, string> = jest.requireMock('../src/storage').memory;

const reply = (status: number, body: unknown) => ({ ok: status < 400, status, json: async () => body }) as Response;
const session = (n: number) => reply(200, { data: { access_token: `access-${n}`, refresh_token: `refresh-${n}` } });

beforeEach(() => memory.clear());

test('only an https origin (or local development) is accepted', () => {
  expect(resolveOrigin('https://getmotiongrove.com/')).toBe('https://getmotiongrove.com');
  expect(resolveOrigin('http://getmotiongrove.com')).toBe('');
  expect(resolveOrigin('https://getmotiongrove.com/path')).toBe('');
  expect(api).toBeDefined();
});

test('the access token is never written to storage and the refresh token rotates', async () => {
  const fetcher = jest.fn().mockResolvedValueOnce(session(1)).mockResolvedValueOnce(reply(200, { data: { ok: true } }));
  const client = new OwnerApi('https://x.test', fetcher);
  await client.enroll({});
  await client.request('overview');
  expect([...memory.values()]).toEqual(['refresh-1']);
  expect(fetcher.mock.calls[1][1].headers.Authorization).toBe('Bearer access-1');
});

test('an expired access token is refreshed once and the request retried', async () => {
  memory.set('mgowner.refresh', 'refresh-0');
  const fetcher = jest.fn()
    .mockResolvedValueOnce(session(1))
    .mockResolvedValueOnce(reply(401, { error: { code: 'unauthenticated', message: 'expired' } }))
    .mockResolvedValueOnce(session(2))
    .mockResolvedValueOnce(reply(200, { data: 5 }));
  await expect(new OwnerApi('https://x.test', fetcher).request('health')).resolves.toBe(5);
  expect(memory.get('mgowner.refresh')).toBe('refresh-2');
});

test('parallel requests share one refresh, so a rotated token is never presented twice', async () => {
  memory.set('mgowner.refresh', 'refresh-0');
  const fetcher = jest.fn(async (url: any) => (String(url).endsWith('auth/refresh') ? session(1) : reply(200, { data: 1 })));
  const client = new OwnerApi('https://x.test', fetcher as any);
  await Promise.all([client.request('a'), client.request('b'), client.request('c')]);
  expect(fetcher.mock.calls.filter((c) => String(c[0]).endsWith('auth/refresh'))).toHaveLength(1);
});

test('a revoked device is signed out and its token wiped', async () => {
  memory.set('mgowner.refresh', 'refresh-0');
  const client = new OwnerApi('https://x.test', jest.fn().mockResolvedValue(reply(401, { error: { code: 'revoked', message: 'no' } })));
  const signedOut = jest.fn();
  client.onSignedOut = signedOut;
  await expect(client.request('overview')).rejects.toBeInstanceOf(ApiError);
  expect(memory.has('mgowner.refresh')).toBe(false);
  expect(signedOut).toHaveBeenCalled();
});

test('being offline keeps the session', async () => {
  memory.set('mgowner.refresh', 'refresh-0');
  const client = new OwnerApi('https://x.test', jest.fn().mockRejectedValue(new Error('net')));
  await expect(client.request('overview')).rejects.toMatchObject({ code: 'offline' });
  expect(memory.get('mgowner.refresh')).toBe('refresh-0');
});
