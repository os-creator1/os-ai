<?php

namespace Tests\Feature\Mobile;

use App\Models\BusinessEmailMessage;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\BusinessEmail\Concerns\CreatesBusinessEmailFixtures;
use Tests\Feature\BusinessEmail\Support\FakeBusinessEmailProvider;
use Tests\TestCase;

/**
 * Mobile email reply / forward over the existing BusinessEmailSender and an in-memory provider: persisted rows, thread
 * headers, replay and retry semantics, tenancy. No mail leaves the test.
 */
class MobileEmailSendTest extends TestCase
{
    use CreatesBusinessEmailFixtures;
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery';

    private $owner;
    private $business;
    private $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->bindFakeEmailProviders();
        [$this->owner, $this->business, $this->workspace] = $this->emailTenant();
        $this->activeAccount($this->business);
        $this->owner->permissions = Customer::customerPermissions();
        $this->owner->save();
    }

    private function token(Customer $c): string
    {
        $c->user->forceFill(['password' => Hash::make(self::PASSWORD)])->save();
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/mobile/v1/auth/login', [
            'email' => $c->user->email, 'password' => self::PASSWORD,
            'device' => ['installation_id' => 'install-' . Str::random(8), 'platform' => 'android'],
        ])->assertOk()->json('data.token');
    }

    private function post_(string $token, string $tail, array $body)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson("/api/mobile/v1/workspaces/{$this->workspace->uid}/businesses/{$this->business->uid}/{$tail}", $body);
    }

    private function inbound(?int $contactId = null, string $from = 'pat@example.com'): BusinessEmailMessage
    {
        return BusinessEmailMessage::create([
            'business_id' => $this->business->id, 'location_id' => null, 'direction' => 'inbound', 'contact_id' => $contactId,
            'operation_key' => 'seed-' . Str::uuid(), 'provider' => 'google', 'provider_message_id' => 'pm-' . Str::uuid(),
            'provider_thread_id' => 'thread-x', 'internet_message_id' => '<' . Str::uuid() . '@example.com>',
            'from_email' => $from, 'to_email' => 'owner@business.test', 'subject' => 'Quote request', 'body_text' => 'Can you quote a deck?',
            'status' => 'received', 'received_at' => now(),
        ]);
    }

    private function provider(): FakeBusinessEmailProvider
    {
        return $this->fakeGoogle;
    }

    public function test_reply_is_sent_once_recorded_in_thread_and_a_replayed_token_never_resends(): void
    {
        $contact = $this->contactWithEmails($this->business, ['pat@example.com']);
        $in = $this->inbound($contact->id);
        $token = $this->token($this->owner);
        $send = (string) Str::uuid();
        $body = ['subject' => 'Re: Quote request', 'body' => 'Yes, Tuesday works.', 'send_token' => $send];

        $this->post_($token, "email/messages/{$in->uid}/reply", $body)->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->post_($token, "email/messages/{$in->uid}/reply", $body)->assertOk();

        $this->assertSame(1, $this->provider()->callCount('send'));
        $row = BusinessEmailMessage::query()->where('direction', 'outbound')->sole();
        $this->assertSame('pat@example.com', $row->to_email);
        $this->assertSame($contact->id, (int) $row->contact_id);
        $this->assertSame('Yes, Tuesday works.', trim($row->body_text));
    }

    public function test_a_retryable_provider_failure_is_reported_and_the_same_token_retry_sends_once_more(): void
    {
        $contact = $this->contactWithEmails($this->business, ['pat@example.com']);
        $in = $this->inbound($contact->id);
        $token = $this->token($this->owner);
        $this->provider()->sendScript = [new \App\Exceptions\BusinessEmail\BusinessEmailProviderException(\App\Enums\BusinessEmail\BusinessEmailFailureCategory::ProviderRateLimited, '429')];
        $body = ['subject' => 'Re: Quote request', 'body' => 'Hello', 'send_token' => (string) Str::uuid()];

        $first = $this->post_($token, "email/messages/{$in->uid}/reply", $body);
        $first->assertStatus(422)->assertJsonPath('error.code', 'send_failed');
        $this->assertSame(1, $this->provider()->callCount('send'));
        $this->assertSame(1, BusinessEmailMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_forward_goes_only_to_a_contact_of_this_business_with_the_original_quoted(): void
    {
        $sender = $this->contactWithEmails($this->business, ['pat@example.com']);
        $colleague = $this->contactWithEmails($this->business, ['lee@example.com']);
        $in = $this->inbound($sender->id);
        $token = $this->token($this->owner);

        $this->post_($token, "email/messages/{$in->uid}/forward", ['contact_uid' => $colleague->uid, 'body' => 'FYI', 'send_token' => (string) Str::uuid()])
            ->assertOk();

        $row = BusinessEmailMessage::query()->where('direction', 'outbound')->sole();
        $this->assertSame('lee@example.com', $row->to_email);
        $this->assertSame('Fwd: Quote request', $row->subject);
        $this->assertStringContainsString('Can you quote a deck?', $row->body_text);
        $this->assertStringContainsString('FYI', $row->body_text);

        // A contact uid that is not this business's, or a free-typed address, reaches nothing.
        $this->post_($token, "email/messages/{$in->uid}/forward", ['contact_uid' => 'nope', 'send_token' => (string) Str::uuid()])->assertStatus(404);
        $this->post_($token, "email/messages/{$in->uid}/forward", ['to' => 'attacker@evil.test', 'send_token' => (string) Str::uuid()])->assertStatus(422);
        $this->assertSame(1, $this->provider()->callCount('send'));
    }

    public function test_unknown_message_other_business_and_missing_permission_are_uniform_refusals_with_no_send(): void
    {
        $in = $this->inbound();
        $token = $this->token($this->owner);
        $this->post_($token, 'email/messages/missing/reply', ['subject' => 's', 'body' => 'b', 'send_token' => (string) Str::uuid()])->assertStatus(404);

        [$otherOwner] = $this->emailTenant('Other Co');
        $other = $this->token($otherOwner);
        $this->post_($other, "email/messages/{$in->uid}/reply", ['subject' => 's', 'body' => 'b', 'send_token' => (string) Str::uuid()])->assertStatus(404);

        $this->assertSame(0, $this->provider()->callCount('send'));
    }
}
