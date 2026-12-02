# Browser checks (Chromium, Playwright)

**Feature-row photos** (`feature-row-media.js`, run against the published pages of the page-content round-trip test, `KALEB_RT_DUMP`):
row 1 has a desktop photo and a different phone photo, row 2 a desktop photo only.

| width | row 1 shown (currentSrc) | row 2 shown |
|---|---|---|
| 1440 | desktop photo `fd4740167ab515…` (phone photo hidden) | its desktop photo `039cd6300e2936…` |
| 390 | phone photo `a5d885ebd4078c…` (desktop photo hidden) | the same desktop photo (fallback, no phone override) |

The first run of this check found a real defect (both photos shown at every width, the stylesheet's `display:none` was out-ranked); fixed with a
selector that outranks the page's image rules, for every template.

**Animated badge** (`gif-playback.js`): the three-frame fixture `tests/Feature/Website/Gallery/fixtures/animated-badge.gif` (100/200/300 ms) played in
Chromium cycles red, green, blue, red, green, blue (49 screenshots over 2.5 s). The reference's own badge GIF (single frame) stays one colour
(50 screenshots, 1 distinct colour), so it is kept as a still in the visual comparison.
