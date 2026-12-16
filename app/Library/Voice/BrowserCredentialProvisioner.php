<?php

namespace App\Library\Voice;

use App\Models\Business;
use App\Models\BusinessVoiceBrowserCredential;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Server-side provisioning of Telnyx browser telephony credentials.
 *
 * One telephony credential per (Business, user) is created on the configured WebRTC Credential Connection and reused
 * until it nears expiry. The browser only ever receives a short-lived JWT login token minted for that credential
 * (`POST /telephony_credentials/{id}/token`); the platform API key, the credential's SIP password and any permanent
 * secret stay on the server. The credential connection has no outbound voice profile (a documented prerequisite), so
 * even a valid token cannot place a PSTN call by itself: calls exist only when this platform dials the browser leg.
 */
final class BrowserCredentialProvisioner
{
    /** The three kinds of client. Each signs in with its OWN credential so no client is ever rung, pushed or hung up by another's call. */
    public const WEB = 'web';

    /**
     * `web`, or `android:<device id>` / `ios:<device id>`: every PHONE has its own credential, so two phones of one person never share a call
     * leg either. Anything unrecognised is the browser: a caller that cannot be identified must never share a phone's credential.
     */
    public static function normalizeClient(?string $client): string
    {
        return is_string($client) && preg_match('/^(android|ios):[0-9]{1,12}$/', $client) === 1 ? $client : self::WEB;
    }

    public static function isPhoneClient(?string $client): bool
    {
        return self::normalizeClient($client) !== self::WEB;
    }

    /** The SIP URI of a specific credential row (the server dials exactly one client). */
    public static function sipUriOf(BusinessVoiceBrowserCredential $credential): string
    {
        return 'sip:' . $credential->sip_username . '@' . (string) config('messaging.voice.browser.sip_domain');
    }

    private const API_BASE = 'https://api.telnyx.com/v2';
    private const TIMEOUT_SECONDS = 20;

    /** @return array{login_token: string, expires_in: int, session_id: string} */
    public function loginSession(Business $business, int $userId, ?VoiceTransport $byo = null, string $client = self::WEB): array
    {
        $client = self::normalizeClient($client);
        $credential = $this->ensureCredential($business, $userId, $byo, $client);
        $token = $this->mintToken($credential, $byo);

        if ($token === null) {
            // The credential may have been deleted or expired on Telnyx: provision a fresh one once.
            $credential->delete();
            $token = $this->mintToken($this->ensureCredential($business, $userId, $byo, $client), $byo);
        }

        if ($token === null) {
            throw new BrowserCallsUnavailableException('token_unavailable', 'Could not start a calling session.');
        }

        // The browser is now signed into THIS credential. Its session id (bound to the credential) is what every later
        // presence heartbeat must present, so presence can only ever be refreshed for the account that browser really uses.
        // Presence still carried by the user's other credentials (e.g. a platform one from before a switch to the agency's
        // account) is withdrawn now, so inbound routing never sees the user as available on an account they left.
        $credential = BusinessVoiceBrowserCredential::query()->where('business_id', $business->id)->where('user_id', $userId)
            ->where('agency_prospecting_channel_id', (int) $byo?->channelId)->where('client_key', $client)->first();
        if ($credential === null) {
            throw new BrowserCallsUnavailableException('credential_unavailable', 'Could not start a calling session.');
        }
        BusinessVoiceBrowserCredential::query()->where('business_id', $business->id)->where('user_id', $userId)
            ->where('client_key', $client)->whereKeyNot($credential->id)->update(['presence_at' => null]);

        return ['login_token' => $token, 'expires_in' => 3600, 'session_id' => BrowserSessionToken::issue($credential)];
    }

    /** The SIP URI the server dials to ring this user's browser. Null until a session has been provisioned. */
    public function sipUriFor(Business $business, int $userId, ?int $channelId = null, ?string $webrtcConnectionId = null, ?string $client = null): ?string
    {
        $credential = BusinessVoiceBrowserCredential::query()
            ->where('business_id', $business->id)->where('user_id', $userId)
            // No client named (an automation): the person's most recently active one. A named client only ever dials itself.
            ->when($client !== null, fn ($q) => $q->where('client_key', self::normalizeClient($client)))
            ->orderByDesc('presence_at')->orderByDesc('updated_at')
            ->where('agency_prospecting_channel_id', (int) $channelId)
            // An agency credential only counts while minted on the channel's CURRENT WebRTC connection.
            ->when($channelId !== null, fn ($q) => $q->where('webrtc_connection_id', (string) $webrtcConnectionId))
            ->where('expires_at', '>', now())->first();

        return $credential === null ? null : self::sipUriOf($credential);
    }

    /** @param VoiceTransport|null $byo the agency's own account, or null for the platform's */
    public static function assertEnabled(?VoiceTransport $byo = null): void
    {
        $unavailable = $byo !== null
            ? $byo->webrtcConnectionId === '' || $byo->apiKey === ''
            : trim((string) config('messaging.voice.browser.credential_connection_id')) === ''
                || trim((string) config('services.telnyx.api_key')) === ''
                || config('services.telnyx.mode') !== 'live';

        if (! (bool) config('messaging.voice.browser.enabled') || $unavailable) {
            throw new BrowserCallsUnavailableException('browser_calling_unavailable', 'Browser calling is not available right now.');
        }
    }

    private function ensureCredential(Business $business, int $userId, ?VoiceTransport $byo, string $client = self::WEB): BusinessVoiceBrowserCredential
    {
        self::assertEnabled($byo);

        $channelId = (int) $byo?->channelId;
        $existing = BusinessVoiceBrowserCredential::query()->where('business_id', $business->id)->where('user_id', $userId)
            ->where('agency_prospecting_channel_id', $channelId)->where('client_key', $client)->first();
        $sameConnection = $byo === null || $existing?->webrtc_connection_id === $byo->webrtcConnectionId;
        if ($existing !== null && $sameConnection && $existing->expires_at->gt(now()->addDay())) {
            return $existing;
        }
        // Nearing expiry: extend the SAME credential in place. A new credential would drop the phone's push registration (Telnyx wakes a
        // phone per credential), so a closed app would stop ringing until it signed in to the new one.
        if ($existing !== null && $sameConnection && $existing->expires_at->gt(now()) && $this->extend($existing, $byo)) {
            return $existing->refresh();
        }
        $existing?->delete();

        $ttl = max(2, (int) config('messaging.voice.browser.credential_ttl_days'));
        $expiresAt = now()->addDays($ttl);

        $response = $this->client($byo)->post(self::API_BASE . '/telephony_credentials', [
            'connection_id' => $byo?->webrtcConnectionId ?? (string) config('messaging.voice.browser.credential_connection_id'),
            'name' => 'motiongrove-b' . $business->id . '-u' . $userId . ($client === self::WEB ? '' : '-' . str_replace(':', '', $client)),
            'tag' => 'motiongrove-browser-calling',
            'expires_at' => $expiresAt->utc()->format('Y-m-d\TH:i:s\Z'),
        ]);

        $id = (string) $response->json('data.id', '');
        $sipUsername = (string) $response->json('data.sip_username', '');
        if (! $response->successful() || $id === '' || $sipUsername === '') {
            Log::warning('Telnyx telephony credential creation rejected', [
                'business_id' => $business->id,
                'http_status' => $response->status(),
                'provider_code' => $response->json('errors.0.code'),
            ]);

            throw new BrowserCallsUnavailableException('credential_unavailable', 'Could not start a calling session.');
        }

        return BusinessVoiceBrowserCredential::create([
            'business_id' => $business->id,
            'user_id' => $userId,
            'agency_prospecting_channel_id' => $channelId,
            'client_key' => $client,
            'webrtc_connection_id' => $byo?->webrtcConnectionId,
            'telnyx_credential_id' => $id,
            'sip_username' => $sipUsername,
            'expires_at' => $expiresAt,
        ]);
    }

    /**
     * Pushes the credential's expiry out by the configured lifetime, in place (same Telnyx id, same SIP user, same push registrations).
     * Telnyx's OpenAPI (PATCH /telephony_credentials/{id}, TelephonyCredentialUpdateRequest) lists `expires_at` as updatable.
     * Returns false, changing nothing, when Telnyx refuses; the caller then falls back to the normal re-provision on next sign-in.
     */
    public function extend(BusinessVoiceBrowserCredential $credential, ?VoiceTransport $byo = null, ?\Illuminate\Support\Carbon $cap = null): bool
    {
        $expiresAt = now()->addDays(max(2, (int) config('messaging.voice.browser.credential_ttl_days')));
        if ($cap !== null && $cap->lt($expiresAt)) {
            $expiresAt = $cap->copy(); // never beyond the caller's hard limit (the 180-day sign-in cap)
            if ($expiresAt->lte($credential->expires_at)) {
                return false;
            }
        }

        try {
            $response = $this->client($byo)->patch(self::API_BASE . '/telephony_credentials/' . rawurlencode($credential->telnyx_credential_id), [
                'expires_at' => $expiresAt->utc()->format('Y-m-d\TH:i:s\Z'),
            ]);
        } catch (\Throwable) {
            return false;
        }

        if (! $response->successful()) {
            Log::warning('Telnyx telephony credential extension rejected', ['business_id' => $credential->business_id, 'http_status' => $response->status()]);

            return false;
        }

        $credential->forceFill(['expires_at' => $expiresAt])->save();

        return true;
    }

    /** A JWT login token for the credential, or null when Telnyx refuses (credential gone/expired). */
    private function mintToken(BusinessVoiceBrowserCredential $credential, ?VoiceTransport $byo): ?string
    {
        $response = $this->client($byo)->post(self::API_BASE . '/telephony_credentials/' . rawurlencode($credential->telnyx_credential_id) . '/token');
        $token = trim((string) $response->body());

        // Telnyx answers with the bare JWT; accept a JSON-wrapped one too, and nothing that is not JWT-shaped.
        if (str_starts_with($token, '{')) {
            $token = trim((string) $response->json('data', ''));
        }

        return $response->successful() && preg_match('/^[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+$/', $token) === 1 ? $token : null;
    }

    private function client(?VoiceTransport $byo): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withToken($byo?->apiKey ?? trim((string) config('services.telnyx.api_key')))->timeout(self::TIMEOUT_SECONDS)->acceptJson()->asJson();
    }
}
