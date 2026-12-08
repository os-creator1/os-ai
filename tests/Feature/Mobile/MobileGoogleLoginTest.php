<?php

namespace Tests\Feature\Mobile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Workspace\Concerns\CreatesCustomerContextFixtures;
use Tests\TestCase;

/** Mobile "Sign in with Google": the server verifies the ID token itself and reuses the web's account-linking rules. */
class MobileGoogleLoginTest extends TestCase
{
    use CreatesCustomerContextFixtures;
    use RefreshDatabase;

    private const CLIENT = '111-app.apps.googleusercontent.com';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['services.google.mobile_client_ids' => self::CLIENT . ',222-web.apps.googleusercontent.com']);

        [$customer] = $this->tenant(businessName: 'Alpha Studio', workspaceName: 'Alpha WS');
        $customer->forceFill(['permissions' => json_encode($this->allCustomerPermissions())])->save();
        $this->user = $customer->user;
        $this->user->forceFill(['email_verified_at' => now(), 'provider' => null, 'provider_id' => null, 'two_factor' => false, 'status' => true, 'is_admin' => false])->save();
    }

    /** @param array<string, mixed> $claims */
    private function google(array $claims = [], int $status = 200)
    {
        Http::fake(['oauth2.googleapis.com/*' => Http::response(array_merge([
            'sub' => 'g-sub-1', 'aud' => self::CLIENT, 'iss' => 'https://accounts.google.com', 'exp' => (string) (time() + 3000),
            'email' => $this->user->email, 'email_verified' => 'true', 'name' => 'Pat Tester',
        ], $claims), $status)]);

        return $this->postJson('/api/mobile/v1/auth/google', [
            'id_token' => 'fake.id.token',
            'device' => ['installation_id' => 'install-google-01', 'platform' => 'android', 'name' => 'Pixel', 'app_version' => '0.1.0'],
        ]);
    }

    private function tokens(): int
    {
        return DB::table('personal_access_tokens')->where('tokenable_id', $this->user->id)->count();
    }

    public function test_it_is_off_until_a_client_id_is_configured(): void
    {
        config(['services.google.mobile_client_ids' => '']);
        $this->google()->assertStatus(404)->assertJsonPath('error.code', 'google_unavailable');
        $this->assertSame(0, $this->tokens());
    }

    public function test_a_verified_matching_account_signs_in_and_is_linked_to_that_google_identity(): void
    {
        $this->google()->assertOk()->assertJsonStructure(['data' => ['token', 'expires_at']]);

        $this->assertSame(1, $this->tokens());
        $this->assertSame('google', $this->user->fresh()->provider);
        $this->assertSame('g-sub-1', $this->user->fresh()->provider_id);
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://oauth2.googleapis.com/tokeninfo') && $r['id_token'] === 'fake.id.token');
    }

    public function test_the_second_sign_in_uses_the_linked_identity_even_if_the_google_email_changed(): void
    {
        $this->google()->assertOk();
        $this->google(['email' => 'renamed@example.test'])->assertOk()->assertJsonStructure(['data' => ['token']]);
        // Same device installation: the earlier token is replaced, not accumulated.
        $this->assertSame(1, $this->tokens());
    }

    public function test_a_token_issued_to_another_app_is_refused(): void
    {
        $this->google(['aud' => '999-other.apps.googleusercontent.com'])->assertStatus(401)->assertJsonPath('error.code', 'google_invalid');
        $this->assertSame(0, $this->tokens());
    }

    public function test_an_expired_token_or_wrong_issuer_or_google_error_is_refused(): void
    {
        $this->google(['exp' => (string) (time() - 5)])->assertStatus(401)->assertJsonPath('error.code', 'google_invalid');
        $this->google(['iss' => 'https://evil.example'])->assertStatus(401)->assertJsonPath('error.code', 'google_invalid');
        $this->google(['error' => 'invalid_token'], 400)->assertStatus(401)->assertJsonPath('error.code', 'google_invalid');
        $this->assertSame(0, $this->tokens());
    }

    public function test_an_unverified_google_email_never_signs_in_or_links(): void
    {
        $this->google(['email_verified' => 'false'])->assertStatus(401)->assertJsonPath('error.code', 'google_not_allowed');
        $this->assertSame(0, $this->tokens());
        $this->assertNull($this->user->fresh()->provider);
    }

    public function test_an_address_with_no_account_does_not_create_one(): void
    {
        $before = User::count();
        $this->google(['email' => 'nobody@example.test'])->assertStatus(401)->assertJsonPath('error.code', 'google_no_account');
        $this->assertSame($before, User::count());
    }

    public function test_an_unverified_or_already_linked_account_cannot_be_taken_over_by_email(): void
    {
        $this->user->forceFill(['email_verified_at' => null])->save();
        $this->google()->assertStatus(401)->assertJsonPath('error.code', 'google_not_allowed');

        $this->user->forceFill(['email_verified_at' => now(), 'provider' => 'google', 'provider_id' => 'someone-else'])->save();
        $this->google()->assertStatus(401)->assertJsonPath('error.code', 'google_not_allowed');
        $this->assertSame(0, $this->tokens());
    }

    public function test_a_disabled_account_is_refused(): void
    {
        $this->user->forceFill(['provider' => 'google', 'provider_id' => 'g-sub-1', 'status' => false])->save();
        $this->google()->assertStatus(401);
        $this->assertSame(0, $this->tokens());
    }

    public function test_a_two_factor_account_gets_a_challenge_not_a_token(): void
    {
        $this->user->forceFill(['provider' => 'google', 'provider_id' => 'g-sub-1', 'two_factor' => true])->save();

        $res = $this->google()->assertStatus(202);
        $res->assertJsonPath('data.two_factor_required', true);
        $this->assertNull($res->json('data.token'));
        $this->assertSame(0, $this->tokens());
    }

    public function test_the_request_must_carry_a_token_and_a_device(): void
    {
        $this->postJson('/api/mobile/v1/auth/google', [])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }
}
