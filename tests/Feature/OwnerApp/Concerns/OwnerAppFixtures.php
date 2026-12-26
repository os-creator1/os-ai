<?php

namespace Tests\Feature\OwnerApp\Concerns;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Entitlement\EntitlementManager;
use App\Library\OwnerApp\Auth\OwnerAccess;
use App\Library\OwnerApp\Auth\OwnerSessions;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Feature\PlatformOwner\Concerns\PlatformOwnerFixtures;

trait OwnerAppFixtures
{
    use PlatformOwnerFixtures;

    protected const PASSWORD = 'correct-horse-battery';

    protected ?User $owner = null;

    protected array $session = [];

    protected function bootOwnerApp(): void
    {
        $this->bootPlatformOwnerFixtures();
        config(['owner.enabled' => true]);
    }

    protected function makeAdmin(bool $granted = true): User
    {
        $admin = User::create([
            'first_name' => 'Olive', 'last_name' => 'Owner', 'email' => 'owner-' . uniqid() . '@example.test',
            'password' => Hash::make(self::PASSWORD), 'status' => true, 'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin',
        ]);

        if ($granted) {
            app(OwnerAccess::class)->grant((int) $admin->id);
        }

        return $admin;
    }

    protected function enrollPayload(User $user, string $code, string $installation = 'install-aaaa-1111'): array
    {
        return ['email' => $user->email, 'password' => self::PASSWORD, 'code' => $code,
            'device' => ['installation_id' => $installation, 'platform' => 'android', 'name' => 'Pixel']];
    }

    /** Signs a fresh owner in over HTTP and returns the session payload. */
    protected function signIn(?User $owner = null, string $installation = 'install-aaaa-1111'): array
    {
        $this->owner = $owner ?? $this->makeAdmin();
        $code = app(OwnerSessions::class)->createEnrollmentCode((int) $this->owner->id);

        return $this->session = $this->postJson('/api/owner/v1/auth/enroll', $this->enrollPayload($this->owner, $code, $installation))
            ->assertOk()->json('data');
    }

    protected function ownerGet(string $path, ?string $token = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson('/api/owner/v1/' . $path, ['Authorization' => 'Bearer ' . ($token ?? $this->session['access_token'])]);
    }

    protected function ownerPost(string $path, array $body = [], ?string $token = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/owner/v1/' . $path, $body, ['Authorization' => 'Bearer ' . ($token ?? $this->session['access_token'])]);
    }

    protected function stepUp(): void
    {
        $this->ownerPost('auth/step-up', ['password' => self::PASSWORD])->assertOk();
    }

    protected function preview(string $action, array $args): array
    {
        return $this->ownerPost("actions/{$action}/preview", ['args' => $args])->assertOk()->json('data');
    }

    /** Preview, step up, confirm: exactly what the app does. */
    protected function perform(string $action, array $args)
    {
        $preview = $this->preview($action, $args);

        if ($preview['requires_step_up']) {
            $this->stepUp();
        }

        return $this->ownerPost("actions/{$action}/execute", ['args' => $args, 'fingerprint' => $preview['fingerprint'], 'idempotency_key' => (string) Str::uuid()]);
    }

    /** A priced, non-complimentary account on a local trial (no Stripe). */
    protected function trialAccount(int $days = 5, WorkspacePlanTier $tier = WorkspacePlanTier::Core, string $name = 'Kaleb Booth Co'): array
    {
        $this->sellableTier($tier);
        $fixture = $this->unassignedWorkspace($name);
        app(EntitlementManager::class)->assignFirstPlan($fixture['workspace'], $tier, $this->platformAdminId(), 'Fixture trial.', trialEndsAt: now()->addDays($days)->startOfSecond());
        $business = $this->addBusiness($fixture['customer'], $fixture['workspace'], $name);

        return [$fixture['customer'], $business, $fixture['workspace']->fresh()];
    }

    protected function summary(Workspace $workspace)
    {
        app()->forgetScopedInstances();

        return app(EntitlementManager::class)->getWorkspaceEntitlementSummary($workspace->fresh());
    }
}
