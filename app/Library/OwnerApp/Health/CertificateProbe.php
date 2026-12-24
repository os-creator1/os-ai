<?php

namespace App\Library\OwnerApp\Health;

use Carbon\CarbonImmutable;

/** Reads the expiry date of the TLS certificate a host currently serves. Verification stays on. */
class CertificateProbe
{
    public function expiry(string $host): ?CarbonImmutable
    {
        if (! preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $host)) {
            return null;
        }

        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $socket = @stream_socket_client('ssl://' . $host . ':443', $errno, $error, 8, STREAM_CLIENT_CONNECT, $context);

        if ($socket === false) {
            return null;
        }

        $certificate = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
        fclose($socket);
        $parsed = $certificate === null ? false : openssl_x509_parse($certificate);

        return isset($parsed['validTo_time_t']) ? CarbonImmutable::createFromTimestampUTC($parsed['validTo_time_t']) : null;
    }
}
