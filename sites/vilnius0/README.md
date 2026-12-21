# Vilnius už 0 € (vilnius0.lt)

A one-page static site: a Lithuanian student map of free places and events in Vilnius (museums, parks, panoramas). The page is a single self-contained `site/index.html` (inline CSS and JavaScript; map tiles load from OpenStreetMap), supplied by the owner.

## Layout
- `site/index.html`: the page. Canonical `https://vilnius0.lt/`, description and Open Graph tags were added to its head.
- `site/404.html`, `site/robots.txt`, `site/sitemap.xml`: the 404 page and the search files.
- `public/preview92601947/index.html`: a hidden, noindex preview copy (`https://motiongrovebooth.com/preview92601947/index.html`).

## How it is served
`vilnius0.lt` is registered under `hosts` in `sites/site-leads.json`, so the MotionGrove app serves `sites/vilnius0/site` at the root of that domain (`app/Http/Middleware/ServeStaticSiteHost.php`); `www.vilnius0.lt` redirects to the apex. DNS: A records for `@` and `www` to the MotionGrove server, plus a Let's Encrypt certificate for both names on the Forge site.

## Leads
The page has no form, so no leads are sent. The registry entry has no phone or business id on purpose: posts to `/site-leads/vilnius0` are refused. Add both (and a form) before using it for leads.

## Updating
Edit `site/index.html`, then copy it to the preview folder (add `<meta name="robots" content="noindex, nofollow">` after the canonical link) and keep the same digits.
