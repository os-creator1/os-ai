<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Library\Insights\ResponseTimes;
use App\Library\Insights\InsightThresholds;
use App\Models\Business;
use App\Models\BusinessVoiceCall;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Reply speed, missed calls and SMS delivery, from message and call rows. */
final class ResponseSignalReader extends SignalReader
{
    public function __construct(InsightThresholds $limits, private readonly ResponseTimes $times)
    {
        parent::__construct($limits);
    }

    public function domain(): string
    {
        return 'responses';
    }

    public function feature(): ?PlatformFeature
    {
        return PlatformFeature::Conversations;
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $this->slowReplies($business, $now, $facts);
        $this->missedCalls($business, $now, $facts);
        $this->smsFailures($business, $now, $facts);
    }

    private function slowReplies(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $current = $this->times->measure($business, $now->subDays(30), $now);
        $facts->population('slow_response', $current['sample']);

        if ($current['sample'] < $this->limits->get('min_response_sample') || $current['median_minutes'] <= $this->limits->get('slow_response_minutes')) {
            return;
        }

        $previous = $this->times->measure($business, $now->subDays(60), $now->subDays(30));

        $facts->put('slow_response', 0, [
            'count' => $current['sample'],
            'median_minutes' => $current['median_minutes'],
            'previous_median_minutes' => $previous['sample'] >= $this->limits->get('min_response_sample') ? $previous['median_minutes'] : null,
            'threshold_minutes' => $this->limits->get('slow_response_minutes'),
            'window_days' => 30,
            'uids' => [],
        ]);
    }

    private function missedCalls(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $since = $now->subDays($this->limits->get('missed_call_window_days'));

        $inbound = BusinessVoiceCall::query()
            ->where('business_id', $business->id)
            ->where('direction', 'inbound')
            ->where('created_at', '>=', $since)
            ->orderByDesc('id')
            ->limit(500)
            ->get(['id', 'from_hash', 'outcome', 'caller_number', 'created_at']);

        $facts->population('missed_calls', $inbound->count());
        $missed = $inbound->where('outcome', 'missed')->whereNotNull('from_hash')->sortBy('created_at')->keyBy('from_hash');

        if ($missed->isEmpty()) {
            return;
        }

        // Followed up = a later call with that number either way, or a later text to it.
        $laterOut = BusinessVoiceCall::query()->where('business_id', $business->id)->where('direction', 'outbound')
            ->where('created_at', '>=', $since)->whereIn('to_hash', $missed->keys()->all())->get(['to_hash', 'created_at']);
        $laterAnswered = $inbound->whereIn('outcome', ['answered', 'forwarded']);

        $texted = DB::table('chat_boxes as b')
            ->join('chat_box_messages as m', 'm.box_id', '=', 'b.id')
            ->where('b.business_id', $business->id)
            ->where('m.direction', 'outgoing')
            ->where('m.created_at', '>=', $since)
            ->orderByDesc('m.id')
            ->limit(self::ROW_CAP)
            ->get(['b.to', 'm.created_at']);

        $textedAt = [];

        foreach ($texted as $row) {
            $digits = preg_replace('/\D+/', '', (string) $row->to);
            $textedAt[$digits] = max($textedAt[$digits] ?? '', (string) $row->created_at);
        }

        foreach ($missed as $hash => $call) {
            $at = $call->created_at;
            $followed = $laterOut->contains(fn ($c) => $c->to_hash === $hash && $c->created_at >= $at)
                || $laterAnswered->contains(fn ($c) => $c->from_hash === $hash && $c->created_at >= $at)
                || ($textedAt[preg_replace('/\D+/', '', (string) $call->caller_number)] ?? '') >= $at->format('Y-m-d H:i:s');

            if (! $followed) {
                $facts->hit('missed_calls', null);
            }
        }
    }

    private function smsFailures(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $row = DB::table('reports')
            ->where('business_id', $business->id)
            ->where('direction', 'outgoing')
            ->where('created_at', '>=', $now->subDays(30))
            ->selectRaw('COUNT(*) AS sent, SUM(CASE WHEN ' . \App\Library\Analytics\BusinessAnalyticsQueries::CONFIRMED_FAILED_SQL . ' THEN 1 ELSE 0 END) AS failed')
            ->first();

        $sent = (int) ($row->sent ?? 0);
        $failed = (int) ($row->failed ?? 0);
        $facts->population('sms_failures', $sent);

        if ($sent < $this->limits->get('min_rate_sample') || $failed * 100 < $sent * $this->limits->get('sms_failure_percent')) {
            return;
        }

        $facts->put('sms_failures', 0, [
            'count' => $failed, 'sent' => $sent, 'percent' => (int) round($failed * 100 / $sent),
            'threshold_percent' => $this->limits->get('sms_failure_percent'), 'window_days' => 30, 'uids' => [],
        ]);
    }
}
