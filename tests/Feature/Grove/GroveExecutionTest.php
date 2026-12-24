<?php

namespace Tests\Feature\Grove;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Conversations\ConversationHistoryWriter;
use App\Library\Conversations\ConversationSender;
use App\Models\AutomationWorkflow;
use App\Models\BusinessDocument;
use App\Models\Contacts;
use App\Models\CrmOpportunity;
use App\Models\Website;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

/** The actions that go past a draft: sending, publishing, switching on, closing and deleting. Providers are doubles. */
class GroveExecutionTest extends TestCase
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
        [$customer, $this->business, $this->workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Execution Venue', 'Execution Account');
        DB::table('businesses')->where('id', $this->business->id)->update(['currency_code' => 'USD']);
        $this->business->refresh();
        $this->authenticateAs($customer);
        Queue::fake();
    }

    private function url(string $route, array $extra = []): string
    {
        return route('customer.workspaces.businesses.grove.' . $route, array_merge([$this->workspace->uid, $this->business->uid], $extra));
    }

    private function prepare(string $tool, array $args)
    {
        return $this->postJson($this->url('actions.prepare'), ['tool' => $tool, 'args' => $args, 'client_request_id' => (string) Str::uuid()]);
    }

    private function preview(string $tool, array $args): array
    {
        $response = $this->prepare($tool, $args);
        $this->assertSame(201, $response->status(), $tool . ': ' . $response->getContent());

        return $response->json('proposal');
    }

    private function confirm(array $action)
    {
        return $this->postJson($this->url('actions.confirm', [$action['uid']]), ['confirmation_token' => $action['confirmation_token']]);
    }

    private function complete(string $tool, array $args)
    {
        $done = $this->confirm($this->preview($tool, $args));
        $this->assertSame('completed', $done->json('state'), $tool . ': ' . $done->getContent());

        return $done;
    }

    private function contact(string $phone = '14155552671', string $name = 'Mira'): void
    {
        $group = $this->contactGroup($this->business);
        $this->complete('create_contact', ['phone' => $phone, 'first_name' => $name, 'email' => strtolower($name) . '@example.com', 'group' => $group->name]);
    }

    private function conversation(): void
    {
        $this->contact();
        app(ConversationHistoryWriter::class)->conversationFor($this->business, '14155550199', '14155552671')->save();
    }

    public function test_an_approved_text_is_sent_once_through_the_inbox_sender(): void
    {
        $this->conversation();
        $sender = Mockery::mock(ConversationSender::class);
        $sender->shouldReceive('reply')->once()->withArgs(fn ($box, $message) => $message === 'See you at 3pm.')
            ->andReturn(response()->json(['status' => 'success', 'message' => 'ok']));
        $this->app->instance(ConversationSender::class, $sender);

        $action = $this->preview('send_reply', ['contact' => 'Mira', 'message' => 'See you at 3pm.']);
        $this->assertSame('high', $action['risk']);
        $this->confirm($action)->assertJsonPath('state', 'completed')->assertJsonPath('proposal.resultMessage', 'The message was sent.');
        $this->confirm($action)->assertJsonPath('state', 'replayed');
    }

    public function test_a_refused_text_is_reported_as_not_sent(): void
    {
        $this->conversation();
        $sender = Mockery::mock(ConversationSender::class);
        $sender->shouldReceive('reply')->once()->andReturn(response()->json(['status' => 'error', 'message' => 'This number has opted out.']));
        $this->app->instance(ConversationSender::class, $sender);

        $this->confirm($this->preview('send_reply', ['contact' => 'Mira', 'message' => 'Hello']))
            ->assertJsonPath('proposal.resultMessage', 'The message was not sent: This number has opted out.');
    }

    public function test_a_new_message_in_the_thread_stops_a_prepared_reply(): void
    {
        $this->conversation();
        $sender = Mockery::mock(ConversationSender::class);
        $sender->shouldNotReceive('reply');
        $this->app->instance(ConversationSender::class, $sender);
        $action = $this->preview('send_reply', ['contact' => 'Mira', 'message' => 'Hello']);

        DB::table('chat_box_messages')->insert(['box_id' => DB::table('chat_boxes')->value('id'), 'message' => 'Actually, cancel', 'direction' => 'incoming', 'send_by' => 'to', 'sms_type' => 'plain', 'created_at' => now(), 'updated_at' => now()]);

        $this->confirm($action)->assertJsonPath('state', 'stale');
    }

    public function test_the_website_is_published_and_a_later_edit_makes_an_old_preview_stale(): void
    {
        $this->website($this->business, 'draft');
        $this->complete('create_website_page', ['title' => 'Home']);

        $old = $this->preview('publish_website', []);
        $this->complete('create_website_page', ['title' => 'Gallery']);
        $this->confirm($old)->assertJsonPath('state', 'stale');

        $done = $this->confirm($this->preview('publish_website', []));
        $this->assertContains($done->json('state'), ['completed', 'failed'], $done->getContent());
        $this->assertSame('completed', $done->json('state'), $done->getContent());
        $this->assertSame('published', Website::query()->where('business_id', $this->business->id)->firstOrFail()->status->value);
    }

    public function test_an_automation_is_built_then_turned_on_and_paused(): void
    {
        $this->complete('build_automation', ['name' => 'Welcome', 'trigger' => 'contact_created', 'steps' => [['type' => 'wait', 'days' => 1], ['type' => 'send_sms', 'message' => 'Welcome!']]]);

        $this->complete('set_automation_state', ['name' => 'Welcome', 'state' => 'on']);
        $this->assertSame('published', AutomationWorkflow::query()->firstOrFail()->status->value);
        $this->prepare('set_automation_state', ['name' => 'Welcome', 'state' => 'on'])->assertStatus(422);
        $this->complete('set_automation_state', ['name' => 'Welcome', 'state' => 'paused']);
        $this->assertSame('paused', AutomationWorkflow::query()->firstOrFail()->status->value);
    }

    public function test_deals_are_closed_and_reopened(): void
    {
        $this->contact();
        $this->complete('create_pipeline', ['name' => 'Events']);
        $this->complete('create_opportunity', ['contact' => 'Mira', 'title' => 'Barn wedding', 'value' => 2500, 'pipeline' => 'Events']);

        $this->complete('set_opportunity_status', ['opportunities' => ['Barn wedding'], 'status' => 'won']);
        $this->assertSame('won', (string) CrmOpportunity::query()->firstOrFail()->getRawOriginal('status'));
        $this->complete('set_opportunity_status', ['opportunities' => ['Barn wedding'], 'status' => 'open']);
        $this->assertSame('open', (string) CrmOpportunity::query()->firstOrFail()->getRawOriginal('status'));
    }

    public function test_one_contact_is_deleted_after_confirmation(): void
    {
        $this->contact();
        $this->complete('delete_contact', ['contact' => 'Mira']);

        $this->assertSame(0, Contacts::query()->where('business_id', $this->business->id)->count());
    }

    public function test_a_draft_invoice_is_sent(): void
    {
        $this->contact();
        $this->complete('draft_document', ['kind' => 'invoice', 'contact' => 'Mira', 'title' => 'Deposit', 'items' => [['name' => 'Deposit', 'quantity' => 1, 'price' => 500]]]);

        $this->complete('send_document', ['document' => 'Deposit']);

        $this->assertSame('sent', BusinessDocument::query()->firstOrFail()->status->value);
    }
}
