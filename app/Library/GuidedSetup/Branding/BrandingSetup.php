<?php

namespace App\Library\GuidedSetup\Branding;

use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Website\WebsiteAssetPurpose;
use App\Library\Entitlement\EntitlementManager;
use App\Library\ExternalSite\SafeFetcher;
use App\Library\GuidedSetup\EventLog;
use App\Library\GuidedSetup\SuggestionStore;
use App\Library\Website\Design\BrandColors;
use App\Library\Website\Design\WebsiteLookService;
use App\Library\Website\WebsiteAssetUploadService;
use App\Library\Website\WebsiteStarterDesigns;
use App\Library\Website\WebsiteStarterDraftService;
use App\Models\Business;
use App\Models\GuidedSetupFile;
use App\Models\GuidedSetupSession;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteAsset;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * Puts the logo and colours the owner approves where MotionGrove already reads them: the Business's Website look.
 * The website, customer emails and documents all take their identity from there, so one approval covers them.
 *
 * A published website keeps its frozen look until the owner publishes again. An agency's white-label settings are a
 * different thing (the client's app chrome) and are never touched. Existing branding is only replaced when the owner
 * ticks that they want it replaced.
 */
final class BrandingSetup
{
    private const MAX_LOGO_BYTES = 2_000_000;

    /** Decoded in PHP for the preview colour, so the pixel count is bounded as well as each side. */
    private const MAX_LOGO_PIXELS = 9_000_000;

    private const MIMES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    public function __construct(
        private readonly SuggestionStore $suggestions,
        private readonly SafeFetcher $fetcher,
        private readonly WebsiteAssetUploadService $assets,
        private readonly WebsiteLookService $look,
        private readonly WebsiteStarterDraftService $websites,
        private readonly EntitlementManager $entitlements,
        private readonly EventLog $events,
        private readonly \App\Library\GuidedSetup\Configure\FieldGuard $guard,
    ) {
    }

    /** @return array{logos: list<array<string, mixed>>, colors: list<string>, files: \Illuminate\Support\Collection, current: array{logo: ?string, color: ?string, secondary: ?string}} */
    public function options(GuidedSetupSession $session): array
    {
        $files = $session->files()->where('kind', 'logo')->get();
        $colors = $this->suggestions->live($session, 'brand.color')->map(fn ($s) => BrandColors::normalize((string) $s->value['text']))->filter()->unique()->values();

        if ($colors->isEmpty() && $files->isNotEmpty()) {
            $colors = collect(array_filter([$this->dominantColor($files->last()->bytes())]));
        }

        return [
            'logos' => $this->suggestions->live($session, 'brand.logo')->map(fn ($s) => ['url' => (string) $s->value['text'], 'evidence' => (string) $s->evidence])->values()->all(),
            'colors' => $colors->take(4)->all(),
            'files' => $files,
            'current' => $this->current($session->business),
        ];
    }

    /** @return array{logo: ?string, color: ?string, secondary: ?string} */
    public function current(?Business $business): array
    {
        $website = $business === null ? null : Website::query()->where('business_id', $business->id)->first();
        $theme = is_array($website?->theme) ? $website->theme : [];
        $logo = isset($theme['logo_asset_uid']) ? WebsiteAsset::query()->where('website_id', $website->id)->where('uid', $theme['logo_asset_uid'])->first() : null;

        return ['logo' => $logo?->url(), 'color' => $theme['brand_color'] ?? null, 'secondary' => $theme['secondary_brand_color'] ?? null];
    }

    /** Fetch a logo we found, so it can be shown from our own server before anything is applied. */
    public function fetchLogo(GuidedSetupSession $session, string $url): GuidedSetupFile
    {
        $known = $this->suggestions->live($session, 'brand.logo')->contains(fn ($s) => $s->value['text'] === $url);

        if (! $known) {
            throw new InvalidArgumentException('That logo is not one we found.');
        }

        $result = $this->fetcher->fetch($url, [(string) parse_url($url, PHP_URL_HOST)], 'image/png,image/jpeg,image/webp,image/gif', ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], self::MAX_LOGO_BYTES);

        if ($result->error !== null || $result->status !== 200) {
            throw new InvalidArgumentException('That logo could not be downloaded. Upload your logo file instead.');
        }

        return $this->keep($session, $result->body, basename((string) parse_url($url, PHP_URL_PATH)) ?: 'logo', $url);
    }

    public function uploadLogo(GuidedSetupSession $session, UploadedFile $file): GuidedSetupFile
    {
        if ($file->getSize() > self::MAX_LOGO_BYTES) {
            throw new InvalidArgumentException('Use a logo file under 2 MB.');
        }

        return $this->keep($session, (string) file_get_contents($file->getRealPath()), $file->getClientOriginalName(), null);
    }

    /**
     * @param  array{logo?: ?string, color?: ?string, secondary?: ?string, replace?: bool}  $choices  logo is a held file's uid
     * @return list<string> what was applied
     */
    public function apply(User $actor, GuidedSetupSession $session, array $choices): array
    {
        return $this->guard->writing(fn () => $this->write($actor, $session, $choices));
    }

    private function write(User $actor, GuidedSetupSession $session, array $choices): array
    {
        $business = $session->business;

        if ($business === null) {
            throw new InvalidArgumentException('Build your account first, then apply your branding.');
        }

        if (! $this->entitlements->decide($business->workspace, $business, PlatformFeature::WebsiteGeneration->value, (int) $actor->id)->allowed) {
            throw new InvalidArgumentException('Branding is stored with your website, which your plan does not include.');
        }

        $file = empty($choices['logo']) ? null : $session->files()->where('kind', 'logo')->where('uid', $choices['logo'])->first();
        $color = BrandColors::normalize((string) ($choices['color'] ?? ''));
        $secondary = BrandColors::normalize((string) ($choices['secondary'] ?? ''));

        if ($file === null && $color === null && $secondary === null) {
            throw new InvalidArgumentException('Choose a logo or a colour to apply.');
        }

        $current = $this->current($business);
        $replaces = ($file !== null && $current['logo'] !== null)
            || ($color !== null && $current['color'] !== null && strcasecmp($color, $current['color']) !== 0)
            || ($secondary !== null && $current['secondary'] !== null && strcasecmp($secondary, $current['secondary']) !== 0);

        if ($replaces && empty($choices['replace'])) {
            throw new InvalidArgumentException('You already have branding. Tick "replace my current branding" to change it.');
        }

        // A draft only: nothing is published by this.
        $website = Website::query()->where('business_id', $business->id)->first()
            ?? $this->websites->create($business, (string) array_key_first(WebsiteStarterDesigns::all()));
        $applied = [];

        if ($color !== null) {
            $this->look->setBrandColor($website, $color);
            $applied[] = 'brand colour';
        }

        if ($secondary !== null) {
            $this->look->setSecondaryColor($website->refresh(), $secondary);
            $applied[] = 'second colour';
        }

        if ($file !== null) {
            $path = tempnam(sys_get_temp_dir(), 'gs-logo-');

            try {
                file_put_contents($path, $file->bytes());
                $asset = $this->assets->store($website->refresh(), new UploadedFile($path, $file->name ?? 'logo', $file->mime, null, true), $business->name.' logo', WebsiteAssetPurpose::Logo);
            } finally {
                @unlink($path);
            }

            $fresh = $website->refresh();
            $fresh->forceFill(['theme' => array_merge($fresh->theme ?? [], ['logo_asset_uid' => $asset->uid])])->save();
            $applied[] = 'logo';
        }

        $this->events->record($session, 'branding_applied', ['items' => $applied, 'replaced' => $replaces]);

        return $applied;
    }

    private function keep(GuidedSetupSession $session, string $bytes, string $name, ?string $url): GuidedSetupFile
    {
        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);

        if ($info === false || ! in_array($info['mime'], self::MIMES, true) || $info[0] > 4000 || $info[1] > 4000 || $info[0] * $info[1] > self::MAX_LOGO_PIXELS || $info[0] < 16 || $info[1] < 16) {
            throw new InvalidArgumentException('A logo needs to be a PNG, JPG, WebP or GIF picture between 16 and 4000 pixels.');
        }

        $hash = hash('sha256', $bytes);

        return $session->files()->where('kind', 'logo')->where('content_hash', $hash)->first()
            ?? tap(GuidedSetupFile::create([
                'session_id' => $session->id, 'kind' => 'logo', 'mime' => $info['mime'], 'name' => mb_substr($name, 0, 190),
                'bytes_base64' => base64_encode($bytes), 'width' => $info[0], 'height' => $info[1], 'source_url' => $url, 'content_hash' => $hash,
            ]), function () use ($session): void {
                // Only the latest few candidates are worth keeping.
                $session->files()->where('kind', 'logo')->pluck('id')->reverse()->slice(4)->each(fn ($id) => GuidedSetupFile::whereKey($id)->delete());
            });
    }

    /** The strongest saturated colour in the logo, or null for a black-and-white one. */
    private function dominantColor(string $bytes): ?string
    {
        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            return null;
        }

        $small = imagescale($image, 40, 40);
        $counts = [];

        for ($x = 0; $x < imagesx($small); $x++) {
            for ($y = 0; $y < imagesy($small); $y++) {
                $pixel = imagecolorsforindex($small, imagecolorat($small, $x, $y));
                [$r, $g, $b] = [$pixel['red'], $pixel['green'], $pixel['blue']];

                if ($pixel['alpha'] < 64 && max($r, $g, $b) - min($r, $g, $b) > 50 && max($r, $g, $b) > 40) {
                    $key = sprintf('#%02x%02x%02x', ($r >> 4) * 17, ($g >> 4) * 17, ($b >> 4) * 17);
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            }
        }

        arsort($counts);

        return array_key_first($counts);
    }
}
