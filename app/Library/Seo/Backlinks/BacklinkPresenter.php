<?php

namespace App\Library\Seo\Backlinks;

use App\Enums\Seo\SeoBacklinkStatus;
use App\Enums\Seo\SeoBacklinkType;
use App\Models\SeoBacklinkOpportunity;

/** Plain owner-facing sentences for one record. Used by the Backlinks page AND the Home next step, so they always agree. */
final class BacklinkPresenter
{
    public static function headline(SeoBacklinkOpportunity $o): string
    {
        $venue = (string) ($o->venue?->name ?? 'A venue');

        if ($o->status === SeoBacklinkStatus::SendFailed) {
            return "Your request to {$venue} did not send.";
        }

        return match ($o->type) {
            SeoBacklinkType::UnlinkedMention => "{$venue} mentioned you on its website without linking to you.",
            SeoBacklinkType::PreferredVendor => "{$venue} has a vendor page you are not on yet.",
            SeoBacklinkType::BrokenLink => "A link to you on {$venue}'s website is broken.",
            SeoBacklinkType::LostLink => "{$venue} no longer links to you.",
        };
    }

    /** @return list<string> */
    public static function whyLines(SeoBacklinkOpportunity $o): array
    {
        $e = (array) $o->evidence;
        $lines = [];

        if (($e['quote'] ?? '') !== '' && in_array($o->type, [SeoBacklinkType::UnlinkedMention], true)) {
            $lines[] = 'The page says: "' . $e['quote'] . '"';
        }

        if (($e['page_url'] ?? '') !== '') {
            $lines[] = 'Page: ' . $e['page_url'] . ($o->last_checked_at ? ' (checked ' . $o->last_checked_at->format('M j, Y') . ')' : '');
        }

        foreach (array_slice((array) ($e['relationship'] ?? []), 0, 2) as $relationship) {
            $lines[] = 'Your history with them: ' . $relationship;
        }

        if (($e['broken_target'] ?? '') !== '') {
            $lines[] = 'The link to ' . $e['broken_target'] . ' no longer opens.';
        }

        if (($e['fix'] ?? '') !== '') {
            $lines[] = $e['fix'];
        }

        return $lines;
    }

    public static function pill(SeoBacklinkOpportunity $o): array
    {
        return match (true) {
            $o->status === SeoBacklinkStatus::Verified => ['ok', 'Link verified'],
            $o->status === SeoBacklinkStatus::Sent => ['warn', 'Request sent · no link yet'],
            $o->status === SeoBacklinkStatus::Sending => ['warn', 'Sending'],
            $o->status === SeoBacklinkStatus::SendFailed => ['bad', 'Send failed'],
            $o->status === SeoBacklinkStatus::Dismissed => ['mute', 'Dismissed'],
            $o->status === SeoBacklinkStatus::Blocked => ['mute', 'Venue hidden'],
            default => ['mute', 'Needs your review'],
        };
    }

    public static function typeLabel(SeoBacklinkOpportunity $o): string
    {
        if ($o->type === SeoBacklinkType::BrokenLink) {
            return 'Broken link · destination missing';
        }

        if ($o->type === SeoBacklinkType::LostLink) {
            return 'Lost link · removed from the page';
        }

        return $o->type->label();
    }
}
