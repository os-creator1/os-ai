<?php

namespace App\Models;

use App\Enums\Website\WebsiteDomainStatus;
use App\Enums\Website\WebsiteStatus;
use App\Library\Traits\HasUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Website Generation + Hosting Slice A contract §3/§4/§5.1. One Website
 * per Business (business_id unique, contract §4). Carries two distinct
 * UUID-shaped identifiers: `uid` (internal, HasUid convention, used only
 * in authenticated routes) and `public_id` (a second, independently
 * generated UUID used exclusively by the public /sites/{public_id}
 * route, contract §3.1/§3.2 — Business.uid is never used for this,
 * because it is generated via the unsafe uniqid() trait default despite
 * its column type).
 */
class Website extends Model
{
    use HasUid;

    protected $fillable = [
        'uid',
        'public_id',
        'business_id',
        'name',
        'status',
        'published_revision_id',
        'theme',
        'custom_redirects',
        'template_key',
        'gallery_page_enabled',
        'indexing_released_at',
        'presentation_changes_pending_at',
        'generation_lease_token',
        'generation_lease_started_at',
        'generation_lease_attempt_uid',
    ];

    protected $casts = [
        'status' => WebsiteStatus::class,
        'theme' => 'array',
        'custom_redirects' => 'array',
        'gallery_page_enabled' => 'boolean',
        'indexing_released_at' => 'datetime',
        'presentation_changes_pending_at' => 'datetime',
        'generation_lease_started_at' => 'datetime',
    ];

    public function isGenerationLeased(): bool
    {
        return $this->generation_lease_token !== null;
    }

    /**
     * websites.uid is a database UUID column; HasUid's default
     * generateUid() uses uniqid(), which is not a valid UUID. Mirrors
     * Workspace::generateUid()/PlatformThemePreset::generateUid()
     * exactly (contract §3.2).
     */
    public function generateUid()
    {
        $this->uid = (string) Str::uuid();
    }

    /**
     * public_id is a SEPARATE identifier from uid (contract §3.2) — it
     * needs its own creating-time generation, independent of HasUid's
     * own creating() hook (which only ever touches `uid`). Model::boot()
     * calls static::boot() then static::booted() as two independent
     * steps (Illuminate\Database\Eloquent\Model::bootIfNotBooted()), so
     * this fires correctly regardless of what HasUid::boot() does.
     */
    protected static function booted(): void
    {
        static::creating(function (Website $website) {
            if (empty($website->public_id)) {
                $website->public_id = (string) Str::uuid();
            }
            if (empty($website->preview_code)) {
                $website->preview_code = static::newPreviewCode();
            }
        });
    }

    /**
     * A fresh, unused numeric preview code: five digits, and one more digit only when five-digit codes keep colliding (a quarter hundred
     * random tries per length), so the address stays short for as long as it can.
     */
    public static function newPreviewCode(?\Closure $isTaken = null): string
    {
        $isTaken ??= fn (string $code): bool => static::where('preview_code', $code)->exists();

        for ($digits = 5; $digits <= 12; $digits++) {
            for ($try = 0; $try < 25; $try++) {
                $code = str_pad((string) random_int(0, (int) (10 ** $digits) - 1), $digits, '0', STR_PAD_LEFT);
                if (! $isTaken($code)) {
                    return $code;
                }
            }
        }

        throw new \RuntimeException('No free website preview code.');
    }

    /** The public, login-free address of this site's draft, or null when it has a real domain (that domain is its address then). */
    public function previewUrl(?string $slug = null): ?string
    {
        $host = (string) config('app.website_preview_host');
        if ($host === '' || $this->preview_code === null || $this->activePrimaryDomain() !== null) {
            return null;
        }

        return 'https://'.$host.'/preview'.$this->preview_code.($slug === null || $slug === '' ? '' : '/'.$slug);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function pages(): HasMany
    {
        return $this->hasMany(WebsitePage::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(WebsiteRevision::class);
    }

    public function assets(): HasMany
    {
        return $this->hasMany(WebsiteAsset::class);
    }

    public function forms(): HasMany
    {
        return $this->hasMany(WebsiteForm::class);
    }

    public function domains(): HasMany
    {
        return $this->hasMany(WebsiteDomain::class);
    }

    public function publishedRevision(): BelongsTo
    {
        return $this->belongsTo(WebsiteRevision::class, 'published_revision_id');
    }

    /**
     * `template_key` is a nullable string reference, not a foreign key
     * (WebsiteTemplate migration docblock) — a template may be
     * deactivated without breaking a Website that already used it, so
     * this deliberately does not scope to `is_active`.
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(WebsiteTemplate::class, 'template_key', 'key');
    }

    public function guidedGenerationAttempts(): HasMany
    {
        return $this->hasMany(WebsiteGuidedGenerationAttempt::class);
    }

    public function questionnaireResponses(): HasMany
    {
        return $this->hasMany(QuestionnaireResponse::class);
    }

    /**
     * The one domain, if any, that actually serves this Website's
     * content — every other Active domain for it is an alias that
     * redirects here (App\Http\Middleware\ResolveCustomDomainWebsite).
     * The single canonical-URL source for both the custom-domain
     * renderer and the platform-path renderer, so a business's content
     * never has two different "correct" addresses at once.
     */
    public function activePrimaryDomain(): ?WebsiteDomain
    {
        return $this->domains()
            ->where('is_primary', true)
            ->where('status', WebsiteDomainStatus::Active->value)
            ->first();
    }
}
