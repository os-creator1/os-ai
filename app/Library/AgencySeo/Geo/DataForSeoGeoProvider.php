<?php

namespace App\Library\AgencySeo\Geo;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** DataForSEO "Google Maps SERP, live" with location_coordinate. Uses the same credentials as rank tracking. */
final class DataForSeoGeoProvider implements GeoRankProvider
{
    private const CONCURRENCY = 8;

    public function key(): string
    {
        return 'dataforseo';
    }

    public function configured(): bool
    {
        $c = (array) config('seo.rank_tracking.dataforseo');

        return ! empty($c['login']) && ! empty($c['password']);
    }

    public function search(string $keyword, array $points): array
    {
        $c = (array) config('seo.rank_tracking.dataforseo');
        $url = rtrim((string) $c['base_url'], '/').'/v3/serp/google/maps/live/advanced';
        $out = [];

        foreach (array_chunk($points, self::CONCURRENCY) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(fn (array $p) => $pool->withBasicAuth($c['login'], $c['password'])
                ->timeout(30)->post($url, [[
                    'keyword' => $keyword, 'language_code' => 'en', 'depth' => 20,
                    'location_coordinate' => sprintf('%.6f,%.6f,14z', $p['lat'], $p['lng']),
                ]]), $chunk));
            foreach ($responses as $response) {
                $out[] = $response instanceof Response ? $this->parse($response) : false;
            }
        }

        return $out;
    }

    private function parse(Response $response): array|false|null
    {
        $task = $response->json('tasks.0');
        if (! is_array($task)) {
            return false;
        }
        if (! $response->successful() || (int) ($task['status_code'] ?? 0) !== 20000) {
            return (float) $response->json('cost') > 0 ? false : null;
        }
        $items = [];
        foreach ((array) ($task['result'][0]['items'] ?? []) as $item) {
            if (($item['type'] ?? '') === 'maps_search') {
                $rating = $item['rating'] ?? null;
                $items[] = ['name' => (string) ($item['title'] ?? ''), 'domain' => $item['domain'] ?? null, 'position' => (int) ($item['rank_group'] ?? 0),
                    'category' => isset($item['category']) ? mb_substr((string) $item['category'], 0, 80) : null,
                    'additional' => array_slice(array_values(array_filter((array) ($item['additional_categories'] ?? []), 'is_string')), 0, 9),
                    'rating' => isset($rating['value']) && ($rating['rating_type'] ?? 'Max5') === 'Max5' ? (float) $rating['value'] : null,
                    'reviews' => isset($rating['votes_count']) ? (int) $rating['votes_count'] : null];
            }
        }

        return $items;
    }
}
