<?php

namespace Tests\Feature\GuidedSetup;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\PlatformOwner\AccountDeletion\PlatformAccountAssessor;
use App\Library\PlatformOwner\AccountDeletion\PlatformAccountClosureManager;
use App\Models\GuidedSetupSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\Feature\PlatformOwner\Concerns\PlatformOwnerFixtures;
use Tests\TestCase;

/** Every row guided setup writes goes when the account is permanently deleted. */
class GuidedSetupRetentionTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup, PlatformOwnerFixtures {
        SetsUpGuidedSetup::createCustomer insteadof PlatformOwnerFixtures;
    }

    private const TABLES = [
        'guided_setup_sessions', 'guided_setup_sources', 'guided_setup_suggestions', 'guided_setup_messages',
        'guided_setup_events', 'guided_setup_files', 'guided_setup_artifacts', 'business_payment_preferences',
    ];

    public function test_permanent_account_deletion_removes_all_setup_data(): void
    {
        $this->bootPlatformOwnerFixtures();
        $this->bootGuidedSetup();
        [$customer, $business] = $this->owner(WorkspacePlanTier::Core);
        $this->boothSite();
        $session = $this->startSetup($business->uid);
        $this->say($session, 'snapbooth.example');
        $this->post(route('customer.guided-setup.confirm-all', ['session' => $session->uid]));
        $image = imagecreatetruecolor(40, 40);
        ob_start();
        imagepng($image);
        $this->post(route('customer.guided-setup.logo.upload', ['session' => $session->uid]), ['logo' => UploadedFile::fake()->createWithContent('logo.png', (string) ob_get_clean())]);
        $this->post(route('customer.guided-setup.payment-terms', ['session' => $session->uid]), ['deposit_type' => 'none', 'confirm' => 1]);
        $session->forceFill(['playbook_key' => 'photo_booth'])->save();
        $this->post(route('customer.guided-setup.build', ['session' => $session->uid]));
        $this->assertNotNull(GuidedSetupSession::query()->first()->configured_at);

        foreach (self::TABLES as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), $table.' should hold something before deletion');
        }

        $admin = $this->actingAsPlatformOwner(array_merge($this->ownerPermissions, ['view customer', 'delete customer']));
        $user = $customer->user->fresh();
        $assessment = app(PlatformAccountAssessor::class)->assess($user);
        $this->assertSame(PlatformAccountAssessor::VERDICT_DELETE, $assessment['verdict'], implode(' | ', $assessment['reasons']));
        app(PlatformAccountClosureManager::class)->request($admin->id, $user->uid, $user->email, 'Customer asked to leave.', $assessment['fingerprint']);

        $this->assertFalse(DB::table('users')->where('id', $user->id)->exists());
        foreach (self::TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }
}
