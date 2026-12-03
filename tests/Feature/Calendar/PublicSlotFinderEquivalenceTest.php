<?php

namespace Tests\Feature\Calendar;

use App\Enums\Calendar\AppointmentStatus;
use App\Library\Calendar\BookingConflictDetector;
use App\Library\Calendar\PublicSlotFinder;
use App\Library\Calendar\StaffAvailabilityCalculator;
use App\Models\Appointment;
use App\Models\BookingType;
use App\Models\StaffTimeOff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Calendar\Concerns\CreatesCalendarHttpFixtures;
use Tests\TestCase;

/**
 * The public scheduler loads the staff members' rules, time off, appointments and external busy blocks ONCE per request
 * and checks every candidate time in memory. That is only acceptable if it offers exactly what the canonical
 * per-time pair (StaffAvailabilityCalculator + BookingConflictDetector, the pair the booking write re-runs) would offer,
 * so this compares the two over a busy fixture: buffers, an internal appointment, time off, an external busy block, a
 * split shift, a closed weekday, and visitor time zones either side of the business zone. It also pins the query count.
 */
class PublicSlotFinderEquivalenceTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCalendarHttpFixtures;

    private BookingType $type;

    private int $staffId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-25 12:00:00 UTC');
        $this->bootCalendarHttpFixtures();
        $staff = $this->bookableStaff();
        $this->staffId = (int) $staff->id;
        $this->type = $this->bookingType(null, ['buffer_before_minutes' => 15, 'buffer_after_minutes' => 30, 'slot_interval_minutes' => 30]);
        $this->type->staff()->attach($staff->id);

        $loc = $this->locationA;
        // Monday 08:00-20:00 (fixture), plus Tuesday as a split shift and Wednesday closed.
        $this->giveMondayAvailability($this->staffId);
        foreach ([['09:00:00', '12:00:00'], ['13:30:00', '17:00:00']] as [$from, $to]) {
            DB::table('staff_availability_rules')->insert([
                'business_location_id' => $loc->id, 'staff_user_id' => $this->staffId, 'day_of_week' => 2,
                'start_time' => $from, 'end_time' => $to, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // An internal appointment on Monday Mar 1 at 10:00 NY (its own booking type has a before-buffer of 15).
        $other = $this->bookingType(null, ['name' => 'Other', 'buffer_before_minutes' => 15]);
        Appointment::create([
            'business_location_id' => $loc->id, 'booking_type_id' => $other->id, 'staff_user_id' => $this->staffId,
            'contact_id' => $this->contactId(), 'status' => AppointmentStatus::Scheduled,
            'start_at' => Carbon::parse('2027-03-01 10:00', 'America/New_York')->utc(),
            'end_at' => Carbon::parse('2027-03-01 11:00', 'America/New_York')->utc(),
        ]);
        // A cancelled one never blocks.
        Appointment::create([
            'business_location_id' => $loc->id, 'booking_type_id' => $other->id, 'staff_user_id' => $this->staffId,
            'contact_id' => $this->contactId(), 'status' => AppointmentStatus::Cancelled,
            'start_at' => Carbon::parse('2027-03-01 15:00', 'America/New_York')->utc(),
            'end_at' => Carbon::parse('2027-03-01 16:00', 'America/New_York')->utc(),
        ]);
        // Time off Monday Mar 8, 12:00-14:00 NY.
        StaffTimeOff::create([
            'staff_user_id' => $this->staffId,
            'start_at' => Carbon::parse('2027-03-08 12:00', 'America/New_York')->utc(),
            'end_at' => Carbon::parse('2027-03-08 14:00', 'America/New_York')->utc(),
        ]);
        // An external busy block Monday Mar 15, 16:00-17:00 NY.
        $connectionId = DB::table('external_calendar_connections')->insertGetId([
            'uid' => (string) Str::uuid(), 'user_id' => $this->staffId, 'provider' => 'google', 'state' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('external_calendar_busy_blocks')->insert([
            'external_calendar_connection_id' => $connectionId, 'provider_event_id' => 'evt-1',
            'start_at' => Carbon::parse('2027-03-15 16:00', 'America/New_York')->utc(),
            'end_at' => Carbon::parse('2027-03-15 17:00', 'America/New_York')->utc(),
            'synced_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** What the canonical pair offers for one visitor day, asking the database about every candidate time separately. */
    private function reference(string $visitorDate, string $visitorTz): array
    {
        $finder = app(PublicSlotFinder::class);
        $calc = app(StaffAvailabilityCalculator::class);
        $conflicts = app(BookingConflictDetector::class);
        $biz = 'America/New_York';
        [$first, $last] = $finder->window($biz, $this->type);
        $earliest = $finder->earliestStart($this->type);
        $found = [];
        for ($off = -2; $off <= 2; $off++) {
            $date = Carbon::createFromFormat('!Y-m-d', $visitorDate, $biz)->addDays($off)->toDateString();
            if ($date < $first || $date > $last) {
                continue;
            }
            for ($m = 0; $m < 1440; $m += 30) {
                $time = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
                $start = $finder->instantFor($date, $time, $biz);
                if ($start === null || $start->lessThanOrEqualTo(now()->utc()) || $start->lessThan($earliest)
                    || $start->copy()->setTimezone($visitorTz)->toDateString() !== $visitorDate) {
                    continue;
                }
                $end = $start->copy()->addMinutes((int) $this->type->duration_minutes);
                if ($calc->isAvailable($this->staffId, $this->locationA, $start, $end)
                    && ! $conflicts->hasConflict($this->staffId, $start, $end, null, $this->type->bufferBeforeMinutes(), $this->type->bufferAfterMinutes())) {
                    $found[] = $start->toIso8601ZuluString();
                }
            }
        }
        sort($found);

        return $found;
    }

    public function test_every_offered_time_matches_the_canonical_per_time_pair_across_the_window_and_time_zones(): void
    {
        $finder = app(PublicSlotFinder::class);
        $checked = 0;
        $withSlots = 0;
        for ($d = Carbon::parse('2027-02-26'); $d->lessThanOrEqualTo(Carbon::parse('2027-03-28')); $d->addDay()) {
            foreach (['America/New_York', 'Europe/Vilnius', 'Pacific/Auckland', 'America/Los_Angeles'] as $tz) {
                $date = $d->toDateString();
                $got = array_column($finder->slotsForDay($this->locationA, $this->type, [$this->staffId], $date, $tz, 'America/New_York'), 'start');
                sort($got);
                $this->assertSame($this->reference($date, $tz), $got, "slots for $date as seen from $tz");
                $checked++;
                $withSlots += $got === [] ? 0 : 1;
            }
        }
        $this->assertGreaterThan(40, $checked);
        $this->assertGreaterThan(10, $withSlots, 'the fixture must actually offer times, or this proves nothing');
    }

    public function test_open_dates_for_a_month_are_exactly_the_days_that_have_a_canonical_slot(): void
    {
        $finder = app(PublicSlotFinder::class);
        foreach (['2027-02', '2027-03', '2027-04'] as $month) {
            foreach (['America/New_York', 'Europe/Vilnius'] as $tz) {
                $got = $finder->availableDates($this->locationA, $this->type, [$this->staffId], $month, $tz, 'America/New_York');
                $expected = [];
                for ($d = Carbon::createFromFormat('!Y-m-d', $month.'-01'); $d->format('Y-m') === $month; $d->addDay()) {
                    if ($this->reference($d->toDateString(), $tz) !== []) {
                        $expected[] = $d->toDateString();
                    }
                }
                $this->assertSame($expected, $got, "open dates $month from $tz");
            }
        }
    }

    public function test_a_day_and_a_month_cost_a_handful_of_queries_not_one_set_per_candidate_time(): void
    {
        $finder = app(PublicSlotFinder::class);
        DB::enableQueryLog();
        $slots = $finder->slotsForDay($this->locationA, $this->type, [$this->staffId], '2027-03-22', 'America/New_York', 'America/New_York');
        $dayQueries = count(DB::getQueryLog());
        DB::flushQueryLog();
        $dates = $finder->availableDates($this->locationA, $this->type, [$this->staffId], '2027-03', 'America/New_York', 'America/New_York');
        $monthQueries = count(DB::getQueryLog());

        $this->assertNotEmpty($slots);
        $this->assertNotEmpty($dates);
        $this->assertLessThanOrEqual(10, $dayQueries);
        $this->assertLessThanOrEqual(10, $monthQueries);
    }
}
