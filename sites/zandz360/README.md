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

- **Leads into a MotionGrove business account:** the quote form can be replaced by a MotionGrove Form, so every request lands in that business's contacts. In MotionGrove: create the quote form, give it a Location deployment, and (for the live domain) save `https://zandz360.com` under "Your website" in the deployment's embed settings. Every site that shows the form must be saved as an origin on the deployment (the form page only allows its own site and the origins saved there): `https://motiongrovebooth.com` for the preview, `https://zandz360.com` for the live site. Copy the embed code, take the iframe `src` (`https://<your MotionGrove host>/forms/<uuid>?embed=1`) and paste it into `content/_leads.json` as `motiongrove_form_url`, then run `python3 -I tools/build.py` and `python3 -I tools/preview.py ../../public/preview<digits>`. While that address is empty, the text-message form below stays in place. A business uid alone is not enough: the address needs the form deployment's own uuid.
- **Quote form (until a MotionGrove form is set):** a static host has no server, so the form opens the visitor's messaging app addressed to 346-327-6119. To receive submissions directly, give the `<form data-quote>` an `action` URL from a form service. The script then lets the form post normally.
- **Reviews, rating and review count:** only 5 real reviews could be collected; send more and the Google rating and count (see `SEO-AUDIT.md`).
- **Google profile:** confirm hours, address (service-area listing?) and the Instagram handle match `BIZ`.
- **Domain:** canonical URLs and the sitemap assume https://zandz360.com/.
- **Videos:** the clips are guests' faces and names from past events; keep the owner's permission on record.
