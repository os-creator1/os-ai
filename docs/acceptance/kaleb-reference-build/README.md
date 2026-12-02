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

Latest strict matrix: rendering commit 571aa18 (`matrix.md`). Compared with the first strict baseline (956f245):

* Gallery: 1.22 / 51.19 / 77.45 / 75.03% became 1.22 / 3.77 / 9.51 / 2.43% (1440 / 768 / 390 / 320).
* Magic Mirror: 36.77 / 50.12 / 67.44 / 64.95% became 36.77 / 25.66 / 46.28 / 48.20%.
* Event pages at 768px: Corporate 57.98 -> 32.87%, Wedding 54.17 -> 33.44%, Party 49.62 -> 36.65% (the booths heading wraps, the owner's intro paragraphs stay apart, the script word is on its own line; the page is 818px wide, as the reference, instead of 1000-1150px).
* Unchanged: Home 9.41 / 19.96 / 19.60 / 22.66; Petal 16.35 / 20.18 / 27.67 / 27.68; the other cities, availability, legal and Backdrops pages.
* **Regressions, stated plainly:** Corporate, Wedding and Party are 0.8-2.5 points worse at 1440 and 390 (and Wedding/Party 320) than in the 8e91e14 matrix, e.g. Corporate 1440 34.37 -> 35.64%. The owner's two intro paragraphs are now two paragraphs at every width, but those widths' bands are independently misaligned (the intro band is 80px short and the booths band 198px tall at 1440), so the added structure does not yet line up; the extra paragraph gap and the 1440 badge spacing were tried and made 1440 worse, so they are scoped to tablet. Gallery at 320 moved 2.31 -> 2.43% (noise-level).
* An intermediate matrix (commit 05a66a5) showed Home 1440 at 11.15% (renditions applied to Home's images); renditions are opt-in per surface and Home is back at 9.41%.

### Why Gallery needed renditions (measured)

The reference delivers a different WebP rendition per viewport (r_768 at 320/390px, r_900 at 768px, r_1200 at 1440px); the generated site stored one
1200px WebP, so the browser resampled a different source and almost every photo pixel differed. One-tile experiment at 390px: the reference tile is
`images.leadconnectorhq.com/image/f_webp/q_80/r_768/...` (WebP 768x512, 65,840 bytes, sha256 `388b6182...`), box 370x208.125, `object-fit: cover`,
`50% 50%`. Serving those exact bytes from a local asset at the same box made the tile itself identical (0 of 76,960 pixels differing; 93.31% with the 1200px
WebP). The platform now accepts optional owner-supplied WebP renditions per photo (stored byte for byte beside the original, same picture and
proportions only, original kept as fallback and as the 1200px candidate); the Luxury Gallery offers them with `sizes` banded by viewport. Verified `currentSrc`:
768px rendition at 320 and 390, 900px at 768, the 1200px original at 1440.

### Largest remaining differences (measured causes)

* Worst cell: Oceans Springs at 320px, 2,696,056 of 4,869,440 pixels (55.37%); page heights 15,217 (reference) vs 14,535, so the generated page is 682px shorter. Side by side: `evidence/oceansprings-320.jpg`.
* City and event pages at 390/320px (35-55%): section heights and page-specific wording and photos differ band by band; the photos on these pages are not yet served as the reference's per-viewport renditions, so even aligned photos differ by resampling.
* Event pages at 1440px (about 36-38%): hero and badges align after the tablet work only; the intro band is 80px short and the booths band 198px tall.
* Backdrops at 320px (51.37%): the three-column to single-column switch is calibrated at 390px and 768px only.
* Gallery residual (2-10%): a few tiles whose crop differs from the reference's, and the footer.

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
