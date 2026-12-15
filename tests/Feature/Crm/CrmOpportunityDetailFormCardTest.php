<?php

namespace Tests\Feature\Crm;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Forms\FormManager;
use App\Library\Forms\FormSubmissionService;
use App\Models\CrmOpportunity;
use App\Models\FormSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Forms\Concerns\CreatesFormsFixtures;
use Tests\TestCase;

/** The "From the form" card reads the real submission linked to the deal — and never anyone else's. */
class CrmOpportunityDetailFormCardTest extends TestCase
{
    use CreatesFormsFixtures;
    use RefreshDatabase;

    /** @return array{0: \App\Models\Customer, 1: \App\Models\Business, 2: \App\Models\Workspace, 3: FormSubmission, 4: CrmOpportunity} */
    private function submitted(string $name, array $answers = []): array
    {
        [$customer, $business, $workspace] = $this->formsTenant(WorkspacePlanTier::Growth, $name);
        $location = $this->formsLocation($business);
        $this->formsPipeline($business);
        $form = app(FormManager::class)->activate($business, app(FormManager::class)->create($business, $this->leadFormInput(['create_opportunity' => true])));
        $deployment = $this->deploy($business, $form, $location);
        $submission = app(FormSubmissionService::class)->submit($deployment->uid, $this->submitInput($deployment, $answers))->submission->fresh();

        return [$customer, $business, $workspace, $submission, CrmOpportunity::query()->findOrFail($submission->crm_opportunity_id)];
    }

    public function test_the_card_shows_the_submitted_answers_and_links_to_that_submission(): void
    {
        [$customer, $business, $workspace, $submission, $deal] = $this->submitted('Harbor Lane Studios', ['event_type' => 'Birthday', 'message' => 'A 360 booth for March, 80 guests.']);
        $this->authenticateAs($customer);

        $html = $this->get(route('customer.workspaces.businesses.crm.opportunities.show', [$workspace->uid, $business->uid, $deal->uid]))->assertOk()->getContent();

        $this->assertStringContainsString('data-role="od-form-card"', $html);
        $this->assertStringNotContainsString('data-role="od-contact-card"', $html);
        $this->assertStringContainsString('Birthday', $html);
        $this->assertStringContainsString('A 360 booth for March, 80 guests.', $html);
        $this->assertStringContainsString('ada@example.test', strtolower($html));
        $this->assertStringContainsString(route('customer.workspaces.businesses.forms.submissions.show', [$workspace->uid, $business->uid, $submission->uid]), $html);
    }

    public function test_another_business_submission_is_never_shown(): void
    {
        [$customer, $business, $workspace, , $deal] = $this->submitted('Harbor Lane Studios', ['message' => 'Mine only.']);
        $this->submitted('Other Studio', ['message' => 'SECRET of another customer', 'phone' => '+1 (415) 555-9999']);
        $this->authenticateAs($customer);

        $html = $this->get(route('customer.workspaces.businesses.crm.opportunities.show', [$workspace->uid, $business->uid, $deal->uid]))->assertOk()->getContent();

        $this->assertStringContainsString('Mine only.', $html);
        $this->assertStringNotContainsString('SECRET of another customer', $html);
        $this->assertStringNotContainsString('555-9999', $html);
    }

    public function test_a_genuine_inbound_text_shows_as_replied_without_changing_the_stored_contact_status(): void
    {
        [$customer, $business, $workspace, $submission, $deal] = $this->submitted('Harbor Lane Studios');
        $box = \App\Models\ChatBox::query()->create(['user_id' => $customer->user_id, 'business_id' => $business->id, 'contact_id' => $submission->contact_id, 'from' => '14155550000', 'to' => '14155551234']);
        $this->authenticateAs($customer);
        $show = route('customer.workspaces.businesses.crm.opportunities.show', [$workspace->uid, $business->uid, $deal->uid]);

        // An outbound text alone is not a reply.
        \Illuminate\Support\Facades\DB::table('chat_box_messages')->insert(['box_id' => $box->id, 'message' => 'Hi!', 'direction' => 'outgoing', 'sms_type' => 'sms', 'send_by' => 'from', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertStringNotContainsString('Customer replied by text', $this->get($show)->assertOk()->getContent());

        // Inserted directly: the model's inbound hook mirrors into legacy AI tables this test does not need.
        \Illuminate\Support\Facades\DB::table('chat_box_messages')->insert(['box_id' => $box->id, 'message' => 'Yes please', 'direction' => 'incoming', 'sms_type' => 'sms', 'send_by' => 'to', 'created_at' => now(), 'updated_at' => now()]);
        $html = $this->get($show)->assertOk()->getContent();

        $this->assertStringContainsString('Customer replied by text', $html);
        $this->assertStringNotContainsString('Yes please', $html, 'The reply body is not copied into the timeline.');
        $this->assertSame('no_contact', $deal->fresh()->contact_status->value, 'Replied is derived, never stored.');
    }
}
