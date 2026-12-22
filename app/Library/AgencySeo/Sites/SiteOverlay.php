<?php

namespace App\Library\AgencySeo\Sites;

use App\Models\AgencySeoSiteChange;
use Illuminate\Support\Collection;

/**
 * Applies approved changes to a static page as it is served. The committed source is never written, so a rebuild or
 * deploy keeps working and keeps the changes. Edits are textual and narrow (title, description, one added section in
 * <main>, or a new page built in the site's own home page shell); forms, inputs and scripts must come out byte-for-byte
 * identical, otherwise the original is served.
 */
final class SiteOverlay
{
    /** @return Collection<int, AgencySeoSiteChange> the published changes of one site */
    public static function published(string $siteKey): Collection
    {
        return AgencySeoSiteChange::query()->where('site_key', $siteKey)->where('status', 'published')->orderBy('id')->get();
    }

    /** "/services/" and "/services/index.html" are the same page: "/services". */
    public static function normalize(string $path): string
    {
        $path = preg_replace('#/?index\.html$#', '', '/'.ltrim($path, '/'));

        return rtrim($path, '/') ?: '/';
    }

    /**
     * @param  Collection<int, AgencySeoSiteChange>  $changes  all published changes of the site
     * @return string the page with the changes for $path applied, or $html untouched when nothing (safely) applies
     */
    public static function apply(string $html, string $path, Collection $changes): string
    {
        $path = self::normalize($path);
        $mine = $changes->where('path', $path)->where('kind', '!=', 'page');
        if ($mine->isEmpty()) {
            return $html;
        }
        $out = $html;
        foreach ($mine as $change) {
            $out = match ($change->kind) {
                'title' => self::title($out, (string) $change->value['text']),
                'description' => self::description($out, (string) $change->value['text']),
                'block' => self::block($out, $change),
                default => $out,
            };
        }

        return self::preserves($html, $out) ? $out : $html;
    }

    /** A page that exists only as an approved change, wrapped in the home page's header, navigation and footer. */
    public static function page(string $shell, AgencySeoSiteChange $change, string $origin): ?string
    {
        $v = $change->value;
        if (preg_match('#<main\b[^>]*>.*</main>#is', $shell) !== 1) {
            return null;
        }
        $main = '<main id="main" class="mg-seo-page" data-mg-change="'.e($change->uid).'"><section class="mg-seo"><div class="container wrap"><h1>'.e($v['title']).'</h1>'.self::html((string) $v['body']).'</div></section></main>';
        $out = preg_replace_callback('#<main\b[^>]*>.*</main>#is', fn () => $main, $shell, 1);
        // Structured data, canonical and social tags belong to the home page, not to this one.
        $out = preg_replace('#<script[^>]+type="application/ld\+json"[^>]*>.*?</script>\s*#is', '', $out);
        $out = preg_replace('#<link[^>]+rel="canonical"[^>]*>\s*#i', '', $out);
        $out = preg_replace('#<meta[^>]+property="og:url"[^>]*>\s*#i', '', $out);
        $out = self::title($out, (string) ($v['seo_title'] ?? $v['title']));
        $out = self::description($out, (string) ($v['description'] ?? ''));
        // Relative asset and navigation links are written for the site root.
        $head = '<base href="/"><link rel="canonical" href="'.e($origin.$change->path.'/').'">';

        return preg_replace_callback('#<head\b[^>]*>#i', fn ($m) => $m[0].$head, $out, 1);
    }

    /** Markdown to HTML with raw HTML escaped and unsafe links dropped. */
    public static function html(string $markdown): string
    {
        return (string) \Illuminate\Support\Str::markdown($markdown, ['html_input' => 'escape', 'allow_unsafe_links' => false]);
    }

    /** Forms, their fields, scripts and lead endpoints are exactly as before. */
    public static function preserves(string $before, string $after): bool
    {
        $protected = static function (string $html): array {
            preg_match_all('#<form\b[^>]*>.*?</form>|<script\b(?![^>]*ld\+json)[^>]*>.*?</script>|data-lead-[a-z-]+="[^"]*"#is', $html, $m);

            return $m[0];
        };

        return $protected($before) === $protected($after);
    }

    private static function title(string $html, string $text): string
    {
        $html = preg_replace_callback('#<title>.*?</title>#is', fn () => '<title>'.e($text).'</title>', $html, 1);

        return preg_replace_callback('#(<meta[^>]+property="og:title"[^>]+content=")[^"]*(")#i', fn ($m) => $m[1].e($text).$m[2], $html, 1);
    }

    private static function description(string $html, string $text): string
    {
        if ($text === '') {
            return $html;
        }
        $count = 0;
        $html = preg_replace_callback('#<meta\s+name="description"[^>]*>#i', fn () => '<meta name="description" content="'.e($text).'">', $html, 1, $count);
        if ($count === 0) {
            $html = preg_replace_callback('#</head>#i', fn () => '<meta name="description" content="'.e($text).'">'."\n".'</head>', $html, 1);
        }

        return preg_replace_callback('#(<meta[^>]+property="og:description"[^>]+content=")[^"]*(")#i', fn ($m) => $m[1].e($text).$m[2], $html, 1);
    }

    private static function block(string $html, AgencySeoSiteChange $change): string
    {
        $at = strripos($html, '</main>');
        if ($at === false) {
            return $html;
        }
        $v = $change->value;
        $body = ($v['title'] ?? '') === '' ? '' : '<h2>'.e($v['title']).'</h2>';
        $body .= self::html((string) ($v['body'] ?? ''));
        if (isset($v['link'])) {
            // Relative to the page, so it works wherever the site is hosted.
            $up = str_repeat('../', $change->path === '/' ? 0 : substr_count(trim($change->path, '/'), '/') + 1);
            $body .= '<p><a href="'.e($up.trim((string) $v['link']['path'], '/').'/').'">'.e($v['link']['text']).'</a></p>';
        }

        return substr($html, 0, $at).'<section class="mg-seo" data-mg-change="'.e($change->uid).'"><div class="container wrap">'.$body."</div></section>\n".substr($html, $at);
    }
}
