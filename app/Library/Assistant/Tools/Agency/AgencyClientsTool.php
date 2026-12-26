<?php

namespace App\Library\Assistant\Tools\Agency;

use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Workspace\AgencyClientListReader;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\Workspace;

/**
 * The agency's own linked clients, read-only. Authority is the agency relationship exactly as on the Clients screen; the
 * assistant never acts inside a client's account from here.
 */
final class AgencyClientsTool extends BaseRead
{
    protected const KEY = 'agency_clients';

    protected const TITLE = 'Agency client accounts';

    protected const MODULE = 'agency';

    public function __construct(private readonly AgencyClientListReader $reader, private readonly AgencyClientRelationshipManager $relationships)
    {
    }

    public function available(AssistantContext $context): bool
    {
        return $this->agency($context) !== null;
    }

    public function description(): string
    {
        return "The agency's linked client accounts: name, plan, account status and setup state. args: search (client or business name, optional).";
    }

    public function rules(): array
    {
        return ['search' => ['nullable', 'string', 'max:80']];
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $agency = $this->agency($context);

        if ($agency === null) {
            return ToolResult::unavailable($this->key(), 'Only an agency can see client accounts.');
        }

        $page = $this->reader->page((int) $agency->id, (string) ($args['search'] ?? ''), '', 1, 25);
        $clients = collect($page->items())->map(fn (array $row): array => [
            'name' => (string) $row['workspace_name'],
            'business' => $row['business_name'],
            'plan' => $row['plan_name'] ?? null,
            'account' => $row['account']['label'] ?? null,
        ])->all();

        return new ToolResult(
            $this->key(),
            ['total_clients' => $page->total(), 'shown' => count($clients), 'clients' => $clients],
            [['label' => 'Client accounts', 'value' => (string) $page->total()]],
            \Illuminate\Support\Facades\Route::has('customer.workspaces.clients.index') ? [['label' => 'Open clients', 'url' => route('customer.workspaces.clients.index', [$agency->uid])]] : [],
            ['Changing something inside a client account is not available from here.'],
            blocks: Blocks::list(Blocks::table(['Client', 'Business', 'Plan', 'Account'], array_map(fn (array $c): array => [$c['name'], $c['business'], $c['plan'], $c['account']], $clients), 'Clients')),
        );
    }

    private function agency(AssistantContext $context): ?Workspace
    {
        $workspace = Workspace::query()->find($context->workspace->id);

        if ($workspace === null || ! $this->relationships->actorHasAgencyAuthority((int) $context->user->id, $workspace)) {
            return null;
        }

        try {
            $this->relationships->assertAgencyWorkspaceHasManagementEligibility($workspace);
        } catch (\App\Exceptions\Workspace\AgencyWorkspaceNotEligibleException) {
            return null;
        }

        return $workspace;
    }
}
