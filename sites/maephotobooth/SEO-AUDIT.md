# Local SEO audit: Mae Photo Booths site (Midnight glam rebuild)

**Scope:** the 36 pages in `site/`, as built on 9 Dec 2026 (33 since the backdrop pages were removed on 14 Dec 2026). This audit covers only the website. The business profile itself (Google Business Profile), reviews, citations and links are mentioned only where the website depends on them.

**Rules used:** Darren Shaw / Whitespark's published guidance:

- [Local Search Ranking Factors 2026](https://whitespark.ca/local-search-ranking-factors/) (LSRF)
- [Guide to the Perfect Service Area Landing Page](https://whitespark.ca/guides/guide-to-the-perfect-service-area-landing-page/) (Dec 2025)
- [Guide to the Perfect Location Landing Page](https://whitespark.ca/guides/guide-to-the-perfect-location-landing-page/) (Nov 2025)
- [How to Rank for More Keywords with Service Pages](https://whitespark.ca/blog/how-to-rank-for-more-keywords-with-service-pages/) (Darren Shaw, 2023)
- [Website Optimization Basics for Local SEO](https://whitespark.ca/blog/website-optimization-basics-for-local-seo) (2015; only items still current are used)

**How it was checked:**
- A script parsed every built page: title, meta description, H1/H2, word count, image alt text, structured data, links, and how similar the city pages are.
- Page weight and Largest Contentful Paint (LCP, when the main image finishes loading) were measured in Chromium at 390 px and 1440 px wide.
- A link check covered all 4,491 internal references.

> **About the LSRF ranks quoted:** the map-pack ranks (#15, #17, #18, #20, #24) were read directly from Whitespark's page. The local-organic and AI-search top factors come from a summary of that very long page, so treat their exact positions as approximate.

> **Update, 14 Dec 2026: backdrop rental removed.** Mae no longer offers backdrop rental as a service of its own. The two backdrop pages and the backdrop rental blog post were removed, so the site now has 33 pages. Their menu, footer and form entries, and every line selling backdrop rental, are gone too. Backdrops that come with a booth are still mentioned. The old URLs on maephotobooth.com should redirect when the domain moves (see "Needs the owner").

---

## Status after the fix round (9 Dec 2026)

Every finding below was fixed, then the site was re-audited with `tools/seo_check.py`, which checks each rule in this report on all 36 built pages. **Result: 0 fixable issues.** What remains needs information only the business has (see the end of this section).

Run against the build from before the fixes, the same script reports **985 issues**, so it does catch them.

**Google Business Profile facts.** The profile's public map data (place ID `ChIJSZfOYx3pDogRy4V4MKdCUXM`) answered several questions this audit had left to the owner:

| Field | Value on the profile |
|---|---|
| Name | Mae Photo Booths LLC |
| Address | Shown on the profile. At the owner's request (14 Dec 2026) the site gives only the town, Montgomery, IL. |
| Phone | +1 630-233-4716 |
| Hours | Open 24 hours, 7 days |
| Category | Photo booth |
| Website | maephotobooth.com/, the home page |
| Rating | 5.0 from 115 reviews |

| Finding | What was done |
|---|---|
| **P1-1 City pages** | ✅ Fixed in code:<br>• each city page has a map: the route from the Montgomery base to the city, or the listing itself on the Montgomery page<br>• a "nearby areas" block with keyword links to 3–4 neighbouring city pages<br>• a "Venues & vendors we recommend" section for each city: 3–6 local venues plus florists and bakeries, in `content/_local.json`. These are recommendations, not claims that Mae worked there, and the page says the businesses are independent<br>• a Google reviews module, with a random set of the real reviews on each city<br>• Downers Grove gets booth cards with photos<br>❗ The original city-swapped copy remains: a median 67% of words are the same once city names are removed (see below). |
| **P1-2 Home H1 and title** | ✅ Title: `Photo Booth Rental in Montgomery & Chicagoland \| Mae Photo Booths LLC`. H1: "Photo booth rental in Montgomery, IL & Chicagoland", styled as the eyebrow line. The slogan is now a `<p>` and looks the same. |
| **P1-3 Titles and descriptions** | ✅ One title (≤70 characters) and one description (120–160 characters) per page, in `content/_seo.json`. No duplicates and no fragments. The Party and Graduation pages now describe themselves. |
| **P1-4 One business name** | ✅ "Mae Photo Booths LLC", exactly as on the profile, in titles, the header and footer, and the structured data. "Mae Photo Booths" is used as the short form. The build normalises the old site's five variants. Customer review quotes are left as written. |
| **P1-5 Hours, map, profile links** | ✅ Done:<br>• the hours are in the footer, the contact page and the structured data<br>• a map of Montgomery, IL is on the contact and Montgomery pages, and the other city pages show the route from Montgomery<br>• "Find us on Google", "Google reviews" and "Write a Google review" links; the review link now goes straight to Google instead of through Trustindex<br>• the contact page has the name, town (Montgomery, IL) and phone, the service area and a link to every city |
| **P2-1 Missing pages** | ✅ The broken Party page is fixed: its URL held graduation copy, and the Graduation URL held digital-booth copy. The graduation copy moved to its own URL. The Party page was rebuilt from Mae's own party, birthday, Sweet 16 and quinceañera copy found elsewhere on the site.<br>➖ Separate Quinceañera, Gala, Confession booth and School/prom pages: not built, by the owner's decision. They stay covered as sections on the Party page and the photo-booth comparison page. |
| **P2-2 Cannibalisation** | ✅ Each page now has a distinct target:<br>• `/services/photo-booths/` is "Compare Our Photo Booths"<br>• the backdrop pages were removed on 14 Dec 2026, when Mae stopped offering backdrop rental<br>• the Montgomery page is titled "Photo Booths for Montgomery, IL Events", so it doesn't compete with the home page |
| **P2-3 H1s** | ✅ Every H1 names the service, the city or both. No generic H1s ("Gallery", "Contact Us") remain, and no two pages share an H1. |
| **P2-4 Reviews** | ✅ 2–3 Google reviews are on every booth, event and city page. They are picked at random for each page from the real reviews, with the page as the seed so rebuilds stay stable; on the Party, Wedding and Mirror pages one review that matches the topic leads (the Sweet 16 review on Party). The rating and count are set in one place (`BIZ`).<br>❗ Only 8 of the 115 reviews can be collected: Google hides the review list from signed-out visitors, and the old site's Trustindex widget stores 8. More need the owner (below). No reviews are written or paraphrased. |
| **P2-5 Structured data** | ✅ Done:<br>• LocalBusiness now has the profile name, `geo`, `openingHoursSpecification`, `image`, `logo`, `hasMap`, and the profile URL in `sameAs`; the self-serving `aggregateRating` was removed<br>• `Service` markup on the 11 booth and event pages<br>• `BreadcrumbList` on every inner page |
| **P2-6 Address display** | ✅ At the owner's request (14 Dec 2026), the site shows only "Montgomery, IL": no street, ZIP or coordinates on the pages or in the structured data. The checker now flags any of them. The Google profile still shows the street address. To match the site, the owner can hide it there by making the profile a service-area listing (see "Needs the owner"). |
| **P2-7 Anchors and images** | ✅ Done:<br>• internal anchors say where they go, e.g. "Mirror photo booth rental" and "Photo booth rental in Naperville, IL"; there are no "Explore more" or "Read more" links<br>• all 293 photos and videos on the site have alt text written from the image itself<br>• every file is named after what it shows (e.g. `mirror-photo-booth-purple-led-frame-stanchions-red-carpet.webp`); `tools/name_media.py` does the renaming |
| **P3 404 page** | ✅ `site/404.html`, in the same design, with links to the main sections. |
| **P3 Gallery weight** | ✅ Each gallery shows 24 photos with a "Show more" button. Video posters load only when a video comes into view; browsers fetch posters even in hidden tabs, which caused most of the weight. On a 390 px screen the gallery went from 76 requests (4.5 MB) to 15 (1.0 MB); the home page went from 17 requests to 13. |
| **P3 Blog titles** | ✅ Shortened to 53–68 characters. The on-page H1s keep the full title. |
| **P3 "Interactive Photo Experiences!!!"** | ✅ Removed; each page has a subtitle that says what the page offers. A leftover "Hero copy:" label and a "Call or text: l (630)…" typo were also removed. |
| **P3 Freshness** | ✅ The home page gallery strip is in place. ❗ Keeping it current (new events each month) is the owner's job. |

**Still needs the owner.** These are the only items `tools/seo_check.py` reports:

1. **City template copy** (median 67% the same, max 76% Joliet vs Oswego). Each city now has its own venues, vendors, map, nearby areas and reviews; the remaining overlap is Mae's original copy with the city name swapped. Rewriting that copy per city, or adding reviews and photos tagged to a city, would lower it.

Also for the owner, though not flagged by the checker:

- **More reviews.** Export or paste the full Google review list from the Business Profile dashboard into `content/_reviews.json` (or connect a paid review widget), and the build spreads them across the pages.
- **Check the recommendations** in `content/_local.json`: remove any business Mae wouldn't vouch for, add favourites, and re-check them once a year, since venues close and rename.

---

## Original findings (before the fix round)

## Verdict

The **structure** is what Whitespark recommends:

- a dedicated page for each booth and event type;
- hub pages for services, events and locations;
- the home page links to every service page;
- the same name, address and phone on every page;
- crawlable HTML;
- fast and mobile-friendly.

Most of the **page-level signals** that the 2026 survey puts at the top for local results are weak or broken. Most of them were inherited from the current maephotobooth.com:

1. **Seven of the eight city pages are templated.** With the city names removed, they are a median **71% word-for-word the same** (up to 77%). Whitespark lists "duplicate content across all pages, with only the city name changed" as the number-one service-area page mistake.
2. **The home page H1 has no keyword or city in it** ("Every night deserves a close-up.") and its title tag doesn't name Montgomery. Keywords in the Google Business Profile landing page's title (#17) and headings (#20) are both top-20 map-pack factors.
3. **Title tags and meta descriptions are broken across the site**, copied from the old site:
   - **4 titles:** the attendant service, unlimited, backdrop-rental-for-events and Downers Grove pages have two titles glued together (141–153 characters).
   - **17 of 36 descriptions:** fragments of page text, including "Hero copy: …".
   - **2 descriptions describe the wrong page:** the Party page's is about graduation parties; the Graduation page's is about the digital booth.
4. **There are no hours, no map, and no link to the Google Business Profile** anywhere on the site, and the contact page is 6 words long.
5. **The business name is spelled five ways:** "MAE Photo Booths LLC", "Mae Photo Booth LLC", "Mae Photo Booth", "MAE Photo Booths" and "Mae Photo Booths". The name on the site matching the profile exactly is factor #15 ("HTML NAP matching GBP NAP").

| Area | Status |
|---|---|
| Dedicated page per service | ✅ Good. A few services and events mentioned on the site have no page (see P2-1). |
| Site architecture, hubs, internal links | ✅ Good. Anchor text could carry more keywords. |
| City / service-area pages | ❌ Templated (71% duplicate), no local reviews, no map, no local photos |
| Home page (likely the Google Business Profile landing page) | ⚠️ Strong content; the H1 and title miss "photo booth rental" + Montgomery |
| Title tags and meta descriptions | ❌ 4 titles broken; 17 of 36 descriptions are fragments, 2 describe the wrong page |
| Name/address/phone consistency | ⚠️ Same address and phone everywhere; the name is spelled five ways |
| Hours, map, profile link, review links | ❌ Missing |
| Reviews on site | ⚠️ 8 real reviews; none on city or service pages; a fixed "115" count |
| Structured data | ⚠️ LocalBusiness on every page but incomplete; no Service markup |
| Images | ⚠️ Fast WebP, but generic alt text and filenames |
| Scannable content | ✅ Headings, bullets and FAQs throughout |
| Speed / mobile / crawlability | ✅ Home: 17 requests, about 560 KB, LCP 0.6 s on mobile. All content is in the HTML. |
| Technical basics | ⚠️ Canonical tags, sitemap and robots.txt are present; no 404 page |

---

## P1: fix first (largest ranking impact)

### P1-1 Make every city page genuinely local

**Rule:**
- Service-area pages must not be "duplicate content … with only the city name changed". They need "unique, locally relevant content" that matches what people in that city search for.
- Add reviews from customers in that city, a gallery of work done there, and a map of the service radius.
- Link between neighbouring area pages.

These come from the Service Area Landing Page guide and the 20-elements note. Geographic keyword relevance of content is map-pack factor #18 and the #2 local-organic factor.

**Found:**
- Montgomery, Aurora, Naperville, Oswego, Chicago, Joliet and Plainfield share the same skeleton: the same H2s with the city swapped, the same four booth cards, the same FAQ questions, and 5 identical images.
- The pages are 71% the same on median (77% for Joliet vs Plainfield).
- None shows a review, a map, or a photo taken in that city.
- **Downers Grove is the exception.** At 1,546 words it is only 14% similar to the others and has real local content (office parks, the Main Street event culture, DuPage County weddings). It has **no images**, though.

**Fix, per city page:**
1. Rewrite the body like Downers Grove: name the city's actual venues, neighbourhoods, schools and event calendar. Aurora already names a few (Two Brothers Roundhouse, Stonebridge Country Club, Waubonsie Valley High, Phillips Park); build on those.
2. Add 1–3 Google reviews from customers in that city. The review text or the event usually says where it was.
3. Add photos and videos from events in that city, with a file name and alt text that say where: e.g. `naperville-wedding-mirror-booth.webp`, "Mirror photo booth at a Naperville wedding reception".
4. Add a "Booths we bring to {city}" section that links each booth with keyword anchor text, not "Call now".
5. Replace the generic FAQs with questions people in that city actually ask, from People Also Ask and from calls.
6. Add a "Nearby areas we serve" block linking 2–4 neighbouring city pages. Today the city pages reach each other only through the footer.

**Owner input needed:** which venues and events in each city, the reviews, and photos from each city. Whitespark's own advice is to hold a page back rather than publish thin content.

### P1-2 Put the keyword and the city in the home page H1 and title

**Rule:** the title and H1/H2 of the Google Business Profile landing page carry the main keyword and city (#17 and #20 in the map pack). The title format is keyword + city + business name, with the name matching the profile.

**Found:**

| | Current |
|---|---|
| Title | `Photo Booth Rental Illinois \| Mirror, 360 & Digital \| Mae Photo Booth` (69 characters; no Montgomery; name differs from the profile name) |
| H1 | `Every night deserves a close-up.` (the design's slogan) |

The keyword sentence is only an H2 further down the page.

**Fix:**
- **Title:** `Photo Booth Rental in Montgomery, IL & Chicagoland | MAE Photo Booths LLC`
- **H1:** promote the eyebrow line to the H1, e.g. "Photo booth rental in Montgomery & Chicagoland", styled exactly as the eyebrow is today. Keep "Every night deserves a close-up." as the large display line in a `<p>`. The design doesn't change; the heading structure does.
- Use the exact profile name in the title. This assumes the home page is the profile's website link, which is normal for a single-location business.

### P1-3 Repair the broken title tags and meta descriptions

**Rule:** a clean, unique title per page (keyword, city, business name), no synonym stuffing. Write meta descriptions to earn the click (Website Optimization Basics).

**Found:** these came across from the old site's SEO plugin output.

| Page | Problem |
|---|---|
| `/photo-booth-attendant-service/` | Title is 150 characters: two titles concatenated. Description is a 410-character fragment starting "Hero copy:" |
| `/unlimited-photo-booth-rental/` | Title 141 characters, two titles. Description 408 characters. |
| `/services/backdrop-rental-for-events/` | Title 143 characters, two titles. Description 429 characters. |
| `/locations/downers-grove-il/` | Title 153 characters, two titles. Description 418 characters, starting "Contact Us …" |
| `/contact-us/`, `/gallery/` | Description is navigation text ("Contact Us Interactive Photo Experiences!!! …") |
| `/events/party-photo-booth-rental/` | **Description describes the wrong page:** "The Ultimate Photo Booth for Graduation Parties…" |
| `/events/photo-booth-for-graduation-parties/` | **Description describes the wrong page:** "Digital Photo Booth Rental: The Modern Standard…" |
| Mirror, 360, Sky 360, Digital, Corporate, Wedding, and the `/events/`, `/services/` and `/locations/` hubs | Description is the page's headline run into its first sentence, cut off mid-sentence; mirror's starts with a stray `'` |
| 3 blog posts | Titles of 108–112 characters |

**Fix:** write one title (50–65 characters) and one description (140–160 characters) per page, in `content/*.json`. Examples:
- `Photo Booth Attendant Service in Illinois | MAE Photo Booths LLC`
- `Unlimited Photo Booth Rental – No Per-Print Fees | MAE Photo Booths LLC`

Title length itself is not a ranking factor (LSRF calls that a myth), but these titles are malformed and will be rewritten by Google.

### P1-4 Use one business name everywhere, exactly as on the Google profile

**Rule:** the name, address and phone in the page HTML match the profile (factor #15). Use the same name and logo everywhere.

**Found:** 201× "MAE Photo Booths LLC", 57× "Mae Photo Booth", 41× "Mae Photo Booth LLC", 38× "MAE Photo Booths", 13× "Mae Photo Booths". The domain is `maephotobooth.com` (singular); the email is `maephotobooths@` (plural).

**Fix:** confirm the exact profile name (the review widget shows "Mae Photo Booths LLC"). Use it in the header and footer, the structured data, the titles, and the first mention on each page. Casual short forms in body text are fine; the formal name must be consistent. Also confirm that the street address should be shown at all (P2-6).

### P1-5 Add hours, a map, a Google profile link and review-profile links

**Rule:**
- Show accurate hours matching the profile ("do NOT list your hours other than what they actually are").
- Embed the Google Map from the business listing, not just an address map.
- Link the site to the profile.
- Add icons that link to the business's review profiles.

These come from the Location Landing Page guide, LSRF and Website Optimization Basics.

**Found:**
- No hours anywhere.
- No map embed.
- The only "review" link goes through a Trustindex redirect.
- The contact page has an H1, a subtitle and the shared form: 6 words of its own.

**Fix:**
- **Contact page:** full name/address/phone, hours, the embedded profile map, service-area text, "Call or text", and links to the Google and Facebook review pages.
- **Footer:** add hours and a "Find us on Google" link.
- **Montgomery page:** add the map too, since it is the home city.

**Owner input needed:** the hours as shown on the profile, and the profile's share link.

---

## P2: next

### P2-1 Add the missing service and event pages the site already promises

**Rule:** a dedicated page for each service is the #1 local-organic factor and #2 for AI-search visibility. Shaw: a page for every service and sub-service, with FAQs from People Also Ask.

**Found:** these are named on the site with no page of their own:
- **Quinceañeras and Sweet 16s:** named on the home page and in FAQs, folded into the "Party" page.
- **Charity galas / fundraisers:** a home-page row links to the generic `/events/` hub.
- **The Confession PhotoBooth:** an H2 on `/services/photo-booths/`.
- **Birthday parties:** inside the Party page.
- **School / prom / homecoming events:** the gallery has Oswego Homecoming and prom photos.

**Fix:** add a page for each the business really sells, starting with Quinceañera and Gala/Fundraiser, which have photos on the site already. Then point the home-page "Fundraiser & Gala" row at its own page instead of `/events/`.

### P2-2 Resolve keyword overlap (cannibalisation)

**Found:**
- `/` and `/services/photo-booths/` both target "Photo Booth Rental in Illinois" in title and H1.
- `/services/backdrops/` and `/services/backdrop-rental-for-events/` both target "Backdrop Rental … Illinois".

**Fix:**
- Point `/services/photo-booths/` at "compare our photo booths" intent: a comparison of the four booths, with links to each.
- Make `/services/backdrops/` the backdrop **collection** ("Backdrop styles") and keep `/services/backdrop-rental-for-events/` as the backdrop **rental service** page.
- Give each a distinct title and H1.

### P2-3 Make every H1 say what the page is

**Found:**
- Downers Grove's H1 is just "Downers Grove, IL".
- The attendant, unlimited and backdrop-rental pages use their lower-case menu labels ("Photo booth attendant service").
- The gallery and contact H1s carry no keyword.

**Fix:** "Photo Booth Rental in Downers Grove, IL", "Photo Booth Attendant Service", "Photo Booth Gallery – Chicagoland Events", "Contact MAE Photo Booths – Montgomery, IL".

### P2-4 Show reviews where people decide

**Rule:** show third- and first-party reviews on service and area pages, without cherry-picking only the positive ones.

**Found:**
- Reviews appear only on the home and testimonials pages (8 Google reviews, captured once).
- The "Rated 5.0 from 115 Google reviews" text is fixed in the code and will go stale.

**Fix:**
- Add 2–3 relevant reviews to each booth, event and city page; for example, the Sweet 16 review goes on the Party/Sweet 16 page.
- Either refresh the count whenever reviews are added, or embed a live review feed on the testimonials page.
- Link "Read all reviews on Google" to the profile.

### P2-5 Complete the structured data

**Rule:** "website content marked up in schema" rates highest for AI search. Whitespark points to Google's local business structured-data guidelines.

**Found:**
- Every page has the same LocalBusiness block: name, address, phone, email, areaServed, aggregateRating and Facebook.
- Missing: `geo`, `openingHoursSpecification`, `logo`/`image`, the Google profile URL in `sameAs`, and `priceRange`.
- No `Service` markup on the booth and event pages.
- No `BreadcrumbList`, although the visible breadcrumbs exist.
- The `aggregateRating` is self-reported on the business's own site. Google does not show star rich results for that on LocalBusiness, and the "115" is fixed in the code.

**Fix:**
- Fill in the LocalBusiness block once (with hours and the profile URL) and output it on every page.
- Add a `Service` block (name, `provider` → the LocalBusiness `@id`, `areaServed`) on each booth and event page.
- Add `BreadcrumbList` to inner pages.
- Remove `aggregateRating`, or keep it only if it is updated whenever reviews are.
- FAQPage markup is already present. Google stopped showing FAQ rich results for most sites in 2023, but the markup is harmless and AI tools still read it; keep it.

### P2-6 Decide how the address is shown

**Rule:** a service-area business that hides its address on the profile should not publish one ("Don't put a visible address on a SAB profile"). A business that shows its address should match it exactly.

**Found:** the full street address was in the footer, the booking section, the structured data and the contact links. It was removed on 14 Dec 2026 at the owner's request; the site now says only Montgomery, IL.

**Fix:** check the profile.
- If the address is **shown** there, keep it everywhere, exactly as written on the profile.
- If the profile is a **service-area** listing (address hidden), replace the street address with "Based in Montgomery, IL · Serving Kane, Kendall, DuPage & Will counties", and drop `streetAddress` from the structured data.

### P2-7 Keyword anchor text and descriptive images

**Rule:** keywords in the anchor text of internal links (#19 local organic). Describe images in their alt text and use the keyword or city in image file names when it's natural.

**Found:**
- Common anchors are "Call now", "Explore the Mirror booth", "Read more" and "Get local pricing".
- 186 images on booth, event, service and hub pages have generated alt text such as "MAE Photo Booths — {page heading}", repeated across a page.
- The gallery's 88 images also have generic alt text.
- File names are camera numbers (`2026-02-image-6-14.webp`).

**Fix:**
- Anchors: "Mirror photo booth rental", "Sky 360 photo booth in Naperville" and similar.
- Write real alt text for the 40–50 images people actually see first: hero, booth, event and city photos.
- Rename those files descriptively. The build tool can map new names without touching the content.

---

## P3: polish

- **404 page:** add `site/404.html` in the same design, with links to booths, events, locations and contact.
- **Gallery weight:** at 390 px wide the gallery loads 77 requests (about 4.6 MB) on arrival, because Chrome's lazy-load margin is large and the masonry columns are tall. Show 24 items with a "Show more" button, or split it into an event-type gallery per page.
- **Content freshness:** freshness of content across the site and on service pages is a mid-table organic factor in the 2026 survey. Add a "Recent events" strip (latest gallery items, with the city named) to the home and city pages, and update it monthly. Whitespark advises against scheduled filler posts ("It's garbage"); a few strong guides beat weekly posts.
- **Blog post titles:** three titles of 108–112 characters. Shorten them for search results; the on-page H1 can stay long.
- **"Interactive Photo Experiences!!!"** subtitles on about, gallery, contact, testimonials and blog: replace them with a sentence that says what the page offers.
- **Neighbourhood and nearby-city pages** (Batavia, North Aurora, Yorkville, Bolingbrook): only when they can be as local as Downers Grove. Whitespark: "Wait until you are [ready]" rather than publish thin pages.

---

## Already done well (keep)

- **Dedicated pages:** one per booth (Mirror, 360, Sky 360, Digital), per event type (Wedding, Corporate, Graduation, Party), plus Attendant and Unlimited. This matches Shaw's #1 recommendation.
- **Hubs:** `/services/`, `/events/` and `/locations/` hub pages. The home page body links to the four booths, the four event types and all eight cities; menus and footer link every page in plain HTML. Every page is within 2 clicks of the home page.
- **Contact details and calls to action:** the phone number in the header bar, in the booking band and as a tap-to-call link; a call to action high on every page and again at the end.
- **Scannable content:** H2/H3 sections, bullet lists and FAQ accordions on service pages; no walls of text.
- **Crawlable:** all text and links are in the HTML; JavaScript only adds menus, tabs, the lightbox and the form hand-off.
- **Fast and mobile-friendly:** home on mobile is 17 requests, about 560 KB, LCP 0.6 s (measured locally). Responsive layout; self-hosted fonts.
- **Canonical tags and URLs:** a canonical tag on every page; unchanged URLs, so existing rankings carry over; `sitemap.xml` and `robots.txt` in place.

## Needs the owner (cannot be fixed in code alone)

The profile answered the name, address, hours, map and landing-page questions. Venues and vendors are now recommendations, and the extra event pages were dropped by the owner (see the status section at the top). What remains:

| Item | Why |
|---|---|
| City-specific copy, reviews and photos | P1-1 |
| The full review list (only 8 of 115 are collectable) | P2-4 |
| Hide the street address on the Google profile (make it a service-area listing), so the profile matches the site, which now shows only Montgomery, IL | P2-6 |
| Redirect the old backdrop URLs (`/services/backdrops/`, `/services/backdrop-rental-for-events/`, `/blogs/backdrop-rental-ideas-that-wow-from-wedding-floral-walls-to-party-corporate-displays/`) to `/services/` when maephotobooth.com moves to this site | Backdrop rental removed, 14 Dec 2026 |

## Outside the website (for completeness)

In the 2026 survey, the profile itself (primary category, keywords in the business name, address in the city searched) and review signals lead the **map-pack** rankings. Expert-curated "best of" lists and citations lead **AI-search** visibility: "3 of the top 5 AI Search visibility factors are citation factors". The memberships the site already shows (Oswego and Batavia chambers, WeddingWire, The Knot, 100 Layer Cake) are exactly that kind of citation. Keep those listings' name, address and phone identical to the profile.
