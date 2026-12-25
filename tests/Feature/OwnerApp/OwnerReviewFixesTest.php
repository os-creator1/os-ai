<?php

namespace Tests\Feature\OwnerApp;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\OwnerApp\Accounts\OwnerAccountDirectory;
use App\Library\OwnerApp\Grants\TemporaryGrants;
use App\Library\PlatformOwner\ServiceSwitches;
use App\Library\AgencyProspecting\ProviderAgencyProspectingMessageSender;
use App\Library\PlatformOwner\PlatformSendPurpose;
use App\Library\Voice\TelnyxCallDialer;
use App\Models\AgencyProspectingChannel;
use App\Models\BusinessVoiceCall;
use App\Models\Campaigns;
use App\Models\OwnerApp\OwnerTemporaryGrant;
use App\Models\Reports;
use App\Models\SendingServer;
use App\Models\Workspace;
use App\Models\WorkspacePlanAssignment;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

class OwnerReviewFixesTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    private $workspace;

    private $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
        Http::preventStrayRequests();
        $this->signIn();
        [, $this->business, $this->workspace] = $this->trialAccount(3, WorkspacePlanTier::Core, 'Kaleb Booth Co');
    }

    public function test_the_legacy_send_path_refuses_a_switched_off_account_without_calling_a_gateway(): void
    {
        ServiceSwitches::block((int) $this->workspace->id, 'sms', null, (int) $this->owner->id, 'Abuse.');
        $server = new SendingServer(['settings' => 'Twilio']);
        $data = ['phone' => '+15550001111', 'sending_server' => $server, 'user_id' => (int) $this->workspace->owner_user_id,
            'sms_type' => 'plain', 'message' => 'Hi', 'sms_count' => 1, 'cost' => 1, 'sender_id' => 'X'];

        $report = (new Campaigns())->sendPlainSMS($data);

        $this->assertStringContainsString('switched off', (string) $report->status);
        $this->assertSame('Failed', $report->customer_status);
        $this->assertSame(1, Reports::query()->count());

    }

    public function test_being_an_administrator_is_no_exemption_only_a_declared_platform_purpose_is(): void
    {
        Workspace::query()->whereKey($this->workspace->id)->update(['owner_user_id' => $this->owner->id]);
        ServiceSwitches::block((int) $this->workspace->id, 'sms', null, (int) $this->owner->id, 'Abuse.');
        $method = new \ReflectionMethod(Campaigns::class, 'refusedByServiceSwitch');
        $data = ['phone' => '+15550001111', 'user_id' => $this->owner->id, 'sms_type' => 'plain', 'message' => 'Sale!'];

        $this->assertNotNull($method->invoke(new Campaigns(), $data, 'sms'), 'an ordinary send by an administrator is stopped');
        $this->assertNotNull($method->invoke(new Campaigns(), $data + ['platform_purpose' => 'sign_in_code', 'platformPurpose' => 'sign_in_code'], 'sms'),
            'request data cannot claim a purpose');
        $filled = (new Campaigns())->forceFill(['platformPurpose' => null]);
        $this->assertNull($filled->platformPurpose);

        $signIn = new Campaigns();
        $signIn->platformPurpose = PlatformSendPurpose::SignInCode;
        $this->assertNull($method->invoke($signIn, $data, 'sms'), 'a sign-in code still goes');
    }

    public function test_every_outbound_call_and_the_direct_carrier_sender_honor_the_switches(): void
    {
        ServiceSwitches::block((int) $this->workspace->id, 'calling', null, (int) $this->owner->id, 'Abuse.');
        ServiceSwitches::block((int) $this->workspace->id, 'sms', null, (int) $this->owner->id, 'Abuse.');

        $call = new BusinessVoiceCall();
        $call->business_id = $this->business->id;
        app(TelnyxCallDialer::class)->dial($call, 'key', 'conn', '+15550000000', '+15550001111', 'https://example.test/hook', 'token', 30, 60);

        $channel = new AgencyProspectingChannel();
        $channel->workspace_id = $this->workspace->id;
        $result = app(ProviderAgencyProspectingMessageSender::class)->send($channel, '15550000000', '15550001111', 'Hi');

        $this->assertSame('sms_switched_off', $result->failureReason);
        Http::assertNothingSent();
    }

    public function test_an_edited_scheduled_announcement_needs_approval_again(): void
    {
        $body = ['title' => 'Hi', 'body' => 'There', 'severity' => 'info', 'channels' => ['banner'], 'audience' => ['kind' => 'everyone']];
        $uid = $this->ownerPost('announcements', $body)->assertCreated()->json('data.uid');
        \App\Models\PlatformAnnouncement::query()->where('uid', $uid)->firstOrFail()
            ->forceFill(['status' => 'scheduled', 'publish_at' => now()->addDay()])->save();

        $this->app['auth']->forgetGuards();
        $this->putJson('/api/owner/v1/announcements/' . $uid, ['title' => 'Changed'] + $body, ['Authorization' => 'Bearer ' . $this->session['access_token']])
            ->assertOk()->assertJsonPath('data.status', 'draft');
    }

    public function test_a_temporary_complimentary_grant_waits_for_a_suspended_account_instead_of_failing(): void
    {
        $this->stepUp();
        $this->perform('owner_complimentary_access', ['workspace' => $this->workspace->uid, 'reason' => 'Trial help.', 'op' => 'grant', 'days' => 7])->assertOk();
        $status = fn (string $op) => $this->perform('owner_account_status', ['workspace' => $this->workspace->uid, 'reason' => 'Review.', 'op' => $op])->assertOk();
        $status('suspend');
        Carbon::setTestNow(now()->addDays(8));

        $this->assertSame(0, app(TemporaryGrants::class)->expireDue());
        $this->assertSame(OwnerTemporaryGrant::ACTIVE, OwnerTemporaryGrant::query()->value('status'));

        Carbon::setTestNow();
        \Illuminate\Support\Facades\Cache::flush();
        $this->signIn($this->owner, 'install-bbbb-2222');
        $this->stepUp();
        $status('restore');
        Carbon::setTestNow(now()->addDays(8));
        $this->assertSame(1, app(TemporaryGrants::class)->expireDue());
        Carbon::setTestNow();
    }

    public function test_trials_ending_today_are_not_read_as_tomorrow(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-10 08:00:00', 'UTC'));
        [, , $today] = $this->trialAccount(3, WorkspacePlanTier::Core, 'Ends Today Co');
        WorkspacePlanAssignment::query()->where('workspace_id', $today->id)->update(['trial_ends_at' => '2027-01-10 20:00:00']);

        $names = fn (int $days) => array_column(app(OwnerAccountDirectory::class)
            ->accounts(['filter' => 'trial_expiring', 'days' => $days, 'timezone' => 'UTC'])['items'], 'name');

        $this->assertContains('Ends Today Co', $names(0));
        $this->assertNotContains('Ends Today Co', $names(1));
        Carbon::setTestNow();
    }

    public function test_restoring_standard_permissions_does_not_put_an_earlier_block_back(): void
    {
        $this->signIn();
        [, , $workspace] = $this->trialAccount(5);
        $set = fn (string $module, string $state, array $more = []) => $this->perform('owner_set_module',
            ['workspace' => $workspace->uid, 'module' => $module, 'state' => $state, 'reason' => 'Because.'] + $more)->assertOk();
        $set('crm', 'disabled');
        $set('all', 'enabled', ['days' => 7]);

        $set('all', 'default');

        $this->assertSame([], $this->summary($workspace)->overrides);
    }

    public function test_complimentary_access_granted_again_is_not_removed_when_the_old_temporary_grant_ends(): void
    {
        $this->signIn();
        [, , $workspace] = $this->trialAccount(5);
        $this->perform('owner_complimentary_access', ['workspace' => $workspace->uid, 'op' => 'grant', 'days' => 3, 'reason' => 'Three days.'])->assertOk();
        $manager = app(\App\Library\Entitlement\EntitlementManager::class);
        $manager->revokeComplimentaryStatus($workspace->fresh(), $this->platformAdminId(), 'Removed on the web.');
        app()->forgetScopedInstances();
        app(\App\Library\Entitlement\EntitlementManager::class)->grantComplimentaryStatus($workspace->fresh(), $this->platformAdminId(), 'Given for good.');

        $this->travel(4)->days();
        app()->forgetScopedInstances();
        app(TemporaryGrants::class)->expireDue();

        $this->assertTrue($this->summary($workspace)->isComplimentary);
    }

    public function test_five_wrong_passwords_revoke_the_phone(): void
    {
        $this->signIn();

        foreach (range(1, 5) as $ignored) {
            \Illuminate\Support\Facades\RateLimiter::clear('owner-auth');
            $this->withServerVariables(['REMOTE_ADDR' => '10.1.1.' . $ignored])->ownerPost('auth/step-up', ['password' => 'wrong'])->assertStatus(422);
        }

        $this->ownerGet('overview')->assertStatus(401);
        $this->assertSame('step_up_failures', \Illuminate\Support\Facades\DB::table('owner_app_devices')->orderByDesc('id')->value('revoked_reason'));
    }

    public function test_a_keyword_reply_for_a_switched_off_business_is_refused_whoever_holds_the_number(): void
    {
        [, $business, $workspace] = $this->trialAccount(5);
        ServiceSwitches::block($workspace->id, ServiceSwitches::SMS, null, $this->platformAdminId(), 'Off.');
        Http::fake();

        $campaign = new \App\Models\Campaigns;
        $campaign->switchBusinessId = $business->id;
        $campaign->sendPlainSMS(['user_id' => $this->platformAdminId(),
            'phone' => '14165550123', 'message' => 'Hi', 'sms_type' => 'plain', 'sending_server' => new SendingServer, 'sender_id' => 'MG']);

        $this->assertStringContainsString('switched off', (string) Reports::query()->latest('id')->value('status'));
        Http::assertNothingSent();
    }

    public function test_deleting_an_account_removes_its_name_from_the_owners_alerts(): void
    {
        [$customer, , $workspace] = $this->trialAccount(2);
        $this->artisan('owner-app:notify')->assertSuccessful();
        config(['owner.enabled' => true]);
        $mine = fn () => \Illuminate\Support\Facades\DB::table('owner_notifications')
            ->where('account_uid', $workspace->uid)->orWhere('dedupe_key', 'registration:' . $customer->user->uid)->count();
        $this->assertGreaterThan(0, $mine());

        app(\App\Library\PlatformOwner\AccountDeletion\AccountRecordGraph::class)->forgetOwnerAlerts((string) $customer->user->uid, [$workspace->id]);

        $this->assertSame(0, $mine());
    }

    public function test_guesses_sent_at_the_same_moment_cannot_share_one_attempt(): void
    {
        $this->signIn();
        $sessions = app(\App\Library\OwnerApp\Auth\OwnerSessions::class);
        $id = \App\Models\OwnerApp\OwnerDevice::query()->orderByDesc('id')->value('id');
        // Ten requests that each read the phone before any of them had failed.
        $loaded = array_map(fn () => \App\Models\OwnerApp\OwnerDevice::query()->findOrFail($id), range(1, 10));

        foreach ($loaded as $device) {
            try {
                $sessions->stepUp($device, 'wrong');
            } catch (\App\Library\OwnerApp\OwnerAppException) {
            }
        }

        $device = \App\Models\OwnerApp\OwnerDevice::query()->findOrFail($id);
        $this->assertNotNull($device->revoked_at);
        $this->assertSame(5, (int) $device->step_up_failures);
    }

    public function test_a_correct_password_clears_the_failure_count(): void
    {
        $this->signIn();
        $this->ownerPost('auth/step-up', ['password' => 'wrong'])->assertStatus(422);
        $this->stepUp();
        $this->stepUp();

        $this->assertSame(0, (int) \App\Models\OwnerApp\OwnerDevice::query()->orderByDesc('id')->value('step_up_failures'));
    }
}
