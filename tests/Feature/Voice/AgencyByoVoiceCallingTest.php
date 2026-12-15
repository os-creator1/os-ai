<?php

namespace Tests\Feature\Voice;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Enums\Messaging\BusinessMessagingNumberStatus;
use App\Models\AgencyProspectingChannel;
use App\Models\BusinessVoiceBrowserCredential;
use App\Models\BusinessVoiceCall;
use App\Models\ContactGroups;
use App\Models\Contacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AgencyOutreach\Concerns\BuildsAgencyByoChannels;
use Tests\Feature\Messaging\Concerns\CreatesMessagingFixtures;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/**
 * Outbound browser calling through an Agency's OWN Telnyx account. Telnyx is mocked end to end: no call is ever placed and
 * no real credential exists. The platform's own Telnyx settings are fully configured throughout, so any request that
 * wrongly used them (a silent fallback to MotionGrove-paid voice) is caught by the key / connection assertions.
 */
class AgencyByoVoiceCallingTest extends TestCase
{
    use BuildsAgencyByoChannels;
    use CreatesCustomerContextFixtures;
    use CreatesMessagingFixtures;
    use RefreshDatabase;

    private const PLATFORM_KEY = 'platform_key_fixture_never_for_agencies';
    private const AGENCY_KEY = 'agency_key_fixture_owned_by_agency';
    private const PLATFORM_CONN = 'platform_cc_conn';
    private const PLATFORM_WEBRTC = 'platform_webrtc_conn';
    private const BYO_CONN = 'byo_cc_conn_1';
    private const BYO_WEBRTC = 'byo_webrtc_conn_1';
    private const BYO_NUMBER = '+14155550142';
    private const PHONE = '14155552671';
    private const JWT = 'aaaa1111.bbbb2222.cccc3333';

    private $customer;
    private $business;
    private $workspace;
    private $contact;
    private AgencyProspectingChannel $channel;
    private int $legSeq = 0;
    private int $dialStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'messaging.voice.customer_calls.enabled' => true,
            'messaging.voice.browser.enabled' => true,
            'messaging.voice.browser.credential_connection_id' => self::PLATFORM_WEBRTC,
            'messaging.voice.connection_id' => self::PLATFORM_CONN,
            'messaging.voice.webhook_url' => 'https://app.example.test/webhooks/telnyx-voice',
            'services.telnyx.mode' => 'live',
            'services.telnyx.api_key' => self::PLATFORM_KEY,
            'services.telnyx.webhook_public_key' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())),
            // Voice webhook URLs must be https to be usable.
            'app.url' => 'https://app.example.test',
        ]);
        \Illuminate\Support\Facades\URL::forceScheme('https');

        [$this->customer, $this->business, $this->workspace] = $this->tenant(WorkspacePlanTier::Growth);
        \DB::table('businesses')->where('id', $this->business->id)->update(['status' => \App\Enums\Business\BusinessStatus::Active->value]);
        $this->business = $this->business->fresh();

        $group = ContactGroups::create(['customer_id' => $this->customer->user_id, 'name' => 'g', 'status' => true]);
        $this->contact = Contacts::create(['customer_id' => $this->customer->user_id, 'business_id' => $this->business->id, 'group_id' => $group->id, 'phone' => self::PHONE, 'status' => 'subscribe']);
        $this->authenticateAs($this->customer);

        $this->channel = $this->readyVoiceChannel($this->workspace);

        Http::fake(['api.telnyx.com/v2/*' => function (Request $r) {
            $url = $r->url();
            if (str_ends_with($url, '/telephony_credentials')) {
                return Http::response(['data' => ['id' => 'cred_byo_1', 'sip_username' => 'byocredabc', 'sip_password' => 'SECRET_SIP_PASSWORD']], 201);
            }
            if (str_ends_with($url, '/token')) {
                return Http::response(self::JWT, 201);
            }
            if (str_contains($url, '/actions/')) {
                return Http::response(['data' => ['result' => 'ok']], 200);
            }
            if (str_ends_with($url, '/calls')) {
                if ($this->dialStatus !== 200) {
                    return Http::response(['errors' => [['code' => '10010', 'detail' => 'Bearer ' . self::AGENCY_KEY . ' invalid']]], $this->dialStatus);
                }
                $this->legSeq++;

                return Http::response(['data' => ['call_control_id' => (str_starts_with((string) $r['to'], 'sip:') ? 'agent-' : 'contact-') . $this->legSeq]], 200);
            }

            return Http::response([], 404);
        }]);
    }

    /** A connected Telnyx channel with every voice step verified and voice turned on. */
    private function readyVoiceChannel($workspace, array $o = []): AgencyProspectingChannel
    {
        $channel = $this->byoChannel($workspace, ['key' => $o['key'] ?? self::AGENCY_KEY]);
        $channel->forceFill([
            'voice_enabled' => true,
            'voice_connection_id' => $o['conn'] ?? self::BYO_CONN,
            'voice_webrtc_connection_id' => $o['webrtc'] ?? self::BYO_WEBRTC,
            'voice_number' => $o['number'] ?? self::BYO_NUMBER,
            'voice_connection_verified_at' => now(),
            'voice_webrtc_verified_at' => now(),
            'voice_number_verified_at' => now(),
        ])->save();

        return $channel->fresh();
    }

    private function url(string $name, array $extra = []): string
    {
        return route('customer.workspaces.businesses.calls.' . $name, [$this->workspace->uid, $this->business->uid, ...$extra]);
    }

    private function placeBrowser(string $key = 'req-key-0001', array $extra = [])
    {
        return $this->postJson($this->url('store'), ['contact_uid' => $this->contact->uid, 'idempotency_key' => $key, 'channel' => 'browser'] + $extra);
    }

    /** @return list<Request> */
    private function sent(callable $filter): array
    {
        return array_values(array_filter(array_map(fn ($pair) => $pair[0], Http::recorded()->all()), $filter));
    }

    private function agentDial(): Request
    {
        return $this->sent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/calls') && str_starts_with((string) $r['to'], 'sip:'))[0];
    }

    private function byoWebhook(AgencyProspectingChannel $channel, string $eventId, string $type, string $callId, ?string $clientState = null, ?string $secret = null, ?string $token = null)
    {
        $payload = ['call_control_id' => $callId] + ($clientState !== null ? ['client_state' => $clientState] : []);
        $body = json_encode(['data' => ['id' => $eventId, 'event_type' => $type, 'occurred_at' => now()->toIso8601String(), 'payload' => $payload]]);
        $ts = (string) time();
        $sig = base64_encode(sodium_crypto_sign_detached($ts . '|' . $body, $secret ?? $this->byoSecretKeys[(int) $channel->id]));

        return $this->call('POST', route('voice.webhooks.agency_telnyx', [
            $channel->uid, $token ?? \App\Library\AgencyProspecting\AgencyProspectingWebhookToken::forChannel($channel->uid),
        ]), [], [], [], [
            'HTTP_TELNYX_SIGNATURE_ED25519' => $sig, 'HTTP_TELNYX_TIMESTAMP' => $ts, 'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    private function assertNoPlatformCredentialUsed(): void
    {
        $this->assertSame([], $this->sent(fn (Request $r) => $r->hasHeader('Authorization') && str_contains($r->header('Authorization')[0], self::PLATFORM_KEY)));
        $this->assertSame([], $this->sent(fn (Request $r) => in_array($r['connection_id'] ?? null, [self::PLATFORM_CONN, self::PLATFORM_WEBRTC], true)));
    }

    // ------------------------------------------------------------------ calls ARRIVING on the agency's own number

    private function inboundSetup(string $mode = 'browser'): void
    {
        config(['messaging.voice.inbound.enabled' => true]);
        \App\Models\BusinessInboundCallSetting::query()->updateOrCreate(['business_id' => $this->business->id], ['mode' => $mode, 'browser_ring_secs' => 45]);
        $this->postJson($this->url('browser-session'))->assertOk(); // the signed-in phone's credential on the agency's account
        BusinessVoiceBrowserCredential::query()->update(['presence_at' => now()]); // and it is online
    }

    private function inboundEvent(AgencyProspectingChannel $channel, string $eventId, string $type, string $callId, array $extra = [], ?string $token = null)
    {
        $payload = ['call_control_id' => $callId] + $extra;
        $body = json_encode(['data' => ['id' => $eventId, 'event_type' => $type, 'occurred_at' => now()->toIso8601String(), 'payload' => $payload]]);
        $ts = (string) time();
        $sig = base64_encode(sodium_crypto_sign_detached($ts . '|' . $body, $this->byoSecretKeys[(int) $channel->id]));

        return $this->call('POST', route('voice.webhooks.agency_telnyx', [$channel->uid, $token ?? \App\Library\AgencyProspecting\AgencyProspectingWebhookToken::forChannel($channel->uid)]), [], [], [], [
            'HTTP_TELNYX_SIGNATURE_ED25519' => $sig, 'HTTP_TELNYX_TIMESTAMP' => $ts, 'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    private function incoming(string $to = self::BYO_NUMBER, string $id = 'evt-in-1', string $leg = 'caller-1')
    {
        return $this->inboundEvent($this->channel, $id, 'call.initiated', $leg, ['direction' => 'incoming', 'to' => $to, 'from' => '+14155552671', 'connection_id' => self::BYO_CONN]);
    }

    public function test_a_call_to_the_agencys_own_number_rings_the_signed_in_phone_on_the_agencys_account(): void
    {
        $this->inboundSetup();
        $this->incoming()->assertOk()->assertJson(['status' => 'applied']);

        $call = BusinessVoiceCall::query()->where('kind', 'inbound')->firstOrFail();
        $this->assertSame((int) $this->channel->id, (int) $call->agency_prospecting_channel_id);
        $this->assertSame((int) $this->business->id, (int) $call->business_id);
        $this->assertSame(64, strlen((string) $call->transport_account_hash));
        // The stored caller is the EXTERNAL caller, never the agency's own number the provider routed the call through.
        $this->assertSame('14155552671', ltrim((string) $call->caller_number, '+'));
        $this->assertNotSame(ltrim(self::BYO_NUMBER, '+'), ltrim((string) $call->caller_number, '+'));
        $leg = $call->legs()->firstOrFail();
        $this->assertSame('ringing', $leg->status);
        $this->assertNotNull($leg->call_control_id);

        $dial = $this->agentDial();
        $this->assertSame(self::BYO_CONN, $dial['connection_id']);
        $this->assertSame(45, (int) $dial['timeout_secs']);
        $this->assertSame('Bearer ' . self::AGENCY_KEY, $dial->header('Authorization')[0]);
        $this->assertNoPlatformCredentialUsed();
    }

    public function test_answering_an_agency_inbound_call_bridges_it_with_the_agencys_key_only(): void
    {
        $this->inboundSetup();
        $this->incoming()->assertOk();
        $call = BusinessVoiceCall::query()->where('kind', 'inbound')->firstOrFail();
        $leg = $call->legs()->firstOrFail();

        $this->assertTrue(app(\App\Library\Voice\Inbound\InboundCallRouter::class)->claim($call, (int) $leg->user_id)['ok']);
        $this->inboundEvent($this->channel, 'evt-ans', 'call.answered', (string) $leg->call_control_id, ['client_state' => base64_encode('x')])->assertOk();

        $actions = $this->sent(fn (Request $r) => str_contains($r->url(), '/actions/'));
        $this->assertNotEmpty(array_filter($actions, fn ($r) => str_ends_with($r->url(), '/answer')));
        $this->assertNotEmpty(array_filter($actions, fn ($r) => str_ends_with($r->url(), '/bridge')));
        foreach ($actions as $r) {
            $this->assertSame('Bearer ' . self::AGENCY_KEY, $r->header('Authorization')[0]);
        }
        $this->assertNoPlatformCredentialUsed();
    }

    public function test_a_call_to_some_other_number_or_with_inbound_off_is_never_routed(): void
    {
        $this->inboundSetup();
        $this->incoming('+14155559999', 'evt-x1', 'caller-x1')->assertOk();
        $this->assertSame(0, BusinessVoiceCall::query()->where('kind', 'inbound')->count());

        \App\Models\BusinessInboundCallSetting::query()->where('business_id', $this->business->id)->update(['mode' => 'off']);
        $this->incoming(self::BYO_NUMBER, 'evt-x2', 'caller-x2')->assertOk();
        $this->assertSame(0, BusinessVoiceCall::query()->where('kind', 'inbound')->count());
        $reject = $this->sent(fn (Request $r) => str_ends_with($r->url(), '/actions/reject'));
        $this->assertCount(1, $reject);
        $this->assertSame('Bearer ' . self::AGENCY_KEY, $reject[0]->header('Authorization')[0]);
    }

    public function test_a_claim_gives_the_phone_a_bounded_time_and_a_call_whose_audio_never_connects_is_ended_and_both_legs_released(): void
    {
        $this->inboundSetup();
        $this->incoming()->assertOk();
        $call = BusinessVoiceCall::query()->where('kind', 'inbound')->firstOrFail();
        $leg = $call->legs()->firstOrFail();
        $router = app(\App\Library\Voice\Inbound\InboundCallRouter::class);

        $this->assertTrue($router->claim($call, (int) $leg->user_id)['ok']);
        $deadline = $call->fresh()->ring_deadline_at;
        $this->assertTrue($deadline->between(now()->addSeconds(20), now()->addSeconds(30)), 'the answer window is about 25s from the claim, not the ring window');

        // The phone never brought its audio up (no call.answered): the sweeper ends it with a distinct, recorded reason.
        \Illuminate\Support\Facades\Http::fake(['api.telnyx.com/v2/*' => \Illuminate\Support\Facades\Http::response(['data' => ['result' => 'ok']], 200)]);
        $this->travel(2)->minutes();
        $this->assertGreaterThan(0, $router->expireStale());
        $fresh = $call->fresh();
        $this->assertSame('answer_timeout', $fresh->failure_code);
        $this->assertSame(\App\Models\BusinessVoiceCall::STATUS_ENDED, $fresh->status);
        $hangups = $this->sent(fn (Request $r) => str_ends_with($r->url(), '/actions/hangup'));
        $this->assertNotEmpty($hangups, 'the caller leg and the claimed leg are both released');
        foreach ($hangups as $r) {
            $this->assertSame('Bearer ' . self::AGENCY_KEY, $r->header('Authorization')[0]);
        }
    }

    public function test_with_no_saved_choice_an_agency_number_rings_the_app_by_default(): void
    {
        $this->inboundSetup();
        \App\Models\BusinessInboundCallSetting::query()->delete();
        $this->incoming()->assertOk()->assertJson(['status' => 'applied']);
        $this->assertSame(45, (int) $this->agentDial()['timeout_secs']);
    }

    public function test_the_platform_webhook_never_routes_a_call_to_an_agency_number(): void
    {
        $this->inboundSetup();
        config(['messaging.voice.inbound.enabled' => true]);
        $this->assertNull(app(\App\Library\Voice\Inbound\InboundCallRouter::class)->apply('evt-p', 'call.initiated', 'caller-p', ['direction' => 'incoming', 'to' => self::BYO_NUMBER, 'from' => '+14155552671']));
        $this->assertSame(0, BusinessVoiceCall::query()->where('kind', 'inbound')->count());
    }

    public function test_an_event_arriving_on_another_agencys_webhook_cannot_touch_this_inbound_call(): void
    {
        $this->inboundSetup();
        $this->incoming()->assertOk();
        $call = BusinessVoiceCall::query()->where('kind', 'inbound')->firstOrFail();

        [, , $otherWs] = $this->tenant(WorkspacePlanTier::Growth);
        $other = $this->readyVoiceChannel($otherWs, ['key' => 'other-agency-key', 'conn' => 'other_conn', 'number' => '+14155550999']);
        $this->inboundEvent($other, 'evt-hang', 'call.hangup', 'caller-1')->assertOk();

        $this->assertSame(\App\Models\BusinessVoiceCall::STATUS_INITIATED, $call->fresh()->status);
    }

    public function test_an_agency_inbound_call_that_nobody_answers_is_missed_and_the_caller_released_with_the_agencys_key(): void
    {
        $this->inboundSetup();
        $this->incoming()->assertOk();
        $call = BusinessVoiceCall::query()->where('kind', 'inbound')->firstOrFail();
        $leg = $call->legs()->firstOrFail();
        $this->inboundEvent($this->channel, 'evt-nohang', 'call.hangup', (string) $leg->call_control_id)->assertOk();

        $this->assertSame('missed', $call->fresh()->outcome);
        $reject = $this->sent(fn (Request $r) => str_ends_with($r->url(), '/actions/reject'));
        $this->assertNotEmpty($reject);
        foreach ($reject as $r) {
            $this->assertSame('Bearer ' . self::AGENCY_KEY, $r->header('Authorization')[0]);
        }
    }

    // ------------------------------------------------------------------ the happy path, on the agency's account

    public function test_a_byo_browser_call_uses_the_agencys_key_voice_connection_webrtc_connection_and_number(): void
    {
        $session = $this->postJson($this->url('browser-session'))->assertOk();
        $this->assertSame(self::JWT, $session->json('data.login_token'));
        $this->assertStringNotContainsString(self::AGENCY_KEY, $session->getContent());
        $this->assertStringNotContainsString('SECRET_SIP_PASSWORD', $session->getContent());

        $cred = $this->sent(fn (Request $r) => str_ends_with($r->url(), '/telephony_credentials'))[0];
        $this->assertSame(self::BYO_WEBRTC, $cred['connection_id']);
        $this->assertSame('Bearer ' . self::AGENCY_KEY, $cred->header('Authorization')[0]);
        $this->assertSame((int) $this->channel->id, (int) BusinessVoiceBrowserCredential::firstOrFail()->agency_prospecting_channel_id);

        $response = $this->placeBrowser()->assertStatus(202)->assertJsonPath('data.audio.browser', true);
        $this->assertStringNotContainsString(self::AGENCY_KEY, $response->getContent());

        $dial = $this->agentDial();
        $this->assertSame(self::BYO_CONN, $dial['connection_id']);
        $this->assertSame(self::BYO_NUMBER, $dial['from']);
        $this->assertSame('Bearer ' . self::AGENCY_KEY, $dial->header('Authorization')[0]);
        $this->assertSame(route('voice.webhooks.agency_telnyx', [$this->channel->uid, \App\Library\AgencyProspecting\AgencyProspectingWebhookToken::forChannel($this->channel->uid)]), $dial['webhook_url']);

        $call = BusinessVoiceCall::firstOrFail();
        $this->assertSame((int) $this->channel->id, (int) $call->agency_prospecting_channel_id);
        $this->assertNull($call->business_messaging_number_id);
        $this->assertNoPlatformCredentialUsed();
    }

    public function test_signed_agency_webhooks_drive_dial_bridge_status_and_hangup_on_the_agencys_account(): void
    {
        $this->postJson($this->url('browser-session'))->assertOk();
        $this->placeBrowser()->assertStatus(202);
        $call = BusinessVoiceCall::firstOrFail();
        $state = $this->agentDial()['client_state'];

        $this->byoWebhook($this->channel, 'ev-1', 'call.answered', 'agent-1', $state)->assertOk();
        $contactDial = $this->sent(fn (Request $r) => str_ends_with($r->url(), '/calls') && str_starts_with((string) $r['to'], '+'))[0];
        $this->assertSame(self::BYO_CONN, $contactDial['connection_id']);
        $this->assertSame(self::BYO_NUMBER, $contactDial['from']);
        $this->assertSame('Bearer ' . self::AGENCY_KEY, $contactDial->header('Authorization')[0]);

        $this->byoWebhook($this->channel, 'ev-2', 'call.answered', 'contact-2', $state)->assertOk();
        $bridge = $this->sent(fn (Request $r) => str_ends_with($r->url(), '/calls/agent-1/actions/bridge'));
        $this->assertCount(1, $bridge);
        $this->assertSame('Bearer ' . self::AGENCY_KEY, $bridge[0]->header('Authorization')[0]);
        $this->assertSame('answered', $call->fresh()->status);

        $this->postJson($this->url('hangup', [$call->uid]))->assertOk()->assertJsonPath('data.status', 'ended');
        $hangups = $this->sent(fn (Request $r) => str_ends_with($r->url(), '/actions/hangup'));
        $this->assertNotEmpty($hangups);
        foreach ($hangups as $request) {
            $this->assertSame('Bearer ' . self::AGENCY_KEY, $request->header('Authorization')[0]);
        }

        $this->assertNotNull($this->channel->fresh()->voice_webhook_verified_at);
        $this->assertNoPlatformCredentialUsed();
    }

    public function test_a_replayed_agency_event_is_applied_once(): void
    {
        $this->postJson($this->url('browser-session'))->assertOk();
        $this->placeBrowser()->assertStatus(202);
        $state = $this->agentDial()['client_state'];

        $this->byoWebhook($this->channel, 'ev-dup', 'call.answered', 'agent-1', $state)->assertOk();
        $this->byoWebhook($this->channel, 'ev-dup', 'call.answered', 'agent-1', $state)->assertOk()->assertJsonPath('status', 'duplicate');

        $this->assertCount(1, $this->sent(fn (Request $r) => str_ends_with($r->url(), '/calls') && str_starts_with((string) $r['to'], '+')));
    }

    public function test_switching_the_webrtc_connection_never_reuses_a_credential_from_the_old_one(): void
    {
        $this->postJson($this->url('browser-session'))->assertOk();
        $old = BusinessVoiceBrowserCredential::firstOrFail();
        $this->assertSame(self::BYO_WEBRTC, $old->webrtc_connection_id);

        // Connection A -> B, bypassing the setup screen's own purge: the binding alone must protect the session.
        $this->channel->forceFill(['voice_webrtc_connection_id' => 'byo_webrtc_conn_B'])->save();

        // The stale credential is not accepted for dialling the browser...
        $this->placeBrowser('req-key-0003')->assertStatus(409)->assertJsonPath('error.code', 'browser_session_required');
        $this->assertSame([], $this->sent(fn (Request $r) => str_ends_with($r->url(), '/calls')));

        // ...and a new session mints a fresh credential on B (the old Telnyx credential is not reused).
        $this->postJson($this->url('browser-session'))->assertOk();
        $creds = $this->sent(fn (Request $r) => str_ends_with($r->url(), '/telephony_credentials'));
        $this->assertCount(2, $creds);
        $this->assertSame('byo_webrtc_conn_B', $creds[1]['connection_id']);
        $row = BusinessVoiceBrowserCredential::firstOrFail();
        $this->assertSame('byo_webrtc_conn_B', $row->webrtc_connection_id);
        $this->assertSame(1, BusinessVoiceBrowserCredential::count());

        $this->placeBrowser('req-key-0004')->assertStatus(202);
        $this->assertSame(self::BYO_CONN, $this->agentDial()['connection_id']);
    }


    public function test_transport_reverified_between_resolution_and_lock_cannot_change_the_dialled_account_or_pin(): void
    {
        $this->postJson($this->url('browser-session'))->assertOk();
        $changed = false;
        $channelId = (int) $this->channel->id;

        // Simulate an administrator replacing and re-verifying the account's voice settings
        // after resolveFor() and before the lock. The credential lookup is in that window.
        \Illuminate\Support\Facades\DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$changed, $channelId): void {
            if ($changed || ! str_contains($query->sql, 'business_voice_browser_credentials')) {
                return;
            }
            $changed = true;
            \Illuminate\Support\Facades\DB::table('agency_prospecting_channels')->where('id', $channelId)->update([
                'voice_connection_id' => 'new_verified_connection',
                'voice_connection_verified_at' => now(),
                'voice_number' => '+14155550199',
                'voice_number_key' => '14155550199',
                'voice_number_verified_at' => now(),
            ]);
        });

        $this->placeBrowser('req-race-transport')->assertStatus(409)->assertJsonPath('error.code', 'byo_voice_unavailable');
        $this->assertTrue($changed, 'the transport changed in the intended window');
        $this->assertSame(0, BusinessVoiceCall::count());
        $this->assertSame([], $this->sent(fn (Request $r) => str_ends_with($r->url(), '/calls')));
    }

    public function test_two_tabs_on_different_transports_never_refresh_each_others_presence(): void
    {
        config(['messaging.voice.inbound.enabled' => true]);
        // Laravel's unnamed throttle:N,M keys on the user alone, so every throttled voice route shares one counter. The
        // production limits stay as they are; the test just clears the counter between its steps (it is not a rate-limit test).
        $beat = function (?string $id) {
            \Illuminate\Support\Facades\Cache::flush();

            return $this->postJson($this->url('presence'), $id === null ? [] : ['session_id' => $id]);
        };
        $start = function (): string {
            \Illuminate\Support\Facades\Cache::flush();

            return $this->postJson($this->url('browser-session'))->assertOk()->json('data.session_id');
        };
        $freshPlatform = fn () => BusinessVoiceBrowserCredential::query()->where('agency_prospecting_channel_id', 0)->whereNotNull('presence_at')->count();
        $freshByo = fn () => BusinessVoiceBrowserCredential::query()->where('agency_prospecting_channel_id', $this->channel->id)->whereNotNull('presence_at')->count();

        // Tab 1 signs into the platform account (voice off) and is available for inbound.
        $this->channel->forceFill(['voice_enabled' => false])->save();
        $tab1 = $start();
        $beat($tab1)->assertOk();
        $this->assertSame(1, $freshPlatform());

        // The agency's account is selected; tab 2 signs into it. The platform credential's presence is withdrawn at once.
        $this->channel->forceFill(['voice_enabled' => true])->save();
        $tab2 = $start();
        $this->assertSame(0, $freshPlatform(), 'A platform credential must not stay "online" while another tab is on the agency account.');
        $beat($tab2)->assertOk();
        $this->assertSame(1, $freshByo());

        // Tab 1 is still on the platform account: it is told to reconnect and refreshes NOTHING (not its own, not tab 2's).
        $beat($tab1)->assertStatus(409)->assertJsonPath('error.code', 'browser_session_required');
        $this->assertSame(0, $freshPlatform());

        // Voice is turned off again: tab 2 (agency account) is now the stale one; tab 1 is legitimately current again.
        $this->channel->forceFill(['voice_enabled' => false])->save();
        $beat($tab2)->assertStatus(409)->assertJsonPath('error.code', 'browser_session_required');
        $beat($tab1)->assertOk();
        $this->assertSame(1, $freshPlatform());

        // Tab 2 reconnects on the platform account: the agency credential's presence is withdrawn, both credentials kept.
        $tab2b = $start();
        $beat($tab2b)->assertOk();
        $this->assertSame(1, $freshPlatform());
        $this->assertSame(0, $freshByo());
        $this->assertSame(2, BusinessVoiceBrowserCredential::count(), 'Both credentials are kept; neither is deleted by switching.');

        // A heartbeat that does not prove a session is refused, whatever else is true.
        $beat(null)->assertStatus(409);
        $beat('')->assertStatus(409);
        $beat('forged.token')->assertStatus(409);
        $beat(substr($tab1, 0, -2) . 'zz')->assertStatus(409);
    }

    public function test_two_heartbeats_in_the_same_second_are_both_accepted(): void
    {
        config(['messaging.voice.inbound.enabled' => true]);
        $this->channel->forceFill(['voice_enabled' => false])->save();
        $id = $this->postJson($this->url('browser-session'))->assertOk()->json('data.session_id');

        $this->travelTo(now()->startOfSecond());
        \Illuminate\Support\Facades\Cache::flush();
        $this->postJson($this->url('presence'), ['session_id' => $id])->assertOk();
        \Illuminate\Support\Facades\Cache::flush();
        $this->postJson($this->url('presence'), ['session_id' => $id])->assertOk(); // identical timestamp: not a stale session
        $this->travelBack();
    }

    public function test_a_session_id_works_only_for_its_own_user_business_and_credential(): void
    {
        $id = $this->postJson($this->url('browser-session'))->assertOk()->json('data.session_id');
        $credential = BusinessVoiceBrowserCredential::firstOrFail();

        $this->assertSame($credential->id, \App\Library\Voice\BrowserSessionToken::resolve($id, $this->business, (int) $this->customer->user_id)?->id);
        $this->assertNull(\App\Library\Voice\BrowserSessionToken::resolve($id, $this->business, (int) $this->customer->user_id + 1), 'another user');

        ['business' => $otherBusiness] = $this->createIndependentWorkspaceBusiness();
        $this->assertNull(\App\Library\Voice\BrowserSessionToken::resolve($id, $otherBusiness, (int) $this->customer->user_id), 'another Business');

        // A rotated / deleted credential no longer resolves.
        $credential->delete();
        $this->assertNull(\App\Library\Voice\BrowserSessionToken::resolve($id, $this->business, (int) $this->customer->user_id));
    }

    // ------------------------------------------------------------------ in-flight calls keep the transport they were placed on

    private function placeAndRingBrowser(): array
    {
        $this->postJson($this->url('browser-session'))->assertOk();
        $this->placeBrowser()->assertStatus(202);
        $call = BusinessVoiceCall::firstOrFail();
        $this->assertSame(64, strlen((string) $call->transport_config_hash));
        $this->assertSame(64, strlen((string) $call->transport_account_hash));

        return [$call, $this->agentDial()['client_state']];
    }

    private function contactDials(): array
    {
        return $this->sent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/calls') && str_starts_with((string) $r['to'], '+'));
    }

    public function test_a_call_whose_voice_connection_changes_while_ringing_never_dials_the_contact_but_is_cleaned_up_safely(): void
    {
        [$call, $state] = $this->placeAndRingBrowser();

        $this->channel->forceFill(['voice_connection_id' => 'changed_cc_not_verified'])->save();
        $this->byoWebhook($this->channel, 'ev-c1', 'call.answered', 'agent-1', $state)->assertOk();

        $this->assertSame([], $this->contactDials(), 'the contact was not dialled through the unverified connection');
        $fresh = $call->fresh();
        $this->assertSame('failed', $fresh->status);
        $this->assertSame('transport_changed', $fresh->failure_code);

        // The browser leg that already exists is still hung up, on the same account.
        $hangups = $this->sent(fn (Request $r) => str_ends_with($r->url(), '/calls/agent-1/actions/hangup'));
        $this->assertCount(1, $hangups);
        $this->assertSame('Bearer ' . self::AGENCY_KEY, $hangups[0]->header('Authorization')[0]);
        $this->assertNoPlatformCredentialUsed();
    }

    public function test_a_call_whose_caller_number_changes_while_ringing_never_dials_the_contact(): void
    {
        [$call, $state] = $this->placeAndRingBrowser();

        $this->channel->forceFill(['voice_number' => '+14155550177'])->save();
        $this->byoWebhook($this->channel, 'ev-n1', 'call.answered', 'agent-1', $state)->assertOk();

        $this->assertSame([], $this->contactDials());
        $this->assertSame('transport_changed', $call->fresh()->failure_code);
    }

    public function test_a_call_whose_account_changes_while_ringing_sends_no_command_with_the_new_key(): void
    {
        [$call, $state] = $this->placeAndRingBrowser();
        $before = count(Http::recorded());

        \App\Models\SendingServer::query()->whereKey($this->channel->sending_server_id)
            ->update(['api_key' => \App\Library\Security\SealedSecret::seal('a-different-account-key')]);
        $this->byoWebhook($this->channel, 'ev-a1', 'call.answered', 'agent-1', $state)->assertOk();

        $this->assertCount($before, Http::recorded(), 'no dial and no hangup was sent with the replacement account\'s key');
        $this->assertSame('transport_changed', $call->fresh()->failure_code);
        $this->assertSame([], $this->sent(fn (Request $r) => str_contains(json_encode($r->header('Authorization')), 'a-different-account-key')));
    }

    public function test_an_unchanged_configuration_still_dials_bridges_and_hangs_up_and_a_connection_change_after_dialling_does_not_block_cleanup(): void
    {
        [$call, $state] = $this->placeAndRingBrowser();
        $this->byoWebhook($this->channel, 'ev-u1', 'call.answered', 'agent-1', $state)->assertOk();
        $this->assertCount(1, $this->contactDials());
        $this->byoWebhook($this->channel, 'ev-u2', 'call.answered', 'contact-2', $state)->assertOk();
        $this->assertCount(1, $this->sent(fn (Request $r) => str_ends_with($r->url(), '/calls/agent-1/actions/bridge')));

        // Settings change mid-call: the existing legs can still be hung up from the CRM (same account).
        $this->channel->forceFill(['voice_connection_id' => 'changed_after_dial'])->save();
        $this->postJson($this->url('hangup', [$call->uid]))->assertOk()->assertJsonPath('data.status', 'ended');
        $hangups = $this->sent(fn (Request $r) => str_ends_with($r->url(), '/actions/hangup'));
        $this->assertNotEmpty($hangups);
        foreach ($hangups as $request) {
            $this->assertSame('Bearer ' . self::AGENCY_KEY, $request->header('Authorization')[0]);
        }
    }

    public function test_byo_calling_is_unaffected_by_a_stale_platform_credential(): void
    {
        BusinessVoiceBrowserCredential::create([
            'business_id' => $this->business->id, 'user_id' => $this->customer->user_id, 'agency_prospecting_channel_id' => 0,
            'telnyx_credential_id' => 'old_platform', 'sip_username' => 'oldplatform', 'expires_at' => now()->addDays(5), 'presence_at' => now(),
        ]);

        // No BYO session yet: the platform credential must not let the agency call ring a platform SIP user.
        $this->placeBrowser('req-key-0005')->assertStatus(409)->assertJsonPath('error.code', 'browser_session_required');
        $this->postJson($this->url('browser-session'))->assertOk();
        $this->placeBrowser('req-key-0006')->assertStatus(202);
        $this->assertSame('sip:byocredabc@' . config('messaging.voice.browser.sip_domain'), $this->agentDial()['to']);
    }

    // ------------------------------------------------------------------ tenant isolation

    public function test_a_foreign_agencys_signed_event_cannot_touch_this_agencys_call(): void
    {
        $this->postJson($this->url('browser-session'))->assertOk();
        $this->placeBrowser()->assertStatus(202);
        $call = BusinessVoiceCall::firstOrFail();
        $state = $this->agentDial()['client_state'];

        ['customer' => $otherCustomer, 'workspace' => $otherWorkspace] = $this->createIndependentWorkspaceBusiness();
        $foreign = $this->readyVoiceChannel($otherWorkspace, ['key' => 'foreign_agency_key', 'conn' => 'foreign_cc', 'webrtc' => 'foreign_wr', 'number' => '+14155550199']);

        // Validly signed by the OTHER agency, naming this call's leg id AND its secret client_state: still not applied.
        $before = count(Http::recorded());
        $this->byoWebhook($foreign, 'ev-x', 'call.answered', 'agent-1', $state)->assertOk()->assertJsonPath('status', 'ignored');
        $this->byoWebhook($foreign, 'ev-y', 'call.hangup', 'agent-1')->assertOk();
        $this->assertCount($before, Http::recorded(), 'No Telnyx command may follow a foreign event.');
        $this->assertSame('requested', $call->fresh()->status);

        // This agency's channel URL with the other agency's signature is rejected outright.
        $this->byoWebhook($this->channel, 'ev-z', 'call.answered', 'agent-1', $state, $this->byoSecretKeys[(int) $foreign->id])->assertStatus(403);
        $this->assertSame('requested', $call->fresh()->status);
    }

    public function test_the_platform_webhook_never_applies_an_agency_call(): void
    {
        $pair = sodium_crypto_sign_keypair();
        config(['services.telnyx.webhook_public_key' => base64_encode(sodium_crypto_sign_publickey($pair))]);
        $this->postJson($this->url('browser-session'))->assertOk();
        $this->placeBrowser()->assertStatus(202);
        $call = BusinessVoiceCall::firstOrFail();
        $state = $this->agentDial()['client_state'];

        $body = json_encode(['data' => ['id' => 'ev-p', 'event_type' => 'call.answered', 'occurred_at' => now()->toIso8601String(), 'payload' => ['call_control_id' => 'agent-1', 'client_state' => $state]]]);
        $ts = (string) time();
        $this->call('POST', route('webhooks.telnyx_voice'), [], [], [], [
            'HTTP_TELNYX_SIGNATURE_ED25519' => base64_encode(sodium_crypto_sign_detached($ts . '|' . $body, sodium_crypto_sign_secretkey($pair))),
            'HTTP_TELNYX_TIMESTAMP' => $ts, 'CONTENT_TYPE' => 'application/json',
        ], $body)->assertOk();

        $this->assertSame('requested', $call->fresh()->status);
    }

    public function test_the_agency_webhook_rejects_a_wrong_token_unknown_uid_and_bad_signature(): void
    {
        $this->byoWebhook($this->channel, 'e1', 'call.answered', 'agent-1', null, null, 'wrong-token')->assertNotFound();
        $this->assertSame(404, $this->call('POST', route('voice.webhooks.agency_telnyx', ['nope', \App\Library\AgencyProspecting\AgencyProspectingWebhookToken::forChannel('nope')]))->getStatusCode());
        $this->byoWebhook($this->channel, 'e2', 'call.answered', 'agent-1', null, sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))->assertStatus(403);
    }

    public function test_a_calling_number_token_from_another_business_is_refused(): void
    {
        $this->postJson($this->url('browser-session'))->assertOk();

        $this->placeBrowser('req-key-0002', ['from' => str_repeat('a', 32)])->assertStatus(422)->assertJsonPath('error.code', 'number_not_available');
        $this->assertSame(0, BusinessVoiceCall::count());
    }

    // ------------------------------------------------------------------ never a silent fallback

    /** @dataProvider blockedStates */
    public function test_an_unusable_byo_connection_blocks_calling_with_an_actionable_error_and_no_fallback(string $state): void
    {
        $this->postJson($this->url('browser-session'))->assertOk();
        Http::fake(); // from here, any Telnyx request at all is a failure of the block
        $sentBefore = count(Http::recorded());
        match ($state) {
            'unverified_number' => $this->channel->forceFill(['voice_number_verified_at' => null])->save(),
            'unverified_voice_connection' => $this->channel->forceFill(['voice_connection_verified_at' => null])->save(),
            'unverified_webrtc' => $this->channel->forceFill(['voice_webrtc_verified_at' => null])->save(),
            'no_webhook_key' => $this->channel->forceFill(['webhook_public_key' => null])->save(),
            'voice_off_by_error' => $this->channel->forceFill(['voice_last_error_code' => 'x'])->save(),
            'disconnected' => $this->channel->forceFill(['status' => AgencyProspectingChannel::STATUS_DISCONNECTED])->save(),
            'account_unverified' => $this->channel->forceFill(['credentials_verified_at' => null])->save(),
        };

        $response = $this->placeBrowser()->assertStatus(409)->assertJsonPath('error.code', 'byo_voice_unavailable');
        $this->assertStringNotContainsString(self::AGENCY_KEY, $response->getContent());
        $this->assertNotSame('', (string) $response->json('error.message'));
        $this->postJson($this->url('browser-session'))->assertStatus(409)->assertJsonPath('error.code', 'byo_voice_unavailable');

        $this->assertCount($sentBefore, Http::recorded(), 'A blocked BYO call must send nothing to Telnyx, platform or agency.');
        $this->assertSame(0, BusinessVoiceCall::count());
    }

    public static function blockedStates(): array
    {
        return [
            'unverified number' => ['unverified_number'], 'unverified voice connection' => ['unverified_voice_connection'],
            'unverified webrtc connection' => ['unverified_webrtc'], 'no webhook key' => ['no_webhook_key'],
            'telnyx error recorded' => ['voice_off_by_error'], 'disconnected' => ['disconnected'], 'account unverified' => ['account_unverified'],
        ];
    }

    public function test_the_missing_step_is_named_in_the_error(): void
    {
        $this->channel->forceFill(['voice_webrtc_connection_id' => null, 'voice_webrtc_verified_at' => null])->save();

        $this->placeBrowser()->assertStatus(409)
            ->assertJsonPath('error.code', 'byo_voice_unavailable')
            ->assertJsonFragment(['message' => 'Voice setup for your Telnyx account is incomplete. Missing or unverified: WebRTC (browser) credential connection. Finish it in Phone & Messaging channels.']);
    }

    // ------------------------------------------------------------------ the two modes stay separate

    public function test_numbers_offer_only_the_agencys_verified_voice_number_and_nothing_when_it_is_unusable(): void
    {
        $this->getJson($this->url('numbers'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.primary', true);

        $this->channel->forceFill(['voice_number_verified_at' => null])->save();
        $this->getJson($this->url('numbers'))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_with_voice_off_the_business_uses_platform_managed_calling_unchanged(): void
    {
        $this->channel->forceFill(['voice_enabled' => false])->save();
        $number = $this->attachNumber($this->attachIdentity($this->business), $this->uniqueNumber(), true, BusinessMessagingNumberStatus::Active, 'num_ref_1');
        \DB::table('business_messaging_numbers')->where('id', $number->id)->update([
            'number_type' => 'local', 'voice_connection_id' => self::PLATFORM_CONN, 'voice_assigned_at' => now(),
        ]);

        $this->postJson($this->url('browser-session'))->assertOk();
        $this->assertSame(self::PLATFORM_WEBRTC, $this->sent(fn (Request $r) => str_ends_with($r->url(), '/telephony_credentials'))[0]['connection_id']);
        $this->assertSame(0, (int) BusinessVoiceBrowserCredential::firstOrFail()->agency_prospecting_channel_id);

        $this->placeBrowser()->assertStatus(202);
        $dial = $this->agentDial();
        $this->assertSame(self::PLATFORM_CONN, $dial['connection_id']);
        $this->assertSame('Bearer ' . self::PLATFORM_KEY, $dial->header('Authorization')[0]);
        $this->assertNull(BusinessVoiceCall::firstOrFail()->agency_prospecting_channel_id);
        $this->assertSame([], $this->sent(fn (Request $r) => str_contains(json_encode($r->header('Authorization')), self::AGENCY_KEY)));
    }

    public function test_a_failed_telnyx_dial_shows_a_useful_error_without_leaking_credentials(): void
    {
        $this->postJson($this->url('browser-session'))->assertOk();
        $this->dialStatus = 401;

        $response = $this->placeBrowser()->assertStatus(502);
        $this->assertSame('failed', $response->json('data.status'));
        $this->assertStringNotContainsString(self::AGENCY_KEY, $response->getContent());
    }
}
