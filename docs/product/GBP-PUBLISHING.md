# Google publishing queue — posts, photos and review replies

Status: implemented, **off by default** (`GBP_PUBLISHING_ENABLED=false`). Phase 3 of the local-SEO program.
Related: `docs/automation/GOOGLE-BUSINESS-PROFILE-CONTRACT.md` §36.2 ("Slice C"), `LOCAL-SEO-AFTER-EVENT.md`.

## What it does

Keeps a Business's Google profile active with almost no work:

| Item | Drafted from | How it reaches Google |
|---|---|---|
| **Photo post**, one per location per week | The newest website gallery photo that is already published and not used in a post for 90 days. The text names the event venue when the photo came from "After every event", plus up to three service areas; the button is **Book** → `businesses.website_url` (https only). | `localPosts.create`, image by its existing public URL |
| **Photo upload**, up to 3 per location per day | The same published gallery photos (JPEG/PNG, 10 KB – 5 MB) | `media.startUpload` → bytes → `media.create` (category ADDITIONAL) |
| **Review reply**, one per unanswered review | Recent reviews (`reviews.list`, newest 20). A warm starting text by rating: thanks for 4–5★, an invitation to say more for 3★, an apology and an offer to talk directly for 1–2★ | `reviews.updateReply` |

The owner, or the agency managing them, opens **SEO → Google posts** (shown only while publishing is on), edits any text, ticks
items and presses **Approve selected**. Approved items go to Google within about ten minutes.

## Google API policy, enforced by construction

* **Prior, specific, express consent.** Nothing is sent until a person approves *that item*. `approved_by_user_id` and `approved_at`
  record who approved it and when. Drafts are never sent; there is no "auto-approve".
* **Edit limit (10 per minute per profile, cannot be raised).** At most `max_items_per_location_per_run` (default 4) items per
  profile every 10 minutes, and every call also counts against the Business's hourly Google call budget
  (`GoogleBusinessProfileCallBudget`). The GBP project-wide circuit breaker stops the job too.
* **Edits propagate only with Voice of Merchant.** Items are sent only for bindings with `has_voice_of_merchant = true`; otherwise
  they stay approved with "waiting for a connected, verified Google location".
* **Tell the end client within 48 hours.** Every change Google accepts creates an in-app notification for the Business owner at
  once (`notifications`, type `google_business_profile`).
* **No double posting.** A timeout is an unknown outcome: the item is marked "not sent — check the profile" and never replayed.
  Rate limits, an unavailable Google and a revoked connection keep the approval and retry on a later run.
* **No profile edits.** The seam (`GbpPublishingClient`) has exactly four calls. There is no `locations.patch`, no category,
  hours, address, website or attribute write, no Q&A (discontinued), no delete, and `storefrontAddress` never appears. A test pins
  this.

## Decisions this records (relative to the GBP Slice A contract)

* Slice A's read client stays **structurally read-only** and unchanged. Publishing uses a **separate** seam,
  `App\Library\GbpPublishing\Contracts\GbpPublishingClient`, bound to `HttpGbpPublishingClient` (v4.9,
  `mybusiness.googleapis.com` only).
* **Post images do not create a new public exposure.** Contract §36.2 warns that a post image needs a public URL. The queue uses only
  website gallery photos that the Business has **already published** (`first_published_at` set) on its live site, by the URL the
  site already serves. Photo *uploads* use the byte path, as §36.2 recommends.
* **Google content kept to the minimum.** A review's text is kept only as a short excerpt (≤ 280 characters) so the approver can
  see what they reply to. It is cleared on publish, or after `review_text_days` (≤ 30, Google's cap). No reviewer identity, no
  `googleUrl` and no review archive are stored.
* The ledger (`business_google_operations`) gets four additive types: `gbp_reviews_read`, `gbp_post_published`,
  `gbp_photo_uploaded` and `gbp_review_reply_published`.
* The queue's routes are their own group (`customer.workspaces.businesses.gbp-queue.*`), so the contracted `gbp.*` route set is
  unchanged. Same tenancy chain and GBP entitlement: `view_google_business_profile` reads; `manage_google_business_profile`, through
  `WorkspaceManagementAuthority` as on the GBP pages, approves, edits, removes and drafts.
* While publishing is on, the GBP pages no longer say "read-only". They say what is true: Google changes only what you approve.

## Switching it on

1. In the Google Cloud project, confirm the **Google My Business API (v4.9)** is enabled and approved for this project. It is
   separate from the v1 APIs Slice A uses.
2. On a staging server with one real, verified test listing: set `GBP_PUBLISHING_ENABLED=true`. Then approve one post, one photo
   and one reply, and check each on the listing. This verifies the v4.9 request shapes, which no unit test can.
3. Then enable it in production.

## Not done here

* Event posts or offer posts (STANDARD posts only).
* AI-written replies. The starting text is a template the person edits; no paid model is called.
* An agency-wide approval screen across clients (Phase 4, the agency SEO board).
