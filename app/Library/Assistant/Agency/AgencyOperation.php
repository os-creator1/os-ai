<?php

namespace App\Library\Assistant\Agency;

use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;

/**
 * One thing an agency can ask across its clients. Register implementations with the tag self::TAG. A read answers
 * straight away; a write is previewed client by client, approved once and then applied client by client. The caller has
 * already established agency authority and passes only that agency's current clients.
 */
abstract class AgencyOperation
{
    public const TAG = 'assistant.agency_operations';

    abstract public function key(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    public function writes(): bool
    {
        return false;
    }

    /** A second module that must also be switched on, beyond the agency layer itself. */
    public function module(): string
    {
        return 'agency';
    }

    public function available(Workspace $agency): bool
    {
        return true;
    }

    /** @return array<string, mixed> validation rules; `client` (a client Business uid) is added for every operation */
    public function rules(): array
    {
        return [];
    }

    /**
     * Reads only.
     *
     * @param  list<Business>  $clients
     * @param  array<string, mixed>  $args
     * @return array{message: string, clients: list<array<string, mixed>>, columns?: array<string, string>}
     */
    public function read(Workspace $agency, User $actor, array $clients, array $args): array
    {
        throw new \LogicException($this->key() . ' is not a read.');
    }

    /** Writes only: why this client is left out, or null when it is eligible right now. */
    public function ineligible(Workspace $agency, User $actor, Business $business, AgencyClientWorkspaceRelationship $link, array $args): ?string
    {
        return null;
    }

    /**
     * Writes only: what would happen for one eligible client.
     *
     * @return array{line: string, cost_micros: int, state: string} `state` changes when the preview would no longer be true
     */
    public function plan(Workspace $agency, Business $business, AgencyClientWorkspaceRelationship $link, array $args): array
    {
        throw new \LogicException($this->key() . ' is not a write.');
    }

    /** Writes only. @return array{ok: bool, note: string} */
    public function apply(Workspace $agency, User $actor, Business $business, AgencyClientWorkspaceRelationship $link, array $args): array
    {
        throw new \LogicException($this->key() . ' is not a write.');
    }

    /** A line under the preview saying what approval does and does not do. */
    public function effect(): string
    {
        return '';
    }
}
