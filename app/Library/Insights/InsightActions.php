<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantToolRegistry;
use App\Library\Conversations\BusinessConversationReadModel;
use App\Library\Dashboard\Home\HomeActionRouter;
use App\Library\Navigation\CustomerShellComposer;
use App\Models\Business;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;

/**
 * For a recommendation the AI engine can actually help with: the registered
 * capability to PREPARE and its arguments. This only describes a proposal. The
 * engine builds the preview, checks permission and waits for confirmation;
 * nothing here executes or sends. Text is fixed wording the person can edit
 * before anything leaves the Business.
 */
class InsightActions
{
    public const FOLLOW_UP_TEXT = 'Hi, thanks for getting in touch, and sorry for the wait. Are you still looking for help? Happy to answer any questions.';

    private const REPLY_TYPES = ['conversations.inbound_awaiting_reply:v1', 'responses.slow_first_response:v1', 'crm.unanswered_new_leads:v1'];

    // Only findings that mean something is already overdue: the reminder capability lists nothing else.
    private const REMINDER_TYPES = ['payments.overdue_balance:v1'];

    private const PROMOTION_TYPES = ['schedule.availability_gaps:v1', 'schedule.open_high_demand_dates:v1', 'events.open_saturdays:v1'];

    private const ENGINE_ROUTE = 'customer.workspaces.businesses.grove.actions.prepare';

    /** @var array<string, array<int, string>> tool keys the engine would accept, per viewer */
    private array $offered = [];

    public function __construct(
        private readonly BusinessConversationReadModel $conversations,
        private readonly CustomerShellComposer $shell,
        private readonly HomeActionRouter $router,
    ) {
    }

    /**
     * Would the engine accept this tool from this person right now (permission,
     * plan, rollout)? A button it would refuse is not shown. Without the engine
     * installed there are no buttons, so the proposal stays as a description.
     */
    public function offers(Business $business, int $userId, string $workspaceUid, string $tool): bool
    {
        if ($this->engineInstalled() && $this->viewingAsClient($userId)) {
            return false;
        }

        if (! Route::has(self::ENGINE_ROUTE)) {
            return true;
        }

        $keys = $this->offered[$business->id . ':' . $userId] ??= $this->offeredTools($business, $userId, $workspaceUid);

        return in_array($tool, $keys, true);
    }

    /**
     * Whether the engine would accept the tool from this person, why not, and
     * which permissions it asks for. Read from the engine's own registry and
     * rollout, so nothing here duplicates its rules.
     *
     * @return array{available: bool, reason: ?string, permissions: array<int, string>}
     */
    public function status(Business $business, int $userId, string $workspaceUid, string $tool): array
    {
        if (! $this->engineInstalled()) {
            return ['available' => false, 'reason' => 'The AI action engine is not installed here.', 'permissions' => []];
        }

        $registered = app(AssistantToolRegistry::class)->action($tool);

        if ($registered === null) {
            return ['available' => false, 'reason' => 'This action is not installed here.', 'permissions' => []];
        }

        $definition = $registered->definition();
        $permissions = array_values($definition->permissions);

        if ($this->viewingAsClient($userId)) {
            return ['available' => false, 'permissions' => $permissions, 'reason' => 'Actions are not available while viewing as a client.'];
        }

        if ($this->offers($business, $userId, $workspaceUid, $tool)) {
            return ['available' => true, 'reason' => null, 'permissions' => $permissions];
        }

        $baseline = in_array($tool, \App\Library\Assistant\Rollout\Rollout::BASELINE, true);
        $on = $baseline || app(\App\Library\Assistant\Rollout\Rollout::class)->moduleEnabled($definition->module, (int) $business->workspace_id);

        return ['available' => false, 'permissions' => $permissions, 'reason' => $on
            ? 'Your role or plan does not include this action.'
            : 'This action is not switched on for your account yet.'];
    }

    public function viewingAsClient(int $userId): bool
    {
        $user = User::query()->find($userId);

        return $user !== null && $this->shell->currentContext($user)->isViewingAsClient();
    }

    public function engineInstalled(): bool
    {
        return Route::has(self::ENGINE_ROUTE);
    }

    /** The engine's own view of this person in this Business, or null without the engine or without access. */
    public function context(Business $business, int $userId, string $workspaceUid): ?AssistantContext
    {
        if (! $this->engineInstalled()) {
            return null;
        }

        $user = User::query()->find($userId);

        if ($user === null) {
            return null;
        }

        $customer = $this->shell->currentContext($user);

        if (! $customer->isBusinessFrame() || $customer->selectedBusiness?->uid !== $business->uid) {
            return null;
        }

        $entitlements = $this->shell->currentMenuEntitlements($customer);
        $scoped = [$workspaceUid, $business->uid];

        return AssistantContext::forOffering(
            (int) $business->workspace_id,
            $workspaceUid,
            $business,
            $user,
            $customer,
            $entitlements,
            $this->router->forActor($customer, $user, $entitlements, $scoped, null),
            $scoped,
        );
    }

    /** @return array<int, string> */
    private function offeredTools(Business $business, int $userId, string $workspaceUid): array
    {
        $context = $this->context($business, $userId, $workspaceUid);

        // Resolved here, never injected: the registry builds this module's own tools, which need this class.
        return $context === null ? [] : array_keys(app(AssistantToolRegistry::class)->availableActions($context));
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array{tool: string, args: array<string, mixed>, label: string}|null
     */
    public function for(Business $business, int $userId, string $type, array $evidence): ?array
    {
        if (in_array($type, self::REPLY_TYPES, true)) {
            $waiting = $this->conversations->awaitingReplyConversations($business, $userId, 1);

            return $waiting === [] ? null : ['tool' => 'draft_reply', 'label' => 'Prepare a follow-up',
                'args' => ['conversation_ref' => $waiting[0]['uid'], 'message' => self::FOLLOW_UP_TEXT]];
        }

        if (in_array($type, self::REMINDER_TYPES, true)) {
            return ['tool' => 'prepare_payment_reminders', 'args' => [], 'label' => 'Prepare reminders'];
        }

        if (in_array($type, self::PROMOTION_TYPES, true)) {
            return $this->promotion($business, (array) ($evidence['dates'] ?? []));
        }

        if ($type === 'automations.missing_followup:v1') {
            return ['tool' => 'prepare_automation', 'args' => ['name' => 'New lead follow-up', 'trigger' => 'opportunity_created'], 'label' => 'Prepare automation'];
        }

        return null;
    }

    private function promotion(Business $business, array $dates): ?array
    {
        $dates = array_slice(array_values(array_filter($dates, 'is_string')), 0, 4);

        if ($dates === []) {
            return null;
        }

        $list = implode(', ', array_map(fn (string $d): string => CarbonImmutable::parse($d)->format('l, F j'), $dates));
        $name = trim((string) $business->name);

        return ['tool' => 'draft_newsletter', 'label' => 'Prepare a promotion', 'args' => [
            'name' => 'Open dates ' . CarbonImmutable::parse($dates[0])->format('M j'),
            'subject' => mb_substr($name . ' has open dates', 0, 180),
            'body' => "Hello,\n\nWe still have availability on: {$list}.\n\nIf one of these dates works for you, reply to this email and we will hold it while we talk through the details.\n\n{$name}",
        ]];
    }
}
