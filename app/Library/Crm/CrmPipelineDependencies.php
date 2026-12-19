<?php

namespace App\Library\Crm;

use App\Models\Business;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use Illuminate\Support\Facades\DB;

/**
 * What still points at a pipeline — the answer the "Manage pipelines" dialogs
 * need before a pipeline can be archived or deleted, so no reference is ever
 * left dangling.
 *
 *   blocking     Automations and Forms. They carry the pipeline (or one of its
 *                stages) inside a definition the owner has to edit — an
 *                automation step, a form's "open an opportunity in…" setting —
 *                so they are listed with a link and must be updated first.
 *   repointable  Website forms and ad purposes. A single column each, so the
 *                dialog can offer "point them at the destination pipeline" and
 *                do it inside the same transaction.
 *
 * Opportunities are not a dependency: they are moved, archived with the
 * pipeline or deleted with it, by the owner's explicit choice.
 */
class CrmPipelineDependencies
{
    public function __construct(private readonly WorkflowReferenceScanner $workflows)
    {
    }

    /**
     * @return array{blocking: list<array{kind: string, name: string, url: ?string}>, repointable: list<array{kind: string, name: string}>}
     */
    public function for(Business $business, CrmPipeline $pipeline, string $workspaceUid, string $businessUid): array
    {
        $blocking = [];
        $scan = $this->workflows->scan($business, $workspaceUid, $businessUid);
        $stageIds = CrmPipelineStage::query()->where('pipeline_id', $pipeline->id)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $workflows = $scan['pipelines'][(int) $pipeline->id] ?? [];

        foreach ($stageIds as $stageId) {
            $workflows += $scan['stages'][$stageId] ?? [];
        }

        foreach ($workflows as $workflow) {
            $blocking[] = ['kind' => 'automation', 'name' => $workflow['name'], 'url' => $workflow['url']];
        }

        // A form whose CURRENT version opens its opportunities in this pipeline, or whose OLDER version does while a
        // questionnaire already started on it is still open (unfinished and unexpired): that visitor stays pinned to the
        // older version, so archiving its pipeline would silently skip their deal. Other older versions are history.
        $forms = DB::table('forms')
            ->join('form_versions', 'form_versions.form_id', '=', 'forms.id')
            ->where('forms.business_id', $business->id)
            ->where('forms.lifecycle_state', '!=', 'inactive')
            ->where('form_versions.opportunity_pipeline_id', $pipeline->id)
            ->where(function ($query): void {
                $query->whereColumn('form_versions.version', 'forms.current_version')
                    ->orWhereExists(function ($sessions): void {
                        $sessions->selectRaw('1')->from('form_sessions')
                            ->whereColumn('form_sessions.form_version_id', 'form_versions.id')
                            ->whereNull('form_sessions.finalized_at')
                            ->where('form_sessions.expires_at', '>', now());
                    });
            })
            ->distinct()
            ->get(['forms.uid', 'forms.name']);

        foreach ($forms as $form) {
            $blocking[] = [
                'kind' => 'form',
                'name' => (string) $form->name,
                'url' => route('customer.workspaces.businesses.forms.edit', [$workspaceUid, $businessUid, $form->uid]),
            ];
        }

        $repointable = [];

        foreach ($this->websiteForms($business, $pipeline)->get(['website_forms.name']) as $form) {
            $repointable[] = ['kind' => 'website form', 'name' => (string) $form->name];
        }

        foreach ($this->purposes($business, $pipeline)->get(['name']) as $purpose) {
            $repointable[] = ['kind' => 'ad purpose', 'name' => (string) $purpose->name];
        }

        return ['blocking' => $blocking, 'repointable' => $repointable];
    }

    /** Point the single-column references at another pipeline of the same Business. */
    public function repoint(Business $business, CrmPipeline $from, CrmPipeline $to): void
    {
        $this->websiteForms($business, $from)->update(['website_forms.crm_pipeline_id' => $to->id]);
        $this->purposes($business, $from)->update(['crm_pipeline_id' => $to->id]);
    }

    private function websiteForms(Business $business, CrmPipeline $pipeline)
    {
        return DB::table('website_forms')
            ->join('websites', 'websites.id', '=', 'website_forms.website_id')
            ->where('websites.business_id', $business->id)
            ->where('website_forms.crm_pipeline_id', $pipeline->id);
    }

    private function purposes(Business $business, CrmPipeline $pipeline)
    {
        return DB::table('acquisition_purposes')
            ->where('business_id', $business->id)
            ->where('crm_pipeline_id', $pipeline->id);
    }
}
