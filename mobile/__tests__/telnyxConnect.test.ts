import { PLAIN_LOGIN_AFTER_MS, createTelnyxClient } from '../src/calling/telnyxClient';

const instances: FakeRTC[] = [];
class FakeRTC {
  handlers: Record<string, ((...a: any[]) => void)[]> = {};
  payload: unknown = null;
  disconnected = false;
  connectCalls = 0;
  constructor(public opts: Record<string, unknown>) { instances.push(this); }
  on(e: string, cb: (...a: any[]) => void) { (this.handlers[e] ??= []).push(cb); }
  emit(e: string, ...a: any[]) { (this.handlers[e] ?? []).forEach((cb) => cb(...a)); }
  processVoIPNotification(p: unknown) { this.payload = p; }
  connect() { this.connectCalls += 1; return new Promise<void>(() => undefined); } // never settles by itself: the test emits ready/error
  disconnect() { this.disconnected = true; }
}
jest.mock('@telnyx/react-native-voice-sdk', () => ({ TelnyxRTC: function (opts: Record<string, unknown>) { return new (jest.requireActual('./telnyxConnect.test') as any).FakeRTC(opts); } }), { virtual: true });
export { FakeRTC };

beforeEach(() => { instances.length = 0; jest.useFakeTimers(); });
afterEach(() => { jest.useRealTimers(); });

it('a normal login (no wake-up payload) opens exactly one socket and never tries a second', async () => {
  const c = createTelnyxClient();
  const p = c.connect('tok', { pushToken: 'fcm' });
  instances[0].emit('telnyx.client.ready');
  await p;
  jest.advanceTimersByTime(PLAIN_LOGIN_AFTER_MS + 1000);
  expect(instances).toHaveLength(1);
});

it('a wake-up login that answers in time opens no second socket', async () => {
  const c = createTelnyxClient();
  c.processPush?.({ metadata: {} });
  const p = c.connect('tok');
  expect(instances[0].payload).toEqual({ metadata: {} });
  jest.advanceTimersByTime(PLAIN_LOGIN_AFTER_MS - 100);
  instances[0].emit('telnyx.client.ready');
  await p;
  jest.advanceTimersByTime(5000);
  expect(instances).toHaveLength(1);
});

it('a silent wake-up login is joined by an ordinary login (no payload); the one that answers wins and the other is closed', async () => {
  const c = createTelnyxClient();
  c.processPush?.({ metadata: {} });
  const p = c.connect('tok', { pushToken: 'fcm' });
  jest.advanceTimersByTime(PLAIN_LOGIN_AFTER_MS + 10);
  expect(instances).toHaveLength(2);
  expect(instances[1].payload).toBeNull();
  expect(instances[1].opts).toMatchObject({ login_token: 'tok', pushNotificationDeviceToken: 'fcm' });
  instances[1].emit('telnyx.client.ready');
  await p;
  expect(instances[0].disconnected).toBe(true);
  expect(instances[1].disconnected).toBe(false);
  expect(c.isConnected?.()).toBe(true);
});

it('an invitation on the loser is ignored and one on the winner reaches the call', async () => {
  const c = createTelnyxClient();
  const legs: string[] = [];
  c.onIncomingLeg((l) => legs.push(l.id));
  c.processPush?.({});
  const p = c.connect('tok');
  jest.advanceTimersByTime(PLAIN_LOGIN_AFTER_MS + 10);
  instances[1].emit('telnyx.client.ready');
  await p;
  const call = (id: string) => ({ callId: id, direction: 'inbound', state: 'ringing', on: () => undefined, peer: undefined });
  instances[0].emit('telnyx.call.incoming', call('lost'));
  instances[1].emit('telnyx.call.incoming', call('won'));
  expect(legs).toEqual(['won']);
});

it('fails only when every login has failed', async () => {
  const c = createTelnyxClient();
  c.processPush?.({});
  const p = c.connect('tok');
  const settled = p.then(() => 'ok', (e: Error) => e.message);
  jest.advanceTimersByTime(PLAIN_LOGIN_AFTER_MS + 10);
  instances[0].emit('telnyx.client.error', new Error('refused'));
  await Promise.resolve();
  instances[1].emit('telnyx.client.error', new Error('refused again'));
  await expect(settled).resolves.toBe('refused again');
});

it('times out when nothing ever answers', async () => {
  const c = createTelnyxClient();
  c.processPush?.({});
  const settled = c.connect('tok').then(() => 'ok', (e: Error) => e.message);
  jest.advanceTimersByTime(15_100);
  await expect(settled).resolves.toBe('Calling did not connect in time.');
});
