<?php

namespace Tests\Feature\Automations\Workflow\Actions;

use App\Jobs\Automation\Workflow\AdvanceWorkflowEnrollment;
use App\Library\Messaging\PlatformStaffAlertSender;
use App\Models\AutomationWorkflow;
use App\Models\Customer;
use App\Models\User;
use App\Notifications\Auth\BrandedVerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\AgencyOutreach\Concerns\BuildsAgencyByoChannels;
use Tests\Feature\Automations\Workflow\Http\Support\CallsWorkflowRoutes;
use Tests\Feature\V1Acceptance\LeadLifecycle\LeadLifecycleTestCase;

/**
 * ONE end-to-end path, with only external delivery faked (Telnyx over Http::fake, mail on the array transport):
 *
 *   owner builds a "Notify your team" step through the real workflow save + publish routes
 *   -> the persisted workflow is reloaded
 *   -> a visitor submits the public form
 *   -> the queued workflow job runs
 *   -> the selected staff member is texted from the Platform Owner's chosen Photo Booth agency number and emailed from the
 *      verification-email sender; the lead receives neither alert.
 */
class StaffAlertEndToEndTest extends LeadLifecycleTestCase
{
    use RefreshDatabase;
    use CallsWorkflowRoutes;
    use BuildsAgencyByoChannels;

    private const STAFF_MOBILE = '+14155550301';

    public function test_a_public_form_submission_alerts_the_selected_staff_by_sms_and_email_and_never_the_lead(): void
    {
        config(['mail.default' => 'array', 'mail.from.address' => 'system@motiongrove.test', 'mail.from.name' => 'MotionGrove System']);
        $this->fakeTelnyx();

        // Platform Owner, and the Photo Booth agency (a separate account) with TWO connections, the other being its default.
        $platformOwner = User::create(['first_name' => 'Platform', 'last_name' => 'Owner', 'email' => 'owner' . uniqid() . '@platform.test', 'status' => true, 'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin']);
        $agencyCustomer = $this->createCustomer();
        $agencyBusiness = $this->createBusinessWithWorkspace($agencyCustomer, $this->businessAttributes(['name' => 'Photo Booth Agency']));
        DB::table('businesses')->where('id', $agencyBusiness->id)->update(['status' => \App\Enums\Business\BusinessStatus::Active->value]);
        $agency = \App\Models\Workspace::findOrFail($agencyBusiness->workspace_id);
        $this->byoChannel($agency, ['sender' => '18444020000', 'key' => 'other-connection-key', 'default' => true]);
        $chosen = $this->byoChannel($agency, ['sender' => '18444023171', 'key' => 'photo-booth-key']);
        app(PlatformStaffAlertSender::class)->select($platformOwner->id, $chosen->id, 'byo');

        // The Growth business's staff: one selected, one not.
        $staff = $this->staffMember('Selected', self::STAFF_MOBILE);
        $other = $this->staffMember('Unselected', '+14155550302');

        // 1. The owner builds the step through the REAL routes (create, save draft, publish).
        $this->actAsOwner();
        $this->withSession(['permissions' => collect(['access_backend', 'automations'])]);
        $created = $this->callJson('POST', $this->routeUrl('store', $this->workspace, $this->business), ['name' => 'Alert my team', 'trigger_type' => 'form_submitted'])->assertCreated();
        $workflow = AutomationWorkflow::query()->where('uid', $created->json('workflow.uid'))->firstOrFail();

        $draft = $this->callJson('GET', $this->routeUrl('draft.show', $this->workspace, $this->business, $workflow))->assertOk()->json();
        $definition = $draft['definition'];
        $definition['root']['config'] = array_merge($definition['root']['config'], ['form_id' => (int) $this->form->id]);
        $definition['root']['next'] = [[
            'key' => (string) Str::uuid(),
            'type' => 'internal_notification',
            'config' => ['message' => 'New quote request.', 'staff_alert' => ['recipients' => [(int) $staff->id], 'channels' => ['in_app', 'email', 'sms']]],
        ], $this->endStep()];
        $this->callJson('PUT', $this->routeUrl('draft.autosave', $this->workspace, $this->business, $workflow), ['definition' => $definition, 'definition_revision' => $draft['revision']])->assertOk();
        $this->callJson('POST', $this->routeUrl('publish', $this->workspace, $this->business, $workflow))->assertOk()->assertJsonPath('status', 'published');

        // 2. Reload what was persisted: the published node keeps the selected staff and channels, and the builder offers this business's staff.
        $persisted = DB::table('automation_workflow_nodes')->where('version_id', $workflow->fresh()->published_version_id)->where('node_type', 'internal_notification')->value('config');
        $this->assertEquals(['recipients' => [(int) $staff->id], 'channels' => ['in_app', 'email', 'sms']], json_decode($persisted, true)['staff_alert']);
        $reloaded = $this->callJson('GET', $this->routeUrl('draft.show', $this->workspace, $this->business, $workflow))->assertOk()->json();
        $this->assertSame([(int) $staff->id], $reloaded['definition']['root']['next'][0]['config']['staff_alert']['recipients']);
        $page = $this->get($this->routeUrl('show', $this->workspace, $this->business, $workflow))->assertOk()->getContent();
        preg_match('#<script type="application/json" id="wf-builder-data">(.*?)</script>#s', $page, $match);
        $roster = collect(json_decode(html_entity_decode($match[1]), true)['catalogs']['staff'])->keyBy('id');
        $this->assertTrue($roster[(int) $staff->id]['has_mobile'] && $roster[(int) $staff->id]['has_email']);
        $this->assertTrue($roster->has((int) $other->id));

        // 3. A visitor submits the PUBLIC form; the queued workflow job is dispatched, then processed.
        auth()->logout();
        $this->submitForm($this->formA, [
            'your_name' => 'Ada Lovelace', 'phone' => '+1 (415) 555-1234', 'email' => 'ada@example.test',
            'event_date' => '2027-06-01', 'event_type' => 'Wedding',
        ])->assertRedirect();
        Bus::assertDispatched(AdvanceWorkflowEnrollment::class);
        $this->xAdvanceAll();

        // 4. SMS: FROM the chosen number, through the Photo Booth agency connection, TO the selected staff member's phone, with the details.
        $texts = Http::recorded(fn ($r) => str_ends_with($r->url(), '/v2/messages'))->map(fn ($pair) => $pair[0])->values()->all();
        $this->assertCount(1, $texts);
        $this->assertSame('+18444023171', $texts[0]['from']);
        $this->assertSame(self::STAFF_MOBILE, $texts[0]['to']);
        $this->assertTrue($texts[0]->hasHeader('Authorization', 'Bearer photo-booth-key'));
        $this->assertSame((int) $chosen->id, (int) DB::table('business_messaging_operations')->value('agency_prospecting_channel_id'));

        $details = ['Business: ' . $this->business->name, 'Lead: Ada Lovelace', 'Phone: +14155551234', 'Email: ada@example.test', 'Event date: 1 Jun 2027', 'Event type: Wedding'];
        foreach ($details as $line) {
            $this->assertStringContainsString($line, (string) $texts[0]['text'], $line);
        }

        // 5. Email: to that staff member only, from the live verification-email sender, with the same details.
        $alerts = array_values(array_filter(
            array_map(fn ($sent) => $sent->getOriginalMessage(), Mail::mailer('array')->getSymfonyTransport()->messages()->all()),
            fn ($m) => str_contains((string) $m->getSubject(), 'new lead'),
        ));
        $this->assertCount(1, $alerts);
        $this->assertSame($staff->email, $alerts[0]->getTo()[0]->getAddress());
        $verification = (new BrandedVerifyEmail())->toMail($staff)->from;
        $this->assertSame([$verification[0], $verification[1]], [$alerts[0]->getFrom()[0]->getAddress(), $alerts[0]->getFrom()[0]->getName()]);
        $this->assertSame('system@motiongrove.test', $alerts[0]->getFrom()[0]->getAddress());
        foreach ($details as $line) {
            $this->assertStringContainsString($line, html_entity_decode((string) $alerts[0]->getHtmlBody()), $line);
        }
        $this->assertStringNotContainsString('ada@example.test', (string) $alerts[0]->getSubject());

        // 6. The lead receives neither alert; neither does the unselected staff member.
        $this->assertNotContains('+14155551234', array_map(fn ($r) => $r['to'], $texts));
        $this->assertSame([], array_values(array_filter($alerts, fn ($m) => $m->getTo()[0]->getAddress() === 'ada@example.test')));
        $this->assertSame(0, DB::table('automation_staff_alert_deliveries')->where('user_id', $other->id)->count());
        $this->assertSame(['sent', 'sent', 'sent'], DB::table('automation_staff_alert_deliveries')->where('user_id', $staff->id)->orderBy('channel')->pluck('status')->sort()->values()->all());
    }

    public function test_clearing_the_last_recipient_is_refused_with_a_message_and_the_last_valid_configuration_survives_a_reload(): void
    {
        $staff = $this->staffMember('Selected', self::STAFF_MOBILE);
        $this->actAsOwner();
        $this->withSession(['permissions' => collect(['access_backend', 'automations'])]);
        $created = $this->callJson('POST', $this->routeUrl('store', $this->workspace, $this->business), ['name' => 'Alert my team', 'trigger_type' => 'form_submitted'])->assertCreated();
        $workflow = AutomationWorkflow::query()->where('uid', $created->json('workflow.uid'))->firstOrFail();
        $save = fn (array $definition, int $revision) => $this->callJson('PUT', $this->routeUrl('draft.autosave', $this->workspace, $this->business, $workflow), ['definition' => $definition, 'definition_revision' => $revision]);
        $step = fn (array $config) => ['key' => 'notify-step', 'type' => 'internal_notification', 'config' => ['message' => 'New quote request.'] + $config];

        $draft = $this->callJson('GET', $this->routeUrl('draft.show', $this->workspace, $this->business, $workflow))->assertOk()->json();
        $definition = $draft['definition'];
        $definition['root']['next'] = [$step(['staff_alert' => ['recipients' => [(int) $staff->id], 'channels' => ['email', 'sms']]]), $this->endStep()];
        $valid = $save($definition, $draft['revision'])->assertOk()->json();

        // Clear the last recipient but leave Email and SMS checked, and try to save.
        $definition['root']['next'][0]['config']['staff_alert']['recipients'] = [];
        $save($definition, $valid['revision'])
            ->assertStatus(422)
            ->assertJsonPath('errors.definition.0', 'Select at least one staff member.');

        // Reload: the last valid configuration is exactly what was saved; the revision did not move.
        $reloaded = $this->callJson('GET', $this->routeUrl('draft.show', $this->workspace, $this->business, $workflow))->assertOk()->json();
        $this->assertEquals(['recipients' => [(int) $staff->id], 'channels' => ['email', 'sms']], $reloaded['definition']['root']['next'][0]['config']['staff_alert']);
        $this->assertSame($valid['revision'], $reloaded['revision']);

        // The same wording comes from publish-time validation, and a missing staff_alert is not an error.
        $registry = app(\App\Library\Automation\Workflow\NodeTypeRegistry::class);
        $this->assertSame(['Select at least one staff member.'], $registry->validateConfig(\App\Enums\Automation\Workflow\WorkflowNodeType::InternalNotification, ['message' => 'Hi', 'staff_alert' => ['recipients' => [], 'channels' => ['email']]]));

        // Legacy team-wide in-app notices (no staff_alert) still save and publish.
        $definition['root']['next'][0] = $step([]);
        $save($definition, $valid['revision'])->assertOk();
        $this->callJson('POST', $this->routeUrl('publish', $this->workspace, $this->business, $workflow))->assertOk()->assertJsonPath('status', 'published');
    }

    private function staffMember(string $label, string $mobile): User
    {
        $customer = $this->staffWithFullReach($this->workspace);
        $user = User::findOrFail($customer->user_id);
        $user->forceFill(['first_name' => $label, 'email' => strtolower($label) . '@staff.example.test'])->save();
        Customer::where('user_id', $user->id)->update(['phone' => $mobile]);

        return $user->fresh();
    }
}
