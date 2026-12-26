// Real-browser regression for the AI workspace scripts: approvals, one-client requests, conversation switching and links.
// It loads the SHIPPED files from public/js/ai-workspace into Chromium against a simulated backend.
// Run: node tests/js/ai-workspace.spec.js   (needs `playwright` and its Chromium; ONLY=<text> runs matching scenarios).
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

// AI_JS_DIR=<folder> tests another revision of the scripts.
const dir = process.env.AI_JS_DIR || path.resolve(__dirname, '..', '..', 'public/js/ai-workspace');
const source = (name) => fs.readFileSync(path.join(dir, name + '.js'), 'utf8');
const ORIGIN = 'http://ai.test';
const config = {
  maxChars: 2000, scope: 't', page: null,
  assistant: { grove: '/g', show: '/a', conversations: '/a/list', message: '/a/msg', delete: '/a/__UID__', approve: '/a/__UID__/ok', decline: '/a/__UID__/no', search: '/a/search', rename: '/a/__UID__/name' },
};

const preview = (uid, more) => Object.assign({ uid, status: 'pending', canConfirm: true, confirmation_token: 'tok-' + uid, preview: { title: 'Preview ' + uid, lines: [], recipients: [], effects: [] } }, more);
const answer = (uid, more) => Object.assign({ uid, role: 'assistant', kind: 'text', body: 'Answer ' + uid, payload: {} }, more);
const draftBlock = { type: 'email_draft', tool: 'draft_newsletter', args: { subject: 'Hello', body: 'Body' }, subject: 'Hello', body: 'Body' };

const homeBody = '<div class="aiw-app"><a data-aiw-home href="/home">Home</a><div data-role="grove-chat" data-variant="home"></div></div>';
const agencyBody = '<div class="aiw-app" data-role="ai-agency-home" data-grove="/ag"><input type="checkbox" data-role="ai-agency-all">'
  + '<div data-role="ai-agency-console"></div><table data-role="ai-agency-clients"><tbody>'
  + ['alpha:Alpha Co', 'beta:Beta Co', 'gamma:Gamma Co'].map((c) => {
    const [uid, name] = c.split(':');
    return `<tr data-client="${uid}" data-name="${name}" data-incomplete="${uid === 'gamma' ? 1 : 0}"><td><input type="checkbox" data-role="ai-agency-pick" value="${uid}"></td></tr>`;
  }).join('') + '</tbody></table></div>';

/** Each scenario supplies route(method, path, body) → JSON | {status, json} | a promise of either. */
async function open(browser, { body, scripts, route, storage }) {
  const page = await browser.newPage();
  const calls = [];
  page.on('pageerror', (e) => { throw e; });
  await page.route(ORIGIN + '/**', async (r) => {
    const request = r.request();
    const url = new URL(request.url());
    if (url.pathname === '/') {
      return r.fulfill({ contentType: 'text/html', body: `<!doctype html><meta name="csrf-token" content="t"><body><script type="application/json" id="aiw-config">${JSON.stringify(config)}</script>${body}</body>` });
    }
    let sent = null;
    try { sent = request.postDataJSON(); } catch (e) { sent = null; }
    calls.push({ method: request.method(), path: url.pathname, body: sent });
    const out = (await route(request.method(), url.pathname, sent)) ?? {};
    return r.fulfill({ status: out.status || 200, contentType: 'application/json', body: JSON.stringify(out.json !== undefined ? out.json : out) });
  });
  await page.goto(ORIGIN + '/');
  if (storage) { await page.evaluate((s) => Object.entries(s).forEach(([k, v]) => sessionStorage.setItem(k, v)), storage); }
  for (const name of scripts) { await page.addScriptTag({ content: source(name) }); }
  const posted = (p) => calls.filter((c) => c.method === 'POST' && c.path === p);
  return { page, calls, posted };
}

const chatScripts = ['core', 'components', 'chat'];
const agencyScripts = ['core', 'components', 'agency'];
const say = async (page, text) => { await page.fill('.aiw-input', text); await page.press('.aiw-input', 'Enter'); };
const later = () => { let go; const wait = new Promise((r) => { go = r; }); return { wait, go }; };
const settle = (page) => page.waitForTimeout(250);

const agencyOps = { operations: [
  { key: 'agency_prepare_google_posts', title: 'Prepare Google posts', kind: 'action', input_schema: { properties: { date: { type: 'string', format: 'date' } }, required: ['date'] } },
  { key: 'agency_prepare_content', title: 'Prepare content drafts', kind: 'action', input_schema: { properties: {} } },
  { key: 'agency_client_overview', title: 'Clients needing attention', kind: 'read', input_schema: { properties: {} } },
] };
const agencyProposal = (uid, client, more) => preview(uid, Object.assign({ operation: 'agency_prepare_content', preview: { title: 'Prepare for ' + client, clients: [{ client, name: client + ' co', line: 'One' }], excluded: [], effects: [] } }, more));

const scenarios = {
  '1 a re-edited draft leaves one confirmable preview': async (browser) => {
    let n = 1;
    const { page, posted } = await open(browser, { body: homeBody, scripts: chatScripts, route: (m, p) => {
      if (p === '/g/messages') { return { uid: 'c1', messages: [answer('m1', { proposal: preview('p1'), payload: { blocks: [draftBlock] } })] }; }
      if (p === '/g/actions') { n += 1; return { json: { proposal: preview('p' + n) } }; }
      if (p.endsWith('/cancel')) { return { proposal: preview(p.split('/')[3], { status: 'declined', canConfirm: false }) }; }
    } });
    await say(page, 'draft');
    for (const text of ['one', 'two']) {
      await page.fill('[data-component="email-draft"] textarea', text);
      await page.click('[data-component="email-draft"] button:has-text("Update preview")');
      await settle(page);
    }
    assert.equal(await page.locator('[data-role="aiw-confirm"]').count(), 1);
    assert.equal(posted('/g/actions/p1/cancel').length, 1);
    assert.equal(posted('/g/actions/p2/cancel').length, 1);
  },

  '2 a request naming one client never covers the others': async (browser) => {
    const { page, posted } = await open(browser, { body: agencyBody, scripts: agencyScripts, route: (m, p, b) => {
      if (p === '/ag/operations') { return agencyOps; }
      if (p === '/ag/messages') { return { status: 422, json: { message: 'The date field is required.' } }; }
      if (p === '/ag/actions') { return { proposal: agencyProposal('g1', b.args.client) }; }
    } });
    await page.check('[data-role="ai-agency-all"]');
    await say(page, 'Prepare a Google post for Beta Co');
    await page.fill('dialog[open] input[type=date]', '2030-01-05');
    await page.click('dialog[open] button[type=submit]');
    await page.waitForSelector('[data-role="aiw-agency-preview"]');
    assert.deepEqual(posted('/ag/actions').map((c) => c.body.args.client), ['beta']);
  },

  '3 a plan step draft cannot be edited': async (browser) => {
    const plan = { uid: 'pl', status: 'active', steps: [{ title: 'Draft', status: 'pending' }] };
    const { page } = await open(browser, { body: homeBody, scripts: chatScripts, route: (m, p) => {
      if (p === '/g/messages') { return { uid: 'c1', messages: [answer('m1', { proposal: preview('p1'), payload: { plan, blocks: [draftBlock] } })] }; }
      if (p === '/g/plans/pl') { return { plan }; }
    } });
    await say(page, 'plan');
    await page.waitForSelector('[data-component="email-draft"]');
    assert.equal(await page.locator('button:has-text("Update preview")').count(), 0);
  },

  '4 a request made while the thread loads is kept and sent after it': async (browser) => {
    const gate = later();
    const { page, posted } = await open(browser, { body: homeBody, scripts: chatScripts, storage: { 'aiw-t:conversation': 'c1' }, route: async (m, p) => {
      if (p === '/g/conversation') { await gate.wait; return { uid: 'c1', messages: [answer('old')] }; }
      if (p === '/g/messages') { return { uid: 'c1', messages: [{ uid: 'u', role: 'user', body: 'from the command bar' }, answer('new')] }; }
    } });
    await page.evaluate(() => { window.AIW.ask('from the command bar', { send: true }); });
    await settle(page);
    assert.equal(posted('/g/messages').length, 0);
    gate.go();
    await page.waitForSelector('text=Answer new');
    assert.equal(await page.locator('text=from the command bar').count() > 0, true);
    assert.equal(await page.locator('text=Answer old').count() > 0, true);
  },

  '5 no findings leaves the Home list in place': async (browser) => {
    const { page } = await open(browser, { body: '<section data-role="ai-home-recommendations" data-insights-feed="/i" data-insights-items="/i/items"><h2>Next</h2><p id="kept">2 approvals are waiting</p></section>',
      scripts: ['core', 'components', 'insights'], route: () => ({ insights: [], lines: [] }) });
    await settle(page);
    assert.equal(await page.locator('#kept').count(), 1);
  },

  '6 Home puts the conversation away': async (browser) => {
    const { page } = await open(browser, { body: homeBody, scripts: chatScripts, storage: { 'aiw-t:conversation': 'c1' }, route: (m, p) => {
      if (p === '/g/conversation') { return { uid: 'c1', messages: [answer('old')] }; }
    } });
    await page.waitForSelector('text=Answer old');
    await page.click('[data-aiw-home]');
    assert.equal(await page.evaluate(() => sessionStorage.getItem('aiw-t:conversation')), null);
    assert.equal(await page.locator('.aiw-app.is-chatting').count(), 0);
  },

  '7 a late next step is not painted into another conversation': async (browser) => {
    const gate = later();
    const { page } = await open(browser, { body: homeBody, scripts: chatScripts, route: async (m, p) => {
      if (p === '/g/messages') { return { uid: 'c1', messages: [answer('m1', { proposal: preview('p1') })] }; }
      if (p === '/g/actions/p1/confirm') { await gate.wait; return { proposal: preview('p1', { status: 'completed', canConfirm: false }), follow_up: answer('m2', { body: 'Next step of the old plan' }) }; }
    } });
    await say(page, 'go');
    await page.click('[data-role="aiw-confirm"]');
    await page.click('[aria-label="New chat"]');
    gate.go();
    await settle(page);
    assert.equal(await page.locator('text=Next step of the old plan').count(), 0);
  },

  '8 an expired step can be resumed': async (browser) => {
    const plan = { uid: 'pl', status: 'active', steps: [{ title: 'One', status: 'done' }, { title: 'Already tagged', status: 'skipped' }, { title: 'Two', status: 'expired' }] };
    const { page, posted } = await open(browser, { body: homeBody, scripts: chatScripts, route: (m, p) => {
      if (p === '/g/messages') { return { uid: 'c1', messages: [answer('m1', { payload: { plan } })] }; }
      if (p === '/g/plans/pl') { return { plan }; }
      if (p === '/g/plans/pl/resume') { return { proposal: preview('p2'), message: 'Here it is again.' }; }
    } });
    await say(page, 'resume');
    await page.waitForSelector('[aria-current="step"]');
    assert.match(await page.locator('[aria-current="step"]').first().innerText(), /Two/);
    assert.ok(await page.locator('[data-status="skipped"]').count() > 0);
    await page.click('[data-role="aiw-resume"]');
    await page.waitForSelector('[data-role="aiw-confirm"]');
    assert.equal(posted('/g/plans/pl/resume').length, 1);
  },

  '9 the confirmation lists only what is still pending': async (browser) => {
    const { page, posted } = await open(browser, { body: agencyBody, scripts: agencyScripts, route: (m, p, b) => {
      if (p === '/ag/operations') { return agencyOps; }
      if (p === '/ag/actions') {
        const c = b.args.client;
        return { proposal: agencyProposal('g-' + c, c, c === 'beta' ? { status: 'expired', canConfirm: false } : {}) };
      }
      if (p.endsWith('/confirm')) { return { proposal: agencyProposal('g-alpha', 'alpha', { status: 'completed', canConfirm: false }) }; }
    } });
    await page.check('[value="alpha"]');
    await page.check('[value="beta"]');
    await page.click('[data-operation="agency_prepare_content"]');
    await page.waitForSelector('[data-role="aiw-confirm"]');
    assert.match(await page.locator('[data-role="aiw-confirm"]').innerText(), /for 1 client$/);
    await page.click('[data-role="aiw-confirm"]');
    const asked = await page.locator('dialog[open]').innerText();
    assert.match(asked, /alpha co/);
    assert.doesNotMatch(asked, /beta co/);
    await page.click('dialog[open] .aiw-btn--primary');
    await settle(page);
    assert.deepEqual(posted('/ag/actions/g-beta/confirm'), []);
    assert.equal(posted('/ag/actions/g-alpha/confirm').length, 1);
  },

  '10 selected clients are all shown, even past the table block limit': async (browser) => {
    const { page } = await open(browser, { body: agencyBody, scripts: agencyScripts, route: (m, p) => {
      if (p === '/ag/operations') { return agencyOps; }
      if (p.startsWith('/ag/reads/')) {
        return { message: '3 clients', clients: ['alpha', 'beta', 'gamma'].map((c) => ({ client: c, name: c + ' co', items: '2' })), blocks: [{ type: 'table', columns: ['Client', 'Items'], rows: [['alpha co', '2']] }] };
      }
    } });
    await page.check('[value="beta"]');
    await page.check('[value="gamma"]');
    await page.click('[data-operation="agency_client_overview"]');
    await page.waitForSelector('[data-role="aiw-agency-answer"]');
    const text = await page.locator('[data-role="aiw-agency-answer"] table').innerText();
    assert.match(text, /beta co/);
    assert.match(text, /gamma co/);
    assert.doesNotMatch(text, /alpha co/);
  },

  '11 the setup shortcut answers questions but does not take over requests': async (browser) => {
    const { page, posted } = await open(browser, { body: agencyBody, scripts: agencyScripts, route: (m, p) => {
      if (p === '/ag/operations') { return agencyOps; }
      if (p === '/ag/messages') { return { kind: 'none', message: 'ok' }; }
    } });
    await say(page, 'Which clients have incomplete onboarding?');
    await settle(page);
    assert.equal(posted('/ag/messages').length, 0);
    await say(page, 'Prepare a post about our new booth set up for clients');
    await settle(page);
    assert.equal(posted('/ag/messages').length, 1);
  },

  '12 only this site is linked': async (browser) => {
    const { page } = await open(browser, { body: '', scripts: ['core'], route: () => ({}) });
    const out = await page.evaluate(() => ['/.//evil.test', '//evil.test/x', 'https://evil.test', 'javascript:alert(1)', 'http://ai.test/ok?a=1'].map((u) => window.AIW.safeUrl(u)));
    assert.deepEqual(out, [null, null, null, null, '/ok?a=1']);
  },

  'a double click confirms once': async (browser) => {
    const gate = later();
    const { page, posted } = await open(browser, { body: homeBody, scripts: chatScripts, route: async (m, p) => {
      if (p === '/g/messages') { return { uid: 'c1', messages: [answer('m1', { proposal: preview('p1') })] }; }
      if (p === '/g/actions/p1/confirm') { await gate.wait; return { proposal: preview('p1', { status: 'completed', canConfirm: false }) }; }
    } });
    await say(page, 'go');
    await page.dblclick('[data-role="aiw-confirm"]');
    gate.go();
    await settle(page);
    assert.equal(posted('/g/actions/p1/confirm').length, 1);
    assert.equal(await page.locator('[data-role="aiw-confirm"]').count(), 0);
  },

  'a recommendation record holds one live preview': async (browser) => {
    let n = 0;
    const item = (key, eligible) => ({ key, title: key, detail: [], history: [], eligible, reason: eligible ? null : 'They opted out of texts.', actions: eligible ? [{ tool: 'draft_reply', label: 'Prepare follow-up', available: true, effect: 'Draft.', args: { message: 'Hi' } }] : [] });
    const { page, posted } = await open(browser, { body: '<section data-role="ai-home-recommendations" data-insights-feed="/i" data-insights-items="/i/items"><h2>Next</h2></section>',
      scripts: ['core', 'components', 'chat', 'insights'], route: (m, p) => {
        if (p === '/i') { return { insights: [{ id: 'x', headline: 'Waiting', action: { plan_url: '/i/items/x/actions' } }] }; }
        if (p === '/i/items/x/actions') { return { items: [item('one', true), item('two', true), item('out', false)], notes: [], selectable: true }; }
        if (p === '/g/actions') { n += 1; return { proposal: preview('r' + n) }; }
      } });
    await page.click('[data-role="aiw-review"]');
    await page.check('[data-role="aiw-plan-all"]');
    await page.dblclick('[data-role="aiw-plan-selected"]');
    await page.waitForFunction(() => document.querySelectorAll('[data-role="aiw-confirm"]').length === 2);
    await settle(page);
    assert.equal(posted('/g/actions').length, 2);
    assert.deepEqual(await page.locator('[data-role="aiw-plan-prepare"]').evaluateAll((b) => b.map((x) => x.disabled)), [true, true]);
  },

  'retry covers only the clients that did not go through': async (browser) => {
    const done = preview('g1', { operation: 'agency_prepare_content', status: 'partial', canConfirm: false, preview: { title: 'Prepare', clients: [], excluded: [], effects: [] },
      results: [{ client: 'alpha', name: 'Alpha Co', status: 'done' }, { client: 'beta', name: 'Beta Co', status: 'failed' }, { client: 'gamma', name: 'Gamma Co', status: 'skipped' }] });
    const { page, posted } = await open(browser, { body: agencyBody, scripts: agencyScripts, route: (m, p, b) => {
      if (p === '/ag/operations') { return agencyOps; }
      if (p === '/ag/messages') { return { kind: 'preview', proposal: preview('g0', { operation: 'agency_prepare_content', preview: { title: 'Prepare', clients: [{ client: 'alpha', name: 'Alpha Co' }], excluded: [], effects: [] } }) }; }
      if (p === '/ag/actions/g0/confirm') { return { proposal: Object.assign({}, done, { uid: 'g0' }) }; }
      if (p === '/ag/actions') { return { proposal: agencyProposal('g2', b.args.client) }; }
    } });
    await say(page, 'prepare content');
    await page.click('[data-role="aiw-confirm"]');
    await page.click('dialog[open] .aiw-btn--primary');
    await page.click('[data-role="aiw-retry"]');
    await settle(page);
    assert.deepEqual(posted('/ag/actions').map((c) => c.body.args.client), ['beta']);
  },
};

(async () => {
  const browser = await chromium.launch();
  let passed = 0;
  let failed = 0;
  for (const [name, fn] of Object.entries(scenarios)) {
    if (process.env.ONLY && !name.includes(process.env.ONLY)) { continue; }
    try {
      await fn(browser);
      passed += 1;
      console.log('ok   ' + name);
    } catch (e) {
      failed += 1;
      console.log('FAIL ' + name + '\n     ' + e.message.split('\n').slice(0, 6).join('\n     '));
    }
    for (const context of browser.contexts()) { await context.close(); }
  }
  await browser.close();
  console.log(`${passed} passed, ${failed} failed`);
  process.exit(failed === 0 && passed > 0 ? 0 : 1);
})();
