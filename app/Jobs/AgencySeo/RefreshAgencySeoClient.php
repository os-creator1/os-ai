<?php

namespace App\Jobs\AgencySeo;

use App\Library\AgencySeo\ClientRefresher;
use App\Models\AgencySeoClientSetting;
use App\Models\Business;
use App\Models\Workspace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One client's refresh. A failure is recorded on that client and never stops the others. */
final class RefreshAgencySeoClient implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 110;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $agencyWorkspaceId, public readonly int $businessId)
    {
        $this->onQueue('automation');
    }

    public function uniqueId(): string
    {
        return $this->agencyWorkspaceId.':'.$this->businessId;
    }

    public function handle(ClientRefresher $refresher): void
    {
        $agency = Workspace::query()->find($this->agencyWorkspaceId);
        $business = Business::query()->find($this->businessId);
        if ($agency === null || $business === null) {
            return;
        }

        try {
            $refresher->refresh($agency, $business);
        } catch (Throwable $e) {
            Log::warning('Agency SEO refresh failed for one client.', ['business_id' => $this->businessId, 'exception' => $e::class, 'message' => $e->getMessage()]);
            AgencySeoClientSetting::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
                ->update(['last_error' => 'The last audit failed. It will be tried again.', 'next_run_at' => now()->addHours(6)]);
        }
    }
}
