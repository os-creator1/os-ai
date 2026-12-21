<?php

namespace App\Library\SiteLeads;

/**
 * The ONE list of inquiry questions a MotionGrove-hosted static site may post to /site-leads/{key}, and where each
 * answer is kept in the business's CRM.
 *
 * Every site's quote form posts a subset of these names (sites/<key>/tools/build.py). The "Website quote request"
 * form provisioned for the site holds all of them, so a field a page does not show is simply never answered, and a
 * field a page does show always has somewhere to go:
 *
 *   identity  name, phone, email      the Contact itself (FormSubmissionService)
 *   crm       a Contact custom field  found by its stable business-scoped key, or by its label, and created when the
 *                                     business has neither (SiteLeadFieldMapper). The form question then carries the
 *                                     field's uid as its explicit "Save answer to" mapping (FormFieldMapping).
 *   none      source_page, other_answers   kept on the submission only
 *
 * The submission always keeps every answer as posted, whether or not a CRM field could take it.
 *
 * Keys are stable: they are the posted names, the form question keys and the base of the custom field key, so a
 * site, its form and its business's merge fields ({{contact.event_date}}) all agree. Service and event type, and
 * venue and booth placement, are separate questions with separate fields and are never mixed.
 */
final class SiteLeadFieldCatalog
{
    /** Answers posted under names no field has are kept here as "name: value" lines, so nothing is ever dropped. */
    public const OTHER_ANSWERS = 'other_answers';

    public const SOURCE_PAGE = 'source_page';

    /**
     * key, label and form answer type of each question, and its CRM destination: the custom field's label (whose
     * derived key is the merge field), the type a new field gets, and the existing field types that may take it.
     *
     * @var list<array{key: string, label: string, type: string, required?: bool, contact_name?: bool, crm?: array{label: string, create: string, accepts: list<string>, aliases?: list<string>}}>
     */
    public const FIELDS = [
        ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'contact_name' => true],
        ['key' => 'phone', 'label' => 'Phone', 'type' => 'phone', 'required' => true],
        ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => false],
        ['key' => 'event_date', 'label' => 'Event date', 'type' => 'date',
            'crm' => ['label' => 'Event date', 'create' => 'date', 'accepts' => ['date']]],
        ['key' => 'event_type', 'label' => 'Event type', 'type' => 'text',
            'crm' => ['label' => 'Event type', 'create' => 'text', 'accepts' => ['text', 'select']]],
        ['key' => 'guests', 'label' => 'Guest count', 'type' => 'text',
            'crm' => ['label' => 'Guest count', 'create' => 'text', 'accepts' => ['number', 'text'], 'aliases' => ['Guests', 'Number of guests', 'Estimated guest count']]],
        ['key' => 'venue', 'label' => 'Venue or event location', 'type' => 'text',
            'crm' => ['label' => 'Venue', 'create' => 'text', 'accepts' => ['text'], 'aliases' => ['Venue name', 'Event venue']]],
        ['key' => 'city', 'label' => 'Event city', 'type' => 'text',
            'crm' => ['label' => 'Event city', 'create' => 'text', 'accepts' => ['text'], 'aliases' => ['Event location']]],
        ['key' => 'booth_location', 'label' => 'Booth location at venue', 'type' => 'text',
            'crm' => ['label' => 'Booth location', 'create' => 'text', 'accepts' => ['text'], 'aliases' => ['Booth location at venue', 'Booth placement']]],
        ['key' => 'start_time', 'label' => 'Booth start time', 'type' => 'text',
            'crm' => ['label' => 'Start time', 'create' => 'text', 'accepts' => ['text'], 'aliases' => ['Booth start time', 'Event start time']]],
        ['key' => 'service', 'label' => 'Booth or service', 'type' => 'text',
            'crm' => ['label' => 'Service requested', 'create' => 'text', 'accepts' => ['text', 'select'], 'aliases' => ['Service', 'Booth', 'Package']]],
        ['key' => 'message', 'label' => 'Message', 'type' => 'textarea',
            'crm' => ['label' => 'Inquiry message', 'create' => 'long_text', 'accepts' => ['long_text', 'text']]],
        ['key' => self::SOURCE_PAGE, 'label' => 'Sent from page', 'type' => 'text', 'required' => false],
        ['key' => self::OTHER_ANSWERS, 'label' => 'Other answers', 'type' => 'textarea', 'required' => false],
    ];

    /** Keys that are the Contact's own identity, not custom fields. */
    public const IDENTITY = ['name', 'phone', 'email'];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_column(self::FIELDS, 'key');
    }

    /** @return array{key: string, label: string, type: string}|null */
    public static function field(string $key): ?array
    {
        foreach (self::FIELDS as $field) {
            if ($field['key'] === $key) {
                return $field;
            }
        }

        return null;
    }

    /**
     * The form questions as FormManager takes them (no CRM details; mappings are added by SiteLeadFieldMapper).
     *
     * @return list<array<string, mixed>>
     */
    public static function formFields(): array
    {
        return array_map(static function (array $field): array {
            unset($field['crm']);
            $field['required'] ??= false;

            return $field;
        }, self::FIELDS);
    }
}
