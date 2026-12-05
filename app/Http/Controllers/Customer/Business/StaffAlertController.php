<?php

namespace App\Http\Controllers\Customer\Business;

use App\Http\Controllers\Customer\CustomerBaseController;
use App\Library\Automation\Workflow\Runtime\StaffAlertActivityReader;
use App\Repositories\Contracts\WorkspaceRepository;
use App\Models\Business;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;

/**
 * The complete "Notify your team" in-app alert. Resolved through StaffAlertActivityReader — the same authorization as the
 * bell preview (own notification, current business access, current location access) — and a 404 for anything else, so a
 * saved link reveals nothing to someone who is no longer allowed to see the alert.
 */
class StaffAlertController extends CustomerBaseController
{
    public function __construct(
        private readonly WorkspaceRepository $workspaces,
        private readonly StaffAlertActivityReader $alerts,
    ) {
    }

    public function show(string $workspaceUid, string $businessUid, string $alertId): View
    {
        $workspace = $this->workspaces->findByUid($workspaceUid);
        $business = $workspace === null ? null : Business::query()->where('workspace_id', $workspace->id)->where('uid', $businessUid)->first();
        $user = Auth::user();
        $alert = $business === null ? null : $this->alerts->find($user, $alertId, $business);

        abort_if($alert === null, 404);

        $this->alerts->markRead($user, $alertId);

        return view('customer.business.staff-alerts.show', ['alert' => $alert]);
    }
}
