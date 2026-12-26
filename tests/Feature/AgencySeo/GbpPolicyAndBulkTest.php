<?php

namespace Tests\Feature\AgencySeo;

use App\Events\GoogleBusinessProfile\GoogleBusinessProfileConnectionRevoked;
use App\Events\GoogleBusinessProfile\GoogleBusinessProfileDisconnected;
use App\Library\AgencySeo\Gbp\ProfileWriter;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpAutopilot\ChangeRequests;
use App\Models\AgencySeoActivity;
use App\Library\AgencySeo\Content\ContentCalendar;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\AgencySeo\ReportDelivery;
use App\Library\GbpAutopilot\Authorizations;
use App\Library\GbpAutopilot\BulkPrepare;
use App\Library\GbpAutopilot\ChangeNotices;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpAutopilot\Health;
use App\Library\GbpAutopilot\Performance;
use App\Library\GbpAutopilot\ProfileHistory;
use App\Models\AgencySeoTask;
use App\Models\GbpAutopilotAuthorization;
use App\Models\GbpChangeNotice;
use App\Models\GbpProfileSnapshot;
use App\Models\GbpPublishItem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\AgencySeo\Concerns\GbpScenario;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** Google policy behaviour, bulk preparation, posting schedules and monitoring (docs/seo/GBP-AUTOPILOT.md). */
class GbpPolicyAndBulkTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use GbpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGbp();
    }

    protected function tearDown(): void
    {
        $this->tearDownGbp();
        parent::tearDown();
    }

    private function agency(): \App\Models\Workspace
    {
        return $this->ctx['agencyWorkspace']->fresh();
    }

    private function owner(): \App\Models\User
    {
        return $this->ctx['agencyOwner']->user;
    }

    private function client(): \App\Models\Business
    {
        return $this->ctx['clientBusiness']->fresh();
    }

    public function test_autopilot_does_nothing_while_the_business_cannot_be_told(): void
    {
        $this->setReviews($this->review('R1', 5, 'Lovely booth, thank you'));
        $this->mode(GbpSettings::AUTOPILOT);
        $this->authorizeAutopilot('review_reply', 5);
        config(['gbp_autopilot.notices.enabled' => false]);
        $this->refresh();
        $this->publish();

        $this->assertSame([], $this->publishing->writes());
    }

    public function test_each_change_is_emailed_to_the_business_once_without_google_content(): void
    {
        Mail::fake();
        $this->item(['status' => GbpPublishItem::STATUS_PUBLISHED, 'published_at' => now()->subHour(), 'body' => 'Secret review words']);
        $notices = app(ChangeNotices::class);

        $this->assertSame(1, $notices->collect());
        $this->assertSame(0, $notices->collect());
        $this->assertSame(1, $notices->send());
        $this->assertSame(0, $notices->send());
        $this->assertStringNotContainsString('Secret', GbpChangeNotice::query()->value('summary'));
    }

    public function test_a_change_with_nobody_to_tell_is_flagged_after_48_hours(): void
    {
        GbpSettings::save((int) $this->agency()->id, (int) $this->client()->id, null, ['notice_email' => null], (int) $this->owner()->id);
        $this->item(['status' => GbpPublishItem::STATUS_PUBLISHED, 'published_at' => now()->subHours(50)]);
        app(ChangeNotices::class)->collect();
        app(ChangeNotices::class)->send();

        $this->assertSame(1, ChangeNotices::overdue((int) $this->client()->id));
        $keys = array_column(app(Health::class)->issues($this->agency(), $this->client()), 'key');
        $this->assertContains('notice_overdue', $keys);
    }

    public function test_an_authorization_lapses_and_must_be_given_again(): void
    {
        $this->mode(GbpSettings::AUTOPILOT);
        $this->authorizeAutopilot('post', 1);
        $authorizations = app(Authorizations::class);
        $this->assertNotNull($authorizations->active($this->agency(), $this->client(), 'post'));

        Carbon::setTestNow(now()->addDays(181));

        $this->assertNull($authorizations->active($this->agency(), $this->client(), 'post'));
        $this->assertFalse($authorizations->stands((int) GbpAutopilotAuthorization::query()->value('id'), $this->client()));
    }

    public function test_disconnecting_deletes_what_was_read_from_google_and_stops_autopilot(): void
    {
        $this->setReviews($this->review('R1', 5, 'Lovely booth, thank you'));
        $this->mode(GbpSettings::AUTOPILOT);
        $this->authorizeAutopilot('post', 1);
        $this->refresh();
        $this->assertNotNull(ProfileAudit::latest((int) $this->client()->id));

        Event::dispatch(new GoogleBusinessProfileDisconnected((int) $this->client()->id, 1, null));

        $this->assertNull(ProfileAudit::latest((int) $this->client()->id));
        $this->assertSame(0, GbpProfileSnapshot::query()->count());
        $this->assertSame(0, GbpPublishItem::query()->whereNotNull('review_excerpt')->count());
        $this->assertSame(0, GbpPublishItem::query()->whereNotNull('review_rating')->count());
        $this->assertSame(0, GbpAutopilotAuthorization::query()->whereNull('revoked_at')->count());
    }

    public function test_review_ratings_do_not_outlive_thirty_days(): void
    {
        $this->item(['kind' => GbpPublishItem::KIND_REVIEW_REPLY, 'source' => GbpPublishItem::SOURCE_REVIEW, 'review_rating' => 2, 'review_resource_name' => 'x']);
        Carbon::setTestNow(now()->addDays(31));
        app(ProfileHistory::class)->purge();

        $this->assertNull(GbpPublishItem::query()->value('review_rating'));
    }

    public function test_the_report_shows_googles_daily_values_and_no_totals_unless_switched_on(): void
    {
        $month = CarbonImmutable::parse('2026-11-01');
        $data = app(Performance::class)->month($this->client(), $month);
        $this->assertFalse($data['totals']);
        $this->assertSame([], $data['metrics']);
        $this->assertNull($data['reviews_received']);

        config(['gbp_autopilot.report.totals' => true]);
        $this->assertNotSame([], app(Performance::class)->month($this->client(), $month)['metrics']);
    }

    public function test_emailed_reports_need_confirmed_client_recipients_for_google_figures(): void
    {
        $delivery = app(ReportDelivery::class);
        $this->assertFalse($delivery->authorize($this->owner(), $this->agency(), $this->client(), ['a@client.test'])->terms['client_recipients']);
    }

    public function test_bulk_preview_writes_nothing_and_preparing_only_queues_for_the_ticked_clients(): void
    {
        $this->setReviews();
        $this->refresh();
        $other = $this->createAgencyManagedClient(clientBusinessName: 'Other Co', clientWorkspaceName: 'Other');
        $bulk = app(BulkPrepare::class);
        $uid = $this->client()->uid;
        $before = AgencySeoTask::query()->count();
        $args = ['dates' => [['date' => '2026-12-25', 'closed' => true]]];

        $preview = $bulk->preview($this->owner(), $this->agency(), 'holiday_hours', [$uid, $other['clientBusiness']->uid], $args);
        $this->assertSame([$uid], array_column($preview, 'uid'), 'Another agency\'s client is never listed.');
        $this->assertSame($before, AgencySeoTask::query()->count());

        $results = $bulk->run($this->owner(), $this->agency(), 'holiday_hours', [$uid], $args);
        $this->assertContains($results[0]['status'], ['prepared', 'skipped']);
        $bulk->run($this->owner(), $this->agency(), 'holiday_hours', [$uid], $args);
        $this->assertLessThanOrEqual(1, AgencySeoTask::query()->where('subject', 'request:special_hours')->count());
        $this->assertSame([], $this->profile->writes);

        $this->expectException(ExecutionRefused::class);
        $bulk->run($other['agencyOwner']->user, $this->agency(), 'month', [$uid], []);
    }

    public function test_bulk_leaves_out_manual_and_paused_clients_with_the_reason(): void
    {
        $this->mode(GbpSettings::MANUAL);
        $rows = app(BulkPrepare::class)->preview($this->owner(), $this->agency(), 'month', [$this->client()->uid], []);

        $this->assertFalse($rows[0]['eligible']);
        $this->assertSame('In Manual mode.', $rows[0]['line']);
    }

    public function test_chosen_posting_days_and_frequency_shape_the_calendar(): void
    {
        $facts = ['services' => ['Photo Booth'], 'locations' => [['city' => 'Leeds', 'areas' => []]], 'website' => ['type' => 'none', 'pages' => [], 'static' => []]];
        $posts = fn (array $options): array => array_values(array_filter(ContentCalendar::slots($facts + ['gbp_options' => $options], Carbon::parse('2026-12-09')),
            fn (array $s): bool => $s['type'] === 'gbp_post'));

        foreach ($posts(['post_days' => [1, 5]]) as $slot) {
            $this->assertContains(Carbon::parse($slot['date'])->dayOfWeek, [1, 5]);
            $this->assertGreaterThan('2026-12-09', $slot['date']);
            $this->assertLessThanOrEqual('2027-01-08', $slot['date']);
        }
        $this->assertLessThan(count($posts([])), count($posts(['post_every_weeks' => 4])));
        $keys = array_column($posts(['post_days' => [1, 5]]), 'key');
        $this->assertSame($keys, array_values(array_unique($keys)));
    }

    public function test_a_send_that_never_reported_back_is_flagged_and_not_replayed(): void
    {
        $item = $this->item(['status' => GbpPublishItem::STATUS_SENDING]);
        Carbon::setTestNow(now()->addHours(2));
        $this->publish();

        $this->assertSame('outcome_unknown', $item->fresh()->failure_reason);
        $this->assertSame([], $this->publishing->writes());
    }

    public function test_a_second_holiday_date_is_added_to_the_waiting_request_not_put_in_its_place(): void
    {
        $this->profile->profile['regularHours'] = ['periods' => [['openDay' => 'MONDAY', 'openTime' => ['hours' => 9], 'closeDay' => 'MONDAY', 'closeTime' => ['hours' => 17]]]];
        app(ProfileAudit::class)->run($this->client());
        $first = $this->requestSpecial(10);
        $second = $this->requestSpecial(20);

        $this->assertSame($first->id, $second->id);
        $this->assertCount(2, $second->payload['value']);
    }

    public function test_values_read_from_google_stay_out_of_the_timeline_and_leave_with_access(): void
    {
        $this->profile->profile['regularHours'] = ['periods' => [['openDay' => 'MONDAY', 'openTime' => ['hours' => 9], 'closeDay' => 'MONDAY', 'closeTime' => ['hours' => 17]]]];
        app(ProfileAudit::class)->run($this->client());
        $task = $this->requestSpecial(10);
        $this->assertSame(0, AgencySeoActivity::query()->where('task_id', $task->id)->where(fn ($q) => $q->whereNotNull('old_value')->orWhereNotNull('new_value'))->count());

        event(new GoogleBusinessProfileConnectionRevoked((int) $this->client()->id, 1));

        $task->refresh();
        $this->assertNull($task->current_value);
        $this->assertNull($task->proposed_value);
        $this->assertArrayNotHasKey('value', $task->payload);
        $this->assertSame(TaskStatus::Superseded, $task->status);
    }

    public function test_the_change_notice_is_recorded_only_for_what_was_actually_sent(): void
    {
        $this->profile->profile['regularHours'] = ['periods' => [['openDay' => 'MONDAY', 'openTime' => ['hours' => 9], 'closeDay' => 'MONDAY', 'closeTime' => ['hours' => 17]]]];
        app(ProfileAudit::class)->run($this->client());
        $task = $this->requestSpecial(10);
        config(['agency_seo.gbp_writes.enabled' => false]);
        app(ProfileWriter::class)->apply($task, $this->client());
        app(ChangeNotices::class)->collect();
        $this->assertSame(0, GbpChangeNotice::query()->count());

        config(['agency_seo.gbp_writes.enabled' => true]);
        app(ProfileWriter::class)->apply($task, $this->client());
        $this->assertSame(1, GbpChangeNotice::query()->count());
        $this->assertTrue(ProfileAudit::outdated((int) $this->client()->id));
    }

    public function test_holiday_hours_are_never_assumed_to_mean_closed(): void
    {
        $this->profile->profile['regularHours'] = ['periods' => [['openDay' => 'MONDAY', 'openTime' => ['hours' => 9], 'closeDay' => 'MONDAY', 'closeTime' => ['hours' => 17]]]];
        app(ProfileAudit::class)->run($this->client());
        $rows = app(BulkPrepare::class)->preview($this->ctx['agencyOwner']->user, $this->agency(), 'holiday_hours', [$this->client()->uid],
            ['dates' => [['date' => now()->addDays(10)->toDateString(), 'closed' => false]]]);

        $this->assertFalse($rows[0]['eligible']);
    }

    public function test_a_change_whose_details_expired_cannot_be_revived_or_sent(): void
    {
        $this->profile->profile['regularHours'] = ['periods' => [['openDay' => 'MONDAY', 'openTime' => ['hours' => 9], 'closeDay' => 'MONDAY', 'closeTime' => ['hours' => 17]]]];
        app(ProfileAudit::class)->run($this->client());
        $task = $this->requestSpecial(10);
        $task->update(['status' => TaskStatus::Failed]);

        app(ProfileHistory::class)->forget((int) $this->client()->id);

        $task->refresh();
        $this->assertSame(TaskStatus::Superseded, $task->status);
        $this->assertSame('', (string) $task->input_hash);
        $this->expectException(ExecutionRefused::class);
        app(ProfileWriter::class)->apply($task, $this->client());
    }

    private function requestSpecial(int $days): AgencySeoTask
    {
        return app(ChangeRequests::class)->request($this->ctx['agencyOwner']->user, $this->agency(), $this->client(), 'special_hours',
            [['date' => now()->addDays($days)->toDateString(), 'closed' => true]]);
    }

    /** With the live-domain resolution installed (PR #888), a post links to the domain visitors use, not the old address. */
    public function test_a_post_links_to_the_address_visitors_actually_use(): void
    {
        $business = $this->client();
        $business->forceFill(['website_url' => 'https://old-address.example'])->save();
        if (! method_exists(\App\Library\AgencySeo\ClientFacts::class, 'siteUrl')) {
            $this->assertSame('https://old-address.example', \App\Library\GbpAutopilot\PostLink::site($business));

            return;
        }
        $this->photo();
        $website = \App\Models\Website::query()->where('business_id', $business->id)->firstOrFail();
        \App\Models\WebsiteDomain::create(['website_id' => $website->id, 'domain' => 'live-domain.example', 'status' => 'active', 'is_primary' => true]);

        $this->assertSame('https://live-domain.example', \App\Library\GbpAutopilot\PostLink::site($business->fresh()));
    }

    public function test_the_profiles_screen_and_the_prepare_screen_render(): void
    {
        $this->setReviews($this->review('R1', 5, 'Lovely booth'));
        $this->refresh();
        $uid = $this->agency()->uid;
        $this->authenticateAs($this->ctx['agencyOwner']);

        $this->get(route('customer.workspaces.agency.seo.gbp', [$uid]))->assertOk()->assertSee('Need attention')->assertSee('Declining');
        $this->get(route('customer.workspaces.agency.seo.gbp', [$uid]).'?show=attention')->assertOk();
        $this->get(route('customer.workspaces.agency.seo.gbp.client', [$uid, $this->client()->uid]))->assertOk()->assertSee('Activity');
        $this->get(route('customer.workspaces.agency.seo.gbp.prepare-form', [$uid]))->assertOk()->assertSee('Preview');
        $this->post(route('customer.workspaces.agency.seo.gbp.prepare', [$uid]), ['operation' => 'month', 'clients' => [$this->client()->uid], 'step' => 'preview'])
            ->assertOk()->assertSee('Posting dates');
        $done = $this->post(route('customer.workspaces.agency.seo.gbp.prepare', [$uid]), ['operation' => 'month', 'clients' => [$this->client()->uid], 'step' => 'prepare'])
            ->assertRedirect()->headers->get('Location');
        $this->get($done)->assertOk()->assertSee('1 of 1 prepared');
    }
}
