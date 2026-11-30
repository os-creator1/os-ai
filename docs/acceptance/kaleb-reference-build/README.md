# Kaleb reference build — status and evidence

Goal: select **Luxury Photo Booth** (`photo_booth_reference_kaleb`) in the real wizard, enter a business's information and media, click Generate, and get
https://kalebhillphotobooth.com/ on desktop, tablet and phone from the first build — repeatably, and with another business's own content for another business.

**Not finished.** This file states what is reproduced, what is measured, and what is not. Nothing here claims pixel-perfect parity.

## Repeatable build

* Inputs: `tests/Support/WebsiteAcceptance/KalebReferenceInputs.php` (every wizard answer and media file name; `otherBusiness()` is the second business).
* Driver: `tests/Feature/Website/Acceptance/KalebReferenceBuildTest.php` — real wizard endpoints → saved data → generated sections → published public pages,
  in an isolated local business with a business-owned Website-source Forms deployment ("Check Availability" is live). No AI provider is called.
* Assets: `KALEB_ASSETS=/dir` with the original files and `SHA256SUMS` (verified before use, never committed). The Windows archive was not reachable from this
  environment, so the files were fetched from the reference site's CDN. Four were AVIF/GIF (the uploader accepts JPEG/PNG/WebP): lossless PNG conversions,
  listed in the same `SHA256SUMS`.
* Proven by tests: (1) two clean builds from identical inputs give identical normalised public pages (ids, hashes, tokens removed); (2) a different business
  (fixture media) gets the same design with only its own content and none of the first business's strings (this case also runs in CI).

```bash
KALEB_ASSETS=/path/to/archive KALEB_DUMP=/path/to/out php artisan test tests/Feature/Website/Acceptance/KalebReferenceBuildTest.php
```

## Home at 1440px (shipped defaults, no test-only CSS)

Same browser/viewport (1440×900, scale 1), fonts loaded, animations off, lossless PNG. `home-1440-metrics.json`; images `home-1440-reference-vs-generated.jpg`,
`home-1440-difference-mask.png`.

* **Full page: 2,386,623 of 12,774,240 pixels differ (18.7%).** Reference height 8,871px, generated 8,866px.
* Photographs/logos/the closing-band photo occupy 19.5% of the page area and account for almost all of that: **outside those rectangles 369,946 of
  10,288,038 pixels differ (3.6%)**. Per band: header 4.4%, hero 35.4%, awards 6.3%, dark intro 0.7%, experience/package 10.8%, availability 17.7%,
  feature rows 25.4%, reviews 7.7%, event types 1.8%, areas 3.5%, FAQ 3.7%, closing 93.0% (a full-bleed photo), footer 5.3% (all in `…-metrics.json`).
* Band tops/heights equal the reference's measured rectangles (within 1px); text/button/photo rectangles within 1–2px. Rectangles are diagnosis only.
* **Photographs — investigated.** Substituting the exact CDN rendition the reference browser loaded (1200×800 WebP q80) for the generated hero photo lowered the
  hero-photo difference from a mean absolute error of 12.7 to 5.2 but not to zero (157,007 of 220,225 pixels still differ): the reference lays the image out in
  a 574.98×383.33px fractional box, the generator in 575×383, and the encoders differ. Zero photo pixels would need the same bytes in the same fractional box;
  preserving an authorised rendition is possible, but it is a product decision (it stores a lossy copy instead of re-encoding the original) and is not done.
* Remaining non-photo differences: sub-pixel text rasterisation (fractional line positions accumulate down the page), the header/hero label glyph positions,
  the review cards' fonts ("Google Sans" is not available in the generated page; Arial italic is used), and per-row offsets in the feature rows.

## What is reproduced on Home (1440px)

Announcement bar, header (logo, menu with the owner's labels, 213px button), hero (tagline, headline, photo), six linked-publication logos (images only — **their
outbound links are not wired yet**), dark introduction with icon, "Our Photo Booth *Experience*" with the booth block, availability band with four photos,
five alternating feature rows (owner's backdrops + a link line), reviews (rating graphic + three cards), event and area link lists, FAQ (first answer open),
closing band, footer. Original colours are the shipped defaults, scoped to this template. Owner wording is preserved verbatim ("Magiv").

## Not reproduced (plainly)

* **Tablet and phone.** Only 1440px is measured and matched. At 390px the reference hides the hero photo, stacks the six badges one per row at full size and
  shows a hamburger without a "Menu" label; the generated page shows the photo, wraps the badges and shows "Menu". Full-page heights at 390px: reference
  10,811px, generated 12,149px (768px: 9,931 vs 6,848 — the reference itself is 818px wide there; 320px: 11,541 vs 8,304). No 768/390/320 comparison is
  claimed.
* **Every destination except Home.** The reference's inner pages are each ~10,000px long and repeat the Home structure with page-specific copy: Gallery,
  Backdrops, Magic Mirror, Wedding/Corporate/Party, seven city pages (each with its own copy), the availability form page, and three long legal documents.
  The wizard has no inputs for per-page/per-city copy, per-city FAQs, legal documents, or event/city page generation for all seven places; the menu's
  Locations and Events dropdowns therefore only appear when those pages exist. The footer's legal links need those pages.
* **Linked publication logos** (three outbound links on the awards strip) need a badge-link input.
* **Animation** — the reference's visible motion was not catalogued.
