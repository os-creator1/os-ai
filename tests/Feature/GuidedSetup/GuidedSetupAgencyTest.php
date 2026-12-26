<?php

namespace Tests\Feature\GuidedSetup;

use App\Library\GuidedSetup\Analytics\SetupProgress;
use App\Library\GuidedSetup\Integration\SetupInsights;
use App\Library\ViewAs\ViewAsRouteClassification;
use App\Models\Business;
use App\Models\CatalogItem;
use App\Models\GuidedSetupSession;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

class GuidedSetupAgencyTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();
    }

    public function test_importing_clients_prepares_isolated_drafts_and_nothing_else(): void
    {
        $topology = $this->createAgencyManagedClient();
        $this->signIn($topology['agencyOwner']);
        $uid = $topology['agencyWorkspace']->uid;
        $this->get(route('customer.guided-setup.index'))->assertOk()->assertSee(route('customer.guided-setup.agency.index', ['workspaceUid' => $uid]), false);
        $before = [Business::query()->count(), Workspace::query()->count(), User::query()->count()];

        $this->post(route('customer.guided-setup.agency.templates.store', ['workspaceUid' => $uid]), [
            'name' => 'Booth starter', 'playbook_key' => 'photo_booth', 'country_code' => 'US', 'timezone' => 'America/Chicago', 'currency_code' => 'USD', 'cancellation' => 'Refunds up to 30 days before.',
        ])->assertSessionHasNoErrors();
        $template = \App\Models\GuidedSetupAgencyTemplate::query()->sole();

        $csv = "name,email,city,region\nAlpha Booths,a@alpha.example,Austin,TX\nBeta Booths,b@beta.example,Dallas,TX\n,missing@example.test,,\n";
        foreach ([1, 2] as $_) {
            $this->post(route('customer.guided-setup.agency.import', ['workspaceUid' => $uid]), [
                'file' => UploadedFile::fake()->createWithContent('clients.csv', $csv), 'template' => $template->uid,
            ])->assertRedirect()->assertSessionHas('guided_setup_status');
        }

        $drafts = GuidedSetupSession::query()->where('agency_workspace_id', $topology['agencyWorkspace']->id)->orderBy('id')->get();
        $this->assertSame(['Alpha Booths', 'Beta Booths'], $drafts->pluck('label')->all());
        $this->assertSame(['a@alpha.example'], $drafts[0]->suggestions()->where('field_key', 'business.email')->get()->pluck('value.text')->all());
        $this->assertSame(['b@beta.example'], $drafts[1]->suggestions()->where('field_key', 'business.email')->get()->pluck('value.text')->all());
        $this->assertSame($before, [Business::query()->count(), Workspace::query()->count(), User::query()->count()]);
        $this->assertSame(0, \DB::table('client_workspace_invitations')->count());

        $this->get(route('customer.guided-setup.agency.index', ['workspaceUid' => $uid]))->assertOk()->assertSee('Alpha Booths')->assertSee('Booth starter');
        // A draft cannot be built by the agency itself.
        $this->post(route('customer.guided-setup.build', ['session' => $drafts[0]->uid]))->assertNotFound();
    }

    public function test_a_handed_over_draft_reaches_only_that_client_who_builds_it_themselves(): void
    {
        $topology = $this->createAgencyManagedClient();
        $other = $this->createAgencyManagedClient();
        $this->signIn($topology['agencyOwner']);
        $uid = $topology['agencyWorkspace']->uid;

        $this->post(route('customer.guided-setup.agency.drafts.store', ['workspaceUid' => $uid]), ['name' => 'Managed Client', 'city' => 'Austin'])->assertSessionHasNoErrors();
        $draft = GuidedSetupSession::query()->sole();
        $share = route('customer.guided-setup.agency.drafts.share', ['workspaceUid' => $uid, 'session' => $draft->uid]);

        $this->post($share, ['client' => $other['clientWorkspace']->uid])->assertSessionHasErrors('agency');
        $this->assertNull($draft->fresh()->shared_with_workspace_id);
        $this->post($share, ['client' => $topology['clientWorkspace']->uid])->assertSessionHasNoErrors();

        // Someone else's client cannot see it, and nor can a different agency.
        $this->signIn($other['clientOwner']);
        $this->get(route('customer.guided-setup.show', ['session' => $draft->uid]))->assertNotFound();
        $this->post(route('customer.guided-setup.claim', ['session' => $draft->uid]))->assertNotFound();
        $this->signIn($other['agencyOwner']);
        $this->get(route('customer.guided-setup.show', ['session' => $draft->uid]))->assertNotFound();
        $this->get(route('customer.guided-setup.agency.index', ['workspaceUid' => $uid]))->assertNotFound();

        $this->signIn($topology['clientOwner']);
        $this->get(route('customer.guided-setup.index'))->assertOk()->assertSee('Your agency prepared a setup');
        $this->post(route('customer.guided-setup.claim', ['session' => $draft->uid]))->assertRedirect();
        $this->assertSame((int) $topology['clientBusiness']->id, (int) $draft->fresh()->business_id);
        $this->get(route('customer.guided-setup.show', ['session' => $draft->uid]))->assertOk();
        $this->post(route('customer.guided-setup.build', ['session' => $draft->uid]))->assertRedirect();
        $this->assertSame(GuidedSetupSession::CONFIGURED, $draft->fresh()->status);
        $this->assertSame(0, CatalogItem::query()->where('business_id', $topology['agencyBusiness']->id)->count());
    }

    public function test_a_business_account_without_agency_authority_cannot_use_the_agency_screens(): void
    {
        [, , $workspace] = $this->owner();

        $this->get(route('customer.guided-setup.agency.index', ['workspaceUid' => $workspace->uid]))->assertNotFound();
        $this->post(route('customer.guided-setup.agency.drafts.store', ['workspaceUid' => $workspace->uid]), ['name' => 'X Co'])->assertNotFound();
        $this->assertSame(0, GuidedSetupSession::query()->count());
    }

    public function test_progress_drop_off_and_unfinished_work_are_reported_from_stored_rows(): void
    {
        [$customer, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        $progress = app(SetupProgress::class);

        $this->assertSame(17, $progress->percent($session->fresh()));
        $this->say($session, 'change my email to hi@snapbooth.example');
        $this->assertSame('guided_setup.build', app(SetupInsights::class)->for($business, (int) $customer->user_id)[0]['id']);

        $session->refresh()->forceFill(['last_activity_at' => now()->subDays(5)])->save();
        $summary = $progress->summary(GuidedSetupSession::query()->get());
        $this->assertSame(['Started' => 1], $summary['drop_off']);
        $this->assertSame(0, $summary['built']);
        $this->assertNull($summary['median_minutes']);

        $this->post(route('customer.guided-setup.build', ['session' => $session->uid]))->assertRedirect();
        $session->refresh();
        $this->assertNotNull($session->configured_at);
        $this->assertNull($session->first_action_at);
        $this->assertDatabaseHas('guided_setup_events', ['session_id' => $session->id, 'name' => 'configured']);
        $this->assertSame('guided_setup.activate', app(SetupInsights::class)->for($business, (int) $customer->user_id)[0]['id']);
        $this->assertSame([], app(SetupInsights::class)->for($business, (int) $customer->user_id + 1000));
    }

    public function test_guided_setup_is_never_available_while_viewing_a_client(): void
    {
        $names = collect(app('router')->getRoutes()->getRoutesByName())->keys()->filter(fn (string $n) => str_starts_with($n, 'customer.guided-setup.'));

        $this->assertGreaterThan(15, $names->count());
        foreach (ViewAsRouteClassification::DENIED_PREFIXES as $prefix) {
            if ($prefix === 'customer.guided-setup.') {
                return;
            }
        }
        $this->fail('Guided setup routes must be denied under View As.');
    }
}
