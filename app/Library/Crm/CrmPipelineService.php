<?php

namespace App\Library\Crm;

use App\Enums\Crm\CrmOpportunityHistoryEvent;
use App\Enums\Crm\CrmOpportunityStatus;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Library\Crm\Templates\BusinessTemplateApplier;
use App\Library\Crm\Templates\BusinessTemplateRegistry;
use App\Models\Business;
use App\Models\CrmOpportunity;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use Illuminate\Support\Facades\DB;

/**
 * A Business customising its own pipelines — after, and independently of, the
 * template they were copied from.
 *
 * THE ONE FIXED POINT. A pipeline's `new_inquiry` stage may be renamed, but it
 * always stays first and can never be archived: it is where every opportunity
 * starts, and what later automations and forms address. Everything else — adding,
 * renaming, reordering and archiving stages — is the Business's to decide.
 *
 * ARCHIVING IS THE SAFE REMOVAL. A stage is never hard-deleted. Its open deals
 * must be moved to another active stage of the same pipeline first (each move is
 * a normal, recorded, announced stage change); its won and lost deals stay where
 * they closed, so their history and reports stay true.
 *
 * Every stage change locks the pipeline row, so two customers reordering or
 * archiving the same pipeline at once are applied one after the other.
 */
class CrmPipelineService
{
    public const NAME_MAX = 100;

    public function __construct(
        private readonly BusinessTemplateRegistry $templates,
        private readonly BusinessTemplateApplier $applier,
        private readonly CrmOpportunityService $opportunities,
        private readonly CrmPipelineDependencies $dependencies,
    ) {
    }

    /**
     * The Business's first pipeline, copied from the standard template. Safe to
     * call twice: the template is applied once.
     */
    public function setUpStandardPipeline(Business $business, ?int $actorUserId = null): CrmPipeline
    {
        $this->applier->applyPipelines($business, $this->templates->generic(), $actorUserId);

        return CrmPipeline::query()->forBusiness($business)->active()->orderBy('position')->orderBy('id')->firstOrFail();
    }

    /** "+ New pipeline": another copy of the standard stages, under its own name. */
    public function createPipeline(Business $business, string $name, ?int $actorUserId = null): CrmPipeline
    {
        $template = $this->templates->generic();

        return $this->applier->copyPipeline($business, $template, $template->pipelines[0], $this->name($name), $actorUserId);
    }

    public function renamePipeline(CrmPipeline $pipeline, string $name): void
    {
        $pipeline->forceFill(['name' => $this->name($name)])->save();
    }

    public function addStage(CrmPipeline $pipeline, string $name): CrmPipelineStage
    {
        $name = $this->name($name);

        return DB::transaction(function () use ($pipeline, $name): CrmPipelineStage {
            $this->lockPipeline($pipeline);

            $last = CrmPipelineStage::query()->where('pipeline_id', $pipeline->id)->max('position');

            return CrmPipelineStage::create([
                'business_id' => $pipeline->business_id,
                'pipeline_id' => $pipeline->id,
                'name' => $name,
                'semantic_key' => null,
                'position' => $last === null ? 0 : (int) $last + 1,
            ]);
        });
    }

    public function renameStage(CrmPipelineStage $stage, string $name): void
    {
        $stage->forceFill(['name' => $this->name($name)])->save();
    }

    /** One step earlier (-1) or later (+1) among the pipeline's active stages. */
    public function moveStage(CrmPipelineStage $stage, int $offset): void
    {
        DB::transaction(function () use ($stage, $offset): void {
            $pipeline = $this->lockPipeline(CrmPipeline::query()->findOrFail($stage->pipeline_id));
            $order = $this->activeStages($pipeline)->pluck('uid')->all();
            $from = array_search($stage->uid, $order, true);

            if ($from === false) {
                throw new CrmRuleException('That stage is archived.');
            }

            $to = max(0, min(count($order) - 1, $from + $offset));

            if ($to === $from) {
                return;
            }

            [$order[$from], $order[$to]] = [$order[$to], $order[$from]];

            $this->applyOrder($pipeline, $order);
        });
    }

    /**
     * Put the pipeline's active stages in exactly this order.
     *
     * @param  list<string>  $stageUids every active stage uid, once
     */
    public function reorderStages(CrmPipeline $pipeline, array $stageUids): void
    {
        DB::transaction(function () use ($pipeline, $stageUids): void {
            $this->applyOrder($this->lockPipeline($pipeline), array_values($stageUids));
        });
    }

    /**
     * Archive a stage, first moving its open deals to `$destination`.
     *
     * @return int how many open deals were moved
     */
    public function archiveStage(CrmPipelineStage $stage, ?CrmPipelineStage $destination = null, ?int $actorUserId = null): int
    {
        return DB::transaction(function () use ($stage, $destination, $actorUserId): int {
            $pipeline = $this->lockPipeline(CrmPipeline::query()->findOrFail($stage->pipeline_id));
            $stage = CrmPipelineStage::query()->whereKey($stage->id)->firstOrFail();

            if ($stage->isNewInquiry()) {
                throw new CrmRuleException('"' . $stage->name . '" is where every opportunity starts, so it can’t be archived. You can rename it.');
            }

            if ($stage->isArchived()) {
                throw new CrmRuleException('That stage is already archived.');
            }

            if ($this->activeStages($pipeline)->count() <= 1) {
                throw new CrmRuleException('A pipeline needs at least one stage.');
            }

            $openDeals = CrmOpportunity::query()
                ->where('stage_id', $stage->id)
                ->where('status', CrmOpportunityStatus::Open->value);

            $count = (clone $openDeals)->count();

            if ($count > 0) {
                if ($destination === null) {
                    throw new CrmRuleException('Choose where the ' . $count . ' open ' . ($count === 1 ? 'opportunity' : 'opportunities') . ' in "' . $stage->name . '" should go.');
                }

                if ((int) $destination->pipeline_id !== (int) $pipeline->id || $destination->is($stage) || $destination->isArchived()) {
                    throw new CrmRuleException('Choose another active stage of this pipeline.');
                }

                // By id, so deals leaving the stage as they move never shift the next chunk.
                $openDeals->chunkById(200, function ($deals) use ($destination, $actorUserId): void {
                    foreach ($deals as $deal) {
                        $this->opportunities->moveToStage($deal, $destination, $actorUserId);
                    }
                });
            }

            $stage->forceFill(['archived_at' => now()])->save();

            return $count;
        });
    }

    // ------------------------------------------------------------------
    // Manage pipelines — overview, duplicate, default, order, archive, restore, delete
    // ------------------------------------------------------------------

    /**
     * Every pipeline of the Business (active in board order, then archived) with
     * what the management dialog shows: opportunities, open value, stages.
     *
     * @return list<array{pipeline: CrmPipeline, default: bool, archived: bool, opportunities: int, open: int, open_value_minor: int, stages: int}>
     */
    public function overview(Business $business): array
    {
        $pipelines = CrmPipeline::query()->forBusiness($business)
            ->orderByRaw('archived_at is not null')->orderBy('position')->orderBy('id')->get();

        $deals = CrmOpportunity::query()->where('business_id', $business->id)
            ->groupBy('pipeline_id')
            ->selectRaw('pipeline_id, count(*) as total, sum(case when status = ? then 1 else 0 end) as open_count, coalesce(sum(case when status = ? then value_minor else 0 end), 0) as open_value', [CrmOpportunityStatus::Open->value, CrmOpportunityStatus::Open->value])
            ->get()->keyBy('pipeline_id');

        $stages = CrmPipelineStage::query()->where('business_id', $business->id)->whereNull('archived_at')
            ->groupBy('pipeline_id')->selectRaw('pipeline_id, count(*) as total')->pluck('total', 'pipeline_id');

        $defaultId = $pipelines->first(fn (CrmPipeline $pipeline) => $pipeline->archived_at === null)?->id;

        return $pipelines->map(fn (CrmPipeline $pipeline): array => [
            'pipeline' => $pipeline,
            'default' => $pipeline->id === $defaultId,
            'archived' => $pipeline->archived_at !== null,
            'opportunities' => (int) ($deals[$pipeline->id]->total ?? 0),
            'open' => (int) ($deals[$pipeline->id]->open_count ?? 0),
            'open_value_minor' => (int) ($deals[$pipeline->id]->open_value ?? 0),
            'stages' => (int) ($stages[$pipeline->id] ?? 0),
        ])->all();
    }

    /** The structure only — name, stages and their order — never the opportunities. */
    public function duplicatePipeline(CrmPipeline $source, ?string $name = null, ?int $actorUserId = null): CrmPipeline
    {
        $name = $this->name($name ?? mb_substr('Copy of ' . $source->name, 0, self::NAME_MAX));

        return DB::transaction(function () use ($source, $name, $actorUserId): CrmPipeline {
            $business = $this->lockBusiness($source->business_id);
            $source = $this->ownPipeline($business, $source->id);

            $copy = CrmPipeline::create([
                'business_id' => $business->id,
                'name' => $name,
                'position' => (int) CrmPipeline::query()->forBusiness($business)->max('position') + 1,
                'created_by_user_id' => $actorUserId,
            ]);

            foreach ($this->activeStages($source) as $position => $stage) {
                CrmPipelineStage::create([
                    'business_id' => $business->id,
                    'pipeline_id' => $copy->id,
                    'name' => $stage->name,
                    'semantic_key' => $stage->semantic_key,
                    'position' => $position,
                ]);
            }

            return $copy;
        });
    }

    /** The default pipeline is the first active one, so "set as default" puts it first. */
    public function setDefault(CrmPipeline $pipeline): void
    {
        DB::transaction(function () use ($pipeline): void {
            $business = $this->lockBusiness($pipeline->business_id);
            $pipeline = $this->ownPipeline($business, $pipeline->id);

            if ($pipeline->archived_at !== null) {
                throw new CrmRuleException('Restore "' . $pipeline->name . '" before making it the default.');
            }

            $this->applyPipelineOrder($business, [$pipeline->id, ...$this->activeIds($business)->reject(fn (int $id) => $id === $pipeline->id)->all()]);
        });
    }

    /** One step earlier (-1) or later (+1) among the active pipelines. */
    public function movePipeline(CrmPipeline $pipeline, int $offset): void
    {
        DB::transaction(function () use ($pipeline, $offset): void {
            $business = $this->lockBusiness($pipeline->business_id);
            $pipeline = $this->ownPipeline($business, $pipeline->id);
            $order = $this->activeIds($business)->values()->all();
            $from = array_search($pipeline->id, $order, true);

            if ($from === false) {
                throw new CrmRuleException('That pipeline is archived.');
            }

            $to = max(0, min(count($order) - 1, $from + $offset));

            if ($to !== $from) {
                [$order[$from], $order[$to]] = [$order[$to], $order[$from]];
                $this->applyPipelineOrder($business, $order);
            }
        });
    }

    /**
     * Archive is the reversible way out: the pipeline and its opportunities are
     * kept, the pipeline just leaves the selector.
     *
     * @param  ?string  $newDefaultUid  required when this is the default pipeline
     * @param  ?string  $repointToUid   where website forms and ad purposes should point instead
     */
    public function archivePipeline(CrmPipeline $pipeline, string $workspaceUid, string $businessUid, ?string $newDefaultUid = null, ?string $repointToUid = null): void
    {
        DB::transaction(function () use ($pipeline, $workspaceUid, $businessUid, $newDefaultUid, $repointToUid): void {
            $business = $this->lockBusiness($pipeline->business_id);
            $pipeline = $this->ownPipeline($business, $pipeline->id);

            if ($pipeline->archived_at !== null) {
                throw new CrmRuleException('That pipeline is already archived.');
            }

            $others = $this->activeIds($business)->reject(fn (int $id) => $id === $pipeline->id)->values();
            $this->assertNotLastActive($others->isNotEmpty());
            $newDefault = $this->replacementDefault($business, $pipeline, $others->all(), $newDefaultUid);
            $this->resolveDependencies($business, $pipeline, $workspaceUid, $businessUid, $repointToUid, $others->all());

            $pipeline->forceFill(['archived_at' => now()])->save();
            $this->applyPipelineOrder($business, $this->orderWithDefault($others->all(), $newDefault));
        });
    }

    public function restorePipeline(CrmPipeline $pipeline): void
    {
        DB::transaction(function () use ($pipeline): void {
            $business = $this->lockBusiness($pipeline->business_id);
            $pipeline = $this->ownPipeline($business, $pipeline->id);

            if ($pipeline->archived_at === null) {
                throw new CrmRuleException('That pipeline is not archived.');
            }

            $pipeline->forceFill(['archived_at' => null, 'position' => (int) CrmPipeline::query()->forBusiness($business)->max('position') + 1])->save();
            $this->applyPipelineOrder($business, $this->activeIds($business)->all());
        });
    }

    /**
     * Permanently delete a pipeline — all or nothing.
     *
     * `$mode` is `move` (opportunities go to `$options['destination']`, each stage
     * mapped by `$options['stage_map']`), `delete` (the pipeline AND its
     * opportunities go, after `$options['confirm_name']` repeats the name) or
     * `empty` (nothing to keep). Contacts, conversations, bookings, invoices and
     * documents are never touched: they hold no key into a pipeline.
     *
     * A move is an administrative transfer. It rewrites the opportunity's pipeline
     * and stage in place — value, owner, status, notes, dates and history stay — and
     * adds one history row. It never goes through the stage-change path, so no
     * automation, email or text is triggered.
     *
     * @param  array{destination?: ?string, stage_map?: array<string, string>, new_default?: ?string, repoint_to?: ?string, confirm_name?: ?string}  $options
     * @return array{moved: int, deleted: int}
     */
    public function deletePipeline(CrmPipeline $pipeline, string $mode, array $options, string $workspaceUid, string $businessUid, ?int $actorUserId = null): array
    {
        return DB::transaction(function () use ($pipeline, $mode, $options, $workspaceUid, $businessUid, $actorUserId): array {
            $business = $this->lockBusiness($pipeline->business_id);
            $pipeline = $this->ownPipeline($business, $pipeline->id);
            $wasActive = $pipeline->archived_at === null;

            $others = $this->activeIds($business)->reject(fn (int $id) => $id === $pipeline->id)->values();

            if ($wasActive) {
                $this->assertNotLastActive($others->isNotEmpty());
            }

            $newDefault = $wasActive ? $this->replacementDefault($business, $pipeline, $others->all(), $options['new_default'] ?? null) : null;

            $total = CrmOpportunity::query()->where('pipeline_id', $pipeline->id)->count();
            $mode = $total === 0 ? 'empty' : $mode;

            // `empty` is only ever valid for a pipeline that is empty right now: a dialog loaded while it was empty
            // may submit no mode after an opportunity arrived, and that must not delete the opportunity unconfirmed.
            if (! in_array($mode, $total === 0 ? ['empty'] : ['move', 'delete'], true)) {
                throw new CrmRuleException('Choose what should happen to the ' . $total . ' ' . ($total === 1 ? 'opportunity' : 'opportunities') . ' in "' . $pipeline->name . '".');
            }

            $destination = null;
            $moved = 0;

            if ($mode === 'move') {
                $destination = $this->destination($business, $pipeline, $options['destination'] ?? null);
                $this->resolveDependencies($business, $pipeline, $workspaceUid, $businessUid, $options['repoint_to'] ?? $destination->uid, [...$others->all(), $destination->id]);
                $moved = $this->transferOpportunities($pipeline, $destination, $options['stage_map'] ?? [], $actorUserId);
            } else {
                if ($mode === 'delete' && mb_strtolower(trim((string) ($options['confirm_name'] ?? ''))) !== mb_strtolower(trim($pipeline->name))) {
                    throw new CrmRuleException('Type the pipeline’s name exactly to confirm deleting its opportunities.');
                }

                $this->resolveDependencies($business, $pipeline, $workspaceUid, $businessUid, $options['repoint_to'] ?? null, $others->all());
            }

            $pipeline->delete();

            if ($wasActive) {
                $this->applyPipelineOrder($business, $this->orderWithDefault($others->all(), $newDefault));
            }

            return ['moved' => $moved, 'deleted' => $mode === 'delete' ? $total : 0];
        });
    }

    /**
     * The destination stage for each stage of `$from`, as the dialog pre-fills it:
     * the same semantic key, else the same name, else where new deals start.
     *
     * @return array<string, string> source stage uid => destination stage uid
     */
    public function suggestStageMap(CrmPipeline $from, CrmPipeline $to): array
    {
        $targets = $this->activeStages($to);
        $first = $targets->first(fn (CrmPipelineStage $stage) => $stage->isNewInquiry()) ?? $targets->first();
        $map = [];

        foreach (CrmPipelineStage::query()->where('pipeline_id', $from->id)->orderBy('position')->orderBy('id')->get() as $stage) {
            $match = ($stage->semantic_key !== null ? $targets->firstWhere('semantic_key', $stage->semantic_key) : null)
                ?? $targets->first(fn (CrmPipelineStage $target) => mb_strtolower($target->name) === mb_strtolower($stage->name))
                ?? $first;

            if ($match !== null) {
                $map[$stage->uid] = $match->uid;
            }
        }

        return $map;
    }

    /**
     * Rewrite pipeline and stage on every opportunity of `$from`, in place.
     *
     * @param  array<string, string>  $stageMap  source stage uid => destination stage uid
     */
    private function transferOpportunities(CrmPipeline $from, CrmPipeline $to, array $stageMap, ?int $actorUserId): int
    {
        $used = CrmOpportunity::query()->where('pipeline_id', $from->id)->distinct()->pluck('stage_id')->map(fn ($id): int => (int) $id)->all();
        $sources = CrmPipelineStage::query()->where('pipeline_id', $from->id)->whereIn('id', $used)->get()->keyBy('uid');
        $targets = $this->activeStages($to)->keyBy('uid');
        $pairs = [];

        foreach ($sources as $uid => $source) {
            $target = $targets[$stageMap[$uid] ?? ''] ?? null;

            if ($target === null) {
                throw new CrmRuleException('Choose where the opportunities in "' . $source->name . '" should go.');
            }

            $pairs[] = [$source, $target];
        }

        $moved = 0;
        $toName = mb_substr($to->name, 0, 32);

        foreach ($pairs as [$source, $target]) {
            CrmOpportunity::query()
                ->where('pipeline_id', $from->id)->where('stage_id', $source->id)
                ->select('id', 'business_id')
                ->chunkById(500, function ($deals) use ($source, $target, $to, $toName, $actorUserId, &$moved): void {
                    $ids = $deals->pluck('id')->all();
                    $now = now();

                    // Raw table writes on purpose: no model event, no domain event, no listener.
                    DB::table('crm_opportunities')->whereIn('id', $ids)->update([
                        'pipeline_id' => $to->id,
                        'stage_id' => $target->id,
                        'updated_at' => $now,
                    ]);

                    DB::table('crm_opportunity_history')->insert($deals->map(fn ($deal): array => [
                        'business_id' => $deal->business_id,
                        'opportunity_id' => $deal->id,
                        'event' => CrmOpportunityHistoryEvent::PipelineChanged->value,
                        'from_stage_id' => $source->id,
                        'to_stage_id' => $target->id,
                        'from_stage_name' => $source->name,
                        'to_stage_name' => $target->name,
                        'from_value' => null,
                        'to_value' => $toName,
                        'actor_user_id' => $actorUserId,
                        'created_at' => $now,
                    ])->all());

                    $moved += count($ids);
                });
        }

        return $moved;
    }

    private function destination(Business $business, CrmPipeline $from, ?string $uid): CrmPipeline
    {
        $destination = $uid === null || $uid === '' ? null : CrmPipeline::query()->forBusiness($business)->active()->where('uid', $uid)->first();

        if ($destination === null || $destination->id === $from->id) {
            throw new CrmRuleException('Choose another active pipeline to move the opportunities to.');
        }

        return $destination;
    }

    /** @param  list<int>  $others  active pipeline ids that remain */
    private function replacementDefault(Business $business, CrmPipeline $pipeline, array $others, ?string $uid): ?int
    {
        $currentDefault = $this->activeIds($business)->first();

        if ($pipeline->archived_at !== null || $currentDefault !== $pipeline->id) {
            return null;
        }

        $chosen = $uid === null || $uid === '' ? null : CrmPipeline::query()->forBusiness($business)->whereIn('id', $others)->where('uid', $uid)->first();

        if ($chosen === null) {
            throw new CrmRuleException('"' . $pipeline->name . '" is your default pipeline. Choose which pipeline becomes the default first.');
        }

        return $chosen->id;
    }

    /**
     * Stop on what must be edited by the owner; point what can be pointed.
     *
     * @param  list<int>  $allowedTargets  ids a repoint may choose from
     */
    private function resolveDependencies(Business $business, CrmPipeline $pipeline, string $workspaceUid, string $businessUid, ?string $repointToUid, array $allowedTargets): void
    {
        $found = $this->dependencies->for($business, $pipeline, $workspaceUid, $businessUid);

        if ($found['blocking'] !== []) {
            throw new CrmPipelineBlockedException(
                '"' . $pipeline->name . '" is still used by ' . count($found['blocking']) . ' automation' . (count($found['blocking']) === 1 ? '' : 's') . ' or form' . (count($found['blocking']) === 1 ? '' : 's') . '. Update ' . (count($found['blocking']) === 1 ? 'it' : 'them') . ' first.',
                $found['blocking'],
                $found['repointable'],
            );
        }

        if ($found['repointable'] === []) {
            return;
        }

        $target = $repointToUid === null || $repointToUid === '' ? null : CrmPipeline::query()->forBusiness($business)->active()->whereIn('id', $allowedTargets)->where('uid', $repointToUid)->first();

        if ($target === null) {
            throw new CrmPipelineBlockedException(
                'Some website forms or ad purposes use "' . $pipeline->name . '". Choose the pipeline they should use instead.',
                [],
                $found['repointable'],
            );
        }

        $this->dependencies->repoint($business, $pipeline, $target);
    }

    private function assertNotLastActive(bool $anotherActiveRemains): void
    {
        if (! $anotherActiveRemains) {
            throw new CrmRuleException('This is your only active pipeline. Create or restore another one first.');
        }
    }

    /** @param  list<int>  $remaining */
    private function orderWithDefault(array $remaining, ?int $newDefault): array
    {
        return $newDefault === null ? $remaining : [$newDefault, ...array_values(array_filter($remaining, fn (int $id) => $id !== $newDefault))];
    }

    /** @return \Illuminate\Support\Collection<int, int> active pipeline ids in board order */
    private function activeIds(Business $business): \Illuminate\Support\Collection
    {
        return CrmPipeline::query()->forBusiness($business)->active()->orderBy('position')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id);
    }

    /** @param  list<int>  $ids active pipeline ids, first is the default */
    private function applyPipelineOrder(Business $business, array $ids): void
    {
        foreach (array_values($ids) as $position => $id) {
            CrmPipeline::query()->forBusiness($business)->whereKey($id)->where('position', '!=', $position)->update(['position' => $position]);
        }
    }

    private function lockBusiness(int $businessId): Business
    {
        return Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
    }

    private function ownPipeline(Business $business, int $id): CrmPipeline
    {
        return CrmPipeline::query()->forBusiness($business)->whereKey($id)->lockForUpdate()->first()
            ?? throw new CrmRuleException('That pipeline no longer exists.');
    }

    /**
     * @param  list<string>  $order
     */
    private function applyOrder(CrmPipeline $pipeline, array $order): void
    {
        $stages = $this->activeStages($pipeline)->keyBy('uid');

        if (count($order) !== $stages->count() || count(array_unique($order)) !== count($order) || array_diff($order, $stages->keys()->all()) !== []) {
            throw new CrmRuleException('The stage order must list every active stage of this pipeline once.');
        }

        $newInquiry = $stages->first(fn (CrmPipelineStage $stage) => $stage->isNewInquiry());

        if ($newInquiry !== null && $order[0] !== $newInquiry->uid) {
            throw new CrmRuleException('"' . $newInquiry->name . '" always comes first.');
        }

        foreach ($order as $position => $uid) {
            $stage = $stages[$uid];

            if ($stage->position !== $position) {
                $stage->forceFill(['position' => $position])->save();
            }
        }
    }

    private function activeStages(CrmPipeline $pipeline)
    {
        return CrmPipelineStage::query()
            ->where('pipeline_id', $pipeline->id)
            ->whereNull('archived_at')
            ->orderBy('position')
            ->orderBy('id')
            ->get();
    }

    private function lockPipeline(CrmPipeline $pipeline): CrmPipeline
    {
        return CrmPipeline::query()->whereKey($pipeline->id)->lockForUpdate()->firstOrFail();
    }

    private function name(string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            throw new CrmRuleException('Use a name of 1 to ' . self::NAME_MAX . ' characters.');
        }

        return $name;
    }
}
