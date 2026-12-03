<?php

namespace Tests\Feature\Newsletters;

use App\Enums\Automation\Workflow\EnrollmentStatus;
use App\Enums\Automation\Workflow\WorkflowTriggerType;
use App\Library\Automation\Workflow\Contracts\EnrollmentService;
use App\Library\Automation\Workflow\NodeTypeRegistry;
use App\Library\Automation\Workflow\Runtime\WorkflowAdvancer;
use App\Library\Newsletters\EmailSuppression;
use App\Models\BusinessEmailDesign;
use App\Models\BusinessEmailMessage;
use App\Models\Newsletter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Automations\Workflow\Foundations\Support\BuildsFoundationWorkflows;
use Tests\Feature\BusinessEmail\Concerns\CreatesBusinessEmailFixtures;
use Tests\TestCase;

/** Simple/Designed emails inside an Automations Send email step, and the classic step beside them. */
class AutomationRichEmailTest extends TestCase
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

    private function design(string $headline): array
    {
        return ['mode' => 'designed', 'theme' => [], 'blocks' => [
            ['id' => 'h', 'type' => 'heading', 'props' => ['text' => $headline]],
            ['id' => 'b', 'type' => 'button', 'props' => ['label' => 'Book', 'url' => 'https://example.com/book']],
        ]];
    }

    private function runStep(object $business, object $contact, array $config): void
    {
        $workflow = $this->triggerWorkflow($business, WorkflowTriggerType::ManualEnrollment, [], [
            ['key' => (string) Str::uuid(), 'type' => 'send_email', 'config' => $config], $this->endStep(),
        ]);
        $enrollment = app(EnrollmentService::class)->enroll($workflow, $contact, 'm-' . uniqid());
        app(WorkflowAdvancer::class)->advance($enrollment);
        $this->assertSame(EnrollmentStatus::Completed, $enrollment->fresh()->status);
    }

    private function ready(): array
    {
        [, $business] = $this->emailTenant();
        $business = $this->activate($business);
        $this->activeAccount($business);

        return [$business, $this->contactWithEmails($business, ['pat@example.com'], null, 'Pat')];
    }

    public function test_designed_step_sends_html_from_its_own_copy_not_the_live_design(): void
    {
        [$business, $contact] = $this->ready();
        $design = BusinessEmailDesign::query()->create(['business_id' => $business->id, 'name' => 'Welcome', 'mode' => 'designed', 'content' => $this->design('Original headline')]);

        // The editor COPIES the design into the step.
        $copy = $design->content + ['unsubscribe' => true];
        $this->runStep($business, $contact, ['subject' => 'Hi {{contact.first_name|there}}', 'email_json' => json_encode($copy)]);

        // Changing the design afterwards, then running another step from the saved copy, still sends the original.
        $design->update(['content' => $this->design('Changed headline')]);
        $this->runStep($business, $contact, ['subject' => 'Hi', 'email_json' => json_encode($copy)]);

        $this->assertCount(2, $this->fakeGoogle->sent);
        foreach ($this->fakeGoogle->sent as $sent) {
            $this->assertStringContainsString('Original headline', (string) $sent->bodyHtml);
            $this->assertStringNotContainsString('Changed headline', (string) $sent->bodyHtml);
            $this->assertStringContainsString('Unsubscribe', (string) $sent->bodyHtml);
        }
        $this->assertSame('Hi Pat', $this->fakeGoogle->sent[0]->subject);
        $this->assertSame('automation', BusinessEmailMessage::query()->first()->source->value);
    }

    public function test_simple_step_and_unsubscribed_contact(): void
    {
        [$business, $contact] = $this->ready();
        $this->runStep($business, $contact, ['subject' => 'Note', 'email_json' => json_encode(['mode' => 'simple', 'body' => 'Hi {{contact.first_name|there}}, see [us](https://example.com).', 'unsubscribe' => false])]);
        $this->assertStringContainsString('Hi Pat, see us (https://example.com).', $this->fakeGoogle->sent[0]->bodyText);
        $this->assertStringNotContainsString('Unsubscribe', (string) $this->fakeGoogle->sent[0]->bodyHtml);

        EmailSuppression::suppress((int) $business->id, 'pat@example.com');
        $this->runStep($business, $contact, ['subject' => 'Offer', 'email_json' => json_encode($this->design('Sale') + ['unsubscribe' => true])]);
        $this->assertCount(1, $this->fakeGoogle->sent, 'An unsubscribed contact gets no marketing-style automation email.');
    }

    public function test_existing_classic_step_is_unchanged_and_validation_accepts_both(): void
    {
        [$business, $contact] = $this->ready();
        $this->runStep($business, $contact, ['subject' => 'Welcome {FIRST_NAME}', 'body' => 'We will be in touch.']);
        $this->assertSame('Welcome Pat', $this->fakeGoogle->sent[0]->subject);
        $this->assertNull($this->fakeGoogle->sent[0]->bodyHtml);

        $registry = app(NodeTypeRegistry::class);
        $type = \App\Enums\Automation\Workflow\WorkflowNodeType::SendEmail;
        $this->assertSame([], $registry->validateConfig($type, ['subject' => 'S', 'body' => 'B']));
        $this->assertSame([], $registry->validateConfig($type, ['subject' => 'S', 'email_json' => json_encode($this->design('H'))]));
        $this->assertNotSame([], $registry->validateConfig($type, ['subject' => 'S', 'email_json' => json_encode(['mode' => 'designed', 'blocks' => []])]));
    }
}
