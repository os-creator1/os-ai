<?php

namespace Tests\Feature\Automations\Workflow\Calling;

use App\Enums\Messaging\BusinessMessagingNumberStatus;
use App\Jobs\Automation\Calling\ExpireAutomationCallAttempt;
use App\Library\Automation\Calling\AutomationCallCoordinator;
use App\Models\AutomationCallAttempt;
use App\Models\AutomationWorkflow;
use App\Models\Blacklists;
use App\Models\BusinessVoiceCall;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Automations\Workflow\Http\Support\CallsWorkflowRoutes;
use Tests\Feature\Messaging\Concerns\CreatesMessagingFixtures;
use Tests\Feature\V1Acceptance\LeadLifecycle\LeadLifecycleTestCase;

/**
 * "Call me, then call the lead", end to end with only the provider faked (Telnyx and Expo push over Http::fake, signed voice webhooks):
 * the owner builds + publishes the step through the real builder routes; a visitor submits the real public form; the real workflow job
 * runs; the staff member's phone is invited over the real mobile API; the lead is dialled only after an explicit accept AND the phone's
 * audio leg answering. Audio itself needs a device and is NOT exercised here.
 */
class CallMeThenCallLeadTest extends LeadLifecycleTestCase
{
    use CallsWorkflowRoutes;
    use CreatesMessagingFixtures;
    use RefreshDatabase;

    private const CONN = 'conn_callcontrol_1';
    private const LEAD = '+14155551234';

    private $voiceNumber;
    protected User $staffUser;
    protected Customer $staffCustomer;
    private string $staffToken;
    private string $secret;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Calling hours: a weekday at noon in the business's own timezone.
        $this->travelTo(now()->setTimezone((string) ($this->business->timezone ?: 'UTC'))->next('Wednesday')->setTime(12, 0));

        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        config([
            'messaging.voice.customer_calls.enabled' => true, 'messaging.voice.browser.enabled' => true,
            'messaging.voice.browser.credential_connection_id' => 'conn_webrtc_1', 'messaging.voice.connection_id' => self::CONN,
            'messaging.voice.webhook_url' => 'https://app.example.test/webhooks/telnyx-voice',
            'services.telnyx.mode' => 'live', 'services.telnyx.api_key' => 'fixture_api_key_not_a_real_credential',
            'services.telnyx.webhook_public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'mobile.push.enabled' => true, 'mobile.push.expo_url' => 'https://exp.test/push',
        ]);

        $identity = $this->attachIdentity($this->business);
        $this->voiceNumber = $this->attachNumber($identity, $this->uniqueNumber(), true, BusinessMessagingNumberStatus::Active, 'num_ref_1');
        DB::table('business_messaging_numbers')->where('id', $this->voiceNumber->id)->update(['number_type' => 'local', 'voice_connection_id' => self::CONN, 'voice_assigned_at' => now()]);
        $this->voiceNumber->refresh();

        Http::fake([
            'exp.test/*' => Http::response(['data' => [['status' => 'ok']]], 200),
            'api.telnyx.com/v2/*' => function (Request $r) {
                $url = $r->url();
                if (str_ends_with($url, '/telephony_credentials')) {
                    return Http::response(['data' => ['id' => 'cred_1', 'sip_username' => 'gencredabc', 'sip_password' => 'SECRET_SIP_PASSWORD']], 201);
                }
                if (str_ends_with($url, '/token')) {
                    return Http::response('aaaa1111.bbbb2222.cccc3333', 201);
                }
                if (str_contains($url, '/actions/')) {
                    return Http::response(['data' => ['result' => 'ok']], 200);
                }
                if (str_ends_with($url, '/calls')) {
                    $this->seq++;

                    return Http::response(['data' => ['call_control_id' => (str_starts_with((string) $r['to'], 'sip:') ? 'agent-' : 'lead-') . $this->seq]], 200);
                }

                return Http::response([], 404);
            },
        ]);

        // The staff member: a real member with full reach, permitted to call, signed in on a phone with a push token and a calling session.
        $this->staffCustomer = $this->staffWithFullReach($this->workspace);
        $base = Customer::customerPermissions();
        $base = is_string($base) ? json_decode($base, true) : (array) $base;
        // Staff need the explicit, off-by-default calling grant.
        $this->staffCustomer->permissions = json_encode(array_values(array_unique(array_merge($base, ['place_voice_calls', 'chat_box', 'view_contact']))));
        $this->staffCustomer->save();
        $this->staffUser = User::findOrFail($this->staffCustomer->user_id);
        $this->staffUser->forceFill(['first_name' => 'Daniel', 'password' => Hash::make('correct-horse-battery'), 'email_verified_at' => now()])->save();
        $this->staffToken = $this->loginPhone();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->staffToken])
            ->putJson('/api/mobile/v1/devices/current', ['push_provider' => 'expo', 'push_token' => 'ExponentPushToken[aaaaaaaaaaaaaaaaaaaaaa]'])->assertOk();
        $session = $this->phone($this->staffToken, 'POST', 'calls/session')->assertOk();
        $this->phone($this->staffToken, 'POST', 'calls/presence', ['session_id' => $session->json('data.session_id')])->assertOk();
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------------------

    private function loginPhone(): string
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/mobile/v1/auth/login', [
            'email' => $this->staffUser->email, 'password' => 'correct-horse-battery',
            'device' => ['installation_id' => 'install-' . Str::random(8), 'platform' => 'android'],
        ])->assertOk()->json('data.token');
    }

    private function phone(string $token, string $method, string $tail, array $body = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->json($method, "/api/mobile/v1/workspaces/{$this->workspace->uid}/businesses/{$this->business->uid}/{$tail}", $body);
    }

    private function hook(string $eventId, string $type, string $callId, array $extra = [], ?string $clientState = null)
    {
        $payload = ['call_control_id' => $callId] + $extra + ($clientState !== null ? ['client_state' => $clientState] : []);
        $body = json_encode(['data' => ['id' => $eventId, 'event_type' => $type, 'occurred_at' => now()->toIso8601String(), 'payload' => $payload]]);
        $ts = (string) now()->timestamp;
        $sig = base64_encode(sodium_crypto_sign_detached($ts . '|' . $body, $this->secret));
        $this->app['auth']->forgetGuards();

        return $this->call('POST', route('webhooks.telnyx_voice'), [], [], [], ['HTTP_TELNYX_SIGNATURE_ED25519' => $sig, 'HTTP_TELNYX_TIMESTAMP' => $ts, 'CONTENT_TYPE' => 'application/json'], $body);
    }

    /** @return list<Request> */
    private function sent(callable $filter): array
    {
        return array_values(array_filter(array_map(fn ($pair) => $pair[0], Http::recorded()->all()), $filter));
    }

    /** Dials to the staff phone (sip:) or to anyone else (the lead). */
    private function dials(bool $toPhone): array
    {
        return $this->sent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/calls') && (str_starts_with((string) $r['to'], 'sip:') === $toPhone));
    }

    private function pushes(): array
    {
        return $this->sent(fn (Request $r) => str_starts_with($r->url(), 'https://exp.test'));
    }

    /** The owner builds + publishes the step through the REAL builder routes, with the voice number picked from what the business offers. */
    private function publishCallWorkflow(?int $staffId = null, ?string $selector = null)
    {
        $selector ??= app(\App\Library\Voice\CustomerCallPlacer::class)->callingChoices($this->business)[0]['id'];
        $this->actAsOwner();
        $this->withSession(['permissions' => collect(['access_backend', 'automations'])]);
        $created = $this->callJson('POST', $this->routeUrl('store', $this->workspace, $this->business), ['name' => 'Call me, then call the lead', 'trigger_type' => 'form_submitted'])->assertCreated();
        $workflow = AutomationWorkflow::query()->where('uid', $created->json('workflow.uid'))->firstOrFail();
        $draft = $this->callJson('GET', $this->routeUrl('draft.show', $this->workspace, $this->business, $workflow))->assertOk()->json();
        $definition = $draft['definition'];
        $definition['root']['config'] = array_merge($definition['root']['config'], ['form_id' => (int) $this->form->id]);
        $definition['root']['next'] = [[
            'key' => (string) Str::uuid(), 'type' => 'call_me_then_call_lead',
            'config' => ['staff_user_id' => $staffId ?? (int) $this->staffUser->id, 'from_selector' => $selector],
        ], $this->endStep()];
        $this->callJson('PUT', $this->routeUrl('draft.autosave', $this->workspace, $this->business, $workflow), ['definition' => $definition, 'definition_revision' => $draft['revision']])->assertOk();

        return [$workflow, $this->callJson('POST', $this->routeUrl('publish', $this->workspace, $this->business, $workflow))];
    }

    /** @param ?\Closure $beforeAdvance runs after the form is accepted and before the queued journey runs */
    private function submitLead(?\Closure $beforeAdvance = null): AutomationCallAttempt
    {
        $this->app["auth"]->forgetGuards();
        $this->flushSession();
        $r = $this->submitForm($this->formA, [
            'your_name' => 'Ada Lovelace', 'phone' => '+1 (415) 555-1234', 'email' => 'ada@example.test', 'event_date' => '2027-06-01', 'event_type' => 'Wedding',
        ]);
        $r->assertRedirect();
        $beforeAdvance?->__invoke();
        $this->xAdvanceAll();

        return AutomationCallAttempt::query()->firstOrFail();
    }

    private function inviteUrl(AutomationCallAttempt $a, string $verb = ''): string
    {
        return 'calls/invites/' . $a->uid . ($verb === '' ? '' : '/' . $verb);
    }

    private function agentAnswers(string $suffix = '1'): void
    {
        $state = $this->dials(true)[0]['client_state'];
        $this->hook('evt-agent-ans-' . $suffix, 'call.answered', 'agent-1', [], $state)->assertOk();
    }

    /**
     * Found in a real browser: with the OWNER signed in, the builder asked the Gate about each staff member and the Gate answered from the
     * signed-in session, so a staff member who WAS allowed to call showed as "can't call" and could not be picked.
     */
    public function test_the_builder_lists_a_permitted_staff_member_as_callable_while_the_owner_is_signed_in(): void
    {
        $this->actAsOwner();
        $this->withSession(['permissions' => collect(['access_backend', 'automations'])]);
        $created = $this->callJson('POST', $this->routeUrl('store', $this->workspace, $this->business), ['name' => 'X', 'trigger_type' => 'form_submitted'])->assertCreated();
        $workflow = AutomationWorkflow::query()->where('uid', $created->json('workflow.uid'))->firstOrFail();
        $html = $this->get($this->routeUrl('show', $this->workspace, $this->business, $workflow))->assertOk()->getContent();

        preg_match('/"callStaff":(\[.*?\])/s', $html, $m);
        $roster = collect(json_decode($m[1] ?? '[]', true))->keyBy('id');
        $this->assertTrue($roster[$this->staffUser->id]['can_call'], 'a staff member with the calling grant is callable');
        $this->assertTrue($roster[$this->staffUser->id]['has_app'], 'and has a signed-in phone');

        // Someone WITHOUT the grant stays unpickable even though the signed-in owner holds it.
        $plain = $this->staffWithFullReach($this->workspace);
        $plain->permissions = json_encode(['chat_box', 'view_contact']);
        $plain->save();
        $this->actAsOwner();
        $this->withSession(['permissions' => collect(['access_backend', 'automations'])]);
        $html = $this->get($this->routeUrl('show', $this->workspace, $this->business, $workflow))->assertOk()->getContent();
        preg_match('/"callStaff":(\[.*?\])/s', $html, $m);
        $this->assertFalse((bool) (collect(json_decode($m[1], true))->keyBy('id')[$plain->user_id]['can_call'] ?? false));
    }

    public function test_publishing_refuses_a_staff_member_who_may_not_place_calls(): void
    {
        $plain = $this->staffWithFullReach($this->workspace);
        $plain->permissions = json_encode(['chat_box', 'view_contact']);
        $plain->save();

        [, $publish] = $this->publishCallWorkflow((int) $plain->user_id);

        $this->assertContains($publish->status(), [409, 422]);
        $this->assertStringContainsString('not allowed to place calls', $publish->getContent());
    }

    public function test_declining_or_expiring_cannot_overwrite_an_accept_that_already_claimed_the_attempt(): void
    {
        $this->publishCallWorkflow()[1]->assertOk();
        $attempt = $this->submitLead();
        DB::table('automation_call_attempts')->where('id', $attempt->id)->update(['status' => AutomationCallAttempt::ACCEPTING, 'expires_at' => now()->subMinute()]);

        app(AutomationCallCoordinator::class)->decline($attempt->fresh(), $this->staffUser);
        app(AutomationCallCoordinator::class)->expire($attempt->id);
        $this->assertSame(AutomationCallAttempt::ACCEPTING, $attempt->fresh()->status, 'a claimed attempt is never ended by a stale decline or expiry');

        DB::table('automation_call_attempts')->where('id', $attempt->id)->update(['updated_at' => now()->subMinutes(5)]);
        app(AutomationCallCoordinator::class)->expire($attempt->id);
        $this->assertSame(AutomationCallAttempt::STAFF_UNAVAILABLE, $attempt->fresh()->status, 'an accept that never placed its call gets an outcome');
        $this->assertCount(0, $this->dials(false));
    }

    // ---- the happy path ------------------------------------------------------------------------------------------------------------

    public function test_submission_rings_staff_with_zero_lead_dials_then_accept_and_connected_audio_dial_the_lead_exactly_once_from_the_selected_number(): void
    {
        [$workflow, $publish] = $this->publishCallWorkflow();
        $publish->assertOk()->assertJsonPath('status', 'published');
        $this->assertSame(1, DB::table('automation_workflow_nodes')->where('version_id', $workflow->fresh()->published_version_id)->where('node_type', 'call_me_then_call_lead')->count());

        $attempt = $this->submitLead();

        // The submission rang the phone (one privacy-safe push) and dialled NOBODY.
        $this->assertSame(AutomationCallAttempt::RINGING_STAFF, $attempt->status);
        $this->assertCount(1, $this->pushes());
        $message = $this->pushes()[0]->data()[0];
        $this->assertSame('call_invite', $message['data']['t']);
        $this->assertStringNotContainsString('Ada', json_encode($message));
        $this->assertStringNotContainsString('4155551234', json_encode($message));
        $this->assertCount(0, $this->dials(true));
        $this->assertCount(0, $this->dials(false));

        // Opened on the phone: the details are shown, and still nobody is dialled.
        $invite = $this->phone($this->staffToken, 'GET', $this->inviteUrl($attempt))->assertOk()->json('data');
        $this->assertSame('ringing', $invite['ui_state']);
        $this->assertSame('Ada', $invite['lead']['first_name']);
        $this->assertSame('Form: ' . $this->form->name, $invite['inquiry']['source']);
        $this->assertSame($this->business->name, $invite['business']['name']);
        $this->assertSame('+' . ltrim($this->voiceNumber->phone_number, '+'), $invite['from_number']);
        $this->phone($this->staffToken, 'GET', 'calls/invites')->assertOk();
        $this->assertCount(0, $this->dials(true) + $this->dials(false));

        // Explicit accept: rings the phone's audio leg. Still NO lead dial.
        $accepted = $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(202);
        $this->assertSame('connecting', $accepted->json('data.invite.ui_state'));
        $this->assertCount(1, $this->dials(true));
        $this->assertCount(0, $this->dials(false), 'accepting alone does not dial the lead');

        // A repeat tap on the same phone is the same call, not a second ring.
        $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(202);
        $this->assertCount(1, $this->dials(true));

        // A stale/unrelated provider event never dials.
        $this->hook('evt-stale', 'call.answered', 'someone-else', [], null);
        $this->assertCount(0, $this->dials(false));

        // The audio leg connects: exactly one lead dial, from the selected number, to the lead.
        $this->agentAnswers();
        $leadDials = $this->dials(false);
        $this->assertCount(1, $leadDials);
        $this->assertSame('+' . ltrim($this->voiceNumber->phone_number, '+'), $leadDials[0]['from']);
        $this->assertSame(self::LEAD, $leadDials[0]['to']);
        $this->assertSame(AutomationCallAttempt::DIALING_LEAD, $attempt->fresh()->status);

        // Replays, re-deliveries and a retried job never dial twice.
        $this->agentAnswers();
        $this->hook('evt-agent-ans-1', 'call.answered', 'agent-1', [], $this->dials(true)[0]['client_state']);
        $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(202);
        $this->xAdvanceAll();
        $this->assertCount(1, $this->dials(false));
        $this->assertSame(1, AutomationCallAttempt::query()->count());

        // The lead answers: bridged. Then it ends: the real outcome lands in the workflow log and call history.
        $this->hook('evt-lead-ans', 'call.answered', 'lead-2');
        $this->assertSame(AutomationCallAttempt::CONNECTED, $attempt->fresh()->status);
        $this->hook('evt-lead-hang', 'call.hangup', 'lead-2', ['end_time' => now()->addMinute()->toIso8601String(), 'hangup_cause' => 'normal_clearing']);
        $done = $attempt->fresh();
        $this->assertSame(AutomationCallAttempt::COMPLETED, $done->status);
        $this->assertSame('connected', $done->outcome);
        $this->assertStringContainsString('Call connected', (string) DB::table('automation_step_runs')->where('node_id', $done->node_id)->value('safe_result_summary'));
        $this->assertSame('ended', BusinessVoiceCall::query()->where('automation_call_attempt_id', $done->id)->value('status'));

        // Usage: three distinct kinds are recorded (app ringing, connected app audio, outbound lead call), none priced here.
        $units = DB::table('business_usage_measurements')->where('idempotency_key', 'like', 'acall:' . $done->uid . ':%')->pluck('unit')->sort()->values()->all();
        $this->assertSame(['call_app_audio_seconds', 'call_app_ring', 'call_lead_dial', 'call_lead_seconds'], $units);

        // They are measurements ONLY: replays and a re-delivered hang-up add none, and nothing was reserved, charged or written to a ledger —
        // so they cannot double-charge the existing voice operation (which records no usage of its own).
        $leadCall = BusinessVoiceCall::query()->where('automation_call_attempt_id', $done->id)->firstOrFail();
        app(AutomationCallCoordinator::class)->callChanged((int) $leadCall->id);
        $this->hook('evt-lead-hang', 'call.hangup', 'lead-2', ['end_time' => now()->addMinute()->toIso8601String(), 'hangup_cause' => 'normal_clearing']);
        $this->assertSame(4, DB::table('business_usage_measurements')->where('idempotency_key', 'like', 'acall:%')->count());
        $this->assertSame(0, DB::table('business_usage_ledger_entries')->count());
        $this->assertSame(0, DB::table('business_usage_reservations')->count());
        $this->assertSame(0, DB::table('business_usage_measurements')->where('idempotency_key', 'not like', 'acall:%')->count(), 'no other voice operation was measured or double-counted');
    }

    // ---- never dial ---------------------------------------------------------------------------------------------------------------

    public function test_decline_timeout_and_a_late_accept_leave_the_lead_uncalled_with_a_clear_outcome(): void
    {
        $this->publishCallWorkflow()[1]->assertOk();
        $attempt = $this->submitLead();

        $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'decline'))->assertOk()->assertJsonPath('data.outcome', 'declined');
        $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(409)->assertJsonPath('error.code', 'invite_closed');
        $this->assertCount(0, $this->dials(true) + $this->dials(false));
        $this->assertStringContainsString('declined', strtolower((string) DB::table('automation_step_runs')->where('node_id', $attempt->node_id)->value('safe_result_summary')));
    }

    public function test_an_unanswered_invitation_times_out_by_job_and_a_later_accept_is_refused(): void
    {
        $this->publishCallWorkflow()[1]->assertOk();
        $attempt = $this->submitLead();

        $this->travel(AutomationCallCoordinator::inviteTtlSeconds() + 5)->seconds();
        (new ExpireAutomationCallAttempt($attempt->id))->handle(app(AutomationCallCoordinator::class));

        $this->assertSame(AutomationCallAttempt::TIMED_OUT, $attempt->fresh()->status);
        $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(409);
        $this->assertCount(0, $this->dials(true) + $this->dials(false));
    }

    public function test_a_second_phone_cannot_also_accept_and_the_lead_is_still_dialled_once(): void
    {
        $this->publishCallWorkflow()[1]->assertOk();
        $attempt = $this->submitLead();
        $second = $this->loginPhone();

        $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(202);
        $this->phone($second, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(409)->assertJsonPath('error.code', 'already_accepted');
        $this->agentAnswers();
        $this->assertCount(1, $this->dials(true));
        $this->assertCount(1, $this->dials(false));
    }

    public function test_every_unanswered_ring_window_defaults_to_45_seconds_and_the_provider_is_told_so(): void
    {
        $this->assertSame(45, (int) config('messaging.voice.customer_calls.ring_timeout_secs'));
        $this->assertSame(45, (int) config('messaging.voice.browser.agent_ring_timeout_secs'));
        $this->assertSame(45, (int) config('messaging.voice.inbound.forward_ring_secs'));
        $this->assertSame(45, (int) config('messaging.voice.inbound.browser_ring_secs_default'));

        $this->publishCallWorkflow()[1]->assertOk();
        $attempt = $this->submitLead();
        $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(202);
        $this->assertSame(45, $this->dials(true)[0]['timeout_secs'], 'the phone\'s own audio leg rings for the full window (wake-up and sign-in included)');
        $this->agentAnswers();
        $this->assertSame(45, $this->dials(false)[0]['timeout_secs'], 'the lead\'s phone rings for up to 45 seconds');
    }

    public function test_a_phone_that_lost_the_accept_answer_can_retry_without_a_second_call_or_a_second_winner(): void
    {
        $this->publishCallWorkflow()[1]->assertOk();
        $attempt = $this->submitLead();
        $other = $this->loginPhone();

        // The server claimed the attempt for this phone but is still setting the call up (the phone's request timed out meanwhile).
        $accepted = $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(202);
        $deviceKey = $attempt->fresh()->accepted_device;
        $this->assertNotNull($deviceKey, 'the claiming phone is recorded at claim time');
        $callId = $attempt->fresh()->voice_call_id;
        AutomationCallAttempt::query()->whereKey($attempt->id)->update(['status' => AutomationCallAttempt::ACCEPTING, 'voice_call_id' => null]);

        // The same phone asking again while that is in flight: told it is still being set up (not refused as a loser, nothing is dialled).
        $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(409)->assertJsonPath('error.code', 'accept_in_progress');
        // Another phone still loses: one winner.
        $this->phone($other, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(409)->assertJsonPath('error.code', 'already_accepted');
        $this->assertCount(1, $this->dials(true));
        $this->assertCount(0, $this->dials(false));

        // Once the first request finished, the retry is the SAME call.
        AutomationCallAttempt::query()->whereKey($attempt->id)->update(['status' => AutomationCallAttempt::STAFF_RINGING, 'voice_call_id' => $callId]);
        $retry = $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(202);
        $this->assertSame($accepted->json('data.call.id'), $retry->json('data.call.id'));
        $this->assertCount(1, $this->dials(true));

        // The invitation can be read at any time (the phone reconciles with this after a timeout): it reports the call it already has.
        $invite = $this->phone($this->staffToken, 'GET', $this->inviteUrl($attempt))->assertOk()->json('data');
        $this->assertSame('connecting', $invite['ui_state']);
        $this->assertNotNull($invite['call_id']);
        $this->agentAnswers();
        $this->assertCount(1, $this->dials(false));
    }

    public function test_access_revoked_before_accept_or_before_the_dial_leaves_the_lead_uncalled(): void
    {
        $this->publishCallWorkflow()[1]->assertOk();
        $attempt = $this->submitLead();

        // Revoked after the invite, before accept: refused, nothing rung or dialled.
        DB::table('workspace_memberships')->where('user_id', $this->staffUser->id)->update(['is_active' => false]);
        $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(404);
        $this->assertCount(0, $this->dials(true) + $this->dials(false));
        // The invitation lapses by job; the lead stays uncalled.
        $this->travel(AutomationCallCoordinator::inviteTtlSeconds() + 5)->seconds();
        (new ExpireAutomationCallAttempt($attempt->id))->handle(app(AutomationCallCoordinator::class));
        $this->assertSame(AutomationCallAttempt::TIMED_OUT, $attempt->fresh()->status);
    }

    public function test_access_revoked_after_accept_but_before_the_audio_connects_never_dials_the_lead(): void
    {
        $this->publishCallWorkflow()[1]->assertOk();
        $attempt = $this->submitLead();
        $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(202);

        DB::table('workspace_memberships')->where('user_id', $this->staffUser->id)->update(['is_active' => false]);
        $this->agentAnswers();

        $this->assertCount(0, $this->dials(false), 'the pre-dial recheck refuses');
        $this->assertSame(AutomationCallAttempt::LEAD_NOT_CALLED, $attempt->fresh()->status);
        $this->assertSame('failed', BusinessVoiceCall::query()->where('automation_call_attempt_id', $attempt->id)->value('status'));
    }

    public function test_staff_hanging_up_cleans_up_the_lead_leg_including_a_late_answer(): void
    {
        $this->publishCallWorkflow()[1]->assertOk();
        $attempt = $this->submitLead();
        $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(202);
        $this->agentAnswers();
        $callUid = BusinessVoiceCall::query()->where('automation_call_attempt_id', $attempt->id)->value('uid');

        $this->phone($this->staffToken, 'POST', "calls/{$callUid}/hangup")->assertOk();
        $this->assertSame(AutomationCallAttempt::STAFF_ENDED, $attempt->fresh()->status);

        // The lead picks up AFTER the staff member left: that leg is hung up, never bridged to silence.
        Http::fake(['api.telnyx.com/*' => Http::response(['data' => ['result' => 'ok']], 200)]);
        $this->hook('evt-late-lead', 'call.answered', 'lead-2');
        $hangups = $this->sent(fn (Request $r) => str_contains($r->url(), '/calls/lead-2/actions/hangup'));
        $this->assertNotEmpty($hangups);
        $this->assertSame(AutomationCallAttempt::STAFF_ENDED, $attempt->fresh()->status);
    }

    public function test_lead_unreachable_is_reported_with_a_manual_callback_and_no_automatic_redial(): void
    {
        $this->publishCallWorkflow()[1]->assertOk();
        $attempt = $this->submitLead();
        $this->phone($this->staffToken, 'POST', $this->inviteUrl($attempt, 'accept'))->assertStatus(202);
        $this->agentAnswers();

        $this->hook('evt-lead-busy', 'call.hangup', 'lead-2', ['hangup_cause' => 'user_busy']);
        $done = $attempt->fresh();
        $this->assertSame(AutomationCallAttempt::LEAD_UNREACHABLE, $done->status);
        $this->assertSame('lead_busy', $done->outcome);
        $invite = $this->phone($this->staffToken, 'GET', $this->inviteUrl($attempt))->assertOk()->json('data');
        $this->assertTrue($invite['manual_callback']);
        $this->xAdvanceAll();
        $this->assertCount(1, $this->dials(false), 'no automatic redial');
    }

    // ---- gates at the step ---------------------------------------------------------------------------------------------------------

    public function test_do_not_call_no_device_and_outside_calling_hours_skip_the_step_before_anything_rings(): void
    {
        $this->publishCallWorkflow()[1]->assertOk();

        // Outside calling hours (3 a.m. in the business timezone).
        $this->travelTo(now()->setTimezone((string) ($this->business->timezone ?: 'UTC'))->setTime(3, 0));
        $a = $this->submitLead();
        $this->assertSame(AutomationCallAttempt::LEAD_NOT_CALLED, $a->status);
        $this->assertSame('outside_calling_hours', $a->outcome);
        $this->assertCount(0, $this->pushes());
    }

    public function test_the_lead_on_the_do_not_contact_list_is_never_rung_for(): void
    {
        $this->publishCallWorkflow()[1]->assertOk();
        $a = $this->submitLead(fn () => Blacklists::query()->create(['business_id' => $this->business->id, 'number' => '14155551234', 'reason' => 'stop']));
        $this->assertSame('lead_do_not_call', $a->outcome);
        $this->assertCount(0, $this->pushes());
        $this->assertCount(0, $this->dials(true) + $this->dials(false));
    }

    public function test_a_staff_member_with_no_signed_in_phone_gives_a_clear_outcome_and_the_lead_is_uncalled(): void
    {
        $this->publishCallWorkflow()[1]->assertOk();
        DB::table('mobile_devices')->update(['push_token' => null]);
        $a = $this->submitLead();
        $this->assertSame(AutomationCallAttempt::STAFF_UNAVAILABLE, $a->status);
        $this->assertSame('no_mobile_device', $a->outcome);
        $this->assertCount(0, $this->dials(false));
    }

    public function test_publishing_refuses_another_businesss_staff_or_number(): void
    {
        $this->publishCallWorkflow(999999)[1]->assertStatus(422);
        $this->publishCallWorkflow(null, 'not-a-number-of-this-business')[1]->assertStatus(422);
    }
}
