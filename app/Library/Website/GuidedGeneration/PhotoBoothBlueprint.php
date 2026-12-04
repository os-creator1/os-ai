<?php

namespace App\Library\Website\GuidedGeneration;

use App\Enums\Business\BusinessKnowledgeProfileFieldKey;
use App\Library\Business\BusinessKnowledgeProfileManager;
use App\Library\Catalog\CatalogMoney;
use App\Library\Website\EventPageUsefulness;
use App\Library\Website\Seo\WebsiteHeadMeta;
use App\Library\Website\Seo\WebsiteSeoText;
use App\Library\Website\Setup\WizardContentDefaults;
use App\Library\Website\WebsitePageStrategy;
use App\Enums\Website\WebsiteAssetPurpose;
use App\Models\Business;
use App\Models\BusinessBackdrop;
use App\Models\BusinessKnowledgeProfile;
use App\Models\BusinessService;
use App\Models\Website;
use Illuminate\Support\Str;

/**
 * The deterministic, complete Photo Booth website — written from the owner's
 * confirmed facts and a fixed layout blueprint, with NO AI call.
 *
 * A guided setup must always end in a genuinely complete commercial site, even
 * when AI generation is switched off, out of budget or returns something
 * unusable. So the page set the planner chose (WebsitePageStrategy, unchanged)
 * is filled here with complete, safe default copy, and the existing media
 * binding (hero, galleries, backdrops, package/service photos, forms, the
 * owner's own FAQ) then attaches the real pictures exactly as it does for AI
 * output. The layout is data, not a model's choice: the critical homepage
 * sections can never be "forgotten".
 *
 * Copy says only what the owner confirmed: no invented prices, reviews,
 * guarantees, years in business, awards, staff, policies or photographs.
 * Sections that have no real content behind them are omitted — never a blank
 * grid, an empty frame or filler.
 *
 * @phpstan-type Context array{tone: string, cta: string, pricing: ?string, about: ?string, customer_faq: ?array<int, array{question: string, answer: string}>, catalog_uids: ?array<int, string>, package_links: array<string, string>}
 */
final class PhotoBoothBlueprint
{
    private const HOME_PACKAGES = 3;

    private const HOME_GALLERY = 6;

    private const HOME_BACKDROPS = 6;

    /** A homepage gallery strip is only worth showing with at least this many real photos. */
    public const HOME_GALLERY_MIN = 3;

    private const HOME_FAQ = 6;

    public function __construct(
        private readonly WebsitePageStrategy $strategy,
        private readonly WizardContentDefaults $defaults,
        private readonly BusinessKnowledgeProfileManager $profiles,
    ) {
    }

    /**
     * @param  array<int, array<string, mixed>>  $plan  WebsitePageStrategy::buildPlan() (AI-unfillable sections not removed)
     * @param  array<string, mixed>  $context
     * @return array<int, array{page_key: string, title: string, seo_title: string, meta_description: string, sections: array<int, array<string, mixed>>}>
     */
    private string $announcement = '';

    /** @var array<string, string> The owner's footer wording (Luxury Photo Booth design), carried on every page's contact_details. */
    private array $footerCopy = [];

    public function pages(Business $business, Website $website, array $plan, array $context): array
    {
        // The owner's announcement-bar text travels with every page's hero (published pages stay self-consistent).
        $this->announcement = trim((string) (($context['answers'] ?? [])['announcement_text'] ?? ''));
        $answers = (array) ($context['answers'] ?? []);
        $this->footerCopy = ((string) $website->template_key) === 'photo_booth_reference_kaleb'
            ? array_filter([
                'footer_taglines' => Str::limit(trim((string) ($answers['footer_taglines'] ?? '')), 90, ''),
                'footer_service_line' => Str::limit(trim((string) ($answers['footer_service_line'] ?? '')), 160, ''),
                'footer_copyright' => Str::limit(trim((string) ($answers['footer_copyright'] ?? '')), 160, ''),
                'menu_labels' => Str::limit(trim((string) ($answers['menu_labels'] ?? '')), 600, ''),
            ], fn ($v) => $v !== '')
            : [];

        $facts = $this->facts($business, $website, $context);
        // What the plan decided about neighbouring pages: the events that have a page (their home cards link to it) and the
        // packages page (an event page points on to it).
        $facts['event_page_uids'] = collect($plan)->where('page_type', 'event_detail')->map(fn ($page) => (string) ($page['entity']['service_uid'] ?? ''))->filter()->values()->all();
        // The owner's places as full identities (Portland, OR and Portland, ME stay two), for the content lookups that must not guess between them.
        $facts['area_places'] = \App\Library\Website\GuidedGeneration\MediaBindingService::hubPlaces($business->primaryLocation()->first(), PHP_INT_MAX);
        $facts['packages_slug'] = collect($plan)->firstWhere('page_type', 'packages')['slug'] ?? null;
        $pages = [];

        foreach ($plan as $page) {
            $type = (string) ($page['page_type'] ?? '');

            $content = $this->contentFor($facts, $type, $page);

            $sections = match (true) {
                $type === 'legal' => $this->legalPage($facts, $page),
                $content !== [] && ($facts['template'] ?? '') === 'photo_booth_reference_kaleb' => $this->kalebDestination($facts, $page, $type, $content),
                default => $this->sectionsForType($business, $facts, $type, $page),
            };
            $sections = $content !== [] && ($facts['template'] ?? '') !== 'photo_booth_reference_kaleb' ? $this->applyGenericContent($sections, $content, $facts) : $sections;

            // The references show these pages as a plain titled page on white, not a photographic hero.
            if ($this->isReferenceTemplate($facts) && in_array($type, ['gallery', 'backdrops', 'contact', 'faq', 'packages', 'legal'], true)
                && ($sections[0]['type'] ?? null) === 'hero') {
                // The announcement stays in the page's data (every page carries the owner's text); the Luxury design simply does not show the bar on these pages.
                $sections[0]['data']['compact'] = true;
            }

            $pages[] = [
                'page_key' => (string) $page['page_key'],
                'title' => $type === 'contact' && $this->isReferenceTemplate($facts) && $facts['lead_form_ready']
                    ? 'Check Availability' : (string) ($page['title'] ?? $facts['name']),
                'seo_title' => $this->seoTitle($facts, $type, $page),
                'meta_description' => $this->metaDescription($facts, $type, $page),
                'sections' => array_values(array_filter($sections)),
            ];
        }

        return $pages;
    }

    /**
     * The sections of one page type, built from the confirmed facts (no owner page content involved).
     *
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $page
     * @return array<int, array<string, mixed>|null>
     */
    private function sectionsForType(Business $business, array $facts, string $type, array $page): array
    {
        $sections = match ($type) {
            'home' => $this->isReferenceTemplate($facts) ? $this->referenceHome($facts) : $this->home($facts),
            'services_overview' => $this->servicesOverview($facts),
            'service_detail' => $this->serviceDetail($facts, $page),
            'event_detail' => $this->eventDetail($facts, $page),
            'packages' => $this->packagesPage($facts),
            'about' => $this->about($facts),
            'faq' => $this->faqPage($facts),
            'gallery' => ($facts['template'] ?? '') === 'photo_booth_reference_kaleb'
                ? [$this->plainPageHero($facts, 'gallery', (string) ($page['title'] ?? 'Gallery'), 'A look at the booths and the events we love being part of.'), $this->contactDetails($business)]
                : [$this->hero($page['title'] ?? 'Gallery', 'A look at the booths and the events we love being part of.'), $this->closingCta($facts), $this->contactDetails($business)],
            'contact' => $this->isReferenceTemplate($facts) && $facts['lead_form_ready']
                ? [$this->hero('Check Availability', "Tell us about your event and we'll follow up to confirm your date."), $this->contactDetails($business)]
                : [$this->hero('Contact ' . $facts['name'], 'Tell us about your event and we will get back to you.'), $this->contactDetails($business)],
            'backdrops' => ($facts['template'] ?? '') === 'photo_booth_reference_kaleb'
                ? $this->kalebBackdropsPage($business, $facts)
                : [$this->hero('Backdrops', 'Choose the look that fits your event.'), $this->closingCta($facts), $this->contactDetails($business)],
            'custom_section' => [$this->hero((string) ($page['title'] ?? $facts['name']), null)],
            'location' => $this->location($facts, $page),
            default => [$this->hero((string) ($page['title'] ?? $facts['name']), null), $this->contactDetails($business)],
        };

        return $sections;
    }

    /**
     * The booth card a destination page's booth wording belongs to: the card whose service uid is the page's own booth, else (a page that is not
     * a booth's own) the first card. A booth page whose booth is not among the cards edits nothing, so its words are never published beside
     * another product's photos and link.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private static function boothCardIndex(array $items, string $serviceUid): ?int
    {
        if ($items === []) {
            return null;
        }
        if ($serviceUid === '') {
            return array_key_first($items);
        }
        foreach ($items as $index => $item) {
            if (($item['service_uid'] ?? null) === $serviceUid) {
                return $index;
            }
        }

        return null;
    }

    /** A plain titled page of the Luxury design (Gallery, Backdrops): the owner's own heading and text, no announcement bar. */
    private function plainPageHero(array $f, string $key, string $defaultHeading, string $defaultText, bool $icon = false): array
    {
        $hero = $this->hero($this->copy($f, $key . '_page_heading', $defaultHeading, 120), $this->copy($f, $key . '_page_text', $defaultText, 300));
        if ($icon && ($f['icons'][0] ?? null) !== null) {
            $hero['data']['icon'] = $f['icons'][0];
        }
        $hero['data']['ref'] = 'page-' . $key;

        return $hero;
    }

    /** The Backdrops page: the owner's backdrops (their "backdrop" entries) as a captioned grid. */
    private function kalebBackdropsPage(Business $business, array $f): array
    {
        $items = array_values(array_filter($f['backdrops'], fn ($b) => ($b['category'] ?? '') === 'backdrop'));
        $items = $items === [] ? $f['backdrops'] : $items;

        return array_values(array_filter([
            $this->plainPageHero($f, 'backdrops', 'Backdrops', 'Choose the look that fits your event.', true),
            $items === [] ? null : ['type' => 'backdrops', 'data' => ['items' => array_slice($items, 0, 20), 'ref' => 'backdrop-grid']],
            $this->contactDetails($business),
        ]));
    }

    /**
     * The owner's page content for this plan page (an event type, a service area or a booth), or [] when they wrote none.
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private function contentFor(array $f, string $type, array $page): array
    {
        $entity = is_array($page['entity'] ?? null) ? $page['entity'] : [];
        [$kind, $name] = match ($type) {
            'event_detail' => ['event', (string) ($page['title'] ?? '')],
            'location' => ['area', (string) ($entity['area'] ?? '')],
            'service_detail' => ['booth', (string) ($page['title'] ?? '')],
            default => [null, ''],
        };

        return $kind === null || trim($name) === '' ? [] : \App\Library\Website\Setup\PageContent::for($f['page_content'] ?? [], $kind, $name, $kind === 'area' ? (array) ($f['area_places'] ?? []) : null);
    }

    /**
     * An owner-written legal document as its own plain page: their title, then the document exactly as written (paragraphs, headings,
     * lists and links kept). Nothing is added, summarised or reworded.
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $page
     * @return array<int, array<string, mixed>>
     */
    private function legalPage(array $f, array $page): array
    {
        $kind = (string) ($page['entity']['legal'] ?? '');
        $document = \App\Library\Website\Setup\WizardPresentationAnswers::legalFrom((array) ($f['legal_answers'] ?? []))[$kind] ?? null;
        $title = (string) ($page['title'] ?? 'Legal');
        $body = (string) ($document['body'] ?? '');
        $blocks = \App\Library\Website\Setup\PageContent::blocks($body);

        $hero = $this->hero($title, null);
        $hero['data']['ref'] = 'page-legal';

        return array_values(array_filter(array_merge(
            [$hero],
            $blocks === [] ? [] : $this->textBands($blocks, null, 'legal'),
            [$this->contactDetails($f['business'])],
        )));
    }

    /** The plain-text equivalent of structured blocks (kept beside them for search and fallbacks). */
    private function plainText(array $blocks): string
    {
        return \App\Library\Website\Setup\PageContent::plain($blocks);
    }

    /**
     * The owner's blocks as text sections. A text section holds at most 400 blocks, so a longer document continues in the next section (same
     * band, no heading or icon repeated) and nothing the owner wrote is dropped.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, array<string, mixed>>
     */
    private function textBands(array $blocks, ?string $heading, string $ref, ?string $icon = null, ?string $fallbackBody = null): array
    {
        $bands = [];
        $chunks = $blocks === [] ? [[]] : array_chunk($blocks, 400);

        foreach ($chunks as $i => $chunk) {
            $plain = $chunk === [] ? (string) $fallbackBody : $this->plainText($chunk);
            $bands[] = ['type' => 'text', 'data' => array_filter([
                'heading' => $i === 0 ? $heading : null,
                'body' => Str::limit($plain, 12000, ''),
                'blocks' => $chunk,
                'icon' => $i === 0 ? $icon : null,
                'ref' => $ref,
            ], fn ($v) => $v !== null && $v !== [] && $v !== '')];
        }

        return $bands;
    }

    /**
     * Content sections the owner wrote (`##` starts one) as text bands, in their order.
     *
     * @return array<int, array<string, mixed>>
     */
    private function contentBands(string $markup, string $ref, ?string $icon = null): array
    {
        $bands = [];

        foreach (\App\Library\Website\Setup\PageContent::sections($markup) as $section) {
            $plain = $this->plainText($section['blocks']);
            $heading = $section['heading'] !== null ? Str::limit($section['heading'], 120, '') : null;

            if ($plain === '' && $heading === null) {
                continue;
            }

            $bands = array_merge($bands, $this->textBands($section['blocks'], $heading, $ref, $icon, $plain === '' ? (string) $heading : null));
        }

        return $bands;
    }

    /**
     * The Luxury Photo Booth design's destination page (an event type, a service area or a booth): the homepage's own composition with the
     * owner's wording for THIS page in place of the homepage's, in the order the reference shows — headline, introduction, booth, photo
     * strip, feature rows, the owner's content sections, questions, areas, events, reviews, the closing call to action, then the
     * owner's end-of-page sections. Every owner field is optional; anything not written keeps the homepage's wording or photo.
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $page
     * @param  array<string, mixed>  $c  PageContent
     * @return array<int, array<string, mixed>>
     */
    private function kalebDestination(array $f, array $page, string $type, array $c): array
    {
        $title = (string) ($page['title'] ?? '');
        $place = $type === 'location' ? ($this->placeOf($f, $page) ?? $title) : $title;
        $byRef = [];
        $hero = null;
        $badges = null;
        $contact = null;

        foreach ($this->referenceHome($f) as $section) {
            $ref = $section['data']['ref'] ?? null;
            match (true) {
                $section['type'] === 'hero' => $hero = $section,
                $section['type'] === 'contact_details' => $contact = $section,
                $ref !== null => $byRef[$ref === 'badges' ? 'badges' : $ref] = $section,
                default => null,
            };
        }

        // Hero: the owner's headline (else a plain one naming the page), text, small line and photo.
        $default = match ($type) {
            'location' => 'Photo booth rental in ' . $place,
            'event_detail' => (\App\Library\Website\EventPageUsefulness::label($title) ?? $title) . ' photo booth rental',
            default => $title,
        };
        if ($hero !== null) {
            // A hook for the design: the reference sizes some bands differently on its event, city and booth pages.
            $hero['data']['ref'] = match ($type) { 'location' => 'dest-area', 'event_detail' => 'dest-event', default => 'dest-' . Str::slug((string) $type) };
            $hero['data']['heading'] = Str::limit($c['hero_headline'] ?? $default, 120, '');
            if (isset($c['hero_text'])) {
                $hero['data']['subheading'] = $c['hero_text'];
            } elseif ($type !== 'home') {
                unset($hero['data']['subheading']);
            }
            if (isset($c['hero_eyebrow'])) {
                $hero['data']['eyebrow'] = $c['hero_eyebrow'];
            }
            $hero['data']['background_image'] = $c['hero_photo'] ?? $f['cover_uid'] ?? ($f['gallery'][0] ?? null);
            $hero['data'] = array_filter($hero['data'], fn ($v) => $v !== null);
        }

        // Introduction, booth, photo strip.
        if (isset($byRef['intro'])) {
            $intro = &$byRef['intro']['data'];
            if (isset($c['intro_heading'])) {
                $intro['heading'] = Str::limit($c['intro_heading'], 120, '');
            }
            if (isset($c['intro_body'])) {
                $intro['body'] = Str::limit($c['intro_body'], 1500, '');
            }
            unset($intro);
        }
        if (isset($byRef['booths'])) {
            $booths = &$byRef['booths']['data'];
            if (isset($c['experience_heading'])) {
                $booths['heading'] = Str::limit($c['experience_heading'], 120, '');
            }
            if (isset($c['experience_intro'])) {
                $booths['intro'] = Str::limit($c['experience_intro'], 800, '');
            }
            // A booth's own page edits that booth's card (matched by its service uid); on any other page the card shown first is edited.
            $at = self::boothCardIndex((array) ($booths['items'] ?? []), $type === 'service_detail' ? (string) ($page['entity']['service_uid'] ?? '') : '');
            if ($at !== null) {
                if (isset($c['booth_heading'])) {
                    $booths['items'][$at]['name'] = Str::limit($c['booth_heading'], 120, '');
                }
                if (isset($c['booth_body'])) {
                    $booths['items'][$at]['description'] = Str::limit($c['booth_body'], 1200, '');
                }
                // The owner's own photos for this page's booth card (website photos only): the first replaces the main one, the rest stack under it.
                $boothPhotos = array_values(array_intersect((array) ($c['booth_photos'] ?? []), $f['gallery']));
                if ($boothPhotos !== []) {
                    $booths['items'][$at]['image'] = $boothPhotos[0];
                    $booths['items'][$at]['extra_images'] = array_slice($boothPhotos, 1, 2);
                }
            }
            unset($booths);
        }
        if (isset($byRef['badges']) && in_array($c['badge_space'] ?? null, ['half', 'none'], true)) {
            $byRef['badges']['data']['space_above'] = $c['badge_space'];
        }
        if (isset($byRef['availability'])) {
            $availability = &$byRef['availability']['data'];
            foreach (['availability_heading' => 'heading', 'availability_body' => 'body'] as $from => $to) {
                if (isset($c[$from])) {
                    $availability[$to] = Str::limit($c[$from], $to === 'heading' ? 120 : 1500, '');
                }
            }
            if (($c['availability_size'] ?? null) === 'compact') {
                $availability['body_size'] = 'compact';
            }
            if (! empty($c['photos'])) {
                $availability['strip_images'] = array_slice(array_values($c['photos']), 0, 4);
            }
            unset($availability);
        }

        // Feature rows: heading, introduction and the wording of each row, in order (photos and links stay the homepage's).
        $rows = $byRef['feature-rows'] ?? null;
        if ($rows !== null) {
            if (isset($c['features_heading'])) {
                $rows['data']['heading'] = Str::limit($c['features_heading'], 120, '');
            }
            if (isset($c['features_intro'])) {
                $rows['data']['intro'] = Str::limit($c['features_intro'], 1500, '');
            }
            if (in_array($c['features_size'] ?? null, ['small', 'medium', 'large'], true)) {
                $rows['data']['intro_size'] = $c['features_size'];
            }
            $written = \App\Library\Website\Setup\PageContent::rows((string) ($c['features_rows'] ?? ''));
            if (($c['features_scope'] ?? null) === 'only' && $written !== []) {
                $rows['data']['items'] = array_slice((array) $rows['data']['items'], 0, count($written));
            }
            foreach ($written as $i => $row) {
                if (isset($rows['data']['items'][$i])) {
                    $rows['data']['items'][$i]['name'] = Str::limit($row['heading'], 160, '');
                    if ($row['body'] !== '') {
                        $rows['data']['items'][$i]['description'] = Str::limit($row['body'], 800, '');
                    }
                }
            }
            // The owner's own photo for a row (and a different one for phones): a website photo, so it is business-owned and resolved
            // like every other asset; a row without one keeps the photo the page already shows.
            for ($n = 1; $n <= \App\Library\Website\Setup\PageContent::MAX_ROW_PHOTOS; $n++) {
                if (! isset($rows['data']['items'][$n - 1])) {
                    break;
                }
                foreach (['row_photo_' => 'image', 'row_mobile_' => 'mobile_image'] as $prefix => $target) {
                    if (isset($c[$prefix . $n]) && in_array($c[$prefix . $n], $f['gallery'], true)) {
                        $rows['data']['items'][$n - 1][$target] = $c[$prefix . $n];
                    }
                }
            }
        }

        // The owner's content sections come after the feature rows; the last row (the private-gallery band) is its own band so
        // they sit between the rows and it, as on the reference.
        $icon = $f['icons'][0] ?? null;
        $bands = $this->contentBands((string) ($c['content'] ?? ''), 'content', $icon);
        $rowSections = [];
        if ($rows !== null) {
            $items = (array) $rows['data']['items'];
            $lastIsBand = $bands !== [] && count($items) > 1 && (($items[count($items) - 1]['link_style'] ?? null) === 'button');
            if ($lastIsBand) {
                $head = $rows;
                $head['data']['items'] = array_slice($items, 0, -1);
                $tail = ['type' => 'backdrops', 'data' => ['items' => [end($items)], 'ref' => 'feature-rows-last']];
                $rowSections = array_merge([$head], $bands, [$tail]);
                $bands = [];
            } else {
                $rowSections = [$rows];
            }
        }

        // Questions: the owner's own for this page replace the homepage's.
        $faq = $byRef['faq'] ?? null;
        $faqItems = \App\Library\Website\Setup\PageContent::faqs((string) ($c['faqs'] ?? ''));
        if ($faqItems !== []) {
            $faq = ['type' => 'faq', 'data' => ['heading' => Str::limit($c['faq_heading'] ?? 'Frequently asked questions', 120, ''), 'items' => array_slice($faqItems, 0, 20), 'open_first' => true, 'ref' => 'faq']];
        } elseif ($faq !== null && isset($c['faq_heading'])) {
            $faq['data']['heading'] = Str::limit($c['faq_heading'], 120, '');
        }
        if ($faq !== null && ($c['faq_link'] ?? null) === 'hide') {
            $faq['data']['hide_more'] = true;
        }

        // The reference's destination pages show the review cards without the "Reviews" heading band, and the event list with its button.
        if (isset($byRef['reviews'])) {
            unset($byRef['reviews']['data']['heading'], $byRef['reviews']['data']['intro']);
        }
        if (isset($byRef['events']) && ($button = $this->copy($f, 'areas_button', '', 40)) !== '') {
            $byRef['events']['data']['button_label'] = $button;
        }

        // Closing call to action.
        if (isset($byRef['closing'])) {
            $closing = &$byRef['closing']['data'];
            foreach (['cta_eyebrow' => 'eyebrow', 'cta_heading' => 'heading', 'cta_note' => 'note'] as $from => $to) {
                if (isset($c[$from])) {
                    $closing[$to] = $c[$from];
                }
            }
            if (isset($c['cta_photo'])) {
                $closing['image'] = $c['cta_photo'];
            }
            unset($closing);
        }

        return array_values(array_filter(array_merge(
            [$hero, $byRef['badges'] ?? null, $byRef['intro'] ?? null, $byRef['booths'] ?? null, $byRef['availability'] ?? null],
            $rowSections,
            $bands,
            [$faq, $byRef['areas'] ?? null, $byRef['events'] ?? null, $byRef['reviews'] ?? null, $byRef['closing'] ?? null],
            $this->contentBands((string) ($c['closing_content'] ?? ''), 'venues'),
            [$contact],
        )));
    }

    /**
     * Owner page content for every other design: the same fields, expressed with the standard sections — the headline replaces the hero's,
     * the introduction and content sections become text, the questions and call to action replace the generated ones.
     *
     * @param  array<int, array<string, mixed>|null>  $sections
     * @param  array<string, mixed>  $c
     * @param  array<string, mixed>  $f
     * @return array<int, array<string, mixed>|null>
     */
    private function applyGenericContent(array $sections, array $c, array $f): array
    {
        $sections = array_values(array_filter($sections));
        $contact = null;
        if (($last = end($sections)) !== false && ($last['type'] ?? null) === 'contact_details') {
            $contact = array_pop($sections);
        }

        if (($sections[0]['type'] ?? null) === 'hero') {
            if (isset($c['hero_headline'])) {
                $sections[0]['data']['heading'] = Str::limit($c['hero_headline'], 120, '');
            }
            if (isset($c['hero_text'])) {
                $sections[0]['data']['subheading'] = Str::limit($c['hero_text'], 240, '');
            }
            if (isset($c['hero_eyebrow'])) {
                $sections[0]['data']['eyebrow'] = $c['hero_eyebrow'];
            }
            if (isset($c['hero_photo'])) {
                $sections[0]['data']['background_image'] = $c['hero_photo'];
            }
        }

        // A booth's own wording replaces the heading and description of the booth's about section (the section that carries its service uid).
        foreach ($sections as $index => $section) {
            if (($section['type'] ?? null) === 'image_text' && ! empty($section['data']['service_uid'])) {
                if (isset($c['booth_heading'])) {
                    $sections[$index]['data']['heading'] = Str::limit($c['booth_heading'], 120, '');
                }
                if (isset($c['booth_body'])) {
                    $sections[$index]['data']['body'] = Str::limit($c['booth_body'], 1200, '');
                }
                // The owner's own photos for this booth (website photos only): the first replaces the section's photo, the second its secondary one.
                $boothPhotos = array_values(array_intersect((array) ($c['booth_photos'] ?? []), (array) ($f['gallery'] ?? [])));
                if ($boothPhotos !== []) {
                    $sections[$index]['data']['image'] = $boothPhotos[0];
                    if (isset($boothPhotos[1])) {
                        $sections[$index]['data']['image_secondary'] = $boothPhotos[1];
                    }
                }

                break;
            }
        }

        $added = [];
        if (isset($c['intro_body'])) {
            $added[] = ['type' => 'text', 'data' => array_filter(['heading' => isset($c['intro_heading']) ? Str::limit(str_replace('*', '', $c['intro_heading']), 120, '') : null, 'body' => Str::limit($c['intro_body'], 5000, '')])];
        }
        $added = array_merge($added, $this->contentBands((string) ($c['content'] ?? ''), 'content'));
        if (! empty($c['photos'])) {
            $added[] = ['type' => 'gallery', 'data' => ['heading' => isset($c['availability_heading']) ? Str::limit($c['availability_heading'], 120, '') : null, 'items' => array_map(fn (string $uid) => ['image' => $uid], array_slice($c['photos'], 0, 4))]];
        }
        $faqItems = \App\Library\Website\Setup\PageContent::faqs((string) ($c['faqs'] ?? ''));
        if ($faqItems !== []) {
            $sections = array_values(array_filter($sections, fn ($section) => ($section['type'] ?? null) !== 'faq'));
            $added[] = ['type' => 'faq', 'data' => ['heading' => Str::limit($c['faq_heading'] ?? 'Frequently asked questions', 120, ''), 'items' => array_slice($faqItems, 0, 20)]];
        }
        if (isset($c['cta_heading'])) {
            $sections = array_values(array_filter($sections, fn ($section) => ($section['type'] ?? null) !== 'cta'));
            $added[] = ['type' => 'cta', 'data' => array_filter(['heading' => Str::limit($c['cta_heading'], 120, ''), 'eyebrow' => $c['cta_eyebrow'] ?? null, 'note' => $c['cta_note'] ?? null, 'image' => $c['cta_photo'] ?? null, 'buttons' => [$this->primaryCta($f)]])];
        }
        $added = array_merge($added, $this->contentBands((string) ($c['closing_content'] ?? ''), 'venues'));

        // After the hero, before any closing call to action / contact block.
        $at = 1;
        foreach ($sections as $i => $section) {
            if (($section['type'] ?? null) === 'cta') {
                $at = $i;
                break;
            }
            $at = $i + 1;
        }
        array_splice($sections, $at, 0, $added);

        return array_values(array_filter(array_merge($sections, [$contact])));
    }

    // ------------------------------------------------------------------ pages

    /**
     * Home: hero, booth cards, packages (or how pricing works), events, gallery preview, backdrop preview, how
     * booking works, benefits, reviews, FAQ, ONE closing call to action, contact details.
     *
     * @param  array<string, mixed>  $f
     * @return array<int, array<string, mixed>|null>
     */
    private function home(array $f): array
    {
        $sections = [];

        $hero = $this->hero(
            $this->copy($f, 'hero_headline', $this->heroHeadline($f), 120),
            $this->copy($f, 'hero_subtitle', $this->heroSubline($f), 240),
            $this->primaryCta($f),
            $f['packages'] !== [] ? ['label' => 'View packages', 'url' => '/packages'] : null,
        );
        $sections[] = $this->applyHeroCopy($hero, $f);

        if ($f['services'] !== []) {
            $sections[] = ['type' => 'services', 'data' => ['heading' => $this->copy($f, 'services_heading', 'Our photo booths'), 'items' => $this->serviceItems($f, array_slice($f['services'], 0, 6))]];
        }

        if ($f['packages'] !== []) {
            $sections[] = ['type' => 'services', 'data' => ['heading' => $this->copy($f, 'packages_heading', 'Packages'), 'items' => $this->packageItems($f, array_slice($f['packages'], 0, self::HOME_PACKAGES))]];
        } elseif ($f['pricing'] === 'custom_quote' || $f['services'] !== []) {
            $sections[] = $this->quoteSection($f);
        }

        if ($f['events'] !== []) {
            $sections[] = ['type' => 'services', 'data' => ['heading' => $this->copy($f, 'events_heading', 'Events we cover'), 'items' => array_map(
                // An event type that has its own page links to it by its stable id (the renderer finds the page by identity).
                fn (BusinessService $e) => array_filter(['name' => Str::limit($e->name, 120, ''), 'description' => $this->prose($e->description), 'service_uid' => in_array($e->uid, $f['event_page_uids'] ?? [], true) ? $e->uid : null]),
                array_slice($f['events'], 0, 12)
            )]];
        }

        if (count($f['gallery']) >= self::HOME_GALLERY_MIN) {
            $sections[] = ['type' => 'gallery', 'data' => ['heading' => $this->copy($f, 'gallery_heading', 'Photos'), 'items' => array_map(fn (string $uid) => ['image' => $uid], array_slice($f['gallery'], 0, self::HOME_GALLERY))]];
        }

        if ($f['backdrops'] !== []) {
            $sections[] = ['type' => 'backdrops', 'data' => ['heading' => 'Backdrops', 'items' => array_slice($f['backdrops'], 0, self::HOME_BACKDROPS)]];
        }

        $sections[] = $this->process($f);

        if ($f['advantages'] !== []) {
            $sections[] = ['type' => 'services', 'data' => ['heading' => $this->copy($f, 'features_heading', 'Why choose ' . Str::limit($f['name'], 80, '')), 'items' => $this->advantageItems(array_slice($f['advantages'], 0, 12))]];
        }

        // "Hey, I'm …": only when the owner gave a first name AND has a story to tell; nothing is invented.
        $founderName = trim((string) ($f['copy']['founder_name'] ?? ''));
        if ($founderName !== '' && trim((string) $f['about']) !== '') {
            $sections[] = ['type' => 'image_text', 'data' => [
                'heading' => Str::limit('Hey, I\'m ' . $founderName . '!', 120, ''),
                'body' => Str::limit((string) $f['about'], 3000, ''),
                'image' => null,
                'image_position' => 'right',
            ]];
        }

        if ($f['testimonials'] !== []) {
            $sections[] = ['type' => 'testimonials', 'data' => array_filter([
                'heading' => $this->copy($f, 'reviews_heading', 'What customers say'),
                'items' => array_slice($f['testimonials'], 0, 10),
                'badge' => $this->googleBadge($f),
            ])];
        }

        $faq = array_slice($f['faq'], 0, self::HOME_FAQ);
        if ($faq !== []) {
            $sections[] = ['type' => 'faq', 'data' => ['heading' => $this->copy($f, 'faq_heading', 'Frequently asked questions'), 'items' => $faq]];
        }

        $closing = $this->closingCta($f);
        if (isset($f['copy']['closing_heading'], $closing['data'])) {
            $closing['data']['heading'] = $this->copy($f, 'closing_heading', (string) ($closing['data']['heading'] ?? ''));
        }
        $sections[] = $closing;
        $sections[] = $this->contactDetails($f['business']);

        return $sections;
    }

    /**
     * Three fixed structural references, never AI-selected or shuffled:
     *  - Kaleb: hero / story / booth / inclusions / photos / reviews / areas / FAQ / inquiry.
     *  - Booths: hero / intro / booth / features / occasions / photos / reviews / areas / FAQ / inquiry.
     *  - Greenbelt: hero / intro / occasions / differentiation / reviews / packages /
     *    corporate feature / photos / FAQ / areas / inquiry.
     *
     * Only canonical Services, Catalog items, owner-confirmed advantages,
     * reviews, service areas and uploaded photos fill the blocks. Missing
     * information removes the block instead of inventing customer claims.
     * ImageText assets are bound by the existing MediaBindingService.
     *
     * @param array<string, mixed> $f
     * @return array<int, array<string, mixed>>
     */
    private function referenceHome(array $f): array
    {
        $key = $f['template'];
        $kaleb = $key === 'photo_booth_reference_kaleb';
        $booths = $key === 'photo_booth_reference_booths';
        $greenbelt = $key === 'photo_booth_reference_greenbelt';

        $hero = $this->hero(
            $this->copy($f, 'hero_headline', $this->referenceHeroHeadline($f), 120),
            $this->copy($f, 'hero_subtitle', $this->heroSubline($f), 240),
            $this->primaryCta($f),
        );
        $hero = $this->applyHeroCopy($hero, $f);
        if ($greenbelt && $this->googleBadge($f) !== null) {
            $hero['data']['review_badge'] = $this->googleBadge($f);
        }
        $intro = trim((string) $f['about']) === '' ? null : [
            'type' => 'image_text',
            'data' => [
                'heading' => $this->copy($f, 'intro_heading', $kaleb ? 'We make every event *extraordinary!*' :
                    ($booths ? 'Photo booth rental' . ($f['city'] === null ? '' : ' in ' . $f['city']) :
                    'Looking for a photo booth rental' . ($f['city'] === null ? '?' : ' in ' . $f['city'] . '?'))),
                'body' => Str::limit((string) $f['about'], 3000, ''),
                'image' => null,
                'image_position' => $greenbelt ? 'left' : 'right',
                'ref' => 'intro',
            ] + ($booths ? [
                // Two-photo collage (second photo only when two distinct non-hero photos exist) and the business's own name as a hashtag.
                'collage' => true,
                'accent_tag' => $this->hashtag((string) $f['name']),
            ] : []),
        ];

        // Kaleb's intro is a centred dark band with ONE button; the CTA section holds an 800-character body, so a longer story is
        // shortened at a sentence boundary there (the full story stays on the About page). A first sentence longer than that keeps
        // the full-text intro instead — never a mid-sentence cut. The owner's first small icon (when they uploaded one) sits above the heading.
        if ($kaleb && $intro !== null) {
            $short = $this->sentenceExcerpt((string) $f['about'], 800);
            if ($short !== null) {
                $intro = ['type' => 'cta', 'data' => array_filter([
                    'heading' => $intro['data']['heading'],
                    'body' => $short,
                    'icon' => $f['icons'][0] ?? null,
                    'buttons' => [$this->primaryCta($f)],
                    'ref' => 'intro',
                ], fn ($v) => $v !== null)];
            }
        }

        $boothCards = $f['services'] === [] ? null : [
            'type' => 'services',
            'data' => [
                'heading' => $this->copy($f, 'services_heading', $greenbelt ? 'Our photo booths' : ($kaleb ? 'Our photo booth *experience*' : 'Our photo booth experience')),
                'role' => 'booths',
                'ref' => 'booths',
                // The Luxury Photo Booth design's own wording around the booths: small line, introduction and the label above a booth name.
                'eyebrow' => $kaleb ? $this->copy($f, 'services_eyebrow', '', 80) : null,
                'intro' => $kaleb ? $this->copy($f, 'services_intro', '', 400) : null,
                'item_label' => $kaleb ? $this->copy($f, 'booth_label', '', 40) : null,
                // Kaleb's photo-led presentation: the booth's own additional photos are shown beside its main one.
                'editorial' => $kaleb,
                'items' => $this->serviceItems($f, array_slice($f['services'], 0, 6)),
            ],
        ];
        if ($boothCards !== null) {
            $boothCards['data'] = array_filter($boothCards['data'], fn ($value) => $value !== null && $value !== '');
        }
        $featureCards = $f['advantages'] === [] ? null : [
            'type' => 'services',
            'data' => [
                'heading' => $this->copy($f, 'features_heading', $kaleb ? 'All of our packages include' :
                    ($booths ? 'Special features & add-ons' : 'What makes our service special')),
                'role' => 'advantages',
                'ref' => 'features',
                'items' => $this->advantageItems(array_slice($f['advantages'], 0, 12)),
            ],
        ];
        $events = $f['events'] === [] ? null : [
            'type' => 'services',
            'data' => [
                'heading' => $this->copy($f, 'events_heading', $greenbelt ? 'Rentals for every event' :
                    ($booths ? 'What type of event are you planning?' : 'Events we *cover*')),
                'role' => 'events',
                'ref' => 'events',
                'items' => array_map(
                    fn (BusinessService $e) => array_filter([
                        'name' => Str::limit($e->name, 120, ''),
                        'description' => $this->prose($e->description),
                        // Always the event's own record: its photo (when the owner added one) is attached by the media binder;
                        // a LINK is added only for events that have their own page.
                        'service_uid' => $e->uid,
                    ]),
                    array_slice($f['events'], 0, 12),
                ),
            ],
        ];
        $packages = $f['packages'] === [] ? null : [
            'type' => 'services',
            'data' => [
                'heading' => $this->copy($f, 'packages_heading', $greenbelt ? 'Our packages for your next event' : 'Packages'),
                'ref' => 'packages',
                'items' => $this->packageItems($f, array_slice($f['packages'], 0, self::HOME_PACKAGES)),
            ],
        ];
        $gallery = count($f['gallery']) < self::HOME_GALLERY_MIN ? null : [
            'type' => 'gallery',
            'data' => [
                'heading' => $this->copy($f, 'gallery_heading', $greenbelt ? 'Photo booth event gallery' : ($kaleb ? 'See some of our favorite *events*' : 'See some of our favorite events')),
                'ref' => 'gallery',
                'items' => array_map(fn (string $uid) => ['image' => $uid], array_slice($f['gallery'], 0, self::HOME_GALLERY)),
            ],
        ];
        $reviews = $f['testimonials'] === [] ? null : [
            'type' => 'testimonials',
            'data' => array_filter([
                'heading' => $this->copy($f, 'reviews_heading', $kaleb ? '*Reviews*' : 'Reviews'),
                'items' => array_slice($f['testimonials'], 0, 10),
                // The Google rating badge is shown ONLY when the owner typed the real rating and count; never inferred.
                'badge' => $this->googleBadge($f),
                'ref' => 'reviews',
            ]),
        ];
        $places = $f['areas'] === [] ? null : [
            'type' => 'text',
            'data' => [
                'heading' => $this->copy($f, 'areas_heading', $kaleb ? 'Areas we *serve*' : 'Areas we serve'),
                'ref' => 'areas',
                'body' => 'We serve events in ' . $this->joinList(array_slice($f['areas'], 0, 12)) . '.',
            ],
        ];
        $faq = $f['faq'] === [] ? null : [
            'type' => 'faq',
            'data' => ['heading' => $this->copy($f, 'faq_heading', $kaleb ? 'FAQs' : 'Frequently asked questions'), 'items' => array_slice($f['faq'], 0, self::HOME_FAQ), 'ref' => 'faq'],
        ];

        // Luxury Photo Booth: the home page's feature rows are the owner's non-"backdrop" entries (setups, extras, examples) when there are any;
        // the Backdrops page shows the entries categorised as backdrops. Without that split every entry is both (the original behaviour).
        $rowSource = $f['backdrops'];
        if ($kaleb && collect($rowSource)->contains(fn ($b) => ($b['category'] ?? '') !== 'backdrop' && ($b['category'] ?? '') !== '')) {
            $rowSource = array_values(array_filter($rowSource, fn ($b) => ($b['category'] ?? '') !== 'backdrop'));
        }
        $backdropRows = $rowSource === [] ? null : [
            'type' => 'backdrops',
            'data' => ['heading' => $kaleb ? $this->copy($f, 'features_heading', 'All of our packages include') : 'Backdrops', 'items' => array_slice($rowSource, 0, self::HOME_BACKDROPS), 'ref' => 'feature-rows'],
        ];
        $different = ['type' => 'services', 'data' => ['heading' => 'What makes us different', 'ref' => 'different', 'items' => array_map(
            fn (array $item) => $item,
            $this->process($f)['data']['items'],
        )]];
        $addons = $f['addons'] === [] ? null : ['type' => 'services', 'data' => [
            'heading' => $greenbelt ? 'Premium add-ons' . ($f['city'] === null ? '' : ' in ' . $f['city']) : 'Special features & add-ons',
            'ref' => 'addons',
            // `catalog_item_uid`: name and price are resolved live from Packages & Products at preview/publish time (a changed price
            // follows, an archived add-on disappears), exactly like package cards; the label here is only the draft-time value.
            'items' => array_map(fn ($item) => array_filter([
                'catalog_item_uid' => $item->uid,
                'name' => Str::limit($item->name, 120, ''),
                'description' => $this->prose($item->description),
                'price_label' => $item->price_minor !== null && $item->currency_code ? Str::limit(CatalogMoney::format($item->price_minor, $item->currency_code), 40, '') : null,
            ]), array_slice($f['addons'], 0, 12)),
        ]];
        $founderName = trim((string) ($f['copy']['founder_name'] ?? ''));
        $founder = $founderName === '' || trim((string) $f['about']) === '' ? null : ['type' => 'image_text', 'data' => [
            'heading' => Str::limit('Hey, I\'m ' . $founderName . '!', 120, ''),
            'body' => Str::limit((string) $f['about'], 3000, ''),
            'image' => null,
            'image_position' => 'right',
            'ref' => 'founder',
        ]];
        $venues = $f['venues'] === [] ? null : ['type' => 'services', 'data' => [
            'heading' => 'Venues we\'ve worked with' . ($f['city'] === null ? '' : ' in ' . $f['city']),
            'ref' => 'venues',
            'items' => array_map(fn (array $v) => array_filter(['name' => $v['name'], 'description' => $v['place'] !== '' ? $v['place'] : null]), $f['venues']),
        ]];
        $quote = ['type' => 'cta', 'data' => [
            'heading' => $kaleb ? 'Check availability for your event date!' : 'Check availability & get a quote',
            'body' => $kaleb ? 'Don\'t miss out on our most popular dates — check availability and secure your spot!' : 'Already have a date in mind? Send it over and we\'ll follow up to confirm.',
            'buttons' => [$this->primaryCta($f)],
            'ref' => 'quote',
        ]];

        // Greenbelt's corporate-feature panel is shown ONLY if the owner has
        // explicitly supplied a corporate event service description.
        $corporate = $greenbelt ? collect($f['events'])
            ->first(fn (BusinessService $event) => str_contains(mb_strtolower($event->name), 'corporate')
                && trim((string) $event->description) !== '') : null;
        $corporatePanel = $corporate === null ? null : [
            'type' => 'image_text',
            'data' => [
                'heading' => 'Corporate events and brand activations',
                'body' => Str::limit((string) $corporate->description, 3000, ''),
                'image' => null,
                'image_position' => 'right',
            ],
        ];

        // Kaleb's awards/recognition strip: ONLY the owner's own approved badge images; none uploaded -> no strip at all.
        $badgeLinks = $this->badgeLinks($f);
        $badges = $kaleb && $f['badges'] !== [] ? ['type' => 'gallery', 'data' => [
            'items' => array_map(fn (string $uid, int $i) => array_filter(['image' => $uid, 'link_url' => $badgeLinks[$i] ?? null]), array_slice($f['badges'], 0, 8), array_keys(array_slice($f['badges'], 0, 8))),
            'ref' => 'badges',
        ]] : null;

        // Greenbelt's event-category ticker: the owner's real event types (two or more), never invented offerings.
        $eventNames = array_values(array_filter(array_map(fn (BusinessService $e) => Str::limit(trim($e->name), 70, ''), array_slice($f['events'], 0, 12))));
        $marquee = $greenbelt && count($eventNames) >= 2 ? ['type' => 'trust_strip', 'data' => ['facts' => $eventNames, 'ref' => 'marquee']] : null;

        // Greenbelt's "popular dates" strip: the owner's own announcement text beside one inquiry button (nothing invented).
        $strip = $greenbelt && ($f['announcement'] ?? '') !== '' ? ['type' => 'cta', 'data' => [
            'heading' => Str::limit((string) $f['announcement'], 120, ''),
            'body' => null,
            'buttons' => [$this->primaryCta($f)],
            'ref' => 'strip',
        ]] : null;

        // ---- Luxury Photo Booth (Kaleb) homepage below the booths: availability band, feature rows, reviews intro, link lists, FAQ, closing band ----
        $availability = null;
        $closingBand = null;
        if ($kaleb) {
            $stripPhotos = array_slice(array_values(array_filter((array) $f['gallery'], fn ($uid) => $uid !== ($f['cover_uid'] ?? null))), 0, 4);
            $availability = ['type' => 'cta', 'data' => array_filter([
                'heading' => $this->copy($f, 'availability_heading', 'Check availability for your event date!'),
                'body' => $this->copy($f, 'availability_body', '', 300),
                'icon' => $f['icons'][1] ?? null,
                'strip_images' => $stripPhotos,
                'buttons' => [$this->primaryCta($f)],
                'ref' => 'availability',
            ], fn ($v) => $v !== null && $v !== [] && $v !== '')];

            $closingBand = ['type' => 'cta', 'data' => array_filter([
                'heading' => $this->copy($f, 'closing_heading', 'Ready to book ' . $f['name'] . '?'),
                'eyebrow' => $this->copy($f, 'closing_eyebrow', '', 80),
                'note' => $this->copy($f, 'closing_note', '', 60),
                'image' => $f['closing_background'] ?? null,
                'buttons' => [$this->primaryCta($f)],
                'ref' => 'closing',
            ], fn ($v) => $v !== null && $v !== [] && $v !== '')];

            if ($reviews !== null) {
                // The owner's third small image (their review-site rating graphic) sits beside the cards; nothing is fetched or inferred.
                $reviews['data'] = array_filter($reviews['data'] + ['intro' => $this->copy($f, 'reviews_intro', '', 300), 'badge_image' => $f['icons'][2] ?? null], fn ($v) => $v !== null && $v !== '');
            }
            if ($events !== null) {
                $events['data']['link_list'] = true;
                if (($marker = $this->copy($f, 'events_link_marker', '', 8)) !== '') {
                    $events['data']['items'] = array_map(fn (array $item) => ['name' => Str::limit($marker . ' ' . $item['name'], 120, '')] + $item, $events['data']['items']);
                }
            }
            if ($f['areas'] !== []) {
                $suffix = $this->copy($f, 'area_link_suffix', '', 60);
                $places = ['type' => 'services', 'data' => array_filter([
                    'heading' => $this->copy($f, 'areas_heading', 'Areas we *serve*'),
                    'ref' => 'areas',
                    'link_list' => true,
                    // The binder replaces these with the places that have pages of their own (and links), keeping the owner's wording.
                    'fill_areas' => true,
                    'name_suffix' => $suffix,
                    'button_label' => $this->copy($f, 'areas_button', '', 40),
                    'items' => array_map(fn (string $area) => ['name' => Str::limit(trim(Str::before($area, ',')) . ($suffix !== '' ? ' ' . $suffix : ''), 120, ''), 'place' => $area], array_slice($f['areas'], 0, 12)),
                ], fn ($v) => $v !== null && $v !== '')];
            }
            if ($faq !== null) {
                $faq['data']['open_first'] = true;
            }
            if ($backdropRows !== null) {
                $links = $this->featureLinks($f);
                $backdropRows['data']['items'] = array_map(function (array $item) use ($links) {
                    return $item + ($links[mb_strtolower(trim((string) $item['name']))] ?? []);
                }, $backdropRows['data']['items']);
            }
        }

        // Section order follows each reference homepage as captured (see docs/acceptance/.../VISUAL-COMPARISON-REPORT.md).
        $sections = match (true) {
            $kaleb => [$hero, $badges, $intro, $boothCards, $availability, $backdropRows, $reviews, $events, $places, $faq],
            $booths => [$hero, $intro, $addons, $boothCards, $backdropRows, $different, $events, $founder, $quote, $reviews, $places, $faq],
            default => [$hero, $intro, $strip, $events, $marquee, $reviews, $packages, $corporatePanel, $addons, $gallery, $different, $founder, $faq, $places, $venues],
        };

        $closing = $closingBand ?? $this->closingCta($f);
        if ($closingBand === null && isset($f['copy']['closing_heading'], $closing['data'])) {
            $closing['data']['heading'] = $this->copy($f, 'closing_heading', (string) ($closing['data']['heading'] ?? ''));
        }
        $sections[] = $closing;
        $sections[] = $this->contactDetails($f['business']);

        return array_values(array_filter($sections));
    }

    /**
     * An owner-supplied reference-design text (questionnaire answer `$key`), else the design's deterministic default.
     * Trimmed and length-bounded; a blank answer never overrides the default.
     *
     * @param array<string, mixed> $f
     */
    private function copy(array $f, string $key, string $default, int $max = 120): string
    {
        $value = trim((string) ($f['copy'][$key] ?? ''));

        return Str::limit($value !== '' ? $value : $default, $max, '');
    }

    /**
     * The owner's optional hero tagline and focal point (questionnaire `hero_eyebrow`, `hero_focus`), for every Photo Booth design.
     *
     * @param array<string, mixed> $hero
     * @param array<string, mixed> $f
     * @return array<string, mixed>
     */
    private function applyHeroCopy(array $hero, array $f): array
    {
        if (($f['copy']['hero_eyebrow'] ?? '') !== '') {
            $hero['data']['eyebrow'] = Str::limit((string) $f['copy']['hero_eyebrow'], 80, '');
        }
        if (in_array($f['copy']['hero_focus'] ?? null, ['center', 'top', 'bottom', 'left', 'right'], true)) {
            $hero['data']['image_focus'] = $f['copy']['hero_focus'];
        }

        return $hero;
    }

    /** Whole sentences of `$text` that fit `$max` characters; null when even the first sentence does not fit. */
    private function sentenceExcerpt(string $text, int $max): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        $out = '';
        foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [] as $sentence) {
            $next = $out === '' ? $sentence : $out . ' ' . $sentence;
            if (mb_strlen($next) > $max) {
                break;
            }
            $out = $next;
        }

        return $out === '' ? null : $out;
    }

    /**
     * The owner's optional https address for each award / press logo, one per line, written "position | https://address" (a bare address links the next logo).
     *
     * @param  array<string, mixed>  $f
     * @return array<int, string>
     */
    private function badgeLinks(array $f): array
    {
        $links = [];
        $next = 0;

        foreach (preg_split('/\R/u', (string) ($f['copy']['badge_links'] ?? '')) ?: [] as $line) {
            $line = trim($line);

            if (preg_match('/^(\d{1,2})\s*[|:]\s*(\S+)$/u', $line, $m) === 1) {
                $position = ((int) $m[1]) - 1;
                $url = \App\Library\Website\Design\WebsiteLegalLinks::clean($m[2]);
            } else {
                $position = $next;
                $url = \App\Library\Website\Design\WebsiteLegalLinks::clean($line);
            }

            if ($url !== null && $position >= 0) {
                $links[$position] = $url;
                $next = $position + 1;
            }
        }

        return $links;
    }

    /**
     * The owner's optional links on the feature rows ("Row name | Link text | gallery|backdrops|availability [| button]"), keyed by lower-cased row name.
     *
     * @param array<string, mixed> $f
     * @return array<string, array<string, string>>
     */
    private function featureLinks(array $f): array
    {
        $out = [];
        foreach (preg_split('/\R/u', (string) ($f['copy']['feature_links'] ?? '')) ?: [] as $line) {
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) < 3 || $parts[0] === '' || $parts[1] === '' || ! in_array(mb_strtolower($parts[2]), ['gallery', 'backdrops', 'availability'], true)) {
                continue;
            }
            $out[mb_strtolower($parts[0])] = array_filter([
                'link_label' => Str::limit($parts[1], 40, ''),
                'link_to' => mb_strtolower($parts[2]),
                'link_style' => mb_strtolower($parts[3] ?? '') === 'button' ? 'button' : 'link',
            ]);
        }

        return $out;
    }

    /** "#" + the business name reduced to letters and digits, upper-cased (derived from the canonical name, never invented). */
    private function hashtag(string $name): ?string
    {
        $tag = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $name));

        return $tag === '' ? null : '#' . Str::limit($tag, 40, '');
    }

    /** @param array<string, mixed> $f */
    private function googleBadge(array $f): ?array
    {
        $rating = trim((string) ($f['copy']['google_rating'] ?? ''));
        $count = trim((string) ($f['copy']['google_review_count'] ?? ''));

        // Both must be real and positive (the section validator requires a count of at least 1): anything else simply omits the
        // optional badge and never fails generation.
        return preg_match('/^[1-5](\.\d)?$/', $rating) === 1 && preg_match('/^\d{1,5}$/', $count) === 1 && (int) $count >= 1
            ? ['rating' => $rating, 'count' => (int) $count, 'source' => 'Google']
            : null;
    }

    /** Exact reference family headline structure from genuine business facts. */
    private function referenceHeroHeadline(array $f): string
    {
        $city = $f['city'];
        $isLuxury = collect($f['services'])->contains(
            fn (BusinessService $service) => str_contains(mb_strtolower((string) $service->description), 'luxury')
        );
        $offersWeddings = collect($f['events'])->contains(
            fn (BusinessService $event) => str_contains(mb_strtolower($event->name), 'wedding')
        );

        return match ($f['template']) {
            'photo_booth_reference_booths' => ($isLuxury ? 'Luxury photo booth rental' : 'Photo booth rental')
                . ($city === null ? ' for your event' : ' in ' . $city),
            'photo_booth_reference_greenbelt' => ($isLuxury ? 'Luxury photo booth rentals' : 'Photo booth rentals')
                . ($city === null ? ' for your event' : ' in ' . $city),
            default => ($isLuxury ? 'Luxury photo booth rentals' : 'Photo booth rentals')
                . ($offersWeddings ? ' for weddings and events' : ' for your event')
                . ($city === null ? '' : ' in ' . $city),
        };
    }

    /** @param array<string, mixed> $f */
    private function isReferenceTemplate(array $f): bool
    {
        return in_array($f['template'], [
            'photo_booth_reference_kaleb',
            'photo_booth_reference_booths',
            'photo_booth_reference_greenbelt',
        ], true);
    }

    /** @param array<string, mixed> $f */
    private function servicesOverview(array $f): array
    {
        return array_filter([
            $this->hero('Our photo booths', 'Every experience we offer, and what makes each one different.', $this->primaryCta($f)),
            $f['services'] === [] ? null : ['type' => 'services', 'data' => ['heading' => 'Photo booth experiences', 'items' => $this->serviceItems($f, array_slice($f['services'], 0, 12))]],
            $this->closingCta($f),
            $this->contactDetails($f['business']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $page
     */
    private function serviceDetail(array $f, array $page): array
    {
        $uid = (string) ($page['entity']['service_uid'] ?? '');
        $service = collect($f['services'])->first(fn (BusinessService $s) => $s->uid === $uid);
        $name = (string) ($page['title'] ?? $service?->name ?? 'Photo booth');
        $prose = $service !== null ? $this->prose($service->description) : null;
        $features = $service !== null ? \App\Library\Catalog\CatalogFeatureList::split($service->description)[1] : [];

        $body = $prose ?? ($name . ' is one of the photo booth experiences ' . $f['name'] . ' offers' . ($f['city'] !== null ? ' in ' . $f['city'] : '') . '.');
        if ($features !== []) {
            $body .= "\n\nIncluded: " . implode(', ', $features) . '.';
        }

        // The page's main heading names the booth and, once, where it is offered; the brand sits in the subheading.
        $heading = $f['city'] !== null && stripos($name, (string) $f['city']) === false ? $name . ' in ' . $f['city'] : $name;
        $sections = [$this->hero($heading, $f['name'] . ($f['city'] !== null ? ' · ' . $f['city'] : ''), $this->primaryCta($f))];

        // The picture beside the copy is this service's OWN photo (bound by id after the pages are written);
        // a service with no photo simply has no picture here — never another booth's.
        $sections[] = ['type' => 'image_text', 'data' => ['heading' => 'About the ' . Str::limit($name, 80, ''), 'body' => Str::limit($body, 3000, ''), 'image' => null, 'image_position' => 'right', 'service_uid' => $uid]];
        $sections[] = $this->closingCta($f);
        $sections[] = $this->contactDetails($f['business']);

        return $sections;
    }

    /**
     * An event-type page ("Wedding photo booth rental in Spokane"): the owner's own description of that event type, the booths
     * they offer (linked to their pages), any of their own FAQ answers and customer quotes that actually mention the event, and
     * the way on to packages and the quote. Nothing about the event is written for them: no venues, past events, reviews, prices
     * or guarantees. The page exists only because EventPageUsefulness found the owner's own words to put on it.
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $page
     */
    private function eventDetail(array $f, array $page): array
    {
        $uid = (string) ($page['entity']['service_uid'] ?? '');
        $event = collect($f['events'])->first(fn (BusinessService $e) => $e->uid === $uid);
        $name = (string) ($page['title'] ?? $event?->name ?? 'Events');
        $label = EventPageUsefulness::label($name) ?? $name;
        $in = $f['city'] !== null ? ' in ' . $f['city'] : '';
        $words = EventPageUsefulness::words($name);
        $mentions = fn (string $text) => array_intersect($words, \App\Library\Website\Seo\WebsitePageIntentClassifier::tokens($text, false)) !== [];

        [$prose, $features] = $event !== null ? \App\Library\Catalog\CatalogFeatureList::split($event->description) : [null, []];
        $body = trim((string) $prose);
        if ($features !== []) {
            $body .= "\n\n" . 'Included: ' . implode(', ', $features) . '.';
        }
        $heading = 'Photo booths for ' . mb_strtolower($name);

        // The owner's own photo of this event type, when they gave one, sits beside the copy; otherwise the copy stands alone
        // (an empty photo slot would be removed along with its text).
        $copy = $event !== null && $event->coverImage() !== null
            ? ['type' => 'image_text', 'data' => ['heading' => Str::limit($heading, 120, ''), 'body' => Str::limit($body, 3000, ''), 'image' => null, 'image_position' => 'right', 'service_uid' => $uid]]
            : ['type' => 'text', 'data' => ['heading' => Str::limit($heading, 120, ''), 'body' => Str::limit($body, 3000, '')]];

        $booths = array_map(fn (BusinessService $s) => ['name' => Str::limit($s->name, 120, ''), 'service_uid' => $s->uid], array_slice($f['services'], 0, 4));

        // Only the owner's own answers and quotes that talk about this event; a generic default is not shown as if it were about it.
        $faq = array_values(array_filter((array) $f['customer_faq'], fn ($item) => $mentions((string) ($item['question'] ?? '') . ' ' . (string) ($item['answer'] ?? ''))));
        $quotes = array_values(array_filter((array) $f['testimonials'], fn ($item) => $mentions((string) ($item['quote'] ?? ''))));

        $cta = ['type' => 'cta', 'data' => [
            'heading' => Str::limit('Planning ' . (preg_match('/^[aeiou]/i', $label) ? 'an ' : 'a ') . mb_strtolower($label) . ' event? Check your date', 120, ''),
            'body' => 'Tell us about your event and we\'ll help you choose the right booth.',
            'buttons' => array_values(array_filter([$this->primaryCta($f), $f['packages_slug'] !== null ? ['label' => 'See packages', 'url' => '/' . $f['packages_slug']] : null])),
        ]];

        return array_filter([
            $this->hero($label . ' photo booth rental' . $in, $f['name'] . ($f['city'] !== null ? ' · ' . $f['city'] : ''), $this->primaryCta($f)),
            $copy,
            $booths === [] ? null : ['type' => 'services', 'data' => ['heading' => Str::limit('Booths for ' . mb_strtolower($name), 120, ''), 'items' => $booths]],
            $quotes === [] ? null : ['type' => 'testimonials', 'data' => ['heading' => 'What customers say', 'items' => array_slice($quotes, 0, 3)]],
            $faq === [] ? null : ['type' => 'faq', 'data' => ['heading' => Str::limit('Questions about ' . mb_strtolower($name), 120, ''), 'items' => array_slice($faq, 0, 6)]],
            $cta,
            $this->contactDetails($f['business']),
        ]);
    }

    /** @param array<string, mixed> $f */
    private function packagesPage(array $f): array
    {
        return array_filter([
            $this->hero('Packages', $f['pricing'] === 'starting_from' ? 'Prices start from the amounts shown — your final quote depends on your event.' : 'Choose the package that fits your event.', $this->primaryCta($f)),
            $f['packages'] === [] ? $this->quoteSection($f) : ['type' => 'services', 'data' => ['heading' => 'Packages', 'items' => $this->packageItems($f, array_slice($f['packages'], 0, 12))]],
            $f['addons'] === [] ? null : ['type' => 'services', 'data' => ['heading' => 'Add-ons', 'items' => array_map(
                fn ($a) => array_filter(['catalog_item_uid' => $a->uid, 'name' => Str::limit($a->name, 120, ''), 'description' => $this->prose($a->description), 'price_label' => $a->price_minor !== null && $a->currency_code ? Str::limit(CatalogMoney::format($a->price_minor, $a->currency_code), 40, '') : null]),
                array_slice($f['addons'], 0, 12)
            )]],
            $this->closingCta($f),
            $this->contactDetails($f['business']),
        ]);
    }

    /** @param array<string, mixed> $f */
    private function about(array $f): array
    {
        $text = Str::limit($f['about'], 1000, '');

        return array_filter([
            $this->hero('About ' . $f['name'], null),
            ['type' => 'text', 'data' => ['heading' => 'Our story', 'body' => $text]],
            $f['advantages'] === [] ? null : ['type' => 'services', 'data' => ['heading' => 'What you can expect', 'items' => $this->advantageItems(array_slice($f['advantages'], 0, 12))]],
            $f['testimonials'] === [] ? null : ['type' => 'testimonials', 'data' => ['heading' => 'What customers say', 'items' => array_slice($f['testimonials'], 0, 10)]],
            $this->contactDetails($f['business']),
        ]);
    }

    /** @param array<string, mixed> $f */
    private function faqPage(array $f): array
    {
        $sections = [$this->hero('Frequently asked questions', 'Quick answers about booking ' . $f['name'] . '.')];

        // The owner's own questions are appended verbatim by the media binding; defaults are only needed when they
        // wrote none (a FAQ page is never left with nothing on it).
        if ($f['customer_faq'] === []) {
            $sections[] = ['type' => 'faq', 'data' => ['heading' => 'Frequently asked questions', 'items' => $f['faq']]];
        }

        $sections[] = $this->contactDetails($f['business']);

        return $sections;
    }

    /**
     * A place page says only what the owner confirmed about THAT place: the saved location's own service cities and radius, or
     * the local details they gave (venues they have worked at, how serving it really works, event photos from there). Nothing
     * is added to make it longer, and the booths are listed by name (linking to their own pages) so the page repeats no
     * paragraph that appears on another page.
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $page
     */
    private function location(array $f, array $page): array
    {
        $entity = is_array($page['entity'] ?? null) ? $page['entity'] : [];
        $place = $this->placeOf($f, $page) ?? (string) ($page['title'] ?? $f['city'] ?? '');
        $region = trim((string) ($entity['region'] ?? ''));
        $local = (array) ($entity['local_facts'] ?? []);
        $paragraphs = [$f['name'] . ' brings its photo booths to events in ' . $place . ($region !== '' ? ', ' . $region : '') . '.'];

        $covered = array_values(array_filter(array_map(fn ($city) => trim((string) Str::before((string) $city, ',')), (array) ($entity['service_area_cities'] ?? []))));
        if ($covered !== []) {
            $paragraphs[] = 'From ' . $place . ' we also serve ' . $this->joinList(array_slice($covered, 0, 8)) . '.';
        }

        if (! empty($entity['service_radius_km'])) {
            $paragraphs[] = 'We serve events within about ' . (int) $entity['service_radius_km'] . ' km of ' . $place . '.';
        }

        if (! empty($local['venues'])) {
            $paragraphs[] = 'Venues in or near ' . $place . ' we have worked at: ' . implode('; ', (array) $local['venues']) . '.';
        }

        if (! empty($local['logistics'])) {
            $paragraphs[] = (string) $local['logistics'];
        }

        $photos = array_values(array_intersect((array) ($local['photos'] ?? []), $f['gallery']));
        $booths = array_map(fn (BusinessService $s) => ['name' => Str::limit($s->name, 120, ''), 'service_uid' => $s->uid], array_slice($f['services'], 0, 4));

        return array_filter([
            $this->hero('Photo booth rental in ' . $place, $f['name'] . ($f['city'] !== null && $f['city'] !== $place ? ' · based in ' . $f['city'] : ''), $this->primaryCta($f)),
            ['type' => 'text', 'data' => ['heading' => 'Photo booths for events in ' . $place, 'body' => implode("\n\n", $paragraphs)]],
            $booths === [] ? null : ['type' => 'services', 'data' => ['heading' => 'Booths available in ' . $place, 'items' => $booths]],
            $photos === [] ? null : ['type' => 'gallery', 'data' => ['heading' => 'Events in ' . $place, 'items' => array_map(fn (string $uid) => ['image' => $uid], array_slice($photos, 0, 6))]],
            $this->contactDetails($f['business']),
        ]);
    }

    /** "A", "A and B", "A, B and C". */
    private function joinList(array $items): string
    {
        $items = array_values($items);
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items) . ' and ' . $last;
    }

    // --------------------------------------------------------------- sections

    /**
     * @param  ?array{label: string, url: string}  $primary
     * @param  ?array{label: string, url: string}  $secondary
     * @return array<string, mixed>
     */
    private function hero(string $heading, ?string $subheading, ?array $primary = null, ?array $secondary = null): array
    {
        $data = ['heading' => Str::limit($heading, 120, '')];

        // Reference designs: the owner's announcement-bar text travels with every page's hero so the header of a PUBLISHED page
        // reads the same revision as its content (never a live draft value).
        if ($this->announcement !== '') {
            $data['announcement'] = Str::limit($this->announcement, 160, '');
        }

        if ($subheading !== null && trim($subheading) !== '') {
            $data['subheading'] = Str::limit($subheading, 240, '');
        }

        if ($primary !== null) {
            $data['primary_cta'] = $primary;
        }

        if ($secondary !== null) {
            $data['secondary_cta'] = $secondary;
        }

        return ['type' => 'hero', 'data' => $data];
    }

    /**
     * The owner's confirmed advantages. The wizard's standard choices carry a one-line plain restatement so a card is
     * never a bare title; a custom advantage is shown exactly as written.
     *
     * @param  array<int, string>  $advantages
     * @return array<int, array<string, string>>
     */
    private function advantageItems(array $advantages): array
    {
        $describe = [
            'custom print designs' => 'Prints designed around your event, so every strip is a keepsake.',
            'digital photo sharing' => 'Guests get their photos on their phones right away.',
            'professional attendant' => 'A friendly attendant runs the booth and helps your guests.',
            'custom backdrops' => 'Backdrops chosen or made to match your event.',
            'unlimited sessions' => 'Guests can go back as often as they like during your booking.',
            'premium equipment' => 'Quality cameras and lighting for photos that look great.',
            'setup and teardown handled for you' => 'We set up before your event and pack down after.',
            'props included' => 'A box of fun props is part of every booking.',
        ];

        return array_map(function (string $a) use ($describe) {
            $item = ['name' => Str::limit($a, 120, '')];
            $text = $describe[Str::lower(trim($a))] ?? null;

            return $text === null ? $item : $item + ['description' => $text];
        }, $advantages);
    }

    /** @param array<string, mixed> $f */
    private function process(array $f): array
    {
        $steps = match ($f['cta']) {
            'call' => [
                ['Call us', 'Tell us about your event: the date, the place and the kind of celebration.'],
                ['Choose your booth', 'Together we choose the booth that fits.'],
                ['Enjoy the booth', 'We bring the booth and your guests enjoy it.'],
            ],
            'book_now' => [
                ['Pick your booth and date', 'Choose the booth and the date you\'d like.'],
                ['Send your request', 'Share a few details about your event.'],
                ['Enjoy the booth', 'We bring the booth and your guests enjoy it.'],
            ],
            default => [
                ['Tell us about your event', 'The date, the place and the kind of celebration.'],
                ['Get your quote', 'We\'ll follow up with a quote for the booth that fits.'],
                ['Enjoy the booth', 'We bring the booth and your guests enjoy it.'],
            ],
        };

        return ['type' => 'services', 'data' => ['heading' => 'How booking works', 'items' => array_map(
            fn (array $step, int $i) => ['name' => ($i + 1) . '. ' . $step[0], 'description' => $step[1]],
            $steps,
            array_keys($steps),
        )]];
    }

    /**
     * Quote-only pricing (or no packages yet): a plain statement of how pricing works — never an invented price or a
     * made-up package.
     *
     * @param  array<string, mixed>  $f
     */
    private function quoteSection(array $f): array
    {
        return ['type' => 'text', 'data' => [
            'heading' => 'Custom quotes',
            'body' => 'Every event is different, so we quote each one individually. Tell us about your event — the date, the place and the kind of celebration — and we\'ll put a quote together for you.',
        ]];
    }

    /** @param array<string, mixed> $f */
    private function closingCta(array $f): array
    {
        $primary = $this->primaryCta($f);

        return ['type' => 'cta', 'data' => [
            'heading' => Str::limit('Ready to book ' . $f['name'] . '?', 120, ''),
            'body' => 'Tell us about your event and we\'ll help you choose the right booth.',
            'buttons' => [$primary],
        ]];
    }

    private function contactDetails(Business $business): array
    {
        $location = $business->primaryLocation()->first();
        $showAddress = $location !== null && $location->isActive() && $location->public_address;

        return ['type' => 'contact_details', 'data' => [
            'show_phone' => trim((string) $business->phone) !== '',
            'show_email' => trim((string) $business->email) !== '',
            'show_address' => (bool) $showAddress,
        ] + $this->footerCopy];
    }

    /**
     * The action visitors take: every page's button leads to something real — the contact page and its form, or the
     * owner's own phone number. (The site-wide resolver still falls back if a page is not on the site.)
     *
     * @param  array<string, mixed>  $f
     * @return array{label: string, url: string}
     */
    private function primaryCta(array $f): array
    {
        $phone = preg_replace('/[^+0-9]/', '', (string) $f['business']->phone);

        if ($f['cta'] === 'call' && $phone !== '') {
            return ['label' => 'Call now', 'url' => 'tel:' . $phone];
        }

        // These reference templates are inquiry-first. The button can say
        // "Check Availability" ONLY when the installed Forms-module lead form
        // really has a live, same-business Website deployment.
        if ($this->isReferenceTemplate($f)) {
            return ['label' => ! empty($f['lead_form_ready']) ? 'Check Availability' : 'Contact us', 'url' => '/photo-booth-contact'];
        }

        return ['label' => $f['cta'] === 'book_now' ? 'Book now' : 'Request a quote', 'url' => '/photo-booth-contact'];
    }

    // -------------------------------------------------------------- item lists

    /**
     * @param  array<string, mixed>  $f
     * @param  array<int, BusinessService>  $services
     * @return array<int, array<string, mixed>>
     */
    private function serviceItems(array $f, array $services): array
    {
        return array_map(function (BusinessService $service) use ($f) {
            $price = null;

            // Only a price the owner entered, and only when they chose to show "starting from" prices.
            if ($f['pricing'] === 'starting_from' && $service->starting_price !== null && $service->currency_code) {
                $price = Str::limit('From ' . strtoupper($service->currency_code) . ' ' . $service->starting_price, 40, '');
            }

            return array_filter([
                'name' => Str::limit($service->name, 120, ''),
                'description' => $this->prose($service->description, true),
                'price_label' => $price,
                // The stable id the service's own photo is attached by (MediaBindingService::mirrorServiceImages()).
                'service_uid' => $service->uid,
            ], fn ($v) => $v !== null && $v !== '');
        }, $services);
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  array<int, \App\Models\CatalogItem>  $packages
     * @return array<int, array<string, mixed>>
     */
    private function packageItems(array $f, array $packages): array
    {
        return array_map(fn ($item) => array_filter([
            'catalog_item_uid' => $item->uid,
            'name' => Str::limit($item->name, 120, ''),
            'description' => $item->description ? Str::limit($item->description, 500, '') : null,
            // Resolved live from Packages & Products at render time; these only shape how a price (or its absence) reads.
            'price_prefix' => $f['pricing'] === 'starting_from' ? 'From' : null,
            'quote_label' => 'Contact for pricing',
            // The booth this package visibly pairs with (the owner's explicit choice), for the photo fallback.
            'link_service_key' => $f['package_links'][$item->uid] ?? null,
        ], fn ($v) => $v !== null && $v !== ''), $packages);
    }

    // ------------------------------------------------------------------ facts

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function facts(Business $business, Website $website, array $context): array
    {
        $tone = in_array($context['tone'] ?? null, ['playful', 'elegant', 'bold', 'warm'], true) ? $context['tone'] : 'warm';
        $cta = in_array($context['cta'] ?? null, ['quote_request', 'call', 'book_now'], true) ? $context['cta'] : 'quote_request';
        $pricing = in_array($context['pricing'] ?? null, ['fixed_packages', 'starting_from', 'custom_quote'], true) ? $context['pricing'] : null;

        $services = $this->strategy->eligibleServices($business)->all();
        $events = $this->strategy->eligibleEventTypes($business)->all();

        $catalogUids = $context['catalog_uids'] ?? null;
        $packages = $pricing === 'custom_quote' ? [] : $this->strategy->selectedCatalogItems($business, $catalogUids)
            ->filter(fn ($item) => $item->type->value === 'package')->values()->all();
        $addons = \App\Models\CatalogItem::where('business_id', $business->id)->where('type', 'product')->where('lifecycle_state', 'active')->orderBy('position')->get()->all();

        $profile = BusinessKnowledgeProfile::where('business_id', $business->id)->first();
        $confirmed = $profile === null ? [] : $this->profiles->completenessCheck($business)->presentFieldKeys;
        $advantages = $profile !== null && in_array(BusinessKnowledgeProfileFieldKey::Differentiators->value, $confirmed, true)
            ? array_values(array_filter(array_map(fn ($a) => trim((string) $a), (array) $profile->differentiators))) : [];
        $testimonials = $profile !== null && in_array(BusinessKnowledgeProfileFieldKey::Testimonials->value, $confirmed, true)
            ? array_values((array) $profile->testimonials) : [];

        $answers = (array) ($context['answers'] ?? []);
        $primaryLocation = $business->primaryLocation()->first();
        $city = trim((string) ($primaryLocation?->city ?? '')) ?: null;
        // The owner's saved service areas, as bare place names ("Santa Ana, CA" -> "Santa Ana"), base city first.
        $areas = collect(array_merge($city !== null ? [$city] : [], (array) ($primaryLocation?->service_area_cities ?? [])))
            ->map(fn ($entry) => trim((string) Str::before((string) $entry, ',')))
            ->filter()
            ->unique(fn ($place) => mb_strtolower($place))
            ->values()
            ->all();

        // Venues the owner named per service area (questionnaire "Add local details"); shown only when real.
        $venues = [];
        foreach ((array) ($answers[\App\Library\Website\Setup\ServiceAreaDetails::ANSWER_KEY] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $where = trim((string) Str::before((string) ($entry['name'] ?? ''), ','));
            foreach ((array) ($entry['venues'] ?? []) as $venue) {
                if (is_string($venue) && trim($venue) !== '') {
                    $venues[] = ['name' => Str::limit(trim($venue), 120, ''), 'place' => $where];
                }
            }
        }

        $customerFaq = (array) ($context['customer_faq'] ?? []);
        $faq = $customerFaq !== [] ? $customerFaq : array_map(fn (array $i) => ['question' => $i['question'], 'answer' => $i['answer']], $this->defaults->faq($business, $answers));

        // Award/press badge images (owner-categorised) are a strip of their own, never part of the photo gallery.
        $notBadge = fn ($query) => $query->whereNull('category_tag')->orWhereNotIn('category_tag', ['award_badge', 'section_icon', 'closing_background']);
        $gallery = $website->assets()->where('purpose', WebsiteAssetPurpose::Gallery->value)->where($notBadge)->orderBy('sort_order')->orderBy('id')->pluck('uid')->all();
        // Small line-art marks the owner uploaded for the headings of the Luxury Photo Booth bands, in upload order (never part of the gallery).
        $closingBackground = $website->assets()->where('purpose', WebsiteAssetPurpose::Gallery->value)->where('category_tag', 'closing_background')->orderBy('sort_order')->orderBy('id')->value('uid');
        $coverUid = $website->assets()->where('purpose', WebsiteAssetPurpose::Gallery->value)->where('is_cover', true)->value('uid');
        $icons = $website->assets()->where('purpose', WebsiteAssetPurpose::Gallery->value)->where('category_tag', 'section_icon')->orderBy('sort_order')->orderBy('id')->limit(3)->pluck('uid')->all();
        $badges = $website->assets()->where('purpose', WebsiteAssetPurpose::Gallery->value)->where('category_tag', 'award_badge')->orderBy('sort_order')->orderBy('id')->limit(8)->pluck('uid')->all();

        $backdrops = BusinessBackdrop::where('business_id', $business->id)->where('availability', true)->orderBy('position')->with('images')->get()
            ->map(fn (BusinessBackdrop $b) => [
                'name' => $b->name,
                'description' => $b->description,
                'availability' => true,
                'category' => (string) $b->category,
                'images' => $b->images->map(fn ($image) => ['url' => $image->url(), 'alt_text' => $image->alt_text])->all(),
            ])->filter(fn (array $item) => $item['images'] !== [])->values()->all();

        $name = trim((string) $business->name);
        $about = trim((string) ($context['about'] ?? '')) ?: $this->defaults->about($business, $answers + ['brand_personality' => $tone, 'primary_cta' => $cta, 'pricing_strategy' => $pricing]);

        return [
            'business' => $business,
            'name' => $name,
            'city' => $city,
            'areas' => $areas,
            'template' => (string) $website->template_key,
            'lead_form_ready' => $this->isReferenceTemplate(['template' => (string) $website->template_key])
                && app(\App\Library\Website\Forms\WebsiteLeadFormResolver::class)->resolve($business) !== null,
            'tone' => $tone,
            'cta' => $cta,
            'pricing' => $pricing,
            'services' => $services,
            'events' => $events,
            'packages' => $packages,
            'addons' => $addons,
            'advantages' => $advantages,
            'testimonials' => $testimonials,
            'customer_faq' => $customerFaq,
            'faq' => $faq,
            'gallery' => $gallery,
            'badges' => $badges,
            'icons' => $icons,
            'closing_background' => $closingBackground,
            'cover_uid' => $coverUid,
            'backdrops' => $backdrops,
            'about' => $about,
            'package_links' => (array) ($context['package_links'] ?? []),
            'venues' => array_slice($venues, 0, 12),
            'announcement' => $this->announcement,
            'page_content' => (array) ($answers[\App\Library\Website\Setup\PageContent::ANSWER_KEY] ?? []),
            'legal_answers' => array_intersect_key($answers, array_flip(['legal_privacy_title', 'legal_privacy_body', 'legal_terms_title', 'legal_terms_body', 'legal_service_title', 'legal_service_body'])),
            'copy' => array_filter(
                array_intersect_key($answers, array_flip([
                    'hero_headline', 'hero_subtitle', 'hero_focus', 'intro_heading', 'services_heading', 'features_heading',
                    'events_heading', 'packages_heading', 'gallery_heading', 'reviews_heading', 'areas_heading', 'faq_heading', 'closing_heading',
                    'hero_eyebrow', 'founder_name', 'google_rating', 'google_review_count', 'services_eyebrow', 'services_intro', 'booth_label', 'availability_heading', 'availability_body', 'feature_links', 'reviews_intro', 'area_link_suffix', 'areas_button', 'closing_eyebrow', 'closing_note', 'footer_taglines', 'footer_service_line', 'footer_copyright', 'events_link_marker', 'badge_links', 'gallery_page_heading', 'gallery_page_text', 'backdrops_page_heading', 'backdrops_page_text',
                ])),
                fn ($v) => is_string($v) && trim($v) !== '',
            ),
        ];
    }

    /**
     * The home page's main headline: what the business does and where, from the confirmed city (the brand name is
     * already in the header and the title). Each design words it its own way; an owner can edit it like any text.
     *
     * @param  array<string, mixed>  $f
     */
    private function heroHeadline(array $f): string
    {
        $city = $f['city'];

        $headline = match ($f['template']) {
            'photo_booth_editorial' => $city !== null ? "Photo booth rentals in {$city}" : 'Photo booth rentals for your event',
            'photo_booth_luxury' => $city !== null ? "Photo booths for events in {$city}" : 'Photo booths for events worth remembering',
            'photo_booth_conversion' => $city !== null ? "Book a photo booth in {$city}" : 'Book a photo booth for your event',
            default => $city !== null ? "Photo booth rentals in {$city}" : 'Photo booth rentals for your event',
        };

        return Str::limit($headline, 120, '');
    }

    /** @param array<string, mixed> $f */
    private function heroSubline(array $f): string
    {
        $line = $this->tagline($f);
        $areas = array_slice($f['areas'], 0, 3);

        if (count($areas) >= 2) {
            $last = array_pop($areas);
            $line = $this->tagline($f) . ' Serving ' . implode(', ', $areas) . ' and ' . $last . '.';
        }

        return $line;
    }

    /** @param array<string, mixed> $f */
    private function tagline(array $f): string
    {
        $in = $f['city'] !== null ? ' in ' . $f['city'] : '';

        return match ($f['tone']) {
            'playful' => "Photo booth rentals{$in} that get everyone laughing, posing and sharing.",
            'elegant' => "Refined photo booth experiences{$in} for events worth remembering.",
            'bold' => "High-energy photo booth rentals{$in} that make your event the one people talk about.",
            default => "Friendly photo booth rentals{$in} that make your celebration feel personal.",
        };
    }

    /**
     * The page's title tag: what the page is about first, the brand after it, never the brand twice, and never cut in the
     * middle of a word. The wording follows the page's own search intent (its type and, for a booth or place, its subject).
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $page  the plan entry
     */
    private function seoTitle(array $f, string $type, array $page): string
    {
        $city = $f['city'];
        $in = $city !== null ? ' in ' . $city : '';
        $title = trim((string) ($page['title'] ?? ''));
        $place = $this->placeOf($f, $page);

        $subject = match ($type) {
            'home' => 'Photo Booth Rentals' . $in,
            'service_detail' => $title === '' ? 'Photo Booth Rental' . $in : (stripos($title, 'rental') !== false ? $title : $title . ' Rental') . $in,
            'event_detail' => (EventPageUsefulness::label($title) ?? 'Event') . ' Photo Booth Rental' . $in,
            'location' => 'Photo Booth Rental in ' . ($place ?? $city ?? 'Your Area'),
            'packages' => 'Photo Booth Packages' . $in,
            'faq' => 'Photo Booth Rental FAQs',
            'gallery' => 'Photo Booth Gallery' . $in,
            'backdrops' => 'Photo Booth Backdrops' . $in,
            'about' => 'About ' . $f['name'],
            'contact' => $this->isReferenceTemplate($f) && $f['lead_form_ready']
                ? 'Check Photo Booth Availability' . $in : 'Contact ' . $f['name'] . ' | Request a Quote',
            'services_overview' => 'Photo Booths' . $in,
            default => $title !== '' ? $title : $f['name'],
        };

        // The brand follows unless the subject already carries it ("About Acme Booths") or it would not fit.
        if (WebsiteHeadMeta::mentionsBrand($subject, $f['name'])) {
            return WebsiteSeoText::fit($subject, 70);
        }

        $withBrand = $subject . ' | ' . $f['name'];

        return mb_strlen($withBrand) <= 70 ? $withBrand : WebsiteSeoText::fit($subject, 70);
    }

    /**
     * A useful one- or two-sentence summary of THIS page, written only from facts the owner confirmed. It ends on a full
     * sentence (WebsiteSeoText::fit), and never repeats another page's description because each names its own subject.
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $page
     */
    private function metaDescription(array $f, string $type, array $page): string
    {
        $in = $f['city'] !== null ? ' in ' . $f['city'] : '';
        $names = fn (array $services, int $n) => implode(', ', array_map(fn (BusinessService $s) => $s->name, array_slice($services, 0, $n)));
        $ask = match ($f['cta']) {
            'call' => ' Call to talk through your event.',
            'book_now' => ' Book your date online.',
            default => ' Request a quote for your date.',
        };
        $title = trim((string) ($page['title'] ?? ''));
        $place = $this->placeOf($f, $page);

        $text = match ($type) {
            'home' => "{$f['name']} offers photo booth rentals{$in}." . ($f['services'] !== [] ? ' Choose from ' . $names($f['services'], 3) . '.' : '') . $ask,
            'service_detail' => $this->serviceSentence($f, $page) ?? "Rent the {$title} from {$f['name']}{$in}.{$ask}",
            'event_detail' => $this->serviceSentence($f, $page, $f['events']) ?? ((EventPageUsefulness::label($title) ?? $title) . " photo booth rental from {$f['name']}{$in}.{$ask}"),
            'location' => "Photo booth rental for events in {$place} from {$f['name']}." . ($f['services'] !== [] ? ' Choose from ' . $names($f['services'], 3) . '.' : '') . $ask,
            'packages' => "Photo booth packages from {$f['name']}{$in}: compare what each includes and how pricing works.",
            'faq' => "Answers to common questions about booking {$f['name']}{$in}: timing, setup, space and what is included.",
            'about' => "Meet {$f['name']}, the team behind the photo booths{$in}.",
            'contact' => "Contact {$f['name']}{$in} to ask about your event or check a date.",
            'gallery' => "Photos of the photo booths and events from {$f['name']}{$in}.",
            'backdrops' => "The backdrops available with {$f['name']}'s photo booths{$in}.",
            'services_overview' => "Every photo booth {$f['name']} offers{$in}, and what makes each one different.",
            default => ($title !== '' ? $title . ' — ' : '') . "{$f['name']}{$in}.",
        };

        return WebsiteSeoText::fit($text, 160);
    }

    /** The first full sentence of the owner's own description of this booth, plus the next step; null when they wrote none. */
    private function serviceSentence(array $f, array $page, ?array $pool = null): ?string
    {
        $uid = (string) ($page['entity']['service_uid'] ?? '');
        $service = collect($pool ?? $f['services'])->first(fn (BusinessService $s) => $s->uid === $uid);
        $prose = $service !== null ? $this->prose($service->description) : null;

        if ($prose === null) {
            return null;
        }

        $first = preg_match('/^.+?[.!?](?=\s|$)/us', $prose, $m) === 1 ? $m[0] : $prose;
        $in = $f['city'] !== null ? ' in ' . $f['city'] : '';

        return rtrim($first, '.!? ') . ". Rent it from {$f['name']}{$in}.";
    }

    /** The place a location page is about, from the plan's entity (its area, else its saved location's city). */
    private function placeOf(array $f, array $page): ?string
    {
        $entity = is_array($page['entity'] ?? null) ? $page['entity'] : [];
        $place = trim((string) ($entity['area'] ?? $entity['city'] ?? ''));

        return $place !== '' ? $place : null;
    }

    /** The prose part of a description (bullet features are shown as their own list by the services component). */
    private function prose(?string $description, bool $keepFeatures = false): ?string
    {
        if ($description === null || trim($description) === '') {
            return null;
        }

        return Str::limit(trim($keepFeatures ? $description : \App\Library\Catalog\CatalogFeatureList::split($description)[0] ?? $description), $keepFeatures ? 1200 : 500, '');
    }
}
