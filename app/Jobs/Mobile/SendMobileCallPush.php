<?php

namespace App\Jobs\Mobile;

use App\Library\Mobile\MobileRecipients;
use App\Library\Mobile\Push\MobilePushSender;
use App\Library\Voice\CallingAuthority;
use App\Models\Business;
use App\Models\BusinessVoiceCall;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * "A call is ringing for you" push for ONE user and ONE call. Re-checks at run time that the call still rings this user (a call that was
 * answered, declined or expired while the job waited must not ring a phone), that the session is live and that the person may still call.
 */
class SendMobileCallPush implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $userId, public readonly int $callId)
    {
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15];
    }

    public function handle(MobileRecipients $recipients, MobilePushSender $push, CallingAuthority $authority): void
    {
        $call = BusinessVoiceCall::query()->find($this->callId);
        $user = User::query()->find($this->userId);
        $business = $call === null ? null : Business::query()->find($call->business_id);

        if ($call === null || $user === null || $business === null || $call->status !== BusinessVoiceCall::STATUS_INITIATED || $call->claimed_leg_id !== null) {
            return;
        }

        if (! $call->legs()->where('user_id', $user->id)->where('status', 'ringing')->exists() || ! $authority->mayCall($user, $business)) {
            return;
        }

        // An agency's own Telnyx account cannot wake the phone for us (the push key lives in THEIR account), so our own push always goes.
        // A phone with a native call address is rung by Telnyx's own VoIP push (CallKit / ConnectionService): a second visible notification would double-ring it.
        $push->sendIncomingCall($recipients->pushDevicesFor($user)->filter(fn ($d) => $call->agency_prospecting_channel_id !== null ? true : ! $this->nativelyReachable($d, $user, $business)), 'call:' . $call->uid, (string) $business->uid, (string) $call->uid);
    }

    /** Telnyx will wake this phone for this call only when it is registered for this Business AND this person has a live credential there. */
    private function nativelyReachable(\App\Models\MobileDevice $device, User $user, Business $business): bool
    {
        return ! empty($device->voip_token) && (string) $device->voip_business_uid === (string) $business->uid
            && \App\Models\BusinessVoiceBrowserCredential::query()->where('business_id', $business->id)->where('user_id', $user->id)
                ->where('agency_prospecting_channel_id', 0)->where('expires_at', '>', now())->exists();
    }
}
