<?php

namespace Tests\Feature\AgencyOutreach;

use App\Events\Calendar\AppointmentCancelled;
use App\Events\Calendar\AppointmentRescheduled;
use App\Events\Calendar\AppointmentScheduled;
use App\Jobs\Outreach\OutreachFollowUpJob;
use App\Jobs\Outreach\OutreachRespondJob;
use App\Library\AgencyOutreach\Analytics\AnalyticsFilters;
use App\Library\AgencyOutreach\Analytics\OutreachAnalytics;
use App\Library\AgencyOutreach\OutreachBookingDetector;
use App\Library\AgencyOutreach\OutreachCalendar;
use App\Library\AgencyOutreach\OutreachCampaignService;
use App\Library\AgencyOutreach\OutreachMetrics;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectBooking;
use App\Models\AgencyProspectCampaign;
use App\Models\AgencyProspectCampaignMember;
use App\Models\AgencyProspectMessage;
use App\Models\Appointment;
use App\Models\AppointmentNotification;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\ContactGroups;
use App\Models\Contacts;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\AgencyOutreach\Concerns\BuildsOutreachFixtures;
use Tests\Feature\AgencyOutreach\Support\FakeOutreachCalendar;
use Tests\TestCase;

/**
 * Automatic booking detection, campaign attribution and immediate suppression, through the REAL lifecycle events,
 * listener, send pipeline and jobs. Only the provider, the model and the Calendar's slot source are doubles: no live
 * SMS, email, appointment or paid AI call is ever made. Appointments are rows plus the engine's own events.
 */
class OutreachBookingDetectionTest extends TestCase
{
    use RefreshDatabase;
    use BuildsOutreachFixtures;

    private const PHONE = '12145551000';

    private FakeOutreachCalendar $calendar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOutreach();
        Carbon::setTestNow('2026-12-11 18:00:00 UTC');
        $this->calendar = new FakeOutreachCalendar();
        $this->app->instance(OutreachCalendar::class, $this->calendar);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ fixtures

    /**
     * An Agency whose prospect was texted by campaign "23" and has answered once.
     *
     * @return array{customer: \App\Models\Customer, business: Business, workspace: Workspace, campaign: AgencyProspectCampaign, prospect: AgencyProspect, member: AgencyProspectCampaignMember, location: BusinessLocation, type: int}
     */
    private function world(string $phone = self::PHONE, string $name = 'Snap Booth Co', string $campaignName = '23', array $prospect = [], bool $talk = true): array
    {
        [$customer, $business, $workspace] = $this->agency($name);
        $this->saveScript($workspace);
        $campaign = $this->managedCampaign($workspace, ['name' => $campaignName]);
        $prospectRow = $this->prospect($workspace, $phone, $prospect);
        $member = $this->enroll($workspace, $campaign, $prospectRow);

        if ($talk) {
            $before = count($this->sentBodies());
            $this->inbound($business, 'yes sure', $phone);
            $this->assertCount($before + 1, $this->sentBodies(), 'The campaign contacted the prospect.');
        }

        $location = BusinessLocation::query()->where('business_id', $business->id)->first()
            ?? BusinessLocation::create(['business_id' => $business->id, 'service_mode' => 'storefront', 'country_code' => 'US']);
        $type = DB::table('booking_types')->insertGetId([
            'uid' => (string) Str::uuid(), 'public_booking_uuid' => (string) Str::uuid(), 'business_location_id' => $location->id,
            'name' => 'Intro call', 'duration_minutes' => 30, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return compact('customer', 'business', 'workspace', 'campaign', 'member', 'location', 'type') + ['prospect' => $prospectRow];
    }

    private function contact(array $w, string $phone = self::PHONE, ?string $email = null): int
    {
        $group = ContactGroups::create(['customer_id' => $w['business']->customer_id, 'business_id' => $w['business']->id, 'name' => 'G' . uniqid(), 'status' => true]);
        $id = DB::table('contacts')->insertGetId([
            'uid' => (string) Str::uuid(), 'customer_id' => $w['business']->customer_id, 'business_id' => $w['business']->id,
            'location_id' => $w['location']->id, 'group_id' => $group->id, 'phone' => $phone, 'status' => Contacts::STATUS_SUBSCRIBE,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        if ($email !== null) {
            $group->contactGroupFields()->create(['contact_group_id' => $group->id, 'type' => 'text', 'label' => 'Email', 'tag' => 'EMAIL', 'required' => false, 'visible' => true]);
            Contacts::query()->find($id)->updateFields(['EMAIL' => $email]);
        }

        return $id;
    }

    /** One real appointment row; `$event` hands it to the Calendar's own AppointmentScheduled event, as the engine does. */
    private function appointment(array $w, int $contactId, bool $event = true, array $overrides = []): Appointment
    {
        $id = DB::table('appointments')->insertGetId(array_merge([
            'uid' => (string) Str::uuid(), 'business_location_id' => $w['location']->id, 'booking_type_id' => $w['type'],
            'staff_user_id' => $w['customer']->user_id, 'contact_id' => $contactId, 'status' => 'scheduled',
            'start_at' => '2026-12-14 15:00:00', 'end_at' => '2026-12-14 15:30:00', 'reschedule_count' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ], $overrides));

        $appointment = Appointment::query()->findOrFail($id);

        if ($event) {
            $this->scheduled($w, $appointment);
        }

        return $appointment;
    }

    private function scheduled(array $w, Appointment $a): void
    {
        AppointmentScheduled::dispatch((int) $a->id, (int) $w['business']->id, (int) $w['location']->id, (int) $w['type'], (int) $a->staff_user_id,
            (int) $a->contact_id, null, '2026-12-14T15:00:00Z', '2026-12-14T15:30:00Z', $a->created_by_user_id === null ? null : (int) $a->created_by_user_id);
    }

    private function booked(array $w, ?AgencyProspectCampaign $campaign = null): int
    {
        $campaign ??= $w['campaign'];

        return app(OutreachCampaignService::class)->summaries($w['workspace'], collect([$campaign]))[$campaign->id]['booked'];
    }

    private function fresh(AgencyProspectCampaignMember $member): AgencyProspectCampaignMember
    {
        return $member->fresh();
    }

    // ------------------------------------------------------------------ detection

    public function test_an_independent_calendar_booking_moves_the_campaign_counter_from_zero_to_one_without_another_inbound(): void
    {
        $w = $this->world();
        $this->assertSame(0, $this->booked($w));
        $sent = count($this->sentBodies());

        $a = $this->appointment($w, $this->contact($w));

        $this->assertSame(1, $this->booked($w), 'Calls booked is 1 with no further inbound message.');
        $member = $this->fresh($w['member']);
        $this->assertSame(6, $member->stage->value);
        $this->assertNotNull($member->booked_at);
        $this->assertSame((int) $a->id, (int) $member->booking_appointment_id);
        $prospect = $w['prospect']->fresh();
        $this->assertSame('booked', $prospect->status->value);
        $this->assertNotNull($prospect->booked_at, 'The prospect booking timestamp is recorded.');
        $booking = AgencyProspectBooking::query()->where('appointment_id', $a->id)->firstOrFail();
        $this->assertTrue($booking->credited);
        $this->assertSame($w['campaign']->id, (int) $booking->campaign_id);
        $this->assertSame('2026-12-14 15:00:00', $booking->start_at->format('Y-m-d H:i:s'));
        $this->assertCount($sent, $this->sentBodies(), 'Detection sends nothing.');
        $this->assertSame(1, app(OutreachMetrics::class)->forWorkspace($w['workspace'])['booked']);
        $this->assertSame(0, AppointmentNotification::query()->count(), 'No Calendar notification is created by Outreach.');
    }

    public function test_a_manually_created_appointment_is_detected(): void
    {
        $w = $this->world();
        $this->appointment($w, $this->contact($w), true, ['created_by_user_id' => $w['customer']->user_id]);

        $this->assertSame(1, $this->booked($w));
        $this->assertSame('booked', $w['prospect']->fresh()->status->value);
    }

    public function test_a_queued_follow_up_cannot_send_after_booking_while_an_unbooked_control_still_sends(): void
    {
        $w = $this->world(self::PHONE, 'Snap Booth Co', '23', [], false);
        $control = $this->world('12145552000', 'Control Co', '23', [], false);
        $due = ['stage' => 4, 'followup_at' => now()->subMinute(), 'booking_link_sent_at' => now()->subDay()];
        $w['member']->update($due);
        $control['member']->update($due);
        $sentBefore = count($this->sentBodies());

        $this->appointment($w, $this->contact($w));
        app()->call([new OutreachFollowUpJob($w['member']->id), 'handle']);
        $this->assertCount($sentBefore, $this->sentBodies(), 'The booked prospect gets no follow-up.');
        $this->assertNotNull($this->fresh($w['member'])->followup_cancelled_at);

        app()->call([new OutreachFollowUpJob($control['member']->id), 'handle']);
        $this->assertCount($sentBefore + 1, $this->sentBodies(), 'The harness does send an unbooked follow-up.');
    }

    public function test_a_delayed_job_rechecks_the_calendar_at_dispatch_even_if_the_event_was_never_processed(): void
    {
        $w = $this->world();
        $w['member']->update(['stage' => 4, 'followup_at' => now()->subMinute(), 'booking_link_sent_at' => now()->subDay(), 'last_outbound_at' => now()->subDay()]);
        $sent = count($this->sentBodies());

        $a = $this->appointment($w, $this->contact($w), false); // the event is lost

        $this->assertSame(0, $this->booked($w));
        app()->call([new OutreachFollowUpJob($w['member']->id), 'handle']);
        $this->assertCount($sent, $this->sentBodies());

        $verdict = app(\App\Library\AgencyOutreach\OutreachEligibility::class)->check($w['member']->fresh(), true);
        $this->assertFalse($verdict->ok());
        $this->assertSame('prospect_booked', $verdict->reason);
        $this->assertSame(1, $this->booked($w), 'The dispatch-time hit made the booking durable.');
        $this->assertSame(1, AgencyProspectBooking::query()->where('appointment_id', $a->id)->count());
    }

    public function test_an_inbound_message_after_booking_cannot_restart_the_sales_pitch(): void
    {
        $w = $this->world();
        $this->appointment($w, $this->contact($w));
        $sent = count($this->sentBodies());

        $this->inbound($w['business'], 'tell me more about the 9% commission', self::PHONE);
        $this->inbound($w['business'], 'sure, sounds good', self::PHONE);

        $this->assertCount($sent, $this->sentBodies());
        $this->assertSame(6, $this->fresh($w['member'])->stage->value);
    }

    public function test_a_pending_recovery_job_cannot_restart_the_sequence(): void
    {
        $w = $this->world();
        $key = $this->inbound($w['business'], 'ok', self::PHONE, null, false);
        $inboundId = (int) AgencyProspectMessage::query()->where('campaign_member_id', $w['member']->id)->where('direction', 'inbound')->max('id');
        $this->appointment($w, $this->contact($w));
        $sent = count($this->sentBodies());

        $this->deliverInbound($w['business'], self::PHONE, $key);
        app()->call([new OutreachRespondJob($w['member']->id, $inboundId), 'handle']);

        $this->assertCount($sent, $this->sentBodies());
    }

    public function test_the_bots_own_booking_is_credited_explicitly_and_its_confirmation_is_delivered_exactly_once(): void
    {
        $w = $this->world(self::PHONE, 'Snap Booth Co', '23', ['email' => 'known@maple.test']);
        $this->inbound($w['business'], 'ok', self::PHONE);
        $this->assertSame('Great. Can we do a quick call about it?', $this->sentBodies()[1]);
        $contact = $this->contact($w, self::PHONE, 'known@maple.test');
        $this->calendar->open(['2026-12-12 15:30:00']);
        // The real engine dispatches AppointmentScheduled inside book(), BEFORE the scheduler sends its confirmation.
        $this->calendar->afterBook = function (string $uid) use ($w, $contact): void {
            $a = $this->appointment($w, $contact, false, ['uid' => $uid, 'start_at' => '2026-12-12 15:30:00', 'end_at' => '2026-12-12 16:00:00']);
            $this->scheduled($w, $a);
        };

        $this->inbound($w['business'], 'Sure. I will not be available for a call until tomorrow morning, around 9:30am. Will that work for you?', self::PHONE);
        $key = $this->inbound($w['business'], 'yes', self::PHONE);
        $this->deliverInbound($w['business'], self::PHONE, $key);

        $confirmations = array_values(array_filter($this->sentBodies(), static fn (string $b): bool => str_starts_with($b, "You're booked")));
        $this->assertCount(1, $confirmations, 'The legitimate booking confirmation is delivered, once.');
        $this->assertSame(1, AgencyProspectMessage::query()->where('operation_key', 'like', 'outreach:booked:%')->count());
        $this->assertSame(1, $this->booked($w));
        $booking = AgencyProspectBooking::query()->firstOrFail();
        $this->assertSame('explicit', $booking->attribution);
        $this->assertSame('booked', $w['prospect']->fresh()->status->value);

        // After the confirmation nothing else is sold to them.
        $count = count($this->sentBodies());
        $this->inbound($w['business'], 'thanks!', self::PHONE);
        $this->assertCount($count, $this->sentBodies());
    }

    // ------------------------------------------------------------------ idempotency, lifecycle

    public function test_duplicate_booking_events_and_retries_count_once(): void
    {
        $w = $this->world();
        $a = $this->appointment($w, $this->contact($w));
        $stamp = $this->fresh($w['member'])->booked_at;

        $this->scheduled($w, $a);
        $this->scheduled($w, $a);
        app(OutreachBookingDetector::class)->record($a);

        $this->assertSame(1, AgencyProspectBooking::query()->count());
        $this->assertSame(1, $this->booked($w));
        $this->assertEquals($stamp, $this->fresh($w['member'])->booked_at);
    }

    public function test_rescheduling_preserves_attribution_and_never_adds_a_conversion(): void
    {
        $w = $this->world();
        $a = $this->appointment($w, $this->contact($w));

        DB::table('appointments')->where('id', $a->id)->update(['start_at' => '2026-12-18 17:00:00', 'end_at' => '2026-12-18 17:30:00', 'reschedule_count' => 1]);
        AppointmentRescheduled::dispatch((int) $a->id, (int) $w['business']->id, (int) $w['location']->id, 1, 1, '2026-12-14T15:00:00Z', '2026-12-14T15:30:00Z', '2026-12-18T17:00:00Z', '2026-12-18T17:30:00Z', null, 1);

        $booking = AgencyProspectBooking::query()->firstOrFail();
        $this->assertSame(1, AgencyProspectBooking::query()->count());
        $this->assertSame('2026-12-18 17:00:00', $booking->start_at->format('Y-m-d H:i:s'), 'The current appointment time is shown.');
        $this->assertSame($w['campaign']->id, (int) $booking->campaign_id);
        $this->assertTrue($booking->credited);
        $this->assertSame(1, $this->booked($w));
        $this->assertSame('scheduled', $booking->status);
        $this->assertSame('booked', $w['prospect']->fresh()->status->value, 'Automation stays suppressed.');
    }

    public function test_cancellation_keeps_the_conversion_and_does_not_restart_cold_outreach(): void
    {
        $w = $this->world();
        $a = $this->appointment($w, $this->contact($w));
        $w['member']->update(['followup_at' => now()->subMinute(), 'followup_cancelled_at' => null, 'booking_link_sent_at' => now()->subDay(), 'last_outbound_at' => now()->subDay()]);

        DB::table('appointments')->where('id', $a->id)->update(['status' => 'cancelled']);
        AppointmentCancelled::dispatch((int) $a->id, (int) $w['business']->id, (int) $w['location']->id, 1, null, null);
        $sent = count($this->sentBodies());

        $this->assertSame('cancelled', AgencyProspectBooking::query()->firstOrFail()->status);
        $this->assertSame(1, $this->booked($w), 'The historical conversion is preserved.');
        $this->assertSame('booked', $w['prospect']->fresh()->status->value);

        app()->call([new OutreachFollowUpJob($w['member']->id), 'handle']);
        $this->inbound($w['business'], 'actually can you pitch me again', self::PHONE);
        $this->assertCount($sent, $this->sentBodies(), 'A cancellation does not restart automated outreach.');
    }

    public function test_a_second_appointment_for_the_same_prospect_is_retained_not_counted(): void
    {
        $w = $this->world();
        $contact = $this->contact($w);
        $this->appointment($w, $contact);
        $second = $this->appointment($w, $contact, true, ['start_at' => '2026-12-20 15:00:00']);

        $this->assertSame(1, $this->booked($w));
        $row = AgencyProspectBooking::query()->where('appointment_id', $second->id)->firstOrFail();
        $this->assertFalse($row->credited);
        $this->assertSame('retained', $row->attribution);
        $this->assertSame(1, AgencyProspectBooking::query()->where('credited', true)->count());
    }

    // ------------------------------------------------------------------ attribution

    public function test_multiple_campaign_memberships_credit_only_the_most_recent_campaign_and_do_not_inflate(): void
    {
        $w = $this->world();
        $older = $this->managedCampaign($w['workspace'], ['name' => 'Older']);
        $olderMember = $this->enroll($w['workspace'], $older, $w['prospect']);
        $newer = $this->managedCampaign($w['workspace'], ['name' => 'Newest']);
        $newerMember = $this->enroll($w['workspace'], $newer, $w['prospect']);
        $this->outbound($olderMember, now()->subDays(10));
        $this->outbound($newerMember, now()->subDays(1));
        DB::table('agency_prospect_messages')->where('campaign_member_id', $w['member']->id)->update(['sent_at' => now()->subDays(20)]);

        $this->appointment($w, $this->contact($w));

        $this->assertSame(0, $this->booked($w, $w['campaign']));
        $this->assertSame(0, $this->booked($w, $older));
        $this->assertSame(1, $this->booked($w, $newer), 'Only the most recent contacting campaign is credited.');
        $this->assertNull($this->fresh($olderMember)->booked_at);
        $this->assertNotNull($this->fresh($w['member'])->followup_cancelled_at, 'Every campaign stops prospecting them.');
        $this->assertSame(1, app(OutreachMetrics::class)->forWorkspace($w['workspace'])['booked']);

        $kpi = fn (AgencyProspectCampaign $c): int => (int) (new OutreachAnalytics($w['workspace'], AnalyticsFilters::fromRequest(Request::create('/', 'GET', ['campaign' => $c->uid]))))->kpis()['booked'];
        $this->assertSame(1, $kpi($newer));
        $this->assertSame(0, $kpi($older));
        $this->assertSame(0, $kpi($w['campaign']));
    }

    public function test_a_booking_outside_the_attribution_window_or_a_tie_is_kept_without_inventing_credit(): void
    {
        $w = $this->world();
        DB::table('agency_prospect_messages')->where('campaign_member_id', $w['member']->id)->update(['sent_at' => now()->subDays(45)]);
        $this->appointment($w, $this->contact($w));

        $this->assertSame(0, $this->booked($w));
        $this->assertSame('unattributed', AgencyProspectBooking::query()->firstOrFail()->attribution);
        $this->assertSame('booked', $w['prospect']->fresh()->status->value, 'Outreach is still suppressed.');

        // A tie between two campaigns is ambiguous: no credit either.
        $x = $this->world('12145553000', 'Tie Co');
        $second = $this->managedCampaign($x['workspace'], ['name' => 'Second']);
        $secondMember = $this->enroll($x['workspace'], $second, $x['prospect']);
        $at = now()->subDay();
        DB::table('agency_prospect_messages')->where('campaign_member_id', $x['member']->id)->update(['sent_at' => $at]);
        $this->outbound($secondMember, $at);
        $this->appointment($x, $this->contact($x, '12145553000'));

        $this->assertSame(0, $this->booked($x));
        $this->assertSame(0, $this->booked($x, $second));
        $this->assertSame('ambiguous', AgencyProspectBooking::query()->where('workspace_id', $x['workspace']->id)->firstOrFail()->attribution);
        $this->assertSame('booked', $x['prospect']->fresh()->status->value);
    }

    public function test_an_opted_out_prospect_who_still_books_is_recorded_but_never_reactivated(): void
    {
        $w = $this->world();
        $w['prospect']->update(['status' => 'stopped', 'stop_reason' => 'opt_out', 'stopped_at' => now()]);
        $w['member']->update(['stage' => 99]);

        $this->appointment($w, $this->contact($w));

        $this->assertSame('stopped', $w['prospect']->fresh()->status->value);
        $this->assertSame(99, $this->fresh($w['member'])->stage->value);
        $this->assertNotNull($this->fresh($w['member'])->booked_at);
        $sent = count($this->sentBodies());
        $this->inbound($w['business'], 'hello', self::PHONE);
        $this->assertCount($sent, $this->sentBodies());
    }

    // ------------------------------------------------------------------ matching

    public function test_phone_numbers_in_other_formats_match_the_prospects_canonical_number(): void
    {
        $w = $this->world();
        $this->appointment($w, $this->contact($w, '2145551000')); // national form stored on the Contact

        $this->assertSame(1, $this->booked($w));
        $this->assertSame('phone', AgencyProspectBooking::query()->firstOrFail()->match_method);
    }

    public function test_an_unambiguous_email_matches_when_the_phone_does_not(): void
    {
        $w = $this->world(self::PHONE, 'Snap Booth Co', '23', ['email' => 'dana@maple.test']);
        $this->appointment($w, $this->contact($w, '19998887777', 'Dana@Maple.test'));

        $this->assertSame(1, $this->booked($w));
        $this->assertSame('email', AgencyProspectBooking::query()->firstOrFail()->match_method);
    }

    public function test_conflicting_identities_are_never_guessed(): void
    {
        $w = $this->world(self::PHONE, 'Snap Booth Co', '23', ['email' => 'one@maple.test']);
        $other = $this->prospect($w['workspace'], '12145559999', ['email' => 'two@maple.test', 'company_name' => 'Other']);
        $otherMember = $this->enroll($w['workspace'], $w['campaign'], $other);

        // Phone says prospect one; email says prospect two.
        $a = $this->appointment($w, $this->contact($w, self::PHONE, 'two@maple.test'));

        $row = AgencyProspectBooking::query()->where('appointment_id', $a->id)->firstOrFail();
        $this->assertNull($row->prospect_id);
        $this->assertSame('conflict', $row->attribution);
        $this->assertSame(0, $this->booked($w));
        $this->assertSame('active', $w['prospect']->fresh()->status->value);
        $this->assertSame('active', $other->fresh()->status->value);
        $this->assertNull($this->fresh($otherMember)->booked_at);

        // An email shared by two prospects is not an identity either.
        $this->prospect($w['workspace'], '12145558888', ['email' => 'shared@maple.test', 'company_name' => 'S1']);
        $this->prospect($w['workspace'], '12145557777', ['email' => 'shared@maple.test', 'company_name' => 'S2']);
        $b = $this->appointment($w, $this->contact($w, '19990001111', 'shared@maple.test'));
        $this->assertSame('conflict', AgencyProspectBooking::query()->where('appointment_id', $b->id)->firstOrFail()->attribution);
    }

    public function test_a_name_alone_never_matches(): void
    {
        $w = $this->world();
        $this->appointment($w, $this->contact($w, '19990002222')); // same business, different phone, no email

        $this->assertSame(0, AgencyProspectBooking::query()->count());
        $this->assertSame('active', $w['prospect']->fresh()->status->value);
    }

    public function test_matching_cannot_cross_businesses_or_workspaces(): void
    {
        $a = $this->world(self::PHONE, 'Alpha Co');
        $b = $this->world(self::PHONE, 'Beta Co'); // same phone, another Agency
        $this->appointment($a, $this->contact($a));

        $this->assertSame(1, $this->booked($a));
        $this->assertSame(0, $this->booked($b));
        $this->assertSame('active', $b['prospect']->fresh()->status->value);
        $this->assertNull($this->fresh($b['member'])->booked_at);
        $this->assertSame(0, AgencyProspectBooking::query()->where('workspace_id', $b['workspace']->id)->count());

        // A Contact of one Business cannot be used on another Business's appointment.
        $foreign = $this->contact($b);
        $crossed = DB::table('appointments')->insertGetId([
            'uid' => (string) Str::uuid(), 'business_location_id' => $a['location']->id, 'booking_type_id' => $a['type'], 'staff_user_id' => $a['customer']->user_id,
            'contact_id' => $foreign, 'status' => 'scheduled', 'start_at' => '2026-12-15 15:00:00', 'end_at' => '2026-12-15 15:30:00',
            'reschedule_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertNull(app(OutreachBookingDetector::class)->record(Appointment::query()->findOrFail($crossed)));
    }

    // ------------------------------------------------------------------ preserved behaviour

    public function test_owner_messages_and_the_bots_confirmation_survive_suppression_while_automated_rows_are_closed(): void
    {
        $w = $this->world();
        $mk = fn (string $key, string $source, string $purpose) => AgencyProspectMessage::create([
            'workspace_id' => $w['workspace']->id, 'campaign_member_id' => $w['member']->id, 'direction' => 'outbound', 'status' => 'paused',
            'body' => 'x', 'operation_key' => $key, 'source' => $source, 'purpose' => $purpose, 'failure_reason' => 'rate_limited',
        ]);
        $manual = $mk('manual:1', AgencyProspectMessage::SOURCE_MANUAL, AgencyProspectMessage::PURPOSE_AI_REPLY);
        $confirm = $mk('outreach:booked:abc', AgencyProspectMessage::SOURCE_DETERMINISTIC, AgencyProspectMessage::PURPOSE_AI_REPLY);
        $followup = $mk('outreach:followup:1', AgencyProspectMessage::SOURCE_FOLLOWUP, AgencyProspectMessage::PURPOSE_FOLLOWUP);
        $reply = $mk('outreach:reply:9', AgencyProspectMessage::SOURCE_AI, AgencyProspectMessage::PURPOSE_AI_REPLY);

        $this->appointment($w, $this->contact($w));

        $this->assertSame('paused', $manual->fresh()->status);
        $this->assertSame('paused', $confirm->fresh()->status);
        $this->assertSame('failed', $followup->fresh()->status);
        $this->assertSame('prospect_booked', $followup->fresh()->failure_reason);
        $this->assertSame('failed', $reply->fresh()->status);

        // The owner can still write by hand: Conversations is not an automated Outreach send.
        $this->ownerRepliesByHand($w['business'], self::PHONE, 'Looking forward to our call!');
        $this->assertSame(1, \App\Models\ChatBoxMessage::query()->where('message', 'Looking forward to our call!')->count());
    }

    // ------------------------------------------------------------------ reconciliation

    public function test_reconciliation_is_a_dry_run_by_default_idempotent_and_sends_nothing(): void
    {
        $w = $this->world();
        // A decoy campaign whose DATABASE id is the number in the real campaign's NAME.
        DB::table('agency_prospect_campaigns')->insert(['id' => 23, 'uid' => (string) Str::uuid(), 'workspace_id' => $w['workspace']->id, 'name' => 'Decoy', 'status' => 'active', 'sending_mode' => 'managed', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNotSame(23, (int) $w['campaign']->id);
        $w['member']->update(['stage' => 4, 'followup_at' => now()->addHour()]);
        $a = $this->appointment($w, $this->contact($w), false); // never processed: the historical gap
        $sent = count($this->sentBodies());
        $snapshot = fn () => [DB::table('agency_prospect_campaign_members')->get()->toJson(), DB::table('agency_prospects')->get()->toJson(), DB::table('agency_prospect_bookings')->count()];

        $before = $snapshot();
        $this->assertSame(0, Artisan::call('outreach:reconcile-bookings', ['--workspace-name' => $w['workspace']->name, '--campaign-name' => '23']));
        $output = Artisan::output();
        $this->assertStringContainsString('DRY RUN', $output);
        $this->assertStringContainsString("Campaign #{$w['campaign']->id} \"23\"", $output);
        $this->assertStringContainsString('newly attributed bookings', $output);
        $this->assertStringContainsString('newly suppressed prospects', $output);
        $this->assertSame($before, $snapshot(), 'A dry run writes nothing.');

        Artisan::call('outreach:reconcile-bookings', ['--workspace' => $w['workspace']->id, '--campaign' => $w['campaign']->id, '--apply' => true]);
        $this->assertSame(1, $this->booked($w));
        $this->assertNotNull($this->fresh($w['member'])->followup_cancelled_at);
        $this->assertSame(1, AgencyProspectBooking::query()->where('appointment_id', $a->id)->count());

        $after = $snapshot();
        Artisan::call('outreach:reconcile-bookings', ['--workspace' => $w['workspace']->id, '--campaign' => $w['campaign']->id, '--apply' => true]);
        $this->assertSame($after, $snapshot(), 'A second apply changes nothing.');
        $this->assertCount($sent, $this->sentBodies(), 'Reconciliation sends nothing.');
        $this->assertSame(1, Appointment::query()->count(), 'No appointment is created.');
        $this->assertSame(0, AppointmentNotification::query()->count());
    }

    public function test_reconciliation_refuses_an_unknown_or_ambiguous_scope(): void
    {
        $w = $this->world();
        $this->assertSame(1, Artisan::call('outreach:reconcile-bookings', ['--workspace' => $w['workspace']->id, '--campaign-name' => 'does-not-exist']));
        $this->assertSame(1, Artisan::call('outreach:reconcile-bookings', ['--workspace-name' => 'Nobody Anywhere']));
        $this->assertSame(1, Artisan::call('outreach:reconcile-bookings', []));
    }

    // ------------------------------------------------------------------ review round 2

    private function asOwner(array $w): void
    {
        $user = \App\Models\User::query()->findOrFail($w['customer']->user_id);
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->withSession(['permissions' => collect(['access_backend'])]);
        $this->actingAs($user);
    }

    private function cancelAppointment(array $w, Appointment $a): void
    {
        DB::table('appointments')->where('id', $a->id)->update(['status' => 'cancelled']);
        AppointmentCancelled::dispatch((int) $a->id, (int) $w['business']->id, (int) $w['location']->id, 1, null, null);
    }

    public function test_a_conflict_is_reconsidered_once_reliable_information_arrives_and_keeps_its_original_booking_time(): void
    {
        $w = $this->world(self::PHONE, 'Snap Booth Co', '23', ['email' => 'one@maple.test']);
        $other = $this->prospect($w['workspace'], '12145559999', ['email' => 'two@maple.test', 'company_name' => 'Other']);
        $this->enroll($w['workspace'], $w['campaign'], $other);
        $contact = $this->contact($w, self::PHONE, 'two@maple.test');
        $a = $this->appointment($w, $contact);

        $row = AgencyProspectBooking::query()->where('appointment_id', $a->id)->firstOrFail();
        $this->assertSame('conflict', $row->attribution);
        $this->assertSame(0, $this->booked($w));
        $originalBookedAt = $row->booked_at->toDateTimeString();

        // Later, the contact's email is corrected so both identifiers agree.
        Carbon::setTestNow('2026-12-12 09:00:00 UTC');
        Contacts::query()->find($contact)->updateFields(['EMAIL' => 'one@maple.test']);
        $this->scheduled($w, $a);

        $row = $row->fresh();
        $this->assertSame((int) $w['prospect']->id, (int) $row->prospect_id);
        $this->assertTrue((bool) $row->credited);
        $this->assertSame($originalBookedAt, $row->booked_at->toDateTimeString(), 'The original booking time is preserved.');
        $this->assertSame(1, $this->booked($w));
        $this->assertSame($originalBookedAt, $this->fresh($w['member'])->booked_at->toDateTimeString());
        $this->assertSame('booked', $w['prospect']->fresh()->status->value);
        $this->assertNull($other->fresh()->booked_at ?? null);

        // Idempotent; and a valid attribution is never silently rewritten by a later, different resolution.
        $snapshot = DB::table('agency_prospect_bookings')->get()->toJson();
        $this->scheduled($w, $a);
        $this->scheduled($w, $a);
        $this->assertSame($snapshot, DB::table('agency_prospect_bookings')->get()->toJson());
        $this->assertSame(1, $this->booked($w));
    }

    public function test_an_unattributed_booking_is_credited_when_matching_evidence_appears_and_never_by_name(): void
    {
        $w = $this->world();
        DB::table('agency_prospect_messages')->where('campaign_member_id', $w['member']->id)->update(['sent_at' => now()->subDays(45)]);
        $a = $this->appointment($w, $this->contact($w));
        $this->assertSame('unattributed', AgencyProspectBooking::query()->firstOrFail()->attribution);

        // A message that was sent inside the window but logged late: a real, deterministic relationship.
        $this->outbound($w['member'], now()->subDay());
        $this->scheduled($w, $a);

        $row = AgencyProspectBooking::query()->firstOrFail();
        $this->assertSame('window', $row->attribution);
        $this->assertSame(1, $this->booked($w));
        $this->assertSame(1, AgencyProspectBooking::query()->count());
    }

    public function test_re_engagement_after_a_cancellation_is_owner_controlled_confirmed_recorded_and_sends_nothing(): void
    {
        $w = $this->world();
        $a = $this->appointment($w, $this->contact($w));
        $w['member']->update(['followup_at' => now()->subMinute(), 'followup_cancelled_at' => null, 'booking_link_sent_at' => now()->subDay()]);
        $reEngage = app(\App\Library\AgencyOutreach\OutreachReEngagement::class);

        // While the call is scheduled, nothing can re-engage.
        $this->assertNotNull($reEngage->blockedReason($w['prospect']->fresh()));

        $this->cancelAppointment($w, $a);
        $this->assertSame('booked', $w['prospect']->fresh()->status->value, 'Cancellation never auto-resumes outreach.');
        $this->assertNull($reEngage->blockedReason($w['prospect']->fresh()));
        $sent = count($this->sentBodies());

        $this->asOwner($w);
        $route = route('customer.workspaces.prospecting.prospects.re-engage', [$w['workspace']->uid, $w['prospect']->getRouteKey()]);

        $this->post($route)->assertSessionMissing('flash_success'); // no confirmation: refused
        $this->assertSame('booked', $w['prospect']->fresh()->status->value);

        $this->post($route, ['confirm' => '1']);
        $this->assertNull(session('flash_error'));
        $this->assertNotNull(session('flash_success'));
        $this->assertSame('active', $w['prospect']->fresh()->status->value);
        $this->assertSame(1, $this->booked($w), 'The historical conversion is kept.');
        $this->assertNotNull($this->fresh($w['member'])->booked_at);
        $history = AgencyProspectBooking::query()->firstOrFail()->evidence['re_engagements'] ?? [];
        $this->assertCount(1, $history);
        $this->assertSame((int) $w['customer']->user_id, (int) $history[0]['by_user_id']);

        // The stale follow-up timer is not revived and nothing was sent.
        app()->call([new OutreachFollowUpJob($w['member']->id), 'handle']);
        $this->assertCount($sent, $this->sentBodies());

        // A late replay of the cancel event never undoes the owner's decision.
        $this->cancelAppointment($w, $a);
        $this->assertSame('active', $w['prospect']->fresh()->status->value);
        $this->assertSame(1, $this->booked($w));
    }

    public function test_re_engagement_is_refused_for_every_unsafe_state(): void
    {
        $reEngage = app(\App\Library\AgencyOutreach\OutreachReEngagement::class);

        // Another upcoming appointment (a second booking is live).
        $w = $this->world();
        $a = $this->appointment($w, $this->contact($w));
        $this->cancelAppointment($w, $a);
        $this->assertNull($reEngage->blockedReason($w['prospect']->fresh()));
        $this->appointment($w, $this->contact($w), false, ['start_at' => '2026-12-15 15:00:00', 'end_at' => '2026-12-15 15:30:00']);
        $this->assertSame('upcoming_appointment', $reEngage->blockedReason($w['prospect']->fresh()));
        $this->assertSame('upcoming_appointment', $reEngage->reEngage($w['prospect']->fresh(), null));
        $this->assertSame('booked', $w['prospect']->fresh()->status->value);

        // Opted out / permanently stopped.
        $x = $this->world('12145552000', 'Stop Co');
        $b = $this->appointment($x, $this->contact($x, '12145552000'));
        $this->cancelAppointment($x, $b);
        $x['prospect']->update(['stop_reason' => 'opt_out', 'stopped_at' => now()]);
        $this->assertSame('stopped', $reEngage->blockedReason($x['prospect']->fresh()));

        // Never booked / still scheduled / held.
        $y = $this->world('12145552100', 'Held Co');
        $this->assertSame('not_booked', $reEngage->blockedReason($y['prospect']->fresh()));
        $c = $this->appointment($y, $this->contact($y, '12145552100'));
        DB::table('appointments')->where('id', $c->id)->update(['status' => 'completed']);
        AppointmentScheduled::dispatch((int) $c->id, (int) $y['business']->id, (int) $y['location']->id, (int) $y['type'], 1, (int) $c->contact_id, null, '2026-12-14T15:00:00Z', '2026-12-14T15:30:00Z', null);
        $this->assertNotNull($reEngage->blockedReason($y['prospect']->fresh()));

        // A pending automated message.
        $z = $this->world('12145552200', 'Pending Co');
        $d = $this->appointment($z, $this->contact($z, '12145552200'));
        $this->cancelAppointment($z, $d);
        AgencyProspectMessage::create(['workspace_id' => $z['workspace']->id, 'campaign_member_id' => $z['member']->id, 'direction' => 'outbound', 'status' => 'pending', 'body' => 'x', 'purpose' => 'followup', 'source' => 'followup']);
        $this->assertSame('messages_pending', $reEngage->blockedReason($z['prospect']->fresh()));
    }

    public function test_the_prospect_page_shows_the_booked_time_in_the_business_timezone_and_every_surface_agrees(): void
    {
        $w = $this->world();
        $w['business']->forceFill(['timezone' => 'America/New_York'])->save();
        $this->appointment($w, $this->contact($w)); // 2026-12-14 15:00 UTC = 10:00 AM EST
        $this->asOwner($w);

        $html = $this->get(route('customer.workspaces.prospecting.prospects.show', [$w['workspace']->uid, $w['prospect']->getRouteKey()]))->assertOk()->getContent();
        $this->assertStringContainsString('10:00 AM', $html);
        $this->assertStringContainsString('EST', $html);
        $this->assertStringContainsString('America/New_York', $html);
        $this->assertStringNotContainsString('15:00 UTC', $html);

        // One booking, one number, everywhere.
        $this->assertSame(1, $this->booked($w));
    }

    public function test_the_dispatch_time_calendar_check_is_one_indexed_query_and_never_cached(): void
    {
        $w = $this->world();
        $detector = app(OutreachBookingDetector::class);
        $contact = $this->contact($w);
        $a = $this->appointment($w, $contact, false);

        DB::enableQueryLog();
        $found = $detector->liveAppointmentFor($w['prospect'], $w['business']);
        $queries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'appointments'))->count();
        DB::disableQueryLog();

        $this->assertSame((int) $a->id, (int) $found?->id);
        $this->assertSame(1, $queries, 'One query reads the calendar.');

        // No stale cache: the very next call sees a cancellation.
        DB::table('appointments')->where('id', $a->id)->update(['status' => 'cancelled']);
        $this->assertNull($detector->liveAppointmentFor($w['prospect'], $w['business']));

        $indexes = collect(DB::select('SHOW INDEX FROM contacts'))->pluck('Key_name');
        $this->assertTrue($indexes->contains('contacts_business_id_phone_index'));
    }

    public function test_reconciliation_reports_exact_separate_counts_matching_the_dry_run_and_corrects_legacy_credits_only_when_asked(): void
    {
        $w = $this->world();
        // Legacy over-credit: the old manual "Mark booked" put the prospect at stage Booked in EVERY campaign.
        $old = $this->managedCampaign($w['workspace'], ['name' => 'Old']);
        $oldMember = $this->enroll($w['workspace'], $old, $w['prospect']);
        $this->outbound($oldMember, now()->subDays(80));
        $oldMember->update(['stage' => 6]);
        $w['member']->update(['stage' => 6]);
        $this->appointment($w, $this->contact($w), false);

        $args = ['--workspace' => $w['workspace']->id];
        $dry = (function () use ($args) { Artisan::call('outreach:reconcile-bookings', $args); return Artisan::output(); })();
        $this->assertStringContainsString('DRY RUN', $dry);
        $this->assertMatchesRegularExpression('/newly attributed bookings\s*\|\s*0\b/', $dry, 'Credit already existed (over-credited); nothing new is invented.');
        $this->assertMatchesRegularExpression('/newly suppressed prospects\s*\|\s*1\b/', $dry);
        $this->assertMatchesRegularExpression('/prospects credited in several campaigns\s*\|\s*1\b/', $dry);
        $this->assertMatchesRegularExpression('/wrong legacy credits\s*\|\s*1\b/', $dry);
        $this->assertSame(0, $this->fresh($w['member'])->booked_at === null ? 0 : 1);

        Artisan::call('outreach:reconcile-bookings', $args + ['--apply' => true]);
        $applied = Artisan::output();
        $this->assertMatchesRegularExpression('/newly attributed bookings\s*\|\s*0\b/', $applied);
        $this->assertMatchesRegularExpression('/newly suppressed prospects\s*\|\s*1\b/', $applied);
        $this->assertMatchesRegularExpression('/wrong legacy credits corrected\s*\|\s*0\b/', $applied, 'Apply alone never touches legacy credits.');
        $this->assertSame(6, $this->fresh($oldMember)->stage->value);

        // Second run: nothing left to write.
        Artisan::call('outreach:reconcile-bookings', $args + ['--apply' => true]);
        $again = Artisan::output();
        $this->assertMatchesRegularExpression('/newly attributed bookings\s*\|\s*0\b/', $again);
        $this->assertMatchesRegularExpression('/newly suppressed prospects\s*\|\s*0\b/', $again);
        $this->assertMatchesRegularExpression('/appointments with writes\s*\|\s*0\b/', $again);

        // The separate flag corrects only the demonstrably wrong credit.
        Artisan::call('outreach:reconcile-bookings', $args + ['--apply' => true, '--correct-legacy-credits' => true]);
        $this->assertMatchesRegularExpression('/wrong legacy credits corrected\s*\|\s*1\b/', Artisan::output());
        $this->assertNotSame(6, $this->fresh($oldMember)->stage->value);
        $this->assertNull($this->fresh($oldMember)->booked_at);
        $this->assertSame(1, $this->booked($w));
        $this->assertSame(0, $this->booked($w, $old));
        $this->assertSame('booked', $w['prospect']->fresh()->status->value);
    }

    public function test_a_confirmed_upcoming_appointment_blocks_automated_sales_by_reliable_email_even_when_attribution_is_unresolved_and_no_event_ran(): void
    {
        $w = $this->world('12145551000', 'Snap Booth Co', '23', ['email' => 'one@maple.test']);
        // Out of window: attribution would be unresolved. Different phone; only the unique email links the contact.
        DB::table('agency_prospect_messages')->where('campaign_member_id', $w['member']->id)->update(['sent_at' => now()->subDays(45)]);
        $this->appointment($w, $this->contact($w, '19995550123', 'one@maple.test'), false); // the event never ran
        $w['member']->update(['followup_at' => now()->subMinute(), 'followup_cancelled_at' => null, 'booking_link_sent_at' => now()->subDay(), 'last_outbound_at' => now()->subDay()]);
        $sent = count($this->sentBodies());

        app()->call([new OutreachFollowUpJob($w['member']->id), 'handle']);
        $this->inbound($w['business'], 'tell me more about your offer', self::PHONE);

        $this->assertCount($sent, $this->sentBodies(), 'No automated sales message goes out.');
        $row = AgencyProspectBooking::query()->firstOrFail();
        $this->assertSame('unattributed', $row->attribution);
        $this->assertSame(0, $this->booked($w), 'No credit is invented.');
        $this->assertSame('booked', $w['prospect']->fresh()->status->value);

        // A shared email is not an identity: the net does not guess.
        $x = $this->world('12145552000', 'Shared Co', '23', ['email' => 'dup@maple.test']);
        $this->prospect($x['workspace'], '12145552999', ['email' => 'dup@maple.test', 'company_name' => 'Twin']);
        $this->appointment($x, $this->contact($x, '19995550999', 'dup@maple.test'), false);
        $this->assertNull(app(OutreachBookingDetector::class)->liveAppointmentFor($x['prospect'], $x['business']));
    }

    public function test_an_explicit_bot_booking_after_re_engagement_does_not_credit_a_second_campaign(): void
    {
        $w = $this->world();
        $a = $this->appointment($w, $this->contact($w));
        $this->cancelAppointment($w, $a);
        $second = $this->managedCampaign($w['workspace'], ['name' => 'Second']);
        $secondMember = $this->enroll($w['workspace'], $second, $w['prospect']);
        $b = $this->appointment($w, $this->contact($w), false, ['start_at' => '2026-12-16 15:00:00', 'end_at' => '2026-12-16 15:30:00']);
        $secondMember->update(['booking_appointment_id' => $b->id]);
        app(OutreachBookingDetector::class)->record($b);

        $this->assertSame(1, $this->booked($w));
        $this->assertSame(0, $this->booked($w, $second));
        $this->assertSame('retained', AgencyProspectBooking::query()->where('appointment_id', $b->id)->firstOrFail()->attribution);
    }

    public function test_the_dry_run_matches_apply_when_one_prospect_has_several_unprocessed_appointments(): void
    {
        $w = $this->world();
        $this->appointment($w, $this->contact($w), false);
        $this->appointment($w, $this->contact($w), false, ['start_at' => '2026-12-16 15:00:00', 'end_at' => '2026-12-16 15:30:00']);
        $args = ['--workspace' => $w['workspace']->id];

        Artisan::call('outreach:reconcile-bookings', $args);
        $dry = Artisan::output();
        Artisan::call('outreach:reconcile-bookings', $args + ['--apply' => true]);
        $applied = Artisan::output();

        foreach (['newly attributed bookings', 'newly suppressed prospects', 'appointments with writes'] as $measure) {
            preg_match('/' . $measure . '\s*\|\s*(\d+)/', $dry, $d);
            preg_match('/' . $measure . '\s*\|\s*(\d+)/', $applied, $a);
            $this->assertSame($a[1], $d[1], $measure);
        }
        $this->assertMatchesRegularExpression('/newly attributed bookings\s*\|\s*1\b/', $applied);
        $this->assertSame(1, $this->booked($w));
    }

    public function test_a_phone_match_that_also_conflicts_by_email_never_suppresses_either_prospect_at_dispatch(): void
    {
        $w = $this->world(self::PHONE, 'Snap Booth Co', '23', ['email' => 'one@maple.test'], false);
        $other = $this->prospect($w['workspace'], '12145559999', ['email' => 'two@maple.test', 'company_name' => 'Other']);
        $this->enroll($w['workspace'], $w['campaign'], $other);
        $detector = app(OutreachBookingDetector::class);

        // Phone says prospect one; email says prospect two: detection leaves it unresolved, so dispatch must too.
        $a = $this->appointment($w, $this->contact($w, self::PHONE, 'two@maple.test'), false);
        $this->assertNull($detector->liveAppointmentFor($w['prospect'], $w['business']));
        $this->assertNull($detector->liveAppointmentFor($other, $w['business']));

        $w['member']->update(['stage' => 4, 'followup_at' => now()->subMinute(), 'booking_link_sent_at' => now()->subDay()]);
        $sent = count($this->sentBodies());
        app()->call([new OutreachFollowUpJob($w['member']->id), 'handle']);
        $this->assertCount($sent + 1, $this->sentBodies(), 'A conflicting identity is not a confirmed booking for this prospect.');
        $this->assertSame('active', $w['prospect']->fresh()->status->value);
        $this->assertSame('active', $other->fresh()->status->value);

        $this->scheduled($w, $a);
        $this->assertSame('conflict', AgencyProspectBooking::query()->where('appointment_id', $a->id)->firstOrFail()->attribution);
        $this->assertSame(0, $this->booked($w));

        // Many conflicting appointments never hide a genuine one behind them.
        for ($i = 0; $i < 6; $i++) {
            $this->appointment($w, $this->contact($w, self::PHONE, 'two@maple.test'), false);
        }
        $clean = $this->appointment($w, $this->contact($w, self::PHONE), false);
        $this->assertSame((int) $clean->id, (int) $detector->liveAppointmentFor($w['prospect'], $w['business'])?->id);

        // Control: the same phone with no conflicting signal IS a live booking.
        $x = $this->world('12145552000', 'Clean Co', '23', ['email' => 'clean@maple.test'], false);
        $this->appointment($x, $this->contact($x, '12145552000', 'clean@maple.test'), false);
        $this->assertNotNull($detector->liveAppointmentFor($x['prospect'], $x['business']));
    }

    public function test_a_recorded_booking_still_follows_its_appointment_after_the_contact_details_are_edited(): void
    {
        $w = $this->world();
        // Outside the window: the booking is recorded for this prospect (by phone) without credit or any member link.
        DB::table('agency_prospect_messages')->where('campaign_member_id', $w['member']->id)->update(['sent_at' => now()->subDays(45)]);
        $contact = $this->contact($w);
        $a = $this->appointment($w, $contact);
        $row = AgencyProspectBooking::query()->where('appointment_id', $a->id)->firstOrFail();
        $this->assertSame('unattributed', $row->attribution);
        $originalBookedAt = $row->booked_at->toDateTimeString();
        $detector = app(OutreachBookingDetector::class);

        // The contact's phone is edited to something unrelated: identity no longer resolves.
        DB::table('contacts')->where('id', $contact)->update(['phone' => '19995550000']);
        $this->assertNull($detector->resolve($a->fresh()));

        // Reschedule, then no-show, then completion all still update the stored booking.
        DB::table('appointments')->where('id', $a->id)->update(['start_at' => '2026-12-15 16:00:00', 'end_at' => '2026-12-15 16:30:00']);
        $detector->record($a->fresh());
        $this->assertSame('2026-12-15 16:00:00', $row->fresh()->start_at->utc()->toDateTimeString());

        DB::table('appointments')->where('id', $a->id)->update(['status' => 'no_show']);
        $detector->record($a->fresh());
        $this->assertSame('no_show', $row->fresh()->status);

        DB::table('appointments')->where('id', $a->id)->update(['status' => 'completed']);
        $detector->record($a->fresh());
        $this->assertSame('completed', $row->fresh()->status);

        // And a cancellation event, through the real listener, still reaches the stored booking.
        DB::table('appointments')->where('id', $a->id)->update(['status' => 'cancelled']);
        AppointmentCancelled::dispatch((int) $a->id, (int) $w['business']->id, (int) $w['location']->id, 1, null, null);
        $row = $row->fresh();
        $this->assertSame('cancelled', $row->status);
        $this->assertSame($originalBookedAt, $row->booked_at->toDateTimeString());
        $this->assertSame((int) $w['prospect']->id, (int) $row->prospect_id);
        $this->assertSame(0, $this->booked($w), 'No credit is invented by a lifecycle refresh.');
        $this->assertSame('booked', $w['prospect']->fresh()->status->value);
    }

    public function test_editing_a_contact_to_another_prospects_phone_never_transfers_the_booking_or_suppresses_that_prospect(): void
    {
        $w = $this->world();
        $other = $this->prospect($w['workspace'], '12145559999', ['company_name' => 'Other']);
        $otherMember = $this->enroll($w['workspace'], $w['campaign'], $other);
        $contact = $this->contact($w);
        $a = $this->appointment($w, $contact);

        DB::table('contacts')->where('id', $contact)->update(['phone' => '12145559999']);
        DB::table('appointments')->where('id', $a->id)->update(['status' => 'cancelled']);
        AppointmentCancelled::dispatch((int) $a->id, (int) $w['business']->id, (int) $w['location']->id, 1, null, null);

        $row = AgencyProspectBooking::query()->where('appointment_id', $a->id)->firstOrFail();
        $this->assertSame('cancelled', $row->status);
        $this->assertSame((int) $w['prospect']->id, (int) $row->prospect_id, 'Ownership stays with the original prospect.');
        $this->assertSame('active', $other->fresh()->status->value);
        $this->assertNull($this->fresh($otherMember)->booked_at);
        $this->assertSame(1, $this->booked($w));
    }

    public function test_a_scheduled_booking_whose_contact_is_edited_to_another_prospects_phone_stays_with_its_owner_at_dispatch(): void
    {
        $w = $this->world();
        $other = $this->prospect($w['workspace'], '12145559999', ['company_name' => 'Other']);
        $this->enroll($w['workspace'], $w['campaign'], $other);
        $contact = $this->contact($w);
        $this->appointment($w, $contact);

        DB::table('contacts')->where('id', $contact)->update(['phone' => '12145559999']);
        $detector = app(OutreachBookingDetector::class);

        $this->assertNull($detector->liveAppointmentFor($other, $w['business']), 'The other prospect is never blocked by this call.');
        $this->assertSame('active', $other->fresh()->status->value);
        $this->assertSame(0, AgencyProspectBooking::query()->where('prospect_id', $other->id)->count());
    }

    public function test_reconciliation_repairs_a_stale_booking_whose_contact_was_edited_and_reports_exact_counts(): void
    {
        $w = $this->world();
        DB::table('agency_prospect_messages')->where('campaign_member_id', $w['member']->id)->update(['sent_at' => now()->subDays(45)]);
        $contact = $this->contact($w);
        $a = $this->appointment($w, $contact);
        DB::table('contacts')->where('id', $contact)->update(['phone' => '19995550000']);
        DB::table('appointments')->where('id', $a->id)->update(['status' => 'cancelled']); // the cancel event was missed
        $args = ['--workspace' => $w['workspace']->id, '--campaign' => $w['campaign']->id];

        Artisan::call('outreach:reconcile-bookings', $args);
        $this->assertSame('scheduled', AgencyProspectBooking::query()->where('appointment_id', $a->id)->firstOrFail()->status, 'A dry run writes nothing.');
        $this->assertMatchesRegularExpression('/appointments with writes\s*\|\s*1\b/', Artisan::output());

        Artisan::call('outreach:reconcile-bookings', $args + ['--apply' => true]);
        $this->assertSame('cancelled', AgencyProspectBooking::query()->where('appointment_id', $a->id)->firstOrFail()->status);

        Artisan::call('outreach:reconcile-bookings', $args + ['--apply' => true]);
        $this->assertMatchesRegularExpression('/appointments with writes\s*\|\s*0\b/', Artisan::output());
    }

    // ------------------------------------------------------------------ notifications still reach a booked prospect

    public function test_a_booked_prospect_still_receives_confirmation_reminders_change_notices_and_owner_messages_while_sales_stay_suppressed(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $w = $this->world();
        $type = \App\Models\BookingType::query()->findOrFail($w['type']);
        $type->forceFill(['notify_email' => true, 'reminder_steps' => [['id' => 'r60', 'offset_minutes' => 60, 'email' => true, 'sms' => false, 'enabled' => true]]])->save();
        config(['demo_booking.booking_type_uuid' => $type->public_booking_uuid]);
        $scheduler = app(\App\Library\Calendar\Notifications\AppointmentNotificationScheduler::class);
        $emails = fn () => \Illuminate\Support\Facades\Notification::sent(new \Illuminate\Notifications\AnonymousNotifiable(), \App\Notifications\Calendar\AppointmentCustomerNotification::class)
            ->map(fn ($n) => $n->toMail(new \stdClass())->subject)->values()->all();

        $a = $this->appointment($w, $this->contact($w));
        $scheduler->recordPublicBooking($a, $type, 'ada@example.test', self::PHONE, false);
        $this->assertSame('booked', $w['prospect']->fresh()->status->value, 'Outreach is suppressed by the booking.');
        $this->assertCount(1, $emails());
        $this->assertStringStartsWith('Booking confirmed:', $emails()[0]);

        // The reminder is sent 60 minutes before the call.
        Carbon::setTestNow('2026-12-14 14:00:00 UTC');
        $this->assertSame(1, app(\App\Library\Calendar\Notifications\AppointmentNotificationDispatcher::class)->dispatchDue());
        $this->assertStringStartsWith('Reminder:', $emails()[1]);

        // A reschedule and a cancellation each notify the guest once.
        DB::table('appointments')->where('id', $a->id)->update(['start_at' => '2026-12-15 16:00:00', 'end_at' => '2026-12-15 16:30:00', 'reschedule_count' => 1]);
        $scheduler->onRescheduled((int) $a->id);
        $this->assertSame(1, AppointmentNotification::query()->where('kind', AppointmentNotification::KIND_RESCHEDULED)->count());
        DB::table('appointments')->where('id', $a->id)->update(['status' => 'cancelled']);
        $scheduler->onCancelled((int) $a->id);
        $scheduler->onCancelled((int) $a->id);
        $this->assertSame(1, AppointmentNotification::query()->where('kind', AppointmentNotification::KIND_CANCELLATION)->count());
        $this->assertCount(4, $emails());
        $this->assertStringStartsWith('Booking cancelled:', $emails()[3]);

        // A manual owner message still goes out; automated sales messages (follow-up, inbound-driven pitch) do not.
        $before = count($this->sentBodies());
        $w['member']->update(['followup_at' => now()->subMinute(), 'followup_cancelled_at' => null, 'booking_link_sent_at' => now()->subDay(), 'last_outbound_at' => now()->subDay()]);
        app()->call([new OutreachFollowUpJob($w['member']->id), 'handle']);
        $this->inbound($w['business'], 'any chance you can pitch me again', self::PHONE);
        $this->assertCount($before, $this->sentBodies(), 'Automated sales messages stay suppressed.');
        $this->ownerRepliesByHand($w['business'], self::PHONE, 'Happy to help, see you then.');
        $this->assertSame(1, \App\Models\ChatBoxMessage::query()->where('message', 'Happy to help, see you then.')->count(), 'The owner can still message the prospect.');
    }


    private function outbound(AgencyProspectCampaignMember $member, \DateTimeInterface $at): AgencyProspectMessage
    {
        return AgencyProspectMessage::create([
            'workspace_id' => $member->workspace_id, 'campaign_member_id' => $member->id, 'direction' => 'outbound', 'status' => 'sent',
            'body' => 'hi', 'sent_at' => $at, 'purpose' => 'initial', 'source' => 'opener',
        ]);
    }
}
