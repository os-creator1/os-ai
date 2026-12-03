<?php

namespace Tests\Feature\AgencyOutreach;

use App\Events\Conversation\InboundMessageReceived;
use App\Models\AgencyProspectingChannel;
use App\Models\ChatBox;
use App\Models\ChatBoxMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\AgencyOutreach\Concerns\BuildsAgencyByoChannels;
use Tests\Feature\AgencyOutreach\Concerns\BuildsOutreachFixtures;
use Tests\TestCase;

/**
 * Two numbers of ONE agency Workspace, on ONE Telnyx account and ONE Messaging profile, whose single webhook URL is
 * the first number's: a signed reply for the second number arrives at the first number's URL. Both numbers must
 * receive their replies through it, and nothing else may be claimed by it. Every event is a genuinely signed fake;
 * Telnyx is mocked and no live provider is ever contacted. Signature, token and opt-out behaviour are covered by
 * AgencyByoTelnyxMessagingTest and are only re-asserted here where the sibling-resolution path could weaken them.
 */
class AgencyByoSharedProfileInboundTest extends TestCase
{
    use RefreshDatabase;
    use BuildsOutreachFixtures;
    use BuildsAgencyByoChannels;

    private const A = '12025552000';
    private const B = '12025552001';
    private const CONTACT = '+12025551000';

    protected function setUp(): void
    {
        parent::setUp();

        $this->bindFakeAdapter();
        $this->ensureRequiredAppConfigRowsExist();
        User::create([
            'first_name' => 'Placeholder', 'last_name' => 'SuperAdmin',
            'email' => 'placeholder-superadmin' . uniqid('', true) . '@example.test',
            'status' => true, 'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin',
        ]);
        $this->fakeTelnyx();
    }

    /** @return array{0: \App\Models\Business, 1: \App\Models\Workspace, 2: AgencyProspectingChannel, 3: AgencyProspectingChannel} */
    private function sharedPair(): array
    {
        [, $business, $workspace] = $this->agency();
        $a = $this->byoChannel($workspace, ['sender' => self::A, 'default' => true]);
        $b = $this->byoChannel($workspace, ['sender' => self::B, 'like' => $a]);

        return [$business, $workspace, $a, $b];
    }

    private function inboundOperations(): int
    {
        return DB::table('business_messaging_operations')->where('direction', 'inbound')->count();
    }

    private function assertNothingReceived(): void
    {
        $this->assertSame(0, $this->inboundOperations());
        $this->assertSame(0, ChatBox::query()->count());
        $this->assertSame(0, ChatBoxMessage::query()->count());
    }

    public function test_a_still_receives_its_own_reply_and_each_number_receives_on_its_own_url(): void
    {
        [$business, , $a, $b] = $this->sharedPair();

        $this->signedWebhook($a, $this->receivedPayload($a, 'to A', 'in-a-1'))->assertOk()->assertJson(['status' => 'accepted']);
        $this->signedWebhook($b, $this->receivedPayload($b, 'to B', 'in-b-1'))->assertOk()->assertJson(['status' => 'accepted']);

        $opA = DB::table('business_messaging_operations')->where('provider_message_id', 'in-a-1')->sole();
        $opB = DB::table('business_messaging_operations')->where('provider_message_id', 'in-b-1')->sole();
        $this->assertSame([(int) $business->id, (int) $a->id], [(int) $opA->business_id, (int) $opA->agency_prospecting_channel_id]);
        $this->assertSame([(int) $business->id, (int) $b->id], [(int) $opB->business_id, (int) $opB->agency_prospecting_channel_id]);
    }

    public function test_b_receives_its_reply_through_as_url_in_the_right_business_channel_and_conversation(): void
    {
        Event::fake([InboundMessageReceived::class]);
        [$business, , $a, $b] = $this->sharedPair();

        // B's reply, correctly signed by the shared account's key, delivered to A's webhook URL.
        $this->signedWebhook($a, $this->receivedPayload($b, 'Reply meant for B', 'in-b-via-a'))
            ->assertOk()->assertJson(['status' => 'accepted']);

        $operation = DB::table('business_messaging_operations')->where('provider_message_id', 'in-b-via-a')->sole();
        $this->assertSame(['byo', 'inbound', 'delivered', '+' . self::B], [$operation->transport_mode, $operation->direction, $operation->status, $operation->sender_number]);
        $this->assertSame((int) $business->id, (int) $operation->business_id);
        $this->assertSame((int) $b->id, (int) $operation->agency_prospecting_channel_id, 'recorded against B, not the receiving channel A');
        $this->assertNull($operation->business_messaging_identity_id);

        $box = ChatBox::query()->sole();
        $this->assertSame([(int) $business->id, self::B, '12025551000'], [(int) $box->business_id, $box->from, $box->to]);
        $this->assertSame('Reply meant for B', ChatBoxMessage::query()->where('box_id', $box->id)->sole()->message);

        Event::assertDispatchedTimes(InboundMessageReceived::class, 1);
        Event::assertDispatched(InboundMessageReceived::class, fn ($e) => $e->businessId === (int) $business->id && $e->senderPhone === self::CONTACT);
    }

    public function test_the_same_contact_texting_both_numbers_gets_two_threads_one_per_number(): void
    {
        [$business, , $a, $b] = $this->sharedPair();

        $this->signedWebhook($a, $this->receivedPayload($a, 'hi A', 'in-t-a'))->assertOk();
        $this->signedWebhook($a, $this->receivedPayload($b, 'hi B', 'in-t-b'))->assertOk();

        $boxes = ChatBox::query()->where('business_id', $business->id)->orderBy('from')->get();
        $this->assertSame([self::A, self::B], $boxes->pluck('from')->all());
        $this->assertSame(['hi A'], ChatBoxMessage::query()->where('box_id', $boxes[0]->id)->pluck('message')->all());
        $this->assertSame(['hi B'], ChatBoxMessage::query()->where('box_id', $boxes[1]->id)->pluck('message')->all());
    }

    public function test_a_duplicate_delivery_of_the_same_reply_creates_one_inbound_message(): void
    {
        Event::fake([InboundMessageReceived::class]);
        [, , $a, $b] = $this->sharedPair();
        $payload = $this->receivedPayload($b, 'Only once', 'in-dup');

        $this->signedWebhook($a, $payload)->assertOk()->assertJson(['status' => 'accepted']);
        $this->signedWebhook($a, $payload)->assertOk()->assertJson(['status' => 'duplicate']);
        // Telnyx redelivering to the other number's URL is the same message: still once.
        $this->signedWebhook($b, $payload)->assertOk()->assertJson(['status' => 'duplicate']);

        $this->assertSame(1, DB::table('business_messaging_operations')->where('provider_message_id', 'in-dup')->count());
        $this->assertSame(1, ChatBoxMessage::query()->count());
        Event::assertDispatchedTimes(InboundMessageReceived::class, 1);
    }

    public function test_a_number_in_another_workspace_receives_nothing_even_on_the_same_profile_and_key(): void
    {
        [, , $a] = $this->sharedPair();
        [, , $otherWorkspace] = $this->agency('Other Co');
        $c = $this->byoChannel($otherWorkspace, ['sender' => '12025553000', 'like' => $a]);

        $this->signedWebhook($a, $this->receivedPayload($c, 'not yours', 'in-x-ws'))
            ->assertOk()->assertJson(['status' => 'unattributed']);

        $this->assertNothingReceived();
    }

    public function test_a_sibling_on_another_profile_or_another_account_receives_nothing(): void
    {
        [, $workspace, $a] = $this->sharedPair();
        $otherProfile = $this->byoChannel($workspace, ['sender' => '12025552002', 'like' => $a, 'profile' => 'someone-elses-profile']);
        $otherAccount = $this->byoChannel($workspace, ['sender' => '12025552003', 'profile' => $a->sendingServer->c1]);

        // The verified event carries A's shared profile: a sibling saved against another profile is not it.
        $this->signedWebhook($a, $this->receivedPayload($otherProfile, 'no', 'in-x-p1', self::CONTACT, $a->sendingServer->c1))
            ->assertOk()->assertJson(['status' => 'unattributed']);
        // Same profile id but another Telnyx account's webhook key: not the account that just verified the event.
        $this->signedWebhook($a, $this->receivedPayload($otherAccount, 'no', 'in-x-p2'))
            ->assertOk()->assertJson(['status' => 'unattributed']);
        // An event carrying that other profile is not this channel's evidence at all.
        $this->signedWebhook($a, $this->receivedPayload($otherProfile, 'no', 'in-x-p3'))
            ->assertOk()->assertJson(['status' => 'unattributed']);

        $this->assertNothingReceived();
    }

    public function test_a_disconnected_destination_channel_leaves_the_event_unattributed(): void
    {
        [, , $a, $b] = $this->sharedPair();
        $b->forceFill(['status' => AgencyProspectingChannel::STATUS_DISCONNECTED, 'disconnected_at' => now()])->save();

        $this->signedWebhook($a, $this->receivedPayload($b, 'gone', 'in-x-disc'))
            ->assertOk()->assertJson(['status' => 'unattributed']);

        $this->assertNothingReceived();
    }

    public function test_an_ambiguous_destination_is_unattributed_not_guessed(): void
    {
        [, $workspace, $a, $b] = $this->sharedPair();
        // A legacy duplicate of B's number, written in another format: the database key cannot tell them apart.
        $twin = $this->byoChannel($workspace, ['sender' => '12025552009', 'like' => $a]);
        DB::table('agency_prospecting_channels')->where('id', $twin->id)->update(['sender_number' => '+1 (202) 555-2001']);

        $this->signedWebhook($a, $this->receivedPayload($b, 'which one?', 'in-x-amb'))
            ->assertOk()->assertJson(['status' => 'unattributed']);

        $this->assertNothingReceived();
        $this->assertSame(1, DB::table('messaging_webhook_rejections')->where('reason', 'conflicting_mapping')->count());
    }

    public function test_a_platform_managed_number_is_never_claimed_through_a_sibling_channel(): void
    {
        [, $workspace, $a] = $this->sharedPair();
        [, , $managedWorkspace] = $this->agency('Managed Co', '12025552005');
        $anomalous = $this->byoChannel($workspace, ['sender' => '12025552005', 'like' => $a]);

        $this->signedWebhook($a, $this->receivedPayload($anomalous, 'managed', 'in-x-mgd'))
            ->assertOk()->assertJson(['status' => 'unattributed']);

        $this->assertNothingReceived();
        $this->assertNotNull($managedWorkspace);
    }

    public function test_the_sibling_path_keeps_the_url_token_and_signature_checks(): void
    {
        [, , $a, $b] = $this->sharedPair();
        $payload = $this->receivedPayload($b, 'forged', 'in-x-sig');

        $this->signedWebhook($a, $payload, sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))->assertStatus(403);
        $this->signedWebhook($a, $payload, null, 'not-the-token')->assertStatus(404);
        $this->signedWebhook($a, $payload, null, null, 'no-such-channel')->assertStatus(404);

        $this->assertNothingReceived();
    }
}
