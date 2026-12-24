<?php

namespace App\Console\Commands\OwnerApp;

use App\Library\OwnerApp\Auth\OwnerAccess;
use App\Library\OwnerApp\Auth\OwnerSessions;
use App\Models\OwnerApp\OwnerDevice;
use App\Models\User;
use Illuminate\Console\Command;

/** The only way to grant Owner app access or create an enrollment code: from the server console. */
class OwnerAppAccessCommand extends Command
{
    protected $signature = 'owner-app:access {action : grant|revoke|code|devices|revoke-device} {email} {--device= : device uid for revoke-device}';

    protected $description = 'Manage private Owner app access (grant, enrollment code, revoke, devices)';

    public function handle(OwnerAccess $access, OwnerSessions $sessions): int
    {
        $user = User::query()->where('email', (string) $this->argument('email'))->first();

        if ($user === null || ! $user->is_admin) {
            $this->error('No platform administrator has that email address.');

            return self::FAILURE;
        }

        switch ($this->argument('action')) {
            case 'grant':
                $access->grant((int) $user->id);
                $this->info('Owner app access granted. Now run: php artisan owner-app:access code ' . $user->email);
                break;
            case 'revoke':
                $access->revoke((int) $user->id);
                $this->info('Owner app access revoked and every device signed out.');
                break;
            case 'code':
                $code = $sessions->createEnrollmentCode((int) $user->id);
                $this->info('Enrollment code (single use, ' . config('owner.enrollment_minutes') . ' minutes): ' . $code);
                break;
            case 'devices':
                $this->table(['uid', 'name', 'platform', 'last seen', 'revoked'], OwnerDevice::query()->where('user_id', $user->id)->get()
                    ->map(fn ($d) => [$d->uid, $d->name, $d->platform, (string) $d->last_seen_at, (string) $d->revoked_at])->all());
                break;
            case 'revoke-device':
                $device = OwnerDevice::query()->where('user_id', $user->id)->where('uid', (string) $this->option('device'))->first();

                if ($device === null) {
                    $this->error('No such device.');

                    return self::FAILURE;
                }

                $sessions->revokeDevice($device, 'revoked_from_console', (int) $user->id);
                $this->info('Device revoked.');
                break;
            default:
                $this->error('Unknown action.');

                return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
