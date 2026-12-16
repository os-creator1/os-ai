'use strict';

// Run with: node --test tests/Js/softphone-inbound.test.js
// Deterministic harness: the real public/js/crm/mg-softphone.js runs in a vm sandbox with a minimal fake DOM, a fake
// Telnyx SDK and a scripted fetch. No network, no browser.

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SOURCE = fs.readFileSync(path.join(__dirname, '../../public/js/crm/mg-softphone.js'), 'utf8');
const tick = () => new Promise((resolve) => setImmediate(resolve));

function element(attrs) {
  const a = Object.assign({}, attrs);
  const classes = new Set();
  const children = new Map();
  return {
    hidden: false, textContent: '', disabled: false,
    classList: { add: (c) => classes.add(c), remove: (c) => classes.delete(c), contains: (c) => classes.has(c), toggle: (c, on) => (on ? classes.add(c) : classes.delete(c)) },
    getAttribute: (k) => (k in a ? a[k] : null),
    setAttribute: (k, v) => { a[k] = String(v); },
    handlers: {},
    addEventListener(type, fn) { (this.handlers[type] = this.handlers[type] || []).push(fn); },
    click() { (this.handlers.click || []).forEach((f) => f({})); },
    querySelectorAll: () => [],
    querySelector(sel) { if (!children.has(sel)) { children.set(sel, element()); } return children.get(sel); },
  };
}

function boot() {
  const cfg = {
    csrf: 'x', contactUid: null, contactLabel: '', contactPhone: '', contactInitials: '#',
    sessionUrl: '/session', placeUrl: '/place', statusUrl: '/status/__CALL__', hangupUrl: '/hangup/__CALL__',
    inbound: { presenceUrl: '/presence', incomingUrl: '/incoming', answerUrl: '/answer/__CALL__', declineUrl: '/decline/__CALL__' },
  };
  const root = element({ 'data-config': JSON.stringify(cfg), 'data-state': 'idle' });
  const incomingQueue = []; // each GET /incoming pops one scripted responder
  const clients = [];
  const requests = []; // every fetch the script made: [method, url]
  const bodies = [];   // [url, parsed JSON body] for requests that carried one
  let sessionSeq = 0;
  const state = { mic: null, presence: [], session: null }; // test hooks: replaces getUserMedia; scripted /presence answers
  const timers = []; // every timer the page set: { f, ms, kind, done, cleared } so tests can fire them deterministically

  function FakeRTC() {
    this.handlers = {};
    clients.push(this);
  }
  FakeRTC.prototype.on = function (evt, fn) { (this.handlers[evt] = this.handlers[evt] || []).push(fn); };
  FakeRTC.prototype.connect = function () { setTimeout(() => (this.handlers['telnyx.ready'] || []).forEach((f) => f()), 0); };
  FakeRTC.prototype.disconnect = function () { this.disconnected = true; };
  FakeRTC.prototype.emit = function (call) { (this.handlers['telnyx.notification'] || []).forEach((f) => f({ type: 'callUpdate', call })); };

  const respond = (data, ok = true, status = 200) => Promise.resolve({ ok, status, json: () => Promise.resolve(data) });
  const sandbox = {
    document: {
      getElementById: (id) => (id === 'mg-softphone' ? root : element()),
      querySelector: () => element(), querySelectorAll: () => [], addEventListener() {},
    },
    window: { TelnyxWebRTC: { TelnyxRTC: FakeRTC }, addEventListener() {} },
    navigator: { mediaDevices: { getUserMedia: () => (state.mic ? state.mic() : Promise.resolve({ getTracks: () => [] })) } },
    fetch: (url, options) => {
      requests.push([(options && options.method) || 'GET', url]);
      if (options && options.body) { bodies.push([url, JSON.parse(options.body)]); }
      if (url === '/session') { return state.session ? state.session() : respond({ data: { login_token: 'a.b.c', session_id: 'sess-' + (++sessionSeq) } }); }
      if (url === '/presence') { return state.presence.length ? state.presence.shift()() : respond({ data: { available: true } }); }
      if (url === '/incoming') { return (incomingQueue.shift() || (() => respond({ data: [] })))(); }
      return respond({});
    },
    setTimeout: (f, ms) => {
      const rec = { f, ms, kind: 'timeout', done: false, cleared: false };
      rec.handle = setTimeout(() => { if (!rec.done) { rec.done = true; f(); } }, ms); rec.handle.unref(); rec.handle.rec = rec; timers.push(rec);
      return rec.handle;
    },
    setInterval: (f, ms) => {
      const rec = { f, ms, kind: 'interval', done: false, cleared: false };
      rec.handle = setInterval(f, ms); rec.handle.unref(); rec.handle.rec = rec; timers.push(rec);
      return rec.handle;
    },
    clearTimeout: (h) => { if (h && h.rec) { h.rec.cleared = true; } clearTimeout(h); },
    clearInterval: (h) => { if (h && h.rec) { h.rec.cleared = true; } clearInterval(h); },
    console, Promise, JSON, Date, Math, encodeURIComponent, Array, Object, String, RegExp, Error,
  };
  sandbox.window.crypto = undefined;
  vm.runInNewContext(SOURCE, sandbox);

  const sdkCall = () => ({ state: 'ringing', hangups: 0, hangup() { this.hangups++; this.state = 'hangup'; }, answer() {} });
  const nameOf = () => root.querySelector('[data-role="softphone-name"]').textContent;

  const click = (role) => root.querySelector('[data-role="' + role + '"]').click();
  const live = (kind, minMs) => timers.filter((t) => t.kind === kind && !t.cleared && !t.done && t.ms >= (minMs || 0));
  return { root, clients, incomingQueue, sdkCall, nameOf, respond, requests, bodies, state, click, timers, live };
}

test('an early caller hangup during identification frees the slot, and a stale answer never reopens the call', async () => {
  const h = boot();
  await tick(); await tick(); await tick();
  assert.equal(h.clients.length, 1, 'the page registered one shared client');
  const rtc = h.clients[0];

  // Ring 1: the identification request is slow (held open).
  let releaseFirst;
  h.incomingQueue.push(() => new Promise((resolve) => { releaseFirst = () => resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: [{ id: 'old-call', caller: { name: 'Stale Caller', number: '+1 (415) 555-0000' } }] }) }); }));
  const first = h.sdkCall();
  rtc.emit(first);
  await tick();

  // The caller hangs up before the server answered.
  first.state = 'hangup';
  rtc.emit(first);
  await tick();

  // Ring 2 arrives and is identified normally: the busy flag must not have stuck.
  h.incomingQueue.push(() => h.respond({ data: [{ id: 'new-call', caller: { name: 'New Caller', number: '+1 (415) 555-1111' } }] }));
  const second = h.sdkCall();
  rtc.emit(second);
  await tick(); await tick();

  assert.equal(second.hangups, 0, 'the second ring was not rejected as busy');
  assert.equal(h.root.getAttribute('data-state'), 'incoming');
  assert.equal(h.nameOf(), 'New Caller');

  // The late response for the ended ring must be ignored.
  releaseFirst();
  await tick(); await tick();
  assert.equal(h.nameOf(), 'New Caller', 'a stale response did not replace the live call');
  assert.equal(h.root.getAttribute('data-state'), 'incoming');
});

test('an ended ring whose late response arrives alone does not open a popup', async () => {
  const h = boot();
  await tick(); await tick(); await tick();
  const rtc = h.clients[0];

  let release;
  h.incomingQueue.push(() => new Promise((resolve) => { release = () => resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: [{ id: 'gone', caller: { name: 'Gone', number: '' } }] }) }); }));
  const call = h.sdkCall();
  rtc.emit(call);
  await tick();
  call.state = 'hangup';
  rtc.emit(call);
  await tick();
  release();
  await tick(); await tick();

  assert.notEqual(h.root.getAttribute('data-state'), 'incoming');
});

function ringAndIdentify(h, rtc, id, name) {
  h.incomingQueue.push(() => h.respond({ data: [{ id, caller: { name, number: '+1 (415) 555-0000' } }] }));
  const call = h.sdkCall();
  rtc.emit(call);
  return call;
}

test('a stale microphone rejection for an ended call cannot decline or hang up the next call', async () => {
  const h = boot();
  await tick(); await tick(); await tick();
  const rtc = h.clients[0];

  const callA = ringAndIdentify(h, rtc, 'call-a', 'Caller A');
  await tick(); await tick();
  assert.equal(h.nameOf(), 'Caller A');

  // Answer A: the microphone prompt stays pending.
  let rejectMic;
  h.state.mic = () => new Promise((resolve, reject) => { rejectMic = reject; });
  h.click('softphone-answer');
  await tick();

  // A ends (caller hung up) and its popup is dismissed; then B rings and is identified.
  callA.state = 'hangup';
  rtc.emit(callA);
  h.incomingQueue.length = 0;
  await tick(); await tick(); await tick();
  const callB = ringAndIdentify(h, rtc, 'call-b', 'Caller B');
  await tick(); await tick();
  assert.equal(h.nameOf(), 'Caller B');
  assert.equal(h.root.getAttribute('data-state'), 'incoming');
  const before = h.requests.length;

  // A's microphone request now rejects, late.
  rejectMic({ name: 'NotAllowedError' });
  await tick(); await tick(); await tick();

  const after = h.requests.slice(before).map((r) => r.join(' '));
  assert.deepEqual(after.filter((r) => /decline|hangup/.test(r)), [], 'nothing was declined or hung up');
  assert.equal(callB.hangups, 0, "B's ringing leg was not hung up");
  assert.equal(h.root.getAttribute('data-state'), 'incoming', "B's popup is intact");
  assert.equal(h.nameOf(), 'Caller B');
});

test('a genuine microphone refusal on the current call still declines it and reports the problem', async () => {
  const h = boot();
  await tick(); await tick(); await tick();
  const rtc = h.clients[0];

  const call = ringAndIdentify(h, rtc, 'call-c', 'Caller C');
  await tick(); await tick();
  h.state.mic = () => Promise.reject({ name: 'NotAllowedError' });
  h.click('softphone-answer');
  await tick(); await tick(); await tick();

  assert.ok(h.requests.some((r) => r[0] === 'POST' && r[1] === '/decline/call-c'), 'the call was declined on the server');
  assert.equal(call.hangups, 1, 'the ringing leg was hung up');
  assert.equal(h.root.getAttribute('data-state'), 'failed');
  assert.match(h.root.querySelector('[data-role="softphone-detail"]').textContent, /Microphone access was blocked/);
});

test('Cancel while the microphone prompt is pending declines the ringing leg, frees the slot and ignores the late prompt result', async () => {
  const h = boot();
  await tick(); await tick(); await tick();
  const rtc = h.clients[0];

  const callA = ringAndIdentify(h, rtc, 'call-a', 'Caller A');
  await tick(); await tick();
  let resolveMic;
  h.state.mic = () => new Promise((resolve) => { resolveMic = resolve; });
  h.click('softphone-answer');
  await tick();
  assert.equal(h.root.getAttribute('data-state'), 'connecting');

  h.click('softphone-hangup'); // Cancel
  await tick(); await tick();

  const urls = h.requests.map((r) => r.join(' '));
  assert.ok(urls.includes('POST /decline/call-a'), 'the unclaimed call was declined, not hung up through the server hangup endpoint');
  assert.ok(!urls.some((u) => u.startsWith('POST /hangup/')), 'the server hangup endpoint was not used');
  assert.equal(callA.hangups, 1, 'the pending ringing leg was released');

  // The next incoming call is handled normally.
  h.state.mic = null;
  const callB = ringAndIdentify(h, rtc, 'call-b', 'Caller B');
  await tick(); await tick();
  assert.equal(h.root.getAttribute('data-state'), 'incoming');
  assert.equal(h.nameOf(), 'Caller B');
  const before = h.requests.length;

  // A's microphone prompt finally resolves: it must not claim, answer or otherwise touch B.
  resolveMic({ getTracks: () => [] });
  await tick(); await tick(); await tick();
  // The shared session's own background presence heartbeat is not a request on B's behalf (it can land in this window).
  assert.deepEqual(h.requests.slice(before).filter((r) => r[1] !== '/presence'), [], 'no request was made on B\'s behalf');
  assert.equal(callB.hangups, 0);
  assert.equal(h.root.getAttribute('data-state'), 'incoming');
  assert.equal(h.nameOf(), 'Caller B');
});

// ---------------------------------------------------------------------------------------------------------------------
// The page's shared session follows the account the SERVER routes this Business to (platform <-> agency BYO Telnyx).
// The backend answers a presence heartbeat for a session on the wrong account with 409 browser_session_required.

const stale409 = (h) => () => h.respond({ error: { code: 'browser_session_required', message: 'Start a calling session first.' } }, false, 409);
const heartbeatNow = async (h) => { h.live('interval')[0].f(); await settle(); };
const settle = async () => { for (let i = 0; i < 4; i++) { await new Promise((resolve) => setTimeout(resolve, 4)); await tick(); } };
const posts = (h, url) => h.requests.filter((r) => r[0] === 'POST' && r[1] === url).length;
const fire = (rec) => { rec.done = true; rec.f(); };

test('a 409 browser_session_required re-establishes the shared session on the current account without a reload (platform -> BYO -> platform)', async () => {
  const h = boot();
  await settle();
  assert.equal(h.clients.length, 1);
  assert.equal(posts(h, '/session'), 1);

  // platform -> BYO: the server now routes to the agency account, so the old platform-signed session is stale.
  h.state.presence.push(stale409(h));
  await heartbeatNow(h);
  await settle();
  assert.equal(h.clients.length, 2, 'a new session was started');
  assert.equal(h.clients[0].disconnected, true, 'the stale client was torn down');
  assert.equal(posts(h, '/session'), 2);
  assert.ok(h.requests.filter((r) => r[1] === '/presence').length >= 2, 'the new session advertised presence');

  // BYO -> platform (or a WebRTC connection change): the same thing again, still without a reload.
  h.state.presence.push(stale409(h));
  await heartbeatNow(h);
  await settle();
  assert.equal(h.clients.length, 3);
  assert.equal(h.clients[1].disconnected, true);
  assert.equal(h.clients[2].disconnected, undefined, 'the current client stays connected');

  // No duplicate timers: exactly one live heartbeat interval and one pending renewal, and no reconnect left pending.
  assert.equal(h.live('interval').length, 1, 'one heartbeat timer');
  assert.equal(h.live('timeout', 40 * 60 * 1000).length, 1, 'one token-renewal timer');
  assert.equal(h.live('timeout', 1000).filter((t) => t.ms < 40 * 60 * 1000).length, 0, 'no reconnect left pending');
});

test('overlapping 409 heartbeats start exactly one reconnect', async () => {
  const h = boot();
  await settle();
  h.state.presence.push(stale409(h), stale409(h));
  const beat = h.live('interval')[0].f;
  beat(); beat();
  await settle();
  assert.equal(h.clients.length, 2, 'one replacement session, not two');
  assert.equal(posts(h, '/session'), 2);
});

test('a session that is stale again right after reconnecting backs off instead of looping', async () => {
  const h = boot();
  await settle();
  // The first heartbeat of the replacement session is also refused (the server is still switching).
  h.state.presence.push(stale409(h), stale409(h));
  await heartbeatNow(h);
  await settle();
  assert.equal(h.clients.length, 2, 'first replacement happened at once');

  const pending = h.live('timeout', 1000).filter((t) => t.ms < 40 * 60 * 1000);
  assert.equal(pending.length, 1, 'the next reconnect is scheduled, not run in a tight loop');
  assert.ok(pending[0].ms >= 2000, 'with a back-off delay');
  assert.equal(h.clients.length, 2, 'nothing else started yet');

  fire(pending[0]);
  await settle();
  assert.equal(h.clients.length, 3, 'and it recovers when the server answers normally');
  assert.equal(h.live('interval').length, 1);
});

test('a stale session is never interrupted mid-call; it is replaced after the call ends', async () => {
  const h = boot();
  await settle();
  const rtc = h.clients[0];

  const call = ringAndIdentify(h, rtc, 'live-call', 'Caller');
  await settle();
  assert.equal(h.root.getAttribute('data-state'), 'incoming');

  h.state.presence.push(stale409(h));
  await heartbeatNow(h);
  await settle();
  assert.equal(h.clients.length, 1, 'no new session while a call is being handled');
  assert.notEqual(rtc.disconnected, true, 'the call\'s client was not torn down');
  assert.equal(call.hangups, 0, 'the call was not interrupted');

  // The call ends; the deferred reconnect then runs.
  call.state = 'hangup';
  rtc.emit(call);
  await settle();
  const waiting = h.live('timeout', 1000).filter((t) => t.ms < 40 * 60 * 1000);
  assert.equal(waiting.length, 1, 'exactly one reconnect is waiting');
  fire(waiting[0]);
  await settle();
  assert.equal(h.clients.length, 2, 'reconnected after the call');
  assert.equal(rtc.disconnected, true);
});

test('an outbound Call never reuses a known-stale shared client', async () => {
  const h = boot();
  await settle();
  const stale = h.clients[0];

  // The replacement session is slow to come up (the first /session request is held), so the page sits in the stale window.
  h.state.session = () => { h.state.session = null; return new Promise(() => {}); };
  h.state.presence.push(stale409(h));
  await heartbeatNow(h);
  assert.equal(stale.disconnected, true, 'the stale client is gone');
  assert.equal(posts(h, '/session'), 2, 'the reconnect is waiting for its session');

  h.click('softphone-again'); // Call
  await settle();
  assert.equal(posts(h, '/session'), 3, 'the call asked the server for its own fresh session on the current account');
  assert.equal(h.clients.length, 2);
  assert.notEqual(h.clients[1], stale, 'the call did not run on the stale client');
});

test('every heartbeat carries this tab\'s own session id, and a replacement session uses its new id', async () => {
  const h = boot();
  await settle();
  const ids = () => h.bodies.filter((b) => b[0] === '/presence').map((b) => b[1].session_id);
  assert.deepEqual(ids(), ['sess-1'], 'the first heartbeat proves the first session');

  h.state.presence.push(stale409(h));
  await heartbeatNow(h);
  await settle();
  assert.equal(h.clients.length, 2);
  assert.deepEqual(ids(), ['sess-1', 'sess-1', 'sess-2'], 'the stale session was refused, then the new session proved itself with its own id');

  await heartbeatNow(h);
  assert.equal(ids()[ids().length - 1], 'sess-2', 'later heartbeats keep using the current session id');
});

test('an invitation this page does not own is never rejected (a pre-answer hangup is USER_BUSY for the shared leg)', async () => {
  const h = boot();
  await tick(); await tick(); await tick();
  const rtc = h.clients[0];
  // The server says nothing rings this person: it is another client's own call (e.g. their outbound staff leg).
  const foreign = h.sdkCall();
  rtc.emit(foreign);
  for (let i = 0; i < 6; i++) { await tick(); }
  await new Promise((r) => setTimeout(r, 3300));
  assert.equal(foreign.hangups, 0, 'the foreign invitation was left alone');
  // While busy handling one ring, a second invitation is ignored too, not rejected.
  h.incomingQueue.push(() => h.respond({ data: [{ id: 'c1', caller: { name: 'A', number: '+1 (415) 555-0000' } }] }));
  const first = h.sdkCall(); rtc.emit(first); await tick(); await tick();
  const second = h.sdkCall(); rtc.emit(second); await tick(); await tick();
  assert.equal(second.hangups, 0, 'the second invitation was ignored, not rejected');
  assert.equal(first.hangups, 0);
});

test('a failed placement shows the real reason, not "Something went wrong"', async () => {
  const src = require('node:fs').readFileSync(require('node:path').join(__dirname, '../../public/js/crm/mg-softphone.js'), 'utf8');
  assert.ok(src.includes('function describe(r)'), 'status-aware error mapping exists');
  assert.ok(!/friendly: say\(r/.test(src), 'start errors go through the status-aware mapper');
  assert.match(src, /status === 403/);
  assert.match(src, /status >= 500/);
});
