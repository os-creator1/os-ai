<?php

namespace App\Library\AgencySeo;

use App\Enums\Business\BusinessServiceStatus;
use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Enums\GoogleBusinessProfile\GoogleConnectionState;
use App\Enums\Seo\SeoAuditRunStatus;
use App\Enums\Website\WebsiteStatus;
use App\Library\Seo\SeoPublishedContentReader;
use App\Library\Seo\SeoReviewLinkResolver;
use App\Library\SiteLeads\SiteLeadBusinessResolver;
use App\Library\SiteLeads\SiteLeadRegistry;
use App\Library\SiteLeads\SiteLeadUnavailableException;
use App\Models\Business;
use App\Models\BusinessGoogleLocation;
use App\Models\BusinessLocalSeoSetting;
use App\Models\Website;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Everything MotionGrove already knows about one client, gathered from the records that own it. Nothing here calls a
 * provider, and nothing unknown is guessed: a fact that is not available is null.
 */
final class ClientFacts
{
    public function __construct(
        private readonly SeoPublishedContentReader $content,
        private readonly SeoReviewLinkResolver $reviewLinks,
        private readonly StaticSiteAnalyzer $static,
    ) {}

    /** @return array<string, mixed> */
    /** @var array<int, array<string, mixed>>|null */
    private static ?array $memo = null;

    /** Within $work each business is gathered once: the profiles screen asks several times per client. */
    public static function once(\Closure $work): mixed
    {
        $outer = self::$memo;
        self::$memo ??= [];
        try {
            return $work();
        } finally {
            self::$memo = $outer;
        }
    }

    public function gather(Business $business, ?Carbon $now = null): array
    {
        if ($now !== null || self::$memo === null) {
            return $this->collect($business, $now);
        }

        return self::$memo[(int) $business->id] ??= $this->collect($business, null);
    }

    private function collect(Business $business, ?Carbon $now): array
    {
        $now ??= now();
        $id = (int) $business->id;

        $services = $business->services()->where('status', BusinessServiceStatus::Active->value)
            ->orderByDesc('is_primary')->orderBy('sort_order')->orderBy('id')->pluck('name')
            ->map(fn ($n): string => trim((string) $n))->filter()->unique()->values()->all();
        $locations = $business->locations()->orderByDesc('is_primary')->orderBy('id')->get()->filter(fn ($l) => $l->isActive())->values();
        $primary = $locations->first();

        $website = Website::query()->where('business_id', $id)->orderByDesc('published_revision_id')->orderBy('id')->first();
        $published = $website && $website->status === WebsiteStatus::Published && $website->published_revision_id
            ? $this->content->forRevision((int) $website->id, (int) $website->published_revision_id) : null;
        $sites = $this->staticSites($business);
        $external = self::siteUrl($business, $sites);
        $type = $sites !== [] ? 'static' : ($published !== null ? 'builder' : ($external !== null ? 'external' : 'none'));

        $connection = DB::table('business_google_connections')->where('business_id', $id)
            ->where('product', GoogleConnectionProduct::BusinessProfile->value)->orderByDesc('id')->first();
        $bindings = BusinessGoogleLocation::query()->where('business_id', $id)->orderBy('id')->get();
        $binding = $bindings->first(fn ($b) => $b->has_voice_of_merchant === true) ?? $bindings->first();
        $mirror = $binding && $binding->mirrorIsFresh($now) ? (array) $binding->profile_mirror : null;

        $reviewLink = null;
        if ($primary !== null) {
            $manual = DB::table('seo_location_review_links')->where('business_location_id', $primary->id)->value('review_url');
            $reviewLink = $this->reviewLinks->resolve($manual, $mirror['new_review_uri'] ?? null)['effective'];
        }

        $rank = $this->rank($id, $now);
        $audit = DB::table('seo_audit_runs')->where('business_id', $id)->where('status', SeoAuditRunStatus::Completed->value)->orderByDesc('id')->first();
        $crawl = DB::table('external_site_crawls')->where('business_id', $id)->where('status', 'completed')->orderByDesc('id')->first();

        return [
            'business' => [
                'name' => (string) $business->name,
                'industry' => $business->industry?->value,
                'description' => trim((string) $business->description) ?: null,
                'phone' => trim((string) $business->phone) ?: null,
                'website_url' => trim((string) $business->website_url) ?: null,
            ],
            'services' => $services,
            'locations' => $locations->map(fn ($l): array => [
                'id' => (int) $l->id, 'name' => (string) $l->name, 'city' => trim((string) $l->city) ?: null,
                'region' => trim((string) $l->region) ?: null, 'country' => strtoupper((string) $l->country_code),
                'address' => $l->public_address ? trim((string) $l->address_line_1) ?: null : null,
                'service_area' => (bool) ($l->service_radius_km || ! empty($l->service_area_cities)) && ! $l->public_address,
                'areas' => array_values(array_filter(array_map('strval', (array) $l->service_area_cities))),
                'hours' => $l->hours,
                'hours_verified' => $l->hours_verification_status === \App\Models\BusinessKnowledgeProfileFieldState::STATUS_CUSTOMER_CONFIRMED,
                'lat' => $l->latitude !== null ? (float) $l->latitude : null,
                'lng' => $l->longitude !== null ? (float) $l->longitude : null,
            ])->all(),
            'website' => [
                'type' => $type,
                'website_id' => $website?->id,
                'revision_id' => $published?->revisionId,
                'sites' => $sites,
                'url' => $external,
                'pages' => $published ? array_map(fn ($p): array => [
                    'uid' => $p->uid, 'slug' => $p->slug, 'home' => $p->isHome, 'title' => $p->title,
                    'seo_title' => $p->seoTitle, 'meta_description' => $p->metaDescription, 'noindex' => $p->noindex,
                ], $published->pages) : [],
                'images_missing_alt' => $published ? count($published->assetsMissingAltText()) : 0,
                'static' => array_map(fn (string $key): array => $this->static->analyze($key)
                    + ['hosted' => in_array($key, app(\App\Library\SiteLeads\StaticSiteHosts::class)->hosts(), true)], $sites),
                'audit' => $audit ? ['critical' => (int) $audit->critical_count] : null,
                'crawl' => $crawl ? [
                    'critical' => (int) $crawl->critical_count, 'warnings' => (int) $crawl->warning_count,
                    'broken_links' => (int) $crawl->broken_links, 'pages' => (int) $crawl->pages_fetched,
                    'rules' => DB::table('external_site_findings')->where('crawl_id', $crawl->id)->whereIn('severity', ['critical', 'warning'])
                        ->groupBy('rule_key')->selectRaw('rule_key, count(*) as n')->pluck('n', 'rule_key')->all(),
                ] : null,
            ],
            'google' => [
                'connected' => $connection !== null && $connection->state === GoogleConnectionState::Active->value,
                'ever_connected' => $connection !== null,
                'verified' => $bindings->contains(fn ($b) => $b->has_voice_of_merchant === true),
                'location_id' => $binding?->id,
                'audit' => \App\Library\AgencySeo\Gbp\ProfileAudit::latest($id),
                'mirror' => $mirror ? array_intersect_key($mirror, array_flip(['title', 'phone_primary', 'website_uri',
                    'primary_category_name', 'additional_category_names', 'maps_uri'])) : null,
            ],
            'reviews' => [
                'link' => $reviewLink,
                'auto' => (bool) BusinessLocalSeoSetting::for($business)->auto_review_requests,
                'requests_30d' => DB::table('seo_review_requests')->where('business_id', $id)->where('requested_at', '>=', $now->copy()->subDays(30))->count(),
            ],
            'rank' => $rank,
            // Real photos from the business's own published website; descriptions are what a person wrote.
            'photos' => $website === null ? [] : DB::table('website_assets')->where('website_id', $website->id)->whereNotNull('first_published_at')
                // Only what Google accepts as a photo: gallery JPEG or PNG, never a video or a logo.
                ->where('purpose', \App\Enums\Website\WebsiteAssetPurpose::Gallery->value)->whereIn('mime_type', ['image/jpeg', 'image/png'])
                ->orderByDesc('id')->limit(30)->get(['id', 'alt_text'])->map(fn ($a) => ['id' => (int) $a->id, 'alt' => trim((string) $a->alt_text)])->all(),
            'contents' => DB::table('agency_seo_contents')->where('business_id', $id)->whereNull('published_at')
                ->where('scheduled_for', '>=', $now->copy()->subDays(60)->toDateString())->orderBy('scheduled_for')->orderBy('id')->limit(40)
                ->get(['uid', 'agency_workspace_id', 'type', 'title', 'body', 'meta', 'scheduled_for', 'source'])->map(fn ($r) => (array) $r)->all(),
            'geo_weak' => \App\Library\AgencySeo\GeoTrends::weakAreas($id),
            'citations_wrong' => DB::table('seo_citations')->where('business_id', $id)->where('status', 'needs_correction')->count(),
            'gbp_drafts' => DB::table('gbp_publish_items')->where('business_id', $id)->where('status', 'draft')
                ->orderBy('id')->limit(20)->get(['uid', 'kind', 'body', 'review_rating', 'review_excerpt', 'website_asset_id', 'cta_type', 'cta_url', 'topic_type', 'event', 'failure_reason'])->map(fn ($r) => (array) $r)->all(),
            'article_drafts' => \App\Models\WebsiteArticle::query()->where('business_id', $id)->where('status', 'draft')->where('source', 'ai_draft')
                ->orderBy('id')->limit(5)->get()->map(fn ($a) => ['uid' => $a->uid, 'title' => $a->title, 'slug' => $a->slug, 'fingerprint' => ArticleFingerprint::of($a)])->all(),
        ];
    }

    /**
     * The address of the client's site: the builder website's active primary domain (the address visitors actually see),
     * else the recorded website, else the domain of the hosted static site that belongs to it. Null when none is live.
     *
     * @param  list<string>|null  $sites  static site keys, when already known
     */
    public static function siteUrl(Business $business, ?array $sites = null): ?string
    {
        $domain = Website::query()->where('business_id', $business->id)->orderByDesc('published_revision_id')->orderBy('id')->first()
            ?->activePrimaryDomain()?->domain;
        if (is_string($domain) && $domain !== '') {
            return 'https://'.$domain;
        }
        if (trim((string) $business->website_url) !== '') {
            return trim((string) $business->website_url);
        }
        foreach ($sites ?? app(self::class)->staticSites($business) as $key) {
            $host = trim((string) (((array) config('site_leads.sites.'.$key.'.hosts'))[0] ?? ''));
            if ($host !== '') {
                return 'https://'.$host;
            }
        }

        return null;
    }

    /** @return list<string> keys of the hosted static sites that resolve to exactly this Business */
    public function staticSites(Business $business): array
    {
        $registry = app(SiteLeadRegistry::class);
        $resolver = app(SiteLeadBusinessResolver::class);
        $matched = [];

        foreach ($registry->keys() as $key) {
            $raw = (array) config('site_leads.sites.'.$key);
            $uid = trim((string) ($raw['business_uid'] ?? ''));

            // Hosting-only entries ("leads": false) still belong to a business when pinned by uid.
            if ($uid !== '') {
                if ($uid === $business->uid) {
                    $matched[] = $key;
                }

                continue;
            }

            $site = $registry->find($key);
            if ($site === null) {
                continue;
            }

            try {
                [$owner] = $resolver->resolve($site);
            } catch (SiteLeadUnavailableException) {
                continue;
            }

            if ($owner->is($business)) {
                $matched[] = $key;
            }
        }

        return $matched;
    }

    /** @return array<string, mixed> map positions from our own rank checks, newest two per tracked search */
    private function rank(int $businessId, Carbon $now): array
    {
        $targets = DB::table('seo_rank_targets as t')->join('seo_keywords as k', 'k.id', '=', 't.seo_keyword_id')
            ->where('t.business_id', $businessId)->where('t.tracking_state', 'tracking')
            ->get(['t.id', 'k.phrase']);
        $keywords = [];

        foreach ($targets as $target) {
            $last = DB::table('seo_rank_observations')->where('seo_rank_target_id', $target->id)->where('check_type', 'local')
                ->where('checked_at', '>=', $now->copy()->subDays(45))->orderByDesc('checked_at')->orderByDesc('id')->limit(2)->get(['status', 'position', 'checked_at']);
            $newest = $last->get(0);
            $previous = $last->get(1);
            $keywords[] = [
                'phrase' => (string) $target->phrase,
                'position' => $newest && $newest->status === 'found' ? (int) $newest->position : null,
                'checked' => $newest !== null,
                'previous' => $previous && $previous->status === 'found' ? (int) $previous->position : null,
            ];
        }

        $found = array_values(array_filter(array_column($keywords, 'position')));

        return [
            'tracked' => count($keywords),
            'keywords' => $keywords,
            'phrases' => DB::table('seo_keywords')->where('business_id', $businessId)->whereNull('archived_at')->pluck('phrase')->all(),
            'avg' => $found === [] ? null : round(array_sum($found) / count($found), 2),
            'top3' => count(array_filter($found, fn (int $p): bool => $p <= 3)),
        ];
    }
}
