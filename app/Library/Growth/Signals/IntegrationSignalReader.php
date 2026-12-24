<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Connections that stopped working on their own (revoked, expired, restricted,
 * failed). A connection the owner disconnected is a choice, not a fault. Only
 * stored state is read; no provider is called.
 */
final class IntegrationSignalReader extends SignalReader
{
    /** table => [state column, broken states, owner-facing name] */
    private const CONNECTIONS = [
        'business_google_connections' => ['state', ['revoked'], 'Google'],
        'business_meta_connections' => ['state', ['revoked', 'expired'], 'Meta'],
        'business_stripe_connections' => ['status', ['restricted'], 'Stripe'],
        'zoom_connections' => ['state', ['failed', 'revoked'], 'Zoom'],
    ];

    public function domain(): string
    {
        return 'integrations';
    }

    public function feature(): ?PlatformFeature
    {
        return null;
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $total = 0;
        $broken = [];

        foreach (self::CONNECTIONS as $table => [$column, $states, $name]) {
            $counts = DB::table($table)->where('business_id', $business->id)->groupBy($column)->selectRaw("{$column} AS s, COUNT(*) AS c")->pluck('c', 's');
            $total += (int) $counts->sum();

            if ((int) $counts->only($states)->sum() > 0) {
                $broken[] = $name;
            }
        }

        $facts->population('broken', $total);

        if ($broken !== []) {
            $facts->put('broken', 0, ['count' => count($broken), 'providers' => $broken, 'uids' => []]);
        }
    }
}
