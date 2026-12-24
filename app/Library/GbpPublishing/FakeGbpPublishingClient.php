<?php

namespace App\Library\GbpPublishing;

use App\Exceptions\GoogleBusinessProfile\GoogleBusinessProfileProviderException;
use App\Library\GbpPublishing\Contracts\GbpPublishingClient;

/**
 * Deterministic in-memory double for the publishing seam. Tests swap it in with
 * app()->instance(GbpPublishingClient::class, $fake), as the Slice A suites do with the read client.
 */
final class FakeGbpPublishingClient implements GbpPublishingClient
{
    /** @var list<array{call: string, location: string, payload: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<string, list<GbpReview>> */
    public array $reviews = [];

    public ?GoogleBusinessProfileProviderException $failNext = null;

    private int $sequence = 0;

    public function createPost(string $accessToken, string $location, string $summary, ?string $ctaType, ?string $ctaUrl, ?string $photoUrl, ?array $offer = null): string
    {
        $this->record('createPost', $location, compact('summary', 'ctaType', 'ctaUrl', 'photoUrl') + ($offer === null ? [] : compact('offer')));

        return $location . '/localPosts/' . (++$this->sequence);
    }

    public function uploadPhoto(string $accessToken, string $location, string $bytes, string $mimeType, string $category = 'ADDITIONAL'): string
    {
        $this->record('uploadPhoto', $location, ['bytes' => strlen($bytes), 'mimeType' => $mimeType, 'category' => $category]);

        return $location . '/media/' . (++$this->sequence);
    }

    public function recentReviews(string $accessToken, string $location, int $pageSize): array
    {
        $this->record('recentReviews', $location, ['pageSize' => $pageSize]);

        return array_slice($this->reviews[$location] ?? [], 0, $pageSize);
    }

    public array $summaries = [];

    public function reviewSummary(string $accessToken, string $location): array
    {
        $this->record('recentReviews', $location, ['summary' => true]);

        return $this->summaries[$location] ?? ['count' => null, 'average' => null];
    }

    public function replyToReview(string $accessToken, string $reviewResourceName, string $comment): void
    {
        $this->record('replyToReview', $reviewResourceName, ['comment' => $comment]);
    }

    /** @return list<array{call: string, location: string, payload: array<string, mixed>}> */
    public function writes(): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $call['call'] !== 'recentReviews'));
    }

    /** @param  array<string, mixed>  $payload */
    private function record(string $call, string $location, array $payload): void
    {
        // failNext stands for a failed write; reads stay answerable so callers' pre-send checks can run.
        if ($this->failNext !== null && $call !== 'recentReviews') {
            $exception = $this->failNext;
            $this->failNext = null;

            throw $exception;
        }

        $this->calls[] = ['call' => $call, 'location' => $location, 'payload' => $payload];
    }
}
