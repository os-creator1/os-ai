<?php

namespace Tests\Feature\WebsiteAnalytics;

use App\Library\WebsiteAnalytics\AnalyticsProperties;
use App\Models\WebsiteAnalyticsEvent;
use App\Models\WebsiteAnalyticsProperty;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\PlatformOwner\Concerns\PlatformOwnerFixtures;
use Tests\TestCase;

/**
 * Platform Owner → Website Analytics: the public marketing site as one platform-owned property.
 * Fictional fixtures only; no real data.
 */
class PlatformMarketingAnalyticsTest extends TestCase
{
    use PlatformOwnerFixtures;
    use RefreshDatabase;

    private const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_4) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-25 15:30:00 UTC');
        config(['marketing.enabled' => true, 'marketing.hosts' => [], 'marketing.show_placeholders' => false, 'marketing.cta.book_demo_url' => 'https://calendar.example.test/demo']);
        $this->bootPlatformOwnerFixtures();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> the inert analytics config block of a guest page */
    private function configOf(string $path): ?array
    {
        $html = $this->withHeaders(['User-Agent' => self::UA])->get($path)->assertOk()->getContent();

        return preg_match('~<script type="application/json" id="mg-analytics-config">(.*?)</script>~s', $html, $m) === 1 ? json_decode($m[1], true) : null;
    }

    private function beacon(array $payload): void
    {
        $this->call('POST', '/analytics/collect', [], [], [], ['HTTP_USER_AGENT' => self::UA, 'CONTENT_TYPE' => 'text/plain'], json_encode($payload))->assertNoContent();
    }

    private function ids(string $n = '1'): array
    {
        return ['v' => str_repeat($n, 32), 's' => str_repeat($n === '1' ? 'a' : 'b', 32)];
    }

    public function test_every_public_marketing_page_carries_the_one_platform_property_and_other_surfaces_do_not(): void
    {
        $keys = [];
        foreach (['/', '/product', '/solutions', '/how-it-works', '/customers', '/pricing'] as $path) {
            $config = $this->configOf($path);
            $this->assertNotNull($config, $path);
            $this->assertSame('platform', $config['mode']);
            $keys[] = $config['key'];
        }

        $this->assertCount(1, array_unique($keys), 'one stable property for the whole site');
        $this->assertSame(1, WebsiteAnalyticsProperty::query()->where('owner_type', 'platform')->count());
        $this->assertSame($keys[0], app(AnalyticsProperties::class)->findForPlatform()->public_key);
        $this->assertContains('https://calendar.example.test/demo', $this->configOf('/')['ctas']['demo']);
    }

    public function test_traffic_and_ctas_are_counted_once_per_interaction_and_reported_to_the_owner(): void
    {
        $key = $this->configOf('/')['key'];
        $id = $this->ids();
        $page = ['k' => $key, 'v' => $id['v'], 's' => $id['s'], 'p' => '/', 'r' => 'https://news.example.test/story'];

        $this->beacon($page + ['t' => 'pageview', 'e' => str_repeat('1', 32), 'u' => ['source' => 'Newsletter', 'medium' => 'email', 'campaign' => 'Spring Launch']]);
        $this->beacon($page + ['t' => 'pageview', 'e' => str_repeat('1', 32)]); // replay: same event
        $this->beacon(['p' => '/pricing'] + $page + ['t' => 'pageview', 'e' => str_repeat('2', 32)]);
        $this->beacon($page + ['t' => 'cta', 'cta' => 'demo', 'e' => str_repeat('3', 32)]);
        $this->beacon($page + ['t' => 'cta', 'cta' => 'demo', 'e' => str_repeat('3', 32)]); // retry of the same click
        $this->beacon($page + ['t' => 'cta', 'cta' => 'signup', 'e' => str_repeat('4', 32)]);
        $this->beacon($page + ['t' => 'cta', 'cta' => 'bogus', 'e' => str_repeat('5', 32)]);

        $this->assertSame(2, WebsiteAnalyticsEvent::query()->where('kind', 'pageview')->count());
        $this->assertSame(1, WebsiteAnalyticsEvent::query()->where('kind', 'cta_demo')->count());
        $this->assertSame(1, WebsiteAnalyticsEvent::query()->where('kind', 'cta_signup')->count());

        $this->actingAsPlatformOwner();
        $response = $this->get(route('admin.platform-owner.website-analytics'))->assertOk();
        $response->assertSee('Last 30 days');
        $response->assertSee('data-metric="demo_clicks"><div class="v">1<', false);
        $response->assertSee('data-metric="signup_clicks"><div class="v">1<', false);
        $response->assertSee('data-metric="confirmed_bookings"><div class="v">0<', false);
        $response->assertSee('data-metric="visitors"><div class="v">1<', false);
        $response->assertSee('data-metric="page_views"><div class="v">2<', false);
        $response->assertSee('news.example.test');
        $response->assertSee('spring launch');
        $response->assertSee('/pricing');
        $response->assertSee('times in UTC');

        // Today is available with hourly traffic.
        $this->get(route('admin.platform-owner.website-analytics', ['range' => 'today']))->assertOk()->assertSee('Traffic by hour');
    }

    public function test_page_steps_are_whitelisted_counted_once_per_visit_and_reported_as_a_share_of_visits(): void
    {
        $key = $this->configOf('/')['key'];
        $a = $this->ids('1');
        $b = $this->ids('2');
        $pageA = ['k' => $key, 'v' => $a['v'], 's' => $a['s'], 'p' => '/website'];
        $pageB = ['k' => $key, 'v' => $b['v'], 's' => $b['s'], 'p' => '/website'];

        $this->beacon($pageA + ['t' => 'pageview', 'e' => str_repeat('1', 32)]);
        $this->beacon($pageB + ['t' => 'pageview', 'e' => str_repeat('2', 32)]);
        $this->beacon($pageA + ['t' => 'step', 'n' => 'scroll_50', 'e' => str_repeat('3', 32)]);
        $this->beacon($pageA + ['t' => 'step', 'n' => 'scroll_50', 'e' => str_repeat('4', 32)]); // same visit, same step
        $this->beacon($pageB + ['t' => 'step', 'n' => 'scroll_50', 'e' => str_repeat('5', 32)]);
        $this->beacon($pageA + ['t' => 'step', 'n' => 'form_saved', 'e' => str_repeat('6', 32)]);
        $this->beacon($pageA + ['t' => 'step', 'n' => 'anything_i_like', 'e' => str_repeat('7', 32)]); // not on the list
        $this->beacon($pageA + ['t' => 'step', 'e' => str_repeat('8', 32)]);

        $this->assertSame(2, WebsiteAnalyticsEvent::query()->where('kind', 'step_scroll_50')->count());
        $this->assertSame(1, WebsiteAnalyticsEvent::query()->where('kind', 'step_form_saved')->count());
        $this->assertSame(0, WebsiteAnalyticsEvent::query()->where('kind', 'like', 'step\\_anything%')->count());
        $this->assertSame(3, WebsiteAnalyticsEvent::query()->where('kind', 'like', 'step\\_%')->count());
        foreach (array_keys(\App\Library\WebsiteAnalytics\AnalyticsRecorder::STEPS) as $name) {
            $this->assertLessThanOrEqual(24, strlen('step_' . $name), $name);
        }

        $this->actingAsPlatformOwner();
        $response = $this->get(route('admin.platform-owner.website-analytics'))->assertOk();
        $response->assertSee('data-testid="platform-steps"', false);
        $response->assertSee('Scrolled 50%');
        $response->assertSee('<td class="num">2</td><td class="num">100%</td>', false);
        $response->assertSee('<td class="num">1</td><td class="num">50%</td>', false);
    }

    public function test_a_configured_photo_booth_host_is_our_own_site_not_an_external_referrer(): void
    {
        config(['marketing.landing.photobooth_hosts' => ['photobooth.example.test']]);
        $key = $this->configOf('/')['key'];
        $id = $this->ids();
        $base = ['k' => $key, 'v' => $id['v'], 's' => $id['s'], 't' => 'pageview'];

        $this->beacon($base + ['p' => '/free-tools', 'e' => str_repeat('1', 32), 'r' => 'https://photobooth.example.test/']);
        $this->beacon($base + ['p' => '/free-tools/booking-check', 'e' => str_repeat('2', 32), 'r' => 'https://www.photobooth.example.test/']);

        $this->assertSame([null, null], WebsiteAnalyticsEvent::query()->orderBy('id')->pluck('referrer_host')->all());
    }

    public function test_the_report_and_its_data_are_for_platform_owners_only(): void
    {
        $this->get(route('admin.platform-owner.website-analytics'))->assertUnauthorized();

        $customer = \App\Models\User::create(['first_name' => 'Cass', 'last_name' => 'Customer', 'email' => 'cass-' . uniqid() . '@example.test', 'status' => true, 'is_admin' => false, 'is_customer' => true]);
        $this->actingAs($customer);
        $this->assertNotSame(200, $this->get(route('admin.platform-owner.website-analytics'))->getStatusCode());
    }

    public function test_agency_landing_pages_and_signed_in_visitors_stay_out_of_platform_totals(): void
    {
        $platformKey = $this->configOf('/')['key'];

        // /photobooth renders the call-only homepage: it carries no platform property.
        $html = $this->withHeaders(['User-Agent' => self::UA])->get('/photobooth');
        $this->assertStringNotContainsString($platformKey, (string) $html->getContent());

        // An Agency property's key is refused as a platform CTA, and a platform key cannot be used for another owner's calendar.
        $agency = WebsiteAnalyticsProperty::query()->create(['public_key' => 'agencykeyagencykey1234', 'owner_type' => 'agency_site', 'workspace_id' => 1, 'collection_started_at' => now()]);
        $this->beacon(['k' => $agency->public_key, 't' => 'cta', 'cta' => 'demo', 'e' => str_repeat('9', 32), 'p' => '/photobooth'] + $this->ids());
        $this->assertSame(0, WebsiteAnalyticsEvent::query()->where('property_id', $agency->id)->count());

        // A signed-in visitor opening a marketing page gets no analytics block.
        $this->actingAsPlatformOwner();
        $this->assertNull($this->configOf('/product'));
    }
}
