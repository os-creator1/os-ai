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

Automated tests use a fake model and local MySQL 8. A temporary copy combined with PR #891 was also driven in a
real browser with a scripted model: preview, cancel, confirm, undo, a two-step plan, a CSV import, memory, an
automation preview and a failed model call. **No real model, provider, message, payment or Google call was
made**, so how well a real model chooses tools and fills arguments is unverified. The agency and owner surfaces
have no screen yet and are tested at the HTTP and service level only.

"Tested" means an automated test previews, confirms and executes it against the real domain service.

## Matrix

Everything below except the original assistant's look-ups and drafts is **off until rolled out** (contract §11.1).

| Module | Capability (tool id) | Status | Tested |
|---|---|---|---|
| Contacts | Search, overview, duplicates | Read-only | search |
| Contacts | Add, update (undo) | Executable | yes |
| Contacts | Import CSV/Excel | Executable | yes (Excel: reading only) |
| Contacts | Create group; tags; custom fields; unsubscribe | Executable | yes |
| Contacts | Move between groups (`move_contacts`), delete one or up to 100 (`delete_contact`, `delete_contacts`) | Executable | yes |
| Contacts | Merge, copy between groups, resubscribe | Unsupported (resubscribing needs the contact's consent) | |
| Segments | Tag or group as an audience | Executable | yes |
| Segments | Saved smart segments | Unsupported | |
| Conversations | Search, read, unanswered leads, snippets | Read-only | unanswered |
| Conversations | Draft a reply; send an approved text (`send_reply`) | Draft / Executable | yes |
| Conversations | Close, reopen, mark unread, assign (`set_conversation_state`) | Executable | close, reopen, assign |
| Conversations | Send an email reply in a thread | Unsupported | |
| Opportunities | Pipeline value, stalled | Read-only | runs |
| Opportunities | Create pipeline and opportunity, update, move one or many, won/lost/reopen | Executable | yes |
| Opportunities | Delete | Unsupported | |
| Calendar | Upcoming, availability | Read-only | yes |
| Calendar | Create booking type and appointment; reschedule; cancel | Executable | yes |
| Calendar | External calendar sync | External authorization | no |
| Automations | Status, explain, find problems | Read-only | status |
| Automations | Build from a description | Draft-only | yes |
| Automations | Turn on, pause (`set_automation_state`) | Executable | yes |
| Automations | Edit the steps of an existing one | Unsupported (use the builder) | |
| Marketing | Audiences and counts | Read-only | runs |
| Marketing | Newsletter draft; send it (`send_newsletter`) | Draft / Executable | send: preview and dispatch with doubles |
| Marketing | Scheduling, sequences, email templates, send-cost estimates | Unsupported | |
| Business | Profile details (owner only, undo), opening hours | Executable | yes |
| Business | Connect Gmail, Google, Stripe | External authorization (card linking to the sign-in screen) | no |
| Business | Team, roles, notifications and other settings | Unsupported | |
| Money | Packages and products | Executable | yes |
| Money | Invoice / proposal / contract draft; send; void | Draft / Executable | invoice yes, proposal template no |
| Money | Overdue payments | Read-only | runs |
| Money | Sign, charge, refund, plan or billing changes | Unsupported by design | |
| Website | Pages and SEO fields | Read-only | runs |
| Website | Edit title, SEO, exact wording; add a page | Draft-only | yes |
| Website | Publish (`publish_website`) | Executable | yes |
| Website | Design/layout, domains, external sites | Unsupported | |
| Google Business Profile | Listing status | Read-only | yes |
| Google Business Profile | Posts, hours, service descriptions, unanswered reviews, competitor gaps | Agency operations, needs PR #892 | with a double, and against #892 in a combined copy |
| Google Business Profile | Review replies, publishing | Owned by PR #892's own approval flow | |
| Analytics | Snapshot, growth, SEO, ads status; period comparison (`business_performance`) | Read-only | comparison |
| Analytics | Arbitrary questions over analytics data | Unsupported | |
| Ads | Change campaigns or budgets | Unsupported | |
| Forms, lead capture, voice/calls | — | Unsupported | |
| Agency | Client overview, website problems, unanswered reviews | Read-only | overview, problems |
| Agency | Content drafts for all eligible clients | Draft, in bulk | yes |
| Agency | Invite, remove or bill clients; bulk messaging | Unsupported | |
| Platform owner | Staged rollout and emergency stop (`owner_set_ai_rollout`); confirm and audit | Executable through the owner registry | yes |
| Platform owner | Other owner actions | Awaiting Session 2's registrations | |
| Memory | Remember, list, correct, delete | Executable / API | yes |

## Engine

| Area | Behaviour |
|---|---|
| Routing | Exact phrases answer with no model; the Grove API prepares actions with no model; everything else goes to the model through `AiGateway` |
| Plans | 2–5 steps, each previewed and confirmed separately; progress stored; resumable |
| Streaming | Not supported |
| Spending | Existing `AiGateway` budgets, plus an optional per-Business monthly ceiling |
| Retrieval | No CRM export to the model: tools return counts, handles and clipped, redacted text |
| Agency | Per-client preview, results and authorization; cost ceiling shown when a model would be used |
| Undo | `update_contact`, `move_opportunity`, `update_opportunity`, `update_business_details` |

## Known limitations

- Multi-step plans advance only from a chat conversation; `POST /actions` prepares one action at a time.
- There is no mobile (Sanctum) route for the Grove API, and no screen for the agency endpoints.
- #891 must append `follow_up` to show a plan's next step, pass `context`, and use `progress` and the agency endpoints.
- The `gbp` catalogue, owner-app interpreter, insight and onboarding links work only once their PRs merge.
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
