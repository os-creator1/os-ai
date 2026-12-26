<?php

namespace Tests\Feature\Grove;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Contacts\ContactMerger;
use App\Models\AssistantFile;
use App\Models\Contacts;
use App\Models\CrmOpportunity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

/** Conditions, saved segments, exports, merging and organising contacts. */
class GroveContactPowerTest extends TestCase
{
    use RefreshDatabase;
    use AssistantTestSupport;

    private $business;

    private $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAssistant();
        config(['grove.api_enabled' => true, 'grove.enabled_modules' => ['*']]);
        [$customer, $this->business, $this->workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Power Venue', 'Power Account');
        DB::table('businesses')->where('id', $this->business->id)->update(['currency_code' => 'USD']);
        $this->business->refresh();
        $this->authenticateAs($customer);
    }

    private function url(string $route, array $extra = []): string
    {
        return route('customer.workspaces.businesses.grove.' . $route, array_merge([$this->workspace->uid, $this->business->uid], $extra));
    }

    private function prepare(string $tool, array $args)
    {
        return $this->postJson($this->url('actions.prepare'), ['tool' => $tool, 'args' => $args, 'client_request_id' => (string) Str::uuid()]);
    }

    private function run_(string $tool, array $args): array
    {
        $prepared = $this->prepare($tool, $args);
        $this->assertSame(201, $prepared->status(), $tool . ': ' . $prepared->getContent());
        $action = $prepared->json('proposal');
        $done = $this->postJson($this->url('actions.confirm', [$action['uid']]), ['confirmation_token' => $action['confirmation_token']]);
        $this->assertSame('completed', $done->json('state'), $tool . ': ' . $done->getContent());

        return $done->json() + ['preview' => $action];
    }

    private function read(string $tool, array $args): array
    {
        return $this->postJson($this->url('reads', [$tool]), ['args' => $args])->assertOk()->json();
    }

    private function seedContacts(): void
    {
        $group = $this->contactGroup($this->business);
        $this->run_('create_contact', ['phone' => '13035550101', 'first_name' => 'Mira', 'email' => 'mira@x.test', 'group' => $group->name]);
        $this->run_('create_contact', ['phone' => '13035550102', 'first_name' => 'Noah', 'last_name' => 'Ray', 'group' => $group->name]);
    }

    private function idOf(string $phone): int
    {
        return (int) Contacts::query()->where('business_id', $this->business->id)->where('phone', $phone)->value('id');
    }

    public function test_conditions_and_saved_segments_pick_current_contacts(): void
    {
        $this->seedContacts();

        $this->assertSame(1, $this->read('find_contacts', ['where' => ['has_email' => true]])['data']['match_count']);
        $this->assertSame(2, $this->read('find_contacts', ['where' => ['added' => 'this_month']])['data']['match_count']);
        $this->assertSame(0, $this->read('find_contacts', ['where' => ['inquired' => 'last_month']])['data']['match_count']);

        $this->run_('save_segment', ['name' => 'No email', 'where' => ['has_email' => false]]);
        $this->run_('add_contact_tag', ['segment' => 'No email', 'tag' => 'chase']);

        $this->assertSame([$this->idOf('13035550102')], DB::table('contact_tags')->pluck('contact_id')->map(fn ($i) => (int) $i)->all());
    }

    public function test_an_export_is_private_escaped_and_never_imported_by_accident(): void
    {
        $this->seedContacts();
        DB::table('contacts_custom_field')->where('contact_id', $this->idOf('13035550101'))->where('value', 'Mira')->update(['value' => '=2+5']);

        $done = $this->run_('export_contacts', ['everyone' => true]);
        $file = AssistantFile::query()->firstOrFail();
        $csv = (string) Storage::disk('local')->get($file->path);

        $this->assertStringContainsString("'=2+5", $csv);
        $this->assertStringContainsString('13035550102', $csv);
        $this->get($this->url('files.download', [$file->uid]))->assertOk();
        $this->prepare('import_contacts', ['group' => 'Anything'])->assertStatus(422);
        $ids = $file->export_contact_ids;
        $ids[0] = 0;
        $file->update(['export_contact_ids' => $ids]);
        $this->get($this->url('files.download', [$file->uid]))->assertNotFound();
        $file->update(['export_contact_ids' => null]);
        $this->get($this->url('files.download', [$file->uid]))->assertNotFound();

        [$other] = $this->tenant(WorkspacePlanTier::Growth, 'Other Venue', 'Other Account');
        $this->authenticateAs($other);
        $this->get($this->url('files.download', [$file->uid]))->assertNotFound();
        Storage::disk('local')->delete($file->path);
    }

    public function test_deleting_the_account_takes_export_files_and_its_rollout_rows(): void
    {
        $this->seedContacts();
        DB::table('grove_rollouts')->insert(['module' => 'contacts', 'workspace_id' => $this->workspace->id, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->run_('export_contacts', ['everyone' => true]);
        $file = AssistantFile::query()->firstOrFail();
        $graph = app(\App\Library\PlatformOwner\AccountDeletion\AccountRecordGraph::class);

        $selection = $graph->discover((int) \Illuminate\Support\Facades\Auth::id(), [(int) $this->workspace->id]);

        $this->assertContains(['disk' => 'local', 'path' => $file->path], $graph->files($selection));
        $this->assertArrayHasKey('grove_rollouts', \App\Library\PlatformOwner\AccountDeletion\ProtectedAccountRecords::ownedByReference());
        Storage::disk('local')->delete($file->path);
    }

    public function test_a_name_cannot_break_out_of_its_cell_in_an_export(): void
    {
        $this->seedContacts();
        DB::table('contacts_custom_field')->where('contact_id', $this->idOf('13035550101'))->where('value', 'Mira')->update(['value' => 'x\\",=1+1,\\"']);

        $this->run_('export_contacts', ['everyone' => true]);
        $file = AssistantFile::query()->firstOrFail();

        foreach (explode("\n", trim((string) Storage::disk('local')->get($file->path))) as $line) {
            foreach (str_getcsv($line, ',', '"', '') as $cell) {
                $this->assertStringStartsNotWith('=', $cell);
            }
        }

        Storage::disk('local')->delete($file->path);
    }

    public function test_a_condition_that_narrows_nothing_never_means_everyone(): void
    {
        $this->seedContacts();

        foreach ([['value' => 'vip'], ['status' => null], ['field' => null]] as $where) {
            $this->prepare('unsubscribe_contacts', ['where' => $where])->assertStatus(422);
            $this->prepare('add_contact_tag', ['where' => $where, 'tag' => 'x'])->assertStatus(422);
        }

        $this->assertSame(2, Contacts::query()->where('business_id', $this->business->id)->where('status', 'subscribe')->count());
    }

    public function test_a_group_cannot_take_another_groups_name(): void
    {
        $group = $this->contactGroup($this->business);
        $this->run_('create_contact_group', ['name' => 'VIP']);

        $this->prepare('organise_contacts', ['type' => 'group', 'name' => $group->name, 'action' => 'rename', 'new_name' => 'vip'])->assertStatus(422);
    }

    public function test_merging_moves_everything_and_keeps_an_opt_out(): void
    {
        $this->seedContacts();
        $this->run_('create_pipeline', ['name' => 'Events']);
        $this->run_('create_opportunity', ['contact' => '13035550102', 'title' => 'Barn wedding', 'value' => 900, 'pipeline' => 'Events']);
        $this->run_('add_contact_tag', ['contacts' => ['13035550102'], 'tag' => 'vip']);
        $this->run_('unsubscribe_contacts', ['contacts' => ['13035550102']]);
        $keep = $this->idOf('13035550101');

        $done = $this->run_('merge_contacts', ['keep' => '13035550101', 'merge' => '13035550102']);

        $this->assertStringContainsString('an opt-out on either record is kept', json_encode($done['preview']['preview']));
        $merged = Contacts::query()->findOrFail($keep);
        $this->assertSame('unsubscribe', $merged->status);
        $this->assertSame('Mira', $merged->getValueByTag('FIRST_NAME'));
        $this->assertSame('Ray', $merged->getValueByTag('LAST_NAME'));
        $this->assertSame(1, Contacts::query()->where('business_id', $this->business->id)->count());
        $this->assertSame($keep, (int) CrmOpportunity::query()->value('contact_id'));
        $this->assertSame(1, DB::table('contact_tags')->where('contact_id', $keep)->count());
    }

    public function test_every_contact_column_in_the_schema_is_covered_by_a_merge(): void
    {
        $columns = DB::select("select table_name as t, column_name as c from information_schema.columns where table_schema = database() and column_name like '%contact\\_id'");

        foreach ($columns as $column) {
            $this->assertTrue(
                in_array($column->t, ContactMerger::VALUE_TABLES, true) || (ContactMerger::REFERENCES[$column->t] ?? null) === $column->c,
                "A merge would lose {$column->t}.{$column->c}."
            );
        }
    }

    public function test_a_group_rename_stops_if_the_group_permission_is_removed_after_the_preview(): void
    {
        $group = $this->contactGroup($this->business);
        $action = $this->prepare('organise_contacts', ['type' => 'group', 'name' => $group->name, 'action' => 'rename', 'new_name' => 'Changed'])->assertCreated()->json('proposal');
        $user = \Illuminate\Support\Facades\Auth::user();
        $this->withSession(['permissions' => collect(['access_backend', 'view_contact', 'update_contact'])]);
        $user->customer->forceFill(['permissions' => json_encode(['access_backend', 'view_contact', 'update_contact'])])->save();

        $done = $this->postJson($this->url('actions.confirm', [$action['uid']]), ['confirmation_token' => $action['confirmation_token']]);

        $this->assertNotSame('completed', $done->json('state'));
        $this->assertSame($group->name, DB::table('contact_groups')->where('id', $group->id)->value('name'));
    }

    public function test_an_already_satisfied_plan_step_advances_to_the_next_preview_only(): void
    {
        $this->seedContacts();
        $this->run_('add_contact_tag', ['everyone' => true, 'tag' => 'vip']);
        $this->modelSays(['action' => 'plan', 'steps' => [
            ['tool' => 'add_contact_tag', 'args' => ['everyone' => true, 'tag' => 'vip']],
            ['tool' => 'create_contact_group', 'args' => ['name' => 'Spring prospects']],
        ], 'message' => 'Two steps.']);
        $reply = $this->lastReply($this->postJson($this->url('messages'), [
            'q' => 'Tag everyone vip and make a group called Spring prospects', 'client_message_id' => (string) Str::uuid(),
        ])->assertOk());
        $this->assertSame(['skipped', 'proposed'], array_column($reply['payload']['plan']['steps'], 'status'));
        $this->assertDatabaseMissing('contact_groups', ['name' => 'Spring prospects']);
    }

    public function test_tags_and_groups_are_renamed_and_archived(): void
    {
        $this->seedContacts();
        $this->run_('add_contact_tag', ['everyone' => true, 'tag' => 'old']);
        $this->run_('organise_contacts', ['type' => 'tag', 'name' => 'old', 'action' => 'rename', 'new_name' => 'wedding']);
        $this->run_('organise_contacts', ['type' => 'tag', 'name' => 'wedding', 'action' => 'archive']);
        $this->assertNotNull(DB::table('tags')->where('business_id', $this->business->id)->value('archived_at'));
    }
}
