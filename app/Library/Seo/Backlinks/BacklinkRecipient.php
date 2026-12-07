<?php

namespace App\Library\Seo\Backlinks;

use App\Library\BusinessEmail\BusinessEmailContactResolver;
use App\Models\Business;
use App\Models\Contacts;
use App\Models\SeoBacklinkVenue;
use Illuminate\Support\Facades\DB;

/** Who the request goes to, and HOW that is known. Only a stored Contact with one valid address counts; never guessed. */
final class BacklinkRecipient
{
    public function __construct(private readonly BusinessEmailContactResolver $emails)
    {
    }

    /** @return array{email: ?string, contact_id: ?int, label: ?string, source: ?string, first_name: ?string} */
    public function forVenue(Business $business, SeoBacklinkVenue $venue): array
    {
        $none = ['email' => null, 'contact_id' => null, 'label' => null, 'source' => null, 'first_name' => null];

        if ($venue->contact_id === null) {
            return $none;
        }

        $contact = Contacts::query()->where('business_id', $business->id)->find($venue->contact_id);

        // A Location-bound contact is only the recipient of a record at that same Location (never a shared or other one's).
        if ($contact === null || ($contact->location_id !== null && (int) $contact->location_id !== (int) $venue->location_id)) {
            return $none;
        }

        $email = $this->emails->singleAddressFor($contact);

        if ($email === null) {
            return $none;
        }

        $first = $this->field($contact, 'FIRST_NAME');
        $last = $this->field($contact, 'LAST_NAME');
        $name = trim(($first ?? '') . ' ' . ($last ?? ''));
        $how = $venue->url_origin === 'owner' ? 'contact you added' : 'saved contact in Contacts';

        return [
            'email' => $email,
            'contact_id' => (int) $contact->id,
            'label' => ($name !== '' ? $name . ' · ' : '') . $email . ' · ' . $how,
            'source' => $venue->url_origin === 'owner' ? 'owner' : 'contact',
            'first_name' => $first,
        ];
    }

    private function field(Contacts $contact, string $tag): ?string
    {
        $value = DB::table('contacts_custom_field as v')
            ->join('contact_group_fields as f', 'f.id', '=', 'v.field_id')
            ->where('v.contact_id', $contact->id)
            ->where('f.tag', $tag)
            ->value('v.value');

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
