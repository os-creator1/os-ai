<?php

namespace App\Library\Website\Seo;

use DateTimeInterface;

/**
 * An accurate per-page "last significant change" time for the sitemap's <lastmod>.
 *
 * Google uses <lastmod> only when it is consistently accurate, so a publish time stamped on every page would be noise. At
 * publish, each page's visible content (slug, title, SEO fields, sections) is compared with the SAME page (by uid) in the
 * previously published revision:
 *
 *   - new page, or its content differs          -> changed now
 *   - unchanged, and the previous time is known -> the previous time is carried forward
 *   - unchanged, and the previous time is unknown (a revision published before this existed) -> stays unknown (no lastmod)
 *
 * The time lives inside the immutable revision snapshot as `content_changed_at`; a rollback re-serves an older revision
 * together with its own times. Pure: no queries.
 */
final class WebsitePageLastModified
{
    public const KEY = 'content_changed_at';

    /**
     * @param  array  $snapshot  the snapshot about to be published
     * @param  array|null  $previous  the snapshot currently published (null when there is none)
     */
    public static function stamp(array $snapshot, ?array $previous, DateTimeInterface $now): array
    {
        $before = [];
        foreach ((array) ($previous['pages'] ?? []) as $page) {
            if (is_array($page) && is_string($page['uid'] ?? null)) {
                $before[$page['uid']] = $page;
            }
        }

        $stamp = $now->format(DateTimeInterface::ATOM);

        foreach ((array) ($snapshot['pages'] ?? []) as $i => $page) {
            if (! is_array($page)) {
                continue;
            }

            $old = is_string($page['uid'] ?? null) ? ($before[$page['uid']] ?? null) : null;

            if ($old === null) {
                // A brand-new page, or the very first publish: its content is new as of now.
                $changedAt = $stamp;
            } elseif (self::contentHash($old) !== self::contentHash($page)) {
                $changedAt = $stamp;
            } else {
                $changedAt = self::validTime($old[self::KEY] ?? null);
            }

            $snapshot['pages'][$i][self::KEY] = $changedAt;
        }

        return $snapshot;
    }

    /** The page's sitemap lastmod (W3C date-time) or null when it is not known accurately. */
    public static function of(array $page): ?string
    {
        return self::validTime($page[self::KEY] ?? null);
    }

    public static function contentHash(array $page): string
    {
        $content = [
            'slug' => $page['slug'] ?? null,
            'is_home' => (bool) ($page['is_home'] ?? false),
            'title' => $page['title'] ?? null,
            'seo' => $page['seo'] ?? null,
            'sections' => $page['sections'] ?? [],
        ];

        return hash('sha256', (string) json_encode(self::sortKeys($content), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($v) => self::sortKeys($v), $value);
    }

    private static function validTime(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $value);

        return $parsed === false ? null : $parsed->format(DateTimeInterface::ATOM);
    }
}
