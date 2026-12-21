# Z and Z 360 Photobooth Rentals: website (Bold Black & Gold)

A static website for Z and Z 360 Photobooth Rentals (short name ZandZ360), a Houston, TX photo booth company. 23 pages plus a 404, built from the Claude Design export "E · Bold Black & Gold" on the same page layout as `sites/maephotobooth/`.

## Layout

```
site/            the finished website: upload this folder to any static host
  index.html     home page; every other page is <path>/index.html
  assets/        css, js, fonts (Anton and Space Grotesk, SIL OFL: see assets/fonts/LICENSES.txt)
  media/         photos (WebP, max 1600 px) and videos (H.264 MP4 + WebP poster), named after what they show
  sitemap.xml, robots.txt, 404.html
content/         one JSON file per page, plus:
  _seo.json      title, meta description, H1 and subtitle for every page
  _alt.json      alt text for every photo and video, written by looking at each one
  _media.json    media id -> file, size and kind
  _originals.json  the owner's uploaded originals and the old-site media that were used
  _reviews.json  the real reviews, word for word (add more here)
  _local.json    venues and vendors recommended on each city page, with their sources
tools/
  media.py       originals -> site/media (+ _media.json, _alt.json)
  name_media.py  renames media after their alt text
  build.py       content -> site/**/index.html (the BIZ block holds name, phone, links, hours)
  seo_check.py   the SEO audit (exit 1 on any FIX)
  preview.py     copies the site to a noindex client-preview folder (not used for this task)
```

## Rebuild

```
cd sites/zandz360
python3 -I tools/build.py
python3 -I tools/seo_check.py      # 0 FIX expected; OWNER lines need the business
cd site && python3 -m http.server 8000     # preview at http://localhost:8000
```

Pages link with folder URLs (`events/wedding-photo-booth-rental/`), so view them through a web server.

## Update reviews and recommendations

- **Reviews:** add objects to `content/_reviews.json` (`name`, `role`, `source` = `Google` or other, `text` word for word, `topics`). Each service, event and city page shows 2–3, picked at random but seeded by the page slug, so rebuilds are stable. A review whose `topics` match a page leads on it. Never write or paraphrase a review.
- **Venues and vendors:** edit `content/_local.json` (3–6 venues and 2–4 vendors per city, one line each). Check that each one still exists and is open; the `sources` list records where each came from. Re-check yearly.
- **Prices, hours, phone, links:** the `BIZ` block in `tools/build.py` and the price text in `content/*.json` (search for `$`).
- **New photos or videos:** add the original to `content/_originals.json` with alt text, run `tools/media.py <originals> <design assets> <old media>`, then `tools/name_media.py`, then rebuild.

## Before going live

- **How leads reach MotionGrove:** every quote form posts to `https://getmotiongrove.com/site-leads/zandz360` (read from `../site-leads.json` by `tools/build.py`). The server finds the business by the phone in the registry entry (`+13463276119`, as on the Google profile; `business_uid` is null) and files each lead as a Contact, an Opportunity and a submission of the form "Website quote request (zandz360)", which is created on the first lead. Posts are accepted only from the registry's `origins`: motiongrovebooth.com (the preview) and zandz360.com, each with and without `www`. If the business is not found, has no Forms access on its plan, or the visitor is offline, the page falls back to the visitor's email app addressed to the business email, so a lead is never lost. The form uses the standard field names from `standard_fields` in `sites/site-leads.json` (name, phone, email, event_date, event_type, venue, guests, service, message), a hidden honeypot field (`website`) and a `source_page` the script adds; `tools/seo_check.py` checks all of it, including that no other name is posted. Each answer is saved to the business's matching contact field, created automatically on the first lead (Event date, Event type, Guest count, Venue, Service requested, Inquiry message), before automations run, and staff alerts list the inquiry's own details. `php artisan site-leads:repair --site=zandz360` is a read-only dry run of the form's mappings and of past leads whose details can be restored (see `app/Console/Commands/SiteLeadsRepairCommand.php`). After a deploy, send one real test request and confirm it appears in the account.
- **Reviews, rating and review count:** only 5 real reviews could be collected; send more and the Google rating and count (see `SEO-AUDIT.md`).
- **Google profile:** confirm hours, address (service-area listing?) and the Instagram handle match `BIZ`.
- **Domain:** canonical URLs and the sitemap assume https://zandz360.com/.
- **Videos:** the clips are guests' faces and names from past events; keep the owner's permission on record.
