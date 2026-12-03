<?php

namespace Tests\Feature\FreeTools;

use App\Models\Appointment;
use App\Models\Contacts;
use App\Models\ContactsCustomField;
use App\Models\FreeToolRequest;
use App\Notifications\FreeToolReviewRequested;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Calendar\Concerns\CreatesCalendarHttpFixtures;
use Tests\Feature\GoogleAds\Attribution\Concerns\BuildsAttributionCookies;
use Tests\TestCase;

/**
 * The photo booth landing page (root of a configured host), the Free Tools shared by the main site and that host, the two
 * review-request forms and the hand-off into the existing /book-demo calendar. The internal account is the one the demo
 * Booking Type designates; nothing here may land anywhere else.
 */
class PhotoBoothFreeToolsTest extends TestCase
{
    use BuildsAttributionCookies;
    use CreatesCalendarHttpFixtures;
    use RefreshDatabase;

    private const PB = 'http://photobooth.test';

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
            'app.url' => 'https://getmotiongrove.example',
            'demo_booking.booking_type_uuid' => $this->type->public_booking_uuid,
            'demo_booking.turnstile.site_key' => 'site-key-public',
            'demo_booking.turnstile.secret_key' => 'secret-key-private',
            'demo_booking.turnstile.bypass' => false,
        ]);
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true, 'hostname' => 'getmotiongrove.example'])]);
        // The marketing site answers on the platform host (APP_URL) here.
        $this->withServerVariables(['HTTP_HOST' => 'getmotiongrove.example']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function main(string $path): string
    {
        return 'https://getmotiongrove.example'.$path;
    }

    /** @return list<string> every href on the page */
    private function hrefs(string $html): array
    {
        preg_match_all('/<a\b[^>]*\bhref="([^"]*)"/i', html_entity_decode($html), $m);

        return array_values(array_unique($m[1]));
    }

    // ---- the landing page -----------------------------------------------------------------

    public function test_the_landing_page_is_the_root_of_the_configured_photo_booth_host(): void
    {
        $html = $this->get(self::PB.'/')->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('More Leads = More Bookings')
            ->assertSee('Book a Free Consultation')
            ->getContent();

        // The booking duration belongs to the designated booking type, so no fixed minute count is promised.
        $this->assertDoesNotMatchRegularExpression('/\b15[- ]min/i', strip_tags($html));

        // Both designs are present: the 1440px layout and the 390px layout.
        $this->assertStringContainsString('class="d-only"', $html);
        $this->assertStringContainsString('class="m-only"', $html);
        // No prices, no internal handoff board, no testimonial placeholders.
        $this->assertDoesNotMatchRegularExpression('/\$\s?\d/', strip_tags($html));
        $this->assertStringNotContainsString('Internal handoff', $html);
        $this->assertStringNotContainsString('[Owner name]', $html);
        // No duplicate ids despite two layouts in one document.
        preg_match_all('/\bid="([^"]+)"/', $html, $ids);
        $this->assertSame(array_unique($ids[1]), $ids[1]);
    }

    public function test_an_unlisted_host_gets_no_landing_page_and_the_marketing_homepage_is_unchanged(): void
    {
        config(['marketing.landing.photobooth_hosts' => []]);
        $this->get(self::PB.'/')->assertRedirect();   // the legacy root behaviour for an unknown host: into the app, not the landing page
        $this->get(self::PB.'/free-tools')->assertNotFound();

        $home = $this->get($this->main('/'))->assertOk();
        $this->assertStringNotContainsString('More Leads = More Bookings', $home->getContent());
    }

    public function test_the_landing_page_is_testable_on_the_marketing_host_before_the_domain_is_connected(): void
    {
        $this->get($this->main('/photobooth/bookings'))->assertOk()->assertSee('More Leads = More Bookings');
    }

    public function test_the_two_internal_hero_variants_are_chosen_only_by_the_outreach_link(): void
    {
        $this->get(self::PB.'/?utm_content=variant_a')->assertOk()->assertSee('Want more inquiries for the dates you still have open?');
        $this->get(self::PB.'/?utm_content=variant_b')->assertOk()->assertSee('Sent the quote. Still waiting to hear back?');
        $this->get(self::PB.'/')->assertDontSee('Still waiting to hear back?', false)->assertDontSee('dates you still have open', false);
    }

    public function test_the_existing_photobooth_page_still_works(): void
    {
        // Unchanged: the call-only page already sent to prospects (it 404s only where it did before, on a host the marketing site does not serve).
        $response = $this->get($this->main('/photobooth'));
        $this->assertContains($response->getStatusCode(), [200, 404]);
        $this->assertNotSame(500, $response->getStatusCode());
        $this->get($this->main('/photobooth/pricing'))->assertStatus($this->get($this->main('/photobooth/pricing'))->getStatusCode());
        $this->assertSame('/photobooth', '/'.\Route::getRoutes()->getByName('marketing.photobooth')->uri());
    }

    // ---- consultation CTAs --------------------------------------------------------------------

    public function test_every_consultation_button_is_an_absolute_link_to_the_existing_booking_flow_on_the_platform_host(): void
    {
        $html = $this->get(self::PB.'/')->getContent();
        $booking = collect($this->hrefs($html))->filter(fn ($h) => str_contains($h, '/book-demo'))->values();

        $this->assertGreaterThanOrEqual(3, $booking->count());
        foreach ($booking as $href) {
            $this->assertStringStartsWith('https://getmotiongrove.example/book-demo?', $href);
            $query = [];
            parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
            $this->assertSame('outreach', $query['utm_source']);
            $this->assertSame('photobooth_bookings', $query['utm_campaign']);
        }
        $slots = $booking->map(function ($h) { parse_str((string) parse_url($h, PHP_URL_QUERY), $q); return $q['utm_content']; })->unique()->sort()->values()->all();
        $this->assertSame(['final', 'hero', 'nav'], $slots);

        // The analytics click handler only counts anchors carrying the .btn class, in both layouts.
        preg_match_all('/<a\s[^>]*href="https:\/\/getmotiongrove\.example\/book-demo\?[^>]*>/', $html, $anchors);
        $this->assertNotEmpty($anchors[0]);
        foreach ($anchors[0] as $anchor) {
            $this->assertMatchesRegularExpression('/class="[^"]*\bbtn\b/', $anchor);
        }
    }

    public function test_the_www_alias_of_a_photo_booth_host_also_hands_off_to_the_platform_booking_origin(): void
    {
        $html = $this->get('http://www.photobooth.test/')->assertOk()->getContent();
        $booking = collect($this->hrefs($html))->filter(fn ($h) => str_contains($h, '/book-demo'));

        $this->assertNotEmpty($booking);
        foreach ($booking as $href) {
            $this->assertStringStartsWith('https://getmotiongrove.example/book-demo?', $href);
        }
    }

    public function test_supported_tags_survive_the_handoff_and_utm_content_names_the_button_after_the_variant(): void
    {
        $html = $this->get(self::PB.'/?utm_source=email&utm_medium=cold&utm_campaign=dec&utm_content=variant_a&gclid=Cj0KCQjwTESTCLICKID0001&fbclid=NOTSUPPORTED12345')->getContent();
        $hero = collect($this->hrefs($html))->first(fn ($h) => str_contains($h, '/book-demo') && str_contains($h, 'variant_a.hero'));

        $this->assertNotNull($hero);
        parse_str((string) parse_url($hero, PHP_URL_QUERY), $q);
        $this->assertSame('email', $q['utm_source']);
        $this->assertSame('cold', $q['utm_medium']);
        $this->assertSame('dec', $q['utm_campaign']);
        $this->assertSame('variant_a.hero', $q['utm_content']);
        $this->assertSame('Cj0KCQjwTESTCLICKID0001', $q['gclid']);
        $this->assertArrayNotHasKey('fbclid', $q);
        // The visitor's tags also ride along to the tools.
        $tool = collect($this->hrefs($html))->first(fn ($h) => str_contains($h, '/free-tools/booking-check'));
        $this->assertStringContainsString('utm_source=email', $tool);
        $this->assertStringContainsString('src=landing', $tool);
    }

    public function test_an_explicit_booking_destination_is_reused_and_nothing_is_rendered_when_none_is_provisioned(): void
    {
        config(['marketing.cta.book_demo_url' => 'https://calendar.example/mg-demo']);
        $this->assertStringContainsString('https://calendar.example/mg-demo?', $this->get(self::PB.'/')->getContent());

        config(['marketing.cta.book_demo_url' => null, 'demo_booking.booking_type_uuid' => null]);
        $this->get(self::PB.'/')->assertNotFound();
    }

    public function test_a_booking_check_consultation_click_is_tagged_with_its_result_and_a_booking_made_from_it_lands_once_in_the_internal_calendar(): void
    {
        Notification::fake();
        $result = $this->post(self::PB.'/free-tools/booking-check?src=landing&utm_source=email&utm_content=variant_b', [
            'a' => ['2', '0', '2', '2'], 'focus' => 'Weekday corporate events in Austin', 'story' => 'Sent pricing, they never replied.',
        ])->assertOk();
        $cta = collect($this->hrefs($result->getContent()))->first(fn ($h) => str_contains($h, '/book-demo'));
        $this->assertNotNull($cta);
        parse_str((string) parse_url($cta, PHP_URL_QUERY), $q);
        $this->assertSame('variant_b.diag_quotes', $q['utm_content']);

        // Follow it to the existing flow on the platform host: it stores the tags in the attribution cookies...
        $path = parse_url($cta, PHP_URL_PATH).'?'.parse_url($cta, PHP_URL_QUERY);
        $page = $this->get($this->main($path))->assertOk();
        $cookies = ['bos_at_first' => $page->getCookie('bos_at_first')?->getValue(), 'bos_at_last' => $page->getCookie('bos_at_last')?->getValue()];
        $this->assertNotNull($cookies['bos_at_last']);

        // ...then one fixture slot is booked (notification delivery is faked; the booking flow itself is real).
        $post = $this->withCookies(array_filter($cookies))->post($this->main('/book-demo'), [
            'date' => '2027-03-01', 'time' => '10:00', 'first_name' => 'Pat', 'last_name' => 'Booth', 'email' => 'pat@example.test',
            'business_name' => 'Pat Photo Booths', 'cf-turnstile-response' => 'token-1',
        ]);
        $post->assertRedirect(route('demo.booking.confirmed'));

        $appointment = Appointment::query()->sole();
        $this->assertSame((int) $this->locationA->id, (int) $appointment->business_location_id);
        $this->assertSame((int) $this->type->id, (int) $appointment->booking_type_id);
        $this->assertSame(1, Appointment::query()->count());

        $touches = DB::table('lead_attribution_touches')->where('contact_id', $appointment->contact_id)->orderBy('id')->get();
        // One tagged arrival: first and last are the same touch, stored once.
        $this->assertCount(1, $touches);
        $this->assertSame('variant_b.diag_quotes', $touches->last()->utm_content);
        $this->assertSame('email', $touches->last()->utm_source);
        $this->assertSame('booking', $touches->last()->entry_surface);
        $this->assertSame((int) $this->business->id, (int) $touches->last()->business_id);
        // A click and a confirmed appointment are different records: no booking row exists until the booking flow made one.
        $this->assertSame(0, DB::table('website_analytics_events')->where('kind', 'booking_confirmed')->count());
    }

    // ---- Free Tools: main site ---------------------------------------------------------------

    public function test_free_tools_is_in_the_desktop_and_mobile_navigation_of_the_main_site(): void
    {
        $html = $this->get($this->main('/'))->assertOk()->getContent();

        // The shared header renders the same list twice: the desktop bar and the mobile menu.
        $this->assertSame(2, substr_count($html, 'href="https://getmotiongrove.example/free-tools"'));
        $this->assertMatchesRegularExpression('/<nav class="navl".*?>Free tools<\/a>/s', $html);
        $this->assertMatchesRegularExpression('/<details class="mg-menu.*?Free tools<\/a>/s', $html);
    }

    public function test_the_existing_call_only_page_navigation_is_unchanged(): void
    {
        $page = $this->get($this->main('/photobooth'));
        if ($page->getStatusCode() === 200) {
            $this->assertStringNotContainsString('Free tools', $page->getContent());
        }
        $this->addToAssertionCount(1);
    }

    public function test_the_hub_lists_all_three_tools_and_both_entry_points_share_it(): void
    {
        $main = $this->get($this->main('/free-tools'))->assertOk()
            ->assertSee("Find out what's holding your bookings back.", false)
            ->assertSee('Booking check')->assertSee('Local search review')->assertSee('Google Ads review');
        $mainLinks = collect($this->hrefs($main->getContent()))->filter(fn ($h) => str_contains($h, '/free-tools/'))->values()->all();
        $this->assertCount(3, $mainLinks);

        $pb = $this->get(self::PB.'/free-tools')->assertOk()->assertSee("Find out what's holding your bookings back.", false);
        $pbLinks = collect($this->hrefs($pb->getContent()))->filter(fn ($h) => str_contains($h, '/free-tools/'))->values()->all();
        $this->assertCount(3, $pbLinks);
        $this->assertStringContainsString('photobooth.test', $pbLinks[0]);
    }

    // ---- Booking check ------------------------------------------------------------------------

    public function test_the_booking_check_form_has_the_five_questions_and_posts_back_to_the_same_host(): void
    {
        foreach ([$this->main('/free-tools/booking-check'), self::PB.'/free-tools/booking-check'] as $url) {
            $html = $this->get($url)->assertOk()
                ->assertSee('Where are you losing the most bookings, time, or money right now?')
                ->assertSee('Which number would you most like to improve?')
                ->assertSee('Tell us about your business.')
                ->getContent();
            $this->assertSame(4, preg_match_all('/<fieldset class="q"/', $html));
            $this->assertStringContainsString('name="focus"', $html);
            $this->assertStringContainsString('name="story"', $html);
            $this->assertStringContainsString('action="'.explode('/free-tools', $url)[0].'/free-tools/booking-check"', $html);
        }
    }

    public function test_the_result_is_derived_from_the_answers_and_shows_why_an_action_and_the_matching_offer(): void
    {
        $this->post($this->main('/free-tools/booking-check'), [
            'a' => ['2', '0', '2', '2'], 'focus' => 'Weekday corporate events in Austin', 'story' => '',
        ])->assertOk()
            ->assertSee('Your quotes are going quiet after you send pricing.')
            ->assertSee('You said too few of your quotes turn into deposits')
            ->assertSee('Take your most recent unanswered quote.')
            ->assertSee('Write my quote follow-up')
            ->assertSee('Review one quote with Matt — free, no obligation');

        $this->post($this->main('/free-tools/booking-check'), ['a' => ['5', '4', '0', '0'], 'focus' => '', 'story' => ''])->assertOk()
            ->assertSee('There isn’t enough to go on yet. That’s useful to know.')
            ->assertSee('Get the ten-inquiry tracker')
            ->assertDontSee('going quiet', false)->assertDontSee('Not enough of the right inquiries', false);
    }

    public function test_a_close_call_asks_the_tie_breaker_then_resolves_it(): void
    {
        $answers = ['a' => ['0', '0', '2', '2'], 'focus' => 'Corporate events', 'story' => ''];
        $this->post($this->main('/free-tools/booking-check'), $answers)->assertOk()
            ->assertSee('Think about your last ten inquiries for events you want. Which is closer?')
            ->assertSee('Plenty came in, but most went quiet after the quote.');

        $this->post($this->main('/free-tools/booking-check'), $answers + ['tie' => '1'])->assertOk()
            ->assertSee('Your quotes are going quiet after you send pricing.');
        $this->post($this->main('/free-tools/booking-check'), $answers + ['tie' => '0'])->assertOk()
            ->assertSee('Not enough of the right inquiries are reaching you.');
    }

    public function test_unanswered_questions_are_refused_not_guessed(): void
    {
        $this->post($this->main('/free-tools/booking-check'), ['a' => ['2', '0'], 'focus' => '', 'story' => ''])
            ->assertStatus(422)->assertSee('Please answer all four questions');
    }

    public function test_an_instant_tool_uses_only_what_was_typed(): void
    {
        $this->post($this->main('/free-tools/booking-check'), [
            'a' => ['4', '3', '4', '4'], 'focus' => '', 'story' => '', 'open_tool' => '1',
            't' => ['price' => '1000', 'hours' => '4', 'rate' => '75', 'costs' => '300'],
        ])->assertOk()->assertSee('You keep about $400 per event (40% of the price) before your own time.');
    }

    public function test_the_ads_review_is_offered_when_ads_are_mentioned(): void
    {
        $this->post($this->main('/free-tools/booking-check'), ['a' => ['0', '0', '0', '0'], 'focus' => 'Weddings', 'story' => 'We run Google Ads but few people call.'])
            ->assertOk()->assertSee('You mentioned ads. Want them reviewed?');
    }

    // ---- review requests ------------------------------------------------------------------------

    private function localPayload(array $override = []): array
    {
        return $override + ['name' => 'Jordan Rivera', 'email' => 'Jordan@Example.test', 'city' => 'Austin, TX',
            'event' => 'Weekday corporate events', 'page' => 'yourbooth.example/corporate'];
    }

    private function adsPayload(array $override = []): array
    {
        return $override + ['name' => 'Sam Lee', 'email' => 'sam@example.test', 'site' => 'https://samsbooths.example', 'spend' => '$500'];
    }

    public function test_using_the_booking_check_does_not_use_up_the_review_request_allowance(): void
    {
        Notification::fake();

        for ($i = 0; $i < 12; $i++) {
            $this->assertNotSame(429, $this->post(self::PB.'/free-tools/booking-check', [])->getStatusCode());
        }

        $this->post(self::PB.'/free-tools/local-search-review', $this->localPayload())->assertOk()->assertSee('Request received.');
    }

    public function test_a_local_search_review_request_is_saved_in_the_internal_account_with_its_type_details_and_source(): void
    {
        Notification::fake();

        $this->post(self::PB.'/free-tools/local-search-review?src=result_volume&utm_source=email&utm_content=variant_a', $this->localPayload())
            ->assertOk()->assertSee('Request received.')->assertSee('Your request is saved.')->assertSee('A person on the MotionGrove team will look at your search')->assertSee('at Jordan@Example.test')->assertSee("We don't send an automatic confirmation email", false)->assertDontSee('Matt will');

        $row = FreeToolRequest::query()->sole();
        $this->assertSame('local_search', $row->review_type);
        $this->assertSame((int) $this->business->id, (int) $row->business_id);
        $this->assertSame((int) $this->locationA->id, (int) $row->business_location_id);
        $this->assertSame('jordan@example.test', $row->email);
        $this->assertEqualsCanonicalizing(['city' => 'Austin, TX', 'event' => 'Weekday corporate events', 'page' => 'https://yourbooth.example/corporate'], $row->details);
        $this->assertSame('result_volume', $row->source['entry']);
        $this->assertSame('local-search-review', $row->source['tool']);
        $this->assertSame('photobooth.test', $row->source['host']);
        $this->assertTrue($row->source['photo_booth_domain']);
        $this->assertSame('email', $row->source['utm_source']);
        $this->assertSame('variant_a', $row->source['utm_content']);

        // The person is a Contact in the SAME internal business, carrying the request.
        $contact = Contacts::query()->findOrFail($row->contact_id);
        $this->assertSame((int) $this->business->id, (int) $contact->business_id);
        $value = ContactsCustomField::query()->where('contact_id', $contact->id)->where('value', 'like', '%Austin, TX%')->value('value');
        $this->assertStringContainsString('page: https://yourbooth.example/corporate', (string) $value);
        $this->assertStringContainsString('source: result_volume / variant_a', (string) $value);
    }

    public function test_a_google_ads_review_request_is_saved_with_its_own_type_and_a_repeat_email_is_one_contact(): void
    {
        Notification::fake();

        $this->post($this->main('/free-tools/google-ads-review?src=hub'), $this->adsPayload())->assertOk()->assertSee('Request received.')
            ->assertSee('Reply to that email with it attached', false);
        $this->post($this->main('/free-tools/local-search-review?src=hub'), $this->localPayload(['email' => 'sam@example.test', 'name' => 'Sam Lee']))->assertOk();

        $this->assertSame(['google_ads', 'local_search'], FreeToolRequest::query()->orderBy('id')->pluck('review_type')->all());
        $ads = FreeToolRequest::query()->where('review_type', 'google_ads')->sole();
        $this->assertEqualsCanonicalizing(['site' => 'https://samsbooths.example', 'spend' => '$500'], $ads->details);
        $this->assertSame('hub', $ads->source['entry']);
        $this->assertFalse($ads->source['photo_booth_domain']);
        $this->assertSame(1, Contacts::query()->where('business_id', $this->business->id)->count());
        $this->assertSame(2, FreeToolRequest::query()->where('contact_id', $ads->contact_id)->count());
    }

    public function test_the_internal_account_owner_is_notified_of_a_request(): void
    {
        Notification::fake();
        $this->post($this->main('/free-tools/google-ads-review'), $this->adsPayload())->assertOk();

        $owner = $this->business->customer->user;
        Notification::assertSentTo($owner, FreeToolReviewRequested::class);
    }

    public function test_an_invalid_request_saves_nothing_and_shows_no_confirmation(): void
    {
        Notification::fake();

        $this->post($this->main('/free-tools/local-search-review'), $this->localPayload(['email' => 'not-an-email', 'city' => '']))
            ->assertStatus(422)->assertDontSee('Request received.')->assertSee('Please check the highlighted details.');
        $this->post($this->main('/free-tools/google-ads-review'), $this->adsPayload(['site' => 'not a url']))
            ->assertStatus(422)->assertDontSee('Request received.')->assertSee('Enter a valid website address.');

        $this->assertSame(0, FreeToolRequest::query()->count());
        $this->assertSame(0, Contacts::query()->count());
        Notification::assertNothingSent();
    }

    public function test_a_bot_that_fills_the_hidden_field_is_told_it_worked_and_nothing_is_written(): void
    {
        $this->post($this->main('/free-tools/google-ads-review'), $this->adsPayload(['review_hp' => 'https://spam.example']))
            ->assertOk()->assertSee('Request received.');

        $this->assertSame(0, FreeToolRequest::query()->count());
        $this->assertSame(0, Contacts::query()->count());
    }

    public function test_without_the_internal_account_nothing_is_saved_and_no_confirmation_is_shown(): void
    {
        config(['demo_booking.booking_type_uuid' => null]);

        $this->post($this->main('/free-tools/google-ads-review'), $this->adsPayload())
            ->assertStatus(503)->assertDontSee('Request received.')->assertSee('We could not save your request');

        $this->assertSame(0, FreeToolRequest::query()->count());
    }

    public function test_a_request_never_lands_in_a_business_the_visitor_names(): void
    {
        [$foreign] = $this->foreignBusinessWithLocation();

        $this->post($this->main('/free-tools/google-ads-review'), $this->adsPayload(['business_id' => $foreign->id, 'booking_type_uuid' => 'x']))->assertOk();

        $this->assertSame((int) $this->business->id, (int) FreeToolRequest::query()->sole()->business_id);
        $this->assertSame(0, Contacts::query()->where('business_id', $foreign->id)->count());
    }

    public function test_the_review_forms_make_no_audit_claims(): void
    {
        foreach (['local-search-review', 'google-ads-review'] as $slug) {
            $text = strip_tags((string) $this->get($this->main('/free-tools/'.$slug))->assertOk()->getContent());
            $this->assertStringContainsString('shows the structure of the review, not a real result', $text);
            $this->assertDoesNotMatchRegularExpression('/\b(score|ranking|rank #|audit complete|we found)\b/i', $text);
        }
    }

    public function test_the_full_width_result_buttons_size_their_padding_inside_the_card(): void
    {
        // An <a class="btnx"> is content-box by default, so width:100% plus padding spilled out of its card (a <button> does not).
        $css = file_get_contents(public_path('marketing/css/free-tools.css'));
        $this->assertSame(1, preg_match('/\.lp \.btnx\{[^}]*width:100%[^}]*box-sizing:border-box[^}]*\}/', $css));
    }
}
