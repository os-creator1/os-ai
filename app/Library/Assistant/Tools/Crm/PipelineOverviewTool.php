<?php

namespace App\Library\Assistant\Tools\Crm;

use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Assistant\Tools\Support\SelectsOpportunities;
use App\Library\Crm\CrmMoney;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use Carbon\CarbonImmutable;

/** Open value and count per stage, and the opportunities that have sat still. */
final class PipelineOverviewTool extends BaseRead
{
    use SelectsOpportunities;

    protected const KEY = 'pipeline_overview';

    protected const TITLE = 'Pipeline overview';

    protected const MODULE = 'crm';

    protected const PERMISSIONS = ['view_contact'];

    protected const FEATURES = ['crm'];

    public function description(): string
    {
        return 'Sales pipeline: open opportunities and value per stage, total pipeline value, and stalled opportunities (no stage change for N days). args: stalled_after_days (default 14).';
    }

    public function rules(): array
    {
        return ['stalled_after_days' => ['nullable', 'integer', 'min:1', 'max:365']];
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $currency = (string) $context->business->currency_code;
        $rows = $this->opportunities($context)->where('status', 'open')->selectRaw('stage_id, count(*) as total, sum(value_minor) as value')->groupBy('stage_id')->get()->keyBy('stage_id');
        $stages = CrmPipelineStage::query()->where('business_id', $context->business->id)->whereNull('archived_at')->orderBy('pipeline_id')->orderBy('position')->get();
        $pipelines = CrmPipeline::query()->where('business_id', $context->business->id)->pluck('name', 'id');
        $data = $stages->filter(fn ($s) => isset($rows[$s->id]))->map(fn ($s): array => [
            'pipeline' => (string) ($pipelines[$s->pipeline_id] ?? ''),
            'stage' => (string) $s->name,
            'open' => (int) $rows[$s->id]->total,
            'value' => CrmMoney::format((int) $rows[$s->id]->value, $currency),
        ])->values()->all();
        $total = (int) $rows->sum('value');
        $count = (int) $rows->sum('total');
        $days = (int) ($args['stalled_after_days'] ?? 14);
        $stalled = $this->opportunities($context)->where('status', 'open')->where('stage_entered_at', '<', CarbonImmutable::now()->subDays($days))->orderBy('stage_entered_at');
        $stalledCount = (clone $stalled)->count();
        $links = [];

        foreach ($stalled->limit(5)->get() as $o) {
            if ($url = $this->url($context, 'customer.workspaces.businesses.crm.opportunities.show', [$o->uid])) {
                $links[] = ['label' => $o->title, 'url' => $url];
            }
        }

        if ($board = $this->boardUrl($context)) {
            $links[] = ['label' => 'Open pipeline', 'url' => $board];
        }

        return new ToolResult(
            $this->key(),
            ['open_opportunities' => $count, 'open_value' => CrmMoney::format($total, $currency), 'stages' => $data, 'stalled_after_days' => $days, 'stalled' => $stalledCount],
            [
                ['label' => 'Open pipeline value', 'value' => CrmMoney::format($total, $currency) ?? '0'],
                ['label' => 'Stalled ' . $days . '+ days', 'value' => (string) $stalledCount],
            ],
            $links,
            blocks: Blocks::list(
                Blocks::table(['Pipeline', 'Stage', 'Open', 'Value'], array_map(fn (array $s): array => [$s['pipeline'], $s['stage'], $s['open'], $s['value']], $data), 'Open pipeline'),
                Blocks::chart(array_map(fn (array $s): array => ['label' => $s['stage'], 'value' => $s['open']], $data), 'Open opportunities by stage'),
            ),
        );
    }
}
