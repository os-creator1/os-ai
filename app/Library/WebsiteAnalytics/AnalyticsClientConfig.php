<?php

namespace App\Library\WebsiteAnalytics;

use App\Library\Marketing\MarketingSite;
use App\Library\Website\Tracking\WebsiteTrackingSettings;
use App\Models\AgencySite;
use App\Models\BookingType;
use App\Models\Website;
use App\Models\Workspace;
use Illuminate\Support\Facades\Auth;

/**
 * What a PUBLISHED page tells MotionGrove's own analytics script (public/js/website-analytics.js), as one inert JSON block.
 *
 * Returns null — so nothing at all is emitted — for any preview, draft, editor or internal test render, and for a site that
 * is not live. The block holds only the opaque property key, the collection endpoint and the consent rule; never a tenant id.
 * (The calendar's booking type is read by the script from the calendar itself, and checked against the property server-side.)
 *
 * Consent: Growth sites reuse the owner's Website → Tracking `require_consent` (any enabled setting that applies to the page
 * and requires consent turns it on). When that setting is on but no third-party tag is configured, the tracking loader is not
 * on the page, so the analytics script shows the same consent bar itself (`own_banner`). Agency sites have no tracking
 * settings; they collect nothing from a visitor who declined (`mg_tracking_consent = denied`) or sent Global Privacy Control.
 */
final class AnalyticsClientConfig
{
    public function __construct(private readonly AnalyticsProperties $properties) {}

    /** @return ?array<string, mixed> */
    public function forAgencySite(AgencySite $site, bool $preview): ?array
    {
        if ($preview || ! $site->isLive()) {
            return null;
        }

        $agency = Workspace::query()->find($site->agency_workspace_id);

        if ($agency === null || ! $agency->is_active) {
            return null;
        }

        $property = $this->properties->ensureForAgencySite($site);

        return $this->payload($property->public_key, false, false, null, 'agency');
    }

    /** @return ?array<string, mixed> */
    public function forWebsite(?Website $website, string $pageScopeKey, bool $preview, bool $trackingLoaderPresent): ?array
    {
        if ($website === null || $preview) {
            return null;
        }

        // Measurement starts when the site is first served LIVE, never at an earlier unpublished render.
        if (! $this->properties->websiteLive($website)) {
            return null;
        }

        $property = $this->properties->ensureForWebsite($website);

        if ($property === null) {
            return null;
        }

        $consent = app(WebsiteTrackingSettings::class)->requiresConsent($website, $pageScopeKey);

        return $this->payload($property->public_key, $consent, $consent && ! $trackingLoaderPresent, null, 'website');
    }

    /**
     * The public MotionGrove marketing pages (never /photobooth, /dogs, customer websites or signed-in app pages).
     * `ctas` lists the exact destinations whose click counts as a "Book a demo" or sign-up click; they come from the same
     * MarketingSite the buttons are rendered from, so the two can never disagree.
     *
     * @return ?array<string, mixed>
     */
    public function forPlatform(MarketingSite $site): ?array
    {
        if (! config('marketing.enabled', true) || Auth::check()) {
            return null;
        }

        $property = $this->properties->ensureForPlatform();
        $signup = [$site->getStartedUrl(), $site->planUrl('core'), $site->planUrl('growth'), $site->planUrl('agency')];

        return $this->payload($property->public_key, false, false, null, 'platform') + [
            'ctas' => [
                'demo' => array_values(array_filter([$site->bookDemoUrl()])),
                'signup' => array_values(array_unique(array_filter($signup))),
            ],
            // The booking page redeems the opaque handoff token a photo booth domain put on its link (AnalyticsHandoff).
            'handoff' => ['redeem' => $this->endpoint('/analytics/handoff/redeem'), 'scope' => AnalyticsHandoff::SCOPE_BOOK_DEMO],
        ];
    }

    /**
     * The photo booth landing page and Free Tools (never a signed-in app page). They measure on the platform property, as
     * the marketing site does: a page view, and one `cta_demo` click per press of a booking button. The booking button
     * only counts as a click here; a confirmed appointment is recorded separately, server-side, by the booking flow.
     *
     * @return ?array<string, mixed>
     */
    public function forFreeTools(?string $bookingUrl): ?array
    {
        if (! config('marketing.enabled', true) || Auth::check()) {
            return null;
        }

        $property = $this->properties->ensureForPlatform();

        return $this->payload($property->public_key, false, false, null, 'platform') + [
            'ctas' => ['demo' => $bookingUrl === null ? [] : [$bookingUrl], 'signup' => []],
            // The booking page is on the platform origin. Its link carries an opaque, short-lived token (never the visitor
            // or visit id) so the confirmed booking can be tied to this visit; the script mints it only once it may collect.
            'handoff' => $bookingUrl === null ? null : [
                'issue' => $this->endpoint('/analytics/handoff'), 'dest' => $bookingUrl, 'scope' => AnalyticsHandoff::SCOPE_BOOK_DEMO,
                'redeem' => $this->endpoint('/analytics/handoff/redeem'),
            ],
        ];
    }

    /** The config for the booking page opened on ANOTHER route/tab from a landing page's handoff (query params), or null. */
    public function forHandoff(?string $propertyKey, BookingType $type): ?array
    {
        $property = $this->properties->findByKey($propertyKey);

        if ($property === null || ! $this->properties->isLive($property) || ! $this->properties->ownsBookingType($property, (string) $type->public_booking_uuid)) {
            return null;
        }

        // The handoff parameters exist only because the originating site had ALREADY collected (consent given, or none required).
        // localStorage is per origin, so the calendar page cannot see that answer and must not wait for one it can never get.
        // A "denied" recorded on THIS origin, and Global Privacy Control, still stop collection (website-analytics.js).
        $consent = false;

        return $this->payload($property->public_key, $consent, false, (string) $type->public_booking_uuid, 'handoff');
    }

    /** @return array<string, mixed> */
    private function payload(string $key, bool $requireConsent, bool $ownBanner, ?string $bookingTypeUuid, string $mode): array
    {
        return [
            'key' => $key,
            'endpoint' => $this->endpoint(),
            'require_consent' => $requireConsent,
            'own_banner' => $ownBanner,
            'booking_type' => $bookingTypeUuid,
            'mode' => $mode,
        ];
    }

    /** Same-origin on the platform host; absolute for a customer's own domain (which accepts no POST of its own). */
    private function endpoint(string $path = '/analytics/collect'): string
    {
        $platform = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $hosts = array_map('strtolower', (array) config('marketing.hosts', []));
        $host = strtolower((string) request()->getHost());

        return $host === $platform || in_array($host, $hosts, true) || $platform === '' ? $path : rtrim((string) config('app.url'), '/') . $path;
    }
}
