<?php

namespace App\Library\GbpPublishing\Contracts;

use App\Library\GbpPublishing\GbpReview;

/**
 * The Google publishing seam (docs/product/GBP-PUBLISHING.md). Deliberately SEPARATE from the Slice A
 * GoogleBusinessProfileReadClient, which stays structurally read-only.
 *
 * Exactly these four calls exist, all on Google My Business API v4.9 (the only API that has posts, media and reviews).
 * There is no profile edit (locations.patch), no category, hours, address or attribute write, no Q&A, no delete, and
 * no generic request method. `$location` is always "accounts/{a}/locations/{l}".
 */
interface GbpPublishingClient
{
    /**
     * accounts.locations.localPosts.create — a STANDARD post, or an EVENT/OFFER one when $offer is given, optionally
     * with one photo given by a public URL.
     *
     * @param  array{topic: string, title: string, start: string, end: string, coupon?: ?string, terms?: ?string, redeem_url?: ?string}|null  $offer
     *
     * @return string the new post's resource name
     */
    public function createPost(string $accessToken, string $location, string $summary, ?string $ctaType, ?string $ctaUrl, ?string $photoUrl, ?array $offer = null): string;

    /**
     * media.startUpload → upload the bytes → accounts.locations.media.create. The byte path,
     * so a photo never needs a public URL.
     *
     * @return string the new media item's resource name
     */
    public function uploadPhoto(string $accessToken, string $location, string $bytes, string $mimeType, string $category = 'ADDITIONAL'): string;

    /**
     * accounts.locations.reviews.list, newest first, one page.
     *
     * @return list<GbpReview>
     */
    public function recentReviews(string $accessToken, string $location, int $pageSize): array;

    /** The overall rating and review count from reviews.list. @return array{count: ?int, average: ?float} */
    public function reviewSummary(string $accessToken, string $location): array;

    /** accounts.locations.reviews.updateReply. */
    public function replyToReview(string $accessToken, string $reviewResourceName, string $comment): void;
}
