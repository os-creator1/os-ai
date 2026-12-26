<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Crm\CrmOpportunityStatus;
use App\Enums\Entitlement\PlatformFeature;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Library\Crm\CrmMoney;
use App\Library\Crm\CrmPipelineBlockedException;
use App\Library\Crm\CrmPipelineDependencies;
use App\Library\Crm\CrmPipelineService;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Models\Business;
use App\Models\CrmOpportunity;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * CRM Opportunities — setting a Business's pipelines up and customising them:
 * the first pipeline from the standard template, further pipelines, and adding,
 * renaming, reordering and archiving stages.
 *
 * The same tenancy chain and permissions as CrmOpportunitiesController; the
 * rules themselves (New inquiry stays first and can't be archived, open deals
 * must go somewhere before their stage is archived) live in CrmPipelineService.
 */
class CrmPipelinesController extends CustomerBaseController
{
    use ResolvesBusinessTenancy;

    public function __construct(private readonly CrmPipelineService $pipelines, private readonly CrmPipelineDependencies $dependencies)
    {
    }

    /** "Set up your pipeline": copy the standard template. Safe to submit twice. */
    public function setup(string $workspaceUid, string $businessUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);

        $pipeline = $this->pipelines->setUpStandardPipeline($business, (int) Auth::id());

        return redirect()->route('customer.workspaces.businesses.crm.board', [$workspaceUid, $businessUid, 'pipeline' => $pipeline->uid]);
    }

    public function store(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);

        $data = $request->validate(['name' => ['required', 'string', 'max:' . CrmPipelineService::NAME_MAX]]);

        try {
            $pipeline = $this->pipelines->createPipeline($business, $data['name'], (int) Auth::id());
        } catch (CrmRuleException $exception) {
            return back()->withInput()->withErrors(['name' => $exception->getMessage()]);
        }

        return redirect()
            ->route('customer.workspaces.businesses.crm.pipelines.settings', [$workspaceUid, $businessUid, $pipeline->uid])
            ->with(['status' => 'success', 'message' => '"' . $pipeline->name . '" created. Adjust its stages below.']);
    }

    public function settings(string $workspaceUid, string $businessUid, string $pipelineUid): View
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);

        $pipeline = $this->pipeline($business, $pipelineUid);
        $stages = $pipeline->stages()->get();

        $openCounts = CrmOpportunity::query()
            ->where('business_id', $business->id)
            ->where('pipeline_id', $pipeline->id)
            ->where('status', CrmOpportunityStatus::Open->value)
            ->groupBy('stage_id')
            ->selectRaw('stage_id, count(*) as deals')
            ->pluck('deals', 'stage_id');

        return view('customer.crm.pipeline-settings', [
            'pipeline' => $pipeline,
            'activeStages' => $stages->whereNull('archived_at')->values(),
            'archivedStages' => $stages->whereNotNull('archived_at')->values(),
            'openCounts' => $openCounts,
        ]);
    }

    public function update(Request $request, string $workspaceUid, string $businessUid, string $pipelineUid): RedirectResponse|JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);
        $pipeline = $request->expectsJson() ? $this->anyPipeline($business, $pipelineUid) : $this->pipeline($business, $pipelineUid);

        $data = $request->validate(['name' => ['required', 'string', 'max:' . CrmPipelineService::NAME_MAX]]);

        if ($request->expectsJson()) {
            return $this->act(function () use ($pipeline, $data): string {
                $this->pipelines->renamePipeline($pipeline, $data['name']);

                return 'Pipeline renamed.';
            });
        }

        return $this->attempt(fn () => $this->pipelines->renamePipeline($pipeline, $data['name']), 'Pipeline renamed.');
    }

    public function storeStage(Request $request, string $workspaceUid, string $businessUid, string $pipelineUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);
        $pipeline = $this->pipeline($business, $pipelineUid);

        $data = $request->validate(['name' => ['required', 'string', 'max:' . CrmPipelineService::NAME_MAX]]);

        return $this->attempt(fn () => $this->pipelines->addStage($pipeline, $data['name']), 'Stage added.');
    }

    public function updateStage(Request $request, string $workspaceUid, string $businessUid, string $pipelineUid, string $stageUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);
        $stage = $this->stage($this->pipeline($business, $pipelineUid), $stageUid);

        $data = $request->validate(['name' => ['required', 'string', 'max:' . CrmPipelineService::NAME_MAX]]);

        return $this->attempt(fn () => $this->pipelines->renameStage($stage, $data['name']), 'Stage renamed.');
    }

    public function moveStage(Request $request, string $workspaceUid, string $businessUid, string $pipelineUid, string $stageUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);
        $stage = $this->stage($this->pipeline($business, $pipelineUid), $stageUid);

        $data = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]]);

        return $this->attempt(fn () => $this->pipelines->moveStage($stage, $data['direction'] === 'up' ? -1 : 1), 'Stage order saved.');
    }

    public function archiveStage(Request $request, string $workspaceUid, string $businessUid, string $pipelineUid, string $stageUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);
        $pipeline = $this->pipeline($business, $pipelineUid);
        $stage = $this->stage($pipeline, $stageUid);

        $data = $request->validate(['destination' => ['nullable', 'string', 'max:64']]);
        $destination = empty($data['destination']) ? null : $this->stage($pipeline, $data['destination']);

        return $this->attempt(function () use ($stage, $destination) {
            $moved = $this->pipelines->archiveStage($stage, $destination, (int) Auth::id());

            return '"' . $stage->name . '" archived' . ($moved > 0 ? ' and ' . $moved . ' open ' . ($moved === 1 ? 'opportunity' : 'opportunities') . ' moved to "' . $destination->name . '".' : '.');
        });
    }

    // ------------------------------------------------------------------
    // Manage pipelines (the dialog beside the pipeline selector)
    // ------------------------------------------------------------------

    /** The dialog's content — a fragment the board loads when "Manage pipelines" is opened. */
    public function manage(string $workspaceUid, string $businessUid): View
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);

        $overview = $this->pipelines->overview($business);
        $active = collect($overview)->reject(fn (array $row) => $row['archived'])->pluck('pipeline')->values();

        $stageCounts = CrmOpportunity::query()->where('business_id', $business->id)
            ->groupBy('stage_id')->selectRaw('stage_id, count(*) as deals')->pluck('deals', 'stage_id');

        $stages = CrmPipelineStage::query()->where('business_id', $business->id)
            ->orderBy('position')->orderBy('id')->get()->groupBy('pipeline_id');

        $rows = array_map(function (array $row) use ($business, $workspaceUid, $businessUid, $stages, $stageCounts, $active): array {
            $pipeline = $row['pipeline'];
            $own = $stages->get($pipeline->id, collect());

            return $row + [
                'value_label' => CrmMoney::format($row['open_value_minor'], $business->currency_code),
                'stage_rows' => $own->filter(fn (CrmPipelineStage $stage) => ($stageCounts[$stage->id] ?? 0) > 0)
                    ->map(fn (CrmPipelineStage $stage) => ['uid' => $stage->uid, 'name' => $stage->name, 'deals' => (int) $stageCounts[$stage->id]])->values()->all(),
                'targets' => $active->reject(fn (CrmPipeline $other) => $other->id === $pipeline->id)->map(fn (CrmPipeline $other) => [
                    'uid' => $other->uid,
                    'name' => $other->name,
                    'stages' => $stages->get($other->id, collect())->whereNull('archived_at')->map(fn (CrmPipelineStage $stage) => ['uid' => $stage->uid, 'name' => $stage->name])->values()->all(),
                    'map' => $row['opportunities'] > 0 ? $this->pipelines->suggestStageMap($pipeline, $other) : [],
                ])->values()->all(),
                'dependencies' => $this->dependencies->for($business, $pipeline, $workspaceUid, $businessUid),
            ];
        }, $overview);

        return view('customer.crm.pipelines.manage', [
            'rows' => $rows,
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
        ]);
    }

    public function duplicate(Request $request, string $workspaceUid, string $businessUid, string $pipelineUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);
        $pipeline = $this->anyPipeline($business, $pipelineUid);

        $data = $request->validate(['name' => ['required', 'string', 'max:' . CrmPipelineService::NAME_MAX]]);

        return $this->act(function () use ($pipeline, $data): string {
            $copy = $this->pipelines->duplicatePipeline($pipeline, $data['name'], (int) Auth::id());

            return '"' . $copy->name . '" created with the same stages.';
        });
    }

    public function makeDefault(string $workspaceUid, string $businessUid, string $pipelineUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);
        $pipeline = $this->anyPipeline($business, $pipelineUid);

        return $this->act(function () use ($pipeline): string {
            $this->pipelines->setDefault($pipeline);

            return '"' . $pipeline->name . '" is now the default pipeline.';
        });
    }

    public function reorder(Request $request, string $workspaceUid, string $businessUid, string $pipelineUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);
        $pipeline = $this->anyPipeline($business, $pipelineUid);

        $data = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]]);

        return $this->act(function () use ($pipeline, $data): string {
            $this->pipelines->movePipeline($pipeline, $data['direction'] === 'up' ? -1 : 1);

            return 'Pipeline order saved.';
        });
    }

    public function archive(Request $request, string $workspaceUid, string $businessUid, string $pipelineUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);
        $pipeline = $this->anyPipeline($business, $pipelineUid);

        $data = $request->validate(['new_default' => ['nullable', 'string', 'max:64'], 'repoint_to' => ['nullable', 'string', 'max:64']]);

        return $this->act(function () use ($pipeline, $data, $workspaceUid, $businessUid): string {
            $this->pipelines->archivePipeline($pipeline, $workspaceUid, $businessUid, $data['new_default'] ?? null, $data['repoint_to'] ?? null);

            return '"' . $pipeline->name . '" archived. Its opportunities are kept.';
        });
    }

    public function restore(string $workspaceUid, string $businessUid, string $pipelineUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);
        $pipeline = $this->anyPipeline($business, $pipelineUid);

        return $this->act(function () use ($pipeline): string {
            $this->pipelines->restorePipeline($pipeline);

            return '"' . $pipeline->name . '" restored.';
        });
    }

    public function destroy(Request $request, string $workspaceUid, string $businessUid, string $pipelineUid): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(CrmOpportunitiesController::MANAGE_PERMISSION);
        $pipeline = $this->anyPipeline($business, $pipelineUid);

        $data = $request->validate([
            'mode' => ['nullable', Rule::in(['move', 'delete'])],
            'destination' => ['nullable', 'string', 'max:64'],
            'stage_map' => ['nullable', 'array'],
            'stage_map.*' => ['nullable', 'string', 'max:64'],
            'new_default' => ['nullable', 'string', 'max:64'],
            'repoint_to' => ['nullable', 'string', 'max:64'],
            'confirm_name' => ['nullable', 'string', 'max:' . CrmPipelineService::NAME_MAX],
        ]);

        return $this->act(function () use ($pipeline, $data, $workspaceUid, $businessUid): string {
            $result = $this->pipelines->deletePipeline($pipeline, $data['mode'] ?? 'empty', $data, $workspaceUid, $businessUid, (int) Auth::id());

            $message = '"' . $pipeline->name . '" deleted';

            if ($result['moved'] > 0) {
                $message .= ' and ' . $result['moved'] . ' ' . ($result['moved'] === 1 ? 'opportunity' : 'opportunities') . ' moved';
            } elseif ($result['deleted'] > 0) {
                $message .= ' along with ' . $result['deleted'] . ' ' . ($result['deleted'] === 1 ? 'opportunity' : 'opportunities');
            }

            return $message . '.';
        });
    }

    /** One result shape for every management action: the dialog reads it and shows it. */
    private function act(callable $change): JsonResponse
    {
        try {
            $message = $change();
        } catch (CrmPipelineBlockedException $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage(), 'blocking' => $exception->blocking, 'repointable' => $exception->repointable], 422);
        } catch (CrmRuleException $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'message' => $message]);
    }

    /** Active or archived — the management dialog works on both. */
    private function anyPipeline(Business $business, string $uid): CrmPipeline
    {
        return CrmPipeline::query()->forBusiness($business)->where('uid', $uid)->first() ?? abort(404);
    }

    private function business(string $workspaceUid, string $businessUid): Business
    {
        [, $business] = $this->resolveEntitledBusinessTenancy($workspaceUid, $businessUid, PlatformFeature::Crm->value);

        return $business;
    }

    private function pipeline(Business $business, string $uid): CrmPipeline
    {
        return CrmPipeline::query()->forBusiness($business)->active()->where('uid', $uid)->first() ?? abort(404);
    }

    private function stage(CrmPipeline $pipeline, string $uid): CrmPipelineStage
    {
        return CrmPipelineStage::query()
            ->where('business_id', $pipeline->business_id)
            ->where('pipeline_id', $pipeline->id)
            ->where('uid', $uid)
            ->first() ?? abort(404);
    }

    private function attempt(callable $change, ?string $success = null): RedirectResponse
    {
        try {
            $result = $change();
        } catch (CrmRuleException $exception) {
            return back()->with(['status' => 'error', 'message' => $exception->getMessage()]);
        }

        return back()->with(['status' => 'success', 'message' => $success ?? (string) $result]);
    }
}
