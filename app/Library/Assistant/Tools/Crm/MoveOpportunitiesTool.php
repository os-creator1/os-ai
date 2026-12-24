<?php

namespace App\Library\Assistant\Tools\Crm;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsOpportunities;
use App\Library\Crm\CrmOpportunityService;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;

/** Move every open opportunity of one stage, or a named list of them, to another stage. */
final class MoveOpportunitiesTool extends BaseAction
{
    use SelectsOpportunities;

    private const MOST = 50;

    protected const KEY = 'move_opportunities';

    protected const TITLE = 'Move several opportunities';

    protected const MODULE = 'crm';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['update_contact'];

    protected const FEATURES = ['crm'];

    public function __construct(private readonly CrmOpportunityService $service)
    {
    }

    public function description(): string
    {
        return 'Move several open opportunities to a stage. args: stage, and either from_stage or opportunities (titles); pipeline if there are several.';
    }

    public function rules(): array
    {
        return [
            'stage' => ['required', 'string', 'max:120'],
            'from_stage' => ['nullable', 'string', 'max:120'],
            'pipeline' => ['nullable', 'string', 'max:120'],
            'opportunities' => ['nullable', 'array', 'max:' . self::MOST],
            'opportunities.*' => ['string', 'max:150'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $pipeline = $this->pipeline($context, $args['pipeline'] ?? null);
        $to = $this->stage($pipeline, (string) $args['stage']);
        $query = $this->opportunities($context)->where('status', 'open')->where('pipeline_id', $pipeline->id)->where('stage_id', '!=', $to->id);

        if (! empty($args['opportunities'])) {
            $query->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(title)'), array_map(fn (string $t): string => mb_strtolower(trim($t)), $args['opportunities']));
        } elseif (! empty($args['from_stage'])) {
            $query->where('stage_id', $this->stage($pipeline, (string) $args['from_stage'])->id);
        } else {
            throw new AssistantMissingInformation(['Which opportunities? Name them, or say which stage to move them from.']);
        }

        $found = $query->orderBy('id')->limit(self::MOST + 1)->get();

        if ($found->isEmpty() || $found->count() > self::MOST) {
            throw new AssistantActionRefused('selection', $found->isEmpty() ? 'No open opportunity matches that.' : 'That is more than ' . self::MOST . '; narrow it down.');
        }

        return new ActionPreview(
            title: 'Move ' . $found->count() . ' opportunities',
            lines: [$this->line('To', (string) $to->name), $this->line('Titles', implode(', ', $found->pluck('title')->take(10)->all()) . ($found->count() > 10 ? '…' : ''))],
            effects: ['Automations that watch stage changes will run.'],
            recipients: [],
            cost: null,
            resolved: ['moves' => $found->map(fn ($o): array => [(string) $o->uid, (int) $o->stage_id])->all(), 'stage_uid' => (string) $to->uid],
            confirmLabel: 'Move',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return array_map(fn (array $m): array => [$m[0], (int) $this->opportunityByUid($context, $m[0])->stage_id], $resolved['moves']);
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $to = CrmPipelineStage::query()->where('business_id', $context->business->id)->where('uid', $resolved['stage_uid'])->first()
            ?? throw new AssistantActionRefused('stage_gone', 'That stage no longer exists, so nothing was moved.');

        foreach ($resolved['moves'] as [$uid, $fromId]) {
            try {
                $this->service->moveToStage($this->opportunityByUid($context, $uid), $to, (int) $context->user->id, CrmPipelineStage::query()->findOrFail($fromId));
            } catch (CrmRuleException $e) {
                throw new AssistantActionRefused('crm_refused', $e->getMessage());
            }
        }

        return new ActionOutcome(count($resolved['moves']) . ' opportunities moved to ' . $to->name . '.', $this->boardUrl($context));
    }
}
