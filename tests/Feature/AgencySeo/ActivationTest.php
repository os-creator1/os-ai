<?php

namespace Tests\Feature\AgencySeo;

use App\Library\Ai\Providers\OpenAiCompletionClient;
use App\Library\AgencySeo\ClientFacts;
use App\Models\Website;
use App\Models\WebsiteDomain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** Production activation: recognising a client's live domain, the readiness report, and the replacement AI models. */
class ActivationTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    public function test_a_builder_sites_active_primary_domain_is_the_clients_address(): void
    {
        $ctx = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $business = $ctx['clientBusiness'];
        $business->update(['website_url' => null]);
        $this->assertNull(ClientFacts::siteUrl($business));

        $website = Website::create(['business_id' => $business->id, 'name' => 'Snap', 'slug' => 'snap']);
        $domain = WebsiteDomain::create(['website_id' => $website->id, 'domain' => 'snapbooth.example', 'status' => 'verified', 'is_primary' => true]);
        $this->assertNull(ClientFacts::siteUrl($business), 'a domain that is not live yet is not the address');

        $domain->update(['status' => 'active']);
        $this->assertSame('https://snapbooth.example', ClientFacts::siteUrl($business));
        $this->assertSame('https://snapbooth.example', app(ClientFacts::class)->gather($business->fresh())['website']['url']);
    }

    public function test_the_readiness_report_names_gaps_without_printing_secrets_or_calling_anyone(): void
    {
        Http::fake();
        config(['services.openai.api_key' => 'sk-secret-value', 'seo.rank_tracking.dataforseo.password' => 'dfs-secret-value']);
        $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');

        $this->assertSame(0, Artisan::call('agency-seo:doctor'));
        $output = Artisan::output();

        $this->assertStringContainsString('Snap Booth Co', $output);
        $this->assertStringContainsString('Google Business Profile sign-in', $output);
        $this->assertStringContainsString('Monthly estimate for 1 clients', $output);
        $this->assertStringNotContainsString('sk-secret-value', $output);
        $this->assertStringNotContainsString('dfs-secret-value', $output);
        Http::assertNothingSent();
    }

    public function test_the_bulk_screen_can_select_every_linked_client(): void
    {
        $ctx = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');

        $this->authenticateAs($ctx['agencyOwner']);
        $this
            ->get(route('customer.workspaces.agency.seo.presets', [$ctx['agencyWorkspace']->uid, 'all' => 1]))
            ->assertOk()->assertSee('value="'.$ctx['clientBusiness']->uid.'" checked', false);
    }

    public function test_newer_models_get_the_output_bound_they_accept(): void
    {
        $this->assertSame(['max_tokens' => 800], OpenAiCompletionClient::outputLimit('gpt-4o-mini', 800));
        $this->assertSame(['max_completion_tokens' => 800, 'reasoning_effort' => 'none'], OpenAiCompletionClient::outputLimit('gpt-6-luna', 800));
    }
}
