<?php

namespace Tests\Feature\AgencySeo;

use App\Library\AgencySeo\AgencyRankApproval;
use App\Library\AgencySeo\Approvals;
use App\Library\AgencySeo\Gbp\GbpProfileClient;
use App\Library\AgencySeo\Geo\GeoRankProvider;
use App\Library\AgencySeo\GeoScanner;
use App\Library\AgencySeo\GeoSchedule;
use App\Library\AgencySeo\Google\GoogleSeoClient;
use App\Library\AgencySeo\Google\GoogleSeoConnector;
use App\Library\AgencySeo\Google\GoogleSeoSync;
use App\Library\AgencySeo\Presets;
use App\Library\AgencySeo\Research\KeywordDataProvider;
use App\Library\AgencySeo\Research\KeywordResearchRunner;
use App\Library\AgencySeo\SpendGate;
use App\Library\AgencySeo\TaskRunner;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GoogleBusinessProfile\FakeGoogleBusinessProfileReadClient;
use App\Library\GoogleBusinessProfile\Contracts\GoogleBusinessProfileReadClient;
use App\Library\GbpPublishing\FakeGbpPublishingClient;
use App\Library\GbpPublishing\Contracts\GbpPublishingClient;
use App\Library\Seo\Rank\Provider\FakeSeoRankProvider;
use App\Library\Seo\Rank\Provider\SeoRankProvider;
use App\Library\Seo\Rank\SeoRankEntitlement;
use App\Library\Seo\Rank\SeoRankPlan;
use App\Library\Seo\Rank\SeoRankTargetManager;
use App\Library\Seo\Rank\SeoRankTrackingBudget;
use App\Library\Website\WebsiteDraftPageService;
use App\Library\Website\WebsitePublisher;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\AgencySeoClientSetting;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoGeoScan;
use App\Models\AgencySeoSetting;
use App\Models\AgencySeoTask;
use App\Models\BusinessGoogleConnection;
use App\Models\BusinessGoogleLocation;
use App\Models\BusinessService;
use App\Models\GbpPublishItem;
use App\Models\SeoRankTarget;
use App\Models\Website;
use App\Models\WebsiteArticle;
use App\Models\WebsiteForm;
use App\Models\WebsiteRevision;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgencySeo\Concerns\AgencySeoScenario;
use Tests\Feature\AgencySeo\Concerns\FakeGbpProfile;
use Tests\Feature\AgencySeo\Concerns\FakeGoogleSeoClient;
use Tests\Feature\AgencySeo\Concerns\FakeKeywordData;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** Regression tests for the review findings on the agency SEO pull request, plus the same faults found nearby. */
class ReviewFindingsTest extends TestCase
{
    use AgencySeoScenario;
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/Concerns/FakeProviders.php';
        $this->setUpScenario();
        config(['seo.rank_tracking.enabled' => true, 'agency_seo.geo_grid.enabled' => true, 'agency_seo.research.enabled' => true]);
    }

    private function owner()
    {
        return $this->ctx['agencyOwner']->user;
    }

    private function agency()
    {
        return $this->ctx['agencyWorkspace']->fresh();
    }

    private function business()
    {
        return $this->ctx['clientBusiness']->fresh();
    }

    private function unlink(): void
    {
        app(AgencyClientRelationshipManager::class)->terminate((int) $this->owner()->id, $this->ctx['relationship'], 'Ended');
    }

    private function builderSite(array $pages = []): Website
    {
        $website = Website::create(['business_id' => $this->business()->id, 'name' => 'Snap Booth Co', 'status' => \App\Enums\Website\WebsiteStatus::Draft]);
        $service = app(WebsiteDraftPageService::class);
        $service->createPage($website, ['title' => 'Home', 'is_home' => true, 'sections' => []]);
        foreach ($pages as $page) {
            $service->createPage($website, $page + ['is_home' => false]);
        }
        app(WebsitePublisher::class)->publish($website, $this->ctx['clientOwner']->user->id);

        return $website->fresh();
    }

    private function snapshot(Website $website): array
    {
        return WebsiteRevision::query()->findOrFail($website->fresh()->published_revision_id)->snapshot;
    }

    /** Approve a calendar item and let its date arrive. */
    private function publishContent(AgencySeoTask $task): AgencySeoTask
    {
        $task = $this->approve($task);
        if ($task->scheduled_for !== null) {
            $this->travelTo($task->scheduled_for->copy()->addMinute());
            app(TaskRunner::class)->sweep();
        }

        return $task->fresh();
    }

    private function contentTask(string $type): AgencySeoTask
    {
        return AgencySeoTask::query()->where('action_type', 'content')->orderBy('id')->get()
            ->first(fn ($t) => ($t->payload['type'] ?? null) === $type) ?? $this->fail('No '.$type.' was drafted.');
    }

    private function maps(array $answer): object
    {
        $provider = new class($answer) implements GeoRankProvider
        {
            public int $calls = 0;

            public function __construct(private array $answer) {}

            public function key(): string
            {
                return 'fake';
            }

            public function configured(): bool
            {
                return true;
            }

            public function search(string $keyword, array $points): array
            {
                $this->calls++;

                return array_map(fn () => $this->answer, $points);
            }
        };
        $this->app->instance(GeoRankProvider::class, $provider);

        return $provider;
    }

    private function scanTask(): AgencySeoTask
    {
        return app(GeoScanner::class)->request($this->owner(), $this->agency(), $this->business(), 'photo booth rental', 3, 5);
    }

    private function googleProfile(): FakeGbpProfile
    {
        $business = $this->business();
        config(['services.google_business_profile.client_id' => 'id', 'services.google_business_profile.client_secret' => 'secret']);
        $connection = BusinessGoogleConnection::create(['business_id' => $business->id, 'state' => \App\Enums\GoogleBusinessProfile\GoogleConnectionState::Active,
            'product' => 'business_profile', 'refresh_token_encrypted' => 'token', 'granted_scopes' => 'https://www.googleapis.com/auth/business.manage', 'connected_at' => now()]);
        BusinessGoogleLocation::create(['business_google_connection_id' => $connection->id, 'business_id' => $business->id,
            'business_location_id' => $business->locations()->first()->id, 'provider_account_resource_name' => 'accounts/1',
            'provider_location_resource_name' => 'locations/1', 'has_voice_of_merchant' => true]);
        $fake = new FakeGbpProfile;
        $this->app->instance(GbpProfileClient::class, $fake);
        $this->app->instance(GoogleBusinessProfileReadClient::class, new FakeGoogleBusinessProfileReadClient(app(\App\Library\GoogleBusinessProfile\GoogleBusinessProfileCallBudget::class)));
        $this->app->instance(GbpPublishingClient::class, new FakeGbpPublishingClient);

        return $fake;
    }

    private function rankSetup(): void
    {
        FakeSeoRankProvider::reset();
        $this->app->singleton(SeoRankProvider::class, fn () => new FakeSeoRankProvider);
        DB::table('seo_rank_locations')->insert(['provider' => app(SeoRankTrackingBudget::class)->providerKey(), 'location_code' => 123456,
            'location_name' => 'Toronto,Ontario,Canada', 'country_iso' => 'CA', 'location_type' => 'City']);
        $this->plan((int) $this->agency()->id);
    }

    private function plan(int $budgetWorkspaceId): void
    {
        $this->mock(SeoRankEntitlement::class)->shouldReceive('planFor')
            ->andReturn(new SeoRankPlan('agency', false, 20, 7, 20_000_000, CarbonImmutable::now()->startOfMonth(), $budgetWorkspaceId));
        $this->app->forgetInstance(SeoRankTrackingBudget::class);
    }

    // 1. Publishing a title must not take an unfinished form edit live with it.
    public function test_an_unpublished_form_edit_is_never_published_with_a_title(): void
    {
        $website = $this->builderSite();
        $form = WebsiteForm::create(['website_id' => $website->id, 'business_id' => $this->business()->id, 'type' => 'contact', 'name' => 'Contact',
            'fields' => [['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true]], 'submit_label' => 'Send']);
        $home = $website->pages()->first();
        $home->forceFill(['sections' => [['type' => 'form', 'data' => ['form_uid' => $form->uid]]]])->save();
        app(WebsitePublisher::class)->publish($website->fresh(), $this->ctx['clientOwner']->user->id);
        $this->refresh();
        $form->update(['submit_label' => 'HALF FINISHED']);

        $task = $this->approve($this->task('WEB-TITLE'));

        $this->assertNotSame(TaskStatus::Completed, $task->status);
        $this->assertSame('Send', $this->snapshot($website)['forms'][0]['submit_label']);
    }

    // 2. An article changed after approval needs a new approval.
    public function test_an_article_edited_after_approval_is_not_published(): void
    {
        $this->builderSite();
        $article = app(\App\Library\Seo\Content\ArticleManager::class)->create((int) $this->owner()->id, $this->business(), [
            'title' => 'Planning a booth', 'body' => str_repeat('Tell us the date and the venue for the booking. ', 30),
            'meta_description' => 'Planning notes.', 'excerpt' => 'Planning notes.']);
        $article->forceFill(['source' => 'ai_draft'])->save();
        $this->refresh();
        $task = $this->task('CONT-ARTICLE', $article->uid);
        Queue::fake();
        $task = $this->approve($task);
        $article->forceFill(['body' => str_repeat('Something nobody has approved yet, written afterwards. ', 30)])->save();

        app(TaskRunner::class)->run($task->id);

        $this->assertSame('draft', $article->fresh()->status->value);
        $this->assertSame(TaskStatus::AwaitingApproval, $task->fresh()->status);
    }

    // 3. The cap is checked in the same locked step that reserves the money.
    public function test_a_competing_spend_between_the_check_and_the_reservation_stops_the_scan(): void
    {
        $maps = $this->maps([]);
        AgencySeoSetting::query()->create(['agency_workspace_id' => $this->agency()->id, 'monthly_cap_micros' => 20_000]);
        Queue::fake();
        $task = $this->approve($this->scanTask());
        $done = false;
        DB::listen(function ($query) use (&$done) {
            if (! $done && str_starts_with($query->sql, 'update `agency_seo_tasks`') && in_array(TaskStatus::Executing->value, $query->bindings, true)) {
                $done = true;
                DB::table('agency_seo_spend')->insert(['agency_workspace_id' => $this->agency()->id, 'business_id' => $this->business()->id,
                    'kind' => 'keyword_research', 'micros' => 10_000, 'status' => 'reserved', 'idempotency_key' => 'other-worker', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        app(TaskRunner::class)->run($task->id);

        $this->assertTrue($done);
        $this->assertSame(0, $maps->calls);
        $this->assertSame(0, AgencySeoGeoScan::query()->count());
    }

    public function test_a_scan_reservation_is_written_while_the_shared_budget_lock_is_held(): void
    {
        $this->maps([]);
        $held = null;
        AgencySeoGeoScan::creating(function () use (&$held) {
            $lock = Cache::lock('seo-rank-budget-authority', 1);
            $held = ! $lock->get();
            if (! $held) {
                $lock->release();
            }
        });

        $this->approve($this->scanTask());

        $this->assertTrue($held);
    }

    // 4. Unlinking takes back a calendar post that is still waiting to be sent.
    public function test_unlinking_withdraws_a_queued_calendar_post(): void
    {
        $this->googleProfile();
        $this->refresh();
        $task = $this->contentTask('gbp_post');
        $item = GbpPublishItem::create(['business_id' => $this->business()->id, 'business_google_location_id' => BusinessGoogleLocation::query()->value('id'),
            'kind' => GbpPublishItem::KIND_POST, 'status' => GbpPublishItem::STATUS_APPROVED, 'source' => 'manual', 'body' => 'Queued post',
            'approved_at' => now(), 'approved_by_user_id' => $this->owner()->id]);
        AgencySeoContent::query()->where('uid', $task->payload['content'])->update(['published_ref' => 'gbp:'.$item->uid, 'published_at' => now()]);
        $task->update(['status' => TaskStatus::Scheduled, 'approved_by_user_id' => $this->owner()->id]);

        $this->unlink();

        $this->assertSame(GbpPublishItem::STATUS_DRAFT, $item->fresh()->status);
    }

    // 5. "Buy map grid scans: Disabled" stops the schedule as well as one-off scans.
    public function test_a_disabled_scan_permission_stops_scheduled_scans(): void
    {
        $maps = $this->maps([]);
        app(GeoSchedule::class)->authorize($this->owner(), $this->agency(), $this->business(), ['photo booth rental'], 3, 5, 'weekly');
        AgencySeoSetting::query()->create(['agency_workspace_id' => $this->agency()->id, 'policies' => ['geo_scan' => 'disabled']]);

        $this->assertSame(0, app(GeoSchedule::class)->runDue());
        $this->assertSame(0, $maps->calls);
    }

    public function test_disabled_rank_tracking_and_research_stop_recurring_purchases(): void
    {
        $this->rankSetup();
        $this->refresh();
        $this->approve(AgencySeoTask::query()->where('action_type', 'rank_package')->firstOrFail());
        $target = SeoRankTarget::query()->firstOrFail();
        app(SpendGate::class)->authorize($this->owner(), $this->agency(), $this->business(), SpendGate::KEYWORD_RESEARCH, [], 1_000_000);
        AgencySeoSetting::query()->create(['agency_workspace_id' => $this->agency()->id, 'policies' => ['rank_tracking' => 'disabled', 'keyword_research' => 'disabled']]);

        $plan = app(SeoRankEntitlement::class)->planFor($this->business(), CarbonImmutable::now());
        $this->assertFalse(AgencyRankApproval::covers($target, $this->business(), $plan, app(SeoRankTrackingBudget::class)));
        $this->assertNotNull(app(SpendGate::class)->refusal((int) $this->agency()->id, $this->business(), SpendGate::KEYWORD_RESEARCH, 1));
    }

    // 6. What the provider already charged stays on the books when a later call fails.
    public function test_a_partly_failed_research_run_keeps_the_charges_and_is_not_bought_again(): void
    {
        $data = new class implements KeywordDataProvider
        {
            public int $volumeCalls = 0;

            public function configured(): bool
            {
                return true;
            }

            public function volumes(array $phrases, int $locationCode): array
            {
                $this->volumeCalls++;

                return ['cost' => 90_000, 'items' => []];
            }

            public function difficulty(array $phrases, int $countryCode): array
            {
                throw new \RuntimeException('Timed out.');
            }

            public function competitorDomains(string $domain, int $countryCode, int $limit): array
            {
                return ['cost' => 0, 'items' => []];
            }
        };
        $this->app->instance(KeywordDataProvider::class, $data);
        app(SpendGate::class)->authorize($this->owner(), $this->agency(), $this->business(), SpendGate::KEYWORD_RESEARCH, [], 1_000_000);
        foreach ([1, 2] as $attempt) {
            try {
                app(KeywordResearchRunner::class)->run($this->agency(), $this->business());
            } catch (\Throwable) {
            }
        }

        $this->assertSame(1, $data->volumeCalls);
        $this->assertGreaterThan(90_000, SpendGate::spentThisMonth((int) $this->agency()->id, SpendGate::KEYWORD_RESEARCH),
            'The first charge, plus a reservation for the call whose outcome is unknown.');
    }

    public function test_a_scan_whose_provider_call_failed_keeps_its_reservation_and_is_not_bought_twice(): void
    {
        $maps = new class implements GeoRankProvider
        {
            public int $calls = 0;

            public function key(): string
            {
                return 'fake';
            }

            public function configured(): bool
            {
                return true;
            }

            public function search(string $keyword, array $points): array
            {
                $this->calls++;
                throw new \RuntimeException('Connection lost.');
            }
        };
        $this->app->instance(GeoRankProvider::class, $maps);
        $task = $this->approve($this->scanTask());
        $this->travel(2)->hours();
        app(TaskRunner::class)->sweep();

        $this->assertSame(1, $maps->calls);
        $this->assertSame(TaskStatus::Failed, $task->fresh()->status);
        $scan = AgencySeoGeoScan::query()->sole();
        $this->assertSame(['failed', null], [$scan->status, $scan->actual_micros]);
    }

    public function test_a_scan_left_running_by_a_dead_worker_is_closed_with_its_reservation_kept(): void
    {
        $scan = AgencySeoGeoScan::query()->create(['agency_workspace_id' => $this->agency()->id, 'business_id' => $this->business()->id,
            'relationship_id' => $this->ctx['relationship']->id, 'keyword' => 'x', 'grid_size' => 3, 'radius_km' => 5, 'center_lat' => 1, 'center_lng' => 1,
            'status' => 'running', 'reserved_micros' => 18_000, 'provider' => 'fake', 'idempotency_key' => 'dead']);
        $this->travel(1)->hours();

        app(TaskRunner::class)->sweep();

        $this->assertSame(['failed', null], [$scan->fresh()->status, $scan->fresh()->actual_micros]);
    }

    // 7. The automatic-setup maximum holds when another assignment lands at the same moment.
    public function test_two_automatic_setups_cannot_pass_the_approved_maximum(): void
    {
        $other = $this->createAgencyManagedClient(agencyWorkspace: $this->agency(), clientBusinessName: 'Glow', clientWorkspaceName: 'Glow');
        $each = app(Presets::class)->estimate('standard', false)['total'];
        AgencySeoSetting::query()->create(['agency_workspace_id' => $this->agency()->id, 'preset_policy' => ['preset' => 'standard', 'ai' => false, 'email' => false,
            'approved_by' => $this->owner()->id, 'approved_at' => now()->subDay()->toDateTimeString(), 'max_client_micros' => $each, 'max_agency_micros' => $each]]);
        $done = false;
        DB::listen(function ($query) use (&$done, $other) {
            if (! $done && str_contains($query->sql, 'from `workspaces`') && str_ends_with($query->sql, 'for update')) {
                $done = true;
                AgencySeoClientSetting::query()->updateOrCreate(['agency_workspace_id' => $this->agency()->id, 'business_id' => $other['clientBusiness']->id],
                    ['preset' => 'standard', 'rank_cadence_days' => 7]);
            }
        });

        app(Presets::class)->assignNew($this->agency(), $this->business(), $this->ctx['relationship']->fresh());

        $this->assertTrue($done);
        $this->assertNull(AgencySeoClientSetting::query()->where('business_id', $this->business()->id)->value('preset'));
    }

    // 8. A template article is long enough to publish, and a refused one leaves nothing behind.
    public function test_a_template_article_publishes_on_a_builder_site(): void
    {
        $this->builderSite();
        $this->refresh();

        $task = $this->publishContent($this->contentTask('article'));

        $this->assertSame(TaskStatus::Completed, $task->status, (string) $task->failure_reason);
        $this->assertSame(1, WebsiteArticle::query()->count());
    }

    public function test_a_refused_article_leaves_no_stray_draft(): void
    {
        $this->builderSite();
        $this->refresh();
        $task = $this->contentTask('article');
        AgencySeoContent::query()->where('uid', $task->payload['content'])->update(['body' => 'Too short.']);
        $this->refresh();

        $task = $this->publishContent($task->fresh());

        $this->assertSame(TaskStatus::Failed, $task->status, (string) $task->failure_reason);
        $this->assertSame(0, WebsiteArticle::query()->count());
    }

    // 9. Articles keep coming month after month, each on a different subject.
    public function test_two_new_article_drafts_appear_each_month(): void
    {
        $this->builderSite();
        BusinessService::query()->where('business_id', $this->business()->id)->where('slug', '360-video-booth')->delete();
        $count = function (): int {
            $this->refresh();

            return AgencySeoContent::query()->where('type', 'article')->count();
        };

        $this->assertSame(2, $count());
        $this->travel(32)->days();
        $this->assertSame(4, $count());
        $this->travel(32)->days();
        $this->assertSame(6, $count());
        $this->assertSame(6, AgencySeoContent::query()->where('type', 'article')->pluck('title')->unique()->count());
        $this->assertSame(6, $count(), 'A second run the same day adds nothing.');
    }

    // 10. An internal-link task on a builder site adds a real link.
    public function test_an_internal_link_on_a_builder_site_is_a_link(): void
    {
        $website = $this->builderSite([['title' => 'Photo Booth Rental', 'slug' => 'photo-booth-rental', 'sections' => []]]);
        $this->refresh();

        $task = $this->publishContent($this->contentTask('internal_link'));

        $this->assertSame(TaskStatus::Completed, $task->status, (string) $task->failure_reason);
        $home = collect($this->snapshot($website)['pages'])->firstWhere('is_home', true);
        $html = view('public.website.components.text', ['data' => $home['sections'][0]['data'], 'assetsByUid' => [],
            'pageUrls' => ['photo-booth-rental' => 'https://snap.test/photo-booth-rental']])->render();
        $this->assertStringContainsString('href="https://snap.test/photo-booth-rental"', $html);
    }

    // 11. A post that was waiting for Google can be approved again once Google is connected.
    public function test_a_post_blocked_on_google_can_be_approved_again(): void
    {
        $this->refresh();
        $task = $this->publishContent($this->contentTask('gbp_post'));
        $this->assertSame(TaskStatus::Blocked, $task->status);

        app(Approvals::class)->retry($this->owner(), $this->agency(), $task->uid);

        $this->assertSame(TaskStatus::AwaitingApproval, $task->fresh()->status);
    }

    // 12. Undo restores a description in Google's nested shape.
    public function test_undoing_a_description_change_restores_the_previous_text(): void
    {
        $fake = $this->googleProfile();
        config(['agency_seo.gbp_writes.enabled' => true]);
        $fake->profile['profile'] = ['description' => 'Booths.'];
        $this->refresh();
        $task = $this->approve($this->task('GBP-DESCRIPTION'));
        $this->assertSame(TaskStatus::Verified, $task->status, (string) $task->failure_reason);

        app(Approvals::class)->rollback($this->owner(), $this->agency(), $task->uid);

        $this->assertSame(['description' => 'Booths.'], $fake->profile['profile']);
    }

    // 13. Another property after a disconnect starts with its own numbers only.
    public function test_choosing_a_property_after_a_disconnect_drops_the_old_numbers(): void
    {
        $this->app->instance(GoogleSeoClient::class, new FakeGoogleSeoClient);
        $business = $this->business();
        BusinessGoogleConnection::create(['business_id' => $business->id, 'state' => \App\Enums\GoogleBusinessProfile\GoogleConnectionState::Active,
            'product' => 'search_console', 'refresh_token_encrypted' => 'token', 'granted_scopes' => 'x', 'connected_at' => now()]);
        DB::table('seo_google_metrics')->insert(['business_id' => $business->id, 'product' => 'search_console', 'date' => now()->subDays(20)->toDateString(),
            'dimension' => 'total', 'item' => '', 'item_hash' => sha1(''), 'clicks' => 999, 'impressions' => 999, 'sessions' => 0, 'conversions' => 0]);

        app(GoogleSeoConnector::class)->select($business, \App\Enums\GoogleBusinessProfile\GoogleConnectionProduct::SearchConsole, 'sc-domain:snapbooth.test', (int) $this->owner()->id);

        $this->assertSame(0, DB::table('seo_google_metrics')->count());
    }

    // 14. A long outage is filled in from the last successful sync.
    public function test_the_sync_after_an_outage_starts_at_the_last_successful_one(): void
    {
        $client = new class implements GoogleSeoClient
        {
            public array $from = [];

            public function configured(): bool
            {
                return true;
            }

            public function authorizationUrl(\App\Enums\GoogleBusinessProfile\GoogleConnectionProduct $product, string $state): string
            {
                return '';
            }

            public function exchangeCode(string $code): array
            {
                return [];
            }

            public function accessToken(string $refreshToken): string
            {
                return 'a';
            }

            public function properties(\App\Enums\GoogleBusinessProfile\GoogleConnectionProduct $product, string $accessToken): array
            {
                return [];
            }

            public function searchAnalytics(string $accessToken, string $site, string $dimension, string $from, string $to): array
            {
                $this->from[] = $from;

                return [];
            }

            public function organicSessions(string $accessToken, string $property, string $from, string $to): array
            {
                return [];
            }
        };
        $this->app->instance(GoogleSeoClient::class, $client);
        BusinessGoogleConnection::create(['business_id' => $this->business()->id, 'state' => \App\Enums\GoogleBusinessProfile\GoogleConnectionState::Active,
            'product' => 'search_console', 'refresh_token_encrypted' => 'token', 'granted_scopes' => 'x', 'connected_at' => now()]);
        DB::table('seo_google_properties')->insert(['business_id' => $this->business()->id, 'product' => 'search_console', 'property_id' => 'p', 'label' => 'p',
            'selected_by_user_id' => $this->owner()->id, 'last_synced_at' => now()->subDays(30), 'created_at' => now(), 'updated_at' => now()]);

        app(GoogleSeoSync::class)->sync($this->business());

        $this->assertSame(now()->subDays(37)->toDateString(), $client->from[0]);
    }

    // 15. A name in another alphabet matches only itself.
    public function test_a_different_non_latin_name_is_not_this_business(): void
    {
        $this->maps([['name' => '大阪写真館', 'domain' => null, 'position' => 1]]);
        $this->business()->forceFill(['name' => '東京写真館', 'website_url' => null])->save();

        app(GeoScanner::class)->buy((int) $this->agency()->id, $this->business(), (int) $this->ctx['relationship']->id,
            ['keyword' => '写真館', 'size' => 3, 'radius' => 5, 'lat' => 35.6, 'lng' => 139.7], 18_000, 'unicode');

        $this->assertSame(0, DB::table('agency_seo_geo_points')->where('status', 'found')->count());
    }

    // 16. After unlinking, the client can track the search again on their own plan.
    public function test_a_client_can_restart_tracking_on_their_own_plan_after_unlinking(): void
    {
        $this->rankSetup();
        $this->refresh();
        $this->approve(AgencySeoTask::query()->where('action_type', 'rank_package')->firstOrFail());
        $target = SeoRankTarget::query()->firstOrFail();
        $this->unlink();
        $this->plan((int) $this->business()->workspace_id);

        app(SeoRankTargetManager::class)->restart((int) $this->ctx['clientOwner']->user_id, $this->business(), $target->uid);

        $target = $target->fresh();
        $this->assertNull($target->getRawOriginal('agency_approval'));
        $this->assertTrue(AgencyRankApproval::covers($target, $this->business(),
            app(SeoRankEntitlement::class)->planFor($this->business(), CarbonImmutable::now()), app(SeoRankTrackingBudget::class)));
    }

    // Found nearby: work already queued also respects a setting disabled afterwards.
    public function test_a_queued_post_and_review_requests_wait_while_their_automation_is_disabled(): void
    {
        $this->refresh();
        $task = $this->contentTask('gbp_post');
        $item = GbpPublishItem::create(['business_id' => $this->business()->id, 'kind' => GbpPublishItem::KIND_POST,
            'status' => GbpPublishItem::STATUS_APPROVED, 'source' => 'manual', 'body' => 'Queued', 'approved_at' => now(), 'approved_by_user_id' => $this->owner()->id,
            'business_google_location_id' => $this->googleBinding()]);
        AgencySeoContent::query()->where('uid', $task->payload['content'])->update(['published_ref' => 'gbp:'.$item->uid]);
        AgencySeoTask::query()->create(['agency_workspace_id' => $this->agency()->id, 'business_id' => $this->business()->id, 'relationship_id' => $this->ctx['relationship']->id,
            'rule_id' => 'REV-AUTO', 'subject' => '', 'action_type' => 'review_policy', 'category' => 'messaging', 'priority' => 'normal', 'status' => TaskStatus::Completed,
            'title' => 't', 'reason' => 'r', 'expected_benefit' => 'b', 'risk' => 'r', 'evidence' => [], 'payload' => [], 'public_change' => true, 'cost_micros' => 0,
            'recurring_cost' => false, 'input_hash' => 'x']);
        $context = app(\App\Library\AgencySeo\AgencySeoContext::class);
        $this->assertTrue($context->maySend($item, $this->business()));
        $this->assertFalse($context->reviewRequestsHeld($this->business()));

        AgencySeoSetting::query()->create(['agency_workspace_id' => $this->agency()->id, 'policies' => ['gbp_post' => 'disabled', 'customer_messaging' => 'disabled']]);

        $this->assertFalse($context->maySend($item, $this->business()));
        $this->assertSame(GbpPublishItem::STATUS_APPROVED, $item->fresh()->status, 'Held, not lost.');
        $this->assertTrue($context->reviewRequestsHeld($this->business()));
        $this->unlink();
        $this->assertFalse($context->maySend($item->fresh(), $this->business()), 'No longer managed: withdrawn.');
    }

    public function test_only_points_the_provider_certainly_did_not_charge_are_written_off(): void
    {
        config(['seo.rank_tracking.dataforseo' => ['login' => 'l', 'password' => 'p', 'base_url' => 'https://api.dataforseo.test']]);
        \Illuminate\Support\Facades\Http::fakeSequence('api.dataforseo.test/*')
            ->push(['cost' => 0.002, 'tasks' => [['status_code' => 20000, 'result' => [['items' => []]]]]])
            ->push(['cost' => 0, 'tasks' => [['status_code' => 40501]]])
            ->push('Gateway timeout', 504);
        $points = [['lat' => 1.0, 'lng' => 1.0], ['lat' => 2.0, 'lng' => 2.0], ['lat' => 3.0, 'lng' => 3.0]];

        $this->assertSame([[], null, false], app(\App\Library\AgencySeo\Geo\DataForSeoGeoProvider::class)->search('booth', $points));

        $this->maps([]);
        app(GeoScanner::class)->buy((int) $this->agency()->id, $this->business(), (int) $this->ctx['relationship']->id,
            ['keyword' => 'x', 'size' => 3, 'radius' => 5, 'lat' => 1.0, 'lng' => 1.0], 18_000, 'answered');
        $this->app->instance(GeoRankProvider::class, new class implements GeoRankProvider
        {
            public function key(): string
            {
                return 'fake';
            }

            public function configured(): bool
            {
                return true;
            }

            public function search(string $keyword, array $points): array
            {
                return array_map(fn (int $i) => $i < 3 ? false : ($i < 6 ? null : []), array_keys($points));
            }
        });
        $this->app->forgetInstance(GeoScanner::class);
        [, , $cost] = app(GeoScanner::class)->buy((int) $this->agency()->id, $this->business(), (int) $this->ctx['relationship']->id,
            ['keyword' => 'x', 'size' => 3, 'radius' => 5, 'lat' => 1.0, 'lng' => 1.0], 18_000, 'mixed');

        $this->assertSame(12_000, $cost, '3 answered and 3 unknown are billed; 3 refused are not.');
    }

    public function test_text_changed_after_approval_is_never_published(): void
    {
        $this->refresh();
        $task = $this->contentTask('gbp_post');
        $task = $this->approve($task);
        // An edit that slipped in beside the approval.
        $task->update(['proposed_value' => ['v' => 'Text nobody approved.'], 'edited' => true]);
        $this->travelTo($task->scheduled_for->copy()->addMinute());

        app(TaskRunner::class)->sweep();

        $this->assertSame(TaskStatus::AwaitingApproval, $task->fresh()->status);
        $this->assertNull($task->fresh()->approved_by_user_id);
    }

    public function test_approving_and_editing_lock_the_task_before_reading_it(): void
    {
        $this->refresh();
        $task = $this->contentTask('gbp_post');
        $locks = 0;
        DB::listen(function ($query) use (&$locks) {
            $locks += (int) (str_contains($query->sql, 'from `agency_seo_tasks`') && str_contains($query->sql, '`uid` = ?') && str_ends_with($query->sql, 'for update'));
        });

        $task = app(Approvals::class)->edit($this->owner(), $this->agency(), $task->uid, 'Edited text.');
        $this->approve($task);

        $this->assertSame(2, $locks);
    }

    public function test_a_booking_from_a_search_visit_is_counted_although_it_carries_no_referrer(): void
    {
        $property = DB::table('website_analytics_properties')->insertGetId(['public_key' => 'k', 'owner_type' => 'website', 'workspace_id' => $this->business()->workspace_id,
            'business_id' => $this->business()->id, 'collection_started_at' => now()->subYear(), 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['pageview', 'www.google.com', 'search'], ['booking_confirmed', null, 'search'], ['pageview', null, 'direct'], ['booking_confirmed', null, 'direct']] as [$kind, $referrer, $session]) {
            DB::table('website_analytics_events')->insert(['property_id' => $property, 'dedupe_key' => $kind.$session, 'kind' => $kind,
                'referrer_host' => $referrer, 'session_id' => $session, 'occurred_at' => now()->subDay(), 'path' => '/']);
        }

        $counts = \App\Library\AgencySeo\OrganicTraffic::counts([$property], now()->subDays(30));

        $this->assertSame(['visits' => 1, 'enquiries' => 0, 'bookings' => 1], $counts);
    }

    public function test_an_accepted_google_change_is_recorded_even_when_the_read_back_fails(): void
    {
        $fake = $this->googleProfile();
        config(['agency_seo.gbp_writes.enabled' => true]);
        $fake->profile['profile'] = ['description' => 'Booths.'];
        $this->refresh();
        $fake->failure = 'read';

        $task = $this->approve($this->task('GBP-DESCRIPTION'));

        $this->assertSame(TaskStatus::Scheduled, $task->status, (string) $task->failure_reason);
        $this->assertSame(['before' => 'Booths.'], $task->rollback);
        $fake->failure = null;
        app(TaskRunner::class)->verify();
        $this->assertSame(TaskStatus::Verified, $task->fresh()->status);
    }

    public function test_a_google_change_whose_answer_was_lost_is_not_reported_as_failed(): void
    {
        $fake = $this->googleProfile();
        config(['agency_seo.gbp_writes.enabled' => true]);
        $fake->profile['profile'] = ['description' => 'Booths.'];
        $this->refresh();
        $fake->failure = 'patch';
        $task = $this->approve($this->task('GBP-DESCRIPTION'));
        $this->travel(10)->minutes();

        app(TaskRunner::class)->sweep();

        $this->assertSame(TaskStatus::Verified, $task->fresh()->status, (string) $task->fresh()->failure_reason);
        $this->assertSame(['before' => 'Booths.'], $task->fresh()->rollback);
        $this->assertCount(1, $fake->writes, 'Sent once.');
    }

    public function test_agency_authorized_drafting_uses_the_agencys_ai_budget_for_a_client_without_a_plan(): void
    {
        $fake = new \App\Library\Ai\Providers\FakeAiCompletionClient;
        $this->app->instance(\App\Library\Ai\Contracts\AiCompletionClient::class, $fake);
        config(['services.openai.active' => true, 'agency_seo.ai_content.enabled' => true]);
        $fake->setDefaultResult(\App\Library\Ai\AiCompletionResult::success(content: 'Photo booth hire for your next event. Ask us about dates.', providerModel: 'fake', inputTokens: 100, outputTokens: 20));
        app(SpendGate::class)->authorize($this->owner(), $this->agency(), $this->ctx['clientBusiness'], SpendGate::AI_CONTENT, [], 2_000_000);

        $this->refresh();

        $entry = DB::table('ai_usage_ledger')->first();
        $this->assertNotNull($entry, 'The client has no plan of its own.');
        $this->assertSame([(int) $this->agency()->id, (int) $this->business()->id], [(int) $entry->workspace_id, (int) $entry->business_id]);
        $this->assertTrue(AgencySeoContent::query()->where('source', 'ai')->exists());
    }

    public function test_a_post_without_a_photo_can_be_approved_again_once_there_is_one(): void
    {
        $this->googleProfile();
        $this->refresh();
        $task = $this->publishContent($this->contentTask('gbp_post'));

        $this->assertSame(TaskStatus::Blocked, $task->status);
        $this->assertTrue($task->payload['retry']);
        $this->assertStringContainsString('photo', $task->failure_reason);
        $this->assertSame(0, GbpPublishItem::query()->count());
    }

    public function test_published_sections_keep_their_lists_and_headings(): void
    {
        $content = new AgencySeoContent(['type' => 'service_page', 'title' => 'Booths', 'body' => "Intro.\n\n## Details\nRight under the heading.\n\n- One\n- Two"]);

        $data = \App\Library\AgencySeo\Content\ContentPublisher::sections($content)[0]['data'];

        $this->assertSame(\App\Library\Website\Setup\PageContent::plain($data['blocks']), $data['body']);
        $this->assertSame(['paragraph', 'heading', 'paragraph', 'list'], array_column($data['blocks'], 'type'));
        $html = view('public.website.components.text', ['data' => $data, 'assetsByUid' => [], 'pageUrls' => []])->render();
        $this->assertStringContainsString('<li>', $html);
        $this->assertStringNotContainsString('- One', $html);
    }

    public function test_a_report_only_shows_map_scans_from_its_own_period(): void
    {
        $this->maps([]);
        app(GeoScanner::class)->buy((int) $this->agency()->id, $this->business(), (int) $this->ctx['relationship']->id,
            ['keyword' => 'booth', 'size' => 3, 'radius' => 5, 'lat' => 1.0, 'lng' => 1.0], 18_000, 'now');

        $this->assertArrayHasKey('booth', \App\Library\AgencySeo\GeoTrends::series((int) $this->business()->id));
        $this->assertSame([], \App\Library\AgencySeo\GeoTrends::series((int) $this->business()->id, 12, now()->startOfMonth()->subMonth()));
    }

    public function test_disabled_post_and_reply_preparation_prepare_nothing_of_that_kind(): void
    {
        AgencySeoSetting::query()->create(['agency_workspace_id' => $this->agency()->id, 'policies' => ['post_preparation' => 'disabled', 'reply_preparation' => 'disabled']]);
        GbpPublishItem::create(['business_id' => $this->business()->id, 'kind' => GbpPublishItem::KIND_REVIEW_REPLY, 'status' => GbpPublishItem::STATUS_DRAFT,
            'source' => 'manual', 'body' => 'Thank you.', 'review_resource_name' => 'r/1', 'review_rating' => 5, 'business_google_location_id' => $this->googleBinding()]);

        $this->refresh();

        $this->assertSame(0, AgencySeoContent::query()->where('type', 'gbp_post')->count());
        $this->assertTrue(AgencySeoContent::query()->exists(), 'Other content continues.');
        $this->assertSame(0, AgencySeoTask::query()->where('rule_id', 'REV-REPLY')->count());
    }

    public function test_tasks_waiting_for_a_person_do_not_take_places_in_the_verification_batch(): void
    {
        $this->refresh();
        $task = $this->contentTask('gbp_post');
        $task->update(['status' => TaskStatus::Blocked, 'executed_at' => now()]);
        $this->travel(1)->hours();
        $read = 0;
        DB::listen(function ($query) use (&$read) {
            $read += (int) str_contains($query->sql, 'update `agency_seo_tasks`');
        });

        app(TaskRunner::class)->verify();

        $this->assertSame(0, $read);
    }

    public function test_figures_for_a_property_replaced_during_the_sync_are_thrown_away(): void
    {
        $client = new FakeGoogleSeoClient;
        $this->app->instance(GoogleSeoClient::class, $client);
        BusinessGoogleConnection::create(['business_id' => $this->business()->id, 'state' => \App\Enums\GoogleBusinessProfile\GoogleConnectionState::Active,
            'product' => 'search_console', 'refresh_token_encrypted' => 'token', 'granted_scopes' => 'x', 'connected_at' => now()]);
        app(GoogleSeoConnector::class)->select($this->business(), \App\Enums\GoogleBusinessProfile\GoogleConnectionProduct::SearchConsole, 'sc-domain:snapbooth.test', (int) $this->owner()->id);
        $client->whileAnswering = fn () => DB::table('seo_google_properties')->update(['property_id' => 'sc-domain:other.test']);

        $this->assertSame(0, app(GoogleSeoSync::class)->sync($this->business()));
        $this->assertSame(0, DB::table('seo_google_metrics')->count());
        $this->assertNull(DB::table('seo_google_properties')->value('last_synced_at'));
    }

    public function test_paused_clients_do_not_take_places_in_the_due_batch(): void
    {
        $this->refresh();
        $task = $this->contentTask('gbp_post');
        $task = $this->approve($task);
        AgencySeoClientSetting::query()->updateOrCreate(['agency_workspace_id' => $this->agency()->id, 'business_id' => $this->business()->id], ['paused_at' => now()]);
        $this->travelTo($task->scheduled_for->copy()->addMinute());

        $this->assertSame(0, app(TaskRunner::class)->sweep(), 'Held work takes no place in the batch.');
        $this->assertSame(TaskStatus::Approved, $task->fresh()->status);
    }

    public function test_scheduled_report_preparation_respects_the_setting_and_the_pause(): void
    {
        AgencySeoSetting::query()->create(['agency_workspace_id' => $this->agency()->id, 'policies' => ['reports' => 'disabled']]);
        $this->artisan('agency-seo:run', ['step' => 'reports'])->assertSuccessful();
        $this->assertSame(0, DB::table('agency_seo_reports')->count());

        AgencySeoSetting::query()->update(['policies' => null]);
        AgencySeoClientSetting::query()->updateOrCreate(['agency_workspace_id' => $this->agency()->id, 'business_id' => $this->business()->id], ['paused_at' => now()]);
        $this->artisan('agency-seo:run', ['step' => 'reports'])->assertSuccessful();
        $this->assertSame(0, DB::table('agency_seo_reports')->count());
    }

    public function test_links_on_a_page_with_a_base_address_are_resolved_from_it(): void
    {
        $root = sys_get_temp_dir().'/mg-base-'.bin2hex(random_bytes(4));
        mkdir($root.'/site/blog/topic', 0777, true);
        mkdir($root.'/site/contact', 0777, true);
        file_put_contents($root.'/site/contact/index.html', '<html><head><title>Contact</title></head><body></body></html>');
        file_put_contents($root.'/site/blog/topic/index.html', '<html><head><base href="/"><title>Topic</title></head><body><a href="contact/">Contact</a></body></html>');
        $analyzer = new class($root) extends \App\Library\AgencySeo\StaticSiteAnalyzer
        {
            public function __construct(private string $dir) {}

            public function root(string $site): string
            {
                return $this->dir;
            }
        };

        $report = $analyzer->analyze('demo');
        \Illuminate\Support\Facades\File::deleteDirectory($root);

        $this->assertSame([], $report['broken_links']);
        $this->assertSame(['/contact'], collect($report['pages'])->firstWhere('slug', 'blog/topic')['links']);
    }

    public function test_a_video_or_logo_is_never_used_as_a_post_photo(): void
    {
        $this->googleProfile();
        $this->galleryAsset('video/mp4');
        $this->refresh();

        $task = $this->publishContent($this->contentTask('gbp_post'));

        $this->assertSame(TaskStatus::Blocked, $task->status);
        $this->assertSame(0, GbpPublishItem::query()->count());
    }

    public function test_content_saved_to_a_draft_completes_once_the_owner_publishes_the_website(): void
    {
        $website = $this->builderSite();
        $this->refresh();
        $home = $website->pages()->where('is_home', true)->first();
        $website->pages()->whereKey($home->id)->update(['title' => 'An unpublished edit']);

        $task = $this->publishContent($this->contentTask('service_page'));
        $this->assertSame(TaskStatus::Blocked, $task->status, (string) $task->failure_reason);
        app(TaskRunner::class)->verify();
        $this->assertSame(TaskStatus::Blocked, $task->fresh()->status, 'Not published yet.');

        app(WebsitePublisher::class)->publish($website->fresh(), (int) $this->owner()->id);
        app(TaskRunner::class)->verify();

        $this->assertSame(TaskStatus::Verified, $task->fresh()->status);
        $this->assertNotNull(AgencySeoContent::query()->where('uid', $task->payload['content'])->value('published_at'));
    }

    public function test_a_refresh_after_the_owner_publishes_completes_the_change_instead_of_dropping_it(): void
    {
        $website = $this->builderSite();
        $this->refresh();
        $website->pages()->where('is_home', true)->update(['title' => 'An unpublished edit']);
        $task = $this->approve($this->task('WEB-META'));
        $this->assertSame(TaskStatus::Blocked, $task->status, (string) $task->failure_reason);
        app(WebsitePublisher::class)->publish($website->fresh(), (int) $this->owner()->id);

        $this->refresh();

        $this->assertSame(TaskStatus::Verified, $task->fresh()->status);
    }

    public function test_a_post_google_rejects_can_be_corrected_and_sent_again(): void
    {
        $this->galleryAsset('image/jpeg');
        $this->googleProfile();
        $this->refresh();
        $task = $this->publishContent($this->contentTask('gbp_post'));
        $this->assertSame(TaskStatus::Scheduled, $task->status, (string) $task->failure_reason);
        $content = AgencySeoContent::query()->where('uid', $task->payload['content'])->firstOrFail();
        $this->assertNull($content->published_at, 'Queued is not published.');
        GbpPublishItem::query()->update(['status' => GbpPublishItem::STATUS_FAILED, 'failure_reason' => 'invalid']);
        app(TaskRunner::class)->verify();
        $this->assertSame(TaskStatus::Failed, $task->fresh()->status);

        app(Approvals::class)->retry($this->owner(), $this->agency(), $task->uid);
        $task = $this->publishContent($task->fresh());

        $this->assertSame(TaskStatus::Scheduled, $task->status, (string) $task->failure_reason);
        $this->assertSame(1, GbpPublishItem::query()->where('status', GbpPublishItem::STATUS_APPROVED)->count());
    }

    private function galleryAsset(string $mime): void
    {
        $website = Website::query()->where('business_id', $this->business()->id)->first() ?? $this->builderSite();
        DB::table('website_assets')->insert(['uid' => (string) \Illuminate\Support\Str::uuid(), 'website_id' => $website->id, 'disk' => 'public', 'path' => 'a.jpg',
            'mime_type' => $mime, 'size' => 10, 'purpose' => \App\Enums\Website\WebsiteAssetPurpose::Gallery->value, 'first_published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function googleBinding(): int
    {
        $this->googleProfile();

        return (int) BusinessGoogleLocation::query()->value('id');
    }
}
