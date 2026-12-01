<?php

namespace App\Library\Website\Design;

/**
 * Website V1 final — builds the site's COMPACT navigation, deliberately
 * separate from the page tree. The tree can hold up to 14 pages (a Services
 * overview, a page per service, a page per area, ...); a header that lists
 * them all overflows on a phone. So:
 *
 *   primary:  Home · Services ▾ · Packages · Gallery · Backdrops · Locations ▾ · About · Contact
 *   footer:   Explore (every top-level page) · Services · Areas we serve
 *
 * Every page is still reachable (no orphan pages — each one is a child of a
 * dropdown or a footer link), but the header never shows more than ~7 items.
 * Pages are classified by the deterministic slug conventions the generator
 * already owns (`services`, `service-*`, `serving-*`, ...).
 *
 * Input items: ['uid', 'title', 'is_home', 'slug', 'url'] — from the draft
 * pages (preview) or the immutable snapshot (public / custom domain).
 */
final class WebsiteNavigationBuilder
{
    private const MAX_DROPDOWN_CHILDREN = 10;

    /**
     * The menu / breadcrumb label of a page. Fixed pages carry a canonical label
     * (never the AI-written page title, which may be a headline); area pages
     * drop their "Serving ". One authority so the nav, the footer, the visible
     * breadcrumb and the BreadcrumbList structured data always agree.
     *
     * @param  array{title: string, is_home?: bool, slug?: ?string}  $page
     */
    public static function label(array $page): string
    {
        $labels = ['services' => 'Services', 'packages' => 'Packages', 'gallery' => 'Gallery', 'backdrops' => 'Backdrops', 'photo-booth-about' => 'About', 'photo-booth-faq' => 'FAQ', 'photo-booth-contact' => 'Contact'];
        $slug = (string) ($page['slug'] ?? '');
        // A niche's own fixed addresses (Dog Boarding's about-us / faqs / request-a-stay) read the same way.
        $labels += ['about-us' => 'About', 'faqs' => 'FAQs', 'request-a-stay' => 'Request a Stay'];

        if ((bool) ($page['is_home'] ?? false)) {
            return 'Home';
        }

        if (isset($labels[$slug])) {
            return $labels[$slug];
        }

        if (str_starts_with($slug, 'serving-')) {
            $title = (string) $page['title'];

            // "Serving Austin" -> "Austin"; a headline such as "Photo booth rentals in Austin, TX" -> "Austin, TX".
            if (preg_match('/^Serving\s+(.+)$/iu', $title, $match) === 1 || preg_match('/^.*\bin\s+(.+)$/iu', $title, $match) === 1) {
                return trim($match[1]) ?: $title;
            }

            return $title;
        }

        return (string) $page['title'];
    }

    /**
     * @param  array<int, array{uid: string, title: string, is_home: bool, slug?: ?string, url: string, role?: ?string}>  $pages
     * @return array{primary: array<int, array<string, mixed>>, footer: array<string, array<int, array{title: string, url: string}>>, has_pages: bool}
     */
    public function build(array $pages, ?string $currentUid = null, bool $luxury = false, array $menuLabels = []): array
    {
        $home = null;
        $overview = null;
        $services = [];
        $events = [];
        $packages = null;
        $gallery = null;
        $backdrops = null;
        $about = null;
        $faq = null;
        $contact = null;
        $blog = null;
        $areas = [];
        $other = [];

        foreach ($pages as $page) {
            $slug = (string) ($page['slug'] ?? '');
            $page['title'] = self::label($page);

            match (true) {
                (bool) ($page['is_home'] ?? false) => $home = $page,
                $slug === 'services' => $overview = $page,
                str_starts_with($slug, 'service-') => $services[] = $page,
                // An event-type page (stored role; no address convention): listed with the services it is one of.
                ($page['role'] ?? null) === 'event' => $events[] = $page,
                $slug === 'packages' => $packages = $page,
                $slug === 'gallery' => $gallery = $page,
                $slug === 'backdrops' => $backdrops = $page,
                \App\Library\Website\WebsiteNicheVocabulary::roleForSlug($slug) === 'about' => $about = $page,
                \App\Library\Website\WebsiteNicheVocabulary::roleForSlug($slug) === 'faq' => $faq = $page,
                \App\Library\Website\WebsiteNicheVocabulary::roleForSlug($slug) === 'contact' => $contact = $page,
                $slug === 'blog' => $blog = $page,
                str_starts_with($slug, 'serving-') => $areas[] = $page,
                default => $other[] = $page,
            };
        }

        $item = fn (array $page, array $children = []): array => [
            'title' => $page['title'],
            'url' => $page['url'],
            'current' => $currentUid !== null && ($page['uid'] ?? null) === $currentUid,
            'children' => $children,
        ];
        $child = fn (array $page): array => $item($page);
        $children = fn (array $list): array => array_map($child, array_slice($list, 0, self::MAX_DROPDOWN_CHILDREN));

        $primary = [];

        if ($luxury) {
            // Luxury Photo Booth menu: the pages a visitor browses, no Home/About/Contact entries (the logo goes home, the button books).
            // Labels are the owner's (`menu_labels`: "kind or page title | Label"), with plain defaults for the two fixed destinations.
            $label = fn (string $key, array $page, string $default) => $menuLabels[mb_strtolower($key)] ?? $menuLabels[mb_strtolower((string) $page['title'])] ?? $default;
            $labelled = fn (array $page, string $key, string $default) => array_merge($item($page), ['title' => $label($key, $page, $default)]);
            // A dropdown entry (a place or an event) reads the way the owner labelled it, else as its page is titled.
            $children = fn (array $list): array => array_map(
                fn (array $page) => array_merge($item($page), ['title' => $menuLabels[mb_strtolower((string) $page['title'])] ?? $page['title']]),
                array_slice($list, 0, self::MAX_DROPDOWN_CHILDREN),
            );

            if ($gallery !== null) {
                $primary[] = $labelled($gallery, 'gallery', 'Event Gallery');
            }
            if ($backdrops !== null) {
                $primary[] = $labelled($backdrops, 'backdrops', 'Backdrop Collection');
            }
            if ($areas !== []) {
                $primary[] = ['title' => $menuLabels['locations'] ?? 'Locations', 'url' => null, 'current' => false, 'children' => $children($areas)];
            }
            if ($events !== []) {
                $primary[] = ['title' => $menuLabels['events'] ?? 'Events', 'url' => null, 'current' => false, 'children' => $children($events)];
            }
            foreach ($services as $servicePage) {
                $primary[] = $labelled($servicePage, (string) $servicePage['title'], (string) $servicePage['title']);
            }

            // The blog keeps its entry once it has a published article (its own behaviour, unchanged).
            if ($blog !== null) {
                $primary[] = $item($blog);
            }

            foreach ($primary as &$entry) {
                $entry['current'] = $entry['current'] || (bool) array_filter($entry['children'], fn ($c) => $c['current']);
            }
            unset($entry);

            $link = fn (array $page): array => ['title' => $page['title'], 'url' => $page['url']];
            $exploreLux = array_values(array_map($link, array_filter([$home, $gallery, $backdrops], fn ($p) => $p !== null)));

            return [
                'primary' => $primary,
                'footer' => ['explore' => $exploreLux, 'services' => [], 'areas' => []],
                'has_pages' => count($pages) > 1,
            ];
        }

        if ($home !== null) {
            $primary[] = $item($home);
        }

        $offered = array_merge($services, $events);

        if ($overview !== null) {
            $primary[] = $item($overview, $children($offered));
        } elseif ($offered !== []) {
            $primary[] = ['title' => 'Services', 'url' => null, 'current' => false, 'children' => $children($offered)];
        }

        if ($packages !== null) {
            $primary[] = $item($packages);
        }

        // Gallery and Backdrops are two separate destinations (real event photos vs the equipment styles on offer): each is a normal
        // clickable page, and neither is presented as the other's dropdown.
        if ($gallery !== null) {
            $primary[] = $item($gallery);
        }

        if ($backdrops !== null) {
            $primary[] = $item($backdrops);
        }

        if ($areas !== []) {
            $primary[] = ['title' => 'Locations', 'url' => null, 'current' => false, 'children' => $children($areas)];
        }

        if ($about !== null) {
            $primary[] = $item($about);
        }

        // SEO Content Engine V1 — the blog, once it has a published article (WebsiteBlogRenderer adds the entry).
        if ($blog !== null) {
            $primary[] = $item($blog);
        }

        if ($contact !== null) {
            $primary[] = $item($contact);
        }

        // Any dropdown whose child is the current page is itself "current".
        foreach ($primary as &$entry) {
            $entry['current'] = $entry['current'] || (bool) array_filter($entry['children'], fn ($c) => $c['current']);
        }
        unset($entry);

        $link = fn (array $page): array => ['title' => $page['title'], 'url' => $page['url']];
        $explore = array_values(array_map($link, array_filter([$home, $overview, $packages, $gallery, $backdrops, $about, $blog, $faq, $contact], fn ($p) => $p !== null)));

        foreach ($other as $page) {
            $explore[] = $link($page);
        }

        return [
            'primary' => $primary,
            'footer' => [
                'explore' => $explore,
                'services' => array_map($link, array_slice($offered, 0, 8)),
                'areas' => array_map($link, array_slice($areas, 0, 8)),
            ],
            'has_pages' => count($pages) > 1,
        ];
    }
}
