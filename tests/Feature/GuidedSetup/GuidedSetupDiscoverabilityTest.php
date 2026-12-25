<?php

namespace Tests\Feature\GuidedSetup;

use App\Enums\Entitlement\WorkspacePlanTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

class GuidedSetupDiscoverabilityTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();
    }

    public function test_a_new_signup_can_start_automatically_and_choose_classic_instead(): void
    {
        config(['guided_setup.auto_for_new' => true]);
        $customer = $this->createCustomer();
        \App\Models\Currency::query()->updateOrCreate(['code' => 'USD'], ['uid' => uniqid(), 'name' => 'US Dollar', 'format' => '${PRICE}', 'status' => true, 'user_id' => $customer->user_id]);
        $this->signIn($customer);

        $this->get(route('customer.onboarding.show'))->assertRedirect(route('customer.guided-setup.index'));
        $this->get(route('customer.guided-setup.index'))->assertOk()->assertSee('Use classic setup instead');

        $this->get(route('customer.onboarding.show', ['classic' => 1]))->assertOk()->assertSee('data-role="guided-setup-offer"', false);
        // The choice sticks for the rest of the session.
        $this->get(route('customer.onboarding.show'))->assertOk();
    }

    public function test_automatic_start_is_off_by_default(): void
    {
        $customer = $this->createCustomer();
        $this->signIn($customer);

        $this->followingRedirects()->get(route('customer.onboarding.show'))->assertOk()->assertSee('Start guided setup');
    }

    public function test_an_existing_business_is_never_redirected_or_nagged(): void
    {
        config(['guided_setup.auto_for_new' => true]);
        $this->owner();

        $this->get(route('user.home'))->assertOk()->assertDontSee('guided-setup-resume', false);
    }

    public function test_home_offers_to_resume_until_dismissed_or_finished(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);

        $this->get(route('user.home'))->assertOk()->assertSee('data-role="guided-setup-resume"', false)->assertSee('Resume setup');
        $this->post(route('customer.guided-setup.dismiss', ['session' => $session->uid]))->assertRedirect();
        $this->get(route('user.home'))->assertOk()->assertDontSee('guided-setup-resume', false);
        // The settings entry still brings it back.
        $this->get(route('customer.guided-setup.index', ['business' => $business->uid]))->assertRedirect(route('customer.guided-setup.show', ['session' => $session->uid]));
    }

    public function test_settings_has_a_permanent_entry_that_lists_what_is_missing(): void
    {
        [, $business, $workspace] = $this->owner();
        $settings = route('customer.workspaces.businesses.settings.show', ['workspaceUid' => $workspace->uid, 'businessUid' => $business->uid]);

        $this->get($settings)->assertOk()->assertSee('Setup assistant');
        $this->get(route('customer.guided-setup.index', ['business' => $business->uid]))->assertOk()->assertSee('Still missing from your account');

        config(['guided_setup.enabled' => false]);
        $this->get($settings)->assertOk()->assertDontSee('Setup assistant');

        config(['guided_setup.enabled' => true]);
        [, $other] = $this->owner(WorkspacePlanTier::Growth, 'Other Co');
        $this->get(route('customer.guided-setup.index', ['business' => $business->uid]))->assertNotFound();
    }
}
