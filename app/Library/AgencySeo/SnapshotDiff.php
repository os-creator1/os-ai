<?php

namespace App\Library\AgencySeo;

use App\Library\Website\Seo\WebsitePageLastModified;

/**
 * Would publishing this draft change anything visitors get? Everything a revision carries is compared (pages, theme,
 * forms, assets, contact facts, redirects); only the build time and the per-page change stamp are ignored.
 */
final class SnapshotDiff
{
    public static function same(array $draft, array $live): bool
    {
        return self::canonical($draft) === self::canonical($live);
    }

    private static function canonical(array $snapshot): string
    {
        unset($snapshot['generated_at']);
        foreach ($snapshot['pages'] ?? [] as $i => $page) {
            unset($snapshot['pages'][$i][WebsitePageLastModified::KEY]);
        }

        return json_encode(self::sorted($snapshot), JSON_THROW_ON_ERROR);
    }

    /** MySQL JSON does not keep key order. */
    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }
}
