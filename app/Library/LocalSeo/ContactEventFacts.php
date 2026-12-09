<?php

namespace App\Library\LocalSeo;

use App\Models\Business;
use Illuminate\Support\Facades\DB;

/**
 * Reads the event facts a Business already keeps on its Contacts as custom fields: the event date, the venue and the
 * venue's city. Fields are recognised by their key or label, the same convention the Backlinks venue finder uses
 * ("Venue", "Event venue", "Venue city", "Event city", "Event date"). Read-only, scoped to one Business.
 */
final class ContactEventFacts
{
    /** @var array<string, array<int, int>> */
    private array $definitions = [];

    public function __construct(private readonly Business $business)
    {
    }

    /** @return array<int, int> definition ids of date fields that hold the event date */
    public function eventDateDefinitionIds(): array
    {
        return $this->definitions['event_date'] ??= $this->definitionIds(
            fn ($q) => $q->whereIn('type', ['date', 'datetime'])
                ->where(fn ($q) => $q->where('key', 'like', '%event%date%')->orWhere('label', 'like', '%event%date%')
                    ->orWhere('key', 'like', '%event_day%')->orWhere('label', 'like', '%date of event%')),
        );
    }

    /** @return array{name?: string, city?: string} */
    public function venueFor(?int $contactId): array
    {
        if ($contactId === null) {
            return [];
        }

        $cityIds = $this->definitions['venue_city'] ??= $this->definitionIds(
            fn ($q) => $q->whereIn('type', ['text', 'long_text'])
                ->where(fn ($q) => $q->where('key', 'like', '%venue%city%')->orWhere('label', 'like', '%venue%city%')
                    ->orWhere('key', 'like', '%event%city%')->orWhere('label', 'like', '%event%city%')),
        );

        $nameIds = $this->definitions['venue_name'] ??= array_values(array_diff($this->definitionIds(
            fn ($q) => $q->whereIn('type', ['text', 'long_text'])
                ->where(fn ($q) => $q->where('key', 'like', '%venue%')->orWhere('label', 'like', '%venue%')),
        ), $cityIds));

        $out = [];

        if (($name = $this->firstText($contactId, $nameIds)) !== null) {
            $out['name'] = mb_substr($name, 0, 160);
        }

        if (($city = $this->firstText($contactId, $cityIds)) !== null) {
            $out['city'] = mb_substr($city, 0, 120);
        }

        return $out;
    }

    /** @return array<int, int> */
    private function definitionIds(callable $constrain): array
    {
        $query = DB::table('custom_field_definitions')
            ->where('business_id', $this->business->id)
            ->where('entity', 'contact')
            ->whereNull('archived_at');

        $constrain($query);

        return array_map('intval', $query->orderBy('id')->pluck('id')->all());
    }

    private function firstText(int $contactId, array $definitionIds): ?string
    {
        if ($definitionIds === []) {
            return null;
        }

        $value = DB::table('custom_field_values')
            ->where('business_id', $this->business->id)
            ->where('contact_id', $contactId)
            ->whereIn('definition_id', $definitionIds)
            ->whereNotNull('value_text')
            ->orderBy('definition_id')
            ->value('value_text');

        $value = trim(strip_tags((string) $value));

        return $value === '' ? null : $value;
    }
}
