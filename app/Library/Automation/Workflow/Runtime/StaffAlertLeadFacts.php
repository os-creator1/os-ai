<?php

namespace App\Library\Automation\Workflow\Runtime;

use App\Library\CustomFields\CustomFieldRuleException;
use App\Library\CustomFields\CustomFieldValueCodec;
use App\Library\SiteLeads\SiteLeadFieldCatalog;
use App\Library\SiteLeads\SiteLeadFieldMapper;
use App\Models\AutomationEnrollment;
use App\Models\Business;
use App\Models\Contacts;
use App\Models\CustomFieldDefinition;
use App\Models\FormSubmission;
use App\Models\FormVersion;
use Carbon\Carbon;
use Throwable;

/**
 * The lead details a "Notify your team" alert adds below the owner's own message.
 *
 * Event details come from the inquiry that started the journey (the form submission, or the one that created the
 * deal), so a repeat customer's alert shows THIS event, never one left on the contact from an earlier inquiry. With no
 * such inquiry (a contact created by hand, a tag added...) they come from the contact's own fields, as before.
 *
 * A detail the owner's message already shows is not added again: one whose merge field the message uses, or whose
 * value already appears in the rendered message. Empty details are omitted; nothing is invented.
 */
final class StaffAlertLeadFacts
{
    /** Display label => standard question key (SiteLeadFieldCatalog), in the order they are listed. */
    public const EVENT = [
        'Event type' => 'event_type',
        'Event date' => 'event_date',
        'Guest count' => 'guests',
        'Venue' => 'venue',
        'City' => 'city',
        'Booth location' => 'booth_location',
        'Service' => 'service',
        'Start time' => 'start_time',
    ];

    public function __construct(
        private readonly SiteLeadFieldMapper $mapper,
        private readonly AutomationMergeContextFactory $contexts,
    ) {
    }

    /**
     * @return array{identity: list<array{0: string, 1: string}>, event: list<array{0: string, 1: string}>, message: ?string, other: ?string}
     */
    public function for(AutomationEnrollment $enrollment, Business $business, Contacts $contact, string $template, string $rendered): array
    {
        $submission = $this->contexts->for($enrollment, $business, $contact)?->submission;
        $questions = collect($submission !== null ? (FormVersion::query()->whereKey($submission->form_version_id)->value('fields') ?? []) : [])
            ->filter(fn ($question) => is_array($question) && isset($question['key']))->keyBy('key');
        $keys = $this->definitionKeys($business);
        $render = fn (string $token): string => trim(ContactMergeFields::renderForEnrollment($token, $contact, $enrollment, $business));

        $facts = ['identity' => [], 'event' => [], 'message' => null, 'other' => null];

        foreach ([
            'Name' => ['{{contact.full_name}}', ['full_name']],
            'Phone' => ['{{contact.phone}}', ['phone']],
            'Email' => ['{{contact.email}}', ['email']],
        ] as $label => [$token, $tokenKeys]) {
            $value = $render($token);

            if ($value !== '' && ! $this->shown($template, $rendered, $render, $tokenKeys, $value, $label === 'Phone', true)) {
                $facts['identity'][] = [$label, $value];
            }
        }

        foreach (self::EVENT + ['Additional message' => 'message'] as $label => $key) {
            $value = $this->value($key, $submission, $questions->get($key), $business, $keys, $render);

            if ($value === '' || $this->shown($template, $rendered, $render, array_unique([$keys[$key] ?? $key, SiteLeadFieldMapper::baseKey((string) (SiteLeadFieldCatalog::field($key)['crm']['label'] ?? $key)), $key]), $value)) {
                continue;
            }

            if ($key === 'message') {
                $facts['message'] = $value;
            } else {
                $facts['event'][] = [$label, $value];
            }
        }

        $other = $submission !== null ? trim((string) (((array) $submission->values)[SiteLeadFieldCatalog::OTHER_ANSWERS] ?? '')) : '';
        $facts['other'] = $other !== '' && mb_stripos($rendered, $other) === false ? $other : null;

        return $facts;
    }

    /**
     * The inquiry's own answer when its form asked the question (blank means "not given": never another event's
     * value); otherwise the contact's field through its merge token.
     */
    private function value(string $key, ?FormSubmission $submission, ?array $question, Business $business, array $keys, callable $render): string
    {
        if ($submission === null || $question === null) {
            return $render('{{contact.'.($keys[$key] ?? $key).'}}');
        }

        $raw = ((array) $submission->values)[$key] ?? null;

        if (CustomFieldValueCodec::isBlank($raw) || ! is_scalar($raw)) {
            return '';
        }

        $uid = $question['custom_field_uid'] ?? null;
        $definition = is_string($uid) ? CustomFieldDefinition::query()->where('business_id', $business->id)->where('uid', $uid)->first() : null;

        if ($definition !== null) {
            try {
                return trim(CustomFieldValueCodec::display($definition, CustomFieldValueCodec::normalize($definition, $raw), $business));
            } catch (CustomFieldRuleException) {
                // the field could not take it: show what the customer wrote
            }
        }

        $raw = trim((string) $raw);

        if (($question['type'] ?? null) === 'date' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            try {
                return Carbon::createFromFormat('!Y-m-d', $raw)->format('j M Y');
            } catch (Throwable) {
                return $raw;
            }
        }

        return $raw;
    }

    /**
     * Already in the owner's message: its template uses the detail's merge field, or the rendered text contains the
     * value (a phone compared on its digits; a short everyday value only by its merge field, to avoid false matches).
     *
     * @param  list<string>  $tokenKeys  contact.<key> merge fields that show this detail
     */
    private function shown(string $template, string $rendered, callable $render, array $tokenKeys, string $value, bool $phone = false, bool $identity = false): bool
    {
        // The merge field hides the detail only when it rendered this very value: a field the inquiry's question is
        // not mapped to shows the contact's stored value (or nothing), and the inquiry's own answer must still appear.
        foreach ($tokenKeys as $key) {
            if (preg_match('/\{\{\s*contact\.'.preg_quote($key, '/').'\s*\}\}/i', $template) === 1
                && $this->same($render('{{contact.'.$key.'}}'), $value, $phone)) {
                return true;
            }
        }

        if ($phone) {
            $digits = preg_replace('/\D/', '', $value) ?? '';
            $tail = substr($digits, -10);

            return strlen($tail) >= 7 && str_contains(preg_replace('/\D/', '', $rendered) ?? '', $tail);
        }

        // A short everyday word ("Wedding") in the owner's sentence is not the detail itself; a name, an address, a
        // date or a longer answer is.
        $distinctive = mb_strlen($value) >= 10 || (mb_strlen($value) >= 5 && preg_match('/[\d@]/', $value) === 1) || ($identity && mb_strlen($value) >= 5);

        return $distinctive && mb_stripos($rendered, $value) !== false;
    }

    /** The rendered merge field is the detail itself (a phone compared on its last ten digits). */
    private function same(string $rendered, string $value, bool $phone): bool
    {
        if ($phone) {
            $digits = fn (string $v): string => substr(preg_replace('/\D/', '', $v) ?? '', -10);

            return $digits($rendered) !== '' && $digits($rendered) === $digits($value);
        }

        return $rendered !== '' && mb_strtolower(trim($rendered)) === mb_strtolower(trim($value));
    }

    /**
     * The business's own merge-field key for each standard detail (e.g. a reused "Guests" field is {{contact.guests}}).
     *
     * @return array<string, string>
     */
    private function definitionKeys(Business $business): array
    {
        $keys = [];

        foreach ($this->mapper->resolve($business, false) as $standard => $mapping) {
            if ($mapping['key'] !== null) {
                $keys[$standard] = $mapping['key'];
            }
        }

        return $keys;
    }
}
