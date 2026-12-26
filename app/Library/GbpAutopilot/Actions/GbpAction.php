<?php

namespace App\Library\GbpAutopilot\Actions;

use App\Models\User;
use App\Models\Workspace;

/**
 * The narrow interface the shared action registry (the Grove AI engine) is expected to call. An action reads, or
 * prepares items for the existing approval queue. None of them approves, sends or spends anything: a person still does
 * that on the approval screen. See docs/seo/GBP-AUTOPILOT.md, "AI actions".
 */
interface GbpAction
{
    public function name(): string;

    public function description(): string;

    /** @return array<string, mixed> JSON schema of the arguments */
    public function parameters(): array;

    /** True when running it adds items to the approval queue, so the caller should confirm first. */
    public function prepares(): bool;

    /**
     * The caller has already been checked by Catalog::run: the agency is theirs and the action is enabled.
     *
     * @param  array<string, mixed>  $arguments  untrusted: validated here
     * @return array{message: string, clients?: list<array<string, mixed>>}
     */
    public function run(User $actor, Workspace $agency, array $arguments): array;
}
