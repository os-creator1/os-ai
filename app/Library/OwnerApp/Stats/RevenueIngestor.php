<?php

namespace App\Library\OwnerApp\Stats;

use App\Models\PlatformSubscriptionEvent;
use App\Models\PlatformSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Subscription money actually collected (or failed). The platform keeps no invoice table, so the amounts are read from
 * the verified `invoice.paid` / `invoice.payment_failed` webhook payloads already stored (encrypted) in
 * platform_subscription_events, BEFORE retention purges them. Read-only on billing data; idempotent per invoice and
 * outcome; no Stripe call.
 */
class RevenueIngestor
{
    private const TYPES = ['invoice.paid' => 'paid', 'invoice.payment_failed' => 'failed'];

    public function ingest(int $limit = 500): int
    {
        $added = 0;
        $cursor = 0;

        do {
            $events = PlatformSubscriptionEvent::query()->whereIn('event_type', array_keys(self::TYPES))
                ->whereNull('payload_purged_at')->where('id', '>', $cursor)->orderBy('id')->limit($limit)->get();

            foreach ($events as $event) {
                $cursor = $event->id;
                $added += $this->record($event) ? 1 : 0;
            }
        } while ($events->count() === $limit);

        return $added;
    }

    private function record(PlatformSubscriptionEvent $event): bool
    {
        try {
            $object = json_decode((string) $event->payload_encrypted, true)['data']['object'] ?? null;
        } catch (Throwable) {
            return false;
        }

        $outcome = self::TYPES[$event->event_type];
        $amount = is_array($object) ? ($outcome === 'paid' ? ($object['amount_paid'] ?? null) : ($object['amount_due'] ?? null)) : null;
        $currency = strtoupper((string) ($object['currency'] ?? ''));
        $invoice = (string) ($object['id'] ?? '');

        if (! is_int($amount) || strlen($currency) !== 3 || $invoice === '') {
            return false;
        }

        $workspaceId = $event->platform_subscription_id !== null
            ? PlatformSubscription::query()->whereKey($event->platform_subscription_id)->value('workspace_id')
            : PlatformSubscription::query()->where('provider_customer_id', $event->provider_customer_id)->whereNotNull('provider_customer_id')->value('workspace_id');

        // Not one of our platform subscriptions (another product on the same Stripe account): not platform revenue.
        if ($workspaceId === null) {
            return false;
        }

        $paidAt = $object['status_transitions']['paid_at'] ?? null;
        $at = $outcome === 'paid' && is_int($paidAt)
            ? CarbonImmutable::createFromTimestampUTC($paidAt)
            : ($event->provider_created_at ?? $event->created_at);

        return DB::table('owner_platform_payments')->insertOrIgnore([
            'provider_invoice_id' => $invoice, 'outcome' => $outcome, 'workspace_id' => $workspaceId,
            'currency_code' => $currency, 'amount_minor' => $amount, 'occurred_at' => $at,
        ]) === 1;
    }
}
