<?php

namespace Tests\Feature\SiteLeads;

use App\Http\Middleware\TrustHosts;
use App\Library\SiteLeads\StaticSiteHosts;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * A hostname registered under `hosts` in sites/site-leads.json serves its own sites/<key>/site folder at the root,
 * with clean folder URLs and its own 404, and can reach nothing outside that folder. Unregistered hosts are untouched.
 */
class StaticSiteHostTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/static-site-hosts-'.bin2hex(random_bytes(6));

        $this->write('alpha/site/index.html', '<h1>ALPHA home</h1>');
        $this->write('alpha/site/404.html', '<h1>ALPHA not found</h1>');
        $this->write('alpha/site/robots.txt', "User-agent: *\nSitemap: https://alpha.example/sitemap.xml\n");
        $this->write('alpha/site/assets/css/site.css', 'body{color:#111}');
        $this->write('alpha/site/assets/js/site.js', 'console.log("alpha")');
        $this->write('alpha/site/services/index.html', '<h1>ALPHA services</h1>');
        $this->write('alpha/site/.env', 'SECRET=1');
        $this->write('alpha/secret.txt', 'outside the site folder');

        $this->write('beta/site/index.html', '<h1>BETA home</h1>');
        $this->write('beta/site/404.html', '<h1>BETA not found</h1>');
        $this->write('beta/site/robots.txt', "User-agent: *\nDisallow: /private\n");
        $this->write('beta/site/only-beta.txt', 'beta only');

        @symlink($this->root.'/beta/site/only-beta.txt', $this->root.'/alpha/site/link-to-beta.txt');
        @symlink($this->root.'/alpha/secret.txt', $this->root.'/alpha/site/link-to-secret.txt');

        config([
            'site_leads.static_root' => $this->root,
            'site_leads.sites' => [
                'alpha' => ['hosts' => ['alpha.example']],
                'beta' => ['hosts' => ['beta.example']],
                // Not registered for hosting: no hosts key.
                'gamma' => ['origins' => ['https://gamma.example']],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);

        parent::tearDown();
    }

    private function write(string $path, string $contents): void
    {
        $full = $this->root.'/'.$path;
        @mkdir(dirname($full), 0777, true);
        file_put_contents($full, $contents);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path.'/'.$entry);
                }
            }

            @rmdir($path);
        }
    }

    /**
     * GET with file bodies inlined, so content assertions work: BinaryFileResponse has no in-memory content.
     */
    private function fetch(string $url): TestResponse
    {
        // Through the kernel directly: the test client's get()/call() trim the trailing slash that clean folder URLs depend on.
        $response = TestResponse::fromBaseResponse(
            $this->app->make(HttpKernel::class)->handle(Request::create($url, 'GET'))
        );

        if (! $response->baseResponse instanceof BinaryFileResponse) {
            return $response;
        }

        return TestResponse::fromBaseResponse(new Response($response->streamedContent(), $response->getStatusCode(), $response->headers->all()));
    }

    public function test_home_page_is_the_hosts_own_site(): void
    {
        $this->fetch('https://alpha.example/')
            ->assertOk()
            ->assertSee('ALPHA home', false)
            ->assertDontSee('BETA', false)
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->fetch('https://beta.example/')->assertOk()->assertSee('BETA home', false);
    }

    public function test_assets_are_served_with_their_content_type(): void
    {
        $css = $this->get('https://alpha.example/assets/css/site.css');
        $css->assertOk();
        $this->assertStringStartsWith('text/css', (string) $css->headers->get('Content-Type'));
        $this->assertSame('body{color:#111}', file_get_contents($css->baseResponse->getFile()->getPathname()));

        $js = $this->get('https://alpha.example/assets/js/site.js');
        $js->assertOk();
        $this->assertStringStartsWith('text/javascript', (string) $js->headers->get('Content-Type'));

        $this->call('HEAD', 'https://alpha.example/assets/css/site.css')->assertOk();
    }

    public function test_inner_pages_use_clean_folder_urls(): void
    {
        $this->fetch('https://alpha.example/services/')->assertOk()->assertSee('ALPHA services', false);
        $this->fetch('https://alpha.example/services')->assertStatus(301)->assertHeader('Location', '/services/');
        $this->fetch('https://alpha.example/services/index.html')->assertStatus(301)->assertHeader('Location', '/services/');
        $this->fetch('https://alpha.example/index.html?x=1')->assertStatus(301)->assertHeader('Location', '/?x=1');
    }

    public function test_robots_txt_is_per_site(): void
    {
        $this->fetch('https://alpha.example/robots.txt')->assertOk()->assertSee('Sitemap: https://alpha.example/sitemap.xml', false);
        $this->fetch('https://beta.example/robots.txt')->assertOk()->assertSee('Disallow: /private', false)->assertDontSee('alpha.example', false);
    }

    public function test_missing_paths_return_the_sites_own_404(): void
    {
        $this->fetch('https://alpha.example/nope/')->assertNotFound()->assertSee('ALPHA not found', false);
        $this->fetch('https://beta.example/nope')->assertNotFound()->assertSee('BETA not found', false);
        $this->fetch('https://alpha.example/login')->assertNotFound()->assertSee('ALPHA not found', false);
        $this->fetch('https://alpha.example/api/v1/anything')->assertNotFound()->assertSee('ALPHA not found', false);
    }

    public function test_a_host_cannot_reach_another_sites_files(): void
    {
        $this->fetch('https://alpha.example/only-beta.txt')->assertNotFound()->assertSee('ALPHA not found', false);
        $this->fetch('https://beta.example/assets/css/site.css')->assertNotFound()->assertSee('BETA not found', false);
        $this->fetch('https://beta.example/services/')->assertNotFound();
    }

    public function test_traversal_dotfiles_and_symlink_escapes_are_refused(): void
    {
        foreach ([
            '/../secret.txt',
            '/%2e%2e/secret.txt',
            '/..%2fsecret.txt',
            '/assets/../../secret.txt',
            '/..%5csecret.txt',
            '/.env',
            '/%2eenv',
            '/link-to-beta.txt',
            '/link-to-secret.txt',
            '/%00',
            '/index.html%00.txt',
        ] as $path) {
            $response = $this->fetch('https://alpha.example'.$path);

            $this->assertContains($response->getStatusCode(), [301, 404], $path);
            $this->assertStringNotContainsString('SECRET=1', (string) $response->getContent(), $path);
            $this->assertStringNotContainsString('outside the site folder', (string) $response->getContent(), $path);
            $this->assertStringNotContainsString('beta only', (string) $response->getContent(), $path);
        }
    }

    public function test_only_get_and_head_are_allowed(): void
    {
        $this->post('https://alpha.example/')->assertStatus(405)->assertHeader('Allow', 'GET, HEAD');
        $this->post('https://alpha.example/site-leads/alpha')->assertStatus(405);
    }

    public function test_www_redirects_to_the_apex_keeping_path_and_query(): void
    {
        $this->fetch('https://www.alpha.example/services/?a=1')->assertStatus(301)->assertHeader('Location', 'https://alpha.example/services/?a=1');
    }

    public function test_unregistered_hosts_are_not_resolved(): void
    {
        $hosts = app(StaticSiteHosts::class);

        $this->assertNull($hosts->resolve('gamma.example'));
        $this->assertNull($hosts->resolve('unknown.example'));
        $this->assertNull($hosts->resolve('sub.alpha.example'));
        $this->assertSame('alpha', $hosts->resolve('alpha.example')['key']);
        $this->assertSame(['alpha.example' => 'alpha', 'beta.example' => 'beta'], $hosts->hosts());
    }

    public function test_invalid_and_conflicting_registrations_are_ignored(): void
    {
        $platform = (string) parse_url((string) config('app.url'), PHP_URL_HOST);

        config(['site_leads.sites' => [
            'alpha' => ['hosts' => ['alpha.example', '*.wild.example', 'www.alpha.example', '127.0.0.1', 'UPPER space', $platform ?: 'platform.invalid', 'shared.example']],
            'beta' => ['hosts' => ['shared.example', 'beta.example']],
            'missing' => ['hosts' => ['missing.example']],
            '../escape' => ['hosts' => ['escape.example']],
        ]]);

        $hosts = app(StaticSiteHosts::class)->hosts();

        $this->assertSame(['alpha.example' => 'alpha', 'beta.example' => 'beta'], $hosts);
    }

    public function test_registered_hosts_are_trusted_and_the_platform_host_is_unaffected(): void
    {
        $patterns = (new TrustHosts($this->app))->hosts();

        $this->assertContains('^alpha\.example$', $patterns);
        $this->assertContains('^www\.alpha\.example$', $patterns);
        $this->assertContains('^beta\.example$', $patterns);
        $this->assertNotContains('^gamma\.example$', $patterns);
        $this->assertNotContains('^unknown\.example$', $patterns);
    }

    public function test_the_platform_host_still_reaches_the_application(): void
    {
        $response = $this->fetch('/robots.txt');

        $this->assertStringNotContainsString('ALPHA', (string) $response->getContent());
    }

    public function test_registered_sites_do_not_collide_with_the_platform_public_folder(): void
    {
        config(['site_leads.static_root' => base_path('sites')]);

        $registry = json_decode((string) file_get_contents(base_path('sites/site-leads.json')), true);
        $public = array_diff(scandir(public_path()) ?: [], ['.', '..']);
        $checked = 0;

        foreach ($registry['sites'] as $key => $site) {
            if (empty($site['hosts'])) {
                continue;
            }

            $checked++;
            $names = array_diff(scandir(base_path("sites/$key/site")) ?: [], ['.', '..']);

            $this->assertSame([], array_values(array_intersect($names, $public)), "sites/$key/site has top-level names that nginx would serve from public/ instead");
        }

        $this->assertGreaterThan(0, $checked);
    }

    public function test_the_real_zandz360_registration_serves_the_real_site(): void
    {
        config([
            'site_leads.static_root' => base_path('sites'),
            'site_leads.sites' => json_decode((string) file_get_contents(base_path('sites/site-leads.json')), true)['sites'],
        ]);

        $this->assertSame('zandz360', app(StaticSiteHosts::class)->resolve('zandz360.com')['key']);
        // Hosts that are not confirmed yet stay unmapped.
        $this->assertNull(app(StaticSiteHosts::class)->resolve('weddingsandeventsbydaniel.com'));

        $home = $this->fetch('https://zandz360.com/');
        $home->assertOk();
        $home->assertSee('<link rel="canonical" href="https://zandz360.com/">', false);
        $home->assertSee('Z and Z 360', false);

        $this->fetch('https://zandz360.com/assets/css/site.css')->assertOk();
        $this->fetch('https://zandz360.com/services/')->assertOk()->assertSee('https://zandz360.com/services/', false);
        $this->fetch('https://zandz360.com/robots.txt')->assertOk()->assertSee('zandz360.com', false);
        $this->fetch('https://zandz360.com/sitemap.xml')->assertOk();
        $this->fetch('https://zandz360.com/no-such-page/')->assertNotFound();
        // Another site's page does not exist here.
        $this->fetch('https://zandz360.com/blog/')->assertNotFound();
        $this->fetch('https://www.zandz360.com/services/')->assertStatus(301)->assertHeader('Location', 'https://zandz360.com/services/');
    }

    public function test_the_real_bigbangfotos_registration_serves_the_real_site(): void
    {
        config([
            'site_leads.static_root' => base_path('sites'),
            'site_leads.sites' => json_decode((string) file_get_contents(base_path('sites/site-leads.json')), true)['sites'],
        ]);

        $this->assertSame('bigbangfotos', app(StaticSiteHosts::class)->resolve('bigbangfotos.com')['key']);

        $home = $this->fetch('https://bigbangfotos.com/');
        $home->assertOk();
        $home->assertSee('<link rel="canonical" href="https://bigbangfotos.com/">', false);
        $home->assertSee('Big Bang Fotos', false);

        $this->fetch('https://bigbangfotos.com/assets/css/site.css')->assertOk();
        $this->fetch('https://bigbangfotos.com/photo-booth-rental/')->assertOk()->assertSee('https://bigbangfotos.com/photo-booth-rental/', false);
        $this->fetch('https://bigbangfotos.com/robots.txt')->assertOk()->assertSee('Sitemap: https://bigbangfotos.com/sitemap.xml', false);
        $this->fetch('https://bigbangfotos.com/no-such-page/')->assertNotFound();
        $this->fetch('https://www.bigbangfotos.com/photo-booth-rental/')->assertStatus(301)->assertHeader('Location', 'https://bigbangfotos.com/photo-booth-rental/');
    }

    public function test_the_real_maephotobooth_registration_serves_the_real_site(): void
    {
        config([
            'site_leads.static_root' => base_path('sites'),
            'site_leads.sites' => json_decode((string) file_get_contents(base_path('sites/site-leads.json')), true)['sites'],
        ]);

        $this->assertSame('maephotobooth', app(StaticSiteHosts::class)->resolve('maephotobooth.com')['key']);

        $home = $this->fetch('https://maephotobooth.com/');
        $home->assertOk();
        $home->assertSee('<link rel="canonical" href="https://maephotobooth.com/">', false);
        $home->assertSee('Mae Photo Booths', false);
        // The owner asked for no street address (14 Dec 2026).
        $home->assertDontSee('Kathleen', false);

        $this->fetch('https://maephotobooth.com/assets/css/site.css')->assertOk();
        $this->fetch('https://maephotobooth.com/events/wedding-photo-booth-rental/')->assertOk()->assertSee('https://maephotobooth.com/events/wedding-photo-booth-rental/', false);
        $this->fetch('https://maephotobooth.com/robots.txt')->assertOk()->assertSee('Sitemap: https://maephotobooth.com/sitemap.xml', false);
        $this->fetch('https://maephotobooth.com/no-such-page/')->assertNotFound();
        $this->fetch('https://www.maephotobooth.com/contact-us/')->assertStatus(301)->assertHeader('Location', 'https://maephotobooth.com/contact-us/');
    }

    public function test_the_real_vilnius0_registration_serves_the_real_site(): void
    {
        config([
            'site_leads.static_root' => base_path('sites'),
            'site_leads.sites' => json_decode((string) file_get_contents(base_path('sites/site-leads.json')), true)['sites'],
        ]);

        $this->assertSame('vilnius0', app(StaticSiteHosts::class)->resolve('vilnius0.lt')['key']);

        $home = $this->fetch('https://vilnius0.lt/');
        $home->assertOk();
        $home->assertSee('<link rel="canonical" href="https://vilnius0.lt/">', false);
        $home->assertSee('Vilnius už 0', false);

        $this->fetch('https://vilnius0.lt/robots.txt')->assertOk()->assertSee('Sitemap: https://vilnius0.lt/sitemap.xml', false);
        $this->fetch('https://vilnius0.lt/sitemap.xml')->assertOk()->assertSee('https://vilnius0.lt/', false);
        $this->fetch('https://vilnius0.lt/no-such-page/')->assertNotFound()->assertSee('Puslapis nerastas', false);
        $this->fetch('https://www.vilnius0.lt/')->assertStatus(301)->assertHeader('Location', 'https://vilnius0.lt/');
    }
}
