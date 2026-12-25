<?php

declare(strict_types=1);

namespace App\Library\Insights\Revenue;

use App\Library\Insights\ResponseTimes;
use App\Library\Insights\InsightThresholds;
use App\Library\Insights\MissedCalls;
use App\Library\Growth\GrowthMoney;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Money a Business may be losing, from its own records.
 *
 * NO DOUBLE COUNTING: each customer appears once, under the first category in
 * CATEGORIES that applies to them; the other reasons are listed on that entry
 * but add no money, except that separate overdue amounts (balance and deposit)
 * are both owed and so both count. This under-counts rather than over-counts.
 *
 * THREE KINDS OF FIGURE, never added together and never across currencies:
 *   owed      agreed by the customer and overdue (invoices and deposits)
 *   potential the value written on an open deal or unsigned quote
 *   estimated the Business's own average booking value, only when it has at
 *             least MIN_WON_FOR_AVERAGE valued bookings in the last year
 * None of it is guaranteed revenue.
 */
class RevenueOpportunities
{
    /** key => label, in priority order */
    public const CATEGORIES = [
        'unpaid_invoice' => 'Unpaid invoices',
        'overdue_deposit' => 'Overdue deposits',
        'quote_no_follow_up' => 'Quotes with no follow-up',
        'unanswered_lead' => 'Leads that never got a reply',
        'missed_call' => 'Missed calls with no callback',
        'stopped_replying' => 'Leads that stopped replying',
        'unavailable_date' => 'Asked for a date you had already booked',
        'stuck_deal' => 'Deals stuck in a stage',
        'recurring_date' => 'Past customers whose event date is coming round again',
        'repeat_customer' => 'Repeat customers who have not rebooked',
    ];

    private const BASIS = [
        'unpaid_invoice' => 'owed', 'overdue_deposit' => 'owed', 'quote_no_follow_up' => 'potential', 'unanswered_lead' => 'potential',
        'missed_call' => 'potential', 'stopped_replying' => 'potential', 'unavailable_date' => 'potential', 'stuck_deal' => 'potential',
        'recurring_date' => 'potential', 'repeat_customer' => 'potential',
    ];

    public const MIN_WON_FOR_AVERAGE = 5;

    private const CAP = 1000;

    public function __construct(private readonly InsightThresholds $limits)
    {
    }

    /**
     * @param  array<int, string>  $sections  what the reader may see (crm, documents, conversations, calendar)
     * @return array<string, mixed>
     */
    public function analyse(Business $business, array $sections, ?CarbonImmutable $now = null, int $perCategory = 10): array
    {
        $now ??= CarbonImmutable::now();
        $can = fn (string $s) => in_array($s, $sections, true);

        $found = [];

        if ($can('documents')) {
            $found = array_merge($found, $this->overdueDocuments($business, $now), $this->quotesWithoutFollowUp($business, $now));
        }

        if ($can('crm')) {
            $found = array_merge($found, $this->deals($business, $now), $this->pastCustomers($business, $now));
        }

        if ($can('conversations')) {
            $found = array_merge($found, $this->missedCalls($business, $now));

            if ($can('crm')) {
                $found = array_merge($found, $this->stoppedReplying($business, $now));
            }
        }

        $entries = $this->deduplicate($found);
        $average = $can('crm') ? $this->averageBooking($business, $now) : null;

        foreach ($entries as &$entry) {
            // "Potential" without a written value may use the historical average, and says so.
            if ($entry['basis'] === 'potential' && $entry['value_minor'] === null && $average !== null) {
                $entry = array_merge($entry, ['basis' => 'estimated', 'value_minor' => $average['value_minor'], 'currency' => $average['currency']]);
            }

            if ($entry['value_minor'] === null) {
                $entry['basis'] = 'unknown';
            }
        }
        unset($entry);

        $order = array_flip(array_keys(self::CATEGORIES));
        $entries = collect($entries)->sortBy(fn (array $e) => [$order[$e['category']], -(int) $e['value_minor'], $e['since']])->values();

        return [
            'as_of' => $now->toIso8601String(),
            'customers' => $entries->count(),
            'totals' => $this->totals($entries),
            'categories' => $entries->groupBy('category')->map(fn (Collection $group, string $key) => [
                'key' => $key,
                'label' => self::CATEGORIES[$key],
                'count' => $group->count(),
                'totals' => $this->totals($group),
                'records' => $group->take($perCategory)->values()->all(),
            ])->values()->all(),
            'estimate' => $average === null ? null : $average + [
                'label' => GrowthMoney::format($average['value_minor'], $average['currency']),
            ],
            'assumptions' => array_values(array_filter([
                'Each customer is counted once, under the most urgent reason.',
                '"Owed" is agreed and overdue. "Potential" is the value written on an open deal or quote. Neither potential nor estimated amounts are guaranteed revenue.',
                $average === null
                    ? 'No amount is estimated where none is written: fewer than ' . self::MIN_WON_FOR_AVERAGE . ' valued bookings in the last year.'
                    : '"Estimated" uses your average booking of ' . GrowthMoney::format($average['value_minor'], $average['currency']) . ' from ' . $average['sample'] . ' bookings in the last year.',
            ])),
        ];
    }

    /** One entry per customer: the highest-priority reason wins and keeps its own money. */
    private function deduplicate(array $found): array
    {
        $order = array_flip(array_keys(self::CATEGORIES));
        usort($found, fn (array $a, array $b) => [$order[$a['category']], $a['since']] <=> [$order[$b['category']], $b['since']]);

        $entries = [];

        foreach ($found as $item) {
            $key = $item['key'];

            if (! isset($entries[$key])) {
                $entries[$key] = $item + ['also' => []];

                continue;
            }

            if ($entries[$key]['category'] === $item['category']) {
                // Several overdue amounts, or deals, of one kind for one customer add up (same currency only).
                if ($item['value_minor'] !== null && $item['currency'] === $entries[$key]['currency']) {
                    $entries[$key]['value_minor'] += $item['value_minor'];
                } elseif ($entries[$key]['value_minor'] === null) {
                    $entries[$key]['value_minor'] = $item['value_minor'];
                    $entries[$key]['currency'] = $item['currency'];
                }
            } else {
                // A balance and a deposit are separate amounts owed, so both count. Nothing else adds up across reasons.
                if ($item['basis'] === 'owed' && $entries[$key]['basis'] === 'owed' && $item['value_minor'] !== null
                    && $item['currency'] === $entries[$key]['currency']) {
                    $entries[$key]['value_minor'] += $item['value_minor'];
                }

                if (! in_array(self::CATEGORIES[$item['category']], $entries[$key]['also'], true)) {
                    $entries[$key]['also'][] = self::CATEGORIES[$item['category']];
                }
            }
        }

        return array_values($entries);
    }

    private function totals(Collection $entries): array
    {
        $totals = ['owed' => [], 'potential' => [], 'estimated' => []];

        foreach ($entries as $e) {
            if ($e['value_minor'] !== null && isset($totals[$e['basis']])) {
                $totals[$e['basis']][$e['currency']] = ($totals[$e['basis']][$e['currency']] ?? 0) + $e['value_minor'];
            }
        }

        return $totals;
    }

    /** @return array<string, mixed> one finding; `key` is the customer it belongs to */
    private function item(string $category, ?int $contactId, string $fallback, ?int $value, ?string $currency, mixed $since, string $record, string $uid, string $label): array
    {
        $valid = $value !== null && $value > 0 && $currency !== null && $currency !== '';

        return [
            'key' => $contactId !== null ? 'contact:' . $contactId : $fallback,
            'category' => $category,
            'basis' => self::BASIS[$category],
            'value_minor' => $valid ? $value : null,
            'currency' => $valid ? $currency : null,
            'since' => (string) $since,
            'record' => $record,
            'uid' => $uid,
            'label' => $label,
        ];
    }

    private function overdueDocuments(Business $business, CarbonImmutable $now): array
    {
        return DB::table('business_documents as d')
            ->join('business_document_payment_schedule_items as i', 'i.business_document_version_id', '=', 'd.current_version_id')
            ->where('d.business_id', $business->id)
            ->where('i.status', 'pending')
            ->where('i.due_at', '<', $now)
            ->where(fn ($q) => $q->where('d.status', 'signed')->orWhere(fn ($s) => $s->where('d.status', 'sent')->where('d.requires_signature', false)))
            ->orderBy('i.due_at')
            ->limit(self::CAP)
            ->get(['d.uid', 'd.title', 'd.contact_id', 'i.kind', 'i.amount_minor', 'i.currency_code', 'i.due_at'])
            ->map(fn ($r) => $this->item($r->kind === 'deposit' ? 'overdue_deposit' : 'unpaid_invoice', $r->contact_id, 'document:' . $r->uid,
                (int) $r->amount_minor, $r->currency_code, $r->due_at, 'document', $r->uid, (string) $r->title))
            ->all();
    }

    /** Sent, unsigned proposals older than the follow-up window with no message to the customer since. */
    private function quotesWithoutFollowUp(Business $business, CarbonImmutable $now): array
    {
        $quotes = DB::table('business_documents as d')
            ->leftJoin('business_document_versions as v', 'v.id', '=', 'd.current_version_id')
            ->where('d.business_id', $business->id)
            ->where('d.kind', 'proposal')
            ->where('d.status', 'sent')
            ->where('d.sent_at', '<', $now->subDays($this->limits->get('quote_follow_up_days')))
            ->where('d.sent_at', '>=', $now->subDays(180))
            ->orderBy('d.sent_at')
            ->limit(self::CAP)
            ->get(['d.uid', 'd.title', 'd.contact_id', 'd.sent_at', 'd.currency_code', 'v.total_minor']);

        $contacted = $this->lastOutbound($business, $quotes->pluck('contact_id')->filter()->unique()->all());

        return $quotes
            ->reject(fn ($q) => ($contacted[$q->contact_id] ?? '') > (string) CarbonImmutable::parse($q->sent_at)->addHour())
            ->map(fn ($q) => $this->item('quote_no_follow_up', $q->contact_id, 'document:' . $q->uid,
                $q->total_minor === null ? null : (int) $q->total_minor, $q->currency_code, $q->sent_at, 'document', $q->uid, (string) $q->title))
            ->values()->all();
    }

    /** @return array<int, string> contact id => latest outgoing text or email */
    private function lastOutbound(Business $business, array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }

        $texts = ResponseTimes::exceptFailedSends(DB::table('chat_boxes as b'))->join('chat_box_messages as m', 'm.box_id', '=', 'b.id')
            ->where('b.business_id', $business->id)->whereIn('b.contact_id', $contactIds)->where('m.direction', 'outgoing')
            ->groupBy('b.contact_id')->selectRaw('b.contact_id AS id, MAX(m.created_at) AS at')->pluck('at', 'id')->all();
        $emails = DB::table('business_email_messages')->where('business_id', $business->id)->whereIn('contact_id', $contactIds)
            ->where('direction', 'outbound')->where('status', '!=', 'failed')->groupBy('contact_id')->selectRaw('contact_id AS id, MAX(created_at) AS at')->pluck('at', 'id')->all();

        foreach ($emails as $id => $at) {
            $texts[$id] = max((string) ($texts[$id] ?? ''), (string) $at);
        }

        return $texts;
    }

    /** Unanswered, stuck and unavailable-date findings from the open deals. */
    private function deals(Business $business, CarbonImmutable $now): array
    {
        $open = DB::table('crm_opportunities')
            ->where('business_id', $business->id)
            ->where('status', 'open')
            ->orderByDesc('id')
            ->limit(self::CAP * 2)
            ->get(['uid', 'title', 'contact_id', 'value_minor', 'currency_code', 'contact_status', 'created_at', 'stage_entered_at', 'event_date']);

        $capacity = max(1, (int) config('business_insights.events.daily_capacity', 1));
        $dates = $open->pluck('event_date')->filter(fn ($d) => $d !== null && $d >= $now->toDateString())->unique()->values()->all();
        $full = $dates === [] ? collect() : DB::table('crm_opportunities')->where('business_id', $business->id)->where('status', 'won')
            ->whereIn('event_date', $dates)->groupBy('event_date')->havingRaw('COUNT(*) >= ?', [$capacity])->pluck('event_date')->flip();

        $unanswered = $now->subHours(24);
        $stuck = $now->subDays($this->limits->get('stuck_deal_days'));
        $out = [];

        foreach ($open as $d) {
            $make = fn (string $category, mixed $since) => $this->item($category, $d->contact_id, 'deal:' . $d->uid,
                $d->value_minor === null ? null : (int) $d->value_minor, $d->currency_code, $since, 'deal', $d->uid, (string) $d->title);

            if ($d->contact_status === 'no_contact' && $d->created_at < $unanswered) {
                $out[] = $make('unanswered_lead', $d->created_at);
            }

            if ($d->event_date !== null && $full->has($d->event_date)) {
                $out[] = $make('unavailable_date', $d->event_date);
            }

            if ($d->stage_entered_at !== null && $d->stage_entered_at < $stuck) {
                $out[] = $make('stuck_deal', $d->stage_entered_at);
            }
        }

        return $out;
    }

    /** Past customers with nothing open: an anniversary coming up, or two or more bookings and none lately. */
    private function pastCustomers(Business $business, CarbonImmutable $now): array
    {
        $won = DB::table('crm_opportunities')
            ->where('business_id', $business->id)
            ->where('status', 'won')
            ->whereNotNull('contact_id')
            ->where('won_at', '>=', $now->subYears(3))
            ->orderByDesc('won_at')
            ->limit(self::CAP * 3)
            ->get(['uid', 'title', 'contact_id', 'value_minor', 'currency_code', 'won_at', 'event_date']);

        $openContacts = DB::table('crm_opportunities')->where('business_id', $business->id)->where('status', 'open')
            ->whereNotNull('contact_id')->distinct()->pluck('contact_id')->flip();
        $horizon = $this->limits->get('recurring_date_horizon_days');
        $out = [];

        foreach ($won->groupBy('contact_id') as $contactId => $bookings) {
            if ($openContacts->has($contactId)) {
                continue;
            }

            $latest = $bookings->first();
            $event = $bookings->pluck('event_date')->filter()->max();

            // Nothing already booked in the future, and the last event's anniversary falls soon.
            if ($event !== null && $event < $now->toDateString()) {
                // The next anniversary still to come, however many years ago the event was.
                $date = CarbonImmutable::parse($event);
                $years = max(1, $now->year - $date->year);
                $next = $date->addYearsNoOverflow($years);

                if ($next->lt($now->startOfDay())) {
                    $next = $date->addYearsNoOverflow($years + 1);
                }

                if ($next->gte($now->startOfDay()) && $next->lte($now->addDays($horizon))) {
                    $out[] = $this->item('recurring_date', (int) $contactId, 'deal:' . $latest->uid,
                        $latest->value_minor === null ? null : (int) $latest->value_minor, $latest->currency_code, $next->toDateString(), 'deal', $latest->uid, (string) $latest->title);
                }
            }

            if ($bookings->count() >= 2 && ($event === null || $event < $now->toDateString())
                && $latest->won_at < $now->subDays($this->limits->get('repeat_after_days'))) {
                $out[] = $this->item('repeat_customer', (int) $contactId, 'deal:' . $latest->uid,
                    $latest->value_minor === null ? null : (int) $latest->value_minor, $latest->currency_code, $latest->won_at, 'deal', $latest->uid, (string) $latest->title);
            }
        }

        return $out;
    }

    private function missedCalls(Business $business, CarbonImmutable $now): array
    {
        [, $calls] = MissedCalls::unfollowed($business, $now->subDays($this->limits->get('missed_call_window_days')));

        return $calls->map(fn ($c) => $this->item('missed_call', $c->contact_id === null ? null : (int) $c->contact_id, 'call:' . $c->from_hash,
            null, null, $c->created_at, 'call', (string) $c->id, 'Missed call'))->all();
    }

    /** A lead with an open deal whose last message is yours, unanswered for several days, after they had written. */
    private function stoppedReplying(Business $business, CarbonImmutable $now): array
    {
        $deals = DB::table('crm_opportunities')->where('business_id', $business->id)->where('status', 'open')
            ->whereNotNull('contact_id')->orderByDesc('id')->limit(self::CAP)
            ->get(['uid', 'title', 'contact_id', 'value_minor', 'currency_code'])->keyBy('contact_id');

        if ($deals->isEmpty()) {
            return [];
        }

        $threads = ResponseTimes::exceptFailedSends(DB::table('chat_boxes as b'))->join('chat_box_messages as m', 'm.box_id', '=', 'b.id')
            ->where('b.business_id', $business->id)->whereIn('b.contact_id', $deals->keys()->all())
            ->groupBy('b.contact_id')
            ->selectRaw("b.contact_id AS id, MAX(CASE WHEN m.direction = 'incoming' THEN m.created_at END) AS heard, MAX(CASE WHEN m.direction = 'outgoing' THEN m.created_at END) AS said")
            ->get();

        $quiet = (string) $now->subDays($this->limits->get('stopped_replying_days'));

        return $threads
            ->filter(fn ($t) => $t->heard !== null && $t->said !== null && $t->said > $t->heard && $t->said < $quiet)
            ->map(function ($t) use ($deals) {
                $d = $deals[$t->id];

                return $this->item('stopped_replying', (int) $t->id, 'deal:' . $d->uid,
                    $d->value_minor === null ? null : (int) $d->value_minor, $d->currency_code, $t->said, 'deal', $d->uid, (string) $d->title);
            })->values()->all();
    }

    /** @return array{value_minor: int, currency: string, sample: int}|null */
    private function averageBooking(Business $business, CarbonImmutable $now): ?array
    {
        $row = DB::table('crm_opportunities')
            ->where('business_id', $business->id)->where('status', 'won')->where('won_at', '>=', $now->subYear())
            ->whereNotNull('value_minor')->where('value_minor', '>', 0)->whereNotNull('currency_code')
            ->groupBy('currency_code')
            ->selectRaw('currency_code, COUNT(*) AS c, AVG(value_minor) AS a')
            ->orderByDesc('c')
            ->first();

        return $row === null || (int) $row->c < self::MIN_WON_FOR_AVERAGE ? null
            : ['value_minor' => (int) round((float) $row->a), 'currency' => (string) $row->currency_code, 'sample' => (int) $row->c];
    }
}
