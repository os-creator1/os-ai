<?php

namespace App\Library\OwnerApp\Health;

use App\Library\BusinessEmail\Imap\ImapHostGuard;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Is a customer's website answering? Domains are customer supplied, so the name must resolve only to public addresses,
 * the request goes to the address that was checked, and redirects are not followed.
 */
class UptimeProbe
{
    public function __construct(private readonly ImapHostGuard $guard)
    {
    }

    public function up(string $host): bool
    {
        try {
            $ip = $this->guard->resolveSafe($host);

            return Http::withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => [$host . ':443:' . $ip]]])
                ->withHeaders(['User-Agent' => 'MotionGrove-Uptime'])->timeout(10)->head('https://' . $host . '/')->status() < 500;
        } catch (Throwable) {
            return false;
        }
    }
}
