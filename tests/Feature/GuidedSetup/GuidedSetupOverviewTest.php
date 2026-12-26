<?php

namespace Tests\Feature\GuidedSetup;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

class GuidedSetupOverviewTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();
    }

    public function test_one_card_says_what_was_found_what_is_left_and_what_to_do_next(): void
    {
        [, $business] = $this->owner();
        $this->boothSite();
        $session = $this->startSetup($business->uid);
        $show = fn () => $this->get(route('customer.guided-setup.show', ['session' => $session->uid]))->assertOk();

        $show()->assertSee('At a glance')->assertSee('Share your website');

        $this->post(route('customer.guided-setup.website', ['session' => $session->uid]), ['url' => 'https://snapbooth.example'])->assertRedirect();
        $show()->assertSee('2 packages')->assertSee('Confirm what we found')->assertSee('Will be created')->assertSee('Optional connections');

        $this->post(route('customer.guided-setup.confirm-all', ['session' => $session->uid]))->assertRedirect();
        // The address that was read is offered as one tap, not asked for again.
        $show()->assertDontSee('Confirm what we found')->assertSee('data-overview="found"', false);
        $planner = app(\App\Library\GuidedSetup\Conversation\QuestionPlanner::class);
        for ($i = 0; $i < 8 && ($key = $planner->next($session->fresh())['key'] ?? null) !== 'inquiry_email'; $i++) {
            $this->post(route('customer.guided-setup.skip', ['session' => $session->uid]), ['key' => $key]);
        }
        $show()->assertSee('Use hello@snapbooth.example');

        $this->post(route('customer.guided-setup.answer', ['session' => $session->uid]), ['key' => 'inquiry_email', 'value' => 'yes'])->assertRedirect();
        $this->assertSame('hello@snapbooth.example', $session->fresh()->answer('inquiry_email'));

        $session->fresh()->forceFill(['playbook_key' => 'photo_booth'])->save();
        $this->post(route('customer.guided-setup.build', ['session' => $session->uid]))->assertRedirect();
        $show()->assertSee('data-overview="done"', false)->assertSee('Switch on what you want')->assertDontSee('Will be created');
    }

    public function test_a_closed_account_with_only_unconfirmed_services_is_sent_to_confirm_them(): void
    {
        [, $business] = $this->owner();
        $business->forceFill(['status' => 'draft'])->save();
        $session = $this->startSetup($business->uid);
        $session->forceFill(['configured_at' => now()])->save();
        app(\App\Library\GuidedSetup\SuggestionStore::class)->propose($session, 'service', ['name' => 'Booth hire'], 'guess');

        $next = app(\App\Library\GuidedSetup\SetupOverview::class)->for(auth()->user(), $session->fresh(),
            app(\App\Library\GuidedSetup\SuggestionStore::class)->live($session)->toBase()->groupBy('field_key'), null, null, collect(), false)['next'];

        $this->assertSame(['Confirm your services', 'gs-cards', null], [$next['label'], $next['anchor'], $next['action']]);
    }
}
