# Niche marketing websites

MotionGrove serves one marketing/Free Tools design on several niche domains.
The design, routes, CSS, JS and backend are shared; only a copy dictionary differs.

| Domain | Niche key | Host env var |
| --- | --- | --- |
| motiongrovebooth.com (+www) | `photobooth` | `MARKETING_PHOTOBOOTH_HOSTS` |
| motiongrovephotos.com (+www) | `photographer` | `MARKETING_PHOTOGRAPHER_HOSTS` |

## Architecture
- `resources/niches/<key>.php` holds every customer-facing string, SEO field and niche flag (`id.*`, `seo.*`, `landing.*`, `hub.*`, `check.*`, `review.*`, `tools.*`, `website.*`).
- `App\Library\Marketing\Niche` reads it (`$n['landing.eyebrow']`); missing keys throw. `NicheDictionaryTest` asserts both niches define identical key sets.
- `Context::landingHosts()` is every niche host; routing (`routes/marketing.php`, `LandingHostOnly`) and `TrustHosts` use it, so a new host needs no routing change.
- Flags: `id.og` (Open Graph tags), `seo.clean_canonical` (https apex canonical), `id.testimonials` (the photographer niche shows none, since none exist).
- Booking handoff (`BookingHandoff`) sends visitors to the main-site `/book-demo` with industry, UTMs, click IDs and CTA slot.
- Free Tool review requests create a Contact and a `FreeToolRequest` on the designated internal business; `source` records `niche` and `domain`.
- Website Analytics: platform events store the site domain in the existing `landing` column. The platform-owner "Website" filter selects one domain or all combined. Events recorded before this change have no domain and appear only in the combined view. Booking confirmation is deduped per appointment.

## Adding a niche
1. Copy `resources/niches/photographer.php`, rewrite every value.
2. Add the host list under `landing.niches` in `config/marketing.php` plus an env var.
3. Add a row in `MarketingSites`, if the label differs.
4. Add tests alongside `PhotographerSiteTest`.

## Public URLs (apex and www)
`/`, `/?utm_content=variant_a`, `/?utm_content=variant_b`, `/free-tools`, `/free-tools/booking-check`, `/free-tools/local-search-review`, `/free-tools/google-ads-review`, `/website`, `/website/thank-you`.

## Visual comparison
`node scripts/niche-visual-compare.mjs <dumpDir> <outDir>` renders both niches at 1440/768/390/320 px with Playwright, reports overflow, clipping and skeleton metrics, and writes side-by-side PNGs.

## Release steps for motiongrovephotos.com (owner)
DNS is already set (A @ -> 162.243.175.79, CNAME www -> motiongrovephotos.com). Do these only after this change is deployed:
1. Forge: on the existing MotionGrove site, add `motiongrovephotos.com` and `www.motiongrovephotos.com` as domains/aliases.
2. SSL: Forge -> SSL -> Let's Encrypt for both names, once DNS resolves.
3. Env: none needed, since `MARKETING_PHOTOGRAPHER_HOSTS` defaults to `motiongrovephotos.com`; set it only to override. Trusted hosts follow automatically.
4. Turnstile: add `motiongrovephotos.com` and `www.motiongrovephotos.com` to the Cloudflare widget's hostnames, and to `TURNSTILE_ALLOWED_HOSTNAMES` if that is set.
5. Cache: `php artisan config:cache && php artisan view:clear`, then reload PHP-FPM and restart queue workers (normal deploy script).
6. Migrations: none required.
7. Optional: add a "Photography" option to the demo form's industry dropdown, so the `industry=photography` preselect takes effect (the dropdown has none today).
8. Smoke test: load apex and www for each URL above, submit one Free Tool review with a test address, and open `/book-demo` from a CTA to check UTMs carry over.
