<?php

namespace App\Library\Marketing;

use Illuminate\Support\Facades\Route;

/**
 * Read model for the public marketing website (getmotiongrove.com).
 *
 * Every view under resources/views/marketing receives one of these as `$mg` and
 * asks it for copy, links and visibility. The data comes from config/marketing.php
 * today; an owner-only content editor can later swap content() for database rows
 * without touching a single view.
 *
 * It owns the rules that must hold in production whatever the content says:
 *   - one configurable "Book a demo" destination that is never a broken page;
 *   - plan prices come from the plan list only (never a trial or private offer);
 *   - an unconfirmed value (null) renders nothing, or a labelled placeholder
 *     only while `marketing.show_placeholders` is on.
 */
class MarketingSite
{
    public const PAGES = ['home', 'product', 'solutions', 'how-it-works', 'customers', 'pricing'];

    /**
     * The one read of marketing content. Everything else in this class (and every view, through $mg->get())
     * goes through it, so a subclass can serve a different content tree — an Agency's own site — without a
     * single view changing. An empty key returns the whole tree.
     */
    protected function cfg(string $key, mixed $default = null): mixed
    {
        return $key === '' ? config('marketing') : config('marketing.'.$key, $default);
    }

    /** @return array<string, mixed> */
    public function content(): array
    {
        return (array) $this->cfg('');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->cfg(''.$key, $default);
    }

    public function showPlaceholders(): bool
    {
        return (bool) $this->cfg('show_placeholders');
    }

    /** A sample-data string for a product illustration, e.g. demo('business') or demo('keywords.0'). */
    public function demo(string $key): string
    {
        return (string) $this->cfg('demo.'.$key, '');
    }

    /** Section switch, e.g. section('home.trust_logos'). */
    public function section(string $key): bool
    {
        return (bool) $this->cfg('sections.'.$key, true);
    }

    // ------------------------------------------------------------ Identity

    /** Home-page sections between the header and the footer, in the default order (view name per key). */
    public const HOME_SECTIONS = [
        'hero' => 'marketing.home.hero',
        'trust' => 'marketing.home.trust',
        'problem' => 'marketing.home.problem',
        'system' => 'marketing.home.system',
        'capabilities' => 'marketing.home.capabilities',
        'people' => 'marketing.home.people',
        'how' => 'marketing.home.how',
        'videos' => 'marketing.home.videos',
        'comparison' => 'marketing.home.comparison',
        'pricing' => 'marketing.home.pricing',
        'commitment' => 'marketing.home.commitment',
        'faq' => 'marketing.home.faq',
        'final_cta' => 'marketing.partials.final-cta',
    ];

    /** The view that renders one home section (an Agency site may add sections of its own). */
    public function homeSectionView(string $key): string
    {
        return self::HOME_SECTIONS[$key];
    }

    public function brandName(): string
    {
        return (string) $this->cfg('site.name', 'MotionGrove');
    }

    /** Name shown in the copyright line; an Agency may set its registered business name. */
    public function legalName(): string
    {
        return (string) ($this->cfg('site.legal_name') ?: $this->brandName());
    }

    /** The wordmark image; $onDark selects the white variant used on dark bands. */
    public function wordmark(bool $onDark = false): string
    {
        return $this->asset($onDark ? 'img/mg-wordmark-white.png' : 'img/mg-wordmark.png');
    }

    /** The square mark used in small chrome and structured data. */
    public function mark(): string
    {
        return $this->asset('img/mg-mark.png');
    }

    public function favicon(): string
    {
        return $this->mark();
    }

    /**
     * Home sections to render, in order. The platform's own site shows them all in the default order; an
     * Agency site overrides this with its own order and visibility.
     *
     * @return list<string> keys of self::HOME_SECTIONS
     */
    public function homeSections(): array
    {
        return array_keys(self::HOME_SECTIONS);
    }

    /** Header/footer label for a page link; the platform site uses the design's own wording. */
    public function navLabel(string $key, string $default): string
    {
        return (string) $this->cfg('nav.'.$key, $default);
    }

    /** Whether a navigable page exists on this site (an Agency can switch Customers/Solutions off). */
    public function pageVisible(string $key): bool
    {
        return $this->section('pages.'.$key);
    }

    /**
     * Destination of a named call-to-action button (`hero`, `final`). The platform site always sends
     * visitors to the plans; an Agency site maps it to signup, pricing or booking.
     */
    public function ctaUrl(string $slot): string
    {
        return $this->getStartedUrl();
    }

    public function showsHeader(): bool
    {
        return true;
    }

    public function showsFooter(): bool
    {
        return true;
    }

    // ---------------------------------------------------------------- URLs

    public function url(string $page): string
    {
        // `/pricing` is served through the application's existing pricing route (see
        // ServeMarketingPricingToGuests), so it has no `marketing.pricing` route of its own.
        return match ($page) {
            'pricing' => url('pricing'),
            'book-demo' => route('demo.booking.show'),
            'free-tools' => url('free-tools'),
            'home' => rtrim(route('marketing.home'), '/').'/',
            default => route('marketing.'.$page),
        };
    }

    /** Whether the public marketing site answers this request: enabled, and on an allowed host. */
    public function servesRequest(\Illuminate\Http\Request $request): bool
    {
        if (! $this->cfg('enabled', true)) {
            return false;
        }

        // Blank MARKETING_HOSTS means the platform host only (the APP_URL host). TrustHosts also admits every
        // subdomain of APP_URL, and a customer domain that is not yet Active reaches routing unmatched, so
        // "any host" would publish the marketing site where it was never intended.
        $hosts = (array) $this->cfg('hosts', []);
        if ($hosts === []) {
            $hosts = [(string) parse_url((string) config('app.url'), PHP_URL_HOST)];
        }

        return in_array(strtolower($request->getHost()), array_map('strtolower', $hosts), true);
    }

    /** Public asset under public/marketing, cache-busted by file time. */
    public function asset(string $path): string
    {
        $file = public_path('marketing/'.$path);
        $version = is_file($file) ? '?v='.filemtime($file) : '';

        return asset('marketing/'.$path).$version;
    }

    public function loginUrl(): string
    {
        $configured = $this->cleanUrl($this->cfg('cta.login_url'));

        return $configured ?? route('login');
    }

    /**
     * The single "Book a demo" destination, or null when none is operational.
     *
     * 1. An explicitly configured URL (MARKETING_BOOK_DEMO_URL) wins.
     * 2. Otherwise the native /book-demo page, only when it is genuinely usable.
     * 3. Otherwise null: callers must not render the button.
     */
    public function bookDemoUrl(): ?string
    {
        $configured = $this->cleanUrl($this->cfg('cta.book_demo_url'));

        if ($configured !== null) {
            return $configured;
        }

        return $this->nativeBookingReady() ? route('demo.booking.show') : null;
    }

    public function hasBookDemo(): bool
    {
        return $this->bookDemoUrl() !== null;
    }

    /**
     * The native booking page exists on this deployment AND is provisioned:
     * it 404s without a designated Booking Type and Turnstile keys (config/demo_booking.php),
     * so a button to it before then would be a broken journey.
     */
    public function nativeBookingReady(): bool
    {
        if (! Route::has('demo.booking.show')) {
            return false;
        }

        if (blank(config('demo_booking.booking_type_uuid'))) {
            return false;
        }

        $turnstile = (bool) config('demo_booking.turnstile.site_key') && (bool) config('demo_booking.turnstile.secret_key');
        $bypass = (bool) config('demo_booking.turnstile.bypass') && app()->environment(['local', 'testing']);

        return $turnstile || $bypass;
    }

    /** Destination for a plan's "Choose …" / "Get started" button. Never a trial. */
    public function planUrl(string $tier): string
    {
        $configured = $this->cleanUrl($this->cfg('cta.plans.'.$tier));

        if ($configured !== null) {
            return $configured;
        }

        if (Route::has('register')) {
            return route('register', ['plan' => $tier]);
        }

        return $this->bookDemoUrl() ?? $this->loginUrl();
    }

    /**
     * Whether visitors can pick a plan and sign up themselves. Always true on the platform's own site; an Agency
     * that sells by "Book a call" only turns it off, and the shared views then drop pricing and signup prompts.
     */
    public function sellsOnline(): bool
    {
        return true;
    }

    /**
     * Whether the main-site navigation carries "Free tools" (/free-tools). MotionGrove's own site does; an Agency's white
     * label site and the call-only landing pages are other businesses' pages and keep the navigation they already had.
     */
    public function hasFreeTools(): bool
    {
        return true;
    }

    /** Whether MotionGrove's own Support center and Zoom guide pages exist for this site (an Agency's site has none). */
    public function hasPlatformSupportPages(): bool
    {
        return true;
    }

    /** Label of the "book a conversation" button. The platform books demos; a call-only Agency books calls. */
    public function bookDemoLabel(): string
    {
        return 'Book a demo';
    }

    /** Label of the generic primary conversion button. */
    public function getStartedLabel(): string
    {
        return 'Get started';
    }

    /** Generic "Get started": the featured plan's destination. */
    public function getStartedUrl(): string
    {
        return $this->url('pricing');
    }

    // ------------------------------------------------------------ Content

    /** @return array<string, array<string, mixed>> plans in display order with a resolved `url`. */
    public function plans(): array
    {
        $plans = [];

        foreach ((array) $this->cfg('plans') as $key => $plan) {
            $plans[$key] = $plan + [
                'key' => $key,
                'url' => $this->planUrl($key),
                'price_label' => isset($plan['price']) ? '$'.$plan['price'] : null,
                'cycle_label' => '/ 28 days',
            ];
        }

        return $plans;
    }

    /** @return list<array{q: string, a: string, mobile: ?array{0: string, 1: string}, link: ?string}> */
    public function faqs(string $page): array
    {
        $out = [];

        foreach ((array) $this->cfg('faqs.'.$page, []) as $faq) {
            $answer = $faq['a'] ?? null;

            if ($answer === null && $this->showPlaceholders()) {
                $answer = $faq['placeholder'] ?? null;
            }

            // An unconfirmed term is never published as fact.
            if ($answer === null) {
                continue;
            }

            $mobile = $faq['mobile'] ?? null;
            if (is_array($mobile) && $mobile[1] === null) {
                $mobile[1] = $answer;
            }

            $out[] = ['q' => $faq['q'], 'a' => $answer, 'mobile' => $mobile, 'link' => $faq['link'] ?? null];
        }

        return $out;
    }

    // ----------------------------------------------------- Product page

    /** @return array{nav: string, chip: string, title: string, lead: string, bullets: list<string>} */
    public function feature(string $key): array
    {
        $f = (array) $this->cfg('product_features.'.$key, []);
        $bullets = (array) ($f['bullets'] ?? []);

        if ((bool) $this->cfg('show_unverified_features')) {
            $bullets = array_merge($bullets, (array) ($f['unverified_bullets'] ?? []));
        }

        return [
            'nav' => (string) ($f['nav'] ?? $key),
            'chip' => (string) ($f['chip'] ?? ''),
            'title' => (string) ($f['title'] ?? ''),
            'lead' => (string) ($f['lead'] ?? ''),
            'bullets' => array_values(array_map('strval', $bullets)),
        ];
    }

    /** Product feature blocks to render, in order. Only keys that have a view are ever returned. */
    public function productFeatureOrder(): array
    {
        $known = array_keys((array) $this->cfg('product_features', []));

        return array_values(array_filter(
            (array) $this->cfg('product_feature_order', $known),
            fn ($key) => in_array($key, $known, true) && $this->section('product.'.$key),
        ));
    }

    /** @return list<array{0: string, 1: string}> anchor, label for the "jump to" chips. */
    public function productJump(): array
    {
        $jump = array_map(fn (string $key) => [$key, $this->feature($key)['nav']], $this->productFeatureOrder());

        if ($this->productMore() !== []) {
            $jump[] = ['more', 'More'];
        }

        return $jump;
    }

    /** @return list<array{0: string, 1: string, 2: bool}> the "Also included" cards. */
    public function productMore(): array
    {
        if (! $this->section('product.more')) {
            return [];
        }

        return array_values(array_map(
            fn ($card) => [(string) $card[0], (string) $card[1], (bool) ($card[2] ?? false)],
            (array) $this->cfg('product_more', []),
        ));
    }

    /** Industries with unverified feature rows removed. */
    public function industries(): array
    {
        $showUnverified = (bool) $this->cfg('show_unverified_features');

        return array_map(function (array $industry) use ($showUnverified) {
            $industry['jobs'] = array_values(array_filter(
                $industry['jobs'],
                fn (array $job) => $showUnverified || empty($job['unverified'])
            ));

            return $industry;
        }, (array) $this->cfg('industries'));
    }

    /** @return array<string, string> label => url, only entries that are configured and valid. */
    public function social(): array
    {
        $out = [];

        foreach (['youtube' => 'YouTube', 'instagram' => 'Instagram'] as $key => $label) {
            $url = $this->cleanUrl($this->cfg('social.'.$key));
            if ($url !== null) {
                $out[$label] = $url;
            }
        }

        return $out;
    }

    public function link(string $key): ?string
    {
        if ($key === 'support_email') {
            $email = trim((string) $this->cfg('links.support_email'));

            return filter_var($email, FILTER_VALIDATE_EMAIL) ? 'mailto:'.$email : null;
        }

        return $this->cleanUrl($this->cfg('links.'.$key));
    }

    /**
     * MotionGrove's own legal documents for the footer, label => URL: the six primary documents first, then
     * the supporting addenda. An Agency site overrides this to none: it must not present the platform's
     * legal documents as the Agency's own.
     *
     * @return array{primary: array<string, string>, supporting: array<string, string>}
     */
    public function legalLinks(): array
    {
        $docs = app(\App\Library\Legal\LegalDocuments::class);
        $labels = fn (array $set) => array_column(array_map(fn ($d) => [$d['nav'], $d['url']], $set), 1, 0);

        return ['primary' => $labels($docs->tier('primary')), 'supporting' => $labels($docs->tier('supporting'))];
    }

    /** Help destination for the footer: help centre, else support email, else nothing. */
    public function helpUrl(): ?string
    {
        return $this->link('help_centre') ?? $this->link('support_email');
    }

    // -------------------------------------------------------- Testimonials

    /**
     * Renderable testimonial slots, ordered.
     *
     * A slot is real when it has a valid YouTube ID. Name, business, quote and context are optional; a real slot
     * without them shows neutral wording ("Client story N"), never an invented name. Anything else is a
     * placeholder, shown (clearly labelled) only while placeholders are enabled and hidden otherwise.
     *
     * @return array{featured: ?array, supporting: list<array>, all: list<array>, hasJazmin: bool, isEmpty: bool}
     */
    public function testimonials(): array
    {
        $slots = [];
        $showPlaceholders = $this->showPlaceholders();

        foreach ((array) $this->cfg('testimonials') as $i => $t) {
            if (($t['visible'] ?? true) === false) {
                continue;
            }

            $id = $this->youtubeId($t['youtubeId'] ?? null);
            $real = $id !== null;

            if (! $real && ! $showPlaceholders) {
                continue;
            }

            $n = (int) ($t['order'] ?? $i + 1);
            // context: 'motiongrove', 'jazmin_media', or null when it has not been confirmed which it is.
            $context = in_array($t['context'] ?? null, ['motiongrove', 'jazmin_media'], true) ? $t['context'] : null;
            $short = ($t['format'] ?? 'standard') === 'short';
            $name = ! $real ? '[Customer name '.$n.']' : (filled($t['customerName'] ?? null) ? $t['customerName'] : 'Client story '.$n);

            $slots[] = [
                'id' => $t['id'] ?? 'story-'.$n,
                'order' => $n,
                'placeholder' => ! $real,
                'youtubeId' => $real ? $id : null,
                'thumb' => $real ? 'https://i.ytimg.com/vi/'.$id.'/hqdefault.jpg' : null,
                'watchUrl' => $real ? ($short ? 'https://www.youtube.com/shorts/' : 'https://www.youtube.com/watch?v=').$id : null,
                'short' => $short,
                'embedUrl' => $real ? 'https://www.youtube-nocookie.com/embed/'.$id.'?autoplay=1' : null,
                'customerName' => $name,
                'businessName' => $real ? ($t['businessName'] ?? null) : '[Business]',
                'category' => $real ? ($t['category'] ?? null) : '[Category]',
                'location' => $real ? ($t['location'] ?? null) : '[City]',
                'quote' => $real ? ($t['quote'] ?? null) : '[Short quote, in the customer’s own words.]',
                'context' => $context ?? 'unspecified',
                'tag' => match ($context) {
                    'jazmin_media' => 'Jazmin Media client',
                    'motiongrove' => 'MotionGrove customer',
                    default => null,
                },
                'featured' => (bool) ($t['featured'] ?? false),
                'label' => $real ? null : 'VIDEO_ID_'.$n,
            ];
        }

        usort($slots, fn ($a, $b) => $a['order'] <=> $b['order']);

        $featured = null;
        foreach ($slots as $slot) {
            if ($slot['featured']) {
                $featured = $slot;
                break;
            }
        }
        $featured ??= $slots[0] ?? null;

        $supporting = array_values(array_filter($slots, fn ($s) => ! $featured || $s['id'] !== $featured['id']));

        return [
            'featured' => $featured,
            'supporting' => $supporting,
            'all' => $slots,
            'hasJazmin' => (bool) array_filter($slots, fn ($s) => $s['context'] === 'jazmin_media'),
            // Real stories whose origin is not confirmed: they must not read as MotionGrove software results.
            'hasUnspecified' => (bool) array_filter($slots, fn ($s) => $s['context'] === 'unspecified' && ! $s['placeholder']),
            'hasConfirmedContext' => (bool) array_filter($slots, fn ($s) => $s['context'] !== 'unspecified'),
            'isEmpty' => $slots === [],
        ];
    }

    public function youtubeId(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match('/^[A-Za-z0-9_-]{11}$/', $value) === 1 ? $value : null;
    }

    // ---------------------------------------------------------------- SEO

    /** @return array{title: string, description: string, canonical: string, image: string} */
    public function meta(string $page): array
    {
        $meta = (array) $this->cfg('pages.'.$page);

        return [
            'title' => (string) ($meta['title'] ?? $this->cfg('site.name')),
            'description' => (string) ($meta['description'] ?? ''),
            'canonical' => $this->url($page),
            'image' => $this->asset((string) $this->cfg('site.og_image')),
        ];
    }

    /** Only well-formed absolute http(s) URLs (or root-relative paths) are ever rendered as links. */
    private function cleanUrl(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $value = trim($value);

        if (str_starts_with($value, '/') && ! str_starts_with($value, '//')) {
            return url($value);
        }

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && filter_var($value, FILTER_VALIDATE_URL) ? $value : null;
    }
}
