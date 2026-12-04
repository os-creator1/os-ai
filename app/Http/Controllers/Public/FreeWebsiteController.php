<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Library\FreeTools\BookingHandoff;
use App\Library\FreeTools\Context;
use App\Library\FreeTools\ReviewIntakeUnavailable;
use App\Library\FreeTools\ReviewRequests;
use App\Library\GoogleAds\Attribution\AttributionParameters;
use App\Library\Marketing\MarketingSite;
use App\Library\WebsiteAnalytics\AnalyticsClientConfig;
use App\Models\FreeToolRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The free website preview landing page for photo booth owners (Meta campaign). Served at /photobooth/free-website on the
 * marketing host and at /website on a photo booth host; the existing /photobooth Growth page and the photo booth landing page
 * are different pages and are not touched, so a campaign is switched by changing the ad destination.
 *
 * The form saves through the existing Free Tools intake (ReviewRequests): the internal MotionGrove account's Contact plus one
 * FreeToolRequest, before the visitor is shown anything but the choice screen. The choice (calendar or email) is recorded on
 * that same request afterwards. Nothing here sends a message to the visitor.
 */
class FreeWebsiteController extends Controller
{
    private const SLOT = 'free_website_preview';

    /** Tags used only when the visitor arrived without any UTM tag, so the booking is still attributable to this page. */
    private const FALLBACK_TAGS = ['utm_source' => 'meta', 'utm_medium' => 'paid_social', 'utm_campaign' => 'free_website'];

    public function __construct(
        private readonly MarketingSite $site,
        private readonly BookingHandoff $handoff,
        private readonly ReviewRequests $requests,
        private readonly AnalyticsClientConfig $analytics,
    ) {}

    public function show(Request $request): Response
    {
        abort_unless(Context::serves($request, $this->site), 404);
        // A form that cannot save is worse than no page.
        abort_unless($this->requests->available(), 404);

        $ft = new Context($request, $this->handoff, Context::isLandingHost($request));
        $tags = $this->handoff->incoming($request);

        return response()->view('free-website.show', [
            'tags' => $tags,
            'events' => ReviewRequests::WEBSITE_EVENTS,
            'story' => $this->story(),
            'storyCopy' => [
                'jazmin' => (string) $this->site->get('copy.jazmin_disclaimer_home'),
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
            'calendarAvailable' => $this->handoff->baseUrl() !== null,
            'mainSite' => rtrim((string) config('app.url'), '/'),
            'analytics' => $this->analytics->forFreeTools($this->handoff->baseUrl()),
            'canonical' => $request->url(),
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
            'page' => $this->pagePath((string) $request->input('page')),
        ] + $tags, fn ($v) => $v !== null && $v !== '');

        $input = [
            'name' => $this->text($request->input('name'), 120),
            'email' => $this->text($request->input('email'), 190),
            'site' => $this->text($request->input('site'), 300),
            'events' => array_values(array_filter((array) $request->input('events', []), 'is_string')),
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
            'business' => $saved->name,
            'email' => $saved->email,
            // Built from the tags saved with the request, so the booking carries the same attribution.
            'calendarUrl' => $this->handoff->urlForTags(
                array_intersect_key((array) $saved->source, array_flip([...AttributionParameters::CLICK_IDS, ...AttributionParameters::UTMS])),
                self::SLOT,
                self::FALLBACK_TAGS,
                ['offer' => 'free_website_preview'],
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

    /**
     * One relevant, approved customer story for the page, or null. Suitable means a real (non-placeholder) video from the main
     * site's approved list that names the customer and their business, is about photo booths, and whose origin is confirmed
     * (so the right disclaimer goes with it). The page never says the person received this free-website offer.
     *
     * @return array<string, mixed>|null
     */
    private function story(): ?array
    {
        foreach ($this->site->testimonials()['all'] as $s) {
            if ($s['placeholder'] || $s['context'] === 'unspecified'
                || blank($s['businessName']) || preg_match('/\A(Client story|Customer testimonial)\b/i', (string) $s['customerName']) === 1
                || preg_match('/photo\s*-?booth/i', (string) $s['category'].' '.$s['businessName']) !== 1) {
                continue;
            }

            return $s;
        }

        return null;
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
