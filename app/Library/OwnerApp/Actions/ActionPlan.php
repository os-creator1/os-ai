<?php

namespace App\Library\OwnerApp\Actions;

use Closure;

/**
 * What one action WOULD do, built from current server state. `state` is everything the decision depended on: it is
 * hashed into the preview fingerprint, so if any of it changes before confirmation nothing runs.
 */
final class ActionPlan
{
    /**
     * @param list<array{label: string, value: string}> $lines
     * @param list<string> $warnings
     * @param array<string, mixed> $state
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param Closure(): string $apply performs the change through existing services; returns the result message
     */
    public function __construct(
        public readonly string $title,
        public readonly array $lines,
        public readonly array $warnings,
        public readonly array $state,
        public readonly array $before,
        public readonly array $after,
        public readonly string $subjectType,
        public readonly string $subjectRef,
        public readonly Closure $apply,
    ) {
    }
}
