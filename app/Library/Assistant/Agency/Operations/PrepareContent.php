<?php

namespace App\Library\Assistant\Agency\Operations;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\Content\AiWriter;
use App\Library\AgencySeo\Content\ContentCalendar;
use App\Library\AgencySeo\Permissions;
use App\Library\AgencySeo\SpendGate;
use App\Library\Assistant\Agency\AgencyOperation;
use App\Library\AgencySeo\ClientFacts;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\AgencySeoContent;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;

/** "Create drafts for all eligible clients": the agency's existing content calendar, run on demand. Drafts only. */
final class PrepareContent extends AgencyOperation
{
    public function __construct(
        private readonly ContentCalendar $calendar,
        private readonly AgencySeoContext $context,
        private readonly ClientFacts $facts,
        private readonly SpendGate $spend,
    ) {
    }

    public function key(): string
    {
        return 'agency_prepare_content';
    }

    public function title(): string
    {
        return 'Prepare content drafts';
    }

    public function description(): string
    {
        return 'Prepare the next content drafts (posts, pages, articles) for each eligible client, for review.';
    }

    public function writes(): bool
    {
        return true;
    }

    public function effect(): string
    {
        return 'Creates drafts for your review. Nothing is published or sent.';
    }

    public function ineligible(Workspace $agency, User $actor, Business $business, AgencyClientWorkspaceRelationship $link, array $args): ?string
    {
        return match (true) {
            $this->context->paused((int) $agency->id, (int) $business->id) => 'Paused',
            $this->context->decision((int) $agency->id, (int) $business->id, 'content_preparation') === Permissions::DISABLED => 'Content preparation is switched off',
            $this->due($agency, $business) === [] => 'Already up to date',
            default => null,
        };
    }

    public function plan(Workspace $agency, Business $business, AgencyClientWorkspaceRelationship $link, array $args): array
    {
        $due = $this->due($agency, $business);
        $cost = 0;

        // Paid rewriting happens only where the agency owner has already authorised that spend; the amount is a ceiling.
        if (AiWriter::enabled() && $this->spend->active((int) $agency->id, (int) $business->id, SpendGate::AI_CONTENT) !== null) {
            foreach ($due as $slot) {
                $cost += AiWriter::ESTIMATE[$slot['type'] === 'article' ? 'article' : 'other'];
            }
        }

        return [
            'line' => 'Up to ' . count($due) . ' ' . (count($due) === 1 ? 'draft' : 'drafts'),
            'cost_micros' => $cost,
            'state' => hash('sha256', (string) json_encode([array_column($due, 'key'), $cost > 0])),
        ];
    }

    public function apply(Workspace $agency, User $actor, Business $business, AgencyClientWorkspaceRelationship $link, array $args): array
    {
        $made = $this->calendar->prepare($agency, $business, (int) $link->id);

        return ['ok' => true, 'note' => $made . ' ' . ($made === 1 ? 'draft' : 'drafts') . ' prepared'];
    }

    /** @return list<array<string, mixed>> calendar slots that have no content yet */
    private function due(Workspace $agency, Business $business): array
    {
        $have = AgencySeoContent::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->pluck('slot_key')->flip();
        $posts = $this->context->decision((int) $agency->id, (int) $business->id, 'post_preparation') !== Permissions::DISABLED;

        return array_values(array_filter(
            ContentCalendar::slots($this->facts->gather($business)),
            fn (array $slot): bool => ! isset($have[$slot['key']]) && ($posts || $slot['type'] !== 'gbp_post'),
        ));
    }
}
