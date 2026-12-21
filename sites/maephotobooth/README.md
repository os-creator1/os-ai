# Mae Photo Booths — website (Midnight glam)

A static rebuild of maephotobooth.com in the **Home · Midnight glam** design.

- **Content:** all 36 pages of maephotobooth.com (home, about, contact, gallery, testimonials, blog index and its 6 posts, services, the 6 booth/service pages, 5 event pages, 9 location pages). The pages keep their text, FAQs, Google reviews and photos, and the videos are re-encoded smaller.
- **SEO fixes** (see `SEO-AUDIT.md`): one title, description and keyword H1 per page; the business name, address, phone and hours exactly as on the Google Business Profile; Google profile links and maps; reviews, nearby-area links and maps on city pages; LocalBusiness, Service and BreadcrumbList markup; written alt text and descriptive file names for every photo and video; a 404 page.
- **Content corrections:** the old site had graduation copy on `/events/party-photo-booth-rental/` and digital-booth copy on `/events/photo-booth-for-graduation-parties/`. The graduation copy now sits on the graduation URL; the party page is assembled from Mae's own party, birthday and quinceañera copy found elsewhere on the site. The off-topic digital copy was dropped (it is in git history).
- **Logo:** the owner's logo (three stacked red diamonds and "MAE PHOTO BOOTHS LLC") is cut out of their files onto a transparent background. `site/assets/logo-dark.webp` has a light wordmark and a slightly brighter red (the original deep red nearly disappears on the dark plum background); it is the footer logo. `site/assets/logo-light.png` has the original red and a dark wordmark, for white backgrounds; it is the logo in the LocalBusiness markup that Google shows. The header mark and favicon redraw the same three diamonds as SVG.
- **Owner-supplied media:** photos and videos the owner sent directly (not from maephotobooth.com) are keyed `owner:<date>/<name>` in `content/_media.json` and `content/_alt.json`.
- **Chambers of commerce:** member of the Oswego Area, Batavia, Plano (IL) and Sandwich (IL) chambers. This is on the About page, in the footer and in the LocalBusiness `memberOf` markup.
- **Design:** the colours, Italiana + Jost type, spacing, buttons and picture frames come from the Midnight glam mockup.
- **Module order:** follows kalebhillphotobooth.com: announcement bar, header, hero, introduction, booths, availability call-out, what's included, why us, event types, gallery, reviews, areas served, FAQs, booking call-out, footer.

Every page keeps the URL it has today (for example `/events/wedding-photo-booth-rental/`), so the site can replace the current one without redirects.

## Layout

```
site/            the finished website: upload this folder to any static host
  index.html     home page; every other page is <path>/index.html
  assets/        css, js, fonts (Italiana and Jost, SIL OFL: see assets/fonts/LICENSES.txt), favicon
  media/         every photo (WebP, max 1600px) and video/GIF (H.264 MP4 + poster)
  sitemap.xml, robots.txt
  404.html       not-found page (root-relative links; set it as the host's 404 page)
content/         the extracted page content (JSON) and:
  _seo.json      title, meta description, H1 and subtitle for each page
  _alt.json      alt text for every photo and video (written from the images)
  _media.json    original URL -> local file, size and kind
  _reviews.json  the Google reviews shown on the site
  _local.json    recommended venues and vendors for each city page (re-check yearly)
tools/
  extract.py     saved maephotobooth.com pages -> content/*.json
  media.py       downloaded originals -> site/media + content/_media.json
  name_media.py  renames media files after their alt text (descriptive file names)
  preview.py     copies the site into a noindex preview folder (e.g. public/preview62741288 for the client preview)
  build.py       content -> site/**/index.html
  seo_check.py   re-runs the SEO audit on the built site (exit 1 if a fixable issue is found)
```

## Preview

Pages link to each other with folder URLs (`about-us/`), so preview through a web server, not by double-clicking:

```
cd sites/maephotobooth/site
python3 -m http.server 8000      # then open http://localhost:8000
```

## Rebuild after editing content

Edit `content/<page>.json` (or the home page modules in `tools/build.py`), then:

```
cd sites/maephotobooth
python3 -I tools/build.py
python3 -I tools/seo_check.py     # 0 FIX expected; OWNER lines need the business's input
```

New photos: add the alt text to `content/_alt.json`, then run `python3 -I tools/name_media.py` before building.

## Before going live

- **Quote form → MotionGrove:** every quote form posts to `https://getmotiongrove.com/site-leads/maephotobooth`, registered in `sites/site-leads.json` (business found by its phone, +1 630-233-4716, or a `business_uid` if set there). The lead lands in that business's MotionGrove account as a submission of the form "Website quote request (maephotobooth)", which MotionGrove creates on the first lead, with a Contact and an Opportunity. If MotionGrove refuses (business not found or not unique, no Forms access on its plan, form switched off) or is unreachable, the page opens the visitor's email app addressed to maephotobooths@gmail.com instead, so no lead is lost. Fields (the standard names in `standard_fields` of `sites/site-leads.json`): `name`, `phone` (both required), `email`, `event_date`, `event_type`, `guests`, `venue`, `service` (the booth), the `website` honeypot and `source_page`; no Message box, at the owner's request. Each answer is saved to the business's matching contact field, created automatically on the first lead (Event date, Event type, Guest count, Venue, Service requested, Inquiry message), before automations run, and staff alerts list the inquiry's own details. `php artisan site-leads:repair --site=maephotobooth` is a read-only dry run of the form's mappings and of past leads whose details can be restored (see `app/Console/Commands/SiteLeadsRepairCommand.php`). Server side: `app/Library/SiteLeads`, tested by `tests/Feature/SiteLeads`.
- **Reviews:** the 8 Google reviews are a snapshot taken from the current site's review widget; each page shows a random 2–3 of them (seeded by the page, so rebuilds are stable). Add more to `_reviews.json` and they join the mix. The rating and count (5.0 from 115 reviews, as on the Google profile on 9 Dec 2026) are set once in `BIZ` in `tools/build.py`; update them and rebuild when they change.
- **Name, town, hours:** set in `BIZ` in `tools/build.py`, copied from the Google Business Profile on 9 Dec 2026. If the profile changes (hours, name), change `BIZ` to match exactly. The owner asked for no street address (14 Dec 2026), so the site shows only Montgomery, IL; `seo_check.py` flags a street, ZIP or coordinates if one comes back.
- **Canonical URLs** point at https://maephotobooth.com/, assuming the site goes live on that domain.
