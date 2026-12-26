<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\AgencySeo\TaskStatus;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\GbpAutopilot\Blockers;
use App\Models\AgencySeoTask;
use App\Models\GbpPublishItem;
use App\Models\Workspace;

/** "Which clients need SEO attention this week?" Ranked from stored records: blockers, failures, reviews, approvals. */
final class AttentionRead extends GbpRead
{
    protected const KEY = 'gbp_needs_attention';

    protected const TITLE = 'Businesses needing Google/SEO attention';

    public function description(): string
    {
        return 'Which managed businesses need Google/SEO attention this week and why, including why automation is blocked. No args.';
    }

    protected function answer(AssistantContext $context, Workspace $manager, array $args): ToolResult
    {
        $blockers = app(Blockers::class);
        $rows = [];
        foreach ($this->scope->businesses($manager) as $business) {
            $reasons = [];
            $score = 0;
            foreach ($blockers->for($manager, $business) as $b) {
                if ($b['key'] === 'manual') {
                    continue;
                }
                $reasons[] = $b['problem'];
                $score += $b['severity'] === 'blocking' ? 10 : 3;
            }
            $drafts = GbpPublishItem::query()->where('business_id', $business->id)->where('kind', GbpPublishItem::KIND_REVIEW_REPLY)
                ->where('status', GbpPublishItem::STATUS_DRAFT)->get(['review_rating']);
            if ($drafts->isNotEmpty()) {
                $low = $drafts->where('review_rating', '<=', 3)->count();
                $reasons[] = $drafts->count().' reviews waiting for a reply'.($low > 0 ? ' ('.$low.' at three stars or less)' : '');
                $score += $drafts->count() + 5 * $low;
            }
            $waiting = AgencySeoTask::query()->where('agency_workspace_id', $manager->id)->where('business_id', $business->id)
                ->where('status', TaskStatus::AwaitingApproval->value)->count();
            if ($waiting > 0) {
                $reasons[] = $waiting.' items waiting for your approval';
                $score += $waiting;
            }
            if ($reasons !== []) {
                $rows[] = ['name' => (string) $business->name, 'score' => $score, 'reasons' => array_slice($reasons, 0, 4)];
            }
        }
        usort($rows, fn (array $a, array $b): int => [$b['score'], $a['name']] <=> [$a['score'], $b['name']]);
        $top = array_map(fn (array $r): array => ['name' => $r['name'], 'reasons' => $r['reasons']], array_slice($rows, 0, 10));

        return new ToolResult($this->key(), ['needing_attention' => count($rows), 'most_urgent_first' => $top],
            array_map(fn (array $r): array => ['label' => $r['name'], 'value' => $r['reasons'][0]], array_slice($top, 0, 6)),
            $this->link($manager), ['Google profile and publishing only; it does not measure rankings changes this week.']);
    }
}
