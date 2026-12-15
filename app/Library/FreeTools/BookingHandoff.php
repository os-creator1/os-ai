<?php

namespace App\Library\FreeTools;

use App\Library\GoogleAds\Attribution\AttributionParameters;
use App\Library\Marketing\MarketingSite;
use App\Library\Marketing\Niche;
use Illuminate\Http\Request;

/**
 * Where every "Book a Free Consultation" button goes, and what it carries.
 *
 * Niche: the booking form's industry and the fallback campaign tag come from the niche of the host the visitor is on (a
 * photographer domain preselects Photography); everything else, including the destination and the one calendar, is shared.
 *
 * The destination is the marketing site's ONE existing booking destination (MarketingSite::bookDemoUrl(): an explicit
 * cta.book_demo_url, else the native /book-demo flow once it is provisioned). On the photo booth domain that flow does not
 * live on the visitor's own host, so the address is always absolute on the platform host.
 *
 * Attribution: the booking flow already reads the supported tags (utm_*, gclid, gbraid, wbraid) from the arriving URL
 * and stores them with the appointment, so this only has to put them on the link. A visit with no UTM tags of its own gets the
 * fixed outreach tags; utm_content always says which button, tool or result the click came from, kept after an incoming
 * variant tag ("variant_a.hero") so neither is lost. A click is only a click: the appointment exists when the booking flow
 * says it does.
 */
final class BookingHandoff
{
    private const SUPPORTED = ['gclid', 'gbraid', 'wbraid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    public function __construct(private readonly MarketingSite $site) {}

    /** The booking page, absolute on the platform host; null while no booking destination is provisioned. */
    public function baseUrl(): ?string
    {
        $url = $this->site->bookDemoUrl();
        if ($url === null) {
            return null;
        }

        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== '' && in_array($host, Context::landingHosts(), true)) {
            // route() was generated on a photo booth host, which serves no booking flow of its own.
            $origin = rtrim((string) config('app.url'), '/');

            return $origin.($parts['path'] ?? '/book-demo');
        }

        return $url;
    }

    /** The supported attribution tags the visitor arrived with. @return array<string, string> */
    public function incoming(Request $request): array
    {
        $touch = AttributionParameters::fromRequest($request)->columns();

        return array_filter(array_intersect_key($touch, array_flip(self::SUPPORTED)), fn ($v) => $v !== null && $v !== '');
    }

    /**
     * @param  string  $slot  which button, tool or result this is, e.g. "hero", "diag_quotes", "tool_local_search"
     * @param  array<string, string>|null  $fallbackTags  tags used when the visitor arrived without any UTM tag of their own
     *                                                    (default: the outreach tags)
     */
    public function url(Request $request, string $slot, ?array $fallbackTags = null, array $extra = []): ?string
    {
        return $this->urlForTags($this->incoming($request), $slot, $fallbackTags, $extra, Context::nicheFor($request));
    }

    /** The same destination for tags already in hand (for example the ones saved with a request). @param  array<string, string>  $incoming */
    public function urlForTags(array $incoming, string $slot, ?array $fallbackTags = null, array $extra = [], ?Niche $niche = null): ?string
    {
        $niche ??= Niche::get();
        $base = $this->baseUrl();
        if ($base === null) {
            return null;
        }

        $params = ['industry' => $niche['id.industry']] + $extra;

        $hasUtm = count(array_filter(array_keys($incoming), fn ($k) => str_starts_with($k, 'utm_'))) > 0;
        if (! $hasUtm) {
            $params += $fallbackTags ?? ['utm_source' => 'outreach', 'utm_medium' => 'matt', 'utm_campaign' => $niche['id.outreach_campaign']];
        }
        $params = $incoming + $params;
        $params['utm_content'] = isset($incoming['utm_content']) ? $incoming['utm_content'].'.'.$slot : $slot;

        return $base.(str_contains($base, '?') ? '&' : '?').http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** A link on the photo booth / Free Tools pages that keeps the visitor's tags: "/free-tools/…" plus the carried query. */
    public function carry(Request $request, string $path, array $extra = []): string
    {
        $query = $this->incoming($request) + $extra;

        return url($path).($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }
}
