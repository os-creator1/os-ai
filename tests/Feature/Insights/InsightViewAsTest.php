<?php

namespace Tests\Feature\Insights;

use App\Enums\Entitlement\WorkspacePlanTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** While an agency views as a client, the client's private package costs stay private. */
class InsightViewAsTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    public function test_package_costs_are_not_shown_or_changed_while_viewing_as_a_client(): void
    {
        config(['business_insights.enabled' => true, 'opportunity.enabled' => true]);
        $m = $this->createAgencyManagedClient(null, 'Alder Events Co', 'Alder Events', 'Northwind Photo Booths', 'Northwind Agency');
        $this->assignTier($m['clientWorkspace'], WorkspacePlanTier::Growth);
        DB::table('catalog_items')->insert([
            'uid' => $item = (string) Str::uuid(), 'business_id' => $m['clientBusiness']->id, 'type' => 'package', 'name' => 'Gold booth',
            'price_minor' => 90000, 'currency_code' => 'USD', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->authenticateAs($m['agencyOwner'], ['business_advisor', 'payments_contracts', 'access_backend']);
        $this->post(route('customer.workspaces.clients.view-as', [$m['agencyWorkspace']->uid, $m['clientWorkspace']->uid]))->assertRedirect();
        $ids = [$m['clientWorkspace']->uid, $m['clientBusiness']->uid];

        $this->get(route('customer.workspaces.businesses.insights.index', $ids))->assertOk()->assertDontSee('data-role="package-economics"', false);
        $this->post(route('customer.workspaces.businesses.insights.package-costs', [...$ids, $item]), ['labor' => '10'])->assertNotFound();
        $this->assertSame(0, DB::table('business_package_costs')->count());
    }
}
