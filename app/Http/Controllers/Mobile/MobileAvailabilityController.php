<?php

namespace App\Http\Controllers\Mobile;

use App\Exceptions\Calendar\StaffAvailabilityAuthorityException;
use App\Library\Calendar\CalendarLocationResolver;
use App\Library\Calendar\CalendarScheduleService;
use App\Library\Calendar\StaffAvailabilityCalculator;
use App\Library\Calendar\StaffAvailabilityService;
use App\Library\Mobile\MobileBusinessAccess;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\StaffAvailabilityDayOverride;
use App\Models\StaffAvailabilityRule;
use App\Models\StaffTimeOff;
use App\Models\Workspace;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * "My availability" on the phone: the signed-in person's own weekly hours, one-day changes, blocked time and days away. It is a thin
 * layer over the engine the web uses (StaffAvailabilityService / StaffAvailabilityCalculator), so a change made here is exactly what
 * booking checks. It only ever edits the SIGNED-IN person's own availability. Dates and times are the Business's wall clock.
 */
class MobileAvailabilityController extends MobileController
{
    public function __construct(
        private readonly CalendarScheduleService $schedule,
        private readonly CalendarLocationResolver $locations,
        private readonly StaffAvailabilityService $availability,
        private readonly StaffAvailabilityCalculator $calculator,
    ) {
    }

    /** Usual weekly hours plus everything that changes them from today on. */
    public function show(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $ctx = $this->context($request, $workspaceUid, $businessUid);

        if ($ctx === null) {
            return $this->notFound();
        }

        [, $business, $location, $me] = $ctx;
        $tz = $this->tz($business);
        $today = Carbon::now($tz)->startOfDay();

        $weekly = [];
        $rules = StaffAvailabilityRule::query()->where('business_location_id', $location->id)->where('staff_user_id', $me)->orderBy('start_time')->get();

        foreach ([1, 2, 3, 4, 5, 6, 0] as $dow) {
            $weekly[] = ['day' => $dow, 'windows' => $rules->where('day_of_week', $dow)->map(fn ($r) => ['start' => substr((string) $r->start_time, 0, 5), 'end' => substr((string) $r->end_time, 0, 5)])->values()];
        }

        $changes = collect();

        foreach (StaffTimeOff::query()->where('staff_user_id', $me)->where('end_at', '>', $today->copy()->utc())->orderBy('start_at')->get() as $off) {
            $changes->push($this->presentTimeOff($off, $tz));
        }

        foreach (StaffAvailabilityDayOverride::query()->where('business_location_id', $location->id)->where('staff_user_id', $me)->where('local_date', '>=', $today->format('Y-m-d'))->orderBy('local_date')->get() as $o) {
            $changes->push([
                'id' => 'day-' . $o->localDateString(), 'type' => 'hours', 'kind' => 'hours', 'date' => $o->localDateString(), 'end_date' => $o->localDateString(),
                'windows' => $o->windows, 'note' => $o->note,
            ]);
        }

        return response()->json(['data' => [
            'timezone' => $tz, 'location_uid' => $location->uid, 'weekly' => $weekly,
            'changes' => $changes->sortBy('date')->values(),
        ]])->header('Cache-Control', 'no-store');
    }

    /** Replace the usual weekly hours. `week` is { "1": [{start,end}], … } with Sunday = 0; a day with no windows is closed. */
    public function updateWeek(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $ctx = $this->context($request, $workspaceUid, $businessUid);

        if ($ctx === null) {
            return $this->notFound();
        }

        [$workspace, $business, $location, $me] = $ctx;
        $v = Validator::make($request->all(), ['week' => ['required', 'array']]);
        $week = [];

        if ($v->fails()) {
            return $this->fail('validation_failed', 'Send the week.', 422);
        }

        foreach ($request->input('week') as $dow => $windows) {
            if (! in_array((string) $dow, ['0', '1', '2', '3', '4', '5', '6'], true) || ! is_array($windows)) {
                return $this->fail('validation_failed', 'Each day needs a list of hours.', 422);
            }

            $clean = $this->cleanWindows($windows);

            if ($clean === null) {
                return $this->fail('validation_failed', 'Hours must run from an opening time to a later closing time and must not overlap.', 422);
            }

            $week[(int) $dow] = $clean;
        }

        try {
            $this->availability->replaceWeek($workspace, $business, $location, $me, $week, $me);
        } catch (StaffAvailabilityAuthorityException) {
            return $this->notFound();
        }

        return $this->show($request, $workspaceUid, $businessUid);
    }

    /**
     * Per day for a date range: the hours actually in force (a one-day change wins over the weekly hours), whether the day was changed, and
     * the blocked time on it. Drives the week strip bars, the "changed this day" dot and the hatched blocks on the day view.
     */
    public function days(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $ctx = $this->context($request, $workspaceUid, $businessUid);

        if ($ctx === null) {
            return $this->notFound();
        }

        [, $business, $location, $me] = $ctx;
        $v = Validator::make($request->query(), ['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);

        if ($v->fails() || Carbon::parse((string) $request->query('from'))->diffInDays(Carbon::parse((string) $request->query('to'))) > 62) {
            return $this->fail('validation_failed', 'Choose a date range of up to two months.', 422);
        }

        $tz = $this->tz($business);
        $from = Carbon::createFromFormat('!Y-m-d', (string) $request->query('from'), $tz);
        $to = Carbon::createFromFormat('!Y-m-d', (string) $request->query('to'), $tz);

        $rules = StaffAvailabilityRule::query()->where('business_location_id', $location->id)->where('staff_user_id', $me)->orderBy('start_time')->get()->groupBy('day_of_week');
        $overrides = StaffAvailabilityDayOverride::query()->where('business_location_id', $location->id)->where('staff_user_id', $me)
            ->whereBetween('local_date', [$from->format('Y-m-d'), $to->format('Y-m-d')])->get()->keyBy(fn ($o) => $o->localDateString());
        $offs = StaffTimeOff::query()->where('staff_user_id', $me)->where('start_at', '<', $to->copy()->addDay()->utc())->where('end_at', '>', $from->copy()->utc())->orderBy('start_at')->get();

        $out = [];

        for ($d = $from->copy(); $d->lessThanOrEqualTo($to); $d->addDay()) {
            $key = $d->format('Y-m-d');
            $override = $overrides->get($key);
            $windows = $override !== null
                ? collect($override->windows)
                : collect($rules->get($d->dayOfWeek, []))->map(fn ($r) => ['start' => substr((string) $r->start_time, 0, 5), 'end' => substr((string) $r->end_time, 0, 5)]);
            $dayStart = $d->copy()->startOfDay();
            $dayEnd = $d->copy()->addDay()->startOfDay();
            $blocks = [];

            foreach ($offs as $off) {
                if ($off->start_at->lessThan($dayEnd->copy()->utc()) && $off->end_at->greaterThan($dayStart->copy()->utc())) {
                    $s = Carbon::instance($off->start_at)->setTimezone($tz)->max($dayStart);
                    $e = Carbon::instance($off->end_at)->setTimezone($tz)->min($dayEnd);
                    $blocks[] = [
                        'id' => $off->id, 'kind' => $off->kind ?? 'off', 'start_time' => $s->format('H:i'), 'end_time' => $e->equalTo($dayEnd) ? '24:00' : $e->format('H:i'),
                        'all_day' => $s->equalTo($dayStart) && $e->equalTo($dayEnd), 'note' => $this->noteOf($off),
                    ];
                }
            }

            $out[] = ['date' => $key, 'windows' => $windows->values(), 'changed' => $override !== null || $blocks !== [], 'blocks' => $blocks, 'override_note' => $override?->note];
        }

        return response()->json(['data' => $out, 'meta' => ['timezone' => $tz]])->header('Cache-Control', 'no-store');
    }

    /** Change the hours for ONE date. No windows = closed that day. */
    public function setDay(Request $request, string $workspaceUid, string $businessUid, string $date): JsonResponse
    {
        $ctx = $this->context($request, $workspaceUid, $businessUid);

        if ($ctx === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $this->notFound();
        }

        [$workspace, $business, $location, $me] = $ctx;
        $v = Validator::make($request->all(), ['windows' => ['present', 'array', 'max:6'], 'note' => ['nullable', 'string', 'max:160']]);
        $windows = $v->fails() ? null : $this->cleanWindows($request->input('windows'));

        if ($windows === null) {
            return $this->fail('validation_failed', 'Hours must run from an opening time to a later closing time and must not overlap.', 422);
        }

        if (Carbon::createFromFormat('!Y-m-d', $date, $this->tz($business))->endOfDay()->isPast()) {
            return $this->fail('validation_failed', 'Choose today or a later day.', 422);
        }

        if (! $this->availability->mayManageAvailabilityFor($me, $me, $workspace, $business, $location)) {
            return $this->notFound();
        }

        $row = StaffAvailabilityDayOverride::query()->updateOrCreate(
            ['business_location_id' => $location->id, 'staff_user_id' => $me, 'local_date' => $date],
            ['windows' => $windows, 'note' => $this->clean($request->input('note'))],
        );
        $this->calculator->forgetOverrides();

        return response()->json(['data' => ['date' => $row->localDateString(), 'windows' => $row->windows, 'note' => $row->note, 'bookings_outside' => $this->bookingsOutside($business, $location, $me, $date, $windows)]])->header('Cache-Control', 'no-store');
    }

    /** Back to the usual hours for that date. */
    public function resetDay(Request $request, string $workspaceUid, string $businessUid, string $date): JsonResponse
    {
        $ctx = $this->context($request, $workspaceUid, $businessUid);

        if ($ctx === null) {
            return $this->notFound();
        }

        [, , $location, $me] = $ctx;
        StaffAvailabilityDayOverride::query()->where('business_location_id', $location->id)->where('staff_user_id', $me)->where('local_date', $date)->delete();
        $this->calculator->forgetOverrides();

        return response()->json(['data' => ['date' => $date]])->header('Cache-Control', 'no-store');
    }

    /**
     * Time off. kind=block: one date, start_time–end_time. kind=off: the whole of start_date. kind=away: start_date through end_date,
     * inclusive. Existing bookings are NOT cancelled; new bookings are refused for the time (the engine checks staff_time_off).
     */
    public function storeTimeOff(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $ctx = $this->context($request, $workspaceUid, $businessUid);

        if ($ctx === null) {
            return $this->notFound();
        }

        [$workspace, $business, $location, $me] = $ctx;
        $v = Validator::make($request->all(), [
            'kind' => ['required', 'in:block,off,away'], 'start_date' => ['required', 'date_format:Y-m-d'], 'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'start_time' => ['nullable', 'date_format:H:i'], 'end_time' => ['nullable', 'date_format:H:i'], 'note' => ['nullable', 'string', 'max:160'],
            'repeat_weeks' => ['nullable', 'integer', 'min:0', 'max:52'],
        ]);

        if ($v->fails()) {
            return $this->fail('validation_failed', 'Check the dates and times.', 422);
        }

        $tz = $this->tz($business);
        $kind = (string) $request->input('kind');
        $startDate = (string) $request->input('start_date');

        if ($kind === 'block') {
            if (! $request->filled('start_time') || ! $request->filled('end_time') || $request->input('end_time') <= $request->input('start_time')) {
                return $this->fail('validation_failed', 'Choose a start time and a later end time.', 422);
            }

            $start = Carbon::createFromFormat('!Y-m-d H:i', $startDate . ' ' . $request->input('start_time'), $tz);
            $end = Carbon::createFromFormat('!Y-m-d H:i', $startDate . ' ' . $request->input('end_time'), $tz);
        } else {
            $endDate = $kind === 'away' ? (string) $request->input('end_date', $startDate) : $startDate;
            $start = Carbon::createFromFormat('!Y-m-d', $startDate, $tz)->startOfDay();
            $end = Carbon::createFromFormat('!Y-m-d', $endDate, $tz)->addDay()->startOfDay();

            if ($start->diffInDays($end) > 120) {
                return $this->fail('validation_failed', 'Choose up to 120 days.', 422);
            }
        }

        if ($end->copy()->utc()->isPast()) {
            return $this->fail('validation_failed', 'Choose a time in the future.', 422);
        }

        // "Repeat every Thursday" on a block: the same hours on the following weeks (up to a year), one row each so any can be removed alone.
        $repeats = $kind === 'block' ? (int) $request->input('repeat_weeks', 0) : 0;
        $off = null;

        try {
            for ($w = 0; $w <= $repeats; $w++) {
                $row = $this->availability->createTimeOff($workspace, $business, $location, $me, $start->copy()->addWeeks($w)->utc(), $end->copy()->addWeeks($w)->utc(), $this->clean($request->input('note')) ?? ($kind === 'away' ? 'Away' : null), $me);
                $row->forceFill(['kind' => $kind])->save();
                $off ??= $row;
            }
        } catch (StaffAvailabilityAuthorityException) {
            return $this->notFound();
        }

        $stay = Appointment::query()->where('staff_user_id', $me)->where('status', 'scheduled')->where('start_at', '<', $end->copy()->utc())->where('end_at', '>', $start->copy()->utc())->count();

        return response()->json(['data' => $this->presentTimeOff($off, $tz) + ['existing_bookings' => $stay]], 201)->header('Cache-Control', 'no-store');
    }

    public function destroyTimeOff(Request $request, string $workspaceUid, string $businessUid, int $id): JsonResponse
    {
        $ctx = $this->context($request, $workspaceUid, $businessUid);

        if ($ctx === null) {
            return $this->notFound();
        }

        [$workspace, $business, $location, $me] = $ctx;
        $off = StaffTimeOff::query()->where('id', $id)->where('staff_user_id', $me)->first();

        if ($off === null) {
            return $this->notFound();
        }

        $this->availability->deleteTimeOff($workspace, $business, $location, $off, $me);

        return response()->json(['data' => ['id' => $id]])->header('Cache-Control', 'no-store');
    }

    // ------------------------------------------------------------------------------------------------------------------------------

    /** @return array{0: Workspace, 1: Business, 2: BusinessLocation, 3: int}|null */
    private function context(Request $request, string $workspaceUid, string $businessUid): ?array
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CALENDAR, null);

        if ($resolved === null) {
            return null;
        }

        [$workspace, $business] = $resolved;
        $me = (int) $this->actor($request)->id;
        $wanted = (string) $request->input('location_uid', $request->query('location_uid', ''));
        $location = $wanted !== ''
            ? $this->locations->resolveForActor($business, $wanted, $me)
            : $this->schedule->accessibleLocations($business, $me)->first();

        return $location === null ? null : [$workspace, $business, $location, $me];
    }

    /** @param array<int, mixed> $windows @return list<array{start: string, end: string}>|null  null when any window is invalid or they overlap */
    private function cleanWindows(array $windows): ?array
    {
        $out = [];

        foreach ($windows as $w) {
            $s = is_array($w) ? (string) ($w['start'] ?? '') : '';
            $e = is_array($w) ? (string) ($w['end'] ?? '') : '';

            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s) || ! preg_match('/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/', $e) || $e <= $s) {
                return null;
            }

            $out[] = ['start' => $s, 'end' => $e];
        }

        usort($out, fn ($a, $b) => strcmp($a['start'], $b['start']));

        for ($i = 1; $i < count($out); $i++) {
            if ($out[$i]['start'] < $out[$i - 1]['end']) {
                return null;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function presentTimeOff(StaffTimeOff $off, string $tz): array
    {
        $s = Carbon::instance($off->start_at)->setTimezone($tz);
        $e = Carbon::instance($off->end_at)->setTimezone($tz);
        $kind = $off->kind ?? 'off';
        $allDay = $s->format('H:i') === '00:00' && $e->format('H:i') === '00:00';

        return [
            'id' => (string) $off->id, 'type' => 'time_off', 'kind' => $kind, 'date' => $s->format('Y-m-d'),
            'end_date' => ($allDay ? $e->copy()->subDay() : $e)->format('Y-m-d'),
            'start_time' => $allDay ? null : $s->format('H:i'), 'end_time' => $allDay ? null : $e->format('H:i'),
            'note' => $this->noteOf($off),
        ];
    }

    private function noteOf(StaffTimeOff $off): ?string
    {
        $r = trim((string) $off->reason);

        return $r === '' || ($off->kind === 'away' && $r === 'Away') ? null : $r;
    }

    /** How many scheduled bookings that day fall outside the new hours (they stay booked; the person is told). */
    private function bookingsOutside(Business $business, BusinessLocation $location, int $me, string $date, array $windows): int
    {
        $tz = $this->tz($business);
        $start = Carbon::createFromFormat('!Y-m-d', $date, $tz)->startOfDay();
        $count = 0;

        foreach (Appointment::query()->where('staff_user_id', $me)->where('business_location_id', $location->id)->where('status', 'scheduled')
            ->where('start_at', '<', $start->copy()->addDay()->utc())->where('end_at', '>', $start->copy()->utc())->get() as $a) {
            $s = Carbon::instance($a->start_at)->setTimezone($tz)->format('H:i');
            $e = Carbon::instance($a->end_at)->setTimezone($tz)->format('H:i');
            $e = $e === '00:00' ? '24:00' : $e;
            $inside = collect($windows)->contains(fn ($w) => $s >= $w['start'] && $e <= $w['end']);
            $count += $inside ? 0 : 1;
        }

        return $count;
    }

    private function clean(mixed $v): ?string
    {
        $v = is_string($v) ? trim($v) : '';

        return $v === '' ? null : mb_substr($v, 0, 160);
    }

    private function tz(Business $business): string
    {
        return (string) ($business->timezone ?: config('app.timezone', 'UTC'));
    }
}
