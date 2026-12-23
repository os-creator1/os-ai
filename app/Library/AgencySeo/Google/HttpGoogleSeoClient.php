<?php

namespace App\Library\AgencySeo\Google;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Search Console API (webmasters v3), Analytics Admin API (accountSummaries) and Analytics Data API (runReport).
 */
final class HttpGoogleSeoClient implements GoogleSeoClient
{
    public function configured(): bool
    {
        $c = (array) config('agency_seo.google');

        return ($c['client_id'] ?? '') != '' && ($c['client_secret'] ?? '') != '' && ($c['redirect'] ?? '') != '';
    }

    public function authorizationUrl(GoogleConnectionProduct $product, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('agency_seo.google.client_id'), 'redirect_uri' => config('agency_seo.google.redirect'),
            'response_type' => 'code', 'scope' => $product->scope(), 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state,
        ]);
    }

    public function exchangeCode(string $code): array
    {
        $body = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => config('agency_seo.google.redirect')]);

        return ['refresh_token' => $body['refresh_token'] ?? null, 'access_token' => (string) ($body['access_token'] ?? ''), 'scope' => (string) ($body['scope'] ?? '')];
    }

    public function accessToken(string $refreshToken): string
    {
        return (string) ($this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken])['access_token'] ?? '');
    }

    public function properties(GoogleConnectionProduct $product, string $accessToken): array
    {
        if ($product === GoogleConnectionProduct::SearchConsole) {
            $sites = $this->call(fn () => $this->http($accessToken)->get('https://www.googleapis.com/webmasters/v3/sites'))['siteEntry'] ?? [];

            return array_values(array_map(fn ($s) => ['id' => (string) $s['siteUrl'], 'label' => (string) $s['siteUrl']],
                array_filter($sites, fn ($s) => ($s['permissionLevel'] ?? '') !== 'siteUnverifiedUser')));
        }
        $out = [];
        $page = null;
        do {
            $body = $this->call(fn () => $this->http($accessToken)->get('https://analyticsadmin.googleapis.com/v1beta/accountSummaries', array_filter(['pageSize' => 200, 'pageToken' => $page])));
            foreach ($body['accountSummaries'] ?? [] as $account) {
                foreach ($account['propertySummaries'] ?? [] as $p) {
                    $out[] = ['id' => (string) $p['property'], 'label' => trim(($account['displayName'] ?? '').' · '.($p['displayName'] ?? ''), ' ·')];
                }
            }
            $page = $body['nextPageToken'] ?? null;
        } while ($page !== null && count($out) < 1000);

        return $out;
    }

    public function searchAnalytics(string $accessToken, string $site, string $dimension, string $from, string $to): array
    {
        $dimensions = $dimension === 'total' ? ['date'] : ['date', $dimension];
        $body = $this->call(fn () => $this->http($accessToken)->post(
            'https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query',
            ['startDate' => $from, 'endDate' => $to, 'dimensions' => $dimensions, 'rowLimit' => 5000]));

        return array_map(fn ($r) => ['date' => (string) $r['keys'][0], 'item' => (string) ($r['keys'][1] ?? ''), 'clicks' => (int) round($r['clicks'] ?? 0),
            'impressions' => (int) round($r['impressions'] ?? 0), 'position' => isset($r['position']) ? round((float) $r['position'], 2) : null], $body['rows'] ?? []);
    }

    public function organicSessions(string $accessToken, string $property, string $from, string $to): array
    {
        if (preg_match('#^properties/\d+$#D', $property) !== 1) {
            throw new GoogleSeoError('That Analytics property is not valid.');
        }
        $body = $this->call(fn () => $this->http($accessToken)->post('https://analyticsdata.googleapis.com/v1beta/'.$property.':runReport', [
            'dateRanges' => [['startDate' => $from, 'endDate' => $to]], 'dimensions' => [['name' => 'date']],
            'metrics' => [['name' => 'sessions'], ['name' => 'keyEvents']],
            'dimensionFilter' => ['filter' => ['fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => ['value' => 'Organic Search']]],
            'limit' => 1000,
        ]));

        return array_map(fn ($r) => ['date' => \Illuminate\Support\Carbon::createFromFormat('Ymd', (string) $r['dimensionValues'][0]['value'])->toDateString(),
            'sessions' => (int) $r['metricValues'][0]['value'], 'conversions' => (int) round((float) $r['metricValues'][1]['value'])], $body['rows'] ?? []);
    }

    private function http(string $token): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withToken($token)->acceptJson()->timeout(20)->connectTimeout(5);
    }

    private function token(array $form): array
    {
        return $this->call(fn () => Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', $form + [
            'client_id' => config('agency_seo.google.client_id'), 'client_secret' => config('agency_seo.google.client_secret'),
        ]));
    }

    private function call(\Closure $request): array
    {
        try {
            /** @var Response $response */
            $response = $request();
        } catch (ConnectionException) {
            throw new GoogleSeoError('Google could not be reached. It will be tried again.');
        }
        if ($response->successful()) {
            return (array) $response->json();
        }
        if ($response->json('error') === 'invalid_grant') {
            throw new GoogleSeoError('Google access was removed. Connect again.', true);
        }
        throw new GoogleSeoError(match ($response->status()) {
            401 => 'Google did not accept the sign-in. Connect again.',
            403 => 'Google refused access: the API may not be enabled for the project, or this account cannot read that property.',
            429 => 'Google is rate limiting. It will be tried again.',
            default => 'Google returned an error ('.$response->status().').',
        });
    }
}
