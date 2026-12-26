<?php

namespace App\Library\Assistant\Tools\Team;

use App\Enums\Entitlement\PlatformFeature;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;

/** Which parts of the product this account is entitled to. Read only: plans and billing are never changed from chat. */
final class PlanStatusTool extends BaseRead
{
    protected const KEY = 'plan_features';

    protected const TITLE = 'What this plan includes';

    protected const MODULE = 'business';

    public function description(): string
    {
        return 'Which features this account is entitled to (subscription/entitlement status). No args. Plans, cards and refunds cannot be changed here.';
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $included = [];
        $missing = [];

        foreach (PlatformFeature::cases() as $feature) {
            $context->entitled($feature->value) ? $included[] = str_replace('_', ' ', $feature->value) : $missing[] = str_replace('_', ' ', $feature->value);
        }

        return new ToolResult($this->key(), ['included' => $included, 'not_included' => $missing], [['label' => 'Features included', 'value' => (string) count($included)]], [],
            ['Billing details and plan changes are on the billing pages.']);
    }
}
