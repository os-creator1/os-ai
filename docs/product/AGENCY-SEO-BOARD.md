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
| 80 | "<keyword>" fell from #x to #y on the map | a tracked local keyword's newest position is 3+ places worse than the one before, or left the map results |
| 70 | Approve N Google posts and replies | drafts waiting in the publishing queue |
| 60 | Add venue and photos for N finished events | pending "After every event" follow-ups |
| 55 | Save their Google review link | no location review link saved |
| 50 | Turn on automatic review requests | link saved, automation off |
| 45 | Publish their website | no published website |
| 40 | Fix N critical website issues | critical findings in the newest completed audit |
| 35 | Correct N directory listings | citations marked "needs correction" |
| 30 | Start tracking "photo booth" keywords | no tracked keyword |
| 20 | No review requests in 30 days | everything is set up, yet nothing was sent |

The weights put whatever moves map ranking most first. In order: being on Google at all, a lost position, fresh profile
activity, new reviews, then website and citations. Change them here and nowhere else.

## Boundaries

* **Authority**: identical to Clients. The actor must hold Agency authority over an eligible Agency Workspace; every failure is a
  404. The client set is exactly the Agency's **active** client relationships, resolved server-side. An approved item uid that
  belongs to any other Business is ignored.
* **Read-only, except approval.** The board writes nothing apart from approving drafts through `GbpPublisher::approve()`.
* **Bounded and batched.** Every fact is read with one query across all clients (pinned by a query-count test), for at most 300
  client Businesses.
* **Rank data** comes from the existing rank tracking (`seo_rank_observations`, local checks, the last 45 days). The board never
  calls a rank provider.
