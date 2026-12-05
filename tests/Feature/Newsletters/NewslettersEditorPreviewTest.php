<?php

namespace Tests\Feature\Newsletters;

use App\Library\Newsletters\EmailContent;
use App\Library\Newsletters\EmailRenderer;
use App\Models\Newsletter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\BusinessEmail\Concerns\CreatesBusinessEmailFixtures;
use Tests\TestCase;

/** The redesigned editor's two preview behaviours: the selected-block marker and the first-name chip's token. */
class NewslettersEditorPreviewTest extends TestCase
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

    /** @return array{0: \App\Models\Customer, 1: \App\Models\Business, 2: \App\Models\Workspace, 3: int} */
    private function fixture(): array
    {
        [$customer, $business, $workspace] = $this->emailTenant();
        $this->activeAccount($business);
        $this->contactWithEmails($business, ['ann@example.com'], null, 'Ann');
        $this->contactWithEmails($business, ['nobody@example.com']); // no first name
        $groupId = (int) DB::table('contact_groups')->where('business_id', $business->id)->value('id');

        return [$customer, $business, $workspace, $groupId];
    }

    private function designed(): array
    {
        return ['mode' => 'designed', 'theme' => [], 'blocks' => [
            ['id' => 'h1', 'type' => 'heading', 'props' => ['text' => 'Winter news', 'level' => '1']],
            ['id' => 'c1', 'type' => 'columns', 'props' => [], 'columns' => [
                [['id' => 't1', 'type' => 'text', 'props' => ['text' => 'Hello']]],
                [],
            ]],
            ['id' => 'b1', 'type' => 'button', 'props' => ['label' => 'Book now', 'url' => 'https://example.com/book']],
        ]];
    }

    public function test_block_markers_exist_only_in_a_preview_that_asks_for_them(): void
    {
        [$customer, $business, $workspace] = $this->fixture();
        $this->authenticateAs($customer);
        $content = $this->designed();

        $marked = $this->postJson($this->url($workspace, $business, '/render'), ['content' => $content, 'subject' => 'S', 'mark_blocks' => true])->assertOk()->json('html');
        foreach (['h1', 'c1', 't1', 'b1'] as $id) {
            $this->assertStringContainsString('data-nl-block="' . $id . '"', $marked, "block $id is marked in the preview");
        }

        // Asking nothing (the Automations editor, a plain preview) or false never adds a marker.
        $this->assertStringNotContainsString('data-nl-', $this->postJson($this->url($workspace, $business, '/render'), ['content' => $content, 'subject' => 'S'])->assertOk()->json('html'));
        $this->assertStringNotContainsString('data-nl-', $this->postJson($this->url($workspace, $business, '/render'), ['content' => $content, 'subject' => 'S', 'mark_blocks' => false])->assertOk()->json('html'));

        // The renderer does not keep the flag between calls.
        $renderer = app(EmailRenderer::class);
        $normalized = EmailContent::normalize($content);
        $this->assertStringContainsString('data-nl-block', $renderer->render($normalized, 'S', null, null, null, 'Acme', true)['html']);
        $this->assertStringNotContainsString('data-nl-', $renderer->render($normalized, 'S', null, null, null, 'Acme')['html']);
    }

    public function test_markers_never_reach_saved_content_or_outgoing_email(): void
    {
        [$customer, $business, $workspace, $groupId] = $this->fixture();
        $this->authenticateAs($customer);

        $this->post($this->url($workspace, $business), ['name' => 'Issue', 'mode' => 'designed']);
        $n = Newsletter::query()->firstOrFail();
        $base = $this->url($workspace, $business, '/' . $n->uid);

        // The editor previews with markers, then saves the content it holds (which has none).
        $this->postJson($this->url($workspace, $business, '/render'), ['content' => $this->designed(), 'mark_blocks' => true])->assertOk();
        $this->putJson($base, ['subject' => 'Issue', 'content' => $this->designed(), 'contact_group_id' => $groupId])->assertOk();

        $stored = json_encode($n->fresh()->content);
        $this->assertStringNotContainsString('data-nl', $stored);
        $this->assertStringNotContainsString('outline', $stored);

        $this->postJson($base . '/send', ['when' => 'now'])->assertOk();
        $this->assertNotEmpty($this->fakeGoogle->sent);

        foreach ($this->fakeGoogle->sent as $message) {
            $this->assertStringNotContainsString('data-nl-', (string) $message->bodyHtml);
            $this->assertStringNotContainsString('nl-sel', (string) $message->bodyHtml);
            $this->assertStringNotContainsString('outline', (string) $message->bodyHtml);
        }
        $this->assertStringNotContainsString('data-nl-', json_encode($n->fresh()->frozen_content));
    }

    public function test_the_chip_token_resolves_in_the_preview_exactly_as_it_does_when_sending(): void
    {
        [$customer, $business, $workspace, $groupId] = $this->fixture();
        $this->authenticateAs($customer);

        // Older drafts may carry spacing variants of the token; the chip writes it back unchanged.
        $body = "Hi {{contact.first_name|there}},\n\nAnd {{ contact.first_name | pal }}.";

        $preview = $this->postJson($this->url($workspace, $business, '/render'), ['content' => ['mode' => 'simple', 'body' => $body], 'subject' => 'S', 'contact_group_id' => $groupId])->assertOk();
        $noList = $this->postJson($this->url($workspace, $business, '/render'), ['content' => ['mode' => 'simple', 'body' => $body], 'subject' => 'S'])->assertOk();

        $this->post($this->url($workspace, $business), ['name' => 'Note', 'mode' => 'simple']);
        $n = Newsletter::query()->firstOrFail();
        $this->putJson($this->url($workspace, $business, '/' . $n->uid), ['subject' => 'S', 'content' => ['mode' => 'simple', 'body' => $body], 'contact_group_id' => $groupId])->assertOk();
        $this->postJson($this->url($workspace, $business, '/' . $n->uid . '/send'), ['when' => 'now'])->assertOk();

        $ann = collect($this->fakeGoogle->sent)->firstWhere('toEmail', 'ann@example.com');
        $other = collect($this->fakeGoogle->sent)->firstWhere('toEmail', 'nobody@example.com');

        // A contact with a first name gets it; one without gets the fallback, in the preview and in the real send.
        $this->assertStringContainsString('Hi Ann,', $ann->bodyText);
        $this->assertStringContainsString('Hi there,', $other->bodyText);
        $this->assertStringContainsString('Hi Ann,', $preview->json('text'));
        $this->assertStringContainsString('Hi there,', $noList->json('text'));

        // Same rule for the spaced variant, in both paths.
        $this->assertStringContainsString('And Ann.', $ann->bodyText);
        $this->assertStringContainsString('And Ann.', $preview->json('text'));
        $this->assertStringContainsString('And pal.', $other->bodyText);
        $this->assertStringContainsString('And pal.', $noList->json('text'));
    }

    public function test_an_edited_link_keeps_its_label_and_destination_in_the_preview_and_the_sent_email(): void
    {
        [$customer, $business, $workspace, $groupId] = $this->fixture();
        $this->authenticateAs($customer);

        // Storage is unchanged plain text: the chip token and a [label](url) link side by side.
        $body = "Hi {{contact.first_name|there}},\n\n[See our 2027 prints](https://example.com/prints-2027)\n\nThanks";

        $preview = $this->postJson($this->url($workspace, $business, '/render'), ['content' => ['mode' => 'simple', 'body' => $body], 'subject' => 'S', 'contact_group_id' => $groupId])->assertOk();

        $this->post($this->url($workspace, $business), ['name' => 'Note', 'mode' => 'simple']);
        $n = Newsletter::query()->firstOrFail();
        $this->putJson($this->url($workspace, $business, '/' . $n->uid), ['subject' => 'S', 'content' => ['mode' => 'simple', 'body' => $body], 'contact_group_id' => $groupId])->assertOk();
        $this->assertSame($body, $n->fresh()->content['body'], 'the body is stored byte for byte');
        $this->postJson($this->url($workspace, $business, '/' . $n->uid . '/send'), ['when' => 'now'])->assertOk();

        $ann = collect($this->fakeGoogle->sent)->firstWhere('toEmail', 'ann@example.com');
        $this->assertNotNull($ann);

        foreach ([$preview->json('html'), $ann->bodyHtml] as $html) {
            $this->assertMatchesRegularExpression('#<a [^>]*href="https://example\.com/prints-2027"[^>]*>See our 2027 prints</a>#', $html);
            $this->assertStringContainsString('Hi Ann,', $html);
            $this->assertStringNotContainsString('](', $html);
        }
        $this->assertStringContainsString('https://example.com/prints-2027', $ann->bodyText);
    }
}
