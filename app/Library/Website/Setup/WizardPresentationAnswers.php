<?php

namespace App\Library\Website\Setup;

use App\Models\QuestionnaireResponse;

/**
 * Independent-review correction round 3 — extracted from
 * WebsiteWizardController's own private helpers so WebsiteController's
 * "Regenerate with AI"/"Rebuild" actions can resolve the SAME custom
 * section/FAQ facts the wizard itself would pass to guided generation
 * (item 11): a deliberate rebuild is the one path that is supposed to
 * pick up every current fact, including presentation-only ones set
 * through "Edit setup answers" — a rebuild that silently kept dropping
 * them would defeat the very point of requiring one.
 */
final class WizardPresentationAnswers
{
    /**
     * @return ?array{title: string, layout: string, body: ?string, images: array<int, string>}
     */
    public static function customSection(?QuestionnaireResponse $response): ?array
    {
        if ($response === null) {
            return null;
        }

        $entries = self::answerForModule($response, 'custom_section');

        if (! is_array($entries) || $entries === []) {
            // Dog Boarding: the owner's own policy answers are the Boarding Policies page (null when they wrote none).
            return DogBoardingSetup::appliesTo($response) ? DogBoardingSetup::policiesSection((array) ($response->answers ?? [])) : null;
        }

        $entry = $entries[0];

        if (! is_array($entry) || trim((string) ($entry['name'] ?? '')) === '') {
            return null;
        }

        return [
            'title' => (string) $entry['name'],
            'layout' => $entry['layout'] ?? 'stacked',
            'body' => $entry['body'] ?? null,
            'images' => $entry['images'] ?? [],
        ];
    }

    /**
     * @return ?array<int, array{question: string, answer: string}>
     */
    public static function customerFaq(?QuestionnaireResponse $response): ?array
    {
        if ($response === null) {
            return null;
        }

        $entries = self::answerForModule($response, 'faq');

        if (! is_array($entries) || $entries === []) {
            return null;
        }

        $pairs = array_values(array_filter(array_map(function ($entry) {
            if (! is_array($entry)) {
                return null;
            }

            $question = trim((string) ($entry['question'] ?? ''));
            $answer = trim((string) ($entry['answer'] ?? ''));

            return $question !== '' && $answer !== '' ? ['question' => $question, 'answer' => $answer] : null;
        }, $entries)));

        return $pairs === [] ? null : $pairs;
    }

    /**
     * The canonical packages the owner chose to show on the website, as
     * catalog uids in the owner's order. Null means "no explicit choice":
     * the questionnaire has no package-selection step (v1 and other niches)
     * or it was never answered, and every active package is used as before.
     *
     * @return ?array<int, string>
     */
    public static function catalogSelection(?QuestionnaireResponse $response): ?array
    {
        if ($response === null) {
            return null;
        }

        $step = collect($response->version->steps())->first(fn (array $s) => ($s['input_type'] ?? null) === 'catalog_selection');

        if ($step === null) {
            return null;
        }

        // A package step that the owner's answers hid (quote-only pricing) means "no predefined packages" —
        // an explicit empty choice, never "show every catalog item".
        if ($step['conditional_visibility'] ?? null) {
            $visible = collect((new QuestionnaireStepResolver())->visibleSteps($response->version->steps(), $response->answers ?? []))->contains('key', $step['key']);

            if (! $visible) {
                return [];
            }
        }

        $answer = $response->answer($step['key']);

        if (! is_array($answer)) {
            return null;
        }

        return array_values(array_filter(array_map(fn ($e) => is_array($e) && is_string($e['uid'] ?? null) ? $e['uid'] : null, $answer)));
    }

    /**
     * Every service the owner entered across ALL `business_service` steps,
     * in questionnaire order then entry order — the order the applier will
     * give them (continuing positions), so the Review screen's page plan
     * previews exactly what Generate will build.
     *
     * @return array<int, array{name: string, description: ?string}>
     */
    public static function serviceRows(?QuestionnaireResponse $response): array
    {
        if ($response === null) {
            return [];
        }

        $rows = [];

        foreach ($response->version->steps() as $step) {
            if (($step['target_module'] ?? null) !== 'business_service' || ($step['item_kind'] ?? null) === 'event') {
                continue;
            }

            $answer = $response->answer($step['key']);

            if (! is_array($answer)) {
                continue;
            }

            foreach ($answer as $item) {
                $name = trim((string) (is_array($item) ? ($item['name'] ?? '') : ''));

                if ($name !== '' && (! is_array($item) || ($item['visible'] ?? true))) {
                    $rows[] = ['name' => $name, 'description' => isset($item['description']) ? trim((string) $item['description']) : null];
                }
            }
        }

        return $rows;
    }

    /**
     * The event types the owner entered (item_kind "event"), shown ones only, with their own descriptions — what the Review
     * screen previews event pages from before the answers are saved as services.
     *
     * @return array<int, array{name: string, description: ?string}>
     */
    public static function eventRows(?QuestionnaireResponse $response): array
    {
        if ($response === null) {
            return [];
        }

        $rows = [];

        foreach ($response->version->steps() as $step) {
            if (($step['target_module'] ?? null) !== 'business_service' || ($step['item_kind'] ?? null) !== 'event') {
                continue;
            }

            $answer = $response->answer($step['key']);

            foreach (is_array($answer) ? $answer : [] as $item) {
                $name = trim((string) (is_array($item) ? ($item['name'] ?? '') : ''));

                if ($name !== '' && (! is_array($item) || ($item['visible'] ?? true))) {
                    $rows[] = ['name' => $name, 'description' => isset($item['description']) ? trim((string) $item['description']) : null];
                }
            }
        }

        return $rows;
    }

    /** Whether the owner entered at least one backdrop (so a Backdrops page will be planned). */
    public static function hasBackdrops(?QuestionnaireResponse $response): bool
    {
        if ($response === null) {
            return false;
        }

        foreach ($response->version->steps() as $step) {
            if (($step['target_module'] ?? null) !== 'backdrop') {
                continue;
            }

            $answer = $response->answer($step['key']);

            if (is_array($answer) && collect($answer)->contains(fn ($item) => is_array($item) && trim((string) ($item['name'] ?? '')) !== '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The owner-written pages beyond the lists: the per-page content (`_page_content`) and the legal documents, as
     * ['content' => map, 'legal' => key => ['title' => string, 'body' => string]] (only documents with a title or a body).
     *
     * @return array{content: array<string, array<string, mixed>>, legal: array<string, array{title: string, body: string}>}
     */
    public static function ownerPages(?QuestionnaireResponse $response): array
    {
        if ($response === null) {
            return ['content' => [], 'legal' => []];
        }

        $content = $response->answer(PageContent::ANSWER_KEY);
        $answers = [];
        foreach (array_keys(self::LEGAL_PAGES) as $key) {
            $answers['legal_' . $key . '_title'] = $response->answer('legal_' . $key . '_title');
            $answers['legal_' . $key . '_body'] = $response->answer('legal_' . $key . '_body');
        }

        return ['content' => is_array($content) ? $content : [], 'legal' => self::legalFrom($answers)];
    }

    /** The legal documents, keyed by kind: the page's address and the title used when the owner gave none. */
    public const LEGAL_PAGES = [
        'privacy' => ['slug' => 'privacy-policy', 'title' => 'Privacy Policy'],
        'terms' => ['slug' => 'terms-and-conditions', 'title' => 'Terms & Conditions'],
        'service' => ['slug' => 'terms-of-service', 'title' => 'Terms of Service'],
    ];

    /**
     * @param  array<string, mixed>  $answers  the answers keyed legal_<kind>_title / legal_<kind>_body
     * @return array<string, array{title: string, body: string}>
     */
    public static function legalFrom(array $answers): array
    {
        $out = [];

        foreach (self::LEGAL_PAGES as $key => $page) {
            $title = trim((string) preg_replace('/\s+/u', ' ', (string) ($answers['legal_' . $key . '_title'] ?? '')));
            $body = trim(str_replace(["\r\n", "\r"], "\n", (string) ($answers['legal_' . $key . '_body'] ?? '')));

            // A page needs the owner's document. A title alone is not a page.
            if ($body !== '') {
                $out[$key] = ['title' => mb_substr($title !== '' ? $title : $page['title'], 0, 120), 'body' => $body];
            }
        }

        return $out;
    }

    /**
     * The owner's service areas, in the order they entered them (that order
     * is their priority), when the questionnaire collects them as a list.
     * Null for a questionnaire that does not (v1's free-text answer): no
     * service-area pages are planned from it.
     *
     * @return ?array<int, string|array{name: string, details: array<string, mixed>}>
     */
    public static function serviceAreas(?QuestionnaireResponse $response): ?array
    {
        if ($response === null) {
            return null;
        }

        $step = collect($response->version->steps())->first(
            fn (array $s) => ($s['input_type'] ?? null) === 'string_list' && ($s['target_module'] ?? null) === 'business_location'
        );

        if ($step === null) {
            return null;
        }

        $answer = $response->answer($step['key']);

        // A guided questionnaire that collects local details per area: every area is passed on (a bare name, or the name
        // with what the owner confirmed), and LocalAreaUsefulness decides which of them earn a page of their own.
        if (($step['area_details'] ?? false) === true) {
            return is_array($answer) && $answer !== []
                ? ServiceAreaDetails::entries(ServiceAreaList::normalize($answer), $response->answer(ServiceAreaDetails::ANSWER_KEY), $response->answer(PageContent::ANSWER_KEY))
                : null;
        }

        // A guided questionnaire that collects areas for the business's own records only (never for
        // separate city SEO pages) says so; a v1/v2 list keeps planning area pages as before.
        if (($step['area_pages'] ?? true) === false) {
            return null;
        }

        return is_array($answer) && $answer !== [] ? ServiceAreaList::normalize($answer) : null;
    }

    /**
     * Everything the deterministic Photo Booth blueprint needs from a GUIDED setup (v3): the brand tone, the booking
     * action, the pricing style, the owner's About text and FAQ, the packages they chose and which booth each one is
     * paired with. Null for an older questionnaire — those keep the AI-written path.
     *
     * @return ?array{tone: ?string, cta: ?string, pricing: ?string, about: ?string, customer_faq: array<int, array{question: string, answer: string}>, catalog_uids: ?array<int, string>, package_links: array<string, string>, answers: array<string, mixed>}
     */
    public static function blueprintContext(?QuestionnaireResponse $response): ?array
    {
        if ($response === null) {
            return null;
        }

        $guided = collect($response->version->steps())->contains(
            fn (array $s) => ($s['target_module'] ?? null) === 'business_service' && in_array('cover', (array) ($s['row_fields'] ?? []), true)
        );

        if (! $guided) {
            return null;
        }

        $links = [];
        $step = collect($response->version->steps())->first(fn (array $s) => ($s['input_type'] ?? null) === 'catalog_selection');
        foreach ((array) ($step !== null ? $response->answer($step['key']) : []) as $entry) {
            if (is_array($entry) && is_string($entry['uid'] ?? null) && is_string($entry['service_key'] ?? null) && $entry['service_key'] !== '') {
                $links[$entry['uid']] = $entry['service_key'];
            }
        }

        $tone = $response->answer('brand_personality');
        $cta = $response->answer('primary_cta');

        return [
            'tone' => is_string($tone) ? $tone : null,
            'cta' => is_string($cta) ? $cta : null,
            'pricing' => self::pricingStrategy($response),
            'about' => self::aboutText($response),
            'customer_faq' => self::customerFaq($response) ?? [],
            'catalog_uids' => self::catalogSelection($response),
            'package_links' => $links,
            'niche' => $response->version->questionnaireDefinition?->niche_key,
            'answers' => (array) ($response->answers ?? []),
        ];
    }

    /**
     * The blueprint context for a Photo Booth business that has NO completed guided setup (a site migrated or built before the guided
     * questionnaire, then rebuilt from Studio). The deterministic Photo Booth composition (booths, packages, events, gallery and
     * backdrop previews, how booking works, benefits, reviews, FAQ, one closing call to action) reads the CANONICAL records —
     * Services, Packages & Products, the Knowledge Profile, locations, backdrops and the website's own photos — and needs from the
     * context only the owner's tone / booking action / pricing style, which the Knowledge Profile already carries. Without this such a
     * rebuild fell to the AI-written path and produced a thin home page.
     *
     * Null for any other niche (those keep their own path) and when no confirmed fact would be reused is not a reason to refuse: the
     * composition simply states less, and the content gaps are reported.
     *
     * @return ?array<string, mixed> same shape as blueprintContext()
     */
    public static function canonicalBlueprintContext(\App\Models\Business $business): ?array
    {
        if (! \App\Library\Website\WebsiteNicheVocabulary::isPhotoBooth(app(QuestionnaireResolver::class)->nicheKeyFor($business))) {
            return null;
        }

        $profile = \App\Models\BusinessKnowledgeProfile::where('business_id', $business->id)->first();
        $goal = $profile?->primary_conversion_goal?->value;
        $method = $profile?->pricing_method?->value;

        // The ACTIVE packages the composition will list (the same selection PhotoBoothBlueprint makes when no explicit choice exists).
        $packages = app(\App\Library\Website\WebsitePageStrategy::class)->selectedCatalogItems($business, null)
            ->filter(fn ($item) => $item->type->value === 'package')->values();
        // The renderer shows a price only for a package with an amount AND a currency (WebsiteCatalogReferences); every other package
        // reads "Contact for pricing". The wording below must agree with that, package by package.
        $priced = $packages->filter(fn ($item) => $item->price_minor !== null && $item->currency_code)->values();

        // A booking button exists only when the Calendar is really bookable (WebsiteCtaResolver), so "Book Now" is never promised otherwise.
        $cta = match ($goal) {
            'call' => 'call',
            'calendar_booking' => app(\App\Library\Website\Design\WebsiteCtaResolver::class)->bookingUrl($business) !== null ? 'book_now' : 'quote_request',
            default => 'quote_request',
        };

        // Pricing is stated only as far as the owner's pricing method and the packages' ACTUAL published prices support it:
        // every active package priced -> prices are listed; only some priced -> "from" the lowest price, the others ask for a quote;
        // none priced (or no package) -> custom quotes. A quote-only owner stays quote-only.
        $pricing = match (true) {
            $method === 'quote_only' => 'custom_quote',
            $packages->isEmpty() || $priced->isEmpty() => null,
            $priced->count() === $packages->count() => 'fixed_packages',
            default => 'starting_from',
        };

        // "Starting from" needs one comparable amount: the lowest price, only when every priced package shares a currency.
        $lowest = $pricing === 'starting_from' && $priced->pluck('currency_code')->unique()->count() === 1
            ? \App\Library\Catalog\CatalogMoney::format((int) $priced->min('price_minor'), (string) $priced->first()->currency_code)
            : null;

        return [
            'tone' => null,
            'cta' => $cta,
            'pricing' => $pricing,
            'about' => null,
            'customer_faq' => [],
            'catalog_uids' => null,
            'package_links' => [],
            'niche' => 'photo_booth_service',
            // The default FAQ (WizardContentDefaults::faq) reads the booking and pricing choices from the ANSWERS, so it must receive
            // the same confirmed settings the pages use, and the very packages the page lists: an FAQ may never contradict either.
            'answers' => array_filter([
                'primary_cta' => $cta,
                'pricing_strategy' => $pricing,
                'packages' => $pricing === 'custom_quote' ? null : $packages->map(fn ($item) => ['uid' => $item->uid])->all(),
                'lowest_package_price' => $lowest,
            ], fn ($value) => $value !== null),
        ];
    }

    /** One of 'fixed_packages' | 'starting_from' | 'custom_quote'; null when the questionnaire never asked. */
    public static function pricingStrategy(?QuestionnaireResponse $response): ?string
    {
        $value = $response === null ? null : $response->answer('pricing_strategy');

        return in_array($value, ['fixed_packages', 'starting_from', 'custom_quote'], true) ? $value : null;
    }

    /** The owner's About copy (kept, edited or replaced) from a guided questionnaire; null when not collected. */
    public static function aboutText(?QuestionnaireResponse $response): ?string
    {
        $value = $response === null ? null : $response->answer('about_story');
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }

    /**
     * Independent-review correction round 4 (item 4) — resolves the
     * REAL step key for the given target_module from the response's own
     * pinned version, rather than assuming any niche's custom-section/
     * FAQ step is literally keyed 'custom_section'/'faq_items'. A niche
     * with no such step at all (or one never answered) simply has
     * nothing to resolve — null is a normal result, not an error.
     */
    private static function answerForModule(QuestionnaireResponse $response, string $targetModule): mixed
    {
        $step = collect($response->version->steps())->firstWhere('target_module', $targetModule);

        if ($step === null) {
            return null;
        }

        return $response->answer($step['key']);
    }
}
