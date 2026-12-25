<?php

namespace App\Library\GuidedSetup\Configure;

use App\Library\Catalog\CatalogItemManager;
use App\Library\Crm\TagManager;
use App\Library\Crm\Templates\BusinessTemplate;
use App\Library\Crm\Templates\BusinessTemplateApplier;
use App\Library\Crm\Templates\PipelineBlueprint;
use App\Library\Crm\Templates\StageBlueprint;
use App\Library\CustomFields\CustomFieldDefinitionManager;
use App\Library\GuidedSetup\Playbooks\Playbook;
use App\Library\GuidedSetup\SuggestionStore;
use App\Models\Business;
use App\Models\CatalogItem;
use App\Models\ContactGroups;
use App\Models\CrmPipeline;
use App\Models\GuidedSetupSession;
use App\Models\Tag;
use App\Models\User;

/** Packages, contact groups, custom fields, tags and the sales pipeline, each created once and never overwritten. */
final class CrmSetup
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly SuggestionStore $suggestions,
        private readonly CatalogItemManager $catalog,
        private readonly CustomFieldDefinitionManager $fields,
        private readonly TagManager $tags,
        private readonly BusinessTemplateApplier $templates,
    ) {
    }

    public function packages(User $actor, GuidedSetupSession $session, Business $business): array
    {
        $created = $kept = $otherCurrency = 0;
        $symbols = ['$' => ['USD', 'CAD', 'AUD', 'NZD', 'MXN', 'SGD', 'HKD'], '£' => ['GBP'], '€' => ['EUR']];

        foreach ($this->suggestions->accepted($session, 'package') as $row) {
            $value = $row->value;
            $name = mb_substr(trim((string) $value['name']), 0, 100);
            $price = isset($value['price_minor']) ? (int) $value['price_minor'] : null;
            $symbol = $value['symbol'] ?? null;

            // A "£" price is never silently filed as dollars: the package is added without a price instead.
            if ($price !== null && $symbol !== null && isset($symbols[$symbol]) && ! in_array($business->currency_code, $symbols[$symbol], true)) {
                $price = null;
                $otherCurrency++;
            }

            $description = trim((string) ($value['description'] ?? ''));

            if (! empty($value['from'])) {
                $description = trim('Starting price. '.$description);
            }

            $isNew = $this->ledger->once($business, $session, 'package', $row->item_key,
                fn () => CatalogItem::query()->where('business_id', $business->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first(),
                fn () => $this->catalog->create($business, [
                    'type' => 'package',
                    'name' => $name,
                    'description' => $description === '' ? null : mb_substr($description, 0, 1000),
                    'price_minor' => $price,
                    'currency_code' => $price === null ? null : $business->currency_code,
                ], (int) $actor->id));
            $isNew ? $created++ : $kept++;
        }

        $result = StepResult::counted($created, $kept, 'package', 'No packages yet. You can add them under Packages & Products.');

        if ($otherCurrency > 0) {
            $result['detail'] .= " {$otherCurrency} listed in another currency than {$business->currency_code} were added without a price.";
        }

        return $result;
    }

    public function contactGroups(GuidedSetupSession $session, Business $business, Playbook $playbook): array
    {
        $created = $kept = 0;

        foreach ($playbook->groups as $name) {
            $isNew = $this->ledger->once($business, $session, 'contact_group', mb_strtolower($name),
                fn () => ContactGroups::query()->where('business_id', $business->id)->where('name', $name)->first(),
                fn () => ContactGroups::create(['customer_id' => $business->customer_id, 'business_id' => $business->id, 'name' => $name, 'status' => true]));
            $isNew ? $created++ : $kept++;
        }

        return StepResult::counted($created, $kept, 'contact group', 'No contact groups for this kind of business.');
    }

    public function customFields(GuidedSetupSession $session, Business $business, Playbook $playbook): array
    {
        $created = $kept = 0;

        foreach ($playbook->fields as $field) {
            $isNew = $this->ledger->once($business, $session, 'custom_field', mb_strtolower($field['label']),
                fn () => $this->fields->forBusiness($business, true)->first(fn ($d) => mb_strtolower($d->label) === mb_strtolower($field['label'])),
                fn () => $this->fields->create($business, $field['label'], $field['type'], $field['options'] ?? null));
            $isNew ? $created++ : $kept++;
        }

        return StepResult::counted($created, $kept, 'custom field', 'No custom fields for this kind of business.');
    }

    public function tags(GuidedSetupSession $session, Business $business, Playbook $playbook): array
    {
        $created = $kept = 0;

        foreach ($playbook->tags as $name) {
            $isNew = $this->ledger->once($business, $session, 'tag', mb_strtolower($name),
                fn () => Tag::query()->where('business_id', $business->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first(),
                fn () => $this->tags->createTag($business, $name));
            $isNew ? $created++ : $kept++;
        }

        return StepResult::counted($created, $kept, 'tag', 'No tags for this kind of business.');
    }

    /** A pipeline is only added to a Business that has none: an owner's own sales process is left alone. */
    public function pipeline(User $actor, GuidedSetupSession $session, Business $business, Playbook $playbook): array
    {
        // Made or seen once: one the owner has since removed is not brought back.
        if ($this->ledger->has($business, 'pipeline', 'sales')) {
            return StepResult::make(StepResult::KEPT, 'Your sales pipeline was left as it is.', 0, 1);
        }

        if (CrmPipeline::query()->forBusiness($business)->exists()) {
            $this->ledger->record($business, $session, 'pipeline', 'sales');

            return StepResult::make(StepResult::KEPT, 'You already have a sales pipeline, so it was left as it is.', 0, 1);
        }

        $stages = array_map(fn (array $s) => new StageBlueprint($s[0], $s[1] ?? null), $playbook->stages);
        $template = new BusinessTemplate('guided_'.$playbook->key, 1, $playbook->label, [new PipelineBlueprint('sales', $playbook->pipeline, $stages)]);
        $made = $this->templates->applyPipelines($business, $template, (int) $actor->id);

        if ($made === []) {
            return StepResult::make(StepResult::KEPT, 'Your sales pipeline is already there.', 0, 1);
        }

        $this->ledger->record($business, $session, 'pipeline', 'sales', $made[0]);

        return StepResult::make(StepResult::CREATED, "Sales pipeline \"{$playbook->pipeline}\" with ".count($stages).' stages.', 1);
    }
}
