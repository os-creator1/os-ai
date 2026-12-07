<?php

namespace App\Enums\Seo;

/** The three opportunity kinds the owner sees. Broken and lost links are two distinct problems with two distinct fixes. */
enum SeoBacklinkType: string
{
    case UnlinkedMention = 'unlinked_mention';
    case PreferredVendor = 'preferred_vendor';
    case BrokenLink = 'broken_link';
    case LostLink = 'lost_link';

    public const VARIANT_DESTINATION_MISSING = 'destination_missing';
    public const VARIANT_LINK_REMOVED = 'link_removed';

    public function label(): string
    {
        return match ($this) {
            self::UnlinkedMention => 'Unlinked mention',
            self::PreferredVendor => 'Preferred-vendor list',
            self::BrokenLink => 'Broken link',
            self::LostLink => 'Lost link',
        };
    }

    /** Higher is stronger; the strongest actionable item is shown first. */
    public function basePriority(): int
    {
        return match ($this) {
            self::BrokenLink => 90,
            self::LostLink => 85,
            self::UnlinkedMention => 80,
            self::PreferredVendor => 70,
        };
    }
}
