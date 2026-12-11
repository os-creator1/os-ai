<?php

namespace Tests\Feature\Snippets;

use App\Library\Conversations\ConversationHistoryWriter;
use App\Models\Business;
use App\Models\ChatBox;
use App\Models\ContactGroupFields;
use App\Models\ContactGroups;
use App\Models\Contacts;
use App\Models\ContactsCustomField;
use App\Models\Customer;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
use Tests\Feature\Messaging\Concerns\CreatesMessagingFixtures;
use Tests\TestCase;

/**
 * The web SMS composer's two read endpoints, and the server-side delivery
 * guard on every conversation send path. Uses the fake messaging adapter:
 * nothing real is ever sent.
 */
class SnippetConversationTest extends TestCase
{
    use RefreshDatabase;
    use CreatesAutomationFixtures;
    use CreatesMessagingFixtures;

    private const PERSON = '14155552671';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->bindFakeAdapter();
    }

    private function tenant1(string $number = '+14155550199'): array
    {
        [$customer, $business, $workspace] = $this->entitledTenant();
        $this->sendableChannel($business);
        $identity = $this->attachIdentity($business);
        $this->attachNumber($identity, $number, true);
        $customer->user->sms_unit = 1000;
        $customer->user->save();
        $customer->permissions = Customer::customerPermissions();
        $customer->save();

        return [$customer->fresh(), $business->fresh(), $workspace];
    }

    private function contact(Business $business, string $phone, ?string $first): Contacts
    {
        $group = ContactGroups::create(['customer_id' => $business->customer_id, 'business_id' => $business->id, 'name' => 'Clients', 'status' => true]);
        $contact = Contacts::create(['customer_id' => $business->customer_id, 'business_id' => $business->id, 'group_id' => $group->id, 'phone' => $phone, 'status' => Contacts::STATUS_SUBSCRIBE]);

        if ($first !== null) {
            $field = ContactGroupFields::create(['contact_group_id' => $group->id, 'tag' => 'FIRST_NAME', 'label' => 'First Name', 'type' => 'text', 'visible' => true, 'required' => false]);
            ContactsCustomField::create(['contact_id' => $contact->id, 'field_id' => $field->id, 'value' => $first]);
        }

        return $contact->fresh();
    }

    private function box(Business $business, string $person = self::PERSON): ChatBox
    {
        $box = app(ConversationHistoryWriter::class)->conversationFor($business, '14155550199', $person);
        $box->reply_by_customer = true;
        $box->save();

        return $box->fresh();
    }

    private function snip(Business $business, array $attrs): \App\Models\MessageSnippet
    {
        return app(\App\Library\Snippets\MessageSnippetManager::class)->create($business, $attrs);
    }

    private function as(Business $business): void
    {
        $this->authenticateAsCustomer(Customer::query()->where('user_id', $business->customer_id)->firstOrFail(), ['chat_box']);
    }

    private function route(string $name, Workspace $workspace, Business $business, ChatBox $box, array $extra = []): string
    {
        return route('customer.workspaces.businesses.conversations.' . $name, [$workspace->uid, $business->uid, $box->uid, ...$extra]);
    }

    private function reply(Workspace $workspace, Business $business, ChatBox $box, string $message): TestResponse
    {
        $this->as($business);

        return $this->postJson($this->route('reply', $workspace, $business, $box), ['message' => $message, 'idempotency_token' => (string) Str::uuid()]);
    }

    public function test_picker_lists_only_sms_ready_snippets_of_this_workspace_and_searches_by_name_or_shortcut(): void
    {
        [, $business, $workspace] = $this->tenant1();
        [, $other] = $this->tenant1('+14155550188');
        $this->contact($business, '+' . self::PERSON, 'Dana');
        $box = $this->box($business);

        $this->snip($business, ['name' => 'Deposit reminder', 'shortcut' => 'dep', 'sms_enabled' => 1, 'sms_body' => 'Hi {{contact_first_name}}']);
        $this->snip($business, ['name' => 'Email only', 'shortcut' => 'em', 'email_enabled' => 1, 'email_subject' => 'S', 'email_body' => 'B']);
        $this->snip($business, ['name' => 'Empty sms draft', 'shortcut' => 'dr', 'sms_enabled' => 1, 'sms_body' => '']);
        $this->snip($other, ['name' => 'Foreign deposit', 'shortcut' => 'depx', 'sms_enabled' => 1, 'sms_body' => 'Secret']);
        $this->as($business);

        $all = $this->getJson($this->route('snippets', $workspace, $business, $box))->assertOk()->json('snippets');
        $this->assertSame(['dep'], array_column($all, 'shortcut'));
        $this->assertStringNotContainsString('Secret', json_encode($all));

        $this->assertCount(1, $this->getJson($this->route('snippets', $workspace, $business, $box) . '?q=dep')->json('snippets'));
        $this->assertCount(0, $this->getJson($this->route('snippets', $workspace, $business, $box) . '?q=zzz')->json('snippets'));
    }

    public function test_render_fills_the_conversation_contact_and_foreign_or_email_only_snippets_are_404(): void
    {
        [, $business, $workspace] = $this->tenant1();
        [, $other] = $this->tenant1('+14155550188');
        $this->contact($business, '+' . self::PERSON, 'Dana');
        $box = $this->box($business);
        $mine = $this->snip($business, ['name' => 'Hello', 'shortcut' => 'hello', 'sms_enabled' => 1, 'sms_body' => 'Hi {{contact_first_name}}!']);
        $emailOnly = $this->snip($business, ['name' => 'E', 'shortcut' => 'e', 'email_enabled' => 1, 'email_subject' => 'S', 'email_body' => 'B']);
        $foreign = $this->snip($other, ['name' => 'F', 'shortcut' => 'f', 'sms_enabled' => 1, 'sms_body' => 'x']);
        $this->as($business);

        $ok = $this->postJson($this->route('snippets.render', $workspace, $business, $box, [$mine->uid]))->assertOk();
        $this->assertSame('Hi Dana!', $ok->json('text'));
        $this->assertTrue($ok->json('complete') ?? true);

        $this->postJson($this->route('snippets.render', $workspace, $business, $box, [$emailOnly->uid]))->assertNotFound();
        $this->postJson($this->route('snippets.render', $workspace, $business, $box, [$foreign->uid]))->assertNotFound();
    }

    public function test_a_missing_first_name_is_reported_unless_the_snippet_has_a_fallback(): void
    {
        [, $business, $workspace] = $this->tenant1();
        $this->contact($business, '+' . self::PERSON, null);
        $box = $this->box($business);
        $plain = $this->snip($business, ['name' => 'A', 'shortcut' => 'a', 'sms_enabled' => 1, 'sms_body' => 'Hi {{contact_first_name}}']);
        $soft = $this->snip($business, ['name' => 'B', 'shortcut' => 'b', 'sms_enabled' => 1, 'sms_body' => 'Hi {{contact_first_name}}', 'first_name_fallback' => 'there']);
        $this->as($business);

        $a = $this->postJson($this->route('snippets.render', $workspace, $business, $box, [$plain->uid]))->assertOk();
        $this->assertSame('Hi {{contact_first_name}}', $a->json('text'));
        $this->assertNotEmpty($a->json('unresolved'));

        $b = $this->postJson($this->route('snippets.render', $workspace, $business, $box, [$soft->uid]))->assertOk();
        $this->assertSame('Hi there', $b->json('text'));
        $this->assertEmpty($b->json('unresolved'));
    }

    public function test_rendering_never_sends(): void
    {
        [, $business, $workspace] = $this->tenant1();
        $this->contact($business, '+' . self::PERSON, 'Dana');
        $box = $this->box($business);
        $s = $this->snip($business, ['name' => 'A', 'shortcut' => 'a', 'sms_enabled' => 1, 'sms_body' => 'Hi {{contact_first_name}}']);
        $this->as($business);

        $this->postJson($this->route('snippets.render', $workspace, $business, $box, [$s->uid]))->assertOk();

        $this->assertCount(0, $this->fakeAdapter->sentRequests);
        $this->assertSame(0, DB::table('chat_box_messages')->where('direction', 'outgoing')->count());
    }

    public function test_a_reply_with_an_unresolved_variable_is_refused_server_side_and_nothing_is_sent(): void
    {
        [, $business, $workspace] = $this->tenant1();
        $this->contact($business, '+' . self::PERSON, 'Dana');
        $box = $this->box($business);

        $this->reply($workspace, $business, $box, 'Hi {{contact_first_name}}, deposit {{deposit_amount}}')->assertStatus(422);

        $this->assertCount(0, $this->fakeAdapter->sentRequests);
        $this->assertSame(0, DB::table('chat_box_messages')->where('direction', 'outgoing')->count());
    }

    public function test_a_very_long_unknown_token_in_a_direct_sms_is_refused_with_no_transport_call(): void
    {
        [, $business, $workspace] = $this->tenant1();
        $this->contact($business, '+' . self::PERSON, 'Dana');
        $box = $this->box($business);
        $long = '{{' . str_repeat('x', 400) . '}}';

        $this->reply($workspace, $business, $box, 'Hi ' . $long . ' bye')->assertStatus(422);

        $this->assertCount(0, $this->fakeAdapter->sentRequests);
        $this->assertSame(0, DB::table('chat_box_messages')->where('direction', 'outgoing')->count());
        $this->assertNotSame([], \App\Library\Snippets\OutboundMessageGuard::unresolved($long));
        $this->assertSame([], \App\Library\Snippets\OutboundMessageGuard::unresolved('Total $0 {single} and {{ }'));
    }

    public function test_a_resolved_reply_still_sends_exactly_once_as_plain_text_and_zero_is_ordinary_text(): void
    {
        [, $business, $workspace] = $this->tenant1();
        $this->contact($business, '+' . self::PERSON, 'Dana');
        $box = $this->box($business);

        $this->reply($workspace, $business, $box, 'Hi Dana, deposit is $0')->assertOk()->assertJson(['status' => 'success']);

        $this->assertCount(1, $this->fakeAdapter->sentRequests);
        $this->assertSame('Hi Dana, deposit is $0', DB::table('chat_box_messages')->where('direction', 'outgoing')->value('message'));
    }

    public function test_a_failed_message_cannot_be_retried_into_a_send_with_a_token_either(): void
    {
        [, $business, $workspace] = $this->tenant1();
        $this->contact($business, '+' . self::PERSON, 'Dana');
        $box = $this->box($business);
        $this->reply($workspace, $business, $box, 'Fine message')->assertOk();
        $row = DB::table('chat_box_messages')->where('direction', 'outgoing')->sole();

        // A stored message that somehow carries a token (e.g. written before this guard) is not retried out.
        DB::table('chat_box_messages')->where('id', $row->id)->update(['message' => 'Hi {{contact_first_name}}', 'send_status' => 'failed']);
        $before = count($this->fakeAdapter->sentRequests);

        $this->as($business);
        $this->postJson($this->route('retry', $workspace, $business, $box), ['send_uid' => $row->send_uid]);

        $this->assertCount($before, $this->fakeAdapter->sentRequests);
    }

    public function test_the_picker_endpoints_refuse_a_conversation_of_another_workspace(): void
    {
        [, $business, $workspace] = $this->tenant1();
        [, $other] = $this->tenant1('+14155550188');
        $foreignBox = $this->box($other);
        $this->as($business);

        $this->getJson(route('customer.workspaces.businesses.conversations.snippets', [$workspace->uid, $business->uid, $foreignBox->uid]))
            ->assertStatus(404);
    }
}
