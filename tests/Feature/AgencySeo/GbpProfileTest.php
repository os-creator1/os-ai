<?php

namespace Tests\Feature\AgencySeo;

use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpAutopilot\Actions\Catalog;
use App\Library\GbpAutopilot\ChangeRequests;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpAutopilot\OfferPosts;
use App\Library\GbpAutopilot\ProfileHistory;
use App\Models\AgencySeoTask;
use App\Models\GbpAutopilotAuthorization;
use App\Models\GbpProfileChange;
use App\Models\GbpProfileSnapshot;
use App\Models\GbpPublishItem;
use App\Models\Notifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\AgencySeo\Concerns\GbpScenario;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** Profile history, requested changes and restores, offer posts, the AI actions and the screens. */
class GbpProfileTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use GbpScenario;
    use RefreshDatabase;

    private const HOURS = ['periods' => [
        ['openDay' => 'FRIDAY', 'openTime' => ['hours' => 9], 'closeDay' => 'FRIDAY', 'closeTime' => ['hours' => 17]],
        ['openDay' => 'SATURDAY', 'openTime' => ['hours' => 10], 'closeDay' => 'SATURDAY', 'closeTime' => ['hours' => 14]],
    ]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGbp();
        $this->profile->profile['regularHours'] = self::HOURS;
    }

    protected function tearDown(): void
    {
        $this->tearDownGbp();
        parent::tearDown();
    }

    private function request(string $field, mixed $value): AgencySeoTask
    {
        return app(ChangeRequests::class)->request($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $this->ctx['clientBusiness']->fresh(), $field, $value);
    }

    private function audit(): void
    {
        app(ProfileAudit::class)->run($this->ctx['clientBusiness']->fresh());
    }

    public function test_a_saturday_change_waits_for_approval_then_is_sent_verified_and_recorded(): void
    {
        $task = $this->request('hours', ['saturday' => [['open' => '11:00', 'close' => '18:00']]]);
        $this->assertSame(TaskStatus::AwaitingApproval, $task->status);
        $this->assertStringContainsString('Saturday 11:00–18:00', $task->proposed_value['v']);
        $this->assertStringContainsString('Friday 09:00–17:00', $task->proposed_value['v'], 'Other days are kept.');
        $this->assertSame([], $this->profile->writes);

        $this->refresh();
        $this->assertSame(TaskStatus::AwaitingApproval, $task->fresh()->status, 'A refresh does not close a request.');

        $task = $this->approve($task->fresh());

        $this->assertSame(TaskStatus::Verified, $task->status, (string) $task->failure_reason);
        $this->assertSame(['regularHours'], $this->profile->writes);
        $location = $this->ctx['clientBusiness']->locations()->first();
        $this->assertSame([['open' => '11:00', 'close' => '18:00']], $location->hours['saturday']);
        $this->assertTrue(Notifications::query()->where('message', 'like', '%was changed through MotionGrove%')->exists());
    }

    public function test_a_change_is_not_sent_over_something_edited_on_google_after_it_was_prepared(): void
    {
        $task = $this->request('gbp_description', 'Photo booth hire for weddings and parties in Toronto.');
        $this->profile->profile['profile'] = ['description' => 'Edited by the owner on Google'];

        $task = $this->approve($task);

        $this->assertSame([], $this->profile->writes);
        $this->assertNotSame(TaskStatus::Verified, $task->status);
    }

    public function test_requests_are_validated_and_belong_to_the_managing_agency_only(): void
    {
        foreach ([['gbp_description', 'Call 416-555-0100 now'], ['websiteUri', 'http://insecure.test'], ['phone', 'soon'],
            ['hours', ['saturday' => [['open' => '18:00', 'close' => '09:00']]]], ['special_hours', [['date' => '2020-01-01', 'closed' => true]]], ['title', 'New Name']] as [$field, $value]) {
            try {
                $this->request($field, $value);
                $this->fail($field.' should be refused.');
            } catch (ExecutionRefused) {
            }
        }
        $other = $this->createAgencyManagedClient(clientBusinessName: 'Other Co', clientWorkspaceName: 'Other');
        $this->expectException(ExecutionRefused::class);
        app(ChangeRequests::class)->request($other['agencyOwner']->user, $other['agencyWorkspace'], $this->ctx['clientBusiness'], 'phone', '416-555-0199');
    }

    public function test_special_hours_are_merged_and_sent(): void
    {
        $task = $this->approve($this->request('special_hours', [['date' => '2026-12-25', 'closed' => true]]));

        $this->assertSame(TaskStatus::Verified, $task->status, (string) $task->failure_reason);
        $this->assertTrue($this->profile->profile['specialHours']['specialHourPeriods'][0]['closed']);
    }

    public function test_a_change_made_on_google_is_noticed_kept_encrypted_restorable_and_purged(): void
    {
        $this->profile->profile['profile'] = ['description' => 'The original description.'];
        $this->audit();
        $this->assertSame(0, GbpProfileChange::query()->count(), 'The first read is only a starting point.');

        $this->profile->profile['profile'] = ['description' => 'Something Google or a stranger wrote.'];
        $this->audit();

        $change = GbpProfileChange::query()->where('field', 'description')->firstOrFail();
        $this->assertSame('external', $change->origin);
        $this->assertStringNotContainsString('original', (string) DB::table('gbp_profile_changes')->value('before'));
        $this->assertTrue(Notifications::query()->where('message', 'like', 'Changed on Google%')->exists());
        $this->assertSame([], $this->profile->writes, 'Never reverted on its own.');

        $task = app(ChangeRequests::class)->restore($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $this->ctx['clientBusiness']->fresh(), $change->uid);
        $this->assertSame(TaskStatus::AwaitingApproval, $task->status);
        $this->assertSame([], $this->profile->writes);
        $this->approve($task);
        $this->assertSame('The original description.', $this->profile->profile['profile']['description']);

        \Illuminate\Support\Carbon::setTestNow(now()->addDays(31));
        app(ProfileHistory::class)->purge();
        $this->assertSame(0, GbpProfileSnapshot::query()->count());
        $this->assertSame(0, GbpProfileChange::query()->count());
        $this->assertSame(0, DB::table('agency_seo_gbp_audits')->count());
        $this->assertNull($task->fresh()->current_value);
        $this->assertNull($task->fresh()->rollback);
    }

    public function test_an_offer_waits_for_approval_and_is_published_with_its_dates(): void
    {
        $offers = app(OfferPosts::class);
        $owner = $this->ctx['agencyOwner']->user;
        $input = ['topic' => 'OFFER', 'title' => 'January booking offer', 'body' => 'Book a January date and the backdrop is included.', 'start' => '2027-01-02', 'end' => '2027-01-31', 'coupon' => 'JAN'];
        try {
            $offers->create($owner, $this->ctx['agencyWorkspace'], $this->ctx['clientBusiness'], ['end' => '2026-01-01'] + $input);
            $this->fail('A past end date is refused.');
        } catch (ExecutionRefused) {
        }

        $item = $offers->create($owner, $this->ctx['agencyWorkspace']->fresh(), $this->ctx['clientBusiness']->fresh(), $input);
        $this->assertSame([], $this->publishing->writes());
        $this->approve(AgencySeoTask::query()->where('subject', $item->uid)->firstOrFail());
        $this->publish();

        $writes = $this->publishing->writes();
        $this->assertCount(1, $writes);
        $this->assertSame('OFFER', $writes[0]['payload']['offer']['topic']);
        $this->assertSame('2027-01-31', $writes[0]['payload']['offer']['end']);
    }

    public function test_ai_actions_are_off_by_default_scoped_to_the_agency_and_only_prepare(): void
    {
        $catalog = app(Catalog::class);
        $owner = $this->ctx['agencyOwner']->user;
        $agency = $this->ctx['agencyWorkspace']->fresh();
        $this->assertSame([], $catalog->describe());
        try {
            $catalog->run($owner, $agency, 'gbp_unanswered_reviews');
            $this->fail('Disabled.');
        } catch (ExecutionRefused) {
        }

        config(['gbp_autopilot.ai_actions.enabled' => true]);
        $this->assertCount(8, $catalog->describe());
        $other = $this->createAgencyManagedClient(clientBusinessName: 'Other Co', clientWorkspaceName: 'Other');
        foreach ([
            fn () => $catalog->run($other['agencyOwner']->user, $agency, 'gbp_unanswered_reviews'),
            fn () => $catalog->run($owner, $agency, 'gbp_change_hours', ['client' => $other['clientBusiness']->uid, 'days' => ['saturday' => []]]),
            fn () => $catalog->run($owner, $agency, 'gbp_delete_everything'),
        ] as $refused) {
            try {
                $refused();
                $this->fail('Should be refused.');
            } catch (ExecutionRefused) {
            }
        }

        $friday = now()->next(\Illuminate\Support\Carbon::FRIDAY)->toDateString();
        $result = $catalog->run($owner, $agency, 'gbp_prepare_posts', ['date' => $friday]);
        $this->assertTrue($result['clients'][0]['prepared'], json_encode($result));
        $this->assertCount(1, $result['clients'], 'Only this agency\'s clients.');

        $this->setReviews($this->review('R1', 2, 'Late'));
        $this->audit();
        $this->assertSame(1, $catalog->run($owner, $agency, 'gbp_unanswered_reviews')['clients'][0]['unanswered']);

        $catalog->run($owner, $agency, 'gbp_draft_service_descriptions', ['client' => $this->ctx['clientBusiness']->uid]);
        $this->assertNotEmpty($catalog->run($owner, $agency, 'gbp_competitor_gaps', ['client' => $this->ctx['clientBusiness']->uid])['message']);

        $this->assertSame([], $this->publishing->writes());
        $this->assertSame([], $this->profile->writes);
    }

    public function test_the_screens_render_and_another_agencys_client_is_a_404(): void
    {
        $this->setReviews($this->review('R1', 5, 'Lovely booth'));
        $this->photo();
        $this->audit();
        $this->profile->profile['websiteUri'] = 'https://changed.example.test';
        $this->audit();
        $this->refresh();
        $other = $this->createAgencyManagedClient(clientBusinessName: 'Other Co', clientWorkspaceName: 'Other');
        $agency = $this->ctx['agencyWorkspace']->uid;
        $client = $this->ctx['clientBusiness']->uid;

        $this->authenticateAs($this->ctx['agencyOwner']);
        $this->get(route('customer.workspaces.agency.seo.gbp', [$agency]))->assertOk()->assertSee('Snap Booth Co')->assertDontSee('Other Co');
        $this->get(route('customer.workspaces.agency.seo.gbp.client', [$agency, $client]))->assertOk()
            ->assertSee('Autopilot authorizations')->assertSee('Changed on Google')->assertSee('https://changed.example.test');
        $this->get(route('customer.workspaces.agency.seo.gbp.client', [$agency, $other['clientBusiness']->uid]))->assertNotFound();
        $this->get(route('customer.workspaces.agency.seo.gbp', [$other['agencyWorkspace']->uid]))->assertNotFound();

        // One foreign client refuses the whole bulk request.
        $this->post(route('customer.workspaces.agency.seo.gbp.bulk', [$agency]), ['mode' => 'manual', 'clients' => [$client, $other['clientBusiness']->uid]])->assertNotFound();
        $this->assertSame(GbpSettings::ASSISTED, GbpSettings::mode((int) $this->ctx['agencyWorkspace']->id, (int) $this->ctx['clientBusiness']->id));

        // Autopilot needs the confirmation and the record of consent.
        $bulk = route('customer.workspaces.agency.seo.gbp.bulk', [$agency]);
        $this->post($bulk, ['mode' => 'autopilot', 'clients' => [$client], 'operations' => ['post']])->assertSessionHas('status', 'error');
        $this->assertSame(0, GbpAutopilotAuthorization::query()->count());
        $this->post($bulk, ['mode' => 'autopilot', 'clients' => [$client], 'operations' => ['post'], 'confirmed' => 1, 'consent_note' => 'Signed agreement, 1 December.'])
            ->assertSessionHas('status', 'success');
        $this->assertSame(1, GbpAutopilotAuthorization::query()->whereNull('revoked_at')->count());

        $this->post(route('customer.workspaces.agency.seo.gbp.defaults', [$agency]), ['mode' => 'autopilot', 'tone' => 'warm', 'posts_per_week' => 1, 'post_weekday' => 2])
            ->assertSessionHasErrors('mode');
        $this->post(route('customer.workspaces.agency.seo.gbp.settings', [$agency, $client]), ['mode' => 'assisted', 'tone' => 'warm', 'posts_per_week' => 2, 'post_weekday' => 4])
            ->assertSessionHas('status', 'success');
        $this->assertSame(0, GbpAutopilotAuthorization::query()->whereNull('revoked_at')->count(), 'Leaving Autopilot revokes.');
        $this->assertSame(2, GbpSettings::options((int) $this->ctx['agencyWorkspace']->id, (int) $this->ctx['clientBusiness']->id)['posts_per_week']);
    }

    public function test_the_business_can_stop_automatic_publishing_itself(): void
    {
        $this->mode(GbpSettings::AUTOPILOT);
        $this->authorizeAutopilot('post', 1);
        $this->authenticateAs($this->ctx['clientOwner']);
        $route = [$this->ctx['clientWorkspace']->uid, $this->ctx['clientBusiness']->uid];

        $this->get(route('customer.workspaces.businesses.gbp-queue.index', $route))->assertOk()->assertSee('Stop automatic publishing');
        $this->post(route('customer.workspaces.businesses.gbp-queue.autopilot.stop', $route))->assertRedirect();

        $this->assertSame(0, GbpAutopilotAuthorization::query()->whereNull('revoked_at')->count());
        $this->assertSame(0, GbpPublishItem::query()->where('status', 'published')->count());
    }
}
