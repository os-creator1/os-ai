<?php

namespace App\Library\GbpAutopilot\Grove;

use App\Library\Assistant\Agency\AgencyOperation;
use App\Library\GbpAutopilot\BulkPrepare;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;

/**
 * One all-client Google preparation for the shared agency assistant. It previews, approves and reports client by client
 * itself; this only answers for one client at a time, through the same BulkPrepare the screen uses. It only queues.
 */
abstract class BulkOperation extends AgencyOperation
{
    protected const OPERATION = '';

    /** Offered only when the assistant has the Google catalogue switched on, like its other Google operations. */
    public function available(Workspace $agency): bool
    {
        $class = (string) config('grove.gbp_catalog');

        return $class !== '' && class_exists($class) && $class::enabled();
    }

    public function writes(): bool
    {
        return true;
    }

    public function key(): string
    {
        return 'agency_google_'.static::OPERATION;
    }

    public function title(): string
    {
        return BulkPrepare::OPERATIONS[static::OPERATION];
    }

    public function effect(): string
    {
        return 'Drafts wait in the approval queue. Nothing is sent to Google.';
    }

    public function ineligible(Workspace $agency, User $actor, Business $business, AgencyClientWorkspaceRelationship $link, array $args): ?string
    {
        $row = $this->preview($actor, $agency, $business, $args);

        return $row['eligible'] ? null : $row['line'];
    }

    public function plan(Workspace $agency, Business $business, AgencyClientWorkspaceRelationship $link, array $args): array
    {
        $owner = User::query()->findOrFail($agency->owner_user_id);
        $line = $this->preview($owner, $agency, $business, $args)['line'];

        return ['line' => $line, 'cost_micros' => 0, 'state' => sha1($line)];
    }

    public function apply(Workspace $agency, User $actor, Business $business, AgencyClientWorkspaceRelationship $link, array $args): array
    {
        $row = app(BulkPrepare::class)->run($actor, $agency, static::OPERATION, [$business->uid], $this->arguments($args))[0]
            ?? ['status' => 'skipped', 'note' => 'No longer your client'];

        return ['ok' => $row['status'] === 'prepared', 'note' => $row['note']];
    }

    /** @return array<string, mixed> */
    protected function arguments(array $args): array
    {
        return [];
    }

    private function preview(User $actor, Workspace $agency, Business $business, array $args): array
    {
        return app(BulkPrepare::class)->preview($actor, $agency, static::OPERATION, [$business->uid], $this->arguments($args))[0]
            ?? ['eligible' => false, 'line' => 'No longer your client'];
    }
}
