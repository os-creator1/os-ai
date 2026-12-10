<?php

namespace Tests\Feature\Mobile;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\V1Acceptance\CalendarBooking\CalendarJourneyTestCase;

/**
 * My availability on the phone, on the REAL booking engine: what the person sets here is exactly what booking checks.
 * Time is frozen on Thu 2027-02-25, so Mon 2027-03-01 is the bookable Monday (giveMondayAvailability covers it).
 */
class MobileAvailabilityTest extends CalendarJourneyTestCase
{
    private string $token;
    private string $loc;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        $user = $this->owner->user;
        $user->forceFill(['password' => Hash::make('correct-horse-battery'), 'email_verified_at' => now()])->save();
        $this->app['auth']->forgetGuards();
        $this->token = $this->postJson('/api/mobile/v1/auth/login', [
            'email' => $user->email, 'password' => 'correct-horse-battery',
            'device' => ['installation_id' => 'install-' . Str::random(8), 'platform' => 'android'],
        ])->assertOk()->json('data.token');
        // The signed-in owner is the one person who can take the booking, so their availability decides it.
        $this->giveMondayAvailability((int) $user->id, $this->locationA);
        $this->typeWithStaff($this->locationA, $user);
        $this->loc = $this->locationA->uid;
    }

    private function api(string $method, string $tail, array $body = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
            ->json($method, "/api/mobile/v1/workspaces/{$this->workspace->uid}/businesses/{$this->business->uid}/{$tail}", $body);
    }

    private function book(string $time, string $date = '2027-03-01')
    {
        return $this->api('POST', "calendar/locations/{$this->loc}/appointments", [
            'contact_uid' => $this->contactUidAt($this->locationA), 'date' => $date, 'time' => $time, 'duration_minutes' => 30,
        ]);
    }

    public function test_saving_still_works_after_many_ordinary_reads_in_the_same_minute(): void
    {
        // Reads and writes used to share one per-user counter (unnamed throttles), so a busy app got 429 "Too many tries" on Save.
        for ($i = 0; $i < 45; $i++) {
            $this->api('GET', 'calendar/availability')->assertOk();
        }

        $this->api('PUT', 'calendar/availability/week', ['week' => ['6' => []]])->assertOk();
    }

    public function test_the_weekly_hours_can_be_read_and_replaced_and_bad_hours_are_refused(): void
    {
        $this->api('GET', 'calendar/availability')->assertOk()->assertJsonCount(7, 'data.weekly')->assertJsonPath('data.weekly.0.day', 1);

        $this->api('PUT', 'calendar/availability/week', ['week' => ['1' => [['start' => '08:00', 'end' => '12:00'], ['start' => '13:00', 'end' => '17:00']], '6' => []]])
            ->assertOk()->assertJsonPath('data.weekly.0.windows.1.start', '13:00')->assertJsonPath('data.weekly.5.windows', []);

        $this->api('PUT', 'calendar/availability/week', ['week' => ['1' => [['start' => '09:00', 'end' => '12:00'], ['start' => '11:00', 'end' => '13:00']]]])->assertStatus(422);
        $this->api('PUT', 'calendar/availability/week', ['week' => ['1' => [['start' => '12:00', 'end' => '09:00']]]])->assertStatus(422);
        $this->api('PUT', 'calendar/availability/week', ['week' => ['9' => []]])->assertStatus(422);
    }

    public function test_changing_one_day_changes_what_can_be_booked_that_day_only_and_can_be_undone(): void
    {
        $this->book('10:00')->assertCreated(); // inside the usual Monday hours

        // Close that Monday: nothing more can be booked, and the day is flagged as changed.
        $this->api('PUT', 'calendar/availability/days/2027-03-01', ['windows' => [], 'note' => 'Holiday'])->assertOk()->assertJsonPath('data.bookings_outside', 1);
        $this->book('11:00')->assertStatus(409);
        $this->api('GET', 'calendar/availability/days?from=2027-03-01&to=2027-03-01')->assertOk()
            ->assertJsonPath('data.0.changed', true)->assertJsonPath('data.0.windows', [])->assertJsonPath('data.0.override_note', 'Holiday');

        // Open only the afternoon that day.
        $this->api('PUT', 'calendar/availability/days/2027-03-01', ['windows' => [['start' => '15:00', 'end' => '17:00']]])->assertOk();
        $this->book('11:00')->assertStatus(409);
        $this->book('15:00')->assertCreated();

        // Back to the usual hours.
        $this->api('DELETE', 'calendar/availability/days/2027-03-01')->assertOk();
        $this->book('11:00')->assertCreated();
        $this->api('GET', 'calendar/availability/days?from=2027-03-01&to=2027-03-01')->assertJsonPath('data.0.changed', false);
    }

    public function test_blocked_time_stops_bookings_in_it_shows_on_the_day_and_can_be_removed(): void
    {
        $made = $this->api('POST', 'calendar/availability/time-off', ['kind' => 'block', 'start_date' => '2027-03-01', 'start_time' => '10:00', 'end_time' => '12:00', 'note' => "Kid's recital"])
            ->assertCreated()->assertJsonPath('data.kind', 'block')->assertJsonPath('data.start_time', '10:00')->assertJsonPath('data.note', "Kid's recital");
        $id = $made->json('data.id');

        $this->book('10:30')->assertStatus(409);
        $this->book('13:00')->assertCreated();
        $day = $this->api('GET', 'calendar/availability/days?from=2027-03-01&to=2027-03-01')->assertOk()->assertJsonPath('data.0.changed', true);
        $this->assertSame('10:00', $day->json('data.0.blocks.0.start_time'));
        $this->assertSame('12:00', $day->json('data.0.blocks.0.end_time'));
        $this->assertFalse($day->json('data.0.blocks.0.all_day'));

        $this->api('GET', 'calendar/availability')->assertJsonPath('data.changes.0.kind', 'block');
        $this->api('DELETE', "calendar/availability/time-off/{$id}")->assertOk();
        $this->book('10:30')->assertCreated();
        $this->api('DELETE', "calendar/availability/time-off/{$id}")->assertNotFound();
    }

    public function test_a_day_off_and_days_away_block_whole_days_and_report_bookings_that_stay(): void
    {
        $this->book('10:00')->assertCreated();
        $this->api('POST', 'calendar/availability/time-off', ['kind' => 'away', 'start_date' => '2027-03-01', 'end_date' => '2027-03-03'])
            ->assertCreated()->assertJsonPath('data.kind', 'away')->assertJsonPath('data.date', '2027-03-01')->assertJsonPath('data.end_date', '2027-03-03')->assertJsonPath('data.existing_bookings', 1);
        $this->book('11:00')->assertStatus(409);
        $days = $this->api('GET', 'calendar/availability/days?from=2027-03-01&to=2027-03-04')->assertOk();
        $this->assertTrue($days->json('data.2.blocks.0.all_day'));
        $this->assertSame([], $days->json('data.3.blocks'));

        $this->api('POST', 'calendar/availability/time-off', ['kind' => 'off', 'start_date' => '2027-03-08'])->assertCreated()->assertJsonPath('data.end_date', '2027-03-08');
    }

    public function test_time_off_in_the_past_or_with_bad_times_is_refused_and_a_bad_token_is_401(): void
    {
        $this->api('POST', 'calendar/availability/time-off', ['kind' => 'block', 'start_date' => '2027-03-01', 'start_time' => '12:00', 'end_time' => '10:00'])->assertStatus(422);
        $this->api('POST', 'calendar/availability/time-off', ['kind' => 'off', 'start_date' => '2027-02-01'])->assertStatus(422);
        $this->api('POST', 'calendar/availability/time-off', ['kind' => 'away', 'start_date' => '2027-03-05', 'end_date' => '2027-03-01'])->assertStatus(422);
        $this->api('PUT', 'calendar/availability/days/2027-02-01', ['windows' => []])->assertStatus(422);
        $this->token = 'bad';
        $this->api('GET', 'calendar/availability')->assertUnauthorized();
    }
}
