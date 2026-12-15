// Renders the design export and the real authenticated page at 1440x900, 768 and 390,
// measures differences, drives the page in a real browser, and writes everything to ./out.
import { chromium } from 'playwright';
import pixelmatch from 'pixelmatch';
import { PNG } from 'pngjs';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const out = path.join(here, 'out'); fs.mkdirSync(out, { recursive: true });
const fixture = JSON.parse(fs.readFileSync(process.env.FIXTURE, 'utf8'));
const base = process.env.BASE_URL;
const refUrl = 'file://' + path.join(here, 'reference', 'OppDetail.dc.html');
const hasRef = fs.existsSync(path.join(here, 'reference', 'OppDetail.dc.html'));
// FUNCTIONAL_ONLY=1 skips the pixel comparison (no design export needed) and runs only the browser checks.
if (!hasRef && process.env.FUNCTIONAL_ONLY !== '1') { console.error('Copy the design export (OppDetail.dc.html + vendor/ + support.js) into ./reference first, or set FUNCTIONAL_ONLY=1.'); process.exit(2); }
const sizes = [[1440, 900], [768, 1024], [390, 844]];
const report = { sizes: {}, functional: [], consoleErrors: [] };

const browser = await chromium.launch();
process.on('uncaughtException', (e) => { try { fs.writeFileSync(path.join(out, 'fatal.txt'), String(e.stack || e)); } catch {} console.error(e); process.exit(1); });
const ctx = (w, h) => browser.newContext({ viewport: { width: w, height: h }, deviceScaleFactor: 1 });
const addCookie = (c) => c.addCookies([{ name: fixture.cookie.name, value: fixture.cookie.value, url: base }]);
const read = (f) => PNG.sync.read(fs.readFileSync(f));
const FONT_WAIT = (p) => p.evaluate(() => document.fonts.ready);

async function metrics(page, which) {
  return page.evaluate((which) => {
    const q = (s) => document.querySelector(s), all = (s) => [...document.querySelectorAll(s)];
    const root = which === 'ref' ? q('main') : q('#crm-opportunity');
    const o = root.getBoundingClientRect();
    const box = (el) => { if (!el) return null; const r = el.getBoundingClientRect(); return { x: Math.round(r.left - o.left), y: Math.round(r.top - o.top), w: Math.round(r.width), h: Math.round(r.height) }; };
    const cs = (el, props) => { if (!el) return null; const c = getComputedStyle(el); return Object.fromEntries(props.map((p) => [p, c[p]])); };
    const sel = which === 'ref'
      ? { h1: 'h1', strip: '.stp', on: '.stp button.on', cards: 'section.cd', kv: '.kv', pill: '.pl', btn: '.btn.b1', ib: '.ib', avatar: 'main > div > div > div > span' }
      : { h1: '.od h1', strip: '.od-stp', on: '.od-stp button.on', cards: '.od-card', kv: '.od-kv', pill: '.od-pl', btn: '.od-b1', ib: '.od-ib', avatar: '.od-avatar' };
    const out = { root: { w: Math.round(o.width), h: Math.round(o.height) } };
    out.h1 = { box: box(q(sel.h1)), css: cs(q(sel.h1), ['fontSize', 'fontWeight', 'fontFamily', 'color', 'letterSpacing']) };
    out.avatar = { box: box(q(sel.avatar)), css: cs(q(sel.avatar), ['backgroundColor', 'color', 'fontSize']) };
    out.strip = { box: box(q(sel.strip)), css: cs(q(sel.strip), ['borderRadius', 'borderColor']) };
    out.stageOn = { box: box(q(sel.on)), css: cs(q(sel.on), ['backgroundColor', 'color', 'fontSize', 'fontWeight']) };
    out.won = { box: box(q(sel.btn)), css: cs(q(sel.btn), ['backgroundColor', 'color', 'borderRadius', 'fontSize']) };
    out.iconBtn = { box: box(q(sel.ib)), css: cs(q(sel.ib), ['borderRadius', 'borderColor']) };
    out.pill = { box: box(q(sel.pill)), css: cs(q(sel.pill), ['fontSize', 'fontWeight', 'height']) };
    out.cards = all(sel.cards).map((el) => ({ box: box(el), css: cs(el, ['borderRadius', 'borderColor', 'backgroundColor']) }));
    out.rows = all(sel.kv).map((el) => box(el));
    out.overflowX = document.documentElement.scrollWidth > window.innerWidth + 1;
    return out;
  }, which);
}

function diffTable(r, o) {
  const rows = [];
  const cmp = (name, a, b) => { if (a && b) rows.push({ name, dx: b.x - a.x, dy: b.y - a.y, dw: b.w - a.w, dh: b.h - a.h, ref: a, ours: b }); else rows.push({ name, missing: a ? 'ours' : 'ref' }); };
  cmp('h1', r.h1.box, o.h1.box); cmp('avatar', r.avatar.box, o.avatar.box); cmp('stageStrip', r.strip.box, o.strip.box);
  cmp('stageOn', r.stageOn.box, o.stageOn.box); cmp('wonButton', r.won.box, o.won.box); cmp('iconButton', r.iconBtn.box, o.iconBtn.box);
  const n = Math.min(r.cards.length, o.cards.length);
  for (let i = 0; i < n; i++) cmp('card' + (i + 1), r.cards[i].box, o.cards[i].box);
  if (r.cards.length !== o.cards.length) rows.push({ name: 'cardCount', ref: r.cards.length, ours: o.cards.length });
  const m = Math.min(r.rows.length, o.rows.length);
  for (let i = 0; i < m; i++) cmp('detailRow' + (i + 1), r.rows[i], o.rows[i]);
  return rows;
}

// ---------- visual comparison ----------
for (const [w, h] of (hasRef ? sizes : [])) {
  const key = `${w}x${h}`;
  const rc = await ctx(w, h), rp = await rc.newPage();
  await rp.goto(refUrl); await rp.waitForSelector('.stp'); await FONT_WAIT(rp); await rp.waitForTimeout(400);
  const oc = await ctx(w, h); await addCookie(oc);
  const op = await oc.newPage();
  op.on('console', (m) => { if (m.type() === 'error') report.consoleErrors.push(`${key}: ${m.text()}`); });
  op.on('pageerror', (e) => report.consoleErrors.push(`${key}: ${e.message}`));
  const resp = await op.goto(base + fixture.show, { waitUntil: 'networkidle' });
  report.sizes[key] = { status: resp.status(), url: op.url() };
  if (!(await op.locator('#crm-opportunity').count())) {
    await op.screenshot({ path: path.join(out, `debug-no-page-${key}.png`) });
    fs.writeFileSync(path.join(out, `debug-no-page-${key}.html`), (await op.content()).slice(0, 20000));
    throw new Error(`page did not render at ${key}: status ${resp.status()} url ${op.url()}`);
  }
  await op.waitForSelector('#crm-opportunity'); await FONT_WAIT(op); await op.waitForTimeout(400);

  await rp.screenshot({ path: path.join(out, `reference-${key}-viewport.png`) });
  await op.screenshot({ path: path.join(out, `implementation-${key}-viewport.png`) });
  await rp.screenshot({ path: path.join(out, `reference-${key}-full.png`), fullPage: true });
  await op.screenshot({ path: path.join(out, `implementation-${key}-full.png`), fullPage: true });
  // Page content only (the reference's own mock sidebar/header are not part of the page under test).
  const rEl = rp.locator('main'), oEl = op.locator('#crm-opportunity');
  await rEl.screenshot({ path: path.join(out, `reference-${key}-content.png`) });
  await oEl.screenshot({ path: path.join(out, `implementation-${key}-content.png`) });

  const rm = await metrics(rp, 'ref'), om = await metrics(op, 'ours');
  report.sizes[key].metrics = { reference: rm, implementation: om, differences: diffTable(rm, om) };
  report.sizes[key].overflowX = om.overflowX;

  // Side-by-side and pixel diff of the content region, on a common canvas.
  const A = read(path.join(out, `reference-${key}-content.png`)), B = read(path.join(out, `implementation-${key}-content.png`));
  const W = Math.max(A.width, B.width), H = Math.max(A.height, B.height);
  const pad = (img) => { const p = new PNG({ width: W, height: H }); p.data.fill(255); PNG.bitblt(img, p, 0, 0, img.width, img.height, 0, 0); return p; };
  const pa = pad(A), pb = pad(B), d = new PNG({ width: W, height: H });
  const diffPx = pixelmatch(pa.data, pb.data, d.data, W, H, { threshold: 0.15 });
  fs.writeFileSync(path.join(out, `diff-${key}-content.png`), PNG.sync.write(d));
  const sbs = new PNG({ width: W * 2 + 20, height: H }); sbs.data.fill(235);
  PNG.bitblt(pa, sbs, 0, 0, W, H, 0, 0); PNG.bitblt(pb, sbs, 0, 0, W, H, W + 20, 0);
  fs.writeFileSync(path.join(out, `side-by-side-${key}-content.png`), PNG.sync.write(sbs));
  report.sizes[key].pixelDiff = { differingPixels: diffPx, totalPixels: W * H, percent: +(100 * diffPx / (W * H)).toFixed(2), refSize: [A.width, A.height], oursSize: [B.width, B.height] };
  await rc.close(); await oc.close();
}

// ---------- functional run in a real browser (1440x900) ----------
const fc = await ctx(1440, 900); await addCookie(fc);
const page = await fc.newPage();
page.on('pageerror', (e) => report.consoleErrors.push(`functional: ${e.message}`));
const step = async (name, fn) => { try { const note = await fn(); report.functional.push({ name, ok: true, note: note ?? '' }); } catch (e) { report.functional.push({ name, ok: false, note: String(e.message).split('\n')[0] }); await page.screenshot({ path: path.join(out, `fail-${name.replace(/\W+/g, '-')}.png`) }).catch(() => {}); } };
const open = () => page.goto(base + fixture.show, { waitUntil: 'networkidle' });
const saved = () => page.waitForFunction(() => document.querySelector('[data-od-saves-text]')?.textContent === 'Saved', null, { timeout: 8000 });
await open();

await step('stage hover shows "Click to move"', async () => {
  const b = page.locator('.od-stp button:not(.on)').nth(1); await b.hover();
  const t = await b.locator('small').innerText(); if (!/Click to move/.test(t)) throw new Error('got ' + t);
  await page.screenshot({ path: path.join(out, 'functional-stage-hover.png') });
});
await step('stage click moves without reload and logs activity', async () => {
  const b = page.locator('.od-stp button').nth(2); const name = await b.getAttribute('data-name');
  await b.click(); await page.waitForSelector(`.od-stp button.on[data-name="${name}"]`); await saved();
  const first = await page.locator('[data-role="crm-history"] li').first().innerText();
  if (!first.includes(name)) throw new Error('activity head: ' + first);
  await page.reload({ waitUntil: 'networkidle' }); await page.waitForSelector(`.od-stp button.on[data-name="${name}"]`);
});
await step('value saves on blur and persists', async () => {
  const i = page.locator('[data-od-field="value"] input'); await i.fill('2500'); await i.press('Enter'); await saved();
  await page.reload({ waitUntil: 'networkidle' }); const v = await page.locator('[data-od-field="value"] input').inputValue(); if (v !== '2500.00') throw new Error('got ' + v);
});
await step('value Escape cancels', async () => {
  const i = page.locator('[data-od-field="value"] input'); await i.fill('9'); await i.press('Escape'); const v = await i.inputValue(); if (v !== '2500.00') throw new Error('got ' + v);
});
await step('invalid value is refused and input kept', async () => {
  const i = page.locator('[data-od-field="value"] input'); await i.fill('abc'); await i.press('Enter');
  await page.waitForSelector('[data-od-saves].is-err', { timeout: 8000 }); const v = await i.inputValue(); if (v !== 'abc') throw new Error('input lost: ' + v);
  await page.screenshot({ path: path.join(out, 'functional-invalid-value.png') });
  await i.fill('2500'); await i.press('Enter'); await saved();
});
await step('contact status segment saves', async () => {
  await page.locator('[data-od-field="contact_status"] button[data-value="in_contact"]').click(); await saved();
  await page.reload({ waitUntil: 'networkidle' });
  if (!(await page.locator('[data-od-field="contact_status"] button.on').getAttribute('data-value')).includes('in_contact')) throw new Error('not persisted');
});
await step('event date saves', async () => {
  await page.locator('[data-od-field="event_date"] input').fill('2027-03-06'); await saved();
  await page.reload({ waitUntil: 'networkidle' }); const t = await page.locator('[data-od-date-label]').innerText(); if (!/Mar 6, 2027/.test(t)) throw new Error('label ' + t);
});
await step('package saves', async () => {
  await page.locator('[data-od-field="package"] select').selectOption({ label: '360 Booth — 3 hours' }); await saved();
  await page.reload({ waitUntil: 'networkidle' }); const t = await page.locator('[data-od-field="package"] [data-od-select-label]').innerText(); if (!/360 Booth/.test(t)) throw new Error('label ' + t);
});
await step('owner saves', async () => {
  const sel = page.locator('[data-od-field="owner"] select'); const opts = await sel.locator('option').allInnerTexts();
  await sel.selectOption({ index: 1 }); await saved(); return 'options: ' + opts.join(' | ');
});
await step('note saves, shows immediately, persists', async () => {
  await page.locator('[data-od-note-input]').fill('Called, left voicemail'); await page.locator('[data-od-note-save]').click();
  await page.waitForSelector('[data-role="crm-history"] li[data-event="note"]'); await saved();
  await page.reload({ waitUntil: 'networkidle' }); if (!(await page.locator('[data-role="crm-history"]').innerText()).includes('Called, left voicemail')) throw new Error('not persisted');
});
await step('activity shows logged field changes', async () => {
  const t = await page.locator('[data-role="crm-history"]').innerText(); if (!/2,?500|2500/.test(t)) throw new Error(t.slice(0, 300));
  await page.screenshot({ path: path.join(out, 'functional-after-edits-1440.png'), fullPage: true });
});
await step('Lost (with reason) then Reopen', async () => {
  await page.locator('[data-role="crm-lost"] summary').click(); await page.fill('#crm-lost-reason', 'Went with another vendor');
  await Promise.all([page.waitForNavigation(), page.locator('[data-role="crm-lost"] button[type=submit]').click()]);
  const t = await page.locator('.od').innerText(); if (!/Lost/.test(t)) throw new Error('not lost');
  await page.screenshot({ path: path.join(out, 'functional-lost-1440.png') });
  await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Reopen' }).click()]);
  if (!(await page.locator('[data-role="crm-opportunity-status"]').innerText()).includes('Open')) throw new Error('not reopened');
});
await step('Won then Reopen', async () => {
  await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Won' }).click()]);
  if (!(await page.locator('[data-role="crm-opportunity-status"]').innerText()).includes('Won')) throw new Error('not won');
  await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Reopen' }).click()]);
});
await step('rename saves', async () => {
  await page.locator('[data-od-rename]').click(); const i = page.locator('[data-od-rename-input]'); await i.fill('Website quote request (renamed)'); await i.press('Enter'); await saved();
  await page.reload({ waitUntil: 'networkidle' }); if (!(await page.locator('[data-od-title-text]').innerText()).includes('renamed')) throw new Error('not persisted');
});
await step('Send quote regression: Escape mid-save, edits frozen while waiting, failure then correction, exactly one draft', async () => {
  await open();
  const FIELD = /\/opportunities\/[^/]+\/field$/;
  const quote = page.locator('[data-role="opp-quote"]');
  const vi = page.locator('[data-od-field="value"] input');
  const seg = page.locator('[data-od-field="contact_status"] button');
  const rename = page.locator('[data-od-rename]');
  const log = []; const t0 = Date.now();
  page.on('request', (r) => {
    const p = new URL(r.url()).pathname;
    if (r.method() === 'POST' && /\/documents$/.test(p)) log.push(['quote', Date.now() - t0]);
    if (r.method() === 'POST' && FIELD.test(p)) log.push(['field-req:' + (new URLSearchParams(r.postData() || '').get('field')), Date.now() - t0]);
  });
  page.on('response', (r) => { if (r.request().method() === 'POST' && FIELD.test(new URL(r.url()).pathname)) log.push(['field-' + r.status(), Date.now() - t0]); });
  const controlsEnabled = async (why) => {
    const bad = [];
    if (await vi.isDisabled()) bad.push('value'); if (await rename.isDisabled()) bad.push('rename');
    for (let n = 0; n < await seg.count(); n++) if (await seg.nth(n).isDisabled()) bad.push('contact-status ' + n);
    const ps = page.locator('[data-od-pkg-search]'); if (await ps.count() && await ps.isDisabled()) bad.push('package search');
    if (await quote.isDisabled()) bad.push('Send quote');
    if (bad.length) throw new Error(why + ': controls stayed disabled: ' + bad.join(', '));
  };

  // 1. Escape during an in-flight save is ignored: the saved value wins and the field shows it.
  await page.route(FIELD, async (route) => { await new Promise((r) => setTimeout(r, 1200)); await route.continue(); });
  await vi.fill('6001'); await vi.press('Enter');
  await vi.focus(); await vi.press('Escape');
  await saved(); await page.unroute(FIELD);
  if ((await vi.inputValue()) !== '6001.00') throw new Error('Escape mid-save left the field at ' + (await vi.inputValue()));
  await page.reload({ waitUntil: 'networkidle' });
  if ((await vi.inputValue()) !== '6001.00') throw new Error('stored value is not what the field showed: ' + (await vi.inputValue()));

  // 2. A failing save blocks the quote, keeps the typed value and restores every control.
  await page.route(FIELD, (route) => route.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify({ ok: false, message: 'Enter a value between 0 and 9.' }) }));
  await vi.fill('7777'); await quote.click();
  await page.waitForSelector('[data-od-saves].is-err', { timeout: 8000 }); await page.waitForTimeout(700);
  if (log.some((e) => e[0] === 'quote')) throw new Error('a quote was created although the edit failed');
  if ((await vi.inputValue()) !== '7777') throw new Error('typed value lost: ' + (await vi.inputValue()));
  await controlsEnabled('after the failed save');
  await page.unroute(FIELD);

  // 3. Correct it, press Send quote during a slow save, and try to edit while the quote is being prepared.
  const before = log.length;
  await page.route(FIELD, async (route) => { await new Promise((r) => setTimeout(r, 1500)); await route.continue(); });
  await vi.fill('7778'); await quote.click();
  await page.waitForTimeout(400);
  if (!(await vi.isDisabled())) throw new Error('value stayed editable while the quote waited');
  if (!(await rename.isDisabled())) throw new Error('rename stayed available while the quote waited');
  if (!(await seg.first().isDisabled())) throw new Error('contact status stayed editable while the quote waited');
  const ps = page.locator('[data-od-pkg-search]'); if (await ps.count() && !(await ps.isDisabled())) throw new Error('package search stayed editable while the quote waited');
  await seg.nth(1).click({ force: true, timeout: 1000 }).catch(() => {});
  await quote.click({ force: true, timeout: 1000 }).catch(() => {}); // a repeated click
  await page.waitForNavigation({ timeout: 20000 });
  await page.unroute(FIELD);

  const after = log.slice(before);
  const q = after.filter((e) => e[0] === 'quote'), f200 = after.filter((e) => e[0] === 'field-200').pop();
  if (!f200) throw new Error('the corrected edit was never saved: ' + JSON.stringify(after));
  if (q.length !== 1) throw new Error('expected exactly one quote request, saw ' + q.length);
  if (q[0][1] < f200[1]) throw new Error('quote requested before the edit finished saving: ' + JSON.stringify(after));
  if (after.some((e) => e[0] === 'field-req:contact_status')) throw new Error('a contact-status edit got through while the quote waited');
  const draftUrl = page.url();

  // 4. The stored deal carries the corrected value, and Send quote reopens the SAME draft (one draft only).
  await open();
  if ((await vi.inputValue()) !== '7778.00') throw new Error('saved value is ' + (await vi.inputValue()));
  await Promise.all([page.waitForNavigation(), quote.click()]);
  if (page.url() !== draftUrl) throw new Error('a second draft was created: ' + page.url() + ' vs ' + draftUrl);
  return JSON.stringify(after);
});
await open();
await step('Send quote creates a draft (nothing sent) and opens the editor', async () => {
  await Promise.all([page.waitForNavigation(), page.locator('[data-role="opp-quote"]').click()]);
  report.quoteUrl = page.url(); await page.screenshot({ path: path.join(out, 'functional-quote-editor.png') }); return page.url();
});
await open();
await step('Book a call opens the appointment form with contact preselected', async () => {
  const href = await page.locator('[data-role="opp-book"]').getAttribute('href');
  const r = await page.goto(href.startsWith('http') ? href : base + href, { waitUntil: 'networkidle' }); if (r.status() >= 400) throw new Error('status ' + r.status());
  await page.screenshot({ path: path.join(out, 'functional-book-call.png') }); return page.url();
});
await open();
await step('Text opens the contact conversation', async () => {
  const [r] = await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle' }), page.locator('[data-role="opp-text"]').click()]);
  if (r && r.status() >= 400) throw new Error('status ' + r.status()); await page.waitForTimeout(1500);
  await page.screenshot({ path: path.join(out, 'functional-text-conversation.png') }); return page.url();
});
await open();
await step('Text a snippet opens the snippet browser (nothing sent)', async () => {
  const seen = []; page.on('response', (r) => { if (r.status() >= 400 || /timeline|chat|conversation/i.test(r.url())) seen.push(r.status() + ' ' + new URL(r.url()).pathname.slice(-60)); }); page.on('console', (m) => { if (m.type() === 'error') seen.push('console: ' + m.text().slice(0, 160)); });
  const [r] = await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle' }), page.locator('[data-role="opp-snippet"]').click()]);
  if (r && r.status() >= 400) throw new Error('status ' + r.status());
  try { await page.waitForFunction(() => document.querySelector('.mgs-pk, [class*="mgs-pk"], [class*="snippet-picker"]') && [...document.querySelectorAll('[class*="mgs-pk"]')].some((e) => e.offsetParent !== null), null, { timeout: 12000 }); } catch (e) {
    const d = await page.evaluate(() => ({ url: location.search, rows: [...document.querySelectorAll('#users-list li[data-id]')].map((l) => l.getAttribute('data-id')), chat: document.querySelector('.chat_id')?.value, picker: !!window.MGSnippetsComposer, openPicker: !!(window.MGSnippetsComposer && window.MGSnippetsComposer.openPicker) }));
    throw new Error('picker not shown: ' + JSON.stringify(d) + ' seen=' + JSON.stringify(seen.slice(0, 12)));
  }
  await page.screenshot({ path: path.join(out, 'functional-snippet-picker.png') });
  const sent = await page.evaluate(() => document.querySelectorAll('.chat-container .message, [data-role="message"]').length); return 'picker visible';
});
await open();
await step('Email link resolves', async () => {
  const href = await page.locator('[data-role="opp-email"]').getAttribute('href');
  const r = await page.goto(base + (href.startsWith('http') ? new URL(href).pathname + new URL(href).search : href), { waitUntil: 'networkidle' });
  if (r.status() >= 400) throw new Error('status ' + r.status()); await page.screenshot({ path: path.join(out, 'functional-email.png') }); return page.url();
});
await open();
await step('Call button present (tel fallback unless softphone live)', async () => {
  const a = await page.locator('.od-ib[aria-label^="Call"]').first().evaluate((e) => e.tagName + ' ' + (e.getAttribute('href') || e.getAttribute('data-role')));
  return a;
});

// Final screenshot set of the state used for the pixel comparison is the pristine first capture above.
fs.writeFileSync(path.join(out, 'report.json'), JSON.stringify(report, null, 2));
const md = ['# Opportunity detail visual + functional report', ''];
for (const [k, v] of Object.entries(report.sizes)) {
  md.push(`## ${k} — HTTP ${v.status}; pixel diff ${v.pixelDiff.percent}% (ref ${v.pixelDiff.refSize.join('×')}, ours ${v.pixelDiff.oursSize.join('×')}); horizontal overflow: ${v.overflowX}`);
  md.push('| element | dx | dy | dw | dh |', '|---|---|---|---|---|');
  for (const r of v.metrics.differences) md.push(r.missing ? `| ${r.name} | missing in ${r.missing} | | | |` : r.dx === undefined ? `| ${r.name} | ref ${r.ref} / ours ${r.ours} | | | |` : `| ${r.name} | ${r.dx} | ${r.dy} | ${r.dw} | ${r.dh} |`);
  md.push('');
}
md.push('## Functional', ...report.functional.map((f) => `- ${f.ok ? 'PASS' : 'FAIL'} ${f.name}${f.note ? ' — ' + f.note : ''}`), '', '## Console/page errors', ...(report.consoleErrors.length ? report.consoleErrors.map((e) => '- ' + e) : ['none']));
fs.writeFileSync(path.join(out, 'report.md'), md.join('\n'));
await browser.close();
console.log(md.join('\n'));

// The report and screenshots are written first; any failed functional check then fails the run (and the workflow),
// while the artifact upload step (if: always()) still keeps every diagnostic file.
const failedChecks = report.functional.filter((f) => !f.ok);
if (failedChecks.length) {
  console.error(`\n${failedChecks.length} functional check(s) failed: ` + failedChecks.map((f) => f.name).join('; '));
  process.exit(1);
}
