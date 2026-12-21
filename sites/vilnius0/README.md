# Vilnius už 0 € (vilnius0.lt)

A one-page static site: a Lithuanian student map of free places and events in Vilnius (museums, parks, panoramas). The page is a single self-contained `site/index.html` (inline CSS and JavaScript; map tiles load from OpenStreetMap), supplied by the owner.

## Layout
- `site/index.html`: the page. Canonical `https://vilnius0.lt/`, description and Open Graph tags were added to its head.
- `site/404.html`, `site/robots.txt`, `site/sitemap.xml`: the 404 page and the search files.
- `public/preview92601947/index.html`: a hidden, noindex preview copy (`https://motiongrovebooth.com/preview92601947/index.html`).

## How it is served
`vilnius0.lt` is registered under `hosts` in `sites/site-leads.json`, so the MotionGrove app serves `sites/vilnius0/site` at the root of that domain (`app/Http/Middleware/ServeStaticSiteHost.php`); `www.vilnius0.lt` redirects to the apex. DNS: A records for `@` and `www` to the MotionGrove server, plus a Let's Encrypt certificate for both names on the Forge site.

## Leads
The page has no form, so no leads are sent. Its registry entry says `"leads": false`: it is in `sites/site-leads.json` only for `hosts`, so `site-leads:check` and `site-leads:repair` report it as hosting only, not as a broken connection, and posts to `/site-leads/vilnius0` are refused. To take leads later, add a form, a phone and a `business_uid`, and remove `"leads": false`.

## Updating
Edit `site/index.html`, then copy it to the preview folder (add `<meta name="robots" content="noindex, nofollow">` after the canonical link) and keep the same digits.
