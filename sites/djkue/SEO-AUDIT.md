# DJ Kue Events: local SEO audit

Rules: Whitespark Local Search Ranking Factors and Darren Shaw's guidance on location landing pages, as applied in `sites/maephotobooth/SEO-AUDIT.md`. Checked by `tools/seo_check.py`: 29 pages, 0 FIX, 3 OWNER.

## Status

| Finding on dj-kue.com | What was done |
|---|---|
| One page, tiny site: no service, event or city pages; title "DJ Kue" on every page | 29 pages: home, 8 service pages, 6 event pages, packages, about, testimonials, recent events, gallery, contact, locations hub and 5 city pages. Unique 30–70 character titles, 120–160 character descriptions and a keyword H1 on each (`content/_seo.json`) |
| No H1 with a keyword, no city in the title | Home H1 "DJ, MC & Photo Booth in Tampa, FL & Tampa Bay"; city H1s name the city |
| No structured data | LocalBusiness on every page (no aggregateRating), Service on service, event and city pages, BreadcrumbList on inner pages, FAQPage where there are FAQs |
| No alt text, camera-number file names | Alt text written from each photo; files named after the alt text |
| Thin pages | 300+ words everywhere except the contact and gallery pages |
| No canonical, sitemap, robots or 404 | Added, with a designed 404 |
| Reviews only as truncated blog posts | Nine client testimonials, word for word, ending at the sentence where the old site cut them; 2–3 per service, event and city page |
| No local pages | City pages for Tampa, St. Petersburg, Clearwater, Brandon and Spring Hill, each with a unique intro, venues, vendors, map, nearby links, services and reviews |
| Quote by mailto only | Form posts to MotionGrove (see README), email fallback |

## Business facts used (from dj-kue.com)

DJ Kue Events, Tampa, Florida; 352-573-9572; events@dj-kue.com; in business since 1993; about 200 weddings a year; DJs with 8–10 years of wedding experience; Se habla español; Instagram @DjKueEvents, TikTok @Djkue12, Pinterest Djkueprosound; DJ packages Bronze, Silver, Gold Experience.

## What still needs the owner

1. **Google Business Profile.** It could not be opened without a login while building. Confirm the exact profile name (the site uses "DJ Kue Events"; the web also shows "DJ Kue Professional Sound & Lighting" and "Elite Sounds Entertainment"), street address or service-area setting, hours, category, rating, review count, coordinates, place ID and the write-review link. Until then the Google links are a Maps search, the footer says "Call or message us for availability", and LocalBusiness has no `geo` or `openingHoursSpecification`. Put the real values in `BIZ`.
2. **Service area and travel fees.** Tampa is the home city from dj-kue.com; the other four cities (St. Petersburg, Clearwater, Brandon, Spring Hill) are an assumption near Tampa. Confirm the cities, the radius and any fees.
3. **Prices.** None are published; the site says to call. Say if you want prices shown.
4. **Reviews.** The nine testimonials come from dj-kue.com and are not Google reviews. Send Google reviews to add. The old posts are cut off by the old site; send full texts if you want them complete. A tenth post (a Facebook screenshot naming "Elite Sounds Entertainment") and two photos of children were left out.
5. **Past venues.** None are listed; send any you want shown. The recommended venues and vendors are independent, drawn from public directories; re-check them yearly.
6. **Related sites.** The old site links to a photographer (culture7studios.com) and to elitesoundentertainment.com; they are not linked here.
7. **Domain.** Connecting dj-kue.com is a separate step.
