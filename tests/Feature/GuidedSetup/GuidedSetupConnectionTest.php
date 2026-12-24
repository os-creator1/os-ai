<?php

namespace Tests\Feature\GuidedSetup;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Enums\GoogleBusinessProfile\GoogleConnectionState;
use App\Library\AgencySeo\Google\GoogleSeoClient;
use App\Models\BusinessGoogleConnection;
use App\Models\GuidedSetupSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

class GuidedSetupConnectionTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();
        $this->app->instance(GoogleSeoClient::class, new class implements GoogleSeoClient
        {
            public function configured(): bool
            {
                return true;
            }

            public function authorizationUrl(GoogleConnectionProduct $product, string $state): string
            {
                return 'https://accounts.google.test/auth?state='.urlencode($state);
            }

            public function exchangeCode(string $code): array
            {
                return ['refresh_token' => 'refresh-'.$code, 'access_token' => 'access', 'scope' => GoogleConnectionProduct::SearchConsole->scope().' '.GoogleConnectionProduct::Analytics->scope()];
            }

            public function accessToken(string $refreshToken): string
            {
                return 'access';
            }

            public function properties(GoogleConnectionProduct $product, string $accessToken): array
            {
                return [['id' => 'sc-domain:snapbooth.example', 'label' => 'snapbooth.example']];
            }

            public function searchAnalytics(string $accessToken, string $site, string $dimension, string $from, string $to): array
            {
                return [['date' => now()->subDay()->toDateString(), 'item' => '', 'clicks' => 3, 'impressions' => 30, 'position' => 4.0]];
            }

            public function organicSessions(string $accessToken, string $property, string $from, string $to): array
            {
                return [];
            }
        });
    }

    private function url(GuidedSetupSession $session, string $name, array $extra = []): string
    {
        return route('customer.guided-setup.'.$name, ['session' => $session->uid] + $extra);
    }

    public function test_search_console_connects_without_an_agency_and_returns_to_setup(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);

        $consent = $this->post($this->url($session, 'connections.start', ['connection' => 'search_console']))->assertRedirect()->headers->get('location');
        $this->assertStringStartsWith('https://accounts.google.test/', $consent);
        parse_str((string) parse_url($consent, PHP_URL_QUERY), $query);

        $this->get(route('customer.agency.seo.google.callback', ['state' => $query['state'], 'code' => 'abc']))->assertRedirect($this->url($session, 'connections.return'));
        $this->get($this->url($session, 'connections.return'))->assertRedirect();
        $this->assertSame('partial', $session->fresh()->connections['search_console']['status']);
        $this->get($this->url($session, 'show'))->assertOk()->assertSee('snapbooth.example');

        $this->post($this->url($session, 'connections.property', ['connection' => 'search_console']), ['property' => 'sc-domain:snapbooth.example'])
            ->assertSessionMissing('guided_setup_problem');
        $this->assertSame('connected', $session->fresh()->connections['search_console']['status']);
        $this->assertSame(1, DB::table('seo_google_properties')->where('business_id', $business->id)->count());
        $this->assertGreaterThan(0, DB::table('seo_google_metrics')->where('business_id', $business->id)->count());
    }

    public function test_cancelling_and_errors_are_reported_and_can_be_retried(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        $start = fn () => $this->post($this->url($session, 'connections.start', ['connection' => 'analytics']))->headers->get('location');

        parse_str((string) parse_url($start(), PHP_URL_QUERY), $query);
        $this->get(route('customer.agency.seo.google.callback', ['state' => $query['state'], 'error' => 'access_denied']))->assertRedirect();
        $this->get($this->url($session, 'connections.return'));
        $this->assertNotSame('connected', $session->fresh()->connections['analytics']['status']);

        $start();
        $this->assertSame(2, $session->fresh()->connections['analytics']['attempts']);
        $this->post($this->url($session, 'connections.skip', ['connection' => 'analytics']));
        $this->assertSame('skipped', $session->fresh()->connections['analytics']['status']);
    }

    public function test_leaving_a_connection_screen_unfinished_is_recorded_and_a_finished_one_returns_by_itself(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        $screen = $this->post($this->url($session, 'connections.start', ['connection' => 'email']))->assertRedirect()->headers->get('location');

        // Not connected yet: the screen carries the way back.
        $this->get($screen)->assertOk()->assertSee('Back to setup');
        $this->get($this->url($session, 'connections.return'))->assertRedirect();
        $this->assertSame('not_finished', $session->fresh()->connections['email']['status']);
        // Once back, the screen is its ordinary self again.
        $this->get($screen)->assertOk()->assertDontSee('Back to setup');

        $this->post($this->url($session, 'connections.start', ['connection' => 'email']));
        \App\Models\BusinessEmailAccount::query()->forceCreate([
            'uid' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $business->id, 'provider' => 'google', 'mailbox_email' => 'hello@snapbooth.example', 'state' => 'active',
        ]);
        $this->get($screen)->assertRedirect($this->url($session, 'connections.return'));
        $this->get($this->url($session, 'connections.return'));
        $this->assertSame('connected', $session->fresh()->connections['email']['status']);
    }

    public function test_another_account_can_neither_start_nor_complete_a_connection(): void
    {
        [$owner, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        $consent = $this->post($this->url($session, 'connections.start', ['connection' => 'search_console']))->headers->get('location');
        parse_str((string) parse_url($consent, PHP_URL_QUERY), $query);

        $this->owner(WorkspacePlanTier::Growth, 'Other Co');
        $this->post($this->url($session, 'connections.start', ['connection' => 'search_console']))->assertNotFound();
        $this->get(route('customer.agency.seo.google.callback', ['state' => $query['state'], 'code' => 'abc']))->assertNotFound();
        $this->assertNotSame(GoogleConnectionState::Active, BusinessGoogleConnection::query()->where('business_id', $business->id)->where('product', 'search_console')->first()->state);
    }

    public function test_a_linked_client_never_sees_or_uses_the_agencys_google_sign_in(): void
    {
        [, $business, $workspace] = $this->owner();
        $session = $this->startSetup($business->uid);
        [$agencyOwner, , $agency] = $this->owner(WorkspacePlanTier::Agency, 'Agency');
        \App\Models\AgencyClientWorkspaceRelationship::query()->create([
            'agency_workspace_id' => $agency->id, 'client_workspace_id' => $workspace->id, 'status' => 'active',
            'created_by_user_id' => $agencyOwner->user_id, 'agency_access_enabled' => true, 'agency_billing_enabled' => false,
        ]);
        BusinessGoogleConnection::query()->create(['business_id' => $business->id, 'product' => GoogleConnectionProduct::SearchConsole,
            'state' => GoogleConnectionState::Active, 'connected_by_user_id' => $agencyOwner->user_id]);
        $this->actingAs($business->customer->user);

        $this->get($this->url($session, 'show'))->assertOk()->assertSee('Your agency looks after Search Console for you.');
        $this->post($this->url($session, 'connections.property', ['connection' => 'search_console']), [])->assertSessionHas('guided_setup_problem');
        $this->post($this->url($session, 'connections.start', ['connection' => 'search_console']))->assertSessionHas('guided_setup_problem');
        $this->assertSame(GoogleConnectionState::Active, BusinessGoogleConnection::query()->first()->state);
        $this->assertEmpty($session->fresh()->connections['search_console']['properties'] ?? []);
    }
}
