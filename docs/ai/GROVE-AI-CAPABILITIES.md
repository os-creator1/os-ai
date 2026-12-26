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
| Contacts | Find by conditions (`find_contacts`: added, inquired, status, email, opportunity, appointment, tag, location, custom field) | Read-only | email, added, inquired |
| Contacts | Add, update (undo) | Executable | yes |
| Contacts | Import CSV/Excel; the preview names any welcome text or automation it would set off | Executable | yes (Excel: reading only) |
| Contacts | Create group; tags; custom field values; unsubscribe | Executable | yes |
| Contacts | Rename or archive a tag or custom field, rename a group (`organise_contacts`) | Executable | tag only |
| Contacts | Move between groups, delete one or up to 100 | Executable | yes |
| Contacts | Merge two duplicates, field by field (`merge_contacts`); an opt-out is kept; cannot be undone | Executable | yes |
| Contacts | Export to a CSV only the requester can download, for 24 hours (`export_contacts`) | Executable | yes |
| Contacts | Copy between groups, resubscribe | Unsupported (resubscribing needs the contact's consent) | |
| Segments | Tag or group as an audience | Executable | yes |
| Segments | Saved dynamic segments (`save_segment`), usable by the assistant's contact actions only, not by newsletters or campaigns | Executable | yes |
| Conversations | Search, read, unanswered leads, snippets | Read-only | unanswered |
| Conversations | Draft a reply; send an approved text (`send_reply`) | Draft / Executable | yes |
| Conversations | Close, reopen, mark unread, assign (`set_conversation_state`) | Executable | close, reopen, assign |
| Conversations | List, find unanswered and read email threads (`email_conversations`) | Read-only | yes |
| Conversations | Send or reply by email (`send_email`), after showing the exact text | Executable | refusal path only: no successful send has been run |
| Conversations | One bulk follow-up to many people | Draft-only, through a newsletter or an automation | |
| Opportunities | Pipeline value, stalled | Read-only | runs |
| Opportunities | Create pipeline and opportunity, update, move one or many, won/lost/reopen | Executable | yes |
| Opportunities | Delete | Unsupported | |
| Calendar | Upcoming, availability | Read-only | yes |
| Calendar | Create booking type and appointment; reschedule; cancel | Executable | yes |
| Calendar | External calendar sync | External authorization | no |
| Automations | Status, explain, find problems | Read-only | status |
| Automations | Build from a description | Draft-only | yes |
| Automations | Turn on, pause (`set_automation_state`) | Executable | yes |
| Automations | Change waits and messages, add or remove steps, add a condition (`edit_automation`), with full before and after | Draft-only until published | yes |
| Automations | Duplicate (`duplicate_automation`) | Draft-only | yes |
| Automations | Run history and why it did not run for someone (`automation_history`) | Read-only | never-published case |
| Marketing | Audiences and counts | Read-only | runs |
| Marketing | Newsletter draft; send it (`send_newsletter`) | Draft / Executable | send: preview and dispatch with doubles |
| Marketing | Scheduling, sequences, email templates, send-cost estimates | Unsupported | |
| Business | Profile details (owner only, undo), opening hours | Executable | yes |
| Business | Connect Gmail, Google, Stripe | External authorization (card linking to the sign-in screen) | no |
| Business | Notifications and other settings | Unsupported | |
| Money | Packages and products | Executable | yes |
| Money | Invoice / proposal / contract draft; send; void | Draft / Executable | invoice yes, proposal template no |
| Money | Overdue payments | Read-only | runs |
| Money | Sign, charge, refund, plan or billing changes | Unsupported by design | |
| Website | Pages and SEO fields | Read-only | runs |
| Website | Edit title, SEO, exact wording; add a page | Draft-only | yes |
| Website | Publish (`publish_website`) | Executable | yes |
| Website | Reorder or delete pages, brand colours (`manage_website`) | Draft-only until published | yes |
| Website | Move or remove a section | Draft-only until published | no |
| Website | Problems, missing content and domain status with DNS records (`website_health`) | Read-only | runs |
| Website | Add a custom domain | Executable; DNS is changed by the customer | no |
| Website | Images and logo, new sections, layout or template, menu labels, external sites | Unsupported | |
| Google Business Profile | Listing status | Read-only | yes |
| Google Business Profile | Posts, hours, service descriptions, unanswered reviews, competitor gaps | Agency operations, needs PR #892 | with a double, and against #892 in a combined copy |
| Google Business Profile | Review replies, publishing | Owned by PR #892's own approval flow | |
| Analytics | Snapshot, growth, SEO, ads status; period comparison (`business_performance`) | Read-only | comparison |
| Analytics | Arbitrary questions over analytics data | Unsupported | |
| Ads | Spend, leads and campaigns for Google and Meta with the previous period (`ads_performance`) | Read-only | no-account case only |
| Ads | Pause or resume one campaign (`set_ad_campaign`), approved each time | Executable | refusal path only |
| Ads | Campaign drafts | Text written by the model in chat; nothing is saved in the ad account | |
| Ads | Budgets, new campaigns, keywords, targeting | Unsupported | |
| Calling | Search calls, missed calls, post-call notes; link to the contact to call back (`call_history`) | Read-only | yes |
| Calling | Place a call, recordings, transcripts, calling setup | Unsupported (use the dialer and settings screens) | |
| Forms, lead capture | — | Unsupported | |
| Agency | Client overview, website problems, unanswered reviews | Read-only | overview, problems |
| Agency | Content drafts for all eligible clients | Draft, in bulk | yes |
| Agency | Invite a client (`invite_client`), password required | Executable | no |
| Agency | Remove or bill clients, bulk messaging, bulk configuration beyond the operations above | Unsupported | |
| Team | Members, roles and pending invitations (`team`) | Read-only | yes |
| Team | Invite a member to this business (`invite_team_member`), password required | Executable | yes |
| Team | Change or remove an existing member | Unsupported (link to the team page) | |
| Plan | Which features the account includes (`plan_features`) | Read-only | yes |
| Platform owner | Staged rollout and emergency stop (`owner_set_ai_rollout`); confirm and audit | Executable through the owner registry | yes |
| Platform owner | Other owner actions | Awaiting Session 2's registrations | |
| Memory | Remember, list, correct, delete | Executable / API | yes |

## Example requests

**Answered without a model** (no AI allowance used; reading and opening screens only, common typos tolerated):
"connect my email", "conect my gogle business profile", "set up stripe", "show my contacts", "open my calendar",
"open my website", "add a contact", "missed calls", "show my recent calls", "who is waiting for a reply",
"who haven't we replied to", "show upcoming appointments", "check my website".

**Need a model** (it chooses the tool; the customer still sees the preview and confirms). These have **not** been
tried against a real model:
"add the people in the Leads group to a list and tag them wedding", "tag everyone who inquired last month",
"make me an automation that texts them after 5 minutes then emails them tomorrow if they didn't reply",
"change the wait to 10 minutes", "why didn't the welcome automation run for Mira", "merge the two John Smiths",
"make the website colour #1a56db", "pause the summer campaign", "invite sam@example.com as staff",
"export everyone tagged vip", "reply to that email: yes, Saturday works".

**Draft-only results**: newsletters, documents, website changes, automation builds and edits, agency content.

**Refused or unsupported**: charging, refunding, signing, changing plans or cards, resubscribing people, placing
calls, ad budgets and new campaigns, anything in another business.

"Show me why we got fewer bookings" can only report what changed between periods; no cause is recorded.
"Change my opening hours on Google" changes MotionGrove's hours here; writing to Google needs PR #892.
"These people" must be named, or be a group, tag, segment, filter or the attached file.

## Automatic usage costs

- A request answered by a model uses the account's AI allowance through `AiGateway`, including conversation
  summarising and agency content. The listed no-model requests and the direct API use none.
- A welcome text set on a group, and published automations, send (and are charged for) on their own when a
  contact is added. Import previews name them.
- Approved texts and newsletters are charged at the account's usual rates. Ad campaigns that are resumed spend
  their budget at the ad platform.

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
- #891 handles `follow_up` and the password field on the confirm card. It still does not pass `context`, and there is
  no screen for the agency endpoints.
- Downloads recheck the full exported audience. Regenerate any export created before the scope migration.
- An unconfirmed or failed email requires checking sent mail and a fresh approval. Replaying a confirmation cannot resend it.
- The `gbp` catalogue, owner-app interpreter, insight and onboarding links work only once their PRs merge.
- Access-granting actions need a `password` field on the confirm request; a client that does not send it gets 403 `step_up_required`.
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
