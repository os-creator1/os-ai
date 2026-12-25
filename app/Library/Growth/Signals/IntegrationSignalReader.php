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

        [$calendarTotal, $calendarBroken] = $this->featureAllowed($business, PlatformFeature::Calendar) ? $this->calendars($business) : [0, 0];
        [$mailTotal, $mailBroken] = $this->mailboxes($business);
        $total += $calendarTotal + $mailTotal;

        if ($mailBroken > 0) {
            $broken[] = 'your business email';
        }

        $facts->population('calendar_sync', $calendarTotal);

        if ($calendarBroken > 0) {
            $facts->put('calendar_sync', 0, ['count' => $calendarBroken, 'uids' => []]);
        }

        $facts->population('broken', $total);

        if ($broken !== []) {
            $facts->put('broken', 0, ['count' => count($broken), 'providers' => $broken, 'uids' => []]);
        }
    }

    /**
     * External calendars belong to a person, so only those of staff who take
     * bookings at this Business's Locations are its concern.
     *
     * @return array{0: int, 1: int} connections, broken
     */
    private function calendars(Business $business): array
    {
        $staff = DB::table('staff_availability_rules as r')
            ->join('business_locations as l', 'l.id', '=', 'r.business_location_id')
            ->where('l.business_id', $business->id)
            ->distinct()
            ->pluck('r.staff_user_id');

        if ($staff->isEmpty()) {
            return [0, 0];
        }

        $rows = DB::table('external_calendar_connections')
            ->whereIn('user_id', $staff->all())
            ->whereIn('state', ['active', 'revoked'])
            ->get(['state', 'sync_failure_count']);

        return [$rows->count(), $rows->filter(fn ($r) => $r->state === 'revoked' || (int) $r->sync_failure_count >= 3)->count()];
    }

    /** @return array{0: int, 1: int} */
    private function mailboxes(Business $business): array
    {
        $rows = DB::table('business_email_accounts')->where('business_id', $business->id)->get(['state']);

        return [$rows->count(), $rows->where('state', 'revoked')->count()];
    }
}
