<?php

namespace Tests\Feature\Mobile;

use App\Enums\Workspace\LocationAccessScope;
use App\Enums\Workspace\WorkspaceBusinessAccessScope;
use App\Enums\Workspace\WorkspaceMembershipRole;
use App\Library\Conversations\ConversationHistoryWriter;
use App\Repositories\Contracts\WorkspaceMembershipLocationRepository;
use App\Library\Snippets\MessageSnippetManager;
use App\Models\Business;
use App\Models\ChatBox;
use App\Models\ContactGroupFields;
use App\Models\Contacts;
use App\Models\ContactsCustomField;
use App\Models\Customer;
use App\Models\MessageSnippet;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
use Tests\Feature\Messaging\Concerns\CreatesMessagingFixtures;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/**
 * Email & SMS snippets over the mobile API. The records and every rule are the website's (MessageSnippetManager); these tests prove the
 * phone sees the same snippets, is permission- and Business-scoped, renders with the conversation's own contact and booking, and that a
 * text still holding a "{{variable}}" never reaches the provider. The provider is the in-memory fake and every HTTP call is faked.
 */
class MobileSnippetsTest extends TestCase
{
    use CreatesAutomationFixtures, CreatesCustomerContextFixtures {
        CreatesAutomationFixtures::ensureRequiredAppConfigRowsExist insteadof CreatesCustomerContextFixtures;
        CreatesAutomationFixtures::platformAdminId insteadof CreatesCustomerContextFixtures;
    }
    use CreatesMessagingFixtures;
    use RefreshDatabase;

    private const PERSON = '14155552671';
    private const PASSWORD = 'correct-horse-battery';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        $this->bindFakeAdapter();
    }

    /** @return array{0: Customer, 1: Business, 2: Workspace} */
    private function tenant(string $number = '+14155550199'): array
    {
        [$customer, $business, $workspace] = $this->entitledTenant();
        $this->sendableChannel($business);
        $this->attachNumber($this->attachIdentity($business), $number, true);
        $customer->user->sms_unit = 1000;
        $customer->user->save();
        $customer->permissions = Customer::customerPermissions();
        $customer->save();

        return [$customer->fresh(), $business->fresh(), $workspace];
    }

    private function token(Customer $customer): string
    {
        $customer->user->forceFill(['password' => Hash::make(self::PASSWORD)])->save();
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/mobile/v1/auth/login', [
            'email' => $customer->user->email, 'password' => self::PASSWORD,
            'device' => ['installation_id' => 'install-' . Str::random(8), 'platform' => 'android'],
        ])->assertOk()->json('data.token');
    }

    private function api(string $token, Workspace $w, Business $b, string $method, string $tail, array $body = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->json($method, "/api/mobile/v1/workspaces/{$w->uid}/businesses/{$b->uid}/{$tail}", $body);
    }

    private function conversation(Business $business): ChatBox
    {
        $box = app(ConversationHistoryWriter::class)->conversationFor($business, '14155550199', self::PERSON);
        $box->reply_by_customer = true;
        $box->save();

        return $box->fresh();
    }

    private function contact(Business $business, string $first): Contacts
    {
        $groupId = DB::table('contact_groups')->insertGetId(['uid' => (string) Str::uuid(), 'customer_id' => $business->customer_id, 'business_id' => $business->id, 'name' => 'People', 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('contacts')->insertGetId(['uid' => (string) Str::uuid(), 'customer_id' => $business->customer_id, 'business_id' => $business->id, 'group_id' => $groupId, 'phone' => (int) self::PERSON, 'status' => 'subscribe', 'created_at' => now(), 'updated_at' => now()]);
        $contact = Contacts::query()->findOrFail($id);
        $field = ContactGroupFields::query()->firstOrCreate(['contact_group_id' => $groupId, 'tag' => 'FIRST_NAME'], ['label' => 'First Name', 'type' => 'text', 'visible' => true, 'required' => false]);
        ContactsCustomField::query()->updateOrCreate(['contact_id' => $contact->id, 'field_id' => $field->id], ['value' => $first]);

        return $contact;
    }

    private function snippet(Business $business, array $attrs = []): MessageSnippet
    {
        return app(MessageSnippetManager::class)->create($business, $attrs + [
            'name' => 'Snippet ' . Str::random(4), 'shortcut' => 'sn' . strtolower(Str::random(6)),
            'sms_enabled' => true, 'email_enabled' => false, 'sms_body' => 'Hi {{contact_first_name}}, see you soon.',
        ]);
    }

    public function test_a_snippet_made_on_the_phone_is_the_websites_snippet_and_usable_by_email_automations(): void
    {
        [$owner, $business, $workspace] = $this->tenant();
        $token = $this->token($owner);

        $res = $this->api($token, $workspace, $business, 'POST', 'snippets', [
            'name' => 'Deposit reminder', 'shortcut' => '/Deposit', 'sms_enabled' => true, 'email_enabled' => true,
            'sms_body' => 'Hi {{contact_first_name}}, deposit {{deposit_amount}} is due.',
            'email_subject' => 'Your deposit', 'email_body' => 'Hello {{contact_first_name}}, balance {{balance_due}}.',
            'first_name_fallback' => 'there',
        ])->assertStatus(201);

        $uid = $res->json('data.snippet.uid');
        $res->assertJsonPath('data.snippet.shortcut', 'deposit')->assertJsonPath('data.snippet.draft', false);

        // The very record the website and the email automations read.
        $stored = app(MessageSnippetManager::class)->find($business, $uid);
        $this->assertNotNull($stored);
        $this->assertSame('there', $stored->first_name_fallback);
        $this->assertTrue($stored->isReadyFor('email'));
        $this->assertSame([$uid], app(MessageSnippetManager::class)->usable($business, 'email')->pluck('uid')->all());

        $this->api($token, $workspace, $business, 'PUT', "snippets/{$uid}", [
            'name' => 'Deposit reminder', 'shortcut' => 'deposit', 'sms_enabled' => true, 'email_enabled' => false, 'sms_body' => 'New {{contact_first_name}}',
        ])->assertOk()->assertJsonPath('data.snippet.version', 2);
        $this->assertSame([], app(MessageSnippetManager::class)->usable($business, 'email')->pluck('uid')->all());

        $list = $this->api($token, $workspace, $business, 'GET', 'snippets?channel=sms&q=depo')->assertOk();
        $this->assertSame([$uid], collect($list->json('data.snippets'))->pluck('uid')->all());
        $this->assertNotEmpty($list->json('data.variables'));
    }

    public function test_the_same_rules_as_the_website_refuse_bad_shortcuts_unknown_variables_and_no_channel(): void
    {
        [$owner, $business, $workspace] = $this->tenant();
        $token = $this->token($owner);
        $this->snippet($business, ['shortcut' => 'taken']);

        $base = ['name' => 'X', 'shortcut' => 'x1', 'sms_enabled' => true, 'sms_body' => 'ok'];
        $this->api($token, $workspace, $business, 'POST', 'snippets', ['shortcut' => 'taken'] + $base)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['fields' => ['shortcut']]]);
        $this->api($token, $workspace, $business, 'POST', 'snippets', ['sms_body' => 'Hi {{nope}}'] + $base)->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['sms_body']]]);
        $this->api($token, $workspace, $business, 'POST', 'snippets', ['sms_enabled' => false] + $base)->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['channels']]]);
        $this->assertSame(1, MessageSnippet::query()->where('business_id', $business->id)->count());
    }

    public function test_snippets_are_business_scoped_and_need_the_conversations_permission(): void
    {
        [$owner, $business, $workspace] = $this->tenant();
        [, $otherBusiness] = $this->tenant('+14155550188');
        $mine = $this->snippet($business);
        $theirs = $this->snippet($otherBusiness);
        $token = $this->token($owner);

        $ids = collect($this->api($token, $workspace, $business, 'GET', 'snippets')->assertOk()->json('data.snippets'))->pluck('uid')->all();
        $this->assertSame([$mine->uid], $ids);
        $this->api($token, $workspace, $business, 'GET', "snippets/{$theirs->uid}")->assertNotFound();
        $this->api($token, $workspace, $business, 'PUT', "snippets/{$theirs->uid}", ['name' => 'Hijack', 'shortcut' => 'zz', 'sms_enabled' => true, 'sms_body' => 'x'])->assertNotFound();
        $this->assertNotSame('Hijack', $theirs->fresh()->name);
        $this->api($token, $workspace, $otherBusiness, 'GET', 'snippets')->assertNotFound();

        // Without the Conversations permission the whole surface is the same 404.
        $owner->forceFill(['permissions' => json_encode([])])->save();
        $this->api($token, $workspace, $business, 'GET', 'snippets')->assertNotFound();
        $this->api($token, $workspace, $business, 'POST', 'snippets', ['name' => 'X', 'shortcut' => 'x1', 'sms_enabled' => true, 'sms_body' => 'ok'])->assertNotFound();
    }

    public function test_the_conversation_list_and_render_use_this_contact_and_only_text_ready_snippets(): void
    {
        [$owner, $business, $workspace] = $this->tenant();
        $box = $this->conversation($business);
        $this->contact($business, 'Ava');
        $hi = $this->snippet($business, ['name' => 'Hello', 'shortcut' => 'hello', 'sms_body' => 'Hi {{contact_first_name}}!']);
        $this->snippet($business, ['name' => 'Email only', 'shortcut' => 'mailonly', 'sms_enabled' => false, 'email_enabled' => true, 'email_subject' => 'S', 'email_body' => 'B']);
        $this->snippet($business, ['name' => 'Empty draft', 'shortcut' => 'draft', 'sms_body' => null]);
        $token = $this->token($owner);

        $list = $this->api($token, $workspace, $business, 'GET', "conversations/{$box->uid}/snippets")->assertOk();
        $this->assertSame(['hello'], collect($list->json('data.snippets'))->pluck('shortcut')->all());
        $this->assertSame('Hi Ava!', $list->json('data.snippets.0.preview.text'));

        $r = $this->api($token, $workspace, $business, 'POST', "conversations/{$box->uid}/snippets/{$hi->uid}/render")->assertOk();
        $r->assertJsonPath('data.render.text', 'Hi Ava!')->assertJsonPath('data.render.complete', true);
        $this->assertSame([], $this->fakeAdapter->sentRequests, 'Rendering never sends.');

        $this->api($token, $workspace, $business, 'GET', "conversations/{$box->uid}/snippets?q=zzz")->assertOk()->assertJsonCount(0, 'data.snippets');
    }

    public function test_a_missing_value_is_reported_unresolved_and_the_text_keeps_the_token(): void
    {
        [$owner, $business, $workspace] = $this->tenant();
        $box = $this->conversation($business);
        $this->contact($business, 'Ava');
        $s = $this->snippet($business, ['shortcut' => 'dep', 'sms_body' => 'Hi {{contact_first_name}}, your {{deposit_amount}} deposit is due.']);
        $token = $this->token($owner);

        $r = $this->api($token, $workspace, $business, 'POST', "conversations/{$box->uid}/snippets/{$s->uid}/render")->assertOk();
        $r->assertJsonPath('data.render.complete', false)->assertJsonPath('data.render.unresolved.0.token', 'deposit_amount');
        $this->assertStringContainsString('{{deposit_amount}}', $r->json('data.render.text'));
    }

    public function test_two_bookings_are_ambiguous_until_the_operator_chooses_one_of_this_contacts_bookings(): void
    {
        [$owner, $business, $workspace] = $this->tenant();
        $box = $this->conversation($business);
        $contact = $this->contact($business, 'Ava');
        $location = $business->locations()->first() ?? \App\Models\BusinessLocation::create(['business_id' => $business->id, 'name' => 'Studio', 'service_mode' => 'storefront', 'country_code' => 'US', 'is_primary' => true]);
        $typeId = DB::table('booking_types')->insertGetId(['uid' => (string) Str::uuid(), 'public_booking_uuid' => (string) Str::uuid(), 'business_location_id' => $location->id, 'name' => 'Wedding', 'duration_minutes' => 30, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $book = function (int $days) use ($location, $typeId, $business, $contact): string {
            $uid = (string) Str::uuid();
            $start = now()->addDays($days)->setTime(15, 0);
            DB::table('appointments')->insert(['uid' => $uid, 'business_location_id' => $location->id, 'booking_type_id' => $typeId, 'staff_user_id' => $business->customer_id, 'contact_id' => $contact->id, 'status' => 'scheduled', 'start_at' => $start, 'end_at' => $start->copy()->addMinutes(30), 'created_at' => now(), 'updated_at' => now()]);

            return $uid;
        };
        $first = $book(10);
        $second = $book(20);
        $s = $this->snippet($business, ['shortcut' => 'ev', 'sms_body' => 'Hi {{contact_first_name}}, see you for {{event_type}}.']);
        $token = $this->token($owner);

        // Nobody chose: the booking values are NOT guessed, and the app is told which bookings to offer (with where to open them).
        $r = $this->api($token, $workspace, $business, 'POST', "conversations/{$box->uid}/snippets/{$s->uid}/render")->assertOk();
        $r->assertJsonPath('data.render.complete', false)->assertJsonPath('data.render.booking_status', 'ambiguous');
        $this->assertSame([$first, $second], collect($r->json('data.render.bookings'))->pluck('uid')->all());
        $this->assertSame([$location->uid, $location->uid], collect($r->json('data.render.bookings'))->pluck('location_uid')->all());
        $this->assertStringContainsString('{{event_type}}', $r->json('data.render.text'));

        // Chosen: filled from THAT booking.
        $ok = $this->api($token, $workspace, $business, 'POST', "conversations/{$box->uid}/snippets/{$s->uid}/render", ['booking' => $second])->assertOk();
        $ok->assertJsonPath('data.render.complete', true)->assertJsonPath('data.render.text', 'Hi Ava, see you for Wedding.');

        // Another Business's booking uid can never be borrowed.
        [, $otherBusiness] = $this->tenant('+14155550188');
        $otherLocation = \App\Models\BusinessLocation::create(['business_id' => $otherBusiness->id, 'name' => 'Other', 'service_mode' => 'storefront', 'country_code' => 'US', 'is_primary' => true]);
        $otherType = DB::table('booking_types')->insertGetId(['uid' => (string) Str::uuid(), 'public_booking_uuid' => (string) Str::uuid(), 'business_location_id' => $otherLocation->id, 'name' => 'Secret', 'duration_minutes' => 30, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $foreign = (string) Str::uuid();
        DB::table('appointments')->insert(['uid' => $foreign, 'business_location_id' => $otherLocation->id, 'booking_type_id' => $otherType, 'staff_user_id' => $otherBusiness->customer_id, 'contact_id' => $contact->id, 'status' => 'scheduled', 'start_at' => now()->addDays(5), 'end_at' => now()->addDays(5)->addMinutes(30), 'created_at' => now(), 'updated_at' => now()]);
        $bad = $this->api($token, $workspace, $business, 'POST', "conversations/{$box->uid}/snippets/{$s->uid}/render", ['booking' => $foreign])->assertOk();
        $this->assertStringNotContainsString('Secret', (string) $bad->getContent());
    }

    public function test_a_conversation_or_snippet_of_another_business_is_not_found(): void
    {
        [$owner, $business, $workspace] = $this->tenant();
        [, $otherBusiness] = $this->tenant('+14155550188');
        $otherBox = $this->conversation($otherBusiness);
        $otherSnippet = $this->snippet($otherBusiness);
        $mySnippet = $this->snippet($business);
        $myBox = $this->conversation($business);
        $token = $this->token($owner);

        $this->api($token, $workspace, $business, 'GET', "conversations/{$otherBox->uid}/snippets")->assertNotFound();
        $this->api($token, $workspace, $business, 'POST', "conversations/{$myBox->uid}/snippets/{$otherSnippet->uid}/render")->assertNotFound();
        $this->api($token, $workspace, $business, 'POST', "conversations/{$otherBox->uid}/snippets/{$mySnippet->uid}/render")->assertNotFound();
    }

    public function test_a_text_with_an_unresolved_variable_is_refused_before_any_provider_call_and_records_no_bubble(): void
    {
        [$owner, $business, $workspace] = $this->tenant();
        $box = $this->conversation($business);
        $token = $this->token($owner);

        foreach (['Hi {{deposit_amount}}', 'Hi {{some.very.long.unknown.token.name.that.goes.on}} there', 'x {{ }} y'] as $text) {
            $this->api($token, $workspace, $business, 'POST', "conversations/{$box->uid}/reply", ['body' => $text, 'idempotency_key' => (string) Str::uuid()])
                ->assertStatus(422)->assertJsonPath('error.code', 'unresolved_variable');
        }

        $this->assertSame([], $this->fakeAdapter->sentRequests, 'Not one provider call.');
        $this->assertSame(0, DB::table('chat_box_messages')->where('direction', 'outgoing')->count(), 'A refused draft leaves no bubble.');

        // A zero amount is a real value and sends.
        $this->api($token, $workspace, $business, 'POST', "conversations/{$box->uid}/reply", ['body' => 'Deposit $0.00 due. {not a token}', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->assertCount(1, $this->fakeAdapter->sentRequests);
    }

    public function test_a_location_limited_member_never_gets_values_from_a_booking_at_a_location_they_cannot_reach(): void
    {
        [, $business, $workspace] = $this->tenant();
        $box = $this->conversation($business);
        $contact = $this->contact($business, 'Ava'); // a legacy contact: no Location of its own
        $granted = \App\Models\BusinessLocation::create(['business_id' => $business->id, 'name' => 'Granted', 'service_mode' => 'storefront', 'country_code' => 'US']);
        $hidden = \App\Models\BusinessLocation::create(['business_id' => $business->id, 'name' => 'Hidden', 'service_mode' => 'storefront', 'country_code' => 'US']);
        $book = function (\App\Models\BusinessLocation $at, string $type, int $days) use ($business, $contact): string {
            $typeId = DB::table('booking_types')->insertGetId(['uid' => (string) Str::uuid(), 'public_booking_uuid' => (string) Str::uuid(), 'business_location_id' => $at->id, 'name' => $type, 'duration_minutes' => 30, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            $uid = (string) Str::uuid();
            DB::table('appointments')->insert(['uid' => $uid, 'business_location_id' => $at->id, 'booking_type_id' => $typeId, 'staff_user_id' => $business->customer_id, 'contact_id' => $contact->id, 'status' => 'scheduled', 'start_at' => now()->addDays($days), 'end_at' => now()->addDays($days)->addMinutes(30), 'created_at' => now(), 'updated_at' => now()]);

            return $uid;
        };
        $mine = $book($granted, 'Wedding', 10);
        $secret = $book($hidden, 'SecretGala', 5);
        $s = $this->snippet($business, ['shortcut' => 'ev', 'sms_body' => 'See you for {{event_type}}.']);

        $staff = $this->createCustomer();
        $membership = $this->member($workspace, $staff->user, WorkspaceMembershipRole::Staff, WorkspaceBusinessAccessScope::All);
        $membership->forceFill(['location_access_scope' => LocationAccessScope::Selected])->save();
        app(WorkspaceMembershipLocationRepository::class)->assign($membership, $granted);
        $staff->forceFill(['permissions' => json_encode(['access_backend', 'chat_box'])])->save();
        $token = $this->token($staff);

        // The hidden booking is the sooner one, yet only the reachable booking is considered: no ambiguity, no leak.
        foreach ([[], ['booking' => $secret]] as $body) {
            $r = $this->api($token, $workspace, $business, 'POST', "conversations/{$box->uid}/snippets/{$s->uid}/render", $body)->assertOk();
            $r->assertJsonPath('data.render.text', 'See you for Wedding.');
            $this->assertStringNotContainsString('SecretGala', (string) $r->getContent());
            $this->assertStringNotContainsString($hidden->uid, (string) $r->getContent());
        }
        $list = $this->api($token, $workspace, $business, 'GET', "conversations/{$box->uid}/snippets")->assertOk();
        $this->assertStringNotContainsString('SecretGala', (string) $list->getContent());
        $this->assertNotSame($mine, $secret);
    }
}
