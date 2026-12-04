<?php

namespace App\Http\View\Composers;

use App\Library\Website\Design\BrandColors;
use App\Library\Website\Design\WebsiteCtaResolver;
use App\Library\Website\Design\WebsiteDesigns;
use App\Library\Website\Design\WebsiteNavigationBuilder;
use App\Library\Website\Seo\WebsiteBreadcrumbStructuredData;
use App\Library\Website\Seo\WebsiteHeadMeta;
use Illuminate\Contracts\View\View;

/**
 * Website V1 final — gives the shared public layout (preview, platform
 * path and custom domain all render `public.website.page`) everything the
 * template-driven chrome needs, computed ONE way for all three:
 *
 *   $design   the template's WebsiteDesign (null = a legacy non-template site,
 *             which keeps the original generic header/footer untouched)
 *   $nav      the compact primary navigation + footer link groups
 *   $siteCta  the resolved main button (booking -> form -> contact -> none)
 *   $brandStyle  safe CSS custom properties from the one brand colour
 *   $logo     the owner's logo asset (url + alt), if any
 *   $siteContact  phone/email shown in the header strip and footer
 *   $isHomePage   whether the current page is the Home page
 *
 * The three controllers only have to hand over `navigationPages` (each now
 * carrying `slug` and `has_form`) — they never compute design or CTA logic.
 */
final class WebsitePageComposer
{
    public function __construct(
        private readonly WebsiteNavigationBuilder $navigation,
        private readonly WebsiteCtaResolver $cta,
        private readonly WebsiteHeadMeta $headMeta,
    ) {}

    public function compose(View $view): void
    {
        $data = $view->getData();
        $website = $data['website'] ?? null;
        $meta = $data['websiteMeta'] ?? [];
        $theme = $meta['theme'] ?? [];
        $pages = array_values($data['navigationPages'] ?? []);
        $page = $data['page'] ?? null;
        $currentUid = $page->uid ?? null;
        $isPreview = (bool) ($data['isPreview'] ?? false);

        $design = $data['designOverride'] ?? WebsiteDesigns::resolve($website?->template_key, $theme);
        $business = $website?->business;

        $currentNav = collect($pages)->firstWhere('uid', $currentUid);
        $isHome = (bool) ($currentNav['is_home'] ?? false);

        $related = app(\App\Library\Website\Blog\WebsiteRelatedArticles::class)->forPage($website, $page, $pages, $isPreview);

        // A design that serves the owner's ready-made WebP renditions as supplied (Luxury Photo Booth) says so for this render.
        \App\Library\Website\Media\ResponsiveImage::preserveSupplied((bool) ($design?->variants['preserve_renditions'] ?? false));

        $siteCta = $data['siteCtaOverride'] ?? $this->cta->resolve($business, $pages, $isPreview, $design?->templateKey);

        // The Luxury Photo Booth menu labels the owner wrote ("page kind or title | Label", one per line), carried on the page's own contact_details.
        $menuLabels = [];
        $footerData = collect((array) ($data['sections'] ?? []))->first(fn ($section) => ($section['type'] ?? null) === 'contact_details')['data'] ?? [];
        foreach (preg_split('/\R/u', (string) ($footerData['menu_labels'] ?? '')) ?: [] as $line) {
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
                $menuLabels[mb_strtolower($parts[0])] = mb_substr($parts[1], 0, 40);
            }
        }

        $logoUid = $theme['logo_asset_uid'] ?? null;
        $assets = $data['assetsByUid'] ?? [];
        $logo = $logoUid !== null && isset($assets[$logoUid])
            ? array_merge($assets[$logoUid], ['alt_text' => ($assets[$logoUid]['alt_text'] ?? null) ?: ((string) ($meta['name'] ?? '') . ' logo')])
            : null;

        $tracking = $website === null || $page === null ? null : app(\App\Library\Website\Tracking\WebsiteTrackingSettings::class)->effective(
            $website,
            $data['blog']['tracking_scope_key'] ?? \App\Library\Website\Tracking\WebsiteTrackingSettings::scopeKeyForPage((bool) ($page->is_home ?? $isHome), $page->slug ?? null, ($page->uid ?? null) === 'blog'),
            ! $isPreview,
            (bool) ($data['allowIndexing'] ?? false),
        );

        $view->with([
            'design' => $design,
            'nav' => $this->navigation->build($pages, $currentUid, (bool) ($design?->variants['accent_marked'] ?? false), $menuLabels),
            'siteCta' => $siteCta,
            // The owner's footer wording (Luxury Photo Booth design) rides on the page's own contact_details section, like the announcement on its hero.
            'footerCopy' => collect((array) ($data['sections'] ?? []))->first(fn ($section) => ($section['type'] ?? null) === 'contact_details')['data'] ?? [],
            'announcementText' => collect((array) ($data['sections'] ?? []))->first(fn ($section) => ($section['type'] ?? null) === 'hero')['data']['announcement'] ?? null,
            'pageUrls' => collect($pages)->filter(fn ($candidate) => ! empty($candidate['url']))->mapWithKeys(fn ($candidate) => [(! empty($candidate['is_home']) ? '' : (string) ($candidate['slug'] ?? '')) => $candidate['url']])->all(),
            // The owner's own legal documents published as pages of this site (privacy policy, terms), in a fixed order; the footer links to them.
            'legalPages' => collect(\App\Library\Website\Setup\WizardPresentationAnswers::LEGAL_PAGES)
                ->map(fn ($legal) => collect($pages)->first(fn ($candidate) => ($candidate['slug'] ?? null) === $legal['slug'] && ! empty($candidate['url'])))
                ->filter()
                ->map(fn ($candidate, $kind) => ['kind' => (string) $kind, 'title' => (string) ($candidate['title'] ?? ''), 'url' => (string) $candidate['url']])
                ->values()->all(),
            'brandStyle' => BrandColors::themeStyle($theme),
            'paletteClasses' => BrandColors::paletteClasses($theme),
            'hasSecondaryBrand' => BrandColors::normalize($theme['secondary_brand_color'] ?? null) !== null,
            'logo' => $logo,
            // Published, relevant guides only (see WebsiteRelatedArticles); none in Preview or for a site without a live blog.
            'relatedArticles' => $related['items'],
            'relatedHeading' => $related['heading'],
            'siteContact' => $this->contact($meta, $business, $isPreview),
            'isHomePage' => $isHome,
            // Owner tracking (Website → Tracking): published pages only — never the dashboard, editor or any preview.
            'tracking' => $tracking,
            // Native Analytics (Website → Analytics): the same published-only rule — null for any preview, editor or internal render.
            'analytics' => $website === null || $page === null || $isPreview || ! $website->exists ? null : app(\App\Library\WebsiteAnalytics\AnalyticsClientConfig::class)->forWebsite(
                $website,
                $data['blog']['tracking_scope_key'] ?? \App\Library\Website\Tracking\WebsiteTrackingSettings::scopeKeyForPage((bool) ($page->is_home ?? $isHome), $page->slug ?? null, ($page->uid ?? null) === 'blog'),
                $isPreview,
                $tracking !== null,
            ),
            // A blog article's trail (Home > Blog > article) comes from the blog renderer; every other page derives its own.
            'breadcrumbs' => $data['breadcrumbsOverride'] ?? ($currentNav !== null ? WebsiteBreadcrumbStructuredData::trail($currentNav, $pages) : []),
            // The ONE head builder. A blog page only layers its article-specific tags over it (headExtra).
            'head' => $this->withHeadExtra($this->headMeta->build(
                json_decode(json_encode($page), true) ?: [],
                $meta,
                $data['canonicalUrl'] ?? null,
                $assets,
                (array) ($data['sections'] ?? []),
                $isPreview,
            ), $data['headExtra'] ?? null, $isPreview),
        ]);
    }

    /**
     * SEO Content Engine V1 — an article's own social tags (og:type article, published/modified times, its featured
     * image) laid over the canonical head. Never applied to the owner's Preview, which carries no social extras.
     *
     * @param  array<string, mixed>  $head
     * @param  array{og?: array<string, string>, twitter?: array<string, string>}|null  $extra
     * @return array<string, mixed>
     */
    private function withHeadExtra(array $head, ?array $extra, bool $isPreview): array
    {
        if ($extra === null || $isPreview) {
            return $head;
        }

        $head['og'] = array_merge($head['og'], $extra['og'] ?? []);
        $head['twitter'] = array_merge($head['twitter'], $extra['twitter'] ?? []);

        return $head;
    }

    /**
     * Public pages show the facts frozen at publish time (only the ones the
     * owner chose to display); the editor preview reads the Business live,
     * exactly as the next publish will.
     *
     * @return array{phone: ?string, email: ?string}
     */
    private function contact(array $meta, $business, bool $isPreview): array
    {
        if (isset($meta['contact']) && is_array($meta['contact'])) {
            return ['phone' => $meta['contact']['phone'] ?? null, 'email' => $meta['contact']['email'] ?? null];
        }

        if ($isPreview && $business !== null) {
            return ['phone' => $business->phone ?: null, 'email' => $business->email ?: null];
        }

        return ['phone' => null, 'email' => null];
    }
}
