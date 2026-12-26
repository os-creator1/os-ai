<?php

namespace Tests\Feature\Diagnostics;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** php artisan motiongrove:doctor: what it reports, and that it only reads. */
class MotionGroveDoctorTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} */
    private function doctor(): array
    {
        $exit = Artisan::call('motiongrove:doctor', ['--json' => true]);
        $raw = Artisan::output();

        return [$exit, json_decode($raw, true, 512, JSON_THROW_ON_ERROR), $raw];
    }

    private function statuses(array $report, string $section, string $check): array
    {
        return array_values(array_map(fn (array $c): string => $c['status'],
            array_filter($report['checks'], fn (array $c): bool => $c['section'] === $section && $c['check'] === $check)));
    }

    public function test_every_section_is_read_and_reported_in_the_five_states(): void
    {
        [, $report] = $this->doctor();

        $this->assertSame(1, $report['schema']);
        $this->assertEmpty(array_diff(array_column($report['checks'], 'status'), ['PASS', 'WARNING', 'FAIL', 'DISABLED', 'UNKNOWN']));
        $this->assertNotContains('Section could not be read', array_column($report['checks'], 'check'));
        $this->assertSame(['PASS'], $this->statuses($report, 'Database', 'Migrations'));
        $this->assertSame(['PASS'], $this->statuses($report, 'Account deletion', 'Tables holding account data'));
    }

    public function test_it_reports_unmet_dependencies_and_fails_the_run(): void
    {
        config(['ai_workspace.enabled' => true, 'grove.api_enabled' => false,
            'agency_seo.research.enabled' => true, 'seo.rank_tracking.dataforseo.login' => null]);

        [$exit, $report] = $this->doctor();

        $this->assertSame(1, $exit);
        $this->assertSame(['FAIL', 'FAIL'], $this->statuses($report, 'Feature dependencies', 'Unmet dependency'));
        $this->assertSame(['FAIL'], $this->statuses($report, 'SEO data (DataForSEO)', 'Credentials'));
    }

    public function test_it_prints_no_secret_and_no_customer_name(): void
    {
        $this->createAgencyManagedClient(clientBusinessName: 'Zebra Private Booths', clientWorkspaceName: 'Zebra');
        config(['services.openai.api_key' => 'sk-secret-openai-value', 'seo.rank_tracking.dataforseo.password' => 'secret-dfs-password',
            'services.google_business_profile.client_secret' => 'secret-google-value', 'services.stripe.secret' => 'sk_secret_stripe_value']);

        [, $report, $raw] = $this->doctor();

        foreach (['sk-secret-openai-value', 'secret-dfs-password', 'secret-google-value', 'sk_secret_stripe_value', 'Zebra'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
        $this->assertSame(['PASS'], $this->statuses($report, 'Agency SEO', 'Eligible agencies'));
        $this->assertSame(['PASS'], $this->statuses($report, 'Agency SEO', 'Clients discovered'));
        $this->assertSame(['WARNING'], $this->statuses($report, 'Agency SEO', 'Clients missing: services'));
    }

    public function test_it_writes_nothing_and_calls_nobody(): void
    {
        $this->createAgencyManagedClient();
        $marker = storage_path('cronJobAvailable');
        $had = file_exists($marker);
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|drop|create|truncate)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $this->doctor();

        $this->assertSame([], $writes);
        $this->assertSame($had, file_exists($marker));
        Http::assertNothingSent();
    }
}
