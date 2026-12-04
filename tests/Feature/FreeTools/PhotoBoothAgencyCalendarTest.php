<?php

namespace Tests\Feature\FreeTools;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\AgencySite\AgencySiteBookingService;
use App\Library\AgencySite\AgencySiteManager;
use App\Models\AgencySite;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\AgencyBilling\Concerns\CreatesAgencySaasFixtures;
use Tests\TestCase;

/**
 * The photo booth landing page's bottom calendar: the same date-first embedded scheduler as /photobooth#book, linked to the
 * agency's own booking type, with the ordinary booking buttons as the fallback when that calendar is not available.
 * Fictional fixtures only.
 */
class PhotoBoothAgencyCalendarTest extends TestCase
{
    use CreatesAgencySaasFixtures;
    use RefreshDatabase;

    private const PB = 'http://photobooth.test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->platformAdminId();
        $this->ensureRequiredAppConfigRowsExist();
        $this->bindFakeAgencyStripe();
        config([
            'marketing.hosts' => [],
            'marketing.cta.book_demo_url' => 'https://calendar.example/motiongrove-demo',
            'marketing.landing.photobooth_hosts' => ['photobooth.test'],
        ]);
    }

    /** @return array{0: Workspace, 1: \App\Models\BookingType, 2: AgencySite} */
    private function boothSite(bool $publish = true): array
    {
        [$owner, $business, $agency] = $this->tenant(WorkspacePlanTier::Agency, 'Motion Grove Photo Booth Business', 'Motion Grove Photo Booth');
        app(\App\Library\Business\BusinessLocationManager::class)->upsertPrimaryLocation($business, ['service_mode' => 'storefront', 'country_code' => 'US']);
        $type = app(AgencySiteBookingService::class)->create((int) $owner->user_id, $agency, ['name' => 'Free consultation', 'duration_minutes' => 30, 'default_hours' => true]);
        $this->artisan('agency-site:init-original', ['workspace_uid' => $agency->uid, '--booking-type' => $type->public_booking_uuid, '--apply' => true])->assertSuccessful();
        $site = AgencySite::query()->where('agency_workspace_id', $agency->id)->firstOrFail();
        if ($publish) {
            $site = app(AgencySiteManager::class)->publish((int) $owner->user_id, $agency);
        }
        config(['marketing.landing.official_paths.photobooth' => (string) $agency->uid]);

        return [$agency, $type, $site];
    }

    public function test_the_bottom_calendar_is_the_agencys_date_first_scheduler_for_its_own_booking_type(): void
    {
        [, $type] = $this->boothSite();

        $html = $this->get(self::PB.'/')->assertOk()->getContent();

        // The real scheduler, starting on the date step, wired to THIS agency booking type's own endpoints.
        $this->assertStringContainsString('id="book"', $html);
        $this->assertStringContainsString('data-role="public-scheduler"', $html);
        $this->assertStringContainsString('data-step="date"', $html);
        preg_match('/data-config="([^"]*)"/', $html, $m);
        $config = json_decode(html_entity_decode($m[1]), true);
        $this->assertSame(route('public.booking.dates', [$type->public_booking_uuid], false), $config['datesUrl']);
        $this->assertSame(route('public.booking.slots', [$type->public_booking_uuid], false), $config['slotsUrl']);
        $this->assertSame(route('public.booking.store', [$type->public_booking_uuid], false), $config['storeUrl']);
        $this->assertSame(30, $config['durationMinutes']);
        $this->assertStringContainsString('Pick a time that suits you.', $html);
        $this->assertStringContainsString('30 minutes', $html);

        // Contact questions live in the details step that only opens after a time is chosen; no questionnaire precedes the dates.
        $this->assertLessThan(strpos($html, 'id="pb-form"'), strpos($html, 'id="pb-days"'));

        // The scheduler's step CSS needs <html class="js"> (set before the scheduler markup), or every step shows at once.
        $this->assertLessThan(strpos($html, 'id="pb-app"'), strpos($html, "classList.add('js')"));

        // Rendered once: no duplicate ids across the desktop and mobile layouts.
        preg_match_all('/\bid="([^"]+)"/', $html, $ids);
        $this->assertSame(array_unique($ids[1]), $ids[1]);
    }

    public function test_every_consultation_button_scrolls_to_the_calendar(): void
    {
        $this->boothSite();

        $html = $this->get(self::PB.'/')->assertOk()->getContent();

        $this->assertStringNotContainsString('calendar.example', $html);
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'href="#book"'));
    }

    public function test_the_page_reports_to_the_agency_site_property_when_the_calendar_is_shown(): void
    {
        [, , $site] = $this->boothSite();
        $key = app(\App\Library\WebsiteAnalytics\AnalyticsProperties::class)->ensureForAgencySite($site)->public_key;

        $html = $this->get(self::PB.'/')->assertOk()->getContent();

        $this->assertStringContainsString($key, html_entity_decode($html));
    }

    public function test_without_a_ready_agency_calendar_the_buttons_go_to_the_booking_page_as_before(): void
    {
        // No agency owns the official path.
        config(['marketing.landing.official_paths.photobooth' => null]);

        $html = $this->get(self::PB.'/')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-role="public-scheduler"', $html);
        $this->assertStringNotContainsString('id="book"', $html);
        $this->assertStringContainsString('https://calendar.example/motiongrove-demo', html_entity_decode($html));
    }

    public function test_an_unpublished_agency_site_shows_no_calendar(): void
    {
        $this->boothSite(false);

        $html = $this->get(self::PB.'/')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-role="public-scheduler"', $html);
        $this->assertStringContainsString('https://calendar.example/motiongrove-demo', html_entity_decode($html));
    }

    public function test_a_calendar_that_is_not_bookable_is_not_shown(): void
    {
        [, $type] = $this->boothSite();
        $type->forceFill(['is_active' => false])->save();

        $html = $this->get(self::PB.'/')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-role="public-scheduler"', $html);
    }

    public function test_the_landing_page_uses_the_main_sites_testimonials_with_testimonial_one_featured_on_top(): void
    {
        config(['marketing.testimonials' => [
            ['id' => 'story-1', 'youtubeId' => 'QBjC92lyUBc', 'format' => 'standard', 'order' => 1, 'featured' => true, 'visible' => true],
            ['id' => 'story-2', 'youtubeId' => 'KytVA5-R2DM', 'format' => 'standard', 'order' => 2, 'featured' => false, 'visible' => true],
            ['id' => 'story-3', 'youtubeId' => 'l7L4vXSwYMk', 'format' => 'standard', 'order' => 3, 'featured' => false, 'visible' => false],
        ]]);

        $html = $this->get(self::PB.'/')->assertOk()->getContent();

        $this->assertStringContainsString('All 2 owner videos', $html);
        $this->assertStringContainsString('From booth owners', $html);
        $this->assertStringContainsString('See More Testimonials', $html);
        // Testimonial 1 is the phone hero card's video AND the first of the full list; testimonial 2 follows; a hidden one never shows.
        $hero = strpos($html, 'From booth owners');
        $this->assertNotFalse($hero);
        $this->assertStringContainsString('st st-big', substr($html, $hero, 900));
        $this->assertStringContainsString('QBjC92lyUBc', substr($html, $hero, 1200));
        $list = strpos($html, 'All 2 owner videos');
        $this->assertLessThan(strpos($html, 'KytVA5-R2DM', $list), strpos($html, 'QBjC92lyUBc', $list));
        $this->assertStringNotContainsString('l7L4vXSwYMk', $html);
        // No invented names: the neutral label only.
        $this->assertStringContainsString('Client story 1', $html);
    }

    public function test_no_testimonial_section_is_rendered_when_there_are_no_real_testimonials(): void
    {
        config(['marketing.testimonials' => []]);

        $html = $this->get(self::PB.'/')->assertOk()->getContent();

        $this->assertStringNotContainsString('owner videos', $html);
        $this->assertStringNotContainsString('From booth owners', $html);
    }

    public function test_the_origin_disclaimer_and_tags_of_the_main_site_travel_with_the_testimonials(): void
    {
        config(['marketing.testimonials' => [
            ['id' => 'story-1', 'youtubeId' => 'QBjC92lyUBc', 'format' => 'standard', 'order' => 1, 'featured' => true, 'visible' => true, 'context' => null],
            ['id' => 'story-2', 'youtubeId' => 'KytVA5-R2DM', 'format' => 'standard', 'order' => 2, 'featured' => false, 'visible' => true, 'context' => 'jazmin_media'],
        ]]);

        $html = html_entity_decode($this->get(self::PB.'/')->assertOk()->getContent());

        $this->assertStringContainsString((string) config('marketing.copy.unspecified_disclaimer'), $html);
        $this->assertStringContainsString('Jazmin Media client', $html);
    }

    public function test_a_tagged_arrival_on_the_landing_page_is_captured_for_attribution_when_the_calendar_is_embedded(): void
    {
        $this->boothSite();

        foreach ([self::PB.'/', 'http://getmotiongrove.example/photobooth/bookings'] as $url) {
            config(['marketing.hosts' => ['getmotiongrove.example']]);
            $response = $this->get($url.'?utm_source=email&utm_medium=outreach&utm_campaign=booths')->assertOk();
            $names = array_map(fn ($c) => $c->getName(), $response->headers->getCookies());
            $this->assertContains(\App\Library\GoogleAds\Attribution\AttributionCookie::LAST, $names, $url);
        }
    }

    // ---- the free website preview page reuses the same calendar, inline ---------------------------

    /** The page is served only while the internal intake account resolves; this fixture's own business stands in for it. */
    private function freeWebsiteIntakeIsAvailable(\App\Models\BookingType $type): void
    {
        config(['demo_booking.booking_type_uuid' => $type->public_booking_uuid]);
    }

    public function test_the_free_website_page_embeds_the_same_agency_calendar_closed_until_the_request_is_saved(): void
    {
        [, $type] = $this->boothSite();
        $this->freeWebsiteIntakeIsAvailable($type);

        $html = $this->get(self::PB.'/website')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<section[^>]*id="book"[^>]*\bhidden\b/', $html);
        $this->assertStringContainsString('data-role="public-scheduler"', $html);
        $this->assertStringContainsString('data-step="date"', $html);
        preg_match('/data-config="([^"]*)"/', $html, $m);
        $config = json_decode(html_entity_decode($m[1]), true);
        $this->assertSame(route('public.booking.store', [$type->public_booking_uuid], false), $config['storeUrl']);
        // The choice screen opens it in place; nothing sends the visitor to another site for a call time.
        $this->assertStringContainsString('data-calendar-open', $html);
        $this->assertStringNotContainsString('calendar.example', $html);
        $this->assertStringNotContainsString('data-calendar-link', $html);
        $this->assertLessThan(strpos($html, 'id="pb-app"'), strpos($html, "classList.add('js')"));
        preg_match_all('/\bid="([^"]+)"/', $html, $ids);
        $this->assertSame(array_unique($ids[1]), $ids[1]);
    }

    public function test_the_free_website_page_falls_back_to_the_booking_page_link_without_a_ready_agency_calendar(): void
    {
        [, $type] = $this->boothSite(false);
        $this->freeWebsiteIntakeIsAvailable($type);

        $html = $this->get(self::PB.'/website')->assertOk()->getContent();

        $this->assertStringNotContainsString('id="book"', $html);
        $this->assertStringNotContainsString('data-calendar-open', $html);
        $this->assertStringContainsString('data-calendar-link', $html);
    }
}
