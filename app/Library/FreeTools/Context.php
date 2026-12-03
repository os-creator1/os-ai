<?php

namespace App\Library\FreeTools;

use App\Library\Marketing\MarketingSite;
use Illuminate\Http\Request;

/**
 * Which front door a Free Tools request came through, and the links that keep the visitor's attribution tags on it.
 *
 * The same tools answer on two hosts: the main marketing site (getmotiongrove.com/free-tools) and the photo booth domain
 * (motionphotobooth.com/free-tools). They share the controller, forms and result copy; only the chrome around them and the
 * "back" link differ.
 */
final class Context
{
    public const SLUGS = ['booking-check', 'local-search-review', 'google-ads-review'];

    public function __construct(
        public readonly Request $request,
        private readonly BookingHandoff $handoff,
        public readonly bool $onLandingHost,
    ) {}

    /** Hosts that serve the photo booth outreach landing page at their root. */
    public static function landingHosts(): array
    {
        $hosts = array_map('strtolower', (array) config('marketing.landing.photobooth_hosts', []));

        return array_values(array_unique(array_merge($hosts, array_map(fn ($h) => 'www.'.$h, $hosts))));
    }

    public static function isLandingHost(Request $request): bool
    {
        return in_array(strtolower($request->getHost()), self::landingHosts(), true);
    }

    /** Whether the Free Tools may answer this request at all: the marketing host or a configured photo booth host. */
    public static function serves(Request $request, MarketingSite $site): bool
    {
        return config('marketing.enabled', true) && (self::isLandingHost($request) || $site->servesRequest($request));
    }

    /** Where a visitor came from inside the tools ("landing", "hub", "result_quotes"…): short, plain, or null. */
    public function entry(): ?string
    {
        $src = $this->request->query('src');

        return is_string($src) && preg_match('/\A[a-z0-9_.-]{1,40}\z/', $src) === 1 ? $src : null;
    }

    /** A page of the tools or the landing page, on THIS host, with the visitor's tags and the entry point carried. */
    public function url(string $slug, ?string $src = null): string
    {
        $extra = ($src ?? $this->entry()) !== null ? ['src' => $src ?? $this->entry()] : [];

        return $this->handoff->carry($this->request, 'free-tools'.($slug === '' ? '' : '/'.$slug), $extra);
    }

    public function home(): string
    {
        return $this->onLandingHost ? $this->handoff->carry($this->request, '/') : $this->url('');
    }

    /** The booking destination for one button, tool or result, or null while none is provisioned. */
    public function book(string $slot): ?string
    {
        return $this->handoff->url($this->request, $slot);
    }

    /** What the visitor sees on the header's back link. @return array{0: string, 1: string} */
    public function back(): array
    {
        return $this->onLandingHost ? [$this->handoff->carry($this->request, '/'), '← Photo booth bookings'] : [$this->url(''), '← All free tools'];
    }
}
