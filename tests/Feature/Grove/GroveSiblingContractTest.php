<?php

namespace Tests\Feature\Grove;

use App\Enums\Business\BusinessServiceMode;
use App\Models\BusinessLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

/**
 * The seams shared with other projects, run against their real classes. Each test is skipped while that project's code
 * is not in this codebase (the fakes in the other Grove tests cover the shape until then).
 */
class GroveSiblingContractTest extends TestCase
{
    use RefreshDatabase;
    use AssistantTestSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAssistant();
        Http::preventStrayRequests();
        config(['grove.api_enabled' => true, 'grove.enabled_modules' => ['*']]);
    }

    public function test_the_owner_apps_actions_register_here_but_cannot_be_executed_without_its_device_check(): void
    {
        if (! class_exists(\App\Library\OwnerApp\Grove\GroveOwnerAction::class)) {
            $this->markTestSkipped('The Owner app (#895) is not in this codebase yet.');
        }

        config(['grove.owner_actions_enabled' => true]);
        $owner = User::create(['first_name' => 'Plat', 'last_name' => 'Owner', 'email' => 'o-' . uniqid() . '@example.test', 'status' => true, 'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin']);
        $registry = app(\App\Library\Assistant\Owner\OwnerActionRegistry::class);

        foreach (\App\Library\OwnerApp\Actions\OwnerActionCatalog::KEYS as $key) {
            $action = app('owner.grove.' . $key);
            $this->assertInstanceOf(\App\Library\Assistant\Owner\OwnerAction::class, $action);
            $this->assertSame($key, $action->key());
        }

        $listed = array_column(app(\App\Library\Assistant\Owner\OwnerActionService::class)->discover($owner), 'key');
        foreach (\App\Library\OwnerApp\Actions\OwnerActionCatalog::KEYS as $key) {
            $this->assertContains($key, $listed);
        }

        // Outside an Owner app request there is no verified device, so execution is refused.
        $this->expectException(\App\Library\Assistant\AssistantActionRefused::class);
        app('owner.grove.' . \App\Library\OwnerApp\Actions\OwnerActionCatalog::KEYS[0])->execute($owner, []);
    }

    public function test_agency_operations_run_against_the_real_google_catalogue(): void
    {
        if (! class_exists(\App\Library\GbpAutopilot\Actions\Catalog::class)) {
            $this->markTestSkipped('The Google Business Profile project (#892) is not in this codebase yet.');
        }

        config(['gbp_autopilot.ai_actions.enabled' => true]);
        $ctx = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $business = $ctx['clientBusiness'];
        $business->services()->create(['name' => 'Photo Booth Rental', 'slug' => 'photo-booth-rental', 'kind' => 'service']);
        BusinessLocation::create([
            'business_id' => $business->id, 'name' => 'Main', 'service_mode' => BusinessServiceMode::Storefront, 'address_line_1' => '1 Main St',
            'city' => 'Toronto', 'region' => 'ON', 'postal_code' => 'M5V 1A1', 'country_code' => 'CA', 'public_address' => true, 'is_primary' => true,
        ]);
        $this->authenticateAs($ctx['agencyOwner']);
        $url = fn (string $route, array $extra = []): string => route('customer.workspaces.agency.grove.' . $route, array_merge([$ctx['agencyWorkspace']->uid], $extra));

        $keys = array_column($this->getJson($url('operations'))->assertOk()->json('operations'), 'key');
        foreach (['agency_unanswered_reviews', 'agency_prepare_google_posts', 'agency_change_google_hours', 'agency_draft_google_services', 'agency_competitor_gaps'] as $key) {
            $this->assertContains($key, $keys);
        }

        $this->postJson($url('reads', ['agency_unanswered_reviews']))->assertOk();
        $this->postJson($url('reads', ['agency_competitor_gaps']), ['args' => ['client' => $business->uid]])->assertOk();

        foreach ([
            'agency_prepare_google_posts' => ['date' => Carbon::tomorrow()->toDateString()],
            'agency_change_google_hours' => ['client' => $business->uid, 'days' => ['saturday'], 'open' => '10:00', 'close' => '14:00'],
            'agency_draft_google_services' => ['client' => $business->uid],
        ] as $operation => $args) {
            $p = $this->postJson($url('actions.prepare'), ['operation' => $operation, 'args' => $args, 'client_request_id' => (string) Str::uuid()])->assertCreated()->json('proposal');
            $done = $this->postJson($url('actions.confirm', [$p['uid']]), ['confirmation_token' => $p['confirmation_token']])->assertOk();
            // Each client gets an answer from the catalogue itself; none may blow up.
            $this->assertNotContains('failed', array_column($done->json('proposal.results'), 'status'), $operation . ': ' . $done->getContent());
        }
    }
}
