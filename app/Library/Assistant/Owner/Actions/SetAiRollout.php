<?php

namespace App\Library\Assistant\Owner\Actions;

use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\Owner\OwnerAction;
use App\Library\Assistant\Rollout\Rollout;
use App\Models\User;
use App\Models\Workspace;

/**
 * The reference owner action, and the owner's control of the AI rollout: switch a module of assistant tools on or off
 * for one account or a share of accounts, or stop every assistant action at once.
 */
final class SetAiRollout implements OwnerAction, \App\Library\Assistant\Owner\RequiresStepUp
{
    public function __construct(private readonly Rollout $rollout)
    {
    }

    /** Stopping is always quick; widening what the AI may do needs a fresh proof of who is asking. */
    public function requiresStepUp(array $params): bool
    {
        return (bool) ($params['enabled'] ?? false);
    }

    public function key(): string
    {
        return 'owner_set_ai_rollout';
    }

    public function description(): string
    {
        return 'Switch assistant tools on or off. args: module (' . implode(', ', Rollout::MODULES) . ', or * for the emergency stop), enabled (true/false), percentage (0-100, when for everyone), workspace (account uid, omit for everyone).';
    }

    public function rules(): array
    {
        return [
            'module' => ['required', 'string', 'in:*,' . implode(',', Rollout::MODULES)],
            'enabled' => ['required', 'boolean'],
            'percentage' => ['nullable', 'integer', 'min:0', 'max:100'],
            'workspace' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function preview(User $actor, array $args): array
    {
        $workspace = null;

        if (($args['workspace'] ?? null) !== null) {
            $workspace = Workspace::query()->where('uid', $args['workspace'])->first()
                ?? throw new AssistantActionRefused('not_found', 'No account has that id.');
        }

        $stop = $args['module'] === Rollout::ALL;

        if ($stop && $workspace !== null) {
            throw new AssistantActionRefused('refused', 'The emergency stop applies to everyone.');
        }

        $enabled = filter_var($args['enabled'], FILTER_VALIDATE_BOOLEAN);
        $resolved = [
            'module' => $args['module'],
            'enabled' => $enabled,
            'percentage' => $workspace === null ? (int) ($args['percentage'] ?? 100) : 100,
            'workspace_id' => (int) ($workspace?->id ?? 0),
        ];

        return [
            'title' => $stop ? ($enabled ? 'Lift the AI emergency stop' : 'Stop all AI actions') : (($enabled ? 'Switch on ' : 'Switch off ') . $args['module'] . ' AI tools'),
            'lines' => [
                ['label' => 'Applies to', 'value' => $workspace?->name ?? 'Every account'],
                ['label' => 'Share of accounts', 'value' => $resolved['percentage'] . '%'],
            ],
            'effects' => [$stop && ! $enabled ? 'No assistant action can run, including ones already previewed.' : 'Takes effect immediately.'],
            'resolved' => $resolved,
        ];
    }

    public function fingerprint(User $actor, array $resolved): string
    {
        $current = array_values(array_filter($this->rollout->all(), fn (object $r): bool => $r->module === $resolved['module'] && (int) $r->workspace_id === $resolved['workspace_id']));

        return hash('sha256', json_encode($current === [] ? null : [(bool) $current[0]->enabled, (int) $current[0]->percentage]));
    }

    public function execute(User $actor, array $resolved): array
    {
        if ($resolved['module'] === Rollout::ALL && $resolved['enabled']) {
            $this->rollout->forget(Rollout::ALL, 0);
        } else {
            $this->rollout->set($resolved['module'], $resolved['workspace_id'], $resolved['enabled'], $resolved['percentage'], (int) $actor->id);
        }

        return ['message' => 'Saved.'];
    }
}
