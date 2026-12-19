<?php

namespace Tests\Feature\Crm\Tags;

use App\Enums\Workspace\WorkspaceMembershipRole;
use App\Events\Crm\ContactTagAdded;
use App\Library\Crm\TagManager;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\ContactGroups;
use App\Models\ContactTag;
use App\Models\Contacts;
use App\Models\Tag;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Crm\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * The one shared tag picker on every surface that shows a contact: contact details, the New / Edit contact forms, the
 * Contacts list (pills, any / all / none filter, bulk add and remove), opportunity cards and details, and the automation
 * If/Else condition. All of it on the one canonical tag system — nothing here has a tag store of its own.
 */
class ContactTagSurfacesTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCrmFixtures;

    private function tag(Business $business, string $name, ?string $color = null): Tag
    {
        return app(TagManager::class)->createTag($business, $name, $color);
    }

    private function giveTags(Business $business, Contacts $contact, Tag ...$tags): void
    {
        foreach ($tags as $tag) {
            app(TagManager::class)->attachTag($business, $contact, $tag);
        }
    }

    private function names(Contacts $contact): array
    {
        return Tag::query()->join('contact_tags', 'contact_tags.tag_id', '=', 'tags.id')
            ->where('contact_tags.contact_id', $contact->id)->orderBy('tags.name')->pluck('tags.name')->all();
    }

    private function person(Business $business, string $first, ?string $phone = null): Contacts
    {
        return $this->crmContact($business, ['FIRST_NAME' => $first, 'LAST_NAME' => 'Tester'], $phone);
    }

    private function peopleRoute(string $name, Workspace $workspace, Business $business, array $extra = []): string
    {
        return route('customer.workspaces.businesses.people.' . $name, [$workspace->uid, $business->uid, ...$extra]);
    }

    private function tagsRoute(string $name, Workspace $workspace, Business $business, array $extra = []): string
    {
        return route('customer.workspaces.businesses.tags.' . $name, [$workspace->uid, $business->uid, ...$extra]);
    }

    private function quickRoute(Workspace $workspace, Business $business): string
    {
        return route('customer.workspaces.businesses.settings.tags.quick', [$workspace->uid, $business->uid]);
    }

    /** A staff member of the Workspace holding exactly these permissions. */
    private function staffWith(Workspace $workspace, array $permissions): void
    {
        $user = User::create([
            'first_name' => 'Staff', 'last_name' => 'Member',
            'email' => 'staff-' . uniqid('', true) . '@example.test',
            'status' => true, 'is_admin' => false, 'is_customer' => true, 'active_portal' => 'customer',
        ]);
        $this->member($workspace, $user, WorkspaceMembershipRole::Staff);
        $user->email_verified_at = now();
        $user->save();

        $this->withSession(['permissions' => collect(array_merge(['access_backend'], $permissions))]);
        $this->actingAs($user);
    }

    private function formGroup(Business $business): ContactGroups
    {
        if (! BusinessLocation::query()->where('business_id', $business->id)->exists()) {
            BusinessLocation::create(['business_id' => $business->id, 'name' => 'Main', 'service_mode' => 'storefront', 'country_code' => 'US']);
        }

        return ContactGroups::create(['customer_id' => $business->customer_id, 'business_id' => $business->id, 'name' => 'Leads', 'status' => true]);
    }

    // =================================================================
    // 1. Contact details — display, assign, remove, create inline
    // =================================================================

    public function test_the_contact_details_show_the_contacts_tags_as_coloured_pills_in_the_shared_picker(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $contact = $this->person($business, 'Maya');
        $this->giveTags($business, $contact, $this->tag($business, 'VIP', '#2f9c95'));

        $html = $this->get($this->peopleRoute('show', $workspace, $business, [$contact->uid]))->assertOk()->getContent();

        $this->assertStringContainsString('data-role="contact-tags"', $html);
        $this->assertStringContainsString('data-mg-tagpicker', $html);
        $this->assertStringContainsString('--tag: #2F9C95', $html);
        $this->assertStringContainsString('VIP', $html);
        $this->assertSame(1, substr_count($html, 'js/crm/tag-picker.js'), 'one component, loaded once');
        $this->assertStringContainsString('&quot;mode&quot;:&quot;live&quot;', $html);
    }

    public function test_a_tag_is_assigned_and_removed_from_the_details_with_json_and_is_idempotent(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $contact = $this->person($business, 'Maya');
        $vip = $this->tag($business, 'VIP');

        $this->postJson($this->tagsRoute('attach', $workspace, $business, [$vip->uid]), ['contact_uid' => $contact->uid])
            ->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('tag.name', 'VIP');
        $this->postJson($this->tagsRoute('attach', $workspace, $business, [$vip->uid]), ['contact_uid' => $contact->uid])->assertOk();
        $this->assertSame(['VIP'], $this->names($contact));
        $this->assertSame(1, ContactTag::query()->where('contact_id', $contact->id)->count());

        $this->deleteJson($this->tagsRoute('detach', $workspace, $business, [$vip->uid, $contact->uid]))->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame([], $this->names($contact));
        $this->assertTrue(Tag::query()->whereKey($vip->id)->exists(), 'removing a tag from a contact never deletes the tag');
    }

    public function test_creating_a_tag_inline_reuses_a_duplicate_and_fires_nothing_until_it_is_assigned(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $contact = $this->person($business, 'Maya');
        Event::fake([ContactTagAdded::class]);

        $first = $this->postJson($this->quickRoute($workspace, $business), ['name' => '  Venue visit '])->assertCreated()->assertJsonPath('created', true);
        $again = $this->postJson($this->quickRoute($workspace, $business), ['name' => 'venue   VISIT'])->assertOk()->assertJsonPath('created', false);

        $this->assertSame($first->json('tag.uid'), $again->json('tag.uid'));
        $this->assertSame(1, Tag::query()->where('business_id', $business->id)->count());
        Event::assertNotDispatched(ContactTagAdded::class);

        $this->postJson($this->tagsRoute('attach', $workspace, $business, [$first->json('tag.uid')]), ['contact_uid' => $contact->uid])->assertOk();
        Event::assertDispatchedTimes(ContactTagAdded::class, 1);
    }

    public function test_inline_tag_changes_need_the_update_permission_and_never_cross_a_business(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        [, $otherBusiness] = $this->crmTenant('Other Business', 'Other Workspace');
        $contact = $this->person($business, 'Maya');
        $foreign = $this->person($otherBusiness, 'Olga');
        $vip = $this->tag($business, 'VIP');

        $this->staffWith($workspace, ['view_contact']);
        $this->postJson($this->tagsRoute('attach', $workspace, $business, [$vip->uid]), ['contact_uid' => $contact->uid])->assertUnauthorized();
        $this->postJson($this->quickRoute($workspace, $business), ['name' => 'Sneaky'])->assertUnauthorized();
        $this->assertSame([], $this->names($contact));

        $this->authenticateAs($customer);
        $this->postJson($this->tagsRoute('attach', $workspace, $business, [$vip->uid]), ['contact_uid' => $foreign->uid])->assertNotFound();
        $this->assertSame([], $this->names($foreign));
    }

    // =================================================================
    // 2. New / Edit contact — searchable multi-tag selector
    // =================================================================

    public function test_the_contact_modals_carry_the_shared_picker_for_someone_who_may_tag(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $this->person($business, 'Maya');

        $html = $this->get($this->peopleRoute('index', $workspace, $business))->assertOk()->getContent();

        $this->assertSame(2, preg_match_all('/<div[^>]*data-mgx-tags[^>]*data-mg-tagpicker/', $html), 'the New and the Edit contact forms each host the picker');
        $this->assertSame(1, substr_count($html, 'js/crm/tag-picker.js'));
        $this->assertStringContainsString('&quot;mode&quot;:&quot;form&quot;', $html);
    }

    public function test_the_new_contact_form_saves_the_chosen_tags_and_refuses_an_archived_or_foreign_one(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        [, $otherBusiness] = $this->crmTenant('Other Business', 'Other Workspace');
        $this->authenticateAs($customer);
        $group = $this->formGroup($business);
        $vip = $this->tag($business, 'VIP');
        $wedding = $this->tag($business, 'Wedding');
        $old = $this->tag($business, 'Old');
        app(TagManager::class)->archiveTag($business, $old);
        $foreign = $this->tag($otherBusiness, 'Theirs');
        $body = ['country' => 'US', 'phone' => '(601) 692-6705', 'first_name' => 'Ann', 'group' => $group->uid];

        $this->postJson($this->peopleRoute('store', $workspace, $business), $body + ['tag_uids' => [$old->uid]])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['tags']]);
        $this->postJson($this->peopleRoute('store', $workspace, $business), $body + ['tag_uids' => [$foreign->uid]])->assertStatus(422);
        $this->assertSame(0, Contacts::query()->where('business_id', $business->id)->count(), 'nothing is created when a tag is refused');

        $response = $this->postJson($this->peopleRoute('store', $workspace, $business), $body + ['tag_uids' => [$vip->uid, $wedding->uid]])->assertOk();
        $contact = Contacts::query()->where('uid', $response->json('contact.uid'))->firstOrFail();
        $this->assertSame(['VIP', 'Wedding'], $this->names($contact));
    }

    public function test_the_edit_form_loads_the_current_tags_and_saves_exactly_the_chosen_set(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $group = $this->formGroup($business);
        $a = $this->tag($business, 'Alpha');
        $b = $this->tag($business, 'Beta');
        $c = $this->tag($business, 'Gamma');
        $created = $this->postJson($this->peopleRoute('store', $workspace, $business), ['country' => 'US', 'phone' => '(601) 692-6705', 'first_name' => 'Ann', 'group' => $group->uid, 'tag_uids' => [$a->uid, $b->uid]])->assertOk();
        $contact = Contacts::query()->where('uid', $created->json('contact.uid'))->firstOrFail();
        $payload = ['country' => 'US', 'phone' => '(601) 692-6705', 'first_name' => 'Ann', 'last_name' => '', 'email' => '', 'company' => '', 'notes' => '', 'group' => $group->uid];

        $this->getJson($this->peopleRoute('edit', $workspace, $business, [$contact->uid]))->assertOk()
            ->assertJsonPath('tags.0.name', 'Alpha')->assertJsonPath('tags.1.name', 'Beta')->assertJsonStructure(['tags' => [['uid', 'name', 'color', 'archived']]]);

        $this->postJson($this->peopleRoute('update', $workspace, $business, [$contact->uid]), $payload + ['tag_uids' => [$b->uid, $c->uid]])->assertOk();
        $this->assertSame(['Beta', 'Gamma'], $this->names($contact));

        $this->postJson($this->peopleRoute('update', $workspace, $business, [$contact->uid]), array_replace($payload, ['first_name' => 'Annie']))->assertOk();
        $this->assertSame(['Beta', 'Gamma'], $this->names($contact), 'a form that sends no tags leaves them alone');
        $this->assertSame('Annie', Contacts::query()->findOrFail($contact->id)->getValueByTag('FIRST_NAME'));

        $this->postJson($this->peopleRoute('update', $workspace, $business, [$contact->uid]), array_replace($payload, ['first_name' => 'Zed', 'tag_uids' => ['nope']]))
            ->assertStatus(422)->assertJsonStructure(['errors' => ['tags']]);
        $this->assertSame('Annie', Contacts::query()->findOrFail($contact->id)->getValueByTag('FIRST_NAME'), 'the whole edit rolls back with its tags');
        $this->assertSame(['Beta', 'Gamma'], $this->names($contact));
    }

    public function test_editing_a_contact_that_already_holds_many_tags_round_trips_them_and_limits_only_new_ones(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $group = $this->formGroup($business);
        $created = $this->postJson($this->peopleRoute('store', $workspace, $business), ['country' => 'US', 'phone' => '(601) 692-6705', 'first_name' => 'Ann', 'group' => $group->uid])->assertOk();
        $contact = Contacts::query()->where('uid', $created->json('contact.uid'))->firstOrFail();
        $existing = [];
        for ($i = 1; $i <= 30; $i++) {
            $existing[] = $tag = $this->tag($business, 'Held ' . $i);
            $this->giveTags($business, $contact, $tag); // the live picker / bulk add put no ceiling on a contact's tags
        }
        $payload = ['country' => 'US', 'phone' => '(601) 692-6705', 'first_name' => 'Ann', 'last_name' => '', 'email' => '', 'company' => '', 'notes' => '', 'group' => $group->uid];
        $held = array_map(fn (Tag $t) => $t->uid, $existing);

        // The modal submits the whole selection: an unrelated edit must save, with every tag kept.
        $this->postJson($this->peopleRoute('update', $workspace, $business, [$contact->uid]), array_replace($payload, ['first_name' => 'Annie', 'tag_uids' => $held]))->assertOk();
        $this->assertCount(30, $this->names($contact));
        $this->assertSame('Annie', Contacts::query()->findOrFail($contact->id)->getValueByTag('FIRST_NAME'));

        // Only NEW tags are limited per save.
        $fresh = [];
        for ($i = 1; $i <= 26; $i++) {
            $fresh[] = $this->tag($business, 'Fresh ' . $i)->uid;
        }
        $this->postJson($this->peopleRoute('update', $workspace, $business, [$contact->uid]), array_replace($payload, ['first_name' => 'Zed', 'tag_uids' => [...$held, ...$fresh]]))
            ->assertStatus(422)->assertJsonStructure(['errors' => ['tags']]);
        $this->assertCount(30, $this->names($contact), 'nothing changed');
        $this->assertSame('Annie', Contacts::query()->findOrFail($contact->id)->getValueByTag('FIRST_NAME'), 'the edit rolled back with it');

        $this->postJson($this->peopleRoute('update', $workspace, $business, [$contact->uid]), array_replace($payload, ['tag_uids' => [...$held, ...array_slice($fresh, 0, 25)]]))->assertOk();
        $this->assertCount(55, $this->names($contact));
    }

    // =================================================================
    // 4. Contacts list — pills, filter any / all / none, bulk
    // =================================================================

    /** @return array{0: \App\Models\Customer, 1: Business, 2: Workspace, 3: array<string, Contacts>, 4: array<string, Tag>} */
    private function listFixture(): array
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $a = $this->tag($business, 'Alpha', '#B5524C');
        $b = $this->tag($business, 'Beta', '#2F9C95');
        $cora = $this->person($business, 'Cora');
        $dev = $this->person($business, 'Dev');
        $eli = $this->person($business, 'Eli');
        $this->giveTags($business, $cora, $a, $b);
        $this->giveTags($business, $dev, $a);

        return [$customer, $business, $workspace, ['cora' => $cora, 'dev' => $dev, 'eli' => $eli], ['a' => $a, 'b' => $b]];
    }

    private function listNames(Workspace $workspace, Business $business, array $query): array
    {
        $html = $this->get($this->peopleRoute('index', $workspace, $business) . '?' . http_build_query($query))->assertOk()->getContent();

        return array_values(array_filter(['Cora', 'Dev', 'Eli'], fn (string $name) => str_contains($html, $name . ' Tester')));
    }

    public function test_the_contacts_list_shows_coloured_tag_pills_on_each_row(): void
    {
        [, $business, $workspace] = $this->listFixture();

        $html = $this->get($this->peopleRoute('index', $workspace, $business))->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'data-role="contact-tags"'), 'only contacts that have tags show the pill row');
        $this->assertStringContainsString('--tag: #B5524C', $html);
        $this->assertStringContainsString('--tag: #2F9C95', $html);
    }

    public function test_the_contacts_list_filters_by_tag_any_all_and_none(): void
    {
        [, $business, $workspace, , $tags] = $this->listFixture();
        $both = ['tags' => [$tags['a']->uid, $tags['b']->uid]];

        $this->assertSame(['Cora', 'Dev'], $this->listNames($workspace, $business, $both + ['tag_mode' => 'any']));
        $this->assertSame(['Cora'], $this->listNames($workspace, $business, $both + ['tag_mode' => 'all']));
        $this->assertSame(['Eli'], $this->listNames($workspace, $business, $both + ['tag_mode' => 'none']));
        $this->assertSame(['Cora', 'Dev', 'Eli'], $this->listNames($workspace, $business, ['tags' => ['not-a-tag']]), 'an unknown tag is ignored, never a hidden empty list');
        $this->assertSame(['Cora', 'Dev'], $this->listNames($workspace, $business, $both + ['tag_mode' => 'sideways']), 'an unknown mode falls back to any');
    }

    public function test_another_business_tag_never_narrows_this_businesss_list(): void
    {
        [, $business, $workspace] = $this->listFixture();
        [, $otherBusiness] = $this->crmTenant('Other Business', 'Other Workspace');
        $foreign = $this->tag($otherBusiness, 'Alpha');

        $this->assertSame(['Cora', 'Dev', 'Eli'], $this->listNames($workspace, $business, ['tags' => [$foreign->uid], 'tag_mode' => 'any']));
    }

    public function test_the_list_reads_every_rows_tags_in_one_query(): void
    {
        [, $business, $workspace] = $this->listFixture();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($this->peopleRoute('index', $workspace, $business))->assertOk();
        $reads = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'contact_tags') && str_contains($sql, 'join'));
        DB::disableQueryLog();

        $this->assertCount(1, $reads);
    }

    public function test_bulk_add_and_remove_change_every_chosen_contact_and_report_what_changed(): void
    {
        [, $business, $workspace, $people, $tags] = $this->listFixture();
        $uids = [$people['cora']->uid, $people['dev']->uid, $people['eli']->uid];

        $this->postJson($this->tagsRoute('bulk', $workspace, $business), ['action' => 'add', 'contact_uids' => $uids, 'tag_uids' => [$tags['a']->uid, $tags['b']->uid]])
            ->assertOk()->assertJsonPath('changed', 3)->assertJsonPath('message', 'Added 2 tags to 3 contacts.');
        $this->assertSame(['Alpha', 'Beta'], $this->names($people['eli']));
        $this->assertSame(['Alpha', 'Beta'], $this->names($people['dev']));

        $this->postJson($this->tagsRoute('bulk', $workspace, $business), ['action' => 'remove', 'contact_uids' => [$people['cora']->uid], 'tag_uids' => [$tags['a']->uid]])
            ->assertOk()->assertJsonPath('changed', 1)->assertJsonPath('message', 'Removed “Alpha” from 1 contact.');
        $this->assertSame(['Beta'], $this->names($people['cora']));
        $this->assertTrue(Tag::query()->whereKey($tags['a']->id)->exists());
    }

    public function test_bulk_changes_are_all_or_nothing_business_scoped_and_permissioned(): void
    {
        [$customer, $business, $workspace, $people, $tags] = $this->listFixture();
        [, $otherBusiness] = $this->crmTenant('Other Business', 'Other Workspace');
        $foreign = $this->person($otherBusiness, 'Olga');
        $archived = $this->tag($business, 'Old');
        app(TagManager::class)->archiveTag($business, $archived);

        $this->postJson($this->tagsRoute('bulk', $workspace, $business), ['action' => 'add', 'contact_uids' => [$people['eli']->uid, $foreign->uid], 'tag_uids' => [$tags['b']->uid]])->assertNotFound();
        $this->assertSame([], $this->names($people['eli']), 'one foreign contact stops the whole request');
        $this->assertSame([], $this->names($foreign));

        $this->postJson($this->tagsRoute('bulk', $workspace, $business), ['action' => 'add', 'contact_uids' => [$people['eli']->uid], 'tag_uids' => [$archived->uid]])->assertStatus(422);
        $this->assertSame([], $this->names($people['eli']));

        $this->postJson($this->tagsRoute('bulk', $workspace, $business), ['action' => 'add', 'contact_uids' => [], 'tag_uids' => [$tags['a']->uid]])->assertStatus(422);

        $this->staffWith($workspace, ['view_contact']);
        $this->postJson($this->tagsRoute('bulk', $workspace, $business), ['action' => 'add', 'contact_uids' => [$people['eli']->uid], 'tag_uids' => [$tags['a']->uid]])->assertUnauthorized();
        $this->assertSame([], $this->names($people['eli']));

        $html = $this->get($this->peopleRoute('index', $workspace, $business))->getContent();
        $this->assertStringNotContainsString('data-role="contacts-bulk"', $html, 'the bulk bar is offered only to someone who may tag');
    }

    // =================================================================
    // 5. Opportunities — cards, detail, filter
    // =================================================================

    public function test_opportunity_cards_show_the_linked_contacts_tags_and_the_board_filters_by_them(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $pipeline = $this->standardPipeline($business);
        $tagged = $this->person($business, 'Tess');
        $plain = $this->person($business, 'Pia');
        $vip = $this->tag($business, 'VIP', '#2F9C95');
        $this->giveTags($business, $tagged, $vip);
        $this->deal($business, $pipeline, $tagged, 'Wedding for Tess');
        $this->deal($business, $pipeline, $plain, 'Brunch for Pia');
        $board = $this->crmRoute('board', $workspace, $business);

        $html = $this->get($board)->assertOk()->getContent();
        $this->assertStringContainsString('data-role="crm-card-tags"', $html);
        $this->assertStringContainsString('--tag: #2F9C95', $html);
        $this->assertStringContainsString('Wedding for Tess', $html);
        $this->assertStringContainsString('Brunch for Pia', $html);

        $any = $this->get($board . '?' . http_build_query(['tags' => [$vip->uid], 'tag_mode' => 'any']))->assertOk()->getContent();
        $this->assertStringContainsString('Wedding for Tess', $any);
        $this->assertStringNotContainsString('Brunch for Pia', $any);

        $none = $this->get($board . '?' . http_build_query(['tags' => [$vip->uid], 'tag_mode' => 'none']))->assertOk()->getContent();
        $this->assertStringNotContainsString('Wedding for Tess', $none);
        $this->assertStringContainsString('Brunch for Pia', $none);
    }

    public function test_the_opportunity_details_manage_the_contacts_tags_with_the_shared_picker(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $pipeline = $this->standardPipeline($business);
        $contact = $this->person($business, 'Tess');
        $this->giveTags($business, $contact, $this->tag($business, 'VIP'));
        $deal = $this->deal($business, $pipeline, $contact, 'Wedding for Tess');

        $html = $this->get($this->crmRoute('opportunities.show', $workspace, $business, [$deal->uid]))->assertOk()->getContent();

        $this->assertStringContainsString('data-role="od-tags-card"', $html);
        $this->assertStringContainsString('data-role="opportunity-contact-tags"', $html);
        $this->assertStringContainsString('&quot;contactUid&quot;:&quot;' . $contact->uid . '&quot;', $html);
        $this->assertStringContainsString('VIP', $html);
    }

    // =================================================================
    // 6. Automations — inline creation in the If/Else "has tag" condition
    // =================================================================

    public function test_the_if_else_condition_form_and_the_builder_bundle_offer_inline_tag_creation(): void
    {
        $form = view('customer.Automations.Workflows.partials.node-form-if-else')->render();
        $bundle = (string) file_get_contents(public_path('js/automations/workflow-builder.js'));

        $this->assertStringContainsString('data-role="wf-condition-newtag-save"', $form);
        $this->assertStringContainsString('wf-condition-newtag-save', $bundle, 'the committed bundle was rebuilt with the new control');
        $this->assertStringContainsString('+ Create a tag', $form);
    }
}
