<?php

namespace App\Library\GbpAutopilot;

/**
 * Review reply drafts in the client's tone. Nothing from the review is quoted and no reviewer detail is used; the only
 * personal touch is a recorded service the reviewer named. Low ratings get an apology and a private way to continue.
 */
final class ReplyComposer
{
    public static function write(string $business, int $rating, ?string $service, string $tone = 'friendly', ?string $signoff = null, bool $escalated = false): string
    {
        $name = trim((string) $signoff) ?: (trim($business) ?: 'our team');
        $tail = ' — '.$name;
        if ($rating <= 2) {
            return (match ($tone) {
                'professional' => 'Thank you for your feedback. We are sorry your experience did not meet expectations. Please contact us directly so we can review it with you.',
                'warm' => 'Thank you for telling us, and we are truly sorry your experience fell short. Please reach out to us directly; we would really like to make this right.',
                default => 'Thank you for telling us, and we are sorry your experience fell short. We would like to make this right; please contact us directly so we can talk it through.',
            }).$tail;
        }
        if ($rating === 3 || $escalated) {
            return (match ($tone) {
                'professional' => 'Thank you for your feedback. We would welcome the chance to discuss it with you; please contact us directly.',
                default => 'Thank you for the feedback. We would love to hear more so we can do better; please contact us directly so we can talk it through.',
            }).$tail;
        }
        $about = $service === null ? '' : ' the '.mb_strtolower($service);

        return (match ($tone) {
            'professional' => 'Thank you for your review. We appreciate you choosing us'.($service === null ? '' : ' for'.$about).' and hope to work with you again.',
            'warm' => 'Thank you so much, this made our day! We are so happy you enjoyed'.($about ?: ' your time with us').' and we hope to see you again soon.',
            default => $service === null
                ? 'Thank you so much for the kind review! It was a pleasure being part of your event, and we hope to see you again.'
                : 'Thank you so much for the kind review! We are glad you enjoyed'.$about.', and it was a pleasure being part of your event.',
        }).$tail;
    }
}
