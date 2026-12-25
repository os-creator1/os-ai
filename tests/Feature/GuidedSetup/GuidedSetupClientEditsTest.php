<?php

namespace Tests\Feature\GuidedSetup;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\GuidedSetup\Configure\FieldGuard;
use App\Library\GuidedSetup\SuggestionStore;
use App\Models\Business;
use App\Models\BusinessService;
use App\Models\CatalogItem;
use App\Models\CrmPipeline;
use App\Models\GuidedSetupSession;
use App\Models\Website;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

/**
 * A retry never undoes what the client did: blank, populated by setup, edited, cleared and changed-after-preview.
 */
class GuidedSetupClientEditsTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();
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

    public function test_a_retry_fills_what_was_never_populated_but_not_what_the_client_cleared_or_edited(): void
    {
        [$topology, $draft, $business] = $this->linked();
        $this->apply($topology, $draft)->assertSessionHasNoErrors();
        $business->refresh();
        $this->assertNotNull($business->phone, 'setup populated the phone');
        $this->assertNotNull($business->description);

        // The client, on ordinary screens: clears one, rewrites another. A third was never anything.
        $business->update(['phone' => null]);
        $business->update(['description' => 'Our own words.']);
        DB::table('businesses')->where('id', $business->id)->update(['facebook_url' => null]);
        $website = Website::query()->where('business_id', $business->id)->sole();
        $website->forceFill(['theme' => array_diff_key($website->theme, ['brand_color' => 1])])->save();
        $location = $business->primaryLocation()->first();
        $location->forceFill(['city' => null])->save();

        $this->apply($topology, $draft->fresh())->assertSessionHasNoErrors();

        $this->assertNull($business->fresh()->phone);
        $this->assertSame('Our own words.', $business->fresh()->description);
        $this->assertArrayNotHasKey('brand_color', Website::query()->where('business_id', $business->id)->sole()->theme);
        $this->assertNull($location->fresh()->city);
    }

    public function test_a_change_after_the_agency_looked_is_left_alone_even_if_nothing_recorded_it(): void
    {
        [$topology, $draft, $business] = $this->linked();
        DB::table('businesses')->where('id', $business->id)->update(['description' => 'Temporary.']);
        $preview = $this->pagePreview($topology, $draft);
        // Cleared behind the models' backs, so only the preview can tell.
        DB::table('businesses')->where('id', $business->id)->update(['description' => null]);

        $this->apply($topology, $draft, $preview)
            ->assertSessionHas('guided_setup_status', fn (string $s) => str_contains($s, 'changed after you opened the page'));

        $this->assertNull($business->fresh()->description);
        $this->assertNotNull($business->fresh()->phone, 'unchanged blanks are still filled');
    }

    public function test_apply_needs_a_preview_of_this_client(): void
    {
        [$topology, $draft, $business] = $this->linked();
        $other = $this->createAgencyManagedClient();
        $foreign = app(FieldGuard::class)->preview($other['clientBusiness']);
        $this->signIn($topology['agencyOwner']);

        foreach ([[], [$draft->uid => 'made up'], [$draft->uid => $foreign]] as $preview) {
            $this->apply($topology, $draft, $preview)->assertSessionHasErrors('agency');
        }

        $this->assertNull($draft->fresh()->configured_at);
        $this->assertSame(0, CatalogItem::query()->where('business_id', $business->id)->count());
    }

    public function test_after_handover_the_agency_cannot_change_the_setup_even_while_viewing_as_the_client(): void
    {
        [$topology, $draft, $business] = $this->linked();
        $this->apply($topology, $draft)->assertSessionHasNoErrors();
        $business->refresh()->update(['description' => 'Our own words.']);
        app(\App\Library\ViewAs\ViewAsManager::class)->startAgencyView($topology['agencyOwner']->user, (string) $topology['agencyWorkspace']->uid, (string) $topology['clientWorkspace']->uid, 'check');
        $id = ['session' => $draft->uid];
        $suggestion = $draft->suggestions()->where('field_key', 'business.description')->firstOrFail();

        foreach ([
            ['build', []], ['branding', ['color' => '#112233', 'replace' => 1]], ['abandon', []], ['ai-reading', ['enabled' => 1]],
            ['message', ['text' => 'skip']], ['confirm-all', []],
        ] as [$route, $input]) {
            $this->assertContains($this->post(route('customer.guided-setup.'.$route, $id), $input)->getStatusCode(), [403, 404], $route);
        }
        $this->assertContains($this->post(route('customer.guided-setup.connections.start', $id + ['connection' => 'gmail']))->getStatusCode(), [403, 404]);
        $this->assertContains($this->post(route('customer.guided-setup.suggestion', $id + ['suggestion' => $suggestion->uid]), ['action' => 'confirm', 'replace' => 1])->getStatusCode(), [403, 404]);

        // Even the builder itself, run by them for the client, leaves the client's values.
        $suggestion->forceFill(['replace_existing' => true])->save();
        app(\App\Library\GuidedSetup\Configure\AccountBuilder::class)->build($topology['agencyOwner']->user, $draft->fresh());
        $this->assertSame('Our own words.', $business->fresh()->description);
    }

    public function test_only_the_clients_own_decision_counts_as_permission(): void
    {
        [$topology, $draft, $business] = $this->linked();
        $store = app(SuggestionStore::class);
        $typed = $store->state($draft, 'business.phone', '', ['text' => '+15125551111']);
        $this->assertNull($typed->fresh()->client_decided_at, 'typed by the agency');
        $this->apply($topology, $draft)->assertSessionHasNoErrors();
        $this->assertNull($typed->fresh()->client_decided_at, 'applying is not the client deciding');

        $this->travel(5)->seconds();
        $business->refresh()->update(['phone' => null]);
        $this->signIn($topology['clientOwner']);
        $this->post(route('customer.guided-setup.build', ['session' => $draft->uid]))->assertRedirect();
        $this->assertNull($business->fresh()->phone);

        // Saying it again, themselves, is.
        $this->travel(5)->seconds();
        $store->state($draft->fresh(), 'business.phone', '', ['text' => '+15125552222']);
        $this->post(route('customer.guided-setup.build', ['session' => $draft->uid]))->assertRedirect();
        $this->assertSame('+15125552222', $business->fresh()->phone);
    }

    public function test_removed_records_stay_removed(): void
    {
        [$topology, $draft, $business] = $this->linked();
        app(SuggestionStore::class)->state($draft, 'service', 'dj', ['name' => 'DJ']);
        app(\App\Library\Business\BusinessServiceManager::class)->add((int) $topology['clientOwner']->user_id, $business, 'DJ');
        $this->apply($topology, $draft)->assertSessionHasNoErrors();

        BusinessService::query()->where('business_id', $business->id)->where('name', 'DJ')->delete();
        CrmPipeline::query()->forBusiness($business)->get()->each(function (CrmPipeline $p): void {
            DB::table('crm_pipelines')->where('id', $p->id)->update(['archived_at' => now()]);
        });
        CatalogItem::query()->where('business_id', $business->id)->delete();
        $website = Website::query()->where('business_id', $business->id)->sole();
        DB::table('websites')->where('id', $website->id)->delete();
        $pipelines = CrmPipeline::query()->forBusiness($business)->count();

        $this->apply($topology, $draft->fresh())->assertSessionHasNoErrors();

        $this->assertSame(0, BusinessService::query()->where('business_id', $business->id)->where('name', 'DJ')->count());
        $this->assertSame(0, CatalogItem::query()->where('business_id', $business->id)->count());
        $this->assertSame($pipelines, CrmPipeline::query()->forBusiness($business)->count());
        $this->assertFalse(Website::query()->where('business_id', $business->id)->exists());
    }

    public function test_the_owners_own_later_decision_is_fresh_permission(): void
    {
        $business = $this->createAgencyManagedClient()['clientBusiness'];
        $guard = app(FieldGuard::class);
        $business->update(['phone' => '+15125550000']);
        $business->update(['phone' => null]);
        $this->assertFalse($guard->allows($business, 'business.phone', null));

        $this->travel(5)->seconds();
        $decision = new \App\Models\GuidedSetupSuggestion(['status' => 'edited', 'replace_existing' => false]);
        $decision->client_decided_at = now();
        $this->assertTrue($guard->allows($business, 'business.phone', null, $decision));
        // Never from the agency's side, and an old decision is not permission.
        $guard->onBehalfOfClient($business, $guard->snapshot($business), fn () => $this->assertFalse($guard->allows($business, 'business.phone', null, $decision)));
        $decision->client_decided_at = now()->subMinute();
        $this->assertFalse($guard->allows($business, 'business.phone', null, $decision));
    }
}
