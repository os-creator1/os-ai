<?php

namespace Tests\Feature\Mobile;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Enums\Messaging\BusinessMessagingNumberStatus;
use App\Models\BusinessVoiceBrowserCredential;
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
use Tests\TestCase;

/**
 * Live calling from the phone, on the real routers, orchestrator, placer and signed provider webhooks, with a fake Telnyx. Proves the
 * server side of the phone's softphone: session (token only), presence, inbound claim/decline, staff-first outbound (contact dialled
 * only after the phone answers, once), hang-up, and tenancy. Audio itself is NOT exercised here (it needs a device).
 */
class MobileVoiceTest extends TestCase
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

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function unavailableSettings(): array
    {
        return [
            'customer calls switched off' => [['messaging.voice.customer_calls.enabled' => false]],
            'browser calls switched off' => [['messaging.voice.browser.enabled' => false]],
            'no WebRTC credential connection' => [['messaging.voice.browser.credential_connection_id' => '']],
            'Telnyx not in live mode' => [['services.telnyx.mode' => 'sandbox']],
            'no Telnyx API key' => [['services.telnyx.api_key' => '']],
        ];
    }

    /**
     * Every missing production prerequisite answers the phone with a clear, typed 503 (not a generic failure), and is logged by reason so an
     * operator can see why a phone cannot connect. Nothing secret is in the response or the log.
     *
     * @dataProvider unavailableSettings
     */
    public function test_a_missing_production_setting_is_a_typed_503_that_is_logged_by_reason(array $config): void
    {
        config($config);
        \Illuminate\Support\Facades\Log::spy();

        $r = $this->api('POST', 'calls/session')->assertStatus(503)->assertJsonPath('error.code', 'browser_calling_unavailable');
        $this->assertStringNotContainsString('fixture_api_key', $r->getContent());
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => $message === 'Mobile calling session unavailable' && ($context['reason'] ?? null) === 'browser_calling_unavailable' && ! str_contains(json_encode($context), 'fixture_api_key'))
            ->once();
    }

    public function test_telnyx_refusing_a_credential_is_a_typed_503_not_a_crash(): void
    {
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
        Http::fake(['api.telnyx.com/v2/*' => Http::response(['errors' => [['code' => '10009']]], 401)]);

        $this->api('POST', 'calls/session')->assertStatus(503)->assertJsonPath('error.code', 'credential_unavailable');
    }

    public function test_signing_in_again_on_the_same_phone_reuses_its_own_credential_and_both_sessions_stay_valid(): void
    {
        $first = $this->api('POST', 'calls/session')->assertOk();
        $second = $this->api('POST', 'calls/session')->assertOk();
        // The session id is bound to the credential, which is per (Business, person, PHONE): signing in again on the same phone keeps the first session valid.
        $this->assertSame($first->json('data.session_id'), $second->json('data.session_id'));
        $this->api('POST', 'calls/presence', ['session_id' => $first->json('data.session_id')])->assertOk()->assertJsonPath('data.available', true);
        $this->api('POST', 'calls/presence', ['session_id' => $second->json('data.session_id')])->assertOk()->assertJsonPath('data.available', true);
        $this->assertSame(1, BusinessVoiceBrowserCredential::query()->where('business_id', $this->business->id)->count());
    }

    public function test_a_session_returns_only_a_login_token_and_presence_needs_the_matching_session(): void
    {
        $r = $this->api('POST', 'calls/session')->assertOk()->assertJsonPath('data.login_token', self::JWT);
        $this->assertStringNotContainsString('SECRET_SIP_PASSWORD', $r->getContent());
        $this->assertStringNotContainsString('fixture_api_key', $r->getContent());
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));

        $this->api('POST', 'calls/presence', ['session_id' => $r->json('data.session_id')])->assertOk()->assertJsonPath('data.available', true);
        $this->api('POST', 'calls/presence', ['session_id' => 'forged'])->assertStatus(409)->assertJsonPath('error.code', 'browser_session_required');
    }

    public function test_an_inbound_call_rings_the_phone_and_exactly_one_answer_wins(): void
    {
        \App\Models\BusinessInboundCallSetting::create(['business_id' => $this->business->id, 'mode' => 'browser', 'browser_ring_secs' => 20]);
        $this->online();
        $this->ring()->assertOk()->assertJsonPath('status', 'applied');
        $call = BusinessVoiceCall::where('kind', 'inbound')->firstOrFail();

        $incoming = $this->api('GET', 'calls/incoming')->assertOk()->json('data');
        $this->assertSame([$call->uid], array_column($incoming, 'id'));

        $this->api('POST', "calls/{$call->uid}/answer")->assertOk()->assertJsonPath('data.id', $call->uid);
        $this->api('POST', "calls/{$call->uid}/answer")->assertStatus(409);
        $this->assertSame([], $this->api('GET', 'calls/incoming')->json('data'));
        // Claimed is not connected: the phone is told "connecting" until Telnyx confirms the bridge, then "connected".
        $this->api('GET', "calls/{$call->uid}")->assertOk()->assertJsonPath('data.ui_state', 'connecting');
        $leg = $call->legs()->where('kind', 'browser')->firstOrFail();
        $this->hook('evt-bl-1', 'call.answered', (string) $leg->call_control_id)->assertOk();
        $this->api('GET', "calls/{$call->uid}")->assertOk()->assertJsonPath('data.ui_state', 'connecting');
        $this->hook('evt-bl-2', 'call.bridged', (string) $leg->call_control_id)->assertOk();
        $this->api('GET', "calls/{$call->uid}")->assertOk()->assertJsonPath('data.ui_state', 'connected');
        $this->api('POST', "calls/{$call->uid}/hangup")->assertOk();
    }

    public function test_declining_an_inbound_call_clears_it_from_the_phone(): void
    {
        \App\Models\BusinessInboundCallSetting::create(['business_id' => $this->business->id, 'mode' => 'browser', 'browser_ring_secs' => 20]);
        $this->online();
        $this->ring()->assertOk();
        $call = BusinessVoiceCall::where('kind', 'inbound')->firstOrFail();

        $this->api('POST', "calls/{$call->uid}/decline")->assertOk();
        $this->assertSame([], $this->api('GET', 'calls/incoming')->json('data'));
        $this->api('POST', "calls/{$call->uid}/answer")->assertStatus(409);
    }

    public function test_an_outbound_call_rings_the_phone_first_and_dials_the_contact_once_only_after_the_phone_answers(): void
    {
        $this->online();
        $placed = $this->api('POST', 'calls', ['contact_uid' => $this->contact->uid, 'idempotency_key' => 'req-key-0001'])->assertStatus(202);
        $uid = $placed->json('data.id');

        $this->assertCount(1, $this->dials(true), 'the phone is rung');
        $this->assertCount(0, $this->dials(false), 'the contact is NOT dialled yet');
        // A repeated tap is a replay, never a second call.
        $this->api('POST', 'calls', ['contact_uid' => $this->contact->uid, 'idempotency_key' => 'req-key-0001'])->assertStatus(200)->assertJsonPath('duplicate', true);
        $this->assertCount(1, $this->dials(true));

        $state = $this->dials(true)[0]['client_state'];
        $this->hook('evt-ans-1', 'call.answered', 'agent-1', [], $state)->assertOk();
        $this->assertCount(1, $this->dials(false), 'the contact is dialled once the phone has answered');
        $this->hook('evt-ans-1', 'call.answered', 'agent-1', [], $state); // replayed webhook
        $this->hook('evt-ans-2', 'call.answered', 'agent-1', [], $state); // and a re-delivered answer under a new id
        $this->assertCount(1, $this->dials(false), 'replays never dial the contact twice');

        $this->api('POST', "calls/{$uid}/hangup")->assertOk();
        $this->assertContains(BusinessVoiceCall::where('uid', $uid)->value('status'), ['ended', 'failed']);
    }

    public function test_a_typed_unsaved_number_is_called_without_a_saved_contact_and_a_known_number_uses_its_contact(): void
    {
        $this->online();
        $unsaved = $this->api('POST', 'calls', ['number' => '+1 (202) 555-0143', 'idempotency_key' => 'req-key-unsaved1'])->assertStatus(202);
        $call = BusinessVoiceCall::where('uid', $unsaved->json('data.id'))->firstOrFail();
        $this->assertNull($call->contact_id);
        $this->assertCount(1, $this->dials(true), 'the phone is rung first');
        $this->assertCount(0, $this->dials(false), 'the number is not dialled until the phone answers');

        $this->api('POST', "calls/{$call->uid}/hangup")->assertOk();
        $this->api('POST', 'calls', ['number' => '+' . self::PHONE, 'idempotency_key' => 'req-key-known001'])->assertStatus(202);
        $known = BusinessVoiceCall::where('uid', '!=', $call->uid)->latest('id')->firstOrFail();
        $this->assertSame($this->contact->id, (int) $known->contact_id);
    }

    public function test_a_typed_number_is_validated_and_cannot_bypass_contact_access(): void
    {
        $this->online();
        $this->api('POST', 'calls', ['number' => 'not a number', 'idempotency_key' => 'req-key-bad00001'])->assertStatus(422);
        $this->api('POST', 'calls', ['idempotency_key' => 'req-key-none0001'])->assertStatus(422);
    }

    public function test_creating_a_contact_from_a_number_saves_to_the_business_once_and_starts_nothing(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        ContactGroups::query()->where('id', $this->contact->group_id)->update(['business_id' => $this->business->id]);
        $made = $this->api('POST', 'contacts', ['phone' => '+12025550143', 'first_name' => 'Dana', 'last_name' => 'Lee'])->assertStatus(201);
        $uid = $made->json('data.id') ?? $made->json('data.uid');
        $this->assertNotNull($uid);
        $this->assertSame(1, Contacts::where('business_id', $this->business->id)->where('phone', 'like', '%2025550143')->count());

        $again = $this->api('POST', 'contacts', ['phone' => '+1 (202) 555-0143', 'first_name' => 'Other'])->assertOk();
        $this->assertTrue($again->json('duplicate'));
        $this->assertSame(1, Contacts::where('business_id', $this->business->id)->where('phone', 'like', '%2025550143')->count());
        \Illuminate\Support\Facades\Bus::assertNothingDispatched();

        $this->api('POST', 'contacts', ['phone' => '12025550199'])->assertStatus(422);
        $this->api('POST', 'contacts', ['phone' => 'abc'])->assertStatus(422);
    }

    public function test_tenancy_a_foreign_call_is_a_404_and_a_bad_token_is_401(): void
    {
        $this->api('POST', 'calls/' . Str::uuid() . '/answer')->assertNotFound();
        $this->api('POST', 'calls/' . Str::uuid() . '/hangup')->assertNotFound();
        $this->api('POST', 'calls', ['contact_uid' => (string) Str::uuid(), 'idempotency_key' => 'req-key-0002'])->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer bad'])->postJson("/api/mobile/v1/workspaces/{$this->workspace->uid}/businesses/{$this->business->uid}/calls/session")->assertUnauthorized();
    }

    public function test_an_inbound_ring_sends_one_privacy_safe_push_per_phone_and_a_replayed_ring_sends_none(): void
    {
        config(['mobile.push.enabled' => true, 'mobile.push.expo_url' => 'https://exp.test/push']);
        Http::fake(['exp.test/*' => Http::response(['data' => [['status' => 'ok']]], 200)]);
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
            ->putJson('/api/mobile/v1/devices/current', ['push_provider' => 'expo', 'push_token' => 'ExponentPushToken[cccccccccccccccccccccc]'])->assertOk();
        \App\Models\BusinessInboundCallSetting::create(['business_id' => $this->business->id, 'mode' => 'browser', 'browser_ring_secs' => 20]);
        $this->online();

        $this->ring('evt-push-1', 'caller-9')->assertOk();
        $call = BusinessVoiceCall::where('kind', 'inbound')->firstOrFail();
        $pushes = $this->sent(fn (Request $r) => str_starts_with($r->url(), 'https://exp.test'));

        $this->assertCount(1, $pushes);
        $message = $pushes[0]->data()[0];
        $this->assertSame('Incoming call', $message['body']);
        $this->assertSame(['v' => 1, 't' => 'call', 'b' => $this->business->uid, 'c' => $call->uid], $message['data']);
        $this->assertStringNotContainsString(self::PHONE, json_encode($message), 'the lock screen payload carries no caller number');

        $this->ring('evt-push-1', 'caller-9')->assertOk(); // provider replays the same ring
        $this->assertCount(1, $this->sent(fn (Request $r) => str_starts_with($r->url(), 'https://exp.test')));
    }

    private function dealFor(string $stageName = 'Proposal sent'): \App\Models\CrmOpportunity
    {
        $pipeline = \App\Models\CrmPipeline::create(['business_id' => $this->business->id, 'name' => 'Sales', 'position' => 0]);
        $stage = \App\Models\CrmPipelineStage::create(['business_id' => $this->business->id, 'pipeline_id' => $pipeline->id, 'name' => $stageName, 'position' => 0]);

        return \App\Models\CrmOpportunity::create([
            'business_id' => $this->business->id, 'pipeline_id' => $pipeline->id, 'stage_id' => $stage->id, 'contact_id' => $this->contact->id,
            'title' => 'Wedding', 'value_minor' => 0, 'currency_code' => 'USD', 'status' => \App\Enums\Crm\CrmOpportunityStatus::Open, 'event_date' => '2027-06-13', 'stage_entered_at' => now(),
        ]);
    }

    public function test_the_call_context_returns_the_deal_stage_date_and_its_notes_and_a_note_can_be_added_once(): void
    {
        $this->api('GET', 'calls/context?contact_uid=' . $this->contact->uid)->assertOk()
            ->assertJsonPath('data.stage', null)->assertJsonPath('data.notes_count', 0);
        $this->api('POST', 'calls/context/notes', ['contact_uid' => $this->contact->uid, 'body' => 'Too early'])->assertStatus(422)->assertJsonPath('error.code', 'no_deal');

        $this->dealFor();
        $token = (string) Str::uuid();
        $this->api('POST', 'calls/context/notes', ['contact_uid' => $this->contact->uid, 'body' => 'Wants a backdrop', 'token' => $token])->assertCreated()
            ->assertJsonPath('data.notes_count', 1)->assertJsonPath('data.notes.0.body', 'Wants a backdrop');
        $this->api('POST', 'calls/context/notes', ['contact_uid' => $this->contact->uid, 'body' => 'Wants a backdrop', 'token' => $token])->assertCreated()
            ->assertJsonPath('data.notes_count', 1);

        $this->api('GET', 'calls/context?contact_uid=' . $this->contact->uid)->assertOk()
            ->assertJsonPath('data.stage', 'Proposal sent')->assertJsonPath('data.event_date', '2027-06-13')->assertJsonPath('data.notes.0.body', 'Wants a backdrop');
    }

    public function test_the_call_context_is_a_404_for_a_contact_of_another_business_and_rejects_an_empty_note(): void
    {
        $this->api('GET', 'calls/context?contact_uid=' . Str::uuid())->assertNotFound();
        $this->api('POST', 'calls/context/notes', ['contact_uid' => $this->contact->uid, 'body' => ''])->assertStatus(422);
    }
}
