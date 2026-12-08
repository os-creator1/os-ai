<?php

namespace App\Jobs\Mobile;

use App\Library\Calendar\CalendarLocationResolver;
use App\Library\Mobile\MobileBusinessAccess;
use App\Library\Mobile\MobileRecipients;
use App\Library\Mobile\Push\MobilePushSender;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * "An appointment was booked / moved / cancelled" push for ONE user and ONE occurrence. Re-checks at run time that the user is still active,
 * may use the Calendar of that Business and may reach that Location, so a push can never cross a tenant or Location boundary.
 */
class SendMobileAppointmentPush implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @param 'scheduled'|'rescheduled'|'cancelled' $kind */
    public function __construct(public readonly int $userId, public readonly int $appointmentId, public readonly string $kind, public readonly string $occurrenceKey)
    {
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15];
    }

    public function handle(MobileRecipients $recipients, MobilePushSender $push, MobileBusinessAccess $access, CalendarLocationResolver $locations): void
    {
        $appointment = Appointment::query()->find($this->appointmentId);
        $user = User::query()->find($this->userId);
        $location = $appointment === null ? null : BusinessLocation::query()->find($appointment->business_location_id);
        $business = $location === null ? null : Business::query()->find($location->business_id);
        $workspace = $business?->workspace;

        if ($user === null || ! $user->status || $business === null || $workspace === null || $location === null) {
            return;
        }

        try {
            $allowed = $access->resolve($user, (string) $workspace->uid, (string) $business->uid, MobileBusinessAccess::FEATURE_CALENDAR, null) !== null
                && $locations->resolveForActor($business, (string) $location->uid, (int) $user->id) !== null;
        } catch (\Throwable) {
            return;
        }

        if (! $allowed) {
            return;
        }

        $push->sendAppointment($recipients->pushDevicesFor($user), $this->occurrenceKey . ':' . $user->id, (string) $business->uid, (string) $location->uid, (string) $appointment->uid, $this->kind);
    }
}
