# Big Bang Fotos — website

A static, local-SEO-audited website for Big Bang Fotos (photo booth rental, 650 Ponce De Leon Ave NE, Atlanta, GA 30308), built from bigbangfotos.com's own content, photos and videos plus the Google Business Profile.

**Design.** No Claude Design export was attached to this task, so the look is derived from the logo's starburst: ink black, burst yellow, comic red and cream, hard offset shadows and a halftone dot hero. Fonts are Anton (headings) and Inter (text), self-hosted as WOFF2 under the SIL OFL (`site/assets/fonts/LICENSES.txt`). To restyle, change the tokens at the top of `site/assets/css/site.css`.

## Layout

```
site/        the finished website (upload to any static host); every page is <path>/index.html
  assets/    css, js, fonts, favicon
  media/     photos (WebP, max 1600 px) and videos (H.264 MP4 + poster), named after what they show
content/     page copy (JSON) and
  _seo.json      title, meta description, H1 and subtitle for every page
  _alt.json      alt text for every photo and video, written by looking at each one (key = original file id)
  _media.json    original id -> local file, size and kind (written by tools/media.py)
  _reviews.json  real Google reviews, word for word (empty: see below)
  _local.json    recommended venues and vendors per city page, with source URLs
tools/
  media.py       original photos/videos -> site/media + content/_media.json (file names come from the alt text)
  build.py       content -> site/**/index.html, sitemap.xml, robots.txt, 404.html
  seo_check.py   SEO audit of the built site; exit 1 on any FIX
  preview.py     noindex copy of the site for the client preview folder under public/
```

27 pages: home, photo booth rental overview, seven booth pages (print, digital, 360, AI, glam, roamer, scribble), wedding / corporate / private event pages, an event photographer page (own menu item, sample photos in `site/media`), add-ons, gallery, about, FAQ, contact, get-a-quote, a locations hub and seven city pages (Atlanta, Smyrna, Marietta, Sandy Springs, Roswell, Alpharetta, Cumming), plus a 404. URLs of the old Wix site are kept (for example `/360-photo-booth/`, `/print-photo-booth-1/`, `/private-events/`).

## Rebuild

```
cd sites/bigbangfotos
python3 -I tools/build.py
python3 -I tools/seo_check.py        # 0 FIX expected; OWNER lines need the business
```

Preview locally with `cd site && python3 -m http.server 8000`.

## Updating things

- **Reviews:** put real Google reviews in `content/_reviews.json` as `[{"name": "...", "stars": 5, "text": "..."}]`, word for word. Every service, event and city page then shows a random 2–3 (seeded by page, so rebuilds are stable). Never paraphrase or invent a review.
- **Venues and vendors:** edit `content/_local.json` and re-check each business yearly.
- **New photos:** download the original into a folder, add its alt text to `content/_alt.json` (key = file name without extension), run `python3 -I tools/media.py <folder>`, then use its alias or id in `tools/build.py` / the page JSON.
- **Facts** (name, address, phone, hours, rating, review count, Google links) live in the `BIZ` block at the top of `tools/build.py`.

## Before going live

- **Quote form → MotionGrove:** every quote form posts to `https://getmotiongrove.com/site-leads/bigbangfotos`, registered in `sites/site-leads.json` (business found by its phone, +1 404-918-1205, or a `business_uid` if set there). The lead lands in that business's MotionGrove account as a submission of the form "Website quote request (bigbangfotos)", which MotionGrove creates on the first lead, with a Contact and an Opportunity. Fields (the standard names in `standard_fields` of `sites/site-leads.json`): `name`, `phone` (both required), `email`, `event_date`, `event_type`, `guests`, `venue`, `service` (the booth), `message`, a hidden `website` honeypot and `source_page`. Each answer is saved to the business's matching contact field, created automatically on the first lead (Event date, Event type, Guest count, Venue, Service requested, Inquiry message), before automations run, and staff alerts list the inquiry's own details. `php artisan site-leads:repair --site=bigbangfotos` is a read-only dry run of the form's mappings and of past leads whose details can be restored (see `app/Console/Commands/SiteLeadsRepairCommand.php`). Pages published before the event type had its own name posted it as `service`; the registry's `field_aliases` still files those under Event type. If MotionGrove refuses (business not found or not unique, no Forms access on its plan) or is unreachable, the page opens the visitor's email app addressed to contactus@bigbangfotos.com instead, so no lead is lost. `tools/seo_check.py` verifies the endpoint, fields and registry entry. Server side: `app/Library/SiteLeads`. No CRM token is ever stored in the site.
- **Reviews:** add real reviews (see above).
- **Google Business Profile:** confirm the exact profile name (Maps shows "Big Bang Fotos | Photo Booth Rental Atlanta"; the site uses "Big Bang Fotos"), the hours and the Facebook page, then keep the site's NAP identical.
- **Domain:** the site is served at https://bigbangfotos.com by the MotionGrove app (`hosts` in `sites/site-leads.json`, `app/Http/Middleware/ServeStaticSiteHost.php`); `www.bigbangfotos.com` redirects to it. Canonical URLs and the sitemap use the apex (`ORIGIN` in `tools/build.py`). The preview copy is noindex.
