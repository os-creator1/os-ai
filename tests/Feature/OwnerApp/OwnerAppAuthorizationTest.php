<?php

namespace Tests\Feature\OwnerApp;

use App\Library\OwnerApp\Auth\OwnerAccess;
use App\Library\OwnerApp\Auth\OwnerSessions;
use App\Models\OwnerApp\OwnerDevice;
use App\Models\PlatformAdminAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

class OwnerAppAuthorizationTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
    }

    private const PROTECTED_GETS = ['overview', 'accounts', 'users', 'health', 'audit', 'actions', 'devices', 'announcements'];

    public function test_the_whole_surface_is_404_while_disabled(): void
    {
        $this->signIn();
        config(['owner.enabled' => false]);

        $this->ownerGet('overview')->assertNotFound();
        $this->postJson('/api/owner/v1/auth/refresh', ['refresh_token' => $this->session['refresh_token']])->assertNotFound();
    }

    public function test_nothing_is_reachable_without_an_owner_session(): void
    {
        foreach (self::PROTECTED_GETS as $path) {
            $this->getJson('/api/owner/v1/' . $path)->assertUnauthorized();
        }

        $this->postJson('/api/owner/v1/actions/owner_set_trial/execute', [])->assertUnauthorized();
    }

    public function test_sanctum_tokens_and_web_sessions_never_grant_owner_access(): void
    {
        $admin = $this->makeAdmin();
        [$customer] = $this->tenant();

        foreach ([[$admin, ['mobile']], [$admin, ['*']], [$admin, ['owner']], [$customer->user, ['mobile']]] as [$user, $abilities]) {
            $token = $user->createToken('t', $abilities)->plainTextToken;

            foreach (self::PROTECTED_GETS as $path) {
                $this->ownerGet($path, $token)->assertUnauthorized();
            }
        }

        // A signed-in web administrator session is not an owner session either.
        $this->actingAs($admin)->getJson('/api/owner/v1/overview')->assertUnauthorized();
    }

    /** Every registered owner route, so a route added later cannot be left unguarded. */
    public function test_every_owner_route_but_enrollment_and_refresh_refuses_a_missing_or_mobile_token(): void
    {
        $mobile = $this->makeAdmin()->createToken('mobile', ['mobile', '*'])->plainTextToken;
        $checked = 0;

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/owner/v1/') || in_array($route->uri(), ['api/owner/v1/auth/enroll', 'api/owner/v1/auth/refresh'], true)) {
                continue;
            }

            $uri = '/' . preg_replace('/\{[^}]+\}/', 'x', $route->uri());
            $method = $route->methods()[0];

            foreach ([[], ['Authorization' => 'Bearer ' . $mobile]] as $headers) {
                $this->app['auth']->forgetGuards();
                $this->json($method, $uri, [], $headers)->assertStatus(401);
            }

            $checked++;
        }

        $this->assertGreaterThanOrEqual(20, $checked);
    }

    public function test_an_owner_token_is_useless_on_the_mobile_and_legacy_apis(): void
    {
        $this->signIn();
        $headers = ['Authorization' => 'Bearer ' . $this->session['access_token']];

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/mobile/v1/businesses', $headers)->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v3/me', $headers)->assertUnauthorized();
    }

    public function test_enrollment_needs_the_grant_the_password_and_a_fresh_single_use_code(): void
    {
        $sessions = app(OwnerSessions::class);
        $admin = $this->makeAdmin();
        $code = $sessions->createEnrollmentCode((int) $admin->id);

        $this->postJson('/api/owner/v1/auth/enroll', ['password' => 'wrong-password'] + $this->enrollPayload($admin, $code))->assertUnauthorized();
        $this->postJson('/api/owner/v1/auth/enroll', $this->enrollPayload($admin, 'AAAA-BBBB-CCCC'))->assertUnauthorized();
        $this->postJson('/api/owner/v1/auth/enroll', $this->enrollPayload($admin, $code))->assertOk();
        $this->postJson('/api/owner/v1/auth/enroll', $this->enrollPayload($admin, $code))->assertUnauthorized();
    }

    public function test_an_expired_code_and_an_ungranted_admin_and_a_customer_are_refused(): void
    {
        $sessions = app(OwnerSessions::class);
        $admin = $this->makeAdmin();
        $code = $sessions->createEnrollmentCode((int) $admin->id);
        $this->travel(11)->minutes();
        $this->postJson('/api/owner/v1/auth/enroll', $this->enrollPayload($admin, $code))->assertUnauthorized();
        $this->travelBack();

        $ungranted = $this->makeAdmin(false);
        $this->postJson('/api/owner/v1/auth/enroll', $this->enrollPayload($ungranted, $code))->assertUnauthorized();

        // Even with a grant row, a non-administrator is refused: the client cannot make itself an admin.
        [$customer] = $this->tenant();
        $customer->user->forceFill(['password' => \Illuminate\Support\Facades\Hash::make(self::PASSWORD)])->save();
        app(OwnerAccess::class)->grant((int) $customer->user_id);
        $this->assertFalse(app(OwnerAccess::class)->allows((int) $customer->user_id));
    }

    public function test_access_tokens_expire_and_refresh_rotates(): void
    {
        $first = $this->signIn();
        $this->ownerGet('overview')->assertOk();

        $this->travel(16)->minutes();
        $this->ownerGet('overview')->assertUnauthorized();

        $second = $this->postJson('/api/owner/v1/auth/refresh', ['refresh_token' => $first['refresh_token']])->assertOk()->json('data');
        $this->assertNotSame($first['refresh_token'], $second['refresh_token']);
        $this->ownerGet('overview', $second['access_token'])->assertOk();
        $this->assertDatabaseMissing('owner_app_devices', ['refresh_hash' => $second['refresh_token']]);
    }

    public function test_reusing_a_rotated_refresh_token_revokes_the_device(): void
    {
        $first = $this->signIn();
        $second = $this->postJson('/api/owner/v1/auth/refresh', ['refresh_token' => $first['refresh_token']])->assertOk()->json('data');

        $this->postJson('/api/owner/v1/auth/refresh', ['refresh_token' => $first['refresh_token']])->assertUnauthorized();

        $this->ownerGet('overview', $second['access_token'])->assertUnauthorized();
        $this->postJson('/api/owner/v1/auth/refresh', ['refresh_token' => $second['refresh_token']])->assertUnauthorized();
        $this->assertSame('refresh_token_reused', OwnerDevice::query()->value('revoked_reason'));
    }

    public function test_an_idle_device_and_an_old_device_must_enroll_again(): void
    {
        $session = $this->signIn();
        $this->travel(15)->days();
        $this->postJson('/api/owner/v1/auth/refresh', ['refresh_token' => $session['refresh_token']])->assertUnauthorized();
        $this->travelBack();

        $session = $this->signIn($this->owner, 'install-bbbb-2222');
        OwnerDevice::query()->where('installation_id', 'install-bbbb-2222')->update(['absolute_expires_at' => now()->subMinute()]);
        $this->ownerGet('overview')->assertUnauthorized();
        $this->postJson('/api/owner/v1/auth/refresh', ['refresh_token' => $session['refresh_token']])->assertUnauthorized();
    }

    public function test_server_side_revocation_takes_effect_immediately(): void
    {
        foreach ([
            fn () => app(OwnerAccess::class)->revoke((int) $this->owner->id),
            fn () => $this->owner->forceFill(['is_admin' => false])->save(),
            fn () => $this->owner->forceFill(['status' => false])->save(),
            fn () => $this->owner->forceFill(['password_changed_at' => now()->addSecond()])->save(),
        ] as $revocation) {
            $this->signIn();
            $this->ownerGet('overview')->assertOk();
            $revocation();
            $this->ownerGet('overview')->assertUnauthorized();
        }
    }

    public function test_the_owner_can_revoke_their_own_devices_and_sign_out(): void
    {
        $first = $this->signIn();
        $second = $this->signIn($this->owner, 'install-bbbb-2222');

        $this->app['auth']->forgetGuards();
        $this->deleteJson('/api/owner/v1/devices/' . $first['device_uid'], [], ['Authorization' => 'Bearer ' . $second['access_token']])->assertOk();
        $this->ownerGet('overview', $first['access_token'])->assertUnauthorized();

        $this->ownerPost('auth/logout', [], $second['access_token'])->assertOk();
        $this->ownerGet('overview', $second['access_token'])->assertUnauthorized();
        $this->assertGreaterThanOrEqual(2, PlatformAdminAction::query()->where('action', 'owner_app.device_revoked')->count());
    }

    public function test_step_up_checks_the_password_and_expires(): void
    {
        $this->signIn();
        [, , $workspace] = $this->trialAccount();
        $args = ['workspace' => $workspace->uid, 'days' => 3, 'reason' => 'Support ticket 12.'];
        $preview = $this->preview('owner_set_trial', $args);
        $body = ['args' => $args, 'fingerprint' => $preview['fingerprint'], 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()];

        $this->ownerPost('actions/owner_set_trial/execute', $body)->assertStatus(403)->assertJsonPath('error.code', 'step_up_required');
        $this->ownerPost('auth/step-up', ['password' => 'nope'])->assertStatus(422);
        $this->stepUp();
        $this->travel(6)->minutes();
        $this->ownerPost('actions/owner_set_trial/execute', $body)->assertStatus(403);
    }

    public function test_the_console_command_refuses_non_administrators(): void
    {
        [$customer] = $this->tenant();

        $this->artisan('owner-app:access', ['action' => 'grant', 'email' => $customer->user->email])->assertFailed();
        $this->assertDatabaseCount('owner_app_grants', 0);

        $admin = $this->makeAdmin(false);
        $this->artisan('owner-app:access', ['action' => 'grant', 'email' => $admin->email])->assertSuccessful();
        $this->artisan('owner-app:access', ['action' => 'code', 'email' => $admin->email])->assertSuccessful();
        $this->artisan('owner-app:access', ['action' => 'revoke', 'email' => $admin->email])->assertSuccessful();
        $this->assertFalse(app(OwnerAccess::class)->allows((int) $admin->id));
    }
}
