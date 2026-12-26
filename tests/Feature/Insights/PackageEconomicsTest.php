<?php

namespace Tests\Feature\Insights;

use App\Library\Insights\PackageEconomics;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Growth\Concerns\CreatesGrowthFixtures;
use Tests\TestCase;

/** Internal package costs: private, and never a figure without recorded costs. */
class PackageEconomicsTest extends TestCase
{
    use CreatesGrowthFixtures;
    use RefreshDatabase;

    private string $item;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_insights.enabled' => true, 'opportunity.enabled' => true]);
        $this->setUpGrowthBusiness();
        $this->item = (string) Str::uuid();
        DB::table('catalog_items')->insert([
            'uid' => $this->item, 'business_id' => $this->business->id, 'type' => 'package', 'name' => 'Gold booth',
            'price_minor' => 90000, 'currency_code' => 'USD', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function signIn(array $permissions = ['business_advisor', 'payments_contracts', 'access_backend']): void
    {
        $this->authenticateAs(Customer::query()->where('user_id', $this->business->customer_id)->firstOrFail(), $permissions);
    }

    private function save(array $costs)
    {
        return $this->post(route('customer.workspaces.businesses.insights.package-costs', [$this->workspace->uid, $this->business->uid, $this->item]), $costs);
    }

    public function test_no_contribution_is_invented_until_costs_are_recorded(): void
    {
        $this->assertNull(app(PackageEconomics::class)->packages($this->business)[0]['contribution_minor']);

        $this->signIn();
        $this->save(['labor' => '250.00', 'travel' => '40'])->assertSessionHasNoErrors()->assertRedirect();

        $package = app(PackageEconomics::class)->packages($this->business)[0];
        $this->assertSame(61000, $package['contribution_minor']);
        $this->assertContains('Consumables', $package['missing']);
        $this->get(route('customer.workspaces.businesses.insights.index', [$this->workspace->uid, $this->business->uid]))
            ->assertOk()->assertSee('estimated contribution $610', false)->assertSee('not net profit');
    }

    public function test_costs_need_payments_access_and_stay_within_the_business(): void
    {
        $this->signIn(['business_advisor', 'access_backend']);
        // This application conceals a denial as "not found".
        $this->save(['labor' => '1'])->assertNotFound();
        $this->assertSame(0, DB::table('business_package_costs')->count());
        $this->get(route('customer.workspaces.businesses.insights.index', [$this->workspace->uid, $this->business->uid]))
            ->assertOk()->assertDontSee('data-role="package-economics"', false);

        $this->signIn();
        DB::table('catalog_items')->where('uid', $this->item)->update(['uid' => $other = (string) Str::uuid()]);
        $this->save(['labor' => '1'])->assertNotFound();
        $this->assertSame(0, DB::table('business_package_costs')->count());
    }
}
