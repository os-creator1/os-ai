<?php

namespace Tests\Feature\Crm\Tags;

use App\Enums\Automation\Workflow\WorkflowTriggerType;
use App\Enums\Workspace\WorkspaceMembershipRole;
use App\Events\Crm\ContactTagAdded;
use App\Events\Crm\ContactTagRemoved;
use App\Library\Automation\Workflow\WorkflowReferenceCatalogLoader;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Library\Crm\TagManager;
use App\Library\Crm\TagPalette;
use App\Models\Business;
use App\Models\Contacts;
use App\Models\CrmOpportunity;
use App\Models\Tag;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Automations\Workflow\Foundations\Support\BuildsFoundationWorkflows;
use Tests\Feature\Crm\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Settings → Tags and the inline picker's server half: create with a colour,
 * rename and recolour, archive and restore, permanent deletion (one and many)
 * with its safety rules, inline creation without duplicates, and isolation.
 */
class SettingsTagsTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCrmFixtures;
    use BuildsFoundationWorkflows;

    private function manager(): TagManager
    {
        return app(TagManager::class);
    }

    private function url(string $name, Workspace $workspace, Business $business, array $extra = []): string
    {
        return route('customer.workspaces.businesses.settings.tags.' . $name, [$workspace->uid, $business->uid, ...$extra]);
    }

    /** A staff member of this Workspace holding exactly these permissions. */
    private function staffWith(Workspace $workspace, Business $business, array $permissions): void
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

    // =================================================================
    // Create, colour, rename
    // =================================================================

    public function test_a_tag_is_created_with_a_custom_colour_and_shown_in_it(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);

        $this->post($this->url('store', $workspace, $business), ['name' => '  Wedding ', 'color' => '#2f9c95'])->assertRedirect();

        $tag = Tag::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('Wedding', $tag->name);
        $this->assertSame('#2F9C95', $tag->color);

        $html = $this->get($this->url('index', $workspace, $business))->assertOk()->getContent();
        $this->assertStringContainsString('--tag: #2F9C95', $html);
        $this->assertStringContainsString('Wedding', $html);
    }

    public function test_a_tag_without_a_colour_gets_a_stable_palette_colour_and_a_bad_colour_is_refused(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);

        $plain = $this->manager()->createTag($business, 'Plain');
        $this->assertNull($plain->color);
        $this->assertContains($plain->displayColor(), TagPalette::SWATCHES);
        $this->assertSame($plain->displayColor(), $plain->fresh()->displayColor(), 'The fallback colour never changes between loads.');

        $this->post($this->url('store', $workspace, $business), ['name' => 'Bad', 'color' => 'red'])
            ->assertSessionHasErrors('tag');
        $this->assertSame(0, Tag::query()->where('name', 'Bad')->count());
    }

    public function test_a_tag_can_be_renamed_and_recoloured_in_one_save(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $tag = $this->manager()->createTag($business, 'VIP', '#B4514A');
        $contact = $this->crmContact($business);
        $this->manager()->attachTag($business, $contact, $tag);

        $this->post($this->url('update', $workspace, $business, [$tag->uid]), ['name' => 'Important', 'color' => '#3F7CC4'])->assertRedirect();

        $fresh = $tag->fresh();
        $this->assertSame(['Important', '#3F7CC4'], [$fresh->name, $fresh->color]);
        $this->assertTrue($this->manager()->tagsForContact($business, $contact)->contains('id', $tag->id), 'The contact keeps the renamed tag.');

        $this->post($this->url('update', $workspace, $business, [$tag->uid]), ['name' => 'Important', 'color' => ''])->assertRedirect();
        $this->assertNull($tag->fresh()->color, 'An empty colour returns the tag to its default colour.');
    }

    public function test_duplicate_names_are_refused_whatever_the_capitalisation_or_spacing(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $first = $this->manager()->createTag($business, 'VIP');
        $other = $this->manager()->createTag($business, 'Referral');

        $this->post($this->url('store', $workspace, $business), ['name' => '  vip  '])->assertSessionHasErrors('tag');
        $this->post($this->url('update', $workspace, $business, [$other->uid]), ['name' => 'Vip'])->assertSessionHasErrors('tag');

        $this->assertSame(2, Tag::query()->where('business_id', $business->id)->count());
        $this->assertSame('Referral', $other->fresh()->name);

        // Another Business may use the same name.
        [, $businessB] = $this->crmTenant('Business B', 'Workspace B');
        $this->assertSame('VIP', $this->manager()->createTag($businessB, 'VIP')->name);
        $this->assertNotNull($first);
    }

    // =================================================================
    // Archive, restore, filters
    // =================================================================

    public function test_a_tag_is_archived_and_restored_and_an_archived_tag_cannot_be_attached(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $tag = $this->manager()->createTag($business, 'Seasonal');
        $contact = $this->crmContact($business);

        $this->post($this->url('archive', $workspace, $business, [$tag->uid]))->assertRedirect();
        $this->assertTrue($tag->fresh()->isArchived());

        $page = $this->get($this->url('index', $workspace, $business))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-status="archived"[^>]*hidden|data-status="archived"/', $page);

        $this->expectException(CrmRuleException::class);

        try {
            $this->manager()->attachTag($business, $contact, $tag->fresh());
        } finally {
            $this->post($this->url('restore', $workspace, $business, [$tag->uid]))->assertRedirect();
            $this->assertFalse($tag->fresh()->isArchived());
            $this->assertNotNull($this->manager()->attachTag($business, $contact, $tag->fresh()), 'A restored tag can be attached again.');
        }
    }

    public function test_the_page_lists_each_tag_with_the_number_of_contacts_using_it(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $tag = $this->manager()->createTag($business, 'VIP');
        $this->manager()->createTag($business, 'Unused');
        foreach (range(1, 3) as $i) {
            $this->manager()->attachTag($business, $this->crmContact($business), $tag);
        }

        $html = $this->get($this->url('index', $workspace, $business))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-name="VIP"[^>]*data-contacts="3"/', $html);
        $this->assertMatchesRegularExpression('/data-name="Unused"[^>]*data-contacts="0"/', $html);
        $this->assertStringContainsString('data-role="tag-bulk-delete"', $html, 'Bulk selection and deletion are offered.');
        $this->assertStringContainsString('data-role="tag-search"', str_replace('id="tags-search"', 'data-role="tag-search"', $html));
    }

    public function test_the_old_standalone_address_leads_to_settings_tags(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);

        $this->get(route('customer.workspaces.businesses.tags.index', [$workspace->uid, $business->uid]))
            ->assertRedirect($this->url('index', $workspace, $business));
    }

    // =================================================================
    // Permanent deletion
    // =================================================================

    public function test_deleting_a_tag_removes_it_from_contacts_but_keeps_contacts_and_opportunities(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $tag = $this->manager()->createTag($business, 'VIP');
        $keep = $this->manager()->createTag($business, 'Keep');
        $contact = $this->crmContact($business);
        $deal = $this->deal($business, null, $contact);
        $this->manager()->attachTag($business, $contact, $tag);
        $this->manager()->attachTag($business, $contact, $keep);

        Event::fake([ContactTagRemoved::class, ContactTagAdded::class]);

        $this->post($this->url('delete', $workspace, $business, [$tag->uid]))
            ->assertRedirect()
            ->assertSessionHas('flash_success', 'Tag deleted and removed from 1 contact.');

        $this->assertNull(Tag::query()->find($tag->id));
        $this->assertSame(0, DB::table('contact_tags')->where('tag_id', $tag->id)->count());
        $this->assertSame(1, DB::table('contact_tags')->where('tag_id', $keep->id)->count(), 'Other tags are untouched.');
        $this->assertNotNull(Contacts::query()->find($contact->id), 'The contact is not deleted.');
        $this->assertNotNull(CrmOpportunity::query()->find($deal->id), 'The opportunity is not deleted.');
        Event::assertNotDispatched(ContactTagRemoved::class);
    }

    public function test_a_tag_an_automation_uses_cannot_be_deleted_and_the_automation_is_named(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->activate($business);
        $this->authenticateAs($customer);
        $used = $this->manager()->createTag($business, 'Hot lead');
        $free = $this->manager()->createTag($business, 'Free');
        $this->triggerWorkflow($business, WorkflowTriggerType::ManualEnrollment, [], [$this->addTagStep($used->id), $this->endStep()], 'Warm up new leads');

        $this->post($this->url('delete', $workspace, $business, [$used->uid]))
            ->assertRedirect()
            ->assertSessionHas('tag_blockers');

        $this->assertNotNull(Tag::query()->find($used->id), 'Nothing was deleted.');
        $page = $this->get($this->url('index', $workspace, $business))->assertOk()->getContent();
        $this->assertStringContainsString('Warm up new leads', $page, 'The page names the automation that still uses the tag.');

        // A tag no automation uses is still deletable.
        $this->post($this->url('delete', $workspace, $business, [$free->uid]))->assertSessionHas('flash_success');
        $this->assertNull(Tag::query()->find($free->id));
    }

    public function test_a_tag_used_only_as_a_trigger_filter_or_condition_is_also_protected(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $this->activate($business);
        $filtered = $this->manager()->createTag($business, 'Filter tag');
        $this->triggerWorkflow($business, WorkflowTriggerType::ContactTagAdded, ['tag_id' => $filtered->id], null, 'Tag trigger');

        try {
            $this->manager()->deleteTags($business, [$filtered], $workspace->uid, $business->uid);
            $this->fail('A tag used by a trigger filter must not be deletable.');
        } catch (\App\Library\Crm\TagInUseException $exception) {
            $this->assertSame('Tag trigger', $exception->blockers[0]['uses'][0]['name']);
        }

        $this->assertNotNull(Tag::query()->find($filtered->id));
    }

    public function test_bulk_delete_is_all_or_nothing(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->activate($business);
        $this->authenticateAs($customer);
        $a = $this->manager()->createTag($business, 'A');
        $b = $this->manager()->createTag($business, 'B');
        $used = $this->manager()->createTag($business, 'Used');
        $this->triggerWorkflow($business, WorkflowTriggerType::ManualEnrollment, [], [$this->addTagStep($used->id), $this->endStep()], 'Uses a tag');

        $this->post($this->url('bulk-delete', $workspace, $business), ['tags' => [$a->uid, $used->uid]])
            ->assertSessionHas('flash_error');
        $this->assertSame(3, Tag::query()->where('business_id', $business->id)->count(), 'One blocked tag means none are deleted.');

        $this->manager()->attachTag($business, $this->crmContact($business), $a);
        $this->post($this->url('bulk-delete', $workspace, $business), ['tags' => [$a->uid, $b->uid]])
            ->assertSessionHas('flash_success', '2 tags deleted and removed from 1 contact.');
        $this->assertSame(1, Tag::query()->where('business_id', $business->id)->count());
    }

    public function test_a_failure_part_way_through_a_bulk_delete_rolls_everything_back(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $a = $this->manager()->createTag($business, 'A');
        $b = $this->manager()->createTag($business, 'B');
        $this->manager()->attachTag($business, $this->crmContact($business), $a);

        $deletes = 0;
        DB::beforeExecuting(function (string $query) use (&$deletes): void {
            if (str_starts_with(strtolower($query), 'delete from `tags`') && ++$deletes === 2) {
                throw new \RuntimeException('simulated failure');
            }
        });

        try {
            $this->manager()->deleteTags($business, [$a, $b], $workspace->uid, $business->uid);
            $this->fail('The simulated failure must surface.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('simulated failure', $exception->getMessage());
        }

        $this->assertSame(2, Tag::query()->where('business_id', $business->id)->count(), 'Neither tag was deleted.');
        $this->assertSame(1, DB::table('contact_tags')->where('tag_id', $a->id)->count(), 'The membership came back with the rollback.');
    }

    // =================================================================
    // Inline creation and search
    // =================================================================

    public function test_inline_creation_creates_selects_and_never_duplicates(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        Event::fake([ContactTagAdded::class, ContactTagRemoved::class]);

        $created = $this->postJson($this->url('quick', $workspace, $business), ['name' => ' Referral '])
            ->assertCreated()->assertJsonPath('created', true)->assertJsonPath('tag.name', 'Referral');
        $this->assertContains($created->json('tag.color'), TagPalette::SWATCHES);

        // Same name in any case or spacing returns the same tag and creates nothing.
        $again = $this->postJson($this->url('quick', $workspace, $business), ['name' => 'REFERRAL'])
            ->assertOk()->assertJsonPath('created', false);
        $this->assertSame($created->json('tag.id'), $again->json('tag.id'));
        $this->assertSame(1, Tag::query()->where('business_id', $business->id)->count());

        // Creating attaches the tag to nobody and raises nothing an automation could hear.
        $this->assertSame(0, DB::table('contact_tags')->count());
        Event::assertNotDispatched(ContactTagAdded::class);
    }

    public function test_inline_creation_does_not_revive_an_archived_tag(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $tag = $this->manager()->createTag($business, 'Old');
        $this->manager()->archiveTag($business, $tag);

        $this->postJson($this->url('quick', $workspace, $business), ['name' => 'old'])
            ->assertStatus(422)->assertJsonPath('message', '"Old" is archived. Restore it in Settings → Tags to use it again.');
        $this->assertTrue($tag->fresh()->isArchived());
        $this->assertSame(1, Tag::query()->where('business_id', $business->id)->count());
    }

    public function test_search_offers_active_tags_of_this_business_only_and_flags_an_exact_match(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        [, $other] = $this->crmTenant('Business B', 'Workspace B');
        $this->authenticateAs($customer);
        $this->manager()->createTag($business, 'Wedding');
        $this->manager()->createTag($business, 'Wedding guest');
        $archived = $this->manager()->createTag($business, 'Wedding old');
        $this->manager()->archiveTag($business, $archived);
        $this->manager()->createTag($other, 'Wedding elsewhere');

        $response = $this->getJson($this->url('search', $workspace, $business) . '?q=wedding')->assertOk();
        $this->assertSame(['Wedding', 'Wedding guest'], collect($response->json('tags'))->pluck('name')->sort()->values()->all());
        $this->assertTrue($response->json('exact'));

        $this->getJson($this->url('search', $workspace, $business) . '?q=wed')->assertOk()->assertJsonPath('exact', false);
    }

    public function test_the_automation_catalog_carries_each_tags_colour_for_the_pill(): void
    {
        [, $business] = $this->crmTenant();
        $coloured = $this->manager()->createTag($business, 'Coloured', '#6B5BC9');
        $plain = $this->manager()->createTag($business, 'Plain');

        $tags = collect(app(WorkflowReferenceCatalogLoader::class)->forBusiness($business)->tags())->keyBy('id');

        $this->assertSame('#6B5BC9', $tags[$coloured->id]['color']);
        $this->assertSame($plain->displayColor(), $tags[$plain->id]['color']);
    }

    // =================================================================
    // Permissions and isolation
    // =================================================================

    public function test_view_permission_reads_but_only_update_permission_changes_anything(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $tag = $this->manager()->createTag($business, 'VIP');
        $this->staffWith($workspace, $business, ['view_contact']);

        // Reading is allowed (the page itself needs a full customer profile to draw its navbar, so the read is proven on the JSON side).
        $this->getJson($this->url('search', $workspace, $business))->assertOk()->assertJsonPath('tags.0.name', 'VIP');

        $this->post($this->url('store', $workspace, $business), ['name' => 'New'])->assertUnauthorized();
        $this->postJson($this->url('quick', $workspace, $business), ['name' => 'New'])->assertUnauthorized();
        $this->post($this->url('update', $workspace, $business, [$tag->uid]), ['name' => 'X'])->assertUnauthorized();
        $this->post($this->url('archive', $workspace, $business, [$tag->uid]))->assertUnauthorized();
        $this->post($this->url('restore', $workspace, $business, [$tag->uid]))->assertUnauthorized();
        $this->post($this->url('delete', $workspace, $business, [$tag->uid]))->assertUnauthorized();
        $this->post($this->url('bulk-delete', $workspace, $business), ['tags' => [$tag->uid]])->assertUnauthorized();

        $this->assertSame(['VIP'], Tag::query()->pluck('name')->all());
    }

    public function test_another_business_cannot_read_or_change_these_tags(): void
    {
        [$customerA, $businessA, $workspaceA] = $this->crmTenant('Business A', 'Workspace A');
        [, $businessB] = $this->crmTenant('Business B', 'Workspace B');
        $tagB = $this->manager()->createTag($businessB, 'Theirs');
        $this->authenticateAs($customerA);

        $this->post($this->url('update', $workspaceA, $businessA, [$tagB->uid]), ['name' => 'Mine'])->assertNotFound();
        $this->post($this->url('delete', $workspaceA, $businessA, [$tagB->uid]))->assertNotFound();
        $this->post($this->url('restore', $workspaceA, $businessA, [$tagB->uid]))->assertNotFound();
        $this->post($this->url('bulk-delete', $workspaceA, $businessA), ['tags' => [$tagB->uid]])->assertNotFound();
        $this->assertStringNotContainsString('Theirs', $this->get($this->url('index', $workspaceA, $businessA))->getContent());
        $this->assertStringNotContainsString('Theirs', $this->getJson($this->url('search', $workspaceA, $businessA))->getContent());

        // And A's own URLs never reach B's workspace.
        $this->get($this->url('index', $workspaceA, $businessB))->assertNotFound();
        $this->assertSame('Theirs', $tagB->fresh()->name);
    }

    public function test_settings_lists_tags_as_a_menu_entry(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);

        $html = $this->get(route('customer.workspaces.businesses.settings.show', [$workspace->uid, $business->uid]))->assertOk()->getContent();

        $this->assertStringContainsString($this->url('index', $workspace, $business), $html);
    }
}
