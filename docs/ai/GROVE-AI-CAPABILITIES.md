# Grove AI capability report

What a customer can actually do in natural language after this PR. **This is not complete control of
MotionGrove.** The gaps are listed as plainly as the features.

## Status words

| Status | Meaning |
|---|---|
| **Executable** | Previewed, confirmed by the customer, then run by an existing domain service |
| **Read-only** | Looks up and reports |
| **Draft-only** | Creates something the customer finishes and sends/publishes on its own screen |
| **External authorization** | The customer connects an account on the existing secure screen first |
| **Unsupported** | Not available from the assistant |
| **Awaiting session** | An extension point exists; another session supplies it |

Every item still depends on the actor's role, plan and Location access. While an agency is viewing as a client,
nothing can be changed.

## How it has been verified

Automated tests use a fake model and local MySQL 8. **No real model, provider, message, payment or Google call
was made.** How well a real model chooses tools and fills arguments is therefore unverified, as is every screen
(this PR adds no user interface).

"Tested" below means an automated test previews, confirms and executes it against the real domain service.
Where it says "no", the capability is registered and listed by discovery but that path has no dedicated test.

## Matrix

| Module | Capability (tool id) | Status | Tested |
|---|---|---|---|
| Contacts | Search (`find_contact`), overview, duplicates | Read-only | search (existing) |
| Contacts | Add (`create_contact`), update (`update_contact`, undo) | Executable | yes |
| Contacts | Import CSV/Excel (`import_contacts`) | Executable | yes (Excel: reading only) |
| Contacts | Create group (`create_contact_group`) | Executable | yes |
| Contacts | Add/remove tag, custom field create/set, unsubscribe | Executable | yes |
| Contacts | Merge or delete contacts, resubscribe | Unsupported | |
| Segments | By tag or group, as an audience for tag/unsubscribe actions | Executable | named contacts only |
| Segments | Saved smart segments | Unsupported | |
| Conversations | Search, read a thread, unanswered leads, snippets | Read-only | unanswered (existing) |
| Conversations | Prepare a reply or follow-up (`draft_reply`) | Draft-only | yes (existing) |
| Conversations | Send SMS or email directly | Unsupported | |
| Opportunities | Pipeline value, stalled (`pipeline_overview`) | Read-only | runs |
| Opportunities | Create, move stage, update, create pipeline | Executable | yes |
| Opportunities | Bulk actions on selected opportunities, delete, mark won/lost in bulk | Unsupported | |
| Calendar | Upcoming, availability | Read-only | schedule (existing) |
| Calendar | Create booking type and appointment | Executable | yes (existing) |
| Calendar | Reschedule and cancel (high risk) | Executable | yes |
| Calendar | External calendar sync setup | Unsupported | |
| Automations | Status, explain, find problems (`explain_automation`) | Read-only | status (existing) |
| Automations | Build from a description (`build_automation`) | Draft-only (never published) | yes |
| Automations | Turn on, pause, edit an existing one | Unsupported (use the builder) | |
| Marketing | Audience and recipient counts (`email_audiences`) | Read-only | runs |
| Marketing | Newsletter draft (`draft_newsletter`) | Draft-only | yes |
| Marketing | Send or schedule a campaign, sequences, email templates, cost estimates | Unsupported | |
| Business | Profile details (owner only, undo), opening hours | Executable | yes |
| Business | Gmail, Google, Stripe connection | External authorization (link to the screen) | no |
| Business | Team, roles, notification and other settings | Unsupported | |
| Money | Create package or product | Executable | yes |
| Money | Invoice / proposal / contract draft, from a template for proposals | Draft-only | invoice yes, template no |
| Money | Overdue payments | Read-only | runs |
| Money | Send, sign, charge, refund, plan or billing changes | Unsupported | |
| Website | Pages and SEO fields | Read-only | runs |
| Website | Edit page title, SEO, exact wording; add a page | Draft-only | yes, wording replacement no |
| Website | Publish, design/layout changes, domains | Unsupported | |
| Website | External (non-MotionGrove) site changes | Unsupported | |
| Google Business Profile | Listing status (`website_and_listings`) | Read-only | existing |
| Google Business Profile | Posts, review replies, profile updates | Awaiting Session 3 (`gbp` provider) | |
| Analytics | Snapshot, growth, SEO, ads status | Read-only | existing |
| Analytics | Arbitrary questions over analytics data | Awaiting Session 5 | |
| Ads | Change campaigns or budgets | Unsupported | |
| Forms, lead capture, voice/calls | — | Unsupported | |
| Agency | Client list with plan and status (`agency_clients`) | Read-only | runs |
| Agency | Cross-client changes and bulk operations | Unsupported | |
| Platform owner | Registry, confirmation and audit (no actions shipped) | Awaiting Session 2 | framework yes |
| Memory | Remember, list, correct, delete | Executable / API | yes |

"runs" = the read is executed by `test_every_offered_read_runs_without_a_model` but its numbers are not asserted.

## Engine

| Area | Behaviour |
|---|---|
| Routing | Exact phrases answer with no model; the Grove API prepares actions with no model; everything else goes to the model through `AiGateway` |
| Plans | 2–5 steps, each previewed and confirmed separately; progress stored; resumable |
| Streaming | Not supported |
| Spending | Existing `AiGateway` budgets, plus an optional per-Business monthly ceiling |
| Retrieval | No CRM export to the model: tools return counts, handles and clipped, redacted text |
| Undo | `update_contact`, `move_opportunity`, `update_opportunity`, `update_business_details` |

## Known limitations

- Multi-step plans advance only from a chat conversation; `POST /actions` prepares one action at a time.
- There is no mobile (Sanctum) route for the Grove API.
- "Remember" through chat and the other assistant-only paths need the included AI; the API does not.
- A single website wording change requires the exact existing text.
- Imports are synchronous and capped at 1,000 rows.

## API example

```http
POST /{workspaceUid}/businesses/{businessUid}/grove/actions
{"tool":"create_contact_group","args":{"name":"Spring brides"},"client_request_id":"<uuid>"}

→ 201 {"proposal":{"uid":"…","status":"pending","risk":"low","preview":{…},"confirmation_token":"…"}}

POST …/grove/actions/{uid}/confirm
{"confirmation_token":"…"}

→ 200 {"state":"completed","message":"…","url":"…","proposal":{…}}
```

## Extension example

```php
// app/Library/Assistant/... or your module's own namespace
final class PausePostTool extends BaseAction
{
    protected const KEY = 'gbp_pause_post';
    protected const TITLE = 'Pause a scheduled Google post';
    protected const MODULE = 'gbp';
    protected const RISK = Risk::High;
    protected const PERMISSIONS = ['manage_google_business_profile'];
    protected const FEATURES = ['google_business_profile_module'];

    public function description(): string { return 'Pause one scheduled post. args: post.'; }
    public function rules(): array { return ['post' => ['required', 'string', 'max:120']]; }

    public function prepare(AssistantContext $context, array $args): ActionPreview { /* resolve inside this Business */ }
    protected function state(AssistantContext $context, array $resolved): array { /* live facts the preview used */ }
    public function execute(AssistantContext $context, array $resolved): ActionOutcome { /* your domain service */ }
}

final class GbpTools implements AssistantToolProvider
{
    public function module(): string { return 'gbp'; }
    public function reads(): array { return []; }
    public function actions(): array { return [PausePostTool::class]; }
    public function keywords(): array { return ['google', 'post', 'review']; }
}

// in your own service provider
$this->app->tag([GbpTools::class], AssistantToolProvider::TAG);
```
