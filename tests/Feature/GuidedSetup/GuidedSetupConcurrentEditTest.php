<?php

namespace Tests\Feature\GuidedSetup;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Models\Business;
use App\Models\GuidedSetupSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

/**
 * An edit made while a build is writing. Not wrapped in a transaction, so a second connection can see and contend for
 * the rows; the database is rebuilt before and after.
 */
class GuidedSetupConcurrentEditTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    protected function setUp(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::setUp();
        $this->bootGuidedSetup();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        RefreshDatabaseState::$migrated = false;
    }

    /** @return array{0: array<string, mixed>, 1: GuidedSetupSession, 2: Business} */
    private function linked(): array
    {
        $this->boothSite();
        $topology = $this->createAgencyManagedClient(clientBusinessName: 'Managed Client', clientWorkspaceName: 'Managed Client Workspace');
        $this->assignTier($topology['clientWorkspace'], WorkspacePlanTier::Growth);
        $this->signIn($topology['agencyOwner']);
        $uid = $topology['agencyWorkspace']->uid;
        $this->post(route('customer.guided-setup.agency.drafts.store', ['workspaceUid' => $uid]), [
            'name' => 'Managed Client', 'website' => 'https://snapbooth.example', 'type' => 'photo_booth', 'city' => 'Austin',
        ])->assertSessionHasNoErrors();
        $draft = GuidedSetupSession::query()->latest('id')->firstOrFail();
        $this->post(route('customer.guided-setup.agency.drafts.share', ['workspaceUid' => $uid, 'session' => $draft->uid]), ['client' => $topology['clientWorkspace']->uid])->assertSessionHasNoErrors();

        return [$topology, $draft->refresh(), $topology['clientBusiness']];
    }

    /** The token exactly as the agency's page renders it. */
    private function pagePreview(array $topology, GuidedSetupSession $draft): array
    {
        $html = $this->get(route('customer.guided-setup.agency.index', ['workspaceUid' => $topology['agencyWorkspace']->uid]))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="preview\['.$draft->uid.'\]" value="([^"]+)"/', $html, $m));

        return [$draft->uid => html_entity_decode($m[1])];
    }

    private function apply(array $topology, GuidedSetupSession $draft, ?array $preview = null)
    {
        return $this->post(route('customer.guided-setup.agency.drafts.apply', ['workspaceUid' => $topology['agencyWorkspace']->uid, 'session' => $draft->uid]),
            ['approve' => 1, 'website' => 1, 'branding' => 1, 'preview' => $preview ?? $this->pagePreview($topology, $draft)]);
    }

    public function test_an_edit_made_while_a_build_is_writing_wins(): void
    {
        [$topology, $draft, $business] = $this->linked();
        config(['database.connections.client' => config('database.connections.'.config('database.default'))]);
        $client = DB::connection('client');
        $client->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = false;

        // Fires inside the build, while it holds the row: the client's write at the same moment has to queue.
        Business::updated(function (Business $m) use ($client, $business, &$blocked): void {
            if ((int) $m->id !== (int) $business->id || $blocked || ! $m->wasChanged('description')) {
                return;
            }

            try {
                $client->table('businesses')->where('id', $business->id)->update(['description' => 'Typed at the same time.']);
            } catch (\Illuminate\Database\QueryException) {
                $blocked = true;
            }
        });

        $this->apply($topology, $draft)->assertSessionHasNoErrors();
        $this->assertTrue($blocked, 'the row was held while it was decided and written');

        // Their save then lands, as an ordinary one, and no retry undoes it.
        Business::query()->findOrFail($business->id)->update(['description' => 'Typed at the same time.']);
        $this->apply($topology, $draft->fresh())->assertSessionHasNoErrors();
        $this->assertSame('Typed at the same time.', $business->fresh()->description);
    }
}
