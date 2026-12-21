<?php

namespace App\Library\SiteLeads;

use App\Library\CustomFields\CustomFieldDefinitionManager;
use App\Library\CustomFields\CustomFieldRuleException;
use App\Library\CustomFields\FormFieldMapping;
use App\Models\Business;
use App\Models\CustomFieldDefinition;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Finds, for ONE business, the Contact custom field each standard inquiry answer (SiteLeadFieldCatalog) is saved to.
 *
 * Matching uses only this business's own definitions, in this order, and never guesses across types:
 *   1. the field whose stable key is the standard one (`event_date`, `guest_count`, ...);
 *   2. otherwise a field whose label is the standard label or one of its listed aliases (case-insensitive).
 * A match is used only when it is active and of a type that can hold the answer. An archived or incompatible match is a
 * CONFLICT: it is reported, left exactly as it is, and no look-alike duplicate is created beside it; the answer still
 * stays on the submission. When nothing matches, the standard field is created (only when $create is true).
 *
 * The business's own fields, labels, types, options and order are never edited.
 */
final class SiteLeadFieldMapper
{
    public const REUSED = 'reused';

    public const CREATED = 'created';

    /** Dry run: nothing matches and the field would be created. */
    public const TO_CREATE = 'to_create';

    public const CONFLICT = 'conflict';

    public function __construct(private readonly CustomFieldDefinitionManager $definitions)
    {
    }

    /**
     * @return array<string, array{status: string, uid: ?string, label: string, key: ?string, type: ?string, reason: ?string}> by standard field key
     */
    public function resolve(Business $business, bool $create): array
    {
        $all = $this->definitions->forBusiness($business, true);
        $result = [];

        foreach (SiteLeadFieldCatalog::FIELDS as $field) {
            if (! isset($field['crm'])) {
                continue;
            }

            $crm = $field['crm'];
            $match = $this->match($all, $crm);

            if ($match !== null) {
                $result[$field['key']] = $this->judge($match, $field);

                continue;
            }

            if (! $create) {
                $result[$field['key']] = ['status' => self::TO_CREATE, 'uid' => null, 'label' => $crm['label'], 'key' => self::baseKey($crm['label']), 'type' => $crm['create'], 'reason' => null];

                continue;
            }

            try {
                $created = $this->definitions->create($business, $crm['label'], $crm['create']);
                $all->push($created);
                $result[$field['key']] = ['status' => self::CREATED, 'uid' => (string) $created->uid, 'label' => (string) $created->label, 'key' => (string) $created->key, 'type' => (string) $created->type, 'reason' => null];
            } catch (CustomFieldRuleException $e) {
                // e.g. the business is at its custom field limit, or the label is taken by an archived field.
                $result[$field['key']] = ['status' => self::CONFLICT, 'uid' => null, 'label' => $crm['label'], 'key' => null, 'type' => null, 'reason' => $e->getMessage()];
            }
        }

        return $result;
    }

    /** The key CustomFieldDefinitionManager derives from a label, before any de-duplicating suffix. */
    public static function baseKey(string $label): string
    {
        return Str::of(Str::ascii($label))->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->toString();
    }

    /**
     * @param Collection<int, CustomFieldDefinition> $all
     * @param array{label: string, aliases?: list<string>} $crm
     */
    private function match(Collection $all, array $crm): ?CustomFieldDefinition
    {
        $key = self::baseKey($crm['label']);
        $byKey = $all->first(fn (CustomFieldDefinition $d) => $d->key === $key);

        if ($byKey !== null) {
            return $byKey;
        }

        $labels = array_map('mb_strtolower', array_merge([$crm['label']], $crm['aliases'] ?? []));

        // An active field before an archived one with the same label.
        return $all->sortBy(fn (CustomFieldDefinition $d) => $d->isArchived() ? 1 : 0)
            ->first(fn (CustomFieldDefinition $d) => in_array(mb_strtolower(trim((string) $d->label)), $labels, true));
    }

    /** @param array{key: string, type: string, crm: array{accepts: list<string>}} $field */
    private function judge(CustomFieldDefinition $definition, array $field): array
    {
        $row = ['uid' => (string) $definition->uid, 'label' => (string) $definition->label, 'key' => (string) $definition->key, 'type' => (string) $definition->type];

        if ($definition->isArchived()) {
            return ['status' => self::CONFLICT, 'reason' => 'the field "'.$definition->label.'" is archived'] + $row;
        }

        if (! in_array($definition->type, $field['crm']['accepts'], true)
            || ! in_array($definition->type, FormFieldMapping::compatibleTypes($field['type']), true)) {
            return ['status' => self::CONFLICT, 'reason' => 'the field "'.$definition->label.'" is a '.$definition->type.' field, which cannot hold this answer'] + $row;
        }

        return ['status' => self::REUSED, 'reason' => null] + $row;
    }
}
