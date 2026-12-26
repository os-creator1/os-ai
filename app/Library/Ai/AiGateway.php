<?php

namespace App\Library\Ai;

use App\Enums\Entitlement\PlatformFeature;
use App\Library\Ai\Contracts\AiCompletionClient;
use App\Library\Ai\Enums\AiLane;
use App\Library\Ai\Enums\AiRefusalReason;
use App\Library\Ai\Enums\AiScope;
use App\Library\Entitlement\EntitlementManager;
use App\Models\AiUsagePeriod;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Contract §10.1 — `AiGateway::complete(AiRequest): AiResult` is the
 * ONLY way the application reaches a model (§19.3, D-6, T-AI-GATE-1).
 * Every call is gated, priced, reserved, executed and settled through
 * this one path, whatever the caller — a COO job, a controller, or a
 * queued reply worker. Contract §5.7a, §6.7 — Platform scope goes
 * through this SAME path: one gateway, one router, one reservation
 * protocol, one ledger, one settle path, no second anything.
 */
final class AiGateway
{
    public function __construct(
        private readonly AiBudgetPolicyResolver $policyResolver,
        private readonly AiModelRouter $router,
        private readonly AiUsageLedgerManager $ledger,
        private readonly AiCompletionClient $completionClient,
        private readonly EntitlementManager $entitlements,
        private readonly AiBusinessActivityGate $activityGate,
        private readonly PlatformAiAuthority $platformAuthority,
        private readonly AiBusinessCategoryCeiling $categoryCeiling,
    ) {
    }

    public function complete(AiRequest $request): AiResult
    {
        $failure = null;
        $result = $this->run($request, $failure);

        $this->logOutcome($request, $result, $failure);

        return $result;
    }

    /**
     * Diagnostics only (searchable in Forge Site Log): motiongrove.ai.completed / .refused / .provider_failed. Fields are an
     * allow-list of ids, enums, counts and the provider's short error identifiers. It never carries prompts, customer text,
     * the response, keys, headers or an exception message. Logging can never change or break the call.
     */
    private function logOutcome(AiRequest $request, AiResult $result, ?AiCompletionResult $failure): void
    {
        try {
            $entry = $result->ledgerEntry;
            $context = [
                'category' => $request->category->value,
                'scope' => $request->scope->value,
                'workspace_id' => $request->workspace?->id,
                'business_id' => $request->business?->id,
                'ledger_entry_id' => $entry?->id,
                'ledger_uid' => $entry?->uid,
            ];

            if ($result->ok) {
                Log::info('motiongrove.ai.completed', $context + [
                    'status' => $entry->status->value,
                    'provider_model' => $entry->provider_model,
                    'input_tokens' => $entry->input_tokens,
                    'cached_input_tokens' => $entry->cached_input_tokens,
                    'output_tokens' => $entry->output_tokens,
                    'cost_microusd' => $entry->actual_cost_microusd,
                ]);
            } elseif ($result->refusalReason !== null) {
                Log::warning('motiongrove.ai.refused', $context + ['refusal' => $result->refusalReason->value]);
            } else {
                Log::error('motiongrove.ai.provider_failed', $context + [
                    'status' => $entry?->status?->value,
                    'exception_class' => $failure?->errorClass,
                    'http_status' => $failure?->httpStatus,
                    'provider_error_code' => $failure?->errorCode,
                    'provider_model' => $entry?->provider_model,
                    'input_tokens' => $entry?->input_tokens,
                    'output_tokens' => $entry?->output_tokens,
                    'cost_microusd' => $entry?->actual_cost_microusd,
                ]);
            }
        } catch (\Throwable) {
            // Diagnostics must never affect the customer's request.
        }
    }

    private function run(AiRequest $request, ?AiCompletionResult &$failure): AiResult
    {
        $isPlatform = $request->scope === AiScope::Platform;

        // Gate 1 (§10.1 step 1): the platform kill switch. No policy is
        // even resolved, and nothing is recorded — this is the one
        // circumstance where AI is entirely off, not merely out of
        // budget.
        if (! config('services.openai.active')) {
            return AiResult::refused(AiRefusalReason::AiDisabled);
        }

        // The platform owner's per-account switch. Never applies to the platform's own calls.
        if (! $isPlatform && \App\Library\PlatformOwner\ServiceSwitches::blocked((int) $request->workspace->id, \App\Library\PlatformOwner\ServiceSwitches::AI)) {
            return AiResult::refused(AiRefusalReason::EntitlementMissing);
        }

        // Gate 2 (§10.1 step 2): resolve the budget policy. Platform scope
        // (§5.7a D) resolves its own finite, config-derived cap — no
        // customer plan lookup occurs, and EntitlementManager is not
        // consulted at all. An unassigned, inactive or suspended plan (or
        // an absent/non-positive Platform cap) resolves to a zero cap
        // (T-BUD-6). This is refused unconditionally, even while §19.3's
        // observation-mode bypass is on for the three pre-existing
        // categories: that bypass exists to preserve EXISTING behaviour for
        // a Workspace that legitimately has a budget it is merely
        // exceeding, never to let a Workspace with no valid plan (or a
        // misconfigured Platform cap) through "for observation".
        $policy = $isPlatform
            ? $this->policyResolver->resolveForPlatform()
            : $this->policyResolver->resolveFor($request->workspace);

        if ($policy->workspaceCapMicrousd === 0) {
            return AiResult::refused(AiRefusalReason::BudgetExhausted);
        }

        // Gate 2a (§8.1, §10.1 step 1) — Correction 1. The COO categories
        // are a product the Business must actually be entitled to, and the
        // canonical entitlement system is the only thing that may say so.
        // Refused here, before any reservation and before any provider
        // call. The three categories that pre-date the gateway are
        // deliberately NOT put behind this feature: they shipped without
        // it, and moving them behind it would remove working product.
        // Never consulted at Platform scope (§5.7a D): there is no
        // Business to entitle, and no fabricated one is created (R-19).
        if (! $isPlatform && $request->category->requiresCooEntitlement()) {
            if ($request->business === null) {
                // `ai_coo_basic` is a Business-scoped feature; COO work with
                // no Business has nothing to entitle.
                return AiResult::refused(AiRefusalReason::EntitlementMissing);
            }

            $decision = $this->entitlements->decide(
                $request->workspace,
                $request->business,
                PlatformFeature::AiCooBasic->value,
                $request->actorUserId ?? 0,
            );

            if (! $decision->allowed) {
                return AiResult::refused(AiRefusalReason::EntitlementMissing);
            }
        }

        // Gate 2b (§8.1, C-8) — Correction 2. Scheduled, Business-scoped
        // product work is never spent on a dormant Business. A customer's
        // own explicit request (the interactive lane) is exempt from
        // dormancy alone, and Workspace-level work has no Business whose
        // dormancy could be asked about.
        if ($request->business !== null
            && $request->lane === AiLane::Product
            && $request->category->isDormancyGated()
            && $this->activityGate->isDormant($request->business)) {
            return AiResult::refused(AiRefusalReason::Dormant);
        }

        // §11.2 downgrade heuristic — an unlocked peek, not the
        // authoritative check.
        //
        // Correction 10: the headroom is measured against the cap this
        // period is actually being enforced against. An open period keeps
        // the cap it snapshotted when it opened, so a config change must
        // not make routing believe there is room that reserve() will then
        // refuse — or, worse, withhold reasoning that the period could
        // still afford. A period that does not exist yet has no snapshot,
        // and the newly configured cap is the right answer for it.
        $primaryScopeType = $isPlatform ? AiUsagePeriod::SCOPE_PLATFORM : AiUsagePeriod::SCOPE_WORKSPACE;
        $primaryScopeId = $isPlatform ? AiUsageLedgerManager::platformScopeId() : $request->workspace->id;
        $enforcedCap = $this->ledger->enforcedCapMicrousd($primaryScopeType, $primaryScopeId, $policy);
        $peeked = $this->ledger->peekCommittedAndReserved($primaryScopeType, $primaryScopeId, $policy->periodKey);
        $remaining = max(0, $enforcedCap - $peeked);
        $route = $this->router->resolveAffordableRoute($request->route, $remaining);

        $routeConfig = $this->router->config($route);
        $maxOutputTokens = min($request->maxOutputTokens, (int) $routeConfig['max_output_tokens']);

        // Gate 3a (§11.2) — Correction 4. The route's own input ceiling is
        // enforced before anything is reserved or sent. Oversized input is
        // refused rather than silently truncated: these callers' prompts
        // are structured (a website schema, a classification instruction,
        // a campaign brief), and quietly cutting one produces a confidently
        // wrong answer instead of an honest refusal. Trimming belongs to a
        // caller whose own contract defines what may be dropped.
        $estimatedInputTokens = $this->router->estimateInputTokens($request->messages);

        if ($estimatedInputTokens > (int) $routeConfig['max_input_tokens']) {
            return AiResult::refused(AiRefusalReason::InputTooLarge);
        }

        // Gate 3 (§10.1 step 3): the request itself, at this route's
        // price, must fit under the route's own per-request cap.
        $estimatedCostMicrousd = $this->router->estimateCostMicrousd($route, $request->messages, $maxOutputTokens);

        if ($estimatedCostMicrousd > (int) $routeConfig['max_request_cost_microusd']) {
            return AiResult::refused(AiRefusalReason::RequestTooExpensive);
        }

        $estimate = new AiUsageCostEstimate(
            route: $route,
            provider: (string) $routeConfig['provider'],
            model: (string) $routeConfig['model'],
            priceVersion: (int) $routeConfig['price_version'],
            costMicrousd: $estimatedCostMicrousd,
            maxRequestCostMicrousd: (int) $routeConfig['max_request_cost_microusd'],
        );

        // Every cap is HARD, for every category and every scope. The §19.3 observation window (the three pre-existing
        // categories running over cap, unrefused) is closed: customer plan caps (trial, Core, Growth, Agency) and the
        // Platform's own cap are enforced by reserve() whatever `ai.enforce_budgets_for_existing_categories` says — that
        // flag is no longer read here. The parameter stays so reserve()'s signature and its refusal arithmetic are
        // untouched; nothing may pass true.
        $bypassCapEnforcement = false;

        // Gate 3b (§5.7a C, §6.7, R-28) — the SECOND authority boundary, run
        // fresh, immediately before the reservation and therefore before any
        // provider call. Boundary 1 (no client-selectable actor id; the
        // actor is derived only from the authenticated server principal)
        // lives at the HTTP layer that constructs a Platform AiRequest, not
        // here. This is independent of that boundary and does not replace
        // it: it re-reads the named User row's `is_admin` right now, so a
        // miswired route, an authenticated non-admin, or an admin demoted or
        // deleted between enqueue and this very call is refused before
        // anything is reserved and before any provider call — no authority
        // is ever trusted from the request itself.
        if ($isPlatform && ! $this->platformAuthority->authorize((int) $request->actorUserId)) {
            return AiResult::refused(AiRefusalReason::PlatformAuthorityDenied);
        }

        // Gate 4 (§10.1 step 4): the authoritative, locked reserve.
        // A per-Business category ceiling (Content Autopilot) is checked and the reservation taken under one lock, so two
        // concurrent calls for the same Business cannot both pass the check and overshoot it. The provider call below
        // stays outside the lock. Categories without a ceiling take the plain path.
        if ($this->categoryCeiling->applies($request->category, $request->business)) {
            try {
                $reserved = Cache::lock($this->categoryCeiling->lockKey($request->business, $request->category), 10)->block(
                    5,
                    fn () => $this->categoryCeiling->allows($request->business, $request->category, $policy->periodKey, $estimate->costMicrousd)
                        ? $this->ledger->reserve($request, $policy, $estimate, $bypassCapEnforcement)
                        : null,
                );
            } catch (LockTimeoutException) {
                $reserved = null;
            }

            if ($reserved === null) {
                return AiResult::refused(AiRefusalReason::CategoryCeilingReached);
            }
        } else {
            $reserved = $this->ledger->reserve($request, $policy, $estimate, $bypassCapEnforcement);
        }

        ['entry' => $entry, 'refused' => $refused] = $reserved;

        if ($refused) {
            return AiResult::refused($entry->refusal_reason, $entry);
        }

        // §10.1 step 5: the provider call itself runs OUTSIDE any DB
        // transaction — reserve() above already committed its own
        // transaction before this line runs.
        $completionRequest = new AiCompletionRequest(
            route: $route,
            provider: $estimate->provider,
            model: $estimate->model,
            messages: $request->messages,
            maxOutputTokens: $maxOutputTokens,
            jsonMode: $request->jsonMode,
            timeoutSeconds: $this->effectiveTimeout(isset($routeConfig['timeout_seconds']) ? (int) $routeConfig['timeout_seconds'] : null, $request->timeoutSeconds),
        );

        $completionResult = $this->completionClient->complete($completionRequest);

        if (! $completionResult->success) {
            $failure = $completionResult;

            // Correction 3 — usage the provider reported before failing was
            // really billed, so it is committed exactly once and only the
            // remainder of the reservation is released. A failure that
            // reported nothing releases the whole hold.
            $failedCostMicrousd = $completionResult->billableUsage()
                ? $this->router->actualCostMicrousd(
                    $route,
                    $completionResult->inputTokens,
                    $completionResult->cachedInputTokens,
                    $completionResult->outputTokens,
                )
                : 0;

            $settled = $this->ledger->releaseAsFailed(
                $entry,
                $failedCostMicrousd,
                $completionResult->providerModel,
                $completionResult->inputTokens,
                $completionResult->cachedInputTokens,
                $completionResult->outputTokens,
            );

            return AiResult::providerFailure($settled);
        }

        // §10.1 step 6: commit actual usage x this call's own price
        // version, release the difference.
        $actualCostMicrousd = $this->router->actualCostMicrousd(
            $route,
            $completionResult->inputTokens,
            $completionResult->cachedInputTokens,
            $completionResult->outputTokens,
        );

        $committedEntry = $this->ledger->commitActual(
            $entry,
            $completionResult->providerModel ?? $estimate->model,
            $completionResult->inputTokens,
            $completionResult->cachedInputTokens,
            $completionResult->outputTokens,
            $actualCostMicrousd,
        );

        return AiResult::success($completionResult->content, $committedEntry);
    }

    /** The shorter of the route's own timeout and the caller's (never longer than either; null means "the client's ceiling"). */
    private function effectiveTimeout(?int $route, ?int $caller): ?int
    {
        $limits = array_filter([$route, $caller], static fn (?int $t): bool => $t !== null && $t > 0);

        return $limits === [] ? null : min($limits);
    }
}
