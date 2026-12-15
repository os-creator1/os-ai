<?php

namespace Tests\Feature\Crm;

use App\Enums\Workspace\LocationAccessScope;
use App\Enums\Workspace\WorkspaceBusinessAccessScope;
use App\Enums\Workspace\WorkspaceMembershipRole;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\CatalogItem;
use App\Models\ChatBox;
use App\Models\CrmOpportunity;
use App\Repositories\Contracts\WorkspaceMembershipLocationRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Crm\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Follow-up to the detail-page redesign: conversation lookups respect Location access, the package
 * picker never loses the deal's own package, and the quote button waits for pending edits.
 */
class CrmOpportunityDetailFollowUpTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCrmFixtures;

    private function location(Business $business, string $name): BusinessLocation
    {
        return BusinessLocation::create(['business_id' => $business->id, 'name' => $name, 'service_mode' => 'storefront', 'country_code' => 'US']);
    }

    private function box(Business $business, int $userId, string $to, BusinessLocation $at, string $updatedAt): ChatBox
    {
        $box = ChatBox::query()->create(['user_id' => $userId, 'business_id' => $business->id, 'from' => '14155550000', 'to' => $to]);
        DB::table('chat_boxes')->where('id', $box->id)->update(['location_id' => $at->id, 'updated_at' => $updatedAt]);

        return $box->fresh();
    }

    private function inbound(ChatBox $box): void
    {
        // Inserted directly: the model's inbound hook mirrors into legacy AI tables these tests do not need.
        DB::table('chat_box_messages')->insert(['box_id' => $box->id, 'message' => 'Yes please', 'direction' => 'incoming', 'sms_type' => 'sms', 'send_by' => 'to', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function show($workspace, $business, CrmOpportunity $deal): string
    {
        return $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->assertOk()->getContent();
    }

    public function test_a_location_restricted_member_never_reaches_another_locations_conversation_or_reply(): void
    {
        [$owner, $business, $workspace] = $this->crmTenant();
        $mine = $this->location($business, 'Mine');
        $theirs = $this->location($business, 'Theirs');
        $contact = $this->crmContact($business, ['FIRST_NAME' => 'Lodakk', 'LAST_NAME' => 'Brown']);
        $deal = $this->deal($business, null, $contact, 'Website quote request'); // Business-wide deal, visible to both members
        $phone = preg_replace('/\D+/', '', (string) $contact->phone);

        $older = $this->box($business, $owner->user->id, $phone, $mine, '2026-01-01 10:00:00');
        $newer = $this->box($business, $owner->user->id, $phone, $theirs, '2026-02-01 10:00:00');

        $staff = $this->createCustomer();
        $membership = $this->member($workspace, $staff->user, WorkspaceMembershipRole::Staff, WorkspaceBusinessAccessScope::All);
        $membership->forceFill(['location_access_scope' => LocationAccessScope::Selected])->save();
        app(WorkspaceMembershipLocationRepository::class)->assign($membership, $mine);

        // The owner reaches both and is sent to the most recent conversation.
        $this->authenticateAs($owner);
        $this->assertStringContainsString('open=' . $newer->uid, $this->show($workspace, $business, $deal));

        // The restricted member is sent to the conversation they may open, never the newer one at the other Location.
        $this->authenticateAs($staff, ['view_contact', 'update_contact', 'chat_box']);
        $html = $this->show($workspace, $business, $deal);
        $this->assertStringContainsString('open=' . $older->uid, $html);
        $this->assertStringNotContainsString($newer->uid, $html);

        // A reply that only exists at the unreachable Location is invisible to them and visible to the owner.
        $this->inbound($newer);
        $this->assertStringNotContainsString('Customer replied by text', $this->show($workspace, $business, $deal));
        $this->authenticateAs($owner);
        $this->assertStringContainsString('Customer replied by text', $this->show($workspace, $business, $deal));

        // With only the unreachable conversation left, the member gets "new conversation", not a thread they cannot open.
        $older->delete();
        $this->authenticateAs($staff, ['view_contact', 'update_contact', 'chat_box']);
        $html = $this->show($workspace, $business, $deal);
        $this->assertStringNotContainsString($newer->uid, $html);
        $this->assertStringNotContainsString('Customer replied by text', $html);
    }

    public function test_the_assigned_package_stays_selected_past_the_picker_limit_and_search_is_business_scoped(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        [, $other] = $this->crmTenant('Other Studio', 'Other');
        $deal = $this->deal($business);

        for ($n = 1; $n <= 201; $n++) {
            CatalogItem::query()->create(['business_id' => $business->id, 'type' => 'package', 'name' => sprintf('Pkg %03d', $n), 'price_minor' => 1000, 'currency_code' => 'USD']);
        }

        $assigned = CatalogItem::query()->create(['business_id' => $business->id, 'type' => 'package', 'name' => 'Zzz Assigned', 'price_minor' => 1000, 'currency_code' => 'USD']);
        $assigned = $assigned->fresh();
        CatalogItem::query()->create(['business_id' => $other->id, 'type' => 'package', 'name' => 'Zzz Foreign', 'price_minor' => 1000, 'currency_code' => 'USD']);
        $deal->forceFill(['catalog_item_id' => $assigned->id])->save();
        $this->authenticateAs($customer);

        $html = $this->show($workspace, $business, $deal);
        $this->assertMatchesRegularExpression('/<option value="' . preg_quote($assigned->uid, '/') . '"\s+selected>Zzz Assigned/', $html);
        $this->assertStringContainsString('data-od-pkg-search', $html, 'More than 200 packages offers a search.');
        $this->assertStringNotContainsString('Zzz Foreign', $html);

        $search = fn (string $q) => $this->getJson($this->crmRoute('opportunities.packages', $workspace, $business, [$deal->uid]) . '?q=' . urlencode($q))->assertOk()->json('items');

        $found = $search('Pkg 201');
        $this->assertSame(['Zzz Assigned', 'Pkg 201'], array_column($found, 'name'), 'The deal\'s own package always leads the answer.');
        $this->assertTrue($found[0]['selected']);

        $zzz = array_column($search('Zzz'), 'name');
        $this->assertSame(['Zzz Assigned'], $zzz, 'Another Business\'s package is never offered.');

        $this->assertCount(\App\Library\Crm\CrmOpportunityDetail::PACKAGE_PICKER_LIMIT, $search(''), 'A cleared search restores the full initial list size, with the assigned package first.');
        $this->assertLessThanOrEqual(50, count($search('Pkg 1')));
    }

    public function test_the_quote_button_waits_for_pending_edits_and_the_other_outcome_forms_are_unchanged(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $location = $this->location($business, 'Main');
        $contact = $this->crmContact($business, ['FIRST_NAME' => 'Lodakk', 'LAST_NAME' => 'Brown']);
        $contact->forceFill(['location_id' => $location->id])->save();
        $deal = $this->deal($business, null, $contact);
        $deal->forceFill(['location_id' => $location->id])->save();
        $this->authenticateAs($customer);

        $html = $this->show($workspace, $business, $deal->fresh());
        $this->assertSame(1, substr_count($html, 'data-od-await-saves'), 'Only the Send quote form waits for pending saves.');

        $js = file_get_contents(public_path('js/crm/opportunity-detail.js'));
        $this->assertStringContainsString('whenSettled(', $js);
        $this->assertStringContainsString('data-od-await-saves', $js);
    }
}
