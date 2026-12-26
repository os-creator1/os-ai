<?php

namespace App\Library\GbpAutopilot;

/**
 * Text rules applied to every Google post before it is queued, whoever wrote it. Google may remove posts carrying
 * unverified contact details (support.google.com/business/answer/7213077), so numbers, addresses and links belong in
 * the post's button, not its text.
 */
final class PostGuard
{
    public const SIMILAR = 0.8;

    /** @return list<string> why this text may not be posted; empty when it may */
    public static function problems(string $text): array
    {
        $out = [];
        if (trim($text) === '') {
            $out[] = 'The post has no text.';
        }
        if (preg_match('/(?:\+?\d[\s().\-]*){7,}/', $text)) {
            $out[] = 'Remove the phone number: use the "Call now" button instead.';
        }
        if (preg_match('/[\w.+\-]+@[\w\-]+\.\w{2,}/', $text)) {
            $out[] = 'Remove the email address.';
        }
        if (preg_match('#\b(https?://|www\.)\S+#i', $text)) {
            $out[] = 'Remove the link: use the post button instead.';
        }

        return $out;
    }

    /** @param  iterable<string>  $others */
    public static function repeats(string $text, iterable $others): bool
    {
        $mine = self::shingles($text);
        foreach ($others as $other) {
            $theirs = self::shingles((string) $other);
            $union = count($mine + $theirs);
            if ($union > 0 && count(array_intersect_key($mine, $theirs)) / $union >= self::SIMILAR) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, true> three-word runs */
    private static function shingles(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        for ($i = 0, $n = max(1, count($words) - 2); $i < $n; $i++) {
            $out[implode(' ', array_slice($words, $i, 3))] = true;
        }

        return $words === [] ? [] : $out;
    }
}
