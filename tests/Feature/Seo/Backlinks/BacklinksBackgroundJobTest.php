<?php

namespace Tests\Feature\Seo\Backlinks;

use App\Enums\Business\BusinessStatus;
use App\Enums\Entitlement\WorkspacePlanTier;
use App\Jobs\Seo\RunSeoBacklinkCheckJob;
use App\Jobs\Seo\ScheduleSeoBacklinkChecks;
use App\Library\Entitlement\EntitlementManager;
use App\Models\SeoBacklinkOpportunity;
use App\Models\SeoBacklinkVenue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BacklinksBackgroundJobTest extends TestCase
{
    use CreatesBacklinkFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->freezeClock();
        $this->bootBacklinkWorld();
    }

    private function seedVenue($owner, $business): void
    {
        $this->venueHome();
        $this->mentionPage(false);
        app(\App\Library\Seo\Backlinks\SeoBacklinkManager::class)->addSource($owner->user, $business, 'Oakridge Barn', 'https://' . self::VENUE_HOST . '/');
    }

    public function test_the_scheduler_queues_only_businesses_with_due_sources(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        [, $idle] = $this->backlinkTenant('Idle Studio');
        $this->seedVenue($owner, $business);
        Queue::fake();

        (new ScheduleSeoBacklinkChecks())->handle();

        Queue::assertPushed(RunSeoBacklinkCheckJob::class, fn ($job) => $job->businessId === (int) $business->id);
        Queue::assertNotPushed(RunSeoBacklinkCheckJob::class, fn ($job) => $job->businessId === (int) $idle->id);
    }

    public function test_the_job_discovers_the_opportunity_through_the_safe_fetcher(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->seedVenue($owner, $business);

        (new RunSeoBacklinkCheckJob((int) $business->id))->handle(app(\App\Library\Seo\Backlinks\BacklinkScanner::class), app(EntitlementManager::class));
        DB::table('seo_backlink_pages')->update(['next_check_at' => now()->subMinute()]);
        (new RunSeoBacklinkCheckJob((int) $business->id))->handle(app(\App\Library\Seo\Backlinks\BacklinkScanner::class), app(EntitlementManager::class));

        $this->assertSame(1, SeoBacklinkOpportunity::query()->where('business_id', $business->id)->count());
        foreach ($this->web->requestedUrls() as $url) {
            $this->assertStringContainsString(self::VENUE_HOST, $url . '|' . self::OWN_HOST);
        }
    }

    public function test_the_job_fetches_nothing_for_an_inactive_or_unentitled_business(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->seedVenue($owner, $business);
        $scanner = app(\App\Library\Seo\Backlinks\BacklinkScanner::class);

        DB::table('businesses')->where('id', $business->id)->update(['status' => BusinessStatus::Inactive->value]);
        (new RunSeoBacklinkCheckJob((int) $business->id))->handle($scanner, app(EntitlementManager::class));
        $this->assertSame([], $this->web->requestedUrls());

        DB::table('businesses')->where('id', $business->id)->update(['status' => BusinessStatus::Active->value]);
        [$coreOwner, $core] = $this->backlinkTenant('Core Studio', WorkspacePlanTier::Core);
        $this->seedVenue($coreOwner, $core);
        (new RunSeoBacklinkCheckJob((int) $core->id))->handle($scanner, app(EntitlementManager::class));

        $this->assertSame([], $this->web->requestedUrls());
        $this->assertSame(0, SeoBacklinkOpportunity::query()->where('business_id', $core->id)->count());
    }
}
