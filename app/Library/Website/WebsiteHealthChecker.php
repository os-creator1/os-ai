<?php

namespace App\Library\Website;

use App\Enums\Website\WebsiteStatus;
use App\Library\Website\Design\WebsiteCtaResolver;
use App\Library\Website\Seo\WebsiteCrawlFiles;
use App\Library\Website\Seo\WebsiteHeadMeta;
use App\Models\Website;
use App\Models\WebsiteRevision;
use Illuminate\Support\Collection;

/**
 * Website V1 final — the owner-facing "SEO & Website Health": a short list of
 * REAL checks, each computed from this website's actual pages, assets,
 * domain and Business facts, with one plain sentence on what it means and
 * where to fix it. No score, no benchmark, no invented advice and no promise
 * about rankings — only things that are true or false right now.
 *
 * SEO V1 final: a check never reports "good" for something that is not true
 * on the LIVE site. Anything about what search engines can see (indexing,
 * search files, structured data) reads the PUBLISHED snapshot when there is
 * one; draft-only facts (titles, headings, links, photos) are checked on the
 * draft the owner is about to publish, and a separate check says when the
 * draft has moved ahead of the live site.
 *
 * Wording is Good / Needs attention / Action. Technical terms stay out of
 * the sentences; the per-check `items` list names exactly which pages or
 * photos are affected.
 *
 * The deep technical audit of the published snapshot lives in the SEO module
 * (the Site Audit); this is the owner's everyday summary and never replaces it.
 */
final class WebsiteHealthChecker
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    /** A rendered title longer than this is usually cut off in search results. */
    private const TITLE_LIMIT = WebsiteHeadMeta::TITLE_SOFT_LIMIT;

    public function __construct(
        private readonly WebsiteCtaResolver $cta,
        private readonly WebsiteCatalogReferences $catalogReferences,
        private readonly WebsitePageStrategy $strategy,
    ) {}

    /**
     * @param  array<string, string|null>  $links  action URLs: publish, domains, photos, pages, answers
     * @return array{checks: array<int, array{key: string, status: string, title: string, detail: string, items: array<int, string>, action: ?array{label: string, url: string}}>, summary: array{ok: int, warn: int, fail: int}}
     */
    public function check(Website $website, array $links = []): array
    {
        $pages = $website->pages()->orderBy('sort_order')->orderBy('id')->get();
        $business = $website->business;
        $siteName = (string) $website->name;
        $checks = [];

        $add = function (string $key, string $status, string $title, string $detail, ?string $actionLabel = null, ?string $actionUrl = null, array $items = []) use (&$checks) {
            $checks[] = [
                'key' => $key,
                'status' => $status,
                'title' => $title,
                'detail' => $detail,
                'items' => array_values($items),
                'action' => $actionLabel !== null && $actionUrl !== null ? ['label' => $actionLabel, 'url' => $actionUrl] : null,
            ];
        };

        $published = $website->status === WebsiteStatus::Published;
        $revision = $published && $website->published_revision_id !== null ? WebsiteRevision::find($website->published_revision_id) : null;
        $live = $revision?->snapshot;
        $livePages = (array) ($live['pages'] ?? []);
        $domain = $website->activePrimaryDomain();

        // 1. Published.
        $add('published', $published ? self::OK : self::WARN, 'Published', $published ? 'Visitors can see your published website.' : 'Your website is not published yet, so visitors cannot see it.', $published ? null : 'Publish', $links['publish'] ?? null);

        // 1b. Changes visitors cannot see yet (draft ahead of the live revision).
        if ($revision !== null) {
            $changed = $this->pagesChangedSince($pages, $livePages, $revision, $website);

            $add(
                'draft_changes',
                $changed === [] ? self::OK : self::WARN,
                'Unpublished changes',
                $changed === [] ? 'Your live website matches what you have edited.' : 'You have edited your website since you last published, so visitors still see the older version.',
                $changed === [] ? null : 'Publish update',
                $changed === [] ? null : ($links['publish'] ?? null),
                $changed,
            );
        }

        // 2. Own domain (platform addresses are never indexed).
        $add('domain', $domain !== null ? self::OK : self::WARN, 'Your own web address', $domain !== null ? 'Your website is on your own domain, so search engines can index it.' : 'Your website is on a preview address. Search engines only index a website on its own domain, so connect one to be found in search.', $domain !== null ? null : 'Connect a domain', $links['domains'] ?? null);

        // 3. Pages hidden from search. Counted on the LIVE site when it is published (what search engines
        // actually see), else on the draft (what will happen on publish). Generated pages start hidden
        // until the owner has read them; a connected domain does not change that.
        $this->indexingCheck($add, $pages, $livePages, $published, $links);

        // 3b. A Forms-module form placed on a page that no longer resolves renders nothing for visitors.
        $staleForms = app(\App\Library\Website\Forms\WebsiteFormsModuleReferences::class)->unresolvedOn($website);
        if ($staleForms !== []) {
            $add('forms_module', self::WARN, 'Forms on your pages', 'A form on ' . implode(', ', array_values(array_unique(array_column($staleForms, 'page')))) . ' is switched off or its location is closed, so visitors do not see it. Switch it back on in Forms, or choose another.', 'Manage pages', $links['pages'] ?? null);
        }

        // 4. Titles (as visitors and search engines see them: with the business name appended once).
        $this->titleCheck($add, $pages, $siteName, $links);

        // 5. Descriptions.
        $this->descriptionCheck($add, $pages, $links);

        // 6. One main heading per page.
        $badHeadings = $pages->filter(fn ($page) => $this->heroCount($page) !== 1)->map(fn ($page) => $page->title.($this->heroCount($page) === 0 ? ' (no main heading)' : ' (more than one main heading)'))->all();
        $add('headings', $badHeadings === [] ? self::OK : self::FAIL, 'Page headings', $badHeadings === [] ? 'Every page has one main heading, which tells visitors and search engines what it is about.' : count($badHeadings).' page(s) do not have exactly one main heading.', $badHeadings === [] ? null : 'Manage pages', $links['pages'] ?? null, $badHeadings);

        // 7. Photos exist and have descriptions.
        $this->photoChecks($add, $website, $pages, $links);

        // 7b. The guided builder's required photographs: homepage cover, one per shown booth, one per backdrop.
        $this->requiredPhotosCheck($add, $website, $links);

        // 8. Links on your pages.
        $brokenLinks = $this->brokenInternalLinks($pages);
        $add('links', $brokenLinks === [] ? self::OK : self::WARN, 'Links between your pages', $brokenLinks === [] ? 'Every link points to a page that exists.' : count($brokenLinks).' button(s) point to a page that no longer exists. They are hidden on your live website until you fix them.', $brokenLinks === [] ? null : 'Manage pages', $links['pages'] ?? null, $brokenLinks);

        // 9. Contact details (shown to visitors, not only saved).
        $this->contactCheck($add, $pages, $business, $links);

        // 10. The main button works.
        $navigation = $pages->map(fn ($page) => [
            'uid' => $page->uid,
            'slug' => $page->slug,
            'url' => '#',
            'has_form' => collect($page->sections ?? [])->contains(fn ($section) =>
                ($section['type'] ?? null) === 'form' ||
                (($section['type'] ?? null) === 'forms_module_form' &&
                    app(\App\Library\Website\Forms\WebsiteFormsModuleReferences::class)
                        ->renderable((array) ($section['data'] ?? []), $website, true) !== null)
            ),
        ])->all();
        $cta = $this->cta->resolve($business, $navigation, true, (string) $website->template_key);
        $ctaLabel = ['booking' => 'online booking', 'form' => 'your quote form', 'contact_page' => 'your contact page', 'phone' => 'your phone number', 'email' => 'your email'][$cta['kind'] ?? ''] ?? null;
        $add('cta', $cta === null ? self::FAIL : self::OK, 'Main button', $cta === null ? 'There is no way for a visitor to book or contact you from the main button.' : 'Your main button leads to '.$ctaLabel.'.', $cta === null ? 'Edit your answers' : null, $cta === null ? ($links['answers'] ?? null) : null);

        // 10b. The quote form must be connected to a Location, or every inquiry is turned away.
        $this->quoteFormCheck($add, $website, $pages, $links);

        // 10c. A site that collects inquiries should point visitors to the owner's own privacy notice. Their address,
        // never platform text; a warning (not a block) because only the owner can supply it.
        $this->privacyLinkCheck($add, $website, $pages, $links);

        // 11. Service pages.
        $services = $this->strategy->eligibleServices($business);
        $servicePageSlugs = $pages->pluck('slug')->filter(fn ($slug) => str_starts_with((string) $slug, 'service-'))->all();
        $withoutPage = $services->filter(fn ($service) => ! in_array(WebsiteSlugRules::bounded('service-', (string) ($service->slug ?: $service->name), 'page'), $servicePageSlugs, true))->pluck('name')->all();
        // A service added after the pages were written is on no page at all (page copy is written once, from the answers):
        // say so and offer the one action that puts it there, instead of claiming it is listed.
        $siteText = mb_strtolower(json_encode($pages->pluck('sections')->all(), JSON_UNESCAPED_UNICODE));
        $generatedAt = $website->guidedGenerationAttempts()->where('status', 'succeeded')->latest('id')->value('completed_at');
        $addedLater = $generatedAt === null ? [] : $services->filter(fn ($service) => $service->created_at !== null && $service->created_at->gte(\Illuminate\Support\Carbon::parse($generatedAt)))->pluck('name')->all();
        $notOnSite = array_values(array_filter($withoutPage, fn ($name) => in_array($name, $addedLater, true) && ! str_contains($siteText, mb_strtolower(trim(json_encode((string) $name, JSON_UNESCAPED_UNICODE), '"')))));

        if ($notOnSite !== []) {
            $add('service_pages', self::WARN, 'Service pages', count($notOnSite).' service(s) are not on your website yet: '.implode(', ', array_slice($notOnSite, 0, 5)).'. Rebuild your pages from your answers to add them.', 'Rebuild pages', $links['rebuild'] ?? null, $notOnSite);
        } else {
            $add('service_pages', $withoutPage === [] ? self::OK : self::WARN, 'Service pages', $withoutPage === [] ? 'Every service has its own page.' : count($withoutPage).' service(s) have no page of their own: '.implode(', ', array_slice($withoutPage, 0, 5)).'. A website has room for at most '.WebsitePageStrategy::MAX_TOTAL_PAGES.' pages; they are still listed on your Services page.');
        }

        // 12. Prices match Packages & Products. Nothing is copied before the first publish.
        if ($revision === null) {
            $add('packages', self::OK, 'Package prices', 'Your package names and prices are copied from Packages & Products when you publish.');
        } else {
            $sync = $this->catalogReferences->staleness($website);
            $add('packages', $sync['out_of_sync'] ? self::WARN : self::OK, 'Package prices', $sync['out_of_sync'] ? 'Your packages changed after you last published, so the live prices may be out of date.' : 'Package names and prices match Packages & Products.', $sync['out_of_sync'] ? 'Publish update' : null, $sync['out_of_sync'] ? ($links['publish'] ?? null) : null);
        }

        // 13. Local details.
        $location = $business?->primaryLocation()->first();
        $hasLocal = $location !== null && trim((string) $location->city) !== '';
        $add('local', $hasLocal ? self::OK : self::WARN, 'Local details', $hasLocal ? 'Your business location is set, so your website can describe where you work.' : 'Add your business location so your website can describe where you work.', $hasLocal ? null : 'Edit your answers', $hasLocal ? null : ($links['answers'] ?? null));

        // 14. What search engines are told about your site (live): official address, sitemap, robots.
        $this->searchFilesCheck($add, $published, $domain, $live, $links);

        // 15. Business details search engines can read (structured data, live).
        if ($published && $live !== null) {
            $facts = (array) ($live['website']['localBusiness'] ?? []);
            $hasName = trim((string) ($facts['name'] ?? '')) !== '';
            $hasContact = ! empty($facts['telephone']) || ! empty($facts['email']) || ! empty($facts['address']);

            $add(
                'schema',
                $hasName && $hasContact ? self::OK : self::WARN,
                'Business details for search engines',
                $hasName && $hasContact ? 'Search engines can read your business name and contact details from your website.' : 'Your live website shows no phone, email or address in a contact section, so search engines have little to show about your business.',
                $hasName && $hasContact ? null : 'Manage pages',
                $hasName && $hasContact ? null : ($links['pages'] ?? null),
            );
        }

        // 15b. SEO readiness: a generation can SUCCEED and still be thin because facts are missing. Say which, never claim the benchmark.
        $readinessExtras = $this->seoReadinessCheck($add, $website, $business, $links);
        if ($readinessExtras !== null) {
            $checks[array_key_last($checks)] += $readinessExtras;
        }

        // 16. Search-quality review (owner's judgement, never a block): competing pages, repeated copy, pages with no links on,
        // repeated photo descriptions, cut-off descriptions, no proof. Reported only when found, naming the page.
        foreach (app(\App\Library\Website\Seo\WebsiteSeoReview::class)->review($website, $pages, $business, $links) as $review) {
            $checks[] = $review;
        }

        $counts = array_count_values(array_column($checks, 'status'));

        return ['checks' => $checks, 'summary' => ['ok' => $counts[self::OK] ?? 0, 'warn' => $counts[self::WARN] ?? 0, 'fail' => $counts[self::FAIL] ?? 0]];
    }

    /**
     * "Generation succeeded" is not "SEO-ready". This lists, from the same confirmed facts the generator reads, what is still
     * missing (so pages say less than they could), the lead form's state, and facts the site's own existing pages state but the
     * Business records do not (offered for the owner to confirm; never used until then). Nothing is invented or written here.
     *
     * @param  array<string, string>  $links
     * @return ?array{area_candidates: array<int, string>, confirm_areas_url: string}
     */
    private function seoReadinessCheck(callable $add, Website $website, $business, array $links): ?array
    {
        if ($business === null) {
            return null;
        }

        $facts = app(\App\Library\Website\GuidedGeneration\GuidedWebsiteGenerationClient::class)->contentFacts($business);
        $items = \App\Library\Website\GuidedGeneration\SeoContentFacts::gaps($facts);

        $lead = app(\App\Library\Website\Forms\WebsiteLeadFormResolver::class)->inspect($business);
        if ($lead['state'] === \App\Library\Website\Forms\WebsiteLeadFormResolver::STATE_NEEDS_SETUP) {
            $items[] = $lead['message'];
        }

        $candidates = \App\Library\Website\GuidedGeneration\ExistingPageFactCandidates::forWebsite($website);
        $areaNames = array_column($candidates['service_areas'], 'name');
        if ($areaNames !== []) {
            $items[] = 'Your existing pages mention possible service areas: ' . implode(', ', array_slice($areaNames, 0, 10)) . '. They are not used until you confirm them.';
        }
        if ($candidates['testimonials'] !== []) {
            $items[] = count($candidates['testimonials']) . ' review(s) on your existing pages could be added as testimonials once you confirm you have permission to show them (add them under your business profile).';
        }

        $add(
            'content_readiness',
            $items === [] ? self::OK : self::WARN,
            'SEO readiness',
            $items === []
                ? 'The business facts your pages are written from are complete. This does not predict rankings.'
                : 'Your website was generated, but it can only say what is confirmed. ' . count($items) . ' thing(s) would let it say more:',
            $items === [] ? null : 'Update your answers',
            $items === [] ? null : ($links['answers'] ?? null),
            $items,
        );

        // The areas the owner may confirm, for the Studio's confirm form (the confirm action re-derives and re-checks them).
        return $areaNames !== [] && isset($links['confirm_areas']) ? ['area_candidates' => array_slice($areaNames, 0, 20), 'confirm_areas_url' => $links['confirm_areas']] : null;
    }

    /**
     * A quote form on a page only works when the form is switched on AND connected to one of this Business's active
     * Locations (Forms V1 fails closed and never guesses among several). A site that shows such a form while refusing
     * its visitors is the worst kind of "published": nobody is told, and the lead is gone.
     */
    private function privacyLinkCheck(callable $add, Website $website, Collection $pages, array $links): void
    {
        $hasForm = $pages->contains(fn ($page) => collect($page->sections ?? [])->contains(fn ($section) => ($section['type'] ?? null) === 'form'));

        if (! $hasForm) {
            return;
        }

        $privacy = \App\Library\Website\Design\WebsiteLegalLinks::fromTheme($website->theme ?? [])['privacy'];

        $add(
            'privacy_notice',
            $privacy === null ? self::WARN : self::OK,
            'Privacy notice link',
            $privacy === null
                ? 'Your website collects inquiries but has no link to your privacy notice. Add the address of your own published notice in "Your website\'s look" before you launch to real customers. We do not write one for you.'
                : 'Your privacy notice is linked in your footer and next to your quote form.',
            $privacy === null ? 'Add privacy link' : null,
            $privacy === null ? ($links['look'] ?? ($links['answers'] ?? null)) : null,
        );
    }

    private function quoteFormCheck(callable $add, Website $website, Collection $pages, array $links): void
    {
        $placed = $pages->flatMap(fn ($page) => collect($page->sections ?? [])
            ->filter(fn ($section) => ($section['type'] ?? null) === 'form')
            ->map(fn ($section) => $section['data']['form_uid'] ?? null))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($placed === []) {
            return;
        }

        $forms = $website->forms()->whereIn('uid', $placed)->get();
        $locations = $website->business->locations()->whereIn('id', $forms->pluck('location_id')->filter()->all())->get()->keyBy('id');

        $turnedOff = $forms->filter(fn ($form) => ! $form->is_active)->pluck('name')->all();
        $unconnected = $forms->filter(fn ($form) => $form->is_active && ($form->location_id === null || ! ($locations[$form->location_id] ?? null)?->isActive()))->pluck('name')->all();

        if ($unconnected !== []) {
            $add('quote_form_location', self::FAIL, 'Quote form', 'Your quote form is not connected to a location, so visitors who fill it in are turned away and you receive nothing. Choose the location these requests belong to.', 'Choose a location', $links['forms'] ?? null, $unconnected);

            return;
        }

        if ($turnedOff !== []) {
            $add('quote_form_location', self::FAIL, 'Quote form', 'Your quote form is switched off, so visitors who fill it in are turned away. Switch it back on in your forms.', 'Open forms', $links['forms'] ?? null, $turnedOff);

            return;
        }

        $add('quote_form_location', self::OK, 'Quote form', 'Your quote form is connected to a location and accepts requests.');
    }

    private function indexingCheck(callable $add, Collection $pages, array $livePages, bool $published, array $links): void
    {
        $draftHidden = $pages->where('noindex', true)->count();
        // Of the pages still hidden in the draft, the ones the OWNER chose to hide (never released by the bulk action).
        $ownerHidden = $pages->where('noindex', true)->where('noindex_explicit', true)->count();
        $ownerNote = $ownerHidden > 0 ? ' You chose to hide ' . $ownerHidden . ' of them.' : '';

        if ($published && $livePages !== []) {
            $liveTotal = count($livePages);
            $liveHidden = count(array_filter($livePages, fn ($page) => ! empty($page['seo']['noindex'])));

            if ($liveHidden === 0) {
                $add('indexing', self::OK, 'Pages visible to search engines', 'None of your '.$liveTotal.' live pages is hidden from search engines.');

                return;
            }

            $note = $draftHidden < $liveHidden ? ' You have already allowed more pages since you last published; publish to make that live.' : '';

            $add(
                'indexing',
                self::WARN,
                'Pages visible to search engines',
                $liveHidden.' of '.$liveTotal.' live pages are hidden from search engines, so they will not be found in search even on your own domain.'.$ownerNote.' Read your pages, then let search engines find them.'.$note,
                'Review pages',
                $links['pages'] ?? null,
            );

            return;
        }

        $add(
            'indexing',
            $draftHidden === 0 ? self::OK : self::WARN,
            'Pages visible to search engines',
            $draftHidden === 0
                ? 'None of your pages is hidden from search engines. They become visible once you publish.'
                : $draftHidden.' of '.$pages->count().' pages are hidden from search engines, so they will not be found in search once you publish.'.$ownerNote.' Read your pages, then let search engines find them.',
            $draftHidden === 0 ? null : 'Review pages',
            $links['pages'] ?? null,
        );
    }

    private function titleCheck(callable $add, Collection $pages, string $siteName, array $links): void
    {
        $rendered = $pages->mapWithKeys(fn ($page) => [$page->uid => WebsiteHeadMeta::title((string) $page->seo_title, (string) $page->title, $siteName)]);

        $missing = $pages->filter(fn ($page) => trim((string) $page->seo_title) === '')->pluck('title')->all();
        $duplicates = $rendered->groupBy(fn ($title) => mb_strtolower($title))->filter(fn (Collection $group) => $group->count() > 1)->map(fn (Collection $group) => $group->first())->values()->all();
        $tooLong = $pages->filter(fn ($page) => mb_strlen($rendered[$page->uid]) > self::TITLE_LIMIT)->pluck('title')->all();

        if ($missing !== []) {
            // The page's own name is used on the site, so this is a nudge, not a failure.
            $add('titles', self::WARN, 'Page titles', count($missing).' page(s) have no search title of their own, so the page name is used instead: '.implode(', ', array_slice($missing, 0, 5)).'.', 'Manage pages', $links['pages'] ?? null, $missing);
        } elseif ($duplicates !== []) {
            $add('titles', self::WARN, 'Page titles', 'Some pages share the same search title: '.implode(', ', array_slice($duplicates, 0, 3)).'. Each page should have its own.', 'Manage pages', $links['pages'] ?? null, $duplicates);
        } elseif ($tooLong !== []) {
            $add('titles', self::WARN, 'Page titles', count($tooLong).' page title(s) are long enough to be cut off in search results: '.implode(', ', array_slice($tooLong, 0, 3)).'.', 'Manage pages', $links['pages'] ?? null, $tooLong);
        } else {
            $add('titles', self::OK, 'Page titles', 'Every page has its own search title.');
        }
    }

    private function descriptionCheck(callable $add, Collection $pages, array $links): void
    {
        $missing = $pages->filter(fn ($page) => trim((string) $page->meta_description) === '')->pluck('title')->all();
        $duplicates = $pages->filter(fn ($page) => trim((string) $page->meta_description) !== '')->groupBy(fn ($page) => mb_strtolower(trim((string) $page->meta_description)))->filter(fn (Collection $group) => $group->count() > 1)->map(fn (Collection $group) => $group->first()->title)->values()->all();

        if ($missing !== []) {
            $add('descriptions', self::WARN, 'Page descriptions', count($missing).' page(s) have no search description: '.implode(', ', array_slice($missing, 0, 5)).'.', 'Manage pages', $links['pages'] ?? null, $missing);
        } elseif ($duplicates !== []) {
            $add('descriptions', self::WARN, 'Page descriptions', 'Some pages share the same search description. Each page should describe itself: '.implode(', ', array_slice($duplicates, 0, 3)).'.', 'Manage pages', $links['pages'] ?? null, $duplicates);
        } else {
            $add('descriptions', self::OK, 'Page descriptions', 'Every page has its own search description.');
        }
    }

    private function photoChecks(callable $add, Website $website, Collection $pages, array $links): void
    {
        $referenced = $this->referencedAssetUids($pages, $website);
        $existing = $referenced === [] ? [] : $website->assets()->whereIn('uid', $referenced)->pluck('uid')->all();
        $missing = array_values(array_diff($referenced, $existing));

        $add(
            'images',
            $missing === [] ? self::OK : self::FAIL,
            'Photos on your pages',
            $missing === [] ? 'Every photo your pages use is in your photo library.' : count($missing).' photo(s) used on your pages are no longer in your photo library, so visitors see a gap.',
            $missing === [] ? null : 'Review photos',
            $missing === [] ? null : ($links['photos'] ?? null),
        );

        $withoutAlt = $existing === [] ? 0 : $website->assets()->whereIn('uid', $existing)->where(fn ($q) => $q->whereNull('alt_text')->orWhere('alt_text', ''))->count();
        $add('alt_text', $withoutAlt === 0 ? self::OK : self::WARN, 'Photo descriptions (alt text)', $withoutAlt === 0 ? 'Every photo on your pages has a description for people using screen readers and for search.' : $withoutAlt.' photo(s) on your pages have no description.', $withoutAlt === 0 ? null : 'Review photos', $links['photos'] ?? null);
    }

    /**
     * Publishing needs real photographs of what the business offers (see WebsiteMediaRequirements). Listed here as the
     * "what is still missing" checklist, each item naming exactly which photo and the setup question where it is added.
     */
    private function requiredPhotosCheck(callable $add, Website $website, array $links): void
    {
        $requirements = app(WebsiteMediaRequirements::class);

        if (! $requirements->appliesTo($website)) {
            return;
        }

        $missing = $requirements->missing($website);

        if ($missing === []) {
            $add('required_photos', self::OK, 'Required photos', 'Your homepage, every booth and every backdrop have a real photo.');

            return;
        }

        $answers = $links['answers'] ?? null;
        $first = $missing[0]['step'];

        $add(
            'required_photos',
            self::FAIL,
            'Required photos',
            count($missing) . ' photo(s) are still needed before you can publish. Each one must be a real photo of what you offer.',
            'Add the missing photos',
            $answers !== null ? $answers . (str_contains($answers, '?') ? '&' : '?') . 'step=' . $first : null,
            array_column($missing, 'title'),
        );
    }

    private function contactCheck(callable $add, Collection $pages, $business, array $links): void
    {
        $phone = $business !== null && trim((string) $business->phone) !== '';
        $email = $business !== null && trim((string) $business->email) !== '';

        if (! $phone && ! $email) {
            $add('contact', self::FAIL, 'Contact details', 'Your business has no phone number or email, so visitors have no way to reach you.', 'Edit your answers', $links['answers'] ?? null);

            return;
        }

        $shownPhone = false;
        $shownEmail = false;

        foreach ($pages as $page) {
            foreach ($page->sections ?? [] as $section) {
                if (($section['type'] ?? null) !== 'contact_details') {
                    continue;
                }

                $data = $section['data'] ?? [];
                $shownPhone = $shownPhone || ($phone && ! empty($data['show_phone']));
                $shownEmail = $shownEmail || ($email && ! empty($data['show_email']));
            }
        }

        if (! $shownPhone && ! $shownEmail) {
            $add('contact', self::WARN, 'Contact details', 'Your website does not show your phone or email on any page.', 'Manage pages', $links['pages'] ?? null);

            return;
        }

        $shown = array_filter([$shownPhone ? 'phone' : null, $shownEmail ? 'email' : null]);
        $add('contact', self::OK, 'Contact details', 'Your '.implode(' and ', $shown).' '.(count($shown) > 1 ? 'are' : 'is').' shown to visitors.');
    }

    /**
     * @param  array<string, mixed>|null  $live
     */
    private function searchFilesCheck(callable $add, bool $published, $domain, ?array $live, array $links): void
    {
        if (! $published || $live === null) {
            return;
        }

        if ($domain === null) {
            $add('search_files', self::WARN, 'What search engines are told about your site', 'No sitemap or official page addresses are shared yet, because your website is not on its own domain.', 'Connect a domain', $links['domains'] ?? null);

            return;
        }

        $indexable = count(WebsiteCrawlFiles::indexableUrls((string) $domain->domain, $live));

        if ($indexable === 0) {
            $add('search_files', self::WARN, 'What search engines are told about your site', 'Your sitemap is empty because every live page is hidden from search engines. Let search engines find at least your main pages.', 'Review pages', $links['pages'] ?? null);

            return;
        }

        $add('search_files', self::OK, 'What search engines are told about your site', 'Each page names its official address, your sitemap lists '.$indexable.' page'.($indexable === 1 ? '' : 's').', and nothing is blocked from search engines.');
    }

    /**
     * Titles of pages edited (or added/removed) after the live revision was made.
     *
     * @param  array<int, array<string, mixed>>  $livePages
     * @return array<int, string>
     */
    private function pagesChangedSince(Collection $pages, array $livePages, WebsiteRevision $revision, Website $website): array
    {
        $changed = [];
        $liveUids = array_column($livePages, 'uid');
        $publishedAt = $revision->created_at;

        foreach ($pages as $page) {
            if (! in_array($page->uid, $liveUids, true)) {
                $changed[] = $page->title.' (new page)';
            } elseif ($publishedAt !== null && $page->updated_at !== null && $page->updated_at->gt($publishedAt)) {
                $changed[] = $page->title;
            }
        }

        $draftUids = $pages->pluck('uid')->all();
        foreach ($livePages as $livePage) {
            if (! in_array($livePage['uid'] ?? null, $draftUids, true)) {
                $changed[] = ($livePage['title'] ?? 'A page').' (removed)';
            }
        }

        if ($changed === [] && $publishedAt !== null && $website->updated_at !== null && $website->updated_at->gt($publishedAt)) {
            $changed[] = 'Look and settings';
        }

        return $changed;
    }

    private function heroCount($page): int
    {
        return collect($page->sections ?? [])->where('type', 'hero')->count();
    }

    /**
     * Buttons whose address is a site-relative page ("/services") that no page of this website has.
     *
     * @return array<int, string>
     */
    private function brokenInternalLinks(Collection $pages): array
    {
        $slugs = $pages->where('is_home', false)->pluck('slug')->filter()->map(fn ($slug) => (string) $slug)->all();
        $broken = [];

        foreach ($pages as $page) {
            foreach ($this->urlsIn($page->sections ?? []) as $url) {
                $url = trim((string) $url);

                if ($url === '' || ! str_starts_with($url, '/')) {
                    continue;
                }

                // Protocol-relative addresses point off the site and are never rendered.
                $target = trim($url, '/');

                // Stored photo paths (/images/..., /storage/...) are files, not pages.
                if (str_starts_with($url, '//') || $target === '' || in_array($target, $slugs, true) || preg_match('#^(images|storage)/#', $target) === 1) {
                    continue;
                }

                $broken[$page->title.' → '.$url] = true;
            }
        }

        return array_keys($broken);
    }

    /**
     * @param  array<int, array<string, mixed>>  $sections
     * @return array<int, string>
     */
    private function urlsIn(array $sections): array
    {
        $urls = [];
        $walk = function ($value, $key = null) use (&$walk, &$urls) {
            if (is_array($value)) {
                foreach ($value as $k => $v) {
                    $walk($v, $k);
                }

                return;
            }

            if ($key === 'url' && is_string($value)) {
                $urls[] = $value;
            }
        };

        foreach ($sections as $section) {
            $walk($section['data'] ?? []);
        }

        return $urls;
    }

    /**
     * @return array<int, string>
     */
    private function referencedAssetUids(Collection $pages, Website $website): array
    {
        $uids = [];

        foreach (['logo_asset_uid', 'hero_asset_uid'] as $themeKey) {
            $uid = $website->theme[$themeKey] ?? null;
            if (is_string($uid) && $uid !== '') {
                $uids[$uid] = true;
            }
        }

        foreach ($pages as $page) {
            foreach ($page->sections ?? [] as $section) {
                $data = $section['data'] ?? [];

                foreach (['background_image', 'image', 'image_secondary', 'icon', 'badge_image'] as $key) {
                    if (! empty($data[$key]) && is_string($data[$key])) {
                        $uids[$data[$key]] = true;
                    }
                }

                foreach ((array) ($data['strip_images'] ?? []) as $stripUid) {
                    if (is_string($stripUid) && $stripUid !== '') {
                        $uids[$stripUid] = true;
                    }
                }

                foreach (($data['items'] ?? []) as $item) {
                    if (is_array($item) && ! empty($item['image']) && is_string($item['image'])) {
                        $uids[$item['image']] = true;
                    }

                    foreach (is_array($item) ? (array) ($item['extra_images'] ?? []) : [] as $extra) {
                        if (is_string($extra) && $extra !== '') {
                            $uids[$extra] = true;
                        }
                    }
                }

                foreach (($data['images'] ?? []) as $imageUid) {
                    if (is_string($imageUid)) {
                        $uids[$imageUid] = true;
                    }
                }
            }
        }

        return array_keys($uids);
    }
}
