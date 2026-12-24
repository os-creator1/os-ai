<?php

namespace Tests\Feature\GuidedSetup;

use App\Library\GuidedSetup\Analytics\PlatformOnboardingReport;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

class GuidedSetupReportTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();
    }

    public function test_only_a_platform_administrator_may_read_it_and_it_counts_what_happened(): void
    {
        [$customer, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        $this->resolver->set('intranet.example', ['10.0.0.5']);
        $this->post(route('customer.guided-setup.website', ['session' => $session->uid]), ['url' => 'https://intranet.example']);
        $session->forceFill(['last_activity_at' => now()->subDays(5)])->save();

        try {
            app(PlatformOnboardingReport::class)->report((int) $customer->user_id);
            $this->fail('A customer must not read the platform report.');
        } catch (AuthorizationException) {
        }

        $admin = $this->createCustomer()->user;
        DB::table('users')->where('id', $admin->id)->update(['is_admin' => true]);
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            preg_match('/^\s*select/i', $query->sql) === 1 || $writes[] = $query->sql;
        });

        $report = app(PlatformOnboardingReport::class)->report((int) $admin->id);

        $this->assertSame([], $writes, 'The report only reads.');
        $this->assertSame([1, 0, 0.0, null], [$report['started'], $report['completed'], (float) $report['completion_rate'], $report['median_minutes']]);
        $this->assertSame('shared', $report['drop_off'][0]['after']);
        $this->assertSame(1, $report['failed_extraction']['total']);
        $this->assertSame(['could_not_read_what_they_shared', 'stopped_before_building'], $report['needs_help'][0]['reasons']);
        $this->assertSame($business->name, $report['needs_help'][0]['business']);
    }
}
