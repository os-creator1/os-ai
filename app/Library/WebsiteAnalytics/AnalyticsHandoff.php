<?php

namespace App\Library\WebsiteAnalytics;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * An opaque, short-lived, single-use token that lets the platform's /book-demo continue the visit that began on a photo booth
 * domain, without the visitor id or visit id ever appearing in a URL.
 *
 * The originating page (which has ALREADY passed the analytics consent / Global Privacy Control rules, because the script
 * only runs when it may collect) asks the server to mint a token for its anonymous visit. The token carries nothing; the
 * server keeps the ids against it for a few minutes, scoped to ONE destination ('book-demo') and ONE property. The booking
 * page redeems it once, again only if its own consent rules allow collection. A token that is unknown, expired, already used,
 * or aimed at another destination or property yields nothing, and the booking works exactly as it does for any visitor.
 */
final class AnalyticsHandoff
{
    public const SCOPE_BOOK_DEMO = 'book-demo';

    private const TTL_MINUTES = 30;
    private const PREFIX = 'mg:handoff:';

    public function __construct(private readonly AnalyticsProperties $properties) {}

    /** @return ?string the opaque token, or null when the visit cannot be handed off */
    public function issue(?string $propertyKey, ?string $visitorId, ?string $sessionId, ?string $campaign, ?string $scope): ?string
    {
        $property = $this->properties->findByKey($propertyKey);

        if ($property === null || ! $this->properties->isLive($property) || $property->owner_type !== \App\Models\WebsiteAnalyticsProperty::OWNER_PLATFORM
            || $scope !== self::SCOPE_BOOK_DEMO || ! $this->hex($visitorId) || ! $this->hex($sessionId)) {
            return null;
        }

        $token = Str::random(40);

        Cache::put(self::PREFIX . hash('sha256', $token), [
            'k' => $property->public_key,
            'scope' => $scope,
            'v' => $visitorId,
            's' => $sessionId,
            'c' => is_string($campaign) && preg_match('/^c[a-z0-9]{9}$/', $campaign) === 1 ? $campaign : null,
        ], now()->addMinutes(self::TTL_MINUTES));

        return $token;
    }

    /**
     * Single use: the token is consumed whether or not it matches, so a guessed or replayed token can never be retried.
     *
     * @return ?array{v: string, s: string, c: ?string}
     */
    public function redeem(?string $token, ?string $propertyKey, ?string $scope): ?array
    {
        if (! is_string($token) || preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return null;
        }

        $held = Cache::pull(self::PREFIX . hash('sha256', $token));

        if (! is_array($held) || ($held['k'] ?? null) !== $propertyKey || ($held['scope'] ?? null) !== $scope) {
            return null;
        }

        return ['v' => (string) $held['v'], 's' => (string) $held['s'], 'c' => $held['c'] ?? null];
    }

    private function hex(?string $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{32}$/', $value) === 1;
    }
}
