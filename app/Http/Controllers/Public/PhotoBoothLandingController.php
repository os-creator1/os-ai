<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Library\FreeTools\AgencyCalendar;
use App\Library\FreeTools\BookingHandoff;
use App\Library\FreeTools\Context;
use App\Library\Marketing\MarketingSite;
use App\Library\WebsiteAnalytics\AnalyticsClientConfig;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The photo booth outreach landing page: the root of a photo booth domain (marketing.landing.photobooth_hosts), and
 * /photobooth/bookings on the marketing host. A cold-outreach page, so it is kept out of search results and carries no pricing.
 * Every consultation button goes to the marketing site's one existing booking destination (BookingHandoff). The existing
 * /photobooth page (MarketingController::photobooth) is a different page and is not touched.
 */
class PhotoBoothLandingController extends Controller
{
    /**
     * The two internal outreach hero variants (see the design's internal hand-off board). Chosen only by the outreach link's
     * utm_content, so each email can be told apart; there is no public navigation to them.
     */
    private const HERO = [
        'default' => [
            'h1' => 'More Leads = More Bookings',
            'lead' => 'MotionGrove helps you get found by local customers, respond while an inquiry is fresh, and decide which packages are worth selling. You get a clear next move and a real person who works with you for as long as you’re subscribed.',
            'mobileLead' => 'Get found, reply while it’s fresh, and sell packages that pay. With a real person beside you.',
        ],
        'variant_a' => [
            'h1' => 'Want more inquiries for the dates you still have open?',
            'lead' => 'Tell us which events you want more of. We’ll build the page those customers find, connect your inquiry form, and set up quote follow-up you approve.',
        ],
        'variant_b' => [
            'h1' => 'Sent the quote. Still waiting to hear back?',
            'lead' => 'We’ll set up quote follow-up in your voice that you approve once, and show you which inquiries turn into deposits.',
        ],
    ];

    public function __construct(
        private readonly MarketingSite $site,
        private readonly BookingHandoff $handoff,
        private readonly AnalyticsClientConfig $analytics,
        private readonly AgencyCalendar $agencyCalendar,
    ) {}

    public function show(Request $request): Response
    {
        abort_unless(Context::serves($request, $this->site), 404);

        // A landing page is only worth serving when its one call to action works.
        $base = $this->handoff->baseUrl();
        abort_if($base === null, 404);

        // The bottom calendar is the agency's own date-first scheduler; without one the buttons go to the booking page as before.
        $calendar = $this->agencyCalendar->resolve();

        $ft = new Context($request, $this->handoff, Context::isLandingHost($request));
        $hero = $this->hero((string) $request->query('utm_content', ''));
        $hero += ['mobileLead' => $hero['lead']];

        $tools = [
            'booking-check' => $ft->url('booking-check', 'landing'),
            'local-search-review' => $ft->url('local-search-review', 'landing'),
            'google-ads-review' => $ft->url('google-ads-review', 'landing'),
        ];

        return response()->view('photobooth-landing.show', [
            'hero' => $hero,
            'testimonials' => $this->site->testimonials(),
            // The main site's origin qualifications travel with its testimonials.
            'testimonialCopy' => [
                'jazmin' => (string) $this->site->get('copy.jazmin_disclaimer_home'),
                'unspecified' => (string) $this->site->get('copy.unspecified_disclaimer'),
            ],
            'calendar' => $calendar['embed'] ?? null,
            'cta' => $calendar !== null
                ? ['nav' => '#book', 'hero' => '#book', 'final' => '#book']
                : ['nav' => $ft->book('nav'), 'hero' => $ft->book('hero'), 'final' => $ft->book('final')],
            'tools' => $tools,
            'mainSite' => rtrim((string) config('app.url'), '/'),
            'analytics' => $calendar !== null
                ? $this->analytics->forAgencySite($calendar['site'], false)
                : $this->analytics->forFreeTools($base),
            'canonical' => $ft->home(),
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** @return array{h1: string, lead: string, mobileLead?: string} */
    private function hero(string $utmContent): array
    {
        foreach (['variant_a', 'variant_b'] as $variant) {
            if ($utmContent === $variant || str_starts_with($utmContent, $variant.'.')) {
                return self::HERO[$variant];
            }
        }

        return self::HERO['default'];
    }
}
