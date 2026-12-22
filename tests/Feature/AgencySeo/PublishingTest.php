<?php

namespace Tests\Feature\AgencySeo;

use App\Library\AgencySeo\Approvals;
use App\Library\AgencySeo\TaskRunner;
use App\Library\AgencySeo\TaskStatus;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoSiteChange;
use App\Models\AgencySeoTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AgencySeo\Concerns\AgencySeoScenario;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** The calendar, and approved changes to a hosted static site: preview, publish, serve, verify, roll back. */
class PublishingTest extends TestCase
{
    use AgencySeoScenario;
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpScenario();
        $this->hostedSite();
        // The "live" site answers with exactly what the app would serve.
        Http::fake(['https://snapbooth.test/*' => function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return Http::response((string) app(\App\Library\AgencySeo\Sites\SitePublisher::class)->rendered('snap', $path));
        }]);
    }

    protected function tearDown(): void
    {
        $this->tearDownScenario();
        parent::tearDown();
    }

    /** The test client drops trailing slashes, which matter on a static site. */
    private function visit(string $url): \Illuminate\Testing\TestResponse
    {
        return \Illuminate\Testing\TestResponse::fromBaseResponse(app(\Illuminate\Contracts\Http\Kernel::class)->handle(\Illuminate\Http\Request::create($url)));
    }

    private function source(string $path = 'index.html'): string
    {
        return (string) file_get_contents($this->sites.'/snap/site/'.$path);
    }

    public function test_a_title_is_previewed_published_served_verified_and_rolled_back_without_touching_the_source(): void
    {
        $original = $this->source();
        $this->refresh();
        $task = $this->task('WEB-TITLE', 'snap:home');
        $this->assertSame('site_meta', $task->action_type);
        $new = (string) $task->proposed_value['v'];

        $this->authenticateAs($this->ctx['agencyOwner']);
        $preview = $this->get(route('customer.workspaces.agency.seo.tasks.preview', [$this->ctx['agencyWorkspace']->uid, $task->uid]));
        $preview->assertOk()->assertSee('<title>'.e($new).'</title>', false);
        $this->assertStringContainsString('sandbox', (string) $preview->headers->get('Content-Security-Policy'));
        $this->assertSame(0, AgencySeoSiteChange::query()->count(), 'A preview publishes nothing.');

        $task = $this->approve($task);

        $this->assertSame(TaskStatus::Verified, $task->status, (string) $task->failure_reason);
        $this->assertSame($original, $this->source(), 'The committed source is never written.');
        $served = $this->get('http://snapbooth.test/')->assertOk()->getContent();
        $this->assertStringContainsString('<title>'.e($new).'</title>', $served);
        $this->assertStringContainsString('<form data-lead-endpoint="https://app.test/lead"><input name="email"><button>Send</button></form>', $served);

        app(Approvals::class)->rollback($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $task->uid);
        $this->assertSame(TaskStatus::RolledBack, $task->fresh()->status);
        $this->assertSame($original, app(\App\Library\AgencySeo\Sites\SitePublisher::class)->rendered('snap', '/'), 'Rolled back to the original page.');
    }

    public function test_the_calendar_is_grounded_approved_and_published_as_a_new_page(): void
    {
        $this->refresh();
        $contents = AgencySeoContent::query()->get();
        $this->assertGreaterThanOrEqual(4, $contents->where('type', 'gbp_post')->count());
        $this->assertSame(2, $contents->where('type', 'article')->count());
        $this->assertSame($contents->where('type', 'gbp_post')->count(), $contents->where('type', 'gbp_post')->pluck('body')->unique()->count(), 'No two posts are the same text.');
        $this->assertSame(1, $contents->where('type', 'service_page')->count(), 'Only the service without a page gets one.');
        foreach ($contents as $content) {
            $this->assertDoesNotMatchRegularExpression('/\$\d|years|award|guarantee|best/i', $content->body);
        }
        $count = $contents->count();
        $this->refresh();
        $this->assertSame($count, AgencySeoContent::query()->count(), 'Running again drafts nothing twice.');

        $task = $this->approve($this->task('CONT-SERVICE'));

        $this->assertSame(TaskStatus::Verified, $task->status, (string) $task->failure_reason);
        $this->visit('http://snapbooth.test/360-video-booth')->assertRedirect('/360-video-booth/');
        $served = $this->visit('http://snapbooth.test/360-video-booth/')->assertOk()->getContent();
        $this->assertStringContainsString('360 Video Booth in Toronto', $served);
        $this->assertStringContainsString('<header>', $served);
        $this->assertStringContainsString('360-video-booth', $this->get('http://snapbooth.test/sitemap.xml')->getContent());

        app(Approvals::class)->rollback($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $task->uid);
        $this->visit('http://snapbooth.test/360-video-booth/')->assertNotFound();
    }

    public function test_a_post_waits_for_its_date_and_a_rejected_draft_never_returns(): void
    {
        $this->refresh();
        $posts = AgencySeoTask::query()->where('rule_id', 'CONT-GBPCAL')->orderBy('id')->get();

        $task = $this->approve($posts[0]);
        $this->assertSame(TaskStatus::Approved, $task->status);
        $this->assertTrue($task->scheduled_for->isFuture());

        app(Approvals::class)->reject($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $posts[1]->uid);
        $this->refresh();
        $this->assertSame(TaskStatus::Rejected, $posts[1]->fresh()->status);

        // On the day, with no Google profile connected, it says so instead of claiming it was posted.
        $this->travelTo($task->scheduled_for->copy()->addMinute());
        app(TaskRunner::class)->sweep();
        $task->refresh();
        $this->assertSame(TaskStatus::Blocked, $task->status);
        $this->assertStringContainsString('Connect', (string) $task->failure_reason);
    }

    public function test_a_change_that_would_not_keep_the_forms_is_refused(): void
    {
        file_put_contents($this->sites.'/snap/site/index.html', '<html><head></head><body><form><input name="email"></form></body></html>');
        $business = $this->ctx['clientBusiness'];

        $this->expectException(\App\Library\AgencySeo\ExecutionRefused::class);
        app(\App\Library\AgencySeo\Sites\SitePublisher::class)->publish($business, 'snap', '/', 'block', ['title' => 'x', 'body' => 'y'], 1);
    }
}
