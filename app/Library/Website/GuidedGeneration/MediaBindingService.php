<?php

namespace App\Library\Website\GuidedGeneration;

use App\Enums\Catalog\CatalogItemLifecycleState;
use App\Enums\Website\WebsiteAssetPurpose;
use App\Library\Website\WebsiteStarterDraftService;
use App\Models\BusinessBackdrop;
use App\Models\CatalogItem;
use App\Models\BusinessService;
use App\Models\BusinessServiceImage;
use App\Models\CatalogItemImage;
use App\Models\Website;
use App\Models\WebsiteAsset;

/**
 * Website Guided Generation contract §8.7, completed by this lane,
 * strengthened by acceptance-correction Blocker 9 and independent-review
 * correction round 4. The ONE place that ever assigns an image OR a form
 * to a generated page — the AI text batch never carries an image field
 * (§8.3) or a form_uid, and this service never invents either: an image
 * can only ever come from a `WebsiteAsset` row that already belongs to
 * this exact Website, and a form can only ever be the Website's own real
 * `WebsiteForm` row (never a cross-Website reference, never AI-invented).
 * A slot with no eligible asset is left empty and recorded in `warnings`
 * (task instruction: "expose a clear missing-media checklist"), never
 * silently rendered broken and never filled with a placeholder.
 *
 * Bounded purposes, in deterministic upload-order:
 *  - home hero (the first uploaded asset only — never reused as any
 *    other page's hero, so the same photo does not repeat as the
 *    hero on every page);
 *  - each `image_text` section on any OTHER page (service_detail pages,
 *    in the current template manifests) — AI is free to write an
 *    `image_text` section's heading/body/image_position, but never its
 *    `image` (GuidedGenerationOutputValidator validates that section
 *    with WebsiteSectionValidator's `requireImageOnImageText: false`,
 *    acceptance-correction round 2, Blocker 1); this service fills a
 *    real, distinct, round-robined asset into that empty slot — and if
 *    genuinely no asset exists at all, drops the section entirely
 *    (stripUnfillableImageTextSections()) rather than ever persisting
 *    an `image_text` section with no image, which would fail
 *    WebsiteDraftPageService's own strict re-validation at commit time;
 *  - the Gallery page's own `gallery` section — built ENTIRELY here
 *    from every real uploaded asset, never by AI: the section validator
 *    categorically rejects any `image` value in AI-authored content
 *    (§8.3), so a 'gallery' section is never something the guided AI
 *    client asks for or the output validator accepts — this service is
 *    the only source of that section's content;
 *  - the Contact page's own `form` section — built ENTIRELY here
 *    (bindForms()) from the Website's real quote-request form, reusing
 *    WebsiteStarterDraftService::ensurePhotoBoothQuoteForm() exactly as
 *    the deterministic starter draft does, so a generated or rebuilt
 *    Contact page always retains a real, submittable, Website-owned
 *    form — 'form' is never something the guided AI client asks for or
 *    the output validator accepts (WebsitePageStrategy::
 *    withoutAiUnfillableSections()).
 *
 * `about`/team photography is deliberately NOT a supported purpose yet:
 * the `about` page_type's own manifest does not allow any image-bearing
 * section type today, so there is no bounded slot to attach one to
 * without inventing a new section primitive — out of this correction's
 * scope (see docs/automation/WEBSITE-GENERATOR-SEO-COMPLETION-NOTE.md).
 */
final class MediaBindingService
{
    public function __construct(private readonly \App\Library\Website\WebsiteCatalogReferences $catalogReferences)
    {
    }

    /**
     * Guarantees every service-area page real internal links, whatever the
     * AI wrote: one call-to-action to the contact page and the services
     * overview (when they exist) and one pointing at up to two of the
     * owner's other area pages. Deterministic — built only from the
     * planned slugs, never from AI output.
     *
     * @param  array<int, array<string, mixed>>  $pages
     * @return array<int, array<string, mixed>>
     */
    private function linkAreaPages(array $pages): array
    {
        $slugOf = fn (string $type) => collect($pages)->firstWhere('page_type', $type)['slug'] ?? null;
        $contactSlug = $slugOf('contact');
        $servicesSlug = $slugOf('services_overview');
        // A place page: an owner-chosen area with local details, or a saved served location.
        $placeOf = fn ($p) => is_array($p['entity'] ?? null) ? ($p['entity']['area'] ?? (isset($p['entity']['location_id']) ? ($p['entity']['city'] ?? null) : null)) : null;
        $areaPages = array_values(array_filter($pages, fn ($p) => is_string($placeOf($p))));

        if ($areaPages === []) {
            return $pages;
        }

        $linksTo = function (array $page, string $slug): bool {
            foreach ($page['sections'] ?? [] as $section) {
                foreach ($section['data']['buttons'] ?? [] as $button) {
                    if (ltrim((string) ($button['url'] ?? ''), '/') === $slug) {
                        return true;
                    }
                }
            }

            return false;
        };

        foreach ($pages as $index => $page) {
            $area = $placeOf($page);

            if (! is_string($area)) {
                continue;
            }

            // A page composed with its own areas list (the Luxury Photo Booth destination page) already links every place; it gets no
            // second, generated "also serving" strip or services list.
            if (collect($page['sections'] ?? [])->contains(fn ($section) => ($section['data']['ref'] ?? null) === 'areas')) {
                continue;
            }

            // A place page leads on to the real service pages (up to three, as linked cards), so a visitor and a crawler
            // both reach "what do you do here" from "where do you work". Planned pages only; nothing is invented.
            $serviceItems = array_map(
                fn (array $service) => ['name' => \Illuminate\Support\Str::limit($service['name'], 120, ''), 'description' => null, 'price_label' => null, 'service_uid' => $service['uid']],
                array_slice($this->servicePageIndex($pages), 0, 3),
            );
            $hasServiceLinks = collect($page['sections'] ?? [])->contains(fn ($section) => ($section['type'] ?? null) === 'services' && collect($section['data']['items'] ?? [])->contains(fn ($item) => ! empty($item['service_uid'])));
            if ($serviceItems !== [] && ! $hasServiceLinks) {
                $pages[$index]['sections'][] = ['type' => 'services', 'data' => ['heading' => \Illuminate\Support\Str::limit('Services in ' . $area, 120, ''), 'items' => array_values($serviceItems)]];
            }

            // A page that already closes with a call to action of its own does not get a second,
            // near-identical "Planning an event in X?" band stacked under it.
            $hasOwnCta = collect($page['sections'] ?? [])->contains(fn ($section) => ($section['type'] ?? null) === 'cta');

            $buttons = [];
            if (! $hasOwnCta && $contactSlug && ! $linksTo($page, $contactSlug)) {
                $buttons[] = ['label' => 'Get in touch', 'url' => '/' . $contactSlug];
            }
            if (! $hasOwnCta && $servicesSlug && ! $linksTo($page, $servicesSlug)) {
                $buttons[] = ['label' => 'See our services', 'url' => '/' . $servicesSlug];
            }
            if ($buttons !== []) {
                $pages[$index]['sections'][] = ['type' => 'cta', 'data' => [
                    'heading' => \Illuminate\Support\Str::limit('Planning an event in ' . $area . '?', 120, ''),
                    'body' => null,
                    'buttons' => array_slice($buttons, 0, 2),
                ]];
            }

            $nearby = [];
            foreach ($areaPages as $other) {
                if ($other['slug'] !== $page['slug'] && ! $linksTo($page, (string) $other['slug'])) {
                    $nearby[] = ['label' => \Illuminate\Support\Str::limit('Also serving ' . $placeOf($other), 40, ''), 'url' => '/' . $other['slug']];
                }
                if (count($nearby) === 2) {
                    break;
                }
            }
            if ($nearby !== []) {
                $pages[$index]['sections'][] = ['type' => 'cta', 'data' => [
                    'heading' => 'We also serve nearby',
                    'body' => null,
                    'buttons' => $nearby,
                ]];
            }
        }

        return $pages;
    }

    /**
     * The homepage trust strip: the facts TrustFacts chose (two to four, owner-confirmed, verbatim) in one section directly under the hero.
     * Nothing is stamped when fewer than two suitable facts exist, or when the home page already has a strip.
     *
     * @param  array<int, array<string, mixed>>  $pages
     * @param  array<int, string>  $facts
     * @return array<int, array<string, mixed>>
     */
    private function stampTrustStrip(array $pages, array $facts): array
    {
        if (count($facts) < TrustFacts::MIN) {
            return $pages;
        }

        foreach ($pages as $index => $page) {
            if (empty($page['is_home'])) {
                continue;
            }

            $sections = (array) ($page['sections'] ?? []);

            if (collect($sections)->contains(fn ($section) => ($section['type'] ?? null) === 'trust_strip' || ($section['data']['ref'] ?? null) === 'badges')) {
                return $pages;
            }

            $heroAt = collect($sections)->search(fn ($section) => ($section['type'] ?? null) === 'hero');
            array_splice($sections, $heroAt === false ? 0 : $heroAt + 1, 0, [['type' => 'trust_strip', 'data' => ['facts' => array_values($facts)]]]);
            $pages[$index]['sections'] = $sections;

            return $pages;
        }

        return $pages;
    }

    /**
     * The inquiry panel of a service or event page: ONE service-specific call to action to the contact page (which carries the installed
     * Forms-module lead form, or the plain contact block), the business's verified phone, and up to three CONFIRMED owner facts
     * (the questionnaire's own differentiators — never generated). The wording is the niche's own contact wording. Nothing about
     * availability or price is stated. A page that already has a panel is left alone.
     *
     * @param  array<int, array<string, mixed>>  $pages
     * @param  array<int, string>  $panelFacts  confirmed facts available to the panels (TrustFacts::select()['rest'])
     * @return array<int, array<string, mixed>>
     */
    private function stampInquiryPanels(Website $website, array $pages, array $panelFacts): array
    {
        $contact = collect($pages)->firstWhere('page_type', 'contact');
        $contactSlug = is_array($contact) ? (string) ($contact['slug'] ?? '') : '';

        if ($contactSlug === '') {
            return $pages;
        }

        // Up to three confirmed facts the homepage strip does NOT already show (so nothing is repeated site-wide).
        $facts = array_slice(array_map(fn (string $fact) => \Illuminate\Support\Str::limit($fact, 120, ''), $panelFacts), 0, 3);
        $label = \App\Library\Website\WebsiteNicheVocabulary::contactCtaLabel($contactSlug, true);
        $hasPhone = trim((string) ($website->business?->phone ?? '')) !== '';

        foreach ($pages as $index => $page) {
            if (! in_array($page['page_type'] ?? null, ['service_detail', 'event_detail'], true) || $this->composedByDesign($page)) {
                continue;
            }

            $sections = (array) ($page['sections'] ?? []);

            if (collect($sections)->contains(fn ($section) => ($section['type'] ?? null) === 'inquiry_panel')) {
                continue;
            }

            $name = trim((string) ($page['entity']['name'] ?? $page['title'] ?? ''));

            // Right after the hero, so the page's first copy section can host it beside the text.
            array_splice($sections, min(1, count($sections)), 0, [['type' => 'inquiry_panel', 'data' => [
                'heading' => \Illuminate\Support\Str::limit($name !== '' ? 'Ask about ' . $name : 'Ask us', 120, ''),
                'body' => null,
                'cta' => ['label' => $label, 'url' => '/' . $contactSlug],
                'show_phone' => $hasPhone,
                'facts' => $facts,
            ]]]);
            $pages[$index]['sections'] = $sections;
        }

        return $pages;
    }

    /**
     * A service or event page ends with a way to inquire, not only with links to other pages: when its last words are "also available"
     * and the page has no call to action to the contact page, a closing one is added (the niche's own contact wording). A page whose
     * author already linked to the contact page in a call to action is left alone.
     *
     * @param  array<int, array<string, mixed>>  $pages
     * @return array<int, array<string, mixed>>
     */
    private function closeBookablePagesWithInquiry(array $pages): array
    {
        $contact = collect($pages)->firstWhere('page_type', 'contact');
        $contactSlug = is_array($contact) ? (string) ($contact['slug'] ?? '') : '';

        if ($contactSlug === '') {
            return $pages;
        }

        foreach ($pages as $index => $page) {
            if (! in_array($page['page_type'] ?? null, ['service_detail', 'event_detail'], true) || $this->composedByDesign($page)) {
                continue;
            }

            $sections = (array) ($page['sections'] ?? []);

            // The inquiry panel IS the page's inquiry prompt (beside the copy, with the phone); a second band would only compete with it.
            if (collect($sections)->contains(fn ($section) => ($section['type'] ?? null) === 'inquiry_panel')) {
                continue;
            }

            $hasInquiryCta = collect($sections)->contains(fn ($section) => ($section['type'] ?? null) === 'cta'
                && collect($section['data']['buttons'] ?? [])->contains(fn ($button) => ltrim((string) ($button['url'] ?? ''), '/') === $contactSlug));

            // A page never carries more than two call-to-action bands: past that it is noise, not a conversion path.
            $ctaBands = collect($sections)->where('type', 'cta')->count();

            if ($hasInquiryCta || $ctaBands >= 2) {
                continue;
            }

            $name = trim((string) ($page['entity']['name'] ?? $page['title'] ?? ''));
            $closing = ['type' => 'cta', 'data' => [
                // Specific to the page (its own service or occasion), so the band is never the same words on every page.
                'heading' => \Illuminate\Support\Str::limit($name !== '' ? 'Ready to book ' . $name . '?' : 'Ready to book?', 120, ''),
                'body' => null,
                'buttons' => [['label' => \App\Library\Website\WebsiteNicheVocabulary::contactCtaLabel($contactSlug, true), 'url' => '/' . $contactSlug]],
            ]];

            $at = count($sections) > 0 && (end($sections)['type'] ?? null) === 'contact_details' ? count($sections) - 1 : count($sections);
            array_splice($sections, $at, 0, [$closing]);
            $pages[$index]['sections'] = $sections;
        }

        return $pages;
    }

    /**
     * A page the design composed itself (the Luxury Photo Booth destination page carries its own introduction, availability band, areas
     * list and closing call to action): it gets no generated inquiry panel or second closing band stacked on top.
     */
    private function composedByDesign(array $page): bool
    {
        return collect($page['sections'] ?? [])->contains(fn ($section) => in_array($section['data']['ref'] ?? null, ['areas', 'closing'], true));
    }

    /**
     * The planned dedicated service pages, in plan order: what a service card or a place page may link to.
     *
     * @param  array<int, array<string, mixed>>  $pages
     * @return array<int, array{uid: string, name: string, slug: string}>
     */
    private function servicePageIndex(array $pages): array
    {
        $index = [];

        foreach ($pages as $page) {
            if (($page['page_type'] ?? null) === 'service_detail' && ! empty($page['slug']) && ! empty($page['entity']['service_uid'])) {
                $index[] = ['uid' => (string) $page['entity']['service_uid'], 'name' => (string) ($page['entity']['name'] ?? $page['title'] ?? ''), 'slug' => (string) $page['slug']];
            }
        }

        return $index;
    }

    /**
     * An AI-written service card ("Magic Mirror Photo Booth") that names a service with its own page is stamped with that
     * service's uid, so it renders as a link to the page (see components/services.blade.php). Matched by the service's own
     * name only; a card that names no planned service, and every package card, stays plain text.
     *
     * @param  array<int, array<string, mixed>>  $pages
     * @return array<int, array<string, mixed>>
     */
    private function linkServiceCards(array $pages): array
    {
        $normalize = fn (string $name) => preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower(trim($name))) ?? '';
        $byName = [];
        foreach ($this->servicePageIndex($pages) as $service) {
            $byName[trim($normalize($service['name']))] = $service['uid'];
        }

        if ($byName === []) {
            return $pages;
        }

        foreach ($pages as $index => $page) {
            // A service page's own cards never link back to itself.
            $own = (string) ($page['entity']['service_uid'] ?? '');

            foreach ((array) ($page['sections'] ?? []) as $sectionIndex => $section) {
                if (($section['type'] ?? null) !== 'services') {
                    continue;
                }

                foreach ((array) ($section['data']['items'] ?? []) as $itemIndex => $item) {
                    if (! empty($item['service_uid']) || ! empty($item['catalog_item_uid']) || ! empty($item['place'])) {
                        continue;
                    }

                    $uid = $byName[trim($normalize((string) ($item['name'] ?? '')))] ?? null;

                    if ($uid !== null && $uid !== $own) {
                        $pages[$index]['sections'][$sectionIndex]['data']['items'][$itemIndex]['service_uid'] = $uid;
                    }
                }
            }
        }

        return $pages;
    }

    /**
     * Every booth page points on to up to two of the owner's other booth pages ("Also available"), so a visitor comparing
     * options never reaches a dead end and the booth pages support each other. Deterministic, from the planned pages only.
     *
     * @param  array<int, array<string, mixed>>  $pages
     * @return array<int, array<string, mixed>>
     */
    private function linkServicePages(array $pages): array
    {
        // Booths: only ones the owner described have something of their own to link on from; a booth page that is just its name
        // and a generic line is flagged at publish time instead of being padded with more shared blocks.
        // Event pages exist only because the owner described them (EventPageUsefulness), so every one of them links on to two others.
        $groups = [
            ['type' => 'service_detail', 'heading' => 'Also available', 'eligible' => fn ($page) => trim((string) ($page['entity']['description'] ?? '')) !== ''],
            ['type' => 'event_detail', 'heading' => 'Other occasions', 'eligible' => fn ($page) => true],
        ];

        foreach ($groups as $group) {
            $members = array_values(array_filter($pages, fn ($page) => ($page['page_type'] ?? null) === $group['type'] && ! empty($page['slug']) && $group['eligible']($page)));

            if (count($members) < 2) {
                continue;
            }

            foreach ($pages as $index => $page) {
                if (($page['page_type'] ?? null) !== $group['type'] || empty($page['slug']) || ! $group['eligible']($page) || $this->composedByDesign($page)) {
                    continue;
                }

                $buttons = [];
                foreach ($members as $other) {
                    if ($other['slug'] !== $page['slug']) {
                        $buttons[] = ['label' => \Illuminate\Support\Str::limit((string) $other['title'], 40, ''), 'url' => '/' . $other['slug']];
                    }
                    if (count($buttons) === 2) {
                        break;
                    }
                }

                $sections = (array) ($page['sections'] ?? []);
                $at = collect($sections)->search(fn ($section) => in_array($section['type'] ?? null, ['cta', 'contact_details'], true));
                array_splice($sections, $at === false ? count($sections) : $at, 0, [['type' => 'cta', 'data' => ['heading' => $group['heading'], 'body' => null, 'buttons' => $buttons]]]);
                $pages[$index]['sections'] = $sections;
            }
        }

        return $pages;
    }

    /**
     * The "Areas we serve" list on the home page: every place the owner confirmed serving (their base city and saved
     * service areas), whether or not it has a page of its own. This is where an area WITHOUT local substance lives
     * (WebsitePageStrategy / LocalAreaUsefulness) — visible and crawlable, never a name-swapped page. A place that does
     * have its own page links to it, by place identity (`place`), so a renamed address never breaks the link.
     * Deterministic and built only from saved facts; an existing section of that name is the owner's and is left alone.
     *
     * @param  array<int, array<string, mixed>>  $pages
     * @return array<int, array<string, mixed>>
     */
    private function bindAreaHub(Website $website, array $pages): array
    {
        $places = collect(self::hubPlaces($website->business?->primaryLocation()->first(), PHP_INT_MAX));

        if ($places->count() < 2) {
            return $pages;
        }

        foreach ($pages as $index => $page) {
            if (empty($page['is_home'])) {
                // A destination page copies the home page's "Areas we serve" list: its items carry bare city names, so they are bound to the
                // full place identities (and the generated pages) exactly as on the home page.
                $sections = (array) ($page['sections'] ?? []);
                $fillAt = collect($sections)->search(fn ($section) => ! empty($section['data']['fill_areas']));
                if ($fillAt !== false) {
                    $suffix = trim((string) ($sections[$fillAt]['data']['name_suffix'] ?? ''));
                    $sections[$fillAt]['data']['items'] = array_map(
                        fn (array $item) => ['name' => \Illuminate\Support\Str::limit(trim($item['name'] . ($suffix !== '' ? ' ' . $suffix : '')), 120, '')] + $item,
                        $this->areaHubItems(array_slice($places->all(), 0, self::HUB_LIMIT), $pages),
                    );
                    $pages[$index]['sections'] = $sections;
                }

                continue;
            }

            $sections = (array) ($page['sections'] ?? []);

            // A section the generator marked `fill_areas` (Luxury Photo Booth link list) takes its items from the confirmed places that have
            // (or lack) pages of their own, keeping the owner's wording after each place name.
            $fillAt = collect($sections)->search(fn ($section) => ! empty($section['data']['fill_areas']));
            if ($fillAt !== false) {
                $suffix = trim((string) ($sections[$fillAt]['data']['name_suffix'] ?? ''));
                $sections[$fillAt]['data']['items'] = array_map(
                    fn (array $item) => ['name' => \Illuminate\Support\Str::limit(trim($item['name'] . ($suffix !== '' ? ' ' . $suffix : '')), 120, '')] + $item,
                    $this->areaHubItems(array_slice($places->all(), 0, self::HUB_LIMIT), $pages),
                );
                $pages[$index]['sections'] = $sections;

                continue;
            }

            if (collect($sections)->contains(fn ($section) => str_contains(mb_strtolower(\App\Library\Website\Design\WebsiteDesign::stripAccentMarkers((string) ($section['data']['heading'] ?? ''))), 'areas we serve'))) {
                continue;
            }

            $hub = ['type' => 'services', 'data' => [
                'heading' => 'Areas we serve',
                'items' => $this->areaHubItems(array_slice($places->all(), 0, self::HUB_LIMIT), $pages),
            ]];

            $at = collect($sections)->search(fn ($section) => in_array($section['type'] ?? null, ['cta', 'contact_details'], true));
            array_splice($sections, $at === false ? count($sections) : $at, 0, [$hub]);
            $pages[$index]['sections'] = $sections;
        }

        return $pages;
    }

    /** The most places the home page's "Areas we serve" list shows. */
    public const HUB_LIMIT = 12;

    /**
     * The confirmed places the "Areas we serve" list is drawn from, in display order: the primary city and region first, then the
     * saved service areas, one entry per FULL place identity (Portland, OR and Portland, ME are two), at most $limit. The commit
     * service uses this same selection to know which places the home page still lists.
     *
     * @return array<int, string>
     */
    public static function hubPlaces(?\App\Models\BusinessLocation $location, int $limit = self::HUB_LIMIT): array
    {
        return collect(array_merge([trim(collect([$location?->city, $location?->region])->filter()->implode(', '))], (array) ($location?->service_area_cities ?? [])))
            ->map(fn ($entry) => trim((string) $entry))
            ->filter()
            ->unique(fn ($place) => implode('|', array_map(fn ($part) => (string) $part, GuidedGenerationCommitService::placeParts($place))))
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * The hub's entries. `name` is the friendly label (the city; "City, ST" only when two entries share a city name). `place` is
     * the stored identity of the generated place page that is EXACTLY this place — same city, same region — so the link follows
     * the page, never a guessed address. A region missing on one side counts only when that city appears once among the hub and
     * the pages. A place with no page, or an ambiguous one, keeps its own full identity, which no other place's page carries, so it shows without a link: nothing is invented.
     *
     * @param  array<int, string>  $entries  full place identities, as saved
     * @param  array<int, array<string, mixed>>  $pages
     * @return array<int, array<string, string>>
     */
    private function areaHubItems(array $entries, array $pages): array
    {
        $pagePlaces = [];

        foreach ($pages as $page) {
            $entity = is_array($page['entity'] ?? null) ? $page['entity'] : [];
            $place = $entity['area'] ?? (isset($entity['location_id']) ? ($entity['city'] ?? null) : null);

            if (is_string($place) && trim($place) !== '') {
                // The same identity WebsitePageIntent stores for the page: the area as written, or the saved location's city AND region.
                $full = isset($entity['area']) ? $place : trim(collect([$place, $entity['region'] ?? null])->filter()->implode(', '));
                $pagePlaces[] = ['place' => $full, 'parts' => GuidedGenerationCommitService::placeParts($full)];
            }
        }

        $partsOf = fn (string $entry) => GuidedGenerationCommitService::placeParts($entry);
        $hubCities = array_count_values(array_map(fn (string $entry) => $partsOf($entry)[0], $entries));

        return array_map(function (string $entry) use ($pagePlaces, $partsOf, $hubCities) {
            [$city, $region] = $partsOf($entry);
            $matches = array_values(array_filter($pagePlaces, fn (array $page) => $page['parts'][0] === $city && ($region !== null && $page['parts'][1] !== null ? $page['parts'][1] === $region : true)));
            $sameCity = count(array_filter($pagePlaces, fn (array $page) => $page['parts'][0] === $city));
            $unambiguous = $region !== null && ($matches !== [] && $matches[0]['parts'][1] !== null) || ($sameCity === 1 && ($hubCities[$city] ?? 0) === 1);
            $label = trim((string) \Illuminate\Support\Str::before($entry, ','));
            $place = count($matches) === 1 && $unambiguous ? $matches[0]['place'] : $entry;

            return [
                'name' => \Illuminate\Support\Str::limit(($hubCities[$city] ?? 0) > 1 ? $entry : $label, 120, ''),
                'place' => \Illuminate\Support\Str::limit($place, 120, ''),
            ];
        }, $entries);
    }

    /**
     * @param  array<int, array{page_key: string, page_type: string, is_home: bool, slug: ?string, title: string, seo_title: ?string, meta_description: ?string, sections: array}>  $pages
     * @param  ?array{title: string, layout: string, body: ?string, images: array<int, string>}  $customSection  see WebsitePageStrategy::buildPlan()'s matching parameter
     * @param  ?array<int, array{question: string, answer: string}>  $customerFaq  the owner's own FAQ answers (WebsiteSetupAnswerApplier never writes these anywhere canonical — 'faq' has no canonical model — so the wizard controller reads them straight from QuestionnaireResponse.answers and hands them here)
     * @return array{pages: array, warnings: array<int, string>}
     */
    public function bind(Website $website, array $pages, ?array $customSection = null, ?array $customerFaq = null, ?array $contentFacts = null): array
    {
        $formWarnings = [];
        $pages = $this->bindForms($website, $pages, $formWarnings);
        $pages = $this->bindBackdrops($website, $pages);
        $pages = $this->bindCustomSection($pages, $customSection);
        $pages = $this->bindCustomerFaq($pages, $customerFaq);
        // Package blocks reference their canonical Packages & Products row
        // by uid (resolved live at preview/publish) — stamped here from the
        // catalog, never trusted from AI output.
        $pages = $this->linkAreaPages($pages);
        $pages = $this->linkServicePages($pages);
        $pages = $this->linkServiceCards($pages);
        // The owner-confirmed facts, split deterministically: what the homepage strip shows, and what is left for the service pages' panels.
        $trust = TrustFacts::select($contentFacts);
        $pages = $this->stampTrustStrip($pages, $trust['strip']);
        $pages = $this->stampInquiryPanels($website, $pages, $trust['rest']);
        $pages = $this->closeBookablePagesWithInquiry($pages);
        $pages = $this->bindAreaHub($website, $pages);
        $pages = $this->catalogReferences->stampPackagePages($pages, (int) $website->business_id);
        $pages = $this->mirrorServiceImages($website, $pages);
        $pages = $this->mirrorPackageImages($website, $pages);

        // Independent-review correction round 2 — only GALLERY-purpose
        // assets are ever eligible for the hero, image_text pool, or
        // Gallery page. A custom-section photo or a derived package-
        // mirror image must never enter this general pool (they exist
        // for one narrow, already-bound purpose each — see
        // bindCustomSection()/mirrorPackageImages()). Ordered by the
        // owner's own gallery `sort_order`, not insertion id.
        // An image the owner categorised as an award/press badge (or a small section icon) belongs to that strip/mark only: never the hero, a photo slot or the Gallery.
        $assets = $website->assets()->where('purpose', WebsiteAssetPurpose::Gallery->value)
            ->where(fn ($query) => $query->whereNull('category_tag')->orWhereNotIn('category_tag', ['award_badge', 'section_icon', 'closing_background']))
            ->orderBy('sort_order')->orderBy('id')->get();
        $warnings = $formWarnings;

        if ($assets->isEmpty()) {
            $warnings[] = 'No uploaded photos are available yet — every page was generated without any photography.';
            $pages = $this->stripUnfillableImageTextSections($pages, $warnings);

            return ['pages' => $this->fillGalleryFromAssets($website, $pages, $assets->all(), $warnings), 'warnings' => $warnings];
        }

        // Independent-review correction round 2 — the owner's selected
        // cover (WebsiteGalleryManager::setCover()) is the homepage hero
        // candidate whenever one is set; only when none exists does the
        // first asset by sort_order act as the deterministic fallback.
        // The Hero image the owner chose on Review (Brand & look) outranks both: it is the one hero every other page
        // already uses, so the Home page must not show a different photo.
        $ownerHeroUid = $website->theme['hero_asset_uid'] ?? null;
        $ownerHero = is_string($ownerHeroUid) ? $website->assets()->where('uid', $ownerHeroUid)->where('purpose', WebsiteAssetPurpose::Hero->value)->first() : null;
        $heroAsset = $ownerHero ?? $assets->firstWhere('is_cover', true) ?? $assets->first();
        $heroAssetUid = $heroAsset->uid;
        $remainingPool = $assets->reject(fn (WebsiteAsset $asset) => $asset->is($heroAsset))->values();
        // Every asset is still eligible for the round-robin pool at
        // least once, even when only one photo exists in total — a
        // service page's own inline photo is not "the hero repeated on
        // every page" merely because it is the only photo available.
        $roundRobinPool = $remainingPool->isNotEmpty() ? $remainingPool : $assets;
        $cursor = 0;

        $boundHome = false;
        $imageTextSlotsSeen = 0;

        foreach ($pages as $index => $page) {
            foreach ($page['sections'] ?? [] as $sectionIndex => $section) {
                $type = $section['type'] ?? null;

                if ($type === 'hero' && ($page['page_type'] ?? null) === 'home' && ! $boundHome) {
                    $pages[$index]['sections'][$sectionIndex]['data']['background_image'] = $heroAssetUid;
                    $boundHome = true;

                    continue;
                }

                // A photo slot that belongs to ONE service is that service's own picture or nothing (it was
                // already decided by mirrorServiceImages()) — never filled with an unrelated gallery photo.
                if ($type === 'image_text' && empty($section['data']['image']) && empty($section['data']['service_uid'])) {
                    $imageTextSlotsSeen++;

                    // roundRobinPool is never empty once $assets itself
                    // is non-empty (see the fallback above), so every
                    // slot is always filled with SOMETHING real — the
                    // only open question is whether it had to repeat.
                    $asset = $roundRobinPool[$cursor % $roundRobinPool->count()];
                    $pages[$index]['sections'][$sectionIndex]['data']['image'] = $asset->uid;
                    $cursor++;

                    // Intro collage: a SECOND, different photo, only when at least two distinct non-hero photos exist; otherwise the
                    // slot stays a single photo. The same image is never repeated to fill the composition.
                    if (! empty($section['data']['collage']) && $remainingPool->count() >= 2) {
                        $second = $roundRobinPool[$cursor % $roundRobinPool->count()];

                        if (! $second->is($asset)) {
                            $pages[$index]['sections'][$sectionIndex]['data']['image_secondary'] = $second->uid;
                            $cursor++;
                        }
                    }
                }

                // The photo tile of a promotional strip: an uploaded photo that is not the hero; with none to spare, no tile.
                if ($type === 'cta' && ($section['data']['ref'] ?? null) === 'strip' && empty($section['data']['image']) && $remainingPool->isNotEmpty()) {
                    $pages[$index]['sections'][$sectionIndex]['data']['image'] = $remainingPool[$cursor % $remainingPool->count()]->uid;
                    $cursor++;
                }
            }
        }

        if (! $boundHome) {
            $warnings[] = 'The Home page has no hero section to attach a photo to.';
        }

        // A real, meaningful signal (some slot necessarily repeats a
        // photo already used elsewhere) rather than "a slot went
        // unfilled," which never happens once at least one asset exists.
        // Two ways this happens: only one asset exists in total (every
        // inline slot then necessarily repeats the hero's own photo), or
        // there are more inline slots than the non-hero pool can cover
        // distinctly.
        $onlyOneAssetTotal = $remainingPool->isEmpty();
        if ($imageTextSlotsSeen > 0 && ($onlyOneAssetTotal || $imageTextSlotsSeen > $roundRobinPool->count())) {
            $warnings[] = 'Not enough distinct uploaded photos for every photo slot — some photos repeat across pages.';
        }

        // Defense in depth: once at least one asset exists, the
        // round-robin fallback above always fills every image_text slot
        // with something real, so this is a no-op in the ordinary case —
        // it only matters if a future change to the pool logic above
        // ever leaves a slot genuinely unfillable.
        $pages = $this->stripUnfillableImageTextSections($pages, $warnings);

        return ['pages' => $this->fillGalleryFromAssets($website, $pages, $assets->all(), $warnings), 'warnings' => $warnings];
    }

    /**
     * Acceptance-correction round 2, Blocker 1's "define safe behavior
     * when no usable photo exists": an `image_text` section whose
     * `image` is still empty after every binding attempt is dropped
     * from the page entirely, never persisted half-valid. Persisting it
     * with a null `image` would fail WebsiteDraftPageService::
     * createPage()'s own strict re-validation at commit time (§8.2's
     * defense-in-depth), which — inside the same atomic transaction as
     * every other page in the batch — would abort the whole commit
     * rather than safely omitting one section. Dropping it here instead
     * means the page still ships with all its OTHER real content; the
     * missing photo is only ever surfaced as a warning, never a crash
     * and never a broken rendered section.
     */
    private function stripUnfillableImageTextSections(array $pages, array &$warnings): array
    {
        $dropped = false;

        foreach ($pages as $index => $page) {
            $sections = array_values(array_filter($page['sections'] ?? [], function ($section) use (&$dropped) {
                if (($section['type'] ?? null) === 'image_text' && empty($section['data']['image'] ?? null)) {
                    $dropped = true;

                    return false;
                }

                return true;
            }));

            $pages[$index]['sections'] = $sections;
        }

        if ($dropped) {
            $warnings[] = 'An image_text section could not be given a real photo and was left out of its page.';
        }

        return $pages;
    }

    /**
     * The Contact page's `form` section is always constructed here from
     * the Website's real quote-request form, never merged with anything
     * AI wrote (AI is never asked for, and the output validator never
     * accepts, a 'form' section — see class docblock). Idempotent and
     * side-effect-free beyond that one form row: ensurePhotoBoothQuoteForm()
     * reuses an existing form rather than creating a duplicate, exactly
     * as the deterministic starter draft's own Contact page already
     * does, so a Contact page built either way ends up with the same
     * real, submittable form. Runs before the asset lookup above and
     * independently of photo availability — a Contact page's form is
     * never conditional on whether any photos have been uploaded yet.
     */
    private function bindForms(Website $website, array $pages, array &$warnings = []): array
    {
        $business = $website->business;
        $lead = $business === null ? null : app(\App\Library\Website\Forms\WebsiteLeadFormResolver::class)->inspect($business);
        $embed = $lead['embed'] ?? null;
        $dog = $business !== null && \App\Library\Website\Setup\DogBoardingSetup::appliesToBusiness($business);

        foreach ($pages as $index => $page) {
            if (($page['page_type'] ?? null) !== 'contact') {
                continue;
            }

            $sections = collect($page['sections'] ?? []);

            // Already carries a lead-capture section (a re-bind of an already bound page): leave it alone.
            if ($sections->contains(fn ($section) => in_array($section['type'] ?? null, ['form', 'forms_module_form'], true))) {
                continue;
            }

            if ($embed !== null) {
                // The installed niche lead form: only the stable Website-source deployment uid is stored, never a URL or markup.
                $moduleSection = ['type' => 'forms_module_form', 'data' => ['heading' => $dog ? 'Request a stay' : 'Check availability', 'forms_module_deployment_uid' => $embed['uid']]];
                if ($this->isPhotoBoothReferenceTemplate($website)) {
                    // The dedicated Check Availability page puts the real form
                    // immediately after its hero; phone/email remain below it.
                    $sectionsArray = $pages[$index]['sections'] ?? [];
                    $heroIndex = collect($sectionsArray)->search(fn ($section) => ($section['type'] ?? null) === 'hero');
                    array_splice($sectionsArray, $heroIndex === false ? 0 : (int) $heroIndex + 1, 0, [$moduleSection]);
                    $pages[$index]['sections'] = $sectionsArray;
                } else {
                    $pages[$index]['sections'][] = $moduleSection;
                }
                // Beside the form, the business's real phone and email (a visitor who prefers to call, and the confirmed
                // facts the site's LocalBusiness data may then state): the same shape as the benchmark's inquiry page.
                $pages[$index]['sections'] = $this->withContactFallback($pages[$index]['sections']);

                continue;
            }

            if ($lead !== null && $lead['state'] === \App\Library\Website\Forms\WebsiteLeadFormResolver::STATE_NEEDS_SETUP) {
                // A blueprint lead form exists but is not live: never insert a broken form, never silently activate one.
                // The visitor gets the business's real phone/email, and the owner is told what to switch on.
                $pages[$index]['sections'] = $this->withContactFallback($pages[$index]['sections'] ?? []);
                $warnings[] = $lead['message'];

                continue;
            }

            // Another niche installed its blueprint but provides no website lead form: never the photo-booth quote form.
            // Dog Boarding keeps its own stay-request wording below, as before.
            if (! $dog && $business !== null && app(\App\Library\Website\Forms\WebsiteLeadFormResolver::class)->belongsToOtherNiche($business)) {
                $pages[$index]['sections'] = $this->withContactFallback($pages[$index]['sections'] ?? []);
                $warnings[] = 'No website lead form is set up for your business type yet, so your contact page shows your phone and email. Add an inquiry form in Forms and offer it to Website pages.';

                continue;
            }

            if ($this->isPhotoBoothReferenceTemplate($website)) {
                // A reference site must use the REAL Forms-module inquiry
                // pipeline. Never conjure a second legacy Website quote form.
                $pages[$index]['sections'] = $this->withContactFallback($pages[$index]['sections'] ?? []);
                $warnings[] = 'Check Availability is not configured: install the Photo Booth Business Pack lead form, activate it, and enable its Website deployment in Forms. The website has no live inquiry form until then.';

                continue;
            }

            // No niche lead form is installed (a business outside the blueprint niches): the long-standing quote form.
            $form = WebsiteStarterDraftService::ensurePhotoBoothQuoteForm($website);
            $pages[$index]['sections'][] = ['type' => 'form', 'data' => ['heading' => $dog ? 'Request a stay' : 'Request a quote', 'form_uid' => $form->uid]];
        }

        return $pages;
    }

    private function isPhotoBoothReferenceTemplate(Website $website): bool
    {
        return in_array((string) $website->template_key, [
            'photo_booth_reference_kaleb',
            'photo_booth_reference_booths',
            'photo_booth_reference_greenbelt',
        ], true);
    }

    /** @param array<int, array<string, mixed>> $sections */
    private function withContactFallback(array $sections): array
    {
        if (collect($sections)->contains(fn ($section) => ($section['type'] ?? null) === 'contact_details')) {
            return $sections;
        }

        $sections[] = ['type' => 'contact_details', 'data' => ['show_phone' => true, 'show_email' => true, 'show_address' => false]];

        return $sections;
    }

    /**
     * The Backdrops page's `backdrops` section is always constructed here
     * from the Business's own real, available BusinessBackdrop rows —
     * never merged with anything AI wrote (see class docblock). Image
     * references are resolved URLs from BusinessBackdropImage::url()
     * (Business-owned, not Website-owned), so — unlike a `gallery` or
     * `image_text` slot — there is nothing here for
     * WebsiteSectionValidator's Website-scoped asset-uid check to
     * validate against, by design.
     */
    private function bindBackdrops(Website $website, array $pages): array
    {
        foreach ($pages as $index => $page) {
            if (($page['page_type'] ?? null) !== 'backdrops') {
                continue;
            }

            $hasSection = collect($page['sections'] ?? [])->contains(fn ($section) => ($section['type'] ?? null) === 'backdrops');
            if ($hasSection) {
                continue;
            }

            $backdrops = BusinessBackdrop::where('business_id', $website->business_id)
                ->where('availability', true)
                ->orderBy('position')
                ->with('images')
                ->get();

            $items = $backdrops
                ->map(fn (BusinessBackdrop $backdrop) => [
                    'name' => $backdrop->name,
                    'description' => $backdrop->description,
                    'availability' => true,
                    'images' => $backdrop->images->map(fn ($image) => [
                        'url' => $image->url(),
                        'alt_text' => $image->alt_text,
                    ])->all(),
                ])
                ->filter(fn (array $item) => $item['images'] !== [])
                ->values()
                ->all();

            if ($items === []) {
                continue;
            }

            $pages[$index]['sections'] = $this->withContentSection($page['sections'] ?? [], ['type' => 'backdrops', 'data' => ['heading' => 'Our Backdrops', 'items' => $items]]);
        }

        return $pages;
    }

    /**
     * The optional custom section's content is always the owner's own
     * questionnaire answer, applied here verbatim (whether the body text
     * was hand-typed or AI-drafted at answer time — either way it is
     * already a fixed string by the time generation runs) — never
     * something the main guided-generation AI call writes or rewrites.
     */
    private function bindCustomSection(array $pages, ?array $customSection): array
    {
        if ($customSection === null) {
            return $pages;
        }

        foreach ($pages as $index => $page) {
            if (($page['page_type'] ?? null) !== 'custom_section') {
                continue;
            }

            $hasSection = collect($page['sections'] ?? [])->contains(fn ($section) => ($section['type'] ?? null) === 'custom_section');
            if ($hasSection) {
                continue;
            }

            $pages[$index]['sections'][] = [
                'type' => 'custom_section',
                'data' => [
                    'heading' => $customSection['title'],
                    'body' => $customSection['body'] ?? '',
                    'layout' => $customSection['layout'] ?? 'stacked',
                    'images' => $customSection['images'] ?? [],
                ],
            ];
        }

        return $pages;
    }

    /**
     * Independent-review correction round 2 — the owner's own
     * customer-entered FAQ question/answer pairs are appended to the FAQ
     * page's `faq` section VERBATIM, never through AI (the task's own
     * instruction: "Do not ask AI to rewrite factual customer-entered
     * Q&A"). A section AI did write on the same page keeps its own
     * (general, non-customer-specific) entries; the customer's real
     * pairs are added alongside them, always present regardless of
     * whether AI wrote anything for this page at all.
     *
     * @param  ?array<int, array{question: string, answer: string}>  $customerFaq
     */
    private function bindCustomerFaq(array $pages, ?array $customerFaq): array
    {
        if ($customerFaq === null || $customerFaq === []) {
            return $pages;
        }

        foreach ($pages as $index => $page) {
            if (($page['page_type'] ?? null) !== 'faq') {
                continue;
            }

            $sectionIndex = collect($page['sections'] ?? [])->search(fn ($section) => ($section['type'] ?? null) === 'faq');

            if ($sectionIndex === false) {
                $pages[$index]['sections'][] = ['type' => 'faq', 'data' => ['heading' => 'Frequently Asked Questions', 'items' => []]];
                $sectionIndex = array_key_last($pages[$index]['sections']);
            }

            // Customer-entered pairs take priority over AI's generic
            // filler — WebsiteSectionValidator caps a faq section at 20
            // items total, so the real, factual customer pairs go first
            // and AI's own entries only fill whatever room remains.
            $existingItems = $pages[$index]['sections'][$sectionIndex]['data']['items'] ?? [];
            $pages[$index]['sections'][$sectionIndex]['data']['items'] = array_slice(
                array_merge($customerFaq, $existingItems),
                0,
                20,
            );
        }

        return $pages;
    }

    /**
     * The Packages page's `services` section lists real CatalogItem
     * facts (WebsitePageStrategy::catalogEntities()) but, like every
     * other AI-authored section, may never carry an image AI chose
     * itself. A package's own cover image (CatalogItemImage, Business-
     * owned) is mirrored into a WebsiteAsset row here — matched to its
     * item by name (the same canonical fact AI was given and instructed
     * to use verbatim) — purely so WebsiteSectionValidator has a real,
     * Website-scoped asset uid to validate against; this is a narrow,
     * idempotent derived copy of one image file for rendering, never a
     * duplicate of the package's own structured data (see
     * create_catalog_item_images_table migration and this class's own
     * architectural-decision note in the Website Builder redesign plan).
     * A package with no cover image, or no matching item, is left exactly
     * as AI wrote it — never a broken or fabricated slot.
     */
    private function mirrorPackageImages(Website $website, array $pages): array
    {
        $catalogItems = CatalogItem::where('business_id', $website->business_id)
            ->where('lifecycle_state', CatalogItemLifecycleState::Active->value)
            ->with('images')
            ->get();

        if ($catalogItems->isEmpty()) {
            return $pages;
        }

        $byUid = $catalogItems->keyBy('uid');
        $byName = $catalogItems->keyBy(fn (CatalogItem $item) => mb_strtolower(trim($item->name)));

        foreach ($pages as $index => $page) {
            foreach ($page['sections'] ?? [] as $sectionIndex => $section) {
                if (($section['type'] ?? null) !== 'services') {
                    continue;
                }

                foreach (($section['data']['items'] ?? []) as $itemIndex => $item) {
                    $isPackage = ! empty($item['catalog_item_uid']) || ($page['page_type'] ?? null) === 'packages';
                    $linkKey = $item['link_service_key'] ?? null;
                    unset($pages[$index]['sections'][$sectionIndex]['data']['items'][$itemIndex]['link_service_key']);

                    if (! $isPackage || ! empty($item['image'])) {
                        continue;
                    }

                    $catalogItem = (! empty($item['catalog_item_uid']) ? $byUid->get($item['catalog_item_uid']) : null)
                        ?? $byName->get(mb_strtolower(trim($item['name'] ?? '')));

                    // 1. the package's own photo; 2. the photo of the booth the owner explicitly linked it to;
                    // 3. nothing — the card is then a designed text-only card (never an empty frame or a stray photo).
                    $cover = $catalogItem?->coverImage();

                    if ($cover !== null) {
                        $pages[$index]['sections'][$sectionIndex]['data']['items'][$itemIndex]['image'] = $this->mirroredAssetFor($website, $cover)->uid;

                        continue;
                    }

                    $service = is_string($linkKey) && $linkKey !== '' ? $this->serviceForKey($website, $linkKey) : null;
                    $serviceCover = $service?->coverImage();

                    if ($serviceCover !== null) {
                        $pages[$index]['sections'][$sectionIndex]['data']['items'][$itemIndex]['image'] = $this->mirroredServiceAsset($website, $serviceCover)->uid;
                    }
                }
            }
        }

        return $pages;
    }

    /**
     * A booth service's own photo, attached by the service's stable id: on its card (a `services` item carrying
     * `service_uid`) and beside its own page copy (an `image_text` carrying `service_uid`). A service with no photo
     * gets none — and an `image_text` slot that belongs to it is removed rather than filled with another booth's
     * picture or an unrelated gallery photo.
     */
    private function mirrorServiceImages(Website $website, array $pages): array
    {
        $services = BusinessService::where('business_id', $website->business_id)->with('images')->get()->keyBy('uid');

        foreach ($pages as $index => $page) {
            foreach ($page['sections'] ?? [] as $sectionIndex => $section) {
                $type = $section['type'] ?? null;

                if ($type === 'services') {
                    foreach (($section['data']['items'] ?? []) as $itemIndex => $item) {
                        $cover = empty($item['image']) && ! empty($item['service_uid']) ? $services->get($item['service_uid'])?->coverImage() : null;

                        if ($cover !== null) {
                            $pages[$index]['sections'][$sectionIndex]['data']['items'][$itemIndex]['image'] = $this->mirroredServiceAsset($website, $cover)->uid;
                        }

                        // The booth's OWN additional photo (never a gallery photo): the reference pairs two photos beside the text. The data model allows two.
                        $service = ! empty($item['service_uid']) ? $services->get($item['service_uid']) : null;
                        $coverId = $service?->coverImage()?->id;
                        $extras = $service === null ? [] : $service->images->reject(fn ($image) => $image->id === $coverId)->take(1)
                            ->map(fn (BusinessServiceImage $image) => $this->mirroredServiceAsset($website, $image)->uid)->values()->all();

                        if ($extras !== [] && ! empty($section['data']['editorial']) && empty($item['extra_images'])) {
                            $pages[$index]['sections'][$sectionIndex]['data']['items'][$itemIndex]['extra_images'] = $extras;
                        }
                    }
                }

                if ($type === 'image_text' && ! empty($section['data']['service_uid']) && empty($section['data']['image'])) {
                    $cover = $services->get($section['data']['service_uid'])?->coverImage();

                    if ($cover !== null) {
                        $pages[$index]['sections'][$sectionIndex]['data']['image'] = $this->mirroredServiceAsset($website, $cover)->uid;
                    }
                }
            }
        }

        return $pages;
    }

    /** The booth a package was explicitly linked to: by its wizard card key, or `svc:<uid>` for a service that already existed. */
    private function serviceForKey(Website $website, string $key): ?BusinessService
    {
        $query = BusinessService::where('business_id', $website->business_id)->with('images');

        return str_starts_with($key, 'svc:')
            ? $query->where('uid', substr($key, 4))->first()
            : $query->where('source_questionnaire_item_key', $key)->first();
    }

    private function mirroredServiceAsset(Website $website, BusinessServiceImage $cover): WebsiteAsset
    {
        $existing = WebsiteAsset::where('website_id', $website->id)->where('source_business_service_image_id', $cover->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        return WebsiteAsset::create([
            'website_id' => $website->id,
            'disk' => $cover->disk,
            'path' => $cover->path,
            'mime_type' => $cover->mime_type,
            'size' => $cover->size,
            'width' => $cover->width,
            'height' => $cover->height,
            'alt_text' => $cover->alt_text,
            'source_business_service_image_id' => $cover->id,
            // A derived copy for rendering only: never in the hero/gallery pool, never counted as an upload.
            'purpose' => WebsiteAssetPurpose::ServiceMirror->value,
        ]);
    }

    /**
     * Idempotent by source: a repeat generation/rebuild finds the
     * already-mirrored asset by its provenance link rather than creating
     * a second copy every time.
     */
    private function mirroredAssetFor(Website $website, CatalogItemImage $cover): WebsiteAsset
    {
        $existing = WebsiteAsset::where('website_id', $website->id)
            ->where('source_catalog_item_image_id', $cover->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return WebsiteAsset::create([
            'website_id' => $website->id,
            'disk' => $cover->disk,
            'path' => $cover->path,
            'mime_type' => $cover->mime_type,
            'size' => $cover->size,
            'width' => $cover->width,
            'height' => $cover->height,
            'alt_text' => $cover->alt_text,
            'source_catalog_item_image_id' => $cover->id,
            // Independent-review correction round 2 — a derived,
            // idempotent copy for section-validator purposes only; it
            // must never enter the general hero/gallery pool (see
            // bind()'s own purpose-scoped asset query) and never counts
            // against a customer's upload storage allowance.
            'purpose' => WebsiteAssetPurpose::PackageMirror->value,
        ]);
    }

    /**
     * The Gallery page's `gallery` section is always constructed here
     * from real assets, never merged with anything AI wrote (AI is
     * never asked for, and the output validator never accepts, a
     * 'gallery' section — see class docblock). A Gallery page with zero
     * usable assets gets no gallery section at all rather than an empty
     * or fabricated one; WebsitePageStrategy::galleryEligible() already
     * keeps this page out of the plan below the minimum-photo bar, so
     * this is only ever a defensive fallback (e.g. photos deleted
     * between plan-building and commit).
     *
     * @param  array<int, \App\Models\WebsiteAsset>  $assets
     */
    private function galleryPageLimit(Website $website): int
    {
        return \App\Library\Website\Gallery\WebsiteGalleryManager::maxGalleryFor($website);
    }

    /** Every asset uid a page's sections already show (hero, strips, icons, cards ...), so the Gallery page can list the rest. */
    private function usedAssetUids(array $pages): array
    {
        $used = [];
        $walk = function ($node, string $key = '') use (&$walk, &$used) {
            if (is_array($node)) {
                foreach ($node as $k => $v) {
                    $walk($v, is_string($k) ? $k : $key);
                }

                return;
            }
            if (is_string($node) && in_array($key, ['background_image', 'strip_images', 'image', 'icon', 'badge_image', 'image_secondary', 'extra_images', 'images', 'mobile_image'], true)
                && preg_match('/^[0-9a-f-]{36}$/i', $node) === 1) {
                $used[$node] = true;
            }
        };

        foreach ($pages as $page) {
            if (($page['page_type'] ?? null) !== 'gallery') {
                $walk($page['sections'] ?? []);
            }
        }

        return array_keys($used);
    }

    private function fillGalleryFromAssets(Website $website, array $pages, array $assets, array &$warnings): array
    {
        foreach ($pages as $index => $page) {
            if (($page['page_type'] ?? null) !== 'gallery') {
                continue;
            }

            if ($assets === []) {
                $warnings[] = 'The Gallery page has no uploaded photos yet.';

                continue;
            }

            // The Luxury Photo Booth Gallery lists the owner's event photos: the ones no other page already shows (cover, strips, page photos).
            $pool = (string) $website->template_key === 'photo_booth_reference_kaleb'
                ? array_values(array_filter($assets, fn ($asset) => ! in_array($asset->uid, $this->usedAssetUids($pages), true)))
                : $assets;
            $pool = $pool === [] ? $assets : $pool;
            $items = array_map(fn ($asset) => array_filter(['image' => $asset->uid, 'shape' => (string) $website->template_key !== 'photo_booth_reference_kaleb' ? null : match ((string) $asset->category_tag) { 'tile_wide' => 'wide', 'tile_square' => 'square', default => null }]), array_slice($pool, 0, max(24, $this->galleryPageLimit($website))));
            $pages[$index]['sections'] = $this->withContentSection($page['sections'] ?? [], ['type' => 'gallery', 'data' => ['heading' => 'Photos', 'items' => $items]]);
        }

        return $pages;
    }

    /**
     * A system-built content section (the photos, the backdrops) belongs with the page's content,
     * after its hero and any copy, but BEFORE the closing contact / call-to-action / form blocks,
     * so a Gallery page reads hero -> photos -> contact rather than hero -> contact -> photos.
     *
     * @param  array<int, array<string, mixed>>  $sections
     * @param  array<string, mixed>  $section
     * @return array<int, array<string, mixed>>
     */
    private function withContentSection(array $sections, array $section): array
    {
        $position = count($sections);

        foreach ($sections as $i => $existing) {
            if ($i > 0 && in_array($existing['type'] ?? null, ['contact_details', 'cta', 'form'], true)) {
                $position = $i;

                break;
            }
        }

        array_splice($sections, $position, 0, [$section]);

        return $sections;
    }
}
