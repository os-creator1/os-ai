// Regression: the "Notify your team" step editor (resources/js/automations/workflow-builder/notify-editor.js).
// Plain `node --test` + Playwright's Chromium, importing the real ES module over a throwaway local server.
// No network, no notification is sent: it only drives the editor's own DOM.
const test = require('node:test');
const assert = require('node:assert');
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');

let chromium = null;
try { ({ chromium } = require('playwright')); } catch (e) { /* skipped below */ }

const root = path.resolve(__dirname, '..', '..', 'resources', 'js', 'automations', 'workflow-builder');
const HTML = `<!doctype html><html><head><style>[data-role="wf-notify-text"]{white-space:pre-wrap;min-height:40px}</style></head><body><form id="f"><div data-role="wf-notify">
<span data-role="wf-message-counter"></span>
<div contenteditable="true" data-role="wf-notify-text"></div>
<textarea data-field="message"></textarea>
<button type="button" data-merge-insert="{{contact.first_name}}">First name</button>
<button type="button" data-merge-insert="{{contact.last_name}}">Last name</button>
<div data-merge-picker data-extra='["{{contact.old_field}}"]'></div>
<div data-role="wf-notify-formats"></div>
<div data-role="wf-notify-preview"><span data-role="wf-notify-preview-meta"></span><b data-role="wf-notify-preview-title"></b><span data-role="wf-notify-preview-body"></span></div>
<label class="wf-notify__channel"><input type="checkbox" data-role="wf-staff-channel" value="in_app"></label>
<label class="wf-notify__channel"><input type="checkbox" data-role="wf-staff-channel" value="email"></label>
<label class="wf-notify__channel"><input type="checkbox" data-role="wf-staff-channel" value="sms"></label>
<p data-role="wf-notify-sms-note" hidden></p>
<div data-role="wf-staff-list"></div><p data-role="wf-staff-empty" hidden></p><p data-role="wf-staff-default" hidden></p><p data-role="wf-staff-orphans" hidden></p>
</div></form></body></html>`;

function serve() {
    const server = http.createServer((req, res) => {
        if (req.url === '/') { res.setHeader('content-type', 'text/html'); return res.end(HTML); }
        const file = path.join(root, path.basename(req.url));
        if (!fs.existsSync(file)) { res.statusCode = 404; return res.end(); }
        res.setHeader('content-type', 'application/javascript');
        res.end(fs.readFileSync(file));
    });
    return new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve(server)));
}

const STAFF = [
    { id: 1, name: 'Vision Memories', role: 'Owner', has_mobile: false, has_email: true, add_number_url: '/account' },
    { id: 2, name: 'Avery Stone', role: 'Staff', has_mobile: true, has_email: false, add_number_url: null },
];

async function withEditor(config, fn) {
    const server = await serve();
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        await page.goto(`http://127.0.0.1:${server.address().port}/`);
        await page.evaluate(async ({ config, staff }) => {
            const m = await import('/notify-editor.js');
            window.__m = m;
            const formEl = document.getElementById('f');
            document.querySelector('[data-field="message"]').value = config.message || '';
            window.__ed = m.mountNotifyEditor({ formEl, node: { config }, catalogs: { staff, businessName: 'Snap Booth Co', workflowName: 'New inquiry follow-up' } });
        }, { config, staff: STAFF });
        await fn(page);
    } finally {
        await browser.close();
        server.close();
    }
}

const skip = !chromium && 'playwright is not installed';
const stored = (page) => page.$eval('[data-field="message"]', (e) => e.value);

test('the canvas summary names the channels and people', { skip }, async () => {
    await withEditor({}, async (page) => {
        const out = await page.evaluate(() => [
            window.__m.channelSummary({ channels: ['in_app', 'email', 'sms'], recipients: [1] }),
            window.__m.channelSummary({ channels: ['email'], recipients: [1, 2] }),
            window.__m.channelSummary({ channels: ['sms', 'in_app'], recipients: [1, 99] }, [1, 2]),
        ]);
        assert.deepStrictEqual(out, ['In-app, email, text · 1 person', 'Email · 2 people', 'In-app, text · 1 person']);
    });
});

test('a saved message reopens as chips and round-trips unchanged, including unknown and legacy tokens', { skip }, async () => {
    const message = 'Call {{contact.first_name}} re {{contact.mystery}} and {first_name} {{ contact.last_name }}.';
    await withEditor({ message }, async (page) => {
        assert.deepStrictEqual(await page.$$eval('.wf-var', (e) => e.map((x) => x.dataset.token)), ['{{contact.first_name}}', '{{contact.mystery}}', '{{ contact.last_name }}']);
        assert.strictEqual(await page.$eval('.wf-var.is-unknown', (e) => e.dataset.token), '{{contact.mystery}}');
        // An edit elsewhere in the text leaves every token's saved spelling alone.
        await page.click('[data-role="wf-notify-text"]');
        await page.keyboard.press('Control+End');
        await page.keyboard.type(' Ok');
        assert.strictEqual(await stored(page), message + ' Ok');
    });
});

test('Insert field puts the token at the caret and Backspace removes the whole chip', { skip }, async () => {
    await withEditor({ message: 'Hi ' }, async (page) => {
        await page.click('[data-role="wf-notify-text"]');
        await page.keyboard.press('Control+End');
        await page.click('[data-merge-insert="{{contact.first_name}}"]');
        await page.keyboard.type('!');
        assert.strictEqual(await stored(page), 'Hi {{contact.first_name}}!');
        await page.keyboard.press('ArrowLeft');
        await page.keyboard.press('Backspace');
        assert.strictEqual(await stored(page), 'Hi !');
    });
});

test('the message can never pass the 255-character limit', { skip }, async () => {
    await withEditor({}, async (page) => {
        await page.click('[data-role="wf-notify-text"]');
        await page.keyboard.type('x'.repeat(300));
        assert.strictEqual((await stored(page)).length, 255);
        // A chip that would not fit is refused rather than truncated.
        await page.click('[data-merge-insert="{{contact.first_name}}"]');
        assert.strictEqual((await stored(page)).length, 255);
    });
});

test('text that arrives past the limit without beforeinput (composition keyboards) is refused', { skip }, async () => {
    await withEditor({}, async (page) => {
        await page.evaluate(() => {
            const ed = document.querySelector('[data-role="wf-notify-text"]');
            ed.appendChild(document.createTextNode('y'.repeat(400)));
            ed.dispatchEvent(new Event('input', { bubbles: true }));
        });
        assert.strictEqual(await stored(page), '');
    });
});

test('the preview resolves exactly the legacy single-brace tags the runtime does', { skip }, async () => {
    await withEditor({ message: 'A {first_name} {company} {business_name} {full_name} {{first_name}}' }, async (page) => {
        assert.strictEqual(
            await page.$eval('[data-role="wf-notify-preview-title"]', (e) => e.textContent),
            'A Sam Rivera Events Snap Booth Co {full_name}',
        );
    });
});

test('overflow from a composition keyboard refuses the typed character, not the end of the message', { skip }, async () => {
    await withEditor({ message: 'a'.repeat(254) + 'Z' }, async (page) => {
        await page.evaluate(() => {
            const ed = document.querySelector('[data-role="wf-notify-text"]');
            const t = ed.firstChild;
            t.nodeValue = t.nodeValue.slice(0, 10) + 'Q' + t.nodeValue.slice(10);
            ed.dispatchEvent(new Event('input', { bubbles: true }));
        });
        assert.strictEqual(await stored(page), 'a'.repeat(254) + 'Z');
    });
});

test('one Backspace after a chip removes it, and an emptied editor counts as empty', { skip }, async () => {
    await withEditor({ message: '' }, async (page) => {
        await page.click('[data-role="wf-notify-text"]');
        await page.click('[data-merge-insert="{{contact.first_name}}"]');
        await page.keyboard.press('Backspace');
        assert.strictEqual(await stored(page), '');
        await page.keyboard.type('hi');
        await page.keyboard.press('Control+A');
        await page.keyboard.press('Delete');
        assert.strictEqual(await stored(page), '');
    });
});

test('a recipient who cannot get a chosen channel is warned, never removed or switched off', { skip }, async () => {
    await withEditor({}, async (page) => {
        await page.check('[data-role="wf-staff-member"][value="1"]');
        await page.check('[data-role="wf-staff-member"][value="2"]');
        await page.check('[data-role="wf-staff-channel"][value="sms"]', { force: true });
        await page.check('[data-role="wf-staff-channel"][value="email"]', { force: true });
        const warnings = await page.$$eval('[data-role="wf-staff-missing"]', (e) => e.map((x) => x.textContent));
        assert.strictEqual(warnings.length, 2);
        assert.match(warnings[0], /No mobile number, so texts can't reach them\.Add number/);
        assert.match(warnings[1], /No email address, so emails can't reach them\./);
        assert.strictEqual(await page.$eval('[data-role="wf-staff-missing"] a', (a) => a.getAttribute('href')), '/account');
        assert.deepStrictEqual(await page.$$eval('[data-role="wf-staff-member"]:checked', (e) => e.map((x) => x.value)), ['1', '2']);
        assert.deepStrictEqual(await page.$$eval('[data-role="wf-staff-channel"]:checked', (e) => e.map((x) => x.value)), ['email', 'sms']);
    });
});

test('the preview mirrors the delivered alert body and stays on sample data', { skip }, async () => {
    await withEditor({ message: 'Call {{contact.first_name}} now.', staff_alert: { recipients: [1], channels: ['in_app', 'sms'] } }, async (page) => {
        assert.strictEqual(await page.$eval('[data-role="wf-notify-preview-title"]', (e) => e.textContent), 'Call Sam now.');
        assert.strictEqual(
            await page.$eval('[data-role="wf-notify-preview-body"]', (e) => e.innerText),
            'Business: Snap Booth Co\nLead: Sam Rivera\nPhone: +14155550142\nEmail: sam@example.com\nEvent date: 13 Jun 2026\nEvent type: Wedding',
        );
        assert.strictEqual(await page.$$eval('[data-role="wf-notify-formats"] button', (e) => e.map((x) => x.textContent).join()), 'In-app,Text');
    });
});

test('saved recipients no longer on the team are kept and reported, not dropped', { skip }, async () => {
    await withEditor({ message: 'x', staff_alert: { recipients: [2, 77], channels: ['in_app'] } }, async (page) => {
        assert.deepStrictEqual(await page.evaluate(() => window.__ed.orphans), [77]);
        assert.match(await page.$eval('[data-role="wf-staff-orphans"]', (e) => e.textContent), /1 saved recipient is no longer on this team/);
        // A saved alert naming only departed people is still a staff alert, not the original notification.
        assert.ok(!/Workflow:/.test(await page.$eval('[data-role="wf-notify-preview-body"]', (e) => e.innerText)));
        await page.click('[data-role="wf-staff-orphans-remove"]');
        assert.deepStrictEqual(await page.evaluate(() => window.__ed.orphans), []);
    });
});

// ---- copy / cut / paste keep merge fields as real tokens ------------------------------------------------------------

const MIXED = 'Hi {{contact.first_name}}, call {{contact.last_name}} today.';

// Selects from (node index, offset) to (node index, offset) among the editor's child nodes.
const select = (page, from, to) => page.evaluate(([a, b]) => {
    const ed = document.querySelector('[data-role="wf-notify-text"]');
    ed.focus();
    const r = document.createRange();
    const kids = Array.from(ed.childNodes);
    const at = (i, o, start) => {
        const n = kids[i];
        if (n.nodeType === Node.TEXT_NODE) { start ? r.setStart(n, o) : r.setEnd(n, o); } else { start ? r.setStartBefore(n) : r.setEndAfter(n); }
    };
    at(a[0], a[1], true);
    at(b[0], b[1], false);
    const sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(r);
}, [from, to]);

const clip = (page, type, text) => page.evaluate(([type, text]) => {
    const dt = new DataTransfer();
    if (text !== undefined) { dt.setData('text/plain', text); }
    const ev = new ClipboardEvent(type, { clipboardData: dt, bubbles: true, cancelable: true });
    document.querySelector('[data-role="wf-notify-text"]').dispatchEvent(ev);
    return { text: dt.getData('text/plain'), prevented: ev.defaultPrevented };
}, [type, text]);

test('copying mixed text and several chips puts the canonical tokens on the clipboard', { skip }, async () => {
    await withEditor({ message: MIXED }, async (page) => {
        await select(page, [0, 0], [4, 7]);
        const out = await clip(page, 'copy');
        assert.strictEqual(out.text, MIXED);
        assert.strictEqual(out.prevented, true);
        assert.strictEqual(await stored(page), MIXED, 'copy leaves the message alone');
    });
});

test('a partial selection copies only what is selected, chips as tokens', { skip }, async () => {
    await withEditor({ message: MIXED }, async (page) => {
        // from inside "Hi " through the first chip and ", call "
        await select(page, [0, 1], [2, 7]);
        assert.strictEqual((await clip(page, 'copy')).text, 'i {{contact.first_name}}, call ');
    });
});

test('cut removes the selection, and pasting it back restores editable chips', { skip }, async () => {
    await withEditor({ message: MIXED }, async (page) => {
        await select(page, [1, 0], [2, 7]);
        const cut = await clip(page, 'cut');
        assert.strictEqual(cut.text, '{{contact.first_name}}, call ');
        assert.strictEqual(await stored(page), 'Hi {{contact.last_name}} today.');
        await page.evaluate(() => { const ed = document.querySelector('[data-role="wf-notify-text"]'); ed.focus(); const r = document.createRange(); r.selectNodeContents(ed); r.collapse(false); const s = getSelection(); s.removeAllRanges(); s.addRange(r); });
        await clip(page, 'paste', cut.text);
        assert.strictEqual(await stored(page), 'Hi {{contact.last_name}} today.{{contact.first_name}}, call ');
        assert.deepStrictEqual(await page.$$eval('.wf-var', (e) => e.map((x) => `${x.textContent}|${x.dataset.token}`)), ['Last name|{{contact.last_name}}', 'First name|{{contact.first_name}}']);
    });
});

test('pasting tokens near the limit never leaves a half token and never passes 255', { skip }, async () => {
    await withEditor({ message: 'a'.repeat(230) }, async (page) => {
        await page.evaluate(() => { const ed = document.querySelector('[data-role="wf-notify-text"]'); ed.focus(); const r = document.createRange(); r.selectNodeContents(ed); r.collapse(false); const s = getSelection(); s.removeAllRanges(); s.addRange(r); });
        await clip(page, 'paste', '{{contact.first_name}}{{contact.last_name}}');
        const value = await stored(page);
        assert.ok(value.length <= 255, `length ${value.length}`);
        assert.ok(!/\{\{(?![^{}]*\}\})/.test(value), 'no unterminated token');
        assert.strictEqual(value, 'a'.repeat(230) + '{{contact.first_name}}');
    });
});

// ---- the default (no recipients picked) step is delivered by the original notification --------------------------------

test('with nobody picked the preview shows the original alert: in-app and email, masked contact', { skip }, async () => {
    await withEditor({ message: 'Call {{contact.first_name}} now.' }, async (page) => {
        assert.strictEqual(await page.$$eval('[data-role="wf-notify-formats"] button', (e) => e.map((x) => x.textContent).join()), 'In-app,Email');
        assert.strictEqual(await page.$eval('[data-role="wf-notify-preview-title"]', (e) => e.textContent), 'Call Sam now.');
        assert.strictEqual(
            await page.$eval('[data-role="wf-notify-preview-body"]', (e) => e.innerText),
            'Business: Snap Booth Co\nWorkflow: New inquiry follow-up\nContact: *******0142',
        );
        await page.click('[data-role="wf-notify-formats"] button:nth-child(2)');
        assert.strictEqual(await page.$eval('[data-role="wf-notify-preview-meta"]', (e) => e.textContent), 'Email · subject “Snap Booth Co: New inquiry follow-up”');
        // No lead name, email or full number is promised on this path.
        assert.ok(!/Sam Rivera|sam@example|\+1415/.test(await page.$eval('[data-role="wf-notify-preview"]', (e) => e.innerText.replace('Call Sam now.', ''))));
    });
});

test('picking or clearing a recipient refreshes the preview without any other edit', { skip }, async () => {
    await withEditor({ message: 'x' }, async (page) => {
        await page.check('[data-role="wf-staff-channel"][value="sms"]', { force: true });
        const body = () => page.$eval('[data-role="wf-notify-preview-body"]', (e) => e.innerText);
        const formats = () => page.$$eval('[data-role="wf-notify-formats"] button', (e) => e.map((x) => x.textContent).join());
        // Text chosen first, nobody picked yet: still the original notification (in-app + email, masked contact).
        assert.match(await body(), /Workflow: New inquiry follow-up\nContact: \*+0142/);
        assert.strictEqual(await formats(), 'In-app,Email');
        await page.check('[data-role="wf-staff-member"][value="2"]');
        assert.match(await body(), /Lead: Sam Rivera/);
        assert.strictEqual(await formats(), 'Text');
        await page.uncheck('[data-role="wf-staff-member"][value="2"]');
        assert.match(await body(), /Contact: \*+0142/);
        assert.strictEqual(await formats(), 'In-app,Email');
    });
});

test('picking people switches the preview to the chosen-staff alert with the lead details', { skip }, async () => {
    await withEditor({ message: 'x' }, async (page) => {
        await page.check('[data-role="wf-staff-member"][value="2"]');
        await page.check('[data-role="wf-staff-channel"][value="sms"]', { force: true });
        assert.match(await page.$eval('[data-role="wf-notify-preview-body"]', (e) => e.innerText), /Lead: Sam Rivera\nPhone: \+14155550142/);
        assert.ok(!/Workflow:|Contact:/.test(await page.$eval('[data-role="wf-notify-preview-body"]', (e) => e.innerText)));
    });
});

test('an archived custom field reopens as a normal chip, not an unknown one', { skip }, async () => {
    await withEditor({ message: 'Hi {{contact.first_name}} {{contact.old_field}} {{ contact.old_field }} {{contact.mystery}}' }, async (page) => {
        assert.deepStrictEqual(await page.$$eval('.wf-var', (e) => e.map((x) => x.classList.contains('is-unknown'))), [false, false, false, true]);
        assert.strictEqual(await page.$eval('.wf-var[data-token="{{contact.old_field}}"]', (e) => e.title), '{{contact.old_field}}');
    });
});

test('the canvas card for a step with no chosen alert says it also goes by email', { skip }, async () => {
    await withEditor({}, async (page) => {
        const out = await page.evaluate(async () => {
            const { summarize } = await import('/summaries.js');
            const base = { type: 'internal_notification' };
            return [
                summarize({ ...base, config: { message: 'Hi' } }, { staff: [] }).summary,
                summarize({ ...base, config: { message: 'Hi', staff_alert: { channels: ['email'], recipients: [1] } } }, { staff: [{ id: 1 }] }).summary,
            ];
        });
        assert.deepStrictEqual(out, ['In-app, email · owner and team', 'Email · 1 person']);
    });
});

test('undo and redo restore the message after a paste over a selection, an inserted chip and typing', { skip }, async () => {
    await withEditor({ message: 'Original {{contact.first_name}} text' }, async (page) => {
        const original = 'Original {{contact.first_name}} text';
        // Select everything and paste replacement text: Ctrl+Z brings the whole original back, chip included.
        await page.click('[data-role="wf-notify-text"]');
        await page.keyboard.press('Control+A');
        await clip(page, 'paste', 'Oops');
        assert.strictEqual(await stored(page), 'Oops');
        await page.keyboard.press('Control+Z');
        assert.strictEqual(await stored(page), original);
        assert.deepStrictEqual(await page.$$eval('.wf-var', (e) => e.map((x) => x.dataset.token)), ['{{contact.first_name}}']);
        await page.keyboard.press('Control+Y');
        assert.strictEqual(await stored(page), 'Oops');
        await page.keyboard.press('Control+Z');
        // An inserted chip is one undo step, and a run of typing is another.
        await page.click('[data-merge-insert="{{contact.last_name}}"]');
        assert.strictEqual(await stored(page), original + '{{contact.last_name}}');
        await page.keyboard.type('abc');
        assert.strictEqual(await stored(page), original + '{{contact.last_name}}abc');
        await page.keyboard.press('Control+Z');
        assert.strictEqual(await stored(page), original + '{{contact.last_name}}');
        await page.keyboard.press('Control+Z');
        assert.strictEqual(await stored(page), original);
    });
});

test('a new edit after undo drops the redo branch, and a message ending in a chip undoes to a typable caret', { skip }, async () => {
    await withEditor({ message: 'Hi {{contact.first_name}}' }, async (page) => {
        await page.click('[data-role="wf-notify-text"]');
        await page.keyboard.press('Control+End');
        await page.keyboard.type('x');
        await page.keyboard.press('Control+Z');
        assert.strictEqual(await stored(page), 'Hi {{contact.first_name}}');
        await page.keyboard.type('y');
        await page.keyboard.press('Control+Y');
        assert.strictEqual(await stored(page), 'Hi {{contact.first_name}}y');
        await page.keyboard.press('Control+Shift+Z');
        assert.strictEqual(await stored(page), 'Hi {{contact.first_name}}y');
        await page.keyboard.press('Control+Z');
        await page.keyboard.type('z');
        assert.strictEqual(await stored(page), 'Hi {{contact.first_name}}z');
    });
});

test('undo shortcuts follow the typed letter, with the physical key only for non-Latin layouts', { skip }, async () => {
    await withEditor({ message: 'Hi' }, async (page) => {
        const press = (init) => page.evaluate((init) => {
            const ev = new KeyboardEvent('keydown', { ctrlKey: true, bubbles: true, cancelable: true, ...init });
            document.querySelector('[data-role="wf-notify-text"]').dispatchEvent(ev);
            return ev.defaultPrevented;
        }, init);
        assert.strictEqual(await press({ key: 'f', code: 'KeyY' }), false); // Dvorak Ctrl+F stays the browser's
        assert.strictEqual(await press({ key: 'w', code: 'KeyZ' }), false); // AZERTY Ctrl+W too
        assert.strictEqual(await press({ key: 'я', code: 'KeyZ' }), true); // Cyrillic Ctrl+Z is undo
        assert.strictEqual(await press({ key: 'z', code: 'Slash' }), true); // Dvorak Ctrl+Z is undo
    });
});
