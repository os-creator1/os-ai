<?php

namespace App\Library\GbpPublishing;

use App\Enums\Website\WebsiteAssetPurpose;
use App\Enums\Website\WebsiteStatus;
use App\Library\Website\Setup\ServiceAreaList;
use App\Models\Business;
use App\Models\BusinessGoogleLocation;
use App\Models\GbpPublishItem;
use App\Models\QuestionnaireResponse;
use App\Models\Website;
use App\Models\WebsiteAsset;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Drafts queue items from what the Business already has (docs/product/GBP-PUBLISHING.md). Drafting writes only
 * `gbp_publish_items`; nothing is sent to Google here.
 *
 * - One photo post per bound location every `post_every_days`, built from a website gallery photo that is ALREADY
 *   published (so the post's image URL exposes nothing new).
 * - Up to three photo uploads per location per run, from the same published gallery photos, uploaded by bytes.
 * - A reply draft for each recent review that has none (reviews come from GbpReviewInbox).
 */
final class GbpPublishDrafter
{
    private const PHOTO_UPLOADS_PER_RUN = 3;

    private const POST_PHOTO_REUSE_DAYS = 90;

    /** Google's documented photo limits for profile media: 10 KB – 5 MB. */
    private const PHOTO_MIN_BYTES = 10240;

    private const PHOTO_MAX_BYTES = 5242880;

    /** @return int items drafted */
    public function draftFromWebsite(Business $business, BusinessGoogleLocation $binding, ?Carbon $now = null): int
    {
        $now ??= now();
        $photos = $this->publishedGalleryPhotos($business);

        if ($photos === []) {
            return 0;
        }

        return $this->draftPost($business, $binding, $photos, $now) + $this->draftUploads($business, $binding, $photos);
    }

    /**
     * @param  list<GbpReview>  $reviews
     * @return int reply drafts created
     */
    public function draftReplies(Business $business, BusinessGoogleLocation $binding, array $reviews, ?Carbon $now = null): int
    {
        $now ??= now();
        $created = 0;

        foreach ($reviews as $review) {
            if ($review->hasReply || $review->rating < 1) {
                continue;
            }

            try {
                GbpPublishItem::create([
                    'business_id' => $business->id,
                    'business_google_location_id' => $binding->id,
                    'kind' => GbpPublishItem::KIND_REVIEW_REPLY,
                    'status' => GbpPublishItem::STATUS_DRAFT,
                    'source' => GbpPublishItem::SOURCE_REVIEW,
                    'body' => self::replyText($business, $review->rating, self::mentioned($business, $review->comment)),
                    'review_resource_name' => $review->resourceName,
                    'review_rating' => $review->rating,
                    'review_excerpt' => $review->comment === '' ? null : mb_substr($review->comment, 0, 280),
                    'review_text_expires_at' => $now->copy()->addDays($this->reviewTextDays()),
                ]);
                $created++;
            } catch (UniqueConstraintViolationException) {
                // Already in the queue (any status): one item per review, ever.
            }
        }

        return $created;
    }

    /**
     * A starting point the owner edits before approving. Warm, specific to the rating, no incentive, no request for
     * anything; a low rating gets an apology and an invitation to talk, never an argument.
     */
    public static function replyText(Business $business, int $rating, ?string $service = null): string
    {
        $name = trim((string) $business->name) ?: 'our team';

        // Personalised only with what the reviewer themselves wrote about and the business really offers.
        if ($service !== null && $rating >= 4) {
            return 'Thank you so much for the kind review! We are glad you enjoyed the '.mb_strtolower($service).', and it was a pleasure being part of your event. — '.$name;
        }

        return match (true) {
            $rating >= 4 => 'Thank you so much for the kind review! It was a pleasure being part of your event, and we hope to see you again. — ' . $name,
            $rating === 3 => 'Thank you for the feedback. We are glad you booked with us and we would love to hear what would have made it a five-star experience. — ' . $name,
            default => 'Thank you for telling us, and we are sorry your experience fell short. We would like to make this right; please contact us directly so we can talk it through. — ' . $name,
        };
    }

    /** A recorded service the review text names, if any. */
    public static function mentioned(Business $business, string $comment): ?string
    {
        foreach ($business->services()->pluck('name') as $service) {
            if (mb_strlen((string) $service) > 3 && $comment !== '' && mb_stripos($comment, (string) $service) !== false) {
                return (string) $service;
            }
        }

        return null;
    }

    /**
     * The post text: honest, local, no claims MotionGrove cannot know. The event venue comes from the photo's own
     * description when it was added from an event ("Event at <venue>, <city>").
     *
     * @param  list<string>  $areas
     */
    public static function postText(Business $business, WebsiteAsset $photo, array $areas): string
    {
        $name = trim((string) $business->name) ?: 'We';
        $alt = trim((string) $photo->alt_text);
        $opening = str_starts_with($alt, 'Event at ') ? 'Another great event at ' . mb_substr($alt, 9, 200) . '! ' : '';
        $where = $areas === [] ? '' : ' in ' . self::humanList(array_slice($areas, 0, 3));

        return mb_substr($opening . $name . ' brings the photo booth to weddings, parties and company events' . $where
            . '. Check your date and book online.', 0, GbpPublishItem::POST_MAX_CHARS);
    }

    /** @param  list<WebsiteAsset>  $photos */
    private function draftPost(Business $business, BusinessGoogleLocation $binding, array $photos, Carbon $now): int
    {
        $recent = GbpPublishItem::query()
            ->where('business_google_location_id', $binding->id)
            ->where('kind', GbpPublishItem::KIND_POST)
            ->where('status', '!=', GbpPublishItem::STATUS_REJECTED)
            ->where('created_at', '>=', $now->copy()->subDays($this->postEveryDays()))
            ->exists();

        if ($recent) {
            return 0;
        }

        $usedRecently = GbpPublishItem::query()
            ->where('business_google_location_id', $binding->id)
            ->where('kind', GbpPublishItem::KIND_POST)
            ->where('created_at', '>=', $now->copy()->subDays(self::POST_PHOTO_REUSE_DAYS))
            ->pluck('website_asset_id')->filter()->map(fn ($id): int => (int) $id)->all();

        $photo = collect($photos)->first(fn (WebsiteAsset $asset): bool => ! in_array((int) $asset->id, $usedRecently, true));

        if ($photo === null) {
            return 0;
        }

        $site = $this->httpsUrl((string) $business->website_url);

        GbpPublishItem::create([
            'business_id' => $business->id,
            'business_google_location_id' => $binding->id,
            'kind' => GbpPublishItem::KIND_POST,
            'status' => GbpPublishItem::STATUS_DRAFT,
            'source' => GbpPublishItem::SOURCE_WEBSITE_PHOTO,
            'body' => self::postText($business, $photo, $this->serviceAreas($business)),
            'cta_type' => $site === null ? null : 'BOOK',
            'cta_url' => $site,
            'website_asset_id' => $photo->id,
        ]);

        return 1;
    }

    /** @param  list<WebsiteAsset>  $photos */
    private function draftUploads(Business $business, BusinessGoogleLocation $binding, array $photos): int
    {
        $queued = GbpPublishItem::query()
            ->where('business_google_location_id', $binding->id)
            ->where('kind', GbpPublishItem::KIND_PHOTO)
            ->pluck('website_asset_id')->filter()->map(fn ($id): int => (int) $id)->all();

        $created = 0;

        foreach ($photos as $photo) {
            if ($created >= self::PHOTO_UPLOADS_PER_RUN) {
                break;
            }

            $size = (int) $photo->size;

            if (in_array((int) $photo->id, $queued, true) || $size < self::PHOTO_MIN_BYTES || $size > self::PHOTO_MAX_BYTES
                || ! in_array($photo->mime_type, ['image/jpeg', 'image/png'], true)) {
                continue;
            }

            GbpPublishItem::create([
                'business_id' => $business->id,
                'business_google_location_id' => $binding->id,
                'kind' => GbpPublishItem::KIND_PHOTO,
                'status' => GbpPublishItem::STATUS_DRAFT,
                'source' => GbpPublishItem::SOURCE_WEBSITE_PHOTO,
                'body' => $photo->alt_text,
                'website_asset_id' => $photo->id,
            ]);
            $created++;
        }

        return $created;
    }

    /**
     * Gallery photos of the Business's published website that have already been published at least once, newest
     * first. Only these may feed Google: their URLs are already public on the live site.
     *
     * @return list<WebsiteAsset>
     */
    private function publishedGalleryPhotos(Business $business): array
    {
        $website = Website::query()->where('business_id', $business->id)->where('status', WebsiteStatus::Published)->first();

        if ($website === null) {
            return [];
        }

        return WebsiteAsset::query()
            ->where('website_id', $website->id)
            ->where('purpose', WebsiteAssetPurpose::Gallery)
            ->whereNotNull('first_published_at')
            ->whereIn('mime_type', ['image/jpeg', 'image/png'])
            ->orderByDesc('first_published_at')
            ->orderByDesc('id')
            ->limit(40)
            ->get()
            ->all();
    }

    /** @return list<string> */
    private function serviceAreas(Business $business): array
    {
        $website = Website::query()->where('business_id', $business->id)->orderBy('id')->first();
        $response = $website === null ? null : QuestionnaireResponse::query()->where('website_id', $website->id)->orderByDesc('id')->first();

        return array_values(array_filter(array_map(static fn ($area): string => trim(explode(',', (string) $area)[0]),
            ServiceAreaList::normalize((array) ($response?->answer('service_area_cities') ?? []))), static fn (string $area): bool => $area !== ''));
    }

    /** @param  list<string>  $items */
    private static function humanList(array $items): string
    {
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }

        return implode(', ', array_slice($items, 0, -1)) . ' and ' . $items[count($items) - 1];
    }

    private function httpsUrl(string $url): ?string
    {
        $url = trim($url);

        return $url !== '' && str_starts_with(strtolower($url), 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false
            ? mb_substr($url, 0, 500) : null;
    }

    private function postEveryDays(): int
    {
        $days = config('google_business_profile.publishing.post_every_days');

        return is_int($days) && $days >= 1 ? $days : 7;
    }

    private function reviewTextDays(): int
    {
        $days = config('google_business_profile.publishing.review_text_days');

        return is_int($days) && $days >= 1 && $days <= 30 ? $days : 30;
    }
}
