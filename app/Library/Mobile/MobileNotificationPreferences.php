<?php

namespace App\Library\Mobile;

use App\Models\ChatBox;
use Illuminate\Support\Facades\DB;

/**
 * Per person, per Business push preferences (design "Notification preferences"). A missing row is the DEFAULT, so nobody's
 * existing behaviour changes: everything is on except `only_assigned`. Consulted by the push path (never by live events, which are
 * content-free and drive the screens). Keys are a closed list; unknown keys are ignored on write.
 */
final class MobileNotificationPreferences
{
    /** @var array<string, bool> key => default */
    public const DEFAULTS = [
        'new_messages' => true,
        'only_assigned' => false,
        'automation_activity' => true,
        'failures' => true,
        'new_bookings' => true,
        'payments' => true,
        'new_leads' => true,
    ];

    /** @return array<string, bool> */
    public function for(int $userId, int $businessId): array
    {
        $stored = DB::table('mobile_notification_preferences')->where('user_id', $userId)->where('business_id', $businessId)->pluck('enabled', 'pref_key')->all();
        $out = [];

        foreach (self::DEFAULTS as $key => $default) {
            $out[$key] = array_key_exists($key, $stored) ? (bool) $stored[$key] : $default;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, bool>
     */
    public function update(int $userId, int $businessId, array $changes): array
    {
        foreach ($changes as $key => $value) {
            if (! array_key_exists($key, self::DEFAULTS) || ! is_bool($value)) {
                continue;
            }

            DB::table('mobile_notification_preferences')->updateOrInsert(
                ['user_id' => $userId, 'business_id' => $businessId, 'pref_key' => $key],
                ['enabled' => $value, 'updated_at' => now(), 'created_at' => now()],
            );
        }

        return $this->for($userId, $businessId);
    }

    /** Should this person's phone be pushed about a new inbound message on this conversation? */
    public function allowsMessagePush(int $userId, ChatBox $box): bool
    {
        $prefs = $this->for($userId, (int) $box->business_id);

        if (! $prefs['new_messages']) {
            return false;
        }

        // "Skip chats assigned to teammates": an unassigned chat, or one assigned to me, still comes through.
        return ! ($prefs['only_assigned'] && $box->assigned_user_id !== null && (int) $box->assigned_user_id !== $userId);
    }
}
