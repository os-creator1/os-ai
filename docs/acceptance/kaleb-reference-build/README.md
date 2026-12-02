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

## Measured results (see `matrix.md` / `matrix.json`; 18 pages x 4 widths = 72 cells, raw and unmasked)

Captured from the fresh build in one dump directory (`MANIFEST.json` records the commit and the stylesheet hash); the shorter page is padded and its
unmatched tail counts as differing. **No cell is zero.** Highlights at the time of capture:

* Home: 3.68% (1440), 12.94% (768), 11.35% (390), 14.89% (320) - the one 390px baseline is 11.35%; earlier 12.0% readings came from an older capture.
* Gallery 1440: 0.94% (page height equal, all 37 photos, the reference's order, masonry geometry). Backdrops 1440: 6.87%.
* Petal 768: 14.61% (the header's 818px overflow reproduced; 767 uses the phone layout at 58.8%).
* Other destination pages: 16-47% at 1440, 20-44% at 768, 48-62% at 390/320; Gallery/Backdrops at 768/390/320 are 30-76% (tablet/phone layouts not done).
  Legal and availability pages: 10-30%.
* The matrix was captured while the stylesheet was still changing; Petal 768 and Gallery/Backdrops 1440 were re-measured afterwards.

## Reference URL coverage

The reference serves 18 distinct pages: Home, Gallery, Backdrops, Magic Mirror, 3 events, 7 cities, availability, 3 legal pages. `/home` is a
text-identical alias of `/`, and `/weddingphotoboothrental` a case alias. The generated site has those 18 pages plus About, FAQ and Services (not in the
reference's navigation).

## Known remaining differences (plainly)

* Tablet layouts for destination pages other than Petal, Gallery and Backdrops; phone layouts of every destination page (46-62%).
* 1200-1269px: only the document width (overflow) is reproduced.
* The reference's mobile-only Red Carpet image is an optional per-row "photo on phones" input (generated, validated, round-trip tested); it has not been
  compared in a browser against the reference.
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
