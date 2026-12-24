<?php

namespace Tests\Feature\Website;

use App\Enums\Website\WebsiteDomainStatus;
use App\Http\Middleware\VerifyCsrfToken;
use App\Library\Domains\DomainReservations;
use App\Library\Website\Domains\DnsVerifier;
use App\Library\Website\Domains\ServerDomainAdoption;
use App\Library\Website\Domains\WebsiteDomainService;
use App\Library\Website\WebsiteFormPresets;
use App\Library\Website\WebsitePublisher;
use App\Models\PlatformAdminAction;
use App\Models\Role;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteDomain;
use App\Models\WebsiteForm;
use App\Models\WebsiteFormSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Website\Concerns\CreatesWebsiteFixtures;
use Tests\TestCase;

/**
 * Adopting a domain already set up on the server (website-domains:adopt). DNS is a double and HTTPS is Http::fake():
 * the fake web server answers the one-time challenge by reading the real file under public/.
 */
class ServerDomainAdoptionTest extends TestCase
{
    use CreatesWebsiteFixtures;
    use RefreshDatabase;

    private const DOMAIN = 'adopt-me.test';

    private const IP = '203.0.113.10';

    /** @var array<string, list<string>> */
    private array $ipv4 = [self::DOMAIN => [self::IP]];

    /** @var list<string> */
    private array $ipv6 = [];

    private bool $wwwIsCname = true;

    private bool $servesOurFiles = true;

    private bool $wwwRedirects = true;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.forge.a_record_ip' => self::IP, 'services.forge.cname_zone' => 'domains.example-platform.test']);

        $dns = \Mockery::mock(DnsVerifier::class);
        $dns->shouldReceive('ipv4Addresses')->andReturnUsing(fn (string $host) => $this->ipv4[$host] ?? []);
        $dns->shouldReceive('ipv6Addresses')->andReturnUsing(fn () => $this->ipv6);
        // www points at the apex: exactly the pre-existing record that the customer flow can never accept.
        $dns->shouldReceive('hasCnameTo')->andReturnUsing(fn (string $host, string $target) => $this->wwwIsCname && $target === self::DOMAIN);
        $dns->shouldReceive('hasARecord')->andReturn(true);
        $this->app->instance(DnsVerifier::class, $dns);

        Http::fake(function (Request $request) {
            $parts = parse_url($request->url());

            if (str_starts_with($parts['host'], 'www.')) {
                return $this->wwwRedirects
                    ? Http::response('', 301, ['Location' => 'https://'.substr($parts['host'], 4).$parts['path']])
                    : Http::response('', 200);
            }

            $file = public_path(ltrim($parts['path'], '/'));

            return $this->servesOurFiles && is_file($file) ? Http::response(file_get_contents($file), 200) : Http::response('nope', 404);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(public_path('.well-known/motiongrove-adopt'));

        parent::tearDown();
    }

    /** @return array{0: \App\Models\Business, 1: Website} */
    private function published(array $sections = []): array
    {
        [, $business] = $this->entitledTenant();
        $website = $this->createWebsite($business);
        $this->homePage($website, $sections === [] ? [] : ['sections' => $sections]);
        app(WebsitePublisher::class)->publish($website, $this->platformAdminId());

        return [$business, $website->refresh()];
    }

    /** The record the owner's own "Connect domain" left waiting for a CNAME that will never come. */
    private function stuckRow(Website $website): WebsiteDomain
    {
        $row = $website->domains()->create([
            'domain' => self::DOMAIN, 'is_primary' => true, 'status' => WebsiteDomainStatus::PendingVerification,
            'verification_token' => 'stucktoken', 'attempts' => 7, 'next_attempt_at' => now()->addMinutes(10),
        ]);
        app(DomainReservations::class)->claim(self::DOMAIN, DomainReservations::WEBSITE, $row->id);
        app(DomainReservations::class)->claim('www.'.self::DOMAIN, DomainReservations::WEBSITE_WWW, $row->id);

        return $row;
    }

    private function platformOwner(): User
    {
        $this->platformAdminId();
        $owner = User::create([
            'first_name' => 'Pat', 'last_name' => 'Owner', 'email' => 'owner@example.test', 'status' => true,
            'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin',
        ]);
        $role = Role::create(['name' => 'administrator', 'status' => true]);
        $role->permissions()->create(['name' => 'view workspace']);
        $owner->roles()->save($role);

        return $owner;
    }

    private function adopt($business, $website, array $options = []): int
    {
        return Artisan::call('website-domains:adopt', array_merge([
            'domain' => self::DOMAIN, '--business' => $business->uid, '--website' => $website->uid, '--actor' => 'owner@example.test',
        ], $options));
    }

    private function apply(): array
    {
        return ['--apply' => true, '--reason' => 'SSL issued by hand', '--confirm' => self::DOMAIN];
    }

    private function reservations(): array
    {
        return DB::table('domain_reservations')->orderBy('domain')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_a_dry_run_reports_every_check_and_writes_nothing(): void
    {
        $this->platformOwner();
        [$business, $website] = $this->published();
        $row = $this->stuckRow($website);
        $before = [$row->fresh()->getAttributes(), $this->reservations()];

        $this->assertSame(0, $this->adopt($business, $website));
        $this->assertStringContainsString('Dry run', Artisan::output());
        $this->assertSame($before, [$row->fresh()->getAttributes(), $this->reservations()]);
        $this->assertSame(0, PlatformAdminAction::count());
        $this->assertSame([], File::files(public_path('.well-known/motiongrove-adopt'), true), 'The one-time file is removed.');
    }

    public function test_apply_activates_the_stuck_record_without_inventing_a_dns_proof_and_keeps_reservations(): void
    {
        $owner = $this->platformOwner();
        [$business, $website] = $this->published();
        $row = $this->stuckRow($website);
        $reservations = $this->reservations();

        $this->assertSame(0, $this->adopt($business, $website, $this->apply()), Artisan::output());

        $row->refresh();
        $this->assertSame(WebsiteDomainStatus::Active, $row->status);
        $this->assertTrue($row->is_primary);
        $this->assertFalse($row->dns_cname_ok);
        $this->assertNull($row->verified_at);
        $this->assertNull($row->forge_domain_id);
        $this->assertSame($reservations, $this->reservations());

        $log = PlatformAdminAction::sole();
        $this->assertSame([$owner->id, 'website_domain.adopted', $row->uid, 'SSL issued by hand'], [$log->actor_user_id, $log->action, $log->subject_ref, $log->reason]);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'forge.laravel.com'));

        // Served on the apex, www redirects to it, and the customer's own domain is canonical.
        $this->get('http://'.self::DOMAIN.'/')->assertOk()->assertSee('<link rel="canonical" href="https://'.self::DOMAIN.'/">', false);
        $this->get('http://www.'.self::DOMAIN.'/?a=1')->assertStatus(301)->assertRedirect('https://'.self::DOMAIN.'/?a=1');
    }

    public function test_background_processing_never_deactivates_an_adopted_domain(): void
    {
        $this->platformOwner();
        [$business, $website] = $this->published();
        $this->stuckRow($website);
        $this->adopt($business, $website, $this->apply());

        $this->travel(2)->days();
        Artisan::call('website-domains:process');
        Artisan::call('website-domains:recover');

        $this->assertSame(WebsiteDomainStatus::Active, WebsiteDomain::sole()->status);
    }

    public function test_apply_can_create_the_record_and_rollback_removes_it_again(): void
    {
        $this->platformOwner();
        [$business, $website] = $this->published();

        $this->assertSame(0, $this->adopt($business, $website, $this->apply()), Artisan::output());
        $this->assertCount(2, $this->reservations());

        $this->assertSame(0, $this->adopt($business, $website, ['--rollback' => true] + $this->apply()), Artisan::output());
        $this->assertSame(0, WebsiteDomain::count());
        $this->assertSame([], $this->reservations());
    }

    public function test_rollback_restores_the_earlier_record_exactly_and_is_dry_by_default(): void
    {
        $this->platformOwner();
        [$business, $website] = $this->published();
        $row = $this->stuckRow($website);
        $before = collect($row->fresh()->getAttributes())->except('updated_at')->all();
        $reservations = $this->reservations();
        $this->adopt($business, $website, $this->apply());

        $this->assertSame(0, $this->adopt($business, $website, ['--rollback' => true]));
        $this->assertSame(WebsiteDomainStatus::Active, $row->fresh()->status);

        $this->assertSame(0, $this->adopt($business, $website, ['--rollback' => true] + $this->apply()), Artisan::output());
        $this->assertSame($before, collect($row->fresh()->getAttributes())->except('updated_at')->all());
        $this->assertSame($reservations, $this->reservations());

        // Nothing left to undo.
        $this->assertSame(1, $this->adopt($business, $website, ['--rollback' => true] + $this->apply()));
    }

    public function test_removing_an_adopted_domain_never_deletes_forge_resources_left_by_a_failed_attempt(): void
    {
        $this->platformOwner();
        [$business, $website] = $this->published();
        $row = $this->stuckRow($website);
        $ids = ['forge_domain_id' => 'fd-1', 'www_forge_domain_id' => 'fd-2', 'certificate_reference' => 'c-1', 'www_certificate_reference' => 'c-2'];
        $row->forceFill(['status' => WebsiteDomainStatus::Failed] + $ids)->save();

        $this->assertSame(0, $this->adopt($business, $website, $this->apply()), Artisan::output());
        $this->assertSame(0, $this->adopt($business, $website, ['--rollback' => true] + $this->apply()), Artisan::output());
        $this->assertSame($ids, $row->fresh()->only(array_keys($ids)));

        $this->adopt($business, $website, $this->apply());
        app(WebsiteDomainService::class)->remove($website, $row->fresh());

        $this->assertSame(0, WebsiteDomain::count());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'forge.laravel.com'));
    }

    public function test_a_worker_claiming_the_record_during_inspection_blocks_adoption(): void
    {
        $owner = $this->platformOwner();
        [$business, $website] = $this->published();
        $row = $this->stuckRow($website);
        $adoption = app(ServerDomainAdoption::class);
        $plan = $adoption->inspect(self::DOMAIN, $business->uid, $website->uid);
        $this->assertTrue($plan['ok']);
        $row->forceFill(['processing_until' => now()->addMinutes(5)])->save();

        try {
            $adoption->adopt($plan, $owner, 'reason');
            $this->fail('Adopted a row a worker holds.');
        } catch (\RuntimeException) {
            $this->assertSame(WebsiteDomainStatus::PendingVerification, $row->fresh()->status);
        }
    }

    public function test_rollback_keeps_a_primary_for_a_domain_that_went_live_afterwards(): void
    {
        $this->platformOwner();
        [$business, $website] = $this->published();
        $this->adopt($business, $website, $this->apply());
        $later = $website->domains()->create(['domain' => 'later.test', 'is_primary' => false, 'status' => WebsiteDomainStatus::Active, 'verification_token' => 't']);

        $this->assertSame(0, $this->adopt($business, $website, ['--rollback' => true] + $this->apply()), Artisan::output());

        $this->assertTrue($later->fresh()->is_primary);
        $this->get('http://later.test/')->assertOk();
    }

    public function test_rollback_never_leaves_two_primaries_after_the_owner_chose_another(): void
    {
        $this->platformOwner();
        [$business, $website] = $this->published();
        $first = $website->domains()->create(['domain' => 'first.test', 'is_primary' => true, 'status' => WebsiteDomainStatus::PendingVerification, 'verification_token' => 't']);
        $this->adopt($business, $website, $this->apply());
        $first->update(['status' => WebsiteDomainStatus::Active]);
        $chosen = $website->domains()->create(['domain' => 'chosen.test', 'status' => WebsiteDomainStatus::Active, 'verification_token' => 'u']);
        app(WebsiteDomainService::class)->makePrimary($website, $chosen);

        $this->assertSame(0, $this->adopt($business, $website, ['--rollback' => true] + $this->apply()), Artisan::output());

        $this->assertSame([$chosen->id], $website->domains()->where('is_primary', true)->pluck('id')->all());
    }

    public function test_only_a_platform_owner_with_a_reason_and_confirmation_can_apply(): void
    {
        $this->platformOwner();
        [$business, $website] = $this->published();
        $plain = User::find($this->platformAdminId());

        $this->assertSame(1, $this->adopt($business, $website, ['--actor' => $plain->email] + $this->apply()), 'An admin without the permission.');
        $this->assertSame(1, $this->adopt($business, $website, ['--actor' => 'nobody@example.test'] + $this->apply()));
        $this->assertSame(1, $this->adopt($business, $website, ['--apply' => true, '--reason' => 'x']));
        $this->assertSame(1, $this->adopt($business, $website, ['--apply' => true, '--confirm' => self::DOMAIN]));
        $this->assertSame(0, WebsiteDomain::count());
    }

    public function test_another_tenants_claim_is_never_taken_over(): void
    {
        $this->platformOwner();
        [$business, $website] = $this->published();
        [$otherBusiness, $otherWebsite] = $this->published();
        $row = $this->stuckRow($otherWebsite);

        $this->assertSame(1, $this->adopt($business, $website, $this->apply()));
        $this->assertStringContainsString('another website', Artisan::output());
        // A website named under the wrong business is refused too.
        $this->assertSame(1, $this->adopt($business, $otherWebsite, $this->apply()));
        $this->assertSame(WebsiteDomainStatus::PendingVerification, $row->fresh()->status);

        $row->delete();
        $otherWebsite->domains()->create(['domain' => 'www.'.self::DOMAIN, 'status' => WebsiteDomainStatus::PendingVerification, 'verification_token' => 'x']);
        $this->assertSame(1, $this->adopt($business, $website, $this->apply()));
        $this->assertStringContainsString('www version', Artisan::output());
    }

    public function test_each_failed_server_check_blocks_activation(): void
    {
        $this->platformOwner();
        [$business, $website] = $this->published();
        $this->stuckRow($website);

        $breakages = [
            fn () => $this->ipv4 = [self::DOMAIN => ['198.51.100.7']],
            fn () => $this->ipv4 = [self::DOMAIN => [self::IP, '198.51.100.7']],
            fn () => $this->wwwIsCname = false,
            fn () => $this->ipv6 = ['2001:db8::1'],
            fn () => $this->servesOurFiles = false,
            fn () => $this->wwwRedirects = false,
        ];

        foreach ($breakages as $number => $break) {
            [$this->ipv4, $this->ipv6, $this->wwwIsCname, $this->servesOurFiles, $this->wwwRedirects] = [[self::DOMAIN => [self::IP]], [], true, true, true];
            $break();

            $this->assertSame(1, $this->adopt($business, $website, $this->apply()), "breakage {$number}");
            $this->assertSame(WebsiteDomainStatus::PendingVerification, WebsiteDomain::sole()->status);
        }
    }

    public function test_an_unpublished_website_and_platform_hostnames_are_refused(): void
    {
        $this->platformOwner();
        [, $business] = $this->entitledTenant();
        $website = $this->createWebsite($business);
        $this->assertSame(1, $this->adopt($business, $website, $this->apply()));

        config(['marketing.hosts' => [self::DOMAIN]]);
        [$live, $published] = $this->published();
        $this->assertSame(1, $this->adopt($live, $published, $this->apply()));
        $this->assertSame(0, WebsiteDomain::count());
    }

    public function test_the_live_check_passes_a_working_domain_and_names_what_is_broken(): void
    {
        [, $website] = $this->published();
        $website->domains()->create(['domain' => 'live.test', 'is_primary' => true, 'status' => WebsiteDomainStatus::Active, 'verification_token' => 't']);
        $page = '<link rel="canonical" href="https://live.test/"><script type="application/json" id="mg-analytics-config"></script>';

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response('<html></html>')]);

        $this->assertSame(1, Artisan::call('website-domains:check-live', ['domain' => 'live.test']));
        $this->assertStringContainsString('canonical URL', Artisan::output());

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn (Request $request) => match (true) {
            $request->url() === 'https://www.live.test/' => Http::response('', 301, ['Location' => 'https://live.test/']),
            str_ends_with($request->url(), 'robots.txt') => Http::response("Sitemap: https://live.test/sitemap.xml\n"),
            str_ends_with($request->url(), 'sitemap.xml') => Http::response('<loc>https://live.test/</loc>'),
            default => Http::response($page),
        });

        $this->assertSame(0, Artisan::call('website-domains:check-live', ['domain' => 'live.test']), Artisan::output());
    }

    public function test_the_live_check_expects_no_sitemap_when_every_page_is_hidden_from_search(): void
    {
        [, $business] = $this->entitledTenant();
        $website = $this->createWebsite($business);
        $this->homePage($website, ['noindex' => true]);
        app(WebsitePublisher::class)->publish($website, $this->platformAdminId());
        $website->domains()->create(['domain' => 'hidden.test', 'is_primary' => true, 'status' => WebsiteDomainStatus::Active, 'verification_token' => 't']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn (Request $request) => match (true) {
            $request->url() === 'https://www.hidden.test/' => Http::response('', 301, ['Location' => 'https://hidden.test/']),
            str_ends_with($request->url(), 'robots.txt') => Http::response("User-agent: *\nDisallow:\n"),
            str_ends_with($request->url(), 'sitemap.xml') => Http::response('', 404),
            default => Http::response('<link rel="canonical" href="https://hidden.test/"><script id="mg-analytics-config"></script>'),
        });

        $this->assertSame(0, Artisan::call('website-domains:check-live', ['domain' => 'hidden.test']), Artisan::output());
    }

    /** CSRF is normally skipped under PHPUnit, which is how an empty token on custom domains went unnoticed. */
    public function test_the_quote_form_on_a_custom_domain_submits_with_csrf_enforced(): void
    {
        $this->app->instance(VerifyCsrfToken::class, new class($this->app, $this->app['encrypter']) extends VerifyCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        config(['session.domain' => '.getmotiongrove.test']);

        [, $business] = $this->entitledTenant();
        \App\Models\BusinessLocation::create(['business_id' => $business->id, 'name' => 'Main', 'service_mode' => 'storefront', 'country_code' => 'US']);
        $website = $this->createWebsite($business);
        $form = $website->forms()->create([
            'business_id' => $business->id, 'type' => WebsiteForm::TYPE_QUOTE_REQUEST, 'name' => 'Quote',
            'fields' => WebsiteFormPresets::photoBoothQuoteRequest(), 'submit_label' => 'Send',
            'location_id' => \App\Models\BusinessLocation::where('business_id', $business->id)->value('id'),
        ]);
        $this->homePage($website, ['sections' => [$this->section('hero'), $this->section('form', ['form_uid' => $form->uid])]]);
        $this->subPage($website, 'about');
        app(WebsitePublisher::class)->publish($website, $this->platformAdminId());
        $website->domains()->create(['domain' => 'forms.test', 'is_primary' => true, 'status' => WebsiteDomainStatus::Active, 'verification_token' => 't']);

        $this->assertSame([], $this->get('http://forms.test/about')->assertOk()->headers->getCookies(), 'Pages without a form stay cookie-free.');

        config(['google_ads.attribution.capture_enabled' => true]);
        $tagged = $this->get('http://forms.test/about?gclid=abc123def456')->assertOk();
        $this->assertNotNull(collect($tagged->headers->getCookies())->first(fn ($c) => $c->getName() === 'bos_at_first'), 'An ad arrival is captured.');

        $page = $this->get('http://forms.test/')->assertOk();
        preg_match('/name="_token" value="([^"]+)"/', $page->getContent(), $token);
        preg_match('/action="https?:\/\/forms\.test([^"]+)"/', $page->getContent(), $action);
        $this->assertNotEmpty($token, 'The form carries a security token.');
        $cookie = collect($page->headers->getCookies())->first(fn ($c) => $c->getName() === config('session.cookie'));
        $this->assertNull($cookie->getDomain(), 'Host-only: a platform SESSION_DOMAIN must not break it.');

        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        $this->post('http://forms.test'.$action[1], ['name' => 'No Token'])->assertStatus(419);
        $this->post('http://forms.test'.$action[1], ['_token' => $token[1], 'name' => 'Jane Visitor', 'phone' => '5551234567'])->assertRedirect();

        $this->assertSame(1, WebsiteFormSubmission::where('website_form_id', $form->id)->count());
        $this->get('http://forms.test/')->assertSee('Thanks — we received your request');
    }
}
