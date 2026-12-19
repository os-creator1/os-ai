<?php

namespace Tests\Feature\Crm\Pipelines;

use App\Library\Crm\CrmPipelineDependencies;
use App\Library\Crm\CrmPipelineService;
use App\Library\Forms\FormManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Forms\Concerns\CreatesFormsFixtures;
use Tests\TestCase;

/**
 * A questionnaire already underway stays pinned to the form version it started on, so that version's pipeline is a
 * dependency until the session finishes or expires — even after the form itself points at another pipeline.
 */
class PipelineFormSessionDependencyTest extends TestCase
{
    use CreatesFormsFixtures;
    use RefreshDatabase;

    private function blocking($business, $pipeline): array
    {
        return array_column(app(CrmPipelineDependencies::class)->for($business, $pipeline, 'w', 'b')['blocking'], 'kind');
    }

    public function test_an_older_form_version_blocks_while_an_unfinished_unexpired_session_is_pinned_to_it(): void
    {
        [, $business] = $this->formsTenant();
        $location = $this->formsLocation($business);
        $a = $this->formsPipeline($business);
        $b = app(CrmPipelineService::class)->createPipeline($business, 'Weddings');
        $manager = app(FormManager::class);
        $form = $this->makeForm($business, ['create_opportunity' => true, 'opportunity_pipeline_id' => $a->id], true);
        $deployment = $this->deploy($business, $form, $location);
        $v1 = $form->currentVersion();

        // The owner repoints the form to pipeline B: version 2 is current, version 1 is history.
        $form = $manager->update($business, $form, $this->leadFormInput(['create_opportunity' => true, 'opportunity_pipeline_id' => $b->id]));
        $this->assertNotSame((int) $v1->id, (int) $form->currentVersion()->id);
        $this->assertSame([], $this->blocking($business, $a), 'Control: with no open session the old version is history.');
        $this->assertSame(['form'], $this->blocking($business, $b));

        $session = fn (array $over) => DB::table('form_sessions')->insertGetId(array_merge([
            'form_deployment_id' => $deployment->id, 'form_version_id' => $v1->id, 'operation_nonce' => bin2hex(random_bytes(16)),
            'answers' => '{}', 'completed_pages' => '[]', 'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
        ], $over));

        $open = $session([]);
        $this->assertSame(['form'], $this->blocking($business, $a), 'An unfinished, unexpired session keeps its pipeline in use.');

        DB::table('form_sessions')->where('id', $open)->update(['expires_at' => now()->subMinute()]);
        $this->assertSame([], $this->blocking($business, $a), 'An expired session no longer does.');

        DB::table('form_sessions')->where('id', $open)->update(['expires_at' => now()->addHour(), 'finalized_at' => now()]);
        $this->assertSame([], $this->blocking($business, $a), 'A finished session no longer does.');
    }
}
