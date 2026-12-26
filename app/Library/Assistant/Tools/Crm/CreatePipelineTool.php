<?php

namespace App\Library\Assistant\Tools\Crm;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsOpportunities;
use App\Library\Crm\CrmPipelineService;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Models\CrmPipeline;

final class CreatePipelineTool extends BaseAction
{
    use SelectsOpportunities;

    protected const KEY = 'create_pipeline';

    protected const TITLE = 'Create a sales pipeline';

    protected const MODULE = 'crm';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['update_contact'];

    protected const FEATURES = ['crm'];

    public function __construct(private readonly CrmPipelineService $pipelines)
    {
    }

    public function description(): string
    {
        return 'Create a new sales pipeline with standard stages. args: name.';
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'min:2', 'max:100']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $name = trim((string) $args['name']);

        if ($this->taken($context, $name)) {
            throw new AssistantActionRefused('duplicate_name', "You already have a pipeline called \"{$name}\".");
        }

        return new ActionPreview(
            title: 'Create pipeline',
            lines: [$this->line('Name', $name)],
            effects: ['An empty pipeline is created. Edit its stages on the pipeline page.'],
            recipients: [],
            cost: null,
            resolved: ['name' => $name],
            confirmLabel: 'Create pipeline',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return ['taken' => $this->taken($context, (string) $resolved['name'])];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        try {
            $pipeline = $this->pipelines->createPipeline($context->business, (string) $resolved['name'], (int) $context->user->id);
        } catch (CrmRuleException $e) {
            throw new AssistantActionRefused('crm_refused', $e->getMessage());
        }

        return new ActionOutcome("The pipeline \"{$pipeline->name}\" was created.", $this->boardUrl($context), ['pipeline_uid' => (string) $pipeline->uid]);
    }

    private function taken(AssistantContext $context, string $name): bool
    {
        return CrmPipeline::query()->where('business_id', $context->business->id)->whereNull('archived_at')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists();
    }
}
