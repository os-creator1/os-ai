<?php

namespace Tests\Feature\Auth;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Models\PlatformSubscription;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\Feature\PlatformBilling\Concerns\CreatesPrivateOffers;
use Tests\TestCase;

/**
 * Someone arriving from a private-offer link: create account -> business -> CLAIM the offer (card on Stripe) -> verify email.
 * There is no sign-in button on the offer page for a new customer, the two signup steps wear the offer's own design, and the
 * verification email waits until the payment method is on file.
 */
class PrivateOfferSignupFlowTest extends TestCase
{
    use RefreshDatabase;
    use CreatesPrivateOffers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bindFakeStripe();
        $this->ensureRequiredAppConfigRowsExist();
        $this->platformAdminId();
        config([
            'platform_billing.allow_public_trials' => false,
            'account.can_register' => true, 'account.verify_account' => true, 'platform_billing.private_offers_enabled' => true,
            'services.google.active' => true, 'services.google.client_id' => 'test-client',
        ]);
        $this->sellableTier(WorkspacePlanTier::Growth, null, '100.00');
    }

    public function test_the_offer_page_has_one_way_in_for_a_new_customer_and_no_sign_in_button(): void
    {
        $created = $this->makeOffer(['customer_email' => 'buyer@example.test']);

        $this->get(route('offers.show', ['token' => $created['token']]))->assertOk()
            ->assertSee('data-role="offer-sign-up"', false)
            ->assertSee('Create an account')
            ->assertDontSee('data-role="offer-sign-in"', false)
            ->assertDontSee('Sign in to claim');
    }

    public function test_the_two_steps_then_straight_to_the_claim_page_with_the_verification_email_held_back(): void
    {
        Notification::fake();
        $created = $this->makeOffer(['customer_email' => 'buyer@example.test']);

        $this->get(route('offers.signup', ['token' => $created['token']]))->assertRedirect(route('register.account'));

        $this->get(route('register.account'))->assertOk()
            ->assertSee('Step 1 of 2')
            ->assertSee('Create your account to open your offer.')
            ->assertSee('Your offer is waiting.')
            ->assertSee('data-role="google-signup"', false)
            ->assertSee('Already have an account?')
            ->assertDontSee('password_confirmation');

        // One password field, no confirmation.
        $this->post(route('register.account.store'), ['first_name' => 'Bea', 'last_name' => 'Buyer', 'email' => 'buyer@example.test', 'password' => 'a-long-password'])
            ->assertRedirect(route('register.business'));

        $this->get(route('register.business'))->assertOk()
            ->assertSee('Step 2 of 2')
            ->assertSee('Tell us about your business.')
            ->assertSee('Photo booth rentals')
            ->assertSee('Almost open.');

        $this->post(route('register.business.store'), ['business_name' => 'Buyer Booths', 'offering' => '360_booth', 'country_code' => 'US', 'timezone' => 'America/Chicago'])
            ->assertRedirect(route('offers.show', ['token' => $created['token']]));

        $user = User::query()->where('email', 'buyer@example.test')->sole();
        $this->assertNull($user->email_verified_at);
        $this->assertSame(1, Workspace::query()->count());
        $this->assertSame(0, PlatformSubscription::query()->count(), 'Nothing is bought until the offer is accepted.');
        Notification::assertNothingSent();   // verification comes after the payment method

        // The very next page is the claim page, not a verification gate.
        $this->get(route('offers.show', ['token' => $created['token']]))->assertOk()
            ->assertSee('Your special offer is ready.')
            ->assertSee('data-role="offer-accept-form"', false)
            ->assertDontSee('data-role="offer-needs-verification"', false);
    }

    public function test_an_offer_bound_to_an_email_refuses_another_address_on_the_email_form_too(): void
    {
        $created = $this->makeOffer(['customer_email' => 'buyer@example.test']);
        $this->get(route('offers.signup', ['token' => $created['token']]));

        $this->post(route('register.account.store'), ['first_name' => 'Mal', 'email' => 'mallory@example.test', 'password' => 'a-long-password'])
            ->assertRedirect(route('register.account'))
            ->assertSessionHasErrors('email');
        $this->assertNull(session('v1_signup_draft.account'));
    }

    public function test_google_on_an_address_that_already_has_an_unverified_account_says_why_instead_of_bad_credentials(): void
    {
        $this->unpaidCustomer('buyer@example.test', verified: false);   // an account made earlier with a password, never verified
        $created = $this->makeOffer(['customer_email' => 'buyer@example.test']);
        $this->get(route('offers.signup', ['token' => $created['token']]));

        $google = (new SocialiteUser())->setRaw(['sub' => 'g-1', 'email' => 'buyer@example.test', 'email_verified' => true, 'given_name' => 'Bea', 'family_name' => 'Buyer'])
            ->map(['id' => 'g-1', 'nickname' => null, 'name' => 'Bea Buyer', 'email' => 'buyer@example.test', 'avatar' => null]);
        $provider = \Mockery::mock(\Laravel\Socialite\Contracts\Provider::class);
        $provider->shouldReceive('redirect')->andReturn(redirect('https://accounts.google.test/o/oauth2/auth'));
        $provider->shouldReceive('user')->andReturn($google);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->get(route('register.google'))->assertRedirect();
        $this->get(route('social.callback', 'google'))
            ->assertRedirect(route('register.account'))
            ->assertSessionHas('message', 'An account with this email already exists. Sign in with your email and password instead.');
    }
}
