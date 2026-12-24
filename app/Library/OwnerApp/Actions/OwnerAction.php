<?php

namespace App\Library\OwnerApp\Actions;

use App\Models\User;

/**
 * One owner capability. The same shape as the OwnerAction interface in docs/ai/GROVE-AI-CONTRACT.md §10 (key, rules,
 * preview, fingerprint, execute), so the Grove AI owner registry can call these through a thin adapter once it lands
 * on main; no AI-specific logic lives here.
 */
interface OwnerAction
{
    public function key(): string;

    public function description(): string;

    /** Sensitive actions need a fresh password re-entry (step-up) to execute. */
    public function sensitive(): bool;

    /** @return array<string, mixed> Laravel validation rules; unknown arguments are dropped */
    public function rules(): array;

    /** Reads current state and describes the change. Must not write anything. */
    public function plan(User $owner, array $args): ActionPlan;
}
