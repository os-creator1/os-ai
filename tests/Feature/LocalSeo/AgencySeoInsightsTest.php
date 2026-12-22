<?php

namespace Tests\Feature\LocalSeo;

use App\Enums\Business\BusinessIndustry;
use App\Jobs\LocalSeo\SendAgencySeoDigest;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Models\Business;
use App\Models\BusinessGoogleConnection;
use App\Models\BusinessGoogleLocation;
use App\Models\BusinessLocation;
use App\Models\GbpPublishItem;
use App\Models\Notifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/**
 * Agency → Client SEO, second half (docs/product/AGENCY-SEO-BOARD.md): "almost top 3" searches, the main Google
 * category check, the printable monthly client report and the weekly agency alert.
 */
class AgencySeoInsightsTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    private int $locations = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_wrong_category_and_almost_top3_searches_rank_in_the_week(): void
    {
        $actions = AgencySeoBoard::actions([
            'gbp_connected' => true, 'gbp_verified' => true, 'gbp_drafts' => 1, 'events_pending' => 0, 'review_link' => true,
            'auto_reviews' => true, 'reviews_30d' => 4, 'website_published' => true, 'audit_critical' => 0, 'citations_wrong' => 0,
            'tracked_keywords' => 3, 'best_local_position' => 5, 'gbp_category' => 'Wedding photographer',
            'rank_drops' => [['phrase' => 'photo booth toronto', 'from' => 2, 'to' => 7]],
            'almost_top3' => [['phrase' => 'photo booth rental oakville', 'position' => 5]],
        ]);

        $this->assertSame(['gbp_category', 'rank_drop', 'approve_google', 'almost_top3'], array_column($actions, 'key'));
        $this->assertSame('Check whether "Wedding photographer" describes their main business. Keep it if accurate. Use secondary categories only for real additional services.', $actions[0]['text']);
        $this->assertStringStartsWith('"photo booth rental oakville" is #5 on the map', $actions[3]['text']);
    }

    public function test_almost_top3_comes_from_the_newest_map_check_best_first_and_capped(): void
    {
        $client = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $business = $client['clientBusiness'];
        $this->rankSeries($business, 'photo booth a', [[9, 14], [6, 7]]);
        $this->rankSeries($business, 'photo booth b', [[4, 7]]);
        $this->rankSeries($business, 'photo booth c', [[10, 7]]);
        $this->rankSeries($business, 'photo booth d', [[8, 7]]);
        $this->rankSeries($business, 'photo booth top', [[2, 7]]);
        $this->rankSeries($business, 'photo booth far', [[11, 7]]);
        $this->rankSeries($business, 'photo booth old', [[5, 60]]);
        $this->rankSeries($business, 'photo booth dropped', [[1, 14], [5, 7]]);

        $facts = collect(app(AgencySeoBoard::class)->rows($client['agencyWorkspace']->fresh()))->sole()['facts'];

        // Best three of a(6), b(4), c(10), d(8); "dropped" is reported once, as a drop; stale (60 days) is ignored.
        $this->assertSame([
            ['phrase' => 'photo booth b', 'position' => 4],
            ['phrase' => 'photo booth a', 'position' => 6],
            ['phrase' => 'photo booth d', 'position' => 8],
        ], $facts['almost_top3']);
        $this->assertSame([['phrase' => 'photo booth dropped', 'from' => 1, 'to' => 5]], $facts['rank_drops']);
    }

    public function test_the_category_check_reads_only_a_fresh_mirror_of_a_photo_booth_client(): void
    {
        $agency = null;
        $cases = [
            'Wrong Co' => [BusinessIndustry::PhotoBoothService, 'Wedding photographer', true, 'Wedding photographer'],
            'Right Co' => [BusinessIndustry::PhotoBoothService, 'Photo booth rental service', true, null],
            'Stale Co' => [BusinessIndustry::PhotoBoothService, 'Wedding photographer', false, null],
            'Photographer Co' => [BusinessIndustry::Photographer, 'Wedding photographer', true, null],
        ];

        foreach ($cases as $name => [$industry, $category, $fresh]) {
            $client = $this->createAgencyManagedClient($agency, $name, $name . ' W');
            $agency = $client['agencyWorkspace'];
            $client['clientBusiness']->update(['industry' => $industry]);
            $this->binding($client['clientBusiness'], ['primary_category_name' => $category], $fresh);
        }

        $rows = collect(app(AgencySeoBoard::class)->rows($agency->fresh()))->keyBy(fn (array $row) => $row['business']->name);

        foreach ($cases as $name => [, , , $expected]) {
            $this->assertSame($expected, $rows[$name]['facts']['gbp_category'], $name);
        }

        $this->assertTrue(AgencySeoBoard::isPhotoBoothCategory('Photobooth service'));
    }

    public function test_the_monthly_report_shows_the_month_under_the_agency_brand(): void
    {
        $client = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $agency = $client['agencyWorkspace'];
        $business = $client['clientBusiness'];
        DB::table('agency_white_label_settings')->insert([
            'uid' => (string) Str::uuid(), 'agency_workspace_id' => $agency->id, 'is_enabled' => true, 'display_name' => 'Top Spot Marketing',
            'accent_color' => '#123abc', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // October 25 (before November): #8; November 20: #3.
        $this->rankSeries($business, 'photo booth rental toronto', [[8, 45], [3, 19]]);
        $binding = $this->binding($business, [], true);
        GbpPublishItem::create([
            'business_id' => $business->id, 'business_google_location_id' => $binding->id, 'kind' => GbpPublishItem::KIND_POST,
            'status' => GbpPublishItem::STATUS_PUBLISHED, 'source' => GbpPublishItem::SOURCE_WEBSITE_PHOTO, 'body' => 'Another great event!',
            'published_at' => Carbon::parse('2026-11-12 10:00:00'),
        ]);

        $this->authenticateAs($client['agencyOwner']);
        $url = route('customer.workspaces.agency.seo.report', [$agency->uid, $business->uid]);

        $page = $this->get($url . '?month=2026-11')->assertOk();
        $page->assertSee('Top Spot Marketing')->assertSee('Snap Booth Co')->assertSee('November 2026')->assertSee('--accent: #123abc', false);
        $page->assertSeeInOrder(['photo booth rental toronto', '#8', '#3', 'Up 5']);
        $this->assertStringContainsString('<strong>1</strong> Google posts', $page->getContent());
        // The client reads "your", not the board's "their".
        $page->assertSee('Save your Google review link')->assertDontSee('Save their');

        // Default is last month; a future month, another Business, a client owner and a stranger are all refused.
        $this->get($url)->assertOk()->assertSee('November 2026');
        $this->get($url . '?month=2027-01')->assertNotFound();
        $stranger = $this->createIndependentWorkspaceBusiness(businessName: 'Not A Client', workspaceName: 'Other');
        $this->get(route('customer.workspaces.agency.seo.report', [$agency->uid, $stranger['business']->uid]))->assertNotFound();
        $this->authenticateAs($client['clientOwner']);
        $this->get($url)->assertNotFound();
        $this->authenticateAs($stranger['customer']);
        $this->get($url)->assertNotFound();
    }

    public function test_the_weekly_alert_is_one_notification_per_agency_and_only_when_needed(): void
    {
        $busy = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $this->rankSeries($busy['clientBusiness'], 'photo booth toronto', [[2, 14], [7, 7]]);
        $this->rankSeries($busy['clientBusiness'], 'photo booth oakville', [[5, 7]]);

        (new SendAgencySeoDigest())->handle(app(AgencySeoBoard::class), app(\App\Library\Workspace\AgencyClientRelationshipManager::class));
        (new SendAgencySeoDigest())->handle(app(AgencySeoBoard::class), app(\App\Library\Workspace\AgencyClientRelationshipManager::class));

        $sent = Notifications::query()->where('notification_type', SendAgencySeoDigest::NOTIFICATION_TYPE)->get();
        $this->assertCount(1, $sent);
        $this->assertSame((int) $busy['agencyWorkspace']->owner_user_id, (int) $sent->sole()->user_id);
        $this->assertStringContainsString('1 map drop (Snap Booth Co)', $sent->sole()->message);
        $this->assertStringContainsString('1 search just outside the top 3 (Snap Booth Co)', $sent->sole()->message);

        // Clients on track: no alert at all.
        $this->assertNull(SendAgencySeoDigest::message([
            ['business' => $busy['clientBusiness'], 'actions' => [['key' => 'connect_google']]],
        ]));
    }

    /** @param  list<array{0: int|null, 1: int}>  $checks  [position (null = not shown), days ago], oldest first */
    private function rankSeries(Business $business, string $phrase, array $checks): void
    {
        $keywordId = DB::table('seo_keywords')->insertGetId([
            'uid' => (string) Str::uuid(), 'business_id' => $business->id, 'phrase' => $phrase, 'phrase_normalized' => $phrase,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $locationId = DB::table('seo_rank_locations')->value('id') ?? DB::table('seo_rank_locations')->insertGetId([
            'provider' => 'dataforseo', 'location_code' => 1002451, 'location_name' => 'Toronto,Ontario,Canada', 'country_iso' => 'CA',
            'location_type' => 'City', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $targetId = DB::table('seo_rank_targets')->insertGetId([
            'uid' => (string) Str::uuid(), 'business_id' => $business->id, 'seo_keyword_id' => $keywordId, 'provider' => 'dataforseo',
            'seo_rank_location_id' => $locationId, 'search_location_code' => 1002451, 'tracking_state' => 'tracking',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ($checks as [$position, $daysAgo]) {
            $runId = DB::table('seo_rank_check_runs')->insertGetId([
                'uid' => (string) Str::uuid(), 'business_id' => $business->id, 'seo_rank_target_id' => $targetId, 'check_type' => 'local',
                'trigger' => 'scheduled', 'idempotency_key' => (string) Str::uuid(), 'state' => 'completed', 'provider' => 'dataforseo',
                'depth' => 20, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('seo_rank_observations')->insert([
                'business_id' => $business->id, 'seo_rank_target_id' => $targetId, 'seo_rank_check_run_id' => $runId, 'check_type' => 'local',
                'status' => $position === null ? 'not_found' : 'found', 'position' => $position, 'depth_checked' => 20,
                'provider' => 'dataforseo', 'search_location_code' => 1002451, 'device' => 'mobile',
                'checked_at' => now()->subDays($daysAgo), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** @param  array<string, mixed>  $mirror */
    private function binding(Business $business, array $mirror, bool $fresh): BusinessGoogleLocation
    {
        $n = ++$this->locations;
        $location = BusinessLocation::create([
            'business_id' => $business->id, 'name' => 'Main', 'service_mode' => \App\Enums\Business\BusinessServiceMode::Storefront,
            'address_line_1' => '1 Main St', 'city' => 'Toronto', 'region' => 'ON', 'postal_code' => 'M5V 1A1', 'country_code' => 'CA',
            'public_address' => true, 'is_primary' => true,
        ]);
        $connection = BusinessGoogleConnection::create([
            'business_id' => $business->id, 'state' => \App\Enums\GoogleBusinessProfile\GoogleConnectionState::Active,
            'refresh_token_encrypted' => 'plain-refresh-token-value', 'granted_scopes' => 'https://www.googleapis.com/auth/business.manage',
            'connected_at' => now(),
        ]);

        return BusinessGoogleLocation::create([
            'business_google_connection_id' => $connection->id, 'business_id' => $business->id, 'business_location_id' => $location->id,
            'provider_account_resource_name' => 'accounts/A' . $n, 'provider_location_resource_name' => 'locations/L' . $n,
            'has_voice_of_merchant' => true,
            'profile_mirror' => $mirror === [] ? null : $mirror,
            'mirror_fetched_at' => $mirror === [] ? null : now()->subDay(),
            'mirror_expires_at' => $mirror === [] ? null : ($fresh ? now()->addDays(10) : now()->subHour()),
        ]);
    }
}
