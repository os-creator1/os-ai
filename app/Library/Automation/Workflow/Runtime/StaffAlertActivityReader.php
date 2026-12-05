<?php

namespace App\Library\Automation\Workflow\Runtime;

use App\Library\Workspace\LocationAccessGuard;
use App\Library\Workspace\WorkspaceManager;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\PlatformDatabaseNotification;
use App\Models\User;
use App\Notifications\WorkflowStaffAlertNotification;
use Illuminate\Support\Collection;

/**
 * The read side of the "Notify your team" In-app channel: the bell preview AND the full alert page.
 *
 * ONE authorization for both. A row is shown only to the user it was written for, only while that user can STILL reach
 * the business it names (WorkspaceManager) and, for an alert raised by a location-pinned workflow, the exact location it
 * names (LocationAccessGuard) — both re-derived on every read, never trusted from write time. An alert with no location
 * (a business-wide workflow) needs business access only. Anything that fails is omitted entirely: no preview, no count,
 * and find() returns null so the saved link reveals nothing.
 */
class StaffAlertActivityReader
{
    private const SCAN_WINDOW = 50;

    private const FRESH_DAYS = 7;

    public function __construct(
        private readonly WorkspaceManager $workspaces,
        private readonly LocationAccessGuard $locations,
    ) {
    }

    /** @return Collection<int, StaffAlertActivityItem> */
    public function unreadFor(User $user): Collection
    {
        $rows = $this->query($user)
            ->whereNull('read_at')
            ->where('created_at', '>=', now()->subDays(self::FRESH_DAYS))
            ->latest()
            ->limit(self::SCAN_WINDOW)
            ->get();

        return $rows->map(fn ($row) => $this->authorize($user, $row))->filter()->values();
    }

    /** The one alert, complete, if it is the user's own and they are still authorized to see it. */
    public function find(User $user, string $notificationId, ?Business $inBusiness = null): ?StaffAlertActivityItem
    {
        $row = $this->query($user)->where('id', $notificationId)->first();
        $item = $row === null ? null : $this->authorize($user, $row);

        return $item !== null && ($inBusiness === null || $item->businessId === (int) $inBusiness->id) ? $item : null;
    }

    public function markRead(User $user, string $notificationId): void
    {
        $this->query($user)->where('id', $notificationId)->whereNull('read_at')->update(['read_at' => now()]);
    }

    private function query(User $user)
    {
        return PlatformDatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->id)
            ->where('type', WorkflowStaffAlertNotification::class);
    }

    private function authorize(User $user, PlatformDatabaseNotification $row): ?StaffAlertActivityItem
    {
        $data = is_array($row->data) ? $row->data : [];
        $businessId = (int) ($data['business_id'] ?? 0);

        if ($businessId <= 0) {
            return null;
        }

        $business = Business::query()->with('workspace')->find($businessId);

        if ($business === null || $business->workspace === null || ! $this->workspaces->userCanAccessBusiness((int) $user->id, $business)) {
            return null;
        }

        $locationId = (int) ($data['business_location_id'] ?? 0);

        if ($locationId > 0) {
            $location = BusinessLocation::query()->where('business_id', $businessId)->find($locationId);

            if ($location === null || ! $this->locations->userCanAccessLocation((int) $user->id, $location)) {
                return null;
            }
        }

        return new StaffAlertActivityItem(
            notificationId: (string) $row->id,
            businessName: (string) $business->name,
            message: (string) ($data['message'] ?? ''),
            url: route('customer.workspaces.businesses.staff-alerts.show', [$business->workspace->uid, $business->uid, $row->id]),
            createdAt: $row->created_at,
            businessId: $businessId,
        );
    }
}
