// Regression: asynchronous snippet results are bound to the conversation and draft that requested them.
// Plain `node --test` + Playwright's Chromium against the real public/js/snippets/{core,composer}.js,
// with window.fetch replaced by hand-released deferreds so the ordering is deterministic (no timers, no network).
const test = require('node:test');
const assert = require('node:assert');
const path = require('node:path');

let chromium = null;
try { ({ chromium } = require('playwright')); } catch (e) { /* skipped below */ }

const root = path.resolve(__dirname, '..', '..');
const HTML = `<!doctype html><html><body>
<input type="hidden" class="chat_id" value="A">
<a data-role="contact-panel-profile" href="#"></a>
<form class="chat-app-form"><div class="input-group form-send-message"><span class="input-group-text"></span>
<textarea id="message" class="form-control message"></textarea></div><button type="button" class="send">Send</button></form>
</body></html>`;

const snippetRow = (name, text) => ({ uid: 'sn-' + name, name, shortcut: name.toLowerCase(), preview: { text, complete: true, unresolved: [], segments: [{ t: 'text', v: text }] } });

test('stale snippet responses never touch another chat, an older booking choice, or typed text', { skip: !chromium && 'playwright is not installed' }, async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        await page.setContent(HTML);
        await page.evaluate(() => {
            window.__pending = []; // { url, method, resolve }
            window.MG_SNIPPETS = { list: '/c/__UID__/snippets', render: '/c/__UID__/snippets/__SNIPPET__/render', csrf: 't' };
            window.fetch = (url, opts) => new Promise((resolve) => {
                window.__pending.push({ url: String(url), method: (opts && opts.method) || 'GET', resolve: (body) => resolve({ status: 200, json: () => Promise.resolve(body) }) });
            });
            // The app switches chats by replacing the textarea with an empty clone and changing .chat_id.
            window.__switchTo = (id) => { const m = document.getElementById('message'); const c = m.cloneNode(true); c.value = ''; m.replaceWith(c); document.querySelector('.chat_id').value = id; };
            window.__release = (match, body) => { const i = window.__pending.findIndex((p) => p.url.includes(match)); const [p] = window.__pending.splice(i, 1); p.resolve(body); };
        });
        await page.addScriptTag({ path: path.join(root, 'public/js/snippets/core.js') });
        await page.addScriptTag({ path: path.join(root, 'public/js/snippets/composer.js') });
        const settle = () => page.evaluate(() => new Promise((r) => setTimeout(r, 30)));
        const val = () => page.evaluate(() => document.getElementById('message').value);

        // --- A: open the picker, its list request is delayed; switch to B and open B's picker; release A's list late.
        await page.click('[data-role="snippets-open"]');
        await settle();
        await page.evaluate(() => window.__switchTo('B'));
        await settle();
        await page.click('[data-role="snippets-open"]'); // closed by the switch -> opens again for B
        await settle();
        await page.evaluate(() => window.__release('/c/B/snippets', { status: 'success', snippets: [{ uid: 'sn-b', name: 'BOnly', shortcut: 'bonly', preview: { text: 'Hi Bea', complete: true, unresolved: [], segments: [{ t: 'text', v: 'Hi Bea' }] } }], manageUrl: '#' }));
        await settle();
        await page.evaluate((row) => window.__release('/c/A/snippets', { status: 'success', snippets: [row], manageUrl: '#' }), snippetRow('AOnly', 'Hi Ann'));
        await settle();
        const picker = await page.evaluate(() => document.querySelector('.mgs-picker').innerText);
        assert.match(picker, /BOnly/);
        assert.doesNotMatch(picker, /AOnly|Hi Ann/, 'A\'s late list must not repaint B\'s picker');
        await page.evaluate(() => document.querySelector('.mgs-picker [data-act="close"]').click());

        // --- A: Insert with the render delayed; switch to B, type B's draft; release A's response.
        await page.evaluate(() => window.__switchTo('A'));
        await settle();
        await page.fill('#message', 'A typed ');
        await page.evaluate(() => window.MGSnippetsComposer.sync());
        await page.click('[data-role="snippets-open"]'); await settle();
        await page.evaluate((row) => window.__release('/c/A/snippets', { status: 'success', snippets: [row], manageUrl: '#' }), snippetRow('AOnly', 'Hi Ann'));
        await settle();
        await page.click('[data-act="insert"]');
        await settle();
        await page.evaluate(() => window.__switchTo('B'));
        await settle();
        await page.fill('#message', 'B draft');
        await page.evaluate(() => window.__release('/render', { status: 'success', snippet: { uid: 'sn-AOnly', name: 'AOnly' }, text: 'Hi {{contact_first_name}} from A', filled: {}, unresolved: [{ token: 'contact_first_name', label: 'First name' }], bookings: [] }));
        await settle();
        assert.strictEqual(await val(), 'B draft', 'A\'s Insert must not land in B\'s draft');
        assert.strictEqual(await page.evaluate(() => document.querySelector('.mgs-resolve') === null || document.querySelector('.mgs-resolve').closest('[hidden]') !== null), true, 'no resolve bar from A on B');
        assert.strictEqual(await page.evaluate(() => document.querySelector('.send').hasAttribute('disabled')), false, 'B can still send');

        // --- Same chat: text typed while Insert is pending is kept.
        await page.evaluate(() => window.__switchTo('A'));
        await settle();
        await page.click('[data-role="snippets-open"]'); await settle();
        await page.evaluate((row) => window.__release('/c/A/snippets', { status: 'success', snippets: [row], manageUrl: '#' }), snippetRow('AOnly', 'Hi Ann'));
        await settle();
        await page.fill('#message', 'Start ');
        await page.click('[data-act="insert"]'); await settle();
        await page.fill('#message', 'Start and typed while waiting');
        await page.evaluate(() => { const t = document.getElementById('message'); t.setSelectionRange(t.value.length, t.value.length); });
        await page.evaluate(() => window.__release('/render', { status: 'success', snippet: { uid: 'sn-AOnly', name: 'AOnly' }, text: '[INSERTED]', filled: {}, unresolved: [], bookings: [{ uid: 'b1', label: 'First' }, { uid: 'b2', label: 'Second' }] }));
        await settle();
        assert.strictEqual(await val(), 'Start and typed while waiting[INSERTED]');

        // --- Booking: an older Refresh answer never overwrites a newer booking choice.
        await page.fill('#message', 'Dep {{deposit_amount}} on {{event_date}}');
        await page.evaluate(() => window.MGSnippetsComposer.sync());
        await settle();
        const hasSelect = await page.evaluate(() => !!document.querySelector('[data-role="mgs-booking"] select'));
        assert.strictEqual(hasSelect, true, 'booking select is offered while a booking is ambiguous');
        await page.selectOption('[data-role="mgs-booking"] select', 'b1'); await settle();
        await page.selectOption('[data-role="mgs-booking"] select', 'b2'); await settle();
        const renders = await page.evaluate(() => window.__pending.filter((p) => p.url.includes('/render')).length);
        assert.strictEqual(renders, 2, 'one Refresh per choice is pending');
        const answer = (booking, filled) => ({ status: 'success', snippet: { uid: 'sn-AOnly', name: 'AOnly' }, text: '', filled, unresolved: [], bookings: [{ uid: 'b1', label: 'First' }, { uid: 'b2', label: 'Second' }], booking: { uid: booking } });
        await page.evaluate((r) => window.__pending[1].resolve(r), answer('b2', { event_date: '2 Feb' })); // newer answers first
        await settle();
        await page.evaluate((r) => window.__pending[0].resolve(r), answer('b1', { deposit_amount: '$999' })); // older answer arrives late
        await settle();
        const final = await val();
        assert.match(final, /2 Feb/);
        assert.doesNotMatch(final, /\$999/, 'the older booking\'s answer was ignored');
    } finally {
        await browser.close();
    }
});
