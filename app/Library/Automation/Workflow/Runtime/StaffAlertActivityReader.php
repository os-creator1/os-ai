<?php

namespace App\Library\Automation\Workflow\Runtime;

use App\Library\Workspace\WorkspaceManager;
use App\Models\Business;
use App\Models\PlatformDatabaseNotification;
use App\Models\User;
use App\Notifications\WorkflowStaffAlertNotification;
use Illuminate\Support\Collection;

/**
 * The read side of the "Notify your team" In-app channel: the unread staff alerts shown in the top-bar bell.
 *
 * A row is shown only to the user it was written for (the notifiable), and only while that user can STILL reach the
 * business it names (WorkspaceManager, re-derived on every read, never trusted from write time). A removed staff member
 * or a row for a business they cannot reach is omitted entirely. Bounded to the last week and a small scan window.
 */
class StaffAlertActivityReader
{
    private const SCAN_WINDOW = 50;

    private const FRESH_DAYS = 7;

    public function __construct(private readonly WorkspaceManager $workspaces)
    {
    }

    /** @return Collection<int, StaffAlertActivityItem> */
    public function unreadFor(User $user): Collection
    {
        $rows = PlatformDatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->id)
            ->where('type', WorkflowStaffAlertNotification::class)
            ->whereNull('read_at')
            ->where('created_at', '>=', now()->subDays(self::FRESH_DAYS))
            ->latest()
            ->limit(self::SCAN_WINDOW)
            ->get();

        $businesses = [];
        $items = [];

        foreach ($rows as $row) {
            $data = is_array($row->data) ? $row->data : [];
            $businessId = (int) ($data['business_id'] ?? 0);

            if ($businessId <= 0) {
                continue;
            }

            if (! array_key_exists($businessId, $businesses)) {
                $business = Business::query()->with('workspace')->find($businessId);
                $businesses[$businessId] = $business !== null && $business->workspace !== null
                    && $this->workspaces->userCanAccessBusiness((int) $user->id, $business) ? $business : false;
            }

            $business = $businesses[$businessId];

            if ($business === false) {
                continue;
            }

            $items[] = new StaffAlertActivityItem(
                notificationId: (string) $row->id,
                businessName: (string) $business->name,
                message: (string) ($data['message'] ?? ''),
                url: route('customer.workspaces.businesses.contacts.index', [$business->workspace->uid, $business->uid]),
                createdAt: $row->created_at,
            );
        }

        return collect($items);
    }
}
