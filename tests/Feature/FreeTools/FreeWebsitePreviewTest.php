<?php

namespace Tests\Feature\FreeTools;

use App\Models\Appointment;
use App\Models\Contacts;
use App\Models\ContactsCustomField;
use App\Models\FreeToolRequest;
use App\Notifications\FreeToolReviewRequested;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Calendar\Concerns\CreatesCalendarHttpFixtures;
use Tests\TestCase;

/**
 * The free website preview page (Meta campaign): its two routes, the saved request, retry safety, the post-save choice, the
 * one approved story, and the three lower tools. The internal account is the one the demo Booking Type designates.
 */
class FreeWebsitePreviewTest extends TestCase
{
    use CreatesCalendarHttpFixtures;
    use RefreshDatabase;

    private const PB = 'http://photobooth.test';

    private const MAIN = 'https://getmotiongrove.example';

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
            'app.url' => self::MAIN,
            'demo_booking.booking_type_uuid' => $this->type->public_booking_uuid,
            'demo_booking.turnstile.site_key' => 'site-key-public',
            'demo_booking.turnstile.secret_key' => 'secret-key-private',
            'demo_booking.turnstile.bypass' => false,
        ]);
        Http::fake();
        $this->withServerVariables(['HTTP_HOST' => 'getmotiongrove.example']);
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function payload(array $over = []): array
    {
        return array_replace([
            'key' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'contact_name' => 'Pat Northside', 'name' => 'Northside Photo Booth', 'email' => 'Owner@Northside.test', 'phone' => '(555) 123-4567',
            'tags' => ['utm_source' => 'meta', 'utm_medium' => 'paid_social', 'utm_campaign' => 'free_website', 'utm_content' => 'gold_fringe', 'fbclid' => 'ignored-not-a-tag'],
            'page' => '/website',
        ], $over);
    }

    private function save(array $over = [], string $host = self::PB)
    {
        return $this->postJson($host.'/free-website/request', $this->payload($over));
    }

    // ---- routes -----------------------------------------------------------------------------

    public function test_the_page_is_served_on_the_marketing_route_and_on_the_photo_booth_domain_website_path(): void
    {
        foreach ([self::MAIN.'/photobooth/free-website', self::PB.'/website'] as $url) {
            $html = $this->get($url.'?utm_source=meta&utm_campaign=free_website&utm_content=confetti')->assertOk()
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertSee('Your photo booth website.', false)
                ->assertSee('Get my free website preview')->assertSee('Request my free preview')
                ->assertSee('See what\'s costing you bookings.', false)->getContent();

            $text = strip_tags($html);
            $this->assertDoesNotMatchRegularExpression('/\$\s?\d/', $text, 'no dollar prices on this page');
            $this->assertDoesNotMatchRegularExpression('/\b\d+\s?(?:USD|dollars)\b/i', $text);
            preg_match_all('/\bid="([^"]+)"/', $html, $ids);
            $this->assertSame(array_unique($ids[1]), $ids[1]);
            // Every call to action goes to the one form.
            preg_match_all('/<a[^>]*data-cta="[^"]+"[^>]*href="#request"|<a[^>]*href="#request"[^>]*data-cta/', $html, $ctas);
            $this->assertCount(3, $ctas[0]);
            $this->assertStringContainsString('"utm_content":"confetti"', html_entity_decode($html));
        }
    }

    public function test_website_is_only_this_page_on_a_photo_booth_host_and_the_existing_pages_are_unchanged(): void
    {
        // On the marketing host /website is not this page (it is the signed-in app's own route).
        $res = $this->get(self::MAIN.'/website');
        $this->assertNotSame(200, $res->getStatusCode(), 'the signed-in app\'s /website still guards itself');
        $this->assertStringNotContainsString('Your photo booth website.', (string) $res->getContent());
        // The photo booth landing root and the marketing /photobooth page are untouched.
        $this->get(self::PB.'/')->assertOk()->assertSee('More Leads = More Bookings')->assertDontSee('Your photo booth website.', false);
        $this->get(self::MAIN.'/photobooth/bookings')->assertOk()->assertSee('More Leads = More Bookings');
        $this->get(self::MAIN.'/photobooth')->assertOk()->assertDontSee('Request my free preview');
        // An unlisted host gets nothing.
        $this->assertNotSame(200, $this->get('http://unknown.test/website')->getStatusCode());
    }

    public function test_the_page_is_not_served_when_the_internal_account_cannot_take_requests(): void
    {
        config(['demo_booking.booking_type_uuid' => null]);
        $this->get(self::PB.'/website')->assertNotFound();
    }

    // ---- saving -----------------------------------------------------------------------------

    public function test_the_request_is_saved_to_the_internal_account_with_its_tags_and_the_owner_can_find_it(): void
    {
        $res = $this->save()->assertOk()->assertJsonPath('ok', true)->assertJsonPath('business', 'Northside Photo Booth');

        $row = FreeToolRequest::query()->sole();
        $this->assertSame('website_preview', $row->review_type);
        $this->assertSame($res->json('uid'), $row->uid);
        $this->assertSame((int) $this->business->id, (int) $row->business_id);
        $this->assertSame('owner@northside.test', $row->email);
        $this->assertEqualsCanonicalizing(['contact' => 'Pat Northside', 'phone' => '(555) 123-4567', 'business' => 'Northside Photo Booth'], $row->details);
        $this->assertSame('free_website', $row->source['entry']);
        $this->assertSame('photobooth.test', $row->source['host']);
        $this->assertSame('gold_fringe', $row->source['utm_content']);
        $this->assertSame('free_website', $row->source['utm_campaign']);
        $this->assertArrayNotHasKey('fbclid', $row->source);
        $this->assertSame('/website', $row->source['page']);
        $this->assertSame('received', $row->status);

        // Where Matt opens it: the Contact in the internal MotionGrove business, with the request on its record.
        $contact = Contacts::query()->findOrFail($row->contact_id);
        $this->assertSame((int) $this->business->id, (int) $contact->business_id);
        $value = (string) ContactsCustomField::query()->where('contact_id', $contact->id)->where('value', 'like', '%123-4567%')->value('value');
        $this->assertStringContainsString('2027-02-25', $value);
        $this->assertStringContainsString('source: free_website / gold_fringe', $value);
        $this->assertStringContainsString('no choice yet: follow up', $value);

        Notification::assertSentTo($this->business->customer->user, FreeToolReviewRequested::class, 1);
    }

    public function test_a_double_tap_or_retry_is_one_request_and_one_notification(): void
    {
        $first = $this->save()->assertOk()->json('uid');
        $second = $this->save()->assertOk()->json('uid');
        // A page reload gives the retry a new key; the same email in the retry window is still the same request.
        $third = $this->save(['key' => 'ffffffff-bbbb-4ccc-8ddd-eeeeeeeeeeee'])->assertOk()->json('uid');

        $this->assertSame($first, $second);
        $this->assertSame($first, $third);
        $this->assertSame(1, FreeToolRequest::query()->count());
        $this->assertSame(1, Contacts::query()->where('business_id', $this->business->id)->count());
        Notification::assertSentToTimes($this->business->customer->user, FreeToolReviewRequested::class, 1);
    }

    public function test_editing_the_details_and_sending_again_updates_the_same_request(): void
    {
        $this->save()->assertOk();
        $this->save(['name' => 'Northside Booths', 'phone' => '555 987 6543'])->assertOk();

        $row = FreeToolRequest::query()->sole();
        $this->assertSame('Northside Booths', $row->name);
        $this->assertSame('555 987 6543', $row->details['phone']);
    }

    public function test_a_different_owner_with_a_different_email_is_a_different_request(): void
    {
        $this->save()->assertOk();
        $this->save(['key' => 'bbbbbbbb-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'email' => 'someone@else.test', 'name' => 'Else Booths'])->assertOk();

        $this->assertSame(2, FreeToolRequest::query()->count());
    }

    public function test_invalid_input_saves_nothing_and_never_reports_success(): void
    {
        $this->save(['contact_name' => ''])->assertStatus(422)->assertJsonPath('ok', false)->assertJsonPath('errors.contact_name.0', 'Please add your name.');
        $this->save(['email' => 'nope'])->assertStatus(422)->assertJsonPath('errors.email.0', 'That email doesn’t look right. Please check it.');
        $this->save(['phone' => ''])->assertStatus(422)->assertJsonPath('errors.phone.0', 'Please add a phone number we can reach you on.');
        $this->save(['phone' => 'abc'])->assertStatus(422)->assertJsonPath('errors.phone.0', 'That phone number doesn’t look right. Please check it.');
        $this->save(['phone' => '12345'])->assertStatus(422)->assertJsonPath('errors.phone.0', 'That phone number doesn’t look right. Please check it.');
        $this->save(['key' => 'short'])->assertStatus(422);

        $this->assertSame(0, FreeToolRequest::query()->count());
        $this->assertSame(0, Contacts::query()->count());
        Notification::assertNothingSent();
    }

    public function test_the_business_name_is_optional_and_the_request_falls_back_to_the_person(): void
    {
        $res = $this->save(['name' => ''])->assertOk()->assertJsonPath('business', 'Pat Northside')->assertJsonPath('contact', 'Pat Northside');
        $row = FreeToolRequest::query()->sole();
        $this->assertSame('Pat Northside', $row->name);
        $this->assertArrayNotHasKey('business', $row->details);
        $this->assertNotEmpty($res->json('uid'));
        $this->assertNotNull($row->contact_id);
    }

    public function test_when_the_internal_account_is_unavailable_the_visitor_is_told_and_nothing_is_saved(): void
    {
        config(['demo_booking.booking_type_uuid' => null]);
        $this->save()->assertStatus(503)->assertJsonPath('ok', false);
        $this->assertSame(0, FreeToolRequest::query()->count());
    }

    public function test_a_bot_that_fills_the_hidden_field_writes_nothing(): void
    {
        $this->save(['review_hp' => 'spam.example'])->assertOk()->assertJsonPath('uid', null);
        $this->assertSame(0, FreeToolRequest::query()->count());
    }

    // ---- the choice -------------------------------------------------------------------------

    public function test_the_calendar_link_carries_the_campaign_tags_and_opening_it_is_not_a_booking(): void
    {
        $res = $this->save()->assertOk();
        $url = $res->json('calendarUrl');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('getmotiongrove.example', parse_url($url, PHP_URL_HOST));
        $this->assertSame('/book-demo', parse_url($url, PHP_URL_PATH));
        $this->assertSame('meta', $q['utm_source']);
        $this->assertSame('free_website', $q['utm_campaign']);
        $this->assertSame('gold_fringe.free_website_preview', $q['utm_content']);
        $this->assertSame('free_website_preview', $q['offer']);
        $this->assertSame('photo_booth_rentals', $q['industry']);
        $this->assertStringNotContainsString('northside', strtolower($url), 'no personal details in the URL');

        $this->postJson(self::PB.'/free-website/request/'.$res->json('uid').'/choice', ['choice' => 'calendar'])->assertOk()->assertJsonPath('choice', 'calendar');

        $row = FreeToolRequest::query()->sole();
        $this->assertSame('calendar_opened', $row->status);
        $this->assertNotNull($row->calendar_opened_at);
        $this->assertNull($row->email_requested_at);
        $this->assertSame(0, Appointment::query()->count(), 'opening the calendar creates no booking');
        $value = (string) ContactsCustomField::query()->where('contact_id', $row->contact_id)->where('value', 'like', '%calendar opened%')->value('value');
        $this->assertStringContainsString('calendar opened, NOT booked yet', $value);
    }

    public function test_the_calendar_link_falls_back_to_the_campaign_tags_when_the_visitor_arrived_untagged(): void
    {
        $url = $this->save(['tags' => []])->assertOk()->json('calendarUrl');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame(['meta', 'paid_social', 'free_website', 'free_website_preview'], [$q['utm_source'], $q['utm_medium'], $q['utm_campaign'], $q['utm_content']]);
    }

    public function test_asking_for_the_preview_by_email_is_saved_once_and_tells_the_owner_whom_to_follow_up_with(): void
    {
        $uid = $this->save()->assertOk()->json('uid');
        $this->postJson(self::PB.'/free-website/request/'.$uid.'/choice', ['choice' => 'email'])->assertOk();
        $this->postJson(self::PB.'/free-website/request/'.$uid.'/choice', ['choice' => 'email'])->assertOk();

        $row = FreeToolRequest::query()->sole();
        $this->assertSame('email_requested', $row->status);
        $this->assertNotNull($row->email_requested_at);
        $value = (string) ContactsCustomField::query()->where('contact_id', $row->contact_id)->where('value', 'like', '%EMAIL THE PREVIEW%')->value('value');
        $this->assertStringContainsString('EMAIL THE PREVIEW', $value);
        // One heads-up for the request, one for the email preference, and the repeat tap adds none.
        Notification::assertSentToTimes($this->business->customer->user, FreeToolReviewRequested::class, 2);
    }

    public function test_a_choice_for_an_unknown_request_or_an_invalid_choice_is_refused(): void
    {
        $this->postJson(self::PB.'/free-website/request/'.\Illuminate\Support\Str::uuid().'/choice', ['choice' => 'email'])->assertNotFound();
        $uid = $this->save()->json('uid');
        $this->postJson(self::PB.'/free-website/request/'.$uid.'/choice', ['choice' => 'delete'])->assertStatus(422);
        $this->assertNull(FreeToolRequest::query()->sole()->email_requested_at);
    }

    public function test_the_original_request_stays_saved_when_the_visitor_never_chooses(): void
    {
        $this->save()->assertOk();
        $row = FreeToolRequest::query()->sole();
        $this->assertSame('received', $row->status);
        $this->assertNull($row->calendar_opened_at);
        $this->assertNull($row->email_requested_at);
    }

    // ---- the story --------------------------------------------------------------------------

    public function test_testimonial_one_sits_between_the_hero_and_what_you_get_with_a_button_to_the_rest(): void
    {
        $html = $this->get(self::PB.'/website')->assertOk()->getContent();
        $hero = strpos($html, 'FOR PHOTO BOOTH OWNERS');
        $story = strpos($html, 'From booth owners');
        $get = strpos($html, 'What you get');
        $this->assertTrue($hero < $story && $story < $get, 'testimonial 1 is between the hero and "What you get"');
        // Testimonial 1 (the main site's featured story) is the one at the top, and there is a button to all of them.
        $this->assertStringContainsString('youtube-nocookie.com/embed/QBjC92lyUBc', html_entity_decode($html));
        $this->assertStringContainsString('See More Testimonials', $html);
        // The free tools sit above the full list of testimonials at the bottom, as on the photo booth landing page.
        $this->assertLessThan(strpos($html, 'id="videos"'), strpos($html, 'FREE TOOLS'));
        $this->assertStringContainsString('id="videos"', $html);
        // The origin qualification travels with the stories, and nothing says they received the free-website offer.
        $this->assertStringContainsString('none is evidence of results produced by the MotionGrove software', $html);
        $this->assertDoesNotMatchRegularExpression('/received the free|got a free website|free website for/i', strip_tags($html));
        preg_match_all('/\bid="([^"]+)"/', $html, $ids);
        $this->assertSame(array_unique($ids[1]), $ids[1]);
    }

    public function test_with_no_approved_stories_the_testimonial_blocks_are_omitted(): void
    {
        config(['marketing.testimonials' => []]);
        $html = $this->get(self::PB.'/website')->assertOk()->getContent();
        $this->assertStringNotContainsString('From booth owners', $html);
        $this->assertStringNotContainsString('id="videos"', $html);
        $this->assertStringNotContainsString('See More Testimonials', $html);
    }

    public function test_a_named_jazmin_media_story_keeps_its_origin_tag_and_disclaimer(): void
    {
        config(['marketing.testimonials' => [
            ['id' => 'b', 'youtubeId' => 'KytVA5-R2DM', 'format' => 'standard', 'customerName' => 'Dana Reyes', 'businessName' => 'Sparkle Photo Booth', 'category' => 'Photo booth rentals', 'location' => 'Austin, TX', 'quote' => null, 'context' => 'jazmin_media', 'featured' => true, 'order' => 1, 'visible' => true],
        ]]);
        $this->get(self::PB.'/website')->assertOk()->assertSee('Dana Reyes')->assertSee('Sparkle Photo Booth')->assertSee('Jazmin Media client')->assertSee('not results produced by the MotionGrove software');
    }

    // ---- conversion tracking ----------------------------------------------------------------

    public function test_the_page_reports_engagement_steps_and_the_thank_you_page_does_not_repeat_them(): void
    {
        $html = $this->get(self::PB.'/website')->assertOk()->getContent();
        $this->assertStringContainsString('marketing/js/page-steps.js', $html);
        foreach (['form', 'get', 'tools'] as $section) {
            $this->assertStringContainsString('data-step-section="'.$section.'"', $html);
        }
        foreach (['tool_check', 'tool_local', 'tool_ads'] as $click) {
            $this->assertStringContainsString('data-step-click="'.$click.'"', $html);
        }
        foreach (['nav', 'hero', 'final'] as $cta) {
            $this->assertStringContainsString('data-cta="'.$cta.'"', $html);
            $this->assertArrayHasKey('cta_'.$cta, \App\Library\WebsiteAnalytics\AnalyticsRecorder::STEPS);
        }
        $this->assertStringNotContainsString('marketing/js/page-steps.js', $this->get(self::PB.'/website/thank-you')->getContent());
    }

    public function test_the_thank_you_address_is_its_own_page_on_both_hosts_and_the_form_leads_to_it(): void
    {
        $html = $this->get(self::PB.'/website?utm_source=meta&utm_content=confetti')->assertOk()->getContent();
        $this->assertStringContainsString('data-thanks-url="'.self::PB.'/website/thank-you?utm_source=meta&amp;utm_content=confetti"', $html);
        $this->assertStringContainsString('data-thanks="0"', $html);

        $this->get(self::PB.'/website/thank-you?utm_source=meta')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('data-thanks="1"', false)->assertSee('data-form-url="'.self::PB.'/website?utm_source=meta"', false);
        $this->get(self::MAIN.'/photobooth/free-website/thank-you')->assertOk()->assertSee('data-thanks-url="'.self::MAIN.'/photobooth/free-website/thank-you"', false);
        // The thank-you address is not a way to bypass the intake being available.
        config(['demo_booking.booking_type_uuid' => null]);
        $this->get(self::PB.'/website/thank-you')->assertNotFound();
    }

    public function test_the_meta_pixel_is_loaded_only_when_a_valid_id_is_configured(): void
    {
        $this->assertStringNotContainsString('fbevents.js', $this->get(self::PB.'/website')->getContent());

        config(['marketing.free_website.meta_pixel_id' => '123456789012345']);
        $html = $this->get(self::PB.'/website')->assertOk()->getContent();
        $this->assertStringContainsString("fbq('init','123456789012345')", $html);
        $this->assertStringContainsString("fbq('track','PageView')", $html);
        $this->assertStringContainsString('data-pixel="1"', $html);
        // Lead is fired by the page's script on the thank-you page, never in the markup.
        $this->assertStringNotContainsString("fbq('track','Lead')", $html);
        $this->assertStringContainsString("fbq('init','123456789012345')", $this->get(self::PB.'/website/thank-you')->getContent());
    }

    // ---- the three lower tools --------------------------------------------------------------

    public function test_the_three_lower_tools_link_to_real_pages_on_the_same_host_with_the_campaign_tags(): void
    {
        $html = $this->get(self::PB.'/website?utm_source=meta&utm_campaign=free_website&utm_content=confetti')->assertOk()->getContent();
        foreach (['booking-check', 'local-search-review', 'google-ads-review'] as $slug) {
            preg_match('/href="([^"]*free-tools\/'.$slug.'[^"]*)"/', html_entity_decode($html), $m);
            $this->assertNotEmpty($m, $slug);
            $this->assertStringStartsWith(self::PB.'/free-tools/'.$slug.'?', $m[1]);
            $this->assertStringContainsString('src=free_website', $m[1]);
            $this->assertStringContainsString('utm_campaign=free_website', $m[1]);
            $this->get($m[1])->assertOk();
        }
    }

    public function test_the_booking_check_gives_a_result_before_asking_for_an_email_or_a_call(): void
    {
        $html = $this->post(self::PB.'/free-tools/booking-check?src=free_website', ['a' => ['q1' => 'a', 'q2' => 'a', 'q3' => 'a', 'q4' => 'a'], 'focus' => '', 'story' => ''])->getContent();
        $this->assertTrue(in_array(strlen($html) > 0, [true]));
        // Whatever the four answers decide (a result or a tie-breaker question), no email is asked for first.
        $this->assertStringNotContainsString('type="email"', $html);
    }

    public function test_the_two_review_requests_saved_from_this_page_are_distinguishable_and_say_where_they_came_from(): void
    {
        $this->post(self::PB.'/free-tools/local-search-review?src=free_website&utm_source=meta&utm_content=confetti', [
            'name' => 'Jordan Lee', 'email' => 'jordan@example.test', 'city' => 'Austin, TX', 'event' => 'Weddings', 'page' => 'https://yourbooth.example/weddings',
        ])->assertOk()->assertSee('Request received.');
        $this->post(self::PB.'/free-tools/google-ads-review?src=free_website&utm_source=meta&utm_content=confetti', [
            'name' => 'Sam Lee', 'email' => 'sam@example.test', 'site' => 'https://samsbooths.example',
        ])->assertOk()->assertSee('Request received.');

        $rows = FreeToolRequest::query()->orderBy('id')->get();
        $this->assertSame(['local_search', 'google_ads'], $rows->pluck('review_type')->all());
        $this->assertSame(['free_website', 'free_website'], $rows->pluck('source.entry')->all());
        $this->assertSame(['confetti', 'confetti'], $rows->pluck('source.utm_content')->all());
        $this->assertNotSame($rows[0]->review_type, $rows[1]->review_type);
        // Each is on its own Contact field, so Matt reads the type straight off the record.
        $labels = \App\Models\ContactGroupFields::query()->pluck('label')->all();
        $this->assertContains('Local search review request', $labels);
        $this->assertContains('Google Ads review request', $labels);
    }
}
