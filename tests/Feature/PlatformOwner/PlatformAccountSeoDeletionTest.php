<?php

namespace Tests\Feature\PlatformOwner;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Enums\PlatformOwner\AccountClosureState;
use App\Library\PlatformOwner\AccountDeletion\PlatformAccountAssessor;
use App\Library\PlatformOwner\AccountDeletion\PlatformAccountClosureManager;
use App\Models\PlatformAccountClosure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\PlatformOwner\Concerns\PlatformOwnerFixtures;
use Tests\TestCase;

/**
 * Account deletion for the Agency SEO and SEO Google data: what is erased,
 * what the Agency keeps as its spending record, and that neither side of an
 * Agency relationship can destroy the other's records.
 */
class PlatformAccountSeoDeletionTest extends TestCase
{
    use RefreshDatabase;
    use PlatformOwnerFixtures;

    private const BUSINESS_DATA = ['gbp_change_notices', 'agency_seo_keyword_metrics', 'agency_seo_gbp_audits', 'agency_seo_site_changes', 'seo_google_metrics', 'seo_google_properties'];

    private User $admin;

    private array $ctx;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->bootPlatformOwnerFixtures();
        $this->admin = $this->actingAsPlatformOwner(array_merge($this->ownerPermissions, ['view customer', 'delete customer']));
        $this->ctx = $this->createAgencyManagedClient();
    }

    private function closeAccount(User $user): PlatformAccountClosure
    {
        $fingerprint = app(PlatformAccountAssessor::class)->assess($user)['fingerprint'];

        return app(PlatformAccountClosureManager::class)->request($this->admin->id, $user->uid, $user->email, 'Asked to leave.', $fingerprint);
    }

    private function deletePermanently(User $user): PlatformAccountClosure
    {
        $fingerprint = app(PlatformAccountAssessor::class)->assess($user)['fingerprint'];

        return app(PlatformAccountClosureManager::class)->requestPermanent($this->admin->id, $user->uid, $user->email, 'Asked to leave.', $fingerprint);
    }

    /** One row in each of the Business's own SEO tables. */
    private function seedBusinessData(int $businessId): void
    {
        DB::table('gbp_change_notices')->insert(['business_id' => $businessId, 'ref' => 'item:'.$businessId,
            'summary' => 'Published', 'occurred_at' => now()]);
        DB::table('agency_seo_keyword_metrics')->insert(['business_id' => $businessId, 'phrase' => 'photo booth', 'location_code' => 2124, 'volume' => 90, 'fetched_at' => now()]);
        DB::table('agency_seo_gbp_audits')->insert(['business_id' => $businessId, 'business_google_location_id' => 1, 'data' => '{"phone":"416-555-0100"}', 'fetched_at' => now()]);
        DB::table('agency_seo_site_changes')->insert(['uid' => (string) Str::uuid(), 'business_id' => $businessId, 'site_key' => 'snap-' . $businessId, 'path' => '/',
            'kind' => 'title', 'value' => '{"text":"New title"}', 'version' => 1, 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('seo_google_properties')->insert(['business_id' => $businessId, 'product' => 'search_console', 'property_id' => 'sc-domain:snap.test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('seo_google_metrics')->insert(['business_id' => $businessId, 'product' => 'search_console', 'date' => now()->toDateString(), 'dimension' => 'total', 'item_hash' => sha1(''), 'clicks' => 4]);
    }

    /** The Agency's own rows about one client: an approval, spend under it and a drafted article. */
    private function seedAgencyWork(int $agencyId, int $businessId, string $spendStatus = 'spent', string $kind = 'keyword_research'): void
    {
        DB::table('agency_seo_authorizations')->insert(['agency_workspace_id' => $agencyId, 'business_id' => $businessId, 'kind' => $kind,
            'terms' => '{"recipients":["someone@client.test"]}', 'max_monthly_micros' => 5_000_000, 'approved_by_user_id' => $this->ctx['agencyOwner']->user->id,
            'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('agency_seo_spend')->insert(['agency_workspace_id' => $agencyId, 'business_id' => $businessId, 'kind' => $kind, 'micros' => 1200,
            'status' => $spendStatus, 'idempotency_key' => $spendStatus . '-' . Str::random(12), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('agency_seo_contents')->insert(['uid' => (string) Str::uuid(), 'agency_workspace_id' => $agencyId, 'business_id' => $businessId, 'relationship_id' => 1,
            'type' => 'article', 'slot_key' => 'slot-' . $businessId, 'title' => 'Draft', 'body' => 'Text', 'scheduled_for' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function rows(string $table, string $column, int $id): int
    {
        return DB::table($table)->where($column, $id)->count();
    }

    public function test_deleting_a_client_erases_its_seo_data_and_keeps_the_agencys_spending_record(): void
    {
        $agencyId = (int) $this->ctx['agencyWorkspace']->id;
        $client = (int) $this->ctx['clientBusiness']->id;
        $bystander = (int) $this->createAgencyManagedClient()['clientBusiness']->id;

        $this->seedBusinessData($client);
        $this->seedBusinessData($bystander);
        $this->seedAgencyWork($agencyId, $client);
        // An approval nothing was ever charged under.
        DB::table('agency_seo_authorizations')->insert(['agency_workspace_id' => $agencyId, 'business_id' => $client, 'kind' => 'report_email',
            'terms' => '{}', 'approved_by_user_id' => $this->ctx['agencyOwner']->user->id, 'created_at' => now(), 'updated_at' => now()]);

        $closure = $this->closeAccount($this->ctx['clientOwner']->user);

        $this->assertSame(AccountClosureState::Deleted, $closure->state, json_encode($closure->pending_items));
        foreach (self::BUSINESS_DATA as $table) {
            $this->assertSame(0, $this->rows($table, 'business_id', $client), $table);
            $this->assertSame(1, $this->rows($table, 'business_id', $bystander), "{$table} of another tenant");
        }
        $this->assertSame(0, $this->rows('agency_seo_contents', 'business_id', $client));

        // The Agency paid for it, so it stays in the Agency's books and budget.
        $this->assertSame(1, $this->rows('agency_seo_spend', 'agency_workspace_id', $agencyId));
        $this->assertSame(['keyword_research'], DB::table('agency_seo_authorizations')->where('agency_workspace_id', $agencyId)->pluck('kind')->all());
        $this->assertNotNull(DB::table('agency_seo_authorizations')->value('revoked_at'), 'no approval outlives the client');
    }

    public function test_deleting_an_agency_that_spent_money_retains_and_anonymizes_only_the_financial_records(): void
    {
        $agencyId = (int) $this->ctx['agencyWorkspace']->id;
        $agencyUser = $this->ctx['agencyOwner']->user;
        $client = (int) $this->ctx['clientBusiness']->id;

        $this->seedBusinessData($client);
        $this->seedAgencyWork($agencyId, $client);
        DB::table('agency_seo_spend')->insert(['agency_workspace_id' => $agencyId, 'business_id' => $client, 'kind' => 'ai_content', 'micros' => 500,
            'status' => 'released', 'idempotency_key' => 'released-one', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('agency_seo_authorizations')->insert(['agency_workspace_id' => $agencyId, 'business_id' => null, 'kind' => 'geo_schedule',
            'terms' => '{}', 'approved_by_user_id' => $agencyUser->id, 'created_at' => now(), 'updated_at' => now()]);

        $closure = $this->deletePermanently($agencyUser);

        $this->assertSame(AccountClosureState::Deleted, $closure->state, json_encode($closure->pending_items));
        $this->assertSame('deleted_anonymized', $closure->outcome);
        $this->assertSame(['spent'], DB::table('agency_seo_spend')->where('agency_workspace_id', $agencyId)->pluck('status')->all());
        $this->assertSame(1200, (int) DB::table('agency_seo_spend')->sum('micros'));

        $approvals = DB::table('agency_seo_authorizations')->where('agency_workspace_id', $agencyId)->get();
        $this->assertCount(1, $approvals, 'an unused approval is not a financial record');
        $this->assertSame('{}', str_replace(' ', '', $approvals[0]->terms));
        $this->assertNotNull($approvals[0]->revoked_at);
        $this->assertStringNotContainsString('someone@client.test', json_encode($approvals));
        $this->assertSame('Deleted account', DB::table('workspaces')->where('id', $agencyId)->value('name'));
        $this->assertSame(0, $this->rows('agency_seo_contents', 'agency_workspace_id', $agencyId));

        // The client is independently owned: none of its data moves.
        foreach (self::BUSINESS_DATA as $table) {
            $this->assertSame(1, $this->rows($table, 'business_id', $client), $table);
        }
    }

    public function test_an_agency_with_no_real_spend_is_erased_completely(): void
    {
        $agencyId = (int) $this->ctx['agencyWorkspace']->id;
        $this->seedAgencyWork($agencyId, (int) $this->ctx['clientBusiness']->id, 'released');

        $closure = $this->closeAccount($this->ctx['agencyOwner']->user);

        $this->assertSame(AccountClosureState::Deleted, $closure->state, json_encode($closure->pending_items));
        foreach (['agency_seo_authorizations', 'agency_seo_spend', 'agency_seo_contents'] as $table) {
            $this->assertSame(0, $this->rows($table, 'agency_workspace_id', $agencyId), $table);
        }
        $this->assertTrue(DB::table('businesses')->where('id', $this->ctx['clientBusiness']->id)->exists());
    }

    public function test_every_kind_of_google_connection_is_disconnected_and_does_not_leave_the_closure_pending(): void
    {
        $client = (int) $this->ctx['clientBusiness']->id;
        foreach ([GoogleConnectionProduct::SearchConsole, GoogleConnectionProduct::Analytics, GoogleConnectionProduct::GoogleAds] as $product) {
            DB::table('business_google_connections')->insert(['uid' => (string) Str::uuid(), 'business_id' => $client, 'product' => $product->value,
                'state' => 'active', 'refresh_token_encrypted' => 'secret', 'created_at' => now(), 'updated_at' => now()]);
        }

        $closure = $this->closeAccount($this->ctx['clientOwner']->user);

        $this->assertSame(AccountClosureState::Deleted, $closure->state, json_encode($closure->pending_items));
        $this->assertSame(0, $this->rows('business_google_connections', 'business_id', $client));
    }

    private function scan(int $agencyId, int $businessId, string $key, int $micros): void
    {
        DB::table('agency_seo_geo_scans')->insert(['uid' => (string) Str::uuid(), 'agency_workspace_id' => $agencyId, 'business_id' => $businessId,
            'relationship_id' => 1, 'keyword' => 'photo booth', 'grid_size' => 3, 'radius_km' => 5, 'center_lat' => 43.6, 'center_lng' => -79.4,
            'status' => 'completed', 'reserved_micros' => $micros, 'actual_micros' => $micros, 'provider' => 'fake', 'idempotency_key' => $key,
            'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_deleting_a_client_keeps_what_its_map_scans_cost_and_the_approval_for_them(): void
    {
        $agencyId = (int) $this->ctx['agencyWorkspace']->id;
        $clientId = (int) $this->ctx['clientBusiness']->id;
        $this->seedAgencyWork($agencyId, $clientId, 'released', 'geo_schedule');
        $this->scan($agencyId, $clientId, 'sched:one', 700);
        $this->scan($agencyId, $clientId, 'manual-one', 300);

        $this->deletePermanently($this->ctx['clientOwner']->user);

        $this->assertSame(0, DB::table('agency_seo_geo_scans')->where('business_id', $clientId)->count());
        $this->assertSame(1000, (int) DB::table('agency_seo_spend')->where('agency_workspace_id', $agencyId)->sum('micros'));
        $this->assertSame(700, \App\Library\AgencySeo\SpendGate::spentThisMonth($agencyId, 'geo_schedule'));
        $this->assertSame(1000, \App\Library\Seo\Rank\PlatformDataSpend::beyondRankLedger(\Carbon\CarbonImmutable::now('UTC'), $agencyId));
        $this->assertSame(1, $this->rows('agency_seo_authorizations', 'agency_workspace_id', $agencyId), 'the approval money was spent under');
        $this->assertSame('{}', DB::table('agency_seo_authorizations')->where('agency_workspace_id', $agencyId)->value('terms'), 'no client details kept');
    }

    public function test_an_agency_whose_only_spend_is_map_scans_keeps_that_record(): void
    {
        $agencyId = (int) $this->ctx['agencyWorkspace']->id;
        $this->scan($agencyId, (int) $this->ctx['clientBusiness']->id, 'sched:two', 500);

        $closure = $this->deletePermanently($this->ctx['agencyOwner']->user);

        $this->assertSame('deleted_anonymized', $closure->outcome);
        $this->assertSame(500, (int) DB::table('agency_seo_spend')->where('agency_workspace_id', $agencyId)->sum('micros'));
    }

    public function test_deleting_an_agency_takes_its_queued_posts_back_and_stops_its_automations(): void
    {
        $agencyId = (int) $this->ctx['agencyWorkspace']->id;
        $businessId = (int) $this->ctx['clientBusiness']->id;
        $business = $this->ctx['clientBusiness'];
        $connection = \App\Models\BusinessGoogleConnection::create(['business_id' => $businessId, 'state' => 'active', 'product' => 'business_profile',
            'refresh_token_encrypted' => 'token', 'granted_scopes' => 'https://www.googleapis.com/auth/business.manage', 'connected_at' => now()]);
        $location = \App\Models\BusinessGoogleLocation::create(['business_google_connection_id' => $connection->id, 'business_id' => $businessId,
            'business_location_id' => \App\Models\BusinessLocation::query()->create(['business_id' => $businessId, 'name' => 'Main'])->id, 'provider_account_resource_name' => 'accounts/1',
            'provider_location_resource_name' => 'locations/1', 'has_voice_of_merchant' => true]);
        $item = \App\Models\GbpPublishItem::query()->create(['uid' => (string) Str::uuid(), 'business_id' => $businessId, 'kind' => 'post',
            'business_google_location_id' => $location->id, 'body' => 'Sale', 'status' => \App\Models\GbpPublishItem::STATUS_APPROVED,
            'approved_at' => now(), 'approved_by_user_id' => $this->ctx['agencyOwner']->user->id, 'idempotency_key' => Str::random(20)]);
        $this->seedAgencyWork($agencyId, $businessId);
        DB::table('agency_seo_contents')->where('business_id', $businessId)->update(['published_ref' => 'gbp:' . $item->uid]);

        $this->deletePermanently($this->ctx['agencyOwner']->user);

        $this->assertSame(\App\Models\GbpPublishItem::STATUS_DRAFT, $item->fresh()->status);
    }

    public function test_a_job_already_running_writes_nothing_for_an_account_that_is_gone(): void
    {
        $businessId = (int) $this->ctx['clientBusiness']->id;
        $agencyId = (int) $this->ctx['agencyWorkspace']->id;
        $context = app(\App\Library\AgencySeo\AgencySeoContext::class);
        $write = fn () => $this->fail('must not write');

        $this->deletePermanently($this->ctx['clientOwner']->user);

        $this->assertFalse($context->whileServing($businessId, null, $write));
        $this->assertFalse($context->whileServing($businessId, $agencyId, $write));
    }
}
