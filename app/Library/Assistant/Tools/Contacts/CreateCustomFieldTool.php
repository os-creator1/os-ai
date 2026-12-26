<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Enums\CustomFields\CustomFieldType;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\CustomFields\CustomFieldDefinitionManager;

final class CreateCustomFieldTool extends BaseAction
{
    protected const KEY = 'create_custom_field';

    protected const TITLE = 'Create a custom field';

    protected const MODULE = 'contacts';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['update_contact'];

    protected const FEATURES = ['crm'];

    public function __construct(private readonly CustomFieldDefinitionManager $fields)
    {
    }

    public function description(): string
    {
        return 'Create a custom contact field. args: label, type (' . implode('|', array_column(CustomFieldType::cases(), 'value')) . '), options (list, for select types).';
    }

    public function rules(): array
    {
        return [
            'label' => ['required', 'string', 'min:2', 'max:80'],
            'type' => ['required', 'string', 'in:' . implode(',', array_column(CustomFieldType::cases(), 'value'))],
            'options' => ['nullable', 'array', 'max:30'],
            'options.*' => ['string', 'max:80'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $label = trim((string) $args['label']);
        $type = CustomFieldType::from((string) $args['type']);
        $options = $type->hasOptions() ? array_values($args['options'] ?? []) : [];

        if ($this->exists($context, $label)) {
            throw new AssistantActionRefused('duplicate', "A field called \"{$label}\" already exists.");
        }

        if ($type->hasOptions() && $options === []) {
            throw new \App\Library\Assistant\AssistantMissingInformation(['What choices should this field offer?']);
        }

        return new ActionPreview(
            title: 'Create custom field',
            lines: array_values(array_filter([
                $this->line('Label', $label),
                $this->line('Type', str_replace('_', ' ', $type->value)),
                $options !== [] ? $this->line('Choices', implode(', ', $options)) : null,
            ])),
            effects: ['The field is added to your contacts. Existing contacts are not changed.'],
            recipients: [],
            cost: null,
            resolved: ['label' => $label, 'type' => $type->value, 'options' => $options],
            confirmLabel: 'Create field',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return ['exists' => $this->exists($context, (string) $resolved['label'])];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        try {
            $definition = $this->fields->create($context->business, (string) $resolved['label'], (string) $resolved['type'], $resolved['options'] ?: null);
        } catch (\App\Library\CustomFields\CustomFieldRuleException $e) {
            throw new AssistantActionRefused('field_refused', $e->getMessage());
        }

        return new ActionOutcome("The field \"{$definition->label}\" was created.", $this->url($context, 'customer.workspaces.businesses.custom-fields.index'), ['field_uid' => (string) $definition->uid]);
    }

    private function exists(AssistantContext $context, string $label): bool
    {
        return $this->fields->forBusiness($context->business)->contains(fn ($d): bool => mb_strtolower((string) $d->label) === mb_strtolower($label));
    }
}
