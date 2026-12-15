<?php

namespace App\Library\Voice\Inbound;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends Telnyx Call Control actions. Every command carries a deterministic `command_id` so a redelivered webhook, a
 * retried job or a double click cannot make Telnyx act twice (Telnyx drops a repeated command_id for the same call).
 * Logs carry the action and provider code only — never a number or credential.
 */
final class TelnyxCallCommands
{
    private const API_BASE = 'https://api.telnyx.com/v2';

    public const OK = 'ok';
    /** Telnyx answered and refused the command (a 4xx other than a timeout/rate limit): it definitely did not happen. */
    public const REJECTED = 'rejected';
    /** No usable answer (timeout, connection error, 5xx, 408/429): the command may or may not have happened. */
    public const UNKNOWN = 'unknown';

    /** @param array<string, mixed> $body */
    public function send(string $callControlId, string $action, array $body = [], string $idempotencyKey = '', ?\App\Library\Voice\VoiceTransport $transport = null): bool
    {
        return $this->dispatch($callControlId, $action, $body, $idempotencyKey, $transport) === self::OK;
    }

    /** @param array<string, mixed> $body @return 'ok'|'rejected'|'unknown' */
    public function dispatch(string $callControlId, string $action, array $body = [], string $idempotencyKey = '', ?\App\Library\Voice\VoiceTransport $transport = null): string
    {
        if ($callControlId === '') {
            return self::REJECTED;
        }

        $hash = hash('sha256', $callControlId . '|' . $action . '|' . $idempotencyKey);
        $body['command_id'] = sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));

        try {
            $response = Http::withToken($transport !== null ? $transport->apiKey : trim((string) config('services.telnyx.api_key')))->timeout(20)->acceptJson()->asJson()
                ->post(self::API_BASE . '/calls/' . rawurlencode($callControlId) . '/actions/' . $action, $body);
        } catch (\Throwable) {
            Log::warning('Telnyx inbound call action did not complete', ['action' => $action]);

            return self::UNKNOWN;
        }

        // A hangup/reject for a leg that is already gone is not worth reporting.
        if (! $response->successful() && ! in_array($action, ['hangup', 'reject'], true)) {
            Log::warning('Telnyx inbound call action rejected', ['action' => $action, 'http_status' => $response->status(), 'provider_code' => $response->json('errors.0.code')]);
        }

        if ($response->successful()) {
            return self::OK;
        }
        $code = $response->status();

        return $code >= 400 && $code < 500 && ! in_array($code, [408, 429], true) ? self::REJECTED : self::UNKNOWN;
    }
}
