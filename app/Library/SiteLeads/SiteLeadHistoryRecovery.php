<?php

namespace App\Library\SiteLeads;

use App\Library\CustomFields\CustomFieldRuleException;
use App\Library\CustomFields\CustomFieldValueCodec;
use App\Library\CustomFields\CustomFieldValueService;
use App\Models\Business;
use App\Models\Contacts;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\Form;
use App\Models\FormSubmission;
use Illuminate\Support\Facades\DB;

/**
 * Restores a site's EMPTY contact custom fields from the answers its past website inquiries kept.
 *
 * Every submission keeps all its answers, write-once (form_submissions.values), so nothing is lost; before the
 * standard questions were mapped those answers just never reached the contact. This puts them there, under strict
 * rules, and does nothing else:
 *
 *   - It only fills an empty field. A field that already holds a value is never overwritten; a different value is
 *     reported as a conflict.
 *   - The inquiry details of one contact come from ONE submission (their latest), as a unit: if any of that
 *     contact's inquiry fields already holds a value different from that submission's, none of its fields is filled,
 *     so details of two different events are never mixed on one contact.
 *   - A contact who sent several inquiries with different details is reported as having several events and is left
 *     alone, unless $useLatest says to take their latest inquiry (what the live system now does with a new inquiry).
 *   - An answer the field cannot hold (say "about 150" for a number field, or a choice the field does not offer) is
 *     reported as skipped; it stays on its submission.
 *   - It writes custom field values only (CustomFieldValueService::set dispatches nothing): no automation, workflow,
 *     SMS, email, call, staff alert, opportunity or contact is created or triggered.
 *
 * Running it again changes nothing: every field it filled now holds the same value as its source.
 */
final class SiteLeadHistoryRecovery
{
    public function __construct(private readonly CustomFieldValueService $values)
    {
    }

    /**
     * @param  array<string, array{definition: CustomFieldDefinition, pending: bool}|array{reason: string}>  $destinations  by standard key
     * @param  array<string, string>  $aliases  the site's field_aliases (posted name => standard key)
     * @return array{submissions: int, contacts: int, no_contact: int, restorable: list<array>, restored: int, unchanged: int, conflicts: list<array>, skipped: list<array>, multiple_events: list<array>}
     */
    public function run(Business $business, Form $form, array $destinations, array $aliases, bool $apply, bool $useLatest): array
    {
        $report = ['submissions' => 0, 'contacts' => 0, 'no_contact' => 0, 'restorable' => [], 'restored' => 0, 'unchanged' => 0, 'conflicts' => [], 'skipped' => [], 'multiple_events' => []];

        $byContact = [];

        FormSubmission::query()
            ->where('business_id', $business->id)
            ->where('form_id', $form->id)
            ->orderBy('id')
            ->each(function (FormSubmission $submission) use (&$report, &$byContact, $aliases): void {
                $report['submissions']++;

                if ($submission->contact_id === null) {
                    $report['no_contact']++;

                    return;
                }

                $byContact[(int) $submission->contact_id][] = ['uid' => (string) $submission->uid, 'at' => (string) $submission->created_at, 'answers' => self::inquiryAnswers((array) $submission->values, $aliases)];
            });

        $report['contacts'] = count($byContact);

        foreach ($byContact as $contactId => $submissions) {
            $contact = Contacts::query()->where('business_id', $business->id)->whereKey($contactId)->first();

            if ($contact === null) {
                $report['no_contact'] += count($submissions);

                continue;
            }

            $latest = end($submissions);
            $distinct = array_unique(array_map(fn (array $s) => json_encode($s['answers']), array_filter($submissions, fn (array $s) => $s['answers'] !== [])));
            $multiple = count($distinct) > 1;

            if ($apply && (! $multiple || $useLatest)) {
                // Decided and written under the contact's lock, so a live inquiry arriving meanwhile is never overwritten.
                $outcome = DB::transaction(function () use ($business, $contact, $latest, $destinations): array {
                    Contacts::query()->where('business_id', $business->id)->whereKey($contact->id)->lockForUpdate()->first();
                    // The contact's field values too (rows and, through the contact_id index, the gaps where new ones
                    // would go): an owner saving the contact's fields meanwhile waits, so the whole-inquiry conflict
                    // check and the writes see one consistent set of values.
                    CustomFieldValue::query()->where('contact_id', $contact->id)->lockForUpdate()->get(['id']);

                    return $this->restoreContact($business, $contact, $latest, $destinations, true);
                });
            } else {
                $outcome = $this->restoreContact($business, $contact, $latest, $destinations, false);
            }

            if ($multiple && ! $useLatest && $outcome['to_fill'] !== []) {
                // Several different events: which one belongs on the contact is not ours to guess.
                $report['multiple_events'][] = ['contact_id' => $contactId, 'submissions' => count($submissions), 'latest' => $latest['uid']];

                continue;
            }

            $report['unchanged'] += $outcome['unchanged'];
            array_push($report['skipped'], ...$outcome['skipped']);

            if ($outcome['conflicts'] !== []) {
                array_push($report['conflicts'], ...$outcome['conflicts']);

                continue;
            }

            foreach ($outcome['to_fill'] as $fill) {
                $report['restorable'][] = ['contact_id' => $contactId] + $fill;
            }

            $report['restored'] += $outcome['written'];
        }

        return $report;
    }

    /**
     * The submission's answers to the standard inquiry questions that have a CRM field, under their standard keys.
     * A historical answer posted under a site's aliased name (e.g. Big Bang Fotos' event type, once posted as
     * `service`) is read as the question it really answered.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, string>  $aliases
     * @return array<string, string>
     */
    public static function inquiryAnswers(array $values, array $aliases): array
    {
        foreach ($aliases as $from => $to) {
            if (array_key_exists($from, $values) && ! array_key_exists($to, $values)) {
                $values[$to] = $values[$from];
                unset($values[$from]);
            }
        }

        $answers = [];

        foreach (SiteLeadFieldCatalog::FIELDS as $field) {
            $value = $values[$field['key']] ?? null;

            if (isset($field['crm']) && is_scalar($value) && trim((string) $value) !== '') {
                $answers[$field['key']] = trim((string) $value);
            }
        }

        return $answers;
    }

    /**
     * @param  array{uid: string, at: string, answers: array<string, string>}  $source
     * @return array{to_fill: list<array>, conflicts: list<array>, skipped: list<array>, unchanged: int, written: int}
     */
    private function restoreContact(Business $business, Contacts $contact, array $source, array $destinations, bool $write): array
    {
        $out = ['to_fill' => [], 'conflicts' => [], 'skipped' => [], 'unchanged' => 0, 'written' => 0];
        $fills = [];

        foreach ($source['answers'] as $key => $answer) {
            $destination = $destinations[$key] ?? ['reason' => 'no contact field'];
            $label = SiteLeadFieldCatalog::field($key)['label'] ?? $key;

            if (! isset($destination['definition'])) {
                $out['skipped'][] = ['contact_id' => (int) $contact->id, 'submission' => $source['uid'], 'question' => $label, 'value' => $answer, 'reason' => $destination['reason']];

                continue;
            }

            /** @var CustomFieldDefinition $definition */
            $definition = $destination['definition'];

            $current = $definition->exists ? $this->current($business, $contact, $definition) : null;

            try {
                $canonical = CustomFieldValueCodec::normalize($definition, $answer);
            } catch (CustomFieldRuleException $e) {
                // An answer the field cannot hold beside a value the contact already has ("about 150" vs 100): the
                // two cannot be reconciled, so the whole inquiry is left alone rather than filled around it.
                if ($current !== null && ! CustomFieldValueCodec::isBlank($current)) {
                    $out['conflicts'][] = ['contact_id' => (int) $contact->id, 'submission' => $source['uid'], 'field' => (string) $definition->label, 'contact_value' => CustomFieldValueCodec::display($definition, $current, $business), 'submission_value' => $answer];
                } else {
                    $out['skipped'][] = ['contact_id' => (int) $contact->id, 'submission' => $source['uid'], 'question' => $label, 'value' => $answer, 'reason' => $e->getMessage()];
                }

                continue;
            }

            if ($current === null) {
                $fills[] = ['definition' => $definition, 'answer' => $answer, 'row' => ['submission' => $source['uid'], 'field' => (string) $definition->label, 'value' => $answer, 'pending_field' => $destination['pending'] ?? false]];
            } elseif (self::same($current, $canonical)) {
                $out['unchanged']++;
            } else {
                $out['conflicts'][] = ['contact_id' => (int) $contact->id, 'submission' => $source['uid'], 'field' => (string) $definition->label, 'contact_value' => CustomFieldValueCodec::display($definition, $current, $business), 'submission_value' => $answer];
            }
        }

        // A detail the contact already has but this inquiry left unanswered may belong to another event (an old venue,
        // a date the owner typed in): filling the rest around it would mix two events, so it counts as a conflict too.
        if ($fills !== []) {
            foreach ($destinations as $key => $destination) {
                $definition = $destination['definition'] ?? null;

                if (array_key_exists($key, $source['answers']) || ! $definition instanceof CustomFieldDefinition || ! $definition->exists) {
                    continue;
                }

                $current = $this->current($business, $contact, $definition);

                if ($current !== null && ! CustomFieldValueCodec::isBlank($current)) {
                    $out['conflicts'][] = ['contact_id' => (int) $contact->id, 'submission' => $source['uid'], 'field' => (string) $definition->label, 'contact_value' => CustomFieldValueCodec::display($definition, $current, $business), 'submission_value' => '(not answered)'];
                }
            }
        }

        $out['to_fill'] = array_column($fills, 'row');

        // One event per contact: a single differing field leaves the whole inquiry unrestored.
        if (! $write || $out['conflicts'] !== []) {
            return $out;
        }

        foreach ($fills as $fill) {
            if ($fill['definition']->exists && ! $fill['definition']->isArchived()) {
                $this->values->set($business, $contact, $fill['definition'], $fill['answer']);
                $out['written']++;
            }
        }

        return $out;
    }

    private function current(Business $business, Contacts $contact, CustomFieldDefinition $definition): mixed
    {
        $row = CustomFieldValue::query()
            ->where('business_id', $business->id)
            ->where('contact_id', $contact->id)
            ->where('definition_id', $definition->id)
            ->first();

        return $row === null ? null : CustomFieldValueCodec::fromRow($definition->fieldType(), $row);
    }

    private static function same(mixed $a, mixed $b): bool
    {
        $norm = fn (mixed $v) => is_array($v) ? json_encode($v) : mb_strtolower(trim((string) (is_bool($v) ? (int) $v : $v)));

        return $norm($a) === $norm($b);
    }
}
