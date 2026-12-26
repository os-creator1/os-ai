<?php

namespace Tests\Feature\GuidedSetup;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Enums\Forms\FormLifecycleState;
use App\Models\AutomationWorkflow;
use App\Models\BookingType;
use App\Models\CustomFieldDefinition;
use App\Models\CatalogItem;
use App\Models\Form;
use App\Models\GuidedSetupSession;
use App\Models\ViewAsSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

class GuidedSetupAgencyApplyTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();
    }

    /** @return array{0: array<string, mixed>, 1: GuidedSetupSession} a linked client and a draft read from their website */
    private function linkedDraft(string $name = 'Managed Client', bool $share = true, ?WorkspacePlanTier $plan = WorkspacePlanTier::Growth): array
    {
        $this->boothSite();
        $topology = $this->createAgencyManagedClient(clientBusinessName: $name, clientWorkspaceName: $name.' Workspace');
        if ($plan !== null) {
            $this->assignTier($topology['clientWorkspace'], $plan);
        }
        $this->signIn($topology['agencyOwner']);
        $uid = $topology['agencyWorkspace']->uid;
        $this->post(route('customer.guided-setup.agency.drafts.store', ['workspaceUid' => $uid]), [
            'name' => $name, 'website' => 'https://snapbooth.example', 'type' => 'photo_booth', 'city' => 'Austin',
        ])->assertSessionHasNoErrors();
        $draft = GuidedSetupSession::query()->latest('id')->firstOrFail();

        if ($share) {
            $this->post(route('customer.guided-setup.agency.drafts.share', ['workspaceUid' => $uid, 'session' => $draft->uid]), ['client' => $topology['clientWorkspace']->uid])->assertSessionHasNoErrors();
        }

        return [$topology, $draft->refresh()];
    }

    /** What the agency's page would carry for this client right now. */
    private function preview(array $topology, GuidedSetupSession $draft): array
    {
        return [$draft->uid => app(\App\Library\GuidedSetup\Configure\FieldGuard::class)->preview($topology['clientBusiness']->fresh())];
    }

    private function apply(array $topology, GuidedSetupSession $draft, array $options = ['approve' => 1])
    {
        $options['preview'] ??= $this->preview($topology, $draft);

        return $this->post(route('customer.guided-setup.agency.drafts.apply', ['workspaceUid' => $topology['agencyWorkspace']->uid, 'session' => $draft->uid]), $options);
    }

    private function counts(int $businessId): array
    {
        return array_map(fn ($model) => $model::query()->where('business_id', $businessId)->count(), [CatalogItem::class, CustomFieldDefinition::class, Form::class, AutomationWorkflow::class]);
    }

    public function test_an_agency_completes_a_linked_clients_configuration_without_consent_steps(): void
    {
        [$topology, $draft] = $this->linkedDraft();
        $business = $topology['clientBusiness'];
        $agencyBefore = $this->counts($topology['agencyBusiness']->id);

        $this->apply($topology, $draft, ['approve' => 1, 'website' => 1, 'branding' => 1])->assertSessionHasNoErrors()->assertSessionHas('guided_setup_status');
        $website = \App\Models\Website::query()->where('business_id', $business->id)->sole();
        $this->assertNull($website->published_at);

        $draft->refresh();
        $this->assertSame(GuidedSetupSession::CONFIGURED, $draft->status);
        $this->assertSame((int) $business->id, (int) $draft->business_id);
        $this->assertSame((int) $topology['clientOwner']->user_id, (int) $draft->user_id);
        $this->assertSame([], array_filter($draft->results, fn ($r) => $r['status'] === 'failed'), json_encode($draft->results));
        [$packages, $fields, $forms, $workflows] = $this->counts($business->id);
        $this->assertSame(2, $packages);
        $this->assertGreaterThan(3, $fields);
        $this->assertSame(1, $forms);
        $this->assertGreaterThan(0, $workflows);
        $this->assertSame($agencyBefore, $this->counts($topology['agencyBusiness']->id));

        // Nothing public, nothing sending, and the payment terms are still the client's to confirm.
        $this->assertNotSame(FormLifecycleState::Active, Form::query()->where('business_id', $business->id)->sole()->lifecycle_state);
        $this->assertSame(0, BookingType::query()->where('is_active', true)->count());
        $this->assertSame(0, AutomationWorkflow::query()->where('business_id', $business->id)->whereNotNull('published_version_id')->count());
        $this->assertSame(0, $draft->suggestions()->whereIn('field_key', ['policy.cancellation', 'policy.deposit'])->whereIn('status', ['confirmed', 'edited'])->count());

        // Done through an audited view of exactly that client, which is closed again.
        $view = ViewAsSession::query()->where('actor_user_id', $topology['agencyOwner']->user_id)->sole();
        $this->assertSame((int) $business->id, (int) $view->business_id);
        $this->assertNotNull($view->ended_at);
        $this->assertNull(session('view_as_session_uid'));
        $this->get(route('customer.guided-setup.show', ['session' => $draft->uid]))->assertNotFound();

        // Again adds nothing.
        $before = $this->counts($business->id);
        $this->apply($topology, $draft)->assertSessionHasNoErrors();
        $this->assertSame($before, $this->counts($business->id));

        $this->get(route('customer.guided-setup.agency.index', ['workspaceUid' => $topology['agencyWorkspace']->uid]))
            ->assertOk()->assertSee('Account built')->assertSee('Still needs the client:')->assertSee('Switch on the inquiry form and booking');

        // The client sees what was built and does the consent steps themselves.
        $this->signIn($topology['clientOwner']);
        $this->get(route('customer.guided-setup.show', ['session' => $draft->uid]))->assertOk()->assertSee('Switch on your');
    }

    public function test_apply_waits_for_the_client_link_and_their_activation(): void
    {
        [$topology, $draft] = $this->linkedDraft(share: false);

        $this->apply($topology, $draft)->assertSessionHasErrors('agency');
        $this->post(route('customer.guided-setup.agency.drafts.share', ['workspaceUid' => $topology['agencyWorkspace']->uid, 'session' => $draft->uid]), ['client' => $topology['clientWorkspace']->uid]);
        $topology['clientBusiness']->forceFill(['status' => 'draft'])->save();
        $this->apply($topology, $draft->refresh())->assertSessionHasErrors('agency');

        $this->assertNull($draft->fresh()->business_id);
        $this->assertSame([0, 0, 0, 0], $this->counts($topology['clientBusiness']->id));
        $this->assertSame(0, ViewAsSession::query()->count());
    }

    public function test_a_client_without_a_plan_gets_only_what_needs_none_and_the_rest_is_named(): void
    {
        [$topology, $draft] = $this->linkedDraft(plan: null);

        $this->apply($topology, $draft)->assertSessionHasNoErrors();

        $this->assertSame([0, 0, 0, 0], $this->counts($topology['clientBusiness']->id));
        $this->assertSame('needs_plan', $draft->fresh()->results['packages']['status']);
        $this->get(route('customer.guided-setup.agency.index', ['workspaceUid' => $topology['agencyWorkspace']->uid]))
            ->assertSee('Choose a plan that includes');
    }

    public function test_existing_client_values_are_kept(): void
    {
        [$topology, $draft] = $this->linkedDraft();
        $business = $topology['clientBusiness'];
        $business->forceFill(['description' => 'Our own words.', 'phone' => '+15125550000'])->save();
        $draft->suggestions()->update(['replace_existing' => true]);

        $this->apply($topology, $draft)->assertSessionHasNoErrors();

        $this->assertSame('Our own words.', $business->fresh()->description);
        $this->assertSame('+15125550000', $business->fresh()->phone);
        $this->assertSame('Managed Client', $business->fresh()->name);
    }

    public function test_only_the_linking_agency_may_apply_and_not_after_the_link_ends(): void
    {
        [$topology, $draft] = $this->linkedDraft();
        $other = $this->createAgencyManagedClient();

        $this->signIn($other['agencyOwner']);
        $this->apply($topology, $draft)->assertNotFound();
        $this->apply($other, $draft)->assertNotFound();
        $this->signIn($topology['clientOwner']);
        $this->apply($topology, $draft)->assertNotFound();

        $this->signIn($topology['agencyOwner']);
        $topology['relationship']->forceFill(['status' => 'terminated', 'terminated_at' => now()])->save();
        $this->apply($topology, $draft)->assertSessionHasErrors('agency');
        $this->assertSame([0, 0, 0, 0], $this->counts($topology['clientBusiness']->id));
    }

    public function test_bulk_apply_reports_each_client_and_one_failure_does_not_stop_the_rest(): void
    {
        [$topology, $ready] = $this->linkedDraft('Alpha Client');
        $uid = $topology['agencyWorkspace']->uid;
        $this->post(route('customer.guided-setup.agency.drafts.store', ['workspaceUid' => $uid]), ['name' => 'Unlinked Client']);
        $unlinked = GuidedSetupSession::query()->latest('id')->firstOrFail();

        $this->post(route('customer.guided-setup.agency.apply', ['workspaceUid' => $uid]), ['drafts' => [$ready->uid, $unlinked->uid], 'approve' => 1, 'preview' => $this->preview($topology, $ready)])
            ->assertSessionHas('guided_setup_status', fn (string $s) => str_contains($s, '1 of 2 set up') && str_contains($s, 'Alpha Client'))
            ->assertSessionHasErrors();

        $this->assertNotNull($ready->fresh()->configured_at);
        $this->assertNull($unlinked->fresh()->configured_at);
    }

    public function test_terms_set_by_the_agency_and_consent_actions_stay_with_the_client(): void
    {
        [$topology, $draft] = $this->linkedDraft();
        app(\App\Library\GuidedSetup\SuggestionStore::class)->state($draft, 'policy.cancellation', '', ['text' => 'Agency wording, never agreed.']);

        $this->apply($topology, $draft)->assertSessionHasNoErrors();
        $this->assertSame(0, $draft->suggestions()->whereIn('field_key', ['policy.cancellation', 'policy.deposit'])->whereIn('status', ['confirmed', 'edited'])->count());

        // Even while viewing as the client, the agency cannot confirm terms or switch anything on.
        app(\App\Library\ViewAs\ViewAsManager::class)->startAgencyView($topology['agencyOwner']->user, (string) $topology['agencyWorkspace']->uid, (string) $topology['clientWorkspace']->uid, 'check');
        $id = ['session' => $draft->uid];
        $this->assertContains($this->post(route('customer.guided-setup.approve', $id), ['items' => ['x']])->getStatusCode(), [403, 404]);
        $this->assertContains($this->post(route('customer.guided-setup.finish', $id))->getStatusCode(), [403, 404]);
        $this->assertContains($this->post(route('customer.guided-setup.payment-terms', $id), ['deposit_type' => 'none', 'confirm' => 1])->getStatusCode(), [403, 404]);
        $this->assertNull($draft->fresh()->activated_at);
    }

    public function test_a_retry_does_not_remake_a_renamed_service_and_stops_once_the_client_takes_over(): void
    {
        [$topology, $draft] = $this->linkedDraft();
        app(\App\Library\GuidedSetup\SuggestionStore::class)->state($draft, 'service', 'dj', ['name' => 'DJ']);
        $this->apply($topology, $draft)->assertSessionHasNoErrors();
        $services = fn () => \App\Models\BusinessService::query()->where('business_id', $topology['clientBusiness']->id);
        $services()->where('name', 'DJ')->sole()->forceFill(['name' => 'Wedding DJ'])->save();
        $count = $services()->count();

        $this->apply($topology, $draft->fresh())->assertSessionHasNoErrors();
        $this->assertSame($count, $services()->count());

        $this->signIn($topology['clientOwner']);
        $this->post(route('customer.guided-setup.message', ['session' => $draft->uid]), ['text' => 'skip'])->assertRedirect();
        $this->signIn($topology['agencyOwner']);
        $this->apply($topology, $draft->fresh())->assertSessionHasErrors('agency');
    }

    public function test_an_applied_client_is_not_imported_twice_and_a_closed_account_does_not_break_a_batch(): void
    {
        [$topology, $draft] = $this->linkedDraft('Alpha Client');
        $uid = $topology['agencyWorkspace']->uid;
        $this->apply($topology, $draft)->assertSessionHasNoErrors();
        $this->post(route('customer.guided-setup.agency.drafts.store', ['workspaceUid' => $uid]), ['name' => 'Alpha Client'])->assertSessionHasNoErrors();
        $this->assertSame(1, GuidedSetupSession::query()->where('label', 'Alpha Client')->count());

        $topology['clientWorkspace']->forceFill(['is_active' => false])->save();
        $this->post(route('customer.guided-setup.agency.apply', ['workspaceUid' => $uid]), ['drafts' => [$draft->uid]])
            ->assertRedirect()->assertSessionHasErrors();
    }
}
