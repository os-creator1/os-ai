// Fixture: runs the real free-website.js in a minimal DOM stub and a mocked scheduler "pb:confirmed" callback.
// Usage: node tests/Js/free-website-schedule.fixture.js   (prints PASS lines, exits 1 on failure)
const fs = require('fs'), vm = require('vm'), path = require('path');
const src = fs.readFileSync(path.join(__dirname, '../../public/marketing/js/free-website.js'), 'utf8');
function run(pathname, stored) {
  const calls = [], ls = {}, store = Object.assign({}, stored || {});
  const el = () => ({ hidden: false, textContent: '', classList: { toggle() {} }, setAttribute() {}, getAttribute: () => null, addEventListener() {}, querySelectorAll: () => [], querySelector: () => el(), elements: {}, focus() {}, scrollIntoView() {} });
  const card = Object.assign(el(), { querySelectorAll: s => s === '[data-view]' ? [Object.assign(el(), { getAttribute: () => 'form' })] : [], getAttribute: a => ({ 'data-thanks': '0', 'data-tags': '{}' }[a] || null) });
  card.querySelector = () => el();
  const listeners = {};
  const document = { getElementById: id => id === 'request' ? card : null, querySelector: () => null, querySelectorAll: () => [], addEventListener: (t, f) => { listeners[t] = f; } };
  const sandbox = { document, location: { pathname, assign() {}, replace() {} }, history: {}, window: null, sessionStorage: { getItem: k => store[k] || null, setItem: (k, v) => { store[k] = v; }, removeItem() {} }, requestAnimationFrame() {}, setTimeout() {}, console };
  sandbox.window = Object.assign(sandbox, { fbq: (...a) => calls.push(a), addEventListener() {}, crypto: { randomUUID: () => 'k'.repeat(20) } });
  vm.createContext(sandbox); vm.runInContext(src, sandbox);
  return { calls, fire: d => listeners['pb:confirmed']({ detail: d }), listeners };
}
let bad = 0; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) bad++; };
let r = run('/website');
ok(r.calls.length === 0, 'loading/opening the page fires no conversion event');
ok(typeof r.listeners['pb:confirmed'] === 'function', 'page listens for the scheduler confirmation');
const S = '2026-12-10T15:00:00Z', A = 'a'.repeat(32), B = 'b'.repeat(32);
r.fire({ ref: A, start: S });
ok(r.calls.length === 1 && r.calls[0][0] === 'track' && r.calls[0][1] === 'Schedule' && r.calls[0][3].eventID === 'schedule_' + A, 'booking A fires one Schedule with an opaque, stable eventID');
r.fire({ ref: A, start: S }); r.fire({ ref: A, start: S });
ok(r.calls.length === 1, 'replaying booking A adds nothing');
r.fire({ ref: B, start: S });
ok(r.calls.length === 2 && r.calls[1][3].eventID === 'schedule_' + B && r.calls[1][3].eventID !== r.calls[0][3].eventID, 'distinct booking B at the SAME start counts once with its own eventID');
r.fire({ ref: B, start: S });
ok(r.calls.length === 2, 'replaying booking B adds nothing');
r.fire({ start: S }); r.fire({ ref: 'not-a-ref', start: S });
ok(r.calls.length === 2, 'a confirmation with no valid ref sends nothing (never merges bookings by start time)');
ok(!r.calls.some(c => c[1] === 'Lead') && !JSON.stringify(r.calls).includes('@'), 'a booking never fires Lead and carries no personal data');
r = run('/photobooth/free-website', { ['mg_free_website_schedule_' + A]: '1' }); r.fire({ ref: A, start: S });
ok(r.calls.length === 0, 'a reload in the same session does not re-fire a counted booking');
process.exit(bad ? 1 : 0);
