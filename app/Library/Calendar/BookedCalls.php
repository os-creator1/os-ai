<?php

namespace App\Library\Calendar;

use App\Enums\Calendar\AppointmentStatus;
use App\Library\Contacts\ContactDirectory;
use App\Models\Appointment;
use App\Models\BookingType;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The READ side of the Calendar's "Booked calls" panel: every appointment of ONE already-authorized Location, across
 * all dates, independent of whichever week the grid is showing.
 *
 * THE INVARIANT (same as CalendarScheduleService): the caller has ALREADY authorized the Location through
 * CalendarLocationResolver::resolveForActor (tenancy → entitlement → LocationAccessGuard) and every query here is
 * constrained to that one Location's id. There is no method that reads across Locations, so a booking of a sibling
 * Location the actor cannot reach cannot be listed, counted, searched, filtered or paged to.
 *
 * Tabs are mutually exclusive buckets, decided in the database (never by slicing a page):
 *   upcoming   status = scheduled AND the call has not ended yet            (soonest first)
 *   past       completed / no-show, plus scheduled calls that already ended (most recent first)
 *   cancelled  status = cancelled, whatever its date                        (most recent first)
 *   all        everything                                                    (most recent first)
 * A scheduled call that has ended without an outcome is "past" and `needs_outcome`.
 *
 * Search, call-type and team-member filters narrow the matching set BEFORE it is counted, ordered or paged. Paging is a
 * keyset cursor over (start_at, id), so "Show more" can never repeat or skip a row, even when other calls are booked,
 * moved or cancelled between two requests.
 *
 * Nothing here writes. Every change still goes through AppointmentBookingService.
 */
class BookedCalls
{
    public const TABS = ['upcoming', 'past', 'cancelled', 'all'];
    public const PAGE_SIZE = 8;
    public const MAX_LIMIT = 200;

    public function __construct(private readonly ContactDirectory $contacts)
    {
    }

    /**
     * Unfiltered counts for the whole Location (what the tabs and the "N upcoming calls" link show).
     *
     * @return array{upcoming: int, past: int, cancelled: int, all: int, needs_outcome: int}
     */
    public function counts(BusinessLocation $location, ?CarbonInterface $now = null): array
    {
        $now = $this->utcNow($now);
        $scheduled = AppointmentStatus::Scheduled->value;

        $row = Appointment::query()
            ->where('business_location_id', $location->id)
            ->selectRaw('count(*) as total')
            ->selectRaw('coalesce(sum(case when status = ? and end_at > ? then 1 else 0 end), 0) as upcoming', [$scheduled, $now])
            ->selectRaw('coalesce(sum(case when status = ? and end_at <= ? then 1 else 0 end), 0) as needs_outcome', [$scheduled, $now])
            ->selectRaw('coalesce(sum(case when status in (?, ?) then 1 else 0 end), 0) as closed', [AppointmentStatus::Completed->value, AppointmentStatus::NoShow->value])
            ->selectRaw('coalesce(sum(case when status = ? then 1 else 0 end), 0) as cancelled', [AppointmentStatus::Cancelled->value])
            ->first();

        return [
            'upcoming' => (int) $row->upcoming,
            'past' => (int) $row->needs_outcome + (int) $row->closed,
            'cancelled' => (int) $row->cancelled,
            'all' => (int) $row->total,
            'needs_outcome' => (int) $row->needs_outcome,
        ];
    }

    /**
     * The call types and team members the filters offer: only those that actually have a booking at this Location.
     *
     * @return array{types: list<array{uid: string, name: string}>, staff: list<array{id: int, name: string}>}
     */
    public function filterOptions(BusinessLocation $location): array
    {
        $typeIds = Appointment::query()->where('business_location_id', $location->id)->distinct()->pluck('booking_type_id');
        $staffIds = Appointment::query()->where('business_location_id', $location->id)->whereNotNull('staff_user_id')->distinct()->pluck('staff_user_id');

        $types = BookingType::query()
            ->where('business_location_id', $location->id)
            ->whereIn('id', $typeIds->all())
            ->orderBy('name')->orderBy('id')
            ->get(['uid', 'name'])
            ->map(fn (BookingType $type): array => ['uid' => (string) $type->uid, 'name' => (string) $type->name])
            ->values()->all();

        $staff = User::query()
            ->whereIn('id', $staffIds->all())
            ->get(['id', 'first_name', 'last_name', 'email'])
            ->map(fn (User $user): array => ['id' => (int) $user->id, 'name' => self::staffName($user)])
            ->sortBy(fn (array $member): string => mb_strtolower($member['name']))
            ->values()->all();

        return ['types' => $types, 'staff' => $staff];
    }

    /**
     * One page of the matching calls.
     *
     * @param  array{tab?: string, q?: string, type?: string, staff?: string}  $filters
     * @return array{
     *     appointments: \Illuminate\Support\Collection<int, Appointment>,
     *     total: int, remaining: int, next_cursor: ?string
     * }
     */
    public function page(BusinessLocation $location, Business $business, array $filters, ?string $cursor, int $limit, ?CarbonInterface $now = null): array
    {
        $now = $this->utcNow($now);
        $tab = $this->tab($filters['tab'] ?? null);
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $matching = $this->matching($location, $business, $filters, $tab, $now);
        $total = (clone $matching)->count();

        $ascending = $tab === 'upcoming';
        $paged = clone $matching;

        if (($position = $this->parseCursor($cursor)) !== null) {
            $this->after($paged, $position, $ascending);
        }

        $rows = $this->ordered($paged, $ascending)
            ->with(['bookingType', 'staff:id,first_name,last_name,email'])
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $appointments = $rows->take($limit)->values();
        $remaining = 0;

        if ($hasMore) {
            $afterLast = clone $matching;
            $this->after($afterLast, [$this->utcTimestamp($appointments->last()->start_at), (int) $appointments->last()->id], $ascending);
            $remaining = $afterLast->count();
        }

        return [
            'appointments' => $appointments,
            'total' => $total,
            'remaining' => $remaining,
            'next_cursor' => $hasMore ? $this->cursorFor($appointments->last()) : null,
        ];
    }

    /**
     * Full contact details for a page of calls, constrained to this Business.
     *
     * @param  \Illuminate\Support\Collection<int, Appointment>  $appointments
     * @return array<int, array{uid: string, name: ?string, phone: string, email: ?string, company: ?string}>
     */
    public function contactCards(Business $business, $appointments): array
    {
        return $this->contacts->cards($business, $appointments->pluck('contact_id')->unique()->values()->all());
    }

    /**
     * How many calls of the matching set fall in each of the given groups (the number on a date-group header), counted
     * over the FULL matching set — not over the rows that happen to be on this page.
     *
     * @param  array{tab?: string, q?: string, type?: string, staff?: string}  $filters
     * @param  list<string>  $groupKeys
     * @return array<string, int>
     */
    public function groupCounts(BusinessLocation $location, Business $business, array $filters, array $groupKeys, string $timezone, ?CarbonInterface $now = null): array
    {
        $now = $this->utcNow($now);
        $tab = $this->tab($filters['tab'] ?? null);
        $today = Carbon::now($timezone)->startOfDay();
        $counts = [];

        foreach (array_unique($groupKeys) as $key) {
            $query = $this->matching($location, $business, $filters, $tab, $now);

            if (str_starts_with($key, 'm:') || str_starts_with($key, 'p:')) {
                $month = Carbon::createFromFormat('!Y-m', substr($key, 2), $timezone)->startOfMonth();
                $query->where('start_at', '>=', $month->copy()->utc())->where('start_at', '<', $month->copy()->addMonth()->startOfMonth()->utc());
                // 'p:' is the part of a month before today, 'm:' the part 14+ days out. The near windows have their
                // own groups, and keeping the two apart stops one month header being counted (or shown) twice.
                $key[0] === 'p'
                    ? $query->where('start_at', '<', $today->copy()->utc())
                    : $query->where('start_at', '>=', $today->copy()->addDays(14)->utc());
            } else {
                [$from, $to] = match ($key) {
                    'today' => [0, 1],
                    'tomorrow' => [1, 2],
                    'week' => [2, 7],
                    default => [7, 14],
                };
                $query->where('start_at', '>=', $today->copy()->addDays($from)->utc())->where('start_at', '<', $today->copy()->addDays($to)->utc());
            }

            $counts[$key] = $query->count();
        }

        return $counts;
    }

    /**
     * [key, label] of the date group a call sits in, from its Business-local day relative to today.
     *
     * @return array{0: string, 1: string}
     */
    public static function group(CarbonInterface $localStart, string $timezone): array
    {
        $today = Carbon::now($timezone)->startOfDay();
        $day = Carbon::create($localStart->year, $localStart->month, $localStart->day, 0, 0, 0, $timezone);
        $diff = (int) $today->diffInDays($day, false);

        return match (true) {
            $diff === 0 => ['today', 'Today'],
            $diff === 1 => ['tomorrow', 'Tomorrow'],
            $diff >= 2 && $diff < 7 => ['week', 'Later this week'],
            $diff >= 7 && $diff < 14 => ['next', 'Next week'],
            $diff < 0 => ['p:' . $localStart->format('Y-m'), $localStart->format('F Y')],
            default => ['m:' . $localStart->format('Y-m'), $localStart->format('F Y')],
        };
    }

    public static function staffName(User $user): string
    {
        return trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->email ?? ('User #' . $user->id));
    }

    public function tab(mixed $tab): string
    {
        return is_string($tab) && in_array($tab, self::TABS, true) ? $tab : 'upcoming';
    }

    /** The bucket ('upcoming' | 'past' | 'cancelled') one appointment belongs to, mirroring the tab predicates exactly. */
    public static function bucketOf(Appointment $appointment, ?CarbonInterface $now = null): string
    {
        if ($appointment->status === AppointmentStatus::Cancelled) {
            return 'cancelled';
        }

        return $appointment->status === AppointmentStatus::Scheduled
            && Carbon::parse($appointment->end_at)->utc()->greaterThan($now ?? Carbon::now('UTC'))
            ? 'upcoming'
            : 'past';
    }

    // -----------------------------------------------------------------
    // Query building
    // -----------------------------------------------------------------

    /** The Location's calls matching the tab and every filter — the one definition that counts, orders and pages all use. */
    private function matching(BusinessLocation $location, Business $business, array $filters, string $tab, CarbonInterface $now): Builder
    {
        $query = Appointment::query()->where('business_location_id', $location->id);

        $this->applyTab($query, $tab, $now);

        $type = $filters['type'] ?? '';

        if (is_string($type) && $type !== '' && $type !== 'all') {
            // A call type of another Location resolves to nothing, so it filters to an empty list, never to someone else's rows.
            $typeId = BookingType::query()->where('business_location_id', $location->id)->where('uid', $type)->value('id');
            $typeId === null ? $query->whereRaw('1 = 0') : $query->where('booking_type_id', $typeId);
        }

        $staff = $filters['staff'] ?? '';

        if (is_string($staff) && $staff !== '' && $staff !== 'all') {
            ctype_digit($staff) ? $query->where('staff_user_id', (int) $staff) : $query->whereRaw('1 = 0');
        }

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $search = mb_substr($search, 0, 100);
            $like = '%' . addcslashes($search, '%_\\') . '%';

            $query->where(function (Builder $match) use ($business, $search, $like, $location): void {
                $match->whereIn('contact_id', $this->contacts->matchingContactIds($business, $search))
                    ->orWhereIn('booking_type_id', BookingType::query()->where('business_location_id', $location->id)->where('name', 'like', $like)->select('id'));
            });
        }

        return $query;
    }

    private function applyTab(Builder $query, string $tab, CarbonInterface $now): void
    {
        $scheduled = AppointmentStatus::Scheduled->value;

        match ($tab) {
            'upcoming' => $query->where('status', $scheduled)->where('end_at', '>', $now),
            'past' => $query->where(fn (Builder $past) => $past
                ->whereIn('status', [AppointmentStatus::Completed->value, AppointmentStatus::NoShow->value])
                ->orWhere(fn (Builder $ended) => $ended->where('status', $scheduled)->where('end_at', '<=', $now))),
            'cancelled' => $query->where('status', AppointmentStatus::Cancelled->value),
            default => null,
        };
    }

    private function ordered(Builder $query, bool $ascending): Builder
    {
        $direction = $ascending ? 'asc' : 'desc';

        return $query->orderBy('start_at', $direction)->orderBy('id', $direction);
    }

    /** @param array{0: int, 1: int} $position [start_at unix seconds, id] */
    private function after(Builder $query, array $position, bool $ascending): void
    {
        $at = Carbon::createFromTimestampUTC($position[0]);
        $operator = $ascending ? '>' : '<';

        $query->where(fn (Builder $next) => $next
            ->where('start_at', $operator, $at)
            ->orWhere(fn (Builder $tie) => $tie->where('start_at', $at)->where('id', $operator, $position[1])));
    }

    // -----------------------------------------------------------------
    // Cursor
    // -----------------------------------------------------------------

    private function cursorFor(Appointment $appointment): string
    {
        return $this->utcTimestamp($appointment->start_at) . '.' . (int) $appointment->id;
    }

    /** @return ?array{0: int, 1: int} */
    private function parseCursor(?string $cursor): ?array
    {
        if (is_string($cursor) && preg_match('/^(\d{1,12})\.(\d{1,12})$/', $cursor, $m) === 1) {
            return [(int) $m[1], (int) $m[2]];
        }

        return null;
    }

    private function utcTimestamp(mixed $value): int
    {
        return Carbon::parse($value)->utc()->getTimestamp();
    }

    private function utcNow(?CarbonInterface $now): Carbon
    {
        return ($now === null ? Carbon::now('UTC') : Carbon::instance($now))->utc();
    }
}
