<?php

namespace App\Library\Assistant;

/**
 * Removes the identifiers and secrets a provider never needs from free text: emails, phone and card-like numbers,
 * and key/token shapes. It reduces exposure; it is not a guarantee, so callers still send as little as possible.
 */
final class Redactor
{
    public static function text(?string $text): string
    {
        $text = (string) $text;

        foreach ([
            '/\b(?:sk|pk|rk|whsec|xox[abp]|ghp|gho|AIza)[-_A-Za-z0-9]{8,}\b/' => '[secret]',
            '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{5,}\b/' => '[secret]',
            '/\b(password|passcode|pin|secret|api[ _-]?key|token)\b(\s*(?:is|:|=)\s*)\S+/i' => '$1$2[secret]',
            '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/' => '[email]',
            '/(?<!\d)(?:\d[ -]?){13,19}(?!\d)/' => '[card number]',
            '/(?<![\w])\+?\d[\d ().-]{7,}\d(?![\w])/' => '[phone]',
        ] as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return $text;
    }
}
