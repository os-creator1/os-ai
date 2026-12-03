<?php

namespace Tests\Feature\Forms;

use App\Library\Forms\Embed\EmbedAppearance;
use App\Library\Forms\Embed\FormEmbedSnippet;
use App\Library\Forms\FormSubmissionService;
use App\Models\FormDeployment;
use App\Models\FormSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Forms\Concerns\CreatesFormsFixtures;
use Tests\TestCase;

/**
 * Seamless embedding: the saved appearance is resolved server-side for `?embed=1` frames only, survives a validation
 * error, and the confirmation is shown only after the server accepted the submission.
 */
class FormEmbedAppearanceTest extends TestCase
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
        [$this->form, $this->deployment] = $this->liveForm($this->business, $this->location, ['name' => 'Check availability', 'intro' => 'Tell us about your event.', 'success_message' => 'Thank you. We will confirm shortly.']);
    }

    private function saveAppearance(array $input): void
    {
        $this->authenticateAs($this->owner);
        $this->post($this->formsRoute('locations.embed-appearance', $this->workspace, $this->business, [$this->form->uid, $this->location->uid]), $input)
            ->assertRedirect()->assertSessionDoesntHaveErrors();
    }

    private function embedUrl(string $route = 'public.forms.show', array $extra = []): string
    {
        return route($route, ['deploymentUid' => $this->deployment->uid, 'embed' => 1] + $extra);
    }

    public function test_the_owner_saves_the_appearance_and_the_snippet_carries_the_marker_script_and_fallback_height(): void
    {
        $this->saveAppearance(['mode' => 'solid', 'background' => '#0B0B0B', 'text' => 'light', 'controls' => 'dark', 'hide_header' => '1']);

        $this->assertSame(['mode' => 'solid', 'background' => '#0b0b0b', 'text' => 'light', 'controls' => 'dark', 'hide_header' => true], $this->deployment->fresh()->embed_appearance);

        $html = FormEmbedSnippet::html((string) $this->deployment->uid, 'Check availability');
        $this->assertStringContainsString('src="'.e($this->embedUrl()).'"', $html);
        $this->assertStringContainsString('data-deployment-uid="'.$this->deployment->uid.'"', $html);
        $this->assertStringContainsString('height="720"', $html);
        $this->assertStringContainsString('/js/website-form-frame.js" async></script>', $html);

        $this->get($this->formsRoute('edit', $this->workspace, $this->business, [$this->form->uid]))
            ->assertSee('data-role="forms-embed-appearance"', false)->assertSee('embed=1', false);
    }

    public function test_an_invalid_appearance_is_refused_and_nothing_is_stored(): void
    {
        $this->authenticateAs($this->owner);
        $url = $this->formsRoute('locations.embed-appearance', $this->workspace, $this->business, [$this->form->uid, $this->location->uid]);

        $this->post($url, ['mode' => 'solid', 'background' => 'red;}</style>', 'text' => 'dark', 'controls' => 'light'])->assertSessionHasErrors('background');
        $this->assertNull($this->deployment->fresh()->embed_appearance);
    }

    public function test_the_standalone_link_and_an_old_snippet_keep_the_current_appearance_whatever_is_saved(): void
    {
        $this->saveAppearance(['mode' => 'transparent', 'text' => 'light', 'controls' => 'dark', 'hide_header' => '1']);

        $html = $this->get(route('public.forms.show', [$this->deployment->uid]))->assertOk()->getContent();

        $this->assertStringContainsString('class="pf-title">Check availability', $html);
        $this->assertStringContainsString('Tell us about your event.', $html);
        $this->assertStringContainsString('background:var(--pf-bg)', $html);
        $this->assertStringNotContainsString('--pf-ctl-bg', $html);
        $this->assertStringNotContainsString('embed=1', $html);
    }

    public function test_a_transparent_embed_has_no_page_fill_card_shadow_or_padding_and_hides_the_repeated_header(): void
    {
        $this->saveAppearance(['mode' => 'transparent', 'text' => 'light', 'controls' => 'dark', 'hide_header' => '1']);

        $html = $this->get($this->embedUrl())->assertOk()->getContent();

        $this->assertStringContainsString('html,body{margin:0;background:transparent}', $html);
        $this->assertStringContainsString('.pf-shell{max-width:none;padding:0}', $html);
        $this->assertStringContainsString('.pf-card{background:transparent;border:0;border-radius:0;box-shadow:none;padding:0}', $html);
        $this->assertStringNotContainsString('class="pf-title"', $html);
        $this->assertStringNotContainsString('Tell us about your event.', $html);
        $this->assertStringContainsString('--pf-text:#f5f1ea', $html);
        $this->assertStringContainsString('--pf-ctl-bg:#1f2430', $html);
        $this->assertStringContainsString('action="'.route('public.forms.submit', ['deploymentUid' => $this->deployment->uid, 'embed' => 1]).'"', $html);
        $this->assertStringContainsString('name="your_name"', $html, 'the first question is still rendered');
    }

    public function test_a_solid_embed_uses_the_exact_colour_and_light_ink_on_a_light_page_is_independent_of_controls(): void
    {
        $this->saveAppearance(['mode' => 'solid', 'background' => '#1a2b3c', 'text' => 'dark', 'controls' => 'dark']);

        $html = $this->get($this->embedUrl())->assertOk()->getContent();

        $this->assertStringContainsString('html,body{margin:0;background:#1a2b3c}', $html);
        $this->assertStringContainsString('--pf-text:#18202b', $html);
        $this->assertStringContainsString('--pf-ctl-bg:#1f2430', $html);
        $this->assertStringContainsString('class="pf-title"', $html, 'the title is shown unless the owner hides it');
    }

    public function test_the_current_appearance_in_an_embed_keeps_the_card_and_page_colour(): void
    {
        $this->saveAppearance(['mode' => 'current', 'text' => 'light', 'controls' => 'dark']);
        $html = $this->get($this->embedUrl())->assertOk()->getContent();

        $this->assertStringContainsString('html,body{margin:0;background:var(--pf-bg)}', $html);
        $this->assertStringNotContainsString('.pf-card{background:transparent', $html);
        $this->assertStringContainsString('--pf-text:#18202b', $html, 'light ink would be unreadable on the white card, so tones are ignored');
        $this->assertStringContainsString('--pf-ctl-bg:#ffffff', $html);
    }

    public function test_a_validation_error_keeps_the_answers_the_appearance_and_the_embed_marker(): void
    {
        $this->saveAppearance(['mode' => 'solid', 'background' => '#0b0b0b', 'text' => 'light', 'controls' => 'dark', 'hide_header' => '1']);
        $input = $this->submitInput($this->deployment, ['your_name' => 'Testing Person', 'email' => 'not-an-email']);

        $response = $this->post($this->embedUrl('public.forms.submit'), $input);

        $response->assertStatus(422);
        $html = $response->getContent();
        $this->assertStringContainsString('data-role="public-form-errors"', $html);
        $this->assertStringContainsString('value="Testing Person"', $html);
        $this->assertStringContainsString('html,body{margin:0;background:#0b0b0b}', $html);
        $this->assertStringContainsString('embed=1', $html);
        $this->assertStringNotContainsString('data-role="public-form-confirmation"', $html);
        $this->assertSame(0, FormSubmission::count());
    }

    public function test_a_stored_submission_redirects_to_the_embedded_confirmation_which_takes_focus_and_reports_its_height(): void
    {
        $this->saveAppearance(['mode' => 'transparent', 'text' => 'light', 'controls' => 'dark', 'hide_header' => '1']);

        $redirect = $this->post($this->embedUrl('public.forms.submit'), $this->submitInput($this->deployment));
        $redirect->assertRedirect();
        $this->assertSame(1, FormSubmission::count());
        $location = $redirect->headers->get('Location');
        $this->assertStringContainsString('embed=1', $location);

        $html = $this->get($location)->assertOk()->getContent();

        $this->assertStringContainsString('data-role="public-form-confirmation"', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('tabindex="-1"', $html);
        $this->assertStringContainsString("getElementById('pf-confirmation')", $html);
        $this->assertStringContainsString('Thank you. We will confirm shortly.', $html);
        $this->assertStringContainsString('html,body{margin:0;background:transparent}', $html);
        $this->assertStringNotContainsString('name="your_name"', $html, 'the questions are replaced');
        $this->assertStringContainsString('motiongrove:form_height', $html, 'the confirmation reports its own height');
    }

    public function test_a_refused_or_honeypot_submission_never_shows_a_stored_confirmation_and_the_standalone_thanks_is_unchanged(): void
    {
        $standalone = $this->get(route('public.forms.thanks', [$this->deployment->uid]))->assertOk()->getContent();

        $this->assertStringContainsString('data-role="public-form-thanks"', $standalone);
        $this->assertStringContainsString('class="pf-card"', $standalone);
        $this->assertStringNotContainsString('pf-confirmation', $standalone);

        $this->post($this->embedUrl('public.forms.submit'), []) ->assertStatus(422);
        $this->assertSame(0, FormSubmission::count());
    }

    public function test_the_confirmation_mark_falls_back_to_the_text_colour_when_the_accent_would_vanish_on_the_page(): void
    {
        $this->saveAppearance(['mode' => 'solid', 'background' => '#1a3a5c', 'text' => 'light', 'controls' => 'light']);

        $html = $this->get($this->embedUrl('public.forms.thanks'))->assertOk()->getContent();

        $this->assertStringContainsString('--pf-mark:var(--pf-text)', $html);
    }

    public function test_appearance_normalisation_is_closed_and_contrast_helpers_work(): void
    {
        $this->assertSame('current', EmbedAppearance::from(['mode' => 'neon'])->mode);
        $this->assertSame('#ffffff', EmbedAppearance::from(['mode' => 'solid', 'background' => 'url(x)'])->background);
        $this->assertSame('dark', EmbedAppearance::from(null)->text);
        $this->assertSame('#ffffff', EmbedAppearance::readableOn('#0b0b0b'));
        $this->assertSame('#141210', EmbedAppearance::readableOn('#d9b47a'));
        $this->assertGreaterThan(15, EmbedAppearance::contrast('#000000', '#ffffff'));
    }

    public function test_the_frame_height_listener_measures_content_not_the_frame_so_a_short_confirmation_can_shrink(): void
    {
        $partial = file_get_contents(resource_path('views/public/forms/_frame-height.blade.php'));
        $script = file_get_contents(public_path('js/website-form-frame.js'));

        $this->assertStringContainsString('document.body.getBoundingClientRect().height', $partial);
        $this->assertStringNotContainsString('Math.max(document.documentElement', $partial);
        $this->assertStringContainsString('var MIN = 60;', $script);
    }
}
