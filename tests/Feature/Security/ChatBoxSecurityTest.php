<?php

namespace Tests\Feature\Security;

use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Entitlement\WorkspacePlanTier;
use App\Enums\Workspace\WorkspaceBusinessAccessScope;
use App\Enums\Workspace\WorkspaceMembershipRole;
use App\Http\Controllers\Customer\DLRController;
use App\Library\Entitlement\EntitlementManager;
use App\Models\Business;
use App\Models\Campaigns;
use App\Models\ChatBox;
use App\Models\ChatBoxMessage;
use App\Models\Contacts;
use App\Models\Country;
use App\Models\Currency;
use App\Models\CustomerBasedPricingPlan;
use App\Models\CustomerBasedSendingServer;
use App\Models\PhoneNumbers;
use App\Models\Plan;
use App\Models\Senderid;
use App\Models\SendingServer;
use App\Models\Subscription;
use App\Models\Templates;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/**
 * Design System M2 Slice 6 — ChatBox Security Remediation Contract, extended
 * by Customer Experience Redesign Slice 2B with the Business dimension.
 *
 * Slice 6 proved the inbox safe per LOGIN: canonical-uid resolution for all
 * six single-record actions, authorize-before-resolve, block()'s Contacts
 * isolation, safe message/media rendering, and RFC-005 preservation.
 *
 * Slice 2B moves the inbox from `Customer → Conversations` to `Account →
 * selected Business → Conversations`, so every one of those properties is
 * re-proven here against the Business-scoped route family, and the Business
 * dimension is added on top: Business A never reaches Business B, a
 * NULL-business legacy conversation is reachable from no Business route, and
 * the view-as boundary holds.
 *
 * One deliberate change of expectation, stated rather than hidden: Slice 6's
 * per-action denial shapes (messages() answered 200 with an error body, the
 * others 404 with their own message text) are superseded by 2B §9 — a
 * tenancy failure at ANY link is the same 404. The property those tests
 * protected is unchanged and still asserted: a foreign conversation and a
 * nonexistent one are indistinguishable, and neither has a side effect.
 *
 * Sections E, F and G assert facts about client-side JavaScript source text.
 * PHPUnit cannot execute that JavaScript — they are honest source-level
 * assertions. Every other section is a real HTTP/model assertion.
 */
class ChatBoxSecurityTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCustomerContextFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        // Consumes user id 1, which EloquentAccountRepository::hasPermission()
        // always treats as an unconditional super admin — without this, a
        // freshly created test customer could accidentally land on id 1 and
        // bypass every permission check this file exists to prove.
        User::create([
            'first_name' => 'Placeholder',
            'last_name' => 'SuperAdmin',
            'email' => 'placeholder-superadmin' . uniqid('', true) . '@example.test',
            'status' => true,
            'is_admin' => true,
            'is_customer' => false,
            'active_portal' => 'admin',
        ]);
    }

    // ===================================================================
    // A. Ownership — all six single-record actions, now Business-scoped
    // ===================================================================

    public function test_messages_own_succeeds_foreign_and_nonexistent_denied_identically(): void
    {
        [[$customerA, $businessA, $workspaceA], [, $businessB]] = $this->twoTenantBusinesses();
        $boxA = $this->box($businessA, '15550001001', '15550009001');
        $boxB = $this->box($businessB, '15550002001', '15550009002');

        $this->authenticateAs($customerA, ['chat_box']);

        $own = $this->postJson($this->conversationUrl('messages', $workspaceA, $businessA, $boxA->uid));
        $own->assertOk()->assertJson(['status' => 'success']);

        $foreign = $this->postJson($this->conversationUrl('messages', $workspaceA, $businessA, $boxB->uid));
        $nonexistent = $this->postJson($this->conversationUrl('messages', $workspaceA, $businessA, 'nonexistent-' . uniqid()));

        $foreign->assertNotFound();
        $nonexistent->assertNotFound();
        $this->assertSame($foreign->getContent(), $nonexistent->getContent());
    }

    public function test_messages_with_notification_own_succeeds_foreign_and_nonexistent_denied_identically(): void
    {
        [[$customerA, $businessA, $workspaceA], [, $businessB]] = $this->twoTenantBusinesses();
        $boxA = $this->box($businessA, '15550001002', '15550009003');
        ChatBoxMessage::create(['box_id' => $boxA->id, 'message' => 'Hi', 'direction' => 'incoming']);
        $boxB = $this->box($businessB, '15550002002', '15550009004');

        $this->authenticateAs($customerA, ['chat_box']);

        $this->postJson($this->conversationUrl('notification', $workspaceA, $businessA, $boxA->uid))
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $foreign = $this->postJson($this->conversationUrl('notification', $workspaceA, $businessA, $boxB->uid));
        $nonexistent = $this->postJson($this->conversationUrl('notification', $workspaceA, $businessA, 'nonexistent-' . uniqid()));

        $foreign->assertNotFound();
        $nonexistent->assertNotFound();
        $this->assertSame($foreign->getContent(), $nonexistent->getContent());
    }

    public function test_reply_foreign_and_nonexistent_denied_identically_before_reaching_any_business_logic(): void
    {
        [[$customerA, $businessA, $workspaceA], [, $businessB]] = $this->twoTenantBusinesses();
        $boxB = $this->box($businessB, '15550002003', '15550009005');

        $this->authenticateAs($customerA, ['chat_box']);

        $foreign = $this->postJson($this->conversationUrl('reply', $workspaceA, $businessA, $boxB->uid), ['message' => 'hi']);
        $nonexistent = $this->postJson($this->conversationUrl('reply', $workspaceA, $businessA, 'nonexistent-' . uniqid()), ['message' => 'hi']);

        $foreign->assertNotFound();
        $nonexistent->assertNotFound();
        $this->assertSame($foreign->getContent(), $nonexistent->getContent());

        // Denied before the idempotency-token check, the spam check, or
        // quickSend()/billing.
        $this->assertSame(0, DB::table('business_usage_reservations')->count());
    }

    public function test_delete_own_succeeds_foreign_and_nonexistent_denied_identically(): void
    {
        [[$customerA, $businessA, $workspaceA], [, $businessB]] = $this->twoTenantBusinesses();
        $boxA = $this->box($businessA, '15550001004', '15550009006');
        ChatBoxMessage::create(['box_id' => $boxA->id, 'message' => 'Hi', 'direction' => 'incoming']);
        $boxB = $this->box($businessB, '15550002004', '15550009007');

        $this->authenticateAs($customerA, ['chat_box']);

        $foreign = $this->postJson($this->conversationUrl('delete', $workspaceA, $businessA, $boxB->uid));
        $nonexistent = $this->postJson($this->conversationUrl('delete', $workspaceA, $businessA, 'nonexistent-' . uniqid()));

        $foreign->assertNotFound();
        $nonexistent->assertNotFound();
        $this->assertSame($foreign->getContent(), $nonexistent->getContent());
        $this->assertSame(1, DB::table('chat_boxes')->where('id', $boxB->id)->count());

        $this->postJson($this->conversationUrl('delete', $workspaceA, $businessA, $boxA->uid))
            ->assertOk()
            ->assertJson(['status' => 'success']);
        $this->assertSame(0, DB::table('chat_boxes')->where('id', $boxA->id)->count());
    }

    public function test_block_own_succeeds_foreign_and_nonexistent_denied_identically(): void
    {
        [[$customerA, $businessA, $workspaceA], [, $businessB]] = $this->twoTenantBusinesses();
        $boxA = $this->box($businessA, '15550001005', '15550009008');
        $boxB = $this->box($businessB, '15550002005', '15550009009');

        $this->authenticateAs($customerA, ['chat_box']);

        $foreign = $this->postJson($this->conversationUrl('block', $workspaceA, $businessA, $boxB->uid));
        $nonexistent = $this->postJson($this->conversationUrl('block', $workspaceA, $businessA, 'nonexistent-' . uniqid()));

        $foreign->assertNotFound();
        $nonexistent->assertNotFound();
        $this->assertSame($foreign->getContent(), $nonexistent->getContent());
        $this->assertSame(0, DB::table('blacklists')->where('number', $boxB->to)->count());

        $this->postJson($this->conversationUrl('block', $workspaceA, $businessA, $boxA->uid))
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertSame(1, DB::table('blacklists')
            ->where('number', $boxA->to)
            ->where('business_id', $businessA->id)
            ->where('user_id', $businessA->customer_id)
            ->count());
    }

    public function test_pin_own_succeeds_foreign_and_nonexistent_denied_identically(): void
    {
        [[$customerA, $businessA, $workspaceA], [, $businessB]] = $this->twoTenantBusinesses();
        $boxA = $this->box($businessA, '15550001006', '15550009010');
        $boxB = $this->box($businessB, '15550002006', '15550009011');

        $this->authenticateAs($customerA, ['chat_box']);

        $foreign = $this->postJson($this->conversationUrl('pin', $workspaceA, $businessA, $boxB->uid));
        $nonexistent = $this->postJson($this->conversationUrl('pin', $workspaceA, $businessA, 'nonexistent-' . uniqid()));

        $foreign->assertNotFound();
        $nonexistent->assertNotFound();
        $this->assertSame($foreign->getContent(), $nonexistent->getContent());
        $this->assertSame(0, DB::table('chat_boxes')->where('id', $boxB->id)->where('pinned', true)->count());

        $this->postJson($this->conversationUrl('pin', $workspaceA, $businessA, $boxA->uid))
            ->assertOk()
            ->assertJson(['status' => 'success']);
        $this->assertSame(1, DB::table('chat_boxes')->where('id', $boxA->id)->where('pinned', true)->count());
    }

    /**
     * The conversation is resolved by `uid` only. A numeric primary key must
     * resolve exactly like a nonexistent identifier — even for the
     * conversation's true owner, in its own Business — for every action.
     */
    public function test_numeric_primary_key_cannot_resolve_a_chatbox_for_any_of_the_six_actions(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $box = $this->box($businessA, '15550001007', '15550009012');
        $numericId = (string) $box->id;

        $this->authenticateAs($customerA, ['chat_box']);

        foreach (['messages', 'notification', 'delete', 'block', 'pin'] as $action) {
            $this->postJson($this->conversationUrl($action, $workspaceA, $businessA, $numericId))
                ->assertNotFound();
        }

        $this->postJson($this->conversationUrl('reply', $workspaceA, $businessA, $numericId), ['message' => 'hi'])
            ->assertNotFound();

        $this->assertSame(1, DB::table('chat_boxes')->where('id', $box->id)->count());
        $this->assertSame(0, DB::table('chat_boxes')->where('id', $box->id)->where('pinned', true)->count());
        $this->assertSame(0, DB::table('blacklists')->where('number', $box->to)->count());
        $this->assertSame(0, DB::table('business_usage_reservations')->count());
        $this->assertSame(0, DB::table('reports')->count());
    }

    // ===================================================================
    // B. Identifier consistency
    // ===================================================================

    public function test_pinned_and_ajax_chat_list_data_id_uses_uid_data_box_id_uses_numeric_id(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $pinnedBox = $this->box($businessA, '15550001008', '15550009013', ['pinned' => true]);
        $unpinnedBox = $this->box($businessA, '15550001009', '15550009014');

        $this->authenticateAs($customerA, ['chat_box']);

        $index = $this->get($this->conversationUrl('index', $workspaceA, $businessA));
        $index->assertOk();
        $index->assertSee('data-id="' . $pinnedBox->uid . '"', false);
        $index->assertSee('data-box-id="' . $pinnedBox->id . '"', false);
        $index->assertDontSee('data-id="' . $pinnedBox->id . '"', false);

        $ajax = $this->post($this->conversationUrl('load', $workspaceA, $businessA));
        $ajax->assertOk();
        $ajax->assertSee('data-id="' . $unpinnedBox->uid . '"', false);
        $ajax->assertSee('data-box-id="' . $unpinnedBox->id . '"', false);
        $ajax->assertDontSee('data-id="' . $unpinnedBox->id . '"', false);
    }

    // ===================================================================
    // C. Permission — chat_box is checked before any conversation lookup
    // ===================================================================

    public function test_missing_chat_box_permission_denies_the_six_non_reply_actions(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $box = $this->box($businessA, '15550001010', '15550009015');

        // access_backend granted, chat_box withheld — isolates the
        // controller's own authorize() call. Non-JSON requests, so the real
        // 401 status is observable (the app renders JSON errors as 200).
        $this->authenticateAs($customerA, []);

        foreach (['messages', 'notification', 'delete', 'block', 'pin'] as $action) {
            $this->post($this->conversationUrl($action, $workspaceA, $businessA, $box->uid))->assertStatus(401);
        }

        $this->post($this->conversationUrl('load', $workspaceA, $businessA))->assertStatus(401);

        $this->assertSame(1, DB::table('chat_boxes')->where('id', $box->id)->count());
        $this->assertSame(0, DB::table('blacklists')->where('number', $box->to)->count());
        $this->assertSame(0, DB::table('chat_boxes')->where('id', $box->id)->where('pinned', true)->count());
    }

    /**
     * authorize('chat_box') runs before the conversation is resolved, so a
     * missing permission is the identical denial whether the uid names a real
     * conversation or none at all — the resolver is never reached.
     */
    public function test_reply_denies_actor_missing_permission_identically_regardless_of_uid_validity(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $realBox = $this->box($businessA, '15550001011', '15550009016');

        $this->authenticateAs($customerA, []);

        $real = $this->post($this->conversationUrl('reply', $workspaceA, $businessA, $realBox->uid), ['message' => 'hi']);
        $nonexistent = $this->post($this->conversationUrl('reply', $workspaceA, $businessA, 'nonexistent-' . uniqid()), ['message' => 'hi']);

        $real->assertStatus(401);
        $nonexistent->assertStatus(401);
        $this->assertSame($real->getContent(), $nonexistent->getContent());
        $this->assertSame(0, DB::table('business_usage_reservations')->count());
    }

    // ===================================================================
    // D. block() — same Business only
    // ===================================================================

    public function test_block_unsubscribes_only_the_blocking_businesss_own_contact_rows(): void
    {
        [[$customerA, $businessA, $workspaceA], [, $businessB]] = $this->twoTenantBusinesses();
        $phone = '15550003001';
        $boxA = $this->box($businessA, '15550001012', $phone);

        $contactA = $this->contact($businessA, $phone);
        $contactB = $this->contact($businessB, $phone);

        // A distinguishable updated_at proves Business B's row is untouched
        // byte for byte, not merely "still subscribed".
        DB::table('contacts')->where('id', $contactB->id)->update(['updated_at' => '2020-01-01 00:00:00']);
        $contactBBefore = DB::table('contacts')->where('id', $contactB->id)->value('updated_at');

        $this->authenticateAs($customerA, ['chat_box']);

        $this->postJson($this->conversationUrl('block', $workspaceA, $businessA, $boxA->uid))
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertSame('unsubscribe', DB::table('contacts')->where('id', $contactA->id)->value('status'));
        $this->assertSame('subscribe', DB::table('contacts')->where('id', $contactB->id)->value('status'));
        $this->assertSame($contactBBefore, DB::table('contacts')->where('id', $contactB->id)->value('updated_at'));

        $this->assertSame(1, DB::table('blacklists')->where('number', $phone)->where('business_id', $businessA->id)->count());
        $this->assertSame(0, DB::table('blacklists')->where('number', $phone)->where('business_id', $businessB->id)->count());
    }

    // ===================================================================
    // E. XSS / safe message rendering
    // ===================================================================
    //
    // Conversations contact activity timeline, stated rather than hidden:
    // stored history and live messages are no longer built into markup in the
    // browser at all. Opening a conversation (and a live Echo message for the
    // open one) fetches the `timeline` action, whose HTML Blade renders and
    // escapes on the server, and the page inserts it whole. The history and
    // Echo bubble builders — and safeTypedMediaParagraph(), which only they
    // used — are gone. The property these tests protect is unchanged and is
    // now proven where it lives: no stored message or media value ever reaches
    // the page unescaped, and the one client-built bubble left (the optimistic
    // send) still goes through safeMessageParagraph().

    public function test_safe_message_paragraph_helper_and_its_three_call_sites(): void
    {
        $source = file_get_contents(base_path('resources/views/customer/ChatBox/index.blade.php'));

        $this->assertSame(1, substr_count($source, 'function safeMessageParagraph(value) {'));
        $this->assertStringContainsString('return $("<p></p>").text(value);', $source);

        // 1 definition + the optimistic send: the only client-built bubble left.
        $this->assertSame(2, substr_count($source, 'safeMessageParagraph('));

        $helperStart = strpos($source, 'function safeMessageParagraph(value) {');
        $helperEnd = strpos($source, '}', $helperStart);
        $helperBody = substr($source, $helperStart, $helperEnd - $helperStart);
        $this->assertStringNotContainsString('if (', $helperBody);
        $this->assertStringNotContainsString('.html(', $helperBody);

        $this->assertStringContainsString('$content.append(safeMessageParagraph(messageValue));', $source);
        $this->assertStringNotContainsString('if (messageValue)', $source);

        // No stored message field is read in the page script at all…
        $this->assertStringNotContainsString('sms.message', $source);
        $this->assertStringNotContainsString('${sms.', $source);
        $this->assertStringNotContainsString('"<p>" + messageValue + "</p>"', $source);

        // …the only response fields inserted as HTML are the two panes the
        // server rendered. (The unread count used to be a third, written by the Echo handler; the live refresh now takes the whole
        // row from the server's own `_chat_row` markup instead.)
        preg_match_all('/\.html\(response\.([a-z_]+)\)/', $source, $inserted);
        $fields = array_values(array_unique($inserted[1]));
        sort($fields);
        $this->assertSame(['context', 'timeline'], $fields);
        $this->assertStringContainsString('$(".chat_history").html(response.timeline);', $source);
        $this->assertStringContainsString('$("#conversation-context").html(response.context);', $source);

        // And the server partials never echo raw.
        foreach (['_timeline', '_context', '_chat_row'] as $partial) {
            $this->assertStringNotContainsString('{!!', file_get_contents(base_path("resources/views/customer/ChatBox/partials/{$partial}.blade.php")), $partial);
        }
    }

    /**
     * Renders the real, Business-scoped inbox and a real timeline over
     * authenticated requests, with hostile message text and media stored, so
     * escaping is proven on the actual output — not only in the source.
     */
    public function test_rendered_index_response_contains_the_safe_seam_and_not_the_original_unsafe_patterns(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $this->authenticateAs($customerA, ['chat_box']);

        $html = $this->get($this->conversationUrl('index', $workspaceA, $businessA))->assertOk()->getContent();

        $this->assertStringContainsString('function safeMessageParagraph(value)', $html);
        $this->assertStringContainsString('$content.append(safeMessageParagraph(messageValue));', $html);
        $this->assertStringNotContainsString('${sms.message}', $html);
        $this->assertStringNotContainsString('${sms.media_url}', $html);
        $this->assertStringNotContainsString('"<p>" + messageValue + "</p>"', $html);

        $box = $this->box($businessA, '15550001099', '15550009099');
        ChatBoxMessage::create(['box_id' => $box->id, 'message' => '<script>alert("x")</script><img src=x onerror=alert(1)>', 'direction' => 'incoming', 'media_url' => 'javascript:alert(2)']);
        ChatBoxMessage::create(['box_id' => $box->id, 'message' => 'photo', 'direction' => 'incoming', 'media_url' => 'https://media.example.test/a.png" onerror="alert(3)']);

        $timeline = $this->postJson($this->conversationUrl('timeline', $workspaceA, $businessA, $box->uid))->assertOk()->json('timeline');

        $this->assertStringContainsString('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;&lt;img src=x onerror=alert(1)&gt;', $timeline);
        $this->assertStringNotContainsString('<script>', $timeline);
        $this->assertStringNotContainsString('<img src=x', $timeline);
        $this->assertStringNotContainsString('javascript:', $timeline, 'A media URL that is not http(s) is never rendered.');
        $this->assertStringNotContainsString('" onerror="', $timeline, 'A media URL cannot break out of its attribute.');
        $this->assertStringContainsString('src="https://media.example.test/a.png&quot; onerror=&quot;alert(3)"', $timeline);
    }

    // ===================================================================
    // F. Media rendering
    // ===================================================================

    public function test_safe_typed_media_paragraph_helper_and_its_call_sites(): void
    {
        $source = file_get_contents(base_path('resources/views/customer/ChatBox/index.blade.php'));

        // Stored media is rendered by the server now; the client helper is gone.
        $this->assertSame(0, substr_count($source, 'safeTypedMediaParagraph('));
        $this->assertSame(0, substr_count($source, 'isImageOrVideo('));

        $timeline = file_get_contents(base_path('resources/views/customer/ChatBox/partials/_timeline.blade.php'));
        $this->assertStringContainsString("preg_match('#^(https?://|/)#i', \$url) === 1", $timeline);
        $this->assertSame(3, substr_count($timeline, 'src="{{ $url }}"'), 'Video, audio and image each set src through an escaped echo.');

        // The optimistic send keeps its exact, attribute-only image.
        $this->assertStringContainsString('if (response.media_url) {', $source);
        $this->assertStringContainsString('.attr("src", response.media_url)', $source);
        $this->assertStringContainsString('.attr("alt", "media")', $source);
        $this->assertStringContainsString('.attr("style", "max-width:200px; max-height:200px;")', $source);
        $this->assertSame(1, substr_count($source, 'max-width:200px; max-height:200px;'));

        $this->assertStringNotContainsString('${sms.media_url}', $source);
    }

    // ===================================================================
    // G. Structure/order
    // ===================================================================

    public function test_structure_and_order_are_preserved_per_rendering_path(): void
    {
        $source = file_get_contents(base_path('resources/views/customer/ChatBox/index.blade.php'));

        // The unread counter is no longer patched in by the Echo handler: the live refresh re-reads the row the server renders.
        $this->assertStringNotContainsString('$counter.html(response.notification);', $source);
        $this->assertStringContainsString('inboxLive.refreshNow();', $source);

        $this->assertSame(2, substr_count($source, "@if(config('broadcasting.connections.pusher.app_id'))"));
        $this->assertSame(2, substr_count($source, '@endif'));

        // Timeline (was the client-side history): media -> message -> time.
        $timeline = file_get_contents(base_path('resources/views/customer/ChatBox/partials/_timeline.blade.php'));
        $sms = substr($timeline, (int) strpos($timeline, '<div class="chat {{')); // the SMS bubble; the email card above it has its own order
        $this->assertTrue(strpos($sms, 'timeline-media') < strpos($sms, '{{ $item->body }}'));
        $this->assertTrue(strpos($sms, '{{ $item->body }}') < strpos($sms, 'timeline-message-meta'));
        $this->assertStringContainsString("{{ \$item->isInbound() ? 'chat-left' : '' }}", $timeline);

        // Optimistic send: message always -> optional media -> no time.
        $optimisticStart = strpos($source, 'let chatHistory = $(".chat_history");');
        $optimisticEnd = strpos($source, 'message.val("");', $optimisticStart);
        $this->assertNotFalse($optimisticStart, 'Optimistic block start anchor not found.');
        $this->assertNotFalse($optimisticEnd, 'Optimistic block end anchor not found.');
        $optimisticRegion = substr($source, $optimisticStart, $optimisticEnd - $optimisticStart);

        $this->assertTrue(strpos($optimisticRegion, 'safeMessageParagraph(messageValue)') < strpos($optimisticRegion, '.attr("src", response.media_url)'));
        $this->assertStringNotContainsString('chat-time', $optimisticRegion);
        $this->assertStringContainsString('if (response.media_url) {', $optimisticRegion);

        // Echo: the open conversation reloads its server-rendered timeline;
        // any other conversation only gets its unread count.
        $echoStart = strpos($source, 'Echo.private(');
        $echoEnd = strpos($source, '@endif', $echoStart);
        $this->assertNotFalse($echoStart, 'Echo block start anchor not found.');
        $echoRegion = substr($source, $echoStart, $echoEnd - $echoStart);

        // An Echo event runs the same refresh as polling (open thread + list), through the Business-scoped routes, not a hand-built path.
        $this->assertStringContainsString('inboxLive.refreshNow();', $echoRegion);
        $this->assertStringNotContainsString('sms.', $echoRegion);
    }

    // ===================================================================
    // H. RFC-005 reply preservation
    // ===================================================================

    public function test_reply_foreign_chatbox_with_valid_idempotency_token_denied_before_any_billing_side_effect(): void
    {
        [[$customerA, $businessA, $workspaceA], [, $businessB]] = $this->twoTenantBusinesses();
        $foreignBox = $this->box($businessB, '15550002005', '15550005001');

        $this->authenticateAs($customerA, ['chat_box']);

        $this->postJson($this->conversationUrl('reply', $workspaceA, $businessA, $foreignBox->uid), [
            'message' => 'A real message with a valid token.',
            'idempotency_token' => (string) Str::uuid(),
        ])->assertNotFound();

        $this->assertSame(0, DB::table('business_usage_reservations')->count());
        $this->assertSame(0, DB::table('reports')->count());
        $this->assertSame(0, ChatBoxMessage::where('box_id', $foreignBox->id)->count());
    }

    // ===================================================================
    // I. messages() raw serialization preservation
    // ===================================================================

    public function test_messages_preserves_raw_db_serialization_and_ascending_order(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $box = $this->box($businessA, '15550001013', '15550004001');

        $firstCreatedAt = '2024-01-01 10:00:00';
        $secondCreatedAt = '2024-01-01 10:05:00';

        // Out of chronological order, to prove ORDER BY created_at drives it.
        DB::table('chat_box_messages')->insert([
            [
                'box_id' => $box->id, 'message' => 'Second chronologically', 'media_url' => null,
                'sms_type' => 'sms', 'send_by' => 'to', 'direction' => 'incoming',
                'created_at' => $secondCreatedAt, 'updated_at' => $secondCreatedAt,
            ],
            [
                'box_id' => $box->id, 'message' => 'First chronologically', 'media_url' => null,
                'sms_type' => 'sms', 'send_by' => 'from', 'direction' => 'outgoing',
                'created_at' => $firstCreatedAt, 'updated_at' => $firstCreatedAt,
            ],
        ]);

        $this->authenticateAs($customerA, ['chat_box']);

        $data = $this->postJson($this->conversationUrl('messages', $workspaceA, $businessA, $box->uid))
            ->assertOk()
            ->json();

        $this->assertSame('success', $data['status']);
        $this->assertCount(2, $data['data']);
        $this->assertArrayHasKey('pinned', $data);
        $this->assertSame($firstCreatedAt, $data['data'][0]['created_at']);
        $this->assertSame($secondCreatedAt, $data['data'][1]['created_at']);

        // Raw query-builder "Y-m-d H:i:s", not a Carbon ISO-8601 string.
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $data['data'][0]['created_at']);

        foreach (['id', 'box_id', 'message', 'media_url', 'sms_type', 'direction', 'sending_server_id', 'send_by', 'created_at', 'updated_at'] as $column) {
            $this->assertArrayHasKey($column, $data['data'][0]);
        }
    }

    // ===================================================================
    // J. Slice 2B tenancy — every role, and every way out of the Business
    // ===================================================================

    // Every role that may work a Business's inbox runs EVERY action in it —
    // index, load, messages, notification, pin, reply, block, delete — not
    // a sample. assertEveryActionWorks() is the single definition.

    public function test_the_owner_can_run_every_conversation_action(): void
    {
        $fx = $this->sendableBusiness();
        $this->authenticateAs($fx['customer'], ['chat_box']);

        $this->assertEveryActionWorks($fx);
    }

    public function test_a_workspace_admin_can_work_the_business_inbox(): void
    {
        $fx = $this->sendableBusiness();

        $admin = $this->createCustomer();
        $this->member($fx['workspace'], $admin->user, WorkspaceMembershipRole::Admin, WorkspaceBusinessAccessScope::All);
        $this->authenticateAs($admin, ['chat_box']);

        $this->assertEveryActionWorks($fx);
    }

    public function test_selected_staff_can_run_every_conversation_action_in_their_business(): void
    {
        $fx = $this->sendableBusiness();

        $staff = $this->createCustomer();
        $membership = $this->member($fx['workspace'], $staff->user, WorkspaceMembershipRole::Staff, WorkspaceBusinessAccessScope::Selected);
        $this->assign($membership, $fx['business']);
        $this->authenticateAs($staff, ['chat_box']);

        $this->assertEveryActionWorks($fx);
    }

    /**
     * While viewing, every action works inside the viewed Business except
     * delete: the view-as contract prohibits deleting data, and its route
     * classifier refuses any non-GET `.delete` route — this one included.
     */
    public function test_view_as_can_run_every_non_deleting_action_in_the_viewed_business(): void
    {
        $fx = $this->sendableBusiness('14155550100', WorkspacePlanTier::Agency);
        $this->authenticateAs($fx['customer']);
        $this->startViewAs($fx['workspace'], $fx['business'], 'Slice 2B every-action check.')->assertRedirect();

        $this->assertEveryActionWorks($fx, canDelete: false);
    }

    public function test_business_scoped_staff_work_only_their_assigned_business(): void
    {
        [$owner, $businessA, $workspace] = $this->tenant(WorkspacePlanTier::Agency, 'Client A ' . uniqid(), 'Agency ' . uniqid());
        $businessB = $this->createIndependentWorkspaceBusiness(businessName: 'Client B ' . uniqid())['business'];
        $boxA = $this->box($businessA, '15550102001', '15550109002');
        $boxB = $this->box($businessB, '15550102002', '15550109003');

        $staff = $this->createCustomer();
        $membership = $this->member($workspace, $staff->user, WorkspaceMembershipRole::Staff, WorkspaceBusinessAccessScope::Selected);
        $this->assign($membership, $businessA);
        $this->authenticateAs($staff, ['chat_box']);

        $this->postJson($this->conversationUrl('messages', $workspace, $businessA, $boxA->uid))
            ->assertOk()
            ->assertJson(['status' => 'success']);

        // The unassigned sibling is refused even with its own correct pair.
        $this->postJson($this->conversationUrl('messages', $workspace, $businessB, $boxB->uid))->assertNotFound();
    }

    /**
     * The Agency case the slice exists for: one actor, two client
     * Businesses, two completely isolated inboxes.
     */
    public function test_the_same_actor_inside_business_a_cannot_reach_business_bs_conversation(): void
    {
        [$owner, $businessA, $workspace] = $this->tenant(WorkspacePlanTier::Agency, 'Client A ' . uniqid(), 'Agency ' . uniqid());
        $clientB = $this->createIndependentWorkspaceBusiness(businessName: 'Client B ' . uniqid());
        $this->assignTier($clientB['workspace'], WorkspacePlanTier::Agency);
        $this->member($clientB['workspace'], $owner->user, WorkspaceMembershipRole::Admin);
        $businessB = $clientB['business'];
        $workspaceB = $clientB['workspace'];
        $boxB = $this->box($businessB, '15550103001', '15550109004');

        $this->authenticateAs($owner, ['chat_box']);

        foreach (['messages', 'notification', 'delete', 'block', 'pin'] as $action) {
            $this->postJson($this->conversationUrl($action, $workspace, $businessA, $boxB->uid))->assertNotFound();
        }

        $this->postJson($this->conversationUrl('reply', $workspace, $businessA, $boxB->uid), ['message' => 'x'])->assertNotFound();

        // B's own inbox, addressed as B, still works for the same actor.
        $this->postJson($this->conversationUrl('messages', $workspaceB, $businessB, $boxB->uid))->assertOk();

        $this->assertSame(1, DB::table('chat_boxes')->where('id', $boxB->id)->count());
        $this->assertSame(0, DB::table('blacklists')->count());
    }

    public function test_a_foreign_workspace_and_a_mismatched_pair_are_both_refused(): void
    {
        [[$customerA, , $workspaceA], [, $businessB, $workspaceB]] = $this->twoTenantBusinesses();
        $boxB = $this->box($businessB, '15550104001', '15550109005');

        $this->authenticateAs($customerA, ['chat_box']);

        // B's genuine pair: A has no access to that Workspace.
        $this->postJson($this->conversationUrl('messages', $workspaceB, $businessB, $boxB->uid))->assertNotFound();

        // A's Workspace with B's Business uid: the Business is not inside it.
        $this->postJson($this->conversationUrl('messages', $workspaceA, $businessB, $boxB->uid))->assertNotFound();
    }

    /**
     * §3 — a NULL-business legacy conversation is preserved and reachable
     * from NO Business route, even by the customer who owns it.
     */
    public function test_a_null_business_legacy_conversation_is_refused_by_every_business_route(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $legacy = $this->box($businessA, '15550105001', '15550109006', ['business_id' => null, 'pinned' => true]);
        $legacyUnpinned = $this->box($businessA, '15550105002', '15550109007', ['business_id' => null]);

        $this->authenticateAs($customerA, ['chat_box']);

        foreach (['messages', 'notification', 'delete', 'block', 'pin'] as $action) {
            $this->postJson($this->conversationUrl($action, $workspaceA, $businessA, $legacy->uid))->assertNotFound();
        }

        $this->postJson($this->conversationUrl('reply', $workspaceA, $businessA, $legacy->uid), ['message' => 'x'])->assertNotFound();

        $this->get($this->conversationUrl('index', $workspaceA, $businessA))->assertOk()->assertDontSee($legacy->uid, false);
        $this->post($this->conversationUrl('load', $workspaceA, $businessA))->assertOk()->assertDontSee($legacyUnpinned->uid, false);

        // Preserved, never deleted.
        $this->assertSame(2, DB::table('chat_boxes')->whereNull('business_id')->count());
    }

    /**
     * §9 — while viewing a client, only that client's conversations exist.
     * Non-JSON requests: the view-as middleware's own 404 is observed
     * directly, not through the JSON exception renderer.
     */
    public function test_view_as_reaches_only_the_viewed_business(): void
    {
        [$owner, $businessA, $workspace] = $this->tenant(WorkspacePlanTier::Agency, 'Client A ' . uniqid(), 'Agency ' . uniqid());
        $businessB = $this->createIndependentWorkspaceBusiness(businessName: 'Client B ' . uniqid())['business'];
        $boxA = $this->box($businessA, '15550106001', '15550109008');
        $boxB = $this->box($businessB, '15550106002', '15550109009');

        $this->authenticateAs($owner);
        $this->startViewAs($workspace, $businessA, 'Slice 2B conversations check.')->assertRedirect();

        $this->post($this->conversationUrl('messages', $workspace, $businessA, $boxA->uid))->assertOk();
        $this->post($this->conversationUrl('messages', $workspace, $businessB, $boxB->uid))->assertNotFound();
        $this->get($this->conversationUrl('index', $workspace, $businessB))->assertNotFound();

        // The menu's Inbox, while viewing, is the viewed Business's inbox.
        $links = $this->menuLinks($this->home()->assertOk()->getContent());
        $this->assertContains($this->conversationUrl('index', $workspace, $businessA), $links);
        $this->assertNotContains($this->conversationUrl('index', $workspace, $businessB), $links);

        // The flat redirector is outside the viewed Business and denied.
        $this->get('/chat-box')->assertNotFound();
    }

    // ===================================================================
    // K. §10 — who a conversation is with, without leaking
    // ===================================================================

    // Every display name below is at most 15 characters: the list truncates
    // names at 15, so a longer "must not see" name would pass vacuously.

    public function test_a_same_phone_contact_in_another_business_never_leaks_its_name(): void
    {
        [[$customerA, $businessA, $workspaceA], [, $businessB]] = $this->twoTenantBusinesses();

        $pinnedPhone = '15550201001';
        $listedPhone = '15550201002';
        $controlPhone = '15550201003';
        $this->box($businessA, '15550201900', $pinnedPhone, ['pinned' => true]);
        $this->box($businessA, '15550201901', $listedPhone);
        $this->box($businessA, '15550201902', $controlPhone);

        $this->namedContact($businessB, $pinnedPhone, 'LeakPinned');
        $this->namedContact($businessB, $listedPhone, 'LeakListed');

        // Positive control: the same list DOES render a name when it is
        // this Business's own — so the absences below are real.
        $this->namedContact($businessA, $controlPhone, 'OwnControl');

        $this->authenticateAs($customerA, ['chat_box']);

        $this->get($this->conversationUrl('index', $workspaceA, $businessA))
            ->assertOk()
            ->assertDontSee('LeakPinned')
            ->assertSee($pinnedPhone);

        $this->post($this->conversationUrl('load', $workspaceA, $businessA))
            ->assertOk()
            ->assertSee('OwnControl')
            ->assertDontSee('LeakListed')
            ->assertSee($listedPhone);
    }

    public function test_exactly_one_same_business_contact_shows_its_name(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $phone = '15550202001';
        $this->box($businessA, '15550202900', $phone, ['pinned' => true]);
        $this->namedContact($businessA, $phone, 'AlphaName');

        $this->authenticateAs($customerA, ['chat_box']);

        $this->get($this->conversationUrl('index', $workspaceA, $businessA))
            ->assertOk()
            ->assertSee('AlphaName');
    }

    /**
     * Two same-Business Contacts on one number: neither name is guessed.
     */
    public function test_duplicate_same_business_contacts_fall_back_to_the_phone_number(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $phone = '15550203001';
        $this->box($businessA, '15550203900', $phone, ['pinned' => true]);
        $this->box($businessA, '15550203901', $phone);
        $this->namedContact($businessA, $phone, 'DupFirst');
        $this->namedContact($businessA, $phone, 'DupSecond');

        $this->authenticateAs($customerA, ['chat_box']);

        $this->get($this->conversationUrl('index', $workspaceA, $businessA))
            ->assertOk()
            ->assertDontSee('DupFirst')
            ->assertDontSee('DupSecond')
            ->assertSee($phone);

        $this->post($this->conversationUrl('load', $workspaceA, $businessA))
            ->assertOk()
            ->assertDontSee('DupFirst')
            ->assertDontSee('DupSecond')
            ->assertSee($phone);
    }

    public function test_a_conversation_with_no_contact_still_renders_its_number(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $phone = '15550204001';
        $this->box($businessA, '15550204900', $phone, ['pinned' => true]);

        $this->authenticateAs($customerA, ['chat_box']);

        $this->get($this->conversationUrl('index', $workspaceA, $businessA))->assertOk()->assertSee($phone);
        $this->assertSame(0, Contacts::query()->count(), 'No Contact is ever created for a conversation.');
    }

    // ===================================================================
    // L. §11 — block() targets the external party, in one Business
    // ===================================================================

    /**
     * The regression the task names: a conversation that STARTED with an
     * inbound message must block the external sender — never the Business's
     * own receiving number.
     */
    public function test_blocking_an_inbound_created_conversation_blocks_the_external_sender(): void
    {
        $fx = $this->sendableBusiness();
        $external = '14155557001';

        DLRController::inboundDLR($external, 'hello', $fx['server'], 0, $fx['number']->number);

        $box = ChatBox::query()->where('business_id', $fx['business']->id)->firstOrFail();
        $this->assertSame($fx['number']->number, $box->from, 'from is the Business receiving number.');
        $this->assertSame($external, $box->to, 'to is the external sender.');

        $this->authenticateAs($fx['customer'], ['chat_box']);

        $this->postJson($this->conversationUrl('block', $fx['workspace'], $fx['business'], $box->uid))->assertOk();

        $this->assertSame(1, DB::table('blacklists')->where('number', $external)->count());
        $this->assertSame(0, DB::table('blacklists')->where('number', $fx['number']->number)->count(), 'The Business number is never a blacklist target.');
    }

    public function test_block_persists_the_business_owner_not_the_acting_staff_member(): void
    {
        [$owner, $business, $workspace] = $this->tenant(WorkspacePlanTier::Core, 'Owner Co ' . uniqid(), 'Owner WS ' . uniqid());
        $box = $this->box($business, '15550301001', '15550309001');

        $staff = $this->createCustomer();
        $membership = $this->member($workspace, $staff->user, WorkspaceMembershipRole::Staff, WorkspaceBusinessAccessScope::Selected);
        $this->assign($membership, $business);
        $this->authenticateAs($staff, ['chat_box']);

        $this->postJson($this->conversationUrl('block', $workspace, $business, $box->uid))->assertOk();

        $row = DB::table('blacklists')->where('number', $box->to)->first();
        $this->assertSame((int) $business->customer_id, (int) $row->user_id, 'Persisted against the Business owner.');
        $this->assertNotSame((int) $staff->user_id, (int) $row->user_id, 'Never the staff member.');
        $this->assertSame((int) $business->id, (int) $row->business_id);
    }

    public function test_block_unsubscribes_every_duplicate_contact_inside_the_same_business(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $phone = '15550302001';
        $box = $this->box($businessA, '15550302900', $phone);
        $first = $this->contact($businessA, $phone);
        $second = $this->contact($businessA, $phone);

        $this->authenticateAs($customerA, ['chat_box']);
        $this->postJson($this->conversationUrl('block', $workspaceA, $businessA, $box->uid))->assertOk();

        $this->assertSame('unsubscribe', DB::table('contacts')->where('id', $first->id)->value('status'));
        $this->assertSame('unsubscribe', DB::table('contacts')->where('id', $second->id)->value('status'));
    }

    // ===================================================================
    // M. §6 — compose accepts only this Business's own resources
    // ===================================================================

    public function test_a_foreign_sending_server_is_rejected(): void
    {
        $fxA = $this->sendableBusiness();
        $fxB = $this->sendableBusiness('14155550200');
        $this->stubProviderDelivers();

        $this->authenticateAs($fxA['customer'], ['chat_box']);

        $this->post($this->conversationUrl('sent', $fxA['workspace'], $fxA['business']), $this->composePayload($fxA, [
            'sending_server' => $fxB['server']->id,
        ]))->assertRedirect()->assertSessionHas('status', 'error');

        $this->assertSame(0, ChatBox::query()->count());
    }

    public function test_a_foreign_phone_number_is_rejected_as_the_sender(): void
    {
        $fxA = $this->sendableBusiness();
        $fxB = $this->sendableBusiness('14155550200');
        $this->stubProviderDelivers();

        $this->authenticateAs($fxA['customer'], ['chat_box']);

        $this->post($this->conversationUrl('sent', $fxA['workspace'], $fxA['business']), $this->composePayload($fxA, [
            'sender_id' => $fxB['number']->number,
        ]))->assertRedirect()->assertSessionHas('status', 'error');

        $this->assertSame(0, ChatBox::query()->count());
    }

    public function test_a_foreign_sender_identity_is_rejected(): void
    {
        $fxA = $this->sendableBusiness();
        $fxB = $this->sendableBusiness('14155550200');
        $this->stubProviderDelivers();

        Senderid::create([
            'user_id' => $fxB['owner']->id,
            'business_id' => $fxB['business']->id,
            'sender_id' => '14155550777',
            'status' => 'active',
            'price' => 0,
            'billing_cycle' => 'monthly',
            'frequency_amount' => 1,
            'frequency_unit' => 'month',
        ]);

        $this->authenticateAs($fxA['customer'], ['chat_box']);

        $this->post($this->conversationUrl('sent', $fxA['workspace'], $fxA['business']), $this->composePayload($fxA, [
            'sender_id' => '14155550777',
        ]))->assertRedirect()->assertSessionHas('status', 'error');

        $this->assertSame(0, ChatBox::query()->count());
    }

    /**
     * The compose screen loads template text through B1's Business-scoped
     * endpoint, which finds only the selected Business's own templates.
     */
    public function test_a_foreign_template_is_not_found_through_the_compose_template_fetch(): void
    {
        // A is sendable so its compose page (which needs an active
        // subscription) renders rather than redirecting.
        $fxA = $this->sendableBusiness();
        [$customerA, $businessA, $workspaceA] = [$fxA['customer'], $fxA['business'], $fxA['workspace']];
        [, $businessB] = $this->tenant(WorkspacePlanTier::Core, 'Bravo Studio ' . uniqid(), 'Bravo ' . uniqid());

        $own = Templates::create(['name' => 'OwnTemplateAlpha', 'user_id' => $businessA->customer_id, 'business_id' => $businessA->id, 'message' => 'own text', 'status' => true]);
        $foreign = Templates::create(['name' => 'ForeignTemplateBravo', 'user_id' => $businessB->customer_id, 'business_id' => $businessB->id, 'message' => 'foreign text', 'status' => true]);

        $this->authenticateAs($customerA);

        $fetch = fn (Templates $template) => $this->postJson(route('customer.workspaces.businesses.outreach.templates.show_data', [$workspaceA->uid, $businessA->uid, $template->id]));

        $fetch($own)->assertOk()->assertJson(['status' => 'success', 'message' => 'own text']);
        $fetch($foreign)->assertOk()->assertJson(['status' => 'error'])->assertDontSee('foreign text');

        // And neither compose surface ever offers another Business's template.
        foreach (['index', 'new'] as $page) {
            $this->get($this->conversationUrl($page, $workspaceA, $businessA))
                ->assertOk()
                ->assertSee('OwnTemplateAlpha')
                ->assertDontSee('ForeignTemplateBravo');
        }
    }

    /**
     * §6 — a staff member composes; the conversation belongs to the Business
     * and its owning customer, never to the staff member.
     */
    public function test_staff_compose_persists_the_business_owner_and_the_business(): void
    {
        $fx = $this->sendableBusiness();
        $this->stubProviderDelivers();

        $staff = $this->createCustomer();
        $membership = $this->member($fx['workspace'], $staff->user, WorkspaceMembershipRole::Staff, WorkspaceBusinessAccessScope::Selected);
        $this->assign($membership, $fx['business']);
        $this->authenticateAs($staff, ['chat_box']);

        $this->post($this->conversationUrl('sent', $fx['workspace'], $fx['business']), $this->composePayload($fx))
            ->assertRedirect($this->conversationUrl('index', $fx['workspace'], $fx['business']));

        $box = ChatBox::query()->firstOrFail();
        $this->assertSame((int) $fx['business']->id, (int) $box->business_id);
        $this->assertSame((int) $fx['owner']->id, (int) $box->user_id);
        $this->assertNotSame((int) $staff->user_id, (int) $box->user_id);
    }

    // ===================================================================
    // N. §4/§5 — producers, orientation, and one thread per real pair
    // ===================================================================

    public function test_business_compose_writes_the_business_and_the_domain_orientation(): void
    {
        $fx = $this->sendableBusiness();
        $this->stubProviderDelivers();
        $this->authenticateAs($fx['customer'], ['chat_box']);

        $this->post($this->conversationUrl('sent', $fx['workspace'], $fx['business']), $this->composePayload($fx, ['recipient' => '4155557100']))
            ->assertRedirect();

        $box = ChatBox::query()->firstOrFail();
        $this->assertSame((int) $fx['business']->id, (int) $box->business_id);
        $this->assertSame($fx['number']->number, $box->from, 'from = the Business sender identity.');
        $this->assertSame('14155557100', $box->to, 'to = the typed recipient.');
    }

    public function test_an_authoritative_inbound_writes_the_receiving_numbers_business(): void
    {
        $fx = $this->sendableBusiness();

        DLRController::inboundDLR('14155557200', 'hi', $fx['server'], 0, $fx['number']->number);

        $box = ChatBox::query()->firstOrFail();
        $this->assertSame((int) $fx['business']->id, (int) $box->business_id);
        $this->assertSame($fx['number']->number, $box->from);
        $this->assertSame('14155557200', $box->to);
    }

    /**
     * A receiving number that carries no Business cannot prove which of
     * the customer's Businesses the conversation belongs to. NULL, never a
     * guess — and so invisible to every Business route.
     */
    public function test_an_inbound_whose_number_carries_no_business_writes_null(): void
    {
        $fx = $this->sendableBusiness();
        $fx['number']->update(['business_id' => null]);

        DLRController::inboundDLR('14155557300', 'hi', $fx['server'], 0, $fx['number']->number);

        $box = ChatBox::query()->firstOrFail();
        $this->assertNull($box->business_id);
    }

    public function test_an_inbound_whose_number_names_another_customers_business_writes_null(): void
    {
        $fx = $this->sendableBusiness();
        $other = $this->sendableBusiness('14155550300');

        // Corrupt data: the number is this customer's, its business_id is not.
        $fx['number']->update(['business_id' => $other['business']->id]);

        DLRController::inboundDLR('14155557400', 'hi', $fx['server'], 0, $fx['number']->number);

        $box = ChatBox::query()->where('user_id', $fx['owner']->id)->firstOrFail();
        $this->assertNull($box->business_id, 'A Business that is not the customer\'s is never written.');
    }

    /**
     * Outbound first, then the contact replies: one thread.
     */
    public function test_an_outbound_created_conversation_and_the_inbound_reply_converge(): void
    {
        $fx = $this->sendableBusiness();
        $this->stubProviderDelivers();
        $this->authenticateAs($fx['customer'], ['chat_box']);

        $this->post($this->conversationUrl('sent', $fx['workspace'], $fx['business']), $this->composePayload($fx, ['recipient' => '4155557500']))
            ->assertRedirect();

        DLRController::inboundDLR('14155557500', 'reply from the contact', $fx['server'], 0, $fx['number']->number);

        $this->assertSame(1, ChatBox::query()->count(), 'Never two mirrored threads.');
        $box = ChatBox::query()->firstOrFail();
        $this->assertSame(['incoming', 'outgoing'], ChatBoxMessage::where('box_id', $box->id)->pluck('direction')->sort()->values()->all());
    }

    /**
     * Inbound first, then the Business replies: one thread.
     */
    public function test_an_inbound_created_conversation_and_the_business_reply_converge(): void
    {
        $fx = $this->sendableBusiness();
        $this->stubProviderDelivers();

        DLRController::inboundDLR('14155557600', 'hello business', $fx['server'], 0, $fx['number']->number);
        $box = ChatBox::query()->firstOrFail();

        $this->authenticateAs($fx['customer'], ['chat_box']);
        $this->postJson($this->conversationUrl('reply', $fx['workspace'], $fx['business'], $box->uid), [
            'message' => 'thanks for writing',
            'idempotency_token' => (string) Str::uuid(),
        ])->assertOk()->assertJson(['status' => 'success']);

        $this->assertSame(1, ChatBox::query()->count(), 'The reply joins the inbound thread.');
        $this->assertSame((int) $fx['business']->id, (int) ChatBox::query()->value('business_id'), 'And keeps its Business.');
        $this->assertSame(2, ChatBoxMessage::where('box_id', $box->id)->count());
    }

    /**
     * The inbound keyword auto-reply's way into the conversation. inboundDLR()
     * builds its own `new Campaigns()`, so an end-to-end run would reach a
     * live provider; the repository half is proven here directly, the way the
     * M5 suite drives quickSend(): `conversation_business_id` lands the reply
     * on the inbound thread, and is read for that identity ONLY.
     */
    public function test_an_auto_reply_carrying_conversation_business_id_joins_the_inbound_thread(): void
    {
        $fx = $this->sendableBusiness();
        DLRController::inboundDLR('14155557990', 'hi', $fx['server'], 0, $fx['number']->number);
        $inbound = ChatBox::query()->firstOrFail();

        $stub = \Mockery::mock(Campaigns::class)->makePartial();
        $stub->shouldReceive('sendPlainSMS')->andReturn((object) [
            'id' => 1, 'uid' => (string) Str::uuid(), 'status' => 'Delivered', 'customer_status' => 'Delivered',
            'cost' => 0, 'sms_count' => 1, 'media_url' => null,
        ]);

        $response = app(\App\Repositories\Eloquent\EloquentCampaignRepository::class)->quickSend($stub, [
            'user' => $fx['owner'],
            'sender_id' => $fx['number']->number,
            'phone_number' => $fx['number']->number,
            'conversation_business_id' => $fx['business']->id,
            'originator' => 'phone_number',
            'sms_type' => 'plain',
            'message' => 'Thanks — keyword received.',
            'recipient' => '4155557990',
            'country_code' => '1',
            'region_code' => 'US',
            'sending_server' => $fx['server']->id,
        ]);

        $this->assertSame('success', $response->getData()->status);
        $this->assertSame($fx['business']->id, $stub->switchBusinessId, 'The service switch is judged on the thread the reply joins.');
        $this->assertSame(1, ChatBox::query()->count(), 'The auto-reply joins the thread the inbound message opened.');
        $this->assertSame(2, ChatBoxMessage::where('box_id', $inbound->id)->count());
    }

    public function test_conversation_business_id_never_changes_how_an_auto_reply_is_delivered(): void
    {
        $fx = $this->sendableBusiness();

        // A legacy gateway the Business has NOT been assigned. As `business_id`
        // it would be refused by quickSend()'s Business gate; as
        // `conversation_business_id` the delivery path is exactly the
        // pre-2B one.
        $legacyServer = SendingServer::create([
            'name' => 'Legacy keyword gateway ' . uniqid(), 'user_id' => $fx['owner']->id,
            'settings' => SendingServer::TYPE_TWILIO, 'status' => true, 'two_way' => true, 'plain' => true,
        ]);

        $stub = \Mockery::mock(Campaigns::class)->makePartial();
        $stub->shouldReceive('sendPlainSMS')->andReturn((object) [
            'id' => 1, 'uid' => (string) Str::uuid(), 'status' => 'Delivered', 'customer_status' => 'Delivered',
            'cost' => 0, 'sms_count' => 1, 'media_url' => null,
        ]);

        $payload = fn (string $key) => [
            'user' => $fx['owner'],
            'sender_id' => $fx['number']->number,
            'phone_number' => $fx['number']->number,
            $key => $fx['business']->id,
            'originator' => 'phone_number',
            'sms_type' => 'plain',
            'message' => 'Auto reply ' . $key,
            'recipient' => '4155557991',
            'country_code' => '1',
            'region_code' => 'US',
            'sending_server' => $legacyServer->id,
        ];

        $repository = app(\App\Repositories\Eloquent\EloquentCampaignRepository::class);

        // Control: the Business gate DOES refuse this server for `business_id`.
        $this->assertSame('error', $repository->quickSend($stub, $payload('business_id'))->getData()->status);

        $delivered = $repository->quickSend($stub, $payload('conversation_business_id'));

        $this->assertSame('success', $delivered->getData()->status);
        $box = ChatBox::query()->firstOrFail();
        $this->assertSame((int) $fx['business']->id, (int) $box->business_id);
        $this->assertSame((int) $legacyServer->id, (int) $box->sending_server_id);
    }

    // -------------------------------------------------------------------
    // Contract 06 — `conversation_business_id` is internal-only. It files the
    // two-way conversation AND (since Contract 06) derives its Location, so it
    // is exactly as tenancy-bearing as `business_id`. Every attempt below
    // would open a thread inside the victim's Business — and stamp the
    // victim's Location on it — if the controller strip or the repository
    // guard were missing: the provider always delivers.
    // -------------------------------------------------------------------

    public function test_a_customer_http_quick_send_strips_a_forged_conversation_business_id(): void
    {
        $attacker = $this->sendableBusiness();
        $victim = $this->sendableBusiness('14155550300');
        $victimLocationId = $this->singleActiveLocation($victim['business']);
        $this->coverPlainSms($attacker);
        $this->stubProviderDelivers();

        // A fresh Customer, so the actor carries the fixture's unlimited balance.
        $this->authenticateAs($attacker['customer']->fresh(), ['sms_quick_send']);

        $this->post('/sms/quick-send', [
            'recipients' => '4155557801',
            'delimiter' => ',',
            'country_code' => $attacker['country']->id,
            'message' => 'Forged conversation identity',
            'sms_type' => 'plain',
            'originator' => 'phone_number',
            'phone_number' => $attacker['number']->number,
            'sending_server' => $attacker['server']->id,
            // The attack.
            'conversation_business_id' => $victim['business']->id,
        ])->assertRedirect();

        // The send itself still went through — the key was STRIPPED, not
        // refused (a refusal would have written nothing) — and the thread it
        // opened belongs to no Business, exactly as any legacy quick send's.
        $box = ChatBox::query()->sole();
        $this->assertSame((int) $attacker['owner']->id, (int) $box->user_id);
        $this->assertNull($box->business_id);
        $this->assertNull($box->location_id);

        $this->assertSame(0, ChatBox::query()->where('business_id', $victim['business']->id)->count(), 'No conversation under the foreign Business.');
        $this->assertSame(0, ChatBox::query()->where('location_id', $victimLocationId)->count(), 'No conversation carries the foreign Business\'s Location.');
    }

    /**
     * No authenticated actor — the auto-reply's own context — so only the
     * ownership rule stands between a caller and a foreign Business.
     */
    public function test_an_unauthenticated_call_cannot_forge_another_tenants_conversation_business_id(): void
    {
        $attacker = $this->sendableBusiness();
        $victim = $this->sendableBusiness('14155550300');
        $victimLocationId = $this->singleActiveLocation($victim['business']);
        $this->assertNull(auth()->id(), 'Precondition: no authenticated actor.');

        $unsavedVictimOwner = new User();
        $unsavedVictimOwner->id = $victim['owner']->id;

        $forgeries = [
            'the sender\'s own user' => $attacker['owner'],
            'an unsaved model carrying the victim owner\'s id' => $unsavedVictimOwner,
            'no user at all' => null,
        ];

        foreach ($forgeries as $label => $user) {
            $this->assertConversationForgeryRefused($label, fn () => app(\App\Repositories\Eloquent\EloquentCampaignRepository::class)->quickSend(
                $this->deliveringProvider(),
                $this->autoReplyPayload($attacker, $user, $victim['business']->id, '4155557802'),
            ));
        }

        $this->assertSame(0, ChatBox::query()->where('location_id', $victimLocationId)->count());
    }

    /**
     * An authenticated Tenant A actor that names Tenant B's owner as the
     * send's user: ownership alone would pass, so the actor check must refuse.
     */
    public function test_an_authenticated_actor_cannot_borrow_another_tenants_owner_for_conversation_business_id(): void
    {
        $attacker = $this->sendableBusiness();
        $victim = $this->sendableBusiness('14155550300');
        $this->singleActiveLocation($victim['business']);

        $this->actingAs($attacker['owner']);

        $this->assertConversationForgeryRefused('the victim owner as the send\'s user', fn () => app(\App\Repositories\Eloquent\EloquentCampaignRepository::class)->quickSend(
            $this->deliveringProvider(),
            $this->autoReplyPayload($attacker, $victim['owner'], $victim['business']->id, '4155557803'),
        ));
    }

    public function test_business_id_and_conversation_business_id_that_disagree_fail_closed(): void
    {
        // Both Businesses belong to the SAME customer, and the send's user owns
        // both: disagreement alone must refuse, not ownership.
        $fx = $this->sendableBusinessPair();

        $this->assertConversationForgeryRefused('business_id A with conversation_business_id B', fn () => app(\App\Repositories\Eloquent\EloquentCampaignRepository::class)->quickSend(
            $this->deliveringProvider(),
            $this->autoReplyPayload($fx, $fx['owner'], (int) $fx['businessB']->id, '4155557804') + ['business_id' => (int) $fx['business']->id],
        ));

        // Positive control: the same two keys in agreement are admitted.
        $agreed = app(\App\Repositories\Eloquent\EloquentCampaignRepository::class)->quickSend(
            $this->deliveringProvider(),
            $this->autoReplyPayload($fx, $fx['owner'], (int) $fx['business']->id, '4155557804') + ['business_id' => (int) $fx['business']->id],
        );

        $this->assertSame('success', $agreed->getData()->status, (string) ($agreed->getData()->message ?? ''));
        $this->assertSame((int) $fx['business']->id, (int) ChatBox::query()->sole()->business_id);
    }

    /**
     * The legitimate producer, end to end on the inbound side: inboundDLR()
     * proves the Business from the receiving number and opens the thread;
     * the keyword auto-reply then goes out with exactly the payload DLR builds
     * — the receiving number's own customer as the user, the proven Business
     * as conversation_business_id, and no authenticated actor.
     */
    public function test_the_legitimate_dlr_auto_reply_still_joins_its_thread_and_keeps_its_location(): void
    {
        $fx = $this->sendableBusiness();
        $locationId = $this->singleActiveLocation($fx['business']);

        DLRController::inboundDLR('14155557805', 'JOIN', $fx['server'], 0, $fx['number']->number);
        $inbound = ChatBox::query()->sole();
        $this->assertSame((int) $locationId, (int) $inbound->location_id);

        $this->assertNull(auth()->id(), 'A provider webhook has no authenticated actor.');
        $receivingCustomer = User::find(PhoneNumbers::query()->where('number', $fx['number']->number)->value('user_id'));

        $response = app(\App\Repositories\Eloquent\EloquentCampaignRepository::class)->quickSend(
            $this->deliveringProvider(),
            $this->autoReplyPayload($fx, $receivingCustomer, (int) $inbound->business_id, '4155557805'),
        );

        $this->assertSame('success', $response->getData()->status, (string) ($response->getData()->message ?? ''));
        $box = ChatBox::query()->sole();
        $this->assertSame((int) $inbound->id, (int) $box->id, 'The auto-reply joins the inbound thread.');
        $this->assertSame((int) $fx['business']->id, (int) $box->business_id);
        $this->assertSame((int) $locationId, (int) $box->location_id, 'Location attribution from the proven Business is preserved.');
        $this->assertSame(['incoming', 'outgoing'], ChatBoxMessage::where('box_id', $box->id)->pluck('direction')->sort()->values()->all());
    }

    // ===================================================================
    // O. §12 — send_by
    // ===================================================================

    public function test_a_new_outgoing_message_records_send_by_from_and_leaves_history_alone(): void
    {
        $fx = $this->sendableBusiness();
        $this->stubProviderDelivers();

        DLRController::inboundDLR('14155557700', 'hi', $fx['server'], 0, $fx['number']->number);
        $box = ChatBox::query()->firstOrFail();

        // A historical row carrying a semantically wrong value, as legacy
        // data does. It must be left exactly as it is.
        $historicalId = DB::table('chat_box_messages')->insertGetId([
            'box_id' => $box->id, 'message' => 'legacy', 'direction' => 'outgoing', 'send_by' => 'to',
            'sms_type' => 'plain', 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00',
        ]);

        $this->authenticateAs($fx['customer'], ['chat_box']);
        $this->postJson($this->conversationUrl('reply', $fx['workspace'], $fx['business'], $box->uid), [
            'message' => 'new outgoing',
            'idempotency_token' => (string) Str::uuid(),
        ])->assertOk();

        $new = ChatBoxMessage::where('box_id', $box->id)->where('message', 'new outgoing')->firstOrFail();
        $this->assertSame('from', $new->send_by);
        $this->assertSame('outgoing', $new->direction);

        $this->assertSame('to', DB::table('chat_box_messages')->where('id', $historicalId)->value('send_by'));
    }

    // ===================================================================
    // P. §7/§8 — the route family, and what is gone
    // ===================================================================

    public function test_the_eight_retired_flat_route_names_no_longer_exist(): void
    {
        foreach (['sent', 'messages', 'notification', 'reply', 'delete', 'block', 'pin', 'load'] as $retired) {
            $this->assertFalse(Route::has('customer.chatbox.' . $retired), "customer.chatbox.{$retired} must be gone.");
        }

        foreach (['index', 'new', 'sent', 'load', 'messages', 'notification', 'reply', 'delete', 'block', 'pin'] as $canonical) {
            $this->assertTrue(Route::has('customer.workspaces.businesses.conversations.' . $canonical), "conversations.{$canonical} must exist.");
        }

        // load is POST only — no GET alias.
        $load = app('router')->getRoutes()->getByName('customer.workspaces.businesses.conversations.load');
        $this->assertSame(['POST'], array_values(array_diff($load->methods(), ['HEAD'])));
    }

    public function test_a_retired_flat_post_uri_no_longer_routes(): void
    {
        [[$customerA, $businessA]] = $this->twoTenantBusinesses();
        $box = $this->box($businessA, '15550401001', '15550409001');
        $this->authenticateAs($customerA, ['chat_box']);

        foreach (['/chat-box/sent', "/chat-box/{$box->uid}/messages", "/chat-box/{$box->uid}/block", '/chat-box/load'] as $uri) {
            $this->post($uri)->assertNotFound();
        }

        $this->assertSame(0, DB::table('blacklists')->count());
    }

    public function test_the_bare_inbox_redirects_to_the_only_business(): void
    {
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Core, 'Solo ' . uniqid(), 'Solo WS ' . uniqid());
        $this->authenticateAs($customer, ['chat_box']);

        $this->get('/chat-box')->assertRedirect($this->conversationUrl('index', $workspace, $business));
        $this->get('/chat-box/new')->assertRedirect($this->conversationUrl('new', $workspace, $business));
    }

    public function test_the_bare_inbox_sends_a_multi_business_actor_to_the_chooser_never_a_guess(): void
    {
        [$owner, , $workspace] = $this->tenant(WorkspacePlanTier::Agency, 'Client A ' . uniqid(), 'Agency ' . uniqid());
        $clientB = $this->createIndependentWorkspaceBusiness(businessName: 'Client B ' . uniqid());
        $this->member($clientB['workspace'], $owner->user, WorkspaceMembershipRole::Admin);
        $this->authenticateAs($owner, ['chat_box']);

        $this->get('/chat-box')->assertRedirect(route('customer.workspaces.index'));
        $this->get('/chat-box/new')->assertRedirect(route('customer.workspaces.index'));
    }

    public function test_the_bare_inbox_sends_an_actor_with_no_business_to_onboarding(): void
    {
        $this->ensureRequiredAppConfigRowsExist();
        $customer = $this->createCustomer();
        $this->authenticateAs($customer, ['chat_box']);

        $response = $this->get('/chat-box');

        $response->assertRedirect();
        $this->assertStringContainsString('onboarding', (string) $response->headers->get('Location'));
    }

    /**
     * §21 — no first-party code still names a retired flat route. The two
     * surviving GET names are the compatibility redirectors themselves.
     */
    public function test_no_first_party_code_names_a_retired_flat_route(): void
    {
        $offenders = [];
        $pattern = "/customer\\.chatbox\\.(sent|messages|notification|reply|delete|block|pin|load)\\b|url\\(\\s*'\\/?chat-box\\//";

        foreach (['app', 'resources/views', 'routes'] as $root) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($root)));

            foreach ($files as $file) {
                if (! $file->isFile() || ! preg_match('/\.php$/', $file->getFilename())) {
                    continue;
                }

                if (preg_match($pattern, (string) file_get_contents($file->getPathname()))) {
                    $offenders[] = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file->getPathname());
                }
            }
        }

        $this->assertSame([], $offenders, 'Still naming a retired route: ' . implode(', ', $offenders));
    }

    // ===================================================================
    // Q. §16 — entitlement, from the menu and the controller alike
    // ===================================================================

    public function test_inbox_disappears_and_the_route_refuses_when_conversations_is_not_entitled(): void
    {
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Core, 'Entitled ' . uniqid(), 'Ent WS ' . uniqid());
        $box = $this->box($business, '15550501001', '15550509001');

        $this->authenticateAs($customer);
        $this->assertContains('conversations', $this->menuKeys($this->home()->assertOk()->getContent()), 'Precondition: entitled.');

        app(EntitlementManager::class)->disableBusinessFeature($business, PlatformFeature::Conversations, (int) $customer->user_id, 'Slice 2B test.');

        $this->assertNotContains('conversations', $this->menuKeys($this->home()->assertOk()->getContent()));
        $this->get($this->conversationUrl('index', $workspace, $business))->assertNotFound();
        $this->postJson($this->conversationUrl('messages', $workspace, $business, $box->uid))->assertNotFound();
    }

    public function test_the_inbox_entry_points_at_the_selected_business_route(): void
    {
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Core, 'Menu ' . uniqid(), 'Menu WS ' . uniqid());
        $this->authenticateAs($customer);

        $links = $this->menuLinks($this->home()->assertOk()->getContent());

        $this->assertContains($this->conversationUrl('index', $workspace, $business), $links);
    }

    // ===================================================================
    // R. §14 — the list reads one message per conversation, no N+1
    // ===================================================================

    public function test_the_list_query_count_does_not_grow_with_the_number_of_conversations(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $this->authenticateAs($customerA, ['chat_box']);

        $queries = null;
        DB::listen(function () use (&$queries) {
            if ($queries !== null) {
                $queries++;
            }
        });

        $count = function (int $conversations) use ($businessA, $workspaceA, &$queries): int {
            DB::table('chat_box_messages')->delete();
            DB::table('chat_boxes')->delete();

            for ($i = 0; $i < $conversations; $i++) {
                $box = $this->box($businessA, '1555060' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), '1555069' . str_pad((string) $i, 4, '0', STR_PAD_LEFT));

                for ($m = 0; $m < 5; $m++) {
                    ChatBoxMessage::create(['box_id' => $box->id, 'message' => "m{$m}", 'direction' => 'incoming', 'sms_type' => 'plain']);
                }
            }

            $queries = 0;
            $this->post($this->conversationUrl('load', $workspaceA, $businessA))->assertOk();
            $measured = $queries;
            $queries = null;

            return $measured;
        };

        // Warm every per-process memo first, so neither measured request
        // is cheaper merely for coming second.
        $count(1);

        $few = $count(2);
        $many = $count(12);

        $this->assertSame($few, $many, "The list cost {$many} queries for 12 conversations against {$few} for 2.");
    }

    /**
     * The same guarantee when every row has a named Contact — the case that
     * per-row Contacts::getFullName() turns into two queries per row.
     */
    public function test_named_conversations_cost_no_query_per_row(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $this->authenticateAs($customerA, ['chat_box']);

        $queries = null;
        DB::listen(function () use (&$queries) {
            if ($queries !== null) {
                $queries++;
            }
        });

        $count = function (int $conversations, bool $pinned) use ($businessA, $workspaceA, &$queries): int {
            DB::table('contacts_custom_field')->delete();
            DB::table('contacts')->delete();
            DB::table('chat_boxes')->delete();

            for ($i = 0; $i < $conversations; $i++) {
                $phone = '1555061' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
                $this->box($businessA, '1555068' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), $phone, ['pinned' => $pinned]);
                $this->namedContact($businessA, $phone, 'Nm' . $i);
            }

            $queries = 0;
            $pinned
                ? $this->get($this->conversationUrl('index', $workspaceA, $businessA))->assertOk()->assertSee('Nm0')
                : $this->post($this->conversationUrl('load', $workspaceA, $businessA))->assertOk()->assertSee('Nm0');
            $measured = $queries;
            $queries = null;

            return $measured;
        };

        foreach ([false, true] as $pinned) {
            $count(1, $pinned);

            $few = $count(2, $pinned);
            $many = $count(12, $pinned);

            $this->assertSame($few, $many, ($pinned ? 'Pinned rail' : 'List') . " cost {$many} queries for 12 named conversations against {$few} for 2.");
        }
    }

    /**
     * The batched names are exactly what Contacts::getFullName() would say.
     */
    public function test_batched_display_names_match_get_full_name(): void
    {
        [[, $businessA]] = $this->twoTenantBusinesses();

        $group = \App\Models\ContactGroups::create(['customer_id' => $businessA->customer_id, 'business_id' => $businessA->id, 'name' => 'Parity ' . uniqid()]);
        $first = \App\Models\ContactGroupFields::create(['contact_group_id' => $group->id, 'label' => 'First name', 'type' => 'text', 'tag' => 'FIRST_NAME']);
        $last = \App\Models\ContactGroupFields::create(['contact_group_id' => $group->id, 'label' => 'Last name', 'type' => 'text', 'tag' => 'LAST_NAME']);

        $cases = [
            '15550801001' => ['Ada', 'Lovelace'],
            '15550801002' => ['Grace', null],
            '15550801003' => [null, 'Hopper'],
            '15550801004' => [null, null],
        ];

        $boxes = [];

        foreach ($cases as $phone => [$firstName, $lastName]) {
            $contact = Contacts::create(['customer_id' => $businessA->customer_id, 'business_id' => $businessA->id, 'group_id' => $group->id, 'phone' => $phone, 'status' => 'subscribe']);

            if ($firstName !== null) {
                \App\Models\ContactsCustomField::create(['contact_id' => $contact->id, 'field_id' => $first->id, 'value' => $firstName]);
            }

            if ($lastName !== null) {
                \App\Models\ContactsCustomField::create(['contact_id' => $contact->id, 'field_id' => $last->id, 'value' => $lastName]);
            }

            $boxes[$phone] = [$this->box($businessA, '15550801900', $phone), $contact];
        }

        $names = ChatBox::displayNamesFor($businessA, array_column($boxes, 0));

        foreach ($boxes as $phone => [$box, $contact]) {
            $this->assertSame($contact->fresh()->getFullName(), $names[$box->id], "Name for {$phone}.");
        }

        $this->assertSame('Ada Lovelace', $names[$boxes['15550801001'][0]->id]);
        $this->assertNull($names[$boxes['15550801004'][0]->id], 'No name → show the number.');
    }

    public function test_the_list_preview_is_the_latest_message_not_the_whole_history(): void
    {
        [[$customerA, $businessA, $workspaceA]] = $this->twoTenantBusinesses();
        $box = $this->box($businessA, '15550701001', '15550709001');

        foreach (['oldest message', 'middle message', 'newest message'] as $i => $text) {
            DB::table('chat_box_messages')->insert([
                'box_id' => $box->id, 'message' => $text, 'direction' => 'incoming', 'sms_type' => 'plain',
                'created_at' => now()->subMinutes(10 - $i), 'updated_at' => now()->subMinutes(10 - $i),
            ]);
        }

        $this->authenticateAs($customerA, ['chat_box']);

        $this->post($this->conversationUrl('load', $workspaceA, $businessA))
            ->assertOk()
            ->assertSee('newest message')
            ->assertDontSee('oldest message');
    }

    public function test_the_locked_indexes_exist(): void
    {
        foreach ([
            'chat_boxes_business_id_index',
            'chat_boxes_business_pinned_updated_index',
            'chat_boxes_business_notification_index',
            'chat_boxes_business_id_created_at_index',
        ] as $index) {
            $this->assertTrue(Schema::hasIndex('chat_boxes', $index), "{$index} must exist.");
        }
    }

    // ===================================================================
    // S. §3/§13/§20 — separation
    // ===================================================================

    public function test_the_tenancy_column_is_nullable_indexed_and_restricted(): void
    {
        $column = DB::selectOne(
            'select IS_NULLABLE as is_nullable from information_schema.columns
             where table_schema = database() and table_name = ? and column_name = ?',
            ['chat_boxes', 'business_id'],
        );
        $this->assertSame('YES', $column->is_nullable);

        $rule = DB::selectOne(
            'select DELETE_RULE as delete_rule from information_schema.referential_constraints
             where constraint_schema = database() and constraint_name = ?',
            ['chat_boxes_business_id_foreign'],
        );
        $this->assertNotNull($rule);
        $this->assertSame('RESTRICT', $rule->delete_rule);

        // Messages inherit tenancy from their box; no second copy.
        $this->assertFalse(Schema::hasColumn('chat_box_messages', 'business_id'));
    }

    public function test_no_contacts_uniqueness_constraint_was_added(): void
    {
        $unique = collect(Schema::getIndexes('contacts'))
            ->filter(fn (array $index): bool => $index['unique'] && ! $index['primary'])
            ->pluck('name')
            ->all();

        $this->assertSame([], $unique, 'Slice 2B adds no Contacts uniqueness.');
    }

    /**
     * Conversations never reads or writes Agency Prospecting. (Billing is
     * not asserted here: a Delivered BYO send records Slice 3's existing
     * zero-rate transport measurement inside quickSend(), which Slice 2B
     * neither adds nor changes.)
     */
    public function test_conversation_traffic_touches_no_agency_prospecting_row(): void
    {
        $fx = $this->sendableBusiness();
        $this->stubProviderDelivers();

        $prospectTables = collect(Schema::getTables())
            ->pluck('name')
            ->filter(fn (string $name): bool => str_starts_with($name, 'agency_prospect'))
            ->values();

        $before = $prospectTables->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count()])->all();

        $this->authenticateAs($fx['customer'], ['chat_box']);
        $this->post($this->conversationUrl('sent', $fx['workspace'], $fx['business']), $this->composePayload($fx))->assertRedirect();
        DLRController::inboundDLR('14155557800', 'hi', $fx['server'], 0, $fx['number']->number);

        $after = $prospectTables->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count()])->all();

        $this->assertNotEmpty($before, 'Precondition: the Agency Prospecting tables exist to be compared.');
        $this->assertSame($before, $after, 'No Agency Prospecting row is written by Conversations.');
        $this->assertSame(2, ChatBox::query()->count(), 'Precondition: both producers actually ran.');
    }

    // ===================================================================
    // T. Final closure — links into Conversations from other surfaces
    // ===================================================================

    /**
     * A Business-scoped page already knows its Business: its Conversations
     * link goes straight to that inbox, never through the generic chooser a
     * multi-Business actor would otherwise land on.
     */
    public function test_the_business_analytics_page_links_to_that_businesss_inbox(): void
    {
        [$owner, $businessA, $workspace] = $this->tenant(WorkspacePlanTier::Agency, 'Client A ' . uniqid(), 'Agency ' . uniqid());
        $businessB = $this->createIndependentWorkspaceBusiness(businessName: 'Client B ' . uniqid())['business'];
        $this->authenticateAs($owner);

        $html = $this->get(route('customer.workspaces.businesses.analytics.overview', [$workspace->uid, $businessA->uid]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('href="' . $this->conversationUrl('index', $workspace, $businessA) . '"', $html);
        $this->assertStringNotContainsString('href="' . $this->conversationUrl('index', $workspace, $businessB) . '"', $html);
        $this->assertStringNotContainsString('href="' . url('/chat-box') . '"', $html, 'No link to the generic chooser from a page that knows its Business.');
    }

    /**
     * searchContact() ends in exit(), so it cannot be driven over HTTP in a
     * test; its link decision is proven directly, under a real bound route.
     */
    public function test_a_business_contact_list_links_to_that_businesss_inbox_and_a_legacy_list_to_the_compatibility_entry(): void
    {
        [$owner, $businessA, $workspace] = $this->tenant(WorkspacePlanTier::Agency, 'Client A ' . uniqid(), 'Agency ' . uniqid());
        $group = \App\Models\ContactGroups::create(['customer_id' => $businessA->customer_id, 'business_id' => $businessA->id, 'name' => 'List ' . uniqid()]);
        $this->authenticateAs($owner);

        $controller = app(\App\Http\Controllers\Customer\ContactsController::class);
        $conversationsUrl = new \ReflectionMethod($controller, 'conversationsUrl');

        $this->bindRouteRequest(route('customer.workspaces.businesses.contact.search', [$workspace->uid, $businessA->uid, $group->uid]));
        $this->assertSame($this->conversationUrl('index', $workspace, $businessA), $conversationsUrl->invoke($controller));

        // The legacy, non-Business-addressable list has no Business at all:
        // the compatibility entry, never a Business inferred from ownership.
        $this->bindRouteRequest(route('customer.contact.search', [$group->uid]));
        $this->assertSame(url('/chat-box'), $conversationsUrl->invoke($controller));

        // A pair the actor cannot reach is refused, as every CRM route is.
        [, $foreign, $foreignWorkspace] = $this->tenant(WorkspacePlanTier::Core, 'Foreign ' . uniqid(), 'Foreign WS ' . uniqid());
        $this->bindRouteRequest(route('customer.workspaces.businesses.contact.search', [$foreignWorkspace->uid, $foreign->uid, $group->uid]));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $conversationsUrl->invoke($controller);
    }

    public function test_the_dead_inbound_notification_uses_the_context_free_compatibility_entry(): void
    {
        // Nothing sends it: its one caller is commented out.
        $dlr = (string) file_get_contents(base_path('app/Http/Controllers/Customer/DLRController.php'));
        $live = preg_match_all('/^(?!\s*\/\/).*new \\\\App\\\\Notifications\\\\MessageReceived\(/m', $dlr);
        $this->assertSame(0, $live, 'The notification has no live caller.');

        $mail = (new \App\Notifications\MessageReceived('hi', '14155550199'))->toMail(new User());
        $this->assertSame(url('/chat-box'), $mail->actionUrl);
    }

    /**
     * Helper::menuData() is built once at boot, before any request, actor or
     * Business exists — it cannot know a Business, and it is no longer
     * rendered to customers (CustomerMenuBuilder replaced it). Its entry is
     * the compatibility URL by design.
     */
    public function test_the_legacy_static_menu_entry_is_context_free_and_never_rendered_to_customers(): void
    {
        $entry = collect(\App\Helpers\Helper::menuData()['customer'])->firstWhere('slug', 'chat-box');
        $this->assertSame(url('chat-box'), $entry['url']);

        [$owner] = $this->tenant(WorkspacePlanTier::Agency, 'Client A ' . uniqid(), 'Agency ' . uniqid());
        $this->authenticateAs($owner);

        $this->assertNotContains(url('chat-box'), $this->menuLinks($this->home()->assertOk()->getContent()));
    }

    /**
     * §21's route audit, closed: outside the route definition and the
     * view-as classifier, no first-party code names a customer.chatbox.*
     * route, and the bare /chat-box URL appears only where no Business
     * exists — the dead notification, the legacy contact list's fallback
     * and the boot-time static menu.
     */
    public function test_the_compatibility_entry_is_referenced_only_where_no_business_exists(): void
    {
        $names = [];
        $urls = [];

        foreach (['app', 'resources/views'] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($root))) as $file) {
                if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }

                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
                $source = (string) file_get_contents($file->getPathname());

                if (preg_match("/customer\\.chatbox\\.[a-z]/", $source)) {
                    $names[] = $relative;
                }

                if (preg_match("/url\\(\\s*'\\/?chat-box'\\s*\\)/", $source)) {
                    $urls[] = $relative;
                }
            }
        }

        sort($urls);

        $this->assertSame([], $names, 'Still naming a customer.chatbox.* route: ' . implode(', ', $names));
        $this->assertSame([
            'app/Helpers/Helper.php',
            'app/Http/Controllers/Customer/ContactsController.php',
            'app/Notifications/MessageReceived.php',
        ], $urls);
    }

    // ===================================================================
    // U. Final closure — the live channel is the Business's own
    // ===================================================================

    public function test_each_businesss_inbound_event_broadcasts_only_on_that_businesss_channel(): void
    {
        $fx = $this->sendableBusinessPair();
        $boxA = $this->box($fx['business'], $fx['number']->number, '14155558101');
        $boxB = $this->box($fx['businessB'], $fx['numberB']->number, '14155558101');

        $channels = fn (ChatBox $box) => array_map(fn ($c) => $c->name, (new \App\Events\MessageReceived($fx['owner'], 'hi', $box))->broadcastOn());

        $this->assertSame(['private-chat.business.' . $fx['business']->uid], $channels($boxA));
        $this->assertSame(['private-chat.business.' . $fx['businessB']->uid], $channels($boxB));
    }

    public function test_a_null_business_conversation_broadcasts_nowhere(): void
    {
        [[, $businessA]] = $this->twoTenantBusinesses();
        $legacy = $this->box($businessA, '15550901001', '15550909001', ['business_id' => null]);

        $event = new \App\Events\MessageReceived(null, 'hi', $legacy);

        $this->assertSame([], $event->broadcastOn());
        $this->assertFalse($event->broadcastWhen());
    }

    /**
     * The payload carries what the page needs to refresh the thread and
     * nothing else — not the Business owner's User record (api_token and
     * two_factor_code are not hidden attributes), not the message text.
     */
    public function test_the_broadcast_payload_carries_only_the_conversation_reference(): void
    {
        $fx = $this->sendableBusiness();
        $box = $this->box($fx['business'], $fx['number']->number, '14155558102');

        $payload = (new \App\Events\MessageReceived($fx['owner'], 'secret body', $box))->broadcastWith();

        $this->assertSame(['data' => ['id' => $box->id, 'uid' => $box->uid]], $payload);
    }

    // Every channel decision below is proven through BOTH authentication
    // endpoints — Laravel's /broadcasting/auth and the /pusher/auth
    // compatibility endpoint — which must run the same routes/channels.php
    // callback and so reach the same answer.

    public function test_an_authorised_actor_can_join_their_businesss_channel_and_inbound_traffic_reaches_it(): void
    {
        $fx = $this->sendableBusiness();
        $this->authenticateAs($fx['customer'], ['chat_box']);
        $this->usePusherBroadcasting();

        foreach (self::AUTH_ENDPOINTS as $endpoint) {
            $this->channelAuth($fx['business'], $endpoint)->assertOk()->assertJsonStructure(['auth']);
        }

        \Illuminate\Support\Facades\Event::fake([\App\Events\MessageReceived::class]);
        DLRController::inboundDLR('14155558103', 'live hello', $fx['server'], 0, $fx['number']->number);

        $box = ChatBox::query()->where('business_id', $fx['business']->id)->firstOrFail();

        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\MessageReceived::class, function ($event) use ($fx, $box) {
            return array_map(fn ($c) => $c->name, $event->broadcastOn()) === ['private-chat.business.' . $fx['business']->uid]
                && $event->broadcastWith() === ['data' => ['id' => $box->id, 'uid' => $box->uid]];
        });
    }

    public function test_staff_can_join_only_the_business_they_are_assigned_to(): void
    {
        $fx = $this->sendableBusinessPair();

        $staff = $this->createCustomer();
        $membership = $this->member($fx['workspace'], $staff->user, WorkspaceMembershipRole::Staff, WorkspaceBusinessAccessScope::Selected);
        $this->assign($membership, $fx['business']);
        $this->authenticateAs($staff, ['chat_box']);
        $this->usePusherBroadcasting();

        foreach (self::AUTH_ENDPOINTS as $endpoint) {
            $this->channelAuth($fx['business'], $endpoint)->assertOk()->assertJsonStructure(['auth']);

            // Authorised for A; naming B's channel does not make it B's.
            $this->assertChannelRefused($this->channelAuth($fx['businessB'], $endpoint), $endpoint);
        }
    }

    /**
     * Contract 13 remediation (Category C): "scoped to Business B only"
     * used to mean an ordinary same-Workspace Selected-scope assignment to
     * a sibling Business — impossible now, since a
     * workspace_membership_businesses row must name a Business inside the
     * membership's own Workspace. A Selected-scope membership of A's own
     * Workspace with ZERO assignments proves the same property this test
     * exists for (Business A stays unreachable to a Selected-scope member
     * not assigned to it) — B never factored into the assertion below.
     */
    public function test_staff_with_no_access_to_the_business_cannot_join_its_channel(): void
    {
        $fx = $this->sendableBusinessPair();

        $staff = $this->createCustomer();
        $this->member($fx['workspace'], $staff->user, WorkspaceMembershipRole::Staff, WorkspaceBusinessAccessScope::Selected);
        $this->authenticateAs($staff, ['chat_box']);
        $this->usePusherBroadcasting();

        foreach (self::AUTH_ENDPOINTS as $endpoint) {
            $this->assertChannelRefused($this->channelAuth($fx['business'], $endpoint), $endpoint);
        }
    }

    public function test_a_different_customer_cannot_join_another_customers_channel(): void
    {
        $fx = $this->sendableBusiness();
        [$stranger] = $this->tenant(WorkspacePlanTier::Core, 'Stranger ' . uniqid(), 'Stranger WS ' . uniqid());
        $this->authenticateAs($stranger, ['chat_box']);
        $this->usePusherBroadcasting();

        foreach (self::AUTH_ENDPOINTS as $endpoint) {
            $this->assertChannelRefused($this->channelAuth($fx['business'], $endpoint), $endpoint);
        }
    }

    /**
     * A channel naming no real Business, and the retired global `chat`
     * channel, have no admitting callback — neither endpoint signs them.
     */
    public function test_a_nonexistent_business_channel_and_the_old_global_channel_are_refused(): void
    {
        $fx = $this->sendableBusiness();
        $this->authenticateAs($fx['customer'], ['chat_box']);
        $this->usePusherBroadcasting();

        foreach (self::AUTH_ENDPOINTS as $endpoint) {
            $this->assertChannelRefused($this->channelAuth('private-chat.business.' . Str::uuid(), $endpoint), $endpoint . ' nonexistent');
            $this->assertChannelRefused($this->channelAuth('private-chat', $endpoint), $endpoint . ' global');
        }
    }

    /**
     * The two endpoints are one decision: for every actor and channel, the
     * compatibility endpoint answers exactly as Laravel's does.
     */
    public function test_both_auth_endpoints_reach_the_same_decision_for_every_actor_and_channel(): void
    {
        $fx = $this->sendableBusinessPair();

        $staffA = $this->createCustomer();
        $this->assign($this->member($fx['workspace'], $staffA->user, WorkspaceMembershipRole::Staff, WorkspaceBusinessAccessScope::Selected), $fx['business']);
        [$stranger] = $this->tenant(WorkspacePlanTier::Core, 'Stranger ' . uniqid(), 'Stranger WS ' . uniqid());

        $this->usePusherBroadcasting();

        $channels = [
            'A' => 'private-' . \App\Events\MessageReceived::channelFor($fx['business']->uid),
            'B' => 'private-' . \App\Events\MessageReceived::channelFor($fx['businessB']->uid),
            'nonexistent' => 'private-chat.business.' . Str::uuid(),
            'global' => 'private-chat',
        ];

        $expected = [
            'owner' => ['A' => true, 'B' => true, 'nonexistent' => false, 'global' => false],
            'staffA' => ['A' => true, 'B' => false, 'nonexistent' => false, 'global' => false],
            'stranger' => ['A' => false, 'B' => false, 'nonexistent' => false, 'global' => false],
        ];

        foreach (['owner' => $fx['customer'], 'staffA' => $staffA, 'stranger' => $stranger] as $actor => $customer) {
            $this->authenticateAs($customer, ['chat_box']);

            foreach ($channels as $label => $channel) {
                $decisions = array_map(fn (string $endpoint) => $this->channelAllowed($this->channelAuth($channel, $endpoint)), self::AUTH_ENDPOINTS);

                $this->assertSame([$expected[$actor][$label], $expected[$actor][$label]], $decisions, "{$actor} → {$label}: /broadcasting/auth and /pusher/auth must agree.");
            }
        }
    }

    /**
     * The channel is refused wherever the inbox itself is: no chat_box
     * permission, or Conversations not entitled for the Business.
     */
    public function test_the_channel_follows_the_inboxs_permission_and_entitlement(): void
    {
        $fx = $this->sendableBusiness();
        $this->usePusherBroadcasting();

        foreach (self::AUTH_ENDPOINTS as $endpoint) {
            $this->authenticateAs($fx['customer'], ['view_contact']);
            $this->assertChannelRefused($this->channelAuth($fx['business'], $endpoint), $endpoint . ' without chat_box');

            $this->authenticateAs($fx['customer'], ['chat_box']);
            $this->channelAuth($fx['business'], $endpoint)->assertOk();
        }

        app(EntitlementManager::class)->disableBusinessFeature($fx['business'], PlatformFeature::Conversations, (int) $fx['owner']->id, 'Slice 2B channel test.');

        foreach (self::AUTH_ENDPOINTS as $endpoint) {
            $this->assertChannelRefused($this->channelAuth($fx['business'], $endpoint), $endpoint . ' not entitled');
        }
    }

    /**
     * While viewing Business A, no other Business's channel can be joined —
     * through either endpoint — although the owner can reach B normally.
     *
     * /pusher/auth is classified Safe, so the request reaches the channel
     * callback, which reads the SAME session view-as state and narrows: the
     * viewed A is admitted, B is refused. That is the proof the callback runs
     * with the view-as context. /broadcasting/auth is refused earlier, by the
     * view-as route classifier (an unclassified route while viewing), so it
     * refuses even A — stricter, never wider.
     */
    public function test_view_as_never_reaches_another_businesss_channel(): void
    {
        $fx = $this->sendableBusinessPair();
        $this->authenticateAs($fx['customer']);
        $this->usePusherBroadcasting();

        // Precondition: outside view-as the owner may join BOTH Businesses.
        foreach (self::AUTH_ENDPOINTS as $endpoint) {
            $this->channelAuth($fx['businessB'], $endpoint)->assertOk();
        }

        $this->startViewAs($fx['workspace'], $fx['business'], 'Slice 2B channel check.')->assertRedirect();

        foreach (self::AUTH_ENDPOINTS as $endpoint) {
            $this->assertChannelRefused($this->channelAuth($fx['businessB'], $endpoint), $endpoint . ' while viewing A');
        }

        $this->channelAuth($fx['business'], '/pusher/auth')->assertOk()->assertJsonStructure(['auth']);
        $this->assertChannelRefused($this->channelAuth($fx['business'], '/broadcasting/auth'), '/broadcasting/auth is refused by the view-as route classifier');
    }

    public function test_the_channel_callback_itself_narrows_to_the_viewed_business(): void
    {
        $fx = $this->sendableBusinessPair();
        $this->authenticateAs($fx['customer']);
        $this->startViewAs($fx['workspace'], $fx['business'], 'Slice 2B callback check.')->assertRedirect();

        $callback = \Illuminate\Support\Facades\Broadcast::driver()->getChannels()->get('chat.business.{businessUid}');
        $this->assertNotNull($callback);

        $this->assertFalse($callback($fx['owner'], $fx['businessB']->uid), 'Viewing A never admits B.');
        $this->assertTrue($callback($fx['owner'], $fx['business']->uid), 'The viewed Business itself is admitted by the callback.');
    }

    public function test_the_inbox_subscribes_only_to_its_own_businesss_channel(): void
    {
        $fx = $this->sendableBusinessPair();
        config(['broadcasting.connections.pusher.app_id' => 'test-app', 'broadcasting.connections.pusher.key' => 'test-key']);
        $this->authenticateAs($fx['customer'], ['chat_box']);

        $html = $this->get($this->conversationUrl('index', $fx['workspace'], $fx['business']))->assertOk()->getContent();

        $this->assertStringContainsString('Echo.private("chat.business.' . $fx['business']->uid . '")', $html);
        $this->assertStringNotContainsString('chat.business.' . $fx['businessB']->uid, $html);
        $this->assertStringNotContainsString('Echo.private("chat")', $html);
    }

    // ===================================================================
    // V. Final closure — STOP / opt-out stay inside one Business
    // ===================================================================

    /**
     * One customer, two Businesses, one external person who has spoken to
     * both. STOP to Business A must leave Business B exactly as it was.
     */
    public function test_stop_on_business_a_removes_and_blocks_only_inside_business_a(): void
    {
        $fx = $this->sendableBusinessPair();
        $external = '14155558201';

        $boxA = $this->box($fx['business'], $fx['number']->number, $external);
        $boxB = $this->box($fx['businessB'], $fx['numberB']->number, $external);
        $otherA = $this->box($fx['business'], $fx['number']->number, '14155558299');
        $this->messages($boxA, $boxB, $otherA);
        $contactA = $this->contact($fx['business'], $external);
        $contactB = $this->contact($fx['businessB'], $external);

        DLRController::inboundDLR($external, 'STOP', $fx['server'], 0, $fx['number']->number);

        $this->assertNull(ChatBox::query()->find($boxA->id), "A's conversation is removed.");
        $this->assertNotNull(ChatBox::query()->find($boxB->id), "B's conversation remains.");
        $this->assertSame(2, ChatBoxMessage::where('box_id', $boxB->id)->count(), "B's messages remain.");
        $this->assertNotNull(ChatBox::query()->find($otherA->id), "A's conversation with someone else remains.");
        $this->assertNoOrphanMessages();

        $this->assertSame(1, DB::table('blacklists')->where('business_id', $fx['business']->id)->where('number', $external)->where('user_id', $fx['owner']->id)->count());
        $this->assertSame(0, DB::table('blacklists')->where('business_id', $fx['businessB']->id)->count());
        $this->assertSame(0, DB::table('blacklists')->whereIn('number', [$fx['number']->number, $fx['numberB']->number])->count(), 'A Business number is never an opt-out target.');

        // Plain STOP never edited Contacts; that stays true, and B is untouched.
        $this->assertSame('subscribe', DB::table('contacts')->where('id', $contactA->id)->value('status'));
        $this->assertSame('subscribe', DB::table('contacts')->where('id', $contactB->id)->value('status'));
    }

    public function test_another_businesss_blacklist_row_never_suppresses_this_businesss_stop(): void
    {
        $fx = $this->sendableBusinessPair();
        $external = '14155558202';
        $boxA = $this->box($fx['business'], $fx['number']->number, $external);
        $this->messages($boxA);

        \App\Models\Blacklists::create(['user_id' => $fx['owner']->id, 'business_id' => $fx['businessB']->id, 'number' => $external, 'reason' => 'B prior']);

        DLRController::inboundDLR($external, 'STOP', $fx['server'], 0, $fx['number']->number);

        $this->assertNull(ChatBox::query()->find($boxA->id));
        $this->assertSame(1, DB::table('blacklists')->where('business_id', $fx['business']->id)->where('number', $external)->count());
        $this->assertSame(1, DB::table('blacklists')->where('business_id', $fx['businessB']->id)->where('number', $external)->count(), "B's own row is untouched.");
        $this->assertNoOrphanMessages();
    }

    /**
     * The configured opt-out keyword path — the one that unsubscribes
     * Contacts — acts only on the receiving Business's lists.
     */
    public function test_an_opt_out_keyword_on_business_a_unsubscribes_only_business_as_contact(): void
    {
        $fx = $this->sendableBusinessPair();
        $external = '14155558203';

        $boxA = $this->box($fx['business'], $fx['number']->number, $external);
        $boxB = $this->box($fx['businessB'], $fx['numberB']->number, $external);
        $this->messages($boxA, $boxB);

        $this->stopKeyword($fx['owner'], $fx['number']->number);
        $contactA = $this->optOutListContact($fx['business'], $external);
        $contactB = $this->optOutListContact($fx['businessB'], $external);

        DLRController::inboundDLR($external, 'stop', $fx['server'], 0, $fx['number']->number);

        $this->assertSame('unsubscribe', DB::table('contacts')->where('id', $contactA->id)->value('status'), "A's Contact is unsubscribed.");
        $this->assertSame('subscribe', DB::table('contacts')->where('id', $contactB->id)->value('status'), "B's Contact stays subscribed.");
        $this->assertNull(ChatBox::query()->find($boxA->id));
        $this->assertNotNull(ChatBox::query()->find($boxB->id));
        $this->assertSame(2, ChatBoxMessage::where('box_id', $boxB->id)->count());
        $this->assertSame(0, DB::table('blacklists')->where('business_id', $fx['businessB']->id)->count());
        $this->assertSame(1, DB::table('blacklists')->where('business_id', $fx['business']->id)->where('number', $external)->count());
        $this->assertNoOrphanMessages();
    }

    /**
     * No authoritative Business — the receiving number carries none. Only
     * the customer's NULL-business rows are touched; every Business-owned
     * conversation, Contact and blacklist row stays exactly as it was.
     */
    public function test_an_unattributed_stop_never_touches_a_business_owned_row(): void
    {
        $fx = $this->sendableBusinessPair();
        $external = '14155558204';
        $legacyNumber = $this->ownerNumberWithoutBusiness($fx, '14155550102');

        $boxA = $this->box($fx['business'], $fx['number']->number, $external);
        $boxB = $this->box($fx['businessB'], $fx['numberB']->number, $external);
        $legacy = $this->box($fx['business'], $legacyNumber, $external, ['business_id' => null]);
        $this->messages($boxA, $boxB, $legacy);
        $contactA = $this->contact($fx['business'], $external);

        DLRController::inboundDLR($external, 'STOP', $fx['server'], 0, $legacyNumber);

        $this->assertNotNull(ChatBox::query()->find($boxA->id));
        $this->assertNotNull(ChatBox::query()->find($boxB->id));
        $this->assertSame(2, ChatBoxMessage::where('box_id', $boxA->id)->count());
        $this->assertSame(2, ChatBoxMessage::where('box_id', $boxB->id)->count());
        $this->assertNull(ChatBox::query()->find($legacy->id), 'The legacy NULL-business conversation keeps its old STOP behaviour.');
        $this->assertSame('subscribe', DB::table('contacts')->where('id', $contactA->id)->value('status'));
        $this->assertSame(0, DB::table('blacklists')->whereNotNull('business_id')->count(), 'No Business is guessed for the opt-out.');
        $this->assertSame(1, DB::table('blacklists')->whereNull('business_id')->where('number', $external)->where('user_id', $fx['owner']->id)->count());
        $this->assertNoOrphanMessages();
    }

    public function test_an_unattributed_opt_out_keyword_touches_only_legacy_lists(): void
    {
        $fx = $this->sendableBusinessPair();
        $external = '14155558205';
        $legacyNumber = $this->ownerNumberWithoutBusiness($fx, '14155550103');

        $boxA = $this->box($fx['business'], $fx['number']->number, $external);
        $this->messages($boxA);

        $this->stopKeyword($fx['owner'], $legacyNumber);
        $contactA = $this->optOutListContact($fx['business'], $external);
        $legacyContact = $this->optOutListContact(null, $external, $fx['owner']);

        DLRController::inboundDLR($external, 'stop', $fx['server'], 0, $legacyNumber);

        $this->assertSame('subscribe', DB::table('contacts')->where('id', $contactA->id)->value('status'), 'A Business-owned Contact is never touched without an authoritative Business.');
        $this->assertSame('unsubscribe', DB::table('contacts')->where('id', $legacyContact->id)->value('status'));
        $this->assertNotNull(ChatBox::query()->find($boxA->id));
        $this->assertSame(0, DB::table('blacklists')->whereNotNull('business_id')->count());
        $this->assertNoOrphanMessages();
    }

    /**
     * The chat_box_messages → chat_boxes FK cascades on MySQL, so a
     * cascade alone would hide a wrong deletion order. With foreign-key
     * checks off (which also switches cascades off), the opt-out deletion
     * must still leave no message behind: children really are deleted
     * first, by the code, not by the database.
     */
    public function test_opt_out_deletion_leaves_no_orphan_even_without_the_foreign_key_cascade(): void
    {
        $fx = $this->sendableBusinessPair();
        $external = '14155558206';
        $boxA = $this->box($fx['business'], $fx['number']->number, $external);
        $boxB = $this->box($fx['businessB'], $fx['numberB']->number, $external);
        $this->messages($boxA, $boxB);

        $delete = new \ReflectionMethod(DLRController::class, 'deleteOptedOutConversations');

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            $delete->invoke(null, (int) $fx['owner']->id, (int) $fx['business']->id, $external);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $this->assertNull(ChatBox::query()->find($boxA->id));
        $this->assertSame(0, ChatBoxMessage::where('box_id', $boxA->id)->count(), 'Messages deleted by the code, not by a cascade.');
        $this->assertSame(2, ChatBoxMessage::where('box_id', $boxB->id)->count());
        $this->assertNoOrphanMessages();
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * One customer who owns TWO sendable Businesses — the shape every
     * cross-Business leak needs. Contract 13 remediation (Category B): the
     * two Businesses used to be siblings inside one Agency Workspace,
     * impossible now; Business B lives in its own genuinely independent
     * Workspace instead, with the same owner made an ordinary Admin there
     * (mirroring the same-owner-reaches-both-Businesses shape the callers
     * of this fixture actually rely on, none of which address B through
     * A's own Workspace uid — see $fx['workspaceB'] for the one exception).
     *
     * @return array<string, mixed>
     */
    private function sendableBusinessPair(): array
    {
        $fx = $this->sendableBusiness('14155550100', WorkspacePlanTier::Agency);

        $clientB = $this->createIndependentWorkspaceBusiness(businessName: 'Sibling ' . uniqid(), workspaceName: 'Sibling WS ' . uniqid());
        $this->assignTier($clientB['workspace'], WorkspacePlanTier::Agency);
        $this->member($clientB['workspace'], $fx['owner'], WorkspaceMembershipRole::Admin);
        $businessB = $clientB['business'];

        CustomerBasedSendingServer::create([
            'user_id' => $fx['owner']->id,
            'business_id' => $businessB->id,
            'sending_server' => $fx['server']->id,
            'status' => true,
        ]);

        $numberB = PhoneNumbers::create([
            'user_id' => $fx['owner']->id,
            'business_id' => $businessB->id,
            'number' => '14155550101',
            'status' => 'assigned',
            'capabilities' => json_encode(['sms', 'mms']),
            'price' => 0,
            'billing_cycle' => 'monthly',
            'frequency_amount' => 1,
            'frequency_unit' => 'month',
            'validity_date' => now()->addMonth(),
        ]);

        return $fx + ['businessB' => $businessB, 'workspaceB' => $clientB['workspace'], 'numberB' => $numberB->fresh()];
    }

    /**
     * An assigned receiving number of the owner that carries NO Business —
     * the case where no Business is authoritative.
     */
    private function ownerNumberWithoutBusiness(array $fx, string $number): string
    {
        PhoneNumbers::create([
            'user_id' => $fx['owner']->id,
            'business_id' => null,
            'number' => $number,
            'status' => 'assigned',
            'capabilities' => json_encode(['sms']),
            'price' => 0,
            'billing_cycle' => 'monthly',
            'frequency_amount' => 1,
            'frequency_unit' => 'month',
            'validity_date' => now()->addMonth(),
        ]);

        return $number;
    }

    private function messages(ChatBox ...$boxes): void
    {
        foreach ($boxes as $box) {
            foreach (['first', 'second'] as $text) {
                ChatBoxMessage::create(['box_id' => $box->id, 'message' => $text, 'direction' => 'incoming', 'sms_type' => 'plain']);
            }
        }
    }

    private function assertNoOrphanMessages(): void
    {
        $this->assertSame(
            0,
            DB::table('chat_box_messages')->whereNotIn('box_id', DB::table('chat_boxes')->select('id'))->count(),
            'No chat_box_messages row may outlive its conversation.',
        );
    }

    /**
     * The owner's "stop" keyword, with no reply text — so the opt-out path
     * sends nothing (inboundDLR() builds its own Campaigns, which would
     * otherwise reach a live provider).
     */
    private function stopKeyword(User $owner, string $senderNumber): void
    {
        \App\Models\Keywords::create([
            'user_id' => $owner->id,
            'title' => 'Stop',
            'keyword_name' => 'stop',
            'sender_id' => $senderNumber,
            'reply_text' => null,
            'status' => 'assigned',
            'price' => 0,
            'billing_cycle' => 'monthly',
            'frequency_amount' => 1,
            'frequency_unit' => 'month',
            'validity_date' => now()->addMonth(),
        ]);
    }

    /**
     * A contact list with the "stop" opt-out keyword, holding one subscribed
     * Contact on $phone. A null Business makes a legacy (NULL-business) list.
     */
    private function optOutListContact(?Business $business, string $phone, ?User $owner = null): Contacts
    {
        $customerId = $business?->customer_id ?? $owner->id;

        $group = \App\Models\ContactGroups::create([
            'customer_id' => $customerId,
            'business_id' => $business?->id,
            'name' => 'Opt-out list ' . uniqid(),
            'send_keyword_message' => false,
            'unsubscribe_notification' => false,
        ]);

        \App\Models\ContactGroupsOptoutKeywords::create(['contact_group' => $group->id, 'keyword' => 'stop']);

        return Contacts::create([
            'customer_id' => $customerId,
            'business_id' => $business?->id,
            'group_id' => $group->id,
            'phone' => $phone,
            'status' => 'subscribe',
        ]);
    }

    /**
     * Real Pusher channel authorization, locally: the pusher driver with
     * throwaway credentials (signing is a local HMAC — no network), and the
     * application's own routes/channels.php registered on it.
     */
    private function usePusherBroadcasting(): void
    {
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => 'test-app',
        ]);

        app(\Illuminate\Broadcasting\BroadcastManager::class)->forgetDrivers();

        require base_path('routes/channels.php');
    }

    /** Laravel's own endpoint, and the /pusher/auth compatibility endpoint. */
    private const AUTH_ENDPOINTS = ['/broadcasting/auth', '/pusher/auth'];

    /**
     * @param  Business|string  $target  a Business (its channel) or a raw channel name
     */
    private function channelAuth(Business|string $target, string $endpoint = '/broadcasting/auth'): \Illuminate\Testing\TestResponse
    {
        return $this->post($endpoint, [
            'socket_id' => '1234.5678',
            'channel_name' => $target instanceof Business
                ? 'private-' . \App\Events\MessageReceived::channelFor($target->uid)
                : $target,
        ]);
    }

    private function channelAllowed(\Illuminate\Testing\TestResponse $response): bool
    {
        return $response->getStatusCode() === 200
            && array_key_exists('auth', (array) json_decode((string) $response->getContent(), true));
    }

    private function assertChannelRefused(\Illuminate\Testing\TestResponse $response, string $context = ''): void
    {
        $this->assertFalse($this->channelAllowed($response), trim("The channel must be refused. {$context}") . ' — HTTP ' . $response->getStatusCode() . ': ' . substr((string) $response->getContent(), 0, 160));
    }

    /**
     * Makes $url the current request, with its real route bound, so code
     * that reads request()->route(...) sees exactly what it would in a live
     * dispatch.
     */
    private function bindRouteRequest(string $url, string $method = 'POST'): void
    {
        $request = \Illuminate\Http\Request::create($url, $method);
        $route = app('router')->getRoutes()->match($request);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);

        $this->app->instance('request', $request);
    }

    /**
     * Two unrelated tenants, each with its own Workspace and Business on a
     * plan that includes Conversations.
     *
     * @return array{0: array{0: \App\Models\Customer, 1: Business, 2: Workspace}, 1: array{0: \App\Models\Customer, 1: Business, 2: Workspace}}
     */
    private function twoTenantBusinesses(): array
    {
        return [
            $this->tenant(WorkspacePlanTier::Core, 'Alpha Studio ' . uniqid(), 'Alpha ' . uniqid()),
            $this->tenant(WorkspacePlanTier::Core, 'Bravo Studio ' . uniqid(), 'Bravo ' . uniqid()),
        ];
    }

    /**
     * A conversation owned by a Business: the Business's owning customer is
     * the persistence owner, and `from` is the Business-side number.
     */
    private function box(Business $business, string $from, string $to, array $overrides = []): ChatBox
    {
        $box = new ChatBox(array_merge([
            'user_id' => $business->customer_id,
            'business_id' => $business->id,
            'from' => $from,
            'to' => $to,
            'reply_by_customer' => true,
        ], $overrides));
        $box->uid = (string) Str::uuid();
        $box->save();

        return $box;
    }

    private function contact(Business $business, string $phone, string $first = 'Contact', string $status = 'subscribe'): Contacts
    {
        return Contacts::create([
            'customer_id' => $business->customer_id,
            'business_id' => $business->id,
            'group_id' => null,
            'phone' => $phone,
            'first_name' => $first,
            'status' => $status,
        ]);
    }

    private function conversationUrl(string $action, Workspace $workspace, Business $business, ?string $uid = null): string
    {
        $parameters = [$workspace->uid, $business->uid];

        if ($uid !== null) {
            $parameters[] = $uid;
        }

        return route('customer.workspaces.businesses.conversations.' . $action, $parameters);
    }

    /**
     * A tenant whose Business can genuinely send and receive: an active
     * subscription and price plan, a two-way Twilio server ASSIGNED to the
     * Business, and a Business-owned receiving number. Only the provider
     * boundary is ever stubbed (stubProviderDelivers()); quickSend() and
     * inboundDLR() run for real.
     *
     * @return array{customer: \App\Models\Customer, owner: User, business: Business, workspace: Workspace, country: Country, server: SendingServer, number: PhoneNumbers}
     */
    private function sendableBusiness(string $businessNumber = '14155550100', WorkspacePlanTier $tier = WorkspacePlanTier::Core): array
    {
        Http::fake();

        [$customer, $business, $workspace] = $this->tenant($tier, 'Sendable ' . uniqid(), 'Sendable WS ' . uniqid());

        $owner = User::findOrFail($business->customer_id);
        $owner->forceFill(['sms_unit' => '-1'])->save();

        $country = Country::firstOrCreate(
            ['country_code' => '1', 'iso_code' => 'US'],
            ['name' => 'United States', 'status' => 1],
        );

        $currency = Currency::query()->where('code', 'USD')->first()
            ?? Currency::create(['name' => 'US Dollar', 'code' => 'USD', 'format' => '${PRICE}', 'status' => true]);

        $plan = Plan::create([
            'currency_id' => $currency->id,
            'name' => 'Slice 2B Plan ' . uniqid(),
            'price' => 10,
            'billing_cycle' => 'monthly',
            'frequency_amount' => 1,
            'frequency_unit' => 'month',
            'options' => json_encode([]),
            'status' => true,
            'custom_order' => 0,
        ]);

        Subscription::create([
            'user_id' => $owner->id,
            'plan_id' => $plan->id,
            'status' => Subscription::STATUS_ACTIVE,
            'paid' => true,
            'start_at' => now(),
            'end_at' => null,
            'current_period_ends_at' => now()->addMonth(),
        ]);

        $server = SendingServer::create([
            'name' => 'Slice 2B Twilio ' . uniqid(),
            'user_id' => $owner->id,
            'settings' => SendingServer::TYPE_TWILIO,
            'status' => true,
            'two_way' => true,
            'plain' => true,
            'mms' => true,
            'account_sid' => 'ACtest',
            'auth_token' => 'authtest',
        ]);

        CustomerBasedPricingPlan::create([
            'user_id' => $owner->id,
            'country_id' => $country->id,
            'plan_id' => $plan->id,
            'sending_server' => $server->id,
            'options' => json_encode([
                'plain_sms' => 0.05, 'voice_sms' => 0.10, 'mms_sms' => 0.10,
                'whatsapp_sms' => 0.10, 'viber_sms' => 0.10, 'otp_sms' => 0.10,
            ]),
            'status' => true,
        ]);

        CustomerBasedSendingServer::create([
            'user_id' => $owner->id,
            'business_id' => $business->id,
            'sending_server' => $server->id,
            'status' => true,
        ]);

        $number = PhoneNumbers::create([
            'user_id' => $owner->id,
            'business_id' => $business->id,
            'number' => $businessNumber,
            'status' => 'assigned',
            'capabilities' => json_encode(['sms', 'mms']),
            'price' => 0,
            'billing_cycle' => 'monthly',
            'frequency_amount' => 1,
            'frequency_unit' => 'month',
            'validity_date' => now()->addMonth(),
        ]);

        return [
            'customer' => $customer,
            'owner' => $owner->fresh(),
            'business' => $business,
            'workspace' => $workspace,
            'country' => $country,
            'server' => $server,
            'number' => $number->fresh(),
        ];
    }

    /**
     * Every conversation action, in the fixture's Business, as whoever is
     * authenticated right now. Order matters: reply runs before block
     * (a blocked number cannot be replied to) and delete runs last.
     */
    private function assertEveryActionWorks(array $fx, bool $canDelete = true): void
    {
        $this->stubProviderDelivers();
        [$workspace, $business] = [$fx['workspace'], $fx['business']];
        $external = '14155557950';

        $box = $this->box($business, $fx['number']->number, $external, ['sending_server_id' => $fx['server']->id]);
        ChatBoxMessage::create(['box_id' => $box->id, 'message' => 'inbound hello', 'direction' => 'incoming', 'sms_type' => 'plain']);

        $this->get($this->conversationUrl('index', $workspace, $business))->assertOk();
        $this->post($this->conversationUrl('load', $workspace, $business))->assertOk()->assertSee($box->uid, false);

        foreach (['messages', 'notification', 'pin'] as $action) {
            $this->postJson($this->conversationUrl($action, $workspace, $business, $box->uid))
                ->assertOk()
                ->assertJson(['status' => 'success']);
        }
        $this->assertTrue((bool) $box->fresh()->pinned, 'pin toggled the conversation.');

        $this->postJson($this->conversationUrl('reply', $workspace, $business, $box->uid), [
            'message' => 'reply from the team',
            'idempotency_token' => (string) Str::uuid(),
        ])->assertOk()->assertJson(['status' => 'success']);
        $this->assertSame(1, ChatBoxMessage::where('box_id', $box->id)->where('direction', 'outgoing')->count(), 'The reply joined this thread.');
        $this->assertSame(1, ChatBox::query()->count());

        $this->postJson($this->conversationUrl('block', $workspace, $business, $box->uid))
            ->assertOk()
            ->assertJson(['status' => 'success']);
        $this->assertSame(1, DB::table('blacklists')->where('business_id', $business->id)->where('number', $external)->count());

        $delete = $this->postJson($this->conversationUrl('delete', $workspace, $business, $box->uid));

        if ($canDelete) {
            $delete->assertOk()->assertJson(['status' => 'success']);
            $this->assertNull(ChatBox::query()->find($box->id));
        } else {
            $delete->assertForbidden();
            $this->assertNotNull(ChatBox::query()->find($box->id), 'Deleting data is prohibited while viewing.');
        }
    }

    /**
     * The ONE stub: the provider accepts the message. Partial, so the
     * controller can still set business_id on the Campaigns instance.
     */
    /** A partial Campaigns whose provider call always reports Delivered. */
    private function deliveringProvider(): Campaigns
    {
        $campaign = \Mockery::mock(Campaigns::class)->makePartial();
        $campaign->shouldReceive('sendPlainSMS')->andReturn((object) [
            'id' => 1, 'uid' => (string) Str::uuid(), 'status' => 'Delivered', 'customer_status' => 'Delivered',
            'cost' => 0, 'sms_count' => 1, 'media_url' => null,
        ]);

        return $campaign;
    }

    /**
     * Exactly the payload DLRController::inboundDLR() builds for a keyword
     * auto-reply, sent from $fx's own number and server.
     */
    private function autoReplyPayload(array $fx, ?User $user, int $conversationBusinessId, string $recipient): array
    {
        return [
            'phone_number' => $fx['number']->number,
            'sender_id' => $fx['number']->number,
            'conversation_business_id' => $conversationBusinessId,
            'originator' => 'phone_number',
            'sms_type' => 'plain',
            'message' => 'Thanks — keyword received.',
            'recipient' => $recipient,
            'user' => $user,
            'country_code' => '1',
            'sending_server' => $fx['server']->id,
            'region_code' => 'US',
        ];
    }

    /** One active Location for $business, through the real boundary. */
    private function singleActiveLocation(Business $business): int
    {
        $location = app(\App\Library\Business\BusinessLocationManager::class)->createLocation($business, [
            'name' => 'Main Street ' . uniqid(),
            'service_mode' => 'storefront',
            'address_line_1' => '1 Main Street',
            'city' => 'Springfield',
            'region' => 'IL',
            'postal_code' => '62701',
            'country_code' => 'US',
            'public_address' => true,
        ], (int) $business->customer_id);

        $this->assertSame((int) $location->id, ChatBox::singleActiveLocationIdFor((int) $business->id), 'Precondition: exactly one active Location.');

        return (int) $location->id;
    }

    /** The legacy SMS quick-send page refuses a country its plan does not cover. */
    private function coverPlainSms(array $fx): void
    {
        \App\Models\PlansCoverageCountries::create([
            'plan_id' => $fx['owner']->customer->activeSubscription()->plan_id,
            'country_id' => $fx['country']->id,
            'status' => true,
            'options' => json_encode(['plain' => true, 'mms' => true, 'plain_sms' => 0.05, 'mms_sms' => 0.10]),
        ]);
    }

    /**
     * The attempt is refused with the tenancy-safe 404 before anything is
     * sent or written.
     */
    private function assertConversationForgeryRefused(string $label, callable $attempt): void
    {
        $boxes = ChatBox::query()->count();
        $messages = ChatBoxMessage::query()->count();
        $reports = DB::table('reports')->count();

        try {
            $attempt();
            $this->fail("Refusal expected ({$label}).");
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            // Expected.
        }

        $this->assertSame($boxes, ChatBox::query()->count(), "No conversation written ({$label}).");
        $this->assertSame($messages, ChatBoxMessage::query()->count(), "No message written ({$label}).");
        $this->assertSame($reports, DB::table('reports')->count(), "Nothing sent ({$label}).");
    }

    private function stubProviderDelivers(): void
    {
        $campaign = \Mockery::mock(Campaigns::class)->makePartial();
        $campaign->shouldReceive('sendPlainSMS')->andReturnUsing(fn (array $data) => (object) [
            'id' => 1,
            'uid' => (string) Str::uuid(),
            'to' => $data['phone'],
            'from' => $data['sender_id'],
            'message' => $data['message'],
            'customer_status' => 'Delivered',
            'status' => 'Delivered',
            'cost' => 0,
            'sms_count' => 1,
            'media_url' => null,
        ]);

        $this->app->instance(Campaigns::class, $campaign);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function composePayload(array $fx, array $overrides = []): array
    {
        return array_merge([
            'sender_id' => $fx['number']->number,
            'country_code' => $fx['country']->id,
            'recipient' => '4155557000',
            'sms_type' => 'plain',
            'message' => 'Hello from the Business',
            'sending_server' => $fx['server']->id,
            'idempotency_token' => (string) Str::uuid(),
        ], $overrides);
    }

    /**
     * A Contact whose display name exists the way the application actually
     * stores names: a FIRST_NAME custom field on the Contact's group.
     */
    private function namedContact(Business $business, string $phone, string $firstName): Contacts
    {
        $group = \App\Models\ContactGroups::create([
            'customer_id' => $business->customer_id,
            'business_id' => $business->id,
            'name' => 'Group ' . uniqid(),
        ]);

        $field = \App\Models\ContactGroupFields::create([
            'contact_group_id' => $group->id,
            'label' => 'First name',
            'type' => 'text',
            'tag' => 'FIRST_NAME',
        ]);

        $contact = Contacts::create([
            'customer_id' => $business->customer_id,
            'business_id' => $business->id,
            'group_id' => $group->id,
            'phone' => $phone,
            'status' => 'subscribe',
        ]);

        \App\Models\ContactsCustomField::create([
            'contact_id' => $contact->id,
            'field_id' => $field->id,
            'value' => $firstName,
        ]);

        $this->assertSame($firstName, $contact->fresh()->getFullName(), 'Fixture precondition: the name resolves.');

        return $contact;
    }
}
