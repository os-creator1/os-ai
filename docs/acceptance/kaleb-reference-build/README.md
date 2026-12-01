# Kaleb reference build — status and evidence

Goal: select **Luxury Photo Booth** (`photo_booth_reference_kaleb`) in the real wizard, enter a business's information and media, click Generate, and get
https://kalebhillphotobooth.com/ from the first build — repeatably, and with another business's own content for another business.

**Not pixel-identical, and not finished.** Nothing below claims "fully reproduced". Every page and width is measured in `matrix.md` / `matrix.json`
(differing pixels, denominator, evidence image); no cell is zero.

## What the wizard now collects (all optional)

* Each event type, service area and booth row has an expandable **Page content** panel: small line, headline, text and photo; introduction; booth
  wording; availability heading/text and an **ordered photo strip** (up to 4); feature-row wording; **ordered content sections** (`##` starts one; paragraphs;
  `- [Name](https://…): text` list items) before and after the closing band; questions (`Q:`/`A:`); and the call to action (small line, heading, note,
  background photo). Stored beside the lists as `_page_content`, keyed by event/area/booth, travelling with the row. Existing businesses see no change.
* Three optional legal documents (title + text; paragraphs, `#` headings, `-` lists and `[label](https://…)` links kept, no HTML). Each becomes its own page,
  linked from the footer. The platform never writes legal text.
* Optional links on the award/press logos (`badge_links`: `3 | https://…`, https only).
* Kaleb's content lives only in the acceptance fixture (`tests/Support/WebsiteAcceptance/kaleb-pages.json`); no shared renderer contains it.
* Tests: `PageContentTest` (unit) and `KalebReferenceBuildTest::…page_content_survives_save_generate_reopen_save_and_rebuild` (every field incl. CTA small
  line, note, background photo and the strip order survives save → generate → reopen → save → rebuild); both run in CI with the other-business test.

## Pages generated from the wizard inputs

Home, Gallery, Backdrops, Magic Mirror, Wedding / Corporate / Party, Petal / Ocean Springs / Hattiesburg / Laurel / Biloxi / Gulfport / Jackson, the
availability (Forms) page, About/FAQ/Services, and the three legal pages. All 781 internal links across them resolve; the Locations/Events menus and the
footer legal links are wired; the native Forms deployment and Blog are untouched. Two clean builds of the whole page set from identical inputs are identical
(normalised ids/hashes); a second business gets the same design with none of the first business's strings.

## Measured results (see `matrix.md`)

* **Home**: 1440px 3.9% of pixels differ (height equal at 8,871); 390px 12.0% (height equal at 10,811); 320px 15.7%.
* **Destination pages (1440px)**: 10–50% depending on page; Petal 9.9%. Bands match to within a few pixels on Petal; other pages differ more (headings
  wrapping differently, per-row photos, band heights).
* **768px: not matched.** The reference renders its desktop layout squeezed into 768px with an inline menu and overflows to an 818px-wide document; the
  generated page uses a hamburger and single-column bands. The comparison is in-viewport on the generated side (768px) against an 818px reference capture, so
  the figures at 768px (60–80%) mix real layout differences with that 50px width residual.
* 390/320px: phone layout (hidden hero photo, stacked badges, bare hamburger with an accessible name, fluid image widths) measured on Home; destination pages
  at phone width are 40–65% different.

## Known remaining differences (plainly)

* Tablet (768–1199px) layout as above.
* The reference's **mobile-only Red Carpet image** (a different file hidden on desktop) and per-row photo choices on destination pages are not inputs.
* The reference's **animated GIF badge**: the uploader accepts JPEG/PNG/WebP, so a still first frame is used.
* The reference Gallery page shows 37 photos; the platform gallery cap was raised from 24 to 64 to allow it, but the page lists the owner's photos in
  upload order, not the reference's order. Backdrops/legal/Gallery pages are structurally approximate (legal text is left-aligned at a readable width).
* A stray editorial note left on the reference's Hattiesburg page is not reproduced. Reference placeholder text on event pages ("Venue Name With…") is not
  reproduced.
* Review cards use Arial italic (the reference's "Google Sans" is unavailable); sub-pixel text rasterisation accumulates down long pages.
* Fidelity of photos on Home: the stored WebP rendition is delivered byte for byte for this template (`preserve_renditions`), verified by hash.

## Repeatable build

```bash
KALEB_ASSETS=/path/to/archive KALEB_DUMP=/path/to/out php artisan test tests/Feature/Website/Acceptance/KalebReferenceBuildTest.php
```

Assets: `KALEB_ASSETS` with the files and `SHA256SUMS` (the owner's archive was unavailable; renditions were fetched from the reference CDN). No AI provider
is called. Production, the customer draft, merge, deploy, rebuild and publish are untouched and need separate owner authorization.
