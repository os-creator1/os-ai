<?php

namespace App\Library\Assistant\Tools\Support;

use App\Library\Assistant\AssistantHandles;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Crm\CrmLocationScope;
use App\Models\CrmOpportunity;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use Illuminate\Database\Eloquent\Builder;

/** Pipelines, stages and opportunities, always narrowed to this Business and to the Locations this actor reaches. */
trait SelectsOpportunities
{
    protected function opportunities(AssistantContext $context): Builder
    {
        $query = CrmOpportunity::query()->where('business_id', $context->business->id);
        app(CrmLocationScope::class)->restrict($query, $context->business, (int) $context->user->id, 'location_id');

        return $query;
    }

    protected function pipeline(AssistantContext $context, ?string $name): CrmPipeline
    {
        $all = CrmPipeline::query()->where('business_id', $context->business->id)->whereNull('archived_at')->orderBy('id')->get();

        if ($name !== null && trim($name) !== '') {
            return $all->first(fn ($p): bool => mb_strtolower((string) $p->name) === mb_strtolower(trim($name)))
                ?? throw new AssistantMissingInformation(["I couldn't find a pipeline called \"{$name}\". Which pipeline?"], $all->pluck('name')->take(8)->all());
        }

        if ($all->count() === 1) {
            return $all->first();
        }

        if ($all->isEmpty()) {
            throw new AssistantActionRefused('no_pipeline', 'There is no sales pipeline yet. Ask me to create one first.');
        }

        throw new AssistantMissingInformation(['Which pipeline?'], $all->pluck('name')->take(8)->all());
    }

    protected function stage(CrmPipeline $pipeline, string $name): CrmPipelineStage
    {
        $stages = CrmPipelineStage::query()->where('pipeline_id', $pipeline->id)->whereNull('archived_at')->orderBy('position')->get();

        return $stages->first(fn ($s): bool => mb_strtolower((string) $s->name) === mb_strtolower(trim($name)))
            ?? throw new AssistantMissingInformation(["I couldn't find a stage called \"{$name}\". Which stage?"], $stages->pluck('name')->take(10)->all());
    }

    /** An open opportunity found by its title or its contact's name/number. */
    protected function oneOpportunity(AssistantContext $context, string $reference): CrmOpportunity
    {
        // A handle names one exact record (an undo uses it): a title may since have moved to another deal.
        if (str_starts_with($reference, 'h_')) {
            foreach ($this->opportunities($context)->where('status', 'open')->lazyByIdDesc(1000) as $row) {
                if (hash_equals(AssistantHandles::for($context, 'opportunity', (string) $row->uid), $reference)) {
                    return $row;
                }
            }

            throw new AssistantActionRefused('opportunity_gone', 'That opportunity is no longer available, so nothing was changed.');
        }

        $needle = '%' . addcslashes(mb_strtolower(trim($reference)), '%_\\') . '%';
        $contactIds = app(\App\Library\Contacts\ContactDirectory::class)->matchingContactIds($context->business, trim($reference), (int) $context->user->id);
        $found = $this->opportunities($context)->where('status', 'open')
            ->where(fn ($q) => $q->whereRaw('LOWER(title) LIKE ?', [$needle])->orWhereIn('contact_id', $contactIds))
            ->orderByDesc('id')->limit(6)->get();

        if ($found->isEmpty()) {
            throw new AssistantMissingInformation(["I couldn't find an open opportunity for \"{$reference}\". Which one do you mean?"]);
        }

        if ($found->count() > 1) {
            throw new AssistantMissingInformation(['Which opportunity do you mean?'], $found->pluck('title')->all());
        }

        return $found->first();
    }

    protected function opportunityByUid(AssistantContext $context, string $uid): CrmOpportunity
    {
        return $this->opportunities($context)->where('uid', $uid)->first()
            ?? throw new AssistantActionRefused('opportunity_gone', 'That opportunity is no longer available, so nothing was changed.');
    }

    protected function boardUrl(AssistantContext $context): ?string
    {
        return $this->url($context, 'customer.workspaces.businesses.crm.board');
    }
}
