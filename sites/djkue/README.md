# DJ Kue Events: website

A static local-SEO site for DJ Kue Events (Tampa, Florida), built from dj-kue.com, in the look of the Claude Design mockup (red, black and white; Barlow Condensed italic; slanted shapes). Same page set and tools as `sites/maephotobooth`.

## Layout

```
site/        the finished website (30 files named index.html, 404.html, sitemap.xml, robots.txt)
  assets/    css, js, fonts (Barlow and Barlow Condensed, SIL OFL: licences beside them), logo, favicon
  media/     every photo from dj-kue.com as WebP (max 1600 px), named after what it shows
content/     page copy (JSON) and: _seo.json (title, description, H1 and display line per page), _alt.json (alt text written
             from the photos), _media.json, _reviews.json (client testimonials), _local.json (venues and vendors per city)
tools/
  make_content.py   writes content/<page>.json and _seo.json (the authored copy)
  media.py          downloaded originals -> site/media + _media.json (python3 -I tools/media.py <originals folder>)
  build.py          content -> site/**/index.html
  seo_check.py      the audit; exit 1 on any FIX
  browser_check.js  Playwright: every page loads with no 4xx or script error; the quote form against 200, 422 and 503
  preview.py        copy of site/ for the no-login preview link (noindex)
```

## Rebuild

```
cd sites/djkue
python3 -I tools/make_content.py   # only if you edited the copy there
python3 -I tools/build.py
python3 -I tools/seo_check.py      # 0 FIX expected; OWNER lines need the business
NODE_PATH=$(npm root -g) node tools/browser_check.js
```

Preview locally: `cd site && python3 -m http.server 8000`.

## Leads reach MotionGrove

Every quote form posts to `https://getmotiongrove.com/site-leads/djkue` (registered in `sites/site-leads.json`, phone +13525739572). The lead lands in that business's MotionGrove account as a Contact, an Opportunity and a submission of "Website quote request (djkue)", created on the first lead. If the business is not found, has no Forms access, or MotionGrove is unreachable, the page opens the visitor's email app addressed to events@dj-kue.com. To pin the business, set `business_uid` in the registry entry.

Fields (the standard names in `standard_fields` of `sites/site-leads.json`): `name`, `phone` (both required), `email`, `event_date`, `event_type`, `guests`, `venue`, `service`, `message`, the `website` honeypot and `source_page`. Each answer is saved to the business's matching contact field, created automatically on the first lead (Event date, Event type, Guest count, Venue, Service requested, Inquiry message), before automations run, and staff alerts list the inquiry's own details. `php artisan site-leads:repair --site=djkue` is a read-only dry run of the form's mappings and of past leads whose details can be restored (see `app/Console/Commands/SiteLeadsRepairCommand.php`). `tools/browser_check.js` checks that every field the form shows is posted.

## Preview link

`public/preview22474927/` is the hidden, noindex copy served at `https://motiongrovebooth.com/preview22474927/index.html` once `main` is deployed. Regenerate it after every rebuild: `python3 -I tools/preview.py ../../public/preview22474927`. The business's own domain is not connected (the registry entry has no `hosts`).

## Update reviews and recommendations

- Reviews: add `{"name", "topic", "text"}` to `content/_reviews.json` (word for word, with the client's name). Pages show a seeded random 2–3.
- Venues and vendors: edit `content/_local.json` per city and re-check that each is still open once a year.
- Business facts (phone, email, hours, Google link, socials) are the `BIZ` block in `tools/build.py` and the constants at the top of `tools/seo_check.py`.

## Before going live

See "What still needs the owner" in `SEO-AUDIT.md`: the Google Business Profile (name, address, hours, rating, place ID, review link) could not be opened while building and must be confirmed and put in `BIZ`.
