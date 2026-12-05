<?php

namespace Tests\Feature\Automations\Workflow\Actions;

use App\Enums\Automation\Workflow\WorkflowNodeType;
use App\Enums\Messaging\ProviderErrorCategory;
use App\Library\Automation\Workflow\Contracts\EnrollmentService;
use App\Library\Automation\Workflow\NodeTypeRegistry;
use App\Library\Automation\Workflow\Runtime\StaffAlertDispatcher;
use App\Library\Automation\Workflow\Runtime\WorkflowAdvancer;
use App\Library\CustomFields\CustomFieldDefinitionManager;
use App\Library\CustomFields\CustomFieldValueService;
use App\Library\Messaging\PlatformStaffAlertSender;
use App\Models\AutomationWorkflowNode;
use App\Models\Business;
use App\Models\BusinessMessagingNumber;
use App\Models\ContactGroupFields;
use App\Models\ContactGroups;
use App\Models\Contacts;
use App\Models\ContactsCustomField;
use App\Models\Customer;
use App\Models\User;
use App\Notifications\Auth\BrandedVerifyEmail;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AgencyOutreach\Concerns\BuildsAgencyByoChannels;
use Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
use Tests\Feature\Automations\Workflow\Runtime\Support\BuildsWorkflows;
use Tests\Feature\Messaging\Concerns\CreatesMessagingFixtures;
use Tests\TestCase;

/**
 * "Notify your team" staff alerts: chosen staff, per-channel delivery, the Platform Owner's SMS sender and the
 * system mail sender shared with verification email. Everything is fake delivery: the messaging adapter is the
 * in-memory fake and mail goes to the array transport — nothing is sent.
 */
class StaffAlertNotificationTest extends TestCase
{
    use RefreshDatabase;
    use CreatesAutomationFixtures;
    use CreatesMessagingFixtures;
    use BuildsWorkflows;
    use BuildsAgencyByoChannels;

    // Five distinct numbers, so an assertion on From/To can only pass for the intended one.
    private const PLATFORM_PRIMARY = '+14155550101';
    private const PLATFORM_SELECTED = '+14155550102';
    private const GROWTH_BUSINESS = '+14155550202';
    private const STAFF_SELECTED = '+14155550301';
    private const STAFF_UNSELECTED = '+14155550302';
    private const LEAD = '+14155550401';

    private User $platformOwner;
    private \App\Models\Workspace $platformWorkspace;
    private BusinessMessagingNumber $platformNumber;
    private Business $business;
    private User $staff;
    private User $staffNoMobile;
    private User $staffUnselected;
    private Contacts $lead;
    private $workflow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bindFakeAdapter();
        config(['mail.default' => 'array', 'mail.from.address' => 'system@motiongrove.test', 'mail.from.name' => 'MotionGrove System']);

        // The Platform Owner: an administrator account with its own managed numbers.
        $ownerCustomer = $this->createCustomer();
        DB::table('users')->where('id', $ownerCustomer->user_id)->update(['is_admin' => true]);
        $this->platformOwner = User::findOrFail($ownerCustomer->user_id);
        $platformBusiness = $this->createBusinessWithWorkspace($ownerCustomer, $this->businessAttributes(['name' => 'Platform Co']));
        DB::table('businesses')->where('id', $platformBusiness->id)->update(['status' => \App\Enums\Business\BusinessStatus::Active->value]);
        $this->platformWorkspace = \App\Models\Workspace::findOrFail($platformBusiness->workspace_id);
        $identity = $this->attachIdentity($platformBusiness);
        $this->attachNumber($identity, self::PLATFORM_PRIMARY, true);
        $this->platformNumber = $this->attachNumber($identity, self::PLATFORM_SELECTED, false);

        // The Growth business has a texting number of its own, which must never be used for these alerts.
        [, $this->business, $workspace] = $this->entitledTenant();
        $this->business->forceFill(['name' => 'Acme Events', 'phone' => self::GROWTH_BUSINESS])->save();
        $this->attachNumber($this->attachIdentity($this->business), self::GROWTH_BUSINESS, true);

        $this->staff = $this->member($workspace, 'Selected', self::STAFF_SELECTED);
        $this->staffNoMobile = $this->member($workspace, 'NoMobile', null);
        $this->staffUnselected = $this->member($workspace, 'Unselected', self::STAFF_UNSELECTED);

        $this->lead = $this->lead();
    }

    private function member($workspace, string $label, ?string $mobile): User
    {
        $customer = $this->createCustomer();
        $user = User::findOrFail($customer->user_id);
        $user->forceFill(['first_name' => $label, 'email' => strtolower($label) . '@staff.example.test'])->save();
        Customer::where('user_id', $user->id)->update(['phone' => $mobile]);
        $this->addMember($workspace, $user, \App\Enums\Workspace\WorkspaceMembershipRole::Staff);

        return $user;
    }

    private function lead(): Contacts
    {
        $group = ContactGroups::create(['customer_id' => $this->business->customer_id, 'business_id' => $this->business->id, 'name' => 'Leads', 'status' => true]);
        $contact = Contacts::create([
            'customer_id' => $this->business->customer_id, 'business_id' => $this->business->id, 'group_id' => $group->id,
            'phone' => ltrim(self::LEAD, '+'), 'status' => Contacts::STATUS_SUBSCRIBE,
        ]);

        foreach (['FIRST_NAME' => 'Lena', 'LAST_NAME' => 'Lead', 'EMAIL' => 'lena.lead@example.test'] as $tag => $value) {
            $field = ContactGroupFields::create(['contact_group_id' => $group->id, 'tag' => $tag, 'label' => $tag, 'type' => 'text', 'visible' => true, 'required' => false]);
            ContactsCustomField::create(['contact_id' => $contact->id, 'field_id' => $field->id, 'value' => $value]);
        }

        $values = app(CustomFieldValueService::class);
        $definitions = app(CustomFieldDefinitionManager::class);
        $values->set($this->business, $contact, $definitions->create($this->business, 'Event Date', 'date'), '2027-06-14');
        $values->set($this->business, $contact, $definitions->create($this->business, 'Event Type', 'select', ['Wedding', 'Corporate']), 'Wedding');

        return $contact->fresh();
    }

    private function publish(array $staffAlert, string $message = 'A new lead just came in.'): void
    {
        [$this->workflow] = $this->publishWorkflow($this->business, [[
            'key' => (string) \Illuminate\Support\Str::uuid(),
            'type' => 'internal_notification',
            'config' => ['message' => $message, 'staff_alert' => $staffAlert],
        ], $this->endStep()], \App\Enums\Automation\Workflow\WorkflowTriggerType::FormSubmitted);
    }

    private function submit(): void
    {
        $enrollment = app(EnrollmentService::class)->enroll($this->workflow, $this->lead, (string) $this->lead->id);
        app(WorkflowAdvancer::class)->advance($enrollment);
        $this->enrollment = $enrollment->fresh();
    }

    private $enrollment;

    /** @return list<\Symfony\Component\Mime\Email> */
    private function sentEmails(): array
    {
        return array_map(
            fn ($sent) => $sent->getOriginalMessage(),
            Mail::mailer('array')->getSymfonyTransport()->messages()->all(),
        );
    }

    private function inApp(User $user): int
    {
        return DB::table('platform_database_notifications')->where('notifiable_id', $user->id)->count();
    }

    private function delivery(User $user, string $channel): ?object
    {
        return DB::table('automation_staff_alert_deliveries')->where(['user_id' => $user->id, 'channel' => $channel])->first();
    }

    public function test_acceptance_alert_goes_from_the_platform_number_and_system_mailer_to_only_the_selected_staff(): void
    {
        app(PlatformStaffAlertSender::class)->select($this->platformOwner->id, $this->platformNumber->id);
        $this->publish(['recipients' => [$this->staff->id, $this->staffNoMobile->id], 'channels' => ['in_app', 'email', 'sms']]);

        $this->submit();

        // SMS: exactly one, from the Platform Owner's SELECTED number (not their primary, not the Growth business's) to the staff member's own mobile.
        $sms = $this->fakeAdapter->sentRequests;
        $this->assertCount(1, $sms);
        $this->assertSame(self::PLATFORM_SELECTED, $sms[0]->fromNumber);
        $this->assertSame(self::STAFF_SELECTED, $sms[0]->toNumber);
        $this->assertNotSame(self::GROWTH_BUSINESS, $sms[0]->fromNumber);
        $this->assertStringContainsString('Business: Acme Events', $sms[0]->body);
        $this->assertStringContainsString('Lead: Lena Lead', $sms[0]->body);
        $this->assertStringContainsString('Phone: ' . self::LEAD, $sms[0]->body);
        $this->assertStringContainsString('Email: lena.lead@example.test', $sms[0]->body);
        $this->assertStringContainsString('Event date: 14 Jun 2027', $sms[0]->body);
        $this->assertStringContainsString('Event type: Wedding', $sms[0]->body);

        // Email: from the SAME sender verification email uses, to each selected staff member's own address — and nobody else.
        $emails = $this->sentEmails();
        $this->assertCount(2, $emails);
        $to = array_map(fn ($m) => $m->getTo()[0]->getAddress(), $emails);
        sort($to);
        $this->assertSame(['nomobile@staff.example.test', 'selected@staff.example.test'], $to);
        $verification = (new BrandedVerifyEmail())->toMail($this->staff);
        foreach ($emails as $email) {
            $this->assertSame('system@motiongrove.test', $email->getFrom()[0]->getAddress());
            $this->assertSame('MotionGrove System', $email->getFrom()[0]->getName());
            $this->assertSame($verification->from[0], $email->getFrom()[0]->getAddress());
            $this->assertSame($verification->from[1], $email->getFrom()[0]->getName());
            // The lead's phone and email are in the body only.
            $this->assertStringNotContainsString(self::LEAD, $email->getSubject());
            $this->assertStringNotContainsString('lena.lead@example.test', $email->getSubject());
            $this->assertStringContainsString('lena.lead@example.test', $email->getHtmlBody());
        }

        // In-app: selected staff only; the unselected member receives nothing on any channel.
        $this->assertSame(1, $this->inApp($this->staff));
        $this->assertSame(1, $this->inApp($this->staffNoMobile));
        $this->assertSame(0, $this->inApp($this->staffUnselected));
        $this->assertNull($this->delivery($this->staffUnselected, 'sms'));
        $this->assertNotContains(self::STAFF_UNSELECTED, array_map(fn ($r) => $r->toNumber, $sms));

        // The lead receives neither alert: no email to them, no text to their number, nothing recorded for them.
        $this->assertNotContains('lena.lead@example.test', $to);
        $this->assertNotContains(self::LEAD, array_map(fn ($r) => $r->toNumber, $sms));
        $this->assertSame(2, DB::table('automation_staff_alert_deliveries')->where('channel', 'email')->count());
        $this->assertSame(0, DB::table('platform_database_notifications')->where('notifiable_type', Contacts::class)->count());

        // Per recipient and channel.
        $this->assertSame('sent', $this->delivery($this->staff, 'sms')->status);
        $this->assertSame('failed', $this->delivery($this->staffNoMobile, 'sms')->status);
        $this->assertSame('missing_mobile', $this->delivery($this->staffNoMobile, 'sms')->reason);
        $this->assertSame('sent', $this->delivery($this->staffNoMobile, 'email')->status);
    }

    public function test_a_missing_platform_number_records_the_sms_failure_and_still_delivers_email_and_in_app(): void
    {
        // No number was ever selected. The Growth business's own number must NOT be substituted.
        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['in_app', 'email', 'sms']]);

        $this->submit();

        $this->assertSame(\App\Enums\Automation\Workflow\EnrollmentStatus::Completed, $this->enrollment->status);
        $this->assertCount(0, $this->fakeAdapter->sentRequests);
        $this->assertSame('failed', $this->delivery($this->staff, 'sms')->status);
        $this->assertSame('platform_sms_unavailable', $this->delivery($this->staff, 'sms')->reason);
        $this->assertSame('sent', $this->delivery($this->staff, 'email')->status);
        $this->assertSame('sent', $this->delivery($this->staff, 'in_app')->status);
        $this->assertCount(1, $this->sentEmails());
        $this->assertSame(1, $this->inApp($this->staff));
    }

    public function test_an_unavailable_selected_number_is_treated_as_missing(): void
    {
        app(PlatformStaffAlertSender::class)->select($this->platformOwner->id, $this->platformNumber->id);
        DB::table('business_messaging_numbers')->where('id', $this->platformNumber->id)->update(['status' => \App\Enums\Messaging\BusinessMessagingNumberStatus::Suspended->value]);
        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['email', 'sms']]);

        $this->submit();

        $this->assertCount(0, $this->fakeAdapter->sentRequests);
        $this->assertSame('platform_sms_unavailable', $this->delivery($this->staff, 'sms')->reason);
        $this->assertSame('sent', $this->delivery($this->staff, 'email')->status);
    }

    public function test_an_sms_retry_never_duplicates_a_delivered_email_or_in_app_alert(): void
    {
        app(PlatformStaffAlertSender::class)->select($this->platformOwner->id, $this->platformNumber->id);
        $this->fakeAdapter->rejections['*'] = ProviderErrorCategory::Unknown;
        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['in_app', 'email', 'sms']]);

        $this->submit();

        $this->assertSame('failed', $this->delivery($this->staff, 'sms')->status);
        $this->assertCount(1, $this->sentEmails());

        // Retry the same step: the provider now accepts.
        $this->fakeAdapter->rejections = [];
        $node = AutomationWorkflowNode::query()->where('node_type', WorkflowNodeType::InternalNotification->value)->firstOrFail();
        $totals = app(StaffAlertDispatcher::class)->deliver(
            $node, $this->enrollment, $this->business, $this->lead, 'A new lead just came in.',
            [$this->staff->id => $this->staff], [$this->staff->id], ['in_app', 'email', 'sms'],
        );

        $this->assertSame(['sent' => 1, 'failed' => 0], $totals);
        $this->assertCount(1, $this->sentEmails());
        $this->assertSame(1, $this->inApp($this->staff));
        $this->assertCount(2, $this->fakeAdapter->sentRequests); // the failed attempt and the retry — SMS only
        $this->assertSame('sent', $this->delivery($this->staff, 'sms')->status);
        $this->assertSame(2, (int) $this->delivery($this->staff, 'sms')->attempts);
        $this->assertSame(1, (int) $this->delivery($this->staff, 'email')->attempts);
    }

    public function test_empty_lead_fields_are_omitted(): void
    {
        app(PlatformStaffAlertSender::class)->select($this->platformOwner->id, $this->platformNumber->id);
        ContactsCustomField::query()->whereIn('contact_id', [$this->lead->id])->whereHas('field', fn ($q) => $q->where('tag', 'EMAIL'))->delete();
        DB::table('custom_field_values')->where('contact_id', $this->lead->id)->delete();
        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['sms']]);

        $this->submit();

        $body = $this->fakeAdapter->sentRequests[0]->body;
        $this->assertStringContainsString('Lead: Lena Lead', $body);
        $this->assertStringNotContainsString('Email:', $body);
        $this->assertStringNotContainsString('Event date:', $body);
        $this->assertStringNotContainsString('Event type:', $body);
    }

    public function test_only_the_platform_owner_can_change_the_number_and_only_to_one_of_their_own(): void
    {
        $sender = app(PlatformStaffAlertSender::class);

        try {
            $sender->select($this->staff->id, $this->platformNumber->id);
            $this->fail('A non-administrator changed the platform SMS number.');
        } catch (AuthorizationException) {
            $this->assertNull($sender->selectedNumberId());
        }

        // A number that belongs to a business's own identity is not the Platform Owner's.
        $growthNumber = BusinessMessagingNumber::query()->where('phone_number', self::GROWTH_BUSINESS)->firstOrFail();

        $this->expectException(ValidationException::class);
        $sender->select($this->platformOwner->id, $growthNumber->id);
    }

    public function test_a_step_without_staff_alert_keeps_the_original_behaviour_and_validation_rejects_bad_choices(): void
    {
        $registry = app(NodeTypeRegistry::class);

        $this->assertSame([], $registry->validateConfig(WorkflowNodeType::InternalNotification, ['message' => 'Hi']));
        $this->assertSame([], $registry->validateConfig(WorkflowNodeType::InternalNotification, ['message' => 'Hi', 'staff_alert' => ['recipients' => [3], 'channels' => ['sms', 'email', 'in_app']]]));
        $this->assertNotSame([], $registry->validateConfig(WorkflowNodeType::InternalNotification, ['message' => 'Hi', 'staff_alert' => ['recipients' => [], 'channels' => ['sms']]]));
        $this->assertNotSame([], $registry->validateConfig(WorkflowNodeType::InternalNotification, ['message' => 'Hi', 'staff_alert' => ['recipients' => [3], 'channels' => ['pigeon']]]));
    }

    /** A Photo Booth agency account, entirely separate from the Platform Owner and from the Growth business. */
    private function photoBoothAgency(): \App\Models\Workspace
    {
        $customer = $this->createCustomer();
        $business = $this->createBusinessWithWorkspace($customer, $this->businessAttributes(['name' => 'Photo Booth Agency']));
        DB::table('businesses')->where('id', $business->id)->update(['status' => \App\Enums\Business\BusinessStatus::Active->value]);

        return \App\Models\Workspace::findOrFail($business->workspace_id);
    }

    public function test_the_photo_booth_agency_number_is_selected_by_the_platform_owner_and_sent_through_its_existing_connection(): void
    {
        $this->fakeTelnyx();
        $agency = $this->photoBoothAgency();
        $channel = $this->byoChannel($agency, ['sender' => '18444023171', 'key' => 'photo-booth-key']);
        $sender = app(PlatformStaffAlertSender::class);

        // Not the Platform Owner: refused, nothing saved. The Growth owner and staff cannot change it either.
        foreach ([$this->staff, User::findOrFail($this->business->customer_id)] as $notOwner) {
            try {
                $sender->select($notOwner->id, $channel->id, 'byo');
                $this->fail('A non-administrator changed the platform SMS sender.');
            } catch (AuthorizationException) {
                $this->assertNull($sender->selectedByo());
            }
        }

        $sender->select($this->platformOwner->id, $channel->id, 'byo');

        // Saved against the owning connection and the number; no credential is copied.
        $saved = $sender->selectedByo();
        $this->assertSame([$channel->id, $channel->sending_server_id, '+18444023171'], [$saved['channel_id'], $saved['sending_server_id'], $saved['number']]);
        $this->assertStringNotContainsString('photo-booth-key', (string) DB::table('app_config')->where('setting', PlatformStaffAlertSender::BYO_SETTING)->value('value'));
        $this->assertNull($sender->selectedNumberId());

        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['email', 'sms']]);
        $this->submit();

        // SMS: FROM +18444023171 through the Photo Booth agency's Telnyx connection, TO the Growth staff member's phone.
        $requests = Http::recorded(fn ($r) => str_ends_with($r->url(), '/v2/messages'))->map(fn ($pair) => $pair[0])->values()->all();
        $this->assertCount(1, $requests);
        $this->assertSame('+18444023171', $requests[0]['from']);
        $this->assertSame(self::STAFF_SELECTED, $requests[0]['to']);
        $this->assertTrue($requests[0]->hasHeader('Authorization', 'Bearer photo-booth-key'));
        $this->assertSame(1, DB::table('business_messaging_operations')->where('agency_prospecting_channel_id', $channel->id)->count());
        $this->assertCount(0, $this->fakeAdapter->sentRequests); // not the managed path, not the Growth business's number
        $this->assertSame('sent', $this->delivery($this->staff, 'sms')->status);

        // Email: to that staff member, from the verification-email sender.
        $emails = $this->sentEmails();
        $this->assertCount(1, $emails);
        $this->assertSame('selected@staff.example.test', $emails[0]->getTo()[0]->getAddress());
        $this->assertSame('system@motiongrove.test', $emails[0]->getFrom()[0]->getAddress());
        $this->assertSame('MotionGrove System', $emails[0]->getFrom()[0]->getName());

        // The permission is limited to staff alerts: the agency's own default sender is untouched.
        $this->assertFalse((bool) $channel->fresh()->is_default_sender);

        // Choosing a managed number afterwards clears the BYO choice: exactly one sender at a time.
        $sender->select($this->platformOwner->id, $this->platformNumber->id);
        $this->assertNull($sender->selectedByo());
    }

    public function test_with_several_agency_connections_the_chosen_connection_and_number_is_used_even_when_another_is_the_default(): void
    {
        $this->fakeTelnyx();
        $agency = $this->photoBoothAgency();
        // Two eligible active connections of the same agency: a DIFFERENT Telnyx account is the agency's default sender.
        $default = $this->byoChannel($agency, ['sender' => '18444029999', 'key' => 'default-account-key', 'default' => true]);
        $chosen = $this->byoChannel($agency, ['sender' => '18444023171', 'key' => 'chosen-account-key', 'default' => false]);
        $sender = app(PlatformStaffAlertSender::class);

        // Both are offered; the Platform Owner explicitly picks the +18444023171 one.
        $offered = array_map(fn ($c) => (int) $c->id, $sender->byoOptions());
        $this->assertContains((int) $default->id, $offered);
        $this->assertContains((int) $chosen->id, $offered);
        $sender->select($this->platformOwner->id, $chosen->id, 'byo');
        $this->assertSame((int) $chosen->id, $sender->selectedByo()['channel_id']);
        $this->assertSame('+18444023171', $sender->selectedByo()['number']);

        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['sms']]);
        $this->submit();

        $requests = Http::recorded(fn ($r) => str_ends_with($r->url(), '/v2/messages'))->map(fn ($pair) => $pair[0])->values()->all();
        $this->assertCount(1, $requests);
        $this->assertSame('+18444023171', $requests[0]['from']);
        $this->assertSame(self::STAFF_SELECTED, $requests[0]['to']);
        $this->assertTrue($requests[0]->hasHeader('Authorization', 'Bearer chosen-account-key'));
        $this->assertFalse($requests[0]->hasHeader('Authorization', 'Bearer default-account-key'));
        $this->assertSame([(int) $chosen->id], DB::table('business_messaging_operations')->pluck('agency_prospecting_channel_id')->map(fn ($i) => (int) $i)->all());

        // Choosing the OTHER connection explicitly switches to it; the default flag itself decides nothing.
        $sender->select($this->platformOwner->id, $default->id, 'byo');
        $this->assertSame('+18444029999', $sender->selectedByo()['number']);
    }

    /** The persisted step run of the Notify-your-team step: [status, safe_result_summary, safe_error_summary]. */
    private function stepRun(): array
    {
        $row = DB::table('automation_step_runs as r')
            ->join('automation_workflow_nodes as n', 'n.id', '=', 'r.node_id')
            ->where('n.node_type', WorkflowNodeType::InternalNotification->value)
            ->orderByDesc('r.id')
            ->first(['r.status', 'r.safe_result_summary', 'r.safe_error_summary']);

        return [$row->status, $row->safe_result_summary, $row->safe_error_summary];
    }

    /** Photo Booth's +18444023171 chosen, then made unavailable (the connection is renumbered). Returns the channel. */
    private function chosenButUnavailablePhotoBoothSender(): \App\Models\AgencyProspectingChannel
    {
        $this->fakeTelnyx();
        $channel = $this->byoChannel($this->photoBoothAgency(), ['sender' => '18444023171', 'key' => 'photo-booth-key']);
        app(PlatformStaffAlertSender::class)->select($this->platformOwner->id, $channel->id, 'byo');
        $channel->forceFill(['sender_number' => '18444029999'])->save();

        return $channel;
    }

    public function test_sms_only_with_the_photo_booth_sender_unavailable_makes_the_step_fail_with_the_reason(): void
    {
        $this->chosenButUnavailablePhotoBoothSender();
        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['sms']]);

        $this->submit();

        [$status, $result, $error] = $this->stepRun();
        $this->assertSame('failed', $status);
        $this->assertNull($result);
        $this->assertStringContainsString('Delivery failed', $error);
        $this->assertStringContainsString('SMS 1 failed (platform_sms_unavailable)', $error);
        $this->assertCount(0, Http::recorded(fn ($r) => str_ends_with($r->url(), '/v2/messages')));
        $this->assertCount(0, $this->fakeAdapter->sentRequests);
    }

    public function test_email_delivered_but_sms_failed_is_a_partial_delivery_naming_the_failed_channel_and_a_retry_sends_only_that_channel(): void
    {
        $channel = $this->chosenButUnavailablePhotoBoothSender();
        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['in_app', 'email', 'sms']]);

        $this->submit();

        [$status, $result] = $this->stepRun();
        $this->assertSame('succeeded', $status); // the journey continues; the summary says what happened
        $this->assertStringContainsString('Partial delivery', $result);
        $this->assertStringContainsString('Email 1 sent', $result);
        $this->assertStringContainsString('SMS 1 failed (platform_sms_unavailable)', $result);
        $this->assertStringNotContainsString('Email 1 failed', $result);
        $this->assertCount(1, $this->sentEmails());

        // The sender becomes available again; retrying the step through the executor sends ONLY the failed SMS.
        $channel->forceFill(['sender_number' => '18444023171'])->save();
        $node = AutomationWorkflowNode::query()->where('node_type', WorkflowNodeType::InternalNotification->value)->firstOrFail();
        $outcome = app(\App\Library\Automation\Workflow\Executors\InternalNotificationNodeExecutor::class)
            ->execute($node, $this->enrollment, $this->business, $this->lead);

        $this->assertSame(\App\Enums\Automation\Workflow\StepRunStatus::Succeeded, $outcome->status);
        $this->assertStringStartsWith('Delivered', (string) $outcome->safeResultSummary);
        $this->assertStringContainsString('SMS 1 sent', (string) $outcome->safeResultSummary);
        $texts = Http::recorded(fn ($r) => str_ends_with($r->url(), '/v2/messages'))->map(fn ($pair) => $pair[0])->values()->all();
        $this->assertCount(1, $texts);
        $this->assertSame('+18444023171', $texts[0]['from']);
        $this->assertSame(self::STAFF_SELECTED, $texts[0]['to']);
        $this->assertCount(1, $this->sentEmails());               // not duplicated
        $this->assertSame(1, $this->inApp($this->staff));          // not duplicated
        $this->assertSame(['sent', 2], [$this->delivery($this->staff, 'sms')->status, (int) $this->delivery($this->staff, 'sms')->attempts]);
        $this->assertSame(1, (int) $this->delivery($this->staff, 'email')->attempts);
    }

    /** @return list<string> the measured quantity of every staff-alert transport measurement, in order */
    private function measuredSegments(): array
    {
        return \App\Models\BusinessUsageMeasurement::query()
            ->where('idempotency_key', 'like', 'staffalert:%')->orderBy('id')->pluck('quantity')
            ->map(fn ($q) => (string) (int) $q)->all();
    }

    private const LONG_NOTE = 'Please call the lead back about the wedding quote today. The couple want a photo booth with a guest book, a backdrop and props, '
        . 'and an extended four hour package, and need an answer before Friday.';

    public function test_a_multipart_staff_alert_is_measured_by_its_final_segment_count_on_the_managed_path(): void
    {
        app(PlatformStaffAlertSender::class)->select($this->platformOwner->id, $this->platformNumber->id);
        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['sms']], self::LONG_NOTE);

        $this->submit();

        $body = $this->fakeAdapter->sentRequests[0]->body;
        $expected = (int) (new \App\Library\SMSCounter())->count($body)->messages;
        $this->assertGreaterThan(1, $expected);                 // the final rendered body (lead details + note) is multipart
        $this->assertSame([(string) $expected], $this->measuredSegments());   // and that is what is measured/billed, not a hardcoded 1
    }

    public function test_a_multipart_staff_alert_is_measured_by_its_final_segment_count_on_the_byo_path(): void
    {
        $this->fakeTelnyx();
        $channel = $this->byoChannel($this->photoBoothAgency(), ['sender' => '18444023171', 'key' => 'photo-booth-key']);
        app(PlatformStaffAlertSender::class)->select($this->platformOwner->id, $channel->id, 'byo');
        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['sms']], self::LONG_NOTE);

        $this->submit();

        $requests = Http::recorded(fn ($r) => str_ends_with($r->url(), '/v2/messages'))->map(fn ($pair) => $pair[0])->values()->all();
        $this->assertCount(1, $requests);
        $expected = (int) (new \App\Library\SMSCounter())->count((string) $requests[0]['text'])->messages;
        $this->assertGreaterThan(1, $expected);
        $this->assertSame([(string) $expected], $this->measuredSegments());
    }

    public function test_an_in_app_staff_alert_appears_in_the_bell_of_only_the_selected_recipient_for_the_correct_business(): void
    {
        $this->publish(['recipients' => [$this->staff->id, $this->staffNoMobile->id], 'channels' => ['in_app']]);
        $this->submit();
        $reader = app(\App\Library\Automation\Workflow\Runtime\StaffAlertActivityReader::class);

        $items = $reader->unreadFor($this->staff);
        $this->assertCount(1, $items);
        $this->assertSame('Acme Events', $items[0]->businessName);
        $this->assertStringContainsString('Lead: Lena Lead', $items[0]->message);
        $this->assertSame(
            route('customer.workspaces.businesses.staff-alerts.show', [$this->business->workspace->uid, $this->business->uid, $items[0]->notificationId]),
            $items[0]->url,
        );

        // Not the unselected member, not the Platform Owner, and not a user from another business even if a row exists for them.
        $this->assertCount(0, $reader->unreadFor($this->staffUnselected));
        $this->assertCount(0, $reader->unreadFor($this->platformOwner));
        $stranger = User::findOrFail($this->createCustomer()->user_id);
        \Illuminate\Support\Facades\Notification::sendNow($stranger, new \App\Notifications\WorkflowStaffAlertNotification('database', 'Acme Events', 'Lead: leaked', (int) $this->business->id, (int) $this->workflow->id));
        $this->assertCount(0, $reader->unreadFor($stranger));

        // The shared bell renders it, labelled with the business, with an unread count.
        $this->actingAs($this->staff);
        $html = \Illuminate\Support\Facades\Blade::render('<x-topbar-notifications />');
        $this->assertStringContainsString('data-role="staff-alert"', $html);
        $this->assertStringContainsString('Acme Events', $html);
        $this->assertStringContainsString('data-count="1"', $html);

        // Access removed after delivery: the row stops surfacing (re-authorized on every read).
        \App\Models\WorkspaceMembership::where('user_id', $this->staffNoMobile->id)->update(['is_active' => false]);
        $this->assertCount(0, app(\App\Library\Automation\Workflow\Runtime\StaffAlertActivityReader::class)->unreadFor($this->staffNoMobile->fresh()));
    }

    private function savedAlertFor(User $user): string
    {
        return (string) DB::table('platform_database_notifications')->where('notifiable_id', $user->id)->value('id');
    }

    private function alertUrl(string $id): string
    {
        return route('customer.workspaces.businesses.staff-alerts.show', [$this->business->workspace->uid, $this->business->uid, $id]);
    }

    private function viewAs(User $user)
    {
        $this->actingAs($user);

        return $this->withSession(['permissions' => collect(['access_backend'])]);
    }

    public function test_the_bell_preview_opens_the_complete_saved_alert_for_its_recipient_only(): void
    {
        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['in_app']], self::LONG_NOTE);
        $this->submit();
        $id = $this->savedAlertFor($this->staff);

        // The preview stays short...
        $this->actingAs($this->staff);
        $bell = \Illuminate\Support\Facades\Blade::render('<x-topbar-notifications />');
        $this->assertStringContainsString('data-role="staff-alert"', $bell);
        $this->assertStringContainsString($this->alertUrl($id), $bell);
        $this->assertStringNotContainsString('Event type: Wedding', $bell);

        // ...and clicking it shows everything that was saved, including the lead details past character 60.
        $page = $this->viewAs($this->staff)->get($this->alertUrl($id));
        $page->assertOk()->assertSee('Event type: Wedding', false)->assertSee('Event date: 14 Jun 2027', false)
            ->assertSee('Email: lena.lead@example.test', false)->assertSee('Phone: ' . self::LEAD, false)->assertSee('Business: Acme Events', false);
        $this->assertGreaterThan(60, mb_strpos((string) $page->getContent(), 'Event type: Wedding') - mb_strpos((string) $page->getContent(), 'Please call'));
        $this->assertCount(0, app(\App\Library\Automation\Workflow\Runtime\StaffAlertActivityReader::class)->unreadFor($this->staff)); // opened = read

        // Another member of the same business, the Platform Owner, and an outsider cannot read it with the saved link.
        $stranger = User::findOrFail($this->createCustomer()->user_id);
        foreach ([$this->staffUnselected, $this->platformOwner, $stranger] as $other) {
            $this->viewAs($other)->get($this->alertUrl($id))->assertNotFound();
        }
    }

    public function test_a_location_pinned_alert_disappears_and_its_saved_link_reveals_nothing_once_the_recipient_loses_that_location(): void
    {
        $location = \App\Models\BusinessLocation::create(['business_id' => $this->business->id, 'name' => 'Downtown', 'service_mode' => 'storefront', 'country_code' => 'US']);
        $members = app(\App\Repositories\Contracts\WorkspaceMembershipLocationRepository::class);
        foreach ([$this->staff, $this->staffNoMobile] as $user) {
            $membership = \App\Models\WorkspaceMembership::where('user_id', $user->id)->firstOrFail();
            $membership->forceFill(['location_access_scope' => \App\Enums\Workspace\LocationAccessScope::Selected])->save();
            $members->assign($membership, $location);
        }
        $this->publish(['recipients' => [$this->staff->id, $this->staffNoMobile->id], 'channels' => ['in_app']]);
        $enrollment = app(EnrollmentService::class)->enroll($this->workflow, $this->lead, (string) $this->lead->id);
        DB::table('automation_enrollments')->where('id', $enrollment->getKey())->update(['business_location_id' => $location->id]);
        app(WorkflowAdvancer::class)->advance($enrollment->fresh());

        $saved = $this->savedAlertFor($this->staffNoMobile);
        $kept = $this->savedAlertFor($this->staff);
        $this->assertSame($location->id, (int) json_decode((string) DB::table('platform_database_notifications')->where('id', $saved)->value('data'), true)['business_location_id']);

        // Business access is kept, the originating location is revoked.
        $revoked = \App\Models\WorkspaceMembership::where('user_id', $this->staffNoMobile->id)->firstOrFail();
        DB::table('workspace_membership_locations')->where('workspace_membership_id', $revoked->id)->delete();
        app(\App\Library\Support\RequestScopedCache::class)->flush(); // each real request starts with an empty request cache
        $this->assertTrue(app(\App\Library\Workspace\WorkspaceManager::class)->userCanAccessBusiness($this->staffNoMobile->id, $this->business));

        $reader = app(\App\Library\Automation\Workflow\Runtime\StaffAlertActivityReader::class);
        $this->assertCount(0, $reader->unreadFor($this->staffNoMobile));
        $this->actingAs($this->staffNoMobile);
        $bell = \Illuminate\Support\Facades\Blade::render('<x-topbar-notifications />');
        $this->assertStringNotContainsString('data-role="staff-alert"', $bell);
        $this->assertStringNotContainsString('Lead: Lena Lead', $bell);
        $page = $this->viewAs($this->staffNoMobile)->get($this->alertUrl($saved));
        $page->assertNotFound();
        $this->assertStringNotContainsString('Lena', (string) $page->getContent());
        $this->assertStringNotContainsString('lena.lead@example.test', (string) $page->getContent());

        // The recipient who still has the location keeps the alert, in the bell and in full.
        $this->assertCount(1, $reader->unreadFor($this->staff));
        $this->viewAs($this->staff)->get($this->alertUrl($kept))->assertOk()->assertSee('Lead: Lena Lead', false);
    }

    public function test_a_business_wide_alert_needs_business_access_only(): void
    {
        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['in_app']]);
        $this->submit();

        $this->assertNull(json_decode((string) DB::table('platform_database_notifications')->value('data'), true)['business_location_id']);
        $this->assertCount(1, app(\App\Library\Automation\Workflow\Runtime\StaffAlertActivityReader::class)->unreadFor($this->staff));
    }

    public function test_an_unavailable_agency_number_fails_the_sms_records_it_continues_with_email_and_never_substitutes(): void
    {
        $this->fakeTelnyx();
        $agency = $this->photoBoothAgency();
        $channel = $this->byoChannel($agency, ['sender' => '18444023171']);
        app(PlatformStaffAlertSender::class)->select($this->platformOwner->id, $channel->id, 'byo');

        // The number is repointed to another number after it was chosen: the saved connection+number no longer match.
        $channel->forceFill(['sender_number' => '18444029999'])->save();
        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['email', 'sms']]);

        $this->submit();

        $this->assertCount(0, Http::recorded(fn ($r) => str_ends_with($r->url(), '/v2/messages')));
        $this->assertCount(0, $this->fakeAdapter->sentRequests);
        $this->assertSame('platform_sms_unavailable', $this->delivery($this->staff, 'sms')->reason);
        $this->assertSame('sent', $this->delivery($this->staff, 'email')->status);
    }

    public function test_a_chosen_agency_connection_that_is_not_ready_fails_the_sms_without_substituting_any_other_sender(): void
    {
        $this->fakeTelnyx();
        $channel = $this->byoChannel($this->photoBoothAgency(), ['sender' => '18444023171', 'verified' => null]);
        app(PlatformStaffAlertSender::class)->select($this->platformOwner->id, $channel->id, 'byo');
        $this->publish(['recipients' => [$this->staff->id], 'channels' => ['email', 'sms']]);

        $this->submit();

        $this->assertCount(0, Http::recorded(fn ($r) => str_ends_with($r->url(), '/v2/messages')));
        $this->assertCount(0, $this->fakeAdapter->sentRequests);
        $this->assertSame('platform_sms_unavailable', $this->delivery($this->staff, 'sms')->reason);
        $this->assertSame('sent', $this->delivery($this->staff, 'email')->status);
    }
}
