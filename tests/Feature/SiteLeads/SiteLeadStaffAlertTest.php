<?php

namespace Tests\Feature\SiteLeads;

use App\Enums\Automation\Workflow\WorkflowTriggerType;
use App\Events\Forms\FormSubmissionRecorded;
use App\Library\Crm\CrmPipelineService;
use App\Library\Messaging\PlatformStaffAlertSender;
use App\Library\CustomFields\CustomFieldDefinitionManager;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\Customer;
use App\Models\CustomFieldValue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
use Tests\Feature\Automations\Workflow\Runtime\Support\BuildsWorkflows;
use Tests\Feature\Messaging\Concerns\CreatesMessagingFixtures;
use Tests\TestCase;

/**
 * A website inquiry's "Notify your team" alert carries THAT inquiry's details: the owner's merge fields render, nothing
 * the owner's message already shows is repeated, empty details are omitted, and the email is laid out in readable
 * groups. Delivery is fake (the in-memory messaging adapter and the array mail transport).
 */
class SiteLeadStaffAlertTest extends TestCase
{
    use RefreshDatabase;
    use CreatesAutomationFixtures;
    use CreatesMessagingFixtures;
    use BuildsWorkflows;

    private const ORIGIN = 'https://booths.example.com';

    private const LEAD = [
        'name' => 'John Smith',
        'phone' => '+1 (555) 123-4567',
        'email' => 'john@example.test',
        'event_date' => '2027-06-12',
        'event_type' => 'Wedding',
        'guests' => '150',
        'venue' => 'Example Hotel',
        'city' => 'Chicago',
        'service' => 'Mirror Photo Booth',
        'start_time' => '6:00 PM',
        'message' => 'We would like a quote for four hours.',
    ];

    private Business $business;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bindFakeAdapter();
        config(['mail.default' => 'array', 'mail.from.address' => 'system@motiongrove.test', 'mail.from.name' => 'MotionGrove System']);

        // The Platform Owner's staff-alert number (alerts never go out from the business's own number).
        $ownerCustomer = $this->createCustomer();
        DB::table('users')->where('id', $ownerCustomer->user_id)->update(['is_admin' => true]);
        $platformBusiness = $this->createBusinessWithWorkspace($ownerCustomer, $this->businessAttributes(['name' => 'Platform Co']));
        DB::table('businesses')->where('id', $platformBusiness->id)->update(['status' => \App\Enums\Business\BusinessStatus::Active->value]);
        $number = $this->attachNumber($this->attachIdentity($platformBusiness), '+14155550102', true);
        app(PlatformStaffAlertSender::class)->select((int) $ownerCustomer->user_id, $number->id);

        [, $business, $workspace] = $this->entitledTenant();
        $business->forceFill(['name' => 'Mae Photo Booth', 'phone' => '+16305550100'])->save();
        $this->business = $business->fresh();
        BusinessLocation::create(['business_id' => $this->business->id, 'name' => 'Main', 'service_mode' => 'storefront', 'country_code' => 'US']);
        app(CrmPipelineService::class)->setUpStandardPipeline($this->business);

        $customer = $this->createCustomer();
        $this->staff = User::findOrFail($customer->user_id);
        $this->staff->forceFill(['first_name' => 'Staff', 'email' => 'staff@staff.example.test'])->save();
        Customer::where('user_id', $this->staff->id)->update(['phone' => '+14155550301']);
        $this->addMember($workspace, $this->staff, \App\Enums\Workspace\WorkspaceMembershipRole::Staff);

        config(['site_leads.sites.maephotobooth' => ['business_name' => 'Mae Photo Booth', 'business_uid' => $this->business->uid, 'origins' => [self::ORIGIN]]]);

        // The business's standard inquiry fields exist (as after its website's first lead), so the owner can use them.
        $definitions = app(CustomFieldDefinitionManager::class);
        foreach (['Event date' => 'date', 'Event type' => 'text', 'Guest count' => 'text', 'Venue' => 'text', 'Event city' => 'text',
            'Booth location' => 'text', 'Start time' => 'text', 'Service requested' => 'text', 'Inquiry message' => 'long_text'] as $label => $type) {
            $definitions->create($this->business, $label, $type);
        }
    }

    private function notify(string $message): void
    {
        $this->publishWorkflow($this->business, [[
            'key' => (string) Str::uuid(),
            'type' => 'internal_notification',
            'config' => ['message' => $message, 'staff_alert' => ['recipients' => [(int) $this->staff->id], 'channels' => ['in_app', 'email', 'sms']]],
        ], $this->endStep()], WorkflowTriggerType::FormSubmitted);
    }

    private function lead(array $answers)
    {
        return $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/maephotobooth', $answers)->assertOk()->assertJson(['ok' => true]);
    }

    /** @return list<string> the plain text of every alert email, in order */
    private function emails(): array
    {
        return array_values(array_map(
            fn ($sent) => html_entity_decode(strip_tags(str_replace(['<br>', '<br />'], "\n", (string) $sent->getOriginalMessage()->getHtmlBody()))),
            array_filter(Mail::mailer('array')->getSymfonyTransport()->messages()->all(), fn ($sent) => str_contains((string) $sent->getOriginalMessage()->getSubject(), 'new lead')),
        ));
    }

    /** @return list<string> */
    private function texts(): array
    {
        return array_map(fn ($request) => (string) $request->body, $this->fakeAdapter->sentRequests);
    }

    /** @return list<string> */
    private function inApp(): array
    {
        return DB::table('platform_database_notifications')->where('notifiable_id', $this->staff->id)->orderBy('created_at')->pluck('data')
            ->map(fn ($data) => (string) json_decode((string) $data, true)['message'])->all();
    }

    public function test_the_alert_lists_the_inquiry_details_once_in_readable_groups(): void
    {
        $this->notify('New photo booth inquiry');

        $this->lead(self::LEAD);

        [$body] = $this->inApp();
        $this->assertSame(implode("\n", [
            'New photo booth inquiry',
            '',
            'Business: Mae Photo Booth',
            '',
            'Name: John Smith',
            'Phone: +15551234567',
            'Email: john@example.test',
            '',
            'Event details',
            'Event type: Wedding',
            'Event date: 12 Jun 2027',
            'Guest count: 150',
            'Venue: Example Hotel',
            'City: Chicago',
            'Service: Mirror Photo Booth',
            'Start time: 6:00 PM',
            '',
            'Additional message:',
            'We would like a quote for four hours.',
        ]), $body);

        [$email] = $this->emails();
        foreach (['Name: John Smith', 'Event details', 'Venue: Example Hotel', 'Additional message:', 'We would like a quote for four hours.'] as $line) {
            $this->assertSame(1, substr_count($email, $line), $line);
        }
        $this->assertStringNotContainsString('{{', $email);

        // The SMS keeps the same facts on single lines, without headings.
        [$sms] = $this->texts();
        $this->assertStringNotContainsString('Event details', $sms);
        $this->assertStringContainsString("Event date: 12 Jun 2027\n", $sms);
        $this->assertStringContainsString('Message: We would like a quote for four hours.', $sms);
    }

    public function test_details_the_owners_message_already_shows_are_not_repeated(): void
    {
        $this->notify("New inquiry from {{contact.full_name}} ({{contact.phone}})\n{{contact.event_type}} on {{contact.event_date}} at {{contact.venue}}, {{contact.guest_count}} guests.");

        $this->lead(self::LEAD);

        [$body] = $this->inApp();
        $this->assertStringStartsWith("New inquiry from John Smith (+15551234567)\nWedding on 12 Jun 2027 at Example Hotel, 150 guests.", $body);
        foreach (['Name:', 'Phone:', 'Event type:', 'Event date:', 'Venue:', 'Guest count:'] as $label) {
            $this->assertStringNotContainsString($label, $body, $label.' is already in the message');
        }
        // What the message did not include is still added.
        foreach (['Email: john@example.test', 'City: Chicago', 'Service: Mirror Photo Booth', 'Start time: 6:00 PM'] as $line) {
            $this->assertStringContainsString($line, $body);
        }
    }

    public function test_a_merge_field_that_did_not_render_the_inquirys_answer_does_not_hide_it(): void
    {
        // An existing "Event date" text field cannot take the date question, so the question stays unmapped and
        // {{contact.event_date}} shows the contact's own older value, not this inquiry's date.
        $definition = \App\Models\CustomFieldDefinition::query()->where('business_id', $this->business->id)->where('key', 'event_date')->sole();
        $definition->forceFill(['type' => 'text'])->save();
        $this->notify('New inquiry for {{contact.event_date}}');

        $this->lead(self::LEAD);
        $contact = \App\Models\Contacts::query()->where('business_id', $this->business->id)->sole();
        app(\App\Library\CustomFields\CustomFieldValueService::class)->set($this->business, $contact, $definition->fresh(), 'sometime in 2026');
        $this->lead(self::LEAD);

        // Both alerts (created in the same second, so in either order) show this inquiry's date.
        $bodies = $this->inApp();
        $this->assertCount(2, $bodies);
        $this->assertCount(1, array_filter($bodies, fn (string $body) => str_starts_with($body, "New inquiry for sometime in 2026\n")));
        foreach ($bodies as $body) {
            $this->assertStringContainsString('Event date: 12 Jun 2027', $body);
        }
    }

    public function test_empty_details_are_omitted_and_nothing_is_invented(): void
    {
        $this->notify('New inquiry: {{contact.venue}}');

        $this->lead(['name' => 'John Smith', 'phone' => '+1 (555) 123-4567']);

        [$body] = $this->inApp();
        $this->assertSame("New inquiry:\n\nBusiness: Mae Photo Booth\n\nName: John Smith\nPhone: +15551234567", $body);
    }

    public function test_a_repeat_customers_alert_shows_each_inquirys_own_event(): void
    {
        $this->notify('Inquiry for {{contact.event_date}}');

        $this->lead(self::LEAD);
        $this->lead(array_merge(self::LEAD, ['event_date' => '2027-12-31', 'venue' => '', 'city' => '', 'guests' => '40', 'message' => '']));

        $alerts = collect($this->inApp());
        $this->assertCount(2, $alerts);
        $first = (string) $alerts->first(fn (string $body) => str_starts_with($body, 'Inquiry for 12 Jun 2027'));
        $second = (string) $alerts->first(fn (string $body) => ! str_starts_with($body, 'Inquiry for 12 Jun 2027'));
        $this->assertStringStartsWith('Inquiry for 12 Jun 2027', $first);
        $this->assertStringContainsString('Venue: Example Hotel', $first);

        $this->assertStringStartsWith('Inquiry for 31 Dec 2027', $second);
        $this->assertStringContainsString('Guest count: 40', $second);
        // The second inquiry left these blank: the first event's values still on the contact must not appear.
        $this->assertStringNotContainsString('Example Hotel', $second);
        $this->assertStringNotContainsString('Chicago', $second);
        $this->assertStringNotContainsString('four hours', $second);
    }

    public function test_the_answers_are_on_the_contact_before_any_automation_runs(): void
    {
        $seen = null;
        Event::listen(FormSubmissionRecorded::class, function (FormSubmissionRecorded $event) use (&$seen): void {
            $seen ??= CustomFieldValue::query()->where('contact_id', $event->contactId)->count();
        });
        $this->notify('New inquiry');

        $this->lead(self::LEAD);

        $this->assertSame(8, $seen, 'every mapped answer (all but the booth location, not asked) is saved when the submission event (which starts automations) fires');
        $this->assertCount(1, $this->inApp());
    }
}
