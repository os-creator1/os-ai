<?php

namespace App\Library\Assistant\Tools\Crm;

use App\Library\Assistant\AssistantHandles;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\ReversibleAction;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsOpportunities;
use App\Library\Crm\CrmOpportunityService;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;

final class MoveOpportunityTool extends BaseAction implements ReversibleAction
{
    use SelectsOpportunities;

    protected const KEY = 'move_opportunity';

    protected const TITLE = 'Move an opportunity';

    protected const MODULE = 'crm';

    protected const PERMISSIONS = ['update_contact'];

    protected const FEATURES = ['crm'];

    protected const REVERSIBLE = true;

    public function __construct(private readonly CrmOpportunityService $service)
    {
    }

    public function description(): string
    {
        return 'Move an open opportunity to another stage of its pipeline. args: opportunity (title or contact name), stage.';
    }

    public function rules(): array
    {
        return ['opportunity' => ['required', 'string', 'min:2', 'max:150'], 'stage' => ['required', 'string', 'max:120']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $opportunity = $this->oneOpportunity($context, (string) $args['opportunity']);
        $pipeline = CrmPipeline::query()->findOrFail($opportunity->pipeline_id);
        $to = $this->stage($pipeline, (string) $args['stage']);
        $from = CrmPipelineStage::query()->findOrFail($opportunity->stage_id);

        if ((int) $to->id === (int) $from->id) {
            throw new AssistantActionRefused('already_there', "\"{$opportunity->title}\" is already in {$to->name}.");
        }

        return new ActionPreview(
            title: 'Move opportunity',
            lines: [$this->line('Opportunity', (string) $opportunity->title), $this->line('Stage', $from->name . ' → ' . $to->name)],
            effects: ['Automations that watch stage changes will run.'],
            recipients: [],
            cost: null,
            resolved: ['opportunity_uid' => (string) $opportunity->uid, 'stage_uid' => (string) $to->uid, 'from_uid' => (string) $from->uid],
            confirmLabel: 'Move',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $opportunity = $this->opportunityByUid($context, (string) $resolved['opportunity_uid']);

        return ['stage' => $opportunity->stage_id, 'status' => $opportunity->status instanceof \BackedEnum ? $opportunity->status->value : $opportunity->status];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $opportunity = $this->opportunityByUid($context, (string) $resolved['opportunity_uid']);
        $to = CrmPipelineStage::query()->where('business_id', $context->business->id)->where('uid', $resolved['stage_uid'])->first();
        $from = CrmPipelineStage::query()->where('business_id', $context->business->id)->where('uid', $resolved['from_uid'])->first();

        if ($to === null || $from === null) {
            throw new AssistantActionRefused('stage_gone', 'That stage no longer exists, so nothing was moved.');
        }

        try {
            $this->service->moveToStage($opportunity, $to, (int) $context->user->id, $from);
        } catch (CrmRuleException $e) {
            throw new AssistantActionRefused('crm_refused', $e->getMessage());
        }

        return new ActionOutcome("Moved to {$to->name}.", $this->url($context, 'customer.workspaces.businesses.crm.opportunities.show', [$opportunity->uid]), ['from' => (string) $from->name, 'title' => (string) $opportunity->title]);
    }

    public function inverse(AssistantContext $context, array $resolved, array $details): ?array
    {
        return isset($details['from'], $details['title']) ? [self::KEY, ['opportunity' => AssistantHandles::for($context, 'opportunity', (string) $resolved['opportunity_uid']), 'stage' => $details['from']]] : null;
    }
}
