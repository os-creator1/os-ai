<?php

declare(strict_types=1);

namespace App\Library\Insights\Events;

use App\Library\Insights\InsightThresholds;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Figures for businesses that sell dated events (photo booths, DJs, caterers).
 * Applies only when the Business actually records event dates on its bookings.
 * Every block is either a figure with its sample, or says what is missing.
 */
class EventIntelligence
{
    private const CAP = 5000;

    public function __construct(private readonly EventRecords $records, private readonly InsightThresholds $limits, private readonly StaffAvailability $availability)
    {
    }

    public function applies(Business $business): bool
    {
        return (bool) config('business_insights.events.enabled', true)
            && DB::table('crm_opportunities')->where('business_id', $business->id)->where('status', 'won')->whereNotNull('event_date')
                ->limit($this->limits->get('min_event_bookings'))->pluck('id')->count() >= $this->limits->get('min_event_bookings');
    }

    /**
     * @param  array<int, string>  $sections  what the reader may see
     * @return array<string, mixed>|null null when this is not an event business (or CRM is not visible)
     */
    public function analyse(Business $business, array $sections, ?CarbonImmutable $now = null): ?array
    {
        if (! in_array('crm', $sections, true) || ! $this->applies($business)) {
            return null;
        }

        $now ??= CarbonImmutable::now();
        $money = in_array('documents', $sections, true);

        $decided = DB::table('crm_opportunities as o')
            ->leftJoin('catalog_items as s', 's.id', '=', 'o.catalog_item_id')
            ->where('o.business_id', $business->id)
            ->whereIn('o.status', ['won', 'lost'])
            ->where('o.updated_at', '>=', $now->subYears(2))
            ->orderByDesc('o.id')
            ->limit(self::CAP)
            ->get(['o.id', 'o.contact_id', 'o.title', 'o.status', 'o.source', 'o.value_minor', 'o.currency_code', 'o.won_at', 'o.event_date', 's.name as package']);

        $types = $this->eventTypes($business, $decided);
        $won = $decided->where('status', 'won');
        $events = $this->records->upcoming($business, $now, 60);

        return [
            'applies' => true,
            'open_dates' => in_array('calendar', $sections, true) ? $this->openDates($business, $now) : null,
            'seasonal' => $this->seasonal($won),
            'packages' => $this->packages($business, $won, $now, $money),
            'event_types' => $this->byType($won, $decided, $types),
            'lead_sources' => $this->sources($decided),
            'lead_time_days' => $this->leadTime($won),
            'revenue_per_event' => $money ? $this->revenuePerEvent($business, $now) : null,
            'add_on_rate' => $money ? $this->addOnRate($business, $now) : null,
            'repeat_corporate' => $this->repeatCorporate($won, $types, $now),
            'upcoming' => [
                'count' => $events->count(),
                'missing_venue' => $this->records->missingVenue($business, $events)?->count(),
                'without_payment' => $money ? $this->records->withoutPayment($business, $events)?->count() : null,
                'unsigned_contract' => $money ? $this->records->unsignedContract($business, $events)->count() : null,
            ],
            'unavailable' => [
                'profit_by_package' => 'Net profit by package is not calculated. Where you have recorded a package\'s direct costs, its estimated contribution is shown; otherwise revenue only.',
            ],
        ];
    }

    /**
     * Event days (configurable weekdays) someone can actually work that hold no
     * booked event and no appointment. Without recorded availability nothing is
     * called open: an empty calendar is not the same as being available.
     *
     * @return array{window_days: int, open: int, of: int, dates: array<int, string>, availability_recorded: bool}
     */
    public function openDates(Business $business, CarbonImmutable $now, int $window = 90): array
    {
        $zone = $business->timezone ?: config('app.timezone');
        $today = $now->setTimezone($zone)->startOfDay();
        $weekdays = array_map('intval', (array) config('business_insights.events.weekdays', [6]));
        $capacity = max(1, (int) config('business_insights.events.daily_capacity', 1));
        $end = $today->addDays($window);
        $works = $this->availability->workingDays($business, $today->addDay(), $end);

        if ($works === null) {
            return ['window_days' => $window, 'open' => 0, 'of' => 0, 'dates' => [], 'availability_recorded' => false];
        }

        $events = DB::table('crm_opportunities')->where('business_id', $business->id)->where('status', 'won')
            ->where('event_date', '>', $today->toDateString())->where('event_date', '<=', $end->toDateString())
            ->groupBy('event_date')->selectRaw('event_date, COUNT(*) AS c')->pluck('c', 'event_date')
            ->mapWithKeys(fn ($c, $date) => [substr((string) $date, 0, 10) => (int) $c]);

        $appointments = DB::table('appointments as a')->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
            ->where('l.business_id', $business->id)->where('a.status', 'scheduled')
            ->where('a.start_at', '>', $now)->where('a.start_at', '<', $end->addDay()->setTimezone(config('app.timezone')))
            ->limit(self::CAP)->pluck('a.start_at')
            ->map(fn ($s) => CarbonImmutable::parse($s, config('app.timezone'))->setTimezone($zone)->toDateString())->flip();

        $dates = [];
        $total = 0;

        for ($day = $today->addDay(); $day->lte($end); $day = $day->addDay()) {
            if (! in_array($day->dayOfWeek, $weekdays, true) || ! $works($day)) {
                continue;
            }

            $total++;
            $date = $day->toDateString();

            if ((int) ($events[$date] ?? 0) < $capacity && ! $appointments->has($date)) {
                $dates[] = $date;
            }
        }

        return ['window_days' => $window, 'open' => count($dates), 'of' => $total, 'dates' => $dates, 'availability_recorded' => true];
    }

    /**
     * Corporate bookings from around this time last year whose customer has
     * nothing open and nothing booked since.
     *
     * @return Collection<int, object> won deals
     */
    public function rebookCandidates(Business $business, CarbonImmutable $now): Collection
    {
        $from = $now->subYear()->subDays(14)->toDateString();
        $to = $now->subYear()->addDays(45)->toDateString();
        $deals = DB::table('crm_opportunities')->where('business_id', $business->id)->where('status', 'won')
            ->whereBetween('event_date', [$from, $to])->whereNotNull('contact_id')->orderBy('event_date')->limit(self::CAP)->get();

        if ($deals->isEmpty()) {
            return $deals;
        }

        $types = $this->eventTypes($business, $deals);
        $since = DB::table('crm_opportunities')->where('business_id', $business->id)
            ->whereIn('contact_id', $deals->pluck('contact_id')->unique()->all())
            ->where(fn ($q) => $q->where('status', 'open')->orWhere(fn ($w) => $w->where('status', 'won')->where('event_date', '>', $to)))
            ->pluck('contact_id')->flip();

        return $deals->filter(fn (object $d): bool => ($types[$d->id] ?? null) === 'corporate' && ! $since->has($d->contact_id))
            ->unique('contact_id')->values();
    }

    private function seasonal(Collection $won): ?array
    {
        $dated = $won->whereNotNull('event_date');

        if ($dated->count() < 24) {
            return null;
        }

        $months = array_fill(1, 12, 0);

        foreach ($dated as $d) {
            $months[(int) substr((string) $d->event_date, 5, 2)]++;
        }

        return ['sample' => $dated->count(), 'by_event_month' => $months];
    }

    /** Booked services, plus what customers bought on signed or paid documents. */
    private function packages(Business $business, Collection $won, CarbonImmutable $now, bool $money): array
    {
        $booked = $won->whereNotNull('package')->groupBy('package')->map(fn (Collection $g, string $name) => [
            'name' => $name,
            'bookings' => $g->count(),
            'value' => $money ? $this->byCurrency($g) : [],
        ])->sortByDesc('bookings')->take(8)->values()->all();

        $sold = [];

        if ($money) {
            $rows = $this->signedLines($business, $now)->groupBy(fn ($r) => $r->name . '|' . $r->currency_code);

            foreach ($rows as $group) {
                $sold[] = [
                    'name' => (string) $group->first()->name,
                    'quantity' => (int) $group->sum('quantity'),
                    'value' => [(string) $group->first()->currency_code => (int) $group->sum('line_total_minor')],
                ];
            }

            usort($sold, fn (array $a, array $b) => $b['quantity'] <=> $a['quantity']);
        }

        return ['booked_services' => $booked, 'sold_items' => array_slice($sold, 0, 8)];
    }

    private function signedLines(Business $business, CarbonImmutable $now): Collection
    {
        return DB::table('business_documents as d')
            ->join('business_document_line_items as i', 'i.business_document_version_id', '=', 'd.current_version_id')
            ->where('d.business_id', $business->id)
            ->whereIn('d.status', ['signed', 'paid'])
            ->where('d.created_at', '>=', $now->subYear())
            ->limit(self::CAP)
            ->get(['d.id as document_id', 'i.name', 'i.quantity', 'i.line_total_minor', 'i.currency_code']);
    }

    private function addOnRate(Business $business, CarbonImmutable $now): ?array
    {
        $documents = $this->signedLines($business, $now)->groupBy('document_id');

        if ($documents->count() < $this->limits->get('min_rate_sample')) {
            return null;
        }

        return [
            'percent' => (int) round($documents->filter(fn ($lines) => $lines->count() > 1)->count() * 100 / $documents->count()),
            'sample' => $documents->count(),
            'meaning' => 'Signed or paid documents in the last year with more than one line item.',
        ];
    }

    /** @return array<int, string> contact id => configured event type */
    private function eventTypes(Business $business, Collection $deals): array
    {
        $keys = array_map('strval', (array) config('business_insights.events.type_field_keys', []));
        $definitions = DB::table('custom_field_definitions')->where('business_id', $business->id)->whereIn('key', $keys)->pluck('id')->all();
        $recorded = $definitions === [] ? collect() : DB::table('custom_field_values')->where('business_id', $business->id)
            ->whereIn('definition_id', $definitions)->whereIn('contact_id', $deals->pluck('contact_id')->filter()->unique()->all())
            ->pluck('value_text', 'contact_id');
        $keywords = (array) config('business_insights.events.type_keywords', []);
        $out = [];

        foreach ($deals as $deal) {
            // The recorded field wins; otherwise the words of the deal title and package.
            $text = mb_strtolower((string) ($recorded[$deal->contact_id] ?? ($deal->title . ' ' . ($deal->package ?? ''))));

            foreach ($keywords as $type => $words) {
                foreach ((array) $words as $word) {
                    // Whole words only: "prom" must not match "promo".
                    if (preg_match('/\b' . preg_quote(mb_strtolower((string) $word), '/') . 's?\b/u', $text) === 1) {
                        $out[$deal->id] = (string) $type;

                        continue 3;
                    }
                }
            }
        }

        return $out;
    }

    private function byType(Collection $won, Collection $decided, array $types): array
    {
        $rows = [];

        foreach (array_unique($types) as $type) {
            $all = $decided->filter(fn ($d) => ($types[$d->id] ?? null) === $type);
            $booked = $all->where('status', 'won');
            $rows[] = [
                'type' => $type,
                'bookings' => $booked->count(),
                'average_value' => collect($booked->whereNotNull('value_minor')->groupBy('currency_code'))->map(fn ($g) => (int) round($g->avg('value_minor')))->all(),
                'win_rate_percent' => $all->count() >= $this->limits->get('min_response_sample') ? (int) round($booked->count() * 100 / $all->count()) : null,
                'decided' => $all->count(),
            ];
        }

        usort($rows, fn (array $a, array $b) => $b['bookings'] <=> $a['bookings']);

        return ['classified' => count($types), 'of' => $decided->count(), 'types' => $rows];
    }

    private function sources(Collection $decided): array
    {
        return $decided->groupBy('source')->map(fn (Collection $g, string $source) => [
            'source' => $source === '' ? 'Not recorded' : $source,
            'won' => $g->where('status', 'won')->count(),
            'lost' => $g->where('status', 'lost')->count(),
            'win_rate_percent' => $g->count() >= $this->limits->get('min_response_sample') ? (int) round($g->where('status', 'won')->count() * 100 / $g->count()) : null,
            'value' => $this->byCurrency($g->where('status', 'won')),
        ])->sortByDesc('won')->take(8)->values()->all();
    }

    private function leadTime(Collection $won): ?array
    {
        $days = $won->filter(fn ($d) => $d->event_date !== null && $d->won_at !== null)
            ->map(fn ($d) => (int) floor((strtotime($d->event_date) - strtotime(substr((string) $d->won_at, 0, 10))) / 86400))
            ->filter(fn (int $d) => $d >= 0)->sort()->values();

        return $days->count() < $this->limits->get('min_event_bookings') ? null
            : ['median' => $days[intdiv($days->count() - 1, 2)], 'sample' => $days->count()];
    }

    /** Money received in the last year divided by the events booked and paid for. */
    private function revenuePerEvent(Business $business, CarbonImmutable $now): array
    {
        $rows = DB::table('business_document_payments as p')
            ->join('business_documents as d', 'd.id', '=', 'p.business_document_id')
            ->join('crm_opportunities as o', 'o.id', '=', 'd.crm_opportunity_id')
            ->where('p.business_id', $business->id)->where('p.status', 'succeeded')->where('p.succeeded_at', '>=', $now->subYear())
            ->whereNotNull('o.event_date')
            ->groupBy('p.currency_code')
            ->selectRaw('p.currency_code AS c, SUM(p.amount_minor) AS total, COUNT(DISTINCT o.id) AS events')
            ->get();

        // The same payments, less whatever was handed back.
        $refunded = DB::table('business_document_refunds as r')
            ->join('business_document_payments as p', 'p.id', '=', 'r.business_document_payment_id')
            ->join('business_documents as d', 'd.id', '=', 'p.business_document_id')
            ->join('crm_opportunities as o', 'o.id', '=', 'd.crm_opportunity_id')
            ->where('p.business_id', $business->id)->where('p.status', 'succeeded')->where('p.succeeded_at', '>=', $now->subYear())
            ->where('r.status', 'succeeded')->whereNotNull('o.event_date')
            ->groupBy('p.currency_code')
            ->selectRaw('p.currency_code AS c, SUM(r.amount_minor) AS total')
            ->pluck('total', 'c');

        return $rows->mapWithKeys(fn ($r) => [$r->c => [
            'average_minor' => (int) round(($r->total - ($refunded[$r->c] ?? 0)) / $r->events),
            'events' => (int) $r->events,
        ]])->all();
    }

    /** Corporate customers whose last event was 10 or more months ago, with nothing open or booked since. */
    private function repeatCorporate(Collection $won, array $types, CarbonImmutable $now): array
    {
        $cutoff = $now->subMonths(10)->toDateString();

        $due = $won->filter(fn ($d) => $d->contact_id !== null)->groupBy('contact_id')
            ->filter(fn (Collection $g) => $g->contains(fn ($d) => ($types[$d->id] ?? null) === 'corporate')
                && $g->max('event_date') !== null && $g->max('event_date') < $cutoff);

        if ($due->isEmpty()) {
            return ['count' => 0, 'records' => []];
        }

        $open = DB::table('crm_opportunities')->whereIn('contact_id', $due->keys()->all())->where('status', 'open')->pluck('contact_id')->flip();
        $due = $due->reject(fn ($g, $contact) => $open->has($contact));

        return [
            'count' => $due->count(),
            'records' => $due->take(10)->map(fn (Collection $g) => ['title' => (string) $g->first()->title, 'last_event' => $g->max('event_date')])->values()->all(),
        ];
    }

    private function byCurrency(Collection $deals): array
    {
        return $deals->whereNotNull('value_minor')->groupBy('currency_code')->map(fn ($g) => (int) $g->sum('value_minor'))->all();
    }
}
