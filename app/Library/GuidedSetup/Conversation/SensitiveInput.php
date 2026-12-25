<?php

namespace App\Library\GuidedSetup\Conversation;

/** Passwords, provider keys and card numbers never belong in a chat: such a message is refused and not stored. */
final class SensitiveInput
{
    public static function detected(string $text): bool
    {
        if (preg_match('/\b(pass\s?word|passcode|pwd|api[\s_-]?key|secret(\s+key)?|access[\s_-]?token|auth[\s_-]?token|cvv|cvc|ssn|pin)\b\s*(is|:|=)\s*\S+/i', $text) === 1
            || preg_match('/\b(sk|rk|pk)_(live|test)_[A-Za-z0-9]{8,}|\bsk-[A-Za-z0-9_-]{16,}|\bAIza[0-9A-Za-z_-]{20,}|\bya29\.[0-9A-Za-z_-]{20,}|-----BEGIN [A-Z ]*PRIVATE KEY-----/', $text) === 1) {
            return true;
        }

        preg_match_all('/(?<!\d)(?:\d[ -]?){13,19}(?!\d)/', $text, $matches);

        foreach ($matches[0] as $candidate) {
            $digits = (string) preg_replace('/\D/', '', $candidate);
            $sum = 0;

            foreach (str_split(strrev($digits)) as $i => $digit) {
                $n = (int) $digit * ($i % 2 === 1 ? 2 : 1);
                $sum += $n > 9 ? $n - 9 : $n;
            }

            if ($sum % 10 === 0 && $digits !== '' && trim($digits, '0') !== '') {
                return true;
            }
        }

        return false;
    }
}
