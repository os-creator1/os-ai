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

Latest strict matrix: rendering commit ec5c697 (`matrix.md`). Against the 571aa18 matrix 18 cells improved, 3 got worse (Gulfport 1440 and 390, Hattiesburg 390) and the rest are unchanged. Against the intermediate 0f531d8 matrix the only change is that destination pages' "Areas we serve" lists are now real links to the generated place pages (as on Home and on the reference): 29 cells moved by 0.03 points or less (mostly slightly worse, link styling vs the earlier plain text) and the Home, Gallery, Backdrops, availability and legal cells are identical.

* **Ocean Springs** (the previous worst cell): 1440 / 768 / 390 / 320 went from 40.86 / 39.63 / 52.74 / 55.37% to 35.66 / 25.93 / 40.39 / 37.58%. At 320 the page was 682px shorter than the reference; the first divergence was the availability paragraph (the fixture had none for five cities; the reference's is 345px high there), then the feature-rows intro paragraph (missing for Ocean Springs and Biloxi). Both are wizard inputs now in the acceptance fixture; the reference also sets that text in two sizes, so the wizard has an optional "Compact" size for it.
* Biloxi 53.66 / 50.96 / 55.31 / 54.55% -> 33.46 / 36.09 / 34.08 / 30.68%; Hattiesburg 1440 40.62 -> 24.94%; Laurel 40.24 / 44.56 / 38.66 / 37.98 -> 28.16 / 33.95 / 36.03 / 33.50%.
* **Worse (stated plainly):** Gulfport 1440 23.46 -> 30.99% and 390 38.49 -> 41.59%; Hattiesburg 390 43.79 -> 44.39%. At Gulfport 1440 the page height is now within 9px of the reference (10,304 vs 10,313), but its hero band is 40px too tall while the dark band below was previously 70px short, so the old figure was an accidental alignment; the extra hero height sits below the hero text (which is within 1px).
* Unchanged: Home, Petal, Gallery, Backdrops, availability, legal, Corporate, Wedding, Party, Magic Mirror (their earlier figures stand), Jackson except 320 (40.37 -> 40.04%).
* Earlier baseline (956f245) results for Gallery, Magic Mirror and the 768px event pages are as listed below.

### Why Gallery needed renditions (measured)

The reference delivers a different WebP rendition per viewport (r_768 at 320/390px, r_900 at 768px, r_1200 at 1440px); the generated site stored one
1200px WebP, so the browser resampled a different source and almost every photo pixel differed. One-tile experiment at 390px: the reference tile is
`images.leadconnectorhq.com/image/f_webp/q_80/r_768/...` (WebP 768x512, 65,840 bytes, sha256 `388b6182...`), box 370x208.125, `object-fit: cover`,
`50% 50%`. Serving those exact bytes from a local asset at the same box made the tile itself identical (0 of 76,960 pixels differing; 93.31% with the 1200px
WebP). The platform now accepts optional owner-supplied WebP renditions per photo (stored byte for byte beside the original, same picture and
proportions only, original kept as fallback and as the 1200px candidate); the Luxury Gallery offers them with `sizes` banded by viewport. Verified `currentSrc`:
768px rendition at 320 and 390, 900px at 768, the 1200px original at 1440.

### Largest remaining differences (measured causes)

* **Still not pixel-identical: 0 of 72 cells are zero** (fresh wizard build frozen at rendering commit `63c921d`; mean 25.63%, was 26.43% at `fa0cedb`; 20 cells better, 2 worse, 50 unchanged). Largest now: Hattiesburg 390 (44.38%) and 320 (44.25%), Party 390 (38.51%), Ocean Springs 390 (37.97%).
* This round (before -> after, same cells): Magic Mirror 320 **48.188% -> 24.661%**, 390 46.286% -> 27.564%, 768 25.629% -> 24.441%; Gulfport 768 31.836% -> 19.909%; Corporate 320 37.281% -> 35.285%, 390 38.326% -> 37.158%; Wedding 320 33.625% -> 31.721%, 390 38.403% -> 37.153%; Party 390 39.732% -> 38.512%, 320 37.842% -> 37.085%. Backdrops 320 stays at 1.776%.
* Regressions (measured): Magic Mirror 1440 28.366% -> 34.551% (the page now takes the reference's four feature rows only, with its own availability text, so the generated page is 238px shorter than the reference: the intro band is 28px short, and the reference's rows, FAQ and areas sections are taller by 59-132px each) and Corporate 1440 30.515% -> 31.006%.
* Measured causes fixed: event/booth pages use a 150x89 logo and a 256x61 hero button (61px on all six measured pages at 1440), the booth-detail pages have an 80px white gap above the intro on phones and a 44.4px/750 package heading, the Gulfport reduced badge space is 40px above the default at tablet only. Owner inputs for Magic Mirror now carry its real rows, availability text and spacing choices.
* Not fixed (measured): Hattiesburg phones (the reference page is 71-90px longer before its first dark band and carries stray literal text), Ocean Springs phones (the reference keeps a different gap/section order; removing the phone gap made it worse, 40.4%/37.6%), per-page footers (phone format, icons, legal links), photo resampling, and the Magic Mirror 1440 row/heading wrapping.
* Gallery residual (1.1-9.5%): a few tiles whose crop differs, and the footer.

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
