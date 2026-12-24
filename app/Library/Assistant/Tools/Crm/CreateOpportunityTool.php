<?php

namespace App\Library\Assistant\Tools\Crm;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsOpportunities;
use App\Library\Crm\CrmMoney;
use App\Library\Crm\CrmOpportunityService;
use App\Library\Crm\Exceptions\CrmRuleException;

final class CreateOpportunityTool extends BaseAction
{
    use SelectsOpportunities;

    protected const KEY = 'create_opportunity';

    protected const TITLE = 'Create an opportunity';

    protected const MODULE = 'crm';

    protected const PERMISSIONS = ['update_contact'];

    protected const FEATURES = ['crm'];

    protected const OUTPUTS = ['opportunity_uid'];

    public function __construct(private readonly CrmOpportunityService $service)
    {
    }

    public function description(): string
    {
        return 'Create a sales opportunity for an existing contact. args: contact, title, value (amount, optional), pipeline (name, optional), stage (name, optional).';
    }

    public function rules(): array
    {
        return [
            'contact' => ['required', 'string', 'min:2', 'max:80'],
            'title' => ['required', 'string', 'min:2', 'max:150'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:90000000'],
            'pipeline' => ['nullable', 'string', 'max:120'],
            'stage' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $found = $this->oneContact($context, (string) $args['contact']);
        $pipeline = $this->pipeline($context, $args['pipeline'] ?? null);
        $stage = isset($args['stage']) ? $this->stage($pipeline, (string) $args['stage']) : $this->service->startingStage($pipeline);
        $value = isset($args['value']) ? CrmMoney::toMinor($args['value']) : null;

        return new ActionPreview(
            title: 'Create opportunity',
            lines: array_values(array_filter([
                $this->line('Contact', trim(($found['name'] ?? '') . ' ' . $found['phone'])),
                $this->line('Title', (string) $args['title']),
                $value !== null ? $this->line('Value', (string) CrmMoney::format($value, (string) $context->business->currency_code)) : null,
                $this->line('Pipeline', $pipeline->name . ' → ' . $stage->name),
            ])),
            effects: ['The opportunity is added to the pipeline. Automations that start on a new opportunity will run.'],
            recipients: [],
            cost: null,
            resolved: ['contact_uid' => $found['uid'], 'title' => (string) $args['title'], 'value_minor' => $value, 'pipeline_uid' => (string) $pipeline->uid, 'stage_uid' => (string) $stage->uid],
            confirmLabel: 'Create opportunity',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        [$pipeline, $stage] = $this->targets($context, $resolved);

        return ['pipeline' => $pipeline->id, 'stage' => $stage->id, 'contact' => $this->contactOrRefuse($context, (string) $resolved['contact_uid'])->id];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        [$pipeline, $stage] = $this->targets($context, $resolved);

        try {
            $opportunity = $this->service->create($context->business, $pipeline, $this->contactOrRefuse($context, (string) $resolved['contact_uid']), (string) $resolved['title'], $resolved['value_minor'], $stage, (int) $context->user->id);
        } catch (CrmRuleException $e) {
            throw new AssistantActionRefused('crm_refused', $e->getMessage());
        }

        return new ActionOutcome('The opportunity was created.', $this->url($context, 'customer.workspaces.businesses.crm.opportunities.show', [$opportunity->uid]), ['opportunity_uid' => (string) $opportunity->uid]);
    }

    private function targets(AssistantContext $context, array $resolved): array
    {
        $pipeline = \App\Models\CrmPipeline::query()->where('business_id', $context->business->id)->whereNull('archived_at')->where('uid', $resolved['pipeline_uid'])->first();
        $stage = $pipeline === null ? null : \App\Models\CrmPipelineStage::query()->where('pipeline_id', $pipeline->id)->whereNull('archived_at')->where('uid', $resolved['stage_uid'])->first();

        if ($pipeline === null || $stage === null) {
            throw new AssistantActionRefused('pipeline_changed', 'That pipeline or stage no longer exists, so nothing was created.');
        }

        return [$pipeline, $stage];
    }
}
