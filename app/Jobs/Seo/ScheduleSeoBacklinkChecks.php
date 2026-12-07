<?php

namespace App\Jobs\Seo;

use App\Jobs\Base;
use Illuminate\Support\Facades\DB;

/**
 * SEO Backlinks — the hourly tick. It only QUEUES a per-Business check for a Business that has something due, so one slow
 * venue site can never hold up another Business. It fetches nothing itself.
 *
 * A Business is "due" when one of its non-blocked venues or pages is due, OR when it has venue-shaped data that has not been
 * turned into venues yet (a Contact "venue" field, or a completed appointment at a custom location) and has not been
 * synced today. Entitlement and Active status are re-proved by the job itself.
 */
class ScheduleSeoBacklinkChecks extends Base
{
    public int $timeout = 120;

    public function handle(): void
    {
        $due = DB::table('seo_backlink_pages as p')
            ->join('seo_backlink_venues as v', 'v.id', '=', 'p.venue_id')
            ->whereNull('v.suppressed_at')
            ->where(fn ($q) => $q->whereNull('p.next_check_at')->orWhere('p.next_check_at', '<=', now()))
            ->distinct()->limit(500)->pluck('p.business_id');

        $dueVenues = DB::table('seo_backlink_venues')
            ->whereNull('suppressed_at')->whereNotNull('website_url')
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->distinct()->limit(500)->pluck('business_id');

        // Once a day (03:xx), look for venue-shaped data that has not been turned into venues yet.
        $unsynced = now()->hour !== 3 ? collect() : DB::table('custom_field_definitions as d')
            ->where('d.entity', 'contact')->whereNull('d.archived_at')
            ->where(fn ($q) => $q->where('d.key', 'like', '%venue%')->orWhere('d.label', 'like', '%venue%'))
            ->whereNotIn('d.business_id', DB::table('seo_backlink_venues')->where('updated_at', '>=', now()->subDay())->select('business_id'))
            ->distinct()->limit(500)->pluck('d.business_id');

        $unsyncedMeetings = now()->hour !== 3 ? collect() : DB::table('appointments as a')
            ->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
            ->where('a.status', 'completed')->where('a.meeting_location_type', 'custom')->whereNotNull('a.meeting_location_custom')
            ->whereNotIn('l.business_id', DB::table('seo_backlink_venues')->where('updated_at', '>=', now()->subDay())->select('business_id'))
            ->distinct()->limit(500)->pluck('l.business_id');

        $due->merge($dueVenues)->merge($unsynced)->merge($unsyncedMeetings)->unique()->each(
            fn ($businessId) => dispatch(new RunSeoBacklinkCheckJob((int) $businessId)),
        );
    }
}
