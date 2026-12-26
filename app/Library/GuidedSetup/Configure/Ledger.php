<?php

namespace App\Library\GuidedSetup\Configure;

use App\Models\Business;
use App\Models\GuidedSetupArtifact;
use App\Models\GuidedSetupSession;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Remembers what setup created for a Business, so running it again never makes a second copy and never touches
 * the first one, even if the owner has since renamed, edited or deleted it.
 */
final class Ledger
{
    public function has(Business $business, string $type, string $key): bool
    {
        return GuidedSetupArtifact::query()->where('business_id', $business->id)->where('artifact_type', $type)->where('artifact_key', mb_substr($key, 0, 96))->exists();
    }

    public function record(Business $business, GuidedSetupSession $session, string $type, string $key, ?Model $record = null): void
    {
        GuidedSetupArtifact::query()->firstOrCreate(
            ['business_id' => $business->id, 'artifact_type' => $type, 'artifact_key' => mb_substr($key, 0, 96)],
            ['session_id' => $session->id, 'record_id' => $record?->getKey(), 'record_uid' => $record?->uid ?? null],
        );
    }

    /**
     * Create once. $existing finds a record the owner already has under the same name; that record is adopted
     * untouched.
     *
     * @return bool true when something new was created
     */
    public function once(Business $business, GuidedSetupSession $session, string $type, string $key, Closure $existing, Closure $create): bool
    {
        if ($this->has($business, $type, $key)) {
            return false;
        }

        $record = $existing();

        if ($record !== null) {
            $this->record($business, $session, $type, $key, $record instanceof Model ? $record : null);

            return false;
        }

        // Together or not at all: a record without its ledger row could be created again.
        DB::transaction(function () use ($business, $session, $type, $key, $create): void {
            $record = $create();
            $this->record($business, $session, $type, $key, $record instanceof Model ? $record : null);
        });

        return true;
    }

    public function recordId(Business $business, string $type, string $key): ?int
    {
        $id = GuidedSetupArtifact::query()->where('business_id', $business->id)->where('artifact_type', $type)->where('artifact_key', $key)->value('record_id');

        return $id === null ? null : (int) $id;
    }
}
