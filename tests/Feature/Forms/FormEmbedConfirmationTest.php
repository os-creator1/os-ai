<?php

namespace Tests\Feature\Forms;

use App\Library\Forms\Embed\EmbedConfirmation;
use App\Models\FormDeployment;
use App\Models\FormSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Forms\Concerns\CreatesFormsFixtures;
use Tests\TestCase;

/**
 * The embedded confirmation's owner-configured sections (answer rows, next steps, buttons) and the rule that one
 * visitor's answers are never shown to another.
 */
class FormEmbedConfirmationTest extends TestCase
{
    use CreatesFormsFixtures;
    use RefreshDatabase;

    private FormDeployment $deployment;

    private $owner;

    private $business;

    private $workspace;

    private $form;

    private $location;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->owner, $this->business, $this->workspace] = $this->formsTenant();
        $this->location = $this->formsLocation($this->business, 'Downtown');
        [$this->form, $this->deployment] = $this->liveForm($this->business, $this->location, ['name' => 'Check availability', 'success_message' => 'Thank you. We will confirm shortly.']);
    }

    private function configure(array $input): void
    {
        $this->authenticateAs($this->owner);
        $this->post($this->formsRoute('locations.embed-confirmation', $this->workspace, $this->business, [$this->form->uid, $this->location->uid]), $input)
            ->assertRedirect()->assertSessionDoesntHaveErrors();
    }

    private function fullConfig(): array
    {
        return [
            'summary' => ['event_date', '', 'message', 'your_name', 'event_type'],
            'steps' => [
                ['title' => 'We confirm your date', 'text' => 'You hear from us within one business day.'],
                ['title' => '', 'text' => ''],
                ['title' => 'You get your options', 'text' => ''],
            ],
            'actions' => ['primary' => ['label' => 'Browse our booths', 'url' => 'https://example.com/booths'], 'secondary' => ['label' => 'Text us', 'url' => 'sms:+14165550100']],
        ];
    }

    /** Submits as a visitor and returns the redirect target (the embedded confirmation address). */
    private function submitAs(array $answers): string
    {
        $url = route('public.forms.submit', ['deploymentUid' => $this->deployment->uid, 'embed' => 1]);
        $response = $this->post($url, $this->submitInput($this->deployment, $answers));
        $response->assertRedirect();

        return (string) $response->headers->get('Location');
    }

    public function test_only_the_selected_fields_show_in_the_owners_order_with_the_visitors_answers_and_empty_answers_are_skipped(): void
    {
        $this->configure($this->fullConfig());

        $html = $this->get($this->submitAs(['your_name' => 'Dana Smith', 'message' => '', 'event_date' => '2030-12-17', 'phone' => '+1 (416) 555-0111', 'email' => 'dana@example.test']))->assertOk()->getContent();

        $this->assertStringContainsString('Thanks, Dana. Request received.', $html);
        $this->assertMatchesRegularExpression('#<dt>Event date</dt><dd>Tue, Dec 17, 2030</dd>.*<dt>Your name</dt><dd>Dana Smith</dd>.*<dt>Event type</dt><dd>Wedding</dd>#s', $html);
        $this->assertStringNotContainsString('<dt>Message</dt>', $html, 'an empty answer is skipped');
        $this->assertStringNotContainsString('<dt>Phone</dt>', $html, 'unselected fields never appear');
        $this->assertStringNotContainsString('dana@example.test', $html);
        $this->assertStringNotContainsString('555-0111', $html);
    }

    public function test_one_visitor_never_sees_anothers_answers_including_after_a_refresh(): void
    {
        $this->configure($this->fullConfig());
        $a = $this->submitAs(['your_name' => 'Alice Alpha', 'phone' => '+1 (416) 555-0001', 'email' => 'alice@example.test']);
        $b = $this->submitAs(['your_name' => 'Bruno Beta', 'phone' => '+1 (416) 555-0002', 'email' => 'bruno@example.test']);

        foreach ([1, 2] as $_refresh) {
            $this->get($a)->assertOk()->assertSee('Alice Alpha')->assertDontSee('Bruno Beta')->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->get($b)->assertOk()->assertSee('Bruno Beta')->assertDontSee('Alice Alpha');
    }

    public function test_a_bare_forged_swapped_other_deployment_or_expired_address_shows_no_answers(): void
    {
        $this->configure($this->fullConfig());
        $a = $this->submitAs(['your_name' => 'Alice Alpha']);
        $b = $this->submitAs(['your_name' => 'Bruno Beta']);
        $uidA = FormSubmission::where('form_deployment_id', $this->deployment->id)->orderBy('id')->value('uid');
        $uidB = FormSubmission::where('form_deployment_id', $this->deployment->id)->orderByDesc('id')->value('uid');
        $thanks = route('public.forms.thanks', ['deploymentUid' => $this->deployment->uid]);

        $this->get($thanks.'?embed=1&s='.$uidA)->assertOk()->assertDontSee('Alice Alpha')->assertDontSee('data-role="confirmation-summary"', false);
        $this->get($thanks.'?s='.$uidA)->assertOk()->assertDontSee('Alice Alpha');
        // A's signature carried to B's submission id: the signature no longer matches.
        $this->get(str_replace($uidA, $uidB, $a))->assertOk()->assertDontSee('Bruno Beta')->assertDontSee('data-role="confirmation-summary"', false);
        // Another deployment never resolves this deployment's submission.
        [, $other] = $this->liveForm($this->business, $this->formsLocation($this->business, 'Uptown'), ['name' => 'Other form']);
        $this->get(route('public.forms.thanks', ['deploymentUid' => $other->uid, 's' => $uidA, 'embed' => 1]))->assertOk()->assertDontSee('Alice Alpha');

        $this->travel(16)->minutes();
        $this->get($a)->assertOk()->assertDontSee('Alice Alpha')->assertDontSee('data-role="confirmation-summary"', false);
    }

    public function test_only_populated_steps_render_in_sequence_and_a_button_needs_both_label_and_destination(): void
    {
        $config = $this->fullConfig();
        $config['actions']['secondary'] = ['label' => 'Text us', 'url' => ''];
        $this->configure($config);

        $html = $this->get($this->submitAs([]))->assertOk()->getContent();

        $this->assertStringContainsString('What happens next', $html);
        $this->assertStringContainsString('<span class="pf-num">1</span>', $html);
        $this->assertStringContainsString('<span class="pf-num">2</span>', $html);
        $this->assertStringNotContainsString('<span class="pf-num">3</span>', $html, 'the blank step is skipped and the rest renumbered');
        $this->assertStringContainsString('You hear from us within one business day.', $html);
        $this->assertStringContainsString('class="pf-act pf-act-primary" href="https://example.com/booths"', $html);
        $this->assertStringNotContainsString('class="pf-act pf-act-secondary"', $html);
    }

    public function test_an_unsafe_button_destination_is_refused_and_nothing_is_saved(): void
    {
        $this->authenticateAs($this->owner);
        $url = $this->formsRoute('locations.embed-confirmation', $this->workspace, $this->business, [$this->form->uid, $this->location->uid]);

        foreach (['javascript:alert(1)', 'http://example.com', 'https://user:pw@example.com/x', 'data:text/html,x'] as $bad) {
            $this->post($url, ['actions' => ['primary' => ['label' => 'Go', 'url' => $bad]]])->assertSessionHasErrors('forms');
        }
        $this->assertNull($this->deployment->fresh()->embed_confirmation);
        $this->assertNull(EmbedConfirmation::destination('javascript:alert(1)'));
        $this->assertSame('tel:+14165550100', EmbedConfirmation::destination('tel:+14165550100'));
    }

    public function test_a_field_the_form_does_not_collect_cannot_be_selected(): void
    {
        $this->configure(['summary' => ['not_a_field', 'your_name']]);

        $this->assertSame(['your_name'], $this->deployment->fresh()->embed_confirmation['summary']);
    }

    public function test_an_unconfigured_deployment_keeps_the_compact_confirmation_with_its_thank_you_message(): void
    {
        $html = $this->get($this->submitAs([]))->assertOk()->getContent();

        $this->assertStringContainsString('Thank you. We will confirm shortly.', $html);
        $this->assertStringContainsString('Request received', $html);
        foreach (['class="pf-sum"', 'class="pf-next"', 'class="pf-acts"', 'pf-done pf-done-full', 'Thanks, Ada'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
    }

    public function test_the_standalone_redirect_is_unsigned_and_unchanged_and_the_embed_keeps_the_focus_and_height_reporting(): void
    {
        $this->configure($this->fullConfig());
        $standalone = $this->post(route('public.forms.submit', [$this->deployment->uid]), $this->submitInput($this->deployment));
        $standalone->assertRedirect();
        $this->assertStringNotContainsString('signature', (string) $standalone->headers->get('Location'));

        $html = $this->get($this->submitAs([]))->getContent();
        $this->assertStringContainsString("getElementById('pf-confirmation')", $html);
        $this->assertStringContainsString('motiongrove:form_height', $html);
        $this->assertStringContainsString('<meta name="referrer" content="no-referrer">', $html);
    }
}
