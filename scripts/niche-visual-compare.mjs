// Visual + structural comparison of two niche versions of the outreach website (photo booth vs photographer).
//
// Input: a directory of page dumps named "<niche>__<page>.html" (first line = HTTP status, rest = HTML), produced by rendering
// each page of each niche host with fictional fixtures (see docs/marketing/NICHE-WEBSITES.md). Static assets are served from
// ./public, so nothing is fetched from a MotionGrove server; Google Fonts load for both versions alike.
//
// Usage: node scripts/niche-visual-compare.mjs <dumpDir> <outDir> [nicheA=booth] [nicheB=photo]
// Output: <outDir>/<page>__<width>__{booth,photo}.png, <outDir>/side/<page>__<width>.png (A | B) and report.json with, per
// page and width: horizontal overflow, clipped text, document height, and the layout "skeleton" difference (element boxes
// ignoring text), so wording-only differences are told apart from structural ones.
import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';

// Playwright is resolved like a CommonJS module so a globally installed one works (NODE_PATH=$(npm root -g)).
const { chromium } = createRequire(import.meta.url)('playwright');
const [dumpDir, outDir, A = 'booth', B = 'photo'] = process.argv.slice(2);
const WIDTHS = [1440, 768, 390, 320];
const PAGES = (process.env.PAGES || 'home,home_variant_a,home_variant_b,hub,check,local,ads,website,thanks,result_quotes,tie').split(',');
const PUBLIC = path.resolve('public');
const MIME = { '.css': 'text/css', '.js': 'application/javascript', '.png': 'image/png', '.jpg': 'image/jpeg', '.svg': 'image/svg+xml', '.webp': 'image/webp', '.ico': 'image/x-icon' };

fs.mkdirSync(path.join(outDir, 'side'), { recursive: true });
const browser = await chromium.launch();
const report = [];

async function shot(niche, name, width) {
  const raw = fs.readFileSync(path.join(dumpDir, `${niche}__${name}.html`), 'utf8');
  const html = raw.slice(raw.indexOf('\n') + 1);
  const ctx = await browser.newContext({ viewport: { width, height: 900 }, deviceScaleFactor: 1 });
  const page = await ctx.newPage();
  await page.route('**/*', (route) => {
    const url = new URL(route.request().url());
    if (/\.test$|getmotiongrove\.example$/.test(url.hostname)) {
      if (url.pathname === '/__page') return route.fulfill({ status: 200, contentType: 'text/html', body: html });
      const file = path.join(PUBLIC, decodeURIComponent(url.pathname));
      if (file.startsWith(PUBLIC) && fs.existsSync(file) && fs.statSync(file).isFile()) {
        return route.fulfill({ status: 200, contentType: MIME[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file) });
      }
      return route.fulfill({ status: 204, body: '' });   // analytics beacons etc.: nothing leaves the machine
    }
    return route.continue();   // fonts only
  });
  await page.goto('http://photobooth.test/__page', { waitUntil: 'networkidle' });
  await page.evaluate(() => document.fonts.ready);
  const file = path.join(outDir, `${name}__${width}__${niche}.png`);
  await page.screenshot({ path: file, fullPage: true });
  const metrics = await page.evaluate(() => {
    const de = document.documentElement;
    const clipped = [];
    const skeleton = [];
    for (const el of document.querySelectorAll('body *')) {
      const cs = getComputedStyle(el);
      if (cs.display === 'none' || cs.visibility === 'hidden') continue;
      const r = el.getBoundingClientRect();
      if (r.width === 0 && r.height === 0) continue;
      if (el.scrollWidth > el.clientWidth + 1 && ['hidden', 'clip'].includes(cs.overflowX) && el.children.length === 0 && el.textContent.trim()) clipped.push(el.tagName + '.' + el.className + ': ' + el.textContent.trim().slice(0, 50));
      if (!el.children.length) continue;
      skeleton.push([el.tagName, Math.round(r.width), cs.fontSize, cs.fontWeight, cs.color, cs.backgroundColor].join('|'));
    }
    return { scrollWidth: de.scrollWidth, clientWidth: de.clientWidth, overflowX: de.scrollWidth > de.clientWidth + 1, height: de.scrollHeight, clipped, skeleton };
  });
  await ctx.close();
  return metrics;
}

for (const name of PAGES) {
  for (const width of WIDTHS) {
    const a = await shot(A, name, width);
    const b = await shot(B, name, width);
    // Layout skeleton: container tag/width/font-size/weight/colours in document order. Wording changes text only.
    const sa = a.skeleton, sb = b.skeleton;
    const same = sa.length === sb.length ? sa.filter((v, i) => v === sb[i]).length : null;
    report.push({
      page: name, width,
      overflow: { [A]: a.overflowX, [B]: b.overflowX },
      height: { [A]: a.height, [B]: b.height },
      clipped: { [A]: a.clipped.length, [B]: b.clipped.length },
      containers: { [A]: sa.length, [B]: sb.length },
      identicalContainers: same,
    });
    // Side by side (A left, B right) in one PNG.
    const left = fs.readFileSync(path.join(outDir, `${name}__${width}__${A}.png`)).toString('base64');
    const right = fs.readFileSync(path.join(outDir, `${name}__${width}__${B}.png`)).toString('base64');
    const ctx = await browser.newContext({ viewport: { width: width * 2 + 24, height: 600 } });
    const p = await ctx.newPage();
    await p.setContent(`<body style="margin:0;background:#888;display:flex;gap:24px;align-items:flex-start"><div><div style="font:700 14px sans-serif;color:#fff;padding:4px">${A}</div><img style="display:block;width:${width}px" src="data:image/png;base64,${left}"></div><div><div style="font:700 14px sans-serif;color:#fff;padding:4px">${B}</div><img style="display:block;width:${width}px" src="data:image/png;base64,${right}"></div></body>`);
    await p.screenshot({ path: path.join(outDir, 'side', `${name}__${width}.png`), fullPage: true });
    await ctx.close();
  }
}
fs.writeFileSync(path.join(outDir, 'report.json'), JSON.stringify(report, null, 2));
await browser.close();
const bad = report.filter((r) => r.overflow[A] || r.overflow[B]);
console.log(`${report.length} comparisons; pages with horizontal overflow: ${bad.length}`);
for (const r of report) console.log(`${r.page.padEnd(16)} ${String(r.width).padStart(4)}  overflow ${A}:${r.overflow[A]} ${B}:${r.overflow[B]}  height ${r.height[A]}/${r.height[B]}  containers ${r.containers[A]}/${r.containers[B]} identical:${r.identicalContainers}  clipped ${r.clipped[A]}/${r.clipped[B]}`);
