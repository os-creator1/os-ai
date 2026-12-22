# Agency → Client SEO (the agency SEO board)

Status: implemented. Phase 4 of the local-SEO program. Related: `LOCAL-SEO-AFTER-EVENT.md`, `GBP-PUBLISHING.md`.

## What it is for

An agency running local SEO for many photo-booth clients needs to know, every Monday, **what to do this week for whom**. It
should not have to open each client one by one. The board answers that on one page:

* **This week**: for each client, the few actions that move them toward the local top 3, most important first. The clients that
  need the most attention are at the top.
* **Google drafts waiting for approval**: every client's drafted Google posts, photos and review replies (`GBP-PUBLISHING.md`).
  Tick, then **Approve selected**. Each approval is the per-item consent Google requires, recorded with the agency user who gave it.
* **The client table**: best map position, Google profile state, review requests in the last 30 days, and website state.

Menu: Agency management → **Client SEO** (same audience as SaaS Plans and White Label).
Route: `customer.workspaces.agency.seo.index` / `.approve`.

## The "this week" rules (`AgencySeoBoard::actions()`, pure)

| Weight | Action | When |
|---|---|---|
| 100 | Connect their Google Business Profile | no active Business Profile connection |
| 90 | Finish Google verification | connected, but no bound location has Voice of Merchant |
| 85 | Check the actual primary business before changing category | a photo-booth client whose **fresh** Google mirror has a main category without "photo booth" in it |
| 80 | "<keyword>" fell from #x to #y on the map | a tracked local keyword's newest position is 3+ places worse than the one before, or left the map results |
| 70 | Approve N Google posts and replies | drafts waiting in the publishing queue |
| 65 | "<keyword>" is #n on the map: check local proof and service page relevance | a tracked map keyword's newest check is #4–#10 (best 3 per client; a keyword that just dropped is reported as a drop instead) |
| 60 | Add venue and photos for N finished events | pending "After every event" follow-ups |
| 55 | Save their Google review link | no location review link saved |
| 50 | Turn on automatic review requests | link saved, automation off |
| 45 | Publish their website | no published website |
| 40 | Fix N critical website issues | critical findings in the newest completed audit |
| 35 | Correct N directory listings | citations marked "needs correction" |
| 30 | Review service and city tracking | no tracked keyword |
| 20 | No review requests in 30 days | everything is set up, yet nothing was sent |

The weights put whatever moves map ranking most first. In order: being on Google at all, a lost position, fresh profile
activity, new reviews, then website and citations. Change them here and nowhere else.

## Boundaries

* **Authority**: identical to Clients. The actor must hold Agency authority over an eligible Agency Workspace; every failure is a
  404. The client set is exactly the Agency's **active** client relationships, resolved server-side. An approved item uid that
  belongs to any other Business is ignored.
* **Read-only, except approval.** Approvals can release Google drafts or activate a proposed agency-funded search.
* **Bounded and batched.** Every fact is read with one query across all clients (pinned by a query-count test), for at most 300
  client Businesses.
* **Rank data** comes from the existing rank tracking (`seo_rank_observations`, local checks, the last 45 days). The board never
  calls a rank provider.

## Starter keywords

Each client's keywords page already offers the niche's suggested keywords for its own cities and services, and adds and
tracks all of them in one click ("Track all suggestions"). The daily 05:15 PrepareAgencySeo job fans out over active linked businesses without the dashboard limit.
It reuses the revision audit and checks built site HTML locally (up to 150 index pages per site). Cache lifetime is 36 hours.
A built page does not establish that it is live or indexed. No provider, publishing or customer messaging runs in preparation.

Rules v1 use [Darren Shaw's 2026 survey](https://whitespark.ca/local-search-ranking-factors/) as a prioritization guide.
[Google category accuracy](https://support.google.com/business/answer/7249669) takes precedence. Confirm mixed-service businesses.
Seek honest feedback without scripts, incentives, review gating or keyword instructions. Review these rules when guidance changes.
No ranking guarantees. Existing Google draft generation, consent, review settings and weekly digest continue independently.

Only the signed-in agency owner outside View As can approve ongoing paid starter tracking. One mobile search per eligible
business with no previous targets, a unique catalog match and an agency budget. Existing keyword and slot ceilings apply.
Each approval is re-derived under lock. Reservations check the relationship, owner, cadence, provider, estimated cost
and cap. Stop tracking from the business Keywords page. Higher terms or unlinking block further reservations.
Deploy the nullable agency_approval migration before restarting workers. Keep the scheduler and shared cache running.

## Monthly client report

`GET {agency}/agency/seo/{business}/report?month=YYYY-MM` (default: last month) is a standalone, printable page.
"Print or save as PDF" gives a clean page to send to the client. It shows:

* the agency's white-label name and accent colour (the agency name when white label is off);
* what was done that month: Google posts, photos and review replies published, review requests sent, and events added to the
  website;
* each tracked map search's position at the start and end of the month (the newest check before each edge);
* the client's current top 5 "this week" actions as next month's plan, worded for the client ("your", not "their").

The authority is the same as the board's. A Business that is not a current client, or a future month, is a 404.
(`AgencySeoReport`.)

## Weekly alert

`SendAgencySeoDigest` runs on Mondays. Each eligible Agency's owner gets **one** in-app notification that sums up what needs
them:

* map drops;
* wrong main Google categories;
* clients with no review requests in 30 days;
* wrong directory details;
* Google drafts to approve;
* searches just outside the top 3.

Each line names up to three clients. When every client is on track, nothing is sent. At most one alert goes out per Agency per
ISO week, however often the job runs.

## Not built (and why)

* **"Google profile changed" alerts**: the Google mirror is kept only when retention is turned on (off by default), so there
  is usually nothing to compare against.
* **Search Console "almost ranking" queries**: Search Console query data is not stored. "Almost top 3" uses rank tracking
  instead.
