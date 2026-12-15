<?php

namespace Tests\Feature\Automations\Workflow\Http;

use App\Models\AutomationWorkflow;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Automations\Workflow\Http\Support\CallsWorkflowRoutes;
use Tests\Feature\V1Acceptance\LeadLifecycle\LeadLifecycleTestCase;

/**
 * The "Notify your team" step editor is served by the existing builder page: the real form partial, and a staff roster
 * the editor renders its recipient rows from. No new route and no new notification system — the saved step is unchanged.
 */
class NotifyTeamEditorPageTest extends LeadLifecycleTestCase
{
    use RefreshDatabase;
    use CallsWorkflowRoutes;

    public function test_the_builder_page_serves_the_redesigned_editor_and_a_roster_with_roles_and_the_add_number_surface(): void
    {
        $staff = $this->staffMember('Selected', '');

        $this->actAsOwner();
        $this->withSession(['permissions' => collect(['access_backend', 'automations'])]);
        $created = $this->callJson('POST', $this->routeUrl('store', $this->workspace, $this->business), ['name' => 'Alert my team', 'trigger_type' => 'form_submitted'])->assertCreated();
        $workflow = AutomationWorkflow::query()->where('uid', $created->json('workflow.uid'))->firstOrFail();

        $draft = $this->callJson('GET', $this->routeUrl('draft.show', $this->workspace, $this->business, $workflow))->assertOk()->json();
        $definition = $draft['definition'];
        $definition['root']['config'] = array_merge($definition['root']['config'], ['form_id' => (int) $this->form->id]);
        $alert = ['recipients' => [(int) $staff->id], 'channels' => ['in_app', 'email', 'sms']];
        $definition['root']['next'] = [[
            'key' => (string) Str::uuid(),
            'type' => 'internal_notification',
            'config' => ['message' => 'Call {{contact.first_name}} back.', 'staff_alert' => $alert],
        ], ['key' => (string) Str::uuid(), 'type' => 'end', 'config' => []]];
        $this->callJson('PUT', $this->routeUrl('draft.autosave', $this->workspace, $this->business, $workflow), ['definition' => $definition, 'definition_revision' => $draft['revision']])->assertOk();

        $page = $this->get($this->routeUrl('show', $this->workspace, $this->business, $workflow))->assertOk()->getContent();

        // The editor surface, the channel cards, the recipient list and the preview are all in the served template.
        foreach (['wf-notify-text', 'wf-notify-preview', 'wf-staff-list', 'wf-staff-channel', 'data-merge-insert="{{contact.first_name}}"'] as $needle) {
            $this->assertStringContainsString($needle, $page, $needle);
        }

        // Roster: who, in what role, whether each channel can reach them, and where a mobile number is added.
        preg_match('#<script type="application/json" id="wf-builder-data">(.*?)</script>#s', $page, $match);
        $data = json_decode(html_entity_decode($match[1]), true);
        $roster = collect($data['catalogs']['staff'])->keyBy('id');

        // The default-path preview names the workflow exactly as the original notification does.
        $this->assertSame('Alert my team', $data['catalogs']['workflowName']);

        $owner = $roster->first(fn (array $row) => $row['role'] === 'Owner');
        $this->assertNotNull($owner, 'the business owner is offered, labelled Owner');
        $this->assertSame(route('user.account'), $owner['add_number_url'] ?? null, 'a person can add their own number');
        $this->assertTrue($owner['is_self']);

        $member = $roster[(int) $staff->id];
        $this->assertSame('Staff', $member['role']);
        $this->assertFalse($member['has_mobile']);
        $this->assertTrue($member['has_email']);
        $this->assertFalse($member['is_self']);
        $this->assertNull($member['add_number_url'], "nobody can add another person's number here");

        // The saved step is exactly what was saved: the page does not rewrite it.
        $saved = $this->callJson('GET', $this->routeUrl('draft.show', $this->workspace, $this->business, $workflow))->assertOk()->json();
        $this->assertEquals($alert, $saved['definition']['root']['next'][0]['config']['staff_alert']);
        $this->assertSame('Call {{contact.first_name}} back.', $saved['definition']['root']['next'][0]['config']['message']);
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
