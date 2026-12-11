<?php

namespace Tests\Feature\Snippets;

use App\Enums\Automation\Workflow\EnrollmentStatus;
use App\Enums\Automation\Workflow\WorkflowTriggerType;
use App\Enums\BusinessEmail\BusinessEmailFailureCategory;
use App\Exceptions\BusinessEmail\BusinessEmailSendRefusedException;
use App\Library\Automation\Workflow\Contracts\EnrollmentService;
use App\Library\Automation\Workflow\Runtime\WorkflowAdvancer;
use App\Library\Snippets\MessageSnippetManager;
use App\Library\Snippets\SnippetStepContent;
use App\Library\Snippets\SnippetWaitService;
use App\Models\AutomationWorkflow;
use App\Models\Business;
use App\Models\ContactGroupFields;
use App\Models\Contacts;
use App\Models\ContactsCustomField;
use App\Models\MessageSnippet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Automations\Workflow\Foundations\Support\BuildsFoundationWorkflows;
use Tests\Feature\BusinessEmail\Concerns\CreatesBusinessEmailFixtures;
use Tests\TestCase;

/** Send email steps in snippet mode, through the real advancer with the fake mailbox provider. */
class SnippetAutomationEmailTest extends TestCase
{
    use RefreshDatabase;
    use CreatesBusinessEmailFixtures;
    use BuildsFoundationWorkflows;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->bindFakeEmailProviders();
    }

    private function readyTenant(string $first = ''): array
    {
        [, $business] = $this->emailTenant();
        $business = $this->activate($business);
        $this->activeAccount($business);

        return [$business, $this->contactWithEmails($business, ['pat@example.com'], null, $first)];
    }

    private function snip(Business $business, array $attrs): MessageSnippet
    {
        return app(MessageSnippetManager::class)->create($business, $attrs + ['name' => 'E' . uniqid(), 'shortcut' => 'e' . strtolower(substr(uniqid(), -8)), 'email_enabled' => 1]);
    }

    private function journey(Business $business, array $config): AutomationWorkflow
    {
        $step = ['key' => (string) Str::uuid(), 'type' => 'send_email', 'config' => $config];

        return $this->triggerWorkflow($business, WorkflowTriggerType::ManualEnrollment, [], [$step, $this->endStep()]);
    }

    private function start(AutomationWorkflow $workflow, Contacts $contact)
    {
        $enrollment = app(EnrollmentService::class)->enroll($workflow, $contact, 'manual-' . uniqid());
        app(WorkflowAdvancer::class)->advance($enrollment);

        return $enrollment->fresh();
    }

    private function giveFirstName(Contacts $contact, string $first): void
    {
        $field = ContactGroupFields::query()->firstOrCreate(
            ['contact_group_id' => $contact->group_id, 'tag' => 'FIRST_NAME'],
            ['label' => 'First Name', 'type' => 'text', 'visible' => true, 'required' => false],
        );
        ContactsCustomField::query()->updateOrCreate(['contact_id' => $contact->id, 'field_id' => $field->id], ['value' => $first]);
    }

    public function test_a_snippet_email_renders_subject_and_body_and_escapes_values_in_html(): void
    {
        [$business, $contact] = $this->readyTenant('<i>Pat</i>');
        $snippet = $this->snip($business, ['email_subject' => 'Hello {{contact_first_name}}', 'email_body' => 'Dear {{contact_first_name}},' . "\n" . 'See you.']);

        $enrollment = $this->start($this->journey($business, ['source' => 'snippet', 'snippet_uid' => $snippet->uid, 'snippet_sync' => '1']), $contact);

        $this->assertSame(EnrollmentStatus::Completed, $enrollment->status);
        $this->assertSame(1, $this->fakeGoogle->callCount('send'));
        $sent = $this->fakeGoogle->sent[0];
        $this->assertSame('Hello <i>Pat</i>', $sent->subject, 'The subject is plain text.');
        $html = (string) DB::table('business_email_messages')->value('body_html');
        $this->assertStringNotContainsString('<i>Pat</i>', $html, 'HTML must hold the escaped value only.');
        $this->assertStringContainsString('&lt;i&gt;Pat&lt;/i&gt;', $html);
    }

    public function test_a_missing_value_in_the_subject_waits_with_one_task_then_resumes_and_sends_once(): void
    {
        [$business, $contact] = $this->readyTenant();
        $snippet = $this->snip($business, ['email_subject' => 'Hi {{contact_first_name}}', 'email_body' => 'Body text']);
        $workflow = $this->journey($business, ['source' => 'snippet', 'snippet_uid' => $snippet->uid, 'snippet_sync' => '1']);

        $enrollment = $this->start($workflow, $contact);

        $this->assertSame(0, $this->fakeGoogle->callCount('send'));
        $this->assertSame(EnrollmentStatus::Waiting, $enrollment->status);
        $this->assertSame(1, DB::table('contact_tasks')->where('enrollment_id', $enrollment->id)->count());

        $this->giveFirstName($contact, 'Pat');
        $this->assertSame('resumed', app(SnippetWaitService::class)->recheck($business, $enrollment->id)['status']);
        if ($enrollment->fresh()->status !== EnrollmentStatus::Completed) {
            app(WorkflowAdvancer::class)->advance($enrollment->fresh());
        }
        app(WorkflowAdvancer::class)->advance($enrollment->fresh());

        $this->assertSame(1, $this->fakeGoogle->callCount('send'), 'Exactly one email.');
        $this->assertSame('Hi Pat', $this->fakeGoogle->sent[0]->subject);
        $this->assertSame(1, DB::table('contact_tasks')->where('enrollment_id', $enrollment->id)->count());
        $this->assertSame(1, DB::table('business_email_messages')->count());
    }

    public function test_first_name_fallback_applies_in_the_subject_when_configured(): void
    {
        [$business, $contact] = $this->readyTenant();
        $snippet = $this->snip($business, ['email_subject' => 'Hi {{contact_first_name}}', 'email_body' => 'Body', 'first_name_fallback' => 'there']);

        $this->start($this->journey($business, ['source' => 'snippet', 'snippet_uid' => $snippet->uid, 'snippet_sync' => '1']), $contact);

        $this->assertSame('Hi there', $this->fakeGoogle->sent[0]->subject);
    }

    public function test_a_snapshot_email_step_is_unaffected_by_later_edits_and_by_deletion(): void
    {
        [$business, $contact] = $this->readyTenant('Pat');
        $snippet = $this->snip($business, ['email_subject' => 'Original', 'email_body' => 'Original body']);
        $workflow = $this->journey($business, [
            'source' => 'snippet', 'snippet_uid' => $snippet->uid, 'snippet_sync' => '0',
            'snippet_snapshot' => json_encode(SnippetStepContent::snapshotOf($snippet)),
        ]);
        app(MessageSnippetManager::class)->update($business, $snippet, ['name' => $snippet->name, 'shortcut' => $snippet->shortcut, 'email_enabled' => 1, 'email_subject' => 'Changed', 'email_body' => 'Changed body']);
        app(MessageSnippetManager::class)->delete($business, $snippet->fresh());

        $this->start($workflow, $contact);

        $this->assertSame('Original', $this->fakeGoogle->sent[0]->subject);
    }

    public function test_an_sms_only_snippet_cannot_back_an_email_step_and_nothing_is_sent(): void
    {
        [$business, $contact] = $this->readyTenant('Pat');
        $smsOnly = app(MessageSnippetManager::class)->create($business, ['name' => 'S', 'shortcut' => 'sonly', 'sms_enabled' => 1, 'sms_body' => 'text']);

        try {
            $this->journey($business, ['source' => 'snippet', 'snippet_uid' => $smsOnly->uid, 'snippet_sync' => '1']);
            $this->fail('An email step must not publish against an SMS-only snippet.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame(0, $this->fakeGoogle->callCount('send'));
        }
    }

    public function test_an_unknown_token_in_the_subject_fails_the_step_without_sending(): void
    {
        [$business, $contact] = $this->readyTenant('Pat');

        $enrollment = $this->start($this->journey($business, ['source' => 'write', 'subject' => 'Hi {{not_real}}', 'body' => 'x']), $contact);

        $this->assertSame(0, $this->fakeGoogle->callCount('send'));
        $this->assertNotSame(EnrollmentStatus::Completed, $enrollment->status);
    }

    public function test_the_email_sender_refuses_a_token_in_subject_or_body_whatever_called_it(): void
    {
        [$business, $contact] = $this->readyTenant('Pat');
        $sender = app(\App\Library\BusinessEmail\BusinessEmailSender::class);

        $long = '{{' . str_repeat('y', 500) . '}}';
        foreach ([['Hi ' . $long, 'Fine body', null], ['Fine subject', 'Body ' . $long, null], ['Fine', 'Body', '<p>' . $long . '</p>'], ['Hi {{contact_first_name}}', 'Fine body', null], ['Fine subject', 'Body {{deposit_amount}}', null], ['Fine', 'Body', '<p>{{x}}</p>']] as $i => [$subject, $body, $html]) {
            $request = new \App\DTO\BusinessEmail\BusinessEmailSendRequest($business, $contact, $subject, $body, 'direct-' . $i, bodyHtml: $html);

            try {
                $sender->send($request);
                $refused = false;
            } catch (BusinessEmailSendRefusedException) {
                $refused = true;
            }
            $this->assertTrue($refused, 'Refused: ' . $subject . ' / ' . $body);
        }

        $this->assertSame(0, $this->fakeGoogle->callCount('send'));
    }
}
