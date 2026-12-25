<?php

namespace Tests\Feature\GuidedSetup;

use App\Enums\Business\BusinessStatus;
use App\Library\GuidedSetup\Conversation\QuestionPlanner;
use App\Models\GuidedSetupSession;
use App\Models\PlatformSubscription;
use App\Models\User;
use App\Models\Business;
use App\Enums\Entitlement\WorkspacePlanTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\Feature\PlatformBilling\Concerns\CreatesPlatformSubscriptions;
use Tests\TestCase;

/** A paid signup goes from guided setup to a working account without being asked what it already told us. */
class GuidedSetupNewAccountTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup, CreatesPlatformSubscriptions {
        SetsUpGuidedSetup::createCustomer insteadof CreatesPlatformSubscriptions;
    }

    public function test_a_new_paid_signup_is_set_up_and_opened(): void
    {
        $this->bindFakeStripe();
        $this->bootGuidedSetup();
        $this->ensureRequiredAppConfigRowsExist();
        $this->platformAdminId();
        config(['account.can_register' => true, 'guided_setup.auto_for_new' => true]);
        $this->sellableTier(WorkspacePlanTier::Growth);
        $this->signUp(['first_name' => 'Pat', 'last_name' => 'Rivera', 'email' => 'pat@example.test', 'password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery',
            'business_name' => 'Snap Booth Co', 'industry' => 'photo_booth_service', 'country_code' => 'US', 'timezone' => 'America/Chicago', 'currency_code' => 'USD', 'tier' => 'growth']);
        $this->stripe->completeCheckout((string) PlatformSubscription::query()->sole()->provider_checkout_session_id);
        $this->get(route('signup.success'));
        $user = User::query()->where('email', 'pat@example.test')->sole();
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($user->fresh());
        $business = Business::query()->sole();

        $this->get(route('customer.onboarding.show'))->assertRedirect(route('customer.guided-setup.index'));
        $this->get(route('customer.guided-setup.index'))->assertOk()->assertDontSee('Set up clients for');
        if (GuidedSetupSession::query()->doesntExist()) {
            $this->post(route('customer.guided-setup.start'), ['business' => $business->uid])->assertRedirect();
        }
        $session = GuidedSetupSession::query()->sole();
        $this->assertSame('photo_booth', $session->playbook_key, 'chosen at signup, so not asked again');

        $this->boothSite();
        $id = ['session' => $session->uid];
        $this->post(route('customer.guided-setup.website', $id), ['url' => 'https://snapbooth.example'])->assertRedirect();
        $this->post(route('customer.guided-setup.confirm-all', $id))->assertRedirect();

        $keys = array_column(app(QuestionPlanner::class)->open($session->fresh()), 'key');
        $this->assertNotContains('industry', $keys);
        $this->assertContains('services', $keys, 'a new account cannot open without a service');
        $this->post(route('customer.guided-setup.answer', $id), ['key' => 'services', 'value' => 'Open-air photo booth'])->assertRedirect();
        $this->assertContains('locale', $keys, 'signup left no address or service area');
        $this->post(route('customer.guided-setup.answer', $id), ['key' => 'locale', 'country_code' => 'CA', 'timezone' => 'America/Toronto',
            'currency_code' => 'CAD', 'service_mode' => 'service_area', 'city' => 'Ottawa', 'region' => 'ON'])->assertRedirect();
        $this->post(route('customer.guided-setup.build', $id))->assertRedirect();

        $this->assertSame(BusinessStatus::Active, $business->fresh()->status);
        $this->assertSame(['CA', 'CAD', 'America/Toronto'], array_values($business->fresh()->only(['country_code', 'currency_code', 'timezone'])), 'what they said replaces signup defaults');
        $this->assertSame('CA', $business->fresh()->primaryLocation->country_code);
        $this->assertSame('created', $session->fresh()->results['pipeline']['status']);
        $this->assertSame('created', $session->fresh()->results['quote_form']['status']);
        $this->get(route('user.home'))->assertOk();
    }
}
