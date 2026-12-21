// Render site/assets/logo.png (mark + wordmark on white, used in the LocalBusiness markup).
// Usage: node tools/logo.js   (Playwright must be installed)
const { chromium } = require("playwright");
const path = require("path");
const HTML = `<body style="margin:0;background:#fff"><div style="width:600px;height:600px;display:flex;align-items:center;justify-content:center;gap:22px">
<svg width="110" height="130" viewBox="0 0 44 52"><g fill="none" stroke-width="2.5"><path d="M3 50V22a19 19 0 0 1 38 0v28" stroke="#a24a4f"/><path d="M11 50V22a11 11 0 0 1 22 0v28" stroke="#c9a24a"/></g></svg>
<div style="font:600 64px/0.95 Georgia,serif;letter-spacing:.06em;text-transform:uppercase;color:#7e343a">Lumina Aura<div style="font:700 24px Arial,sans-serif;letter-spacing:.38em;margin-top:12px;color:#a24a4f">Events</div></div></div></body>`;
(async () => {
  const b = await chromium.launch(); const pg = await b.newPage({ viewport: { width: 600, height: 600 } });
  await pg.setContent(HTML);
  await pg.screenshot({ path: path.join(__dirname, "..", "site", "assets", "logo.png") });
  await b.close();
})();
