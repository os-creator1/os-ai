<?php

namespace App\Library\AgencySeo\Gbp;

use App\Library\GoogleBusinessProfile\GoogleBusinessProfileCallBudget;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

final class HttpGbpProfileClient implements GbpProfileClient
{
    private const INFO = 'https://mybusinessbusinessinformation.googleapis.com/v1/';

    private const ACTIONS = 'https://mybusinessplaceactions.googleapis.com/v1/';

    private const V4 = 'https://mybusiness.googleapis.com/v4/';

    private const READ_MASK = 'name,title,categories,profile,regularHours,specialHours,serviceItems,websiteUri,phoneNumbers,serviceArea,storefrontAddress,openInfo,metadata';

    public function profile(string $accessToken, string $location): array
    {
        return $this->call(fn () => $this->http($accessToken)->get(self::INFO.$this->location($location), ['readMask' => self::READ_MASK]));
    }

    public function patch(string $accessToken, string $location, array $fields, string $updateMask): array
    {
        return $this->call(fn () => $this->http($accessToken)->patch(self::INFO.$this->location($location).'?updateMask='.rawurlencode($updateMask), $fields));
    }

    public function actionLinks(string $accessToken, string $location): array
    {
        return $this->call(fn () => $this->http($accessToken)->get(self::ACTIONS.$this->location($location).'/placeActionLinks'))['placeActionLinks'] ?? [];
    }

    public function createActionLink(string $accessToken, string $location, string $uri): array
    {
        return $this->call(fn () => $this->http($accessToken)->post(self::ACTIONS.$this->location($location).'/placeActionLinks',
            ['uri' => $uri, 'placeActionType' => 'APPOINTMENT']));
    }

    public function deleteActionLink(string $accessToken, string $name): void
    {
        if (preg_match('#^locations/\d+/placeActionLinks/[\w\-]+$#D', $name) !== 1) {
            throw new GbpProfileError('That appointment link is not valid.', true);
        }
        $this->call(fn () => $this->http($accessToken)->delete(self::ACTIONS.$name));
    }

    public function updateAttributes(string $accessToken, string $location, array $values): void
    {
        foreach (array_keys($values) as $name) {
            if (preg_match('#^attributes/[\w:.\-]+$#D', (string) $name) !== 1) {
                throw new GbpProfileError('That attribute is not valid.', true);
            }
        }
        $path = self::INFO.$this->location($location).'/attributes';
        $body = ['name' => $this->location($location).'/attributes',
            'attributes' => array_values(array_map(fn (string $name, bool $v): array => ['name' => $name, 'values' => [$v]], array_keys($values), $values))];
        $this->call(fn () => $this->http($accessToken)->patch($path.'?attributeMask='.rawurlencode(implode(',', array_keys($values))), $body));
    }

    public function updateActionLink(string $accessToken, string $name, string $uri): void
    {
        if (preg_match('#^locations/\d+/placeActionLinks/[\w\-]+$#D', $name) !== 1) {
            throw new GbpProfileError('That appointment link is not valid.', true);
        }
        $this->call(fn () => $this->http($accessToken)->patch(self::ACTIONS.$name.'?updateMask=uri', ['uri' => $uri]));
    }

    public function reviewSummary(string $accessToken, string $parent): array
    {
        if (preg_match('#^accounts/[\w\-]+/locations/\d+$#D', $parent) !== 1) {
            throw new GbpProfileError('That location is not valid.', true);
        }
        $page = $this->call(fn () => $this->http($accessToken)->get(self::V4.$parent.'/reviews', ['pageSize' => 1]));

        return ['count' => is_numeric($page['totalReviewCount'] ?? null) ? (int) $page['totalReviewCount'] : null,
            'average' => is_numeric($page['averageRating'] ?? null) ? round((float) $page['averageRating'], 2) : null];
    }

    public function media(string $accessToken, string $parent): array
    {
        if (preg_match('#^accounts/\d+/locations/\d+$#D', $parent) !== 1) {
            throw new GbpProfileError('This location has no usable account reference.', true);
        }
        $body = $this->call(fn () => $this->http($accessToken)->get(self::V4.$parent.'/media', ['pageSize' => 100]));
        $dates = array_column($body['mediaItems'] ?? [], 'createTime');
        rsort($dates);

        return ['count' => (int) ($body['totalMediaItemCount'] ?? count($body['mediaItems'] ?? [])), 'newest' => $dates[0] ?? null,
            'categories' => array_values(array_unique(array_filter(array_map(fn ($m) => $m['locationAssociation']['category'] ?? null, $body['mediaItems'] ?? []))))];
    }

    public function attributes(string $accessToken, string $location): array
    {
        $available = $this->call(fn () => $this->http($accessToken)->get(self::INFO.'attributes', ['parent' => $this->location($location), 'pageSize' => 200]))['attributeMetadata'] ?? [];
        $set = $this->call(fn () => $this->http($accessToken)->get(self::INFO.$this->location($location).'/attributes'))['attributes'] ?? [];

        return [
            'available' => array_values(array_map(fn ($a): array => ['name' => (string) ($a['parent'] ?? ''), 'label' => (string) ($a['displayName'] ?? '')],
                array_filter($available, fn ($a) => ($a['valueType'] ?? '') === 'BOOL' && ! ($a['deprecated'] ?? false)))),
            'set' => array_values(array_map(fn ($a): string => (string) ($a['name'] ?? ''), $set)),
            'values' => array_column(array_values(array_filter(array_map(fn ($a): ?array => is_bool($a['values'][0] ?? null)
                ? ['name' => (string) ($a['name'] ?? ''), 'value' => $a['values'][0]] : null, $set))), 'value', 'name'),
        ];
    }

    public function category(string $accessToken, string $displayName, string $regionCode): ?string
    {
        $body = $this->call(fn () => $this->http($accessToken)->get(self::INFO.'categories', ['regionCode' => $regionCode, 'languageCode' => 'en',
            'view' => 'BASIC', 'filter' => 'displayName='.str_replace(['"', '='], '', $displayName), 'pageSize' => 20]));
        foreach ($body['categories'] ?? [] as $c) {
            if (strcasecmp((string) ($c['displayName'] ?? ''), $displayName) === 0) {
                return (string) $c['name'];
            }
        }

        return null;
    }

    public function similar(string $accessToken, string $query): array
    {
        return $this->call(fn () => $this->http($accessToken)->post(self::INFO.'googleLocations:search', ['query' => $query, 'pageSize' => 10]))['googleLocations'] ?? [];
    }

    private function location(string $location): string
    {
        if (preg_match('#^locations/\d+$#D', $location) !== 1) {
            throw new GbpProfileError('This location has no usable reference.', true);
        }

        return $location;
    }

    private function http(string $token): PendingRequest
    {
        return Http::withToken($token)->acceptJson()->timeout(20)->connectTimeout(5);
    }

    private function call(\Closure $request): array
    {
        app(GoogleBusinessProfileCallBudget::class)->reserve();
        try {
            $response = $request();
        } catch (ConnectionException) {
            throw new GbpProfileError('Google could not be reached.');
        }
        if ($response->successful()) {
            return (array) $response->json();
        }
        throw new GbpProfileError(match ($response->status()) {
            400 => 'Google rejected the value: '.mb_substr((string) $response->json('error.message', 'invalid request'), 0, 160),
            401 => 'Google sign-in expired. Reconnect the profile.',
            403 => 'Google refused: the API may not be enabled for the project, or this account cannot edit the profile.',
            404 => 'Google no longer has this location for this account.',
            429 => 'Google is rate limiting. It will be tried again.',
            default => 'Google returned an error ('.$response->status().').',
        }, in_array($response->status(), [400, 401, 403, 404], true));
    }
}
