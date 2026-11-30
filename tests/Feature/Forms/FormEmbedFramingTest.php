<?php

namespace Tests\Feature\Forms;

use App\Enums\Forms\FormDeploymentSource;
use App\Enums\Website\WebsiteDomainStatus;
use App\Enums\Website\WebsiteStatus;
use App\Http\Middleware\VerifyCsrfToken;
use App\Library\Forms\Embed\FormWebsiteEmbed;
use App\Library\Forms\FormManager;
use App\Models\Business;
use App\Models\Website;
use App\Models\WebsiteRevision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\Feature\Forms\Concerns\CreatesFormsFixtures;
use Tests\TestCase;

/**
 * A Website-source form is framed by the customer's own domain, and by nobody else: the public form routes answer
 * `frame-ancestors 'self'` plus the exact Active custom-domain origins of the owning Business's published Website.
 */
class FormEmbedFramingTest extends TestCase
{
    use CreatesFormsFixtures;
    use RefreshDatabase;

    private Business $business;

    private $location;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        [$owner, $this->business] = $this->formsTenant();
        $this->userId = (int) $owner->user_id;
        $this->location = $this->formsLocation($this->business, 'Downtown');
        $this->formsPipeline($this->business);
    }

    private function websiteWithDomain(Business $business, string $domain, WebsiteDomainStatus $status = WebsiteDomainStatus::Active, bool $published = true): Website
    {
        $website = Website::create(['business_id' => $business->id, 'name' => 'Site', 'status' => WebsiteStatus::Draft]);

        if ($published) {
            $revision = WebsiteRevision::create(['website_id' => $website->id, 'version_number' => 1, 'snapshot' => ['pages' => []], 'schema_version' => 1, 'created_by' => $this->userId]);
            $website->forceFill(['published_revision_id' => $revision->id])->save();
        }

        $website->domains()->create([
            'domain' => $domain, 'is_primary' => true, 'status' => $status, 'verification_token' => 'token',
            'verified_at' => now(), 'activated_at' => now(),
        ]);

        return $website;
    }

    private function offered(Business $business, $location, FormDeploymentSource $source = FormDeploymentSource::Website)
    {
        $form = $this->makeForm($business, ['name' => 'Quote request'], true);

        return app(FormManager::class)->setDeployment($business, $form, $location, true, $source);
    }

    public function test_the_customers_active_domain_may_frame_its_website_form_and_x_frame_options_is_not_sent(): void
    {
        $reference = $this->offered($this->business, $this->location);
        $this->websiteWithDomain($this->business, 'Quotes.Example.com');

        $response = $this->get(route('public.forms.show', [$reference->uid]))->assertOk();

        $this->assertSame("frame-ancestors 'self' https://quotes.example.com", $response->headers->get('Content-Security-Policy'));
        $this->assertNull($response->headers->get('X-Frame-Options'));
        $this->assertStringNotContainsString('*', (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_the_thank_you_page_and_a_refused_post_carry_the_same_policy(): void
    {
        $reference = $this->offered($this->business, $this->location);
        $this->websiteWithDomain($this->business, 'quotes.example.com');
        $policy = "frame-ancestors 'self' https://quotes.example.com";

        $this->get(route('public.forms.thanks', [$reference->uid]))->assertOk()->assertHeader('Content-Security-Policy', $policy);
        $this->post(route('public.forms.submit', [$reference->uid]), [])->assertHeader('Content-Security-Policy', $policy);
    }

    public function test_an_unverified_domain_and_another_businesses_domain_are_never_authorised(): void
    {
        $reference = $this->offered($this->business, $this->location);
        $this->websiteWithDomain($this->business, 'pending.example.com', WebsiteDomainStatus::PendingVerification);

        [, $other] = $this->formsTenant(\App\Enums\Entitlement\WorkspacePlanTier::Core, 'Other Business');
        $this->websiteWithDomain($other, 'attacker.example.net');

        $this->get(route('public.forms.show', [$reference->uid]))->assertOk()->assertHeader('Content-Security-Policy', "frame-ancestors 'self'");
    }

    public function test_an_unpublished_site_is_not_authorised(): void
    {
        $reference = $this->offered($this->business, $this->location);
        $this->websiteWithDomain($this->business, 'draft.example.com', WebsiteDomainStatus::Active, false);

        $this->get(route('public.forms.show', [$reference->uid]))->assertOk()->assertHeader('Content-Security-Policy', "frame-ancestors 'self'");
    }

    public function test_a_direct_link_form_is_not_framable_by_the_website(): void
    {
        $reference = $this->offered($this->business, $this->location, FormDeploymentSource::DirectLink);
        $this->websiteWithDomain($this->business, 'quotes.example.com');

        $this->get(route('public.forms.show', [$reference->uid]))->assertOk()->assertHeader('Content-Security-Policy', "frame-ancestors 'self'");
    }

    public function test_an_unknown_form_link_is_still_a_404_and_framable_by_nobody(): void
    {
        $this->websiteWithDomain($this->business, 'quotes.example.com');

        $this->get(route('public.forms.show', ['11111111-1111-4111-8111-111111111111']))
            ->assertNotFound()->assertHeader('Content-Security-Policy', "frame-ancestors 'self'");
    }

    public function test_the_customers_domain_is_not_authorised_on_any_other_platform_surface(): void
    {
        $this->websiteWithDomain($this->business, 'quotes.example.com');

        $login = $this->get('/login');

        $this->assertStringNotContainsString('quotes.example.com', (string) $login->headers->get('Content-Security-Policy'));
    }

    public function test_the_embed_carries_a_new_tab_fallback_link_to_the_saved_deployment(): void
    {
        $reference = $this->offered($this->business, $this->location);
        $embed = app(FormWebsiteEmbed::class)->resolve($this->business, $reference->uid);

        $html = view('public.forms._embed', ['embed' => $embed])->render();
        $url = route('public.forms.show', [$reference->uid]);

        $this->assertStringContainsString('<iframe src="'.$url.'"', $html);
        $this->assertStringContainsString('Having trouble viewing the form? <a href="'.$url.'" target="_blank" rel="noopener">Open it here.</a>', $html);
        $this->assertSame(2, substr_count($html, $url));
    }

    public function test_only_the_public_form_paths_are_exempt_from_csrf(): void
    {
        $middleware = new class(app(), app('encrypter')) extends VerifyCsrfToken {
            public function exempt(Request $request): bool
            {
                return $this->inExceptArray($request);
            }
        };

        $uid = '11111111-1111-4111-8111-111111111111';

        $this->assertTrue($middleware->exempt(Request::create('/forms/'.$uid, 'POST')));
        $this->assertFalse($middleware->exempt(Request::create('/forms/'.$uid.'/thanks', 'POST')), 'nested paths stay protected');
        $this->assertFalse($middleware->exempt(Request::create('/forms/'.$uid.'/s/token/page_1', 'POST')));
        $this->assertFalse($middleware->exempt(Request::create('/forms/not-a-uuid', 'POST')));
        $this->assertFalse($middleware->exempt(Request::create('/forms/'.$uid, 'DELETE')));
        $this->assertFalse($middleware->exempt(Request::create('/login', 'POST')));
        $this->assertFalse($middleware->exempt(Request::create('/customer/workspaces/x/businesses/y/website/forms', 'POST')));
        $this->assertFalse($middleware->exempt(Request::create('/admin/forms/'.$uid, 'POST')));
    }

    public function test_other_content_security_policy_directives_are_preserved_and_only_frame_ancestors_is_replaced(): void
    {
        $reference = $this->offered($this->business, $this->location);
        $this->websiteWithDomain($this->business, 'quotes.example.com');
        $request = Request::create('/forms/'.$reference->uid);
        $request->setRouteResolver(fn () => (new \Illuminate\Routing\Route('GET', 'forms/{deploymentUid}', []))->bind($request));

        $response = app(\App\Http\Middleware\FrameFormForAuthorizedWebsite::class)->handle($request, fn () => response('ok')
            ->header('Content-Security-Policy', "default-src 'self'; frame-ancestors 'none'; img-src https:")
            ->header('X-Frame-Options', 'SAMEORIGIN'));

        $this->assertSame(
            ["default-src 'self'; img-src https:; frame-ancestors 'self' https://quotes.example.com"],
            $response->headers->all('Content-Security-Policy'),
        );
        $this->assertNull($response->headers->get('X-Frame-Options'));
    }

    public function test_validation_errors_and_answers_are_in_the_post_response_without_any_session(): void
    {
        $reference = $this->offered($this->business, $this->location);
        $token = \App\Library\Forms\FormOperationToken::issue($reference);

        $response = $this
            ->post(route('public.forms.submit', [$reference->uid]), [
                \App\Library\Forms\FormSubmissionService::TOKEN_FIELD => $token,
                'email' => 'not-an-email',
            ]);

        $response->assertStatus(422)->assertHeader('Content-Security-Policy')->assertSessionMissing('errors');
        $this->assertStringContainsString('data-role="public-form-errors"', $response->getContent());
        $this->assertStringContainsString('value="not-an-email"', $response->getContent());
        $this->assertStringContainsString($token, $response->getContent());
    }

    // ------------------------------------------------------------ external websites (client-hosted)

    private function directDeployment(Business $business, $location)
    {
        return $this->offered($business, $location, FormDeploymentSource::DirectLink);
    }

    private function saveOrigin(Business $business, $deployment, string $input, bool $add = true)
    {
        return app(FormManager::class)->changeExternalOrigin($business, $deployment->form, $deployment->location, $input, $add);
    }

    public function test_a_saved_external_origin_frames_only_that_deployment_with_an_exact_https_origin(): void
    {
        $mine = $this->directDeployment($this->business, $this->location);
        $other = $this->directDeployment($this->business, $this->location);
        [, $origin] = $this->saveOrigin($this->business, $mine, 'https://WWW.Example.com/contact?x=1#top');

        $this->assertSame('https://www.example.com', $origin);
        $this->get(route('public.forms.show', [$mine->uid]))->assertOk()
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self' https://www.example.com");
        $this->assertNull($this->get(route('public.forms.show', [$mine->uid]))->headers->get('X-Frame-Options'));
        $this->get(route('public.forms.show', [$other->uid]))->assertHeader('Content-Security-Policy', "frame-ancestors 'self'");
        $this->get(route('public.forms.thanks', [$mine->uid]))->assertHeader('Content-Security-Policy', "frame-ancestors 'self' https://www.example.com");
    }

    public function test_www_and_non_www_are_separate_origins_and_removal_takes_effect_on_the_next_load(): void
    {
        $dep = $this->directDeployment($this->business, $this->location);
        $this->saveOrigin($this->business, $dep, 'example.com');
        $this->saveOrigin($this->business, $dep, 'https://www.example.com/x');

        $this->get(route('public.forms.show', [$dep->uid]))
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self' https://example.com https://www.example.com");

        $this->saveOrigin($this->business, $dep, 'https://www.example.com', false);

        $this->get(route('public.forms.show', [$dep->uid]))->assertHeader('Content-Security-Policy', "frame-ancestors 'self' https://example.com");
    }

    public function test_a_request_origin_or_referer_never_authorises_a_site(): void
    {
        $dep = $this->directDeployment($this->business, $this->location);

        $this->withHeaders(['Origin' => 'https://evil.example.net', 'Referer' => 'https://evil.example.net/page'])
            ->get(route('public.forms.show', [$dep->uid]))->assertHeader('Content-Security-Policy', "frame-ancestors 'self'");
    }

    public function test_unsafe_inputs_are_refused_and_nothing_is_saved(): void
    {
        $dep = $this->directDeployment($this->business, $this->location);

        foreach (['http://example.com', '*.example.com', 'https://*.example.com', 'javascript:alert(1)', 'https://user:pw@example.com', 'https://10.0.0.1', 'https://localhost', '', 'not a url'] as $bad) {
            try {
                $this->saveOrigin($this->business, $dep, $bad);
                $this->fail('accepted '.$bad);
            } catch (\App\Library\Forms\Exceptions\FormRuleException) {
                $this->assertTrue(true);
            }
        }

        $this->assertEmpty($dep->fresh()->external_origins);
    }

    public function test_another_businesss_deployment_cannot_be_edited_and_origins_do_not_leak_across_tenants(): void
    {
        $mine = $this->directDeployment($this->business, $this->location);
        [, $other] = $this->formsTenant(\App\Enums\Entitlement\WorkspacePlanTier::Core, 'Other Business');
        $theirLocation = $this->formsLocation($other, 'Elsewhere');
        $theirs = $this->directDeployment($other, $theirLocation);
        $this->saveOrigin($other, $theirs, 'https://attacker.example.net');

        $this->get(route('public.forms.show', [$mine->uid]))->assertHeader('Content-Security-Policy', "frame-ancestors 'self'");

        try {
            $this->saveOrigin($this->business, $theirs, 'https://mine.example.com');
            $this->fail('edited another business\'s deployment');
        } catch (\App\Library\Forms\Exceptions\FormRuleException|\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        }

        $this->assertSame(['https://attacker.example.net'], $theirs->fresh()->external_origins);
    }

    public function test_a_disabled_deployment_is_framable_by_nobody_even_with_saved_origins(): void
    {
        $dep = $this->directDeployment($this->business, $this->location);
        $this->saveOrigin($this->business, $dep, 'https://www.example.com');
        app(FormManager::class)->setDeployment($this->business, $dep->form, $this->location, false, FormDeploymentSource::DirectLink);

        $this->get(route('public.forms.show', [$dep->uid]))->assertNotFound()->assertHeader('Content-Security-Policy', "frame-ancestors 'self'");
    }
}
