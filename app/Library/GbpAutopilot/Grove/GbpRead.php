<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Models\Workspace;
use Illuminate\Support\Facades\Route;

abstract class GbpRead extends BaseRead
{
    protected const MODULE = 'gbp';

    public function __construct(protected readonly Scope $scope) {}

    public function available(AssistantContext $context): bool
    {
        return $this->scope->manager($context) !== null;
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $manager = $this->scope->manager($context);

        return $manager === null ? ToolResult::unavailable($this->key(), 'Google automation is not managed from this account.')
            : $this->answer($context, $manager, $args);
    }

    abstract protected function answer(AssistantContext $context, Workspace $manager, array $args): ToolResult;

    /** @return list<array{label: string, url: string}> */
    protected function link(Workspace $manager): array
    {
        return Route::has('customer.workspaces.agency.seo.gbp') && (int) $manager->owner_user_id > 0
            && app(\App\Library\Workspace\AgencyClientRelationshipManager::class)->agencyWorkspaceHasManagementEligibility($manager)
            ? [['label' => 'Open Google profiles', 'url' => route('customer.workspaces.agency.seo.gbp', [$manager->uid])]] : [];
    }
}
