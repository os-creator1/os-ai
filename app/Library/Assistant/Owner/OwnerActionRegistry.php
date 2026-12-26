<?php

namespace App\Library\Assistant\Owner;

final class OwnerActionRegistry
{
    /** @var array<string, OwnerAction> */
    private array $actions = [];

    /** @param iterable<OwnerAction> $actions */
    public function __construct(iterable $actions)
    {
        foreach ($actions as $action) {
            $key = $action->key();

            if (! str_starts_with($key, 'owner_') || strlen($key) > 64 || isset($this->actions[$key])) {
                throw new \LogicException('Invalid or duplicate owner action key: ' . $key);
            }

            $this->actions[$key] = $action;
        }
    }

    public function get(string $key): ?OwnerAction
    {
        return $this->actions[$key] ?? null;
    }

    /** @return array<string, OwnerAction> */
    public function all(): array
    {
        return $this->actions;
    }
}
