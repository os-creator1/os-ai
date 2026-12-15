<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Library\FreeTools\AgencyCalendar;
use App\Library\FreeTools\BookingHandoff;
use App\Library\FreeTools\Context;
use App\Library\Marketing\MarketingSite;
use App\Library\Marketing\Niche;
use App\Library\WebsiteAnalytics\AnalyticsClientConfig;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The outreach landing page: the root of a niche domain (the photo booth hosts, the photographer hosts), and
 * /photobooth/bookings on the marketing host (photo booth wording). A cold-outreach page, so it is kept out of search results and carries no pricing.
 * Every consultation button goes to the marketing site's one existing booking destination (BookingHandoff). The existing
 * /photobooth page (MarketingController::photobooth) is a different page and is not touched.
 */
class PhotoBoothLandingController extends Controller
{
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
        $n = $ft->niche;
        $hero = $this->hero($n, (string) $request->query('utm_content', ''));

        $tools = [
            'booking-check' => $ft->url('booking-check', 'landing'),
            'local-search-review' => $ft->url('local-search-review', 'landing'),
            'google-ads-review' => $ft->url('google-ads-review', 'landing'),
        ];

        return response()->view('photobooth-landing.show', [
            'n' => $n,
            'hero' => $hero,
            // The approved stories are photo booth customers' own words: they are shown on the photo booth domain only and are
            // never presented as another niche's testimonials.
            'testimonials' => $n['id.testimonials'] ? $this->site->testimonials() : null,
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
            'canonical' => $ft->canonical('/', $ft->home()),
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * The two internal outreach hero variants (see the design's internal hand-off board). Chosen only by the outreach link's
     * utm_content, so each email can be told apart; there is no public navigation to them. The wording is the niche's.
     *
     * @return array{h1: string, lead: string, mobileLead: string}
     */
    private function hero(Niche $niche, string $utmContent): array
    {
        $variant = 'default';
        foreach (['variant_a', 'variant_b'] as $candidate) {
            if ($utmContent === $candidate || str_starts_with($utmContent, $candidate.'.')) {
                $variant = $candidate;
            }
        }

        $hero = $niche['hero.'.$variant];

        return ['h1' => $hero['h1'], 'lead' => $hero['lead'], 'mobileLead' => $hero['mobile_lead'] ?? $hero['lead']];
    }
}
