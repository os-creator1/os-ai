<?php

namespace Tests\Feature\AgencyOutreach;

use App\Library\AgencyOutreach\Analytics\AnalyticsFilters;
use App\Library\AgencyOutreach\Analytics\OutreachAnalytics;
use App\Library\AgencyOutreach\OutreachCalendar;
use App\Library\AgencyOutreach\OutreachSlotUnavailableException;
use App\Library\AgencyOutreach\OutreachCalendarBookings;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectCampaign;
use App\Models\Appointment;
use App\Models\BookingType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tests\Feature\Calendar\Concerns\CreatesCalendarHttpFixtures;
use Tests\TestCase;

/**
 * The REAL Outreach calendar adapter against the real booking engine (no messaging, no model, no provider):
 * it resolves the Agency's own booking type from its booking link, lists the public scheduler's real slots and
 * books through AppointmentBookingService, refusing a slot that is already taken.
 */
class OutreachCalendarAdapterTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCalendarHttpFixtures;

    private BookingType $type;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-25 12:00:00 UTC');
        $this->bootCalendarHttpFixtures();
        $staff = $this->bookableStaff();
        $this->type = $this->bookingType();
        $this->type->staff()->attach($staff->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function calendarBooking(): void
    {
        $calendar = app(OutreachCalendar::class);
        $url = route('public.booking.show', [$this->type->public_booking_uuid]);
        $target = $calendar->resolve($this->workspace, $url);
        $calendar->book($this->workspace, $target, Carbon::parse('2027-03-01 15:00 UTC'),
            new AgencyProspect(['phone' => '14155551234', 'contact_name' => 'Dana Maple']), 'dana@maple.test');
    }

    private function activeProspect(): AgencyProspect
    {
        return AgencyProspect::create([
            'workspace_id' => $this->workspace->id, 'company_name' => 'Maple',
            'phone' => '14155551234', 'status' => 'active',
        ]);
    }

    public function test_calendar_booking_stops_outreach_and_records_first_booking_for_analytics(): void
    {
        $prospect = $this->activeProspect();
        $campaign = AgencyProspectCampaign::create([
            'workspace_id' => $this->workspace->id, 'name' => 'Outreach', 'status' => 'active',
            'sending_mode' => 'managed', 'opening_message' => 'Hello',
        ]);
        $member = $prospect->campaignMemberships()->create([
            'workspace_id' => $this->workspace->id, 'campaign_id' => $campaign->id,
            'stage' => 3, 'enrolled_at' => now(), 'followup_at' => now()->addHour(),
        ]);
        $member->messages()->create([
            'workspace_id' => $this->workspace->id, 'direction' => 'outbound', 'purpose' => 'initial',
            'status' => 'sent', 'sent_at' => now()->subMinute(), 'body' => 'Hello',
        ]);
        $filters = AnalyticsFilters::fromRequest(Request::create('/', 'GET'));
        $this->assertSame(0, (new OutreachAnalytics($this->workspace, $filters))->kpis()['booked']);
        $this->calendarBooking();
        $this->assertSame(1, (new OutreachAnalytics($this->workspace, $filters))->kpis()['booked']);
        $this->assertSame('booked', $prospect->refresh()->status->value);
        $this->assertTrue($prospect->booked_at->equalTo(Appointment::sole()->created_at));
        $this->assertSame(6, $member->refresh()->stage->value);
        $this->assertNotNull($member->followup_cancelled_at);
        $this->assertNull($member->followup_at);
        $this->assertFalse(OutreachCalendarBookings::isConfirmation($member, 'outreach:booked:unrelated'));
    }

    public function test_existing_calendar_booking_blocks_a_newly_imported_prospect(): void
    {
        $this->calendarBooking();
        $prospect = $this->activeProspect();
        $this->assertTrue(app(OutreachCalendarBookings::class)->blocks($this->business, $prospect));
        $this->assertSame('booked', $prospect->refresh()->status->value);
        $this->assertNotNull($prospect->booked_at);
    }

    public function test_calendar_booking_preserves_opt_out(): void
    {
        $prospect = $this->activeProspect();
        $prospect->update(['status' => 'stopped', 'stop_reason' => 'opt_out', 'stopped_at' => now()]);
        $this->calendarBooking();
        $this->assertSame('stopped', $prospect->refresh()->status->value);
        $this->assertSame('opt_out', $prospect->stop_reason);
    }

    public function test_the_adapter_resolves_lists_and_books_through_the_real_calendar_and_refuses_a_taken_slot(): void
    {
        $calendar = app(OutreachCalendar::class);
        $url = route('public.booking.show', [$this->type->public_booking_uuid]);

        $this->assertTrue($calendar->configured($this->workspace, $url));
        $this->assertFalse($calendar->configured($this->workspace, 'https://cal.example.test/snap'), 'A link that is not this app\'s own booking page is not a configured calendar.');
        $this->assertFalse($calendar->configured($this->workspace, route('public.booking.show', ['00000000-0000-4000-8000-000000000000'])), "Another Business's (or unknown) booking type is never reachable by a pasted uuid.");

        $target = $calendar->resolve($this->workspace, $url);
        $this->assertNotNull($target);
        $this->assertSame((int) $this->type->id, $target->bookingTypeId);
        $this->assertSame(60, $target->durationMinutes);

        $slots = $calendar->slotsForDay($this->workspace, $target, '2027-03-01', $target->timezone);
        $ten = Carbon::parse('2027-03-01 10:00', 'America/New_York')->utc();
        $this->assertTrue(collect($slots)->contains(fn (Carbon $slot): bool => $slot->equalTo($ten)), 'The real public-scheduler slots are what is offered.');
        $this->assertSame([], $calendar->slotsForDay($this->workspace, $target, '2027-03-02', $target->timezone), 'No availability rule on Tuesday: nothing is offered.');

        $prospect = new \App\Models\AgencyProspect(['phone' => '14155551234', 'contact_name' => 'Dana Maple', 'company_name' => 'Maple Venue']);
        $seen = null;
        $booked = $calendar->book($this->workspace, $target, $ten, $prospect, 'dana@maple.test', function (string $uid) use (&$seen): void {
            $seen = $uid;
        });

        $appointment = Appointment::query()->sole();
        $this->assertSame($appointment->uid, $booked->uid);
        $this->assertSame($appointment->uid, $seen, 'The in-transaction hook receives the new appointment.');
        $this->assertSame('2027-03-01 15:00:00', Carbon::parse($appointment->start_at)->utc()->toDateTimeString());
        $this->assertTrue($calendar->hasUpcomingAppointment($target, $prospect));

        $this->expectException(OutreachSlotUnavailableException::class);
        try {
            $calendar->book($this->workspace, $target, $ten, new \App\Models\AgencyProspect(['phone' => '14155559999', 'contact_name' => 'Other One']), 'other@maple.test');
        } finally {
            $this->assertSame(1, Appointment::query()->count(), 'The refusal leaves nothing behind.');
        }
    }
}
