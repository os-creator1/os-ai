<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Library\Analytics\BusinessAnalyticsQueries;
use App\Library\Conversations\BusinessConversationReadModel;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Deterministic figures for one half-open UTC interval [from, to), grouped by
 * the module that owns them so a reader can be shown only the sections they
 * may open. Money is always keyed by currency and never converted or summed
 * across currencies. A rate is null (not 0%) until its sample is large enough.
 */
final class PeriodMetrics
{
    private const ROW_CAP = 20000;

    private const LIST_CAP = 8;

    public function __construct(
        private readonly InsightThresholds $limits,
        private readonly ResponseTimes $times,
        private readonly BusinessConversationReadModel $conversations,
    ) {
    }

    /** @return array<string, array<string, mixed>> */
    public function collect(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return [
            'crm' => $this->sales($business, $from, $to),
            'calendar' => $this->bookings($business, $from, $to),
            'conversations' => $this->messages($business, $from, $to),
            'documents' => $this->revenue($business, $from, $to),
            'website' => $this->website($business, $from, $to),
            'ads' => $this->advertising($business, $from, $to),
            'marketing' => $this->marketing($business, $from, $to),
        ];
    }

    /**
     * Where things stand right now (not a period figure).
     *
     * @return array<string, array<string, mixed>>
     */
    public function current(Business $business, CarbonImmutable $now): array
    {
        $open = DB::table('crm_opportunities')->where('business_id', $business->id)->where('status', 'open');

        $pending = DB::table('business_documents as d')
            ->join('business_document_payment_schedule_items as i', 'i.business_document_version_id', '=', 'd.current_version_id')
            ->where('d.business_id', $business->id)
            ->where('i.status', 'pending')
            ->where(fn ($q) => $q->where('d.status', 'signed')
                ->orWhere(fn ($s) => $s->where('d.status', 'sent')->where('d.requires_signature', false)))
            ->limit(self::ROW_CAP)
            ->get(['i.amount_minor', 'i.currency_code', 'i.due_at', 'i.kind']);

        $overdue = $pending->filter(fn ($i) => $i->due_at !== null && $i->due_at < $now->format('Y-m-d H:i:s'));

        return [
            'crm' => [
                'open_deals' => (clone $open)->count(),
                'awaiting_first_reply' => (clone $open)->where('contact_status', 'no_contact')->count(),
                // Potential only: open deals are not revenue.
                'potential_pipeline' => $this->byCurrency((clone $open)->whereNotNull('value_minor')->groupBy('currency_code')
                    ->selectRaw('currency_code, SUM(value_minor) AS total')->pluck('total', 'currency_code')->all()),
            ],
            'conversations' => ['unread' => $this->conversations->unreadCount($business)],
            'documents' => [
                // Agreed by the customer (signed or invoiced) but not yet paid.
                'confirmed_unpaid' => $this->sumItems($pending),
                'overdue' => $this->sumItems($overdue),
                'overdue_deposits' => $this->sumItems($overdue->where('kind', 'deposit')),
                'overdue_count' => $overdue->count(),
            ],
        ];
    }

    private function between($query, string $column, CarbonImmutable $from, CarbonImmutable $to)
    {
        return $query->where($column, '>=', $from)->where($column, '<', $to);
    }

    private function sales(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $deals = fn () => DB::table('crm_opportunities as o')->where('o.business_id', $business->id);

        $created = $this->between($deals(), 'o.created_at', $from, $to)->count();

        $won = $this->between($deals()->where('o.status', 'won'), 'o.won_at', $from, $to)
            ->leftJoin('catalog_items as s', 's.id', '=', 'o.catalog_item_id')
            ->limit(self::ROW_CAP)
            ->get(['o.value_minor', 'o.currency_code', 'o.created_at', 'o.won_at', 'o.source', 's.name as service']);

        $lost = $this->between($deals()->where('o.status', 'lost'), 'o.lost_at', $from, $to)
            ->limit(self::ROW_CAP)
            ->get(['o.lost_reason', 'o.source']);

        $closed = $won->count() + $lost->count();
        $enough = $closed >= $this->limits->get('min_response_sample');

        $valued = $won->whereNotNull('value_minor')->groupBy('currency_code');
        $cycles = $won->map(fn ($d) => max(0, (strtotime($d->won_at) - strtotime($d->created_at)) / 86400))->sort()->values();

        $sources = [];

        foreach ($won as $d) {
            $sources[$d->source]['won'] = ($sources[$d->source]['won'] ?? 0) + 1;
        }

        foreach ($lost as $d) {
            $sources[$d->source]['lost'] = ($sources[$d->source]['lost'] ?? 0) + 1;
        }

        // Of the deals created in this period, how many ever reached each stage.
        $stages = DB::table('crm_opportunity_history as h')
            ->join('crm_opportunities as o', 'o.id', '=', 'h.opportunity_id')
            ->where('o.business_id', $business->id)
            ->where('o.created_at', '>=', $from)
            ->where('o.created_at', '<', $to)
            ->whereNotNull('h.to_stage_name')
            ->groupBy('h.to_stage_name')
            ->selectRaw('h.to_stage_name AS stage, COUNT(DISTINCT h.opportunity_id) AS reached')
            ->orderByDesc('reached')
            ->limit(self::LIST_CAP)
            ->pluck('reached', 'stage')
            ->map(fn ($v) => (int) $v)
            ->all();

        // The same person entered twice in a period is one lead contact.
        $people = $this->between($deals(), 'o.created_at', $from, $to)->distinct()->count('o.contact_id');

        return [
            'new_leads' => $created,
            'new_lead_contacts' => $people,
            'won' => $won->count(),
            'lost' => $lost->count(),
            'win_rate_percent' => $enough ? (int) round($won->count() * 100 / $closed) : null,
            'closed_sample' => $closed,
            'won_value' => $valued->map(fn ($g) => (int) $g->sum('value_minor'))->all(),
            'average_booking_value' => $valued->map(fn ($g) => (int) round($g->avg('value_minor')))->all(),
            'median_sales_cycle_days' => $cycles->isEmpty() ? null : (int) round($cycles[intdiv($cycles->count() - 1, 2)]),
            'best_services' => $won->whereNotNull('service')->countBy('service')->sortDesc()->take(self::LIST_CAP)->all(),
            'lost_reasons' => $lost->map(fn ($d) => trim((string) $d->lost_reason) ?: 'Not recorded')->countBy()->sortDesc()->take(self::LIST_CAP)->all(),
            'lead_sources' => collect($sources)->map(fn ($s) => ['won' => $s['won'] ?? 0, 'lost' => $s['lost'] ?? 0])
                ->sortByDesc('won')->take(self::LIST_CAP)->all(),
            'stage_reach' => $stages,
        ];
    }

    private function bookings(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $appointments = fn () => DB::table('appointments as a')
            ->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
            ->where('l.business_id', $business->id);

        $held = $this->between($appointments(), 'a.start_at', $from, $to)
            ->groupBy('a.status')
            ->selectRaw('a.status AS s, COUNT(*) AS c')
            ->pluck('c', 's');

        return [
            'booked' => $this->between($appointments()->where('a.status', '!=', 'cancelled'), 'a.created_at', $from, $to)->count(),
            'scheduled_in_period' => (int) $held->sum() - (int) ($held['cancelled'] ?? 0),
            'completed' => (int) ($held['completed'] ?? 0),
            'no_show' => (int) ($held['no_show'] ?? 0),
            'cancelled' => (int) ($held['cancelled'] ?? 0),
        ];
    }

    private function messages(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $row = $this->between(DB::table('reports')->where('business_id', $business->id), 'created_at', $from, $to)
            ->selectRaw("SUM(CASE WHEN direction = 'incoming' THEN 1 ELSE 0 END) AS inbound")
            ->selectRaw("SUM(CASE WHEN direction = 'outgoing' THEN 1 ELSE 0 END) AS outbound")
            ->selectRaw("SUM(CASE WHEN direction = 'outgoing' AND " . BusinessAnalyticsQueries::ACCEPTED_SQL . ' THEN 1 ELSE 0 END) AS delivered')
            ->selectRaw("SUM(CASE WHEN direction = 'outgoing' AND " . BusinessAnalyticsQueries::CONFIRMED_FAILED_SQL . ' THEN 1 ELSE 0 END) AS failed')
            ->first();

        $reply = $this->times->measure($business, $from, $to);

        return [
            'new_conversations' => $this->conversations->startedCount($business, $from, $to),
            'inbound' => (int) ($row->inbound ?? 0),
            'outbound' => (int) ($row->outbound ?? 0),
            'delivered' => (int) ($row->delivered ?? 0),
            'failed' => (int) ($row->failed ?? 0),
            'missed_calls' => $this->between(DB::table('business_voice_calls')->where('business_id', $business->id)->where('outcome', 'missed'), 'created_at', $from, $to)->count(),
            'median_reply_minutes' => $reply['sample'] >= $this->limits->get('min_response_sample') ? $reply['median_minutes'] : null,
            'reply_sample' => $reply['sample'],
        ];
    }

    /** Money actually received, net of refunds. */
    private function revenue(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $paid = $this->between(DB::table('business_document_payments')->where('business_id', $business->id)->where('status', 'succeeded'), 'succeeded_at', $from, $to)
            ->groupBy('currency_code')
            ->selectRaw('currency_code, SUM(amount_minor) AS total')
            ->pluck('total', 'currency_code')
            ->all();

        $refunds = $this->between(DB::table('business_document_refunds as r')
            ->join('business_document_payments as p', 'p.id', '=', 'r.business_document_payment_id')
            ->where('r.business_id', $business->id)->where('r.status', 'succeeded'), 'r.succeeded_at', $from, $to)
            ->groupBy('p.currency_code')
            ->selectRaw('p.currency_code AS currency_code, SUM(r.amount_minor) AS total')
            ->pluck('total', 'currency_code')
            ->all();

        $net = [];

        foreach ($paid + $refunds as $currency => $unused) {
            $net[$currency] = (int) ($paid[$currency] ?? 0) - (int) ($refunds[$currency] ?? 0);
        }

        return ['collected' => $this->byCurrency($net), 'refunded' => $this->byCurrency(array_map('intval', $refunds))];
    }

    private function website(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $properties = DB::table('website_analytics_properties')->where('business_id', $business->id)->pluck('id')->all();

        if ($properties === []) {
            return ['tracked' => false, 'pageviews' => null, 'form_opens' => null, 'form_inquiries' => null];
        }

        $kinds = $this->between(DB::table('website_analytics_events')->whereIn('property_id', $properties), 'occurred_at', $from, $to)
            ->groupBy('kind')
            ->selectRaw('kind, COUNT(*) AS c')
            ->pluck('c', 'kind');

        return [
            'tracked' => true,
            'pageviews' => (int) ($kinds['pageview'] ?? 0),
            'form_opens' => (int) ($kinds['form_open'] ?? 0),
            'form_inquiries' => (int) ($kinds['form_inquiry'] ?? 0),
        ];
    }

    /** Ad spend as stored by the last provider sync, in the account's own currency units (micros). */
    private function advertising(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $zone = $business->timezone ?: config('app.timezone');
        $first = $from->setTimezone($zone)->toDateString();
        $last = $to->subSecond()->setTimezone($zone)->toDateString();

        $spend = function (string $table, string $column) use ($business, $first, $last): ?int {
            $value = DB::table($table)->where('business_id', $business->id)->where('level', 'campaign')
                ->whereBetween('metric_date', [$first, $last])->selectRaw("SUM({$column}) AS total, COUNT(*) AS rows_found")->first();

            return (int) $value->rows_found === 0 ? null : (int) $value->total;
        };

        return [
            'google_spend_micros' => $spend('google_ads_daily_metrics', 'cost_micros'),
            'meta_spend_micros' => $spend('meta_ads_daily_insights', 'spend_micros'),
        ];
    }

    private function marketing(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $email = $this->between(
            DB::table('newsletter_recipients as r')->join('newsletters as n', 'n.id', '=', 'r.newsletter_id')->where('n.business_id', $business->id),
            'n.sent_at', $from, $to,
        )->groupBy('r.status')->selectRaw('r.status AS s, COUNT(*) AS c')->pluck('c', 's')->map(fn ($v) => (int) $v)->all();

        $campaigns = $this->between(
            DB::table('reports as r')->join('campaigns as c', 'c.id', '=', 'r.campaign_id')->where('r.business_id', $business->id)->where('r.direction', 'outgoing'),
            'r.created_at', $from, $to,
        )->groupBy('c.id', 'c.campaign_name')
            ->selectRaw('c.campaign_name AS name, COUNT(*) AS sent, SUM(CASE WHEN ' . str_replace('customer_status', 'r.customer_status', BusinessAnalyticsQueries::CONFIRMED_FAILED_SQL) . ' THEN 1 ELSE 0 END) AS failed')
            ->orderByDesc('sent')
            ->limit(self::LIST_CAP)
            ->get()
            ->map(fn ($r) => ['name' => (string) $r->name, 'sent' => (int) $r->sent, 'failed' => (int) $r->failed])
            ->all();

        return ['email_recipients' => $email, 'sms_campaigns' => $campaigns];
    }

    private function sumItems($items): array
    {
        return $this->byCurrency($items->groupBy('currency_code')->map(fn ($g) => (int) $g->sum('amount_minor'))->all());
    }

    /** @return array<string, int> */
    private function byCurrency(array $totals): array
    {
        $out = [];

        foreach ($totals as $currency => $total) {
            if ($currency !== null && $currency !== '' && (int) $total !== 0) {
                $out[(string) $currency] = (int) $total;
            }
        }

        ksort($out);

        return $out;
    }
}
