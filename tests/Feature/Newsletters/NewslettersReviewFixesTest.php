<?php

namespace Tests\Feature\Newsletters;

use App\DTO\BusinessEmail\BusinessEmailSendRequest;
use App\Enums\BusinessEmail\BusinessEmailSource;
use App\Enums\Automation\Workflow\EnrollmentStatus;
use App\Enums\Automation\Workflow\WorkflowTriggerType;
use App\Library\Automation\Workflow\Contracts\EnrollmentService;
use App\Library\Automation\Workflow\Runtime\WorkflowAdvancer;
use App\Library\BusinessEmail\BusinessEmailSender;
use App\Library\Newsletters\EmailContent;
use App\Library\Newsletters\ModeConverter;
use App\Library\Newsletters\NewsletterService;
use App\Models\BusinessEmailMessage;
use App\Models\Newsletter;
use App\Models\NewsletterRecipient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Automations\Workflow\Foundations\Support\BuildsFoundationWorkflows;
use Tests\Feature\BusinessEmail\Concerns\CreatesBusinessEmailFixtures;
use Tests\TestCase;

/** Regression tests for the independent review of PR #744 (each finding reproduced first). */
class NewslettersReviewFixesTest extends TestCase
{
    use BuildsFoundationWorkflows;
    use CreatesBusinessEmailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->bindFakeEmailProviders();
    }

    /** @return array{0: object, 1: object, 2: object, 3: int} owner, business, workspace, list id (4 contacts) */
    private function fixture(int $contacts = 4): array
    {
        [$customer, $business, $workspace] = $this->emailTenant();
        $this->activeAccount($business);
        for ($i = 1; $i <= $contacts; $i++) {
            $this->contactWithEmails($business, ["c{$i}@example.com"], null, "C{$i}");
        }

        return [$customer, $business, $workspace, (int) DB::table('contact_groups')->where('business_id', $business->id)->value('id')];
    }

    private function scheduled(object $business, int $groupId, string $body = 'Hello'): Newsletter
    {
        $content = ['mode' => 'simple', 'body' => $body];

        return Newsletter::query()->create([
            'business_id' => $business->id, 'name' => 'N', 'subject' => 'S', 'mode' => 'simple', 'content' => $content, 'contact_group_id' => $groupId,
            'status' => Newsletter::STATUS_SCHEDULED, 'scheduled_at' => now()->subMinute(), 'confirmed_at' => now(), 'frozen_content' => $content,
            'frozen_subject' => 'S', 'frozen_account_id' => ($account = \App\Models\BusinessEmailAccount::query()->where('business_id', $business->id)->firstOrFail())->id,
            'frozen_sender_email' => strtolower((string) $account->mailbox_email), 'frozen_sender_provider' => 'google',
        ]);
    }

    public function test_newsletters_do_not_consume_the_per_contact_one_to_one_allowance(): void
    {
        [, $business] = $this->fixture(1);
        $contact = \App\Models\Contacts::query()->where('business_id', $business->id)->firstOrFail();
        $send = fn (string $key, BusinessEmailSource $source) => app(BusinessEmailSender::class)->send(new BusinessEmailSendRequest($business, $contact, 'Hi', 'Body ' . $key, $key, source: $source));

        for ($i = 1; $i <= 6; $i++) {
            $this->assertSame('accepted', $send("nl-{$i}", BusinessEmailSource::Newsletter)->status->value);
        }

        // Six newsletter issues in the hour must not block the first ordinary email to that contact.
        $this->assertSame('accepted', $send('one-to-one', BusinessEmailSource::Manual)->status->value);
    }

    public function test_converting_overflowing_designed_text_is_reported_as_lossy(): void
    {
        $big = str_repeat('a', 15000);
        $designed = ['mode' => 'designed', 'blocks' => [
            ['type' => 'text', 'props' => ['text' => $big]], ['type' => 'text', 'props' => ['text' => $big]],
        ]];

        $result = ModeConverter::toSimple($designed);

        $this->assertTrue($result['lossy']);
        $this->assertStringContainsString('character limit', implode(' ', $result['losses']));
    }

    public function test_a_converted_step_keeps_legacy_merge_tokens_working(): void
    {
        [, $business] = $this->fixture(0);
        $business = $this->activate($business);
        $contact = $this->contactWithEmails($business, ['pat@example.com'], null, 'Pat');
        $workflow = $this->triggerWorkflow($business, WorkflowTriggerType::ManualEnrollment, [], [[
            'key' => (string) Str::uuid(), 'type' => 'send_email',
            'config' => ['subject' => 'Hi {first_name}', 'email_json' => json_encode(['mode' => 'simple', 'body' => 'Dear {FIRST_NAME}, welcome.', 'unsubscribe' => false])],
        ], $this->endStep()]);
        $enrollment = app(EnrollmentService::class)->enroll($workflow, $contact, 'm-1');
        app(WorkflowAdvancer::class)->advance($enrollment);

        $this->assertSame(EnrollmentStatus::Completed, $enrollment->fresh()->status);
        $this->assertSame('Hi Pat', $this->fakeGoogle->sent[0]->subject);
        $this->assertStringContainsString('Dear Pat, welcome.', $this->fakeGoogle->sent[0]->bodyText);
        $this->assertStringNotContainsString('{FIRST_NAME}', $this->fakeGoogle->sent[0]->bodyText);
    }

    public function test_a_message_the_transport_would_refuse_is_stopped_before_confirm_and_before_a_test(): void
    {
        [$customer, $business, $workspace, $groupId] = $this->fixture(1);
        $this->authenticateAs($customer);
        $base = url('/workspaces/' . $workspace->uid . '/businesses/' . $business->uid . '/newsletters');
        $n = Newsletter::query()->create(['business_id' => $business->id, 'name' => 'Long', 'subject' => 'S', 'mode' => 'simple', 'contact_group_id' => $groupId, 'content' => ['mode' => 'simple', 'body' => str_repeat('x', 20000)]]);

        $review = $this->getJson($base . '/' . $n->uid . '/review')->assertOk()->json();
        $this->assertStringContainsString('too long', implode(' ', $review['issues']));
        $this->postJson($base . '/' . $n->uid . '/send', ['when' => 'now'])->assertStatus(422);
        $this->postJson($base . '/' . $n->uid . '/test', ['email' => 'me@example.com'])->assertStatus(422);
        $this->assertSame('draft', $n->fresh()->status, 'Nothing was frozen.');
        $this->assertCount(0, $this->fakeGoogle->sent);
    }

    public function test_batches_continue_the_job_and_the_audience_is_materialized_exactly_once(): void
    {
        [, $business, , $groupId] = $this->fixture(5);
        config(['business_email.send.newsletter_batch_seconds' => 0]); // every batch hands over after ONE recipient
        $n = $this->scheduled($business, $groupId);

        $inserts = 0;
        DB::listen(function ($q) use (&$inserts) {
            if (str_contains(strtolower($q->sql), 'newsletter_recipients') && str_starts_with(strtolower($q->sql), 'insert')) {
                $inserts++;
            }
        });

        \App\Jobs\Newsletters\ProcessNewsletter::dispatch($n->id); // sync queue: each batch queues the next

        $this->assertSame(5, NewsletterRecipient::query()->where('newsletter_id', $n->id)->where('status', 'accepted')->count());
        $this->assertSame('sent', $n->fresh()->status);
        $this->assertNotNull($n->fresh()->audience_materialized_at);
        $this->assertSame(5, $inserts, 'One insert per address in total, not per batch.');
        $this->assertSame(5, BusinessEmailMessage::query()->where('source', 'newsletter')->count());
    }

    public function test_an_interrupted_job_is_recovered_without_duplicates(): void
    {
        [, $business, , $groupId] = $this->fixture(4);
        $n = $this->scheduled($business, $groupId);

        // First worker sends part of the issue, then dies (timeout): status stays `sending`, rest pending.
        config(['business_email.send.newsletter_batch_seconds' => 0]);
        app(NewsletterService::class)->dispatch($n->id);
        $this->assertSame('sending', $n->fresh()->status);
        $done = NewsletterRecipient::query()->where('status', 'accepted')->count();
        $this->assertGreaterThan(0, $done);
        $this->assertLessThan(4, $done);

        // Fresh heartbeat: not stalled yet. Stale heartbeat: picked up again.
        $this->assertNotContains($n->id, app(NewsletterService::class)->dueIds());
        Carbon::setTestNow(now()->addMinutes(10));
        $this->assertContains($n->id, app(NewsletterService::class)->dueIds());

        config(['business_email.send.newsletter_batch_seconds' => 60]);
        $this->artisan('newsletters:dispatch-due')->assertExitCode(0);
        Carbon::setTestNow();

        $this->assertSame('sent', $n->fresh()->status);
        $this->assertSame(4, BusinessEmailMessage::query()->where('status', 'accepted')->distinct()->count('to_email'));
        $this->assertSame(4, BusinessEmailMessage::query()->count(), 'Recovery sent nobody twice.');
    }

    public function test_foreign_images_cannot_enter_through_convert_or_slip_into_the_frozen_copy(): void
    {
        [$customer, $business, $workspace, $groupId] = $this->fixture(1);
        $this->authenticateAs($customer);
        $base = url('/workspaces/' . $workspace->uid . '/businesses/' . $business->uid . '/newsletters');
        $evil = ['mode' => 'designed', 'blocks' => [['type' => 'image', 'props' => ['src' => 'https://evil.example/x.png', 'asset_uid' => 'not-mine']]]];
        $n = Newsletter::query()->create(['business_id' => $business->id, 'name' => 'C', 'subject' => 'S', 'mode' => 'designed', 'contact_group_id' => $groupId, 'content' => ['mode' => 'simple', 'body' => 'x']]);

        // /convert with already-designed content: previously returned and SAVED it unchecked.
        $this->postJson($base . '/' . $n->uid . '/convert', ['mode' => 'designed', 'content' => $evil])->assertOk();
        $this->assertSame('', $n->fresh()->content['blocks'][0]['props']['src']);
        $this->postJson($base . '/convert', ['mode' => 'designed', 'content' => $evil])->assertOk()->assertJsonPath('content.blocks.0.props.src', '');

        // Even content that reached the row by another route is cleaned when it is frozen.
        $n->forceFill(['content' => $evil])->save();
        $this->postJson($base . '/' . $n->uid . '/send', ['when' => 'now'])->assertOk();
        $this->assertSame('', $n->fresh()->frozen_content['blocks'][0]['props']['src']);
        foreach ($this->fakeGoogle->sent as $sent) {
            $this->assertStringNotContainsString('evil.example', (string) $sent->bodyHtml);
        }
    }

    public function test_an_automation_email_that_the_transport_would_refuse_cannot_be_published(): void
    {
        $registry = app(\App\Library\Automation\Workflow\NodeTypeRegistry::class);
        $type = \App\Enums\Automation\Workflow\WorkflowNodeType::SendEmail;
        $body = str_repeat('x', 20000);

        $this->assertNotSame([], $registry->validateConfig($type, ['subject' => 'S', 'email_json' => json_encode(['mode' => 'simple', 'body' => $body, 'unsubscribe' => true])]));
        $this->assertNotSame([], $registry->validateConfig($type, ['subject' => 'S', 'email_json' => json_encode(['mode' => 'designed', 'blocks' => [['type' => 'text', 'props' => ['text' => str_repeat('y', 12000)]], ['type' => 'text', 'props' => ['text' => str_repeat('z', 12000)]]]])]));
        $this->assertSame([], $registry->validateConfig($type, ['subject' => 'S', 'email_json' => json_encode(['mode' => 'simple', 'body' => str_repeat('x', 19000), 'unsubscribe' => true])]));
    }

    private function grantLocations(object $workspace, object $business, \App\Models\Customer $customer, array $locations): void
    {
        $membership = $this->member($workspace, $customer->user, \App\Enums\Workspace\WorkspaceMembershipRole::Staff, \App\Enums\Workspace\WorkspaceBusinessAccessScope::Selected);
        $this->assign($membership, $business);
        $membership->forceFill(['location_access_scope' => \App\Enums\Workspace\LocationAccessScope::Selected])->save();

        foreach ($locations as $location) {
            app(\App\Repositories\Contracts\WorkspaceMembershipLocationRepository::class)->assign($membership, $location);
        }
    }

    public function test_a_location_restricted_member_cannot_send_business_wide_but_full_reach_can(): void
    {
        [$owner, $business, $workspace, $groupId] = $this->fixture(2);
        $locA = \App\Models\BusinessLocation::query()->where('business_id', $business->id)->firstOrFail();
        $locB = $this->makeLocation($business, 'Location B');
        $base = url('/workspaces/' . $workspace->uid . '/businesses/' . $business->uid . '/newsletters');
        $perms = array_values(array_unique(array_merge(['access_backend'], $this->allCustomerPermissions())));

        $narrow = $this->createCustomer();
        $this->grantLocations($workspace, $business, $narrow, [$locA]);
        $wide = $this->createCustomer();
        $this->grantLocations($workspace, $business, $wide, [$locA, $locB]);

        // Refused: browsers get the app's usual not-found page, JSON callers the real 403.
        $this->authenticateAs($narrow, $perms);
        $this->get($base)->assertNotFound();
        $this->postJson($base, ['name' => 'Sneaky', 'mode' => 'simple'])->assertForbidden();
        $this->assertSame(0, Newsletter::query()->count(), 'A location-restricted member creates nothing.');

        $n = Newsletter::query()->create(['business_id' => $business->id, 'name' => 'Owned', 'subject' => 'S', 'mode' => 'simple', 'contact_group_id' => $groupId, 'content' => ['mode' => 'simple', 'body' => 'Hi']]);
        $this->postJson($base . '/' . $n->uid . '/send', ['when' => 'now'])->assertForbidden();
        $this->assertSame('draft', $n->fresh()->status);
        $this->assertCount(0, $this->fakeGoogle->sent);

        // Reaching every Location is "the whole business": allowed, like the owner.
        $this->authenticateAs($wide, $perms);
        $this->get($base)->assertOk();
        $this->authenticateAs($owner);
        $this->get($base)->assertOk();
    }

    public function test_oversized_content_is_refused_not_silently_shortened(): void
    {
        [$customer, $business, $workspace] = $this->fixture(1);
        $this->authenticateAs($customer);
        $base = url('/workspaces/' . $workspace->uid . '/businesses/' . $business->uid . '/newsletters');
        $n = Newsletter::query()->create(['business_id' => $business->id, 'name' => 'Big', 'subject' => 'S', 'mode' => 'simple', 'content' => ['mode' => 'simple', 'body' => 'original']]);

        $this->putJson($base . '/' . $n->uid, ['content' => ['mode' => 'simple', 'body' => str_repeat('a', 20013)]])->assertStatus(422)->assertJsonPath('errors.content.0', fn ($m) => str_contains($m, 'too long'));
        $this->assertSame('original', $n->fresh()->content['body'], 'Nothing was stored.');

        $this->putJson($base . '/' . $n->uid, ['content' => ['mode' => 'designed', 'blocks' => [['type' => 'text', 'props' => ['text' => str_repeat('b', 20001)]]]]])->assertStatus(422);
        $many = array_fill(0, EmailContent::MAX_BLOCKS + 1, ['type' => 'spacer', 'props' => []]);
        $this->putJson($base . '/' . $n->uid, ['content' => ['mode' => 'designed', 'blocks' => $many]])->assertStatus(422);
        $this->postJson($base . '/designs', ['name' => 'D', 'content' => ['mode' => 'simple', 'body' => str_repeat('a', 20013)]])->assertStatus(422);

        // Content exactly at the limit is accepted unchanged.
        $this->putJson($base . '/' . $n->uid, ['content' => ['mode' => 'simple', 'body' => str_repeat('a', 20000)]])->assertOk();
        $this->assertSame(20000, mb_strlen($n->fresh()->content['body']));

        $registry = app(\App\Library\Automation\Workflow\NodeTypeRegistry::class);
        $errors = $registry->validateConfig(\App\Enums\Automation\Workflow\WorkflowNodeType::SendEmail, ['subject' => 'S', 'email_json' => json_encode(['mode' => 'simple', 'body' => str_repeat('a', 20013), 'unsubscribe' => false])]);
        $this->assertStringContainsString('too long', implode(' ', $errors));
    }

    public function test_location_restricted_members_keep_the_shared_editor_helpers_used_by_automations(): void
    {
        [, $business, $workspace] = $this->fixture(1);
        $locA = \App\Models\BusinessLocation::query()->where('business_id', $business->id)->firstOrFail();
        $this->makeLocation($business, 'Location B');
        $base = url('/workspaces/' . $workspace->uid . '/businesses/' . $business->uid . '/newsletters');
        $narrow = $this->createCustomer();
        $this->grantLocations($workspace, $business, $narrow, [$locA]);
        $this->authenticateAs($narrow, array_values(array_unique(array_merge(['access_backend'], $this->allCustomerPermissions()))));

        // Automations' rich Send email step: preview, mode switch, image and design pickers all keep working...
        $this->postJson($base . '/render', ['content' => ['mode' => 'simple', 'body' => 'x']])->assertOk();
        $this->postJson($base . '/convert', ['mode' => 'designed', 'content' => ['mode' => 'simple', 'body' => 'x']])->assertOk();
        $this->getJson($base . '/assets')->assertOk();
        $this->getJson($base . '/designs')->assertOk();

        // ...while anything that speaks for the whole Business stays closed.
        $this->postJson($base, ['name' => 'x'])->assertForbidden();
        $this->postJson($base . '/designs', ['name' => 'd', 'content' => ['mode' => 'simple', 'body' => 'x']])->assertForbidden();
    }

    public function test_a_mailbox_reconnected_after_confirm_never_sends_as_the_unreviewed_address(): void
    {
        [, $business, , $groupId] = $this->fixture(2);
        $n = $this->scheduled($business, $groupId);
        $account = \App\Models\BusinessEmailAccount::query()->where('business_id', $business->id)->firstOrFail();
        $n->forceFill(['frozen_sender_email' => strtolower((string) $account->mailbox_email), 'frozen_sender_provider' => 'google'])->save();

        // Same account ROW, different mailbox (what disconnect + connect does).
        DB::table('business_email_accounts')->where('id', $account->id)->update(['mailbox_email' => 'someone-else@elsewhere.test']);
        app(NewsletterService::class)->dispatch($n->id);

        $this->assertCount(0, $this->fakeGoogle->sent, 'Nothing is sent from an address the owner did not review.');
        $this->assertSame(2, NewsletterRecipient::query()->where('newsletter_id', $n->id)->where('outcome_detail', 'sender_changed')->count());

        // Restoring the reviewed mailbox lets the owner retry normally.
        DB::table('business_email_accounts')->where('id', $account->id)->update(['mailbox_email' => $n->frozen_sender_email]);
        app(NewsletterService::class)->retry($n->fresh(), $business);
        \App\Jobs\Newsletters\ProcessNewsletter::dispatch($n->id);
        $this->assertCount(2, $this->fakeGoogle->sent);
        $this->assertSame('sent', $n->fresh()->status);
    }

    public function test_preview_only_uses_contacts_the_member_may_access_else_neutral_sample_data(): void
    {
        [$owner, $business, $workspace] = $this->emailTenant();
        $this->activeAccount($business);
        $locA = \App\Models\BusinessLocation::query()->where('business_id', $business->id)->firstOrFail();
        $locB = $this->makeLocation($business, 'Location B');
        // The list's FIRST contact lives in Location B, the second in Location A.
        $bob = $this->contactWithEmails($business, ['bob@example.com'], $locB->id, 'Bob');
        $this->contactWithEmails($business, ['alice@example.com'], $locA->id, 'Alice');
        $groupId = (int) DB::table('contact_groups')->where('business_id', $business->id)->value('id');
        $base = url('/workspaces/' . $workspace->uid . '/businesses/' . $business->uid . '/newsletters');
        $narrow = $this->createCustomer();
        $this->grantLocations($workspace, $business, $narrow, [$locA]);
        $perms = array_values(array_unique(array_merge(['access_backend'], $this->allCustomerPermissions())));
        $render = fn () => $this->postJson($base . '/render', ['content' => ['mode' => 'simple', 'body' => 'Hi {{contact.first_name|neutral}} {{contact.phone|nophone}}'], 'contact_group_id' => $groupId, 'unsubscribe' => false])->assertOk()->json();

        // Member restricted to Location A: Bob (Location B) must not appear; the first ACCESSIBLE contact is used.
        $this->authenticateAs($narrow, $perms);
        $out = $render();
        $this->assertStringContainsString('Hi Alice', $out['text']);
        $this->assertStringNotContainsString('Bob', $out['html']);
        $this->assertStringNotContainsString((string) $bob->phone, $out['html'] . $out['text']);

        // Nobody accessible in the list: neutral sample data, never another Location's contact.
        DB::table('contacts')->where('business_id', $business->id)->where('location_id', $locA->id)->update(['location_id' => $locB->id]);
        $out = $render();
        $this->assertStringContainsString('Hi neutral nophone', $out['text']);
        $this->assertStringNotContainsString('Bob', $out['text'] . $out['html']);

        // Full reach (owner) keeps the real first contact.
        $this->authenticateAs($owner);
        $this->assertStringContainsString('Hi Bob', $render()['text']);
    }

    private function failedFirstAttempt(): array
    {
        [, $business, , $groupId] = $this->fixture(1);
        $content = ['mode' => 'simple', 'body' => 'Hi {{contact.first_name|x}}, from {{business.name}}'];
        $n = $this->scheduled($business, $groupId);
        $n->forceFill(['content' => $content, 'frozen_content' => $content])->save();
        $this->fakeGoogle->sendScript = [new \App\Exceptions\BusinessEmail\BusinessEmailProviderException(\App\Enums\BusinessEmail\BusinessEmailFailureCategory::TemporaryProviderFailure, '503')];
        app(NewsletterService::class)->dispatch($n->id);
        $this->assertSame(1, NewsletterRecipient::query()->where('status', 'failed')->count(), 'first attempt failed, retryable');

        // The world changes before the retry: the contact is renamed and so is the Business.
        $fieldId = DB::table('contact_group_fields')->where('tag', 'FIRST_NAME')->value('id');
        DB::table('contacts_custom_field')->where('field_id', $fieldId)->update(['value' => 'Renamed']);
        $business->forceFill(['name' => 'Renamed Co'])->save();

        return [$business, $n];
    }

    public function test_retry_resends_the_recorded_message_not_a_rebuilt_one(): void
    {
        [$business, $n] = $this->failedFirstAttempt();
        $original = BusinessEmailMessage::query()->sole();

        Carbon::setTestNow(now()->addMinutes(10)); // past the provider backoff
        app(NewsletterService::class)->retry($n->fresh(), $business);
        \App\Jobs\Newsletters\ProcessNewsletter::dispatch($n->id);
        Carbon::setTestNow();

        $recipient = NewsletterRecipient::query()->sole();
        $this->assertSame('accepted', $recipient->status, 'Not a permanent idempotency_conflict.');
        $this->assertNotSame('refused: idempotency_conflict', $recipient->outcome_detail);
        $this->assertSame(1, BusinessEmailMessage::query()->count(), 'Same operation key, same ledger row.');
        $last = end($this->fakeGoogle->sent);
        $this->assertStringContainsString('Hi C1', $last->bodyText, 'The ORIGINAL personalised text, not the renamed contact.');
        $this->assertStringNotContainsString('Renamed', $last->bodyText);
        $this->assertSame($original->subject, $last->subject);
        $this->assertSame('sent', $n->fresh()->status);
    }

    public function test_retry_still_honors_an_unsubscribe_that_happened_after_the_failure(): void
    {
        [$business, $n] = $this->failedFirstAttempt();
        \App\Library\Newsletters\EmailSuppression::suppress((int) $business->id, 'c1@example.com');
        $calls = count($this->fakeGoogle->sent);

        Carbon::setTestNow(now()->addMinutes(10));
        app(NewsletterService::class)->retry($n->fresh(), $business);
        \App\Jobs\Newsletters\ProcessNewsletter::dispatch($n->id);
        Carbon::setTestNow();

        $this->assertSame('skipped_suppressed', NewsletterRecipient::query()->sole()->status);
        $this->assertCount($calls, $this->fakeGoogle->sent, 'No provider call after the unsubscribe.');
    }
}
