<?php

namespace App\Library\Assistant\Tools\Crm;

use App\Library\Assistant\AssistantHandles;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\ReversibleAction;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsOpportunities;
use App\Library\Crm\CrmMoney;
use App\Library\Crm\CrmOpportunityService;
use App\Library\Crm\Exceptions\CrmRuleException;

final class UpdateOpportunityTool extends BaseAction implements ReversibleAction
{
    use SelectsOpportunities;

    protected const KEY = 'update_opportunity';

    protected const TITLE = 'Update an opportunity';

    protected const MODULE = 'crm';

    protected const PERMISSIONS = ['update_contact'];

    protected const FEATURES = ['crm'];

    protected const REVERSIBLE = true;

    public function __construct(private readonly CrmOpportunityService $service)
    {
    }

    public function description(): string
    {
        return 'Rename an opportunity or change its value. args: opportunity (title or contact name), title (new, optional), value (new amount, optional).';
    }

    public function rules(): array
    {
        return [
            'opportunity' => ['required', 'string', 'min:2', 'max:150'],
            'title' => ['nullable', 'string', 'min:2', 'max:150'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:90000000'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        if (! isset($args['title']) && ! isset($args['value'])) {
            throw new AssistantMissingInformation(['What should change: the title or the value?']);
        }

        $opportunity = $this->oneOpportunity($context, (string) $args['opportunity']);
        $title = $args['title'] ?? (string) $opportunity->title;
        $value = isset($args['value']) ? CrmMoney::toMinor($args['value']) : $opportunity->value_minor;
        $currency = (string) $opportunity->currency_code;

        return new ActionPreview(
            title: 'Update opportunity',
            lines: [
                $this->line('Title', $opportunity->title . ($title !== $opportunity->title ? ' → ' . $title : '')),
                $this->line('Value', (CrmMoney::format($opportunity->value_minor, $currency) ?? 'none') . ($value !== $opportunity->value_minor ? ' → ' . (CrmMoney::format($value, $currency) ?? 'none') : '')),
            ],
            effects: ['Only the opportunity changes. Nothing is sent.'],
            recipients: [],
            cost: null,
            resolved: ['opportunity_uid' => (string) $opportunity->uid, 'title' => $title, 'value_minor' => $value === null ? null : (int) $value],
            confirmLabel: 'Save changes',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $opportunity = $this->opportunityByUid($context, (string) $resolved['opportunity_uid']);

        return ['title' => $opportunity->title, 'value' => $opportunity->value_minor];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $opportunity = $this->opportunityByUid($context, (string) $resolved['opportunity_uid']);
        $previous = ['title' => (string) $opportunity->title, 'value' => $opportunity->value_minor];

        try {
            $this->service->updateDetails($opportunity, (string) $resolved['title'], $resolved['value_minor']);
        } catch (CrmRuleException $e) {
            throw new AssistantActionRefused('crm_refused', $e->getMessage());
        }

        return new ActionOutcome('The opportunity was updated.', $this->url($context, 'customer.workspaces.businesses.crm.opportunities.show', [$opportunity->uid]), ['previous' => $previous]);
    }

    public function inverse(AssistantContext $context, array $resolved, array $details): ?array
    {
        $previous = $details['previous'] ?? null;

        if ($previous === null || $previous['value'] === null && $resolved['value_minor'] !== null) {
            return null;
        }

        return [self::KEY, ['opportunity' => AssistantHandles::for($context, 'opportunity', (string) $resolved['opportunity_uid']), 'title' => $previous['title']] + ($previous['value'] === null ? [] : ['value' => CrmMoney::toInput((int) $previous['value'])])];
    }
}
