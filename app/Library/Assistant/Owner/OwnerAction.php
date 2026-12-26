<?php

namespace App\Library\Assistant\Owner;

use App\Models\User;

/**
 * A platform-owner operation. It lives in its own registry that customer conversations never see. Implementations
 * call existing platform-owner services and keep those services' own authority checks.
 */
interface OwnerAction
{
    public const TAG = 'assistant.owner_actions';

    /** Must start with "owner_", at most 64 characters. */
    public function key(): string;

    public function description(): string;

    /** @return array<string, mixed> Laravel rules; unknown keys are dropped */
    public function rules(): array;

    /**
     * @param  array<string, mixed>  $args
     * @return array{title: string, lines: array<int, array{label: string, value: string}>, effects: array<int, string>, resolved: array<string, mixed>}
     */
    public function preview(User $actor, array $args): array;

    /** @param array<string, mixed> $resolved  a hash of the live facts the preview depended on */
    public function fingerprint(User $actor, array $resolved): string;

    /**
     * @param  array<string, mixed>  $resolved
     * @return array{message: string, details?: array<string, mixed>}
     */
    public function execute(User $actor, array $resolved): array;
}
