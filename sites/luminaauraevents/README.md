# Lumina Aura Events: website (Rose and gold, from the Claude Design export)

A static local-SEO site for Lumina Aura Events, a Denver, CO 360 video booth company (Google category: Party equipment rental service).

- **Pages (17 + 404):** home; 360 video booth rental; backdrop collection (ivy backdrops and inflatable enclosure); services overview; events hub and wedding, corporate and party pages; locations hub and Denver, Aurora, Castle Rock and Parker pages; gallery; about; contact; FAQs.
- **Design:** colours, Cormorant Garamond + Manrope type, arch picture frames, ribbon, bands and buttons come from the "Lumina Aura Events, home page" Claude Design export (`site/assets/css/site.css`). Fonts are self-hosted WOFF2 with their licences in `site/assets/fonts/LICENSES.txt`.
- **Content:** only what the business supplied: its website's text and photos (sent as screenshots and images, because luminaauraevents.com sits behind a Cloudflare bot challenge that automated tools cannot pass), the design export, and its public Google Business Profile listing. Nothing was invented: no prices, past jobs, awards or reviews. See `SEO-AUDIT.md` for what is still needed.

## Layout

```
site/            the finished website (any static host); every page is <path>/index.html
  assets/        css, js, fonts, favicon.svg, logo.png (LocalBusiness markup)
  media/         the 12 photos as WebP (max 1600 px) and 11 videos (H.264 MP4 + WebP poster), named after what they show
  sitemap.xml, robots.txt, 404.html
content/         page content (JSON) and: _seo.json (title, description, H1 per page), _media.json (file, size, alt text),
                 _local.json (venues and vendors recommended per city; re-check yearly)
tools/
  build.py       content -> site/**/index.html
  seo_check.py   audit of the built site (exit 1 on any FIX)
  media.py       original photos -> site/media + content/_media.json (alt text lives here)
  video.py       original videos -> H.264 MP4 + poster in site/media + content/_media.json (needs ffmpeg)
  preview.py     noindex copy for the client preview (public/preview<digits>)
  logo.js        renders site/assets/logo.png (Node + Playwright)
```

## Rebuild

```
cd sites/luminaauraevents
python3 -I tools/build.py
python3 -I tools/seo_check.py      # 0 FIX expected; OWNER lines need the business
python3 -I tools/preview.py ../../public/preview35690208    # refresh the client preview
```

In page JSON, `[[page-slug|anchor text]]` becomes a link. Business facts (name, phone, rating, review count, links) are in `BIZ` in `tools/build.py`, copied from the Google profile on 21 Dec 2026; if the profile changes, change `BIZ` and rebuild.

## Reviews and recommendations

- Google shows the profile's 5.0 rating (5 reviews) but hides the review list from signed-out visitors, so the site shows the rating and links to "Google reviews" and "Write a Google review" and **no review text**. To add reviews, put them word for word (with the reviewer's name) in a new `content/_reviews.json` and extend `build.py` to render 2 to 3 per service, event and city page, seeded by the page slug.
- `content/_local.json` holds the venues and vendors listed on each city page (taken from public directory listings; see the sources in `SEO-AUDIT.md`). The pages say they are independent suggestions and that the business is not affiliated; the business has not claimed to have worked at any of them.

## Leads reach MotionGrove

Every quote form posts to `https://getmotiongrove.com/site-leads/luminaauraevents`, registered in `sites/site-leads.json` (business "Lumina Aura Events", phone +17209178741, origins include https://motiongrovebooth.com and luminaauraevents.com). A lead becomes a Contact, an Opportunity and a submission of the form "Website quote request (luminaauraevents)", which MotionGrove creates on the first lead. Leads go to the MotionGrove business with phone +17209178741; if it isn't found (or has no Forms access), the page opens the visitor's email app addressed to luminauraevents@gmail.com instead. Server side: `app/Library/SiteLeads`. No `hosts` is set: connecting luminaauraevents.com is a separate task.

**Connection status: NOT CONNECTED YET.** No active MotionGrove business has the registry phone, so production refuses every lead and the page falls back to email. Run `php artisan site-leads:check --site=luminaauraevents` in Forge → Commands (read only), confirm the right business from the list it prints, and pin its uid as `business_uid` in `sites/site-leads.json`. Leads reach MotionGrove only once that check reports OK.

## Before going live

1. Answer the owner questions in `SEO-AUDIT.md` (phone, email, hours, reviews, cities, announcement bar).
2. Canonical URLs assume https://luminaauraevents.com/.
3. The preview copy in `public/preview35690208/` is noindex; it is served at https://motiongrovebooth.com/preview35690208/index.html once `main` is deployed.
