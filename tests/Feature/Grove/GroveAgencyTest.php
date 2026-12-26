<?php

namespace Tests\Feature\Grove;

use App\Enums\Business\BusinessServiceMode;
use App\Models\AgencySeoContent;
use App\Models\BusinessLocation;
use App\Models\GroveAgencyProposal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\Feature\Grove\Support\FakeGbpCatalog;
use Tests\TestCase;

/** One approval across an agency's clients: who is included, what each gets, and what never leaks. */
class GroveAgencyTest extends TestCase
{
    use RefreshDatabase;
    use AssistantTestSupport;

    private array $one;

    private array $two;

    private array $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAssistant();
        Http::preventStrayRequests();
        FakeGbpCatalog::reset();
        config(['grove.api_enabled' => true, 'grove.enabled_modules' => ['*'], 'grove.gbp_catalog' => FakeGbpCatalog::class]);
        $this->one = $this->createAgencyManagedClient(clientBusinessName: 'Snap Booth Co', clientWorkspaceName: 'Snap');
        $this->two = $this->createAgencyManagedClient($this->one['agencyWorkspace'], 'Bloom Florals', 'Bloom');
        $this->stranger = $this->createAgencyManagedClient(clientBusinessName: 'Rival Client', clientWorkspaceName: 'Rival', agencyBusinessName: 'Rival Agency Biz', agencyWorkspaceName: 'Rival Agency');

        foreach ([$this->one, $this->two] as $ctx) {
            $ctx['clientBusiness']->services()->create(['name' => 'Rental', 'slug' => 'rental', 'kind' => 'service']);
            BusinessLocation::create([
                'business_id' => $ctx['clientBusiness']->id, 'name' => 'Main', 'service_mode' => BusinessServiceMode::Storefront,
                'address_line_1' => '1 Main St', 'city' => 'Toronto', 'region' => 'ON', 'postal_code' => 'M5V 1A1', 'country_code' => 'CA',
                'public_address' => true, 'is_primary' => true,
            ]);
        }

        $this->authenticateAs($this->one['agencyOwner']);
    }

    private function url(string $route, array $extra = [], ?array $ctx = null): string
    {
        return route('customer.workspaces.agency.grove.' . $route, array_merge([($ctx ?? $this->one)['agencyWorkspace']->uid], $extra));
    }

    private function prepare(string $operation, array $args = [])
    {
        return $this->postJson($this->url('actions.prepare'), ['operation' => $operation, 'args' => $args, 'client_request_id' => (string) Str::uuid()]);
    }

    private function confirm(array $p)
    {
        return $this->postJson($this->url('actions.confirm', [$p['uid']]), ['confirmation_token' => $p['confirmation_token']]);
    }

    private function say(string $q)
    {
        return $this->postJson($this->url('messages'), ['q' => $q, 'client_message_id' => (string) Str::uuid()]);
    }

    public function test_only_this_agencys_authority_gets_in_and_only_its_clients_are_ever_named(): void
    {
        $this->getJson($this->url('operations', ctx: $this->stranger))->assertNotFound();

        $overview = $this->postJson($this->url('reads', ['agency_client_overview']))->assertOk();
        $this->assertEqualsCanonicalizing(['Snap Booth Co', 'Bloom Florals'], array_column($overview->json('clients'), 'name'));
        $this->assertSame('table', $overview->json('blocks.0.type'));
        $this->postJson($this->url('reads', ['agency_client_overview']), ['args' => ['client' => $this->stranger['clientBusiness']->uid]])
            ->assertStatus(422)->assertJsonPath('error.code', 'not_your_client');

        $this->authenticateAs($this->one['clientOwner']);
        $this->getJson($this->url('operations'))->assertNotFound();
    }

    public function test_common_questions_are_answered_without_a_model_call(): void
    {
        $reviews = $this->say('Which clients have unanswered reviews?')->assertOk()->assertJsonPath('kind', 'answer');
        $this->assertCount(1, $reviews->json('clients'), 'A row for a Business that is not a client is dropped.');

        $this->say('Show every client whose website is experiencing problems.')->assertOk()->assertJsonPath('operation', 'agency_website_problems');
        $this->assertSame(0, $this->aiCalls());
    }

    public function test_drafts_for_all_eligible_clients_are_previewed_then_created_once(): void
    {
        $this->assertSame(0, AgencySeoContent::query()->count());
        $said = $this->say('Create drafts for all eligible clients.');
        $this->assertSame(200, $said->status(), $said->getContent());
        $p = $said->assertJsonPath('kind', 'preview')->json('proposal');
        $this->assertCount(2, $p['preview']['clients']);
        $this->assertSame(0, AgencySeoContent::query()->count(), 'A preview writes nothing.');

        $done = $this->confirm($p)->assertOk()->assertJsonPath('proposal.status', 'completed');
        $this->assertCount(2, $done->json('proposal.results'));
        $count = AgencySeoContent::query()->count();
        $this->assertGreaterThan(0, $count);
        $this->assertSame(0, AgencySeoContent::query()->where('business_id', $this->stranger['clientBusiness']->id)->count());

        $this->confirm($p)->assertOk()->assertJsonPath('proposal.status', 'completed');
        $this->assertSame($count, AgencySeoContent::query()->count());
        $this->prepare('agency_prepare_content')->assertStatus(422)->assertJsonPath('error.code', 'no_eligible_clients');
    }

    public function test_one_clients_failure_leaves_the_others_done(): void
    {
        FakeGbpCatalog::$refuse = $this->two['clientBusiness']->uid;
        $p = $this->say('Prepare a Google post for all my clients tomorrow')->assertOk()->assertJsonPath('kind', 'preview')->json('proposal');

        $done = $this->confirm($p)->assertOk()->assertJsonPath('proposal.status', 'partial');
        $by = collect($done->json('proposal.results'))->keyBy('name');
        $this->assertSame('done', $by['Snap Booth Co']['status']);
        $this->assertSame('not_done', $by['Bloom Florals']['status']);
        $this->assertSame(Carbon::tomorrow()->toDateString(), FakeGbpCatalog::$calls[0][1]['date']);
    }

    public function test_missing_services_are_excluded_before_the_google_preview(): void
    {
        $this->two['clientBusiness']->services()->delete();
        $p = $this->prepare('agency_prepare_google_posts', ['date' => Carbon::tomorrow()->toDateString()])->assertCreated()->json('proposal');
        $this->assertCount(1, $p['preview']['clients']);
        $this->assertStringContainsString('service and town', json_encode($p['preview']));
        $this->assertSame([], FakeGbpCatalog::$calls);
    }

    public function test_a_client_unlinked_after_the_preview_is_skipped(): void
    {
        $p = $this->prepare('agency_prepare_google_posts', ['date' => Carbon::tomorrow()->toDateString()])->assertCreated()->json('proposal');
        $this->two['relationship']->forceFill(['status' => \App\Enums\Workspace\AgencyClientRelationshipStatus::Terminated->value])->save();

        $done = $this->confirm($p)->assertOk();
        $this->assertSame('skipped', collect($done->json('proposal.results'))->firstWhere('name', 'Bloom Florals')['status']);
        $this->assertCount(1, FakeGbpCatalog::$calls);
    }

    public function test_lost_authority_the_kill_switch_and_a_wrong_token_all_stop_a_prepared_batch(): void
    {
        $args = ['date' => Carbon::tomorrow()->toDateString()];
        $p = $this->prepare('agency_prepare_google_posts', $args)->assertCreated()->json('proposal');
        $this->confirm(['uid' => $p['uid'], 'confirmation_token' => 'nope'])->assertStatus(422)->assertJsonPath('error.code', 'token_mismatch');

        config(['grove.kill_switch' => true]);
        $this->confirm($p)->assertOk()->assertJsonPath('proposal.status', 'failed');
        $this->assertSame([], FakeGbpCatalog::$calls);

        config(['grove.kill_switch' => false]);
        $q = $this->prepare('agency_prepare_google_posts', $args)->json('proposal');
        GroveAgencyProposal::query()->where('uid', $q['uid'])->update(['expires_at' => now()->subMinute()]);
        $this->confirm($q)->assertOk()->assertJsonPath('proposal.status', 'expired');
        $this->assertSame([], FakeGbpCatalog::$calls);
    }

    public function test_an_interrupted_batch_resumes_without_repeating_finished_clients(): void
    {
        $p = $this->prepare('agency_prepare_google_posts', ['date' => Carbon::tomorrow()->toDateString()])->json('proposal');
        $row = GroveAgencyProposal::query()->where('uid', $p['uid'])->firstOrFail();
        $first = $row->targets[0]['business_id'];
        $row->update(['status' => 'running', 'claimed_at' => now(), 'results' => [['business_id' => $first, 'client' => 'x', 'name' => 'x', 'status' => 'done', 'note' => '']]]);

        $this->confirm($p)->assertOk()->assertJsonPath('proposal.status', 'running');
        $this->assertSame([], FakeGbpCatalog::$calls, 'Still leased to the first request.');

        $row->update(['claimed_at' => now()->subHour()]);
        $this->confirm($p)->assertOk()->assertJsonPath('proposal.status', 'completed');
        $this->assertCount(1, FakeGbpCatalog::$calls);
    }

    public function test_anything_else_asks_the_model_with_operations_only(): void
    {
        $this->modelSays(['action' => 'agency_client_overview', 'args' => [], 'reply' => '']);
        $this->say('How is Bloom Florals doing?')->assertOk()->assertJsonPath('operation', 'agency_client_overview')->assertJsonCount(1, 'clients');

        $sent = json_encode($this->fake->requests()[0]->messages);
        $this->assertStringNotContainsString('Bloom', $sent);
        $this->assertStringNotContainsString('Snap Booth', $sent);
    }

    public function test_single_client_google_changes_name_the_client_and_reach_the_catalogue_once(): void
    {
        $this->prepare('agency_change_google_hours', ['days' => ['saturday']])->assertStatus(422)->assertJsonPath('error.code', 'missing_information');

        $this->modelSays(['action' => 'agency_change_google_hours', 'args' => ['days' => ['saturday'], 'open' => '10:00', 'close' => '14:00']]);
        $p = $this->say('Open Snap Booth Co on Saturdays from 10 to 2 on Google')->assertOk()->assertJsonPath('kind', 'preview')->json('proposal');
        $this->assertSame('Saturday: 10:00–14:00', $p['preview']['clients'][0]['line']);
        $this->assertSame([], FakeGbpCatalog::$calls);

        $this->confirm($p)->assertOk()->assertJsonPath('proposal.status', 'completed');
        $this->assertSame([['gbp_change_hours', ['days' => ['saturday' => [['open' => '10:00', 'close' => '14:00']]], 'client' => $this->one['clientBusiness']->uid]]], FakeGbpCatalog::$calls);
    }

    public function test_a_disabled_module_takes_its_agency_operations_with_it(): void
    {
        $keys = fn (): array => array_column($this->getJson($this->url('operations'))->json('operations') ?? [], 'key');
        config(['grove.disabled_modules' => ['gbp']]);
        $this->assertContains('agency_prepare_content', $keys());
        $this->assertNotContains('agency_prepare_google_posts', $keys());

        config(['grove.disabled_modules' => ['agency']]);
        $this->assertSame([], $keys());
    }

    public function test_without_the_google_catalogue_no_google_operation_exists(): void
    {
        FakeGbpCatalog::$enabled = false;
        $keys = array_column($this->getJson($this->url('operations'))->assertOk()->json('operations'), 'key');

        $this->assertSame(['agency_client_overview', 'agency_website_problems', 'agency_prepare_content'], $keys);
    }
}
