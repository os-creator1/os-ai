<?php

namespace App\Library\Seo\Backlinks;

use App\Enums\Seo\SeoBacklinkType;

/**
 * The request wording. Deterministic templates only: no AI, no invented fact. Every sentence is built from the stored
 * evidence (the page, the quote, the destination, a completed event). It never promises a ranking and never pressures.
 * The owner edits and approves it; nothing is sent until they do.
 */
final class BacklinkDraft
{
    /**
     * @param  array<string, mixed>  $evidence
     * @return array{subject: string, body: string}
     */
    public static function compose(SeoBacklinkType $type, ?string $variant, string $businessName, string $venueName, array $evidence, string $destination, ?string $firstName): array
    {
        $greeting = $firstName !== null && trim($firstName) !== '' ? 'Hi ' . trim($firstName) . ',' : 'Hi ' . $venueName . ' team,';
        $page = (string) ($evidence['page_url'] ?? '');
        $relationship = (string) (($evidence['relationship'][0] ?? '') ?: '');
        $worked = $relationship !== '' ? ' We were glad to work with you (' . lcfirst($relationship) . ').' : '';

        switch (true) {
            case $type === SeoBacklinkType::UnlinkedMention:
                $subject = 'Could you link to ' . $businessName . '?';
                $middle = "Thank you for mentioning {$businessName} on your site" . ($page !== '' ? ' (' . $page . ')' : '') . '.' . $worked
                    . "\n\nWould you be able to turn that mention into a link to {$destination}? It helps people who read your page find us."
                    . (($evidence['quote'] ?? '') !== '' ? "\n\nThe line I mean: \"" . $evidence['quote'] . '"' : '');

                break;
            case $type === SeoBacklinkType::PreferredVendor:
                $subject = 'Preferred-vendor list at ' . $venueName;
                $middle = "I came across your vendor page" . ($page !== '' ? ' (' . $page . ')' : '') . " and noticed {$businessName} is not on it yet." . $worked
                    . "\n\nIf it fits your list, would you consider adding us with a link to {$destination}? Happy to send anything you need."
                    . (($evidence['page_signal'] ?? '') !== '' ? "\n\nWhat I saw on the page: " . $evidence['page_signal'] : '');

                break;
            case $type === SeoBacklinkType::BrokenLink:
                $broken = (string) ($evidence['broken_target'] ?? '');
                $subject = 'A link to ' . $businessName . ' on your site is broken';
                $middle = "Your page" . ($page !== '' ? ' ' . $page : '') . " links to {$broken}, which no longer opens." . $worked
                    . "\n\nCould you update it to {$destination}? Thank you for linking to us.";

                break;
            default:
                $previous = (string) ($evidence['previous_link'] ?? $destination);
                $subject = 'Could you restore the link to ' . $businessName . '?';
                $middle = "Your page" . ($page !== '' ? ' ' . $page : '') . " used to link to {$previous}, and the link now seems to be gone." . $worked
                    . "\n\nIf that was not intentional, could you add it back? Thank you.";

                break;
        }

        return [
            'subject' => mb_substr($subject, 0, 200),
            'body' => $greeting . "\n\n" . $middle . "\n\nThanks,\n" . $businessName,
        ];
    }
}
