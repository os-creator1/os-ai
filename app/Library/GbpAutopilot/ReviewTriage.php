<?php

namespace App\Library\GbpAutopilot;

/**
 * Which reviews a person must handle. Conservative on purpose: a false alarm costs one click, a missed one publishes a
 * canned reply under a serious complaint.
 */
final class ReviewTriage
{
    private const SENSITIVE = '/\b(refund|charge ?back|scam|fraud|stole|stolen|theft|lawyer|attorney|lawsuit|sue|suing|police|injur\w*|hurt|hospital|unsafe|danger\w*|discriminat\w*|racis\w*|sexist|harass\w*|assault\w*|abus\w*|threat\w*|health department|allerg\w*|sick|food poisoning|child\w* safety|privacy|without (my|our) (permission|consent)|never (showed|arrived)|no[- ]show|cancel\w*|rude|unprofessional|worst|terrible|awful|disappoint\w*)\b/iu';

    /** @return list<string> reasons to escalate; empty for a routine positive review */
    public static function reasons(int $rating, string $comment): array
    {
        $out = [];
        if ($rating > 0 && $rating <= 3) {
            $out[] = 'low rating';
        }
        if (preg_match(self::SENSITIVE, $comment, $m)) {
            $out[] = 'mentions "'.mb_strtolower($m[0]).'"';
        }
        if (self::privateDetails($comment) !== []) {
            $out[] = 'contains contact details';
        }
        if (preg_match('#\b(https?://|www\.)\S+#i', $comment)) {
            $out[] = 'contains a link (possible spam)';
        }

        return $out;
    }

    /** @return list<string> emails and phone-like numbers in a text */
    public static function privateDetails(string $text): array
    {
        preg_match_all('/[\w.+\-]+@[\w\-]+\.\w{2,}|(?:\+?\d[\s().\-]*){9,}\d/', $text, $m);

        return array_map('trim', $m[0]);
    }

    /** Would this reply repeat a private detail the review contained? */
    public static function leaks(string $reply, string $comment): bool
    {
        $digits = fn (string $v): string => (string) preg_replace('/\D/', '', $v);
        foreach (self::privateDetails($comment) as $detail) {
            $number = $digits($detail);
            if (mb_stripos($reply, $detail) !== false || (strlen($number) >= 9 && ! str_contains($detail, '@') && str_contains($digits($reply), $number))) {
                return true;
            }
        }

        return false;
    }
}
