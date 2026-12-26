<?php

namespace App\Library\OwnerApp\Auth;

use App\Library\OwnerApp\OwnerAppException;
use App\Library\PlatformOwner\PlatformAdminAuditLog;
use App\Models\OwnerApp\OwnerDevice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Device enrollment and short-lived sessions for the Owner app.
 *
 * Deliberately NOT Sanctum: these tokens live only in owner_app_devices, so a customer, mobile or API token can never
 * authenticate here, and an owner token can never authenticate anywhere else. Only SHA-256 hashes are stored.
 *
 * Enrolling a device needs BOTH the account password and a one-time code printed on the server console.
 */
final class OwnerSessions
{
    private const ACCESS_PREFIX = 'mgoa_';

    private const REFRESH_PREFIX = 'mgor_';

    public function __construct(
        private readonly OwnerAccess $access,
        private readonly PlatformAdminAuditLog $audit,
    ) {
    }

    /** The plain one-time code; only its hash is stored. Called by the console command, never by HTTP. */
    public function createEnrollmentCode(int $userId): string
    {
        if (! $this->access->allows($userId)) {
            throw new OwnerAppException('not_granted', 'That account does not have Owner app access.', 403);
        }

        $code = strtoupper(Str::random(4) . '-' . Str::random(4) . '-' . Str::random(4));
        DB::table('owner_app_enrollments')->where('user_id', $userId)->delete();
        DB::table('owner_app_enrollments')->insert([
            'user_id' => $userId,
            'code_hash' => $this->hash($code),
            'expires_at' => now()->addMinutes((int) config('owner.enrollment_minutes', 10)),
        ]);

        return $code;
    }

    /** @param array{installation_id: string, platform: string, name?: ?string, app_version?: ?string} $device */
    public function enroll(string $email, string $password, string $code, array $device, ?string $ip): array
    {
        $user = User::query()->where('email', $email)->first();
        $passwordOk = $user !== null && Hash::check($password, (string) $user->password);
        // One answer for every failure: it must not say which of the four checks failed.
        $refuse = new OwnerAppException('enrollment_refused', 'Those details were not accepted.', 401);

        if (! $passwordOk || ! $this->access->allows((int) $user->id)) {
            throw $refuse;
        }

        return DB::transaction(function () use ($user, $code, $device, $ip, $refuse): array {
            $claimed = DB::table('owner_app_enrollments')
                ->where('user_id', $user->id)
                ->where('code_hash', $this->hash(strtoupper(trim($code))))
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->update(['used_at' => now()]);

            if ($claimed !== 1) {
                throw $refuse;
            }

            OwnerDevice::query()->where('user_id', $user->id)->where('installation_id', $device['installation_id'])
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoked_reason' => 're_enrolled', 'access_hash' => null, 'refresh_hash' => null]);

            $row = OwnerDevice::query()->create([
                'uid' => (string) Str::uuid(),
                'user_id' => $user->id,
                'installation_id' => $device['installation_id'],
                'platform' => $device['platform'],
                'name' => $device['name'] ?? null,
                'app_version' => $device['app_version'] ?? null,
                'idle_expires_at' => now()->addDays((int) config('owner.idle_days')),
                'absolute_expires_at' => now()->addDays((int) config('owner.device_max_days')),
            ]);

            $this->audit->record((int) $user->id, 'owner_app.device_enrolled', 'owner_device', $row->uid,
                'Enrolled Owner app device ' . ($row->name ?: $row->platform), null, ['ip' => $ip]);

            return $this->issue($row, $user, $ip);
        });
    }

    public function refresh(string $refreshToken, ?string $ip): array
    {
        $hash = $this->hash($refreshToken);
        $expired = new OwnerAppException('session_expired', 'This device must be enrolled again.', 401);

        $result = DB::transaction(function () use ($hash, $ip): ?array {
            $device = OwnerDevice::query()->where('refresh_hash', $hash)->lockForUpdate()->first();

            if ($device === null) {
                $reused = OwnerDevice::query()->where('previous_refresh_hash', $hash)->whereNull('revoked_at')->lockForUpdate()->first();

                if ($reused !== null) {
                    $this->revokeDevice($reused, 'refresh_token_reused', (int) $reused->user_id);
                }

                return null;
            }

            if (! $this->usable($device)) {
                return null;
            }

            $device->previous_refresh_hash = $device->refresh_hash;
            $device->idle_expires_at = now()->addDays((int) config('owner.idle_days'));

            return $this->issue($device, $device->user, $ip);
        });

        // Outside the transaction so a reuse revocation is committed before refusing.
        return $result ?? throw $expired;
    }

    /** The live device behind an access token, or null. Re-checks access, password cutoff and revocation every call. */
    public function authenticate(string $accessToken): ?OwnerDevice
    {
        if (! str_starts_with($accessToken, self::ACCESS_PREFIX)) {
            return null;
        }

        $device = OwnerDevice::query()->where('access_hash', $this->hash($accessToken))->first();

        if ($device === null || $device->access_expires_at === null || $device->access_expires_at->isPast()) {
            return null;
        }

        return $this->usable($device) ? $device : null;
    }

    /** Password re-entry, required again before a sensitive action. Valid for a few minutes on this device only. */
    public function stepUp(OwnerDevice $device, string $password): OwnerDevice
    {
        // Counted per phone, whatever address it guesses from, and reserved before the password is checked so that
        // requests sent at the same moment cannot share one attempt. Five misses and the phone must enroll again.
        $reserved = OwnerDevice::query()->whereKey($device->id)->whereNull('revoked_at')->where('step_up_failures', '<', 5)
            ->increment('step_up_failures');
        // The count was changed in the database: reload it, or resetting it below would save nothing.
        $device->refresh();

        if ($reserved === 0 || ! Hash::check($password, (string) $device->user->password)) {
            $this->audit->record((int) $device->user_id, 'owner_app.step_up_failed', 'owner_device', $device->uid, 'Wrong password on a confirmation');

            if ((int) $device->step_up_failures >= 5) {
                $this->revokeDevice($device, 'step_up_failures', (int) $device->user_id);
            }

            throw new OwnerAppException('step_up_refused', 'That password is not correct.', 422);
        }

        $device->forceFill(['step_up_failures' => 0, 'step_up_until' => now()->addMinutes((int) config('owner.step_up_minutes'))])->save();

        return $device;
    }

    public function revokeDevice(OwnerDevice $device, string $reason, int $actorUserId): void
    {
        if ($device->revoked_at !== null) {
            return;
        }

        $device->forceFill([
            'revoked_at' => now(), 'revoked_reason' => $reason,
            'access_hash' => null, 'refresh_hash' => null, 'step_up_until' => null, 'push_token' => null,
        ])->save();

        $this->audit->record($actorUserId, 'owner_app.device_revoked', 'owner_device', $device->uid,
            'Revoked Owner app device ' . ($device->name ?: $device->platform), $reason);
    }

    public function usable(OwnerDevice $device): bool
    {
        if ($device->revoked_at !== null || $device->idle_expires_at->isPast() || $device->absolute_expires_at->isPast()) {
            return false;
        }

        if (! $this->access->allows((int) $device->user_id)) {
            return false;
        }

        // "Sign out everywhere" and password resets end owner sessions too (same cutoff the web and mobile use).
        $changed = $device->user->password_changed_at ?? null;

        return $changed === null || $device->created_at->greaterThan($changed);
    }

    private function issue(OwnerDevice $device, User $user, ?string $ip): array
    {
        $access = self::ACCESS_PREFIX . Str::random(48);
        $refresh = self::REFRESH_PREFIX . Str::random(48);
        $minutes = (int) config('owner.access_token_minutes');

        $device->forceFill([
            'access_hash' => $this->hash($access),
            'access_expires_at' => now()->addMinutes($minutes),
            'refresh_hash' => $this->hash($refresh),
            'last_seen_at' => now(),
            'last_ip' => $ip,
        ])->save();

        return [
            'access_token' => $access,
            'access_expires_at' => $device->access_expires_at->toIso8601String(),
            'refresh_token' => $refresh,
            'device_uid' => $device->uid,
            'device_expires_at' => $device->absolute_expires_at->toIso8601String(),
            'user' => ['name' => trim($user->first_name . ' ' . $user->last_name), 'email' => $user->email],
        ];
    }

    private function hash(string $value): string
    {
        return hash('sha256', $value);
    }
}
