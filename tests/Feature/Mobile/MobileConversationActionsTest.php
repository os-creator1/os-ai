<?php

namespace Tests\Feature\Mobile;

use App\Models\Templates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\Support\MobileFixtures;
use Tests\TestCase;

/** Module 2 thread actions: internal notes, assignment, unread, close/reopen, filters, templates. */
class MobileConversationActionsTest extends TestCase
{
    use MobileFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMobileFixtures();
    }

    public function test_an_internal_note_is_saved_on_the_thread_and_never_becomes_a_message_or_reaches_the_provider(): void
    {
        [$owner, $business, $workspace] = $this->managedTenant();
        $box = $this->conversation($business);
        $token = $this->tokenFor($owner);
        $before = DB::table('chat_box_messages')->count();

        $this->mobile($token, 'POST', $this->path($workspace, $business, "conversations/{$box->uid}/notes"), ['body' => 'Bride wants sage backdrop.'])
            ->assertCreated()->assertJsonPath('data.note.body', 'Bride wants sage backdrop.')->assertJsonPath('data.note.kind', 'note');

        $this->assertSame($before, DB::table('chat_box_messages')->count());
        $this->assertCount(0, $this->fakeAdapter->sentRequests);

        $thread = $this->mobile($token, 'GET', $this->path($workspace, $business, "conversations/{$box->uid}"))->assertOk();
        $this->assertSame('Bride wants sage backdrop.', $thread->json('data.notes.0.body'));
        $this->assertNotContains('Bride wants sage backdrop.', array_column($thread->json('data.messages'), 'body'));

        $this->mobile($token, 'POST', $this->path($workspace, $business, "conversations/{$box->uid}/notes"), ['body' => '   '])->assertStatus(422);
    }

    public function test_assign_close_reopen_and_unread_persist_and_drive_the_inbox_filters(): void
    {
        [$owner, $business, $workspace] = $this->managedTenant();
        $box = $this->conversation($business);
        $token = $this->tokenFor($owner);
        $list = fn (string $q) => collect($this->mobile($token, 'GET', $this->path($workspace, $business, "conversations?{$q}"))->assertOk()->json('data'))->pluck('uid')->all();

        $this->assertSame([$box->uid], $list('filter=all'));
        $this->assertSame([], $list('filter=assigned'));

        $me = $this->mobile($token, 'GET', $this->path($workspace, $business, 'team'))->assertOk()->json('data.0.uid');
        $this->mobile($token, 'POST', $this->path($workspace, $business, "conversations/{$box->uid}/assign"), ['user_uid' => $me])
            ->assertOk()->assertJsonPath('data.assigned_to.uid', $me);
        $this->assertSame([$box->uid], $list('filter=assigned'));

        $this->mobile($token, 'POST', $this->path($workspace, $business, "conversations/{$box->uid}/close"))->assertOk()->assertJsonPath('data.closed', true);
        $this->assertSame([], $list('filter=all'));
        $this->assertSame([$box->uid], $list('filter=closed'));

        $this->mobile($token, 'POST', $this->path($workspace, $business, "conversations/{$box->uid}/reopen"))->assertOk();
        $this->assertSame([$box->uid], $list('filter=all'));

        DB::table('chat_boxes')->where('id', $box->id)->update(['notification' => 0]);
        $this->mobile($token, 'POST', $this->path($workspace, $business, "conversations/{$box->uid}/unread"))->assertOk()->assertJsonPath('data.unread', true);
        $this->assertSame([$box->uid], $list('filter=unread'));

        $thread = $this->mobile($token, 'GET', $this->path($workspace, $business, "conversations/{$box->uid}"))->assertOk();
        $this->assertSame('Assigned to ' . trim($owner->user->first_name . ' ' . $owner->user->last_name), collect($thread->json('data.notes'))->firstWhere('kind', 'assignment')['body']);
        $this->assertSame($me, $thread->json('data.assigned_to.uid'));
    }

    public function test_assigning_someone_outside_the_workspace_is_refused(): void
    {
        [$owner, $business, $workspace] = $this->managedTenant();
        $box = $this->conversation($business);
        $token = $this->tokenFor($owner);

        $this->mobile($token, 'POST', $this->path($workspace, $business, "conversations/{$box->uid}/assign"), ['user_uid' => (string) Str::uuid()])->assertStatus(422);
    }

    public function test_actions_on_another_businesss_conversation_are_a_uniform_404(): void
    {
        [$owner, $business, $workspace] = $this->managedTenant();
        [, $otherBusiness] = $this->managedTenant('+14155550123');
        $foreign = $this->conversation($otherBusiness);
        $token = $this->tokenFor($owner);

        foreach (['notes' => ['body' => 'x'], 'assign' => [], 'unread' => [], 'close' => [], 'reopen' => []] as $action => $body) {
            $this->mobile($token, 'POST', $this->path($workspace, $business, "conversations/{$foreign->uid}/{$action}"), $body)->assertNotFound();
        }
    }

    public function test_templates_are_only_this_businesss_active_templates(): void
    {
        [$owner, $business, $workspace] = $this->managedTenant();
        [, $other] = $this->managedTenant('+14155550123');
        Templates::create(['name' => 'Booking confirmation', 'user_id' => $owner->user_id, 'business_id' => $business->id, 'message' => 'Hi {first_name}, you are booked.', 'status' => true]);
        Templates::create(['name' => 'Off', 'user_id' => $owner->user_id, 'business_id' => $business->id, 'message' => 'inactive', 'status' => false]);
        Templates::create(['name' => 'Other business', 'user_id' => $owner->user_id, 'business_id' => $other->id, 'message' => 'nope', 'status' => true]);
        $token = $this->tokenFor($owner);

        $res = $this->mobile($token, 'GET', $this->path($workspace, $business, 'templates'))->assertOk();
        $this->assertSame(['Booking confirmation'], array_column($res->json('data'), 'name'));
        $this->assertSame([], $this->mobile($token, 'GET', $this->path($workspace, $business, 'templates?search=zzz'))->json('data'));
    }
}
