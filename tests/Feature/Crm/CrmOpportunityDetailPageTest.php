<?php

namespace Tests\Feature\Crm;

use App\Enums\Crm\CrmContactStatus;
use App\Enums\Crm\CrmOpportunityStatus;
use App\Models\CatalogItem;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Models\CrmOpportunity;
use App\Models\CrmOpportunityFieldChange;
use App\Models\CrmOpportunityNote;
use App\Models\User;
use App\Models\WorkspaceMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Crm\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * The redesigned CRM opportunity detail page: what it renders, the inline
 * "saves as you go" endpoint, stage moves, notes, and the tenancy / permission
 * boundary around every mutation.
 */
class CrmOpportunityDetailPageTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCrmFixtures;

    private function field(string $name, ?string $value, $workspace, $business, CrmOpportunity $deal)
    {
        return $this->postJson($this->crmRoute('opportunities.field', $workspace, $business, [$deal->uid]), ['field' => $name, 'value' => $value]);
    }

    private function plainUser(string $label): User
    {
        return User::create(['first_name' => ucfirst($label), 'last_name' => 'Tester', 'email' => $label . '-' . uniqid('', true) . '@example.test', 'status' => true, 'is_admin' => false, 'is_customer' => true, 'active_portal' => 'customer']);
    }

    private function package($business, string $name = 'Gold 360 package'): CatalogItem
    {
        return CatalogItem::query()->create(['business_id' => $business->id, 'type' => 'package', 'name' => $name, 'price_minor' => 50000, 'currency_code' => 'USD']);
    }

    public function test_page_renders_the_design_regions_with_real_data(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $contact = $this->crmContact($business, ['FIRST_NAME' => 'Lodakk', 'LAST_NAME' => 'Brown']);
        $deal = $this->deal($business, null, $contact, 'Website quote request');
        $this->authenticateAs($customer);

        $html = $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->assertOk()->getContent();

        $this->assertStringContainsString('class="od"', $html);
        $this->assertStringContainsString('Lodakk Brown', $html);
        $this->assertStringContainsString('>LB<', $html);
        $this->assertStringContainsString('data-role="crm-opportunity-status">Open<', $html);
        $this->assertStringContainsString('No contact yet', $html);
        $this->assertStringContainsString('data-od-stages', $html);
        // Every configured stage is a button, in the pipeline's own order; the dropdown is gone.
        $names = $deal->pipeline->activeStages()->pluck('name')->all();
        preg_match_all('/data-stage="[^"]+" data-name="([^"]+)"/', $html, $m);
        $this->assertSame($names, array_map('html_entity_decode', $m[1]));
        $this->assertStringNotContainsString('crm-move-stage', $html);
        $this->assertStringContainsString('Saves as you go', $html);
        $this->assertStringContainsString('Add date', $html);
        $this->assertStringContainsString('Choose package', $html);
        $this->assertStringContainsString('data-role="crm-opportunity-contact"', $html);
        $this->assertStringContainsString('href="' . route('customer.workspaces.businesses.people.show', [$workspace->uid, $business->uid, $contact->uid]) . '"', $html);
        // Manual deal, no form: a Contact details card, never a form card.
        $this->assertStringContainsString('data-role="od-contact-card"', $html);
        $this->assertStringNotContainsString('data-role="od-form-card"', $html);
        // Only two contact statuses exist in the data model; none is invented.
        $this->assertStringContainsString('data-value="no_contact"', $html);
        $this->assertStringContainsString('data-value="in_contact"', $html);
        $this->assertStringNotContainsString('data-value="replied"', $html);
    }

    public function test_a_deal_without_a_contact_still_renders(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $deal = $this->deal($business, null, null, 'Orphan deal');
        $deal->forceFill(['contact_id' => null])->save();
        $this->authenticateAs($customer);

        $html = $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->assertOk()->getContent();

        $this->assertStringContainsString('Contact removed', $html);
        $this->assertStringContainsString('Orphan deal', $html);
        $this->assertStringNotContainsString('data-role="opp-text"', $html);
        $this->assertStringContainsString('No contact is linked', $html);
    }

    public function test_inline_fields_persist_and_return_the_stored_value(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $deal = $this->deal($business);
        $package = $this->package($business);
        $this->authenticateAs($customer);

        $this->field('value', '1,250.5', $workspace, $business, $deal)->assertOk()->assertJson(['ok' => true, 'value' => '1250.50']);
        $this->field('event_date', '2027-03-06', $workspace, $business, $deal)->assertOk()->assertJson(['event_date' => '2027-03-06']);
        $this->field('package', $package->uid, $workspace, $business, $deal)->assertOk();
        $this->field('title', '  Renamed  ', $workspace, $business, $deal)->assertOk()->assertJson(['title' => 'Renamed']);
        $this->field('contact_status', 'in_contact', $workspace, $business, $deal)->assertOk()->assertJson(['contact_status' => 'in_contact']);

        $deal->refresh();
        $this->assertSame(125050, $deal->value_minor);
        $this->assertSame('2027-03-06', $deal->event_date->format('Y-m-d'));
        $this->assertSame($package->id, $deal->catalog_item_id);
        $this->assertSame('Renamed', $deal->title);
        $this->assertSame(CrmContactStatus::InContact, $deal->contact_status);

        // Cleared again.
        $this->field('value', '', $workspace, $business, $deal)->assertOk();
        $this->field('event_date', null, $workspace, $business, $deal)->assertOk();
        $this->field('package', null, $workspace, $business, $deal)->assertOk();
        $deal->refresh();
        $this->assertNull($deal->value_minor);
        $this->assertNull($deal->event_date);
        $this->assertNull($deal->catalog_item_id);

        $html = $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->assertOk()->getContent();
        $this->assertStringContainsString('data-event="contact_status_changed"', $html);
    }

    public function test_invalid_input_is_refused_and_nothing_changes(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $deal = $this->deal($business, valueMinor: 1000);
        $this->authenticateAs($customer);

        $this->field('value', 'abc', $workspace, $business, $deal)->assertStatus(422)->assertJson(['ok' => false]);
        $this->field('value', '-5', $workspace, $business, $deal)->assertStatus(422);
        $this->field('value', '999999999999', $workspace, $business, $deal)->assertStatus(422);
        $this->field('event_date', '2027-02-30', $workspace, $business, $deal)->assertStatus(422);
        $this->field('event_date', 'tomorrow', $workspace, $business, $deal)->assertStatus(422);
        $this->field('title', '   ', $workspace, $business, $deal)->assertStatus(422);
        $this->field('contact_status', 'replied', $workspace, $business, $deal)->assertStatus(422);
        $this->postJson($this->crmRoute('opportunities.field', $workspace, $business, [$deal->uid]), ['field' => 'status', 'value' => 'won'])->assertStatus(422);

        $this->field('value', '100000000000000000000000000000', $workspace, $business, $deal)->assertStatus(422);

        $deal->refresh();
        $this->assertSame([1000, 'Kitchen renovation', null, CrmOpportunityStatus::Open], [$deal->value_minor, $deal->title, $deal->event_date, $deal->status]);

        // A closed deal keeps its history: detail fields are refused until it is reopened.
        $deal->forceFill(['status' => CrmOpportunityStatus::Lost])->save();
        $this->field('value', '2000', $workspace, $business, $deal)->assertStatus(422);
        $this->assertSame(1000, $deal->refresh()->value_minor);
        $closed = $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-od-field="value"', $closed);
    }

    public function test_closed_deals_reject_every_protected_field_and_reopening_restores_editing(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $package = $this->package($business);
        $owner = $this->plainUser('owner');
        WorkspaceMembership::query()->create(['workspace_id' => $workspace->id, 'user_id' => $owner->id, 'role' => 'staff', 'business_access_scope' => 'all', 'is_active' => true]);
        $package = $package->fresh();
        $this->authenticateAs($customer);

        $attempts = [
            'value' => ['5000', fn ($d) => $d->value_minor],
            'package' => [$package->uid, fn ($d) => $d->catalog_item_id],
            'owner' => [$owner->uid, fn ($d) => $d->owner_user_id],
            'event_date' => ['2027-03-05', fn ($d) => $d->event_date?->format('Y-m-d')],
            'contact_status' => ['in_contact', fn ($d) => $d->contact_status->value],
        ];

        foreach ([CrmOpportunityStatus::Won, CrmOpportunityStatus::Lost] as $closedStatus) {
            $deal = $this->deal($business, valueMinor: 1000);
            $before = array_map(fn ($a) => $a[1]($deal), $attempts);
            $deal->forceFill(['status' => $closedStatus])->save();

            foreach ($attempts as $field => [$value]) {
                $this->field($field, $value, $workspace, $business, $deal)->assertStatus(422)->assertJson(['ok' => false]);
            }

            $deal->refresh();
            $this->assertSame($before, array_map(fn ($a) => $a[1]($deal), $attempts), $closedStatus->value . ': nothing changed');
            $this->assertSame(0, CrmOpportunityFieldChange::query()->where('opportunity_id', $deal->id)->count());

            // Rename and notes stay available on a closed deal.
            $this->field('title', 'Renamed ' . $closedStatus->value, $workspace, $business, $deal)->assertOk();
            $this->postJson($this->crmRoute('opportunities.notes.store', $workspace, $business, [$deal->uid]), ['body' => 'Closed note', 'token' => (string) Str::uuid()])->assertOk();

            // Reopening restores editing.
            $this->post($this->crmRoute('opportunities.reopen', $workspace, $business, [$deal->uid]))->assertRedirect();
            foreach ($attempts as $field => [$value]) {
                $this->assertSame(200, $this->field($field, $value, $workspace, $business, $deal)->getStatusCode(), $closedStatus->value . ' reopened: ' . $field);
            }
            $deal->refresh();
            $this->assertSame([500000, $package->id, $owner->id, '2027-03-05', 'in_contact'], array_map(fn ($a) => $a[1]($deal), array_values($attempts)));
        }
    }

    public function test_a_stale_open_copy_cannot_write_to_a_deal_closed_in_the_meantime(): void
    {
        [, $business] = $this->crmTenant();
        $package = $this->package($business);
        $deal = $this->deal($business, valueMinor: 1000);
        $service = app(\App\Library\Crm\CrmOpportunityService::class);

        $stale = CrmOpportunity::query()->findOrFail($deal->id); // loaded while open
        CrmOpportunity::query()->whereKey($deal->id)->update(['status' => CrmOpportunityStatus::Won->value]); // closed by someone else

        $this->assertTrue($stale->isOpen());

        foreach ([
            fn () => $service->setValue($stale, 9900),
            fn () => $service->setEventDate($stale, '2027-03-05'),
            fn () => $service->setPackage($stale, $package),
            fn () => $service->setOwner($stale, null),
            fn () => $service->setContactStatus($stale, CrmContactStatus::InContact, requireOpen: true),
        ] as $write) {
            try {
                $write();
                $this->fail('A closed deal accepted an edit made from a stale open copy.');
            } catch (CrmRuleException $e) {
                $this->assertStringContainsString('already won', $e->getMessage());
            }
        }

        // Automation keeps its existing ability to set contact status on a closed deal.
        $this->assertTrue($service->setContactStatus($stale, CrmContactStatus::InContact));

        $fresh = $deal->fresh();
        $this->assertSame(1000, $fresh->value_minor);
        $this->assertNull($fresh->event_date);
        $this->assertNull($fresh->catalog_item_id);
        $this->assertSame(0, CrmOpportunityFieldChange::query()->where('opportunity_id', $deal->id)->count());
    }

    public function test_package_and_owner_must_belong_to_this_business(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant('Harbor Lane Studios', 'Harbor');
        [, $other] = $this->crmTenant('Other Studio', 'Other');
        $deal = $this->deal($business);
        $theirs = $this->package($other, 'Their package');
        $stranger = $this->plainUser('stranger');
        $this->authenticateAs($customer);

        $this->field('package', $theirs->uid, $workspace, $business, $deal)->assertNotFound();
        $this->field('owner', $stranger->uid, $workspace, $business, $deal)->assertStatus(422);
        $this->assertNull($deal->fresh()->catalog_item_id);
        $this->assertNull($deal->fresh()->owner_user_id);

        $member = $this->plainUser('member');
        WorkspaceMembership::query()->create(['workspace_id' => $workspace->id, 'user_id' => $member->id, 'role' => 'staff', 'business_access_scope' => 'all', 'is_active' => true]);
        $this->field('owner', $member->uid, $workspace, $business, $deal)->assertOk();
        $this->assertSame($member->id, $deal->fresh()->owner_user_id);
    }

    public function test_stage_move_goes_through_the_service_and_appears_in_activity(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $deal = $this->deal($business);
        $qualified = $this->stageKeyed($deal->pipeline, 'qualified');
        $this->authenticateAs($customer);
        $url = $this->crmRoute('opportunities.move', $workspace, $business, [$deal->uid]);

        $res = $this->postJson($url, ['stage' => $qualified->uid, 'from_stage' => $deal->stage->uid])->assertOk()->assertJson(['ok' => true, 'moved' => true]);
        $this->assertStringContainsString('<strong>Qualified</strong>', $res->json('activity'));
        $this->assertSame($qualified->id, $deal->fresh()->stage_id);

        // Repeat of the same request: idempotent, no second history row.
        $this->postJson($url, ['stage' => $qualified->uid])->assertOk()->assertJson(['moved' => false]);
        $this->assertSame(1, $deal->history()->where('event', 'stage_changed')->count());

        // A stale "from" stage is a conflict, not a silent drag.
        $this->postJson($url, ['stage' => $this->stageKeyed($deal->pipeline, 'negotiating')->uid, 'from_stage' => $deal->stage->uid])->assertStatus(409)->assertJson(['code' => 'stage_conflict']);
    }

    public function test_won_lost_and_reopen_still_work_from_the_new_header(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $deal = $this->deal($business);
        $this->authenticateAs($customer);
        $show = $this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]);

        $html = $this->get($show)->assertOk()->getContent();
        $this->assertStringContainsString('data-role="crm-lost"', $html);
        $this->assertStringContainsString(route('customer.workspaces.businesses.crm.opportunities.won', [$workspace->uid, $business->uid, $deal->uid]), $html);

        $this->post($this->crmRoute('opportunities.lost', $workspace, $business, [$deal->uid]), ['lost_reason' => 'Budget'])->assertRedirect();
        $html = $this->get($show)->assertOk()->getContent();
        $this->assertStringContainsString('Lost because Budget', $html);
        $this->assertStringContainsString('data-closed', $html);
        $this->assertStringContainsString('Reopen', $html);
        $this->assertStringNotContainsString('data-role="crm-lost"', $html);

        $this->post($this->crmRoute('opportunities.reopen', $workspace, $business, [$deal->uid]))->assertRedirect();
        $this->assertSame(CrmOpportunityStatus::Open, $deal->fresh()->status);
        $this->post($this->crmRoute('opportunities.won', $workspace, $business, [$deal->uid]))->assertRedirect();
        $this->assertSame(CrmOpportunityStatus::Won, $deal->fresh()->status);
        $this->assertStringContainsString('data-event="won"', $this->get($show)->getContent());
    }

    public function test_notes_persist_show_in_activity_and_do_not_duplicate(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $deal = $this->deal($business);
        $this->authenticateAs($customer);
        $url = $this->crmRoute('opportunities.notes.store', $workspace, $business, [$deal->uid]);
        $token = (string) Str::uuid();

        $first = $this->postJson($url, ['body' => '  Wants a 360 booth  ', 'token' => $token])->assertOk()->assertJson(['ok' => true]);
        $this->assertStringContainsString('Wants a 360 booth', $first->json('html'));
        // The same submission twice (double click / retry) is one note.
        $this->postJson($url, ['body' => 'Wants a 360 booth', 'token' => $token])->assertOk();
        $this->assertSame(1, CrmOpportunityNote::query()->where('opportunity_id', $deal->id)->count());

        $this->postJson($url, ['body' => '   '])->assertStatus(422);
        $this->postJson($url, ['body' => str_repeat('x', CrmOpportunityNote::BODY_MAX + 1)])->assertStatus(422);
        $this->postJson($url, ['body' => 'x', 'token' => 'not-a-uuid'])->assertStatus(422);
        $this->assertSame(1, CrmOpportunityNote::query()->where('opportunity_id', $deal->id)->count());

        $html = $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->assertOk()->getContent();
        $this->assertStringContainsString('data-event="note"', $html);
        $this->assertStringContainsString('Wants a 360 booth', $html);
    }

    public function test_other_businesses_and_read_only_users_cannot_mutate(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant('Harbor Lane Studios', 'Harbor');
        [, $other] = $this->crmTenant('Other Studio', 'Other');
        $mine = $this->deal($business);
        $theirs = $this->deal($other, title: 'Their deal');
        $this->authenticateAs($customer);

        $this->field('value', '5', $workspace, $business, $theirs)->assertNotFound();
        $this->postJson($this->crmRoute('opportunities.notes.store', $workspace, $business, [$theirs->uid]), ['body' => 'hi'])->assertNotFound();
        $this->assertNull($theirs->fresh()->value_minor);
        $this->assertSame(0, CrmOpportunityNote::query()->count());

        // View-only: the page renders without edit controls and every write is refused server-side.
        $this->authenticateAs($customer, ['view_contact']);
        $html = $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$mine->uid]))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-od-note', $html);
        $this->assertStringNotContainsString('data-od-input', $html);
        $this->assertStringNotContainsString('data-od-rename', $html);
        $this->assertStringNotContainsString('Click to move', $html);
        $this->field('value', '5', $workspace, $business, $mine)->assertUnauthorized();
        $this->postJson($this->crmRoute('opportunities.notes.store', $workspace, $business, [$mine->uid]), ['body' => 'hi'])->assertUnauthorized();
        $this->assertNull($mine->fresh()->value_minor);
        $this->assertSame(0, CrmOpportunityNote::query()->count());
    }
}
