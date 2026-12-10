<?php

namespace App\Jobs\LocalSeo;

use App\Enums\Business\BusinessStatus;
use App\Jobs\Base;
use App\Library\LocalSeo\AutoReviewRequester;
use App\Library\LocalSeo\EventFollowUpDetector;
use App\Library\Mobile\MobileRecipients;
use App\Library\Mobile\Push\MobilePushSender;
use App\Models\Business;
use App\Models\BusinessEventFollowUp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Local SEO "After every event" — the hourly tick.
 *
 *   1. find newly finished events for every Business that has a source of them (completed appointments, or won deals with
 *      an event-date field) and record a follow-up each (idempotent);
 *   2. tell the owner's phone once per new follow-up (push dedupe key = follow-up uid);
 *   3. schedule automatic review requests for Businesses that turned them on;
 *   4. send the requests that are due.
 *
 * Each Business is processed in its own try/catch: one Business's bad data can never stop another's follow-ups.
 */
class ProcessLocalSeoEvents extends Base
{
    public int $timeout = 300;

    private const MAX_BUSINESSES = 2000;

    public function handle(EventFollowUpDetector $detector, AutoReviewRequester $requester, MobileRecipients $recipients, MobilePushSender $push): void
    {
        foreach ($this->candidateBusinessIds() as $businessId) {
            $business = Business::query()->find($businessId);

            if ($business === null || ($business->status instanceof BusinessStatus ? $business->status !== BusinessStatus::Active : (string) $business->status !== BusinessStatus::Active->value)) {
                continue;
            }

            try {
                $detector->sync($business);
                $this->notifyOwner($business, $recipients, $push);
                $requester->schedule($business);
            } catch (Throwable $e) {
                Log::warning('local_seo_events_business_failed', ['business_id' => $business->id, 'exception' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        $requester->sendDue();
    }

    /** @return array<int, int> */
    private function candidateBusinessIds(): array
    {
        $since = now()->subDays(EventFollowUpDetector::LOOKBACK_DAYS + 1);

        $fromAppointments = DB::table('appointments as a')
            ->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
            ->where('a.status', 'completed')
            ->where(fn ($q) => $q->where('a.resolved_at', '>=', $since)->orWhere('a.start_at', '>=', $since))
            ->distinct()->limit(self::MAX_BUSINESSES)->pluck('l.business_id');

        $fromDeals = DB::table('custom_field_definitions')
            ->where('entity', 'contact')->whereNull('archived_at')->whereIn('type', ['date', 'datetime'])
            ->where(fn ($q) => $q->where('key', 'like', '%event%date%')->orWhere('label', 'like', '%event%date%'))
            ->distinct()->limit(self::MAX_BUSINESSES)->pluck('business_id');

        $withSettings = DB::table('business_local_seo_settings')->where('auto_review_requests', true)
            ->limit(self::MAX_BUSINESSES)->pluck('business_id');

        return $fromAppointments->merge($fromDeals)->merge($withSettings)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function notifyOwner(Business $business, MobileRecipients $recipients, MobilePushSender $push): void
    {
        $owner = User::query()->find($business->customer_id);

        BusinessEventFollowUp::query()
            ->where('business_id', $business->id)
            ->where('status', BusinessEventFollowUp::STATUS_PENDING)
            ->whereNull('owner_notified_at')
            ->orderBy('id')
            ->limit(20)
            ->get()
            ->each(function (BusinessEventFollowUp $followUp) use ($business, $owner, $recipients, $push) {
                // Mark first: a push is a nudge, never worth sending twice.
                $followUp->update(['owner_notified_at' => now()]);

                if ($owner === null || ! $owner->status) {
                    return;
                }

                try {
                    $push->sendEventFollowUp($recipients->pushDevicesFor($owner), 'event_followup:'.$followUp->uid, (string) $business->uid, (string) $followUp->uid);
                } catch (Throwable $e) {
                    Log::warning('local_seo_event_push_failed', ['exception' => $e::class]);
                }
            });
    }
}
