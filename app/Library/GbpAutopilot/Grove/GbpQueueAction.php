<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\AgencySeo\ExecutionRefused;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Models\Workspace;
use Illuminate\Support\Facades\Route;

/**
 * A Google action that only ever puts work in the approval queue: confirming it in chat prepares drafts, it never
 * sends anything to Google. Approval of the exact content still happens on the Approvals screen.
 */
abstract class GbpQueueAction extends BaseAction
{
    protected const MODULE = 'gbp';

    protected const RISK = Risk::Medium;

    public function __construct(protected readonly Scope $scope) {}

    public function available(AssistantContext $context): bool
    {
        return $this->scope->manager($context) !== null;
    }

    protected function manager(AssistantContext $context): Workspace
    {
        return $this->scope->manager($context)
            ?? throw new AssistantActionRefused('not_allowed', 'You do not manage Google automation from this account.');
    }

    /** A domain refusal becomes the assistant's, with the same plain words. */
    protected function guard(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (ExecutionRefused $e) {
            throw new AssistantActionRefused('refused', $e->getMessage());
        }
    }

    protected function approvalsUrl(Workspace $manager, ?string $businessUid): ?string
    {
        if ($businessUid !== null && app(\App\Library\GbpAutopilot\SelfManaged::class)->businesses($manager)->contains('uid', $businessUid)) {
            return route('customer.workspaces.businesses.gbp-automation.show', [$manager->uid, $businessUid]);
        }

        return Route::has('customer.workspaces.agency.seo.approvals') ? route('customer.workspaces.agency.seo.approvals', [$manager->uid]) : null;
    }
}
