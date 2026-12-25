<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\CustomFields\CustomFieldDefinitionManager;
use App\Library\CustomFields\CustomFieldValueService;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;

final class SetCustomFieldTool extends BaseAction
{
    protected const KEY = 'set_contact_field';

    protected const TITLE = 'Set a contact field';

    protected const MODULE = 'contacts';

    protected const PERMISSIONS = ['update_contact'];

    protected const FEATURES = ['crm'];

    public function __construct(private readonly CustomFieldDefinitionManager $fields, private readonly CustomFieldValueService $values)
    {
    }

    public function description(): string
    {
        return 'Set one custom field on one contact. args: contact, field (the field label), value.';
    }

    public function rules(): array
    {
        return [
            'contact' => ['required', 'string', 'min:2', 'max:80'],
            'field' => ['required', 'string', 'max:80'],
            'value' => ['required', 'string', 'max:500'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $definition = $this->definitionNamed($context, (string) $args['field']);
        $found = $this->oneContact($context, (string) $args['contact']);

        return new ActionPreview(
            title: 'Set contact field',
            lines: [$this->line('Contact', trim(($found['name'] ?? '') . ' ' . $found['phone'])), $this->line((string) $definition->label, (string) $args['value'])],
            effects: ['Only this field changes. Nothing is sent.'],
            recipients: [],
            cost: null,
            resolved: ['contact_uid' => $found['uid'], 'field_uid' => (string) $definition->uid, 'value' => (string) $args['value']],
            confirmLabel: 'Save',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $contact = $this->contactOrRefuse($context, (string) $resolved['contact_uid']);
        $definition = $this->byUid($context, (string) $resolved['field_uid']);

        return ['current' => CustomFieldValue::query()->where('contact_id', $contact->id)->where('definition_id', $definition->id)->value('updated_at')?->toIso8601String()];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $contact = $this->contactOrRefuse($context, (string) $resolved['contact_uid']);
        $definition = $this->byUid($context, (string) $resolved['field_uid']);

        try {
            $this->values->set($context->business, $contact, $definition, $resolved['value']);
        } catch (\App\Library\CustomFields\CustomFieldRuleException $e) {
            throw new AssistantActionRefused('value_refused', $e->getMessage());
        }

        return new ActionOutcome('The field was saved.', $this->url($context, 'customer.workspaces.businesses.people.show', [$contact->uid]));
    }

    private function definitionNamed(AssistantContext $context, string $label): CustomFieldDefinition
    {
        $all = $this->fields->forBusiness($context->business);

        return $all->first(fn ($d): bool => mb_strtolower((string) $d->label) === mb_strtolower(trim($label)))
            ?? throw new AssistantMissingInformation(["I couldn't find a field called \"{$label}\". Which field?"], $all->pluck('label')->take(8)->all());
    }

    private function byUid(AssistantContext $context, string $uid): CustomFieldDefinition
    {
        return $this->fields->findByUid($context->business, $uid) ?? throw new AssistantActionRefused('field_gone', 'That field no longer exists.');
    }
}
