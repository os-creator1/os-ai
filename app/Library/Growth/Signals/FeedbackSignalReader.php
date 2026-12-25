<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Models\Business;
use App\Models\GbpPublishItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Google reviews waiting for a reply, read from the reply drafts the existing
 * Google publishing queue keeps (one per unanswered review). No Google call and
 * no review text: only counts and star ratings.
 */
final class FeedbackSignalReader extends SignalReader
{
    public function domain(): string
    {
        return 'feedback';
    }

    public function feature(): ?PlatformFeature
    {
        return PlatformFeature::GoogleBusinessProfileModule;
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $query = DB::table('gbp_publish_items')
            ->where('business_id', $business->id)
            ->where('kind', GbpPublishItem::KIND_REVIEW_REPLY);

        $facts->population('unanswered_reviews', (clone $query)->count());

        $waiting = (clone $query)->where('status', GbpPublishItem::STATUS_DRAFT)->limit(self::ROW_CAP)->pluck('review_rating');

        if ($waiting->isNotEmpty()) {
            $facts->put('unanswered_reviews', 0, [
                'count' => $waiting->count(),
                'low_rated' => $waiting->filter(fn ($r) => $r !== null && (int) $r <= 3)->count(),
                'uids' => [],
            ]);
        }
    }
}
