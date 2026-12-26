<?php

namespace App\Library\GbpPublishing;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Enums\GoogleBusinessProfile\GoogleOperationType;
use App\Exceptions\GoogleBusinessProfile\GoogleBusinessProfileProviderException;
use App\Library\GbpAutopilot\MediaRights;
use App\Library\GbpAutopilot\ReviewTriage;
use App\Library\GbpPublishing\Contracts\GbpPublishingClient;
use App\Library\GoogleBusinessProfile\GoogleBusinessProfileCallBudget;
use App\Library\GoogleBusinessProfile\GoogleBusinessProfileConnectionManager;
use App\Library\GoogleBusinessProfile\GoogleBusinessProfileOperationLedger;
use App\Models\Business;
use App\Models\BusinessGoogleConnection;
use App\Models\BusinessGoogleLocation;
use App\Models\BusinessGoogleOperation;
use App\Models\GbpPublishItem;
use App\Models\Notifications;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The only code that sends queue items to Google (docs/product/GBP-PUBLISHING.md).
 *
 * Google API policy, enforced here:
 *   - prior, specific, express consent: an item is sent only after a person approved THAT item (approve());
 *   - at most `max_items_per_location_per_run` items per profile per run, far under Google's 10 edits/minute;
 *   - writes only when the binding has Voice of Merchant (edits otherwise do not propagate);
 *   - the Business owner is told about every change Google accepted, immediately (Google asks within 48 hours);
 *   - an item whose outcome is unknown (timeout) is never replayed, so nothing is posted twice.
 */
final class GbpPublisher
{
    public function __construct(
        private readonly GbpPublishingClient $client,
        private readonly GoogleBusinessProfileConnectionManager $connections,
        private readonly GoogleBusinessProfileOperationLedger $ledger,
        private readonly GoogleBusinessProfileCallBudget $budget,
        private readonly GbpPublishingEligibility $eligibility,
    ) {
    }

    public static function enabled(): bool
    {
        return (bool) config('google_business_profile.publishing.enabled');
    }

    /**
     * Per-item consent. Only drafts of this Business move; anything else is ignored.
     *
     * @param  list<string>  $uids
     * @return array{approved: int, refused: list<string>} refused = uids whose text is empty or too long
     */
    public function approve(User $user, Business $business, array $uids, ?Carbon $now = null): array
    {
        $now ??= now();
        $approved = 0;
        $refused = [];

        foreach ($this->drafts($business, $uids) as $item) {
            if (! self::sendable($item)) {
                $refused[] = $item->uid;

                continue;
            }

            $approved += GbpPublishItem::query()->whereKey($item->id)->where('status', GbpPublishItem::STATUS_DRAFT)->update([
                'status' => GbpPublishItem::STATUS_APPROVED,
                'approved_by_user_id' => $user->id,
                'approved_at' => $now,
                'failure_reason' => null,
                'updated_at' => $now,
            ]);
        }

        return ['approved' => $approved, 'refused' => $refused];
    }

    /** @param  list<string>  $uids */
    public function reject(Business $business, array $uids): int
    {
        $ids = $this->drafts($business, $uids)->pluck('id')->all();

        return $ids === [] ? 0 : GbpPublishItem::query()->whereIn('id', $ids)->where('status', GbpPublishItem::STATUS_DRAFT)
            ->update(['status' => GbpPublishItem::STATUS_REJECTED, 'updated_at' => now()]);
    }

    /** Text a post or a reply would carry is present and within Google's limits; a photo needs its asset. */
    public static function sendable(GbpPublishItem $item): bool
    {
        $body = trim((string) $item->body);

        return match ($item->kind) {
            GbpPublishItem::KIND_POST => $body !== '' && mb_strlen($body) <= GbpPublishItem::POST_MAX_CHARS && ($item->website_asset_id !== null || $item->topic_type !== 'STANDARD'),
            GbpPublishItem::KIND_REVIEW_REPLY => $body !== '' && strlen($body) <= GbpPublishItem::REPLY_MAX_BYTES && $item->review_resource_name !== null,
            GbpPublishItem::KIND_PHOTO => $item->website_asset_id !== null,
            default => false,
        };
    }

    /**
     * Reads the newest reviews of one bound location (a read, budget-accounted like every Google call).
     *
     * @return list<GbpReview>
     */
    public function recentReviews(BusinessGoogleLocation $binding, int $pageSize = 20): array
    {
        [$connection, $location] = $this->writable($binding);

        if ($connection === null || $location === null) {
            return [];
        }

        $operation = $this->ledger->open((int) $binding->business_id, GoogleOperationType::GbpReviewsRead, null, (int) $binding->id, 'Reading recent reviews', ['reviews.list', $location]);

        try {
            $reviews = $this->budget->withinOperation($connection, $operation, fn (): array => $this->client->recentReviews(
                $this->connections->accessTokenFor($connection), $location, $pageSize));
        } catch (GoogleBusinessProfileProviderException $exception) {
            $this->ledger->fail($operation, $exception, 'Reading recent reviews');

            return [];
        }

        $this->ledger->succeed($operation, 'Read ' . count($reviews) . ' reviews');

        return $reviews;
    }

    /** One run stops here so the worker's 120 second timeout never kills it between sending and recording. */
    // Reserve 80 seconds for a token refresh and three photo requests at 20s each, plus bookkeeping.
    public const RUN_SECONDS = 30;

    public const RUN_PROFILES = 200;

    private const CURSOR = 'gbp-publishing:cursor';

    /** @return int items Google accepted in this run */
    public function publishDue(?Carbon $now = null, ?int $seconds = null): int
    {
        $stop = microtime(true) + ($seconds ?? self::RUN_SECONDS);
        // A run that died mid-send: Google may or may not have it, so it is surfaced for a person and never replayed.
        GbpPublishItem::query()->where('status', GbpPublishItem::STATUS_SENDING)->where('updated_at', '<', ($now ?? now())->copy()->subHour())
            ->update(['status' => GbpPublishItem::STATUS_FAILED, 'failure_reason' => 'outcome_unknown', 'updated_at' => $now ?? now()]);

        if (! self::enabled()) {
            return 0;
        }

        $now ??= now();
        $published = 0;

        // Profiles are taken in turn, starting after the last one reached, so none waits behind profiles that are
        // held, paused or unwritable.
        $due = fn () => GbpPublishItem::query()->where('status', GbpPublishItem::STATUS_APPROVED)
            ->distinct()->orderBy('business_google_location_id');
        $after = (int) Cache::get(self::CURSOR, 0);
        $bindingIds = $due()->where('business_google_location_id', '>', $after)->limit(self::RUN_PROFILES)->pluck('business_google_location_id');
        if ($bindingIds->count() < self::RUN_PROFILES) {
            $bindingIds = $bindingIds->concat($due()->where('business_google_location_id', '<=', $after)
                ->limit(self::RUN_PROFILES - $bindingIds->count())->pluck('business_google_location_id'));
        }
        foreach ($bindingIds as $bindingId) {
            if (microtime(true) >= $stop) {
                break;
            }
            Cache::put(self::CURSOR, (int) $bindingId, now()->addDay());
            $binding = BusinessGoogleLocation::query()->find($bindingId);

            if ($binding === null) {
                continue;
            }

            try {
                $published += $this->publishForBinding($binding, $now, $stop);
            } catch (Throwable $exception) {
                Log::warning('GBP publishing failed for one location; continuing with the rest.', [
                    'business_google_location_id' => $binding->id,
                    'exception' => $exception::class,
                ]);
            }
        }

        return $published;
    }

    /** Drops review text kept for approvers once its window ends. */
    public function purgeReviewText(?Carbon $now = null): int
    {
        return GbpPublishItem::query()->whereNotNull('review_excerpt')->where('review_text_expires_at', '<=', $now ?? now())
            ->update(['review_excerpt' => null, 'updated_at' => now()]);
    }

    private function publishForBinding(BusinessGoogleLocation $binding, Carbon $now, float $stop): int
    {
        // The managing agency's emergency or client pause holds approved items in the queue.
        $owner = Business::query()->find($binding->business_id);
        if ($owner !== null && app(\App\Library\AgencySeo\AgencySeoContext::class)->businessPaused($owner)) {
            return 0;
        }

        [$connection, $location] = $this->writable($binding);

        if ($connection === null || $location === null || ! $this->eligibility->allows(Business::query()->find($binding->business_id))) {
            GbpPublishItem::query()->where('business_google_location_id', $binding->id)->where('status', GbpPublishItem::STATUS_APPROVED)
                ->update(['failure_reason' => 'waiting_for_google', 'updated_at' => $now]);

            return 0;
        }

        $items = GbpPublishItem::query()->where('business_google_location_id', $binding->id)
            ->where('status', GbpPublishItem::STATUS_APPROVED)->orderBy('approved_at')->orderBy('id')->get()
            // Held items are left out before the run's share is cut, so they cannot keep later ones waiting.
            ->lazy()->filter(fn (GbpPublishItem $item): bool => $owner === null || app(\App\Library\AgencySeo\AgencySeoContext::class)->maySend($item, $owner))
            ->take($this->perRun());

        $token = null;
        $published = 0;
        $reviews = null;

        foreach ($items as $item) {
            // Never start a send that the worker's timeout could cut off; the rest goes next run.
            if (microtime(true) >= $stop) {
                break;
            }
            // A reply replaces whatever is there, so a review someone has since answered on Google is left alone.
            if ($item->kind === GbpPublishItem::KIND_REVIEW_REPLY) {
                $reviews ??= collect($this->recentReviews($binding, 50))->keyBy('resourceName');
                $current = $reviews->get((string) $item->review_resource_name);
                if ($current?->hasReply) {
                    GbpPublishItem::query()->whereKey($item->id)->where('status', GbpPublishItem::STATUS_APPROVED)
                        ->update(['status' => GbpPublishItem::STATUS_REJECTED, 'failure_reason' => 'already_replied', 'updated_at' => $now]);

                    continue;
                }
                // Nobody is watching an Autopilot reply go out, so it is only sent over a review we can see is unanswered.
                if ($current === null && $owner !== null && app(\App\Library\AgencySeo\AgencySeoContext::class)->autopilotApproved($item, $owner)) {
                    GbpPublishItem::query()->whereKey($item->id)->update(['failure_reason' => 'review_not_seen', 'updated_at' => $now]);

                    continue;
                }
            }
            // Fetching reviews can consume the rest of the window.
            if (microtime(true) >= $stop) {
                break;
            }
            // Claim: a concurrent run cannot send the same item.
            if (GbpPublishItem::query()->whereKey($item->id)->where('status', GbpPublishItem::STATUS_APPROVED)
                ->update(['status' => GbpPublishItem::STATUS_SENDING, 'updated_at' => $now]) !== 1) {
                continue;
            }

            $type = match ($item->kind) {
                GbpPublishItem::KIND_POST => GoogleOperationType::GbpPostPublished,
                GbpPublishItem::KIND_PHOTO => GoogleOperationType::GbpPhotoUploaded,
                default => GoogleOperationType::GbpReviewReplyPublished,
            };
            $operation = $this->ledger->open((int) $binding->business_id, $type, $item->approved_by_user_id, (int) $binding->id,
                'Publishing ' . $item->kind, [$type->value, $location, (string) $item->uid]);

            try {
                $resource = $this->budget->withinOperation($connection, $operation, function () use ($connection, $location, $item, &$token): string {
                    $token ??= $this->connections->accessTokenFor($connection);

                    return $this->send($token, $location, $item);
                });
            } catch (GoogleBusinessProfileProviderException $exception) {
                $this->ledger->fail($operation, $exception, 'Publishing ' . $item->kind);
                // Transient, or the connection was revoked (the owner reconnects): the item keeps its approval and waits.
                $retry = $exception->isDeferrable() || $exception->isRevocation()
                    || $exception->classification === BusinessGoogleOperation::FAILURE_PROVIDER_UNAVAILABLE;
                GbpPublishItem::query()->whereKey($item->id)->update([
                    // An approval withdrawn while it was being sent is not restored: it returns to draft.
                    'status' => ! $retry ? GbpPublishItem::STATUS_FAILED
                        : (GbpPublishItem::query()->whereKey($item->id)->value('approved_at') === null ? GbpPublishItem::STATUS_DRAFT : GbpPublishItem::STATUS_APPROVED),
                    'failure_reason' => $exception->isAmbiguous() ? 'outcome_unknown' : $exception->classification,
                    'updated_at' => $now,
                ]);

                if ($retry) {
                    break; // the rest of this profile waits for the next run
                }

                continue;
            } catch (GbpItemNotSendable $exception) {
                $this->ledger->failLocally($operation, 'not_sendable', 'Publishing ' . $item->kind);
                GbpPublishItem::query()->whereKey($item->id)->update([
                    'status' => GbpPublishItem::STATUS_FAILED, 'failure_reason' => $exception->getMessage(), 'updated_at' => $now,
                ]);

                continue;
            }

            $this->ledger->succeed($operation, 'Published ' . $item->kind, $resource === '' ? null : mb_substr($resource, 0, 255));
            GbpPublishItem::query()->whereKey($item->id)->update([
                'status' => GbpPublishItem::STATUS_PUBLISHED,
                'google_resource_name' => $resource === '' ? null : mb_substr($resource, 0, 255),
                'failure_reason' => null,
                'published_at' => $now,
                'review_excerpt' => null,
                'updated_at' => $now,
            ]);
            $this->notifyOwner($binding, $item, $now);
            $published++;
        }

        return $published;
    }

    /** @throws GbpItemNotSendable|GoogleBusinessProfileProviderException */
    private function send(string $token, string $location, GbpPublishItem $item): string
    {
        if (! self::sendable($item)) {
            throw new GbpItemNotSendable('not_sendable');
        }

        if ($item->kind === GbpPublishItem::KIND_REVIEW_REPLY) {
            if (! str_starts_with((string) $item->review_resource_name, $location . '/reviews/')) {
                throw new GbpItemNotSendable('review_not_on_location');
            }

            if ($item->review_excerpt !== null && ReviewTriage::leaks((string) $item->body, (string) $item->review_excerpt)) {
                throw new GbpItemNotSendable('reveals_private_data');
            }

            $this->client->replyToReview($token, (string) $item->review_resource_name, trim((string) $item->body));

            return '';
        }

        $asset = $item->asset;
        $offer = $item->topic_type === 'STANDARD' ? null : ['topic' => $item->topic_type] + (array) $item->event;

        if ($item->kind === GbpPublishItem::KIND_POST && $offer !== null && $item->website_asset_id === null) {
            return $this->client->createPost($token, $location, trim((string) $item->body), $item->cta_type, $item->cta_url, null, $offer);
        }

        if ($asset !== null && in_array((int) $asset->id, MediaRights::excluded((int) $item->business_id), true)) {
            throw new GbpItemNotSendable('photo_excluded');
        }

        if ($asset === null || $asset->first_published_at === null || (int) $asset->website?->business_id !== (int) $item->business_id) {
            throw new GbpItemNotSendable('photo_unavailable');
        }

        if ($item->kind === GbpPublishItem::KIND_POST) {
            $url = $asset->url();

            if (! str_starts_with(strtolower($url), 'https://')) {
                throw new GbpItemNotSendable('photo_not_https');
            }

            return $this->client->createPost($token, $location, trim((string) $item->body), $item->cta_type, $item->cta_url, $url, $offer);
        }

        $bytes = Storage::disk($asset->disk ?: 'public')->get($asset->path);

        if (! is_string($bytes) || $bytes === '') {
            throw new GbpItemNotSendable('photo_unavailable');
        }

        // The same picture under another file name is still the same picture.
        $hash = hash('sha256', $bytes);
        if (GbpPublishItem::query()->where('business_google_location_id', $item->business_google_location_id)->where('kind', GbpPublishItem::KIND_PHOTO)
            ->where('content_hash', $hash)->where('status', GbpPublishItem::STATUS_PUBLISHED)->whereKeyNot($item->id)->exists()) {
            throw new GbpItemNotSendable('duplicate_photo');
        }
        GbpPublishItem::query()->whereKey($item->id)->update(['content_hash' => $hash]);

        return $this->client->uploadPhoto($token, $location, $bytes, (string) $asset->mime_type, (string) ($item->media_category ?? 'ADDITIONAL'));
    }

    /**
     * A binding Google will accept edits for: an active Business Profile connection, a verified location with Voice of
     * Merchant, and a v4 parent name we can build safely.
     *
     * @return array{0: ?BusinessGoogleConnection, 1: ?string}
     */
    private function writable(BusinessGoogleLocation $binding): array
    {
        $connection = BusinessGoogleConnection::query()->where('product', GoogleConnectionProduct::BusinessProfile->value)
            ->find($binding->business_google_connection_id);

        if ($connection === null || $connection->product !== GoogleConnectionProduct::BusinessProfile || ! $connection->isActive()
            || (int) $connection->business_id !== (int) $binding->business_id || $binding->has_voice_of_merchant !== true) {
            return [null, null];
        }

        return [$connection, GbpResourceName::location((string) $binding->provider_account_resource_name, (string) $binding->provider_location_resource_name)];
    }

    /** Google asks that the end client hear about every change; the owner gets it in their notifications at once. */
    private function notifyOwner(BusinessGoogleLocation $binding, GbpPublishItem $item, Carbon $now): void
    {
        $business = Business::query()->find($binding->business_id);

        if ($business === null || $business->customer_id === null) {
            return;
        }

        $what = match ($item->kind) {
            GbpPublishItem::KIND_POST => 'A new post was published',
            GbpPublishItem::KIND_PHOTO => 'A new photo was added',
            default => 'A review reply was published',
        };

        Notifications::create([
            'user_id' => $business->customer_id,
            'notification_for' => 'customer',
            'notification_type' => 'google_business_profile',
            'message' => $what . ' on the Google Business Profile of ' . mb_substr((string) $business->name, 0, 120) . '.',
            'mark_read' => 0,
        ]);

        GbpPublishItem::query()->whereKey($item->id)->update(['owner_notified_at' => $now]);
    }

    /** @param  list<string>  $uids */
    private function drafts(Business $business, array $uids): \Illuminate\Support\Collection
    {
        $uids = array_values(array_unique(array_filter($uids, 'is_string')));

        return $uids === [] ? collect() : GbpPublishItem::query()->where('business_id', $business->id)
            ->whereIn('uid', array_slice($uids, 0, 200))->where('status', GbpPublishItem::STATUS_DRAFT)->get();
    }

    private function perRun(): int
    {
        $n = config('google_business_profile.publishing.max_items_per_location_per_run');

        return is_int($n) && $n >= 1 && $n <= 8 ? $n : 4;
    }
}
