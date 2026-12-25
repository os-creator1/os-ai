<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Payments coming due (not yet late — the overdue rule owns those). */
final class DeadlineSignalReader extends SignalReader
{
    public function domain(): string
    {
        return 'deadlines';
    }

    public function feature(): ?PlatformFeature
    {
        return PlatformFeature::PaymentsContracts;
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $days = $this->limits->get('payment_due_days');

        $items = DB::table('business_documents as d')
            ->join('business_document_payment_schedule_items as i', 'i.business_document_version_id', '=', 'd.current_version_id')
            ->where('d.business_id', $business->id)
            ->where('i.status', 'pending')
            ->where(fn ($q) => $q->where('d.status', 'signed')
                ->orWhere(fn ($s) => $s->where('d.status', 'sent')->where('d.requires_signature', false)))
            ->orderBy('i.due_at')
            ->limit(self::ROW_CAP)
            ->get(['d.uid', 'd.business_location_id', 'i.amount_minor', 'i.currency_code', 'i.due_at']);

        $facts->population('upcoming_payments', $items->count());

        foreach ($items as $item) {
            if ($item->due_at !== null && $item->due_at >= $now->format('Y-m-d H:i:s') && $item->due_at <= $now->addDays($days)->format('Y-m-d H:i:s')) {
                $facts->hit('upcoming_payments', $item->business_location_id, $item->uid, (int) $item->amount_minor, $item->currency_code);
            }
        }
    }
}
