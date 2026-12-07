<?php

namespace App\Jobs\Automation\Calling;

use App\Library\Automation\Calling\AutomationCallCoordinator;
use App\Library\Mobile\MobileRecipients;
use App\Library\Mobile\Push\MobilePushSender;
use App\Models\AutomationCallAttempt;
use App\Models\Business;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * The privacy-safe "someone wants you to take a call" push (no lead name or number in it). Re-checks at run time that the invitation is
 * still open and the person may still be reached; a push that arrives late never rings for a closed invitation. A push is only a
 * doorbell: it dials nobody — only the explicit accept in the app can.
 */
class SendAutomationCallInvitePush implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $attemptId)
    {
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [3, 10];
    }

    public function handle(MobileRecipients $recipients, MobilePushSender $push, AutomationCallCoordinator $coordinator): void
    {
        $attempt = AutomationCallAttempt::query()->find($this->attemptId);

        if ($attempt === null || $attempt->status !== AutomationCallAttempt::RINGING_STAFF || $attempt->expires_at->isPast()) {
            return;
        }

        $user = User::query()->find($attempt->staff_user_id);
        $business = Business::query()->find($attempt->business_id);

        if ($user === null || $business === null || ! $recipients->mayReceive($user, $business)) {
            return;
        }

        $sent = $push->sendIncomingCall($recipients->pushDevicesFor($user), 'acall:' . $attempt->uid, (string) $business->uid, (string) $attempt->uid, 'call_invite');

        if ($sent === 0 && $recipients->pushDevicesFor($user)->isEmpty()) {
            $coordinator->finish($attempt, AutomationCallAttempt::STAFF_UNAVAILABLE, 'no_mobile_device');
        }
    }
}
