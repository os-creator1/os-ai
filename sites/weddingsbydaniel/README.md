# Weddings and Events by Daniel: website

A static, local-SEO rebuild of weddingsandeventsbydaniel.com. It uses the page layout and modules of `sites/maephotobooth/`, recoloured in Daniel's own black and gold.

- **Business:** Weddings and Events by Daniel (short form: Weddings by Daniel). Event planning and coordination, wedding officiant, DJ and MC, photo booth and 360 booth, lighting, and effects, for weddings, quinceañeras and company events. Based in Victorville, CA. Phone 909-929-2017, email danny@your-elitedj.com. It is a sub-company of Your Elite DJ (your-elitedj.com) and Elite Group LLC.
- **Content sources:** only Daniel's own material:
  - weddingsandeventsbydaniel.com (Wix): About, Officiant (`/ceremony`), Testimonials, Contact, the Instant Quote categories, and the Wedding Services and ceremony package graphics;
  - your-elitedj.com, his DJ company: DJ features and add-ons, photo booth types, the service area list and the event gallery photos;
  - the three client testimonials on his site, quoted word for word.

  Nothing is invented. Prices are not published (see `SEO-AUDIT.md`).
- **Design:**
  - the Mae "Midnight glam" layout, recoloured: near-black `#0C0B09`, logo gold `#E1BC66`, theme cream;
  - type: Italiana for display and Jost for text (close to his theme's Futura and Avenir), plus Dancing Script for the script lettering of his logo.
  - The header wordmark redraws that lettering in HTML. The original logo graphic, which includes the phone number and service icons, is the footer logo (`site/assets/logo.webp`) and the LocalBusiness logo (`site/assets/logo.png`).
- **URLs:**
  - `/about/`, `/ceremony/`, `/testimonials/` and `/contact/` keep the old Wix paths.
  - The old `/copy-of-wedding-services` page (one image) is replaced by `/wedding-services/`. If the domain is connected, redirect the old path to the new one.

## Pages (25 + 404)

Home · 6 service pages (planning and coordination, officiant, DJ and MC, photo booth and 360 booth, uplighting/monogram/gobo, cold sparks and dancing on a cloud) · wedding services and packages · events hub + 5 event pages (weddings, quinceañeras, corporate, school dances and proms, birthdays and private parties) · locations hub + 6 city pages (Victorville, Hesperia, Apple Valley, San Bernardino, Riverside, San Diego) · about · testimonials · gallery · contact.

## Layout

```
site/            the finished website
  index.html     home page; every other page is <path>/index.html
  assets/        css, js, fonts (Italiana, Jost, Dancing Script, SIL OFL: assets/fonts/LICENSES.txt), logo, favicon
  media/         photos (WebP, max 1600 px) and the highlight reel (H.264 MP4 + poster), named after their alt text
  sitemap.xml, robots.txt, 404.html
content/
  <page>.json    page content (title, description, bands of headings, text, lists, photos, FAQs)
  home.json      the home page modules (intro, services, included list, reasons, FAQs)
  _seo.json      title, meta description and subtitle for each page
  _alt.json      alt text for every photo and video (written from the images)
  _media.json    original URL -> local file, size and kind
  _reviews.json  the client testimonials, word for word
  _local.json    recommended venues and vendors for each city page (re-check yearly)
tools/
  media.py       downloaded originals -> site/media + content/_media.json
  name_media.py  renames media after their alt text
  build.py       content -> site/**/index.html
  seo_check.py   re-runs the SEO audit on the built site (exit 1 on any FIX)
  preview.py     copies the site into a noindex preview folder
```

## Rebuild

```
cd sites/weddingsbydaniel
python3 -I tools/build.py
python3 -I tools/seo_check.py     # 0 FIX expected; OWNER lines need Daniel's input
python3 -I tools/preview.py ../../public/preview59680891   # refresh the client preview
```

Preview through a web server (`cd site && python3 -m http.server 8000`), because pages link with folder URLs.

- **New photos:** write a manifest `{original URL: downloaded file}`, then run `python3 -I tools/media.py manifest.json`. Add the alt text to `content/_alt.json`, then run `python3 -I tools/name_media.py`.
- **More reviews:** add them word for word to `content/_reviews.json` (`name`, `text`, `source`). Every service, event and city page shows two, chosen per page and stable across rebuilds.
- **Recommendations:** edit `content/_local.json`. Check each venue and vendor still exists before republishing.

## Leads go to MotionGrove

Every quote form posts to `https://getmotiongrove.com/site-leads/weddingsbydaniel`, registered in `sites/site-leads.json` under phone `+19099292017`. The registered origins are motiongrovebooth.com and weddingsandeventsbydaniel.com, each with and without `www`.

- The first lead creates the form "Website quote request (weddingsbydaniel)" in that MotionGrove business. Each lead files a Contact, an Opportunity and a submission.
- Fields (the standard names in `standard_fields` of `sites/site-leads.json`): `name`, `phone` (both required), `email`, `event_date`, `venue`, `guests`, `service`, `message`, the `website` honeypot and `source_page`. Each answer is saved to the business's matching contact field, created automatically on the first lead (Event date, Event type, Guest count, Venue, Service requested, Inquiry message), before automations run, and staff alerts list the inquiry's own details. `php artisan site-leads:repair --site=weddingsbydaniel` is a read-only dry run of the form's mappings and of past leads whose details can be restored (see `app/Console/Commands/SiteLeadsRepairCommand.php`).
- If no business, or more than one, matches the phone, or the business has no Forms access, the endpoint refuses the lead. The page then opens the visitor's email app, addressed to danny@your-elitedj.com, so no lead is lost.

**Connection status: NOT CONNECTED YET.** No active MotionGrove business has the registry phone, so production refuses every lead and the page falls back to email. Run `php artisan site-leads:check --site=weddingsbydaniel` in Forge → Commands (read only), confirm the right business from the list it prints, and pin its uid as `business_uid` in `sites/site-leads.json`. Leads reach MotionGrove only once that check reports OK. The Maps listings with this phone are named "Your Elite Dj and Events", so the business may be in MotionGrove under that name: add `--search="Elite"`.

## Before going live

- **Google Business Profile:** create or rename the profile to "Weddings and Events by Daniel". The Maps listings with this phone are named "Your Elite Dj and Events". Then add the profile link, the write-review link, `sameAs`, `hasMap` and the map embed, as on Mae's site.
- **Address and hours:** confirm a street address (or "service area only") and the business hours. Neither is published yet.
- **Reviews and photos:** supply more reviews (WeddingWire, Google) and photos of the photo booths and the 360 booth.
- **Own domain:** connecting weddingsandeventsbydaniel.com is a separate step, section 12 of `sites/NEW-SITE-PROMPT.md`. The canonical `ORIGIN` is already the apex, `https://weddingsandeventsbydaniel.com`.
