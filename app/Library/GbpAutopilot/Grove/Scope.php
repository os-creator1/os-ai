<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\GbpAutopilot\Actions\Catalog;
use App\Library\GbpAutopilot\Actions\Clients;
use App\Models\Business;
use App\Models\Workspace;

/**
 * Which businesses this person's request may reach: an agency's current clients, or the workspace's own self-managed
 * businesses. Nothing here comes from the model except a name, which is matched only against that list.
 */
final class Scope
{
    use Clients;

    public function __construct(private readonly AgencySeoContext $context) {}

    /** The managing workspace, or null when this actor manages no Google automation from here. */
    public function manager(AssistantContext $context): ?Workspace
    {
        if (! Catalog::enabled() || $context->viewingAsClient()) {
            return null;
        }
        $workspace = Workspace::query()->find($context->workspace->id);

        return $workspace !== null && $this->context->eligible($workspace) && $this->context->hasAuthority((int) $context->user->id, $workspace)
            ? $workspace : null;
    }

    /** @return list<Business> */
    public function businesses(Workspace $manager): array
    {
        return $this->managedBusinesses($manager);
    }

    /**
     * The one business meant by a name. With no name: the only one there is, else the business being looked at.
     *
     * @throws AssistantMissingInformation
     */
    public function one(AssistantContext $context, Workspace $manager, ?string $name): Business
    {
        $all = $this->businesses($manager);
        $name = mb_strtolower(trim((string) $name));
        if ($name === '') {
            $current = array_values(array_filter($all, fn (Business $b): bool => (int) $b->id === (int) $context->business->id));
            if (count($all) === 1 || $current !== []) {
                return count($all) === 1 ? $all[0] : $current[0];
            }
            throw new AssistantMissingInformation(['Which client do you mean?']);
        }
        $exact = array_values(array_filter($all, fn (Business $b): bool => mb_strtolower((string) $b->name) === $name));
        $found = $exact !== [] ? $exact : array_values(array_filter($all, fn (Business $b): bool => str_contains(mb_strtolower((string) $b->name), $name)));
        if (count($found) !== 1) {
            throw new AssistantMissingInformation([$found === [] ? 'I cannot find that among the businesses you manage. Which one do you mean?'
                : 'More than one business matches. Which one: '.implode(', ', array_slice(array_map(fn (Business $b) => $b->name, $found), 0, 5)).'?']);
        }

        return $found[0];
    }
}
