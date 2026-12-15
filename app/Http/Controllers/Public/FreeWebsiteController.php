<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Library\FreeTools\AgencyCalendar;
use App\Library\FreeTools\BookingHandoff;
use App\Library\FreeTools\Context;
use App\Library\FreeTools\ReviewIntakeUnavailable;
use App\Library\FreeTools\ReviewRequests;
use App\Library\GoogleAds\Attribution\AttributionParameters;
use App\Library\Marketing\MarketingSite;
use App\Library\Marketing\Niche;
use App\Library\WebsiteAnalytics\AnalyticsClientConfig;
use App\Models\FreeToolRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The free website preview landing page for photo booth owners and photographers (Meta campaign). Served at /photobooth/free-website
 * on the marketing host and at /website on a niche host (the wording is that niche's); the existing /photobooth Growth page and the photo booth landing page
 * are different pages and are not touched, so a campaign is switched by changing the ad destination.
 *
 * The form saves through the existing Free Tools intake (ReviewRequests): the internal MotionGrove account's Contact plus one
 * FreeToolRequest, before the visitor is shown anything but the choice screen. The choice (calendar or email) is recorded on
 * that same request afterwards. Nothing here sends a message to the visitor.
 */
class FreeWebsiteController extends Controller
{
    private const SLOT = 'free_website_preview';

    /** Tags used only when the visitor arrived without any UTM tag, so the booking is still attributable to this page (campaign: the niche's). */
    private function fallbackTags(Niche $niche): array
    {
        return ['utm_source' => 'meta', 'utm_medium' => 'paid_social', 'utm_campaign' => $niche['id.free_website_campaign']];
    }

    public function __construct(
        private readonly MarketingSite $site,
        private readonly BookingHandoff $handoff,
        private readonly ReviewRequests $requests,
        private readonly AnalyticsClientConfig $analytics,
        private readonly AgencyCalendar $agencyCalendar,
    ) {}

    public function show(Request $request): Response
    {
        return $this->render($request, false);
    }

    /** The page after a saved request (its own URL, for conversion tracking); a visit with no saved request is sent back to the form. */
    public function thanks(Request $request): Response
    {
        return $this->render($request, true);
    }

    private function render(Request $request, bool $thanks): Response
    {
        abort_unless(Context::serves($request, $this->site), 404);
        // A form that cannot save is worse than no page.
        abort_unless($this->requests->available(), 404);

        $ft = new Context($request, $this->handoff, Context::isLandingHost($request));
        $tags = $this->handoff->incoming($request);
        // The same agency calendar embed as the photo booth landing page's #book; null falls back to the booking page link.
        $calendar = $this->agencyCalendar->resolve();

        $n = $ft->niche;

        return response()->view('free-website.show', [
            'n' => $n,
            'thanks' => $thanks,
            'pixelId' => config('marketing.free_website.meta_pixel_id'),
            // The same page's two addresses on THIS host: the form, and where the form leads once the request is saved.
            'formUrl' => $this->pageUrl($request, false),
            'thanksUrl' => $this->pageUrl($request, true),
            'tags' => $tags,
            'events' => ReviewRequests::WEBSITE_EVENTS,
            // The SAME approved stories as the main website, testimonial 1 first; origin disclaimers travel with them.
            // (Photo booth customers' words: shown on the photo booth domain only, never as another niche's testimonials.)
            'testimonials' => $n['id.testimonials'] ? $this->site->testimonials() : null,
            'testimonialCopy' => [
                'jazmin' => (string) $this->site->get('copy.jazmin_disclaimer_home'),
                'unspecified' => (string) $this->site->get('copy.unspecified_disclaimer'),
            ],
            'tools' => [
                'booking-check' => $ft->url('booking-check', 'free_website'),
                'local-search-review' => $ft->url('local-search-review', 'free_website'),
                'google-ads-review' => $ft->url('google-ads-review', 'free_website'),
            ],
            'endpoints' => [
                'save' => url('free-website/request'),
            ],
            // The calendar button is offered only while the booking page exists.
            'calendar' => $calendar['embed'] ?? null,
            'calendarAvailable' => $this->handoff->baseUrl() !== null,
            'mainSite' => rtrim((string) config('app.url'), '/'),
            'analytics' => $calendar !== null
                ? $this->analytics->forAgencySite($calendar['site'], false)
                : $this->analytics->forFreeTools($this->handoff->baseUrl()),
            'canonical' => $ft->canonical('/website', $this->pageUrl($request, false)),
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function save(Request $request): JsonResponse
    {
        abort_unless(Context::serves($request, $this->site), 404);

        // A bot that fills the hidden field is told it worked; nothing is written.
        if (trim((string) $request->input(ReviewRequests::HONEYPOT)) !== '') {
            return response()->json(['ok' => true, 'uid' => null, 'calendarUrl' => null]);
        }

        $key = $request->input('key');
        if (! is_string($key) || preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            return response()->json(['ok' => false, 'errors' => ['form' => ['Please reload the page and try again.']]], 422);
        }

        $tags = array_filter(AttributionParameters::fromPayload((array) $request->input('tags', []))->columns(), fn ($v) => $v !== null && $v !== '');
        $ft = new Context($request, $this->handoff, Context::isLandingHost($request));
        $source = array_filter([
            'entry' => 'free_website',
            'tool' => 'free-website-preview',
            'host' => strtolower($request->getHost()),
            'photo_booth_domain' => $ft->onLandingHost,
            'niche' => $ft->niche->key,
            'domain' => preg_replace('/\Awww\./', '', strtolower($request->getHost())),
            'page' => $this->pagePath((string) $request->input('page')),
        ] + $tags, fn ($v) => $v !== null && $v !== '');

        $input = [
            'name' => $this->text($request->input('name'), 120),
            'email' => $this->text($request->input('email'), 190),
            'phone' => $this->text($request->input('phone'), 30),
        ];

        try {
            $outcome = $this->requests->submitWebsitePreview($input, $source, $key);
        } catch (ReviewIntakeUnavailable $e) {
            report($e);

            return response()->json(['ok' => false, 'errors' => ['form' => ['We could not save your request just now. Please try again in a little while.']]], 503);
        }

        if (isset($outcome['errors'])) {
            return response()->json(['ok' => false, 'errors' => $outcome['errors']], 422);
        }

        /** @var FreeToolRequest $saved */
        $saved = $outcome['request'];

        return response()->json([
            'ok' => true,
            'uid' => $saved->uid,
            'name' => $saved->name,
            'email' => $saved->email,
            // Built from the tags saved with the request, so the booking carries the same attribution.
            'calendarUrl' => $this->handoff->urlForTags(
                array_intersect_key((array) $saved->source, array_flip([...AttributionParameters::CLICK_IDS, ...AttributionParameters::UTMS])),
                self::SLOT,
                $this->fallbackTags($ft->niche),
                ['offer' => 'free_website_preview'],
                $ft->niche,
            ),
        ]);
    }

    public function choose(Request $request, string $uid): JsonResponse
    {
        abort_unless(Context::serves($request, $this->site), 404);
        $choice = $request->input('choice');
        abort_unless(is_string($choice) && in_array($choice, ['calendar', 'email'], true) && preg_match('/\A[0-9a-f-]{36}\z/i', $uid) === 1, 422);

        try {
            $saved = $this->requests->recordWebsitePreviewChoice(strtolower($uid), $choice);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false], 503);
        }

        return $saved === null ? response()->json(['ok' => false], 404) : response()->json(['ok' => true, 'choice' => $choice]);
    }

    /** @return string the form (or thank-you) address on the host the visitor is on, keeping their campaign tags */
    private function pageUrl(Request $request, bool $thanks): string
    {
        $onLanding = Context::isLandingHost($request);
        $path = ($onLanding ? 'website' : 'photobooth/free-website').($thanks ? '/thank-you' : '');
        $query = $this->handoff->incoming($request);

        return url($path).($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    private function pagePath(string $page): ?string
    {
        $path = parse_url($page, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? mb_substr($path, 0, 120) : null;
    }

    private function text(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }
}
