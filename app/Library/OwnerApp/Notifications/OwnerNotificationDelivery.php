<?php

namespace App\Library\OwnerApp\Notifications;

use App\Library\Mobile\Push\MobilePushSender;
use App\Library\Mobile\Push\MobilePushTransport;
use App\Library\OwnerApp\Auth\OwnerSessions;
use App\Models\OwnerApp\OwnerDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends what is waiting to the phones that may still use the app. A lock screen only ever shows a fixed phrase for the
 * kind of event: no names, amounts or domains. Each notification is claimed before the provider call, so it is sent at
 * most once; several waiting together (after quiet hours) become one summary.
 */
class OwnerNotificationDelivery
{
    private const FRESH_HOURS = 24;

    public function __construct(
        private readonly MobilePushTransport $transport,
        private readonly OwnerSessions $sessions,
        private readonly OwnerNotificationSettings $settings,
    ) {
    }

    /** @return int notifications handed to the provider */
    public function run(): int
    {
        if (! config('owner.push_enabled') || ! config('mobile.push.enabled') || $this->settings->quiet()) {
            return 0;
        }

        // Too old to be worth a buzz; still readable in the app.
        DB::table('owner_notifications')->where('push_status', 'pending')->where('created_at', '<', now()->subHours(self::FRESH_HOURS))
            ->update(['push_status' => 'off']);

        $devices = OwnerDevice::query()->whereNotNull('push_token')->whereNull('revoked_at')->with('user')->get()
            ->filter(fn (OwnerDevice $d) => $d->user !== null && $this->sessions->usable($d) && MobilePushSender::validToken((string) $d->push_token))->values();

        if ($devices->isEmpty()) {
            return 0;
        }

        $enabled = $this->settings->get()['types'];
        $claimed = [];

        foreach (DB::table('owner_notifications')->where('push_status', 'pending')->orderBy('id')->limit(50)->get() as $n) {
            $status = ($enabled[$n->type] ?? false) ? 'sent' : 'off';

            if (DB::table('owner_notifications')->where('id', $n->id)->where('push_status', 'pending')->update(['push_status' => $status]) === 1 && $status === 'sent') {
                $claimed[] = $n;
            }
        }

        if ($claimed === []) {
            return 0;
        }

        $single = count($claimed) === 1;
        $messages = $devices->map(fn (OwnerDevice $d) => [
            'to' => (string) $d->push_token,
            'title' => 'MotionGrove Owner',
            'body' => $single ? OwnerNotificationSettings::TYPES[$claimed[0]->type][1] : count($claimed) . ' things need a look',
            'sound' => 'default', 'priority' => 'high', 'channelId' => 'default',
            'data' => ['v' => 1, 't' => 'owner'],
        ])->all();

        try {
            $tickets = $this->transport->send($messages);
        } catch (Throwable $e) {
            // Nothing is known to have been accepted: try again on the next run.
            DB::table('owner_notifications')->whereIn('id', array_column($claimed, 'id'))->update(['push_status' => 'pending']);
            Log::warning('owner_push_transport_failed', ['exception' => $e::class]);

            return 0;
        }

        foreach ($devices as $i => $device) {
            if (($tickets[$i]['error'] ?? null) === 'DeviceNotRegistered') {
                $device->forceFill(['push_token' => null])->save();
            }
        }

        if (collect($tickets)->where('status', 'ok')->isEmpty()) {
            DB::table('owner_notifications')->whereIn('id', array_column($claimed, 'id'))->update(['push_status' => 'failed']);

            return 0;
        }

        return count($claimed);
    }
}
