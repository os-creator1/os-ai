<?php

namespace Tests\Feature\Newsletters;

use App\DTO\BusinessEmail\BusinessEmailOutbound;
use App\Enums\BusinessEmail\BusinessEmailProviderType;
use App\Library\BusinessEmail\BusinessEmailProviderRegistry;
use App\Library\BusinessEmail\GoogleBusinessEmailProvider;
use App\Library\BusinessEmail\MicrosoftBusinessEmailProvider;
use App\Library\Newsletters\EmailContent;
use App\Library\Newsletters\EmailRenderer;
use App\Models\Newsletter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\BusinessEmail\Concerns\CreatesBusinessEmailFixtures;
use Tests\TestCase;

/**
 * What each mailbox type actually puts on the wire for a designed newsletter, using the REAL
 * adapters over faked HTTP, plus what the owner is told before confirming.
 */
class NewsletterTransportPayloadTest extends TestCase
{
    use CreatesBusinessEmailFixtures;
    use RefreshDatabase;

    private const UNSUB = 'https://app.example.test/email/unsubscribe/tok.sig';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'business_email.google.client_id' => 'g', 'business_email.google.client_secret' => 's', 'business_email.google.redirect' => 'https://app.example.test/cb',
            'business_email.microsoft.client_id' => 'm', 'business_email.microsoft.client_secret' => 's', 'business_email.microsoft.redirect' => 'https://app.example.test/cb',
        ]);
    }

    private function outbound(): BusinessEmailOutbound
    {
        [, $business] = $this->emailTenant();
        $content = EmailContent::normalize(['mode' => 'designed', 'blocks' => [
            ['type' => 'heading', 'props' => ['text' => 'Winter news']],
            ['type' => 'columns', 'columns' => [[['type' => 'text', 'props' => ['text' => 'Hello **there**']]], [['type' => 'button', 'props' => ['label' => 'Book now', 'url' => 'https://example.com/book']]]]],
        ]]);
        $r = app(EmailRenderer::class)->render($content, 'Winter', null, new \App\Library\Merge\MergeContext($business, null), self::UNSUB, 'Acme');

        return new BusinessEmailOutbound('owner@business.test', 'Owner', 'pat@example.com', $r['subject'], $r['text'], bodyHtml: $r['html'], replyTo: 'reply@business.test', listUnsubscribeUrl: self::UNSUB);
    }

    public function test_google_sends_multipart_html_and_text_with_reply_to_and_one_click_unsubscribe(): void
    {
        Http::fake(['gmail.googleapis.com/*' => Http::response(['id' => 'gm-1', 'threadId' => 't'])]);
        app(GoogleBusinessEmailProvider::class)->send('tok', $this->outbound());

        Http::assertSent(function (Request $r) {
            $mime = base64_decode(strtr($r['raw'], '-_', '+/'));
            [$headers, $body] = explode("\r\n\r\n", $mime, 2);
            preg_match('/boundary="([^"]+)"/', $headers, $b);
            $parts = array_values(array_filter(array_map('trim', explode('--' . $b[1], $body)), fn ($p) => $p !== '' && $p !== '--'));
            $decode = fn (string $p) => base64_decode(str_replace(["\r", "\n"], '', substr($p, strpos($p, "\r\n\r\n") + 4)));
            $text = $decode($parts[0]);
            $html = $decode($parts[1]);

            return str_contains($headers, 'multipart/alternative')
                && str_contains($headers, 'Reply-To: reply@business.test')
                && str_contains($headers, 'List-Unsubscribe: <' . self::UNSUB . '>')
                && str_contains($headers, 'List-Unsubscribe-Post: List-Unsubscribe=One-Click')
                && str_contains($parts[0], 'text/plain') && str_contains($parts[1], 'text/html')
                && str_contains($text, 'Book now: https://example.com/book') && str_contains($text, 'Unsubscribe: ' . self::UNSUB)
                && str_contains($html, 'nl-col') && str_contains($html, 'href="' . self::UNSUB . '"');
        });
    }

    public function test_microsoft_sends_html_with_reply_to_but_no_text_alternative_or_unsubscribe_header(): void
    {
        Http::fake([
            'graph.microsoft.com/v1.0/me/messages' => Http::response(['id' => 'AAMk=1', 'conversationId' => 'c', 'internetMessageId' => '<a@o.test>'], 201),
            'graph.microsoft.com/v1.0/me/messages/*/send' => Http::response('', 202),
        ]);
        app(MicrosoftBusinessEmailProvider::class)->send('tok', $this->outbound());

        Http::assertSent(function (Request $r) {
            if ($r->url() !== 'https://graph.microsoft.com/v1.0/me/messages') {
                return false;
            }
            $d = $r->data();

            return $d['body']['contentType'] === 'HTML'
                && str_contains($d['body']['content'], 'href="' . self::UNSUB . '"')
                && $d['replyTo'][0]['emailAddress']['address'] === 'reply@business.test'
                && ! isset($d['internetMessageHeaders']);
        });
    }

    public function test_other_email_is_text_only_and_the_owner_is_warned_before_confirming(): void
    {
        $this->assertFalse(app(BusinessEmailProviderRegistry::class)->for(BusinessEmailProviderType::Imap)->capabilities()->htmlSend);

        [$customer, $business, $workspace] = $this->emailTenant();
        $this->activeAccount($business, BusinessEmailProviderType::Imap, 'me@other.test');
        $this->bindFakeEmailProviders();
        $this->authenticateAs($customer);
        $this->contactWithEmails($business, ['pat@example.com']);
        $groupId = (int) DB::table('contact_groups')->where('business_id', $business->id)->value('id');

        $designed = Newsletter::query()->create(['business_id' => $business->id, 'name' => 'D', 'subject' => 'S', 'mode' => 'designed', 'contact_group_id' => $groupId, 'content' => ['mode' => 'designed', 'blocks' => [['type' => 'heading', 'props' => ['text' => 'Hi']]]]]);
        $simple = Newsletter::query()->create(['business_id' => $business->id, 'name' => 'S', 'subject' => 'S', 'mode' => 'simple', 'contact_group_id' => $groupId, 'content' => ['mode' => 'simple', 'body' => 'Hi']]);
        $url = fn ($n) => url('/workspaces/' . $workspace->uid . '/businesses/' . $business->uid . '/newsletters/' . $n->uid . '/review');

        $warn = $this->getJson($url($designed))->assertOk()->json();
        $this->assertFalse($warn['sender_html']);
        $this->assertStringContainsString('plain text only', implode(' ', $warn['warnings']));
        $this->assertSame([], $this->getJson($url($simple))->json('warnings'), 'A simple email loses nothing on a text-only mailbox.');
    }

    public function test_live_preview_and_autosave_traffic_cannot_throttle_test_send(): void
    {
        [$customer, $business, $workspace] = $this->emailTenant();
        $this->activeAccount($business);
        $this->bindFakeEmailProviders();
        $this->authenticateAs($customer);
        $base = url('/workspaces/' . $workspace->uid . '/businesses/' . $business->uid . '/newsletters');
        $n = Newsletter::query()->create(['business_id' => $business->id, 'name' => 'T', 'subject' => 'S', 'mode' => 'simple', 'content' => ['mode' => 'simple', 'body' => 'Hi']]);

        for ($i = 0; $i < 25; $i++) {
            $this->postJson($base . '/render', ['content' => ['mode' => 'simple', 'body' => 'x' . $i], 'subject' => 's'])->assertOk();
            $this->putJson($base . '/' . $n->uid, ['subject' => 'S' . $i])->assertOk();
        }

        $this->postJson($base . '/' . $n->uid . '/test', ['email' => 'me@example.com'])->assertOk()->assertJson(['status' => 'accepted']);
    }
}
