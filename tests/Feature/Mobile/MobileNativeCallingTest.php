<?php

namespace Tests\Feature\Mobile;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Enums\Messaging\BusinessMessagingNumberStatus;
use App\Models\BusinessVoiceCall;
use App\Models\ContactGroups;
use App\Models\Contacts;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Concerns\CreatesMessagingFixtures;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use App\Jobs\Mobile\SendMobileCallPush;
use App\Library\Mobile\Push\MobilePushTransport;
use App\Models\BusinessVoiceBrowserCredential;
use App\Models\BusinessVoiceCallLeg;
use App\Models\MobileDevice;
use Tests\Feature\Mobile\Support\FakePushTransport;
use Tests\TestCase;

/**
 * Native incoming calls (server half): a phone with a registered PushKit/FCM address is reachable with the app closed, and ONLY then.
 * Telnyx is faked: nothing real is dialled, pushed or billed. The OS-side ringing itself needs a physical device.
 *
 * (Setup shared in spirit with MobileVoiceTest.) Live calling from the phone, on the real routers, orchestrator, placer and signed provider webhooks, with a fake Telnyx. Proves the
 * server side of the phone's softphone: session (token only), presence, inbound claim/decline, staff-first outbound (contact dialled
 * only after the phone answers, once), hang-up, and tenancy. Audio itself is NOT exercised here (it needs a device).
 */
class MobileNativeCallingTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use CreatesMessagingFixtures;
    use RefreshDatabase;

    private const CONN = 'conn_callcontrol_1';
    private const PHONE = '14155552671';
    private const JWT = 'aaaa1111.bbbb2222.cccc3333';

    private $customer;
    private $business;
    private $workspace;
    private $number;
    private $contact;
    private string $secret;
    private string $token;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        config([
            'messaging.voice.customer_calls.enabled' => true, 'messaging.voice.browser.enabled' => true,
            'messaging.voice.browser.credential_connection_id' => 'conn_webrtc_1', 'messaging.voice.inbound.enabled' => true,
            'messaging.voice.connection_id' => self::CONN, 'messaging.voice.webhook_url' => 'https://app.example.test/webhooks/telnyx-voice',
            'services.telnyx.mode' => 'live', 'services.telnyx.api_key' => 'fixture_api_key_not_a_real_credential',
            'services.telnyx.webhook_public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
        ]);

        [$this->customer, $this->business, $this->workspace] = $this->tenant(WorkspacePlanTier::Growth);
        $identity = $this->attachIdentity($this->business);
        $this->number = $this->attachNumber($identity, $this->uniqueNumber(), true, BusinessMessagingNumberStatus::Active, 'num_ref_1');
        \DB::table('business_messaging_numbers')->where('id', $this->number->id)->update(['number_type' => 'local', 'voice_connection_id' => self::CONN, 'voice_assigned_at' => now()]);
        $this->number->refresh();
        $group = ContactGroups::create(['customer_id' => $this->customer->user_id, 'name' => 'g', 'status' => true]);
        $this->contact = Contacts::create(['customer_id' => $this->customer->user_id, 'business_id' => $this->business->id, 'group_id' => $group->id, 'phone' => self::PHONE, 'status' => 'subscribe']);

        Http::fake(['api.telnyx.com/v2/*' => function (Request $r) {
            $url = $r->url();
            if (str_ends_with($url, '/telephony_credentials')) {
                return Http::response(['data' => ['id' => 'cred_1', 'sip_username' => 'gencredabc', 'sip_password' => 'SECRET_SIP_PASSWORD']], 201);
            }
            if (str_ends_with($url, '/token')) {
                return Http::response(self::JWT, 201);
            }
            if (str_contains($url, '/actions/')) {
                return Http::response(['data' => ['result' => 'ok']], 200);
            }
            if (str_ends_with($url, '/calls')) {
                $this->seq++;

                return Http::response(['data' => ['call_control_id' => (str_starts_with((string) $r['to'], 'sip:') ? 'agent-' : 'contact-') . $this->seq]], 200);
            }

            return Http::response([], 404);
        }]);

        $this->customer->permissions = Customer::customerPermissions();
        $this->customer->save();
        $user = $this->customer->user;
        $user->forceFill(['password' => Hash::make('correct-horse-battery'), 'email_verified_at' => now()])->save();
        $this->app['auth']->forgetGuards();
        $this->token = $this->postJson('/api/mobile/v1/auth/login', [
            'email' => $user->email, 'password' => 'correct-horse-battery',
            'device' => ['installation_id' => 'install-' . Str::random(8), 'platform' => 'android'],
        ])->assertOk()->json('data.token');
    }

    private function api(string $method, string $tail, array $body = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
            ->json($method, "/api/mobile/v1/workspaces/{$this->workspace->uid}/businesses/{$this->business->uid}/{$tail}", $body);
    }

    private function hook(string $eventId, string $type, string $callId, array $extra = [], ?string $clientState = null)
    {
        $payload = ['call_control_id' => $callId] + $extra + ($clientState !== null ? ['client_state' => $clientState] : []);
        $body = json_encode(['data' => ['id' => $eventId, 'event_type' => $type, 'occurred_at' => now()->toIso8601String(), 'payload' => $payload]]);
        $ts = (string) time();
        $sig = base64_encode(sodium_crypto_sign_detached($ts . '|' . $body, $this->secret));
        $this->app['auth']->forgetGuards();

        return $this->call('POST', route('webhooks.telnyx_voice'), [], [], [], ['HTTP_TELNYX_SIGNATURE_ED25519' => $sig, 'HTTP_TELNYX_TIMESTAMP' => $ts, 'CONTENT_TYPE' => 'application/json'], $body);
    }

    /** @return list<Request> */
    private function sent(callable $filter): array
    {
        return array_values(array_filter(array_map(fn ($pair) => $pair[0], Http::recorded()->all()), $filter));
    }

    private function dials(bool $toPhone): array
    {
        return $this->sent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/calls') && (str_starts_with((string) $r['to'], 'sip:') === $toPhone));
    }

    private function online(): void
    {
        $s = $this->api('POST', 'calls/session')->assertOk();
        $this->api('POST', 'calls/presence', ['session_id' => $s->json('data.session_id')])->assertOk();
    }

    private function ring(string $event = 'evt-in-1', string $ccid = 'caller-1')
    {
        return $this->hook($event, 'call.initiated', $ccid, ['direction' => 'incoming', 'from' => '+' . self::PHONE, 'to' => $this->number->phone_number, 'connection_id' => self::CONN]);
    }

    private const FCM = 'fcm-token-AAAAAAAAAAAAAAAAAAAAAAAAAAAA:APA91bFakeFakeFake';

    private function setting(): void
    {
        \App\Models\BusinessInboundCallSetting::create(['business_id' => $this->business->id, 'mode' => 'browser', 'browser_ring_secs' => 20]);
    }

    private function registerNative(?string $token = null, string $provider = 'fcm', ?string $business = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . ($token ?? $this->token)])
            ->putJson('/api/mobile/v1/devices/current/calls', ['provider' => $provider, 'token' => self::FCM, 'environment' => 'production', 'business_uid' => $business ?? $this->business->uid]);
    }

    private function goStale(): void
    {
        BusinessVoiceBrowserCredential::query()->update(['presence_at' => now()->subMinutes(10)]);
    }

    private function legs(): int
    {
        return BusinessVoiceCallLeg::query()->where('status', 'ringing')->count();
    }

    public function test_registering_stores_the_address_hidden_and_rejects_a_provider_that_does_not_match_the_phone(): void
    {
        $this->registerNative()->assertOk()->assertJsonPath('data.calls_registered', true);
        $device = MobileDevice::query()->firstOrFail();
        $this->assertSame('fcm', $device->voip_provider);
        $this->assertSame(self::FCM, $device->voip_token);
        $this->assertArrayNotHasKey('voip_token', $device->toArray());

        $this->registerNative(null, 'apns_voip')->assertStatus(422); // the fixture phone is Android: no VoIP token
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])->putJson('/api/mobile/v1/devices/current/calls', ['provider' => 'fcm', 'token' => 'short'])->assertStatus(422);
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer bad'])->putJson('/api/mobile/v1/devices/current/calls', ['provider' => 'fcm', 'token' => self::FCM])->assertStatus(401);
    }

    public function test_a_phone_signed_into_another_business_is_neither_rung_nor_denied_its_fallback_push_for_this_one(): void
    {
        config(['mobile.push.enabled' => true]);
        $push = new FakePushTransport();
        $this->app->instance(MobilePushTransport::class, $push);
        $this->setting();
        $this->online();
        $this->goStale();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])->putJson('/api/mobile/v1/devices/current', ['push_provider' => 'expo', 'push_token' => 'ExponentPushToken[aaaaaaaaaaaaaaaaaaaaaa]'])->assertOk();
        $this->registerNative()->assertOk();
        \DB::table('mobile_devices')->update(['voip_business_uid' => 'some-other-business-uid']); // phone last signed into another Business

        $this->ring('evt-1', 'caller-1')->assertOk();
        $this->assertSame(0, $this->legs(), 'The phone is signed into another Business: nothing is dialled for this one.');

        // Even if this call were ringing the user (heartbeat), the visible fallback push still goes to that phone.
        $call = BusinessVoiceCall::where('kind', 'inbound')->firstOrFail();
        $this->assertSame('missed', $call->outcome);
        BusinessVoiceBrowserCredential::query()->update(['presence_at' => now()]);
        $this->ring('evt-2', 'caller-2')->assertOk();
        $second = BusinessVoiceCall::where('telnyx_call_control_id', 'caller-2')->firstOrFail();
        (new SendMobileCallPush((int) $this->customer->user_id, (int) $second->id))->handle(app(\App\Library\Mobile\MobileRecipients::class), app(\App\Library\Mobile\Push\MobilePushSender::class), app(\App\Library\Voice\CallingAuthority::class));
        $this->assertCount(1, $push->sent);
    }

    public function test_an_address_cannot_be_tied_to_a_business_the_person_may_not_take_calls_for(): void
    {
        $this->registerNative(null, 'fcm', 'no-such-business-uid')->assertStatus(403);
        [$c2, $business2] = $this->tenant(WorkspacePlanTier::Growth);
        $this->registerNative(null, 'fcm', $business2->uid)->assertStatus(403);
        $this->assertSame(0, MobileDevice::query()->whereNotNull('voip_token')->count());
    }

    public function test_the_address_belongs_to_one_session_and_unregistering_or_signing_out_removes_it(): void
    {
        $this->registerNative()->assertOk();
        // A second sign-in on the same phone (another account / re-login) takes the address: the first session loses it.
        $user = $this->customer->user;
        $this->app['auth']->forgetGuards();
        $second = $this->postJson('/api/mobile/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery', 'device' => ['installation_id' => 'install-other', 'platform' => 'android']])->assertOk()->json('data.token');
        $this->registerNative($second)->assertOk();
        $this->assertSame(1, MobileDevice::query()->whereNotNull('voip_token')->count());

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $second])->deleteJson('/api/mobile/v1/devices/current/calls')->assertOk();
        $this->assertSame(0, MobileDevice::query()->whereNotNull('voip_token')->count());

        $this->registerNative($second)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $second])->postJson('/api/mobile/v1/auth/logout')->assertOk();
        $this->assertSame(0, MobileDevice::query()->whereNotNull('voip_token')->count(), 'Signing out deletes the device row and its address.');
    }

    public function test_a_closed_app_with_a_registered_address_is_rung_but_a_closed_app_without_one_is_not(): void
    {
        $this->setting();
        $this->online();
        $this->goStale(); // the app was closed: no heartbeat for minutes

        $this->ring('evt-a', 'caller-a')->assertOk();
        $this->assertSame(0, $this->legs(), 'No address and no heartbeat: nothing rings.');
        $this->assertSame('missed', BusinessVoiceCall::query()->where('telnyx_call_control_id', 'caller-a')->value('outcome'));

        $this->registerNative()->assertOk();
        $this->ring('evt-b', 'caller-b')->assertOk();
        $this->assertSame(1, $this->legs(), 'The registered phone is rung even with no heartbeat.');
        $this->assertCount(1, $this->dials(true));
    }

    public function test_a_replayed_ring_event_never_rings_twice(): void
    {
        $this->setting();
        $this->online();
        $this->goStale();
        $this->registerNative()->assertOk();

        $this->ring('evt-1', 'caller-1')->assertOk();
        $this->ring('evt-1', 'caller-1')->assertOk(); // same webhook delivered again
        $this->assertSame(1, BusinessVoiceCall::query()->where('kind', 'inbound')->count());
        $this->assertCount(1, $this->dials(true), 'One SIP dial for one call.');
    }

    public function test_an_address_never_rings_someone_who_may_no_longer_be_rung(): void
    {
        $this->setting();
        $this->online();
        $this->goStale();
        $this->registerNative()->assertOk();

        // Account-wide sign-out ("sign out everywhere" / password reset) kills the session: the address is dead too.
        $this->customer->user->forceFill(['password_changed_at' => now()->addMinute()])->save();
        $this->ring('evt-1', 'caller-1')->assertOk();
        $this->assertSame(0, $this->legs());
        $this->assertSame([], $this->dials(true));

        // A disabled account is never rung either.
        $this->customer->user->forceFill(['password_changed_at' => null, 'status' => false])->save();
        $this->ring('evt-2', 'caller-2')->assertOk();
        $this->assertSame(0, $this->legs());
    }

    public function test_an_address_registered_for_another_business_never_rings_this_business(): void
    {
        $this->setting();
        $this->online();
        $this->goStale();
        $this->registerNative()->assertOk();

        [$customer2, $business2, $workspace2] = $this->tenant(WorkspacePlanTier::Growth);
        $identity2 = $this->attachIdentity($business2);
        $number2 = $this->attachNumber($identity2, $this->uniqueNumber(), true, BusinessMessagingNumberStatus::Active, 'num_ref_2');
        \DB::table('business_messaging_numbers')->where('id', $number2->id)->update(['number_type' => 'local', 'voice_connection_id' => self::CONN, 'voice_assigned_at' => now()]);
        \App\Models\BusinessInboundCallSetting::create(['business_id' => $business2->id, 'mode' => 'browser', 'browser_ring_secs' => 20]);

        $this->hook('evt-x', 'call.initiated', 'caller-x', ['direction' => 'incoming', 'from' => '+' . self::PHONE, 'to' => $number2->fresh()->phone_number, 'connection_id' => self::CONN])->assertOk();
        $this->assertSame(0, BusinessVoiceCallLeg::query()->whereIn('business_voice_call_id', BusinessVoiceCall::query()->where('business_id', $business2->id)->select('id'))->count(), 'This user has no credential or access in the other business.');
        $this->assertSame(0, $this->legs());
    }

    public function test_the_caller_hanging_up_cancels_the_ring_and_it_is_a_missed_call_in_history(): void
    {
        $this->setting();
        $this->online();
        $this->goStale();
        $this->registerNative()->assertOk();
        $this->ring('evt-1', 'caller-1')->assertOk();
        $call = BusinessVoiceCall::where('kind', 'inbound')->firstOrFail();
        $this->assertCount(1, $this->api('GET', 'calls/incoming')->json('data'));

        $this->hook('evt-h', 'call.hangup', 'caller-1', ['hangup_cause' => 'originator_cancel'])->assertOk();

        $this->assertSame([], $this->api('GET', 'calls/incoming')->json('data'), 'The ringing call disappears from the phone.');
        $this->api('POST', "calls/{$call->uid}/answer")->assertStatus(409);
        $this->assertSame('missed', $call->refresh()->outcome);
        $this->assertContains($call->uid, array_column($this->api('GET', 'calls')->assertOk()->json('data'), 'id'), 'Missed calls are in history.');
    }

    public function test_answering_claims_once_and_a_second_phone_of_the_same_person_cannot_also_answer(): void
    {
        $this->setting();
        $this->online();
        $this->goStale();
        $this->registerNative()->assertOk();
        $this->ring('evt-1', 'caller-1')->assertOk();
        $call = BusinessVoiceCall::where('kind', 'inbound')->firstOrFail();

        $user = $this->customer->user;
        $this->app['auth']->forgetGuards();
        $second = $this->postJson('/api/mobile/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery', 'device' => ['installation_id' => 'install-two', 'platform' => 'android']])->assertOk()->json('data.token');

        $this->api('POST', "calls/{$call->uid}/answer")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $second])
            ->postJson("/api/mobile/v1/workspaces/{$this->workspace->uid}/businesses/{$this->business->uid}/calls/{$call->uid}/answer")->assertStatus(409);
    }

    public function test_a_phone_with_a_native_address_gets_no_second_visible_call_notification_but_a_plain_phone_still_does(): void
    {
        config(['mobile.push.enabled' => true]);
        $push = new FakePushTransport();
        $this->app->instance(MobilePushTransport::class, $push);
        $this->setting();
        $this->online();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])->putJson('/api/mobile/v1/devices/current', ['push_provider' => 'expo', 'push_token' => 'ExponentPushToken[aaaaaaaaaaaaaaaaaaaaaa]'])->assertOk();

        $this->ring('evt-1', 'caller-1')->assertOk();
        $call = BusinessVoiceCall::where('kind', 'inbound')->firstOrFail();
        (new SendMobileCallPush((int) $this->customer->user_id, (int) $call->id))->handle(app(\App\Library\Mobile\MobileRecipients::class), app(\App\Library\Mobile\Push\MobilePushSender::class), app(\App\Library\Voice\CallingAuthority::class));
        $this->assertCount(1, $push->sent, 'A phone with no native address still gets the visible fallback push.');

        \DB::table('mobile_push_deliveries')->delete();
        $push->sent = [];
        $this->registerNative()->assertOk();
        (new SendMobileCallPush((int) $this->customer->user_id, (int) $call->id))->handle(app(\App\Library\Mobile\MobileRecipients::class), app(\App\Library\Mobile\Push\MobilePushSender::class), app(\App\Library\Voice\CallingAuthority::class));
        $this->assertSame([], $push->sent, 'Telnyx rings this phone natively; a second notification would double-ring it.');
    }
}
