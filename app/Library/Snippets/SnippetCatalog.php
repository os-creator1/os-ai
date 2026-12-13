<?php

namespace App\Library\Snippets;

/**
 * The variables a snippet (or an automation message step) may use.
 *
 * ONLY variables the resolver can actually read are listed. Each flat token
 * ("{{contact_first_name}}") maps to the engine that reads it, in
 * SnippetRenderer — either the canonical MergeFieldResolver
 * ("{{contact.first_name}}") or a fact read from the contact's booking and its
 * payment schedule. A token that is not in this catalog is UNKNOWN and is
 * never sent.
 *
 * Not offered, because nothing in the app can read them for a contact yet:
 * the secure payment link (its access token is stored hashed and cannot be
 * recovered), a package name, a booking link and the sending user's name.
 */
final class SnippetCatalog
{
    public const GROUP_CONTACT = 'contact';

    public const GROUP_EVENT = 'event';

    public const GROUP_PAYMENTS = 'payments';

    public const GROUP_BUSINESS = 'business';

    /** token key => [group, label, canonical merge token or null when read from booking facts] */
    private const VARIABLES = [
        'contact_first_name' => [self::GROUP_CONTACT, 'First name', 'contact.first_name'],
        'contact_name' => [self::GROUP_CONTACT, 'Full name', 'contact.full_name'],
        'contact_email' => [self::GROUP_CONTACT, 'Email', 'contact.email'],
        'contact_phone' => [self::GROUP_CONTACT, 'Phone', 'contact.phone'],
        'event_date' => [self::GROUP_EVENT, 'Event date', null],
        'event_time' => [self::GROUP_EVENT, 'Event time', null],
        'event_type' => [self::GROUP_EVENT, 'Event type', null],
        'event_location' => [self::GROUP_EVENT, 'Location', null],
        'deposit_amount' => [self::GROUP_PAYMENTS, 'Deposit amount', null],
        'balance_due' => [self::GROUP_PAYMENTS, 'Balance due', null],
        'business_name' => [self::GROUP_BUSINESS, 'Business name', 'business.name'],
        'business_phone' => [self::GROUP_BUSINESS, 'Business phone', 'business.phone'],
        'review_link' => [self::GROUP_BUSINESS, 'Review link', 'business.review_link'],
    ];

    private const GROUP_TITLES = [
        self::GROUP_CONTACT => 'Contact',
        self::GROUP_EVENT => 'Event',
        self::GROUP_PAYMENTS => 'Payments',
        self::GROUP_BUSINESS => 'Business',
    ];

    /** Variables whose value comes from the contact's applicable booking. */
    public const BOOKING_KEYS = ['event_date', 'event_time', 'event_type', 'event_location', 'deposit_amount', 'balance_due'];

    public static function has(string $key): bool
    {
        return isset(self::VARIABLES[$key]);
    }

    public static function mergeToken(string $key): ?string
    {
        return self::VARIABLES[$key][2] ?? null;
    }

    public static function label(string $key): string
    {
        return self::VARIABLES[$key][1] ?? $key;
    }

    public static function needsBooking(string $key): bool
    {
        return in_array($key, self::BOOKING_KEYS, true);
    }

    public static function token(string $key): string
    {
        return '{{' . $key . '}}';
    }

    /** @return list<array{group: string, title: string, fields: list<array{key: string, token: string, label: string}>}> */
    public static function groups(): array
    {
        $groups = [];

        foreach (self::GROUP_TITLES as $group => $title) {
            $fields = [];

            foreach (self::VARIABLES as $key => [$g, $label]) {
                if ($g === $group) {
                    $fields[] = ['key' => $key, 'token' => self::token($key), 'label' => $label];
                }
            }

            $groups[] = ['group' => $group, 'title' => $title, 'fields' => $fields];
        }

        return $groups;
    }
}
