<?php

namespace Tests\Feature\AgencySeo;

use App\Enums\Business\BusinessServiceMode;
use App\Library\AgencySeo\ClientRefresher;
use App\Models\AgencySeoSetting;
use App\Models\AgencySeoTask;
use App\Models\BusinessLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** Every screen renders for the agency, with and without data, and for nobody else. */
class ScreensTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    private const SCREENS = ['index', 'approvals', 'clients', 'rankings', 'keywords', 'content', 'reviews', 'reports', 'activity', 'automation'];

    private array $ctx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        BusinessLocation::create([
            'business_id' => $this->ctx['clientBusiness']->id, 'name' => 'Main', 'service_mode' => BusinessServiceMode::Storefront,
            'address_line_1' => '1 Main St', 'city' => 'Toronto', 'region' => 'ON', 'postal_code' => 'M5V 1A1', 'country_code' => 'CA',
            'public_address' => true, 'is_primary' => true,
        ]);
    }

    private function url(string $screen, array $more = []): string
    {
        return route('customer.workspaces.agency.seo.'.$screen, [$this->ctx['agencyWorkspace']->uid] + [] + $more);
    }

    private function renderAll(): void
    {
        foreach (self::SCREENS as $screen) {
            $this->get($this->url($screen))->assertOk();
        }
        foreach (['overview', 'profile', 'rankings', 'website', 'reviews', 'competitors', 'content', 'activity'] as $tab) {
            $this->get(route('customer.workspaces.agency.seo.client', [$this->ctx['agencyWorkspace']->uid, $this->ctx['clientBusiness']->uid, 'tab' => $tab]))
                ->assertOk()->assertSee('Snap Booth Co');
        }
        $this->get($this->url('approvals').'?view=history')->assertOk();
        $this->get($this->url('content').'?view=list')->assertOk();
    }

    public function test_every_screen_renders_before_and_after_the_first_audit(): void
    {
        $this->authenticateAs($this->ctx['agencyOwner']);
        $this->renderAll();
        app(ClientRefresher::class)->refresh($this->ctx['agencyWorkspace']->fresh(), $this->ctx['clientBusiness']->fresh());
        $this->renderAll();
        $this->get($this->url('approvals'))->assertSee(AgencySeoTask::query()->first()->title);
    }

    public function test_no_screen_is_open_to_the_client_or_a_stranger(): void
    {
        $stranger = $this->createIndependentWorkspaceBusiness(businessName: 'Not A Client', workspaceName: 'Other');
        foreach ([$this->ctx['clientOwner'], $stranger['customer']] as $customer) {
            $this->authenticateAs($customer);
            foreach (self::SCREENS as $screen) {
                $this->get($this->url($screen))->assertNotFound();
            }
            $this->post($this->url('pause'), ['pause' => 1])->assertNotFound();
        }
        $this->assertSame(0, AgencySeoSetting::query()->count());
    }

    public function test_pause_settings_and_a_shared_report(): void
    {
        $agency = $this->ctx['agencyWorkspace'];
        $business = $this->ctx['clientBusiness'];
        $this->authenticateAs($this->ctx['agencyOwner']);

        $this->post($this->url('pause'), ['pause' => 1])->assertRedirect();
        $this->assertNotNull(AgencySeoSetting::query()->value('paused_at'));
        $this->get($this->url('index'))->assertSee('Everything is paused');

        $this->post($this->url('settings'), ['automation_enabled' => 1, 'alert_threshold_percent' => 80, 'monthly_cap' => '25',
            'policies' => ['website_publish' => 'automatic', 'gbp_post' => 'disabled']])->assertRedirect();
        $settings = AgencySeoSetting::query()->first();
        // "automatic" is not an allowed value for a public change, so it is dropped.
        $this->assertSame(['gbp_post' => 'disabled'], $settings->policies);
        $this->assertSame(25_000_000, (int) $settings->monthly_cap_micros);

        $month = now()->subMonthNoOverflow()->format('Y-m');
        $args = [$agency->uid, $business->uid];
        $this->post(route('customer.workspaces.agency.seo.client.report', $args), ['month' => $month])->assertRedirect();
        $this->post(route('customer.workspaces.agency.seo.client.share', $args), ['month' => $month])->assertRedirect();
        $url = session('share_url');
        $this->assertNotEmpty($url);

        auth()->logout();
        $this->get($url)->assertOk()->assertSee('Snap Booth Co')->assertSee('not measured');
        $this->get(substr($url, 0, -1).(str_ends_with($url, '0') ? '1' : '0'))->assertNotFound();

        app(\App\Library\Workspace\AgencyClientRelationshipManager::class)->terminate((int) $this->ctx['agencyOwner']->user_id, $this->ctx['relationship'], 'Ended');
        $this->get($url)->assertNotFound();
    }
}
