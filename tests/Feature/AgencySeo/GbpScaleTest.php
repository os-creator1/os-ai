<?php

namespace Tests\Feature\AgencySeo;

use App\Enums\GoogleBusinessProfile\GoogleConnectionState;
use App\Jobs\AgencySeo\RefreshAgencySeoClient;
use App\Jobs\GbpPublishing\ProcessGbpPublishing;
use App\Library\AgencySeo\ScheduledPlanner;
use App\Library\GbpAutopilot\ChangeNotices;
use App\Library\GbpAutopilot\GbpSettings;
use App\Models\Business;
use App\Models\BusinessGoogleConnection;
use App\Models\BusinessGoogleLocation;
use App\Models\GbpChangeNotice;
use App\Models\GbpPublishItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\AgencySeo\Concerns\GbpScenario;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** The publishing queue, scheduler, screens and notices with many agency clients; every provider is a fake. */
class GbpScaleTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use GbpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGbp();
    }

    protected function tearDown(): void
    {
        $this->tearDownGbp();
        parent::tearDown();
    }

    public static function sizes(): array
    {
        return ['10' => [10], '50' => [50], '100' => [100], '250' => [250]];
    }

    /** @return list<array{0: Business, 1: BusinessGoogleLocation}> the fixture client plus n-1 more, each connected */
    private function fleet(int $n): array
    {
        $out = [[$this->ctx['clientBusiness']->fresh(), $this->binding()]];
        for ($i = 2; $i <= $n; $i++) {
            $client = $this->createAgencyManagedClient($this->ctx['agencyWorkspace']->fresh(), 'Client Co '.$i);
            $business = $client['clientBusiness'];
            $this->assignTier($client['clientWorkspace'], \App\Enums\Entitlement\WorkspacePlanTier::Growth);
            $location = $business->locations()->first() ?? \App\Models\BusinessLocation::create(['business_id' => $business->id, 'name' => 'Main', 'city' => 'Toronto']);
            $connection = BusinessGoogleConnection::create(['business_id' => $business->id, 'state' => GoogleConnectionState::Active,
                'product' => 'business_profile', 'refresh_token_encrypted' => 'token', 'granted_scopes' => 'x', 'connected_at' => now()]);
            $out[] = [$business, BusinessGoogleLocation::create(['business_google_connection_id' => $connection->id, 'business_id' => $business->id,
                'business_location_id' => $location->id, 'provider_account_resource_name' => 'accounts/'.$i,
                'provider_location_resource_name' => 'locations/'.$i, 'has_voice_of_merchant' => true])];
        }

        return $out;
    }

    private function approved(Business $business, BusinessGoogleLocation $binding): GbpPublishItem
    {
        return GbpPublishItem::create(['business_id' => $business->id, 'business_google_location_id' => $binding->id,
            'kind' => GbpPublishItem::KIND_REVIEW_REPLY, 'status' => GbpPublishItem::STATUS_APPROVED, 'source' => GbpPublishItem::SOURCE_MANUAL,
            'body' => 'Thank you.', 'review_resource_name' => 'accounts/'.substr($binding->provider_account_resource_name, 9).'/'.$binding->provider_location_resource_name.'/reviews/r'.$binding->id,
            'approved_by_user_id' => $this->ctx['agencyOwner']->user_id, 'approved_at' => now()]);
    }

    private function queries(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    }

    #[DataProvider('sizes')]
    public function test_a_fleet_publishes_once_each_within_bounded_runs(int $n): void
    {
        $fleet = $this->fleet($n);
        foreach ($fleet as [$business, $binding]) {
            $this->approved($business, $binding);
        }
        $started = microtime(true);
        $runs = 0;
        $queries = $this->queries(function () use (&$runs): void {
            while (GbpPublishItem::query()->where('status', GbpPublishItem::STATUS_APPROVED)->exists() && $runs < 4) {
                $this->publish();
                $runs++;
            }
        });
        $seconds = microtime(true) - $started;

        $this->assertSame($n, GbpPublishItem::query()->where('status', GbpPublishItem::STATUS_PUBLISHED)->count());
        $this->assertCount($n, $this->publishing->writes(), 'Nothing is sent twice.');
        $this->assertSame((int) ceil($n / 200), $runs);
        $this->publish();
        $this->assertCount($n, $this->publishing->writes());
        fwrite(STDERR, sprintf("\n[scale publish n=%d] runs=%d queries=%d (%.1f/client) %.1fs peak=%dMB\n",
            $n, $runs, $queries, $queries / $n, $seconds, memory_get_peak_usage(true) / 1048576));
        $this->assertLessThan($n * 45 + 60, $queries);
    }

    #[DataProvider('sizes')]
    public function test_scheduling_screens_and_notices_grow_linearly(int $n): void
    {
        $fleet = $this->fleet($n);
        Queue::fake();
        app(\App\Library\AgencySeo\AgencySeoContext::class)->settings((int) $this->ctx['agencyWorkspace']->id)
            ->fill(['automation_enabled' => true, 'auto_onboard' => true])->save();

        // The hourly planner takes 40 at a time and reaches everyone, once.
        $hours = 0;
        while ($hours < 10 && app(ScheduledPlanner::class)->queueDue() > 0) {
            $hours++;
        }
        $this->assertSame((int) ceil($n / ScheduledPlanner::PER_RUN), $hours);
        Queue::assertPushed(RefreshAgencySeoClient::class, $n);

        $this->refresh();
        $this->authenticateAs($this->ctx['agencyOwner']);
        $started = microtime(true);
        $queries = $this->queries(fn () => $this->get(route('customer.workspaces.agency.seo.gbp', [$this->ctx['agencyWorkspace']->uid]))->assertOk()
            ->assertViewHas('shown', fn ($shown) => $shown->total() === $n && $shown->count() === min($n, 25)));
        fwrite(STDERR, sprintf("\n[scale screen n=%d] planner_hours=%d queries=%d (%.1f/client) %.1fs peak=%dMB\n",
            $n, $hours, $queries, $queries / $n, microtime(true) - $started, memory_get_peak_usage(true) / 1048576));
        $this->assertLessThan($n * 55 + 80, $queries);

        // One business's failed email neither stops the others nor marks it told.
        foreach ($fleet as [$business]) {
            GbpSettings::save((int) $this->ctx['agencyWorkspace']->id, (int) $business->id, null, ['notice_email' => 'b'.$business->id.'@client.test'], (int) $this->ctx['agencyOwner']->user_id);
            ChangeNotices::record((int) $this->ctx['agencyWorkspace']->id, (int) $business->id, 'task:'.$business->id, 'Opening hours changed');
        }
        $calls = 0;
        Mail::shouldReceive('raw')->andReturnUsing(function () use (&$calls): void {
            if (++$calls === 3) {
                throw new \RuntimeException('mail down');
            }
        });
        $this->assertSame($n - 1, app(ChangeNotices::class)->send());
        $this->assertSame(1, GbpChangeNotice::query()->whereNull('sent_at')->count());
        $this->assertSame(1, app(ChangeNotices::class)->send());
        $this->assertSame(0, app(ChangeNotices::class)->send());
    }

    public function test_held_profiles_and_the_time_budget_do_not_starve_the_rest(): void
    {
        $fleet = $this->fleet(12);
        foreach ($fleet as [$business, $binding]) {
            $this->approved($business, $binding);
        }
        // The first three cannot be written to; their items stay approved.
        foreach (array_slice($fleet, 0, 3) as [, $binding]) {
            $binding->update(['has_voice_of_merchant' => false]);
        }

        $this->assertSame(0, app(\App\Library\GbpPublishing\GbpPublisher::class)->publishDue(seconds: 0), 'No time, nothing claimed.');
        $this->assertSame(0, GbpPublishItem::query()->where('status', GbpPublishItem::STATUS_SENDING)->count());
        $this->assertSame(9, $this->publish());
        $this->assertSame(3, GbpPublishItem::query()->where('status', GbpPublishItem::STATUS_APPROVED)->count());
    }

    public function test_rate_limits_interruption_pause_revocation_and_unlinking(): void
    {
        $fleet = $this->fleet(8);
        $items = array_map(fn (array $pair) => $this->approved(...$pair), $fleet);

        // Rate limited on one profile: it keeps its approval, the others go out.
        $this->publishing->failNext = \App\Exceptions\GoogleBusinessProfile\GoogleBusinessProfileProviderException::rateLimited();
        // A run that died mid-send is surfaced, never replayed.
        $items[2]->update(['status' => GbpPublishItem::STATUS_SENDING]);
        DB::table('gbp_publish_items')->where('id', $items[2]->id)->update(['updated_at' => now()->subHours(2)]);
        // Emergency pause for one client, revoked sign-in for another, one client unlinked.
        app(\App\Library\AgencySeo\AgencySeoContext::class)->clientSettings((int) $this->ctx['agencyWorkspace']->id, (int) $fleet[3][0]->id)->fill(['paused_at' => now()])->save();
        BusinessGoogleConnection::query()->where('business_id', $fleet[4][0]->id)->update(['state' => GoogleConnectionState::Revoked->value]);
        app(\App\Library\Workspace\AgencyClientRelationshipManager::class)->terminate((int) $this->ctx['agencyOwner']->user_id,
            \App\Models\AgencyClientWorkspaceRelationship::query()->where('client_workspace_id', $fleet[5][0]->workspace_id)->firstOrFail(), 'Ended.');

        $this->publish();

        $status = fn (int $i): string => (string) $items[$i]->fresh()->status;
        $this->assertSame(GbpPublishItem::STATUS_APPROVED, $status(0));
        $this->assertSame('rate_limited', $items[0]->fresh()->failure_reason);
        $this->assertSame(GbpPublishItem::STATUS_PUBLISHED, $status(1));
        $this->assertSame(GbpPublishItem::STATUS_FAILED, $status(2));
        $this->assertSame('outcome_unknown', $items[2]->fresh()->failure_reason);
        $this->assertSame(GbpPublishItem::STATUS_APPROVED, $status(3));
        $this->assertSame(GbpPublishItem::STATUS_APPROVED, $status(4));
        $this->assertSame(GbpPublishItem::STATUS_DRAFT, $status(5), 'Unlinking takes back what the agency approved.');
        $this->assertSame(GbpPublishItem::STATUS_PUBLISHED, $status(6));

        // After the limit lifts the held item goes out exactly once.
        $this->publish();
        $this->publish();
        $this->assertSame(GbpPublishItem::STATUS_PUBLISHED, $status(0));
        $sent = array_column($this->publishing->writes(), 'location');
        $this->assertSame(count($sent), count(array_unique($sent)));
    }

    public function test_the_daily_local_date_and_authorization_expiry(): void
    {
        $this->photo();
        $this->mode(GbpSettings::AUTOPILOT);
        $this->authorizeAutopilot('post', 1);
        $agency = $this->ctx['agencyWorkspace']->fresh();
        $business = $this->ctx['clientBusiness']->fresh();
        $authorizations = app(\App\Library\GbpAutopilot\Authorizations::class);
        $this->assertNotNull($authorizations->active($agency, $business, 'post'));

        Carbon::setTestNow(now()->addDays(181));
        $this->assertNull($authorizations->active($agency, $business, 'post'));

        Carbon::setTestNow(Carbon::parse('2026-12-09 23:30:00', 'UTC'));
        foreach (['Pacific/Auckland' => '2026-12-10', 'America/Vancouver' => '2026-12-09'] as $zone => $date) {
            $business->forceFill(['timezone' => $zone])->save();
            $rows = app(\App\Library\GbpAutopilot\CalendarPreview::class)->build($agency, $business->fresh())['posts'];
            foreach ($rows as $row) {
                $this->assertGreaterThan($date, $row['date'], $zone);
            }
        }
    }
}
