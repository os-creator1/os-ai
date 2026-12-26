<?php

namespace Tests\Feature\Newsletters;

use App\Library\Newsletters\EmailContent;
use App\Library\Newsletters\EmailRenderer;
use App\Library\Newsletters\EmailSuppression;
use App\Library\Newsletters\ModeConverter;
use App\Models\BusinessEmailMessage;
use App\Models\Newsletter;
use App\Models\NewsletterRecipient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\BusinessEmail\Concerns\CreatesBusinessEmailFixtures;
use Tests\TestCase;

class NewslettersTest extends TestCase
{
    use CreatesBusinessEmailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->bindFakeEmailProviders();
    }

    private function url(object $workspace, object $business, string $path = ''): string
    {
        return url('/workspaces/' . $workspace->uid . '/businesses/' . $business->uid . '/newsletters' . $path);
    }

    private function designed(string $headline = 'Winter news'): array
    {
        return ['mode' => 'designed', 'theme' => ['accent' => '#0a7d4f'], 'blocks' => [
            ['id' => 'h1', 'type' => 'heading', 'props' => ['text' => $headline, 'level' => '1']],
            ['id' => 'c1', 'type' => 'columns', 'props' => [], 'columns' => [
                [['id' => 't1', 'type' => 'text', 'props' => ['text' => 'Hi {{contact.first_name|friend}}, **welcome**.']]],
                [['id' => 'i1', 'type' => 'image', 'props' => ['src' => 'https://evil.example/x.png', 'asset_uid' => 'not-mine', 'alt' => 'Photo']]],
            ]],
            ['id' => 'b1', 'type' => 'button', 'props' => ['label' => 'Book now', 'url' => 'https://example.com/book']],
        ]];
    }

    /** A ready tenant: owner, connected mailbox, and a list with a duplicate and a soon-to-unsubscribe contact. */
    private function fixture(): array
    {
        [$customer, $business, $workspace] = $this->emailTenant();
        $this->activeAccount($business);
        $a = $this->contactWithEmails($business, ['ann@example.com'], null, 'Ann');
        $dup = $this->contactWithEmails($business, ['ANN@example.com']);
        $b = $this->contactWithEmails($business, ['bob@example.com'], null, 'Bob');
        $gone = $this->contactWithEmails($business, ['gone@example.com']);
        $groupId = (int) DB::table('contact_groups')->where('business_id', $business->id)->value('id');

        return [$customer, $business, $workspace, $groupId, $gone];
    }

    public function test_renderer_is_email_safe_has_fallbacks_stacking_and_plain_text(): void
    {
        [, $business] = $this->emailTenant();
        $content = $this->designed('<script>alert(1)</script>');
        $content['blocks'][1]['columns'][1] = [];

        $out = app(EmailRenderer::class)->render(EmailContent::normalize($content), 'Hello {{contact.first_name|there}}', 'Preview', new \App\Library\Merge\MergeContext($business, null), 'https://app.test/email/unsubscribe/x', 'Acme');

        $this->assertSame('Hello there', $out['subject']);
        $this->assertStringContainsString('Hi friend,', $out['text']);
        $this->assertStringNotContainsString('<script>', $out['html']);
        $this->assertStringContainsString('&lt;script&gt;', $out['html']);
        $this->assertStringContainsString('@media only screen and (max-width:620px)', $out['html']);
        $this->assertStringContainsString('class="nl-col"', $out['html']);
        $this->assertStringContainsString('Unsubscribe', $out['html']);
        $this->assertStringContainsString('Book now: https://example.com/book', $out['text']);
        $this->assertStringContainsString('Unsubscribe: https://app.test/email/unsubscribe/x', $out['text']);
    }

    public function test_mode_conversion_preserves_text_and_reports_losses(): void
    {
        $designed = ModeConverter::toDesigned(['mode' => 'simple', 'body' => 'Hello **there**']);
        $this->assertSame('Hello **there**', $designed['blocks'][0]['props']['text']);

        $back = ModeConverter::toSimple($designed);
        $this->assertFalse($back['lossy']);
        $this->assertSame('Hello **there**', $back['content']['body']);

        $lossy = ModeConverter::toSimple(EmailContent::normalize($this->designed()));
        $this->assertTrue($lossy['lossy']);
        $this->assertContains('Two-column layout', $lossy['losses']);
        $this->assertStringContainsString('[Book now](https://example.com/book)', $lossy['content']['body']);
    }

    public function test_draft_roundtrip_foreign_image_stripped_test_send_leaves_draft_and_tenancy(): void
    {
        [$customer, $business, $workspace, $groupId] = $this->fixture();
        $this->authenticateAs($customer);

        $this->post($this->url($workspace, $business), ['name' => 'Winter', 'mode' => 'designed'])->assertRedirect();
        $n = Newsletter::query()->firstOrFail();

        $this->putJson($this->url($workspace, $business, '/' . $n->uid), [
            'subject' => 'Hi {{contact.first_name|there}}', 'content' => $this->designed(), 'contact_group_id' => $groupId, 'reply_to' => 'reply@business.test',
        ])->assertOk();

        // Reopen: blocks are intact, and the foreign image reference was dropped server-side.
        $page = $this->get($this->url($workspace, $business, '/' . $n->uid))->assertOk()->getContent();
        $this->assertStringContainsString('Winter news', $page);
        $saved = $n->fresh()->content;
        $this->assertSame('', $saved['blocks'][1]['columns'][1][0]['props']['src']);

        // Lossy mode change needs confirmation.
        $this->postJson($this->url($workspace, $business, '/' . $n->uid . '/convert'), ['mode' => 'simple'])->assertStatus(409)->assertJson(['needs_confirmation' => true]);

        // Test send: only the entered address, issue stays draft, same renderer (HTML + text).
        $this->postJson($this->url($workspace, $business, '/' . $n->uid . '/test'), ['email' => 'me@example.com'])->assertOk()->assertJson(['status' => 'accepted', 'status_of_issue' => 'draft']);
        $this->assertCount(1, $this->fakeGoogle->sent);
        $sent = $this->fakeGoogle->sent[0];
        $this->assertSame('me@example.com', $sent->toEmail);
        $this->assertSame('[Test] Hi Ann', $sent->subject);
        $this->assertSame('reply@business.test', $sent->replyTo);
        $this->assertStringContainsString('nl-col', (string) $sent->bodyHtml);
        $this->assertSame(0, BusinessEmailMessage::query()->count());

        // Another business's owner cannot see this issue.
        [$other, $otherBiz, $otherWs] = $this->emailTenant('Other Co');
        $this->authenticateAs($other);
        $this->get($this->url($otherWs, $otherBiz, '/' . $n->uid))->assertNotFound();
        $this->putJson($this->url($otherWs, $otherBiz, '/' . $n->uid), ['name' => 'x'])->assertNotFound();
    }

    public function test_schedule_dedupes_honors_late_unsubscribe_retries_without_duplicates_and_freezes_content(): void
    {
        [$customer, $business, $workspace, $groupId, $gone] = $this->fixture();
        $this->authenticateAs($customer);
        Carbon::setTestNow('2026-12-02 10:00:00');

        $this->post($this->url($workspace, $business), ['name' => 'Issue', 'mode' => 'designed']);
        $n = Newsletter::query()->firstOrFail();
        $content = $this->designed('Original headline');
        $this->putJson($this->url($workspace, $business, '/' . $n->uid), ['subject' => 'Issue', 'content' => $content, 'contact_group_id' => $groupId])->assertOk();

        $review = $this->getJson($this->url($workspace, $business, '/' . $n->uid . '/review'))->assertOk()->json();
        $this->assertSame(3, $review['eligible_recipients']); // ann (deduped), bob, gone
        $this->assertSame('Issue', $review['subject']);
        $this->assertStringContainsString('owner@business.test', $review['sender']);

        $this->postJson($this->url($workspace, $business, '/' . $n->uid . '/send'), ['when' => 'schedule', 'scheduled_local' => '2026-12-03T09:00'])->assertOk()->assertJson(['status' => 'scheduled']);

        // Frozen: the draft can no longer be edited, and a later change to the source cannot alter it.
        $this->putJson($this->url($workspace, $business, '/' . $n->uid), ['subject' => 'Changed'])->assertStatus(409);
        $this->assertSame('Original headline', $n->fresh()->frozen_content['blocks'][0]['props']['text']);

        // Contact unsubscribes before dispatch.
        $token = EmailSuppression::token((int) $business->id, 'gone@example.com');
        $this->post(url('/email/unsubscribe/' . $token))->assertOk()->assertSee('unsubscribed');

        // Not yet due: nothing is sent.
        $this->artisan('newsletters:dispatch-due')->assertExitCode(0);
        $this->assertSame(0, BusinessEmailMessage::query()->count());

        Carbon::setTestNow('2026-12-03 15:00:00'); // 09:00 in the business timezone has passed
        $this->artisan('newsletters:dispatch-due')->assertExitCode(0);

        $sentTo = array_map(fn ($o) => $o->toEmail, $this->fakeGoogle->sent);
        sort($sentTo);
        $this->assertSame(['ann@example.com', 'bob@example.com'], $sentTo);
        $this->assertSame('sent', $n->fresh()->status);
        $this->assertSame(1, NewsletterRecipient::query()->where('status', 'skipped_suppressed')->count());

        // Marketing mail carries a working unsubscribe link and the one-click header URL.
        $first = $this->fakeGoogle->sent[0];
        $this->assertStringContainsString('/email/unsubscribe/', (string) $first->bodyHtml);
        $this->assertStringContainsString('/email/unsubscribe/', (string) $first->listUnsubscribeUrl);

        // Retrying (and re-running dispatch) never produces a second copy.
        $this->post($this->url($workspace, $business, '/' . $n->uid . '/retry'))->assertRedirect();
        $this->artisan('newsletters:dispatch-due')->assertExitCode(0);
        $this->assertCount(2, $this->fakeGoogle->sent);
        $this->assertSame(2, BusinessEmailMessage::query()->where('source', 'newsletter')->count());

        // Duplicating gives an editable draft with its own copy.
        $this->post($this->url($workspace, $business, '/' . $n->uid . '/duplicate'))->assertRedirect();
        $copy = Newsletter::query()->where('duplicated_from_id', $n->id)->firstOrFail();
        $this->assertSame('draft', $copy->status);
        $this->assertNull($copy->frozen_content);

        Carbon::setTestNow();
    }

    public function test_simple_email_sends_through_the_same_path(): void
    {
        [$customer, $business, $workspace, $groupId] = $this->fixture();
        $this->authenticateAs($customer);

        $this->post($this->url($workspace, $business), ['name' => 'Note', 'mode' => 'simple']);
        $n = Newsletter::query()->firstOrFail();
        $this->putJson($this->url($workspace, $business, '/' . $n->uid), [
            'subject' => 'A note', 'content' => ['mode' => 'simple', 'body' => "Hi {{contact.first_name|there}},\n\nSee [our site](https://example.com)."], 'contact_group_id' => $groupId,
        ])->assertOk();
        $this->postJson($this->url($workspace, $business, '/' . $n->uid . '/send'), ['when' => 'now'])->assertOk();

        $ann = collect($this->fakeGoogle->sent)->firstWhere('toEmail', 'ann@example.com');
        $this->assertStringContainsString('Hi Ann,', $ann->bodyText);
        $this->assertStringContainsString('our site (https://example.com)', $ann->bodyText);
        $this->assertStringContainsString('<a href="https://example.com"', $ann->bodyHtml);
    }

    public function test_list_page_and_sidebar_entry(): void
    {
        [$customer, $business, $workspace] = $this->fixture();
        $this->authenticateAs($customer);
        $this->post($this->url($workspace, $business), ['name' => 'Listed']);

        $html = $this->get($this->url($workspace, $business))->assertOk()->getContent();
        $this->assertStringContainsString('Listed', $html);
        $this->assertStringContainsString('/newsletters', $html); // sidebar link present on every business page
    }

    public function test_photo_comes_only_from_the_business_library_and_a_transient_failure_retries_once(): void
    {
        [$customer, $business, $workspace, $groupId] = $this->fixture();
        [, $other] = $this->emailTenant('Other Co');
        $now = now();
        $site = fn ($b) => DB::table('websites')->insertGetId(['uid' => (string) \Illuminate\Support\Str::uuid(), 'public_id' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $b->id, 'name' => 'Site', 'status' => 'draft', 'created_at' => $now, 'updated_at' => $now]);
        $asset = fn ($siteId, $uid) => DB::table('website_assets')->insert(['uid' => $uid, 'website_id' => $siteId, 'disk' => 'public', 'path' => 'img/' . $uid . '.jpg', 'mime_type' => 'image/jpeg', 'size' => 10, 'alt_text' => 'Studio photo', 'created_at' => $now, 'updated_at' => $now]);
        $asset($site($business), 'aaaaaaaa-0000-0000-0000-000000000001');
        $asset($site($other), 'bbbbbbbb-0000-0000-0000-000000000002');

        $this->authenticateAs($customer);
        $this->post($this->url($workspace, $business), ['name' => 'Photo', 'mode' => 'designed']);
        $n = Newsletter::query()->firstOrFail();
        $content = ['mode' => 'designed', 'blocks' => [
            ['type' => 'image', 'props' => ['asset_uid' => 'aaaaaaaa-0000-0000-0000-000000000001']],
            ['type' => 'image', 'props' => ['asset_uid' => 'bbbbbbbb-0000-0000-0000-000000000002']],
            ['type' => 'button', 'props' => ['label' => 'Book', 'url' => 'https://example.com/book']],
        ]];
        $this->putJson($this->url($workspace, $business, '/' . $n->uid), ['subject' => 'Photo', 'content' => $content, 'contact_group_id' => $groupId])->assertOk();

        $saved = $n->fresh()->content['blocks'];
        $this->assertStringContainsString('img/aaaaaaaa-0000-0000-0000-000000000001.jpg', $saved[0]['props']['src']);
        $this->assertSame('Studio photo', $saved[0]['props']['alt']);
        $this->assertSame('', $saved[1]['props']['src'], "Another business's image is refused.");

        // A transient provider failure on the first recipient, then a retry: that address is sent exactly once.
        $this->fakeGoogle->sendScript = [new \App\Exceptions\BusinessEmail\BusinessEmailProviderException(\App\Enums\BusinessEmail\BusinessEmailFailureCategory::TemporaryProviderFailure, '503')];
        $this->postJson($this->url($workspace, $business, '/' . $n->uid . '/send'), ['when' => 'now'])->assertOk();
        $this->assertSame(1, NewsletterRecipient::query()->where('status', 'failed')->count());

        Carbon::setTestNow(now()->addMinutes(10)); // past the retry backoff
        $this->post($this->url($workspace, $business, '/' . $n->uid . '/retry'))->assertRedirect();
        Carbon::setTestNow();

        // The fake records the failed first attempt too (4 provider calls = 1 failure + 3 accepted).
        // The ledger is the truth: exactly one ACCEPTED message per address.
        $accepted = BusinessEmailMessage::query()->where('status', 'accepted')->orderBy('to_email')->pluck('to_email')->all();
        $this->assertSame(['ann@example.com', 'bob@example.com', 'gone@example.com'], $accepted, 'One copy per address, including after the retry.');
        $this->assertSame(4, count($this->fakeGoogle->sent));
        $this->assertSame(3, BusinessEmailMessage::query()->count());
        $this->assertStringContainsString('<img', (string) $this->fakeGoogle->sent[0]->bodyHtml);
        $this->assertSame('sent', $n->fresh()->status);
    }

    public function test_a_test_send_is_refused_when_the_platform_switched_email_off(): void
    {
        [$customer, $business, $workspace, $groupId] = $this->fixture();
        $this->authenticateAs($customer);
        $this->post($this->url($workspace, $business), ['name' => 'Winter', 'mode' => 'designed'])->assertRedirect();
        $n = Newsletter::query()->firstOrFail();
        $this->putJson($this->url($workspace, $business, '/' . $n->uid), ['subject' => 'Hi', 'content' => $this->designed(), 'contact_group_id' => $groupId])->assertOk();
        \App\Library\PlatformOwner\ServiceSwitches::block((int) $business->workspace_id, 'email', null, 1, 'Abuse.');

        $this->postJson($this->url($workspace, $business, '/' . $n->uid . '/test'), ['email' => 'me@example.com'])->assertStatus(422);
        $this->assertCount(0, $this->fakeGoogle->sent);
    }
}
