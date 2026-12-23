<?php

namespace App\Library\AgencySeo\Research;

use App\Library\AgencySeo\ProviderCallFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * DataForSEO Live endpoints (docs.dataforseo.com/v3): keywords_data/google_ads/search_volume,
 * dataforseo_labs/google/bulk_keyword_difficulty and dataforseo_labs/google/competitors_domain.
 * Uses the same credentials as rank tracking.
 */
final class DataForSeoKeywordProvider implements KeywordDataProvider
{
    public function configured(): bool
    {
        return (string) config('seo.rank_tracking.dataforseo.login') !== '' && (string) config('seo.rank_tracking.dataforseo.password') !== ''
            && str_starts_with((string) config('seo.rank_tracking.dataforseo.base_url'), 'https://');
    }

    public function volumes(array $phrases, int $locationCode): array
    {
        [$result, $cost] = $this->post('/v3/keywords_data/google_ads/search_volume/live',
            ['keywords' => array_values($phrases), 'location_code' => $locationCode, 'language_code' => 'en']);
        $items = [];
        foreach ($result as $row) {
            $competition = $row['competition_index'] ?? null;
            $items[mb_strtolower((string) ($row['keyword'] ?? ''))] = [
                'volume' => isset($row['search_volume']) ? (int) $row['search_volume'] : null,
                'competition' => $competition === null ? null : (float) $competition,
                'cpc' => isset($row['cpc']) ? (float) $row['cpc'] : null,
                'monthly' => array_slice((array) ($row['monthly_searches'] ?? []), 0, 12),
            ];
        }

        return ['cost' => $cost, 'items' => $items];
    }

    public function difficulty(array $phrases, int $countryCode): array
    {
        [$result, $cost] = $this->post('/v3/dataforseo_labs/google/bulk_keyword_difficulty/live',
            ['keywords' => array_values($phrases), 'location_code' => $countryCode, 'language_code' => 'en']);
        $items = [];
        foreach ($result[0]['items'] ?? [] as $row) {
            $items[mb_strtolower((string) $row['keyword'])] = isset($row['keyword_difficulty']) ? (int) $row['keyword_difficulty'] : null;
        }

        return ['cost' => $cost, 'items' => $items];
    }

    public function competitorDomains(string $domain, int $countryCode, int $limit): array
    {
        [$result, $cost] = $this->post('/v3/dataforseo_labs/google/competitors_domain/live',
            ['target' => $domain, 'location_code' => $countryCode, 'language_code' => 'en', 'limit' => $limit, 'exclude_top_domains' => true]);
        $items = [];
        foreach ($result[0]['items'] ?? [] as $row) {
            if (($row['domain'] ?? '') !== $domain) {
                $items[] = ['domain' => (string) $row['domain'], 'shared' => (int) ($row['intersections'] ?? 0),
                    'avg_position' => isset($row['avg_position']) ? round((float) $row['avg_position'], 1) : null];
            }
        }

        return ['cost' => $cost, 'items' => $items];
    }

    /** @return array{0: array, 1: ?int} the task result and its cost in micro-USD */
    private function post(string $path, array $task): array
    {
        try {
            $response = Http::withBasicAuth((string) config('seo.rank_tracking.dataforseo.login'), (string) config('seo.rank_tracking.dataforseo.password'))
                ->acceptJson()->timeout(60)->connectTimeout(5)
                ->post(rtrim((string) config('seo.rank_tracking.dataforseo.base_url'), '/').$path, [$task]);
        } catch (ConnectionException) {
            throw new ProviderCallFailed('The keyword data provider could not be reached.');
        }
        $t = $response->json('tasks.0');
        if (! $response->successful() || (int) ($t['status_code'] ?? 0) !== 20000) {
            // A refused task says what it charged (normally nothing); a broken response says nothing.
            throw new ProviderCallFailed('The keyword data provider refused the request ('.(int) ($t['status_code'] ?? $response->status()).').',
                is_array($t) ? (int) round((float) $response->json('cost') * 1_000_000) : null);
        }
        $cost = $response->json('cost');

        return [(array) ($t['result'] ?? []), $cost === null ? null : (int) round((float) $cost * 1_000_000)];
    }
}
