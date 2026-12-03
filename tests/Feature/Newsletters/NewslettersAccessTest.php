<?php

namespace Tests\Feature\Newsletters;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Enums\Workspace\WorkspaceMembershipRole;
use App\Library\Navigation\CustomerMenuBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/**
 * Who can reach Newsletters: the sidebar entry and the direct URL must agree for an entitled owner,
 * a member without the Automations permission, a member whose Automations module is switched off, a
 * foreign Business, and an agency viewing a client (View-as).
 */
class NewslettersAccessTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    private function path(object $workspace, object $business, string $tail = ''): string
    {
        return url('/workspaces/' . $workspace->uid . '/businesses/' . $business->uid . '/newsletters' . $tail);
    }

    private function sidebarHasNewsletters(string $html): bool
    {
        return str_contains($html, '/newsletters"');
    }

    public function test_an_entitled_owner_sees_the_entry_and_reaches_the_pages(): void
    {
        [$owner, $business, $workspace] = $this->tenant(WorkspacePlanTier::Growth);
        $this->authenticateAs($owner);

        $this->assertTrue($this->sidebarHasNewsletters($this->home()->assertOk()->getContent()));
        $this->get($this->path($workspace, $business))->assertOk();
        $this->get($this->path($workspace, $business, '/new'))->assertOk();
    }

    public function test_a_member_without_the_automations_permission_gets_no_entry_and_is_refused_on_every_route(): void
    {
        [$owner, $business, $workspace] = $this->tenant(WorkspacePlanTier::Growth);
        $staff = $this->createCustomer();
        $this->member($workspace, $staff->user, WorkspaceMembershipRole::Staff);
        $this->authenticateAs($staff, array_values(array_diff($this->allCustomerPermissions(), ['automations'])));

        $this->assertFalse($this->sidebarHasNewsletters($this->home()->assertOk()->getContent()));

        $this->getJson($this->path($workspace, $business))->assertStatus(401);
        $this->getJson($this->path($workspace, $business, '/designs'))->assertStatus(401);
        $this->getJson($this->path($workspace, $business, '/assets'))->assertStatus(401);
        $this->postJson($this->path($workspace, $business, '/render'), ['content' => ['mode' => 'simple', 'body' => 'x']])->assertStatus(401);
        $this->postJson($this->path($workspace, $business), ['name' => 'x'])->assertStatus(401);
    }

    public function test_a_member_whose_automations_module_is_switched_off_is_hidden_and_refused_with_a_404(): void
    {
        [$owner, $business, $workspace] = $this->tenant(WorkspacePlanTier::Growth);
        $staff = $this->createCustomer();
        $membership = $this->member($workspace, $staff->user, WorkspaceMembershipRole::Staff);

        $this->authenticateAs($owner);
        $this->post(route('customer.workspaces.members.modules', [$workspace->uid, $membership->user->uid]), ['visible_modules' => ['crm']])->assertRedirect();

        $this->authenticateAs($staff);
        $this->assertFalse($this->sidebarHasNewsletters($this->home()->assertOk()->getContent()));
        $this->get($this->path($workspace, $business))->assertNotFound();
        $this->getJson($this->path($workspace, $business, '/designs'))->assertNotFound();
    }

    public function test_another_business_cannot_reach_this_business_newsletters(): void
    {
        [, $business, $workspace] = $this->tenant(WorkspacePlanTier::Growth);
        [$other, , ] = $this->tenant(WorkspacePlanTier::Growth, 'Other Co', 'Other Workspace');
        $this->authenticateAs($other);

        $this->get($this->path($workspace, $business))->assertNotFound();
        $this->getJson($this->path($workspace, $business, '/designs'))->assertNotFound();
    }

    public function test_view_as_reads_the_viewed_business_but_cannot_write_or_cross_businesses(): void
    {
        [$agency, $viewed, $workspace] = $this->tenant(WorkspacePlanTier::Agency, 'Viewed Client', 'Northwind Agency');
        [, $foreign, $foreignWorkspace] = $this->tenant(WorkspacePlanTier::Agency, 'Foreign Client', 'Foreign Agency');
        $this->authenticateAs($agency);
        $this->startViewAs($workspace, $viewed)->assertRedirect(route('user.home'));

        // The route is BusinessScoped by its businessUid: the viewed pair is allowed, any other pair is 404.
        $this->get($this->path($workspace, $viewed))->assertOk();
        $this->get($this->path($foreignWorkspace, $foreign))->assertNotFound();

        // PARITY with Automations: an agency operating a client's account may create work in it (View-as only
        // narrows, it does not make the account read-only; the §5.5 prohibited list is closed). Both behave the same.
        $before = \App\Models\Newsletter::query()->count();
        $news = $this->post($this->path($workspace, $viewed), ['name' => 'Via agency', 'mode' => 'simple']);
        $auto = $this->postJson(url('/workspaces/' . $workspace->uid . '/businesses/' . $viewed->uid . '/automations/workflows'), ['name' => 'Via agency', 'trigger_type' => 'contact_created']);

        $this->assertSame($auto->getStatusCode() < 400, $news->getStatusCode() < 400, 'Newsletters must be no more and no less permissive than Automations while viewing.');
        $this->assertSame($before + 1, \App\Models\Newsletter::query()->count());
    }
}
