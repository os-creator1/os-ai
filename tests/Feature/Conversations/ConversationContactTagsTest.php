<?php

namespace Tests\Feature\Conversations;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Crm\TagManager;
use App\Models\Business;
use App\Models\ChatBox;
use App\Models\Customer;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Conversations\Concerns\CreatesTimelineFixtures;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/**
 * Conversations → the contact panel beside the timeline manages the contact's tags with the one shared picker: the pills are
 * the contact's own, changes are made on the spot, and a number that is not linked to a contact is offered no tags at all.
 */
class ConversationContactTagsTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCustomerContextFixtures;
    use CreatesTimelineFixtures;

    private const PHONE = '12025550111';

    protected function setUp(): void
    {
        parent::setUp();

        User::create([
            'first_name' => 'Placeholder', 'last_name' => 'SuperAdmin',
            'email' => 'placeholder-superadmin' . uniqid('', true) . '@example.test',
            'status' => true, 'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin',
        ]);

        $this->travelTo(Carbon::parse('2026-09-10 15:00:00'));
    }

    /** @return array{0: Business, 1: Workspace} */
    private function signedInOwner(): array
    {
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Core, 'Harbor Lane Studios', 'Harbor Lane');
        $user = $customer->user;
        $user->email_verified_at = now();
        $user->save();
        $customer->permissions = Customer::customerPermissions();
        $customer->save();
        $this->actingAs($user);

        return [$business, $workspace];
    }

    private function openTimeline(Workspace $workspace, Business $business, ChatBox $box): TestResponse
    {
        return $this->postJson(route('customer.workspaces.businesses.conversations.timeline', [$workspace->uid, $business->uid, $box->uid]));
    }

    public function test_the_panel_shows_the_linked_contacts_tags_and_the_shared_live_picker(): void
    {
        [$business, $workspace] = $this->signedInOwner();
        $contact = $this->namedContact($business, self::PHONE, 'Maya', 'Lopez', 'maya@example.test');
        $manager = app(TagManager::class);
        $manager->attachTag($business, $contact, $manager->createTag($business, 'VIP', '#2f9c95'));
        $box = $this->conversationWith($business, self::PHONE);
        $this->message($box, 'incoming', 'Hello', Carbon::parse('2026-09-10 10:00:00'));

        $panel = $this->openTimeline($workspace, $business, $box)->assertOk()->json('context');

        $this->assertStringContainsString('data-role="contact-panel-tags"', $panel);
        $this->assertStringContainsString('data-mg-tagpicker', $panel);
        $this->assertStringContainsString('--tag: #2F9C95', $panel);
        $this->assertStringContainsString('&quot;mode&quot;:&quot;live&quot;', $panel);
        $this->assertStringContainsString('&quot;contactUid&quot;:&quot;' . $contact->uid . '&quot;', $panel);
        $this->assertStringContainsString('&quot;canEdit&quot;:true', $panel);
    }

    public function test_a_number_not_linked_to_a_contact_is_offered_no_tags(): void
    {
        [$business, $workspace] = $this->signedInOwner();
        $box = $this->conversationWith($business, self::PHONE);
        $this->message($box, 'incoming', 'Hello', Carbon::parse('2026-09-10 10:00:00'));

        $panel = $this->openTimeline($workspace, $business, $box)->assertOk()->json('context');

        $this->assertStringNotContainsString('data-role="contact-panel-tags"', $panel);
        $this->assertStringContainsString('This number is not linked to a contact.', $panel);
    }

    public function test_the_conversations_page_loads_the_shared_picker_for_the_panel_it_inserts(): void
    {
        [$business, $workspace] = $this->signedInOwner();

        $html = $this->get(route('customer.workspaces.businesses.conversations.index', [$workspace->uid, $business->uid]))->assertOk()->getContent();

        $this->assertStringContainsString('js/crm/tag-picker.js', $html);
        $this->assertStringContainsString('css/crm/tags.css', $html);
    }
}
