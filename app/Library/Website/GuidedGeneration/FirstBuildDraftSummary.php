<?php

namespace App\Library\Website\GuidedGeneration;

use App\Models\Website;
use App\Models\WebsitePage;

/**
 * What the owner sees on the "your draft is ready" screen after a FIRST build: plain numbers and the real
 * words from the draft that was just saved. Read-only — it never writes, never calls a provider and never
 * publishes. Every figure is counted from the saved draft pages/assets (nothing is estimated or invented).
 */
final class FirstBuildDraftSummary
{
    /** Keys whose string values are identifiers, addresses or styling — never owner-visible words. */
    private const NON_WORD_KEYS = ['uid', 'url', 'href', 'image', 'image_secondary', 'background_image', 'image_focus', 'image_position', 'icon', 'type', 'style', 'variant', 'slug', 'path', 'collage', 'level', 'catalog_item_uid', 'service_uid', 'form_uid', 'alt', 'alt_text', 'accent_tag'];

    /**
     * @return array{
     *     pages: int, packages: int, photos: int, words: int,
     *     home_page_uid: ?string, page_titles: array<int, string>,
     *     hero: array{heading: ?string, subheading: ?string, cta: ?string},
     *     cards: array<int, array{name: string, note: ?string}>
     * }
     */
    public function forWebsite(Website $website): array
    {
        $pages = $website->pages()->orderBy('sort_order')->orderBy('id')->get();
        $home = $pages->firstWhere('is_home', true) ?? $pages->first();

        $packageUids = [];
        $words = 0;
        $encoded = '';

        foreach ($pages as $page) {
            $sections = (array) ($page->sections ?? []);
            $encoded .= json_encode($sections);

            foreach ($sections as $section) {
                if (($section['type'] ?? null) === 'services') {
                    foreach ((array) ($section['data']['items'] ?? []) as $item) {
                        if (is_string($item['catalog_item_uid'] ?? null) && $item['catalog_item_uid'] !== '') {
                            $packageUids[$item['catalog_item_uid']] = true;
                        }
                    }
                }
            }

            $words += $this->countWords($sections);
        }

        // A photo is "placed" when the draft actually references its uid (a section or the theme), not merely uploaded.
        $encoded .= json_encode($website->theme ?? []);
        $photos = $website->assets()->pluck('uid')->filter(fn ($uid) => is_string($uid) && $uid !== '' && str_contains($encoded, $uid))->count();

        return [
            'pages' => $pages->count(),
            'packages' => count($packageUids),
            'photos' => $photos,
            'words' => $words,
            'home_page_uid' => $home?->uid,
            'page_titles' => $pages->reject(fn (WebsitePage $page) => $page->uid === $home?->uid)->pluck('title')->filter()->map(fn ($title) => (string) $title)->take(3)->values()->all(),
            'hero' => $this->hero($home),
            'cards' => $this->cards($home),
        ];
    }

    /** @return array{heading: ?string, subheading: ?string, cta: ?string} */
    private function hero(?WebsitePage $home): array
    {
        foreach ((array) ($home?->sections ?? []) as $section) {
            if (($section['type'] ?? null) === 'hero') {
                $data = (array) ($section['data'] ?? []);

                return [
                    'heading' => $this->text($data['heading'] ?? null),
                    'subheading' => $this->text($data['subheading'] ?? null),
                    'cta' => $this->text($data['primary_cta']['label'] ?? null),
                ];
            }
        }

        return ['heading' => $this->text($home?->title), 'subheading' => null, 'cta' => null];
    }

    /** @return array<int, array{name: string, note: ?string}> */
    private function cards(?WebsitePage $home): array
    {
        foreach ((array) ($home?->sections ?? []) as $section) {
            if (($section['type'] ?? null) === 'services') {
                return collect((array) ($section['data']['items'] ?? []))
                    ->filter(fn ($item) => is_array($item) && $this->text($item['name'] ?? null) !== null)
                    ->take(3)
                    ->map(fn (array $item) => ['name' => (string) $this->text($item['name']), 'note' => $this->text($item['price_label'] ?? null)])
                    ->values()
                    ->all();
            }
        }

        return [];
    }

    private function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }

    private function countWords(mixed $node, ?string $key = null): int
    {
        if (is_array($node)) {
            $total = 0;

            foreach ($node as $childKey => $child) {
                $total += $this->countWords($child, is_string($childKey) ? $childKey : $key);
            }

            return $total;
        }

        if (! is_string($node) || ($key !== null && (in_array($key, self::NON_WORD_KEYS, true) || str_ends_with($key, '_uid') || str_ends_with($key, '_url') || str_ends_with($key, '_path')))) {
            return 0;
        }

        return (int) preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’-]*/u', $node);
    }
}
