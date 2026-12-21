// Playwright pass over the built site: no 4xx responses, no script errors, and the quote form against the three
// MotionGrove answers (200, 422, 503). Usage (from sites/djkue): node tools/browser_check.js [site dir]
const { chromium } = require("playwright");
const http = require("http"), fs = require("fs"), path = require("path");
const root = path.resolve(process.argv[2] || path.join(__dirname, "..", "site"));
const types = { ".html": "text/html", ".css": "text/css", ".js": "text/javascript", ".webp": "image/webp", ".png": "image/png", ".woff2": "font/woff2", ".svg": "image/svg+xml", ".xml": "text/xml", ".txt": "text/plain" };
const srv = http.createServer((q, r) => {
  let p = decodeURIComponent(q.url.split("?")[0]); let f = path.join(root, p);
  if (fs.existsSync(f) && fs.statSync(f).isDirectory()) f = path.join(f, "index.html");
  if (!fs.existsSync(f)) { r.writeHead(404); return r.end("nf"); }
  r.writeHead(200, { "content-type": types[path.extname(f)] || "application/octet-stream" }); fs.createReadStream(f).pipe(r);
});
(async () => {
  await new Promise(ok => srv.listen(0, ok)); const base = "http://localhost:" + srv.address().port;
  const b = await chromium.launch(); const bad = []; let pages = 0, fails = 0;
  const walk = d => fs.readdirSync(d, { withFileTypes: true }).flatMap(e => e.isDirectory() ? walk(path.join(d, e.name)) : [path.join(d, e.name)]);
  const urls = walk(root).filter(f => f.endsWith("index.html")).map(f => "/" + path.relative(root, path.dirname(f)).replace(/\\/g, "/") + "/").map(u => u === "/./" ? "/" : u);
  const page = await (await b.newContext({ viewport: { width: 1280, height: 800 } })).newPage();
  page.on("pageerror", e => bad.push("script error: " + e.message));
  page.on("response", r => { if (r.status() >= 400 && !r.url().includes("maps.google") && !r.url().includes("/site-leads/") && !r.url().includes("favicon.ico")) bad.push(r.status() + " " + r.url()); });
  page.on("requestfailed", r => { if (!/google|ERR_ABORTED/.test(r.url() + r.failure().errorText)) bad.push("failed " + r.url()); });
  for (const u of urls) { await page.goto(base + u, { waitUntil: "load" }); pages++; }
  if (fs.existsSync(path.join(root, "404.html"))) { await page.goto(base + "/404.html"); pages++; }
  // quote form: 200, 422, 503, with the body that was posted
  const ep = "https://getmotiongrove.com/site-leads/djkue";
  await page.goto(base + "/contact/");
  const form = page.locator("form[data-quote]").first();
  const fill = async () => { await form.locator("[name=name]").fill("Test Host"); await form.locator("[name=phone]").fill("3525550101"); await form.locator("[name=email]").fill("t@example.com");
    await form.locator("[name=event_date]").fill("2027-05-01"); await form.locator("[name=venue]").fill("Tampa"); await form.locator("[name=guests]").fill("80");
    await form.locator("[name=event_type]").selectOption({ index: 1 });
    await form.locator("[name=service]").selectOption({ index: 1 }); await form.locator("[name=message]").fill("Wedding"); };
  const msg = form.locator(".form-msg"); let posted;
  await page.route(ep, r => { posted = new URLSearchParams(r.request().postData()); r.fulfill({ status: 200, contentType: "application/json", body: '{"ok":true}' }); });
  await fill(); await form.locator("button[type=submit]").click(); await page.waitForFunction(s => /Thank you/.test(document.querySelector(s).textContent), "form .form-msg");
  const cleared = (await form.locator("[name=name]").inputValue()) === "";
  // every field the form shows is posted, under its standard name (see "standard_fields" in sites/site-leads.json)
  const shown = await form.locator("[name]").evaluateAll(els => els.map(e => e.name));
  const need = [...new Set(["name", "phone", "email", "event_date", "event_type", "venue", "guests", "service", "message", "website", "source_page", ...shown])];
  const miss = need.filter(k => !posted.has(k));
  console.log("200 ->", (await msg.textContent()).trim(), "| cleared:", cleared, "| missing fields:", miss.join(",") || "none", "| source_page:", posted.get("source_page"));
  if (!cleared || miss.length) fails++;
  await page.unroute(ep); await page.route(ep, r => r.fulfill({ status: 422, contentType: "application/json", body: '{"ok":false,"errors":{"phone":["The phone is not valid."]}}' }));
  await fill(); await form.locator("button[type=submit]").click(); await page.waitForFunction(s => /phone/i.test(document.querySelector(s).textContent), "form .form-msg");
  console.log("422 ->", (await msg.textContent()).trim()); 
  await page.unroute(ep); await page.route(ep, r => r.fulfill({ status: 503, body: "" }));
  await fill(); await page.route("mailto:*", r => r.abort());
  page.once("framenavigated", f => { mailto = f.url(); });
  const nav = page.waitForEvent("requestfailed", { timeout: 4000 }).catch(() => null);
  await form.locator("button[type=submit]").click(); await page.waitForFunction(s => /email app/i.test(document.querySelector(s).textContent), "form .form-msg");
  console.log("503 ->", (await msg.textContent()).trim(), "| fallback address (data-quote):", await form.getAttribute("data-quote"));
  if ((await form.getAttribute("data-quote")) !== "events@dj-kue.com") fails++;
  console.log("pages visited:", pages, "| problems:", bad.length ? bad : "none");
  await b.close(); srv.close(); process.exit(bad.length || fails ? 1 : 0);
})();
