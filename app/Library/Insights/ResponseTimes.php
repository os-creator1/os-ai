<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Median minutes from a customer's first unanswered message to the next
 * outgoing one. Unanswered streaks are not counted here (they are the
 * awaiting-reply finding), so this is the speed of the replies that happened.
 */
final class ResponseTimes
{
    private const ROW_CAP = 20000;

    /** A message recorded as not sent answered nobody. Older rows carry no status. */
    public static function exceptFailedSends(\Illuminate\Database\Query\Builder $query): \Illuminate\Database\Query\Builder
    {
        return $query->where(fn ($q) => $q->whereNull('m.send_status')->orWhereNotIn('m.send_status', ['failed', 'delivery_failed']));
    }

    /** @return array{median_minutes: int, sample: int} */
    public function measure(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = self::exceptFailedSends(DB::table('chat_boxes as b'))
            ->join('chat_box_messages as m', 'm.box_id', '=', 'b.id')
            ->where('b.business_id', $business->id)
            ->where('m.created_at', '>=', $from)
            ->where('m.created_at', '<', $to)
            ->whereIn('m.direction', ['incoming', 'outgoing'])
            ->orderByDesc('m.id')
            ->limit(self::ROW_CAP)
            ->get(['m.id', 'm.box_id', 'm.direction', 'm.created_at']);

        $waitingSince = [];
        $minutes = [];

        foreach ($rows->sortBy([['box_id', 'asc'], ['created_at', 'asc'], ['id', 'asc']]) as $row) {
            if ($row->direction === 'incoming') {
                $waitingSince[$row->box_id] ??= $row->created_at;
            } elseif (isset($waitingSince[$row->box_id])) {
                $minutes[] = max(0, intdiv(strtotime($row->created_at) - strtotime($waitingSince[$row->box_id]), 60));
                unset($waitingSince[$row->box_id]);
            }
        }

        sort($minutes);
        $n = count($minutes);
        $median = $n === 0 ? 0 : (int) round(($minutes[intdiv($n - 1, 2)] + $minutes[intdiv($n, 2)]) / 2);

        return ['median_minutes' => $median, 'sample' => $n];
    }
}
