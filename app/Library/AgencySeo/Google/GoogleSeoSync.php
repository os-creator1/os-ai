<?php

namespace App\Library\AgencySeo\Google;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Models\Business;
use Illuminate\Support\Facades\DB;

/**
 * Daily read of the chosen Search Console site and GA4 property. These are Google's own measurements and are stored
 * and shown separately from MotionGrove's website analytics and from rank checks; they are never added together.
 */
final class GoogleSeoSync
{
    private const DAYS = 90;

    public function __construct(private readonly GoogleSeoConnector $connector, private readonly GoogleSeoClient $client) {}

    /** @return int rows stored */
    public function sync(Business $business): int
    {
        $stored = 0;
        foreach (DB::table('seo_google_properties')->where('business_id', $business->id)->get() as $property) {
            $product = GoogleConnectionProduct::from($property->product);
            $connection = $this->connector->connection($business, $product);
            if ($connection === null || ! $connection->isActive()) {
                continue;
            }
            // From a week before the last successful sync (Google revises recent days), so an outage leaves no gap.
            $oldest = now()->subDays(self::DAYS);
            $from = $property->last_synced_at === null ? $oldest->toDateString()
                : \Illuminate\Support\Carbon::parse($property->last_synced_at)->subDays(7)->max($oldest)->toDateString();
            $to = now()->subDay()->toDateString();
            try {
                $token = $this->connector->accessToken($connection);
                $fetched = [];
                if ($product === GoogleConnectionProduct::SearchConsole) {
                    foreach (['total', 'query', 'page'] as $dimension) {
                        $fetched[$dimension] = $this->client->searchAnalytics($token, $property->property_id, $dimension, $from, $to);
                    }
                } else {
                    $fetched['total'] = array_map(fn ($r) => $r + ['item' => ''], $this->client->organicSessions($token, $property->property_id, $from, $to));
                }
                $stored += DB::transaction(function () use ($business, $product, $property, $fetched): int {
                    // Another property may have been chosen while Google was answering; these figures are then nobody's.
                    $current = DB::table('seo_google_properties')->where('id', $property->id)->lockForUpdate()->first();
                    if ($current === null || $current->property_id !== $property->property_id || $current->last_synced_at !== $property->last_synced_at) {
                        return 0;
                    }
                    $count = 0;
                    foreach ($fetched as $dimension => $rows) {
                        $count += $this->store($business->id, $product, $dimension, $rows);
                    }
                    DB::table('seo_google_properties')->where('id', $property->id)->update(['last_synced_at' => now(), 'last_error' => null]);

                    return $count;
                });
            } catch (GoogleSeoError $e) {
                DB::table('seo_google_properties')->where('id', $property->id)->update(['last_error' => mb_substr($e->getMessage(), 0, 250)]);
            }
        }
        DB::table('seo_google_metrics')->where('business_id', $business->id)->where('date', '<', now()->subDays(500)->toDateString())->delete();

        return $stored;
    }

    private function store(int $businessId, GoogleConnectionProduct $product, string $dimension, array $rows): int
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('seo_google_metrics')->upsert(array_map(fn (array $r): array => [
                'business_id' => $businessId, 'product' => $product->value, 'date' => $r['date'], 'dimension' => $dimension,
                'item' => mb_substr($r['item'], 0, 255), 'item_hash' => sha1($r['item']), 'clicks' => $r['clicks'] ?? 0,
                'impressions' => $r['impressions'] ?? 0, 'position' => $r['position'] ?? null, 'sessions' => $r['sessions'] ?? 0,
                'conversions' => $r['conversions'] ?? 0,
            ], $chunk), ['business_id', 'product', 'date', 'dimension', 'item_hash'], ['clicks', 'impressions', 'position', 'sessions', 'conversions']);
        }

        return count($rows);
    }

    /**
     * Totals for one period, or null when the source is not connected: never zero standing in for "unknown".
     *
     * @return array{clicks: ?int, impressions: ?int, position: ?float, sessions: ?int, conversions: ?int, queries: list<array<string, mixed>>, pages: list<array<string, mixed>>}
     */
    public static function summary(int $businessId, \Illuminate\Support\Carbon $from, \Illuminate\Support\Carbon $to): array
    {
        $base = fn (string $product, string $dimension) => DB::table('seo_google_metrics')->where('business_id', $businessId)
            ->where('product', $product)->where('dimension', $dimension)->whereBetween('date', [$from->toDateString(), $to->toDateString()]);
        $gsc = $base('search_console', 'total')->selectRaw('count(*) as n, sum(clicks) as c, sum(impressions) as i, sum(position * impressions) as p')->first();
        $ga = $base('analytics', 'total')->selectRaw('count(*) as n, sum(sessions) as s, sum(conversions) as c')->first();
        $top = fn (string $dimension) => $base('search_console', $dimension)->groupBy('item_hash')
            ->selectRaw('max(item) as item, sum(clicks) as clicks, sum(impressions) as impressions, sum(position * impressions) / nullif(sum(impressions), 0) as position')
            ->orderByDesc('clicks')->orderByDesc('impressions')->limit(20)->get()->map(fn ($r) => ['item' => $r->item, 'clicks' => (int) $r->clicks,
                'impressions' => (int) $r->impressions, 'position' => $r->position === null ? null : round((float) $r->position, 1)])->all();

        return [
            'clicks' => $gsc->n ? (int) $gsc->c : null, 'impressions' => $gsc->n ? (int) $gsc->i : null,
            'position' => $gsc->n && $gsc->i > 0 ? round($gsc->p / $gsc->i, 1) : null,
            'sessions' => $ga->n ? (int) $ga->s : null, 'conversions' => $ga->n ? (int) $ga->c : null,
            'queries' => $gsc->n ? $top('query') : [], 'pages' => $gsc->n ? $top('page') : [],
        ];
    }
}
