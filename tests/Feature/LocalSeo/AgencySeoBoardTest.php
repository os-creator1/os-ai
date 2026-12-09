<?php

namespace Tests\Feature\LocalSeo;

use App\Library\LocalSeo\AgencySeoBoard;
use App\Models\Business;
use App\Models\BusinessEventFollowUp;
use App\Models\GbpPublishItem;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/**
 * Agency → Client SEO (docs/product/AGENCY-SEO-BOARD.md): the "SEO this week" rules, the client set (active
 * relationships only), map-rank drops, and bulk approval of client Google drafts.
 */
class AgencySeoBoardTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        config(['google_business_profile.publishing.enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function facts(array $overrides = []): array
    {
        return array_merge([
            'gbp_connected' => true, 'gbp_verified' => true, 'gbp_drafts' => 0, 'events_pending' => 0, 'review_link' => true,
            'auto_reviews' => true, 'reviews_30d' => 4, 'website_published' => true, 'audit_critical' => 0, 'citations_wrong' => 0,
            'tracked_keywords' => 3, 'rank_drops' => [], 'best_local_position' => 2,
        ], $overrides);
    }

    public function test_a_client_on_track_has_nothing_to_do(): void
    {
        $this->assertSame([], AgencySeoBoard::actions(self::facts()));
    }

    public function test_actions_follow_the_ranking_impact_order(): void
    {
        $keys = array_column(AgencySeoBoard::actions(self::facts([
            'gbp_connected' => false, 'gbp_drafts' => 2, 'events_pending' => 1, 'review_link' => false, 'website_published' => false,
            'citations_wrong' => 1, 'tracked_keywords' => 0,
            'rank_drops' => [['phrase' => 'photo booth rental toronto', 'from' => 2, 'to' => 6]],
        ])), 'key');

        $this->assertSame(['connect_google', 'rank_drop', 'approve_google', 'event_photos', 'review_link', 'publish_website',
            'fix_citations', 'track_keywords'], $keys);

        $texts = array_column(AgencySeoBoard::actions(self::facts(['gbp_verified' => false, 'auto_reviews' => false, 'audit_critical' => 1])), 'text');
        $this->assertSame([
            'Their Google location is not verified: finish verification on Google',
            'Turn on automatic review requests after every event',
            'Fix 1 critical website issue',
        ], $texts);
    }

    public function test_the_board_shows_only_this_agencys_active_clients_with_their_week(): void
    {
        $first = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $agency = $first['agencyWorkspace'];
        $second = $this->createAgencyManagedClient($agency, 'Glow Booths', 'Glow');
        $stranger = $this->createIndependentWorkspaceBusiness(businessName: 'Not A Client', workspaceName: 'Other');
        $this->pendingEvent($first['clientBusiness']);

        $this->authenticateAs($first['agencyOwner']);
        $page = $this->get(route('customer.workspaces.agency.seo.index', [$agency->uid]))->assertOk();

        $page->assertSee('Snap Booth Co')->assertSee('Glow Booths')->assertDontSee('Not A Client');
        $page->assertSee('Connect their Google Business Profile');
        $page->assertSee('Add venue and photos for 1 finished event');

        // Another customer, and a client owner, cannot open the agency board.
        $this->authenticateAs($stranger['customer']);
        $this->get(route('customer.workspaces.agency.seo.index', [$agency->uid]))->assertNotFound();
        $this->authenticateAs($second['clientOwner']);
        $this->get(route('customer.workspaces.agency.seo.index', [$agency->uid]))->assertNotFound();
    }

    public function test_the_board_costs_the_same_queries_for_one_client_as_for_three(): void
    {
        $first = $this->createAgencyManagedClient(clientBusinessName: 'One', clientWorkspaceName: 'W1');
        $agency = $first['agencyWorkspace'];
        $board = app(AgencySeoBoard::class);

        DB::enableQueryLog();
        $board->rows($agency->fresh());
        $one = count(DB::getQueryLog());

        $this->createAgencyManagedClient($agency, 'Two', 'W2');
        $this->createAgencyManagedClient($agency, 'Three', 'W3');
        DB::flushQueryLog();
        $board->rows($agency->fresh());

        $this->assertSame($one, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    public function test_a_map_rank_drop_is_reported_with_its_keyword(): void
    {
        $client = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $business = $client['clientBusiness'];
        $this->rankSeries($business, 'photo booth rental toronto', [2, 6]);
        $this->rankSeries($business, 'photo booth mississauga', [3, 4]);
        $this->rankSeries($business, 'wedding photo booth', [5, null]);

        $row = collect(app(AgencySeoBoard::class)->rows($client['agencyWorkspace']->fresh()))->sole();

        $this->assertSame([
            ['phrase' => 'photo booth rental toronto', 'from' => 2, 'to' => 6],
            ['phrase' => 'wedding photo booth', 'from' => 5, 'to' => 'not shown'],
        ], collect($row['facts']['rank_drops'])->sortBy('phrase')->values()->all());
        $this->assertSame(4, $row['facts']['best_local_position']);
        $this->assertContains('"photo booth rental toronto" fell from #2 to #6 on the map', array_column($row['actions'], 'text'));
    }

    public function test_inactive_clients_and_untracked_or_stale_keywords_do_not_show(): void
    {
        $client = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $agency = $client['agencyWorkspace'];
        $closed = $this->createAgencyManagedClient($agency, 'Closed Booths', 'Closed');
        DB::table('businesses')->where('id', $closed['clientBusiness']->id)->update(['status' => \App\Enums\Business\BusinessStatus::Inactive->value]);

        $business = $client['clientBusiness'];
        $this->rankSeries($business, 'photo booth stopped', [1]);
        DB::table('seo_rank_targets')->where('business_id', $business->id)->update(['tracking_state' => 'stopped']);
        $this->rankSeries($business, 'photo booth current', [7]);

        $rows = app(AgencySeoBoard::class)->rows($agency->fresh());

        $this->assertSame(['Snap Booth Co'], array_map(fn (array $row) => $row['business']->name, $rows));
        $this->assertSame(7, $rows[0]['facts']['best_local_position']);
        $this->assertNull(app(AgencySeoBoard::class)->business($agency->fresh(), $closed['clientBusiness']->uid));
    }

    public function test_only_the_newest_two_checks_decide_a_drop(): void
    {
        $client = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        // 21 days ago #1, 14 days ago #9, 7 days ago #8: no drop now (9 -> 8), and #8 is "almost top 3".
        $this->rankSeries($client['clientBusiness'], 'photo booth toronto', [1, 9, 8]);

        $facts = collect(app(AgencySeoBoard::class)->rows($client['agencyWorkspace']->fresh()))->sole()['facts'];

        $this->assertSame([], $facts['rank_drops']);
        $this->assertSame([['phrase' => 'photo booth toronto', 'position' => 8]], $facts['almost_top3']);
    }

    public function test_bulk_approval_is_refused_while_publishing_is_off(): void
    {
        $client = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $mine = $this->draft($client['clientBusiness'], 'L1');
        config(['google_business_profile.publishing.enabled' => false]);

        $this->authenticateAs($client['agencyOwner']);
        $this->post(route('customer.workspaces.agency.seo.approve', [$client['agencyWorkspace']->uid]), ['items' => [$mine->uid]])
            ->assertRedirect(route('customer.workspaces.agency.seo.index', [$client['agencyWorkspace']->uid]));

        $this->assertSame(GbpPublishItem::STATUS_DRAFT, $mine->fresh()->status);
    }

    public function test_bulk_approval_reaches_only_this_agencys_clients(): void
    {
        $client = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $agency = $client['agencyWorkspace'];
        $stranger = $this->createIndependentWorkspaceBusiness(businessName: 'Not A Client', workspaceName: 'Other');
        $mine = $this->draft($client['clientBusiness'], 'L1');
        $theirs = $this->draft($stranger['business'], 'L2');

        $this->authenticateAs($client['agencyOwner']);
        $this->get(route('customer.workspaces.agency.seo.index', [$agency->uid]))->assertOk()
            ->assertSee('Google drafts waiting for approval (1)')->assertSee('Thanks for the kind words!');

        $this->post(route('customer.workspaces.agency.seo.approve', [$agency->uid]), ['items' => [$mine->uid, $theirs->uid]])
            ->assertRedirect(route('customer.workspaces.agency.seo.index', [$agency->uid]));

        $this->assertSame(GbpPublishItem::STATUS_APPROVED, $mine->fresh()->status);
        $this->assertSame((int) $client['agencyOwner']->user_id, (int) $mine->fresh()->approved_by_user_id);
        $this->assertSame(GbpPublishItem::STATUS_DRAFT, $theirs->fresh()->status);
    }

    private function pendingEvent(Business $business): void
    {
        BusinessEventFollowUp::create([
            'business_id' => $business->id, 'source_type' => BusinessEventFollowUp::SOURCE_APPOINTMENT, 'source_id' => random_int(1, 999999),
            'event_date' => '2026-12-08', 'status' => BusinessEventFollowUp::STATUS_PENDING,
        ]);
    }

    private function draft(Business $business, string $locationId): GbpPublishItem
    {
        $location = \App\Models\BusinessLocation::create([
            'business_id' => $business->id, 'name' => 'Main', 'service_mode' => \App\Enums\Business\BusinessServiceMode::Storefront,
            'address_line_1' => '1 Main St', 'city' => 'Toronto', 'region' => 'ON', 'postal_code' => 'M5V 1A1', 'country_code' => 'CA',
            'public_address' => true, 'is_primary' => true,
        ]);
        $connection = \App\Models\BusinessGoogleConnection::create([
            'business_id' => $business->id, 'state' => \App\Enums\GoogleBusinessProfile\GoogleConnectionState::Active,
            'refresh_token_encrypted' => 'plain-refresh-token-value', 'granted_scopes' => 'https://www.googleapis.com/auth/business.manage',
            'connected_at' => now(),
        ]);
        $bindingId = \App\Models\BusinessGoogleLocation::create([
            'business_google_connection_id' => $connection->id, 'business_id' => $business->id, 'business_location_id' => $location->id,
            'provider_account_resource_name' => 'accounts/A1', 'provider_location_resource_name' => 'locations/' . $locationId,
            'has_voice_of_merchant' => true,
        ])->id;

        return GbpPublishItem::create([
            'business_id' => $business->id, 'business_google_location_id' => $bindingId, 'kind' => GbpPublishItem::KIND_REVIEW_REPLY,
            'status' => GbpPublishItem::STATUS_DRAFT, 'source' => GbpPublishItem::SOURCE_REVIEW, 'body' => 'Thanks for the kind words!',
            'review_resource_name' => 'accounts/A1/locations/' . $locationId . '/reviews/R1', 'review_rating' => 5,
        ]);
    }

    /** @param  list<int|null>  $positions  oldest first; null = not in the map results */
    private function rankSeries(Business $business, string $phrase, array $positions): void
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

        foreach ($positions as $i => $position) {
            $runId = DB::table('seo_rank_check_runs')->insertGetId([
                'uid' => (string) Str::uuid(), 'business_id' => $business->id, 'seo_rank_target_id' => $targetId, 'check_type' => 'local',
                'trigger' => 'scheduled', 'idempotency_key' => (string) Str::uuid(), 'state' => 'completed', 'provider' => 'dataforseo',
                'depth' => 20, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('seo_rank_observations')->insert([
                'business_id' => $business->id, 'seo_rank_target_id' => $targetId, 'seo_rank_check_run_id' => $runId, 'check_type' => 'local',
                'status' => $position === null ? 'not_found' : 'found', 'position' => $position, 'depth_checked' => 20,
                'provider' => 'dataforseo', 'search_location_code' => 1002451, 'device' => 'mobile',
                'checked_at' => now()->subDays(7 * (count($positions) - $i)), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
