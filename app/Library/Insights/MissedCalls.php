<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Models\Business;
use App\Models\BusinessVoiceCall;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one definition of "a missed call nobody followed up": an inbound call
 * recorded as missed with no later call either way, and no later text, for
 * that number. Used by the recommendation and by the revenue engine.
 */
final class MissedCalls
{
    private const CALL_CAP = 500;

    private const MESSAGE_CAP = 2000;

    /** @return array{0: int, 1: Collection<int, BusinessVoiceCall>} inbound calls looked at, unfollowed missed calls */
    public static function unfollowed(Business $business, CarbonImmutable $since): array
    {
        $inbound = BusinessVoiceCall::query()
            ->where('business_id', $business->id)
            ->where('direction', 'inbound')
            ->where('created_at', '>=', $since)
            ->orderByDesc('id')
            ->limit(self::CALL_CAP)
            ->get(['id', 'from_hash', 'outcome', 'caller_number', 'contact_id', 'created_at']);

        $missed = $inbound->where('outcome', 'missed')->whereNotNull('from_hash')->sortBy('created_at')->keyBy('from_hash');

        if ($missed->isEmpty()) {
            return [$inbound->count(), collect()];
        }

        $laterOut = BusinessVoiceCall::query()->where('business_id', $business->id)->where('direction', 'outbound')
            ->where('created_at', '>=', $since)->whereIn('to_hash', $missed->keys()->all())->get(['to_hash', 'created_at']);
        $laterAnswered = $inbound->whereIn('outcome', ['answered', 'forwarded']);

        $texted = ResponseTimes::exceptFailedSends(DB::table('chat_boxes as b'))
            ->join('chat_box_messages as m', 'm.box_id', '=', 'b.id')
            ->where('b.business_id', $business->id)
            ->where('m.direction', 'outgoing')
            ->where('m.created_at', '>=', $since)
            ->orderByDesc('m.id')
            ->limit(self::MESSAGE_CAP)
            ->get(['b.to', 'm.created_at']);

        $textedAt = [];

        foreach ($texted as $row) {
            $digits = preg_replace('/\D+/', '', (string) $row->to);
            $textedAt[$digits] = max($textedAt[$digits] ?? '', (string) $row->created_at);
        }

        $unfollowed = $missed->reject(function (BusinessVoiceCall $call, string $hash) use ($laterOut, $laterAnswered, $textedAt): bool {
            return $laterOut->contains(fn ($c) => $c->to_hash === $hash && $c->created_at >= $call->created_at)
                || $laterAnswered->contains(fn ($c) => $c->from_hash === $hash && $c->created_at >= $call->created_at)
                || ($textedAt[preg_replace('/\D+/', '', (string) $call->caller_number)] ?? '') >= $call->created_at->format('Y-m-d H:i:s');
        });

        return [$inbound->count(), $unfollowed->values()];
    }
}
