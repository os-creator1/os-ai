# Local SEO rulebook

Version **2026.12.2**, last reviewed **2026-12-25**. This is the human edition of `app/Library/AgencySeo/Rulebook.php`;
`tests/Feature/AgencySeo/RulebookTest.php` fails when a rule exists in one and not the other.

## Order of authority

1. **Google policy** (Business Profile guidelines and API policies, review policy, Search Essentials, spam policies) always wins.
2. **Expert research**: Darren Shaw's Whitespark *Local Search Ranking Factors*, 2026 edition (published 2025-11-06, 47 experts,
   187 factors). Survey opinion, not Google documentation.
3. **Experimental**: worth doing for customers, with weak or no ranking evidence.

No rule promises a ranking. The research was read on 2026-12-25; group weightings are images on the source page and are
deliberately not quoted here.

## What the 2026 research says (summary)

* Map results: primary category, proximity, business name keywords, physical address in the searched city and **being open at
  the time of the search** lead; then ratings, secondary categories, review quantity, recency and a sustained flow.
* Local organic: **a dedicated page for each service**, city relevance of content, inbound link quality, title tags, internal
  linking and topical focus.
* Negative / risk: permanently closed flags, wrong primary category, false addresses, very low ratings.
* Not actionable and never to be faked: proximity to the searcher and keywords in the business name (adding keywords to the
  Google business name breaks Google's guidelines).

## Ranking, conversion, compliance

Each rule carries an `effect`. **ranking**: experts associate it with being found (a survey, not a promise).
**conversion**: it helps someone who already found the business choose it. **both** (review volume). **compliance**:
keeps the profile and site within Google's rules. **measurement**: needed to see what is happening. Posts, photos,
descriptions, replies and booking links are treated as conversion work, never as a ranking tactic.

Google's own page (support.google.com/business/answer/7091) names only relevance, distance and popularity, and says
there is no way to request or pay for a better local ranking. It does not mention posts.

## Hard lines from Google

* Reviews: no incentives, no gating, no selecting happy customers, no quotas, never ask for specific wording or keywords.
* Business Profile API: replies, posts and listing edits need the owner's prior, specific, express consent.
* Content: no doorway pages, no mass-produced or duplicated city pages, no fabricated events, testimonials, prices or addresses.

## How to update when new research is published

1. Edit the rule in `Rulebook.php` (reason, evidence, priority, confidence, source).
2. Bump `Rulebook::VERSION` and `REVIEWED_ON`; pending recommendations are re-evaluated on the next run.
3. Regenerate the table below to match and run `php artisan test tests/Feature/AgencySeo/RulebookTest.php`.

## Rules

### GBP-CONNECT

* Category: gbp · Priority: critical · Risk: low · Confidence: high
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Without a connected, verified Google Business Profile the business cannot compete in the map results, and MotionGrove cannot check or publish anything on it.
* Evidence: Whitespark 2026 ranks Google Business Profile signals as a leading group for map results.
* Expected benefit: Profile checks, posts, review replies and performance numbers become available.
* Required permission: The business owner signs in with Google
* Corrective action: Connect the profile and finish Google verification.
* Source: https://whitespark.ca/local-search-ranking-factors/

### GBP-CATEGORY

* Category: gbp · Priority: high · Risk: medium · Confidence: high
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: The primary category is the top-scored map factor. An inaccurate one hurts, and so does changing an accurate one to chase a keyword.
* Evidence: Whitespark 2026: Primary GBP Category is Local Pack factor #1; Incorrect Primary Category is a top negative factor.
* Expected benefit: The profile is eligible for the searches that match what the business really does.
* Required permission: Manual change on Google (no category write is supported)
* Corrective action: Confirm the category matches the main business; add other real services as secondary categories.
* Source: https://whitespark.ca/local-search-ranking-factors/

### GBP-SERVICES

* Category: gbp · Priority: normal · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Services listed on the profile help Google match it to the jobs the business really does.
* Evidence: Whitespark 2026 ranks predefined services 22nd of 187 for map results. The one published test behind it is a single business (Shaw, 2023).
* Expected benefit: Better matching for service searches.
* Required permission: Manual change on Google
* Corrective action: Add only services the business actually offers, using Google's predefined services where they exist.
* Source: https://whitespark.ca/local-search-ranking-factors/

### GBP-HOURS

* Category: gbp · Priority: normal · Risk: low · Confidence: high
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Being open at the time of the search is a strong factor, but only hours the business really keeps may be listed.
* Evidence: Whitespark 2026: Business is Open at Time of Search is Local Pack factor #5.
* Expected benefit: Accurate visibility during real opening hours.
* Required permission: Manual change on Google
* Corrective action: Set the true business and special hours.
* Source: https://whitespark.ca/local-search-ranking-factors/

### GBP-WEBSITE

* Category: gbp · Priority: high · Risk: low · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: The profile should link to the business's own current website.
* Evidence: Google's guidelines require accurate business information, including the website.
* Expected benefit: Visitors from the profile reach the right site.
* Required permission: Manual change on Google
* Corrective action: Point the profile's website link at the current site.
* Source: https://support.google.com/business/answer/3038177

### GBP-POST

* Category: gbp · Priority: low · Risk: low · Confidence: low
* Authority: Experimental · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Posts and photos keep the profile current for people comparing providers. Posting frequency is not a guaranteed ranking factor.
* Evidence: Whitespark 2026 experts rank post signals near the bottom for map results (about 148th to 168th of 187 factors). No test shows that post frequency lifts rankings; there is no posting quota.
* Expected benefit: A fresher profile and a clear call to book.
* Required permission: Prior express consent for each publish (Business Profile API policy)
* Corrective action: Approve the drafted post or photo.
* Source: https://support.google.com/business/answer/3038177

### REV-LINK

* Category: review · Priority: high · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: A review link makes it easy for every customer to leave a review.
* Evidence: Review quantity, rating and recency are leading Whitespark factors.
* Expected benefit: Review requests can be sent.
* Required permission: Google connection or a saved link
* Corrective action: Save the review link.
* Source: https://whitespark.ca/local-search-ranking-factors/

### REV-AUTO

* Category: review · Priority: high · Risk: medium · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: A steady flow of reviews from all customers, asked the same way, with no incentive and no filtering.
* Evidence: Whitespark 2026: review quantity, recency and a sustained influx are top factors. Google bans incentives and selective solicitation.
* Expected benefit: A sustained, honest stream of new reviews.
* Required permission: Customer messaging approval; consent and unsubscribe rules apply
* Corrective action: Enable the automatic request after every completed event.
* Source: https://support.google.com/contributionpolicy/answer/7400114

### REV-REPLY

* Category: review · Priority: normal · Risk: low · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Replying shows future customers the business listens. Replies may only be published with the owner's prior consent.
* Evidence: Business Profile API policy requires prior specific and express consent for review replies.
* Expected benefit: A higher response rate.
* Required permission: Approval of each reply
* Corrective action: Approve or edit the drafted reply.
* Source: https://developers.google.com/my-business/content/policies

### RANK-TRACK

* Category: paid · Priority: normal · Risk: low · Confidence: high
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Without tracked searches there is no way to see whether the work is helping.
* Evidence: Rank measurement is the basis of every local SEO programme.
* Expected benefit: Weekly positions for the searches that bring bookings.
* Required permission: Spending approval by the agency owner
* Corrective action: Approve the keyword tracking package.
* Source: https://whitespark.ca/local-search-ranking-factors/

### RANK-DROP

* Category: content · Priority: high · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: A position that fell is cheaper to win back early.
* Evidence: Measured by MotionGrove's own rank checks.
* Expected benefit: Recover lost visibility.
* Required permission: None for the check
* Corrective action: Review the matching page and profile for what changed.
* Source: https://whitespark.ca/local-search-ranking-factors/

### RANK-NEAR

* Category: content · Priority: normal · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: A search just outside the top three is the nearest win.
* Evidence: Whitespark 2026: city relevance of content and internal linking are leading organic factors.
* Expected benefit: A better chance of reaching the top three; not guaranteed.
* Required permission: None for the check
* Corrective action: Strengthen the page for that service and area with real examples and internal links.
* Source: https://whitespark.ca/local-search-ranking-factors/

### WEB-EXISTS

* Category: web · Priority: high · Risk: low · Confidence: high
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: A local business needs a site of its own to rank in organic results and to support the profile.
* Evidence: Organic factors in Whitespark 2026 are all website-based.
* Expected benefit: Eligibility for organic results.
* Required permission: Publishing approval
* Corrective action: Publish a website or record the existing address.
* Source: https://whitespark.ca/local-search-ranking-factors/

### WEB-TITLE

* Category: web · Priority: high · Risk: low · Confidence: high
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: The title is the headline people see on Google. It should name the service and the place.
* Evidence: Whitespark 2026: keywords in the landing-page title tag are a top map and organic factor.
* Expected benefit: Clearer results and better relevance.
* Required permission: Publishing approval
* Corrective action: Apply the proposed title.
* Source: https://whitespark.ca/local-search-ranking-factors/

### WEB-META

* Category: web · Priority: normal · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Without a description Google picks page text for the result snippet.
* Evidence: Google Search Essentials recommends descriptive meta descriptions. It affects clicks, not ranking.
* Expected benefit: Clearer search snippets.
* Required permission: Publishing approval
* Corrective action: Apply the proposed description.
* Source: https://developers.google.com/search/docs/essentials

### WEB-H1

* Category: web · Priority: normal · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: One clear heading tells visitors and Google what the page is about.
* Evidence: Whitespark 2026: keywords in headings are a leading organic factor.
* Expected benefit: Clearer page topic.
* Required permission: Publishing approval
* Corrective action: Give the page one descriptive H1.
* Source: https://whitespark.ca/local-search-ranking-factors/

### WEB-ALT

* Category: web · Priority: low · Risk: low · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Alt text describes images to screen readers and search engines.
* Evidence: Google image guidance asks for descriptive alt text without keyword stuffing.
* Expected benefit: Accessibility and image understanding.
* Required permission: Publishing approval
* Corrective action: Describe each image.
* Source: https://developers.google.com/search/docs/essentials

### WEB-SCHEMA

* Category: web · Priority: normal · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: LocalBusiness structured data states the business details in a form search engines can read.
* Evidence: Google supports LocalBusiness structured data; it must match the visible content.
* Expected benefit: Accurate business details in search.
* Required permission: Publishing approval
* Corrective action: Add matching LocalBusiness markup.
* Source: https://developers.google.com/search/docs/essentials

### WEB-TECH

* Category: web · Priority: high · Risk: low · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Pages that fail, are blocked from indexing or link to nothing cannot perform.
* Evidence: Google Search technical requirements.
* Expected benefit: Pages can be found and used.
* Required permission: Publishing approval
* Corrective action: Fix the listed technical problems.
* Source: https://developers.google.com/search/docs/essentials

### WEB-PAGE

* Category: content · Priority: normal · Risk: medium · Confidence: high
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Each real service deserves its own useful page. Thin or copied city pages are spam.
* Evidence: Whitespark 2026: Dedicated Page for Each Service is the #1 local organic factor. Google treats doorway and scaled content as spam.
* Expected benefit: The service can rank on its own.
* Required permission: Publishing approval
* Corrective action: Write one page for the service with real details and examples.
* Source: https://whitespark.ca/local-search-ranking-factors/

### CONT-ARTICLE

* Category: content · Priority: low · Risk: medium · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Helpful articles answer real buying questions. Mass-produced pages are spam.
* Evidence: Google scaled content abuse policy.
* Expected benefit: More useful entry points from search.
* Required permission: Publishing approval
* Corrective action: Read, edit and publish the draft.
* Source: https://developers.google.com/search/docs/essentials/spam-policies

### CIT-NAP

* Category: citation · Priority: normal · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Wrong names, addresses or phone numbers on directories confuse customers and search engines.
* Evidence: Whitespark 2026: NAP consistency and citations remain factors, and matter more for AI search.
* Expected benefit: Consistent business details.
* Required permission: External directory submission approval
* Corrective action: Correct the listing on the directory.
* Source: https://whitespark.ca/local-search-ranking-factors/

### GBP-DESCRIPTION

* Category: gbp · Priority: normal · Risk: low · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: The description tells people what the business does. It is not a ranking factor to stuff with keywords.
* Evidence: Google allows up to 750 characters, no links or promotions.
* Expected benefit: Clearer profile for people comparing providers.
* Required permission: Approval of the text
* Corrective action: Approve or edit the description.
* Source: https://support.google.com/business/answer/3038177

### GBP-PHONE

* Category: gbp · Priority: high · Risk: medium · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Customers must reach the real business; conflicting numbers lose enquiries.
* Evidence: Google requires accurate business information.
* Expected benefit: Calls reach the business.
* Required permission: Approval of the change
* Corrective action: Send the recorded phone number.
* Source: https://support.google.com/business/answer/3038177

### GBP-SPECIAL-HOURS

* Category: gbp · Priority: normal · Risk: low · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Wrong holiday hours send customers to a closed business.
* Evidence: Google recommends setting special hours for holidays.
* Expected benefit: Accurate holiday hours.
* Required permission: Manual: only the business knows
* Corrective action: Set or confirm special hours.
* Source: https://support.google.com/business/answer/3038177

### GBP-REQUEST

* Category: gbp · Priority: normal · Risk: medium · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Someone with authority over this client asked for this profile change.
* Evidence: Google requires the business's specific consent for changes to its profile.
* Expected benefit: The profile says what the business asked it to say.
* Required permission: Approval of the change
* Corrective action: Check the before and after, then approve.
* Source: https://developers.google.com/my-business/content/policies

### GBP-APPOINTMENT

* Category: gbp · Priority: normal · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: A booking link gives searchers a direct way to act.
* Evidence: Recommended profile completeness; no ranking claim.
* Expected benefit: Easier booking from the profile.
* Required permission: Approval of the link
* Corrective action: Add the booking link.
* Source: https://whitespark.ca/local-search-ranking-factors/

### GBP-AREAS

* Category: gbp · Priority: normal · Risk: low · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Service-area businesses should state the areas they really serve.
* Evidence: Google allows up to 20 service areas; they do not extend ranking radius.
* Expected benefit: Customers see that the business comes to them.
* Required permission: Manual on Google
* Corrective action: Add the real service areas.
* Source: https://support.google.com/business/answer/3038177

### GBP-PHOTOS

* Category: gbp · Priority: low · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Recent real photos help people choose.
* Evidence: Google recommends adding photos of real work; frequency is not a proven ranking factor.
* Expected benefit: A more convincing profile.
* Required permission: Real photos from the business
* Corrective action: Upload recent event photos.
* Source: https://support.google.com/business/answer/3038177

### GBP-DUPLICATE

* Category: gbp · Priority: high · Risk: medium · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Duplicate listings split reviews and can get a profile suspended.
* Evidence: Google allows one profile per business.
* Expected benefit: One clean listing.
* Required permission: Manual report to Google
* Corrective action: Check and report the duplicate.
* Source: https://support.google.com/business/answer/3038177

### DATA-CONSISTENCY

* Category: gbp · Priority: high · Risk: high · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: The name must match the real-world business name.
* Evidence: Google forbids keywords or extra text in the business name.
* Expected benefit: No suspension risk from a wrong name.
* Required permission: Manual decision
* Corrective action: Make both records show the true name.
* Source: https://support.google.com/business/answer/3038177

### CONT-GBPCAL

* Category: content · Priority: low · Risk: low · Confidence: low
* Authority: Experimental · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Regular truthful posts keep the profile current.
* Evidence: No published evidence that posting frequency alone lifts rankings.
* Expected benefit: An active profile with a clear call to book.
* Required permission: Approval of each post
* Corrective action: Edit and approve the post.
* Source: https://developers.google.com/my-business/content/policies

### CONT-SERVICE

* Category: content · Priority: high · Risk: medium · Confidence: high
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: A real service without its own page is hard to find.
* Evidence: Whitespark 2026: a dedicated page for each service is the top local organic factor.
* Expected benefit: The service can rank on its own.
* Required permission: Publishing approval
* Corrective action: Add real details and examples, then approve.
* Source: https://whitespark.ca/local-search-ranking-factors/

### CONT-LOCATION

* Category: content · Priority: low · Risk: high · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: A town page is only worth publishing with real work from that town.
* Evidence: Google treats city-swapped pages as doorway spam.
* Expected benefit: Relevance for a town the business really serves.
* Required permission: Publishing approval
* Corrective action: Check the page is genuinely about that town, then approve.
* Source: https://developers.google.com/search/docs/essentials/spam-policies

### CONT-IMPROVE

* Category: content · Priority: normal · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Pages that answer booking questions serve visitors better.
* Evidence: Whitespark 2026: relevance and depth of service content matter.
* Expected benefit: Better enquiries.
* Required permission: Publishing approval
* Corrective action: Check the facts and approve.
* Source: https://whitespark.ca/local-search-ranking-factors/

### CONT-FAQ

* Category: content · Priority: low · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Short honest answers help visitors decide.
* Evidence: Google Search Essentials: helpful, people-first content.
* Expected benefit: Fewer repeated questions.
* Required permission: Publishing approval
* Corrective action: Add the answers only you know, then approve.
* Source: https://developers.google.com/search/docs/essentials

### CONT-LINKS

* Category: content · Priority: normal · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: Pages nobody links to are found less.
* Evidence: Whitespark 2026: internal linking is a leading local organic factor.
* Expected benefit: Visitors and search engines reach the page.
* Required permission: Publishing approval
* Corrective action: Approve the link.
* Source: https://whitespark.ca/local-search-ranking-factors/

### GEO-WEAK

* Category: content · Priority: normal · Risk: low · Confidence: medium
* Authority: Expert research · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: A scan shows where around town the business is not visible.
* Evidence: Measured map grid positions; proximity limits what is achievable.
* Expected benefit: Effort goes where visibility is weakest.
* Required permission: None
* Corrective action: Publish real work and earn reviews from that side.
* Source: https://whitespark.ca/local-search-ranking-factors/

### DATA-MISSING

* Category: web · Priority: high · Risk: low · Confidence: high
* Authority: Google policy · Applies to: All local service businesses · Last reviewed: 2026-12-25
* Reason: SEO work must use verified facts. Missing facts are asked for once, never invented.
* Evidence: Google requires accurate representation of the business.
* Expected benefit: Everything else can be prepared correctly.
* Required permission: Agency or client input
* Corrective action: Add the missing information.
* Source: https://support.google.com/business/answer/3038177
