<?php

namespace App\Console\Commands;

use App\Library\Demo\BrightFrame\BrightFrameData;
use App\Library\Demo\BrightFrame\BrightFrameProvisioner;
use App\Library\Demo\BrightFrame\DemoProfile;
use App\Library\Demo\BrightFrame\PlayReviewerProvisioningGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

/**
 * The account Google Play / App Store reviewers sign in to in the MotionGrove mobile app: a fictional BrightFrame
 * Photo Booths business with contacts and conversations, on PRODUCTION (where the store build points), opt-in and
 * idempotent. See PlayReviewerProvisioningGuard for the checks and docs/mobile/APP-REVIEW-ACCOUNT.md for how to run it.
 *
 *   php artisan demo:provision-play-reviewer --inspect
 *   PLAY_REVIEWER_PROVISIONING_ENABLED=true php artisan demo:provision-play-reviewer --confirm-host=<host> --confirm-database=<name>
 */
class ProvisionPlayReviewerDemo extends Command
{
    protected $signature = 'demo:provision-play-reviewer
        {--inspect : Print the host and database this process is pointed at, change nothing}
        {--confirm-host= : The exact APP_URL host of this site (see --inspect)}
        {--confirm-database= : The exact connected database name (see --inspect)}
        {--login-email= : Reviewer login email (default ' . BrightFrameData::REVIEWER_LOGIN_EMAIL . ')}
        {--password-env= : Name of an environment variable holding the password (never pass it as an argument)}
        {--rotate-password : Replace the reviewer login password}';

    protected $description = 'Create (or top up) the fictional app-store reviewer account for the mobile app. Opt-in; no sending path.';

    public function handle(PlayReviewerProvisioningGuard $guard, BrightFrameProvisioner $provisioner): int
    {
        if ($this->option('inspect')) {
            foreach ($guard->inspect() as $key => $value) {
                $this->line(str_pad($key, 14) . ' ' . (is_array($value) ? implode(', ', $value) : var_export($value, true)));
            }

            return self::SUCCESS;
        }

        try {
            $state = $guard->assertMayProvision($this->option('confirm-host'), $this->option('confirm-database'));
            $password = $this->resolvePassword();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $loginEmail = strtolower(trim((string) ($this->option('login-email') ?: BrightFrameData::REVIEWER_LOGIN_EMAIL)));
        $generated = $password === null;
        // A generated password is used only if the login does not exist yet or --rotate-password is given.
        $password ??= Str::password(20, symbols: false);

        // Nothing provisioned here may reach a person or a provider: queued work is swallowed, mail and
        // notifications are faked, and any stray HTTP call fails loudly instead of leaving the process.
        Queue::fake();
        Mail::fake();
        Notification::fake();
        Http::fake(fn () => Http::response('Blocked: demo provisioning makes no external calls.', 503));
        Http::preventStrayRequests();

        $this->info("Provisioning the app-store reviewer account on {$state['app_host']} / database {$state['db_name']} ...");

        try {
            $result = $provisioner->provision($loginEmail, $password, (bool) $this->option('rotate-password'), DemoProfile::playReviewer());
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $context = $result['context'];

        $this->newLine();
        $this->info('Reviewer account is ready.');
        $this->line('  Login email : ' . $context->user->email);
        $this->line('  Two-factor  : off');
        $this->line('  Business    : ' . $context->business->name . ' (' . $context->business->uid . ')');

        foreach ($context->report as $key => $value) {
            $this->line('  ' . str_pad($key, 26) . $value);
        }

        if ($result['password_set']) {
            $this->newLine();
            if ($generated) {
                $this->warn('Generated password (shown ONCE, not stored or logged): ' . $password);
            } else {
                $this->line('Password set from the environment variable you named.');
            }
        } else {
            $this->line('  Password    : unchanged (add --rotate-password to replace it)');
        }

        return self::SUCCESS;
    }

    private function resolvePassword(): ?string
    {
        $name = (string) $this->option('password-env');

        if ($name === '') {
            return null;
        }

        $value = getenv($name);

        if ($value === false || strlen($value) < 14) {
            throw new \RuntimeException("Environment variable [{$name}] must be set to a password of at least 14 characters.");
        }

        return $value;
    }
}
