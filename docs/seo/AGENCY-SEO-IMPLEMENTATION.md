# Agency SEO platform: implementation checklist

Status words: **Existing** (was already in MotionGrove), **Built** (added here), **Verified** (covered by an automated
test or checked in a browser), **Partial**, **Needs setup** (built and tested with fakes; waits for your credentials or switch), **Remaining**.

Nothing here promises a ranking. Nothing was published to Google, sent to a customer or bought while building it.

## Where it lives

Agency → Client SEO, one sidebar entry with its screens as tabs: overview, approvals, clients, rank tracking, keywords, content, reviews, reports, activity,
automation, and one workspace per client. Code: `app/Library/AgencySeo/`, `resources/views/customer/agency/seo/`.
Rules: `docs/seo/LOCAL-SEO-RULEBOOK.md`. Visual reference: `docs/seo/prototype/client-seo-prototype.html`.

## Requirements

"Verified" means an automated test with provider fakes, or a browser check. **No Google or DataForSEO call has been made
against the real service**, so the first real connection of each one is still to be checked.

| # | Requirement | Status | Notes and limits |
|---|---|---|---|
| 1 | One approval queue runs the agency | Built, Verified | Each item says whether it runs on approval, is blocked by a connection or switch, or is manual. |
| 2 | Versioned SEO rules engine and rulebook | Built, Verified | Expert-research rules are marked apart from Google requirements. |
| 3 | Design, Light/Dark/Mocha, mobile | Built, Verified | 1440px and 390px. |
| 4 | Automatic onboarding and checklist | Built, Verified | Picked up by the hourly planner. |
| 5 | Agency overview and client table | Built, Verified | Missing data shows as not measured. |
| 6 | Automation lifecycle, pause, isolation | Built, Verified | |
| 7 | Google profile audit | Partial, Verified with fakes | Description, website, phone, hours, special hours, services, categories, booking link, service areas, photo count and age, review counts, name/address consistency, possible duplicates (name search). Category advice exists for photo booth businesses only. Photos are counted, not judged. |
| 8 | Google profile changes | Needs setup | Sends description, website, phone, confirmed hours, services, an added category and the booking link, reads each back, can undo. Posts, photos and replies use the existing publisher. Primary category, name, address, service areas, special hours and duplicates stay manual. |
| 9 | Keyword research | Needs setup | DataForSEO volume, difficulty, ad competition and ranking competitors, monthly, under an owner-authorized maximum. Keywords come from services and areas (up to 100). |
| 10 | Search Console and GA4 | Needs setup | Read-only connect, property choice, daily sync, client screen and report. |
| 11 | Map rank tracking | Needs setup | 3x3/5x5/7x7, radius, weekly or monthly schedule with a stated maximum, history table, competitors, weak-side recommendations. Organic and map positions per search come from the existing tracking package. |
| 12 | Competitors | Partial, Verified with fakes | From ranking data and grid scans plus manual entries. No category, review-count or authority comparison. |
| 13 | Content and 30-day calendar | Built, Verified | Weekly Google post, two articles a month, missing service pages, FAQ and booking sections, internal links from the home page, and location pages only where two or more described photos name the town. Free template drafts; optional AI rewrite. Templates are deliberately plain and worth editing. |
| 14 | Review replies | Partial | Drafts name the service the reviewer mentioned when it matches a recorded one; otherwise a standard reply by rating. No AI replies. Totals and average rating are not shown. |
| 15 | Website publishing | Partial, Verified | See the table below. Titles, descriptions, new pages and added sections: preview, approve, publish, verify, roll back. Site source files are never written. |
| 16 | Monthly reports | Built, Verified | Server PDF, private link, automatic monthly preparation, scheduled email after authorization, history, month-on-month Google figures, work done, next month. PDF text outside Windows-1252 is transliterated. |
| 17 | Citations and NAP | Existing + Built | Manual correction tasks. No submissions. |
| 18 | Approval queue features | Built, Verified | Approve, edit, reject, snooze, bulk, filters, search, history, costs. |
| 19 | Automation settings and budgets | Built, Verified | Public changes, messaging and spending are never automatic. |
| 20 | Health score | Built, Verified | |
| 21 | Security and tenant isolation | Built, Verified | |
| 22 | Activity timeline | Built | Only real events. |

### Websites

| Site | How an approved change goes live |
|---|---|
| MotionGrove builder sites | Published through the website builder, only when the draft has no other edits. |
| `maephotobooth`, `bigbangfotos`, `zandz360`, `vilnius0` | Applied while this app serves the domain. No build, commit or deploy. |
| `djkue`, `weddingsbydaniel`, `luminaauraevents` | **Not yet**: they have no `hosts` entry, so this app does not serve them. Once a domain points here and is listed in `sites/site-leads.json`, publishing works the same way. Until then titles and descriptions are a downloadable patch and new pages wait. |
| External websites | Audit only. |

A site belongs to the client whose business phone matches it (or `business_uid` when pinned). A change that would alter
a form, script or lead attribute is refused, and if applying an override ever fails the original page is served.

## Running it

1. Deploy, then `php artisan migrate --force` (`2027_03_20_100000`, `2027_03_22_100000`, `2027_03_23_100000`).
2. `php artisan config:cache`, `php artisan view:clear`, `php artisan queue:restart`.
3. `php artisan schedule:run` every minute, and a worker for the `automation` queue (the existing schedule starts one).

Schedule: planner hourly, sweep every 5 minutes, scans daily 04:40, reports monthly, report email daily 09:15.
Manual: `php artisan agency-seo:run plan|sweep|reports|scans|deliver`.

## Settings

Everything paid or public is off until set.

| Variable | Effect |
|---|---|
| `DATAFORSEO_LOGIN`, `DATAFORSEO_PASSWORD` | Keyword research, rank tracking, grid scans. |
| `SEO_RANK_COST_PER_PAGE_MICROS` | Set to `660`. The older default (600) underestimates the current list price of the first result page. |
| `AGENCY_SEO_RESEARCH_ENABLED` | Paid keyword research. |
| `AGENCY_SEO_GEO_GRID_ENABLED`, `AGENCY_SEO_GEO_COST_PER_POINT_MICROS` | Grid scans; default price 2000 (0.002 USD). |
| `AGENCY_SEO_GBP_WRITES_ENABLED` | Sending approved profile edits to Google. |
| `AGENCY_SEO_GOOGLE_REDIRECT` | `https://getmotiongrove.com/agency/seo/google/callback`. Required for Search Console and GA4. |
| `AGENCY_SEO_GOOGLE_CLIENT_ID`, `..._SECRET` | Optional; fall back to the Business Profile OAuth client. |
| `AGENCY_SEO_AI_CONTENT_ENABLED` | AI rewriting through the existing AI gateway (which also needs AI active). |
| `AGENCY_SEO_REPORT_EMAIL_ENABLED` | Monthly report email; uses the existing mail setup. |

Google posts and replies keep their existing publishing switch.

## What you authorize

1. **Google Cloud project** (the one already approved for Business Profile): enable Search Console API, Google Analytics
   Data API, Google Analytics Admin API, My Business Business Information API and My Business Place Actions API.
2. **OAuth client**: add the redirect URI above and the scopes `webmasters.readonly` and `analytics.readonly`. Google
   may require app verification for them.
3. **Per client**: connect the Business Profile, Search Console and Analytics with an account that has access.
4. **DataForSEO**: an account with credit.
5. **Per client, as agency owner**: monthly maximums for research, grid scans and AI, and report recipients
   (Client SEO → client → Connections & spending).

## Monthly cost

DataForSEO list prices read from the official pricing pages on 2026-12-22: search volume Live $0.09 per request; Labs
Live $0.012 per request + $0.00012 per item; Maps Live $0.002 per point; organic Standard $0.0012 first page +
$0.0006 per further page; local finder Standard $0.0006. AI figures are this app's own upper estimates, not a price
list. Google APIs and report email add no per-call fee here. Hosting is not included.

Per client per month:

| | Standard | Intensive |
|---|---|---|
| Keyword research | $0.13 | $0.13 |
| Rank tracking, weekly | 5 searches, $0.18 | 20 searches, $0.72 |
| Grid scans | 2 searches, 5x5 monthly, $0.10 | 5 searches, 7x7 weekly, $2.13 |
| AI writing | at most $0.18 | at most $0.18 |
| **Total** | **$0.59** | **$3.16** |

| Clients | 5 | 10 | 25 | 50 | 100 |
|---|---|---|---|---|---|
| Standard | $2.94 | $5.87 | $14.68 | $29.35 | $58.70 |
| Intensive | $15.80 | $31.59 | $78.98 | $157.95 | $315.90 |

Your existing plan limits on tracked searches, and every cap, still apply.

## Onboarding and pausing

- Existing clients are audited by the next planner runs (40 per hour), or at once with **Run audit**.
- A new client needs only to be linked. Missing details appear as items in Approvals.
- **Automation → Pause everything** stops publishing, sending and buying. Each client also has its own Pause.
