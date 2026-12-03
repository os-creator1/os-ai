<?php

namespace App\Library\Newsletters;

use App\Library\BusinessEmail\BusinessEmailContactResolver;
use App\Models\BusinessEmailSuppression;

/**
 * The EMAIL consent authority (contacts.status is SMS-only and is never read here).
 *
 * An unsubscribe link carries a signed token naming the Business and the address, so it
 * works without a login, cannot be pointed at another Business or another address, and is
 * safe to forward. Suppression is checked again at send time for every recipient, so an
 * address that unsubscribes between scheduling and dispatch never receives the issue.
 */
final class EmailSuppression
{
    public static function token(int $businessId, string $email, ?int $newsletterId = null): string
    {
        $payload = $businessId . '|' . strtolower(trim($email)) . '|' . (int) $newsletterId;

        return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=') . '.' . self::signature($payload);
    }

    /** @return array{business_id: int, email: string, newsletter_id: ?int}|null */
    public static function parse(string $token): ?array
    {
        [$encoded, $signature] = array_pad(explode('.', $token, 2), 2, '');
        $payload = base64_decode(strtr($encoded, '-_', '+/'), true);

        if ($payload === false || $signature === '' || ! hash_equals(self::signature($payload), $signature)) {
            return null;
        }

        [$business, $email, $newsletter] = array_pad(explode('|', $payload, 3), 3, '0');
        $email = BusinessEmailContactResolver::normalize($email);

        if ($email === null || (int) $business <= 0) {
            return null;
        }

        return ['business_id' => (int) $business, 'email' => $email, 'newsletter_id' => (int) $newsletter ?: null];
    }

    public static function url(int $businessId, string $email, ?int $newsletterId = null): string
    {
        return url('/email/unsubscribe/' . self::token($businessId, $email, $newsletterId));
    }

    public static function suppress(int $businessId, string $email, string $reason = 'unsubscribed', ?string $source = 'link', ?int $newsletterId = null): void
    {
        $email = BusinessEmailContactResolver::normalize($email);

        if ($email === null) {
            return;
        }

        BusinessEmailSuppression::query()->firstOrCreate(
            ['business_id' => $businessId, 'email' => $email],
            ['reason' => $reason, 'source' => $source, 'newsletter_id' => $newsletterId],
        );
    }

    public static function isSuppressed(int $businessId, string $email): bool
    {
        $email = BusinessEmailContactResolver::normalize($email);

        return $email !== null && BusinessEmailSuppression::query()
            ->where('business_id', $businessId)->where('email', $email)->exists();
    }

    private static function signature(string $payload): string
    {
        return hash_hmac('sha256', 'email-unsubscribe|' . $payload, (string) config('app.key'));
    }
}
