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

## Measured results (see `matrix.md` / `matrix.json`; 18 pages x 4 widths = 72 cells)

One frozen dump (`tools/freeze.py` records the rendering commit and the stylesheet, font and media hashes; `tools/run-matrix.py` refuses to run when the
dump, commit or stylesheets differ, so cells can never mix two dumps). Fixed browser conditions: Chromium, device scale 1, fonts loaded, animations
frozen, page scrolled once so lazy images load. **Strict comparison** (`tools/compare.py`): union canvas, a pixel differs when any colour channel differs,
the whole unmatched tail or margin counts as differing, overflow is recorded. **No cell is zero.**

Correction of earlier reports in this PR: figures quoted before this matrix came from a looser script (grey difference above 16 on the overlapping
height only, so photographic resampling and unmatched tails were not counted). They are not comparable with these numbers; the strict figures are higher.

* Home: 9.41% (1440), 19.96% (768), 19.60% (390), 22.66% (320).
* Gallery: 1.22% at 1440, but 51.19% / 77.45% / 75.03% at 768 / 390 / 320 although page heights are within 3-7px and every tile has the reference's box.
  **Measured cause:** the reference delivers a different rendition per width (390px: 768x512 JPEG; the generated site stores one 1200x800 WebP), so
  the browser resamples different sources and nearly every photo pixel differs slightly (overlap-only, tolerance-16 context: 14.7% / 19.2% / 27.2%).
  Matching it exactly would need the identical bytes at every width, which one stored asset cannot provide.
* Petal 16.35 / 20.18 / 27.67 / 27.68%; other cities 23-55%; events 34-58%; Magic Mirror 37-67% (not diagnosed); availability 16-32% (its form is the
  business's own embedded deployment, not the reference's inline form); legal pages 14-29%; Backdrops 14.45 / 25.73 / 27.89 / 51.37%.
* Largest remaining mismatch: Gallery at 390px (77.45%, rendition cause above); then Magic Mirror at 390px (67.44%, layout bands, undiagnosed).

## Reference URL coverage

The reference serves 18 distinct pages: Home, Gallery, Backdrops, Magic Mirror, 3 events, 7 cities, availability, 3 legal pages. `/home` is a
text-identical alias of `/`, and `/weddingphotoboothrental` a case alias. The generated site has those 18 pages plus About, FAQ and Services (not in the
reference's navigation).

## Known remaining differences (plainly)

* Tablet and phone layouts of destination pages other than Petal, Gallery, Backdrops and the availability/legal pages are only partly calibrated; every city/event page still has page-specific photo and wording differences.
* 1200-1269px: only the document width (overflow) is reproduced.
* The reference's mobile-only Red Carpet image is an optional per-row "photo on phones" input (generated, validated, round-trip tested); verified in Chromium (`browser-checks/`: the desktop photo at 1440, the phone photo at 390, desktop fallback when no phone photo) but not compared with the reference page.
* The award badge may be a GIF (stored and served byte for byte, frame delays kept - proven with a three-frame fixture). The reference's own badge rendition
  is a single frame, so no animation difference exists to compare; browser playback was not verified.
* Gallery limit: 24 photos for every template; 100 only for the Luxury Photo Booth template.
* A stray editorial note on the reference's Hattiesburg page and placeholder text on its event pages are not reproduced.
* Review cards use Arial italic ("Google Sans" unavailable); sub-pixel text rasterisation accumulates down long pages.

## Repeatable build

```bash
KALEB_ASSETS=/path/to/archive KALEB_DUMP=/path/to/out php artisan test tests/Feature/Website/Acceptance/KalebReferenceBuildTest.php
```

Assets: `KALEB_ASSETS` with the files and `SHA256SUMS` (the owner's archive was unavailable; renditions were fetched from the reference CDN). No AI provider
is called. Production, the customer draft, merge, deploy, rebuild and publish are untouched and need separate owner authorization.
