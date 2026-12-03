<?php

namespace Tests\Feature\WebsiteAnalytics;

use App\Models\Appointment;
use App\Models\WebsiteAnalyticsEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Calendar\Concerns\CreatesCalendarHttpFixtures;
use Tests\TestCase;

/**
 * The photo booth domain → getmotiongrove.com/book-demo attribution handoff: an opaque, short-lived, single-use token scoped
 * to /book-demo, never a visitor or visit id in a URL. Fictional fixtures only; notifications are faked.
 *
 * Two cases are proved end to end: an eligible tracked visit (the confirmed booking is linked to the originating visit, the
 * CTA click is counted separately), and a visit with tracking declined or unavailable (the booking still works, unattributed).
 */
class PhotoBoothBookingHandoffTest extends TestCase
{
    use CreatesCalendarHttpFixtures;
    use RefreshDatabase;

    private const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_4) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15';
    private const ORIGIN = ['v' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 's' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'];

    private $type;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-25 12:00:00 UTC');
        $this->bootCalendarHttpFixtures();
        $this->type = $this->bookingType(null, ['name' => 'MotionGrove Demo', 'notify_email' => true]);
        $this->type->staff()->attach($this->bookableStaff()->id);

        config([
            'marketing.enabled' => true,
            'marketing.hosts' => [],
            'marketing.cta.book_demo_url' => null,
            'marketing.landing.photobooth_hosts' => ['photobooth.test'],
            'app.url' => 'https://getmotiongrove.example',
            'demo_booking.booking_type_uuid' => $this->type->public_booking_uuid,
            'demo_booking.turnstile.site_key' => 'site-key-public',
            'demo_booking.turnstile.secret_key' => 'secret-key-private',
            'demo_booking.turnstile.bypass' => false,
        ]);
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true, 'hostname' => 'getmotiongrove.example'])]);
        $this->withServerVariables(['HTTP_HOST' => 'getmotiongrove.example']);
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> the inert analytics config block of a page */
    private function configOf(string $url): array
    {
        $html = $this->withHeaders(['User-Agent' => self::UA])->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<script type="application/json" id="mg-analytics-config">(.*?)</script>~s', $html, $m), 'no analytics config on '.$url);

        return json_decode($m[1], true);
    }

    private function send(string $path, array $body, array $server = [])
    {
        return $this->call('POST', $path, [], [], [], ['HTTP_USER_AGENT' => self::UA, 'CONTENT_TYPE' => 'text/plain'] + $server, json_encode($body));
    }

    private function mint(string $key, array $ids = self::ORIGIN, array $server = [])
    {
        return $this->send('/analytics/handoff', ['k' => $key, 'v' => $ids['v'], 's' => $ids['s'], 'c' => null, 'd' => 'book-demo'], $server);
    }

    private function redeem(string $key, string $token, string $scope = 'book-demo', array $server = [])
    {
        return $this->send('/analytics/handoff/redeem', ['k' => $key, 't' => $token, 'd' => $scope], $server);
    }

    private function bookingPayload(array $mg = []): array
    {
        return $mg + [
            'date' => '2027-03-01', 'time' => '10:00',
            'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test',
            'business_name' => 'Analytical Engines Ltd', 'website' => 'analytical.example.test',
            'phone' => '+1 (415) 555-1234', 'cf-turnstile-response' => 'token-1',
        ];
    }

    private function kinds(): array
    {
        return WebsiteAnalyticsEvent::query()->orderBy('id')->pluck('kind')->all();
    }

    public function test_an_eligible_visit_links_its_confirmed_booking_to_the_originating_visit_and_counts_the_click_separately(): void
    {
        // The photo booth page offers the handoff to the platform origin; it holds no visitor or visit id.
        $page = $this->configOf('http://photobooth.test/');
        $this->assertSame('https://getmotiongrove.example/analytics/handoff', $page['handoff']['issue']);
        $this->assertSame('book-demo', $page['handoff']['scope']);
        $this->assertStringStartsWith('https://getmotiongrove.example/book-demo', $page['handoff']['dest']);
        $this->assertStringNotContainsString(self::ORIGIN['v'], json_encode($page));

        // The visit on the photo booth page: one page view, one press of the consultation button.
        $beacon = ['k' => $page['key'], 'v' => self::ORIGIN['v'], 's' => self::ORIGIN['s'], 'p' => '/', 'r' => 'https://news.example.test/'];
        $this->send('/analytics/collect', $beacon + ['t' => 'pageview', 'e' => str_repeat('1', 32)])->assertNoContent();
        $this->send('/analytics/collect', $beacon + ['t' => 'cta', 'cta' => 'demo', 'e' => str_repeat('2', 32)])->assertNoContent();

        // The script (allowed to collect) mints an opaque token: neither id appears in what the server returns.
        $minted = $this->mint($page['key'])->assertOk();
        $token = $minted->json('t');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $token);
        $this->assertStringNotContainsString(self::ORIGIN['v'], $minted->getContent());
        $this->assertStringNotContainsString(self::ORIGIN['s'], $minted->getContent());

        // The booking page redeems it ONCE (and the platform page config tells it how).
        $book = $this->configOf('https://getmotiongrove.example/');
        $this->assertSame('/analytics/handoff/redeem', $book['handoff']['redeem']);
        $held = $this->redeem($book['key'], $token)->assertOk();
        $this->assertSame(['v' => self::ORIGIN['v'], 's' => self::ORIGIN['s'], 'c' => null], $held->json());
        $this->redeem($book['key'], $token)->assertNoContent();

        // It then books under those ids, exactly as the existing booking form annotation does.
        $this->withHeaders(['User-Agent' => self::UA])
            ->post(route('demo.booking.store'), $this->bookingPayload(['mg_pk' => $book['key'], 'mg_v' => $held->json('v'), 'mg_s' => $held->json('s')]))
            ->assertRedirect(route('demo.booking.confirmed'));

        // One booking, one appointment, one conversion on the SAME visit; the click is its own event.
        $this->assertSame(1, Appointment::query()->count());
        $conversion = WebsiteAnalyticsEvent::query()->where('kind', 'booking_confirmed')->sole();
        $this->assertSame(self::ORIGIN['v'], $conversion->visitor_id);
        $this->assertSame(self::ORIGIN['s'], $conversion->session_id);
        $this->assertSame('appointment', $conversion->subject_type);
        $this->assertSame((int) Appointment::query()->value('id'), (int) $conversion->subject_id);
        $this->assertSame(1, WebsiteAnalyticsEvent::query()->where('kind', 'cta_demo')->count());
        $this->assertSame(1, WebsiteAnalyticsEvent::query()->where('kind', 'pageview')->count());
        $this->assertSame(['pageview', 'cta_demo', 'booking_confirmed'], $this->kinds());
        // The photo booth host is our own site, not an external referrer, but the news referrer of the first page view stays.
        $this->assertSame('news.example.test', WebsiteAnalyticsEvent::query()->where('kind', 'pageview')->value('referrer_host'));
    }

    public function test_declined_or_unavailable_tracking_still_books_without_any_attribution(): void
    {
        $key = $this->configOf('http://photobooth.test/')['key'];
        $this->configOf('https://getmotiongrove.example/'); // back on the platform host: the booking page's own origin

        // Global Privacy Control / Do Not Track: nothing is minted, and a token that exists cannot be redeemed.
        $this->mint($key, self::ORIGIN, ['HTTP_SEC_GPC' => '1'])->assertNoContent();
        $this->mint($key, self::ORIGIN, ['HTTP_DNT' => '1'])->assertNoContent();
        $token = $this->mint($key)->assertOk()->json('t');
        $this->redeem($key, $token, 'book-demo', ['HTTP_SEC_GPC' => '1'])->assertNoContent();

        // An unknown, malformed, other-destination, other-property or expired token yields nothing.
        $this->redeem($key, str_repeat('Z', 40))->assertNoContent();
        $this->redeem($key, 'short')->assertNoContent();
        $this->redeem($key, $token, 'book/anything')->assertNoContent(); // consumed by the wrong-scope attempt
        $this->redeem($key, $this->mint($key)->json('t'), 'book-demo', [])->assertOk(); // a fresh token still works
        $other = $this->mint($key)->json('t');
        $this->redeem('0000000000000000000000000000000000000000', $other)->assertNoContent();
        $expiring = $this->mint($key)->json('t');
        Carbon::setTestNow(now()->addMinutes(31));
        $this->redeem($key, $expiring)->assertNoContent();
        Carbon::setTestNow('2027-02-25 12:00:00 UTC');

        // Another property's key, or a bad id, mints nothing either.
        $this->send('/analytics/handoff', ['k' => 'nope', 'v' => self::ORIGIN['v'], 's' => self::ORIGIN['s'], 'd' => 'book-demo'])->assertNoContent();
        $this->send('/analytics/handoff', ['k' => $key, 'v' => 'not-hex', 's' => self::ORIGIN['s'], 'd' => 'book-demo'])->assertNoContent();
        $this->send('/analytics/handoff', ['k' => $key, 'v' => self::ORIGIN['v'], 's' => self::ORIGIN['s'], 'd' => 'elsewhere'])->assertNoContent();

        // The visitor books anyway: with no analytics context the booking is simply not attributed.
        $this->withHeaders(['User-Agent' => self::UA])
            ->post(route('demo.booking.store'), $this->bookingPayload())
            ->assertRedirect(route('demo.booking.confirmed'));

        $this->assertSame(1, Appointment::query()->count());
        $this->assertSame(0, WebsiteAnalyticsEvent::query()->where('kind', 'booking_confirmed')->count());
    }

    public function test_a_handoff_token_is_never_the_visitor_or_visit_id_and_the_page_link_carries_only_the_token_parameter(): void
    {
        $js = file_get_contents(public_path('js/website-analytics.js'));

        // The only parameter the photo booth link gains is mgt; the ids never go into a URL for this destination.
        $this->assertStringContainsString("url.searchParams.set('mgt', handoffToken)", $js);
        $this->assertStringContainsString("param('mgt', /^[A-Za-z0-9]{40}\$/)", $js);
        // A single-use, 30-minute token is renewed after each use and well before it can expire.
        $this->assertStringContainsString('function renewHandoff', $js);
        $this->assertStringContainsString('HANDOFF_RENEW_MS = 15 * 60 * 1000', $js);
        $this->assertStringContainsString("document.addEventListener('click', onHandoffUse, true)", $js);
        // Background renewal is passive (never extends the visit) and a token is dropped once its visit has gone idle.
        $this->assertStringContainsString('function mintHandoff(passive)', $js);
        $this->assertStringContainsString('if (passive && !sessionLive()) { return Promise.resolve(); }', $js);
        $this->assertStringContainsString('if (handoffToken && !sessionLive()) { handoffToken = null; }', $js);
        // A returning idle visitor's click waits briefly for a token for the NEW visit before leaving (never for long).
        $this->assertStringContainsString('var timer = window.setTimeout(leave, 1200);', $js);
        $this->assertStringContainsString('mintHandoff(false).then(', $js);
        $start = strpos($js, 'function decorateHandoff');
        $block = substr($js, $start, strpos($js, 'function mintHandoff') - $start);
        $this->assertStringNotContainsString('mgv', $block);
        $this->assertStringNotContainsString('mgs', $block);
        $this->assertStringNotContainsString('visitorId', $block);
    }
}
