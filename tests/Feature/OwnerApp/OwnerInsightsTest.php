<?php

namespace Tests\Feature\OwnerApp;

use App\Enums\Entitlement\WorkspacePlanTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

class OwnerInsightsTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
        Http::preventStrayRequests();
    }

    public function test_it_needs_an_owner_session(): void
    {
        $this->getJson('/api/owner/v1/insights')->assertStatus(401);

        $customer = $this->makeAdmin(false);
        $this->getJson('/api/owner/v1/insights', ['Authorization' => 'Bearer ' . $customer->createToken('mobile')->plainTextToken])->assertStatus(401);
    }

    public function test_it_reports_real_accounts_that_need_attention(): void
    {
        $this->signIn();
        [, $business, $workspace] = $this->trialAccount(3, WorkspacePlanTier::Core, 'Ending Soon Co');
        DB::table('business_google_connections')->insert([
            'uid' => uniqid(), 'business_id' => $business->id, 'state' => 'revoked', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $data = $this->ownerGet('insights')->assertOk()->json('data');

        $this->assertTrue($data['trial_follow_up']['available']);
        $trial = collect($data['trial_follow_up']['items'])->firstWhere('uid', $workspace->uid);
        $this->assertStringContainsString('Setup not finished', $trial['detail']);
        $this->assertArrayNotHasKey('all', $data['trial_follow_up']);

        $this->assertSame(1, $data['broken_integrations']['total']);
        $this->assertSame('Google: revoked', $data['broken_integrations']['items'][0]['detail']);

        $attention = collect($data['attention']['items'])->firstWhere('uid', $workspace->uid);
        $this->assertStringContainsString('Google: revoked', $attention['detail']);

        $this->assertTrue($data['adoption']['available']);
        $this->assertSame(1, $data['adoption']['businesses']);
        $this->assertSame(0, collect($data['adoption']['items'])->firstWhere('label', 'Google connected')['businesses']);
        $this->assertNull($data['onboarding']['conversion_percent'], 'nobody has started, so there is no rate to show');
    }

    public function test_sections_from_modules_that_are_not_installed_say_so_instead_of_showing_zeros(): void
    {
        $this->signIn();
        $data = $this->ownerGet('insights')->assertOk()->json('data');

        foreach (['guided_setup' => 'App\\Library\\GuidedSetup\\Analytics\\SetupProgress', 'problems' => 'App\\Library\\Insights\\PlatformInsights'] as $key => $class) {
            if (class_exists($class)) {
                $this->assertTrue($data[$key]['available'], $key);
            } else {
                $this->assertFalse($data[$key]['available'], $key);
                $this->assertArrayNotHasKey('items', $data[$key]);
                $this->assertArrayNotHasKey('total', $data[$key]);
            }
        }
    }
}
