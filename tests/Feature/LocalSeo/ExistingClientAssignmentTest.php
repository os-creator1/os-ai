<?php

namespace Tests\Feature\LocalSeo;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\Business;
use App\Models\Role;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\PlatformOwner\Concerns\PlatformOwnerFixtures;
use Tests\TestCase;

class ExistingClientAssignmentTest extends TestCase
{
    use RefreshDatabase;
    use PlatformOwnerFixtures;

    private Workspace $agency;
    private Workspace $client;
    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPlatformOwnerFixtures();
        [, , $this->agency] = $this->tenant(WorkspacePlanTier::Agency, 'Agency', 'My agency');
        [, $this->business, $this->client] = $this->tenant();
    }

    private function operator(): User
    {
        $user = $this->actingAsPlatformOwner();
        $role = Role::create(['name' => 'Relationship operator', 'status' => 1]);
        $role->permissions()->create(['name' => AgencyClientRelationshipManager::PLATFORM_RELATIONSHIP_PERMISSION]);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function preview(): array
    {
        $response = $this->get(route('admin.workspaces.agency.review', [
            'workspace' => $this->client, 'agency' => $this->agency->uid,
        ]))->assertOk()->assertSee($this->business->name)->assertSee('Assign to My agency');
        $this->assertNotEmpty($response->viewData('review'));

        return ['review' => $response->viewData('review'), 'confirmed' => '1'];
    }

    private function submit(array $data)
    {
        return $this->post(route('admin.workspaces.agency.assign', $this->client), $data);
    }

    public function test_the_existing_business_appears_only_on_the_selected_board_and_replay_fails(): void
    {
        [, , $other] = $this->tenant(WorkspacePlanTier::Agency);
        $actor = $this->operator();
        $this->get(route('admin.workspaces.show', $this->client))->assertOk()->assertSee('Assign agency');
        $data = $this->preview();
        $board = app(AgencySeoBoard::class);
        $this->assertNull($board->business($this->agency, $this->business->uid));
        $this->submit($data)->assertRedirect(route('admin.workspaces.show', $this->client));
        $this->assertTrue($this->business->is($board->business($this->agency, $this->business->uid)));
        $this->assertNull($board->business($other, $this->business->uid));
        $this->assertEquals($this->client->owner_user_id, $this->client->fresh()->owner_user_id);
        $link = app(AgencyClientRelationshipManager::class)->findActiveForClientWorkspace($this->client->id);
        $this->assertEquals($actor->id, $link->established_by_user_id);
        $this->submit($data)->assertSessionHasErrors('agency');
        $this->assertDatabaseCount('agency_client_workspace_relationships', 1);
    }

    public function test_session_permissions_alone_cannot_grant_access(): void
    {
        $this->actingAsPlatformOwner([...$this->ownerPermissions, AgencyClientRelationshipManager::PLATFORM_RELATIONSHIP_PERMISSION]);
        $this->get(route('admin.workspaces.agency.review', $this->client))->assertForbidden();
        $this->submit([])->assertForbidden();
        $this->assertDatabaseCount('agency_client_workspace_relationships', 0);
    }

    public function test_confirmation_and_unchanged_business_scope_are_required(): void
    {
        $this->operator();
        $data = $this->preview();
        $this->submit(['review' => $data['review']])->assertSessionHasErrors('confirmed');
        Business::whereKey($this->business->id)->update(['name' => 'Changed after preview']);
        $this->submit($data)->assertSessionHasErrors('agency');
        $this->assertDatabaseCount('agency_client_workspace_relationships', 0);
    }

    public function test_another_agency_cannot_be_replaced_after_preview(): void
    {
        [, , $other] = $this->tenant(WorkspacePlanTier::Agency);
        $this->operator();
        $data = $this->preview();
        $links = app(AgencyClientRelationshipManager::class);
        $links->create($other->owner_user_id, $other, $this->client);
        $this->submit($data)->assertSessionHasErrors('agency');
        $this->assertEquals($other->id, $links->findActiveForClientWorkspace($this->client->id)->agency_workspace_id);
    }

    public function test_deactivated_agency_is_rechecked_when_confirming(): void
    {
        $this->operator();
        $data = $this->preview();
        $this->agency->update(['is_active' => false]);
        $this->submit($data)->assertSessionHasErrors('agency');
        $this->assertDatabaseCount('agency_client_workspace_relationships', 0);
    }
}
