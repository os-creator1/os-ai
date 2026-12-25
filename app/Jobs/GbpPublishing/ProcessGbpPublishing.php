<?php

namespace App\Jobs\GbpPublishing;

use App\Enums\GoogleBusinessProfile\GoogleConnectionState;
use App\Jobs\Base;
use App\Jobs\GoogleBusinessProfile\SweepGoogleBusinessProfileRefreshes;
use App\Library\GbpPublishing\GbpPublishDrafter;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\GbpPublishing\GbpPublishingEligibility;
use App\Models\Business;
use App\Models\BusinessGoogleLocation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Google publishing queue's clock (docs/product/GBP-PUBLISHING.md), every 10 minutes:
 *   1. once a day per bound location: draft from the website (photo post, photo uploads) and read recent reviews
 *      to draft replies — drafts only, nothing is sent;
 *   2. send what people approved, paced per profile;
 *   3. drop review text whose window ended.
 *
 * Does nothing while publishing is switched off, and respects the GBP project-wide circuit breaker.
 */
class ProcessGbpPublishing extends Base
{
    /** Drafting and sending share the worker's 120 seconds; what is left over is picked up ten minutes later. */
    public const DRAFT_SECONDS = 40;

    /** Drafting never starts another profile later than this into the run, however long sending took. */
    public const LAST_DRAFT_AT = 75;


    public function handle(GbpPublishDrafter $drafter, GbpPublisher $publisher, GbpPublishingEligibility $eligibility): void
    {
        if (! GbpPublisher::enabled() || (new SweepGoogleBusinessProfileRefreshes())->breakerTripped()) {
            return;
        }

        $started = microtime(true);
        // Send first: what people approved matters more than preparing tomorrow's drafts.
        $publisher->publishDue();
        $stop = min(microtime(true) + self::DRAFT_SECONDS, $started + self::LAST_DRAFT_AT);

        BusinessGoogleLocation::query()
            ->whereHas('connection', fn ($query) => $query->where('state', GoogleConnectionState::Active->value))
            ->where('has_voice_of_merchant', true)
            ->orderBy('id')
            ->chunkById(100, function ($bindings) use ($drafter, $publisher, $eligibility, $stop): bool {
                foreach ($bindings as $binding) {
                    if (microtime(true) >= $stop) {
                        return false;
                    }
                    $this->draftDaily($binding, $drafter, $publisher, $eligibility);
                }

                return true;
            });

        $publisher->purgeReviewText();
    }

    private function draftDaily(BusinessGoogleLocation $binding, GbpPublishDrafter $drafter, GbpPublisher $publisher, GbpPublishingEligibility $eligibility): void
    {
        // add() is atomic: one drafting pass per location per day, across overlapping runs.
        if (! Cache::add('gbp-publishing:drafted:' . $binding->id . ':' . now()->toDateString(), 1, now()->addDay())) {
            return;
        }

        try {
            $business = Business::query()->find($binding->business_id);

            if (! $eligibility->allows($business)) {
                return;
            }

            $drafter->draftFromWebsite($business, $binding);
            $drafter->draftReplies($business, $binding, $publisher->recentReviews($binding));
        } catch (Throwable $exception) {
            Log::warning('GBP drafting failed for one location; continuing with the rest.', [
                'business_google_location_id' => $binding->id,
                'exception' => $exception::class,
            ]);
        }
    }
}
