<?php

namespace Tests\Feature\Crm\Pipelines;

use App\Enums\Automation\Workflow\WorkflowTriggerType;
use App\Enums\Crm\CrmOpportunityHistoryEvent;
use App\Enums\Crm\CrmOpportunityStatus;
use App\Enums\Workspace\WorkspaceMembershipRole;
use App\Events\Crm\CrmOpportunityStageChanged;
use App\Library\Crm\CrmBoard;
use App\Library\Crm\CrmOpportunityService;
use App\Library\Crm\CrmPipelineBlockedException;
use App\Library\Crm\CrmPipelineService;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Models\Business;
use App\Models\Contacts;
use App\Models\CrmOpportunity;
use App\Models\CrmOpportunityHistory;
use App\Models\CrmOpportunityNote;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use App\Models\User;
use App\Models\Website;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Automations\Workflow\Foundations\Support\BuildsFoundationWorkflows;
use Tests\Feature\Crm\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * "Manage pipelines": overview, duplicate, default and order, archive and restore,
 * and safe permanent deletion — empty, moved (with stage mapping) or deleted along
 * with its opportunities — with dependency protection, no automation side effects,
 * atomicity and isolation.
 */
class PipelineManagementTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCrmFixtures;
    use BuildsFoundationWorkflows;

    private function service(): CrmPipelineService
    {
        return app(CrmPipelineService::class);
    }

    private function second(Business $business, string $name = 'Weddings'): CrmPipeline
    {
        return $this->service()->createPipeline($business, $name);
    }

    private function url(string $name, Workspace $workspace, Business $business, array $extra = []): string
    {
        return $this->crmRoute('pipelines.' . $name, $workspace, $business, $extra);
    }

    /** @return array<string, string> source stage uid => destination stage uid, by semantic key */
    private function mapByKey(CrmPipeline $from, CrmPipeline $to): array
    {
        return $this->service()->suggestStageMap($from, $to);
    }

    private function removePipeline(CrmPipeline $pipeline, string $mode, array $options, Workspace $workspace, Business $business): array
    {
        return $this->service()->deletePipeline($pipeline, $mode, $options, $workspace->uid, $business->uid);
    }

    private function names(Business $business): array
    {
        return CrmPipeline::query()->forBusiness($business)->orderBy('position')->orderBy('id')->pluck('name')->all();
    }

    // =================================================================
    // Overview, duplicate, default, order
    // =================================================================

    public function test_the_overview_reports_opportunities_open_value_stages_and_the_default(): void
    {
        [, $business] = $this->crmTenant();
        $first = $this->standardPipeline($business);
        $weddings = $this->second($business);
        $this->deal($business, $first, null, 'A', null, 100_000);
        $won = $this->deal($business, $first, null, 'B', null, 50_000);
        app(CrmOpportunityService::class)->markWon($won);

        $rows = collect($this->service()->overview($business))->keyBy(fn ($row) => $row['pipeline']->id);

        $this->assertSame([2, 1, 100_000, 4, true], [$rows[$first->id]['opportunities'], $rows[$first->id]['open'], $rows[$first->id]['open_value_minor'], $rows[$first->id]['stages'], $rows[$first->id]['default']]);
        $this->assertSame([0, 0, false, false], [$rows[$weddings->id]['opportunities'], $rows[$weddings->id]['open_value_minor'], $rows[$weddings->id]['archived'], $rows[$weddings->id]['default']]);
    }

    public function test_duplicating_copies_the_structure_and_never_the_opportunities(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $source = $this->standardPipeline($business);
        $this->service()->addStage($source, 'Site visit');
        $this->deal($business, $source);

        $this->postJson($this->url('duplicate', $workspace, $business, [$source->uid]), ['name' => 'Corporate'])->assertOk()->assertJsonPath('ok', true);

        $copy = CrmPipeline::query()->forBusiness($business)->where('name', 'Corporate')->firstOrFail();
        $this->assertSame($source->activeStages()->pluck('name')->all(), $copy->activeStages()->pluck('name')->all());
        $this->assertSame($source->activeStages()->pluck('semantic_key')->all(), $copy->activeStages()->pluck('semantic_key')->all());
        $this->assertSame(0, CrmOpportunity::query()->where('pipeline_id', $copy->id)->count());
        $this->assertSame(1, CrmOpportunity::query()->where('pipeline_id', $source->id)->count(), 'The original keeps its opportunity.');
        $this->assertNotEquals($source->activeStages()->pluck('id')->all(), $copy->activeStages()->pluck('id')->all(), 'Stages are new rows, not shared ones.');
    }

    public function test_set_default_and_reorder_change_which_pipeline_opens_first(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $first = $this->standardPipeline($business);
        $weddings = $this->second($business);
        $corporate = $this->second($business, 'Corporate');

        $this->postJson($this->url('default', $workspace, $business, [$corporate->uid]))->assertOk();
        $this->assertSame(['Corporate', $first->name, 'Weddings'], $this->names($business));
        $this->assertSame($corporate->id, app(CrmBoard::class)->pipelines($business)->first()->id, 'The board opens on the default pipeline.');

        $this->postJson($this->url('reorder', $workspace, $business, [$weddings->uid]), ['direction' => 'up'])->assertOk();
        $this->assertSame(['Corporate', 'Weddings', $first->name], $this->names($business));

        $this->postJson($this->url('reorder', $workspace, $business, [$corporate->uid]), ['direction' => 'up'])->assertOk();
        $this->assertSame(['Corporate', 'Weddings', $first->name], $this->names($business), 'Already first: nothing moves.');
    }

    public function test_a_pipeline_is_renamed_from_the_dialog(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $pipeline = $this->standardPipeline($business);

        $this->postJson($this->crmRoute('pipelines.update', $workspace, $business, [$pipeline->uid]), ['name' => '  Events '])
            ->assertOk()->assertJsonPath('message', 'Pipeline renamed.');
        $this->assertSame('Events', $pipeline->fresh()->name);
    }

    // =================================================================
    // Archive and restore
    // =================================================================

    public function test_archiving_hides_the_pipeline_but_keeps_its_opportunities_and_restore_brings_it_back(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $first = $this->standardPipeline($business);
        $weddings = $this->second($business);
        $deal = $this->deal($business, $weddings);

        $this->service()->archivePipeline($weddings, $workspace->uid, $business->uid);

        $this->assertNotNull($weddings->fresh()->archived_at);
        $this->assertSame([$first->id], app(CrmBoard::class)->pipelines($business)->pluck('id')->all());
        $this->assertSame($weddings->id, $deal->fresh()->pipeline_id, 'The opportunity stays where it was.');

        $this->service()->restorePipeline($weddings);

        $this->assertNull($weddings->fresh()->archived_at);
        $this->assertSame([$first->id, $weddings->id], app(CrmBoard::class)->pipelines($business)->pluck('id')->all());
    }

    public function test_the_last_active_pipeline_can_be_neither_archived_nor_deleted(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $only = $this->standardPipeline($business);

        foreach ([
            fn () => $this->service()->archivePipeline($only, $workspace->uid, $business->uid),
            fn () => $this->removePipeline($only, 'empty', [], $workspace, $business),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The only active pipeline must be refused.');
            } catch (CrmRuleException $exception) {
                $this->assertStringContainsString('only active pipeline', $exception->getMessage());
            }
        }

        $this->assertNotNull(CrmPipeline::query()->find($only->id));
        $this->assertNull($only->fresh()->archived_at);
    }

    public function test_archiving_or_deleting_the_default_requires_a_replacement_default(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $default = $this->standardPipeline($business);
        $weddings = $this->second($business);
        $corporate = $this->second($business, 'Corporate');

        try {
            $this->service()->archivePipeline($default, $workspace->uid, $business->uid);
            $this->fail('Archiving the default needs a replacement.');
        } catch (CrmRuleException $exception) {
            $this->assertStringContainsString('Choose which pipeline becomes the default', $exception->getMessage());
        }
        $this->assertNull($default->fresh()->archived_at);

        $this->service()->archivePipeline($default, $workspace->uid, $business->uid, $corporate->uid);
        $this->assertSame($corporate->id, app(CrmBoard::class)->pipelines($business)->first()->id);

        try {
            $this->removePipeline($corporate, 'empty', [], $workspace, $business);
            $this->fail('Deleting the default needs a replacement.');
        } catch (CrmRuleException $exception) {
            $this->assertStringContainsString('default pipeline', $exception->getMessage());
        }

        $this->removePipeline($corporate, 'empty', ['new_default' => $weddings->uid], $workspace, $business);
        $this->assertSame($weddings->id, app(CrmBoard::class)->pipelines($business)->first()->id);
    }

    // =================================================================
    // Deletion
    // =================================================================

    public function test_an_empty_pipeline_is_deleted_with_a_simple_confirmation(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $first = $this->standardPipeline($business);
        $empty = $this->second($business, 'Empty');
        $stageIds = $empty->stages()->pluck('id')->all();

        $this->postJson($this->url('destroy', $workspace, $business, [$empty->uid]))
            ->assertOk()->assertJsonPath('message', '"Empty" deleted.');

        $this->assertNull(CrmPipeline::query()->find($empty->id));
        $this->assertSame(0, CrmPipelineStage::query()->whereIn('id', $stageIds)->count(), 'Its stages go with it.');
        $this->assertNotNull(CrmPipeline::query()->find($first->id));
    }

    public function test_moving_opportunities_keeps_everything_and_maps_stages(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $source = $this->standardPipeline($business);
        $target = $this->second($business, 'Weddings');
        $contact = $this->crmContact($business);
        $owner = User::create(['first_name' => 'Owen', 'last_name' => 'Owner', 'email' => 'owen@example.test', 'status' => true, 'is_admin' => false, 'is_customer' => true, 'active_portal' => 'customer']);

        $proposal = $this->deal($business, $source, $contact, 'Open deal', $this->stageKeyed($source, 'proposal_sent'), 250_000);
        $proposal->forceFill(['owner_user_id' => $owner->id, 'event_date' => '2027-06-12'])->save();
        CrmOpportunityNote::create(['business_id' => $business->id, 'opportunity_id' => $proposal->id, 'body' => 'Call back Monday']);
        $won = $this->deal($business, $source, $contact, 'Won deal', null, 90_000);
        app(CrmOpportunityService::class)->markWon($won);
        $lost = $this->deal($business, $source, $contact, 'Lost deal');
        app(CrmOpportunityService::class)->markLost($lost, 'Too expensive');

        // A stage the Business has since archived, still holding a closed deal.
        $extra = $this->service()->addStage($source, 'Old stage');
        $archivedDeal = $this->deal($business, $source, $contact, 'Closed in an old stage', $extra);
        app(CrmOpportunityService::class)->markWon($archivedDeal);
        $extra->forceFill(['archived_at' => now()])->save();

        $before = $proposal->fresh()->getAttributes();
        $historyBefore = CrmOpportunityHistory::query()->where('opportunity_id', $proposal->id)->count();
        $map = $this->mapByKey($source, $target);
        $map[$extra->uid] = $this->stageKeyed($target, 'qualified')->uid;

        $result = $this->removePipeline($source->fresh(), 'move', ['destination' => $target->uid, 'stage_map' => $map, 'new_default' => $target->uid], $workspace, $business);

        $this->assertSame(['moved' => 4, 'deleted' => 0], $result);
        $this->assertNull(CrmPipeline::query()->find($source->id));

        $moved = $proposal->fresh();
        $this->assertSame($target->id, $moved->pipeline_id);
        $this->assertSame($this->stageKeyed($target, 'proposal_sent')->id, $moved->stage_id, 'Matching stages map one to one.');
        foreach (['title', 'value_minor', 'currency_code', 'status', 'contact_id', 'owner_user_id', 'event_date', 'stage_entered_at', 'created_at', 'source'] as $kept) {
            $this->assertEquals($before[$kept], $moved->getRawOriginal($kept), "{$kept} is preserved.");
        }
        $this->assertSame(1, CrmOpportunityNote::query()->where('opportunity_id', $proposal->id)->count(), 'Notes stay.');

        $this->assertSame(CrmOpportunityStatus::Won, $won->fresh()->status);
        $this->assertSame(CrmOpportunityStatus::Lost, $lost->fresh()->status);
        $this->assertSame('Too expensive', $lost->fresh()->lost_reason);
        $this->assertSame($this->stageKeyed($target, 'qualified')->id, $archivedDeal->fresh()->stage_id, 'A deal in an archived stage lands where it was mapped.');
        $this->assertNotNull(Contacts::query()->find($contact->id));

        $history = CrmOpportunityHistory::query()->where('opportunity_id', $proposal->id)->orderBy('id')->get();
        $this->assertCount($historyBefore + 1, $history, 'Existing history is kept and one row is added.');
        $this->assertSame(CrmOpportunityHistoryEvent::PipelineChanged, $history->last()->event);
        $this->assertSame('Weddings', $history->last()->to_value);
        $this->assertSame('Proposal sent', $history->last()->to_stage_name);
    }

    public function test_a_move_needs_a_destination_and_a_stage_for_every_stage_in_use(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $source = $this->standardPipeline($business);
        $target = $this->second($business);
        $deal = $this->deal($business, $source, null, 'Open', $this->stageKeyed($source, 'negotiating'));

        foreach ([
            [['destination' => null, 'new_default' => $target->uid], 'another active pipeline'],
            [['destination' => $source->uid, 'new_default' => $target->uid], 'another active pipeline'],
            [['destination' => $target->uid, 'stage_map' => [], 'new_default' => $target->uid], 'Negotiating'],
            [['destination' => $target->uid, 'stage_map' => [$this->stageKeyed($source, 'negotiating')->uid => 'not-a-stage'], 'new_default' => $target->uid], 'Negotiating'],
        ] as [$options, $expected]) {
            try {
                $this->removePipeline($source, 'move', $options, $workspace, $business);
                $this->fail('An incomplete move must be refused.');
            } catch (CrmRuleException $exception) {
                $this->assertStringContainsString($expected, $exception->getMessage());
            }
        }

        $this->assertNotNull(CrmPipeline::query()->find($source->id));
        $this->assertSame($source->id, $deal->fresh()->pipeline_id, 'A refused move changes nothing.');
    }

    public function test_a_stage_of_another_pipeline_or_business_is_never_a_valid_target(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        [, $foreign] = $this->crmTenant('Elsewhere', 'Elsewhere Workspace');
        $source = $this->standardPipeline($business);
        $target = $this->second($business);
        $third = $this->second($business, 'Third');
        $this->deal($business, $source);
        $foreignStage = $this->stageKeyed($this->standardPipeline($foreign), 'new_inquiry');
        $thirdStage = $this->stageKeyed($third, 'new_inquiry');

        foreach ([$foreignStage, $thirdStage] as $wrong) {
            $map = [$this->stageKeyed($source, 'new_inquiry')->uid => $wrong->uid];

            try {
                $this->removePipeline($source, 'move', ['destination' => $target->uid, 'stage_map' => $map, 'new_default' => $target->uid], $workspace, $business);
                $this->fail('A stage outside the destination must be refused.');
            } catch (CrmRuleException) {
                $this->assertNotNull(CrmPipeline::query()->find($source->id));
            }
        }
    }

    public function test_deleting_with_its_opportunities_needs_the_name_typed_and_keeps_every_other_record(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $source = $this->standardPipeline($business);
        $keep = $this->second($business);
        $contact = $this->crmContact($business);
        $this->deal($business, $source, $contact, 'One');
        $this->deal($business, $source, $contact, 'Two');
        $survivor = $this->deal($business, $keep, $contact, 'Elsewhere');

        try {
            $this->removePipeline($source, 'delete', ['confirm_name' => 'nope', 'new_default' => $keep->uid], $workspace, $business);
            $this->fail('The name must be typed to confirm.');
        } catch (CrmRuleException $exception) {
            $this->assertStringContainsString('Type the pipeline', $exception->getMessage());
        }
        $this->assertSame(2, CrmOpportunity::query()->where('pipeline_id', $source->id)->count());

        $result = $this->removePipeline($source, 'delete', ['confirm_name' => '  ' . strtoupper($source->name) . ' ', 'new_default' => $keep->uid], $workspace, $business);

        $this->assertSame(['moved' => 0, 'deleted' => 2], $result);
        $this->assertSame(0, CrmOpportunity::query()->where('business_id', $business->id)->whereIn('title', ['One', 'Two'])->count());
        $this->assertNotNull($survivor->fresh(), 'Opportunities of other pipelines are untouched.');
        $this->assertNotNull(Contacts::query()->find($contact->id), 'The contact is never deleted.');
    }

    public function test_an_administrative_move_starts_no_automation_and_dispatches_no_stage_change(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $this->activate($business);
        $source = $this->standardPipeline($business);
        $target = $this->second($business);
        // A live automation that would hear ANY stage change (no pipeline filter) and send an email.
        $this->triggerWorkflow($business, WorkflowTriggerType::OpportunityStageChanged, [], [$this->emailStep(), $this->endStep()], 'Notify on every stage change');
        $a = $this->deal($business, $source, null, 'A');
        $this->deal($business, $source, null, 'B', $this->stageKeyed($source, 'qualified'));

        // Positive control: an ordinary stage change DOES start that automation here, so a silent result below means something.
        app(CrmOpportunityService::class)->moveToStage($a, $this->stageKeyed($source, 'proposal_sent'));
        $this->assertGreaterThan(0, DB::table('automation_enrollments')->count(), 'Control: the automation hears a normal stage change.');
        DB::table('automation_enrollments')->delete();

        Event::fake([CrmOpportunityStageChanged::class]);

        $this->removePipeline($source, 'move', ['destination' => $target->uid, 'stage_map' => $this->mapByKey($source, $target), 'new_default' => $target->uid], $workspace, $business);

        Event::assertNotDispatched(CrmOpportunityStageChanged::class);
        $this->assertSame(0, DB::table('automation_enrollments')->count(), 'No journey started.');
        $this->assertSame(0, DB::table('automation_executions')->count());
    }

    public function test_a_failure_part_way_through_a_move_rolls_everything_back(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $source = $this->standardPipeline($business);
        $target = $this->second($business);
        $first = $this->deal($business, $source, null, 'A');
        $second = $this->deal($business, $source, null, 'B', $this->stageKeyed($source, 'qualified'));
        $historyBefore = CrmOpportunityHistory::query()->count();

        $writes = 0;
        DB::beforeExecuting(function (string $query) use (&$writes): void {
            if (str_starts_with(strtolower($query), 'insert into `crm_opportunity_history`') && ++$writes === 2) {
                throw new \RuntimeException('simulated failure');
            }
        });

        try {
            $this->removePipeline($source, 'move', ['destination' => $target->uid, 'stage_map' => $this->mapByKey($source, $target), 'new_default' => $target->uid], $workspace, $business);
            $this->fail('The simulated failure must surface.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('simulated failure', $exception->getMessage());
        }

        $this->assertNotNull(CrmPipeline::query()->find($source->id), 'The pipeline was not deleted.');
        $this->assertSame([$source->id, $source->id], [$first->fresh()->pipeline_id, $second->fresh()->pipeline_id], 'No opportunity was half-moved.');
        $this->assertSame($historyBefore, CrmOpportunityHistory::query()->count(), 'No history row was kept.');
    }

    // =================================================================
    // Dependencies
    // =================================================================

    public function test_an_automation_using_the_pipeline_or_one_of_its_stages_blocks_archive_and_delete(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $this->activate($business);
        $source = $this->standardPipeline($business);
        $target = $this->second($business);
        $this->triggerWorkflow($business, WorkflowTriggerType::OpportunityStageChanged, [
            'pipeline_id' => $source->id,
            'to_stage_id' => $this->stageKeyed($source, 'qualified')->id,
        ], null, 'Qualified follow-up');

        foreach ([
            fn () => $this->service()->archivePipeline($source, $workspace->uid, $business->uid, $target->uid),
            fn () => $this->removePipeline($source, 'empty', ['new_default' => $target->uid], $workspace, $business),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A pipeline an automation uses must not go.');
            } catch (CrmPipelineBlockedException $exception) {
                $this->assertSame('Qualified follow-up', $exception->blocking[0]['name']);
                $this->assertSame('automation', $exception->blocking[0]['kind']);
            }
        }

        $this->assertNotNull(CrmPipeline::query()->find($source->id));
        $this->assertNull($source->fresh()->archived_at);
    }

    public function test_website_forms_and_ad_purposes_must_be_pointed_elsewhere_and_then_are(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $source = $this->standardPipeline($business);
        $target = $this->second($business);
        $website = Website::create(['business_id' => $business->id, 'name' => 'Site']);
        $form = $website->forms()->create(['business_id' => $business->id, 'type' => 'quote_request', 'name' => 'Quote', 'fields' => [], 'submit_label' => 'Send', 'create_opportunity' => true, 'crm_pipeline_id' => $source->id]);
        DB::table('acquisition_purposes')->insert([
            'uid' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $business->id, 'purpose_key' => 'weddings', 'name' => 'Weddings ads',
            'outcome_type' => 'booking', 'calculator_key' => 'booking', 'crm_pipeline_id' => $source->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            $this->removePipeline($source, 'empty', ['new_default' => $target->uid], $workspace, $business);
            $this->fail('Unresolved references must stop the delete.');
        } catch (CrmPipelineBlockedException $exception) {
            $this->assertSame([], $exception->blocking);
            $this->assertEqualsCanonicalizing(['Quote', 'Weddings ads'], array_column($exception->repointable, 'name'));
        }
        $this->assertSame($source->id, $form->fresh()->crm_pipeline_id, 'Nothing changed.');

        $this->removePipeline($source, 'empty', ['new_default' => $target->uid, 'repoint_to' => $target->uid], $workspace, $business);

        $this->assertSame($target->id, $form->fresh()->crm_pipeline_id, 'The form now opens opportunities in the chosen pipeline.');
        $this->assertSame($target->id, (int) DB::table('acquisition_purposes')->where('business_id', $business->id)->value('crm_pipeline_id'));
        $this->assertNull(CrmPipeline::query()->find($source->id));
    }

    public function test_the_blocked_response_lists_what_to_fix_for_the_dialog(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $this->activate($business);
        $source = $this->standardPipeline($business);
        $this->second($business);
        $this->triggerWorkflow($business, WorkflowTriggerType::OpportunityStageChanged, ['pipeline_id' => $source->id], null, 'Pipeline watcher');

        $this->postJson($this->url('archive', $workspace, $business, [$source->uid]), ['new_default' => CrmPipeline::query()->forBusiness($business)->where('id', '!=', $source->id)->value('uid')])
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('blocking.0.name', 'Pipeline watcher');
    }

    // =================================================================
    // The dialog, permissions and isolation
    // =================================================================

    public function test_the_manage_dialog_shows_each_pipelines_figures_and_the_delete_choices(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);
        $source = $this->standardPipeline($business);
        $this->second($business);
        $this->deal($business, $source, null, 'A', null, 120_000);

        $html = $this->get($this->url('manage', $workspace, $business))->assertOk()->getContent();

        $this->assertStringContainsString('data-role="pm-default-badge"', $html);
        $this->assertStringContainsString('1 opportunity', $html);
        $this->assertStringContainsString('1,200 open', $html);
        $this->assertStringContainsString('4 stages', $html);
        foreach (['Move them to another pipeline', 'Archive the pipeline instead', 'Delete the pipeline and its opportunity', 'Destination pipeline', 'New default pipeline'] as $choice) {
            $this->assertStringContainsString($choice, $html);
        }

        $board = $this->get($this->crmRoute('board', $workspace, $business))->assertOk()->getContent();
        $this->assertStringContainsString('data-role="crm-manage-pipelines"', $board);
        $this->assertStringContainsString('data-role="crm-pipeline-settings"', $board, 'Customize stages is preserved.');
    }

    public function test_a_member_without_update_permission_cannot_manage_pipelines(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $pipeline = $this->standardPipeline($business);
        $this->second($business);

        $user = User::create(['first_name' => 'View', 'last_name' => 'Only', 'email' => 'viewer-' . uniqid() . '@example.test', 'status' => true, 'is_admin' => false, 'is_customer' => true, 'active_portal' => 'customer']);
        $this->member($workspace, $user, WorkspaceMembershipRole::Staff);
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->withSession(['permissions' => collect(['access_backend', 'view_contact'])]);
        $this->actingAs($user);

        $this->getJson($this->url('manage', $workspace, $business))->assertUnauthorized();
        foreach (['duplicate', 'default', 'archive', 'restore', 'destroy'] as $action) {
            $this->postJson($this->url($action, $workspace, $business, [$pipeline->uid]), ['name' => 'X'])->assertUnauthorized();
        }
        $this->postJson($this->url('reorder', $workspace, $business, [$pipeline->uid]), ['direction' => 'down'])->assertUnauthorized();
        $this->assertNotNull(CrmPipeline::query()->find($pipeline->id));
    }

    public function test_another_business_cannot_see_or_change_these_pipelines(): void
    {
        [$customerA, $businessA, $workspaceA] = $this->crmTenant('Business A', 'Workspace A');
        [, $businessB] = $this->crmTenant('Business B', 'Workspace B');
        $this->standardPipeline($businessA);
        $theirs = $this->standardPipeline($businessB);
        $this->second($businessB, 'Theirs too');
        $this->authenticateAs($customerA);

        foreach (['duplicate', 'default', 'archive', 'restore', 'destroy'] as $action) {
            $this->postJson($this->url($action, $workspaceA, $businessA, [$theirs->uid]), ['name' => 'X'])->assertNotFound();
        }
        $this->postJson($this->url('reorder', $workspaceA, $businessA, [$theirs->uid]), ['direction' => 'down'])->assertNotFound();
        $this->assertStringNotContainsString('Theirs too', $this->get($this->url('manage', $workspaceA, $businessA))->getContent());
        $this->get($this->url('manage', $workspaceA, $businessB))->assertNotFound();
        $this->assertNull($theirs->fresh()->archived_at);
        $this->assertSame(2, CrmPipeline::query()->forBusiness($businessB)->count());
    }

    public function test_a_service_call_cannot_cross_business_lines_either(): void
    {
        [, $businessA, $workspaceA] = $this->crmTenant('Business A', 'Workspace A');
        [, $businessB] = $this->crmTenant('Business B', 'Workspace B');
        $mine = $this->standardPipeline($businessA);
        $this->second($businessA);
        $theirs = $this->standardPipeline($businessB);
        $this->deal($businessB, $theirs);

        try {
            $this->removePipeline($mine, 'move', ['destination' => $theirs->uid, 'stage_map' => [], 'new_default' => $theirs->uid], $workspaceA, $businessA);
            $this->fail('A pipeline of another Business is not a destination.');
        } catch (CrmRuleException) {
            $this->assertSame(1, CrmOpportunity::query()->where('pipeline_id', $theirs->id)->count());
            $this->assertNotNull(CrmPipeline::query()->find($mine->id));
        }
    }

    public function test_an_empty_mode_delete_is_refused_once_an_opportunity_has_arrived(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $source = $this->standardPipeline($business);
        $target = $this->second($business);
        $this->deal($business, $source, null, 'Arrived after the dialog loaded');

        // The controller submits `empty` when no mode was chosen (a dialog loaded while the pipeline was empty).
        try {
            $this->removePipeline($source, 'empty', ['new_default' => $target->uid], $workspace, $business);
            $this->fail('A pipeline that now holds an opportunity must not be deleted without a move or a confirmed delete.');
        } catch (CrmRuleException $exception) {
            $this->assertStringContainsString('Choose what should happen', $exception->getMessage());
        }

        $this->assertNotNull(CrmPipeline::query()->find($source->id));
        $this->assertSame(1, CrmOpportunity::query()->where('pipeline_id', $source->id)->count(), 'The opportunity is untouched.');

        // An explicit, confirmed delete still works.
        $this->assertSame(['moved' => 0, 'deleted' => 1], $this->removePipeline($source, 'delete', ['new_default' => $target->uid, 'confirm_name' => $source->name], $workspace, $business));
    }

    public function test_a_superseded_version_blocks_only_while_an_unfinished_journey_is_pinned_to_it(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $this->activate($business);
        $source = $this->standardPipeline($business);
        $target = $this->second($business);
        $workflow = $this->triggerWorkflow($business, WorkflowTriggerType::OpportunityStageChanged, ['pipeline_id' => $source->id], [$this->emailStep(), $this->endStep()], 'Pinned journey');
        $deal = $this->deal($business, $source, null, 'A');
        app(CrmOpportunityService::class)->moveToStage($deal, $this->stageKeyed($source, 'proposal_sent'));
        $enrollmentId = (int) DB::table('automation_enrollments')->where('workflow_id', $workflow->id)->value('id');
        $this->assertGreaterThan(0, $enrollmentId, 'Control: a journey is pinned to the published version.');

        // The workflow is republished elsewhere: its old version is superseded and no longer references the pipeline.
        DB::table('automation_workflow_versions')->where('workflow_id', $workflow->id)->update(['state' => 'superseded']);
        DB::table('automation_workflows')->where('id', $workflow->id)->update(['published_version_id' => null]);
        $delete = fn () => $this->removePipeline($source, 'delete', ['new_default' => $target->uid, 'confirm_name' => $source->name], $workspace, $business);

        DB::table('automation_enrollments')->where('id', $enrollmentId)->update(['status' => 'waiting']);
        try {
            $delete();
            $this->fail('An unfinished journey still uses the pipeline.');
        } catch (CrmPipelineBlockedException $exception) {
            $this->assertSame('Pinned journey', $exception->blocking[0]['name']);
        }
        $this->assertNotNull(CrmPipeline::query()->find($source->id));

        // Purely historical (the journey has finished): no longer a dependency.
        DB::table('automation_enrollments')->where('id', $enrollmentId)->update(['status' => 'completed']);
        $this->assertSame(['moved' => 0, 'deleted' => 1], $delete());
    }

    public function test_an_if_else_condition_on_a_stage_blocks_archive_and_delete_of_its_pipeline(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $this->activate($business);
        $source = $this->standardPipeline($business);
        $target = $this->second($business);
        $qualified = $this->stageKeyed($source, 'qualified');
        // The only reference is the stage id held as the OPERAND of an `opportunity.stage` condition.
        $ifElse = [
            'key' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'if_else',
            'config' => ['match' => 'all', 'conditions' => [['subject' => 'opportunity.stage', 'operator' => 'equals', 'operand' => $qualified->id]]],
            'yes' => [$this->endStep()], 'no' => [$this->endStep()],
        ];
        $this->triggerWorkflow($business, WorkflowTriggerType::ManualEnrollment, [], [$ifElse], 'Branch on stage');

        foreach ([
            fn () => $this->service()->archivePipeline($source, $workspace->uid, $business->uid, $target->uid),
            fn () => $this->removePipeline($source, 'empty', ['new_default' => $target->uid], $workspace, $business),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A pipeline whose stage an If/Else condition reads must not go.');
            } catch (CrmPipelineBlockedException $exception) {
                $this->assertSame('Branch on stage', $exception->blocking[0]['name']);
            }
        }

        $this->assertNotNull(CrmPipeline::query()->find($source->id));
        $this->assertNull($source->fresh()->archived_at);
    }

    public function test_a_move_may_repoint_forms_to_a_different_active_pipeline_than_the_one_receiving_the_opportunities(): void
    {
        [, $business, $workspace] = $this->crmTenant();
        $source = $this->standardPipeline($business);
        $destination = $this->second($business, 'Weddings');
        $other = $this->second($business, 'Corporate');
        [, $foreignBusiness] = $this->crmTenant('Other Business', 'Other Workspace');
        $foreign = $this->standardPipeline($foreignBusiness);
        $website = Website::create(['business_id' => $business->id, 'name' => 'Site']);
        $form = $website->forms()->create(['business_id' => $business->id, 'type' => 'quote_request', 'name' => 'Quote', 'fields' => [], 'submit_label' => 'Send', 'create_opportunity' => true, 'crm_pipeline_id' => $source->id]);
        $deal = $this->deal($business, $source, null, 'Moves');
        $move = fn (string $repoint) => $this->removePipeline($source, 'move', ['destination' => $destination->uid, 'stage_map' => $this->mapByKey($source, $destination), 'new_default' => $destination->uid, 'repoint_to' => $repoint], $workspace, $business);

        // A pipeline of another Business is never a target; nothing changed.
        try {
            $move($foreign->uid);
            $this->fail('Another business\'s pipeline is not a valid target.');
        } catch (CrmPipelineBlockedException) {
            $this->assertNotNull(CrmPipeline::query()->find($source->id));
            $this->assertSame($source->id, (int) $form->fresh()->crm_pipeline_id);
        }

        // Another ACTIVE pipeline of this Business is, exactly as the dialog offers.
        $this->assertSame(['moved' => 1, 'deleted' => 0], $move($other->uid));
        $this->assertSame($other->id, (int) $form->fresh()->crm_pipeline_id, 'The form follows the pipeline chosen for it.');
        $this->assertSame($destination->id, (int) $deal->fresh()->pipeline_id, 'The opportunity went to the destination.');
        $this->assertNull(CrmPipeline::query()->find($source->id));
    }
}
