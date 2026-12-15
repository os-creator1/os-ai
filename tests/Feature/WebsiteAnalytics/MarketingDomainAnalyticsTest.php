<?php

namespace Tests\Feature\WebsiteAnalytics;

use App\Library\WebsiteAnalytics\PlatformSiteReport;
use App\Models\Appointment;
use App\Models\WebsiteAnalyticsEvent;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Calendar\Concerns\CreatesCalendarHttpFixtures;
use Tests\Feature\PlatformOwner\Concerns\PlatformOwnerFixtures;
use Tests\TestCase;

/**
 * Platform Owner → Website Analytics keeps getmotiongrove.com, the photo booth website and the photographer website apart (and
 * combined), and credits a confirmed booking to the website the visit started on, exactly once. Fictional hosts and data only.
 */
class MarketingDomainAnalyticsTest extends TestCase
{
    use CreatesCalendarHttpFixtures, PlatformOwnerFixtures {
        CreatesCalendarHttpFixtures::ensureRequiredAppConfigRowsExist insteadof PlatformOwnerFixtures;
        PlatformOwnerFixtures::ensureRequiredAppConfigRowsExist as ensurePlatformAppConfigRows;
    }
    use RefreshDatabase;

    private const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_4) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15';

    private $type;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-25 15:30:00 UTC');
        $this->bootCalendarHttpFixtures();
        $this->bootPlatformOwnerFixtures();
        $this->type = $this->bookingType(null, ['name' => 'MotionGrove Demo', 'notify_email' => true]);
        $this->type->staff()->attach($this->bookableStaff()->id);
        config([
            'marketing.enabled' => true,
            'marketing.hosts' => ['getmotiongrove.example', 'www.getmotiongrove.example'],
            'marketing.cta.book_demo_url' => null,
            'marketing.landing.photobooth_hosts' => ['photobooth.test'],
            'marketing.landing.niches' => ['photographer' => ['photographer.test']],
            'app.url' => 'https://getmotiongrove.example',
            'demo_booking.booking_type_uuid' => $this->type->public_booking_uuid,
            'demo_booking.turnstile.site_key' => 'site-key-public',
            'demo_booking.turnstile.secret_key' => 'secret-key-private',
            'demo_booking.turnstile.bypass' => false,
        ]);
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true, 'hostname' => 'getmotiongrove.example'])]);
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function key(string $url): string
    {
        $html = $this->withHeaders(['User-Agent' => self::UA])->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<script type="application/json" id="mg-analytics-config">(.*?)</script>~s', $html, $m));

        return json_decode($m[1], true)['key'];
    }

    /** One beacon, sent the way a browser on $origin sends it (the Origin header is the page's own site). */
    private function beacon(string $origin, array $payload): void
    {
        $this->call('POST', 'https://getmotiongrove.example/analytics/collect', [], [], [], ['HTTP_USER_AGENT' => self::UA, 'CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => $origin], json_encode($payload))->assertNoContent();
    }

    private function visit(string $origin, string $key, string $n, array $extra = []): void
    {
        $ids = ['v' => str_repeat($n, 32), 's' => str_repeat($n, 31).'a'];
        $this->beacon($origin, ['k' => $key, 't' => 'pageview', 'p' => '/', 'e' => str_repeat($n, 31).'b'] + $ids + $extra);
        $this->beacon($origin, ['k' => $key, 't' => 'cta', 'cta' => 'demo', 'p' => '/', 'e' => str_repeat($n, 31).'c'] + $ids);
    }

    public function test_events_carry_their_own_websites_domain_and_a_forged_origin_cannot_invent_one(): void
    {
        $key = $this->key('https://photographer.test/');
        $this->visit('https://getmotiongrove.example', $key, '1');
        $this->visit('http://photobooth.test', $key, '2');
        $this->visit('https://www.photographer.test', $key, '3', ['u' => ['campaign' => 'spring', 'source' => 'meta', 'medium' => 'paid']]);
        $this->visit('https://evil.example', $key, '4');

        $byVisitor = WebsiteAnalyticsEvent::query()->orderBy('id')->get()->groupBy('visitor_id')->map(fn ($rows) => $rows->pluck('landing')->unique()->values()->all());
        $this->assertSame(['getmotiongrove.example'], $byVisitor[str_repeat('1', 32)]);
        $this->assertSame(['photobooth.test'], $byVisitor[str_repeat('2', 32)]);
        $this->assertSame(['photographer.test'], $byVisitor[str_repeat('3', 32)]);   // www folds into the apex domain
        $this->assertSame([null], $byVisitor[str_repeat('4', 32)]);                    // not one of ours: unattributed, never a new "website"
        // One platform property for all of them.
        $this->assertSame(1, WebsiteAnalyticsEvent::query()->distinct()->count('property_id'));
    }

    public function test_the_platform_host_is_the_main_site_when_marketing_hosts_is_blank(): void
    {
        config(['marketing.hosts' => [], 'app.url' => 'https://app.example.test']);

        $sites = new \App\Library\WebsiteAnalytics\MarketingSites();

        $this->assertSame('app.example.test', $sites->domainFor('www.app.example.test'));
        $this->assertArrayHasKey('app.example.test', $sites->options());
        $this->assertNull($sites->domainFor('evil.example'));
    }

    public function test_the_platform_owner_can_separate_each_website_and_see_all_combined(): void
    {
        $key = $this->key('https://photographer.test/');
        $this->visit('https://getmotiongrove.example', $key, '1');
        $this->visit('http://photobooth.test', $key, '2');
        $this->visit('https://photographer.test', $key, '3');
        $this->visit('https://photographer.test', $key, '4');
        // Traffic recorded before domains were tracked (no domain): only in the combined view.
        WebsiteAnalyticsEvent::query()->where('visitor_id', str_repeat('1', 32))->update(['landing' => null]);
        WebsiteAnalyticsEvent::query()->where('visitor_id', str_repeat('1', 32))->update(['landing' => 'getmotiongrove.example']);

        $property = \App\Models\WebsiteAnalyticsProperty::query()->sole();
        $report = fn (?string $site) => app(PlatformSiteReport::class)->build($property, '30', 'UTC', $site);

        $this->assertSame(4, $report(null)['totals']['visitors']);
        $this->assertSame(1, $report('getmotiongrove.example')['totals']['visitors']);
        $this->assertSame(1, $report('photobooth.test')['totals']['visitors']);
        $this->assertSame(2, $report('photographer.test')['totals']['visitors']);
        $this->assertSame(2, $report('photographer.test')['cta']['demo_clicks']);
        $this->assertSame(4, $report(null)['cta']['demo_clicks']);
        // An unknown website name is ignored (it is the combined view), never an empty or injected filter.
        $this->assertSame(4, $report('evil.example')['totals']['visitors']);
        $this->assertNull($report('evil.example')['site']);
        // The combined view names each page with its website.
        $this->assertEqualsCanonicalizing(['getmotiongrove.example/', 'photobooth.test/', 'photographer.test/'], array_column($report(null)['landing_pages'], 'path'));

        $this->actingAsPlatformOwner();
        $page = $this->get(route('admin.platform-owner.website-analytics', ['landing' => 'photographer.test']))->assertOk();
        $page->assertSee('All websites combined')->assertSee('photographer.test (Photography)')->assertSee('photobooth.test (Photo booth)')->assertSee('getmotiongrove.example (main site)');
    }

    public function test_a_confirmed_booking_is_credited_once_to_the_website_the_visit_started_on(): void
    {
        $key = $this->key('https://photographer.test/');
        $ids = ['v' => str_repeat('5', 32), 's' => str_repeat('5', 31).'a'];
        $this->visit('https://photographer.test', $key, '5');

        $this->withHeaders(['User-Agent' => self::UA])->post('https://getmotiongrove.example/book-demo', [
            'date' => '2027-03-01', 'time' => '10:00', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test',
            'business_name' => 'Analytical Studio', 'website' => 'studio.example.test', 'phone' => '+1 (415) 555-1234', 'cf-turnstile-response' => 'token-1',
            'mg_pk' => $key, 'mg_v' => $ids['v'], 'mg_s' => $ids['s'],
        ])->assertRedirect(route('demo.booking.confirmed'));

        $this->assertSame(1, Appointment::query()->count());
        $booking = WebsiteAnalyticsEvent::query()->where('kind', 'booking_confirmed')->sole();
        $this->assertSame('photographer.test', $booking->landing);
        $this->assertSame($ids['s'], $booking->session_id);

        $property = \App\Models\WebsiteAnalyticsProperty::query()->sole();
        $report = fn (?string $site) => app(PlatformSiteReport::class)->build($property, '30', 'UTC', $site);
        $this->assertSame(1, $report('photographer.test')['cta']['confirmed_bookings']);
        $this->assertSame(0, $report('photobooth.test')['cta']['confirmed_bookings']);
        $this->assertSame(0, $report('getmotiongrove.example')['cta']['confirmed_bookings']);
        // Combined = the same single booking: nothing is double counted across the domains.
        $this->assertSame(1, $report(null)['cta']['confirmed_bookings']);
    }
}
