<?php

/**
 * Unified Business Home and COO Decision Engine Contract §10, §11, §13
 * (slice AI-1) — the single policy seam for internal AI provider-cost
 * budgets and model routing. `App\Library\Ai\AiBudgetPolicyResolver` is
 * the only reader of `budgets`; `App\Library\Ai\AiModelRouter` is the
 * only reader of `routes` and `category_routes`. No amount or model name
 * belongs anywhere else in the codebase — that is what
 * T-BUD-7/T-ROUTE-1's architecture tests assert.
 *
 * All money amounts are integer micro-USD (1 USD = 1_000_000). No floats.
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Budgets (contract §11.1, L-11)
    |--------------------------------------------------------------------------
    |
    | One row per plan policy. `workspace_cap_microusd` is the Workspace-
    | wide monthly (or whole-trial) hard cap. `business_cap_microusd` is
    | null when there is no separate per-Business sub-cap (Core/Growth: the
    | Business cap equals the Workspace cap, i.e. no extra constraint).
    | Agency has both, and whichever is reached first wins (§10.3a).
    |
    | Changing an amount bumps `policy_version` — a period already opened
    | keeps the cap it snapshotted (§11.1).
    |
    */
    'policy_version' => (int) env('AI_BUDGET_POLICY_VERSION', 1),

    /*
    | The period key a Workspace's whole free trial is accounted under. One constant key per
    | Workspace means exactly one trial period ever exists for it: a changed trial end date, a
    | calendar-month boundary, another user or another Business can never open a second one.
    | Must fit ai_usage_periods.period_key and content_autopilot_decisions.period_key (7).
    */
    'trial_period_key' => 'trial',

    'budgets' => [
        'trial' => [
            'workspace_cap_microusd' => (int) env('AI_BUDGET_TRIAL_WORKSPACE_CAP_MICROUSD', 3_000_000),
            'business_cap_microusd' => null,
            'interactive_share_bps' => (int) env('AI_BUDGET_TRIAL_INTERACTIVE_SHARE_BPS', 8000),
            // The whole trial is ONE period for the Workspace, once — never a calendar month,
            // never per Business, user or day. The period key is the constant below.
            'period' => 'trial',
        ],
        'core' => [
            'workspace_cap_microusd' => (int) env('AI_BUDGET_CORE_WORKSPACE_CAP_MICROUSD', 5_000_000),
            'business_cap_microusd' => null,
            'interactive_share_bps' => (int) env('AI_BUDGET_CORE_INTERACTIVE_SHARE_BPS', 8000),
            'period' => 'calendar_month',
        ],
        'growth' => [
            'workspace_cap_microusd' => (int) env('AI_BUDGET_GROWTH_WORKSPACE_CAP_MICROUSD', 10_000_000),
            'business_cap_microusd' => null,
            'interactive_share_bps' => (int) env('AI_BUDGET_GROWTH_INTERACTIVE_SHARE_BPS', 8000),
            'period' => 'calendar_month',
        ],
        'agency' => [
            'workspace_cap_microusd' => (int) env('AI_BUDGET_AGENCY_WORKSPACE_CAP_MICROUSD', 25_000_000),
            'business_cap_microusd' => (int) env('AI_BUDGET_AGENCY_BUSINESS_CAP_MICROUSD', 6_000_000),
            'interactive_share_bps' => (int) env('AI_BUDGET_AGENCY_INTERACTIVE_SHARE_BPS', 3000),
            'period' => 'calendar_month',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Platform budget (contract §5.7a D, sub-slice 19.H0)
    |--------------------------------------------------------------------------
    |
    | The Platform scope's own finite, versioned, config-derived cap — no
    | customer plan is ever consulted for it. `AiBudgetPolicyResolver::
    | resolveForPlatform()` is the ONLY reader of these two keys (R-29);
    | T-BUD-7's no-amount-literal architecture test is extended to cover
    | `monthly_cap_microusd` accordingly.
    |
    | Fails closed in both dimensions: an absent or non-positive
    | `monthly_cap_microusd` resolves to a zero cap (refuse every call,
    | identical to the `unassigned` Workspace policy); an
    | `interactive_share_bps` outside 0…10000 raises a configuration
    | failure rather than clamping silently or becoming unbounded.
    |
    */
    'platform' => [
        'monthly_cap_microusd' => (int) env('AI_PLATFORM_MONTHLY_CAP_MICROUSD', 20_000_000),
        'interactive_share_bps' => (int) env('AI_PLATFORM_INTERACTIVE_SHARE_BPS', 3000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Platform scope identity (contract §5.7a E)
    |--------------------------------------------------------------------------
    |
    | The single canonical `ai_usage_periods`/`ai_usage_ledger` scope_id a
    | Platform-scope row is ever written under. Opaque: never a Workspace
    | id, never an FK, never read by anything except the AI gateway/ledger
    | writing or querying a `scope_type = 'platform'` row. Deliberately
    | outside the `platform` array above — it is an identity, not a budget
    | amount, so it carries no T-BUD-7/R-29 restriction.
    |
    */
    'platform_scope_id' => (int) env('AI_PLATFORM_SCOPE_ID', 1),

    /*
    |--------------------------------------------------------------------------
    | Reservation lifecycle (contract §10.1 steps 4 and 7)
    |--------------------------------------------------------------------------
    */
    'reservation_expiry_minutes' => (int) env('AI_RESERVATION_EXPIRY_MINUTES', 15),

    /*
    |--------------------------------------------------------------------------
    | Existing-category observation mode (contract §19.3, D-6)
    |--------------------------------------------------------------------------
    |
    | While false, the three pre-existing categories (website_generation,
    | campaign_message_draft, agency_prospect_reply) are still gated,
    | reserved, called, and recorded — but never refused solely for
    | `budget_exhausted`. New COO categories (coo_diagnosis, coo_interactive,
    | conversation_compaction) are ALWAYS hard-enforced regardless of this
    | flag (contract §19.3 rule 2) — see AiUsageCategory::isHardEnforced().
    |
    | DEPRECATED AND NO LONGER READ BY THE GATEWAY. The §21 launch gate is closed: every category is hard-capped
    | against its plan cap (trial $3 whole-trial, Core, Growth, Agency) and against the Platform's own cap, whatever
    | this flag says. The key is kept only so an old environment file does not error.
    |
    */
    'enforce_budgets_for_existing_categories' => (bool) env('AI_ENFORCE_BUDGETS_FOR_EXISTING_CATEGORIES', true),

    /*
    |--------------------------------------------------------------------------
    | Guided website generation: content-quality enforcement
    |--------------------------------------------------------------------------
    |
    | When true (the product default), AI-written website pages must pass the page-type-aware completeness checks
    | (App\Library\Website\GuidedGeneration\PageContentQuality) against the business's confirmed facts, or the batch takes
    | its corrective retry. Tests that exercise unrelated generation mechanics with minimal fake pages switch it off.
    |
    */
    'website_content_quality' => (bool) env('AI_WEBSITE_CONTENT_QUALITY', true),

    /*
    |--------------------------------------------------------------------------
    | Estimator (§10.1 step 3)
    |--------------------------------------------------------------------------
    |
    | The deterministic upper bound a reservation is taken at. A chat request
    | is a sequence of messages, not a string: the provider tokenises each
    | message's role and its structural delimiters as well as its content, so
    | many short messages cost far more than their characters suggest. Each
    | message therefore carries a framing allowance and the request carries
    | one more for reply priming.
    |
    | Deliberately generous. An over-reservation is released the instant the
    | provider reports real usage; an under-reservation is a cap breach that
    | cannot be taken back.
    |
    */
    'estimator' => [
        'chars_per_token' => (int) env('AI_ESTIMATOR_CHARS_PER_TOKEN', 3),
        'per_message_framing_tokens' => (int) env('AI_ESTIMATOR_PER_MESSAGE_FRAMING_TOKENS', 8),
        'per_request_framing_tokens' => (int) env('AI_ESTIMATOR_PER_REQUEST_FRAMING_TOKENS', 8),
    ],

    /*
    |--------------------------------------------------------------------------
    | Model routing (contract §13, D-4)
    |--------------------------------------------------------------------------
    |
    | Domain code asks for a logical route (routine|reasoning|compaction)
    | and never names a model. Concrete provider/model choice, and the
    | per-token price used to compute cost, live here ONLY. Changing a
    | model is a config edit — no domain code, no schema, no migration.
    |
    | `price_version` must be bumped whenever a route's prices or model
    | change, so ledger rows already committed keep the price version they
    | were charged under (§10.1 step 6) — old entries are never
    | retroactively recomputed.
    |
    | Chosen defaults (evaluated against the existing OpenAI Chat
    | Completions integration, D-4):
    |   - routine / compaction: gpt-4o-mini — the cheapest current OpenAI
    |     chat model that reliably produces structured JSON output and
    |     short drafts/replies, which is all these routes are asked to do
    |     (website section drafts, campaign message drafts, prospecting
    |     replies, conversation summarization). At $0.15 / $0.60 per
    |     million input/output tokens, this keeps a Core Workspace's whole
    |     $5 monthly cap good for thousands of typical calls.
    |   - reasoning: gpt-4o — the strongest model already integrated,
    |     reached only when a deterministic rule escalates the case (E-3
    |     with >=3 material signals and 3x cost headroom, contract §11.2).
    |     Its higher $2.50 / $10.00 per-million price is exactly why it is
    |     never the default route.
    |
    */
    'routes' => [
        'routine' => [
            'provider' => 'openai',
            'model' => env('AI_ROUTE_ROUTINE_MODEL', 'gpt-4o-mini'),
            'input_price_microusd_per_mtok' => (int) env('AI_ROUTE_ROUTINE_INPUT_PRICE_MICROUSD_PER_MTOK', 150_000),
            'cached_input_price_microusd_per_mtok' => (int) env('AI_ROUTE_ROUTINE_CACHED_INPUT_PRICE_MICROUSD_PER_MTOK', 75_000),
            'output_price_microusd_per_mtok' => (int) env('AI_ROUTE_ROUTINE_OUTPUT_PRICE_MICROUSD_PER_MTOK', 600_000),
            'max_input_tokens' => (int) env('AI_ROUTE_ROUTINE_MAX_INPUT_TOKENS', 4000),
            'max_output_tokens' => (int) env('AI_ROUTE_ROUTINE_MAX_OUTPUT_TOKENS', 800),
            'max_request_cost_microusd' => (int) env('AI_ROUTE_ROUTINE_MAX_REQUEST_COST_MICROUSD', 50_000),
            'price_version' => (int) env('AI_ROUTE_ROUTINE_PRICE_VERSION', 1),
        ],
        'compaction' => [
            'provider' => 'openai',
            'model' => env('AI_ROUTE_COMPACTION_MODEL', 'gpt-4o-mini'),
            'input_price_microusd_per_mtok' => (int) env('AI_ROUTE_COMPACTION_INPUT_PRICE_MICROUSD_PER_MTOK', 150_000),
            'cached_input_price_microusd_per_mtok' => (int) env('AI_ROUTE_COMPACTION_CACHED_INPUT_PRICE_MICROUSD_PER_MTOK', 75_000),
            'output_price_microusd_per_mtok' => (int) env('AI_ROUTE_COMPACTION_OUTPUT_PRICE_MICROUSD_PER_MTOK', 600_000),
            'max_input_tokens' => (int) env('AI_ROUTE_COMPACTION_MAX_INPUT_TOKENS', 8000),
            'max_output_tokens' => (int) env('AI_ROUTE_COMPACTION_MAX_OUTPUT_TOKENS', 500),
            'max_request_cost_microusd' => (int) env('AI_ROUTE_COMPACTION_MAX_REQUEST_COST_MICROUSD', 50_000),
            'price_version' => (int) env('AI_ROUTE_COMPACTION_PRICE_VERSION', 1),
        ],
        // Independent-review correction round 2 — guided website
        // generation asks for ONE response containing an entire
        // multi-page website as structured JSON; the shared `routine`
        // envelope (4,000 input / 800 output tokens, sized for a single
        // short campaign-message or COO draft) cannot fit that shape at
        // all, so production generation could never actually succeed
        // against it. This is a DEDICATED, category-specific envelope —
        // it changes nothing for campaign_message_draft/agency_prospect_
        // reply/coo_*, which keep using `routine` unchanged. Still
        // gpt-4o-mini (the same per-token price), still one full-site
        // request plus at most one bounded corrective retry (never one
        // call per page) — only the token ceiling changes, and
        // WebsitePageStrategy bounds the plan's own page count
        // (MAX_SERVICE_DETAIL_PAGES/MAX_LOCATION_PAGES) so a
        // questionnaire cannot grow the prompt past what this envelope
        // can afford in the first place.
        //
        // At the prices below: 12,000 input tokens x $0.15/M = $0.0018,
        // plus 8,000 output tokens x $0.60/M = $0.0048 -> $0.0066 per
        // call, $0.0132 for one full call plus its one corrective retry
        // (GuidedGenerationCommitService's own existing bounded-retry
        // rule, unchanged). max_request_cost_microusd is set with a
        // small margin (6,700) over the exact 6,600-microusd worst case
        // to absorb the estimator's own per-message framing-token
        // allowance without ever affording a call materially larger
        // than the envelope this comment documents.
        'website_generation' => [
            'provider' => 'openai',
            'model' => env('AI_ROUTE_WEBSITE_GENERATION_MODEL', 'gpt-4o-mini'),
            'input_price_microusd_per_mtok' => (int) env('AI_ROUTE_WEBSITE_GENERATION_INPUT_PRICE_MICROUSD_PER_MTOK', 150_000),
            'cached_input_price_microusd_per_mtok' => (int) env('AI_ROUTE_WEBSITE_GENERATION_CACHED_INPUT_PRICE_MICROUSD_PER_MTOK', 75_000),
            'output_price_microusd_per_mtok' => (int) env('AI_ROUTE_WEBSITE_GENERATION_OUTPUT_PRICE_MICROUSD_PER_MTOK', 600_000),
            'max_input_tokens' => (int) env('AI_ROUTE_WEBSITE_GENERATION_MAX_INPUT_TOKENS', 12_000),
            'max_output_tokens' => (int) env('AI_ROUTE_WEBSITE_GENERATION_MAX_OUTPUT_TOKENS', 8_000),
            'max_request_cost_microusd' => (int) env('AI_ROUTE_WEBSITE_GENERATION_MAX_REQUEST_COST_MICROUSD', 6_700),
            'price_version' => (int) env('AI_ROUTE_WEBSITE_GENERATION_PRICE_VERSION', 1),
        ],
        // Ask MotionGrove — the inexpensive route for tool selection and grounded answers, with an input ceiling sized
        // for a system prompt + tool catalogue + short history + bounded tool results (see config/assistant.php).
        // Worst case at these prices: 7,000 x $0.15/M + 700 x $0.60/M = $0.00147 per call, so the 20,000-microusd
        // per-request cap leaves ample margin for the estimator's framing allowance.
        'assistant' => [
            'provider' => 'openai',
            'model' => env('AI_ROUTE_ASSISTANT_MODEL', 'gpt-4o-mini'),
            'input_price_microusd_per_mtok' => (int) env('AI_ROUTE_ASSISTANT_INPUT_PRICE_MICROUSD_PER_MTOK', 150_000),
            'cached_input_price_microusd_per_mtok' => (int) env('AI_ROUTE_ASSISTANT_CACHED_INPUT_PRICE_MICROUSD_PER_MTOK', 75_000),
            'output_price_microusd_per_mtok' => (int) env('AI_ROUTE_ASSISTANT_OUTPUT_PRICE_MICROUSD_PER_MTOK', 600_000),
            'max_input_tokens' => (int) env('AI_ROUTE_ASSISTANT_MAX_INPUT_TOKENS', 7000),
            'max_output_tokens' => (int) env('AI_ROUTE_ASSISTANT_MAX_OUTPUT_TOKENS', 700),
            'max_request_cost_microusd' => (int) env('AI_ROUTE_ASSISTANT_MAX_REQUEST_COST_MICROUSD', 20_000),
            'timeout_seconds' => (int) env('AI_ROUTE_ASSISTANT_TIMEOUT_SECONDS', 25),
            'price_version' => (int) env('AI_ROUTE_ASSISTANT_PRICE_VERSION', 1),
        ],
        // Content Autopilot — the stronger route for the article draft and meaningful rewrites only (small steps use
        // `routine`). The envelope bounds one article: ~9,000 input tokens (fact pack + brief + link list) and 4,500
        // output tokens. At the prices below the worst case is 9,000 x $2.50/M + 4,500 x $10/M = $0.0675; the real
        // cost of a typical article is far lower. max_request_cost_microusd carries a small margin over that worst case.
        'content_writer' => [
            'provider' => 'openai',
            'model' => env('AI_ROUTE_CONTENT_WRITER_MODEL', 'gpt-4o'),
            'input_price_microusd_per_mtok' => (int) env('AI_ROUTE_CONTENT_WRITER_INPUT_PRICE_MICROUSD_PER_MTOK', 2_500_000),
            'cached_input_price_microusd_per_mtok' => (int) env('AI_ROUTE_CONTENT_WRITER_CACHED_INPUT_PRICE_MICROUSD_PER_MTOK', 1_250_000),
            'output_price_microusd_per_mtok' => (int) env('AI_ROUTE_CONTENT_WRITER_OUTPUT_PRICE_MICROUSD_PER_MTOK', 10_000_000),
            'max_input_tokens' => (int) env('AI_ROUTE_CONTENT_WRITER_MAX_INPUT_TOKENS', 9000),
            'max_output_tokens' => (int) env('AI_ROUTE_CONTENT_WRITER_MAX_OUTPUT_TOKENS', 4500),
            'max_request_cost_microusd' => (int) env('AI_ROUTE_CONTENT_WRITER_MAX_REQUEST_COST_MICROUSD', 70_000),
            'price_version' => (int) env('AI_ROUTE_CONTENT_WRITER_PRICE_VERSION', 1),
        ],
        'reasoning' => [
            'provider' => 'openai',
            'model' => env('AI_ROUTE_REASONING_MODEL', 'gpt-4o'),
            'input_price_microusd_per_mtok' => (int) env('AI_ROUTE_REASONING_INPUT_PRICE_MICROUSD_PER_MTOK', 2_500_000),
            'cached_input_price_microusd_per_mtok' => (int) env('AI_ROUTE_REASONING_CACHED_INPUT_PRICE_MICROUSD_PER_MTOK', 1_250_000),
            'output_price_microusd_per_mtok' => (int) env('AI_ROUTE_REASONING_OUTPUT_PRICE_MICROUSD_PER_MTOK', 10_000_000),
            'max_input_tokens' => (int) env('AI_ROUTE_REASONING_MAX_INPUT_TOKENS', 6000),
            'max_output_tokens' => (int) env('AI_ROUTE_REASONING_MAX_OUTPUT_TOKENS', 1200),
            'max_request_cost_microusd' => (int) env('AI_ROUTE_REASONING_MAX_REQUEST_COST_MICROUSD', 300_000),
            'price_version' => (int) env('AI_ROUTE_REASONING_PRICE_VERSION', 1),
            // §11.2 — `reasoning` is used only when the remaining Workspace
            // budget is at least this multiple of the route's own request
            // cap. Otherwise the request is downgraded to `routine`.
            'min_headroom_multiple' => (int) env('AI_ROUTE_REASONING_MIN_HEADROOM_MULTIPLE', 3),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Category -> route selection policy (contract §13 table)
    |--------------------------------------------------------------------------
    |
    | Every AiUsageCategory case must appear here exactly once. This is the
    | DEFAULT route; AiModelRouter still applies the reasoning headroom
    | check and the downgrade-then-refuse rule on top of this mapping.
    |
    */
    'category_routes' => [
        'coo_diagnosis' => 'routine',
        'coo_interactive' => 'routine',
        'coo_move_explanation' => 'routine',
        'conversation_compaction' => 'compaction',
        'website_generation' => 'website_generation',
        'campaign_message_draft' => 'routine',
        'agency_prospect_reply' => 'routine',
        // Content Autopilot's DEFAULT route is the cheap one; the article draft/rewrite call names `content_writer`
        // explicitly (WebsiteAiGenerationClient::complete(route: ...)).
        'content_autopilot' => 'routine',
        'ask_assistant' => 'assistant',
        'seo_content' => 'routine',
        'onboarding_discovery' => 'routine',
    ],

    /*
    |--------------------------------------------------------------------------
    | Per-Business category ceilings (Content Autopilot)
    |--------------------------------------------------------------------------
    |
    | A SAFETY ceiling on what one category may spend for ONE Business in ONE budget period, on top of (never
    | instead of) the Workspace cap. `target_microusd` is what normal use is designed to stay under; it is
    | informational (presentation, reports) and never refuses anything. `hard_ceiling_microusd` is enforced by
    | AiGateway for the category: a call whose reservation would push the Business past it is refused with
    | `category_ceiling_reached` before anything is reserved. The ceiling is NOT a spending target and is NOT
    | owner-editable. Spend is read from ai_usage_ledger (committed + billed failures + live reservations).
    |
    */
    'business_category_ceilings' => [
        'content_autopilot' => [
            'target_microusd' => (int) env('AI_CONTENT_AUTOPILOT_TARGET_MICROUSD', 500_000),
            'hard_ceiling_microusd' => (int) env('AI_CONTENT_AUTOPILOT_HARD_CEILING_MICROUSD', 1_000_000),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Customer presentation (contract §11.3, slice AI-2)
    |--------------------------------------------------------------------------
    |
    | Settings -> Billing -> AI usage says "Nearing limit" once committed
    | usage reaches this share of the period's cap, in basis points like
    | `interactive_share_bps` (8000 = the contract's 0.8). Presentation
    | only: it never refuses, reserves or routes a call, and changing it
    | changes a sentence, not a budget.
    |
    */
    'presentation' => [
        'nearing_limit_bps' => (int) env('AI_PRESENTATION_NEARING_LIMIT_BPS', 8000),
    ],

];
