<?php

namespace App\Library\OwnerApp\Auth;

use App\Models\OwnerApp\OwnerDevice;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * THE rule for "may this user use the Owner app": a platform administrator (users.is_admin, the same marker
 * PlatformOwnerAuthority uses) who has ALSO been granted the owner app from the server console. Both are read from
 * the database every time. Nothing a client sends can create either.
 */
final class OwnerAccess
{
    public function allows(int $userId): bool
    {
        $user = User::query()->whereKey($userId)->first(['id', 'is_admin', 'status']);

        return $user !== null
            && (bool) $user->is_admin
            && (bool) $user->status
            && DB::table('owner_app_grants')->where('user_id', $userId)->whereNull('revoked_at')->exists();
    }

    public function grant(int $userId): void
    {
        DB::table('owner_app_grants')->updateOrInsert(['user_id' => $userId], ['granted_at' => now(), 'revoked_at' => null]);
    }

    public function revoke(int $userId): void
    {
        DB::transaction(function () use ($userId): void {
            DB::table('owner_app_grants')->where('user_id', $userId)->update(['revoked_at' => now()]);
            DB::table('owner_app_enrollments')->where('user_id', $userId)->delete();
            OwnerDevice::query()->where('user_id', $userId)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoked_reason' => 'access_revoked', 'access_hash' => null, 'refresh_hash' => null, 'push_token' => null]);
        });
    }
}
