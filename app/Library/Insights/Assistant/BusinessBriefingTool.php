<?php

declare(strict_types=1);

namespace App\Library\Insights\Assistant;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Growth\GrowthViewer;
use App\Library\Insights\DailyBriefing;
use App\Library\Workspace\LocationAccessGuard;

/** "Brief me": the same deterministic daily briefing, so chat and the Today screen never disagree. */
final class BusinessBriefingTool extends BaseRead
{
    protected const KEY = 'business_briefing';

    protected const TITLE = 'Daily business briefing';

    protected const MODULE = 'insights';

    protected const PERMISSIONS = ['business_advisor'];

    protected const FEATURES = ['ai_coo_basic'];

    public function __construct(private readonly DailyBriefing $briefing, private readonly LocationAccessGuard $locations)
    {
    }

    public function description(): string
    {
        return 'Today\'s briefing: yesterday\'s figures, today\'s schedule, what needs attention and the recommended next actions. No args.';
    }

    public function available(AssistantContext $context): bool
    {
        return (bool) config('business_insights.enabled', false) && parent::available($context);
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $viewer = GrowthViewer::resolve($this->locations, (int) $context->user->id, $context->business);
        $briefing = $this->briefing->build($context->business, $context->user, $viewer, (string) $context->workspace->uid);
        $lines = array_column($briefing['lines'], 'text');
        $actions = array_column($briefing['actions'], 'headline');
        [$workspaceUid, $businessUid] = $context->scoped;

        return new ToolResult(
            $this->key(),
            // Figures and fixed sentences only: no customer names or message text.
            ['briefing' => $lines, 'recommended_actions' => $actions],
            array_map(fn (string $line, int $i): array => ['label' => (string) ($i + 1), 'value' => $line], $lines, array_keys($lines)),
            [['label' => 'Open Today', 'url' => route('customer.workspaces.businesses.insights.index', [$workspaceUid, $businessUid])]],
        );
    }
}
