<?php

namespace Tests\Feature\AgencySeo;

use App\Models\GbpPublishItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\AgencySeo\Concerns\GbpScenario;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

class GbpDoctorTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use GbpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGbp();
        \Illuminate\Support\Facades\Cache::put(\App\Library\GbpAutopilot\Doctor::HEARTBEAT, now()->timestamp);
        config(['queue.default' => 'database',
            'services.google_business_profile.client_id' => 'SECRET-ID', 'services.google_business_profile.client_secret' => 'SECRET-VALUE',
            'services.google_business_profile.redirect' => route(\App\Library\GoogleBusinessProfile\GoogleBusinessProfileOAuthConfig::CALLBACK_ROUTE)]);
    }

    protected function tearDown(): void
    {
        $this->tearDownGbp();
        parent::tearDown();
    }

    public function test_a_ready_server_passes_without_printing_secrets_or_customer_data_and_changes_nothing(): void
    {
        $counts = fn () => [DB::table('jobs')->count(), GbpPublishItem::query()->count(), DB::table('gbp_change_notices')->count()];
        $before = $counts();

        $exit = Artisan::call('gbp:doctor');
        $out = Artisan::output();

        $this->assertSame(0, $exit, $out);
        foreach (['SECRET-ID', 'SECRET-VALUE', 'owner@client.test', (string) $this->ctx['clientBusiness']->name, 'refresh'] as $private) {
            $this->assertStringNotContainsString($private, $out);
        }
        $this->assertSame($before, $counts());
        $this->assertSame([], $this->publishing->writes());
    }

    public function test_it_fails_on_a_stalled_queue_overdue_notice_and_expired_content(): void
    {
        DB::table('jobs')->insert(['queue' => 'automation', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subHour()->timestamp, 'created_at' => now()->subHour()->timestamp]);
        DB::table('gbp_change_notices')->insert(['agency_workspace_id' => $this->ctx['agencyWorkspace']->id, 'business_id' => $this->ctx['clientBusiness']->id,
            'ref' => 'x', 'summary' => 'x', 'occurred_at' => now()->subDays(3), 'created_at' => now(), 'updated_at' => now()]);
        $this->item(['review_excerpt' => 'Old words', 'review_text_expires_at' => now()->subDays(3)]);

        $exit = Artisan::call('gbp:doctor');
        $out = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('3 problem(s) found', $out);
        $this->assertStringNotContainsString('Old words', $out);
    }
}
