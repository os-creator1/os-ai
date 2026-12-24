<?php

declare(strict_types=1);

namespace App\Library\Insights\Events;

use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Bounded reads shared by the event figures and the event recommendations. */
final class EventRecords
{
    private const CAP = 2000;

    /** Booked (won) events from today through $days ahead. */
    public function upcoming(Business $business, CarbonImmutable $now, int $days): Collection
    {
        $today = $now->setTimezone($business->timezone ?: config('app.timezone'))->toDateString();

        return DB::table('crm_opportunities')->where('business_id', $business->id)->where('status', 'won')
            ->where('event_date', '>=', $today)->where('event_date', '<=', CarbonImmutable::parse($today)->addDays($days)->toDateString())
            ->orderBy('event_date')->limit(self::CAP)
            ->get(['id', 'uid', 'title', 'contact_id', 'event_date', 'value_minor', 'currency_code', 'location_id']);
    }

    /**
     * Which upcoming events have no venue. Null when this Business does not
     * record venues at all (no venue field and no appointment with an address),
     * because then every event would look incomplete.
     */
    public function missingVenue(Business $business, Collection $events): ?Collection
    {
        $keys = array_map('strval', (array) config('business_insights.events.venue_field_keys', []));
        $definitions = DB::table('custom_field_definitions')->where('business_id', $business->id)->whereIn('key', $keys)->pluck('id');
        $usesAddresses = DB::table('appointments as a')->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
            ->where('l.business_id', $business->id)->whereNotNull('a.location_address')->where('a.location_address', '!=', '')->exists();

        if ($definitions->isEmpty() && ! $usesAddresses) {
            return null;
        }

        $contacts = $events->pluck('contact_id')->filter()->unique()->all();
        $withField = DB::table('custom_field_values')->where('business_id', $business->id)->whereIn('definition_id', $definitions->all())
            ->whereIn('contact_id', $contacts)->whereNotNull('value_text')->where('value_text', '!=', '')->pluck('contact_id')->flip();
        $withAddress = DB::table('appointments')->whereIn('crm_opportunity_id', $events->pluck('id')->all())
            ->whereNotNull('location_address')->where('location_address', '!=', '')->pluck('crm_opportunity_id')->flip();

        return $events->reject(fn ($e) => $withField->has($e->contact_id) || $withAddress->has($e->id))->values();
    }

    /**
     * Upcoming events whose customer has no successful payment. Null when the
     * Business takes no payments through MotionGrove.
     */
    public function withoutPayment(Business $business, Collection $events): ?Collection
    {
        if (! DB::table('business_document_payments')->where('business_id', $business->id)->where('status', 'succeeded')->exists()) {
            return null;
        }

        $paid = DB::table('business_documents as d')
            ->join('business_document_payments as p', 'p.business_document_id', '=', 'd.id')
            ->where('d.business_id', $business->id)->where('p.status', 'succeeded')
            ->where(fn ($q) => $q->whereIn('d.crm_opportunity_id', $events->pluck('id')->all())
                ->orWhereIn('d.contact_id', $events->pluck('contact_id')->filter()->all()))
            ->get(['d.crm_opportunity_id', 'd.contact_id']);
        $deals = $paid->pluck('crm_opportunity_id')->filter()->flip();
        $contacts = $paid->pluck('contact_id')->filter()->flip();

        return $events->reject(fn ($e) => $deals->has($e->id) || $contacts->has($e->contact_id))->values();
    }

    /** Upcoming events with a proposal or contract sent and still unsigned. */
    public function unsignedContract(Business $business, Collection $events): Collection
    {
        $unsigned = DB::table('business_documents')->where('business_id', $business->id)->where('status', 'sent')->where('requires_signature', true)
            ->where(fn ($q) => $q->whereIn('crm_opportunity_id', $events->pluck('id')->all())
                ->orWhereIn('contact_id', $events->pluck('contact_id')->filter()->all()))
            ->get(['crm_opportunity_id', 'contact_id']);
        $deals = $unsigned->pluck('crm_opportunity_id')->filter()->flip();
        $contacts = $unsigned->pluck('contact_id')->filter()->flip();

        return $events->filter(fn ($e) => $deals->has($e->id) || $contacts->has($e->contact_id))->values();
    }
}
