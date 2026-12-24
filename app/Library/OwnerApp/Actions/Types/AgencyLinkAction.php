<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Library\Entitlement\EntitlementManager;
use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\User;

/** Assign an account to an agency or remove it, under the existing relationship rules and permission. */
class AgencyLinkAction extends WorkspaceAction
{
    public function __construct(EntitlementManager $entitlements, private readonly AgencyClientRelationshipManager $links)
    {
        parent::__construct($entitlements);
    }

    public function key(): string
    {
        return 'owner_agency_link';
    }

    public function description(): string
    {
        return 'Assign a business account to an agency, or remove it';
    }

    public function rules(): array
    {
        return $this->baseRules() + ['op' => ['required', 'in:assign,remove'], 'agency' => ['nullable', 'uuid', 'required_if:op,assign']];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $client = $this->workspace($args['workspace']);

        if (! $this->links->isPlatformRelationshipOperator((int) $owner->id)) {
            throw new OwnerAppException('forbidden', 'Your administrator role does not have the agency relationship permission.', 403);
        }

        $current = $this->links->findActiveForClientWorkspace((int) $client->id);

        if ($args['op'] === 'remove') {
            if ($current === null) {
                throw new OwnerAppException('refused', 'This account is not managed by an agency.');
            }

            $agency = \App\Models\Workspace::query()->find($current->agency_workspace_id);

            return new ActionPlan(
                title: 'Remove ' . $client->name . ' from ' . $agency?->name,
                lines: [['label' => 'Client account', 'value' => $client->name], ['label' => 'Agency', 'value' => (string) $agency?->name]],
                warnings: ['The agency loses access to this account immediately.'],
                state: ['relationship' => $current->id],
                before: ['agency' => $agency?->uid],
                after: ['agency' => null],
                subjectType: 'workspace',
                subjectRef: $client->uid,
                apply: function () use ($current, $owner, $args): string {
                    $this->links->terminate((int) $owner->id, $current, $args['reason']);

                    return 'Removed from the agency.';
                },
            );
        }

        $agency = $this->workspace($args['agency']);
        ['businesses' => $businesses, 'fingerprint' => $scope] = $this->links->assignmentScope($agency, $client);

        return new ActionPlan(
            title: 'Assign ' . $client->name . ' to ' . $agency->name,
            lines: [
                ['label' => 'Client account', 'value' => $client->name],
                ['label' => 'Agency', 'value' => $agency->name],
                ['label' => 'Businesses', 'value' => collect($businesses)->pluck('name')->implode(', ')],
            ],
            warnings: ['The agency gains access to this account and its data.'],
            state: ['scope' => $scope],
            before: ['agency' => null],
            after: ['agency' => $agency->uid],
            subjectType: 'workspace',
            subjectRef: $client->uid,
            apply: function () use ($owner, $agency, $client, $scope): string {
                $this->links->assignExisting((int) $owner->id, $agency, $client, $scope);

                return 'Assigned to ' . $agency->name . '.';
            },
        );
    }
}
