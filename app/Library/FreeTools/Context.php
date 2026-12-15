<?php

namespace App\Library\FreeTools;

use App\Library\Marketing\MarketingSite;
use App\Library\Marketing\Niche;
use Illuminate\Http\Request;

/**
 * Which front door a Free Tools request came through, and the links that keep the visitor's attribution tags on it.
 *
 * The same tools answer on the main marketing site (getmotiongrove.com/free-tools) and on every niche domain (the photo booth
 * domain, the photographer domain, ...). They share the controller, forms and logic; only the chrome around them, the "back"
 * link and the niche's wording (App\Library\Marketing\Niche) differ. The main marketing site keeps the photo booth wording.
 */
final class Context
{
    public const SLUGS = ['booking-check', 'local-search-review', 'google-ads-review'];

    /** The niche whose wording this request gets: its own domain's, else (marketing host) the original photo booth wording. */
    public readonly Niche $niche;

    public function __construct(
        public readonly Request $request,
        private readonly BookingHandoff $handoff,
        public readonly bool $onLandingHost,
        ?Niche $niche = null,
    ) {
        $this->niche = $niche ?? self::nicheFor($request);
    }

    /** Hosts (and their www form) that serve a niche's outreach landing page at their root. */
    public static function landingHosts(): array
    {
        return Niche::allHosts();
    }

    public static function nicheFor(Request $request): Niche
    {
        return Niche::forRequest($request) ?? Niche::get();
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

    /**
     * The canonical URL of a page of this niche's website. The photo booth website keeps its original behaviour ($legacy: the
     * current host with the visitor's tags). A niche that opts in (seo.clean_canonical) gets ONE clean address per page: https on
     * the apex domain, no "www.", no tracking query, so www and tagged visits never become competing canonicals, and it can never
     * point at another niche's domain.
     */
    public function canonical(string $path, string $legacy): string
    {
        if (! $this->niche['seo.clean_canonical']) {
            return $legacy;
        }

        $host = preg_replace('/\Awww\./', '', strtolower($this->request->getHost())) ?? '';

        return ($this->request->isSecure() ? 'https' : 'http').'://'.$host.'/'.ltrim($path, '/');
    }

    /** The booking destination for one button, tool or result, or null while none is provisioned. */
    public function book(string $slot): ?string
    {
        return $this->handoff->url($this->request, $slot);
    }

    /** What the visitor sees on the header's back link. @return array{0: string, 1: string} */
    public function back(): array
    {
        return $this->onLandingHost ? [$this->handoff->carry($this->request, '/'), $this->niche['landing.back']] : [$this->url(''), '← All free tools'];
    }
}
