<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Calendar problems from appointments on the Business's own Locations. */
final class ScheduleSignalReader extends SignalReader
{
    public const PAYMENT_TYPES = ['schedule.balance_due_before_booking:v1'];

    public function domain(): string
    {
        return 'schedule';
    }

    public function feature(): ?PlatformFeature
    {
        return PlatformFeature::Calendar;
    }

    private function appointments(Business $business)
    {
        return DB::table('appointments as a')
            ->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
            ->where('l.business_id', $business->id);
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $upcoming = $this->appointments($business)
            ->where('a.status', 'scheduled')
            ->where('a.end_at', '>', $now)
            ->where('a.start_at', '<', $now->addDays($this->limits->get('conflict_horizon_days')))
            ->orderBy('a.start_at')
            ->orderBy('a.id')
            ->limit(self::ROW_CAP)
            ->get(['a.uid', 'a.business_location_id', 'a.staff_user_id', 'a.contact_id', 'a.start_at', 'a.end_at', 'a.zoom_status']);

        $facts->population('conflicts', $upcoming->count());
        $facts->population('video_link_failed', $upcoming->whereNotNull('zoom_status')->count());

        $busyUntil = [];

        foreach ($upcoming as $a) {
            if (isset($busyUntil[$a->staff_user_id]) && $a->start_at < $busyUntil[$a->staff_user_id]) {
                $facts->hit('conflicts', $a->business_location_id, $a->uid);
            }

            $busyUntil[$a->staff_user_id] = max($busyUntil[$a->staff_user_id] ?? '', $a->end_at);

            if ($a->zoom_status === 'failed') {
                $facts->hit('video_link_failed', $a->business_location_id, $a->uid);
            }
        }

        $this->outcomeMissing($business, $now, $facts);
        if ($this->paymentsAllowed($business)) {
            $this->outstandingBeforeBooking($business, $now, $facts, $upcoming);
        }
        $this->openHighDemandDays($business, $now, $facts);
        $this->confirmationsNotSent($business, $now, $facts, $upcoming);
        $this->availabilityGaps($business, $now, $facts);
    }

    /**
     * MotionGrove records no customer "confirmed" state, so "unconfirmed" means
     * only this: an upcoming appointment whose confirmation message was tried
     * and did not go out.
     */
    private function confirmationsNotSent(Business $business, CarbonImmutable $now, SignalFacts $facts, $upcoming): void
    {
        $soon = $upcoming->filter(fn ($a) => $a->start_at >= $now->format('Y-m-d H:i:s')
            && $a->start_at < $now->addDays(14)->format('Y-m-d H:i:s'));

        if ($soon->isEmpty()) {
            return;
        }

        $rows = DB::table('appointment_notifications as n')
            ->join('appointments as a', 'a.id', '=', 'n.appointment_id')
            ->where('n.business_id', $business->id)
            ->where('n.kind', 'confirmation')
            ->whereIn('a.uid', $soon->pluck('uid')->all())
            ->get(['a.uid', 'n.status'])
            ->groupBy('uid');

        $facts->population('unconfirmed', $rows->count());

        foreach ($soon as $a) {
            $statuses = ($rows[$a->uid] ?? collect())->pluck('status');

            if ($statuses->isNotEmpty() && ! $statuses->contains('sent') && $statuses->intersect(['failed', 'skipped'])->isNotEmpty()) {
                $facts->hit('unconfirmed', $a->business_location_id, $a->uid);
            }
        }
    }

    /** Days in the next two weeks when staff are set to work and nothing at all is booked. */
    private function availabilityGaps(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $zone = $business->timezone ?: config('app.timezone');
        $today = $now->setTimezone($zone)->startOfDay();
        $works = $this->workingDays($business, $today->addDay(), $today->addDays(28));

        if ($works === null) {
            return;
        }

        $booked = $this->appointments($business)
            ->whereIn('a.status', ['scheduled', 'completed'])
            ->where('a.start_at', '>=', $now)
            ->where('a.start_at', '<', $now->addDays(16))
            ->limit(self::ROW_CAP)
            ->pluck('a.start_at')
            ->map(fn ($s) => CarbonImmutable::parse($s, config('app.timezone'))->setTimezone($zone)->toDateString())
            ->flip();

        $open = [];
        $days = 0;

        for ($day = $today->addDay(); $day->lte($today->addDays(14)); $day = $day->addDay()) {
            if (! $works($day)) {
                continue;
            }

            $days++;

            if (! $booked->has($day->toDateString())) {
                $open[] = $day->toDateString();
            }
        }

        $facts->population('availability_gaps', $days);

        // A calendar that is never booked through MotionGrove is not "full of gaps".
        if ($days > 0 && count($open) * 2 >= $days && $booked->isNotEmpty()) {
            $facts->put('availability_gaps', 0, ['count' => count($open), 'working_days' => $days, 'dates' => $open, 'window_days' => 14, 'uids' => []]);
        }
    }

    /**
     * Whether anyone is actually bookable on a local date: weekly hours,
     * replaced by that date's override (empty = closed), minus time off.
     * Null when no working hours are recorded at all.
     *
     * @return (\Closure(CarbonImmutable): bool)|null
     */
    private function workingDays(Business $business, CarbonImmutable $from, CarbonImmutable $to): ?\Closure
    {
        $mine = fn (string $table) => DB::table($table . ' as r')
            ->join('business_locations as l', 'l.id', '=', 'r.business_location_id')
            ->where('l.business_id', $business->id);

        $rules = $mine('staff_availability_rules')->get(['r.business_location_id', 'r.staff_user_id', 'r.day_of_week', 'r.start_time', 'r.end_time']);

        if ($rules->isEmpty()) {
            return null;
        }

        $overrides = $mine('staff_availability_day_overrides')
            ->whereBetween('r.local_date', [$from->toDateString(), $to->toDateString()])
            ->get(['r.business_location_id', 'r.staff_user_id', 'r.local_date', 'r.windows'])
            ->keyBy(fn ($o) => $o->business_location_id . '|' . $o->staff_user_id . '|' . substr((string) $o->local_date, 0, 10));

        $stored = config('app.timezone');
        $timeOff = DB::table('staff_time_off')
            ->whereIn('staff_user_id', $rules->pluck('staff_user_id')->unique()->all())
            ->where('end_at', '>', $from->setTimezone($stored))
            ->where('start_at', '<', $to->addDay()->setTimezone($stored))
            ->orderBy('start_at')
            ->get(['staff_user_id', 'start_at', 'end_at'])
            ->groupBy('staff_user_id');

        $people = $rules->groupBy(fn ($r) => $r->business_location_id . '|' . $r->staff_user_id);

        return function (CarbonImmutable $day) use ($people, $overrides, $timeOff, $stored): bool {
            foreach ($people as $key => $weekly) {
                $override = $overrides->get($key . '|' . $day->toDateString());
                $windows = $override !== null
                    ? array_map(fn (array $w) => [$w['start'] ?? '00:00', $w['end'] ?? '00:00'], (array) json_decode((string) $override->windows, true))
                    : $weekly->filter(fn ($r) => (int) $r->day_of_week % 7 === $day->dayOfWeek)->map(fn ($r) => [$r->start_time, $r->end_time])->all();

                foreach ($windows as [$start, $end]) {
                    $open = $day->setTimeFromTimeString((string) $start);
                    $close = $day->setTimeFromTimeString((string) $end);
                    $close = $close->lte($open) ? $close->addDay() : $close;

                    // Walk past the time off that starts before the window is used up.
                    foreach ($timeOff->get($weekly->first()->staff_user_id, []) as $off) {
                        if (CarbonImmutable::parse($off->start_at, $stored)->lte($open)) {
                            $open = $open->max(CarbonImmutable::parse($off->end_at, $stored)->setTimezone($open->timezone));
                        }
                    }

                    if ($open->lt($close)) {
                        return true;
                    }
                }
            }

            return false;
        };
    }

    private function outcomeMissing(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $ended = $this->appointments($business)
            ->where('a.end_at', '<', $now->subHours($this->limits->get('outcome_grace_hours')))
            ->where('a.end_at', '>=', $now->subDays(90));

        $facts->population('outcome_missing', (clone $ended)->count());

        foreach ((clone $ended)->where('a.status', 'scheduled')->orderBy('a.id')->limit(self::ROW_CAP)->get(['a.uid', 'a.business_location_id']) as $a) {
            $facts->hit('outcome_missing', $a->business_location_id, $a->uid);
        }
    }

    /** Bookings in the next few days whose customer still has an unsigned or unpaid document. */
    private function outstandingBeforeBooking(Business $business, CarbonImmutable $now, SignalFacts $facts, $upcoming): void
    {
        $soon = $upcoming->filter(fn ($a) => $a->start_at >= $now->format('Y-m-d H:i:s')
            && $a->start_at < $now->addDays($this->limits->get('booking_prep_days'))->format('Y-m-d H:i:s'));

        $facts->population('booking_balance_due', $soon->count());

        if ($soon->isEmpty()) {
            return;
        }

        $owing = DB::table('business_documents as d')
            ->leftJoin('business_document_payment_schedule_items as i', function ($join): void {
                $join->on('i.business_document_version_id', '=', 'd.current_version_id')->where('i.status', '=', 'pending');
            })
            ->where('d.business_id', $business->id)
            ->whereIn('d.contact_id', $soon->pluck('contact_id')->unique()->all())
            ->where(fn ($q) => $q->where(fn ($s) => $s->where('d.status', 'sent')->where('d.requires_signature', true))
                ->orWhere(fn ($s) => $s->whereIn('d.status', ['signed', 'sent'])->whereNotNull('i.id')))
            ->distinct()
            ->pluck('d.contact_id')
            ->flip();

        foreach ($soon as $a) {
            if ($owing->has($a->contact_id)) {
                $facts->hit('booking_balance_due', $a->business_location_id, $a->uid);
            }
        }
    }

    /**
     * A weekday holding at least a quarter of the last year's bookings, with
     * dates in the next four weeks that have none. Needs real history first.
     */
    private function openHighDemandDays(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $zone = $business->timezone ?: config('app.timezone');

        $starts = $this->appointments($business)
            ->whereIn('a.status', ['scheduled', 'completed'])
            ->where('a.start_at', '>=', $now->subDays(365))
            ->where('a.start_at', '<', $now->addDays(29))
            ->orderByDesc('a.id')
            ->limit(self::ROW_CAP * 3)
            ->pluck('a.start_at')
            ->map(fn ($s) => CarbonImmutable::parse($s, config('app.timezone'))->setTimezone($zone));

        $past = $starts->filter(fn (CarbonImmutable $s) => $s->lt($now));
        $facts->population('open_demand_days', $past->count());

        if ($past->count() < $this->limits->get('min_demand_history')) {
            return;
        }

        $byWeekday = $past->countBy(fn (CarbonImmutable $s) => $s->dayOfWeek)->sortDesc();
        $weekday = (int) $byWeekday->keys()->first();
        $share = (int) round($byWeekday->first() * 100 / $past->count());

        if ($share < 25) {
            return;
        }

        $booked = $starts->map(fn (CarbonImmutable $s) => $s->toDateString())->flip();
        $today = $now->setTimezone($zone)->startOfDay();
        $open = [];

        // Without recorded working hours there is nothing to close a date with.
        $works = $this->workingDays($business, $today->addDay(), $today->addDays(28));

        for ($day = $today->addDay(); $day->lte($today->addDays(28)); $day = $day->addDay()) {
            if ($day->dayOfWeek === $weekday && ! $booked->has($day->toDateString()) && ($works === null || $works($day))) {
                $open[] = $day->toDateString();
            }
        }

        if ($open !== []) {
            $facts->put('open_demand_days', 0, [
                'count' => count($open), 'dates' => $open, 'weekday' => $weekday, 'share_percent' => $share,
                'history' => $past->count(), 'uids' => [],
            ]);
        }
    }
}
