<?php

namespace App\Library\GbpPublishing;

use App\Exceptions\GoogleBusinessProfile\GoogleBusinessProfileProviderException;
use App\Library\GbpPublishing\Contracts\GbpPublishingClient;
use App\Library\GoogleBusinessProfile\GoogleBusinessProfileCallBudget;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Real client for the publishing queue — Google My Business API v4.9 (docs/product/GBP-PUBLISHING.md).
 *
 * Every request: a constant host, a resource name validated by GbpResourceName, the request-lifetime access token,
 * no redirects, the GBP timeouts, and one reservation against the Business's hourly Google call budget. Failures are
 * normalized to GoogleBusinessProfileProviderException; no provider message or body ever leaves this class.
 */
final class HttpGbpPublishingClient implements GbpPublishingClient
{
    private const BASE = 'https://mybusiness.googleapis.com/v4';

    /** accounts.locations.reviews.list carries the profile's overall rating. @return array{count: ?int, average: ?float} */
    public function reviewSummary(string $accessToken, string $location): array
    {
        $this->assertLocation($location);
        $page = $this->json('get', self::BASE . '/' . $location . '/reviews', $accessToken, ['pageSize' => 1]);

        return ['count' => is_numeric($page['totalReviewCount'] ?? null) ? (int) $page['totalReviewCount'] : null,
            'average' => is_numeric($page['averageRating'] ?? null) ? round((float) $page['averageRating'], 2) : null];
    }

    private const UPLOAD_BASE = 'https://mybusiness.googleapis.com/upload/v1/media';

    private const CTA_TYPES = ['BOOK', 'ORDER', 'SHOP', 'LEARN_MORE', 'SIGN_UP', 'CALL'];

    public function __construct(private readonly GoogleBusinessProfileCallBudget $budget)
    {
    }

    public function createPost(string $accessToken, string $location, string $summary, ?string $ctaType, ?string $ctaUrl, ?string $photoUrl, ?array $offer = null): string
    {
        $this->assertLocation($location);

        $body = ['languageCode' => 'en', 'topicType' => 'STANDARD', 'summary' => mb_substr($summary, 0, 1500)];

        if ($ctaType !== null && in_array($ctaType, self::CTA_TYPES, true)) {
            $body['callToAction'] = $ctaType === 'CALL' || $ctaUrl === null
                ? ['actionType' => $ctaType]
                : ['actionType' => $ctaType, 'url' => $this->httpsUrl($ctaUrl)];
        }

        if ($offer !== null) {
            $date = fn (string $d): array => ['year' => (int) substr($d, 0, 4), 'month' => (int) substr($d, 5, 2), 'day' => (int) substr($d, 8, 2)];
            $body['topicType'] = $offer['topic'] === 'OFFER' ? 'OFFER' : 'EVENT';
            $body['event'] = ['title' => mb_substr((string) $offer['title'], 0, 58), 'schedule' => ['startDate' => $date($offer['start']), 'endDate' => $date($offer['end'])]];
            if ($body['topicType'] === 'OFFER') {
                $body['offer'] = array_filter(['couponCode' => $offer['coupon'] ?? null, 'termsConditions' => $offer['terms'] ?? null,
                    'redeemOnlineUrl' => isset($offer['redeem_url']) ? $this->httpsUrl($offer['redeem_url']) : null]);
                // Google ignores the button on an offer.
                unset($body['callToAction']);
            }
        }

        if ($photoUrl !== null) {
            $body['media'] = [['mediaFormat' => 'PHOTO', 'sourceUrl' => $this->httpsUrl($photoUrl)]];
        }

        $created = $this->json('post', self::BASE . '/' . $location . '/localPosts', $accessToken, $body);

        return $this->resourceName($created);
    }

    public function uploadPhoto(string $accessToken, string $location, string $bytes, string $mimeType, string $category = 'ADDITIONAL'): string
    {
        $this->assertLocation($location);

        if (! in_array($mimeType, ['image/jpeg', 'image/png'], true)) {
            throw GoogleBusinessProfileProviderException::unexpectedResponse();
        }

        $ref = (string) ($this->json('post', self::BASE . '/' . $location . '/media:startUpload', $accessToken, (object) [])['resourceName'] ?? '');

        if (! GbpResourceName::isUploadRef($ref)) {
            throw GoogleBusinessProfileProviderException::unexpectedResponse();
        }

        $this->budget->reserve();
        $this->send(fn (): Response => $this->request($accessToken)
            ->withBody($bytes, $mimeType)
            ->post(self::UPLOAD_BASE . '/' . $ref . '?upload_type=media'));

        $created = $this->json('post', self::BASE . '/' . $location . '/media', $accessToken, [
            'mediaFormat' => 'PHOTO',
            'locationAssociation' => ['category' => preg_match('/^[A-Z_]{3,24}$/', $category) === 1 ? $category : 'ADDITIONAL'],
            'dataRef' => ['resourceName' => $ref],
        ]);

        return $this->resourceName($created);
    }

    public function recentReviews(string $accessToken, string $location, int $pageSize): array
    {
        $this->assertLocation($location);

        $page = $this->json('get', self::BASE . '/' . $location . '/reviews', $accessToken, [
            'pageSize' => max(1, min(50, $pageSize)),
            'orderBy' => 'updateTime desc',
        ]);

        $reviews = [];

        foreach (is_array($page['reviews'] ?? null) ? $page['reviews'] : [] as $review) {
            if (! is_array($review)) {
                continue;
            }

            $name = is_string($review['name'] ?? null) ? $review['name'] : '';

            if (! GbpResourceName::isReview($name) || ! str_starts_with($name, $location . '/reviews/')) {
                continue;
            }

            $reviews[] = new GbpReview(
                $name,
                self::rating($review['starRating'] ?? null),
                is_string($review['comment'] ?? null) ? mb_substr($review['comment'], 0, 4000) : '',
                is_array($review['reviewReply'] ?? null),
                self::word($review['reviewReply']['reviewReplyState'] ?? null, 12),
                self::word($review['reviewReply']['policyViolation'] ?? null, 64),
                is_string($review['createTime'] ?? null) ? mb_substr($review['createTime'], 0, 40) : null,
            );
        }

        return $reviews;
    }

    public function replyToReview(string $accessToken, string $reviewResourceName, string $comment): void
    {
        if (! GbpResourceName::isReview($reviewResourceName)) {
            throw GoogleBusinessProfileProviderException::unexpectedResponse();
        }

        $this->json('put', self::BASE . '/' . $reviewResourceName . '/reply', $accessToken, ['comment' => $comment]);
    }

    private static function word(mixed $value, int $max): ?string
    {
        return is_string($value) && preg_match('/^[A-Z_]{1,'.$max.'}$/', $value) === 1 ? $value : null;
    }

    /** Google sends the rating as a word. */
    public static function rating(mixed $value): int
    {
        return match ($value) {
            'ONE' => 1, 'TWO' => 2, 'THREE' => 3, 'FOUR' => 4, 'FIVE' => 5, default => 0,
        };
    }

    /**
     * @param  array<string, mixed>|object  $payload
     * @return array<string, mixed>
     */
    private function json(string $verb, string $url, string $accessToken, array|object $payload): array
    {
        $this->budget->reserve();

        $response = $this->send(fn (): Response => match ($verb) {
            'get' => $this->request($accessToken)->get($url, (array) $payload),
            'put' => $this->request($accessToken)->asJson()->put($url, $payload),
            default => $this->request($accessToken)->asJson()->post($url, $payload),
        });

        try {
            $decoded = $response->json();
        } catch (Throwable) {
            throw GoogleBusinessProfileProviderException::unexpectedResponse();
        }

        return is_array($decoded) ? $decoded : [];
    }

    /** @param  callable(): Response  $call */
    private function send(callable $call): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            // Ambiguous: the write may or may not have reached Google. Callers never replay it.
            throw GoogleBusinessProfileProviderException::timeout();
        } catch (Throwable) {
            throw GoogleBusinessProfileProviderException::providerUnavailable();
        }

        if ($response->successful()) {
            return $response;
        }

        if ($response->status() === 429) {
            throw GoogleBusinessProfileProviderException::rateLimited();
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw GoogleBusinessProfileProviderException::accessDenied();
        }

        if ($response->serverError()) {
            throw GoogleBusinessProfileProviderException::providerUnavailable();
        }

        throw GoogleBusinessProfileProviderException::unexpectedResponse();
    }

    private function request(string $accessToken): PendingRequest
    {
        return Http::withToken($accessToken)
            ->accept('application/json')
            ->connectTimeout($this->seconds('connect_timeout_seconds', 5))
            ->timeout($this->seconds('request_timeout_seconds', 20))
            ->withOptions(['allow_redirects' => false]);
    }

    /** @param  array<string, mixed>  $created */
    private function resourceName(array $created): string
    {
        $name = $created['name'] ?? null;

        if (! is_string($name) || $name === '' || strlen($name) > 255) {
            // The write happened but Google did not say what it created: still a success, without a reference.
            return '';
        }

        return $name;
    }

    private function assertLocation(string $location): void
    {
        if (! GbpResourceName::isLocation($location)) {
            throw GoogleBusinessProfileProviderException::unexpectedResponse();
        }
    }

    private function httpsUrl(string $url): string
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || ! str_starts_with(strtolower($url), 'https://')) {
            throw GoogleBusinessProfileProviderException::unexpectedResponse();
        }

        return $url;
    }

    private function seconds(string $key, int $default): int
    {
        $configured = config('google_business_profile.http.' . $key);

        return is_int($configured) && $configured > 0 ? $configured : $default;
    }
}
