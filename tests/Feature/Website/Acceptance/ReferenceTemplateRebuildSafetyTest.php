<?php

namespace Tests\Feature\Website\Acceptance;

use App\Library\Seo\Content\ArticleMarkdown;
use App\Library\Website\WebsiteDraftPageService;
use App\Library\Website\WebsitePublisher;
use App\Models\Website;
use App\Models\WebsiteArticle;
use App\Models\WebsiteGuidedGenerationAttempt;
use App\Models\WebsitePage;
use App\Models\WebsiteRevision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Website\Concerns\CreatesWebsiteFixtures;
use Tests\Feature\Website\Concerns\DrivesGuidedWizard;
use Tests\TestCase;

/**
 * Rebuilding a PUBLISHED Photo Booth site into one of the new reference templates, through the real controller, guided-generation
 * commit service, draft reconciler, page service, publisher and rollback — all on the isolated test database with fixture data.
 *
 * Deterministic: the guided blueprint path writes the pages (no AI provider; the client is a mock that must never be called).
 * Not a real customer: no production data is read or written.
 */
final class ReferenceTemplateRebuildSafetyTest extends TestCase
{
    use RefreshDatabase;
    use CreatesWebsiteFixtures, DrivesGuidedWizard {
        DrivesGuidedWizard::tenant insteadof CreatesWebsiteFixtures;
    }

    private string $publicRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedGuidedWizard();

        $this->publicRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ref-rebuild-' . uniqid();
        mkdir($this->publicRoot, 0755, true);
        $this->app->usePublicPath($this->publicRoot);

        $ai = \Mockery::mock(\App\Library\Website\WebsiteAiGenerationClient::class);
        $ai->shouldNotReceive('complete');
        $ai->shouldReceive('lastCallWasBudgetExhausted')->andReturn(false);
        $ai->shouldReceive('lastRefusalReason')->andReturn(null);
        $this->app->instance(\App\Library\Website\WebsiteAiGenerationClient::class, $ai);
    }

    protected function tearDown(): void
    {
        if ($this->publicRoot !== '' && is_dir($this->publicRoot)) {
            exec('rm -rf ' . escapeshellarg($this->publicRoot));
        }
        parent::tearDown();
    }

    protected function uploadPhoto(string $name = 'photo', string $unique = ''): string
    {
        $response = $this->jpost($this->url('backdrop-image.upload'), ['photo' => \Tests\Support\WebsiteAcceptance\PhotoBoothFixture::jpeg(900, 700, $name, crc32($name . $unique) % 1000), 'name' => $name]);
        $response->assertOk();

        return (string) $response->json('path');
    }

    /** A published canonical Photo Booth site whose owner then edited the draft and added their own pages. */
    private function publishedSiteWithOwnerEdits(): Website
    {
        $this->tenant(['name' => 'Rebuild Fixture Booths'], ['city' => 'Boise', 'region' => 'ID']);
        $this->completeGuidedSetup();
        $this->uploadGalleryPhotos(6);
        Website::where('business_id', $this->business->id)->update(['template_key' => 'photo_booth_modern']);
        $this->post($this->url('generate'), ['answers_revision' => $this->wizardSession()->answers_revision])->assertRedirect();
        $website = Website::where('business_id', $this->business->id)->firstOrFail();

        // The owner's own pages: a legal page and a page the generator never plans (excluded from the rebuild).
        $pages = app(WebsiteDraftPageService::class);
        $text = fn (string $heading) => [['type' => 'text', 'data' => ['heading' => $heading, 'body' => 'Owner written, never generated.']]];
        $pages->createPage($website, ['title' => 'Privacy Policy', 'slug' => 'privacy-policy', 'sections' => $text('Our privacy policy')]);
        $pages->createPage($website, ['title' => 'Our Story', 'slug' => 'our-story-notes', 'sections' => $text('The owner story')]);

        // The owner also edited the generated home page in the draft before publishing.
        $home = $website->pages()->where('is_home', true)->firstOrFail();
        $sections = $home->sections;
        $sections[0]['data']['heading'] = 'OWNER-EDITED-HOME-HEADING';
        $home->sections = $sections;
        $home->save();

        return $website->fresh();
    }

    private function publish(Website $website): WebsiteRevision
    {
        return app(WebsitePublisher::class)->publish($website->fresh(), $this->platformAdminId());
    }

    /** @return array<string, array{uid: string, sections: mixed, title: string}> slug ('' = home) => page facts */
    private function draft(Website $website): array
    {
        return $website->pages()->orderBy('id')->get()->mapWithKeys(fn (WebsitePage $p) => [$p->is_home ? '' : (string) $p->slug => ['uid' => $p->uid, 'sections' => $p->sections, 'title' => $p->title]])->all();
    }

    /** @return array<string, string> slug => uid of the live revision's pages */
    private function live(Website $website): array
    {
        return collect($website->fresh()->publishedRevision->snapshot['pages'])->mapWithKeys(fn ($p) => [(string) ($p['slug'] ?? '') => $p['uid']])->all();
    }

    private function rebuildToReference(Website $website, string $template = 'photo_booth_reference_kaleb')
    {
        return $this->post(route('customer.workspaces.businesses.website.rebuild', [$this->workspace->uid, $this->business->uid]), [
            'template_key' => $template, 'confirm_rebuild' => '1', 'idempotency_key' => 'rebuild-' . uniqid(),
        ]);
    }

    public function test_rebuilding_a_published_site_into_a_reference_template_never_touches_the_live_site_and_keeps_identities(): void
    {
        $website = $this->publishedSiteWithOwnerEdits();
        $first = $this->publish($website);
        $website->refresh();

        // 1–2. Record the live state: revision, snapshot, public output, page identities and article references.
        $liveRevisionId = $website->published_revision_id;
        $snapshotBefore = $first->fresh()->snapshot;
        $liveBefore = $this->live($website);
        $servicePageSlug = collect(array_keys($liveBefore))->first(fn ($slug) => str_starts_with((string) $slug, 'service-') || str_contains((string) $slug, 'photo-booth'));
        $this->assertNotNull($servicePageSlug);
        $article = (new WebsiteArticle())->forceFill([
            'business_id' => $this->business->id, 'website_id' => $website->id, 'title' => 'Planning your booth', 'slug' => 'planning-your-booth',
            'status' => 'published', 'noindex' => false, 'body' => 'Read [our booth](page:' . $liveBefore[$servicePageSlug] . ') and [home](page:' . $liveBefore[''] . ').',
            'supports_page_uid' => $liveBefore[$servicePageSlug], 'published_at' => now(),
        ]);
        $article->save();
        // Captured after the article exists: the live Blog navigation reflects published articles, which is the Blog engine's job.
        $publicBefore = $this->get(route('public.website.home', $website->public_id))->assertOk()->getContent();
        $this->assertStringContainsString('OWNER-EDITED-HOME-HEADING', $publicBefore);
        $this->assertStringNotContainsString('wd-reference-kaleb', $publicBefore);
        $draftBefore = $this->draft($website);

        // 3. Rebuild the draft with a reference template through the real endpoint (guided blueprint, no AI).
        $this->rebuildToReference($website)->assertRedirect();
        $website->refresh();
        $attempt = WebsiteGuidedGenerationAttempt::where('website_id', $website->id)->latest('id')->firstOrFail();
        $this->assertSame('succeeded', $attempt->status, (string) $attempt->failure_reason);
        $this->assertSame('photo_booth_reference_kaleb', $website->template_key);

        // 4. The published revision and the public site are exactly as they were.
        $this->assertSame($liveRevisionId, $website->published_revision_id);
        $this->assertEquals($snapshotBefore, WebsiteRevision::findOrFail($liveRevisionId)->snapshot);
        $this->assertSame($liveBefore, $this->live($website));
        $publicAfter = $this->get(route('public.website.home', $website->public_id))->assertOk()->getContent();
        $this->assertSame($publicBefore, $publicAfter, 'public output is byte-identical until the owner publishes');

        // 5. Only intended draft pages were replaced: the legal page and the owner's own excluded page are untouched.
        $draftAfter = $this->draft($website);
        foreach (['privacy-policy', 'our-story-notes'] as $kept) {
            $this->assertArrayHasKey($kept, $draftAfter);
            $this->assertSame($draftBefore[$kept]['uid'], $draftAfter[$kept]['uid']);
            $this->assertEquals($draftBefore[$kept]['sections'], $draftAfter[$kept]['sections'], "{$kept} content preserved");
        }
        $this->assertNotEquals($draftBefore['']['sections'], $draftAfter['']['sections'], 'the generated home page was rewritten for the new template');
        $this->assertStringNotContainsString('OWNER-EDITED-HOME-HEADING', json_encode($draftAfter['']['sections']));
        $this->assertSame('hero', $draftAfter['']['sections'][0]['type']);

        // 6. Matching pages keep their identity, so articles pointing at them stay usable.
        $this->assertSame($liveBefore[''], $draftAfter['']['uid'], 'home keeps its uid');
        $this->assertSame($liveBefore[$servicePageSlug], $draftAfter[$servicePageSlug]['uid'], 'the service page keeps its uid');
        $this->assertSame(count($draftAfter), count(array_unique(array_column($draftAfter, 'uid'))), 'no uid is used twice');

        // …and after the owner publishes the rebuilt draft, the article references still resolve to the same pages.
        $second = $this->publish($website);
        $snapshotPages = collect($second->fresh()->snapshot['pages'])->keyBy('uid');
        $this->assertTrue($snapshotPages->has($liveBefore[$servicePageSlug]));
        $html = (string) ArticleMarkdown::toHtml($article->body, fn ($type, $uid) => $type === 'page' && $snapshotPages->has($uid) ? '/' . $snapshotPages[$uid]['slug'] : null);
        $this->assertStringContainsString('<a href="/' . $servicePageSlug . '"', $html);
        $this->assertStringContainsString('wd-reference-kaleb', $this->get(route('public.website.home', $website->public_id))->assertOk()->getContent(), 'the new design is live only after publishing');

        // 8. The existing revision rollback restores the prior public snapshot.
        app(WebsitePublisher::class)->rollback($website->fresh(), $first->uid);
        $website->refresh();
        $this->assertSame($liveRevisionId, $website->published_revision_id);
        $this->assertSame($liveBefore, $this->live($website));
        $this->assertEquals($snapshotBefore, WebsiteRevision::findOrFail($liveRevisionId)->snapshot);
        $restored = $this->get(route('public.website.home', $website->public_id))->assertOk()->getContent();
        $this->assertSame($publicBefore, $restored, 'the previous public site is served again, byte for byte');
    }

    public function test_a_failure_part_way_through_the_rebuild_leaves_the_draft_and_the_published_revision_unchanged(): void
    {
        $website = $this->publishedSiteWithOwnerEdits();
        $first = $this->publish($website);
        $website->refresh();
        $liveRevisionId = $website->published_revision_id;
        $snapshotBefore = $first->fresh()->snapshot;
        $draftBefore = $this->draft($website);
        $templateBefore = $website->template_key;

        // Everything runs for real (controller, commit service, reconciler, page service, transaction). The third page INSERT is made to
        // fail by a model event, after the delete and the first two inserts ran inside the commit transaction: they must roll back with it.
        $writes = 0;
        $armed = true;
        WebsitePage::creating(function () use (&$writes, &$armed) {
            if ($armed && ++$writes === 3) {
                throw new \RuntimeException('simulated failure while writing the third page');
            }
        });

        try {
            $this->rebuildToReference($website);
        } finally {
            $armed = false;   // the listener stays registered for the process but is inert from here on
        }
        $this->assertSame(3, $writes, 'the failure really happened mid-write');

        $website->refresh();
        $this->assertSame('failed', WebsiteGuidedGenerationAttempt::where('website_id', $website->id)->latest('id')->firstOrFail()->status);

        // Draft: same pages, same uids, same content (including the owner's edits and own pages), same template.
        $draftAfter = $this->draft($website);
        $this->assertSame(array_keys($draftBefore), array_keys($draftAfter));
        foreach ($draftBefore as $slug => $page) {
            $this->assertSame($page['uid'], $draftAfter[$slug]['uid']);
            $this->assertEquals($page['sections'], $draftAfter[$slug]['sections'], "{$slug} unchanged");
        }
        $this->assertStringContainsString('OWNER-EDITED-HOME-HEADING', json_encode($draftAfter['']['sections']));
        $this->assertSame($templateBefore, $website->template_key);

        // Published: revision, snapshot and public output untouched.
        $this->assertSame($liveRevisionId, $website->published_revision_id);
        $this->assertEquals($snapshotBefore, WebsiteRevision::findOrFail($liveRevisionId)->snapshot);
        $this->get(route('public.website.home', $website->public_id))->assertOk()->assertSee('OWNER-EDITED-HOME-HEADING');
    }
}
