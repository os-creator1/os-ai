<?php

namespace Tests\Feature\FreeTools;

use App\Models\Contacts;
use App\Models\FreeToolRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Calendar\Concerns\CreatesCalendarHttpFixtures;
use Tests\TestCase;

/**
 * The photographer website (a second niche of the shared outreach site): same pages, design and behaviour as the photo booth
 * website, photographer wording, its own canonical addresses, and the SAME internal account, calendar and booking flow.
 * Fictional hosts and data only; external providers are faked.
 */
class PhotographerSiteTest extends TestCase
{
    use CreatesCalendarHttpFixtures;
    use RefreshDatabase;

    private const PHOTO = 'https://photographer.test';
    private const WWW = 'https://www.photographer.test';
    private const BOOTH = 'http://photobooth.test';

    private $type;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-25 12:00:00 UTC');
        $this->bootCalendarHttpFixtures();
        $this->type = $this->bookingType(null, ['name' => 'MotionGrove Demo', 'notify_email' => true]);
        $this->type->staff()->attach($this->bookableStaff()->id);

        config([
            'marketing.hosts' => [],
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
        $this->withServerVariables(['HTTP_HOST' => 'getmotiongrove.example']);
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function visible(string $html): string
    {
        return html_entity_decode(strip_tags(preg_replace('~<(script|style)\b.*?</\1>~s', '', $html)));
    }

    /** @return list<string> */
    private function hrefs(string $html): array
    {
        preg_match_all('/<a\b[^>]*\bhref="([^"]*)"/i', html_entity_decode($html), $m);

        return array_values(array_unique($m[1]));
    }

    public function test_the_landing_page_is_the_root_of_the_photographer_domain_in_photographer_words(): void
    {
        foreach ([self::PHOTO, self::WWW] as $origin) {
            $html = $this->get($origin.'/')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->getContent();
            $text = $this->visible($html);

            $this->assertStringContainsString('For professional photographers', $text);
            $this->assertStringContainsString('More Leads = More Bookings', $text);
            $this->assertStringContainsString('Book a Free Consultation', $text);
            // The same two designs and the same single offer as the photo booth page.
            $this->assertStringContainsString('class="d-only"', $html);
            $this->assertStringContainsString('class="m-only"', $html);
            $this->assertStringContainsString('28 days free', $text);
            // No photo booth wording, and no other niche's testimonials, anywhere in the customer-facing page.
            $this->assertDoesNotMatchRegularExpression('/booth|attendant|branded prints/i', $text);
            $this->assertStringNotContainsString('id="videos"', $html);
            $this->assertStringNotContainsString('From booth owners', $html);
            $this->assertStringContainsString('<title>Photography bookings — MotionGrove</title>', $html);
            preg_match_all('/\bid="([^"]+)"/', $html, $ids);
            $this->assertSame(array_unique($ids[1]), $ids[1]);
        }
    }

    public function test_the_photo_booth_domain_is_unchanged_next_to_it(): void
    {
        $html = $this->get(self::BOOTH.'/')->assertOk()->getContent();
        $this->assertStringContainsString('For photo booth rental owners', $html);
        $this->assertStringContainsString('Photo booth bookings — MotionGrove', $html);
        $this->assertStringContainsString('<link rel="canonical" href="http://photobooth.test">', $html);
        // The original page's head carries no Open Graph tags; only the photographer niche opts in.
        $this->assertStringNotContainsString('og:title', $html);
        $this->assertStringNotContainsString('photographer', strtolower($this->visible($html)));
    }

    public function test_canonical_open_graph_and_noindex_belong_to_the_photographer_domain(): void
    {
        foreach ([self::PHOTO.'/', self::WWW.'/?utm_source=x&gclid=abc'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('<link rel="canonical" href="https://photographer.test/">', $html);
            $this->assertStringContainsString('<meta property="og:url" content="https://photographer.test/">', $html);
            $this->assertStringContainsString('<meta property="og:title" content="Photography bookings — MotionGrove">', $html);
            $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
            $this->assertStringNotContainsString('photobooth', $html);
            $this->assertStringNotContainsString('getmotiongrove.example/free-tools', $html);
        }

        foreach (['/free-tools' => 'Free tools for photographers — MotionGrove', '/website' => 'Free photography website preview — MotionGrove'] as $path => $title) {
            $html = $this->get(self::WWW.$path)->assertOk()->getContent();
            $this->assertStringContainsString('<title>'.$title.'</title>', $html);
            $this->assertStringContainsString('<link rel="canonical" href="https://photographer.test'.$path.'">', $html);
        }
    }

    public function test_every_marketing_route_of_the_photographer_domain_answers_and_links_stay_on_it(): void
    {
        $routes = ['/', '/free-tools', '/free-tools/booking-check', '/free-tools/local-search-review', '/free-tools/google-ads-review', '/website'];
        foreach ($routes as $route) {
            foreach ([self::PHOTO, self::WWW] as $origin) {
                $html = $this->get($origin.$route)->assertOk()->getContent();
                $this->assertDoesNotMatchRegularExpression('/booth/i', $this->visible($html), $origin.$route);
                foreach ($this->hrefs($html) as $href) {
                    // Tool links stay on the photographer host (tags carried); only legal pages and the one booking flow leave it.
                    if (str_contains($href, '/free-tools')) {
                        $this->assertMatchesRegularExpression('~^https?://(www\.)?photographer\.test/free-tools~', $href, $href);
                    }
                    $this->assertStringNotContainsString('photobooth.test', $href);
                }
            }
        }

        // Pages the photo booth domain does not have as marketing pages stay absent here too.
        $this->get(self::PHOTO.'/product')->assertNotFound();
    }

    public function test_an_unconfigured_photographer_host_serves_nothing(): void
    {
        config(['marketing.landing.niches' => ['photographer' => []]]);
        $this->get(self::PHOTO.'/free-tools')->assertNotFound();
        $this->get(self::PHOTO.'/')->assertRedirect();
    }

    public function test_the_booking_handoff_keeps_the_one_calendar_attribution_and_preselects_photography(): void
    {
        $html = $this->get(self::PHOTO.'/?utm_source=meta&utm_medium=paid&utm_campaign=spring&gclid=Cj0KCQjwTESTCLICKID0001')->assertOk()->getContent();
        $book = collect($this->hrefs($html))->filter(fn ($h) => str_contains($h, '/book-demo'))->values();
        $this->assertNotEmpty($book);
        foreach ($book as $href) {
            $this->assertStringStartsWith('https://getmotiongrove.example/book-demo?', $href);
            parse_str((string) parse_url($href, PHP_URL_QUERY), $q);
            $this->assertSame('photography', $q['industry']);
            $this->assertSame('meta', $q['utm_source']);
            $this->assertSame('spring', $q['utm_campaign']);
            $this->assertSame('Cj0KCQjwTESTCLICKID0001', $q['gclid']);
            $this->assertContains($q['utm_content'], ['nav', 'hero', 'final']);   // the button the click came from
        }

        // A visit with no tags of its own gets the photographer's fixed outreach tags, never the photo booth campaign.
        $plain = collect($this->hrefs($this->get(self::PHOTO.'/free-tools/booking-check')->getContent()));
        $this->assertTrue($plain->every(fn ($h) => ! str_contains($h, 'photobooth_bookings')));
        $result = $this->post(self::PHOTO.'/free-tools/booking-check', ['a' => [2, 0, 2, 2], 'story' => 'they went quiet after the proposal', 'focus' => 'Weddings'])->assertOk();
        $consult = collect($this->hrefs($result->getContent()))->first(fn ($h) => str_contains($h, '/book-demo'));
        parse_str((string) parse_url($consult, PHP_URL_QUERY), $q);
        $this->assertSame(['photography', 'outreach', 'matt', 'photographer_bookings'], [$q['industry'], $q['utm_source'], $q['utm_medium'], $q['utm_campaign']]);
        $this->assertSame('diag_quotes', $q['utm_content']);
    }

    public function test_the_booking_check_runs_in_photographer_words(): void
    {
        $form = $this->get(self::PHOTO.'/free-tools/booking-check')->assertOk()->getContent();
        $this->assertStringContainsString("What&#039;s getting in the way of more photography bookings?", $form);
        $this->assertStringContainsString('signed contracts and deposits', $this->visible($form));

        $result = $this->post(self::PHOTO.'/free-tools/booking-check', ['a' => [2, 0, 2, 2], 'story' => 'went quiet after the proposal', 'focus' => 'Weddings.', 'open_tool' => '1', 't' => ['name' => 'Dana', 'event' => 'family session']])->assertOk();
        $text = $this->visible($result->getContent());
        $this->assertStringContainsString('Your proposals are going quiet after you send pricing.', $text);
        $this->assertStringContainsString('send the contract and deposit link', $text);
        $this->assertStringNotContainsString('booth', strtolower($text));

        // The honest "not enough to go on" and tie-breaker paths exist for photographers too.
        $this->post(self::PHOTO.'/free-tools/booking-check', ['a' => [5, 4, 0, 0]])->assertOk()->assertSee('There isn’t enough to go on yet');
        $this->post(self::PHOTO.'/free-tools/booking-check', ['a' => [0, 1, 2, 2]])->assertOk();
        $this->post(self::PHOTO.'/free-tools/booking-check', ['a' => [0, 1]])->assertStatus(422);
    }

    public function test_every_instant_tool_renders_for_both_niches(): void
    {
        $cases = [
            'quote' => ['a' => [2, 0, 2, 2], 'story' => 'went quiet after the quote', 'open_tool' => '1', 't' => ['name' => 'Dana', 'event' => 'May 3', 'question' => 'is it ok?']],
            'page' => ['a' => [1, 0, 1, 1], 'story' => 'budget too far', 'open_tool' => '1', 'ck' => ['0', '2']],
            'first' => ['a' => [3, 1, 3, 3], 'story' => 'replied monday too late', 'open_tool' => '1', 't' => ['business' => 'Acme']],
            'profit' => ['a' => [4, 3, 4, 4], 'open_tool' => '1', 't' => ['price' => '1000', 'hours' => '4', 'rate' => '25', 'costs' => '200']],
            'track' => ['a' => [5, 4, 0, 0], 'open_tool' => '1'],
        ];
        foreach ([self::BOOTH, self::PHOTO] as $origin) {
            foreach ($cases as $tool => $data) {
                $res = $this->post($origin.'/free-tools/booking-check', $data)->assertOk();
                $this->assertStringContainsString('data-tool="'.$tool.'"', $res->getContent(), $origin.' '.$tool);
            }
        }
        $this->post(self::BOOTH.'/free-tools/booking-check', $cases['track'])->assertSee('Event type');
        $this->post(self::PHOTO.'/free-tools/booking-check', $cases['track'])->assertSee('Session type')->assertDontSee('Event type');
    }

    public function test_review_requests_create_the_contact_on_the_same_internal_account_and_record_niche_and_domain(): void
    {
        $this->post(self::WWW.'/free-tools/local-search-review', [
            'name' => 'Jordan Rivera', 'email' => 'jordan@example.test', 'city' => 'Austin, TX', 'event' => 'Wedding photography', 'page' => 'https://studio.example.test/weddings',
            'utm_source' => 'meta',
        ])->assertOk()->assertSee('Request received.');
        $this->post(self::PHOTO.'/free-tools/google-ads-review', ['name' => 'Jordan Rivera', 'email' => 'jordan@example.test', 'site' => 'https://studio.example.test', 'spend' => '$500'])
            ->assertOk()->assertSee('Request received.');

        // One Contact (a repeat email is the same person), two requests, both on the designated internal Business.
        $this->assertSame(1, Contacts::query()->count());
        $this->assertSame(2, FreeToolRequest::query()->count());
        $this->assertSame(1, FreeToolRequest::query()->distinct()->count('contact_id'));
        $business = (int) \App\Models\BusinessLocation::query()->findOrFail($this->type->business_location_id)->business_id;
        foreach (FreeToolRequest::query()->get() as $row) {
            $this->assertSame($business, (int) $row->business_id);
            $this->assertSame('photographer', $row->source['niche']);
            $this->assertSame('photographer.test', $row->source['domain']);
            $this->assertSame('photographer.test', $row->source['host'] === 'www.photographer.test' ? 'photographer.test' : $row->source['host']);
        }

        // Validation names the photographer's field in photographer words.
        $this->post(self::PHOTO.'/free-tools/local-search-review', ['name' => 'J', 'email' => 'j@example.test', 'city' => 'Austin', 'page' => 'https://studio.example.test'])
            ->assertStatus(422)->assertSee('session type');
    }

    public function test_the_free_website_offer_page_and_its_form_work_for_photographers_without_photo_booth_testimonials(): void
    {
        $html = $this->get(self::PHOTO.'/website')->assertOk()->getContent();
        $text = $this->visible($html);
        $this->assertStringContainsString('FOR PHOTOGRAPHERS', $text);
        $this->assertStringContainsString('Your photography website.', $text);
        $this->assertStringContainsString('Tell us about your photography business', $text);
        $this->assertDoesNotMatchRegularExpression('/booth/i', $text);
        $this->assertStringNotContainsString('id="videos"', $html);
        $this->assertStringContainsString('alt="Example event photography: guests celebrating at a party"', $html);

        $res = $this->postJson(self::PHOTO.'/free-website/request', ['key' => 'abcdefabcdefabcdef12', 'name' => 'Jordan Rivera', 'email' => 'jordan@example.test', 'phone' => '+1 415 555 0101', 'tags' => ['utm_campaign' => 'spring']])
            ->assertOk()->assertJsonPath('ok', true);
        parse_str((string) parse_url($res->json('calendarUrl'), PHP_URL_QUERY), $q);
        $this->assertSame('photography', $q['industry']);
        $this->assertSame('spring', $q['utm_campaign']);
        $this->assertSame('free_website_preview', $q['utm_content']);
        $this->assertSame('free_website_preview', $q['offer']);
        $row = FreeToolRequest::query()->sole();
        $this->assertSame(['photographer', 'photographer.test'], [$row->source['niche'], $row->source['domain']]);
    }

    public function test_existing_hosts_are_isolated_from_the_new_domain(): void
    {
        // The marketing host and an unknown host never serve the photographer wording.
        $this->get('https://getmotiongrove.example/free-tools')->assertOk()->assertSee('Free tools for photo booth owners');
        $this->get('https://other.example/free-tools')->assertNotFound();
        // A photographer host serves the photographer tools only on its own domain: the booth domain still says booth.
        $this->get(self::BOOTH.'/free-tools')->assertOk()->assertSee('Free tools for photo booth owners');
    }
}
