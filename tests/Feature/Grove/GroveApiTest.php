<?php

namespace Tests\Feature\Grove;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Assistant\AssistantToolRegistry;
use App\Models\AssistantActionProposal;
use App\Models\AssistantMemory;
use App\Models\ContactGroups;
use App\Models\Contacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

/** The Grove API: discovery, direct preparation, confirmation binding, idempotency, isolation, files, memory and plans. */
class GroveApiTest extends TestCase
{
    use RefreshDatabase;
    use AssistantTestSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAssistant();
        config(['grove.api_enabled' => true, 'grove.enabled_modules' => ['*']]);
        Storage::fake('local');
    }

    /** @return array{0: \App\Models\Customer, 1: \App\Models\Business, 2: \App\Models\Workspace} */
    private function signIn(string $name = 'Grove Venue'): array
    {
        $tenant = $this->tenant(WorkspacePlanTier::Growth, $name, $name . ' Account');
        $this->authenticateAs($tenant[0]);

        return $tenant;
    }

    private function url($workspace, $business, string $route, array $extra = []): string
    {
        return route('customer.workspaces.businesses.grove.' . $route, array_merge([$workspace->uid, $business->uid], $extra));
    }

    private function prepare($workspace, $business, string $tool, array $args, ?string $id = null)
    {
        return $this->postJson($this->url($workspace, $business, 'actions.prepare'), ['tool' => $tool, 'args' => $args, 'client_request_id' => $id ?? (string) Str::uuid()]);
    }

    private function confirm($workspace, $business, array $action, ?string $token = null)
    {
        return $this->postJson($this->url($workspace, $business, 'actions.confirm', [$action['uid']]), ['confirmation_token' => $token ?? $action['confirmation_token']]);
    }

    public function test_the_api_does_not_exist_until_it_is_switched_on(): void
    {
        [, $business, $workspace] = $this->signIn();
        config(['grove.api_enabled' => false]);

        $this->getJson($this->url($workspace, $business, 'capabilities'))->assertNotFound();
    }

    public function test_discovery_lists_described_capabilities_and_never_owner_actions(): void
    {
        [, $business, $workspace] = $this->signIn();

        $list = collect($this->getJson($this->url($workspace, $business, 'capabilities'))->assertOk()->json('capabilities'));
        $ids = $list->pluck('key');

        $this->assertContains('create_contact_group', $ids);
        $this->assertContains('pipeline_overview', $ids);
        $this->assertCount($ids->count(), $ids->unique());
        $this->assertSame([], $ids->filter(fn (string $id): bool => str_starts_with($id, 'owner_'))->values()->all());

        foreach ($list as $capability) {
            $this->assertNotSame('', $capability['description'], $capability['key']);
            $this->assertNotSame('', $capability['title'], $capability['key']);
            $this->assertArrayHasKey('input_schema', $capability, $capability['key']);
            $this->assertSame($capability['kind'] === 'read', $capability['risk'] === 'read', $capability['key']);
        }
    }

    public function test_every_offered_read_runs_without_a_model(): void
    {
        [, $business, $workspace] = $this->signIn();
        $reads = collect($this->getJson($this->url($workspace, $business, 'capabilities'))->json('capabilities'))->where('kind', 'read')->pluck('key');

        foreach ($reads as $id) {
            $response = $this->postJson($this->url($workspace, $business, 'reads', [$id]), ['args' => []]);
            // A read that needs an argument, or has nothing to read yet, says so; it never errors.
            $this->assertContains($response->status(), [200, 422], $id . ' returned ' . $response->status());
        }

        $this->assertSame(0, $this->aiCalls());
    }

    public function test_a_stale_session_cannot_approve_after_permission_removal(): void
    {
        [$customer, $business, $workspace] = $this->signIn();
        $customer->forceFill(['permissions' => json_encode(array_merge(['access_backend'], $this->allCustomerPermissions()))])->save();
        $this->withSession([auth()->guard('web')->getName() => $customer->user_id]);
        $action = $this->prepare($workspace, $business, 'create_contact_group', ['name' => 'No longer allowed'])->assertCreated()->json('proposal');
        DB::table('customers')->where('id', $customer->id)->update(['permissions' => json_encode(array_values(
            array_diff(array_merge(['access_backend'], $this->allCustomerPermissions()), ['create_contact_group'])
        ))]);
        $this->confirm($workspace, $business, $action)->assertOk()->assertJsonPath('state', 'stale');
        $this->assertDatabaseMissing('contact_groups', ['name' => 'No longer allowed']);
        $this->assertNotSame('completed', AssistantActionProposal::where('uid', $action['uid'])->value('status'));
    }

    public function test_an_action_is_confirmed_once_with_the_token_it_was_previewed_with(): void
    {
        [, $business, $workspace] = $this->signIn();
        $requestId = (string) Str::uuid();

        $action = $this->prepare($workspace, $business, 'create_contact_group', ['name' => 'Spring brides'], $requestId)->assertCreated()->json('proposal');
        $again = $this->prepare($workspace, $business, 'create_contact_group', ['name' => 'Spring brides'], $requestId)->assertOk()->json('proposal');

        $this->assertSame($action['uid'], $again['uid'], 'The same request id prepares one proposal.');
        $this->assertSame(0, ContactGroups::query()->where('name', 'Spring brides')->count(), 'Preparing writes nothing.');

        $this->confirm($workspace, $business, $action, str_repeat('0', 64))->assertStatus(409)->assertJsonPath('state', 'token_mismatch');
        $this->confirm($workspace, $business, $action)->assertOk()->assertJsonPath('state', 'completed');
        $this->confirm($workspace, $business, $action)->assertOk()->assertJsonPath('state', 'replayed');

        $this->assertSame(1, ContactGroups::query()->where('name', 'Spring brides')->where('business_id', $business->id)->count());
    }

    public function test_stored_parameters_that_no_longer_match_the_preview_never_run(): void
    {
        [, $business, $workspace] = $this->signIn();
        $action = $this->prepare($workspace, $business, 'create_contact_group', ['name' => 'Shown name'])->json('proposal');
        $row = AssistantActionProposal::query()->where('uid', $action['uid'])->firstOrFail();
        DB::table('assistant_action_proposals')->where('id', $row->id)->update(['params' => json_encode(['name' => 'Another name'] + $row->params)]);

        $this->confirm($workspace, $business, $action)->assertOk()->assertJsonPath('state', 'stale');

        $this->assertSame(0, ContactGroups::query()->whereIn('name', ['Shown name', 'Another name'])->count());
    }

    public function test_another_business_cannot_see_or_confirm_the_action(): void
    {
        [, $business, $workspace] = $this->signIn();
        $action = $this->prepare($workspace, $business, 'create_contact_group', ['name' => 'Private'])->json('proposal');

        [, $otherBusiness, $otherWorkspace] = $this->signIn('Other Venue');

        $this->getJson($this->url($otherWorkspace, $otherBusiness, 'actions.show', [$action['uid']]))->assertNotFound();
        $this->confirm($otherWorkspace, $otherBusiness, $action)->assertNotFound();
        $this->getJson($this->url($workspace, $business, 'capabilities'))->assertNotFound();
        $this->assertSame(0, ContactGroups::query()->where('name', 'Private')->count());
    }

    public function test_an_uploaded_list_is_mapped_previewed_and_imported_without_touching_existing_contacts(): void
    {
        [, $business, $workspace] = $this->signIn();
        $group = $this->contactGroup($business);
        $csv = "First Name,Surname,Mobile Number,E-mail\nAda,Byron,(303) 555-0101,ada@example.test\nAda,Again,303-555-0101,\nNo,Phone,,x@example.test\nGrace,Hopper,3035550102,not-an-email\nBad,Value,not-a-number,\n";

        $file = $this->post($this->url($workspace, $business, 'files'), ['file' => UploadedFile::fake()->createWithContent('leads.csv', $csv)], ['Accept' => 'application/json'])
            ->assertCreated()->json();
        $this->assertSame(5, $file['rows']);

        $action = $this->prepare($workspace, $business, 'import_contacts', ['group' => $group->name])->assertCreated()->json('proposal');
        $lines = collect($action['preview']['lines'])->pluck('value', 'label');
        $this->assertSame('2', $lines['New contacts']);
        $this->assertSame('1', $lines['Repeated in file (skipped)']);
        $this->assertSame('2', $lines['No valid phone (skipped)'], 'A blank cell and words are both skipped.');
        $this->assertSame(0, Contacts::query()->where('business_id', $business->id)->count());

        $this->confirm($workspace, $business, $action)->assertOk()->assertJsonPath('state', 'completed');

        $this->assertSame(2, Contacts::query()->where('business_id', $business->id)->where('group_id', $group->id)->count());

        // A legacy contact with no Location is still a match in this Business.
        Contacts::query()->where('business_id', $business->id)->update(['location_id' => null]);
        $repeat = $this->prepare($workspace, $business, 'import_contacts', ['group' => $group->name]);
        $repeat->assertStatus(422)->assertJsonPath('error.code', 'refused');
    }

    public function test_a_contact_is_not_created_from_words_in_place_of_a_number(): void
    {
        [, $business, $workspace] = $this->signIn();
        $this->contactGroup($business);

        $this->prepare($workspace, $business, 'create_contact', ['phone' => 'not-a-number', 'first_name' => 'Ada'])->assertStatus(422);
        $this->assertSame(0, Contacts::query()->where('business_id', $business->id)->count());
    }

    public function test_the_shape_the_ai_workspace_client_sends_is_accepted(): void
    {
        [, $business, $workspace] = $this->signIn();
        $group = $this->contactGroup($business);
        $this->getJson($this->url($workspace, $business, 'conversation'))->assertOk()->assertJsonPath('uid', null)->assertJsonStructure(['notice', 'allowance']);
        $file = $this->post($this->url($workspace, $business, 'files'), ['file' => UploadedFile::fake()->createWithContent('a.csv', "Who,Cell,Firm\nAda,3035550123,Engines Ltd\n")], ['Accept' => 'application/json'])->json();

        // Column => field, as chosen on screen; the unchosen "Who" column is not imported.
        $action = $this->prepare($workspace, $business, 'import_contacts', ['file' => $file['uid'], 'group' => $group->name, 'mapping' => ['Cell' => 'phone', 'Firm' => 'company']])->assertCreated()->json('proposal');
        $done = $this->confirm($workspace, $business, $action)->assertJsonPath('state', 'completed')->json('proposal');

        $this->assertSame('completed', $done['status']);
        $contact = Contacts::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('Engines Ltd', (string) $contact->getValueByTag('COMPANY'));
        $this->assertSame('', (string) $contact->getValueByTag('FIRST_NAME'));
    }

    public function test_a_file_belongs_to_its_uploader_only(): void
    {
        [, $business, $workspace] = $this->signIn();
        $file = $this->post($this->url($workspace, $business, 'files'), ['file' => UploadedFile::fake()->createWithContent('a.csv', "phone\n3035550111\n")], ['Accept' => 'application/json'])->json();

        [, $otherBusiness, $otherWorkspace] = $this->signIn('Other Venue');
        $group = $this->contactGroup($otherBusiness);

        $this->prepare($otherWorkspace, $otherBusiness, 'import_contacts', ['group' => $group->name, 'file' => $file['uid']])
            ->assertStatus(422)->assertJsonPath('error.code', 'refused');
    }

    public function test_memory_is_redacted_scoped_correctable_and_deletable(): void
    {
        [, $business, $workspace] = $this->signIn();

        $saved = $this->postJson($this->url($workspace, $business, 'memory.store'), ['content' => 'Our deposit is 30 percent. password: hunter2'])->assertCreated()->json();
        $this->assertStringNotContainsString('hunter2', $saved['content']);

        $this->patchJson($this->url($workspace, $business, 'memory.update', [$saved['uid']]), ['content' => 'Our deposit is 40 percent.'])->assertOk()->assertJsonPath('content', 'Our deposit is 40 percent.');

        [, $otherBusiness, $otherWorkspace] = $this->signIn('Other Venue');
        $this->assertSame([], $this->getJson($this->url($otherWorkspace, $otherBusiness, 'memory.index'))->json('memories'));
        $this->deleteJson($this->url($otherWorkspace, $otherBusiness, 'memory.destroy', [$saved['uid']]))->assertNotFound();
        $this->assertSame(1, AssistantMemory::query()->count());
    }

    public function test_a_multi_step_plan_is_confirmed_one_step_at_a_time(): void
    {
        [, $business, $workspace] = $this->signIn();
        $this->modelSays(['action' => 'plan', 'steps' => [
            ['tool' => 'create_contact_group', 'args' => ['name' => 'Fair leads']],
            ['tool' => 'create_contact_group', 'args' => ['name' => 'Fair vendors']],
        ], 'message' => 'Two groups.']);

        $reply = $this->lastReply($this->postJson($this->url($workspace, $business, 'messages'), ['q' => 'Create groups for fair leads and fair vendors', 'client_message_id' => (string) Str::uuid()])->assertOk());

        $this->assertSame('proposal', $reply['kind']);
        $this->assertSame(['proposed', 'waiting'], array_column($reply['payload']['plan']['steps'], 'status'));
        $this->assertSame(0, ContactGroups::query()->where('name', 'like', 'Fair%')->count());

        $done = $this->confirm($workspace, $business, $reply['proposal'])->assertOk()->assertJsonPath('state', 'completed');
        $this->assertSame(1, ContactGroups::query()->where('name', 'like', 'Fair%')->count(), 'Only the confirmed step ran.');
        $this->assertSame('pending', $done->json('follow_up.proposal.status'), 'The next step comes back with the answer.');
        $this->assertSame(64, strlen((string) $done->json('follow_up.proposal.confirmation_token')));

        $plan = $this->getJson($this->url($workspace, $business, 'plans.show', [$reply['payload']['plan']['uid']]))->json('plan');
        $this->assertSame(['done', 'proposed'], array_column($plan['steps'], 'status'));

        $next = $this->postJson($this->url($workspace, $business, 'plans.resume', [$plan['uid']]))->assertOk()->json('proposal');
        $this->assertSame($done->json('follow_up.proposal.uid'), $next['uid'], 'Resume hands back the same step, not a second copy.');
        $this->confirm($workspace, $business, $next)->assertOk()->assertJsonPath('state', 'completed')->assertJsonMissingPath('follow_up');

        $this->assertSame('completed', $this->getJson($this->url($workspace, $business, 'plans.show', [$plan['uid']]))->json('plan.status'));
        $this->assertSame(2, ContactGroups::query()->where('name', 'like', 'Fair%')->count());
    }

    public function test_resuming_hands_back_a_step_that_could_still_run(): void
    {
        [, $business, $workspace] = $this->signIn();
        $this->modelSays(['action' => 'plan', 'steps' => [
            ['tool' => 'create_contact_group', 'args' => ['name' => 'Fair leads']],
            ['tool' => 'create_contact_group', 'args' => ['name' => 'Fair vendors']],
        ], 'message' => 'Two groups.']);
        $reply = $this->lastReply($this->postJson($this->url($workspace, $business, 'messages'), ['q' => 'Create groups for fair leads and fair vendors', 'client_message_id' => (string) Str::uuid()])->assertOk());

        foreach ([AssistantActionProposal::EXECUTING, AssistantActionProposal::FAILED] as $status) {
            DB::table('assistant_action_proposals')->where('uid', $reply['proposal']['uid'])->update(['status' => $status]);
            $resumed = $this->postJson($this->url($workspace, $business, 'plans.resume', [$reply['payload']['plan']['uid']]))->assertOk()->json('proposal');
            $this->assertSame($reply['proposal']['uid'], $resumed['uid'], $status);
        }

        $this->assertSame(1, DB::table('assistant_action_proposals')->count(), 'No second copy of the step was prepared.');
    }

    public function test_cancelling_a_plan_also_declines_a_step_that_could_be_retried(): void
    {
        [, $business, $workspace] = $this->signIn();
        $this->modelSays(['action' => 'plan', 'steps' => [
            ['tool' => 'create_contact_group', 'args' => ['name' => 'Fair leads']],
            ['tool' => 'create_contact_group', 'args' => ['name' => 'Fair vendors']],
        ], 'message' => 'Two groups.']);
        $reply = $this->lastReply($this->postJson($this->url($workspace, $business, 'messages'), ['q' => 'Create groups for fair leads and fair vendors', 'client_message_id' => (string) Str::uuid()])->assertOk());
        DB::table('assistant_action_proposals')->where('uid', $reply['proposal']['uid'])->update(['status' => AssistantActionProposal::FAILED]);

        $this->postJson($this->url($workspace, $business, 'plans.cancel', [$reply['payload']['plan']['uid']]))->assertOk();
        $this->confirm($workspace, $business, $reply['proposal']);

        $this->assertSame(0, ContactGroups::query()->where('name', 'like', 'Fair%')->count());
    }

    public function test_resuming_a_plan_never_prepares_a_finished_step_again(): void
    {
        [, $business, $workspace] = $this->signIn();
        $this->modelSays(['action' => 'plan', 'steps' => [
            ['tool' => 'create_contact_group', 'args' => ['name' => 'First']],
            ['tool' => 'create_contact_group', 'args' => ['name' => 'Second']],
        ], 'message' => 'x']);
        $reply = $this->lastReply($this->postJson($this->url($workspace, $business, 'messages'), ['q' => 'two groups', 'client_message_id' => (string) Str::uuid()]));
        $plan = $reply['payload']['plan']['uid'];

        // Resuming while the preview is open hands back the same one.
        $this->assertSame($reply['proposal']['uid'], $this->postJson($this->url($workspace, $business, 'plans.resume', [$plan]))->json('proposal.uid'));

        // The conversation goes away, so nothing records the outcome when the step is confirmed.
        $this->deleteJson($this->url($workspace, $business, 'conversations.destroy', [\App\Models\AssistantConversation::query()->firstOrFail()->uid]))->assertOk();
        AssistantActionProposal::query()->where('uid', $reply['proposal']['uid'])->update(['status' => 'completed']);

        $next = $this->postJson($this->url($workspace, $business, 'plans.resume', [$plan]))->assertOk();
        $this->assertStringContainsString('Second', json_encode($next->json('proposal.preview')));
    }

    public function test_an_excel_file_is_read(): void
    {
        [, $business, $workspace] = $this->signIn();
        $sheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet->getActiveSheet()->fromArray([['Name', 'Phone'], ['Ada Byron', '3035550177']]);
        $path = tempnam(sys_get_temp_dir(), 'grove') . '.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($sheet))->save($path);

        $this->post($this->url($workspace, $business, 'files'), ['file' => new UploadedFile($path, 'list.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('rows', 1)->assertJsonPath('columns', ['Name', 'Phone'])->assertJsonPath('suggested_mapping.Name', 'full_name');
    }

    public function test_a_plan_naming_an_unknown_tool_starts_nothing(): void
    {
        [, $business, $workspace] = $this->signIn();
        $this->modelSays(['action' => 'plan', 'steps' => [
            ['tool' => 'create_contact_group', 'args' => ['name' => 'Should not exist']],
            ['tool' => 'owner_delete_account', 'args' => []],
        ], 'message' => 'x']);

        $reply = $this->lastReply($this->postJson($this->url($workspace, $business, 'messages'), ['q' => 'do two things', 'client_message_id' => (string) Str::uuid()])->assertOk());

        $this->assertSame('unsupported', $reply['kind']);
        $this->assertSame(0, AssistantActionProposal::query()->count());
    }

    public function test_an_update_can_be_undone_through_a_second_confirmed_action(): void
    {
        [, $business, $workspace] = $this->signIn();
        $group = $this->contactGroup($business);
        $create = $this->prepare($workspace, $business, 'create_contact', ['phone' => '3035550199', 'first_name' => 'Lin', 'group' => $group->name])->assertCreated()->json('proposal');
        $this->confirm($workspace, $business, $create)->assertJsonPath('state', 'completed');

        $update = $this->prepare($workspace, $business, 'update_contact', ['contact' => '3035550199', 'first_name' => 'Linnea'])->assertCreated()->json('proposal');
        $done = $this->confirm($workspace, $business, $update)->assertJsonPath('state', 'completed')->json('proposal');
        $this->assertTrue($done['canUndo']);

        $undo = $this->postJson($this->url($workspace, $business, 'actions.undo', [$done['uid']]), [])->assertCreated()->json('proposal');
        $this->assertSame('pending', $undo['status']);
        $this->confirm($workspace, $business, $undo)->assertJsonPath('state', 'completed');

        $contact = Contacts::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertStringContainsString('Lin', (string) $contact->getValueByTag('FIRST_NAME'));
        $this->assertStringNotContainsString('Linnea', (string) $contact->getValueByTag('FIRST_NAME'));
    }

    public function test_a_disabled_module_is_not_registered(): void
    {
        config(['grove.disabled_modules' => ['money']]);
        $this->app->forgetInstance(AssistantToolRegistry::class);

        $registry = app(AssistantToolRegistry::class);

        $this->assertNull($registry->action('create_package'));
        $this->assertNotNull($registry->action('create_contact_group'));
    }

    public function test_usage_and_recommendations_answer(): void
    {
        [, $business, $workspace] = $this->signIn();

        $this->getJson($this->url($workspace, $business, 'usage'))->assertOk()->assertJsonStructure(['allowance' => ['status', 'usable']]);
        $this->getJson($this->url($workspace, $business, 'recommendations'))->assertOk()->assertJsonStructure(['recommendations']);
        $this->assertSame(0, $this->aiCalls());
    }
}
