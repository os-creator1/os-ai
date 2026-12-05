<?php

namespace Tests\Feature\Website\GuidedGeneration;

use App\Jobs\Website\RunGuidedWebsiteGenerationJob;
use App\Models\Website;
use App\Models\WebsiteGuidedGenerationAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Website\Concerns\CreatesWebsiteFixtures;
use Tests\Feature\Website\Concerns\DrivesSmartWizard;
use Tests\Feature\Website\Concerns\FakesGuidedWebsiteAi;
use Tests\TestCase;

/**
 * The two screens an owner sees after pressing Generate for the FIRST time: "building" and "draft ready". The queue is
 * faked so the job is only run when the test says so, and the AI client is the existing deterministic fake — no provider
 * call is ever made and nothing is published.
 */
class FirstBuildScreensTest extends TestCase
{
    use RefreshDatabase;
    use CreatesWebsiteFixtures;
    use DrivesSmartWizard;
    use FakesGuidedWebsiteAi;

    private object $workspace;

    private object $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSmartWizard();
    }

    /** Completes the setup and presses Generate with an asynchronous (not yet run) queue; returns the progress URL. */
    private function startFirstBuild(): string
    {
        // A non-sync default makes generate() redirect to the progress screen exactly as it does in production.
        config(['queue.default' => 'database']);
        Queue::fake();

        [$customer, $this->business, $this->workspace] = $this->entitledTenant();
        $this->authenticateAsCustomer($customer);
        // Same facts the existing generation acceptance fixtures give the quality gate: a market and a phone number.
        (new \App\Models\BusinessLocation())->forceFill(['business_id' => $this->business->id, 'is_primary' => true, 'service_mode' => 'service_area', 'name' => 'Main', 'city' => 'Petal', 'region' => 'Mississippi', 'country_code' => 'US'])->save();
        \Illuminate\Support\Facades\DB::table('businesses')->where('id', $this->business->id)->update(['phone' => '6015550142']);
        $this->fakeProvider();
        $this->completeV2Setup($this->workspace, $this->business);

        $response = $this->post($this->wizardUrl($this->workspace, $this->business, 'setup.generate'));
        $response->assertRedirectContains('/website/generation?since=');

        return $response->headers->get('Location');
    }

    private function runQueuedJob(): void
    {
        Queue::assertPushed(RunGuidedWebsiteGenerationJob::class, 1);
        $job = Queue::pushed(RunGuidedWebsiteGenerationJob::class)->first();
        app()->call([$job, 'handle']);
    }

    /** Just the screen's own markup: from the stage to the "lost contact" box that follows it. */
    private function stageOf(string $html): string
    {
        $start = (int) strpos($html, 'data-fb-stage');

        return substr($html, $start, (int) strpos($html, 'data-fb-lost') - $start);
    }

    private function website(): Website
    {
        return Website::where('business_id', $this->business->id)->sole();
    }

    private function statusUrl(string $progressUrl): string
    {
        parse_str((string) parse_url($progressUrl, PHP_URL_QUERY), $query);

        return route('customer.workspaces.businesses.website.generation.status', [$this->workspace->uid, $this->business->uid, 'since' => $query['since'], 'mode' => $query['mode']]);
    }

    public function test_a_queued_first_build_shows_the_building_screen_with_an_indeterminate_indicator_only(): void
    {
        $progress = $this->startFirstBuild();

        $page = $this->get($progress)->assertOk()
            ->assertSee('Building your website')
            ->assertSee('Your new site is taking shape', false)
            ->assertSee('fb-track', false)
            ->assertSee('data-state-now="running"', false)
            ->assertDontSee('Your website is ready')
            ->assertDontSee('Writing…', false);

        // Indeterminate only: no percentage is ever printed in the stage, only the sliding bar.
        $this->assertStringNotContainsString('%', strip_tags($this->stageOf($page->getContent())));

        // Nothing has been written yet, so the mock site is skeleton — never invented page text.
        $this->assertStringContainsString('class="skl"', $page->getContent());
        // The poll only ever reports what the backend knows: running. No percentage, step or page count.
        $this->getJson($this->statusUrl($progress))->assertOk()->assertExactJson(['state' => 'running']);
        // Building must not enable publishing, and the draft is not yet generated.
        $this->assertNull($this->website()->published_revision_id);
        $this->assertSame(0, $this->website()->pages()->count());
    }

    public function test_reopening_the_website_while_building_reconnects_to_the_same_build(): void
    {
        $progress = $this->startFirstBuild();
        $lease = $this->website()->generation_lease_token;

        // The Website entry (sidebar link / new tab) and the review screen both land back on the progress screen.
        foreach ([route('customer.workspaces.businesses.website.studio.show', [$this->workspace->uid, $this->business->uid]), $this->wizardUrl($this->workspace, $this->business, 'setup.review')] as $entry) {
            $location = $this->get($entry)->assertRedirectContains('/website/generation?since=')->headers->get('Location');
            $this->assertStringContainsString('mode=full_generation', $location);
            $this->get($location)->assertOk()->assertSee('data-state-now="running"', false);
        }

        // A refresh of the progress URL itself shows the same running build; no second build was queued or leased.
        $this->get($progress)->assertOk()->assertSee('data-state-now="running"', false);
        Queue::assertPushed(RunGuidedWebsiteGenerationJob::class, 1);
        $this->assertSame($lease, $this->website()->generation_lease_token);
    }

    public function test_a_real_rebuild_lease_over_a_saved_draft_keeps_the_owner_in_studio_not_on_the_first_build_screen(): void
    {
        // A saved draft from a real first build, then a rebuild started through the real controller. The queue is faked, so the
        // controller takes the generation lease and queues the job, which is never run: the lease stays held.
        $this->startFirstBuild();
        $this->runQueuedJob();
        $website = $this->website();
        $draftTitles = $website->pages()->pluck('title', 'id')->all();
        $this->assertNotEmpty($draftTitles);

        $this->post(route('customer.workspaces.businesses.website.rebuild', [$this->workspace->uid, $this->business->uid]), ['template_key' => 'photo_booth_modern', 'confirm_rebuild' => '1', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()])
            ->assertRedirectContains('/website/generation?since=')
            ->assertRedirectContains('mode=rebuild');
        Queue::assertPushed(RunGuidedWebsiteGenerationJob::class, 2);
        $this->assertNotNull($this->website()->generation_lease_token, 'The rebuild holds the lease.');

        // Website entry while the rebuild runs: Studio itself, not a redirect to the first-build screen, and the draft is intact.
        $studio = $this->get(route('customer.workspaces.businesses.website.studio.show', [$this->workspace->uid, $this->business->uid]));
        $studio->assertOk()->assertDontSee('data-first-build', false);
        $this->assertSame($draftTitles, $this->website()->pages()->pluck('title', 'id')->all());

        // The existing draft is still reachable: its home page previews, and the setup review does not reconnect to a first build.
        $homeUid = $website->pages()->where('is_home', true)->value('uid');
        $this->get(route('customer.workspaces.businesses.website.preview', [$this->workspace->uid, $this->business->uid, $homeUid]))->assertOk();
        $review = $this->get($this->wizardUrl($this->workspace, $this->business, 'setup.review'));
        $this->assertStringNotContainsString('mode=full_generation', (string) $review->headers->get('Location'));
    }

    public function test_when_the_build_succeeds_the_poll_hands_off_to_the_draft_ready_screen_for_the_exact_draft(): void
    {
        $progress = $this->startFirstBuild();
        $this->get($progress)->assertSee('data-state-now="running"', false);

        $this->runQueuedJob();

        $attempt = WebsiteGuidedGenerationAttempt::where('website_id', $this->website()->id)->sole();
        $this->assertSame(WebsiteGuidedGenerationAttempt::STATUS_SUCCEEDED, $attempt->status);
        $this->getJson($this->statusUrl($progress))->assertOk()->assertJsonPath('state', 'succeeded')->assertJsonPath('attempt_uid', $attempt->uid);

        // The hand-off fetches this same URL; the server answers with the draft-ready screen. (No manual refresh needed.)
        $website = $this->website();
        $home = $website->pages()->where('is_home', true)->sole();
        $ready = $this->get($progress)->assertOk()
            ->assertSee('Your website is ready!', false)
            ->assertSee('data-attempt-uid="' . $attempt->uid . '"', false)
            ->assertSee('All ' . $website->pages()->count() . ' pages are written', false)
            ->assertSee(e($home->sections[0]['data']['heading']), false)
            ->assertDontSee('data-state="running"', false);

        // The primary CTA opens the home page of the draft that was just saved — and that page really renders.
        $preview = route('customer.workspaces.businesses.website.preview', [$this->workspace->uid, $this->business->uid, $home->uid]);
        $this->assertMatchesRegularExpression('#<a class="btn btn-primary" href="' . preg_quote($preview, '#') . '"[^>]*data-testid="draft-review-cta"#', $ready->getContent());
        $this->get($preview)->assertOk();

        // The two buttons, label by destination: the primary opens the new draft's home page; the secondary opens Website Studio
        // (there is no separate full-site preview route, so it is not labelled as one).
        $studio = route('customer.workspaces.businesses.website.studio.show', [$this->workspace->uid, $this->business->uid]);
        $this->assertMatchesRegularExpression('#<a class="btn btn-primary" href="' . preg_quote($preview, '#') . '"[^>]*data-testid="draft-review-cta"[^>]*>\s*Review your website#', $ready->getContent());
        $this->assertMatchesRegularExpression('#<a class="btn btn-outline-secondary" href="' . preg_quote($studio, '#') . '" data-testid="draft-studio-cta">Open Website Studio</a>#', $ready->getContent());
        $ready->assertDontSee('Preview full site');
        $this->get($studio)->assertOk();

        // The numbers are counted from the saved draft.
        $this->assertStringContainsString('<b>' . $website->pages()->count() . '</b><span>pages written</span>', $ready->getContent());

        // Publication stays a separate, explicit action: nothing here published, and no publish control is on this screen.
        $this->assertNull($website->published_revision_id);
        $this->assertSame('draft', $website->status->value);
        $ready->assertDontSee(route('customer.workspaces.businesses.website.publish', [$this->workspace->uid, $this->business->uid]), false);
        $ready->assertSee("Your live site doesn't change until you publish this draft.", false);

        // Once built, the Website entry opens Studio instead of the progress screen.
        $this->get(route('customer.workspaces.businesses.website.studio.show', [$this->workspace->uid, $this->business->uid]))->assertOk();
    }

    public function test_a_failed_first_build_shows_the_failure_with_the_existing_retry_path_not_a_permanent_loader(): void
    {
        $progress = $this->startFirstBuild();

        // An invalid provider answer: the commit service rejects it and records a failed attempt.
        $ai = \Mockery::mock(\App\Library\Website\WebsiteAiGenerationClient::class);
        $ai->shouldReceive('lastCallWasBudgetExhausted')->andReturn(false);
        $ai->shouldReceive('lastRefusalReason')->andReturn(null);
        $ai->shouldReceive('complete')->andReturn(json_encode(['pages' => [['page_key' => 'invented', 'title' => 'X', 'seo_title' => null, 'meta_description' => null, 'sections' => []]]]));
        $this->app->instance(\App\Library\Website\WebsiteAiGenerationClient::class, $ai);

        $this->runQueuedJob();

        $this->assertNull($this->website()->fresh()->generation_lease_token, 'The lease is released, so nothing is left to wait on.');
        $this->getJson($this->statusUrl($progress))->assertOk()->assertJsonPath('state', 'failed')->assertJsonStructure(['message']);

        $retry = $this->wizardUrl($this->workspace, $this->business, 'setup.review');
        $this->get($progress)->assertOk()
            ->assertSee("We couldn't finish building your website", false)
            ->assertSee('Go back and try again')
            ->assertSee('href="' . $retry . '"', false)
            ->assertDontSee('data-state="running"', false)
            ->assertDontSee('Your website is ready');

        // The retry target works: the owner is back on the review screen with Generate available, not redirected away.
        $this->get($retry)->assertOk();
        $this->assertSame(0, $this->website()->pages()->count());
    }

    public function test_a_crashed_worker_with_an_expired_lease_resolves_to_failed_instead_of_building_forever(): void
    {
        $progress = $this->startFirstBuild();
        $this->get($progress)->assertSee('data-state-now="running"', false);

        // The worker died: the lease is long past its expiry, and no job will ever settle it.
        Website::whereKey($this->website()->id)->update(['generation_lease_started_at' => now()->subMinutes(30)]);

        $this->getJson($this->statusUrl($progress))->assertOk()->assertJsonPath('state', 'failed');
        $this->get($progress)->assertOk()->assertSee('data-state-now="failed"', false)->assertSee('Go back and try again');
    }

    public function test_a_rebuild_keeps_its_existing_plain_progress_screen(): void
    {
        $this->startFirstBuild();
        $this->runQueuedJob();

        $this->get(route('customer.workspaces.businesses.website.generation.progress', [$this->workspace->uid, $this->business->uid, 'since' => 0, 'mode' => 'rebuild']))
            ->assertOk()
            ->assertSee('generation-running-text', false)
            ->assertDontSee('data-first-build', false);
    }
}
