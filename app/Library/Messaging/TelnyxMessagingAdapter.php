<?php

namespace App\Library\Messaging;

use App\Enums\Messaging\InboundWebhookEventKind;
use App\Enums\Messaging\ProviderErrorCategory;
use App\Library\Messaging\Contracts\MessagingProviderAdapter;
use App\Library\Messaging\DTO\InboundWebhookEvent;
use App\Library\Messaging\DTO\OutboundMessageRequest;
use App\Library\Messaging\DTO\OutboundMessageResult;
use App\Library\Messaging\Exceptions\MessagingIdentityUnresolvedException;
use App\Library\Messaging\Exceptions\MessagingProviderNotConfiguredException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * Slice 3 §4.3/§4.4 — the production-shaped Telnyx adapter.
 *
 * Developed and exercised exclusively against Http::fake(); no live Telnyx
 * call, account, number, brand or campaign is ever created by this class or
 * by any test of it. It uses Laravel's Http facade, never raw curl.
 *
 * Activation requires two independent things (§4.4), checked once in the
 * constructor, before any request can be built:
 *
 *   1. config('messaging.managed_messaging_enabled') is true; and
 *   2. every required config('services.telnyx.*') key is present.
 *
 * Real credentials sitting in an environment are therefore, by themselves,
 * insufficient to send anything — the explicit switch must also be on. When
 * either gate fails the constructor throws, so no partially configured
 * adapter can exist to make a request (T-MSG-31, T-MSG-32).
 *
 * Exception messages name the missing config KEY, never a value, and no
 * result object carries a raw provider body (T-MSG-41).
 */
class TelnyxMessagingAdapter implements MessagingProviderAdapter
{
    private const API_BASE = 'https://api.telnyx.com/v2';

    private const TIMEOUT_SECONDS = 15;

    /** Telnyx signs with Ed25519 over "timestamp|body". */
    private const SIGNATURE_HEADER = 'telnyx-signature-ed25519';

    private const TIMESTAMP_HEADER = 'telnyx-timestamp';

    private const MAX_SIGNATURE_AGE_SECONDS = 300;

    private readonly string $apiKey;

    private readonly string $webhookPublicKey;

    public function __construct()
    {
        if (! config('messaging.managed_messaging_enabled')) {
            throw MessagingProviderNotConfiguredException::disabled();
        }

        $apiKey = (string) (config('services.telnyx.api_key') ?? '');
        $webhookPublicKey = (string) (config('services.telnyx.webhook_public_key') ?? '');

        if ($apiKey === '') {
            throw MessagingProviderNotConfiguredException::missingKey('services.telnyx.api_key');
        }

        if ($webhookPublicKey === '') {
            throw MessagingProviderNotConfiguredException::missingKey('services.telnyx.webhook_public_key');
        }

        $this->apiKey = $apiKey;
        $this->webhookPublicKey = $webhookPublicKey;
    }

    public function send(OutboundMessageRequest $request): OutboundMessageResult
    {
        return self::sendWithKey($this->apiKey, $request);
    }

    /**
     * The one Telnyx send implementation, parameterised by the API key so the
     * platform adapter (its own key) and an Agency's BYO dispatch (that
     * agency's key) share identical payload, timeout and error handling. It
     * never reads config: the caller decides whose key is used.
     */
    public static function sendWithKey(string $apiKey, OutboundMessageRequest $request): OutboundMessageResult
    {
        $payload = [
            'from' => $request->fromNumber,
            'to' => $request->toNumber,
            'text' => $request->body,
            'messaging_profile_id' => $request->messagingProfileId,
        ];

        if ($request->mediaUrls !== []) {
            $payload['media_urls'] = $request->mediaUrls;
        }

        try {
            $response = Http::withToken($apiKey)
                ->timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->asJson()
                ->post(self::API_BASE . '/messages', $payload);
        } catch (\Throwable) {
            // A timeout or transport failure is genuinely ambiguous: the
            // provider may or may not have accepted it. Never Accepted.
            return OutboundMessageResult::rejected(ProviderErrorCategory::Retryable);
        }

        if ($response->successful()) {
            $providerMessageId = $response->json('data.id');

            if (is_string($providerMessageId) && $providerMessageId !== '') {
                return OutboundMessageResult::accepted($providerMessageId);
            }

            // A 2xx we cannot correlate is not a confirmed acceptance.
            return OutboundMessageResult::rejected(ProviderErrorCategory::Unknown);
        }

        // The category alone is all that is stored on the operation row, so record the
        // HTTP status and Telnyx's own error codes (never the body text, numbers or key)
        // — otherwise a rejection can never be diagnosed after the fact.
        \Illuminate\Support\Facades\Log::warning('telnyx.send_rejected', [
            'http_status' => $response->status(),
            'telnyx_error_codes' => self::errorCodes($response->json('errors')),
            'operation_key_hash' => hash('sha256', $request->operationKey),
        ]);

        return OutboundMessageResult::rejected(self::categorizeStatus(
            $response->status(),
            self::errorCodes($response->json('errors')),
        ));
    }

    public function verifyInboundSignature(string $rawBody, array $headers): bool
    {
        return self::verifySignatureWithKey($this->webhookPublicKey, $rawBody, $headers);
    }

    /**
     * The one Ed25519 verification, parameterised by the public key: the
     * platform key for managed traffic, an Agency's own key for its BYO
     * channel. Identical timestamp-age and length checks for both.
     *
     * @param array<string, mixed> $headers
     */
    public static function verifySignatureWithKey(string $webhookPublicKey, string $rawBody, array $headers): bool
    {
        $signature = self::header($headers, self::SIGNATURE_HEADER);
        $timestamp = self::header($headers, self::TIMESTAMP_HEADER);

        if ($signature === null || $timestamp === null || ! ctype_digit($timestamp)) {
            return false;
        }

        if (abs(CarbonImmutable::now()->getTimestamp() - (int) $timestamp) > self::MAX_SIGNATURE_AGE_SECONDS) {
            return false;
        }

        $signatureBytes = base64_decode($signature, true);
        $publicKeyBytes = base64_decode($webhookPublicKey, true);

        if ($signatureBytes === false || $publicKeyBytes === false) {
            return false;
        }

        if (strlen($signatureBytes) !== SODIUM_CRYPTO_SIGN_BYTES
            || strlen($publicKeyBytes) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached(
                $signatureBytes,
                $timestamp . '|' . $rawBody,
                $publicKeyBytes,
            );
        } catch (\Throwable) {
            return false;
        }
    }

    public function parseInboundWebhook(string $rawBody): InboundWebhookEvent
    {
        return self::parseWebhookBody($rawBody);
    }

    public static function parseWebhookBody(string $rawBody): InboundWebhookEvent
    {
        $decoded = json_decode($rawBody, true);

        if (! is_array($decoded)) {
            throw new MessagingIdentityUnresolvedException('Inbound webhook body is not valid JSON.');
        }

        $data = $decoded['data'] ?? null;
        $payload = is_array($data) ? ($data['payload'] ?? null) : null;

        if (! is_array($payload)) {
            throw new MessagingIdentityUnresolvedException('Inbound webhook body carries no data.payload object.');
        }

        $eventType = is_array($data) ? (string) ($data['event_type'] ?? '') : '';
        $kind = str_contains($eventType, 'received')
            ? InboundWebhookEventKind::MessageReceived
            : InboundWebhookEventKind::DeliveryStatus;

        // Telnyx delivers "to" as a list of destination objects on both the
        // received and finalized shapes; the first carries the destination
        // this platform's number mapping is keyed on.
        $to = $payload['to'] ?? [];
        $destination = is_array($to) ? ($to[0] ?? null) : null;
        $destinationNumber = is_array($destination) ? ($destination['phone_number'] ?? null) : null;
        $deliveryStatus = is_array($destination) ? ($destination['status'] ?? null) : null;

        $from = $payload['from'] ?? null;
        $fromNumber = is_array($from) ? ($from['phone_number'] ?? null) : null;

        $mediaUrls = [];
        foreach ((array) ($payload['media'] ?? []) as $medium) {
            if (is_array($medium) && isset($medium['url'])) {
                $mediaUrls[] = (string) $medium['url'];
            }
        }

        $occurredAtRaw = $payload['received_at'] ?? $payload['completed_at'] ?? $payload['sent_at'] ?? null;

        return new InboundWebhookEvent(
            kind: $kind,
            messagingProfileId: isset($payload['messaging_profile_id']) ? (string) $payload['messaging_profile_id'] : null,
            destinationNumber: $destinationNumber !== null ? (string) $destinationNumber : null,
            fromNumber: $fromNumber !== null ? (string) $fromNumber : null,
            body: isset($payload['text']) ? (string) $payload['text'] : null,
            mediaUrls: $mediaUrls,
            providerMessageId: isset($payload['id']) ? (string) $payload['id'] : null,
            deliveryStatus: $deliveryStatus !== null ? (string) $deliveryStatus : null,
            occurredAt: self::parseTimestamp($occurredAtRaw),
        );
    }

    /**
     * Telnyx's structured code for "Authentication failed": the credentials were invalid or missing
     * (https://developers.telnyx.com/api/errors, which documents it with HTTP 401). The sibling code 10010
     * ("Authorization failed") means a VALID key lacks permission and is deliberately NOT an authentication
     * failure. Because 10009 is defined by its meaning, it is honoured on any status; no other 403 is treated as one.
     */
    public const AUTHENTICATION_FAILED_CODE = '10009';

    /**
     * Telnyx's structured code for "Account inactive" (the account is deactivated, e.g. out of funds). It arrives as
     * an HTTP 403 but describes the ACCOUNT, not this sender or recipient, and clears as soon as the account is funded,
     * so it must not become a 12-hour sender restriction that blocks every other send.
     */
    public const ACCOUNT_INACTIVE_CODE = '20012';

    /**
     * A CONFIRMED rejection of the credentials: HTTP 401, or an HTTP 403 whose structured Telnyx error
     * code says authentication itself failed. Any other 403 is a permission, registration, profile or
     * account restriction on an otherwise accepted key — never an invalid key.
     *
     * @param list<string> $codes
     */
    public static function isAuthenticationRejection(int $status, array $codes): bool
    {
        return $status === 401 || ($status === 403 && in_array(self::AUTHENTICATION_FAILED_CODE, $codes, true));
    }

    /**
     * @param list<string> $codes Telnyx's structured error codes from the response, when it returned any
     */
    public static function categorizeStatus(int $status, array $codes = []): ProviderErrorCategory
    {
        return match (true) {
            self::isAuthenticationRejection($status, $codes) => ProviderErrorCategory::Configuration,
            $status === 403 && in_array(self::ACCOUNT_INACTIVE_CODE, $codes, true) => ProviderErrorCategory::AccountInactive,
            $status === 403 => ProviderErrorCategory::Restricted,
            $status === 429, $status >= 500 => ProviderErrorCategory::Retryable,
            $status >= 400 => ProviderErrorCategory::Terminal,
            default => ProviderErrorCategory::Unknown,
        };
    }

    /**
     * The structured `errors[].code` values of a Telnyx error body, as strings (never the detail text).
     *
     * @return list<string>
     */
    public static function errorCodes(mixed $errors): array
    {
        if (! is_array($errors)) {
            return [];
        }

        $codes = [];

        foreach ($errors as $error) {
            if (is_array($error) && isset($error['code']) && (is_string($error['code']) || is_int($error['code']))) {
                $codes[] = (string) $error['code'];
            }
        }

        return $codes;
    }

    /**
     * @param array<string, mixed> $headers
     */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) !== $name) {
                continue;
            }

            $resolved = is_array($value) ? ($value[0] ?? null) : $value;

            return $resolved === null ? null : (string) $resolved;
        }

        return null;
    }

    private static function parseTimestamp(mixed $raw): CarbonImmutable
    {
        if (is_string($raw) && $raw !== '') {
            try {
                return CarbonImmutable::parse($raw);
            } catch (\Throwable) {
                // Fall through to now(); an unparseable provider timestamp is
                // not a reason to discard an otherwise verified event.
            }
        }

        return CarbonImmutable::now();
    }
}
