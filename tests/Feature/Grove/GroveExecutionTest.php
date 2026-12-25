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

    public function test_a_theme_change_invalidates_approval_and_edits_wait_for_generation(): void
    {
        $this->website($this->business, 'draft');
        $this->complete('create_website_page', ['title' => 'Home']);

        $old = $this->preview('publish_website', []);
        $site = Website::query()->where('business_id', $this->business->id)->firstOrFail();
        $site->forceFill(['theme' => array_merge((array) $site->theme, ['accent' => '#123456'])])->save();
        $this->confirm($old)->assertJsonPath('state', 'stale');

        DB::table('websites')->where('id', $site->id)->update(['generation_lease_token' => (string) Str::uuid(), 'generation_lease_started_at' => now()]);
        $edit = $this->preview('update_website_page', ['page' => 'Home', 'title' => 'Welcome']);
        $this->assertNotSame('completed', $this->confirm($edit)->json('state'));
        $this->assertSame('Home', DB::table('website_pages')->where('website_id', $site->id)->value('title'));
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

        DB::table('business_document_payment_schedule_items')->update(['due_at' => now()->subWeek()]);
        $overdue = fn (): int => $this->postJson($this->url('reads', ['overdue_payments']))->assertOk()->json('data.overdue_count');
        $this->assertSame(1, $overdue());
        DB::table('business_documents')->update(['status' => 'expired']);
        $this->assertSame(0, $overdue(), 'An expired document can no longer be paid.');
        DB::table('business_documents')->update(['status' => 'sent']);

        $this->complete('void_document', ['document' => 'Deposit', 'reason' => 'Booked by phone instead']);
        $this->assertSame('void', BusinessDocument::query()->firstOrFail()->status->value);
    }

    public function test_contacts_are_moved_and_deleted_in_bulk_from_exactly_the_previewed_set(): void
    {
        $this->contact('14155552671', 'Mira');
        $this->complete('create_contact_group', ['name' => 'Archive']);
        $from = DB::table('contact_groups')->where('id', Contacts::query()->value('group_id'))->value('name');

        $this->complete('move_contacts', ['to' => 'Archive', 'group' => $from]);
        $this->assertSame('Archive', DB::table('contact_groups')->where('id', Contacts::query()->value('group_id'))->value('name'));

        $this->prepare('delete_contacts', ['everyone' => true])->assertStatus(422);
        $old = $this->preview('delete_contacts', ['group' => 'Archive']);
        $this->complete('create_contact', ['phone' => '14155552672', 'first_name' => 'Noor', 'group' => 'Archive']);
        $this->confirm($old)->assertOk();
        $this->assertSame(['14155552672'], Contacts::query()->where('business_id', $this->business->id)->pluck('phone')->map(fn ($p) => (string) $p)->all(), 'Only the previewed contact; the later one stays.');
    }

    public function test_a_conversation_is_closed_reopened_and_assigned(): void
    {
        $this->conversation();

        $this->complete('set_conversation_state', ['contact' => 'Mira', 'state' => 'closed']);
        $this->assertNotNull(DB::table('chat_boxes')->value('closed_at'));
        $this->complete('set_conversation_state', ['contact' => 'Mira', 'state' => 'open']);
        $this->assertNull(DB::table('chat_boxes')->value('closed_at'));
        $this->complete('set_conversation_state', ['contact' => 'Mira', 'state' => 'assigned', 'assignee' => \App\Models\User::query()->find($this->business->customer_id)->first_name]);
        $this->assertSame((int) $this->business->customer_id, (int) DB::table('chat_boxes')->value('assigned_user_id'));
    }

    public function test_a_stage_of_deals_moves_together_and_performance_is_counted(): void
    {
        $this->contact();
        $this->complete('create_pipeline', ['name' => 'Events']);
        $this->complete('create_opportunity', ['contact' => 'Mira', 'title' => 'Barn wedding', 'value' => 2500, 'pipeline' => 'Events']);
        $first = DB::table('crm_pipeline_stages')->where('id', CrmOpportunity::query()->value('stage_id'))->value('name');

        $this->complete('move_opportunities', ['from_stage' => $first, 'stage' => 'Qualified']);
        $this->complete('set_opportunity_status', ['opportunities' => ['Barn wedding'], 'status' => 'won']);

        $read = $this->postJson($this->url('reads', ['business_performance']), ['args' => ['days' => 30]])->assertOk();
        $by = collect($read->json('data.measures'))->keyBy('measure');
        $this->assertSame(1, $by['New contacts']['now']);
        $this->assertSame(1, $by['Deals won']['now']);
        $this->assertSame(0, $by['Deals won']['before']);
        $this->assertSame('table', $read->json('blocks.0.type'));
    }
}
