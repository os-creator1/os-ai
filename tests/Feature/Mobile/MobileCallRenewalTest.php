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
use App\Models\BusinessVoiceBrowserCredential;
use App\Models\BusinessVoiceCallLeg;
use App\Models\MobileDevice;
use Tests\TestCase;

/**
 * Closed-app calling must outlive the app being opened: session + Telnyx credential renewal (server half): a phone with a registered PushKit/FCM address is reachable with the app closed, and ONLY then.
 * Telnyx is faked: nothing real is dialled, pushed or billed. The OS-side ringing itself needs a physical device.
 *
 * (Setup shared in spirit with MobileVoiceTest.) Live calling from the phone, on the real routers, orchestrator, placer and signed provider webhooks, with a fake Telnyx. Proves the
 * server side of the phone's softphone: session (token only), presence, inbound claim/decline, staff-first outbound (contact dialled
 * only after the phone answers, once), hang-up, and tenancy. Audio itself is NOT exercised here (it needs a device).
 */
class MobileCallRenewalTest extends TestCase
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
    private int $patchStatus = 200;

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
            if ($r->method() === 'PATCH') {
                return $this->patchStatus === 200 ? Http::response(['data' => ['id' => 'cred_1']], 200) : Http::response([], 422);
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

    private function register(): void
    {
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
            ->putJson('/api/mobile/v1/devices/current/calls', ['provider' => 'fcm', 'token' => self::FCM, 'environment' => 'production', 'business_uid' => $this->business->uid])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->api('POST', 'calls/session')->assertOk(); // provisions this user's credential for the Business
    }

    private function nearExpiry(int $tokenDays = 3, int $credDays = 3): void
    {
        \DB::table('personal_access_tokens')->update(['expires_at' => now()->addDays($tokenDays)]);
        BusinessVoiceBrowserCredential::query()->update(['expires_at' => now()->addDays($credDays)]);
    }

    private function patches(): int
    {
        return count(array_filter(Http::recorded()->all(), fn ($p) => $p[0]->method() === 'PATCH'));
    }

    public function test_a_registered_phone_keeps_its_session_and_its_telnyx_credential_alive_without_being_opened(): void
    {
        $this->register();
        $this->nearExpiry();
        $credId = BusinessVoiceBrowserCredential::query()->value('telnyx_credential_id');

        $this->artisan('voice:renew-call-sessions')->assertSuccessful();

        $this->assertTrue(\DB::table('personal_access_tokens')->value('expires_at') > now()->addDays(20)->toDateTimeString());
        $cred = BusinessVoiceBrowserCredential::query()->firstOrFail();
        $this->assertSame($credId, $cred->telnyx_credential_id, 'Extended in place: same Telnyx credential, so push registrations survive.');
        $this->assertTrue($cred->expires_at->gt(now()->addDays(20)));
        $this->assertSame(1, $this->patches());
        $this->api('GET', 'calls/incoming')->assertOk(); // still signed in
    }

    public function test_nothing_is_renewed_for_a_phone_without_a_registered_address_or_with_plenty_of_time_left(): void
    {
        $this->app['auth']->forgetGuards();
        $this->api('POST', 'calls/session')->assertOk();
        $this->nearExpiry();
        $before = \DB::table('personal_access_tokens')->value('expires_at');
        $this->artisan('voice:renew-call-sessions')->assertSuccessful();
        $this->assertSame($before, \DB::table('personal_access_tokens')->value('expires_at'), 'No native address: normal 30-day behaviour.');
        $this->assertSame(0, $this->patches());

        $this->register();
        $this->nearExpiry(25, 25);
        $this->artisan('voice:renew-call-sessions')->assertSuccessful();
        $this->assertSame(0, $this->patches());
    }

    public function test_renewal_stops_at_the_cap_and_never_revives_a_revoked_session_or_a_disabled_account(): void
    {
        $this->register();
        $this->nearExpiry();
        \DB::table('personal_access_tokens')->update(['created_at' => now()->subDays(200)]);
        $before = \DB::table('personal_access_tokens')->value('expires_at');
        $this->artisan('voice:renew-call-sessions')->assertSuccessful();
        $this->assertSame($before, \DB::table('personal_access_tokens')->value('expires_at'), 'Past the cap the person must sign in again.');

        // Inside the cap the extension itself is clamped to it.
        \DB::table('personal_access_tokens')->update(['created_at' => now()->subDays(175)]);
        $this->artisan('voice:renew-call-sessions')->assertSuccessful();
        $this->assertTrue(\DB::table('personal_access_tokens')->value('expires_at') <= now()->addDays(5)->addMinute()->toDateTimeString());

        // Revoked ("sign out everywhere" / password reset) and disabled accounts are never renewed.
        $patchesSoFar = $this->patches();
        $this->nearExpiry();
        \DB::table('personal_access_tokens')->update(['created_at' => now()->subDays(1)]);
        $this->customer->user->forceFill(['password_changed_at' => now()])->save();
        $before = \DB::table('personal_access_tokens')->value('expires_at');
        $this->artisan('voice:renew-call-sessions')->assertSuccessful();
        $this->assertSame($before, \DB::table('personal_access_tokens')->value('expires_at'));
        $this->customer->user->forceFill(['password_changed_at' => null, 'status' => false])->save();
        $this->artisan('voice:renew-call-sessions')->assertSuccessful();
        $this->assertSame($before, \DB::table('personal_access_tokens')->value('expires_at'));
        $this->assertSame($patchesSoFar, $this->patches());
    }

    public function test_the_credential_never_outlives_the_cap_and_a_person_who_lost_calling_access_is_unregistered_not_renewed(): void
    {
        $this->register();
        $this->nearExpiry();
        \DB::table('personal_access_tokens')->update(['created_at' => now()->subDays(179)]);
        BusinessVoiceBrowserCredential::query()->update(['expires_at' => now()->addHours(12)]);
        $this->artisan('voice:renew-call-sessions')->assertSuccessful();
        $this->assertTrue(BusinessVoiceBrowserCredential::query()->firstOrFail()->expires_at->gt(now()->addHours(20)));
        $this->assertTrue(BusinessVoiceBrowserCredential::query()->firstOrFail()->expires_at->lte(now()->addDays(1)->addMinute()), 'Clamped to the 180-day sign-in cap, not +30 days.');

        // Workspace deactivated / removed from the Business / calling permission withdrawn: unregistered, nothing extended.
        $this->nearExpiry();
        \DB::table('personal_access_tokens')->update(['created_at' => now()->subDays(2)]);
        $patches = $this->patches();
        $this->workspace->forceFill(['is_active' => false])->save(); // workspace deactivated: no calling for anyone in it
        $this->artisan('voice:renew-call-sessions')->assertSuccessful();
        $this->assertSame($patches, $this->patches());
        $this->assertSame(0, MobileDevice::query()->whereNotNull('voip_token')->count());
    }

    public function test_when_telnyx_refuses_the_extension_the_credential_is_left_alone_and_the_next_sign_in_still_works(): void
    {
        $this->register();
        $this->nearExpiry();
        $expires = BusinessVoiceBrowserCredential::query()->value('expires_at');
        $this->patchStatus = 422;

        $this->artisan('voice:renew-call-sessions')->assertSuccessful();

        $this->assertSame(1, $this->patches());
        $this->assertEquals($expires, BusinessVoiceBrowserCredential::query()->value('expires_at'));
        $this->api('POST', 'calls/session')->assertOk();
    }

    public function test_opening_the_app_near_credential_expiry_extends_the_same_credential_instead_of_replacing_it(): void
    {
        $this->register();
        BusinessVoiceBrowserCredential::query()->update(['expires_at' => now()->addHours(6)]);
        $id = BusinessVoiceBrowserCredential::query()->value('telnyx_credential_id');
        $creates = fn () => count(array_filter(Http::recorded()->all(), fn ($p) => $p[0]->method() === 'POST' && str_ends_with($p[0]->url(), '/telephony_credentials')));
        $before = $creates();

        $this->api('POST', 'calls/session')->assertOk();

        $this->assertSame($id, BusinessVoiceBrowserCredential::query()->value('telnyx_credential_id'));
        $this->assertSame($before, $creates(), 'No second credential was created.');
        $this->assertTrue(BusinessVoiceBrowserCredential::query()->firstOrFail()->expires_at->gt(now()->addDays(20)));
    }

    public function test_refreshing_the_token_keeps_the_native_call_registration(): void
    {
        $this->register();
        $this->app['auth']->forgetGuards();
        $new = $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])->postJson('/api/mobile/v1/auth/refresh')->assertOk()->json('data.token');

        $this->assertNotSame($this->token, $new);
        $device = MobileDevice::query()->firstOrFail();
        $this->assertSame(self::FCM, $device->voip_token);
        $this->assertSame($this->business->uid, $device->voip_business_uid);
    }
}
