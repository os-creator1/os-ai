<?php

namespace App\Library\OwnerApp\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** What the owner wants to be told about, when, and above which thresholds. One row for the platform. */
final class OwnerNotificationSettings
{
    /** type => [name in the app, the ONLY words a lock screen shows] */
    public const TYPES = [
        'registration' => ['New registrations', 'New sign-up'],
        'paid_subscription' => ['New paid subscriptions', 'New paying customer'],
        'trial_ending' => ['Trials ending', 'A trial needs attention'],
        'cancellation' => ['Cancellations', 'A subscription was cancelled'],
        'payment_failed' => ['Failed payments', 'A payment failed'],
        'platform_failure' => ['Platform failures', 'The platform needs attention'],
        'spending' => ['Unexpected provider spending', 'Spending needs attention'],
        'integration' => ['Failed integrations', 'An integration failed'],
        'website_down' => ['Website downtime', 'A website is down'],
        'ssl_expiry' => ['SSL expiry', 'A certificate needs attention'],
    ];

    public function get(): array
    {
        $stored = json_decode((string) DB::table('owner_notification_settings')->orderBy('id')->value('preferences'), true) ?: [];

        return [
            'types' => array_merge(array_fill_keys(array_keys(self::TYPES), true), array_intersect_key($stored['types'] ?? [], self::TYPES)),
            'quiet_start' => $stored['quiet_start'] ?? null,
            'quiet_end' => $stored['quiet_end'] ?? null,
            'timezone' => $stored['timezone'] ?? 'UTC',
            'trial_days' => (int) ($stored['trial_days'] ?? 3),
            'ssl_days' => (int) ($stored['ssl_days'] ?? 14),
            'spend_floor_usd' => (float) ($stored['spend_floor_usd'] ?? config('owner.spend_spike_floor_microusd') / 1e6),
        ];
    }

    /** @param array<string, mixed> $changes already validated */
    public function save(array $changes): array
    {
        $next = array_merge($this->get(), $changes);
        $next['types'] = array_merge($this->get()['types'], array_intersect_key((array) ($changes['types'] ?? []), self::TYPES));
        $id = DB::table('owner_notification_settings')->orderBy('id')->value('id');
        DB::table('owner_notification_settings')->updateOrInsert(['id' => $id ?? 1],
            ['preferences' => json_encode($next), 'updated_at' => now(), 'created_at' => now()]);

        return $this->get();
    }

    /** Inside quiet hours a push waits; it is still recorded in the app. */
    public function quiet(?CarbonImmutable $at = null): bool
    {
        $s = $this->get();

        if ($s['quiet_start'] === null || $s['quiet_end'] === null || $s['quiet_start'] === $s['quiet_end']) {
            return false;
        }

        $time = ($at ?? CarbonImmutable::now())->setTimezone($s['timezone'])->format('H:i');

        return $s['quiet_start'] < $s['quiet_end']
            ? $time >= $s['quiet_start'] && $time < $s['quiet_end']
            : $time >= $s['quiet_start'] || $time < $s['quiet_end'];
    }
}
