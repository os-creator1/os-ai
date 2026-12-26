<?php

declare(strict_types=1);

namespace App\Library\Insights;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Asks each published Business's own active website address whether it answers.
 * Off unless business_insights.uptime.enabled. Only addresses MotionGrove has
 * verified and activated are contacted, only public IP addresses, without
 * following redirects, and nothing from the response body is read or kept.
 */
class WebsiteProbe
{
    /** @var callable(string): list<string> */
    private $resolver;

    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver ?? static fn (string $host): array => gethostbynamel($host) ?: [];
    }

    /** @return int addresses checked */
    public function run(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $limit = max(1, min(1000, (int) config('business_insights.uptime.batch', 200)));

        // Longest-unchecked first, so every address is reached over successive runs.
        $due = DB::table('website_domains as d')
            ->join('websites as w', 'w.id', '=', 'd.website_id')
            ->leftJoin('business_website_checks as c', 'c.domain', '=', 'd.domain')
            ->where('d.status', 'active')
            ->where('d.is_primary', true)
            ->where('w.status', 'published')
            ->orderByRaw('c.checked_at IS NOT NULL, c.checked_at')
            ->limit($limit)
            ->get(['d.domain', 'w.business_id', 'c.consecutive_failures']);

        $checked = 0;

        foreach ($due as $row) {
            $status = $this->status((string) $row->domain);

            if ($status === false) {
                continue; // not a safe target: never counted as an outage
            }

            $down = $status === null || $status >= 500;

            DB::table('business_website_checks')->upsert([[
                'business_id' => $row->business_id,
                'domain' => $row->domain,
                'status_code' => $status,
                'consecutive_failures' => $down ? min(1000, (int) $row->consecutive_failures + 1) : 0,
                'checked_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['domain'], ['business_id', 'status_code', 'consecutive_failures', 'checked_at', 'updated_at']);
            $checked++;
        }

        return $checked;
    }

    /** @return int|null|false HTTP status; null = no answer; false = must not be contacted */
    private function status(string $domain): int|null|false
    {
        if (preg_match('/^(?=.{1,190}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $domain) !== 1) {
            return false;
        }

        $ips = ($this->resolver)($domain);

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
        }

        if ($ips === []) {
            return null;
        }

        try {
            return Http::timeout(10)->connectTimeout(5)
                // The checked address is the one contacted, so DNS cannot change in between.
                ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => [$domain . ':443:' . $ips[0]]]])
                ->head('https://' . $domain . '/')
                ->status();
        } catch (Throwable) {
            return null;
        }
    }
}
