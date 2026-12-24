<?php

namespace App\Library\Voice;

use App\Models\BusinessVoiceCall;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Stores the carrier's own cost for a call leg (`call.cost`, sent only when call cost webhooks are enabled on the
 * Telnyx connection). One row per provider event, so a redelivery adds nothing. An event without a usable total
 * records nothing: an unknown cost is never written as zero.
 */
class VoiceCallCostRecorder
{
    public function record(string $eventId, array $payload, ?string $occurredAt, ?int $agencyChannelId = null): string
    {
        $total = $payload['total_cost'] ?? null;
        $currencies = array_values(array_unique(array_filter(array_map(fn ($p) => strtoupper((string) ($p['currency'] ?? '')), (array) ($payload['cost_parts'] ?? [])))));

        if (($payload['status'] ?? 'success') !== 'success' || ! is_numeric($total) || (float) $total < 0 || count($currencies) !== 1) {
            return 'ignored';
        }

        $controlId = (string) ($payload['call_control_id'] ?? '');
        $call = $controlId === '' ? null : $this->call($controlId, $agencyChannelId);

        try {
            $at = $occurredAt ? Carbon::parse($occurredAt) : now();
        } catch (Throwable) {
            $at = now();
        }

        $inserted = DB::table('voice_call_costs')->insertOrIgnore([
            'provider_event_id' => mb_substr($eventId, 0, 191),
            'business_id' => $call?->business_id,
            'business_voice_call_id' => $call?->id,
            'payer' => $agencyChannelId === null ? 'platform' : 'agency',
            'cost_micro' => (int) round(((float) $total) * 1_000_000),
            'currency' => $currencies[0],
            'billed_seconds' => is_numeric($payload['billed_duration_secs'] ?? null) ? (int) $payload['billed_duration_secs'] : null,
            'occurred_at' => $at,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $inserted === 1 ? 'recorded' : 'duplicate';
    }

    /** A leg may be the call itself, the browser leg, or a ringing leg of an inbound call. */
    private function call(string $controlId, ?int $agencyChannelId): ?BusinessVoiceCall
    {
        return BusinessVoiceCall::query()
            ->when($agencyChannelId !== null, fn ($q) => $q->where('agency_prospecting_channel_id', $agencyChannelId))
            ->where(fn ($q) => $q->where('telnyx_call_control_id', $controlId)->orWhere('agent_call_control_id', $controlId)
                ->orWhereIn('id', DB::table('business_voice_call_legs')->where('call_control_id', $controlId)->select('business_voice_call_id')))
            ->first();
    }
}
