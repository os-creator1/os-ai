<?php

namespace App\Library\AgencySeo;

use App\Library\AgencySeo\Geo\GeoRankProvider;
use App\Library\Seo\Rank\PlatformDataSpend;
use App\Models\AgencySeoCompetitor;
use App\Models\AgencySeoGeoScan;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Log;

/**
 * Real map-grid scans: Google Maps as seen from each point of an N×N grid. Always priced first, approved by the agency
 * owner, bought once (one scan row per approval, never retried into a second charge) and stored point by point.
 */
final class GeoScanner
{
    public const SIZES = [3, 5, 7];

    public const RADII_KM = [2, 5, 10, 15];

    public function __construct(
        private readonly GeoRankProvider $provider,
        private readonly AgencySeoContext $context,
    ) {}

    public function available(): bool
    {
        return (bool) config('agency_seo.geo_grid.enabled') && $this->provider->configured();
    }

    public function cost(int $size): int
    {
        return $size * $size * (int) config('agency_seo.geo_grid.cost_per_point_micros');
    }

    /** Raise the approval item for one scan. Nothing is bought here. */
    public function request(User $actor, Workspace $agency, Business $business, string $keyword, int $size, int $radiusKm): AgencySeoTask
    {
        $link = $this->context->relationship((int) $agency->id, $business);
        if ($link === null || ! $this->context->hasAuthority((int) $actor->id, $agency)) {
            throw new ExecutionRefused('That client is not available.');
        }
        if (! $this->available()) {
            throw new ExecutionRefused('Map-grid scans are switched off on this server. No scan was bought.');
        }
        if (! in_array($size, self::SIZES, true) || ! in_array($radiusKm, self::RADII_KM, true) || trim($keyword) === '') {
            throw new ExecutionRefused('Choose a search, a grid size and a radius.');
        }
        $location = $business->locations()->orderByDesc('is_primary')->orderBy('id')->get()
            ->first(fn ($l) => $l->isActive() && $l->latitude !== null && $l->longitude !== null);
        if ($location === null) {
            throw new ExecutionRefused('This client has no map position saved for its location.');
        }

        $keyword = mb_substr(trim($keyword), 0, 100);
        $subject = mb_substr($keyword.' '.$size.'x'.$size.' '.$radiusKm.'km', 0, 180);
        $cost = $this->cost($size);
        $payload = ['permission' => 'geo_scan', 'keyword' => $keyword, 'size' => $size, 'radius' => $radiusKm,
            'lat' => (float) $location->latitude, 'lng' => (float) $location->longitude];

        $task = AgencySeoTask::query()->firstOrNew(['agency_workspace_id' => $agency->id, 'business_id' => $business->id,
            'rule_id' => 'RANK-TRACK', 'subject' => $subject]);
        if ($task->exists && in_array($task->status, [TaskStatus::Approved, TaskStatus::Executing], true)) {
            return $task;
        }
        $task->fill([
            'relationship_id' => $link->id, 'category' => 'paid', 'action_type' => 'geo_scan', 'priority' => 'normal',
            'status' => TaskStatus::AwaitingApproval, 'title' => 'Run a '.$size.'×'.$size.' map grid scan for "'.$keyword.'"',
            'reason' => 'Shows where this business ranks across its area, not just from the city centre.',
            'expected_benefit' => 'Measured positions at '.($size * $size).' points.', 'risk' => 'A one-time provider charge.',
            'evidence' => [($size * $size).' points within '.$radiusKm.' km.'], 'current_value' => null,
            'proposed_value' => ['v' => $keyword], 'payload' => $payload, 'public_change' => false, 'cost_micros' => $cost,
            'recurring_cost' => false, 'input_hash' => TaskStore::hash(['current' => null, 'proposed' => $keyword, 'payload' => $payload, 'cost' => $cost, 'blocked' => false]),
            'approved_at' => null, 'approved_by_user_id' => null, 'failure_reason' => null, 'attempts' => 0,
        ])->save();

        return $task;
    }

    /** @return array{status: TaskStatus, message: string, cost: int} */
    public function execute(AgencySeoTask $task, Business $business): array
    {
        if (! $this->available()) {
            throw new ExecutionRefused('Map-grid scans are switched off. Nothing was bought.');
        }
        $p = $task->payload;
        if ($this->cost((int) $p['size']) > $task->cost_micros) {
            throw new ExecutionRefused('The price rose since approval. Nothing was bought; request the scan again.');
        }
        // One approval buys one scan: the key is the approval, so a re-run finds it instead of paying again.
        $key = $task->uid.':'.$task->approved_at?->getTimestamp();
        if (AgencySeoGeoScan::query()->where('idempotency_key', $key)->exists()) {
            throw new ExecutionRefused('This scan was already bought. Its results are on the client\'s Rankings tab.');
        }
        $agencyId = (int) $task->agency_workspace_id;
        $price = (int) $task->cost_micros;
        // Checked again in the same locked step that reserves the money.
        $guard = fn (): ?string => match (true) {
            $this->context->decision($agencyId, (int) $business->id, 'geo_scan') === Permissions::DISABLED => 'Map scans are switched off in Automation settings.',
            $this->context->paused($agencyId, (int) $business->id) => 'Automation is paused.',
            default => PlatformDataSpend::refusal($agencyId, $price) ?? AgencyBudget::refusal($agencyId, (int) $business->id, $price),
        };
        [$answered, $total, $cost] = $this->buy($agencyId, $business, (int) $task->relationship_id, $p, $price, $key, $guard);
        if ($answered === 0) {
            throw new ExecutionRefused('The provider returned no results'.($cost > 0 ? '; the amount it may have charged stays counted' : ' and nothing was charged').'. Request the scan again.');
        }

        return ['status' => TaskStatus::Completed, 'message' => 'Scanned '.$answered.' of '.$total.' points.', 'cost' => $cost];
    }

    /**
     * Buys one scan and stores it. Callers have checked authority and budget; the idempotency key makes a repeat fail
     * on the unique index before anything is bought.
     *
     * @param  array{keyword: string, size: int, radius: int|float, lat: float, lng: float}  $p
     * @return array{0: int, 1: int, 2: int} points answered, points asked, cost in micro-USD
     */
    public function buy(int $agencyId, Business $business, int $relationshipId, array $p, int $reserved, string $key, ?\Closure $guard = null): array
    {
        $scan = DataSpendLock::run(function () use ($agencyId, $business, $relationshipId, $p, $reserved, $key, $guard) {
            if ($guard !== null && ($reason = $guard()) !== null) {
                throw new ExecutionRefused($reason);
            }

            return AgencySeoGeoScan::query()->create([
                'agency_workspace_id' => $agencyId, 'business_id' => $business->id, 'relationship_id' => $relationshipId, 'keyword' => $p['keyword'],
                'grid_size' => $p['size'], 'radius_km' => $p['radius'], 'center_lat' => $p['lat'], 'center_lng' => $p['lng'],
                'status' => 'running', 'reserved_micros' => $reserved, 'provider' => $this->provider->key(), 'idempotency_key' => $key,
            ]);
        });

        $points = self::points((float) $p['lat'], (float) $p['lng'], (int) $p['size'], (float) $p['radius']);
        try {
            $results = $this->provider->search($p['keyword'], array_values($points));
        } catch (\Throwable $e) {
            // The charge is unknown: the reservation stays (actual_micros empty) and this scan is never bought again.
            $scan->update(['status' => 'failed', 'failure_reason' => 'The provider call failed.', 'completed_at' => now()]);
            Log::warning('Agency SEO map scan call failed.', ['scan' => $scan->id, 'exception' => $e::class]);
            throw new ExecutionRefused('The provider call failed, so what it charged is unknown. The reserved amount stays counted and it is not bought again.');
        }
        $name = self::fold($business->name);
        $host = self::host(ClientFacts::siteUrl($business));
        $answered = 0;
        $unknown = 0;
        $seen = [];
        $own = null;

        foreach (array_values($points) as $i => $point) {
            $items = $results[$i] ?? null;
            if ($items === false) {
                $unknown++;
                $items = null;
            }
            $position = null;
            foreach ((array) $items as $item) {
                if (($name !== '' && self::fold($item['name']) === $name) || ($host !== null && self::host($item['domain']) === $host)) {
                    $position ??= $item['position'];
                    $own ??= self::profile($item);
                } elseif ($item['position'] <= 3) {
                    $seen[$item['name']] ??= $item;
                }
            }
            $answered += $items === null ? 0 : 1;
            $scan->points()->create([
                'row' => $point['row'], 'col' => $point['col'], 'lat' => $point['lat'], 'lng' => $point['lng'],
                'status' => $items === null ? 'unavailable' : ($position === null ? 'not_found' : 'found'), 'position' => $position,
                'competitors' => $items === null ? null : array_map(fn ($i) => array_intersect_key($i, ['name' => 1, 'domain' => 1, 'position' => 1]), array_slice($items, 0, 3)),
            ]);
        }

        $cost = (int) round($reserved * ($answered + $unknown) / max(1, count($points)));
        $scan->update(['status' => $answered === 0 ? 'failed' : 'completed', 'actual_micros' => $cost, 'completed_at' => now(),
            'failure_reason' => $answered < count($points) ? (count($points) - $answered).' points could not be read.' : null]);

        if ($own !== null) {
            $client = $this->context->clientSettings($agencyId, (int) $business->id);
            $client->own_profile = $own + ['seen' => now()->toDateString()];
            $client->save();
        }
        foreach (array_slice($seen, 0, 10, true) as $competitor => $item) {
            $row = AgencySeoCompetitor::query()->firstOrNew(['agency_workspace_id' => $agencyId, 'business_id' => $business->id, 'name' => mb_substr((string) $competitor, 0, 160)]);
            if (! $row->exists) {
                $row->fill(['domain' => $item['domain'] ? mb_substr($item['domain'], 0, 190) : null, 'source' => 'scan', 'excluded' => false]);
            }
            if (($profile = self::profile($item)) !== null) {
                $row->metrics = ['maps' => $profile + ['seen' => now()->toDateString()]] + (array) $row->metrics;
            }
            $row->save();
        }
        return [$answered, count($points), $cost];
    }

    /** What Maps showed about a listing: category and rating, or null when the provider gave neither. */
    private static function profile(array $item): ?array
    {
        $profile = ['category' => $item['category'] ?? null, 'additional' => $item['additional'] ?? [],
            'rating' => $item['rating'] ?? null, 'reviews' => $item['reviews'] ?? null];

        return $profile['category'] === null && $profile['reviews'] === null && $profile['rating'] === null ? null : $profile;
    }

    /** @return list<array{row: int, col: int, lat: float, lng: float}> */
    public static function points(float $lat, float $lng, int $size, float $radiusKm): array
    {
        $step = $size > 1 ? 2 * $radiusKm / ($size - 1) : 0;
        $out = [];
        for ($row = 0; $row < $size; $row++) {
            for ($col = 0; $col < $size; $col++) {
                $north = $radiusKm - $row * $step;
                $east = -$radiusKm + $col * $step;
                $out[] = ['row' => $row, 'col' => $col, 'lat' => round($lat + $north / 111.32, 6),
                    'lng' => round($lng + $east / (111.32 * max(0.1, cos(deg2rad($lat)))), 6)];
            }
        }

        return $out;
    }

    /** Coverage figures for one scan's points. Unavailable points are left out of every denominator. */
    public static function summary(iterable $points): array
    {
        $all = collect($points);
        $measured = $all->where('status', '!=', 'unavailable');
        $found = $measured->where('status', 'found');
        $n = $measured->count();
        $pct = fn (int $k): ?int => $n === 0 ? null : (int) round(100 * $k / $n);

        return [
            'points' => $all->count(), 'measured' => $n,
            'average' => $found->isEmpty() ? null : round($found->avg('position'), 1),
            'top3' => $pct($found->where('position', '<=', 3)->count()),
            'top10' => $pct($found->where('position', '<=', 10)->count()),
            'found' => $pct($found->count()),
        ];
    }

    private static function fold(?string $name): string
    {
        return preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', mb_strtolower((string) $name)) ?? '';
    }

    private static function host(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        $host = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST);

        return $host ? preg_replace('/^www\./', '', strtolower($host)) : null;
    }
}
