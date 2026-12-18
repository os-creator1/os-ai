import { frameInfo, installSocketTrace, resetSocketTraceForTests } from '../src/calling/native/socketTrace';

class FakeWS {
  static instances: FakeWS[] = [];
  listeners: Record<string, ((e: any) => void)[]> = {};
  sent: unknown[] = [];
  constructor(public url: string) { FakeWS.instances.push(this); }
  addEventListener(t: string, cb: (e: any) => void) { (this.listeners[t] ??= []).push(cb); }
  send(d: unknown) { this.sent.push(d); }
  emit(t: string, e: any = {}) { (this.listeners[t] ?? []).forEach((cb) => cb(e)); }
}

beforeEach(() => { resetSocketTraceForTests(); FakeWS.instances = []; });

it('records open, method names and close codes, never the URL query or any message content', () => {
  const g: any = { WebSocket: FakeWS };
  const lines: string[] = [];
  let t = 1000;
  expect(installSocketTrace(g, (s) => lines.push(s), () => (t += 50))).toBe(true);
  const ws = new g.WebSocket('wss://rtc.telnyx.com:443?voice_sdk_id=SECRET-SESSION');
  ws.emit('open');
  ws.send(JSON.stringify({ id: 'abc', method: 'login', params: { login_token: 'SECRET-TOKEN', passwd: 'SECRET-PW' } }));
  ws.emit('message', { data: JSON.stringify({ id: 'abc', result: { message: 'logged in', sessid: 'SECRET-SESS' } }) });
  ws.emit('message', { data: JSON.stringify({ method: 'telnyx_rtc.ping' }) });
  ws.emit('message', { data: JSON.stringify({ method: 'telnyx_rtc.invite', params: { caller_id_number: '+15551234567' } }) });
  ws.emit('close', { code: 1006, reason: '' });
  const all = lines.join('\n');
  expect(all).toMatch(/ws#1 rtc\.telnyx\.com \+\d+ms opening/);
  expect(all).toMatch(/open/);
  expect(all).toMatch(/-> login/);
  expect(all).toMatch(/<- reply abc ok/);
  expect(all).toMatch(/<- telnyx_rtc\.invite/);
  expect(all).toMatch(/closed code=1006/);
  expect(all).not.toMatch(/ping/);
  expect(all).not.toMatch(/SECRET|voice_sdk_id|15551234567/);
  expect(ws.sent).toHaveLength(1); // the frame still goes out untouched
});

it('shows a refused login as an error verdict', () => {
  expect(frameInfo(JSON.stringify({ id: '7', error: { code: -32000, message: 'Login incorrect' } }))).toEqual({ method: '', id: '7', verdict: 'error -32000' });
  expect(frameInfo('not json')).toEqual({ method: '', id: '', verdict: '' });
});

it('is a no-op without a WebSocket, and installs once', () => {
  expect(installSocketTrace({} as any, () => undefined)).toBe(false);
  const g: any = { WebSocket: FakeWS };
  expect(installSocketTrace(g, () => undefined)).toBe(true);
  expect(installSocketTrace(g, () => undefined)).toBe(false);
});

it('stops logging one noisy socket after a cap', () => {
  const g: any = { WebSocket: FakeWS };
  const lines: string[] = [];
  installSocketTrace(g, (s) => lines.push(s));
  const ws = new g.WebSocket('wss://rtc.telnyx.com');
  for (let i = 0; i < 100; i++) ws.emit('message', { data: JSON.stringify({ method: 'telnyx_rtc.event' }) });
  expect(lines.length).toBeLessThanOrEqual(40);
});

it('shows the NAMES of the login flags a wake-up login sends, never their values', () => {
  const g: any = { WebSocket: FakeWS };
  const lines: string[] = [];
  installSocketTrace(g, (x) => lines.push(x));
  const ws = new g.WebSocket('wss://rtc.telnyx.com');
  ws.send(JSON.stringify({ id: '1', method: 'login', params: { login_token: 'SECRET-TOKEN', attach_call: true, from_push: true, sessid: 'SECRET-SESS', userVariables: { push_device_token: 'SECRET-FCM' } } }));
  const all = lines.join('\n');
  expect(all).toMatch(/-> login params:login_token,attach_call,from_push,sessid,userVariables vars:push_device_token/);
  expect(all).not.toMatch(/SECRET/);
});
