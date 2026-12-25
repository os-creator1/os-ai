<?php

namespace App\Library\OwnerApp\Health;

/** Removes anything that could identify a person or unlock something from a log or exception line before it is shown. */
class SensitiveText
{
    public static function clean(string $text, int $limit = 220): string
    {
        $patterns = [
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i' => '[email]',
            '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=\-]+/i' => '$1 [secret]',
            '/\b(sk|pk|rk|whsec|key|tok|mgoa|mgor)_[A-Za-z0-9_\-]{6,}/i' => '[secret]',
            '/((?:password|passwd|secret|token|api[_\-]?key|authorization)["\']?\s*(?:=>|=|:)\s*)("[^"]*"|\'[^\']*\'|\S+)/i' => '$1[secret]',
            '/(https?:\/\/)[^\s\/@]+@/i' => '$1',
            '/(https?:\/\/[^\s?"\']+)\?[^\s"\']*/i' => '$1?[query]',
            // SQL errors append the statement with its bound values.
            '/\(?SQL:.*$/s' => '[sql removed]',
            '/\+?\d[\d\s().\-]{6,}\d/' => '[number]',
            '/\b[A-Za-z0-9+\/_\-]{32,}\b/' => '[token]',
        ];

        $text = preg_replace(array_keys($patterns), array_values($patterns), $text) ?? '';

        return mb_substr(trim($text), 0, $limit);
    }
}
