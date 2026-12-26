<?php

namespace App\Library\Assistant\Agency\Operations;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\Assistant\Agency\AgencyOperation;
use App\Library\Assistant\Gbp\GbpActions;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;

/** A Google change for one named client, sent to the approval queue through the Google catalogue. */
abstract class GoogleForOneClient extends AgencyOperation
{
    public function __construct(protected readonly GbpActions $gbp, private readonly AgencySeoContext $context)
    {
    }

    /** The catalogue action this runs. */
    abstract protected function action(): string;

    /** @return array<string, mixed> the catalogue's arguments, without the client */
    protected function catalogueArguments(array $args): array
    {
        return [];
    }

    public function writes(): bool
    {
        return true;
    }

    public function module(): string
    {
        return 'gbp';
    }

    public function available(Workspace $agency): bool
    {
        return $this->gbp->has($this->action());
    }

    public function rules(): array
    {
        return ['client' => ['required', 'string', 'max:64']];
    }

    public function effect(): string
    {
        return 'Waits for approval in the Google queue. Google is not changed.';
    }

    public function ineligible(Workspace $agency, User $actor, Business $business, AgencyClientWorkspaceRelationship $link, array $args): ?string
    {
        if ($this->context->paused((int) $agency->id, (int) $business->id)) {
            return 'Paused';
        }
        if ($this->action() === 'gbp_draft_service_descriptions') {
            $facts = app(\App\Library\AgencySeo\ClientFacts::class)->gather($business);
            if (empty($facts['services']) || blank($facts['locations'][0]['city'] ?? null)) {
                return 'Add a service and town first';
            }
        }

        return null;
    }

    public function plan(Workspace $agency, Business $business, AgencyClientWorkspaceRelationship $link, array $args): array
    {
        return ['line' => $this->line($args), 'cost_micros' => 0, 'state' => hash('sha256', (string) json_encode($this->catalogueArguments($args)))];
    }

    public function apply(Workspace $agency, User $actor, Business $business, AgencyClientWorkspaceRelationship $link, array $args): array
    {
        $result = $this->gbp->run($actor, $agency, $this->action(), $this->catalogueArguments($args) + ['client' => (string) $business->uid]);

        return ['ok' => true, 'note' => (string) ($result['message'] ?? 'Waiting for approval')];
    }

    protected function line(array $args): string
    {
        return $this->title();
    }
}
