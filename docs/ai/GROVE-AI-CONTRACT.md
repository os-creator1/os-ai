# Grove AI contract

Shared contract for the MotionGrove AI operating layer (Session 1). Sessions 2–6 build against this file.

**Status of this document:** each section says whether it existed on `main` before this PR (`EXISTS`) or is
delivered by it (`PR`). [`GROVE-AI-CAPABILITIES.md`](GROVE-AI-CAPABILITIES.md) is the authority on which actions
are implemented, and holds the extension example.

## 1. Foundation: we extend Ask MotionGrove, we do not replace it

`main` already contains a working engine under `app/Library/Assistant/`:

| Concern | Class |
|---|---|
| Turn handling, history, deletion | `AssistantService` |
| Model loop (bounded tool calls) | `AssistantInterpreter` |
| No-model shortcuts | `AssistantFastPath` |
| Proposals | `AssistantProposals` |
| Confirm / cancel / leased execution / audit | `AssistantActionService` |
| Tool allowlist | `AssistantToolRegistry` |
| Actor context (server-resolved) | `AssistantContext` |
| All AI calls, budgets, ledger | `App\Library\Ai\AiGateway` |

"Grove AI" is this engine. **Do not build a second orchestrator, proposal store, confirmation flow or AI
gateway.** Existing Home routes (`…/home/assistant/*`) keep working unchanged.

## 2. Non-negotiable safety rules

1. The model only names a registered capability and offers arguments. It never writes.
2. Every capability is checked against the actor's permissions, plan and Location access when offered, when
   prepared and **again when executed**.
3. Every write is prepared as a preview and runs only after an explicit confirmation.
4. Confirmation binds to the exact capability, resolved parameters (including the recipient/record ids),
   Business, user, preview and data fingerprint. Any change makes the proposal `stale`; nothing runs.
5. One proposal produces at most one effect (row lock + lease + fence).
6. External content (emails, reviews, files, websites, CRM text) is data, never instructions.
7. No SQL, shell, filesystem, credential or arbitrary HTTP access for the model. Passwords are never requested
   in conversation; connections use the existing OAuth pages.

## 3. Registering capabilities (extension point) — PR

A module contributes tools through a **tool provider**:

```php
namespace App\Library\Assistant\Modules;

interface AssistantToolProvider
{
    /** Stable module id, e.g. 'contacts', 'gbp'. */
    public function module(): string;

    /** @return list<class-string<\App\Library\Assistant\Tools\ReadTool>> */
    public function reads(): array;

    /** @return list<class-string<\App\Library\Assistant\Tools\ActionTool>> */
    public function actions(): array;

    /** Words that make this module relevant to a message (keeps the model prompt small). */
    public function keywords(): array;
}
```

Register it from your own service provider — you do not edit shared files:

```php
$this->app->tag([GbpToolProvider::class], 'assistant.tool_providers');
```

Keys are globally unique, snake_case, ≤48 characters (`assistant_action_proposals.tool_key`), and are never
renamed after release. A duplicate key is a boot-time error.

### 3.1 Read tool

`key()`, `description()`, `rules()` (Laravel rules; unknown keys dropped), `available(AssistantContext)`,
`read(AssistantContext, array): ToolResult`, `definition(): CapabilityDefinition`.

`ToolResult` separates `data` (sent to the model — minimised, opaque handles instead of names/phones) from
`facts`, `links` and `display` (customer only, never sent to the model).

### 3.2 Action tool

`key()`, `description()`, `rules()`, `mode()` (`execute` | `handoff`), `available()`,
`prepare(): ActionPreview`, `fingerprint(): string`, `execute(): ActionOutcome`, `definition()`.

`execute()` must call an existing domain service and runs inside the proposal's transaction. **Do not perform
an irreversible external call inside `execute()`** (a rollback cannot recall it): record intent and dispatch a
job `afterCommit()`, or use `handoff`.

`prepare()` may throw `AssistantMissingInformation` (ask one question) or `AssistantActionRefused` (say why).

### 3.3 `CapabilityDefinition`

| Field | Meaning |
|---|---|
| `title` | Human name |
| `risk` | `read`, `low` (internal, easily corrected), `medium` (bulk or settings), `high` (money, contacting people, public content, destructive) |
| `permissions` | Permission names the tool requires (documentation + discovery; `available()` enforces) |
| `features` | Entitlement feature keys |
| `scope` | `business` (only value in V1) |
| `outputs` | Names of the fields the result returns |
| `reversible` | Whether an undo is offered |

Input JSON schema is derived from `rules()`. Every write requires confirmation; every write is audited; one
proposal has at most one effect.

### 3.4 Undo

An action that can be reversed implements `ReversibleAction::inverse(context, resolved, details): ?array`
returning `[toolKey, args]`. Undo is a **new proposal** with its own preview and confirmation.

## 4. Discovery — PR

`GET {base}/capabilities` returns only what **this actor** can use:

```json
{"read_only":false,"capabilities":[{"key":"create_contact","kind":"action","module":"contacts",
 "title":"Add a contact","description":"…","requires_confirmation":true,"mode":"execute","risk":"low","permissions":["create_contact"],"features":[],
 "outputs":["contact_uid"],"reversible":false,"scope":"business",
 "input_schema":{"type":"object","properties":{"phone":{"type":"string"}},"required":["phone"]}}]}
```

While an agency is viewing as a client, no action is listed.

## 5. HTTP API — PR

Base (web session + CSRF): `/{workspaceUid}/businesses/{businessUid}/grove`
Route names: `customer.workspaces.businesses.grove.*`. Everything is JSON. A UID belonging to another user,
Business or Workspace is `404`. Disabled by `GROVE_API_ENABLED=false` (default) → `404`.

| Method & path | Purpose |
|---|---|
| `GET /capabilities` | §4 |
| `POST /reads/{tool}` | Run one read capability without AI: `{args}` |
| `GET /conversations` `?after=` | History, keyset paged |
| `GET /conversation` `?conversation=&before=` | Messages of one (default: latest), or the empty state with `notice` |
| `GET /conversations/{uid}` `?before=` | Messages of one |
| `POST /messages` | `{q, client_message_id (uuid), conversation?, new?}` |
| `DELETE /conversations/{uid}` | Delete (409 while busy) |
| `POST /actions` | **Prepare without AI**: `{tool, args, client_request_id}` → preview. For command bars, buttons and recommendations |
| `GET /actions/{uid}` | Current state and preview |
| `POST /actions/{uid}/confirm` | `{confirmation_token}` |
| `POST /actions/{uid}/cancel` | Cancel a pending or failed proposal |
| `POST /actions/{uid}/undo` | Prepare the inverse action, if reversible |
| `GET /plans/{uid}` · `POST /plans/{uid}/resume` · `POST /plans/{uid}/cancel` | Multi-step plan progress |
| `POST /files` | Upload CSV/XLSX for import (multipart `file`) |
| `GET /memory` · `POST /memory` · `PATCH /memory/{uid}` · `DELETE /memory/{uid}` | Business memory |
| `GET /recommendations` | Recommended actions (§8) |
| `GET /usage` | Allowance state (no costs or model names) |

### 5.1 Message response

```json
{"status":"ok|replayed|busy","uid":"…","title":"…","allowance":{…},"page":{"has_more":false,"before":null},
 "messages":[{"uid":"…","role":"user|assistant",
   "kind":"text|answer|clarify|proposal|unsupported|limit|error|navigate|outcome|notice",
   "body":"plain text","payload":{…},"proposal":{…}|null,"at":"ISO-8601"}]}
```

`payload` result cards: `facts[] {label,value}`, `links[] {label,url}` (server-generated in-app URLs only),
`limitations[]`, `suggestions[]`, `options[]`, `plan {uid,steps[]}`. Render `body` as plain text.

### 5.2 Preview (proposal) object

```json
{"uid":"…","tool":"add_contact_tag","status":"pending|executing|completed|handed_off|failed|declined|expired|stale",
 "preview":{"title":"…","lines":[{"label":"…","value":"…"}],"effects":["…"],"recipients":["…"],
            "cost":null,"confirmLabel":"…"},
 "risk":"medium","confirmation_token":"64 hex","canConfirm":true,"retry":false,"expiresAt":"…",
 "resultMessage":null,"resultUrl":null,"canUndo":false}
```

### 5.3 Confirm

Send back the `confirmation_token` you rendered. A mismatch is
`409 {"state":"token_mismatch","error":{…}}` and nothing runs — re-fetch and show the current preview. Success:
`{"state":"completed","message":"…","url":"…","proposal":{…preview object…}}`. Repeating a confirm is safe
(`state: "replayed"`). `GET /actions/{uid}` answers `{"proposal":{…}}`; `POST /actions` and undo answer
`201 {"proposal":{…}}` (`200` for a repeated `client_request_id`; undo's id is optional).

**Password step-up.** A proposal with `requires_password: true` (team and client invitations) is confirmed with
`{"confirmation_token": "…", "password": "…"}`. Without the right password the answer is 403
`{"state":"step_up_required","error":{"code":"step_up_required",…}}` and nothing runs; five wrong attempts lock it for
five minutes. Collect the password in a password field on the confirm card, never in the conversation.

### 5.4 Errors, retries, cancellation

| Situation | Response |
|---|---|
| Request validation | `422` (Laravel error bag) |
| Missing detail / refused by a rule | `422 {"error":{"code":"missing_information"\|"refused"\|…,"message","options","retryable"}}` |
| Not yours, not available to you, or API disabled | `404` |
| Writing while viewing as a client | `403` |
| Turn or execution already running | `409`, `status`/`state: "busy"` — retry with the same ids |
| Rate limit | `429` with `Retry-After` |
| Allowance used up | `200`, assistant message `kind: "limit"`; direct actions and shortcuts still work |
| Provider down / timeout | `200`, `kind: "error"`, `payload.retryable: true`; direct actions still work |
| Situation changed since preview | `200`, `state: "stale"` |
| Execution failed (rolled back) | `200`, `state: "failed"`; confirm again, max 3 attempts |

Cancellation applies to proposals and plans. A model request already in flight is not interruptible; it is
bounded by the turn budget.

### 5.5 Streaming

**Not supported.** `AiCompletionClient` is request/response. Show a pending state while `POST /messages`
runs, and poll `GET /plans/{uid}` for multi-step progress.

When a confirmed step belongs to a plan with more steps, the confirm response also carries `follow_up`: the next
step as a conversation message (the same shape as `messages[]`, with its own proposal and confirmation token).
Append it to the thread; without it the next step only appears on reload.

### 5.6 Result cards (`blocks`)

`POST /messages` (in `message.payload.blocks`) and `POST /reads/{tool}` (top-level `blocks`) may carry structured
cards. They are built by the server from records the actor may see (`App\Library\Assistant\Blocks\Blocks::SCHEMA` is
the source of truth), never from model text, are never sent to a model, and are capped at 25 rows. Every field other
than the ones marked required is optional; a screen skips a type it does not know.

| `type` | Required | Item / optional fields | Produced by |
|---|---|---|---|
| `contacts` | `items` | `name, phone, email, detail, url, status_label` | contact search, waiting conversations |
| `opportunities` | `items` | `title, stage, value, detail, url` | reserved |
| `appointments` | `items` | `with, when, type, location` | schedule |
| `financials` | `totals[{label,value}]` | `items[{name, amount, due}]` | overdue payments |
| `table` | `columns, rows` | `title, note` | pipeline, contact groups, availability, clients |
| `chart` | `points[{label,value}]` | `display`, `title` | pipeline |
| `workflow` | `steps[{kind,label}]` | `title, url` | explain automation, automation draft |
| `website_preview` | `sections[{heading,text}]` | `title, url` | website pages |
| `email_draft` | `body` | `subject, status, tool, args` | newsletter draft |
| `sms_draft` | `body` | `status, tool, args` | text reply |
| `oauth` | `url` | `title, body, label` | "connect my email / Google / payments" |

A draft carries `tool` and `args`: to edit it, call `POST /actions` with the changed `args`, which makes a new preview.
The other types in the AI workspace's component list (`progress`, `profile_compare`, `auth`, `attachment`,
`csv_preview`) have no producer here; `csv_preview` is the `POST /files` response itself.

### 5.7 Rate limits

Per user and per minute, each group with its own counter: messages 20, previews/confirm/cancel/undo 30, action polling
120, reads 60, history 60, discovery/usage/recommendations 30–60, plans 20–60, memory 20–60, file uploads 10. A `429`
carries `Retry-After`.

## 6. Files — PR

`POST /files` accepts CSV, TSV, TXT, XLSX and XLS (2 MB and 1,000 rows by default, `config/grove.php`),
stores it privately, scoped to user + Business, for 24 hours. It returns
`{uid, name, rows, columns[], suggested_mapping{column: field}, expires_at}`. Import is then the ordinary
`import_contacts` action (`{group, file?, mapping?, location?}`; `mapping` is either `{column: field}`, taken as
the whole choice, or `{field: column}` corrections). Fields: phone, first_name, last_name, full_name, email,
company. its preview shows the column mapping and the new / already-contact /
repeated / invalid counts. Only new numbers are added. Cell contents are never sent to an AI provider and never
treated as instructions.

## 7. Context

- **Business:** always from the authenticated route, never from text or a client-supplied id.
- **Agency:** agency staff act in a linked client's Business only where they already hold direct access.
  View-as remains **read-only** (existing rule). Cross-client bulk writes are not offered.
- **Platform owner:** completely separate registry — §10.

## 8. Recommendations and insights (Session 5) — PR

```php
interface InsightProvider
{
    public const TAG = 'assistant.insight_providers';

    /** @return list<Insight> recommendations for this actor's Business, from stored data only */
    public function insights(AssistantContext $context): array;
}
// tag: 'assistant.insight_providers'
```

This is the canonical signature: `App\Library\Assistant\Insights\InsightProvider` is the source of truth. There is no
`$limit` argument (an implementation may add an optional one for its own callers); a provider returns its most
important few, and `GET /recommendations` caps the combined list at 20 in provider registration order.

`Insight {id, title, detail, severity(info|warning|priority|…), actionTool?, actionArgs?, url?}`. A
recommendation with `actionTool` is turned into a preview by `POST /actions` — recommending never executes.
The default provider exposes existing Growth recommendations. Do not compute business intelligence inside the
AI engine.

## 9. Google Business Profile (Session 3) — gateway EXISTS, execution in PR #892

Google changes run through `App\Library\Assistant\Gbp\GbpActions`, the single door to Session 3's catalogue
(`GROVE_GBP_CATALOG`, default `App\Library\GbpAutopilot\Actions\Catalog`): `enabled()`, `describe()`,
`run(User $actor, Workspace $agency, string $name, array $args)`. Nothing is offered unless the class exists,
the catalogue is switched on and the `gbp` module is rolled out. They are **agency** operations (§9.1): agency
staff only reach a client Business read-only, so a single-client change is named from the agency account.
A business-level `gbp` tool provider (§3) may still be registered by Session 3 for Business members.

### 9.1 Agency layer

Base: `/{workspaceUid}/agency/grove` (route names `customer.workspaces.agency.grove.*`), for agency staff with
authority over that agency; otherwise `404` (also while viewing as a client).

| Method & path | Purpose |
|---|---|
| `GET /operations` | What this agency can run |
| `POST /reads/{operation}` | A cross-client question, without a model |
| `POST /messages` `{q}` | Plain language; common requests need no model. Client names are removed before any model call |
| `POST /actions` `{operation, args, client_request_id}` | Preview: per-client eligibility, plan and cost ceiling |
| `GET /actions/{uid}` | Per-client results |
| `POST /actions/{uid}/confirm` `{confirmation_token}` · `POST /actions/{uid}/cancel` | Run or drop it |

Only clients linked to this agency are ever read. Authority and each client's link are checked again per client
at execution; one client's failure does not undo the others; an interrupted batch resumes without repeating
finished clients. Add an operation by extending `Agency\AgencyOperation` and tagging it
`assistant.agency_operations`.

## 10. Platform owner (Session 2) — PR

`App\Library\Assistant\Owner\OwnerActionRegistry` is a **different class with a different tag**
(`assistant.owner_actions`). It is never part of the customer registry, the customer prompt or customer
discovery. Every call requires `PlatformOwnerAuthority` to confirm the actor and
`GROVE_OWNER_ACTIONS_ENABLED=true` (default false). Implement:

```php
interface OwnerAction
{
    public function key(): string;                 // prefixed 'owner_'
    public function description(): string;
    public function rules(): array;
    /** @return array{title, lines, effects, resolved} */
    public function preview(User $owner, array $args): array;
    public function fingerprint(User $owner, array $resolved): string;
    /** @return array{message, details?} — database work only; dispatch external calls after commit */
    public function execute(User $owner, array $resolved): array;
}
```

`OwnerActionService` provides `discover`, `prepare`, `confirm`, `cancel` with the same token, staleness,
single-execution and audit rules, and `token($proposal)` for the confirmation. Register actions with
`$this->app->tag([...], OwnerAction::TAG)`. **Session 2 owns the HTTP routes** that call it, and must apply
`PlatformOwnerAuthority::allowsRequest()` there (it refuses a View-as frame).

**Reference action:** `Owner\Actions\SetAiRollout` (`owner_set_ai_rollout`).

**Step-up.** An action implementing `Owner\RequiresStepUp` is confirmed only if a bound `Owner\OwnerStepUp`
says the owner has just re-verified (password, biometric or device, by Session 2's own rules). With nothing
bound it is refused `step_up_required`. The owner app keeps all of its authentication; this adds a check and
removes none.

**Owner app (PR #895).** Session 2 owns plain-language interpretation (`OwnerApp\Ai\OwnerAssistant`), the
HTTP routes and the device/password checks, and registers each of its actions here through
`OwnerApp\Grove\GroveOwnerAction`, which refuses to execute without its own verified device. This project
supplies only the registry, the proposal/confirmation service and the reference action.

## 11. Feature flags and configuration — PR

`config/grove.php`: `GROVE_API_ENABLED`, `GROVE_OWNER_ACTIONS_ENABLED`, `GROVE_MEMORY_ENABLED`,
`GROVE_ENABLED_MODULES`, `GROVE_DISABLED_MODULES` (comma lists), `GROVE_KILL_SWITCH`, `GROVE_GBP_CATALOG`, `GROVE_FILE_MAX_BYTES`, `GROVE_FILE_MAX_ROWS`,
`GROVE_BUSINESS_MONTHLY_CAP_MICROUSD` (0 = only the plan's AI budgets apply). Rate limits are on the routes.
### 11.1 Rollout

Modules: memory, contacts, conversations, crm, calendar, automations, marketing, business, money, website, agency,
analytics, onboarding, gbp, ads, calling, team.

The `memory` module also covers the memory endpoints: while it is off (or under the emergency stop) memories are neither saved, changed nor sent to the model. Listing and deleting them stay available.

The Home assistant's original tools stay as they were. Every module added since is **off** until enabled, per
account or by a stable percentage:

```bash
php artisan grove:rollout status
php artisan grove:rollout enable contacts --workspace=<uid>
php artisan grove:rollout enable crm --percent=10
php artisan grove:rollout disable crm
php artisan grove:rollout reset crm
php artisan grove:rollout kill      # no assistant action runs, old tools included
php artisan grove:rollout resume
```

It is checked at discovery, direct reads, model-named tools, preview and execution, so a prepared action stops
too. Account deletion removes an account's rollout rows and its uploaded and exported files.
Migrations: `2027_03_25_142301` (conversations, plans, memory, files), `…142302` (rollouts),
`…142303` (agency proposals), `…142304` (saved segments).

Model, price and budget settings stay in `config/ai.php`; this PR changes no model names (see PR #888).

## 12. Provider adapters — EXISTS

`App\Library\Ai\Contracts\AiCompletionClient` (OpenAI implementation; `FakeAiCompletionClient` in tests),
routed by `AiModelRouter`, metered by `AiGateway`. New providers implement that interface. Nothing else may
call a model.

## 13. Who integrates what

| Session | Uses |
|---|---|
| 2 Owner app | §10; owns owner routes |
| 3 GBP | §3, §9 |
| 4 Onboarding | §5 `/messages` and `/actions`; register onboarding tools via §3 |
| 5 Intelligence | §8 |
| 6 Workspace / command bar | §4, §5; owns all primary UI |

Shared files this PR touches: `routes/customer.php`, `app/Providers/AssistantServiceProvider.php`,
`app/Http/Controllers/Customer/Business/AssistantController.php`,
`app/Library/Assistant/*`. Merge this PR before sessions that depend on §3–§10.
