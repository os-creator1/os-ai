<?php

namespace Tests\Feature\Mobile;

use App\Library\Mobile\Push\MobilePushTransport;
use App\Models\MobileDevice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\Support\FakePushTransport;
use Tests\Feature\V1Acceptance\CalendarBooking\CalendarJourneyTestCase;

/**
 * The assigned staff member's phone is told (privacy-safe push) when an appointment is booked, rescheduled or cancelled, from the Calendar's
 * own lifecycle events. Built on the real calendar engine and acceptance harness; no provider is contacted.
 */
class MobileAppointmentPushTest extends CalendarJourneyTestCase
{
    private const TOKEN = 'ExponentPushToken[aaaaaaaaaaaaaaaaaaaaaa]';
    private const PASSWORD = 'correct-horse-battery';

    private FakePushTransport $push;
    private string $ownerToken;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        config(['mobile.push.enabled' => true]);
        $this->push = new FakePushTransport();
        $this->app->instance(MobilePushTransport::class, $this->push);
        $this->ownerToken = $this->signIn($this->owner->user);
    }

    private function signIn(User $user, ?string $pushToken = null): string
    {
        $user->forceFill(['password' => Hash::make(self::PASSWORD), 'email_verified_at' => now(), 'status' => true])->save();
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/mobile/v1/auth/login', [
            'email' => $user->email, 'password' => self::PASSWORD,
            'device' => ['installation_id' => 'install-' . Str::random(8), 'platform' => 'android'],
        ])->assertOk()->json('data.token');

        if ($pushToken !== null) {
            $this->app['auth']->forgetGuards();
            $this->withHeaders(['Authorization' => 'Bearer ' . $token])
                ->putJson('/api/mobile/v1/devices/current', ['push_provider' => 'expo', 'push_token' => $pushToken])->assertOk();
        }

        return $token;
    }

    private function api(string $method, string $tail, array $body = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->ownerToken])
            ->json($method, "/api/mobile/v1/workspaces/{$this->workspace->uid}/businesses/{$this->business->uid}/{$tail}", $body);
    }

    /** @return array{0: User, 1: string, 2: string} [staff, booking type uid, contact uid] */
    private function fixtures(): array
    {
        $worker = $this->bookableStaff($this->locationA);
        $type = $this->typeWithStaff($this->locationA, $worker);

        return [$worker, (string) $type->uid, $this->contactUidAt($this->locationA)];
    }

    private function book(string $type, string $contact, string $time = '10:00')
    {
        return $this->api('POST', "calendar/locations/{$this->locationA->uid}/appointments", [
            'booking_type_uid' => $type, 'contact_uid' => $contact, 'date' => '2027-03-01', 'time' => $time,
        ]);
    }

    public function test_booking_pushes_a_generic_line_to_the_assigned_staff_members_phone_and_opens_the_appointment(): void
    {
        [$worker, $type, $contact] = $this->fixtures();
        $this->signIn($worker, self::TOKEN);

        $made = $this->book($type, $contact)->assertCreated();

        $this->assertCount(1, $this->push->sent);
        $m = $this->push->sent[0];
        $this->assertSame(self::TOKEN, $m['to']);
        $this->assertSame('New appointment booked.', $m['body']);
        $this->assertSame(['v' => 1, 't' => 'appointment', 'b' => (string) $this->business->uid, 'c' => $made->json('data.uid'), 'l' => (string) $this->locationA->uid], $m['data']);
        // Nothing about the contact, time or service in what a lock screen can show.
        $this->assertStringNotContainsString('10:00', json_encode($m));
        $this->assertStringNotContainsString((string) $contact, json_encode(['t' => $m['title'], 'b' => $m['body']]));
    }

    public function test_rescheduling_and_cancelling_each_push_once(): void
    {
        [$worker, $type, $contact] = $this->fixtures();
        $this->signIn($worker, self::TOKEN);
        $uid = $this->book($type, $contact)->assertCreated()->json('data.uid');
        $this->push->sent = [];

        $loc = $this->locationA->uid;
        $this->api('POST', "calendar/locations/{$loc}/appointments/{$uid}/reschedule", ['date' => '2027-03-01', 'time' => '11:00'])->assertOk();
        $this->assertSame(['An appointment was rescheduled.'], array_column($this->push->sent, 'body'));

        $this->api('POST', "calendar/locations/{$loc}/appointments/{$uid}/cancel", [])->assertOk();
        $this->assertSame(['An appointment was rescheduled.', 'An appointment was cancelled.'], array_column($this->push->sent, 'body'));
    }

    public function test_nothing_is_sent_when_push_is_off_or_the_staff_member_has_no_phone_with_a_token(): void
    {
        [$worker, $type, $contact] = $this->fixtures();
        $this->signIn($worker); // signed in on a phone, but no push token registered
        $this->book($type, $contact)->assertCreated();
        $this->assertSame([], $this->push->sent);

        MobileDevice::query()->where('user_id', $worker->id)->update(['push_token' => self::TOKEN]);
        config(['mobile.push.enabled' => false]);
        $this->book($type, $contact, '14:00')->assertCreated();
        $this->assertSame([], $this->push->sent);
    }

    public function test_a_replayed_event_does_not_push_twice(): void
    {
        [$worker, $type, $contact] = $this->fixtures();
        $this->signIn($worker, self::TOKEN);
        $this->book($type, $contact)->assertCreated();
        $this->assertCount(1, $this->push->sent);

        $id = (int) DB::table('appointments')->value('id');
        \App\Jobs\Mobile\SendMobileAppointmentPush::dispatchSync((int) $worker->id, $id, 'scheduled', 'appointment_scheduled:' . $id);

        $this->assertCount(1, $this->push->sent, 'The same occurrence for the same device is claimed once.');
    }

    public function test_a_user_who_may_no_longer_reach_the_location_or_is_disabled_gets_nothing(): void
    {
        [$worker, $type, $contact] = $this->fixtures();
        $this->signIn($worker, self::TOKEN);
        $worker->forceFill(['status' => false])->save();

        $this->book($type, $contact)->assertCreated();

        $this->assertSame([], $this->push->sent);
    }
}
