// Capture one page of the reference site or of a frozen generated dump, at one set of widths, under fixed browser conditions.
// usage: node capture.js ref|gen <name> <path-or-slug> <widths> <outdir> [dumpdir]
// ref: <path-or-slug> is the reference path ("/petalphotoboothrental"); gen: the dump's html name without ".html".
const { chromium } = require('playwright'); const fs = require('fs'); const path = require('path'); const http = require('http');
const [,, kind, name, target, ws, outdir, dump] = process.argv; const widths = ws.split(',').map(Number);
const PUBLIC = path.resolve(__dirname, '../../../../public'); fs.mkdirSync(outdir, { recursive: true });
let srv = null;
if (kind === 'gen') {
  srv = http.createServer((q, r) => { const u = decodeURI(q.url.split('?')[0]); const f = u.startsWith('/g/') ? path.join(dump, u.slice(3)) : path.join(PUBLIC, u);
    if (fs.existsSync(f) && fs.statSync(f).isFile()) { r.setHeader('content-type', { '.css': 'text/css', '.html': 'text/html', '.js': 'text/javascript', '.webp': 'image/webp', '.png': 'image/png', '.jpg': 'image/jpeg', '.gif': 'image/gif', '.svg': 'image/svg+xml', '.woff2': 'font/woff2' }[path.extname(f)] || 'application/octet-stream'); r.end(fs.readFileSync(f)); } else { r.statusCode = 404; r.end(''); } }).listen(8777);
}
(async () => {
  const b = await chromium.launch(); const meta = {};
  for (const w of widths) {
    const ctx = await b.newContext({ viewport: { width: w, height: 900 }, deviceScaleFactor: 1 }); const p = await ctx.newPage(); let url;
    if (kind === 'gen') {
      // the stored html is served unchanged except that its absolute site origin is pointed at the local server (a separate .local.html copy)
      const html = fs.readFileSync(`${dump}/${target}.html`, 'utf8').replace(/http:\/\/(?:127\.0\.0\.1|localhost)\/images\//g, 'http://localhost:8777/g/images/').replace(/http:\/\/(?:127\.0\.0\.1|localhost)\//g, 'http://localhost:8777/');
      fs.writeFileSync(`${dump}/${target}.local.html`, html); url = `http://localhost:8777/g/${target}.local.html`;
    } else url = 'https://kalebhillphotobooth.com' + target;
    await p.goto(url, { waitUntil: 'networkidle', timeout: 90000 }).catch(() => {});
    await p.addStyleTag({ content: '*,*::before,*::after{animation:none!important;transition:none!important;caret-color:transparent!important;scroll-behavior:auto!important}::selection{background:transparent!important}' });
    await p.evaluate(async () => { for (let y = 0; y < document.body.scrollHeight; y += 400) { window.scrollTo(0, y); await new Promise(r => setTimeout(r, 120)); } window.scrollTo(0, 0); await document.fonts.ready; window.getSelection().removeAllRanges(); });
    await p.waitForTimeout(1200);
    await p.screenshot({ path: `${outdir}/${kind}-${name}-${w}.png`, fullPage: true });
    meta[w] = await p.evaluate(() => ({ height: document.documentElement.scrollHeight, scrollWidth: document.documentElement.scrollWidth, clientWidth: document.documentElement.clientWidth, fonts: [...document.fonts].filter(f => f.status === 'loaded').map(f => f.family.replace(/"/g, '')).sort().filter((v, i, a) => a.indexOf(v) === i) }));
    await ctx.close();
  }
  fs.writeFileSync(`${outdir}/${kind}-${name}.meta.json`, JSON.stringify(meta)); await b.close(); if (srv) srv.close();
})();
