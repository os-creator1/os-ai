<?php

namespace App\Library\AgencySeo\Google;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;

/** The only calls made to Google for Search Console and Analytics. Read-only scopes; tests bind a fake. */
interface GoogleSeoClient
{
    public function configured(): bool;

    public function authorizationUrl(GoogleConnectionProduct $product, string $state): string;

    /** @return array{refresh_token: ?string, access_token: string, scope: string} */
    public function exchangeCode(string $code): array;

    /** @throws GoogleSeoError with `revoked` true when Google says the grant is gone */
    public function accessToken(string $refreshToken): string;

    /** @return list<array{id: string, label: string}> Search Console sites or GA4 properties this grant can read */
    public function properties(GoogleConnectionProduct $product, string $accessToken): array;

    /** @return list<array{date: string, item: string, clicks: int, impressions: int, position: ?float}> dimension: total | query | page */
    public function searchAnalytics(string $accessToken, string $site, string $dimension, string $from, string $to): array;

    /** @return list<array{date: string, sessions: int, conversions: int}> organic search sessions only */
    public function organicSessions(string $accessToken, string $property, string $from, string $to): array;
}
