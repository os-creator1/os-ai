<?php

namespace App\Library\Crm;

use App\Enums\Crm\CrmContactStatus;
use App\Enums\Crm\CrmContactStatusSource;
use App\Enums\Crm\CrmOpportunityHistoryEvent;
use App\Enums\Crm\CrmOpportunityStatus;
use App\Enums\Crm\CrmStageSemanticKey;
use App\Events\Crm\CrmOpportunityCreated;
use App\Events\Crm\CrmOpportunityLost;
use App\Events\Crm\CrmOpportunityStageChanged;
use App\Events\Crm\CrmOpportunityWon;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Library\Crm\Exceptions\CrmStageConflictException;
use App\Models\Business;
use App\Models\CatalogItem;
use App\Models\CrmOpportunityFieldChange;
use App\Models\CrmOpportunityNote;
use App\Models\User;
use App\Models\WorkspaceMembership;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Carbon;
use App\Models\BusinessLocation;
use App\Models\Contacts;
use App\Models\CrmOpportunity;
use App\Models\CrmOpportunityHistory;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use Illuminate\Support\Facades\DB;

/**
 * The one writer of CRM opportunities.
 *
 * Every change runs in a transaction that locks the deal, writes the deal, writes
 * its history row, and raises its canonical event — and because the events are
 * ShouldDispatchAfterCommit, a change that rolls back leaves no history and
 * raises nothing. Keeping all three in one place is what keeps them in step.
 *
 * TENANCY IS RE-CHECKED HERE, not assumed. Controllers only ever look records up
 * inside the resolved Business, but a pipeline, stage or contact of another
 * Business reaching this class is refused rather than attached.
 *
 * A CONTACT IS NOT AUTOMATICALLY A LEAD: nothing here reacts to a contact being
 * created. A deal exists because create() was called for it.
 */
class CrmOpportunityService
{
    public const TITLE_MAX = 150;

    public function create(
        Business $business,
        CrmPipeline $pipeline,
        Contacts $contact,
        string $title,
        ?int $valueMinor = null,
        ?CrmPipelineStage $stage = null,
        ?int $actorUserId = null,
        string $source = CrmOpportunity::SOURCE_MANUAL,
    ): CrmOpportunity {
        $title = $this->title($title);

        if ((int) $pipeline->business_id !== (int) $business->id || (int) $contact->business_id !== (int) $business->id) {
            throw new CrmRuleException('That pipeline or contact is not part of this Business.');
        }

        // The Contact's own proven Location is authoritative: a deal is never
        // attributed to a Location other than its Contact's (createAtLocation()
        // enforces the same rule). Only a Contact with no proven Location falls
        // back to the single-Active-Location rule in persist() — so a Business with
        // several Locations never leaves a located Contact's deal Business-wide.
        $contactLocationId = $contact->location_id === null ? null : (int) $contact->location_id;

        if ($contactLocationId !== null && ! BusinessLocation::query()->where('id', $contactLocationId)->where('business_id', $business->id)->exists()) {
            throw new CrmRuleException('That contact belongs to a different business location.');
        }

        return $this->persist($business, $pipeline, $contact, $title, $valueMinor, $stage, $actorUserId, $source, $contactLocationId);
    }

    /**
     * Creates a deal AT AN EXPLICIT LOCATION, for a caller that has already
     * resolved one (a form submission). Takes IDS ONLY, on purpose: every row is
     * re-read from persistence here and proven against the Business by its OWN
     * persisted columns, so a caller's in-memory model — whose business_id /
     * location_id could be anything — is never trusted for ownership.
     *
     * The Location must belong to the Business; the Contact must belong to the
     * Business AND sit at that very Location (a deal is never attributed to a
     * Location other than its Contact's, and a Contact with no Location cannot
     * prove one); the pipeline, and a stage if one is named, must belong to the
     * Business and, for the stage, to that pipeline. The authoritative Location
     * row — not the id the caller sent — supplies `location_id`.
     *
     * Everything after that is the same persistence step create() uses.
     */
    public function createAtLocation(
        int $businessId,
        int $locationId,
        int $pipelineId,
        int $contactId,
        string $title,
        ?int $valueMinor = null,
        ?int $stageId = null,
        ?int $actorUserId = null,
        string $source = CrmOpportunity::SOURCE_MANUAL,
    ): CrmOpportunity {
        $title = $this->title($title);

        $business = Business::query()->find($businessId)
            ?? throw new CrmRuleException('That Business does not exist.');

        $location = BusinessLocation::query()
            ->where('id', $locationId)
            ->where('business_id', $business->id)
            ->first() ?? throw new CrmRuleException('That location is not part of this Business.');

        $contact = Contacts::query()
            ->where('id', $contactId)
            ->where('business_id', $business->id)
            ->first() ?? throw new CrmRuleException('That contact is not part of this Business.');

        if ($contact->location_id === null || (int) $contact->location_id !== (int) $location->id) {
            throw new CrmRuleException('That contact belongs to a different location.');
        }

        $pipeline = CrmPipeline::query()
            ->where('id', $pipelineId)
            ->where('business_id', $business->id)
            ->first() ?? throw new CrmRuleException('That pipeline is not part of this Business.');

        $stage = null;
        if ($stageId !== null) {
            $stage = CrmPipelineStage::query()
                ->where('id', $stageId)
                ->where('pipeline_id', $pipeline->id)
                ->where('business_id', $business->id)
                ->first() ?? throw new CrmRuleException('That stage belongs to a different pipeline.');
        }

        return $this->persist($business, $pipeline, $contact, $title, $valueMinor, $stage, $actorUserId, $source, (int) $location->id);
    }

    /**
     * The shared tail of create() and createAtLocation(): the checks that do
     * not depend on how the rows were obtained, then the transaction. Callers
     * have already validated the title and proven tenancy.
     *
     * @param  ?int  $explicitLocationId  null = the single-Active-Location rule (a Contact with no proven Location)
     */
    private function persist(
        Business $business,
        CrmPipeline $pipeline,
        Contacts $contact,
        string $title,
        ?int $valueMinor,
        ?CrmPipelineStage $stage,
        ?int $actorUserId,
        string $source,
        ?int $explicitLocationId,
    ): CrmOpportunity {
        if ($pipeline->archived_at !== null) {
            throw new CrmRuleException('That pipeline is archived.');
        }

        $stage ??= $this->startingStage($pipeline);
        $this->assertUsableStage($pipeline, $stage);

        if ($valueMinor !== null && $valueMinor < 0) {
            throw new CrmRuleException('The value cannot be negative.');
        }

        return DB::transaction(function () use ($business, $pipeline, $contact, $title, $valueMinor, $stage, $actorUserId, $source, $explicitLocationId): CrmOpportunity {
            $now = now();

            $opportunity = CrmOpportunity::create([
                'business_id' => $business->id,
                'location_id' => $explicitLocationId ?? CrmOpportunity::singleActiveLocationIdFor($business->id),
                'pipeline_id' => $pipeline->id,
                'stage_id' => $stage->id,
                'contact_id' => $contact->id,
                'title' => $title,
                'value_minor' => $valueMinor,
                'currency_code' => $business->currency_code,
                'status' => CrmOpportunityStatus::Open,
                'contact_status' => CrmContactStatus::NoContact,
                'source' => $source,
                'stage_entered_at' => $now,
                'created_by_user_id' => $actorUserId,
            ]);

            $history = $this->record($opportunity, CrmOpportunityHistoryEvent::Created, $actorUserId, to: $stage);

            CrmOpportunityCreated::dispatch(...$this->eventArguments($opportunity, $stage, $history, $actorUserId));

            return $opportunity;
        });
    }

    /**
     * `$expectedFrom` is the board's compare-and-set: the stage the caller last saw
     * the deal in, checked against the LOCKED row. A deal already in `$to` is a
     * repeat of the same request and answers false whatever `$expectedFrom` says
     * (idempotent); a deal anywhere else raises CrmStageConflictException instead of
     * being silently dragged from a stage the caller never saw. Null = unconditional,
     * as the detail page's form has always been.
     * @param string|null $origin an opaque causation reference for the event this
     *        emits (the Automations engine passes `automation_step_run:{id}`); null
     *        for a person's own move. Never read here.
     *
     * @return bool false when the deal was already in that stage (nothing changed)
     * @throws CrmStageConflictException
     */
    public function moveToStage(CrmOpportunity $opportunity, CrmPipelineStage $to, ?int $actorUserId = null, ?CrmPipelineStage $expectedFrom = null, ?string $origin = null): bool
    {
        return DB::transaction(function () use ($opportunity, $to, $actorUserId, $expectedFrom, $origin): bool {
            $locked = $this->lock($opportunity);

            if ((int) $to->business_id !== (int) $locked->business_id || (int) $to->pipeline_id !== (int) $locked->pipeline_id) {
                throw new CrmRuleException('That stage belongs to a different pipeline.');
            }

            if ($to->archived_at !== null) {
                throw new CrmRuleException('That stage is archived.');
            }

            if (! $locked->isOpen()) {
                throw new CrmRuleException('Reopen this opportunity before moving it.');
            }

            if ((int) $locked->stage_id === (int) $to->id) {
                return false;
            }

            if ($expectedFrom !== null && (int) $locked->stage_id !== (int) $expectedFrom->id) {
                throw new CrmStageConflictException((int) $locked->stage_id);
            }

            $from = CrmPipelineStage::query()->findOrFail($locked->stage_id);

            $locked->forceFill(['stage_id' => $to->id, 'stage_entered_at' => now()])->save();

            $history = $this->record($locked, CrmOpportunityHistoryEvent::StageChanged, $actorUserId, from: $from, to: $to);

            CrmOpportunityStageChanged::dispatch(
                ...$this->eventArguments($locked, $to, $history, $actorUserId),
                fromStageId: $from->id,
                fromStageSemanticKey: $from->semantic_key,
                origin: $origin,
            );

            $opportunity->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    public function markWon(CrmOpportunity $opportunity, ?int $actorUserId = null): void
    {
        DB::transaction(function () use ($opportunity, $actorUserId): void {
            $locked = $this->lockOpen($opportunity);

            $locked->forceFill(['status' => CrmOpportunityStatus::Won, 'won_at' => now(), 'lost_at' => null, 'lost_reason' => null])->save();

            $stage = CrmPipelineStage::query()->findOrFail($locked->stage_id);
            $history = $this->record($locked, CrmOpportunityHistoryEvent::Won, $actorUserId, fromValue: CrmOpportunityStatus::Open->value, toValue: CrmOpportunityStatus::Won->value);

            CrmOpportunityWon::dispatch(...$this->eventArguments($locked, $stage, $history, $actorUserId));

            $opportunity->setRawAttributes($locked->getAttributes(), true);
        });
    }

    public function markLost(CrmOpportunity $opportunity, ?string $reason = null, ?int $actorUserId = null): void
    {
        $reason = $reason === null ? null : mb_substr(trim($reason), 0, 255);

        DB::transaction(function () use ($opportunity, $reason, $actorUserId): void {
            $locked = $this->lockOpen($opportunity);

            $locked->forceFill(['status' => CrmOpportunityStatus::Lost, 'lost_at' => now(), 'won_at' => null, 'lost_reason' => $reason === '' ? null : $reason])->save();

            $stage = CrmPipelineStage::query()->findOrFail($locked->stage_id);
            $history = $this->record($locked, CrmOpportunityHistoryEvent::Lost, $actorUserId, fromValue: CrmOpportunityStatus::Open->value, toValue: CrmOpportunityStatus::Lost->value);

            CrmOpportunityLost::dispatch(...$this->eventArguments($locked, $stage, $history, $actorUserId));

            $opportunity->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Back to open, in the stage it closed in — or, when that stage has since
     * been archived, at the start of its pipeline, so it is never reopened into
     * a column nobody can see. That arrival is a stage change, and is announced
     * as one.
     */
    public function reopen(CrmOpportunity $opportunity, ?int $actorUserId = null): void
    {
        DB::transaction(function () use ($opportunity, $actorUserId): void {
            $locked = $this->lock($opportunity);

            if ($locked->isOpen()) {
                throw new CrmRuleException('This opportunity is already open.');
            }

            $from = CrmPipelineStage::query()->findOrFail($locked->stage_id);
            $to = $from->archived_at === null ? $from : $this->startingStage(CrmPipeline::query()->findOrFail($locked->pipeline_id));
            $previous = $locked->status->value;

            $locked->forceFill([
                'status' => CrmOpportunityStatus::Open,
                'won_at' => null,
                'lost_at' => null,
                'lost_reason' => null,
                'stage_id' => $to->id,
                'stage_entered_at' => $to->is($from) ? $locked->stage_entered_at : now(),
            ])->save();

            $history = $this->record(
                $locked,
                CrmOpportunityHistoryEvent::Reopened,
                $actorUserId,
                from: $to->is($from) ? null : $from,
                to: $to->is($from) ? null : $to,
                fromValue: $previous,
                toValue: CrmOpportunityStatus::Open->value,
            );

            if (! $to->is($from)) {
                CrmOpportunityStageChanged::dispatch(
                    ...$this->eventArguments($locked, $to, $history, $actorUserId),
                    fromStageId: $from->id,
                    fromStageSemanticKey: $from->semantic_key,
                );
            }

            $opportunity->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * No contact / In contact. `$source` records who set it, so the later
     * automatic update from inbound conversations can respect a customer's own
     * correction.
     *
     * @param  bool  $requireOpen  the detail page's inline edit refuses a closed deal (checked under the row lock);
     *                             automation and the legacy route keep writing to closed deals
     * @return bool false when it already had that status
     */
    public function setContactStatus(CrmOpportunity $opportunity, CrmContactStatus $status, CrmContactStatusSource $source = CrmContactStatusSource::Manual, ?int $actorUserId = null, bool $requireOpen = false): bool
    {
        return DB::transaction(function () use ($opportunity, $status, $source, $actorUserId, $requireOpen): bool {
            $locked = $requireOpen ? $this->lockOpen($opportunity) : $this->lock($opportunity);

            if ($locked->contact_status === $status) {
                return false;
            }

            $previous = $locked->contact_status->value;

            $locked->forceFill(['contact_status' => $status, 'contact_status_source' => $source, 'contact_status_changed_at' => now()])->save();

            $this->record($locked, CrmOpportunityHistoryEvent::ContactStatusChanged, $actorUserId, fromValue: $previous, toValue: $status->value);

            $opportunity->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    public function updateDetails(CrmOpportunity $opportunity, string $title, ?int $valueMinor): void
    {
        if ($valueMinor !== null && $valueMinor < 0) {
            throw new CrmRuleException('The value cannot be negative.');
        }

        $opportunity->forceFill(['title' => $this->title($title), 'value_minor' => $valueMinor])->save();
    }


    /** Inline detail edits (the detail page's "saves as you go" card). Each locks the deal and writes one column. */
    public function rename(CrmOpportunity $opportunity, string $title): void
    {
        $title = $this->title($title);
        $this->writeColumns($opportunity, ['title' => $title]);
    }

    public function setValue(CrmOpportunity $opportunity, ?int $valueMinor, ?int $actorUserId = null): ?CrmOpportunityFieldChange
    {
        if ($valueMinor !== null && ($valueMinor < 0 || $valueMinor > CrmMoney::MAX_MINOR)) {
            throw new CrmRuleException('Enter a value between 0 and ' . number_format(CrmMoney::MAX_MINOR / 100, 2) . '.');
        }

        return $this->writeTracked($opportunity, 'value', ['value_minor' => $valueMinor], $actorUserId);
    }

    public function setEventDate(CrmOpportunity $opportunity, ?string $date, ?int $actorUserId = null): ?CrmOpportunityFieldChange
    {
        $parsed = null;

        if ($date !== null && $date !== '') {
            $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? Carbon::createFromFormat('!Y-m-d', $date) : false;

            if ($parsed === false || $parsed->format('Y-m-d') !== $date || $parsed->year < 2000 || $parsed->year > 2100) {
                throw new CrmRuleException('Choose a valid event date.');
            }
        }

        return $this->writeTracked($opportunity, 'event_date', ['event_date' => $parsed], $actorUserId);
    }

    public function setPackage(CrmOpportunity $opportunity, ?CatalogItem $item, ?int $actorUserId = null): ?CrmOpportunityFieldChange
    {
        if ($item !== null) {
            $isCurrent = (int) $opportunity->catalog_item_id === (int) $item->id;

            if ((int) $item->business_id !== (int) $opportunity->business_id || (! $isCurrent && ! $item->isActive())) {
                throw new CrmRuleException('Choose one of this Business\'s packages.');
            }
        }

        return $this->writeTracked($opportunity, 'package', ['catalog_item_id' => $item?->id], $actorUserId);
    }

    public function setOwner(CrmOpportunity $opportunity, ?int $userId, ?int $actorUserId = null): ?CrmOpportunityFieldChange
    {
        if ($userId !== null && ! $this->eligibleOwners($opportunity->business_id)->contains('id', $userId)) {
            throw new CrmRuleException('Choose a member of this Business.');
        }

        return $this->writeTracked($opportunity, 'owner', ['owner_user_id' => $userId], $actorUserId);
    }

    /**
     * Active workspace members who can work this Business: members with access to
     * all of the workspace's Businesses, or assigned to this one.
     *
     * @return Collection<int, User>
     */
    public function eligibleOwners(int $businessId): Collection
    {
        $business = Business::query()->find($businessId);

        if ($business === null) {
            return collect();
        }

        $userIds = WorkspaceMembership::query()
            ->where('workspace_id', $business->workspace_id)
            ->where('is_active', true)
            ->whereNull('removed_at')
            ->where(fn ($q) => $q->where('business_access_scope', 'all')
                ->orWhereHas('businessAssignments', fn ($a) => $a->where('business_id', $business->id)))
            ->pluck('user_id');

        // The workspace owner can always work their own Business, membership row or not.
        if ($business->workspace?->owner_user_id !== null) {
            $userIds = $userIds->push((int) $business->workspace->owner_user_id);
        }

        return User::query()->whereIn('id', $userIds->unique()->values())->orderBy('first_name')->orderBy('last_name')->get();
    }

    /** Appends a note. A repeated `$clientToken` for the same deal returns the note already saved. */
    public function addNote(CrmOpportunity $opportunity, string $body, ?int $actorUserId, ?string $clientToken = null): CrmOpportunityNote
    {
        $body = trim($body);

        if ($body === '' || mb_strlen($body) > CrmOpportunityNote::BODY_MAX) {
            throw new CrmRuleException('Write a note of up to ' . CrmOpportunityNote::BODY_MAX . ' characters.');
        }

        if ($clientToken !== null) {
            $existing = CrmOpportunityNote::query()->where('opportunity_id', $opportunity->id)->where('client_token', $clientToken)->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        try {
            return CrmOpportunityNote::create([
                'business_id' => $opportunity->business_id,
                'opportunity_id' => $opportunity->id,
                'body' => $body,
                'author_user_id' => $actorUserId,
                'client_token' => $clientToken,
            ]);
        } catch (QueryException $exception) {
            $winner = $clientToken === null ? null : CrmOpportunityNote::query()->where('opportunity_id', $opportunity->id)->where('client_token', $clientToken)->first();

            if ($winner === null) {
                throw $exception;
            }

            return $winner;
        }
    }

    /**
     * Writes one tracked detail field and, when what it shows really changed,
     * appends its Activity row in the same transaction (both or neither).
     *
     * @param  array<string, mixed>  $columns
     */
    private function writeTracked(CrmOpportunity $opportunity, string $field, array $columns, ?int $actorUserId): ?CrmOpportunityFieldChange
    {
        return DB::transaction(function () use ($opportunity, $field, $columns, $actorUserId): ?CrmOpportunityFieldChange {
            $locked = $this->lockOpen($opportunity);
            $from = $this->fieldLabel($locked, $field);
            $locked->forceFill($columns)->save();
            $to = $this->fieldLabel($locked, $field);
            $opportunity->setRawAttributes($locked->getAttributes(), true);

            if ($from === $to) {
                return null;
            }

            return CrmOpportunityFieldChange::create([
                'business_id' => $locked->business_id,
                'opportunity_id' => $locked->id,
                'field' => $field,
                'from_label' => $from,
                'to_label' => $to,
                'actor_user_id' => $actorUserId,
            ]);
        });
    }

    /** What the detail card shows for a tracked field, as frozen into its Activity row. */
    private function fieldLabel(CrmOpportunity $opportunity, string $field): ?string
    {
        $label = match ($field) {
            'value' => $opportunity->value_minor === null ? null
                : CrmOpportunityDetail::symbol($opportunity->currency_code ?: Business::query()->whereKey($opportunity->business_id)->value('currency_code')) . number_format($opportunity->value_minor / 100, 2),
            'event_date' => $opportunity->event_date?->format('M j, Y'),
            'package' => $opportunity->catalog_item_id === null ? null : CatalogItem::query()->where('business_id', $opportunity->business_id)->whereKey($opportunity->catalog_item_id)->value('name'),
            'owner' => $opportunity->owner_user_id === null ? null : (function () use ($opportunity): ?string {
                $user = User::query()->whereKey($opportunity->owner_user_id)->first(['id', 'first_name', 'last_name', 'email']);

                return $user === null ? null : (trim($user->first_name . ' ' . $user->last_name) ?: (string) $user->email);
            })(),
            default => throw new \InvalidArgumentException('Untracked field ' . $field),
        };

        return $label === null || $label === '' ? null : mb_substr((string) $label, 0, CrmOpportunityFieldChange::LABEL_MAX);
    }

    /** @param array<string, mixed> $columns */
    private function writeColumns(CrmOpportunity $opportunity, array $columns): void
    {
        DB::transaction(function () use ($opportunity, $columns): void {
            $locked = $this->lock($opportunity);
            $locked->forceFill($columns)->save();
            $opportunity->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Where a new deal starts: the pipeline's New inquiry, else its first active stage. */
    public function startingStage(CrmPipeline $pipeline): CrmPipelineStage
    {
        $stages = CrmPipelineStage::query()
            ->where('pipeline_id', $pipeline->id)
            ->whereNull('archived_at')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $stage = $stages->firstWhere('semantic_key', CrmStageSemanticKey::NewInquiry->value) ?? $stages->first();

        if ($stage === null) {
            throw new CrmRuleException('This pipeline has no active stages.');
        }

        return $stage;
    }

    private function assertUsableStage(CrmPipeline $pipeline, CrmPipelineStage $stage): void
    {
        if ((int) $stage->pipeline_id !== (int) $pipeline->id || (int) $stage->business_id !== (int) $pipeline->business_id) {
            throw new CrmRuleException('That stage belongs to a different pipeline.');
        }

        if ($stage->archived_at !== null) {
            throw new CrmRuleException('That stage is archived.');
        }
    }

    private function title(string $title): string
    {
        $title = trim($title);

        if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new CrmRuleException('Give the opportunity a name of up to ' . self::TITLE_MAX . ' characters.');
        }

        return $title;
    }

    private function lock(CrmOpportunity $opportunity): CrmOpportunity
    {
        return CrmOpportunity::query()->whereKey($opportunity->id)->lockForUpdate()->firstOrFail();
    }

    private function lockOpen(CrmOpportunity $opportunity): CrmOpportunity
    {
        $locked = $this->lock($opportunity);

        if (! $locked->isOpen()) {
            throw new CrmRuleException('This opportunity is already ' . strtolower($locked->status->label()) . '.');
        }

        return $locked;
    }

    private function record(
        CrmOpportunity $opportunity,
        CrmOpportunityHistoryEvent $event,
        ?int $actorUserId,
        ?CrmPipelineStage $from = null,
        ?CrmPipelineStage $to = null,
        ?string $fromValue = null,
        ?string $toValue = null,
    ): CrmOpportunityHistory {
        return CrmOpportunityHistory::create([
            'business_id' => $opportunity->business_id,
            'opportunity_id' => $opportunity->id,
            'event' => $event,
            'from_stage_id' => $from?->id,
            'to_stage_id' => $to?->id,
            'from_stage_name' => $from?->name,
            'to_stage_name' => $to?->name,
            'from_value' => $fromValue,
            'to_value' => $toValue,
            'actor_user_id' => $actorUserId,
        ]);
    }

    /**
     * @return array{businessId: int, opportunityId: int, contactId: ?int, pipelineId: int, stageId: int, stageSemanticKey: ?string, historyId: int, actorUserId: ?int}
     */
    private function eventArguments(CrmOpportunity $opportunity, CrmPipelineStage $stage, CrmOpportunityHistory $history, ?int $actorUserId): array
    {
        return [
            'businessId' => (int) $opportunity->business_id,
            'opportunityId' => (int) $opportunity->id,
            'contactId' => $opportunity->contact_id === null ? null : (int) $opportunity->contact_id,
            'pipelineId' => (int) $opportunity->pipeline_id,
            'stageId' => (int) $stage->id,
            'stageSemanticKey' => $stage->semantic_key,
            'historyId' => (int) $history->id,
            'actorUserId' => $actorUserId,
        ];
    }
}
