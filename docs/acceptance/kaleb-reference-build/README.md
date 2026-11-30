# Kaleb reference build — status and evidence

Goal: a user selects **Luxury Photo Booth** (`photo_booth_reference_kaleb`) in the real setup wizard, enters the business's information, supplies the
original assets, clicks Generate, and the first draft reproduces https://kalebhillphotobooth.com/ on desktop, tablet and mobile — again on a clean
second build, and with another business's content for another business.

**This is not finished.** What is reproduced, what is not, and the evidence are below. Nothing here claims pixel-perfect parity.

## How the build is run (repeatable)

* Inputs: `tests/Support/WebsiteAcceptance/KalebReferenceInputs.php` (every wizard answer and the media file names).
* Driver: `tests/Feature/Website/Acceptance/KalebReferenceBuildTest.php` — the real wizard endpoints (answers → saved data → generated sections →
  published public pages) in an isolated local business on the test database. No AI provider is ever called.
* Assets: an env-pointed directory (`KALEB_ASSETS`) holding the original files and `SHA256SUMS`; every file is verified against the sums before use and
  the files are never committed. Three badge originals are AVIF and one is a GIF on the source CDN while the uploader accepts JPEG/PNG/WebP, so they are
  supplied as lossless PNG conversions (GIF: first frame) and listed in the same `SHA256SUMS`.

```bash
KALEB_ASSETS=/path/to/archive KALEB_DUMP=/path/to/out php artisan test tests/Feature/Website/Acceptance/KalebReferenceBuildTest.php
```

## Measured result at 1440px (home, first 2,873px: announcement → package band)

Same browser, viewport (1440×900), scale 1, fonts loaded, animations off, selection cleared, lossless PNG. Metrics: `home-1440-top-metrics.json`.
Images: `home-1440-top-reference-vs-generated.jpg` (left reference, right generated) and `home-1440-top-difference-mask.png` (white = a differing pixel).

* Band geometry (top/height): announcement 0/50, header 50/151, hero 201/476, awards 677/263, dark introduction 1020/786, experience + package 1806/1067 —
  **all equal to the reference's measured rectangles**; text, button, photo and icon rectangles inside them are equal to within 1px.
* Differing pixels: 464,428 of 4,137,120 in that range. Of these, **399,641 are inside photographs/logos** (hero photo, booth photos, badges, header
  logo): the reference serves its own lossy CDN transcode of each photo and the generator transcodes the original differently, so photographic pixels cannot
  be identical. The dark-introduction icon (a PNG) is **0 pixels different**. The remaining **64,787 non-photographic pixels (1.85%)** are the header
  navigation (labels/structure differ, see below), the primary button label ("Contact us" instead of "Check Availability": the build has no live Forms
  lead form yet) and sub-pixel text rasterisation differences in a few paragraphs.
* Deliberate, documented deviations (two CSS variables; set them to the reference values to reproduce it exactly): the reference sets its script words in
  `#fac815` on white (≈1.6:1) and its button labels in white on `#fac815`, and the hero tagline in `#cbd5e0`. The template keeps legible defaults
  (`--wd-script-ink: #b58900`, `--wd-btn-label: #111111`, `--wd-eyebrow-ink: #7d84a0`); the evidence images above were captured with the reference values.

## Fixed in this change

* The exact web fonts the reference loads are self-hosted (Sen variable, DM Sans variable, Corinthia 700, Lato 300/900). The earlier template had only one
  weight of Sen and no Corinthia 700/Lato 900, so every heavy heading and every script word was a different face from the reference.
* "Our Photo Booth *Experience*": in the reference this is live text — "Our Photo Booth" in Sen 900 61px/79.3px black, "Experience" a Corinthia (700 file,
  weight 900) 61px gold span, centred in a 940px column, with "EXPLORE OUR PACKAGE" (Lato 17px, 3px tracking) above and a Lato 21px paragraph below. The
  template previously restyled the *last word of every heading* in a generic gold script; the reference does so only for specific words (and sets
  "All Of Our Package Include…" / "Check Availability For Your Event Date!" entirely in Montserrat). Script words are now set **only where the owner marks
  them with `*asterisks*`** (other designs strip the markers), so the automatic behaviour is gone.
* New optional wizard inputs, carried through save, generation, rebuild and the section editor: the small line, introduction and label around the
  booths, and a "Small icon above a section heading" photo category (excluded from every photo pool, never a hero/gallery photo).
* Dark-introduction paragraph is kept whole up to 800 characters (was cut at 300); booth descriptions keep their paragraphs.

## Not reproduced yet (plainly)

* **Header navigation** — the reference menu is *Event Gallery / Backdrop Collection / Locations / Events / Magic Mirror Photo Booth* in two right-aligned
  rows. The generated menu is built from the site's real pages (Home / Services / Gallery / About / Contact). Matching it needs event pages, location
  pages and menu labels the wizard can express.
* **"Check Availability" labels** need the business's live Forms-module lead deployment; this local build has none, so buttons read "Contact us".
* **Everything below the package band** on Home: the four-photo availability band, the five alternating feature rows (Backdrops, Stanchions, Premium Props,
  Red Carpet, Private Online Gallery) with their links, the Google-review cards, the event and city link lists, the FAQ (DM Sans), the final
  "Spots are filling up fast! / Secure My Booth!" call-to-action over its background photo, and the footer taglines. The wizard has no inputs for the
  feature rows, review cards' stars/layout, availability copy or the final call-to-action yet.
* **All other pages** — Gallery, Backdrops, Magic Mirror, the three event pages, the seven city pages (each with its own content) and the availability page.
* **Tablet and phone** — only 1440px has been measured and matched. (The reference itself overflows horizontally at 768px — page width 818px — a defect
  that should not be reproduced.)
* The "clean second build" and "different business" proofs are covered by `ReferenceSignatureComponentsTest` (generated sections and rendered markup for
  other businesses carry no Kaleb text) but have not yet been run for the full Kaleb page set, because the full page set does not exist yet.
