<?php

namespace App\Library\LocalSeo;

use App\Enums\Calendar\AppointmentStatus;
use App\Models\Business;
use App\Models\BusinessEventFollowUp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Local SEO "After every event" — finds events that have just FINISHED and records one follow-up for each.
 *
 * Two objective sources, never a judgement about how the event went (Google's review policy forbids choosing whom to ask
 * by sentiment):
 *
 *   appointment   an appointment whose status is Completed, resolved within the look-back window;
 *   opportunity   a WON deal whose Contact's event date (a date custom field whose key or label says "event date") falls
 *                 inside the window and is already in the past in the Business's own timezone.
 *
 * The venue and its city come from the Contact's own custom fields ("Venue", "Venue city" / "Event city"), else an
 * appointment's custom meeting location. Nothing is guessed; the owner confirms or fills them on the follow-up.
 *
 * Idempotent: UNIQUE (business_id, source_type, source_id). Bounded: at most SCAN_LIMIT rows per source per run.
 */
final class EventFollowUpDetector
{
    public const LOOKBACK_DAYS = 14;

    private const SCAN_LIMIT = 300;

    /** @return int follow-ups created */
    public function sync(Business $business, ?Carbon $now = null): int
    {
        $now ??= now();
        $tz = $this->timezone($business);
        $today = $now->copy()->setTimezone($tz)->startOfDay();
        $from = $today->copy()->subDays(self::LOOKBACK_DAYS);

        $facts = new ContactEventFacts($business);
        $created = 0;

        foreach ($this->completedAppointments($business, $now) as $row) {
            $venue = $facts->venueFor($row->contact_id === null ? null : (int) $row->contact_id);
            $venueName = $venue['name'] ?? ($row->meeting_location_type === 'custom' ? $this->clean($row->meeting_location_custom, 160) : null);

            $created += $this->record($business, [
                'business_location_id' => $row->business_location_id,
                'contact_id' => $row->contact_id,
                'source_type' => BusinessEventFollowUp::SOURCE_APPOINTMENT,
                'source_id' => $row->id,
                'event_date' => Carbon::parse($row->start_at)->setTimezone($tz)->toDateString(),
                'venue_name' => $venueName,
                'venue_city' => $venue['city'] ?? null,
            ]);
        }

        foreach ($this->wonDealsWithPastEventDate($business, $facts, $from, $today) as $row) {
            $venue = $facts->venueFor((int) $row->contact_id);

            $created += $this->record($business, [
                'business_location_id' => $row->location_id,
                'contact_id' => $row->contact_id,
                'source_type' => BusinessEventFollowUp::SOURCE_OPPORTUNITY,
                'source_id' => $row->id,
                'event_date' => $row->event_date,
                'venue_name' => $venue['name'] ?? null,
                'venue_city' => $venue['city'] ?? null,
            ]);
        }

        return $created;
    }

    private function record(Business $business, array $attributes): int
    {
        $exists = BusinessEventFollowUp::query()
            ->where('business_id', $business->id)
            ->where('source_type', $attributes['source_type'])
            ->where('source_id', $attributes['source_id'])
            ->exists();

        if ($exists) {
            return 0;
        }

        try {
            BusinessEventFollowUp::query()->create($attributes + [
                'business_id' => $business->id,
                'status' => BusinessEventFollowUp::STATUS_PENDING,
            ]);
        } catch (UniqueConstraintViolationException) {
            return 0; // a concurrent run recorded it first
        }

        return 1;
    }

    private function completedAppointments(Business $business, Carbon $now): iterable
    {
        return DB::table('appointments as a')
            ->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
            ->where('l.business_id', $business->id)
            ->where('a.status', AppointmentStatus::Completed->value)
            ->where('a.start_at', '<=', $now)
            ->where(fn ($q) => $q->where('a.resolved_at', '>=', $now->copy()->subDays(self::LOOKBACK_DAYS))
                ->orWhere(fn ($q) => $q->whereNull('a.resolved_at')->where('a.start_at', '>=', $now->copy()->subDays(self::LOOKBACK_DAYS))))
            ->orderBy('a.id')
            ->limit(self::SCAN_LIMIT)
            ->get(['a.id', 'a.contact_id', 'a.start_at', 'a.business_location_id', 'a.meeting_location_type', 'a.meeting_location_custom']);
    }

    private function wonDealsWithPastEventDate(Business $business, ContactEventFacts $facts, Carbon $from, Carbon $today): iterable
    {
        $definitionIds = $facts->eventDateDefinitionIds();

        if ($definitionIds === []) {
            return [];
        }

        return DB::table('crm_opportunities as o')
            ->join('custom_field_values as v', function ($join) use ($business, $definitionIds) {
                $join->on('v.contact_id', '=', 'o.contact_id')
                    ->where('v.business_id', '=', $business->id)
                    ->whereIn('v.definition_id', $definitionIds);
            })
            ->where('o.business_id', $business->id)
            ->where('o.status', 'won')
            ->whereNotNull('o.contact_id')
            ->whereNotNull('v.value_date')
            ->where('v.value_date', '>=', $from->toDateString())
            ->where('v.value_date', '<', $today->toDateString())
            ->orderBy('o.id')
            ->limit(self::SCAN_LIMIT)
            ->get(['o.id', 'o.contact_id', 'o.location_id', 'v.value_date as event_date']);
    }

    private function timezone(Business $business): string
    {
        $tz = trim((string) $business->timezone);

        return in_array($tz, timezone_identifiers_list(), true) ? $tz : (string) config('app.timezone', 'UTC');
    }

    private function clean(mixed $value, int $max): ?string
    {
        $value = trim(strip_tags((string) $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
