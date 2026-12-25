<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\ClientFacts;
use App\Models\Business;

/** The button under a post: the business's own https site with tracking, or "Call now" (which takes no link). */
final class PostLink
{
    /**
     * The address visitors actually use: the live domain where the platform resolves it (ClientFacts::siteUrl), else
     * the recorded website.
     */
    public static function site(Business $business): ?string
    {
        if (method_exists(ClientFacts::class, 'siteUrl')) {
            return ClientFacts::siteUrl($business);
        }
        $recorded = trim((string) $business->website_url);

        return $recorded === '' ? null : $recorded;
    }

    /**
     * @param  array<string, string>  $tracking  utm_* parameters
     * @return array{0: ?string, 1: ?string} [ctaType, ctaUrl]
     */
    public static function callToAction(?string $website, ?string $phone, array $tracking): array
    {
        $url = self::tracked((string) $website, $tracking);
        if ($url !== null) {
            return ['BOOK', $url];
        }

        return trim((string) $phone) !== '' ? ['CALL', null] : [null, null];
    }

    /** @param  array<string, string>  $tracking */
    public static function tracked(string $url, array $tracking): ?string
    {
        $url = trim($url);
        if (! str_starts_with(strtolower($url), 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        $parts = parse_url($base);
        parse_str($parts['query'] ?? '', $existing);
        $add = [];
        foreach ($tracking as $key => $value) {
            if (preg_match('/^utm_[a-z_]+$/', (string) $key) && trim((string) $value) !== '' && ! array_key_exists($key, $existing)) {
                $add[$key] = mb_substr(trim((string) $value), 0, 80);
            }
        }
        if ($add !== []) {
            $base .= (str_contains($base, '?') ? '&' : '?').http_build_query($add);
        }
        $full = $base.($fragment === null ? '' : '#'.$fragment);

        return strlen($full) <= 500 ? $full : $url;
    }
}
