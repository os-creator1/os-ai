# Hattiesburg at 390 and 320px: measured pass

Rendering commit `d14e03b` (the seed-command build, `website:seed-kaleb` then Generate, frozen with `tools/freeze.py`; reference captured live).
Strict figures use `tools/compare.py` (every channel, unmatched tail counts). They are **not** within 0.5 points of anything and are not claimed identical.

| Cell | Strict differing px (before -> after) | Strict % | Page height ref / generated (before -> after) |
|---|---|---|---|
| Hattiesburg 390 | 2,437,689 -> 2,253,252 | 44.380 -> 41.503 | 13,921 / 14,084 -> 13,850 |
| Hattiesburg 320 | 2,171,768 -> 2,045,835 | 44.251 -> 42.077 | 15,194 / 15,337 -> 15,043 |
| Ocean Springs 390 (control) | 2,095,561 -> 1,944,699 | 37.971 -> 35.375 | 14,030 / 14,151 -> 14,096 |
| Wedding 390 (control) | 1,834,825 -> 1,934,709 | 37.153 -> 39.175 | 12,663 / 12,553 -> 12,513 |

## First confirmed cause: the reference's own stray block

The reference Hattiesburg page contains a visible "custom code" block between the hero and the first photo stack with pasted chat text
("Perfect. Since: * same business * same logo ... Here is the **Hattiesburg final schema**.", Times New Roman 16px, black on white). It is 152px high
at 390 (section 593-745, text 72px) and 170px at 320 (text 90px), 116px at 1440. Every other city page has the same block holding only JSON-LD (0px high).
It is a mistake on the live site, not design, so the template does not reproduce it; it shifts everything below it by 72px (390) / 90px (320), which is
why the strict figure cannot fall far without it.

`tools/compare-cut.py` is a **supplementary** figure with that band cut out of the reference capture (rows 593-664 at 390, 708-797 at 320):
Hattiesburg 390 **40.112% -> 20.947%** (2,203,264 -> 1,131,453 px), 320 **39.173% -> 22.692%** (1,922,540 -> 1,096,769 px). At 390 the generated page is then
exactly as tall as the reference (13,850px). It is never reported instead of the strict figure.

## Displaced sections found in page order, and what fixed each

All bounds are page y at 390px (reference / generated before).

1. Availability paragraph (standard size): reference 30px/36px at tablet and desktop, 18px/21.6px on phones; generated 21px everywhere. Text 281px vs 354px high at 390. Fixed for city pages (`wd-ref-dest-area`), 10.4px under the heading, no side padding, 59.3px under the button, button 51px.
2. Feature-rows introduction: the reference sets it at 16px/20.8px (Petal, Laurel, Gulfport, Jackson), 21px/25.2px (Hattiesburg; 18px/21.6px on phones) or 30px/36px (Biloxi; 18px/21.6px on phones); generated 21px for all. New owner choice `features_size` (small / medium / large) in the wizard; the city fixtures carry each page's own size. Medium/large on phones: 30px gutters, 40px under the heading, first row 35px below.
3. FAQ: the heading is 35px/31.5px on inner-page phones (32px high, one line) against 56px (101px, two lines); the city pages' "All questions" link is hidden (existing owner choice, set in the fixtures).
4. Reviews (city pages, phones): 20px band top, logo row 50px lower, 40px gaps, 30px gutters, no side border, 70px under the last review; review text in the reference's stack (italic "Google Sans", Roboto, Arial; 21.8px lines). The reference writes "- Lauren R." with a plain hyphen (home page too); the template used an en dash, which wrapped "R." onto a seventh line.
5. Venues heading (phones): script heading lines are 58.5px apart (234px for four lines, not 194px), first venue 20px below it, no side padding.

## Remaining measured residuals (not fixed here)

* Wedding 390 got worse (+2.0 points) because the FAQ heading fix removed an accidental alignment: the generated Wedding FAQ block is about 230px shorter than the reference's (answers 68px apart vs 110px). Next target.
* Heading boxes: the reference's 54px script headings are 59px high per line (58.5px pitch), the generated ones 49px, compensated by larger gaps (Chic Backdrops, Private Online Gallery, Areas We Serve, Event Types); glyph rows are about 5px off in each.
* Private Online Gallery: 15px less gap between the photo and its heading; first FAQ answer 10px early.
* Hattiesburg 320: a venue name ("Lake Terrace Convention Center", 20px) wraps to two lines on the reference (53px) and one line here.
* Not run in this pass: the other 68 matrix cells (no full 72-cell run, by instruction).
