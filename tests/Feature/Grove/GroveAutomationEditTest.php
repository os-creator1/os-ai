<?php

namespace Tests\Feature\Grove;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

class GroveAutomationEditTest extends TestCase
{
    use RefreshDatabase;
    use AssistantTestSupport;

    private $business;

    private $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAssistant();
        config(['grove.api_enabled' => true, 'grove.enabled_modules' => ['*']]);
        [$customer, $this->business, $this->workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Flow Venue', 'Flow Account');
        $this->authenticateAs($customer);
    }

    private function url(string $route, array $extra = []): string
    {
        return route('customer.workspaces.businesses.grove.' . $route, array_merge([$this->workspace->uid, $this->business->uid], $extra));
    }

    private function run_(string $tool, array $args): array
    {
        $prepared = $this->postJson($this->url('actions.prepare'), ['tool' => $tool, 'args' => $args, 'client_request_id' => (string) Str::uuid()]);
        $this->assertSame(201, $prepared->status(), $tool . ': ' . $prepared->getContent());
        $action = $prepared->json('proposal');
        $done = $this->postJson($this->url('actions.confirm', [$action['uid']]), ['confirmation_token' => $action['confirmation_token']]);
        $this->assertSame('completed', $done->json('state'), $tool . ': ' . $done->getContent());

        return $done->json() + ['preview' => $action];
    }

    private function steps(string $name): array
    {
        $workflow = AutomationWorkflow::query()->where('name', $name)->firstOrFail();

        return AutomationWorkflowVersion::query()->where('workflow_id', $workflow->id)->orderByDesc('version_number')->firstOrFail()->definition['root']['next'];
    }

    public function test_steps_are_changed_added_and_copied_in_drafts_only(): void
    {
        $this->run_('build_automation', ['name' => 'Welcome', 'trigger' => 'contact_created', 'steps' => [['type' => 'wait', 'days' => 1], ['type' => 'send_sms', 'message' => 'Hi there']]]);
        $this->run_('set_automation_state', ['name' => 'Welcome', 'state' => 'on']);
        $live = AutomationWorkflow::query()->firstOrFail()->published_version_id;

        $done = $this->run_('edit_automation', ['name' => 'Welcome', 'changes' => [
            ['op' => 'set_wait', 'minutes' => 5],
            ['op' => 'add', 'after' => 2, 'type' => 'wait', 'days' => 1],
            ['op' => 'add', 'after' => 3, 'type' => 'send_email', 'message' => 'Still interested?', 'subject' => 'Following up'],
            ['op' => 'add_condition', 'after' => 3, 'condition' => 'not_replied'],
        ]]);

        $steps = $this->steps('Welcome');
        $flat = json_encode($steps);
        $this->assertSame(5, $steps[0]['config']['amount']);
        $this->assertStringContainsString('replied_since_enrollment', $flat);
        $this->assertStringContainsString('Still interested?', $flat);
        $this->assertStringContainsString('Before', json_encode($done['preview']));
        $this->assertSame($live, AutomationWorkflow::query()->firstOrFail()->published_version_id, 'The live version is untouched.');
        $this->assertSame(1, AutomationWorkflowVersion::query()->findOrFail($live)->definition['root']['next'][0]['config']['amount']);

        $this->run_('duplicate_automation', ['name' => 'Welcome']);
        $copy = AutomationWorkflow::query()->where('name', 'Welcome (copy)')->firstOrFail();
        $this->assertNull($copy->published_version_id);
        $this->assertSame(count($steps), count($this->steps('Welcome (copy)')));
    }

    public function test_previews_show_the_whole_wording_and_what_turning_on_will_run(): void
    {
        $long = 'Our barn has space for two hundred guests, a heated marquee, parking for sixty cars and a licensed bar. Call 303 555 0100 END-OF-MESSAGE';
        $this->run_('build_automation', ['name' => 'Welcome', 'trigger' => 'contact_created', 'steps' => [['type' => 'send_email', 'subject' => 'Hello', 'message' => 'First']]]);
        $this->run_('set_automation_state', ['name' => 'Welcome', 'state' => 'on']);

        $edit = $this->run_('edit_automation', ['name' => 'Welcome', 'changes' => [['op' => 'set_message', 'message' => $long]]]);
        $this->assertStringContainsString('END-OF-MESSAGE', (string) json_encode($edit['preview']));

        $this->run_('set_automation_state', ['name' => 'Welcome', 'state' => 'paused']);
        $on = (string) json_encode($this->run_('set_automation_state', ['name' => 'Welcome', 'state' => 'on'])['preview']);
        $this->assertStringContainsString('UNPUBLISHED CHANGES ARE NOT INCLUDED', $on);
        $this->assertStringContainsString('First', $on);
        $this->assertStringNotContainsString('END-OF-MESSAGE', $on);
    }

    public function test_history_explains_why_nothing_ran(): void
    {
        $this->run_('build_automation', ['name' => 'Welcome', 'trigger' => 'contact_created', 'steps' => [['type' => 'wait', 'days' => 1]]]);
        $group = $this->contactGroup($this->business);
        $this->run_('create_contact', ['phone' => '13035550177', 'first_name' => 'Ada', 'group' => $group->name]);

        $result = $this->postJson($this->url('reads', ['automation_history']), ['args' => ['name' => 'Welcome', 'contact' => '13035550177']])->assertOk();

        $result->assertJsonPath('data.entered', false);
        $this->assertStringContainsString('never been published', (string) json_encode($result->json('data.reasons')));
    }
}
