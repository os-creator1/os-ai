<?php

namespace Tests\Feature\Demo;

use App\Library\Demo\BrightFrame\BrightFrameData;
use App\Library\Demo\BrightFrame\DemoProvisioningGuard;
use App\Library\Demo\BrightFrame\PlayReviewerProvisioningGuard;
use App\Models\AppConfig;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Feature\Business\Concerns\CreatesBusinessTestData;
use Tests\Support\TestDatabaseSafety;
use Tests\TestCase;

/**
 * The app-store reviewer account: the guard fails closed, a run builds only what the mobile app shows (contacts and
 * conversations) in its own Workspace with two-factor off, the mobile API signs in and lists it, a reply cannot be
 * sent, a re-run changes nothing, and nothing outside the reviewer tenant is touched.
 */
class PlayReviewerProvisionerTest extends TestCase
{
    use CreatesBusinessTestData;
    use RefreshDatabase;

    private const PASSWORD = 'reviewer-horse-battery-staple-7';

    protected function setUp(): void
    {
        parent::setUp();

        TestDatabaseSafety::activeTestDatabase();
        RateLimiter::clear('x');

        User::create([
            'first_name' => 'Platform', 'last_name' => 'Owner', 'email' => 'platform-owner@example.test',
            'status' => true, 'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin',
        ]);
        foreach (['license' => 'x', 'custom_script' => ''] as $setting => $value) {
            AppConfig::firstOrCreate(['setting' => $setting], ['value' => $value]);
        }
        $default = collect((new AppConfig())->defaultSettings())->firstWhere('setting', 'customer_permissions');
        AppConfig::firstOrCreate(['setting' => 'customer_permissions'], ['value' => $default['value']]);

        config(['app.url' => 'https://getmotiongrove.com']);
        $this->setEnv(PlayReviewerProvisioningGuard::OPT_IN_ENV, 'true');
    }

    protected function tearDown(): void
    {
        foreach ([PlayReviewerProvisioningGuard::OPT_IN_ENV, DemoProvisioningGuard::OPT_IN_ENV, 'PR_TEST_PASSWORD'] as $name) {
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        }

        parent::tearDown();
    }

    private function setEnv(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $_SERVER[$name] = $value;
        $_ENV[$name] = $value;
    }

    private function provision(array $extra = []): int
    {
        $this->setEnv('PR_TEST_PASSWORD', self::PASSWORD);

        return Artisan::call('demo:provision-play-reviewer', array_merge([
            '--confirm-host' => 'getmotiongrove.com',
            '--confirm-database' => DB::connection()->getDatabaseName(),
            '--password-env' => 'PR_TEST_PASSWORD',
        ], $extra));
    }

    private function reviewer(): User
    {
        return User::query()->where('email', BrightFrameData::REVIEWER_LOGIN_EMAIL)->firstOrFail();
    }

    private function reviewerBusiness(): Business
    {
        $workspace = Workspace::query()->where('name', BrightFrameData::REVIEWER_WORKSPACE_NAME)->firstOrFail();

        return Business::query()->where('workspace_id', $workspace->id)->firstOrFail();
    }

    /** @return array<string, int> */
    private function footprint(Business $business): array
    {
        $id = $business->id;

        return [
            'contacts' => DB::table('contacts')->where('business_id', $id)->count(),
            'conversations' => DB::table('chat_boxes')->where('business_id', $id)->count(),
            'messages' => DB::table('chat_box_messages')->join('chat_boxes', 'chat_boxes.id', '=', 'chat_box_messages.box_id')->where('chat_boxes.business_id', $id)->count(),
            'opportunities' => DB::table('crm_opportunities')->where('business_id', $id)->count(),
            'services' => DB::table('business_services')->where('business_id', $id)->count(),
            'forms' => DB::table('forms')->where('business_id', $id)->count(),
            'workflows' => DB::table('automation_workflows')->where('business_id', $id)->count(),
            'documents' => DB::table('business_documents')->where('business_id', $id)->count(),
            'websites' => DB::table('websites')->where('business_id', $id)->count(),
            'keywords' => DB::table('seo_keywords')->where('business_id', $id)->count(),
        ];
    }

    private function mobileLogin(string $password = self::PASSWORD): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/mobile/v1/auth/login', [
            'email' => BrightFrameData::REVIEWER_LOGIN_EMAIL,
            'password' => $password,
            'device' => ['installation_id' => 'install-review-0001', 'platform' => 'android', 'name' => 'Pixel', 'app_version' => '0.1.0'],
        ]);
    }

    public function test_it_refuses_without_the_explicit_opt_in(): void
    {
        $this->setEnv(PlayReviewerProvisioningGuard::OPT_IN_ENV, 'false');

        $this->assertSame(1, $this->provision());
        $this->assertSame(0, User::query()->where('email', BrightFrameData::REVIEWER_LOGIN_EMAIL)->count());
    }

    public function test_the_sales_demo_opt_in_does_not_count(): void
    {
        $this->setEnv(PlayReviewerProvisioningGuard::OPT_IN_ENV, 'false');
        $this->setEnv(DemoProvisioningGuard::OPT_IN_ENV, 'true');

        $this->assertSame(1, $this->provision());
        $this->assertSame(0, User::query()->where('email', BrightFrameData::REVIEWER_LOGIN_EMAIL)->count());
    }

    public function test_it_refuses_a_host_that_is_not_allowed(): void
    {
        config(['app.url' => 'https://staging.getmotiongrove.com']);

        $this->assertSame(1, $this->provision(['--confirm-host' => 'staging.getmotiongrove.com']));
        $this->assertSame(0, User::query()->where('email', BrightFrameData::REVIEWER_LOGIN_EMAIL)->count());
    }

    public function test_it_refuses_when_the_confirmed_host_or_database_does_not_match(): void
    {
        $this->assertSame(1, $this->provision(['--confirm-host' => 'staging.getmotiongrove.com']));
        $this->assertSame(1, $this->provision(['--confirm-host' => null]));
        $this->assertSame(1, $this->provision(['--confirm-database' => 'some_other_database']));
        $this->assertSame(0, User::query()->where('email', BrightFrameData::REVIEWER_LOGIN_EMAIL)->count());
    }

    public function test_inspect_changes_nothing(): void
    {
        $before = User::query()->count();

        $this->assertSame(0, Artisan::call('demo:provision-play-reviewer', ['--inspect' => true]));
        $this->assertStringContainsString('getmotiongrove.com', Artisan::output());
        $this->assertSame($before, User::query()->count());
    }

    public function test_a_run_builds_only_contacts_and_conversations_with_two_factor_off(): void
    {
        $this->assertSame(0, $this->provision());
        $output = Artisan::output();

        $footprint = $this->footprint($this->reviewerBusiness());
        $this->assertSame(24, $footprint['contacts']);
        $this->assertSame(10, $footprint['conversations']);
        $this->assertGreaterThan(20, $footprint['messages']);
        foreach (['opportunities', 'services', 'forms', 'workflows', 'documents', 'websites', 'keywords'] as $module) {
            $this->assertSame(0, $footprint[$module], "{$module} must not be built for the reviewer account");
        }

        $user = $this->reviewer();
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertFalse((bool) $user->two_factor);
        $this->assertNotNull($user->email_verified_at);
        $this->assertStringContainsString('safety_audit', $output);
        $this->assertStringContainsString('Two-factor  : off', $output);
    }

    public function test_the_mobile_app_signs_in_lists_the_business_and_shows_conversations_but_cannot_send(): void
    {
        $this->assertSame(0, $this->provision(), Artisan::output());
        $business = $this->reviewerBusiness();

        $token = $this->mobileLogin()->assertOk()->json('data.token');
        $this->assertNotEmpty($token);
        $auth = ['Authorization' => 'Bearer ' . $token];

        $list = $this->withHeaders($auth)->getJson('/api/mobile/v1/businesses')->assertOk();
        $this->assertSame([$business->uid], array_column($list->json('data.businesses'), 'business_uid'));
        $this->assertTrue($list->json('data.businesses.0.features.conversations'));
        $this->assertTrue($list->json('data.businesses.0.features.contacts'));

        $base = '/api/mobile/v1/workspaces/' . $business->workspace->uid . '/businesses/' . $business->uid;
        $conversations = $this->withHeaders($auth)->getJson($base . '/conversations')->assertOk()->json('data');
        $this->assertCount(10, $conversations);

        $uid = $conversations[0]['uid'];
        $this->withHeaders($auth)->getJson($base . '/conversations/' . $uid)->assertOk();

        $before = DB::table('chat_box_messages')->count();
        $this->withHeaders($auth)->postJson($base . '/conversations/' . $uid . '/reply', ['body' => 'Hello from review', 'idempotency_key' => (string) Str::uuid()])
            ->assertStatus(422);
        $this->assertSame($before, DB::table('chat_box_messages')->count(), 'a reviewer reply must not be stored or sent');
    }

    public function test_a_second_run_changes_nothing_and_keeps_the_password(): void
    {
        $this->assertSame(0, $this->provision(), Artisan::output());
        $first = $this->footprint($this->reviewerBusiness());

        $code = Artisan::call('demo:provision-play-reviewer', [
            '--confirm-host' => 'getmotiongrove.com',
            '--confirm-database' => DB::connection()->getDatabaseName(),
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);

        $this->assertSame($first, $this->footprint($this->reviewerBusiness()));
        $this->assertSame(1, Workspace::query()->where('name', BrightFrameData::REVIEWER_WORKSPACE_NAME)->count());
        $this->assertTrue(Hash::check(self::PASSWORD, $this->reviewer()->password));
        $this->assertStringContainsString('Password    : unchanged', $output);
        $this->assertStringNotContainsString('Generated password', $output);
    }

    public function test_without_a_password_env_it_generates_one_and_prints_it_once(): void
    {
        $this->assertSame(0, Artisan::call('demo:provision-play-reviewer', [
            '--confirm-host' => 'getmotiongrove.com',
            '--confirm-database' => DB::connection()->getDatabaseName(),
        ]));
        $output = Artisan::output();

        $this->assertSame(1, preg_match('/Generated password \(shown ONCE[^:]*\): ([A-Za-z0-9]{20})/', $output, $m), $output);
        $this->assertTrue(Hash::check($m[1], $this->reviewer()->password));
    }

    public function test_it_turns_two_factor_off_on_a_rerun_if_someone_switched_it_on(): void
    {
        $this->assertSame(0, $this->provision(), Artisan::output());
        $this->reviewer()->forceFill(['two_factor' => true])->save();

        $this->assertSame(0, $this->provision(), Artisan::output());

        $this->assertFalse((bool) $this->reviewer()->two_factor);
        $this->mobileLogin()->assertOk();
    }

    public function test_it_never_touches_another_business_and_will_not_adopt_a_foreign_user(): void
    {
        $other = $this->createCustomer();
        $this->createBusinessWithWorkspace($other, $this->businessAttributes(['name' => 'Someone Elses Real Business']));
        $otherBusiness = Business::query()->where('customer_id', $other->user_id)->firstOrFail();
        $otherBefore = $this->footprint($otherBusiness);

        $this->assertSame(0, $this->provision(), Artisan::output());
        $this->assertSame($otherBefore, $this->footprint($otherBusiness->fresh()));

        // A real user's email is refused, never taken over: their password must not be reset.
        $stranger = User::query()->findOrFail($other->user_id);
        $passwordBefore = $stranger->password;

        $this->assertSame(1, $this->provision(['--login-email' => $stranger->email, '--rotate-password' => true]));
        $this->assertStringContainsString('Refusing', Artisan::output());
        $this->assertSame($passwordBefore, $stranger->fresh()->password);
    }
}
