<?php

namespace App\Library\Newsletters;

use App\Models\Business;
use App\Models\Website;
use App\Models\WebsiteAsset;

/**
 * The Business's image library for emails: the images already uploaded to its own website
 * gallery. An email image is only ever referenced by `asset_uid`, and the public URL is
 * resolved here from a row proven to belong to THIS Business — a hand-typed or foreign
 * address never reaches an email.
 */
final class EmailAssets
{
    /** @return list<array{uid: string, url: string, alt: string, width: ?int, height: ?int}> */
    public function library(Business $business, int $limit = 100): array
    {
        return $this->owned($business)
            ->where('mime_type', 'like', 'image/%')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (WebsiteAsset $a) => $this->describe($a))
            ->all();
    }

    /** @return array{uid: string, url: string, alt: string, width: ?int, height: ?int}|null */
    public function resolve(Business $business, string $uid): ?array
    {
        $asset = $this->owned($business)->where('mime_type', 'like', 'image/%')->where('uid', $uid)->first();

        return $asset === null ? null : $this->describe($asset);
    }

    /**
     * Rewrites every image block so `src` comes only from an owned asset; anything else is
     * emptied (the renderer then omits the image).
     *
     * @param array<string, mixed> $content normalized EmailContent
     * @return array<string, mixed>
     */
    public function enforceOwnership(Business $business, array $content): array
    {
        if (($content['mode'] ?? null) !== EmailContent::MODE_DESIGNED) {
            return $content;
        }

        $fix = function (array $blocks) use (&$fix, $business): array {
            foreach ($blocks as &$block) {
                if ($block['type'] === 'image') {
                    $asset = $this->resolve($business, (string) ($block['props']['asset_uid'] ?? ''));
                    $block['props']['src'] = $asset['url'] ?? '';

                    if ($asset === null) {
                        $block['props']['asset_uid'] = '';
                    } elseif (trim((string) ($block['props']['alt'] ?? '')) === '') {
                        $block['props']['alt'] = $asset['alt'];
                    }
                }

                if ($block['type'] === 'columns') {
                    $block['columns'] = [$fix($block['columns'][0] ?? []), $fix($block['columns'][1] ?? [])];
                }
            }

            return $blocks;
        };

        $content['blocks'] = $fix($content['blocks']);

        return $content;
    }

    private function owned(Business $business)
    {
        return WebsiteAsset::query()->whereIn('website_id', Website::query()->where('business_id', $business->id)->select('id'));
    }

    /** @return array{uid: string, url: string, alt: string, width: ?int, height: ?int} */
    private function describe(WebsiteAsset $a): array
    {
        $url = (string) $a->url();

        return [
            'uid' => (string) $a->uid,
            'url' => str_starts_with($url, 'http') ? $url : url($url),
            'alt' => (string) ($a->alt_text ?? $a->title ?? ''),
            'width' => $a->width !== null ? (int) $a->width : null,
            'height' => $a->height !== null ? (int) $a->height : null,
        ];
    }
}
