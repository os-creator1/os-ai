# Big Bang Fotos — local SEO audit

Rules: Whitespark's Local Search Ranking Factors and its service-area / location landing-page guides (Darren Shaw). `tools/seo_check.py` re-runs every check below.

## Status

| Finding on the old Wix site | What was done |
|---|---|
| One title and description for the whole site; generic H1s | Unique title (30–70 characters), description (120–160) and keyword H1 for every page (`content/_seo.json`) |
| About, FAQ, privacy and accessibility pages were unedited Wix templates; AI, Glam and Roamer pages held "Upcoming Tour Dates" band text; Contact, Services copy and Private Events had only a form | Real pages written from the business's own service descriptions; template pages dropped (privacy and accessibility statements need owner-written text) |
| No city pages | Seven city pages with local sections: booths we bring, venues and vendors we recommend, route map from the Atlanta address, nearby-city links, city FAQs |
| No structured data checked | `LocalBusiness` (name, address, phone, geo, hours, image, logo, hasMap, sameAs; no aggregateRating), `Service` on service/event/city pages, `BreadcrumbList`, `FAQPage` |
| Images with no descriptive alt text or file names | Alt text written from each image; files named after what they show; WebP ≤1600 px; width/height set; first 4 videos get a poster, the rest load theirs when scrolled near |
| NAP | Name, address, phone and hours identical in the footer of every page; contact page has the full NAP, hours, Google map, service area and every city |
| No Google links | "Find us on Google", "Google reviews" and "Write a Google review" go straight to Google |
| Generic anchors | Anchors say where they go ("Print photo booth rental in Atlanta") |
| No 404, sitemap or robots | Added |

## Profile facts (Google Maps embed, read 9 Dec 2026)

- Place ID `ChIJL1LL2Qv99IgRe17MRVaPn48`, CID `10349148069421670011`
- 650 Ponce De Leon Ave NE Ste. 300 2647, Atlanta, GA 30308 · +1 404-918-1205 · 33.7736735, -84.366811
- Category: party equipment rental service · 4.9 stars from 86 reviews
- Hours 7am–2am from the owner (the embed shows none)

## Needs the owner (OWNER in the checker)

1. **Reviews.** Google hides the review text from signed-out visitors and the old site loads it from a widget. No review could be collected, so none are shown; rating and review count and links to Google are. Send 3–6 real reviews with names.
2. **Exact profile name.** The Maps embed shows "Big Bang Fotos | Photo Booth Rental Atlanta"; the owner gave "Big Bang Fotos".
3. **Prices and packages.** Only "from $175 per hour" was given. Package contents, lengths, add-on prices and travel fees are not published.
4. **Hours on holidays** and whether 7am–2am applies every day.
5. **Facebook and other socials;** only Instagram (@bigbangfotosatl) was supplied. The old site says @bigbangfotos.
6. **Venues the business has worked at, per city,** and customer reviews from each city.
7. **Real About text** (founder, story, team) and team/equipment photos; privacy policy, terms and cancellation policy text.
8. **City-page similarity** is a median 46% of body text with city names masked; city-specific reviews, photos and venue stories would lower it.
9. **No design export** was attached: send it if the look should follow it.

## Original findings and sources

Titles/descriptions, H1s, NAP consistency, GBP links, LocalBusiness and Service markup, location landing pages with unique local content and recommendations, review presence and alt text follow Whitespark's Local Search Ranking Factors and service-area page guidance. Venue and vendor listings were checked on 9 Dec 2026 in the Zola, The Knot, Here Comes the Guide and City of Sandy Springs sites (URLs in `content/_local.json`); they are directory listings, not endorsements.
