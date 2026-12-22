# Agency SEO platform: implementation checklist

Status words: **Existing** (was already in MotionGrove), **Built** (added here), **Verified** (covered by an automated
test or checked in a browser), **Partial**, **Blocked** (needs an outside integration), **Remaining**.

Nothing here promises a ranking. Nothing was published to Google, sent to a customer or bought while building it.

## Where it lives

Agency → Client SEO, one sidebar entry with its screens as tabs: overview, approvals, clients, rank tracking, keywords, content, reviews, reports, activity,
automation, and one workspace per client. Code: `app/Library/AgencySeo/`, `resources/views/customer/agency/seo/`.
Rules: `docs/seo/LOCAL-SEO-RULEBOOK.md`. Visual reference: `docs/seo/prototype/client-seo-prototype.html`.

## Requirements

| # | Requirement | Status | Notes and limits |
|---|---|---|---|
| 1 | One approval queue runs the agency | Built, Verified | |
| 2 | Versioned SEO rules engine and rulebook | Built, Verified | Expert-research rules are marked apart from Google requirements. |
| 3 | Design, Light/Dark/Mocha, mobile | Built, Verified | Checked in a browser at 1440px and 390px. Mocha is complete on SEO screens; elsewhere in the app it looks like Dark. |
| 4 | Automatic onboarding and checklist | Built, Verified | Reads MotionGrove's own records and hosted sites. Picked up by the hourly planner. |
| 5 | Agency overview and client table | Built, Verified | Metrics without data show as not measured. |
| 6 | Automation lifecycle, queue, pause, isolation | Built, Verified | Idempotent tasks, retries, locks, stale checks, per-client and agency pause. |
| 7 | Google profile audit | Partial | Connection, verification, category, website, phone and services. Hours, description, photos and duplicate listings are not audited. Profile fields are manual steps; the app never edits them. |
| 8 | Keyword research and tracking package | Partial | Built from the business's services and areas, up to 20. No search volume or difficulty: no keyword data provider. |
| 9 | Map rank tracking | Partial, Verified with a fake provider | 3x3/5x5/7x7 grids, cost shown, owner approval, one approval buys one scan. Off by default. Scans are on demand, not on a schedule. |
| 10 | Website SEO changes | Partial, Verified | Builder sites: titles and descriptions publish with rollback, only when the draft has no other edits. Hosted static sites: downloadable override patch, verified once live; `vilnius0` has no build script and is not patched. External sites: audit only. |
| 11 | Content | Partial | Missing service pages are suggested and existing article drafts can be approved. No new page or article generation. |
| 12 | Reviews | Existing + Built | Review links, consented request automation, one approval to switch it on. Reply drafts come from the existing Google publishing pipeline. Review totals and ratings are not shown. |
| 13 | Posts and 30-day calendar | Partial | Calendar and list of items that exist. It does not fill 30 days with new posts; rescheduling is done in Google publishing. |
| 14 | Competitors | Partial | Manual entries and names seen in grid scans, with "ahead at N of M points". No category, review or authority comparison. |
| 15 | Citations and NAP | Existing + Built | Wrong listings become manual correction tasks. No submissions. |
| 16 | Search Console, GA4, Google performance | Blocked | Not connected. Organic visits and enquiries come from MotionGrove website analytics only. |
| 17 | Approval queue features | Built, Verified | Approve, edit, reject, snooze, bulk, filters, search, history, costs. No fixed expiry date: a changed fact replaces the item. Only rank tracking is grouped into a package. |
| 18 | Automation settings and budgets | Built, Verified | Public changes, messaging and spending can never be automatic. |
| 19 | Daily, weekly, monthly schedule | Built | Hourly staggered planner, 5-minute sweep, monthly reports. Weekly digest is the existing one. |
| 20 | White-label monthly reports | Partial, Verified | Preview, browser print to PDF, private 90-day link, email draft. No scheduled sending. |
| 21 | Health score | Built, Verified | Pass/fail checklist; checks without data are left out. |
| 22 | Cost safety | Built, Verified | Agency and client caps, reserved and actual spend, owner-only spending. |
| 23 | Security and tenant isolation | Built, Verified | Foreign, client and unlinked access refused; unlinking stops agency work. |
| 24 | Activity timeline | Built | Only real events. |
| 25 | Testing | Built | `tests/Feature/AgencySeo/`, workflow `agency-seo-tests.yml`. |

## Running it

1. Deploy, then `php artisan migrate --force` (two migrations: `2027_03_20_100000`, `2027_03_22_100000`).
2. `php artisan optimize:clear` and `php artisan queue:restart`.
3. The scheduler (`php artisan schedule:run` every minute) and a worker for the `automation` queue must be running. The
   existing schedule already starts `queue:work --queue=automation,default,batch`.

Manual commands: `php artisan agency-seo:run plan`, `... sweep`, `... reports`.

## Settings (all optional; unset means nothing paid happens)

| Variable | Effect |
|---|---|
| `AGENCY_SEO_GEO_GRID_ENABLED` | `true` allows priced, approved map-grid scans (needs DataForSEO credentials). Default off. |
| `AGENCY_SEO_GEO_COST_PER_POINT_MICROS` | Price per grid point used for estimates and caps. Default 2000 (0.002 USD). Check it against the provider's current price before enabling. |

Paid rank tracking and Google publishing keep their existing switches and credentials. Google's Business Profile API
needs approved access, and the business owner's consent, before publishing or replying.

## Onboarding and pausing

- Existing clients are audited by the next planner runs (40 per hour), or at once with **Run audit**.
- A new client needs only to be linked. Missing details appear as items in Approvals.
- **Automation → Pause everything** stops publishing, sending and buying. Each client also has its own Pause.
