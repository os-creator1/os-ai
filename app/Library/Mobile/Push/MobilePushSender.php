<?php

namespace App\Library\Mobile\Push;

use App\Models\MobileDevice;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Delivers ONE privacy-safe "new message" push to a user's devices.
 *
 * PRIVACY: the payload is fixed, generic text plus two opaque uids used only for navigation. No message body, name,
 * number or Business name is ever included; the phone re-fetches through the authorized API after the tap.
 *
 * DUPLICATES: each (device, dedupe_key) is claimed by inserting into mobile_push_deliveries BEFORE the provider call
 * (UNIQUE key). A replay/retry of the same occurrence loses that insert and sends nothing. A transport failure releases
 * the claim so the queue's own retry can try again; a provider answer (even an error) keeps it.
 *
 * TOKEN HYGIENE: malformed tokens and the provider's DeviceNotRegistered are cleared from the device row so they are
 * never used again.
 */
final class MobilePushSender
{
    public const TITLE = 'MotionGrove';
    public const BODY = 'New message received.';

    public function __construct(private readonly MobilePushTransport $transport)
    {
    }

    /**
     * @param  iterable<MobileDevice>  $devices
     * @return int number of pushes handed to the provider
     */
    public function sendNewMessage(iterable $devices, string $dedupeKey, string $businessUid, string $conversationUid): int
    {
        if (! (bool) config('mobile.push.enabled')) {
            return 0;
        }

        $claimed = [];
        $messages = [];

        foreach ($devices as $device) {
            $token = (string) $device->push_token;

            if (! self::validToken($token)) {
                $this->clearToken($device);

                continue;
            }

            try {
                $row = DB::table('mobile_push_deliveries')->insertGetId([
                    'mobile_device_id' => $device->id, 'dedupe_key' => $dedupeKey, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                continue; // already sent (or in flight) for this occurrence
            }

            $claimed[] = [$device, $row];
            $messages[] = [
                'to' => $token,
                'title' => self::TITLE,
                'body' => self::BODY,
                'sound' => 'default',
                'priority' => 'high',
                'channelId' => 'default',
                'data' => ['v' => 1, 't' => 'message', 'b' => $businessUid, 'c' => $conversationUid],
            ];
        }

        if ($messages === []) {
            return 0;
        }

        try {
            $tickets = $this->transport->send($messages);
        } catch (\Throwable $e) {
            // Nothing is known to have been accepted: release the claims so a queue retry can send.
            DB::table('mobile_push_deliveries')->whereIn('id', array_column($claimed, 1))->delete();
            Log::warning('mobile_push_transport_failed', ['exception' => $e::class]);

            throw $e;
        }

        foreach ($claimed as $i => [$device, $rowId]) {
            $ticket = $tickets[$i] ?? ['status' => 'error', 'error' => 'missing_ticket'];
            DB::table('mobile_push_deliveries')->where('id', $rowId)->update(['status' => $ticket['status'] === 'ok' ? 'sent' : 'error', 'updated_at' => now()]);

            if (($ticket['error'] ?? null) === 'DeviceNotRegistered') {
                $this->clearToken($device);
            }
        }

        return count($messages);
    }

    /**
     * An appointment was booked, moved or cancelled for the person this phone belongs to. Privacy-safe like every push: a fixed generic
     * line (no contact name, time, service or Business name); the phone opens the appointment and fetches the details through the
     * authorized API. One push per (device, occurrence).
     *
     * @param  iterable<MobileDevice>  $devices
     * @param  'scheduled'|'rescheduled'|'cancelled'  $kind
     */
    public function sendAppointment(iterable $devices, string $dedupeKey, string $businessUid, string $locationUid, string $appointmentUid, string $kind): int
    {
        if (! (bool) config('mobile.push.enabled')) {
            return 0;
        }

        $body = match ($kind) {
            'rescheduled' => 'An appointment was rescheduled.',
            'cancelled' => 'An appointment was cancelled.',
            default => 'New appointment booked.',
        };

        $claimed = [];
        $messages = [];

        foreach ($devices as $device) {
            $token = (string) $device->push_token;

            if (! self::validToken($token)) {
                $this->clearToken($device);

                continue;
            }

            try {
                $row = DB::table('mobile_push_deliveries')->insertGetId([
                    'mobile_device_id' => $device->id, 'dedupe_key' => $dedupeKey, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            $claimed[] = [$device, $row];
            $messages[] = [
                'to' => $token, 'title' => self::TITLE, 'body' => $body, 'sound' => 'default', 'priority' => 'high', 'channelId' => 'default',
                'data' => ['v' => 1, 't' => 'appointment', 'b' => $businessUid, 'c' => $appointmentUid, 'l' => $locationUid],
            ];
        }

        if ($messages === []) {
            return 0;
        }

        try {
            $tickets = $this->transport->send($messages);
        } catch (\Throwable $e) {
            DB::table('mobile_push_deliveries')->whereIn('id', array_column($claimed, 1))->delete();
            Log::warning('mobile_push_transport_failed', ['exception' => $e::class]);

            throw $e;
        }

        foreach ($claimed as $i => [$device, $rowId]) {
            $ticket = $tickets[$i] ?? ['status' => 'error', 'error' => 'missing_ticket'];
            DB::table('mobile_push_deliveries')->where('id', $rowId)->update(['status' => $ticket['status'] === 'ok' ? 'sent' : 'error', 'updated_at' => now()]);

            if (($ticket['error'] ?? null) === 'DeviceNotRegistered') {
                $this->clearToken($device);
            }
        }

        return count($messages);
    }

    /**
     * Local SEO "After every event": an event just finished, and the owner can add the venue and a few photos. Privacy-safe like
     * every push: a fixed generic line (no client name, venue or date); the phone opens the follow-up and fetches the details
     * through the authorized API. One push per (device, follow-up).
     *
     * @param  iterable<MobileDevice>  $devices
     */
    public function sendEventFollowUp(iterable $devices, string $dedupeKey, string $businessUid, string $followUpUid): int
    {
        if (! (bool) config('mobile.push.enabled') || ! (bool) config('mobile.push.event_followups')) {
            return 0;
        }

        $claimed = [];
        $messages = [];

        foreach ($devices as $device) {
            $token = (string) $device->push_token;

            if (! self::validToken($token)) {
                $this->clearToken($device);

                continue;
            }

            try {
                $row = DB::table('mobile_push_deliveries')->insertGetId([
                    'mobile_device_id' => $device->id, 'dedupe_key' => $dedupeKey, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            $claimed[] = [$device, $row];
            $messages[] = [
                'to' => $token, 'title' => self::TITLE, 'body' => 'An event just finished. Add the venue and a few photos.', 'sound' => 'default', 'priority' => 'default', 'channelId' => 'default',
                'data' => ['v' => 1, 't' => 'event_followup', 'b' => $businessUid, 'c' => $followUpUid],
            ];
        }

        if ($messages === []) {
            return 0;
        }

        try {
            $tickets = $this->transport->send($messages);
        } catch (\Throwable $e) {
            DB::table('mobile_push_deliveries')->whereIn('id', array_column($claimed, 1))->delete();
            Log::warning('mobile_push_transport_failed', ['exception' => $e::class]);

            throw $e;
        }

        foreach ($claimed as $i => [$device, $rowId]) {
            $ticket = $tickets[$i] ?? ['status' => 'error', 'error' => 'missing_ticket'];
            DB::table('mobile_push_deliveries')->where('id', $rowId)->update(['status' => $ticket['status'] === 'ok' ? 'sent' : 'error', 'updated_at' => now()]);

            if (($ticket['error'] ?? null) === 'DeviceNotRegistered') {
                $this->clearToken($device);
            }
        }

        return count($messages);
    }

    /**
     * A ringing call. Privacy-safe by construction: a generic title/body (no caller name, number or inquiry text) is all a lock screen can show;
     * the phone fetches the real details from the API after the person opens it. Short-lived (30 s) and one push per (device, call).
     *
     * @param  iterable<MobileDevice>  $devices
     */
    public function sendIncomingCall(iterable $devices, string $dedupeKey, string $businessUid, string $callUid, string $type = 'call'): int
    {
        if (! (bool) config('mobile.push.enabled')) {
            return 0;
        }

        $claimed = [];
        $messages = [];

        foreach ($devices as $device) {
            $token = (string) $device->push_token;

            if (! self::validToken($token)) {
                $this->clearToken($device);

                continue;
            }

            try {
                $row = DB::table('mobile_push_deliveries')->insertGetId([
                    'mobile_device_id' => $device->id, 'dedupe_key' => $dedupeKey, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            $claimed[] = [$device, $row];
            $messages[] = [
                'to' => $token, 'title' => self::TITLE, 'body' => $type === 'call_invite' ? 'Call request' : 'Incoming call', 'sound' => 'default', 'priority' => 'high', 'ttl' => $type === 'call_invite' ? 60 : 30,
                'channelId' => 'calls', 'data' => ['v' => 1, 't' => $type, 'b' => $businessUid, 'c' => $callUid],
            ];
        }

        if ($messages === []) {
            return 0;
        }

        try {
            $tickets = $this->transport->send($messages);
        } catch (\Throwable $e) {
            DB::table('mobile_push_deliveries')->whereIn('id', array_column($claimed, 1))->delete();
            Log::warning('mobile_push_transport_failed', ['exception' => $e::class]);

            throw $e;
        }

        foreach ($claimed as $i => [$device, $rowId]) {
            $ticket = $tickets[$i] ?? ['status' => 'error', 'error' => 'missing_ticket'];
            DB::table('mobile_push_deliveries')->where('id', $rowId)->update(['status' => $ticket['status'] === 'ok' ? 'sent' : 'error', 'updated_at' => now()]);

            if (($ticket['error'] ?? null) === 'DeviceNotRegistered') {
                $this->clearToken($device);
            }
        }

        return count($messages);
    }

    /**
     * A platform announcement written by MotionGrove, so unlike every other push it carries its own title and text
     * (never customer data). One push per (device, dedupe key); it is dropped by the provider after `ttl` seconds.
     *
     * @param  iterable<MobileDevice>  $devices
     * @return int number of pushes the provider accepted
     */
    public function sendAnnouncement(iterable $devices, string $dedupeKey, string $title, string $body, string $announcementUid, ?int $ttl = null): int
    {
        if (! (bool) config('mobile.push.enabled')) {
            return 0;
        }

        $claimed = [];
        $messages = [];

        foreach ($devices as $device) {
            $token = (string) $device->push_token;

            if (! self::validToken($token)) {
                $this->clearToken($device);

                continue;
            }

            try {
                $row = DB::table('mobile_push_deliveries')->insertGetId([
                    'mobile_device_id' => $device->id, 'dedupe_key' => $dedupeKey, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            $claimed[] = [$device, $row];
            $messages[] = [
                'to' => $token, 'title' => mb_substr($title, 0, 100), 'body' => mb_substr($body, 0, 240), 'sound' => 'default', 'priority' => 'default', 'channelId' => 'default',
                'data' => ['v' => 1, 't' => 'announcement', 'c' => $announcementUid],
            ] + ($ttl === null ? [] : ['ttl' => max(0, $ttl)]);
        }

        if ($messages === []) {
            return 0;
        }

        try {
            $tickets = $this->transport->send($messages);
        } catch (\Throwable $e) {
            DB::table('mobile_push_deliveries')->whereIn('id', array_column($claimed, 1))->delete();
            Log::warning('mobile_push_transport_failed', ['exception' => $e::class]);

            throw $e;
        }

        $accepted = 0;

        foreach ($claimed as $i => [$device, $rowId]) {
            $ticket = $tickets[$i] ?? ['status' => 'error', 'error' => 'missing_ticket'];
            DB::table('mobile_push_deliveries')->where('id', $rowId)->update(['status' => $ticket['status'] === 'ok' ? 'sent' : 'error', 'updated_at' => now()]);
            $accepted += $ticket['status'] === 'ok' ? 1 : 0;

            if (($ticket['error'] ?? null) === 'DeviceNotRegistered') {
                $this->clearToken($device);
            }
        }

        return $accepted;
    }

    public static function validToken(string $token): bool
    {
        return (bool) preg_match('/^(Exponent|Expo)PushToken\[[A-Za-z0-9_\-]{10,}\]$/', $token);
    }

    private function clearToken(MobileDevice $device): void
    {
        $device->forceFill(['push_provider' => null, 'push_token' => null, 'push_token_hash' => null])->save();
    }
}
