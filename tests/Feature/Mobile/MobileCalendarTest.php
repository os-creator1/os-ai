<?php

namespace Tests\Feature\Mobile;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\V1Acceptance\CalendarBooking\CalendarJourneyTestCase;

/**
 * The phone's calendar endpoints on top of the REAL calendar engine and acceptance harness (real entitlement, tenancy and
 * LocationAccessGuard; time frozen on Thu 2027-02-25 so Mon 2027-03-01 is bookable). No provider is contacted.
 */
class MobileCalendarTest extends CalendarJourneyTestCase
{
    private string $token;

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
    }

    private function url(string $tail): string
    {
        return "/api/mobile/v1/workspaces/{$this->workspace->uid}/businesses/{$this->business->uid}/{$tail}";
    }

    private function api(string $method, string $tail, array $body = [], ?string $token = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . ($token ?? $this->token)])->json($method, $this->url($tail), $body);
    }

    public function test_a_booking_persists_and_appears_in_the_agenda_in_the_business_time_zone(): void
    {
        $worker = $this->bookableStaff($this->locationA);
        $type = $this->typeWithStaff($this->locationA, $worker);
        $contact = $this->contactUidAt($this->locationA);
        $loc = $this->locationA->uid;

        $this->api('GET', "calendar/locations/{$loc}/booking-types")->assertOk()->assertJsonFragment(['uid' => $type->uid]);
        $slots = $this->api('GET', "calendar/locations/{$loc}/slots?booking_type_uid={$type->uid}&date=2027-03-01")->assertOk();
        $this->assertContains('10:00', array_column($slots->json('data.slots'), 'time'));

        $made = $this->api('POST', "calendar/locations/{$loc}/appointments", [
            'booking_type_uid' => $type->uid, 'contact_uid' => $contact, 'date' => '2027-03-01', 'time' => '10:00',
        ])->assertCreated();
        $uid = $made->json('data.uid');
        $this->assertSame(1, $this->appointmentCount());

        // "After reload": a fresh read finds it, with start/end instants that are the business-zone wall time 10:00.
        $list = $this->api('GET', 'calendar/appointments?from=2027-03-01&to=2027-03-01')->assertOk();
        $this->assertSame([$uid], array_column($list->json('data'), 'uid'));
        $tz = $list->json('meta.timezone');
        $this->assertSame('10:00', \Illuminate\Support\Carbon::parse($list->json('data.0.start_at'))->setTimezone($tz)->format('H:i'));

        $this->api('GET', "calendar/locations/{$loc}/appointments/{$uid}")->assertOk()->assertJsonPath('data.status', 'scheduled');
        // The day before has nothing.
        $this->assertSame([], $this->api('GET', 'calendar/appointments?from=2027-02-26&to=2027-02-28')->json('data'));
    }

    public function test_the_appointment_carries_a_zoom_join_link_only_when_the_web_would_offer_one(): void
    {
        $worker = $this->bookableStaff($this->locationA);
        $type = $this->typeWithStaff($this->locationA, $worker);
        $loc = $this->locationA->uid;
        $uid = $this->api('POST', "calendar/locations/{$loc}/appointments", [
            'booking_type_uid' => $type->uid, 'contact_uid' => $this->contactUidAt($this->locationA), 'date' => '2027-03-01', 'time' => '10:00',
        ])->assertCreated()->json('data.uid');
        $appt = \App\Models\Appointment::query()->where('uid', $uid)->firstOrFail();
        $show = fn () => $this->api('GET', "calendar/locations/{$loc}/appointments/{$uid}")->assertOk();

        // Not a Zoom meeting: label only, never a link.
        $appt->forceFill(['meeting_location_type' => 'in_person'])->save();
        $show()->assertJsonPath('data.meeting.type', 'in_person')->assertJsonMissingPath('data.meeting.join_url');

        // Zoom still being created: no link.
        $appt->forceFill(['meeting_location_type' => 'zoom', 'zoom_status' => 'pending', 'zoom_join_url' => null])->save();
        $show()->assertJsonPath('data.meeting.zoom_state', 'pending')->assertJsonPath('data.meeting.join_url', null);

        // Ready with a participant link in sync with the appointment time: the link is handed out.
        $join = 'https://us02web.zoom.us/j/84012345678?pwd=abc';
        $appt->forceFill(['zoom_status' => 'ready', 'zoom_join_url' => $join, 'zoom_synced_start_at' => $appt->start_at])->save();
        $show()->assertJsonPath('data.meeting.zoom_state', 'ready')->assertJsonPath('data.meeting.join_url', $join);

        // A host start link must never leave the server.
        $appt->forceFill(['zoom_join_url' => 'https://us02web.zoom.us/s/84012345678?zak=SECRET'])->save();
        $res = $show();
        $res->assertJsonPath('data.meeting.join_url', null);
        $this->assertStringNotContainsString('SECRET', $res->getContent());

        // A link for a different time than the appointment's is stale: not offered.
        $appt->forceFill(['zoom_join_url' => $join, 'zoom_synced_start_at' => $appt->start_at->copy()->addHour()])->save();
        $show()->assertJsonPath('data.meeting.join_url', null);

        // Cancelled: no link even though the meeting row looks ready.
        $appt->forceFill(['zoom_synced_start_at' => $appt->start_at])->save();
        $this->api('POST', "calendar/locations/{$loc}/appointments/{$uid}/cancel", [])->assertOk();
        $show()->assertJsonPath('data.meeting.join_url', null);
    }

    public function test_the_outcome_of_a_started_meeting_can_be_set_once_and_never_before_it_starts(): void
    {
        $worker = $this->bookableStaff($this->locationA);
        $type = $this->typeWithStaff($this->locationA, $worker);
        $loc = $this->locationA->uid;
        $contact = $this->contactUidAt($this->locationA);
        $book = fn (string $time) => $this->api('POST', "calendar/locations/{$loc}/appointments", [
            'booking_type_uid' => $type->uid, 'contact_uid' => $contact, 'date' => '2027-03-01', 'time' => $time,
        ])->assertCreated()->json('data.uid');
        $first = $book('10:00');
        $second = $book('14:00');

        // Not started yet (time is frozen on 2027-02-25): refused, nothing changes.
        $this->api('POST', "calendar/locations/{$loc}/appointments/{$first}/no-show")->assertStatus(422);
        $this->api('POST', "calendar/locations/{$loc}/appointments/{$first}/complete")->assertStatus(422);
        $this->api('GET', "calendar/locations/{$loc}/appointments/{$first}")->assertJsonPath('data.status', 'scheduled');

        // The meetings are now in the past.
        \Illuminate\Support\Carbon::setTestNow('2027-03-02 12:00:00 UTC');
        $this->api('POST', "calendar/locations/{$loc}/appointments/{$first}/no-show")->assertOk()->assertJsonPath('data.status', 'no_show');
        $this->api('POST', "calendar/locations/{$loc}/appointments/{$second}/complete")->assertOk()->assertJsonPath('data.status', 'completed');

        // An outcome is final: it cannot be changed or cancelled afterwards.
        $this->api('POST', "calendar/locations/{$loc}/appointments/{$first}/complete")->assertStatus(422)->assertJsonPath('error.code', 'booking_refused');
        $this->api('GET', "calendar/locations/{$loc}/appointments/{$first}")->assertJsonPath('data.status', 'no_show');

        // A bad token is 401.
        $this->api('POST', "calendar/locations/{$loc}/appointments/{$second}/no-show", [], 'bad-token')->assertUnauthorized();
    }

    public function test_an_appointment_can_carry_its_own_title_notes_address_and_length_without_naming_a_service(): void
    {
        $worker = $this->bookableStaff($this->locationA);
        $this->typeWithStaff($this->locationA, $worker);
        $loc = $this->locationA->uid;

        $made = $this->api('POST', "calendar/locations/{$loc}/appointments", [
            'contact_uid' => $this->contactUidAt($this->locationA), 'date' => '2027-03-01', 'time' => '10:00',
            'title' => '  Booth setup call ', 'notes' => 'Sage backdrop', 'address' => 'Round Rock Hall', 'duration_minutes' => 30,
        ])->assertCreated()
            ->assertJsonPath('data.title', 'Booth setup call')->assertJsonPath('data.notes', 'Sage backdrop')
            ->assertJsonPath('data.address', 'Round Rock Hall')->assertJsonPath('data.duration_minutes', 30);
        $uid = $made->json('data.uid');

        // It keeps its own length when it moves.
        $this->api('POST', "calendar/locations/{$loc}/appointments/{$uid}/reschedule", ['date' => '2027-03-01', 'time' => '14:00'])
            ->assertOk()->assertJsonPath('data.duration_minutes', 30)->assertJsonPath('data.title', 'Booth setup call');

        // Length is bounded, and a plain booking (no extras) still falls back to the service name and length.
        $this->api('POST', "calendar/locations/{$loc}/appointments", [
            'contact_uid' => $this->contactUidAt($this->locationA), 'date' => '2027-03-01', 'time' => '11:30', 'duration_minutes' => 1,
        ])->assertStatus(422);
        $this->api('POST', "calendar/locations/{$loc}/appointments", [
            'contact_uid' => $this->contactUidAt($this->locationA), 'date' => '2027-03-01', 'time' => '11:30',
        ])->assertCreated()->assertJsonPath('data.title', 'Consultation')->assertJsonPath('data.duration_minutes', 60)->assertJsonPath('data.notes', null);
    }

    public function test_a_taken_slot_is_a_409_that_carries_fresh_availability_and_books_nothing_twice(): void
    {
        $worker = $this->bookableStaff($this->locationA);
        $type = $this->typeWithStaff($this->locationA, $worker);
        $contact = $this->contactUidAt($this->locationA);
        $loc = $this->locationA->uid;
        $body = ['booking_type_uid' => $type->uid, 'contact_uid' => $contact, 'date' => '2027-03-01', 'time' => '10:00'];

        $this->api('POST', "calendar/locations/{$loc}/appointments", $body)->assertCreated();
        $again = $this->api('POST', "calendar/locations/{$loc}/appointments", $body)->assertStatus(409);

        $again->assertJsonPath('error.code', 'slot_unavailable');
        $offered = array_column($again->json('error.slots.slots') ?? [], 'time');
        $this->assertNotEmpty($offered);
        $this->assertNotContains('10:00', $offered, 'the taken time is not offered back');
        $this->assertSame(1, $this->appointmentCount());
    }

    public function test_reschedule_and_cancel_persist_and_a_past_time_is_refused(): void
    {
        $worker = $this->bookableStaff($this->locationA);
        $type = $this->typeWithStaff($this->locationA, $worker);
        $contact = $this->contactUidAt($this->locationA);
        $loc = $this->locationA->uid;

        $uid = $this->api('POST', "calendar/locations/{$loc}/appointments", [
            'booking_type_uid' => $type->uid, 'contact_uid' => $contact, 'date' => '2027-03-01', 'time' => '10:00',
        ])->assertCreated()->json('data.uid');

        $this->api('POST', "calendar/locations/{$loc}/appointments", [
            'booking_type_uid' => $type->uid, 'contact_uid' => $contact, 'date' => '2027-02-24', 'time' => '10:00',
        ])->assertStatus(422);

        $this->api('POST', "calendar/locations/{$loc}/appointments/{$uid}/reschedule", ['date' => '2027-03-01', 'time' => '13:00'])->assertOk();
        $moved = $this->api('GET', 'calendar/appointments?from=2027-03-01&to=2027-03-01')->json('data.0.start_at');
        $this->assertSame('13:00', \Illuminate\Support\Carbon::parse($moved)->setTimezone($this->api('GET', 'calendar/locations')->json('data.timezone'))->format('H:i'));

        $this->api('POST', "calendar/locations/{$loc}/appointments/{$uid}/cancel", ['reason' => 'Client asked'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->api('GET', "calendar/locations/{$loc}/appointments/{$uid}")->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_another_workspace_or_location_is_a_uniform_404_and_a_bad_token_is_401(): void
    {
        $loc = $this->locationA->uid;
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
            ->getJson("/api/mobile/v1/workspaces/" . Str::uuid() . "/businesses/{$this->business->uid}/calendar/locations")->assertNotFound();
        $this->api('GET', 'calendar/locations/' . Str::uuid() . '/booking-types')->assertNotFound();
        $this->api('GET', "calendar/locations/{$loc}/appointments/" . Str::uuid())->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer nope'])->getJson($this->url('calendar/locations'))->assertUnauthorized();
    }

    public function test_a_contact_can_be_created_just_for_a_meeting_and_then_booked(): void
    {
        $worker = $this->bookableStaff($this->locationA);
        $type = $this->typeWithStaff($this->locationA, $worker);
        $loc = $this->locationA->uid;

        $before = \Illuminate\Support\Facades\DB::table('contacts')->count();
        $made = $this->api('POST', "calendar/locations/{$loc}/contacts", ['name' => 'Ann Meeting', 'phone' => '+1 (212) 555-0182', 'email' => 'ann@example.test'])->assertCreated();
        $this->assertSame('+12125550182', $made->json('data.phone'));
        $this->assertSame('Ann Meeting', $made->json('data.name'));

        $this->api('POST', "calendar/locations/{$loc}/appointments", [
            'booking_type_uid' => $type->uid, 'contact_uid' => $made->json('data.uid'), 'date' => '2027-03-01', 'time' => '10:00',
        ])->assertCreated();

        // The same number again returns the SAME contact, never a duplicate, and does not overwrite what is stored.
        $again = $this->api('POST', "calendar/locations/{$loc}/contacts", ['name' => 'Someone Else', 'phone' => '+12125550182'])->assertCreated();
        $this->assertSame($made->json('data.uid'), $again->json('data.uid'));
        $this->assertSame('Ann Meeting', $again->json('data.name'));
        $this->assertSame($before + 1, \Illuminate\Support\Facades\DB::table('contacts')->count());
    }

    public function test_creating_a_meeting_contact_needs_a_name_and_a_valid_international_number(): void
    {
        $loc = $this->locationA->uid;
        $before = \Illuminate\Support\Facades\DB::table('contacts')->count();

        foreach ([['name' => '', 'phone' => '+12125550182'], ['name' => 'A', 'phone' => '2125550182'], ['name' => 'A', 'phone' => '+1999'], ['name' => 'A', 'phone' => 'abc']] as $bad) {
            $this->api('POST', "calendar/locations/{$loc}/contacts", $bad)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        }

        $this->assertSame($before, \Illuminate\Support\Facades\DB::table('contacts')->count());
    }

    public function test_a_meeting_contact_cannot_be_created_through_an_unknown_location(): void
    {
        $this->api('POST', 'calendar/locations/not-a-location/contacts', ['name' => 'A B', 'phone' => '+12125550182'])->assertNotFound();
    }

    public function test_the_appointment_carries_the_customers_business_name_and_only_their_own_saved_directions(): void
    {
        $worker = $this->bookableStaff($this->locationA);
        $this->typeWithStaff($this->locationA, $worker);
        $loc = $this->locationA->uid;
        $contactUid = $this->contactUidAt($this->locationA);
        $contact = \Illuminate\Support\Facades\DB::table('contacts')->where('uid', $contactUid)->first();
        $this->api('POST', "calendar/locations/{$loc}/appointments", ['contact_uid' => $contactUid, 'date' => '2027-03-01', 'time' => '10:00', 'address' => 'Our own booth, Round Rock'])->assertCreated();

        // Nothing saved about the customer: no business name and NO directions (the meeting's own place name is never searched for).
        $row = $this->api('GET', 'calendar/appointments?from=2027-03-01&to=2027-03-01')->assertOk()->json('data.0.contact');
        $this->assertNull($row['company']);
        $this->assertNull($row['directions_url']);

        $field = \Illuminate\Support\Facades\DB::table('contact_group_fields')->insertGetId(['contact_group_id' => $contact->group_id, 'type' => 'text', 'label' => 'Company', 'tag' => 'COMPANY', 'required' => false, 'visible' => true, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('contacts_custom_field')->insert(['contact_id' => $contact->id, 'field_id' => $field, 'value' => 'Sunrise Photo Booths', 'created_at' => now(), 'updated_at' => now()]);
        $def = fn (string $key) => \Illuminate\Support\Facades\DB::table('custom_field_definitions')->insertGetId(['uid' => (string) Str::uuid(), 'business_id' => $this->business->id, 'entity' => 'contact', 'key' => $key, 'label' => $key, 'type' => 'text', 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $save = fn (string $key, string $value) => \Illuminate\Support\Facades\DB::table('custom_field_values')->insert(['business_id' => $this->business->id, 'definition_id' => $def($key), 'contact_id' => $contact->id, 'value_text' => $value, 'created_at' => now(), 'updated_at' => now()]);

        $save('address', '12 Main St');
        $save('city', 'Orlando');
        $row = $this->api('GET', 'calendar/appointments?from=2027-03-01&to=2027-03-01')->json('data.0.contact');
        $this->assertSame('Sunrise Photo Booths', $row['company']);
        $this->assertSame('https://www.google.com/maps/search/?api=1&query=' . rawurlencode('12 Main St, Orlando'), $row['directions_url']);

        $save('maps_url', 'https://www.google.com/maps/place/Sunrise+Photo+Booths/@28.5,-81.3,17z');
        $row = $this->api('GET', 'calendar/appointments?from=2027-03-01&to=2027-03-01')->json('data.0.contact');
        $this->assertSame('https://www.google.com/maps/place/Sunrise+Photo+Booths/@28.5,-81.3,17z', $row['directions_url'], 'The saved Maps link wins over a typed address.');

        $this->api('GET', "calendar/locations/{$loc}/appointments/" . $this->api('GET', 'calendar/appointments?from=2027-03-01&to=2027-03-01')->json('data.0.uid'))
            ->assertOk()->assertJsonPath('data.contact.company', 'Sunrise Photo Booths');
    }
}
