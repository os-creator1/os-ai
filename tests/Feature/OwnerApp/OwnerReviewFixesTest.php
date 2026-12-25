<?php

namespace Tests\Feature\OwnerApp;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\OwnerApp\Accounts\OwnerAccountDirectory;
use App\Library\OwnerApp\Grants\TemporaryGrants;
use App\Library\PlatformOwner\ServiceSwitches;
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

        // A platform notice (sent as an administrator) is never stopped by it.
        Workspace::query()->whereKey($this->workspace->id)->update(['owner_user_id' => $this->owner->id]);
        $method = new \ReflectionMethod(Campaigns::class, 'refusedByServiceSwitch');
        $this->assertNull($method->invoke(new Campaigns(), ['user_id' => $this->owner->id] + $data, 'sms'));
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
}
