<?php

namespace App\Library\SiteLeads;

use App\Library\CustomFields\FormFieldMapping;
use App\Library\Forms\Exceptions\FormStaleVersionException;
use App\Library\Forms\FormManager;
use App\Models\Business;
use App\Models\CustomFieldDefinition;
use App\Models\Form;
use App\Models\FormVersion;

/**
 * Brings a site's existing "Website quote request" form up to the standard inquiry questions (SiteLeadFieldCatalog),
 * so every answer the site posts is accepted and saved to its CRM field.
 *
 * The form keeps its identity (id, uid, deployments, the site link, every automation trigger that names it) and its
 * owner's changes: the repair only
 *   - adds the "Save answer to" mapping to a standard question that has none, when the field can hold that question's
 *     answer type, and
 *   - appends, as optional, any standard question the form does not have.
 * A question the owner already mapped, renamed, re-typed or made required is left exactly as it is, and so is every
 * question that is not a standard one.
 *
 * The change is written through FormManager::update, i.e. as a NEW immutable version; submissions already recorded
 * keep pointing at the version they were answered against. An already-repaired form produces the same content hash,
 * so repeating the repair writes nothing.
 */
final class SiteLeadFormRepairer
{
    /** An owner edit can land between planning and writing; re-plan on top of it this many times at most. */
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly SiteLeadFieldMapper $mapper,
        private readonly FormManager $forms,
    ) {
    }

    /**
     * The standard questions for a NEW form, each mapped to this business's matching contact field (created when the
     * business has none).
     *
     * @return list<array<string, mixed>>
     */
    public function standardFields(Business $business): array
    {
        $mappings = $this->mapper->resolve($business, true);
        $used = [];

        return array_map(function (array $question) use ($mappings, &$used): array {
            $uid = $this->usableUid($mappings[$question['key']] ?? null, $question['type'], $used);

            if ($uid !== null) {
                $question['custom_field_uid'] = $uid;
                $used[] = $uid;
            }

            return $question;
        }, SiteLeadFieldCatalog::formFields());
    }

    /**
     * What the repair would change, without writing anything (a dry run never creates custom fields either).
     *
     * @return array{changes: list<string>, conflicts: list<string>, fields: list<array<string, mixed>>, mappings: array<string, array<string, mixed>>}
     */
    public function plan(Business $business, Form $form, bool $createFields = false): array
    {
        $version = $this->currentVersion($form);
        $mappings = $this->mapper->resolve($business, $createFields);
        $fields = array_values(array_filter($version->fields ?? [], 'is_array'));
        $byKey = [];

        foreach ($fields as $index => $field) {
            $byKey[(string) ($field['key'] ?? '')] = $index;
        }

        $usedUids = array_filter(array_map(fn (array $f) => $f['custom_field_uid'] ?? null, $fields));
        $firstPage = (string) ($fields[0]['page'] ?? (($version->pages[0]['key'] ?? null) ?: 'page_1'));
        $changes = [];
        $conflicts = [];

        foreach (SiteLeadFieldCatalog::FIELDS as $standard) {
            $key = $standard['key'];
            $mapping = $mappings[$key] ?? null;

            if (! isset($byKey[$key])) {
                $question = SiteLeadFieldCatalog::formFields()[array_search($key, SiteLeadFieldCatalog::keys(), true)];
                $question['page'] = $firstPage;
                $uid = $this->usableUid($mapping, $standard['type'], $usedUids);

                if ($uid !== null) {
                    $question['custom_field_uid'] = $uid;
                    $usedUids[] = $uid;
                }

                $fields[] = $question;
                $changes[] = 'add question "'.$standard['label'].'"'.$this->destination($mapping, $uid);

                continue;
            }

            $index = $byKey[$key];
            $question = $fields[$index];

            if (! isset($standard['crm']) || ! empty($question['custom_field_uid'])) {
                continue;
            }

            $uid = $this->usableUid($mapping, (string) ($question['type'] ?? ''), $usedUids);

            if ($uid !== null) {
                $fields[$index]['custom_field_uid'] = $uid;
                $usedUids[] = $uid;
                $changes[] = 'save "'.($question['label'] ?? $key).'" to contact field'.$this->destination($mapping, $uid);
            } elseif ($mapping !== null && $mapping['status'] === SiteLeadFieldMapper::TO_CREATE
                && in_array((string) $mapping['type'], FormFieldMapping::compatibleTypes((string) ($question['type'] ?? '')), true)) {
                // Dry run: applying creates the field and maps the question to it.
                $changes[] = 'save "'.($question['label'] ?? $key).'" to contact field'.$this->destination($mapping, null);
            } elseif ($mapping !== null) {
                $conflicts[] = '"'.($question['label'] ?? $key).'": '.$this->why($mapping, (string) ($question['type'] ?? ''), $usedUids);
            }
        }

        return ['changes' => $changes, 'conflicts' => $conflicts, 'fields' => $fields, 'mappings' => $mappings, 'version' => $version];
    }

    /**
     * Apply the repair: creates any missing standard custom field, then writes a new form version if anything changed.
     *
     * @return array{changes: list<string>, conflicts: list<string>, version_written: bool, mappings: array<string, array<string, mixed>>}
     */
    public function apply(Business $business, Form $form): array
    {
        // The repair runs on live traffic, so an owner may save the form at the same moment. It is planned from the
        // form's CURRENT version and written only on top of exactly that version and content (FormManager's stale
        // guard, under the form lock): an owner edit in between is never overwritten, and the repair is re-planned on
        // top of it instead.
        for ($attempt = 1; ; $attempt++) {
            $form = $form->fresh() ?? $form;
            $plan = $this->plan($business, $form, true);

            if ($plan['changes'] === []) {
                return ['changes' => [], 'conflicts' => $plan['conflicts'], 'version_written' => false, 'mappings' => $plan['mappings']];
            }

            /** @var FormVersion $version */
            $version = $plan['version'];

            try {
                $updated = $this->forms->update($business, $form, [
                    'name' => $form->name,
                    'intro' => $version->intro,
                    'submit_label' => $version->submit_label,
                    'success_message' => $version->success_message,
                    'pages' => $version->pages ?? [],
                    'fields' => $plan['fields'],
                    'create_opportunity' => (bool) $version->create_opportunity,
                    'opportunity_pipeline_id' => $version->opportunity_pipeline_id,
                    'design' => $version->design,
                ], null, (int) $version->version, (string) $version->content_hash);
            } catch (FormStaleVersionException $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }

                continue;
            }

            return ['changes' => $plan['changes'], 'conflicts' => $plan['conflicts'], 'version_written' => (int) $updated->current_version !== (int) $version->version, 'mappings' => $plan['mappings']];
        }
    }

    /**
     * Where each standard answer of a form with these questions is saved: the field its question is mapped to (the
     * owner's own choice included), or, in a dry run, the standard field that applying would create.
     *
     * @param  list<array<string, mixed>>  $fields  the form's questions (as plan() returns them, or a version's)
     * @param  array<string, array<string, mixed>>  $mappings  SiteLeadFieldMapper::resolve()
     * @return array<string, array{definition: CustomFieldDefinition, pending?: bool}|array{reason: string}>
     */
    public function destinations(Business $business, array $fields, array $mappings): array
    {
        $out = [];

        foreach (SiteLeadFieldCatalog::FIELDS as $standard) {
            if (! isset($standard['crm'])) {
                continue;
            }

            $key = $standard['key'];
            $question = collect($fields)->first(fn (array $f) => ($f['key'] ?? null) === $key);
            $mapping = $mappings[$key] ?? null;
            $uid = $question['custom_field_uid'] ?? null;

            if (is_string($uid) && $uid !== '') {
                $definition = CustomFieldDefinition::query()->where('business_id', $business->id)
                    ->where('entity', CustomFieldDefinition::ENTITY_CONTACT)->where('uid', $uid)->first();
                $out[$key] = match (true) {
                    $definition === null => ['reason' => 'its contact field no longer exists'],
                    $definition->isArchived() => ['reason' => 'its contact field "'.$definition->label.'" is archived'],
                    default => ['definition' => $definition],
                };
            } elseif ($mapping !== null && $mapping['status'] === SiteLeadFieldMapper::TO_CREATE) {
                $out[$key] = ['definition' => (new CustomFieldDefinition)->forceFill([
                    'business_id' => $business->id, 'entity' => CustomFieldDefinition::ENTITY_CONTACT,
                    'label' => $mapping['label'], 'key' => $mapping['key'], 'type' => $mapping['type'], 'options' => null,
                ]), 'pending' => true];
            } else {
                $out[$key] = ['reason' => $mapping['reason'] ?? 'no compatible contact field'];
            }
        }

        return $out;
    }

    private function currentVersion(Form $form): FormVersion
    {
        return FormVersion::query()->where('form_id', $form->id)->where('version', $form->current_version)->firstOrFail();
    }

    /** @param list<string> $usedUids */
    private function usableUid(?array $mapping, string $questionType, array $usedUids): ?string
    {
        if ($mapping === null || ! in_array($mapping['status'], [SiteLeadFieldMapper::REUSED, SiteLeadFieldMapper::CREATED], true)) {
            return null;
        }

        if (! in_array((string) $mapping['type'], FormFieldMapping::compatibleTypes($questionType), true) || in_array($mapping['uid'], $usedUids, true)) {
            return null;
        }

        return (string) $mapping['uid'];
    }

    private function destination(?array $mapping, ?string $uid): string
    {
        if ($mapping === null) {
            return '';
        }

        if ($uid === null) {
            return $mapping['status'] === SiteLeadFieldMapper::TO_CREATE
                ? ', saved to new contact field "'.$mapping['label'].'" ({{contact.'.$mapping['key'].'}})'
                : ' (kept on the submission only: '.($mapping['reason'] ?? 'no compatible contact field').')';
        }

        return ' "'.$mapping['label'].'" ({{contact.'.$mapping['key'].'}}, '.($mapping['status'] === SiteLeadFieldMapper::CREATED ? 'created' : 'existing').')';
    }

    /** @param list<string> $usedUids */
    private function why(array $mapping, string $questionType, array $usedUids): string
    {
        if ($mapping['status'] === SiteLeadFieldMapper::TO_CREATE) {
            return 'will be saved to new contact field "'.$mapping['label'].'" when applied';
        }

        if ($mapping['status'] === SiteLeadFieldMapper::CONFLICT) {
            return 'not saved to a contact field: '.$mapping['reason'].' (answers stay on each submission)';
        }

        if (in_array($mapping['uid'], $usedUids, true)) {
            return 'contact field "'.$mapping['label'].'" is already filled by another question on this form';
        }

        return 'the question\'s answer type ('.$questionType.') cannot be saved to "'.$mapping['label'].'" ('.$mapping['type'].')';
    }
}
