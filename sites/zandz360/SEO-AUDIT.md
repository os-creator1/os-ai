# SEO audit: Z and Z 360 Photobooth Rentals

Audited on 9 Dec 2026 with `python3 -I tools/seo_check.py`: **23 pages, 0 FIX, 11 OWNER**. Playwright over all 23 pages at 1440 px and 390 px: no 4xx responses, no script errors, no horizontal overflow.

## Status

| Finding (rule, source) | What was done |
|---|---|
| Titles 30–70 characters, unique, keyword + city + name (Whitespark) | Every title written in `content/_seo.json`; the home title uses the full profile name, inner pages the short name ZandZ360. |
| Meta descriptions 120–160 characters, unique, written for the page | Written per page (128–153 characters). |
| One unique keyword H1 per page; city pages name the city; no generic H1s | Done. The home H1 is styled as the small eyebrow line; the big slogan is a `<p>`. |
| NAP identical everywhere, with hours | Name, phone, email, city and hours in every footer; the contact page adds the Google profile map, service area and links to every city. |
| Google profile links go straight to Google | "Find us on Google" (CID link), "Google reviews" and "Write a Google review" (place ID `ChIJae8tUZIwC4sREn5H1cX6P1Y`, derived from the hex ID in the Maps link) in every footer. |
| LocalBusiness JSON-LD (no aggregateRating); Service; BreadcrumbList; FAQPage | On every page as specified. `address` has no street (see owner questions). |
| Keyword anchors, never "Learn more" | Every link says where it goes; the checker fails generic anchors. |
| Images: WebP, max 1600 px, width and height, alt written by looking, descriptive file names | All 12 photos and 4 videos; alt text in `_alt.json`; files named by `tools/name_media.py`. |
| Videos: first 4 per page get `poster`, the rest `data-poster` | Built in, and checked. |
| 300+ words per page except contact and gallery | Smallest page is 302 words. |
| Canonical, sitemap.xml, robots.txt, designed 404 | Done. |
| City pages: booth cards, "Venues & vendors we recommend in <city>" (3–6 venues, 2–4 vendors, not-affiliated line), map, "<city> and nearby areas" with 3–4 links, 2 reviews | Done for Houston, Katy, Sugar Land, The Woodlands and Pearland. Highest text similarity between two city pages: 39% (4-word shingles, city names replaced). |
| Real reviews, seeded by page slug | 5 real reviews, word for word; 3 shown on the home page, 2–3 on service, event and city pages. |
| Home on mobile: about 20 requests and 1 MB | 12 requests, about 700 KB. |

## The business's profile facts

- **Name on the profile:** Z and Z 360 Photobooth Rentals (short form ZandZ360; legal name Z and Z 360 LLC on the booking page).
- **Map pin:** 29.8266774, -95.46119. **Hex ID in the Maps link:** `0x8b0b3092512def69:0x563ffac5d5477e12`, giving CID `6214961738388307474` and place ID `ChIJae8tUZIwC4sREn5H1cX6P1Y` (the conversion reproduces the known IDs of the reference site).
- **Category:** party equipment rental service (from the Maps data).
- **Phone** 346-327-6119; **email** zandz360photobooths@gmail.com; **hours** (old site) customer service Mon–Fri 8:00 AM–7:00 PM; **service area** Houston and surrounding areas.
- The Google profile could not be opened (the sandbox blocks google.com), so the profile wins only where the Maps link gave data. Everything else comes from the owner's flyers, the previous Site123 website and the booking page.

## What still needs the owner

- Target cities (Houston, Katy, Sugar Land, The Woodlands, Pearland) were chosen from 'Houston and surrounding areas'. Confirm them, and give travel fees by city.
- Quote form: leads post straight into the MotionGrove business with phone +13463276119 (registry entry in sites/site-leads.json); if that business is not found they fall back to email. Confirm the first real lead appears in the account.
- Two uploaded poster files are byte-identical (the Signature 360 poster) and two are near-copies (the group on the platform); all are kept as asked. 12.jpg (a flyer with a QR code that does not scan) and 1.jpg (the logo) are not used.
- Prices for the audio guest book, red carpet, backdrops and attendant add-on are not published anywhere. The poster says $150/hr for the 360 booth but the booking page says $300 for 2 hours plus $99 for each extra hour; the site uses the booking page.
- Hours: the old site lists customer service Mon-Fri 8:00 AM-7:00 PM. Confirm they match the Google profile hours, and add holiday hours if any.
- Rating and review count: not collectable without a Google login, so the site shows no 'rated X from N' line and no aggregateRating. Send both numbers to add them to the text.
- Street address: none is published (the profile is a service-area listing and the old site shows only 'Houston, TX 77045', while the Maps pin is in north Houston). Confirm what the profile shows and whether to publish an address.
- Two Instagram handles exist: @360_photobooth_rental_htx (old site, flyer) and @zandz360 (booking page). The site links the first. Confirm which is live.
- Only 5 real reviews could be collected (from the old website; 3 are labelled Google reviews). Send more, word for word with names, to _reviews.json.
- The old Site123 site was a single page, so there are no old page URLs to keep. Confirm zandz360.com will serve this site, so the canonical URLs are right.
- Venues and vendors come from public listings (Zola, PartySlate, city and hotel pages) and the owner's own preferred-vendor list; none was confirmed open this month. Re-check yearly.

## Original findings and sources

| Rule | Source |
|---|---|
| Title and H1 carry the service keyword and city; the business name is in the title | Darren Shaw / Whitespark local on-page checklist |
| NAP consistent with the Google Business Profile on every page | Whitespark local citation and on-page guidance |
| LocalBusiness schema with geo, hours, sameAs; no self-served aggregateRating | schema.org LocalBusiness; Google's review snippet policy |
| Descriptive anchors and alt text | Google Search Central: link and image best practices |
| City pages need unique local content, not a template with a swapped name | Whitespark: location landing pages |
| Local venue and vendor recommendations, labelled as independent | Task contract (local relevance without claiming past work) |

## Sources for the venue and vendor research

Directory and official pages found by web search; existence is confirmed by the listings, not that each is open today.

- Houston: https://www.partyslate.com/find-venues/near/houston-tx-usa/types/ballroom , https://zola.com/wedding-vendors/search/houston-tx--wedding-venues--ballrooms-banquet-halls , https://www.visithoustontexas.com/places-to-stay/perfect-venue-for-every-bride/ ; vendors are from the owner's own preferred-vendor list at https://6331bce234710.site123.me
- Katy: https://www.zola.com/wedding-vendors/search/katy-tx , https://zola.com/wedding-vendors/search/katy-tx--wedding-venues?page=3 , https://www.zola.com/wedding-vendors/search/katy-tx--wedding-florists , https://www.zola.com/wedding-vendors/wedding-planners/from-cakes-to-i-do , https://zola.com/wedding-vendors/wedding-cakes-desserts/half-half-bakery
- Sugar Land: https://www.marriott.com/en-us/hotels/housl-houston-marriott-sugar-land/events/ , https://www.tagvenue.com/us/venues/houston/31400/milano-event-center , https://visitsugarlandtx.com/post/say-i-do-in-sugar-land-town-square , https://www.zola.com/wedding-vendors/search/sugar-land-tx--wedding-florists
- The Woodlands: https://www.zola.com/wedding-vendors/search/the-woodlands-tx--wedding-venues , https://zola.com/wedding-vendors/wedding-venues/the-woodlands-resort , https://zola.com/wedding-vendors/wedding-venues/the-peach-orchard-venue , https://www.zola.com/wedding-vendors/search/the-woodlands-tx--wedding-florists
- Pearland: https://parks.pearlandtx.gov/facilities/westside-event-center , https://www.zola.com/wedding-vendors/search/pearland-tx--wedding-venues , https://www.marriott.com/en-us/hotels/houcp-courtyard-houston-pearland/events , https://www.zola.com/wedding-vendors/search/pearland-tx--wedding-florists--romantic
