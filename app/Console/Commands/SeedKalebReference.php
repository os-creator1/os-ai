<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\QuestionnaireResponse;
use App\Models\Website;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\Concerns\InteractsWithAuthentication;
use Illuminate\Foundation\Testing\Concerns\InteractsWithContainer;
use Illuminate\Foundation\Testing\Concerns\InteractsWithSession;
use Illuminate\Foundation\Testing\Concerns\MakesHttpRequests;
use Illuminate\Http\UploadedFile;

/**
 * Fills the guided Photo Booth setup of ONE existing business with a reference's inputs (default Kaleb; `--inputs=ModernMoments` for another;
 * the same answers, photos, per-page content and colours the acceptance test enters), by driving the real wizard routes in-process as the business's owner. It does NOT click Generate.
 *
 * Dry-run by default (nothing is written). `--apply` writes. It only adds or overwrites wizard answers and uploads photos for that business.
 *
 *   php artisan website:seed-kaleb <business-uid> --assets=/path/to/assets [--inputs=Kaleb|ModernMoments] [--apply] [--replace]
 *
 * A business that already has a generated website cannot be filled in (the wizard sends it to the studio). Pass --replace to DELETE that
 * site (its pages, revisions, assets, forms and domains cascade) in one transaction before filling the wizard; without it the command stops.
 */
class SeedKalebReference extends Command
{
    private SeedKalebHttp $http;

    protected $signature = 'website:seed-kaleb {business : Business uid} {--assets= : Folder with the photos and SHA256SUMS} {--inputs=Kaleb : Which inputs to enter: the <Name> of tests/Support/WebsiteAcceptance/<Name>ReferenceInputs.php (Kaleb, ModernMoments)} {--apply : Write (default is a dry run)} {--replace : DELETE the business\'s existing generated website first (required when it already has one)}';

    protected $description = 'Fill a business\'s guided website setup with the Kaleb reference inputs (dry run unless --apply).';

    /** @var \Illuminate\Contracts\Foundation\Application */
    protected $app;

    private Business $business;

    private string $workspaceUid = '';

    private string $assets = '';

    /** @var array<string, string> */
    private array $pagePhotoUids = [];

    /** @var class-string the inputs class being entered (resolved from --inputs) */
    private string $inputs = \Tests\Support\WebsiteAcceptance\KalebReferenceInputs::class;

    public function handle(): int
    {
        $this->app = $this->laravel;
        $name = (string) $this->option('inputs');
        if (! preg_match('/^[A-Za-z][A-Za-z0-9]*$/', $name)) {
            $this->error('--inputs must be a plain name such as Kaleb or ModernMoments.');

            return self::FAILURE;
        }
        $inputsFile = base_path('tests/Support/WebsiteAcceptance/' . $name . 'ReferenceInputs.php');
        if (! is_file($inputsFile)) {
            $this->error('tests/Support/WebsiteAcceptance/' . $name . 'ReferenceInputs.php is missing from this checkout.');

            return self::FAILURE;
        }
        // Production installs without dev autoloading, so the Tests\ namespace is not resolvable there: load the base inputs
        // (whose helpers the other inputs files reuse) by path before the named one.
        $baseInputs = base_path('tests/Support/WebsiteAcceptance/KalebReferenceInputs.php');
        if (is_file($baseInputs)) {
            require_once $baseInputs;
        }
        require_once $inputsFile;
        $this->inputs = '\\Tests\\Support\\WebsiteAcceptance\\' . $name . 'ReferenceInputs';
        if (! method_exists($this->inputs, 'all')) {
            $this->error($this->inputs . ' has no all() method.');

            return self::FAILURE;
        }

        $this->assets = rtrim((string) $this->option('assets'), '/');
        if ($this->assets === '' || ! is_file($this->assets . '/SHA256SUMS')) {
            $this->error('--assets must point at the folder that contains the photos and SHA256SUMS.');

            return self::FAILURE;
        }

        $this->business = Business::query()->where('uid', $this->argument('business'))->firstOrFail();
        $this->workspaceUid = (string) $this->business->workspace()->firstOrFail()->uid;
        $customer = $this->business->customer()->firstOrFail();
        $in = ($this->inputs)::all();
        $theme = $this->theme($in);
        if ($theme === null) {
            return self::FAILURE;
        }

        $files = $this->allFiles($in);
        $missing = array_values(array_filter($files, fn (string $f) => ! is_file($this->assets . '/' . $f)));
        $this->info(sprintf('Business %s (%s): %d photos needed, %d missing from the folder.', $this->business->name ?? '', $this->business->uid, count($files), count($missing)));
        foreach ($missing as $name) {
            $this->warn('  missing: ' . $name);
        }
        if ($missing !== []) {
            $this->error('Refusing to continue: every photo must be present and match SHA256SUMS.');

            return self::FAILURE;
        }
        foreach ($files as $name) {
            $this->verified($name);
        }
        $this->info('All photos match SHA256SUMS.');

        $existing = Website::where('business_id', $this->business->id)->first();
        $generated = $existing !== null && ($existing->published_revision_id !== null || $existing->pages()->exists());
        if ($generated && ! $this->option('replace')) {
            $this->error(sprintf('This business already has a generated website (%s, %d pages). The wizard cannot fill it in. Re-run with --replace to DELETE that site first.', $existing->public_id, $existing->pages()->count()));

            return self::FAILURE;
        }
        if ($generated) {
            $this->warn(sprintf('--replace: %s website %s (%d pages, %d assets) %s deleted.', (string) ($existing->status->value ?? $existing->status), $existing->public_id, $existing->pages()->count(), $existing->assets()->count(), $this->option('apply') ? 'will be' : 'would be'));
            $articles = \Illuminate\Support\Facades\DB::table('website_articles')->where('website_id', $existing->id)->count();
            if ($articles > 0) {
                $this->warn(sprintf('  including %d blog article(s).', $articles));
            }
        }

        // An inputs class may declare what it is still missing (copy or photos not captured yet): never write a half-empty site.
        $missingCopy = method_exists($this->inputs, 'missingCopy') ? ($this->inputs)::missingCopy() : [];
        if ($missingCopy !== []) {
            $this->warn('These inputs are not complete yet:');
            foreach ($missingCopy as $line) {
                $this->warn('  - ' . $line);
            }
            if ($this->option('apply')) {
                $this->error('Refusing to --apply incomplete inputs.');

                return self::FAILURE;
            }
        }

        if (! $this->option('apply')) {
            $this->line(sprintf(
                'Dry run: nothing was written. It would enter the wizard steps (business, location, %d cities, %d booth service(s), %d event type(s), %s about, FAQ, reviews), upload %d gallery photos, %d badges, %d icons, the logo and the per-page photos, save page content for %d page(s) and %d legal document(s)%s. Add --apply to write.',
                count($in['cities']), count($this->booths($in)), count($in['events']), ! empty($in['features']) || ! empty($in['backdrop_catalog']) ? 'backdrops,' : 'no backdrops,',
                count($in['gallery']), count($in['badges'] ?? []), count($in['icons'] ?? []), count($in['page_content'] ?? []), count($in['legal'] ?? []),
                $theme === [] ? '' : ', and set the colours ' . json_encode($theme)
            ));

            return self::SUCCESS;
        }

        if ($generated) {
            // The database refuses to delete a site that still has blog articles (or their retired-slug history), so those go first,
            // all inside one transaction: either the whole old site is gone or nothing is.
            \Illuminate\Support\Facades\DB::transaction(function () use ($existing): void {
                \Illuminate\Support\Facades\DB::table('website_article_slug_history')->where('website_id', $existing->id)->delete();
                \Illuminate\Support\Facades\DB::table('website_articles')->where('website_id', $existing->id)->delete();
                $existing->delete();
            });
            $this->warn('Old website deleted.');
        }

        $this->http = new SeedKalebHttp($this->laravel);
        $this->http->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class, \App\Http\Middleware\VerifyCsrfToken::class]);
        $customer->user->forceFill(['email_verified_at' => $customer->user->email_verified_at ?? now()])->save();
        $this->http->withSession(['permissions' => collect(['access_backend', 'website'])]);
        $this->http->actingAs($customer->user);
        if ($this->http->get($this->url('start'))->getStatusCode() >= 400) {
            $this->error('The wizard did not open for this business (is Website enabled for its workspace?).');

            return self::FAILURE;
        }
        if (QuestionnaireResponse::where('business_id', $this->business->id)->where('status', 'in_progress')->doesntExist()) {
            $this->error('The wizard opened but did not start a setup session for this business, so nothing was written. Stopping.');

            return self::FAILURE;
        }

        $this->build($in);
        $this->info('Done. Open the business\'s website setup and click Generate (nothing was generated or published).');

        return self::SUCCESS;
    }

    /** @return array<int, string> */
    private function allFiles(array $in): array
    {
        $files = array_merge($in['gallery'], $in['badges'] ?? [], $in['icons'] ?? [], array_filter([$in['closing_background'] ?? null, $in['logo'] ?? null]));
        foreach ($this->booths($in) as $b) {
            $files = array_merge($files, [$b['cover']], $b['extras'] ?? []);
        }
        foreach (array_merge($in['features'] ?? [], $in['backdrop_catalog'] ?? []) as $f) {
            $files[] = $f['photo'];
        }
        $files = array_merge($files, $this->pagePhotoFiles($in['page_content'] ?? []), $in['gallery_page'] ?? []);

        // A blank file name is an unsupplied photo, not a file to look for: missingCopy() reports it; the folder check must not.
        return array_values(array_unique(array_filter($files, fn ($f) => is_string($f) && $f !== '')));
    }

    private function verified(string $name): string
    {
        $path = $this->assets . '/' . $name;
        $sums = [];
        foreach (file($this->assets . '/SHA256SUMS', FILE_IGNORE_NEW_LINES) as $line) {
            [$sum, $file] = array_pad(preg_split('/\s+/', trim($line), 2), 2, null);
            if ($file !== null && $sum !== '') {
                $sums[ltrim($file, '*')] = $sum;
            }
        }
        if (! isset($sums[$name])) {
            throw new \RuntimeException("asset {$name} has no entry in SHA256SUMS");
        }
        if (! is_file($path) || $sums[$name] !== hash_file('sha256', $path)) {
            throw new \RuntimeException("asset {$name} is missing or does not match SHA256SUMS");
        }

        return $path;
    }

    private function file(string $name): UploadedFile
    {
        $path = $this->verified($name);

        return new UploadedFile($path, $name, mime_content_type($path) ?: 'image/jpeg', null, true);
    }

    private function url(string $name, ?string $step = null): string
    {
        $params = [$this->workspaceUid, $this->business->uid];
        if ($step !== null) {
            $params[] = $step;
        }

        return route('customer.workspaces.businesses.website.setup.' . $name, $params);
    }

    private function session(): QuestionnaireResponse
    {
        return QuestionnaireResponse::where('business_id', $this->business->id)->where('status', 'in_progress')->firstOrFail();
    }

    private function jpost(string $url, array $data = [])
    {
        $response = $this->http->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])->post($url, $data);
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException("POST {$url} failed (" . $response->getStatusCode() . '): ' . substr((string) $response->getContent(), 0, 600));
        }

        return $response;
    }

    private function step(string $key, array $payload)
    {
        $this->line('  step ' . $key);

        $response = $this->jpost($this->url('autosave', $key), $payload + ['answers_revision' => $this->session()->answers_revision, '__present' => [$key]]);
        if ($response->getStatusCode() >= 300) {
            $this->warn('    ! ' . $key . ' was not saved (' . $response->getStatusCode() . '): ' . mb_substr((string) $response->getContent(), 0, 300));
        }

        return $response;
    }

    private function photo(string $name): string
    {
        return (string) $this->jpost($this->url('backdrop-image.upload'), ['photo' => $this->file($name), 'name' => $name])->json('path');
    }

    /** @return array<int, string> asset uids */
    private function gallery(array $names, ?string $category = null, bool $cover = false): array
    {
        $uids = [];
        foreach ($names as $name) {
            $payload = ['photos' => [$this->file($name)]] + ($category !== null ? ['category_tag' => $category] : []);
            $response = $this->http->withHeaders(['Accept' => 'application/json'])->post($this->url('gallery.upload'), $payload);
            if ($response->getStatusCode() !== 200) {
                throw new \RuntimeException("gallery upload of {$name} failed: " . substr((string) $response->getContent(), 0, 600));
            }
            $uids[] = (string) $response->json('assets.0.uid');
        }
        if ($cover && $uids !== []) {
            $this->jpost(route('customer.workspaces.businesses.website.setup.gallery.update', [$this->workspaceUid, $this->business->uid, $uids[0]]), ['is_cover' => '1']);
        }

        return $uids;
    }

    private function build(array $in): void
    {
        $this->line('Entering the setup answers');
        $boothRows = [];
        foreach ($this->booths($in) as $i => $b) {
            $boothRows[] = ['key' => $b['key'] ?? ($i === 0 ? 'k-mirror' : 'k-' . $i), 'name' => $b['name'], 'description' => $b['description'], 'preset' => $b['preset'] ?? 'mirror', 'visible' => '1',
                'image_path' => $this->photo($b['cover']), 'extra_image_paths' => array_map(fn ($n) => $this->photo($n), $b['extras'] ?? [])];
        }
        // An event is a plain name (Kaleb: the preset follows its position) or ['name', 'description', 'preset'].
        $defaultPresets = ['weddings', 'corporate', 'private_parties'];
        $eventRows = array_map(function ($event, $i) use ($defaultPresets) {
            $event = is_array($event) ? $event : ['name' => $event];

            return ['key' => 'e-' . $i, 'name' => $event['name'], 'description' => $event['description'] ?? '', 'preset' => $event['preset'] ?? ($defaultPresets[$i] ?? 'private_parties'), 'visible' => '1'];
        }, $in['events'], array_keys($in['events']));
        $hasBackdrops = ! empty($in['features']) || ! empty($in['backdrop_catalog']);

        // Phone and email are required by the wizard. When the inputs state none, the business's own account values (which the wizard itself prefills) are used; nothing is invented.
        $this->jpost($this->url('autosave', 'business_name'), [
            'answers_revision' => $this->session()->answers_revision,
            '__present' => ['business_name', 'phone', 'email', 'logo'],
            's' => collect(['business_name' => $in['business']['name'], 'phone' => $in['business']['phone'] ?? $this->business->phone, 'email' => $in['business']['email'] ?? $this->business->email])->filter(fn ($v) => $v !== null && $v !== '')->map(fn ($v) => ['value' => $v])->all(),
        ]);
        $this->step('base_location', ['value' => $in['location']]);
        $this->step('service_area_cities', ['value' => $in['cities']]);
        $this->step('booth_services', ['items' => $boothRows]);
        $this->step('event_types', ['items' => $eventRows]);
        $this->step('pricing_strategy', ['value' => $in['pricing_strategy'] ?? 'custom_quote']);
        $this->step('photo_rights', ['value' => ['confirmed']]);
        $this->step('brand_personality', ['value' => $in['brand_personality'] ?? 'elegant']);
        $this->step('primary_cta', ['value' => $in['primary_cta'] ?? 'quote_request']);
        $this->step('contact_form_fields', ['value' => $in['contact_form_fields'] ?? ['name', 'phone', 'email', 'event_date', 'event_type', 'event_location', 'message']]);
        $this->step('offers_backdrops', ['value' => $hasBackdrops ? '1' : '0']);
        if ($hasBackdrops) {
            $this->step('backdrops', ['items' => array_merge(
                array_map(fn ($f, $i) => ['key' => 'b' . $i, 'name' => $f['name'], 'description' => $f['description'], 'category' => empty($in['backdrop_catalog']) ? 'backdrop' : 'package_example', 'image_path' => $this->photo($f['photo']), 'availability' => '1'], $in['features'] ?? [], array_keys($in['features'] ?? [])),
                array_map(fn ($f, $i) => ['key' => 'c' . $i, 'name' => $f['name'], 'description' => $f['description'], 'category' => 'backdrop', 'alt_text' => $f['alt'], 'image_path' => $this->photo($f['photo']), 'availability' => '1'], $in['backdrop_catalog'] ?? [], array_keys($in['backdrop_catalog'] ?? []))
            )]);
        }
        $this->step('about_story', ['value' => $in['about']]);
        $this->step('advantages', ['value' => []]);
        $this->step('testimonials', ['items' => $in['testimonials']]);
        $this->step('faq_items', ['items' => $in['faq']]);

        // The Luxury design must be the website's design before the large gallery is uploaded (its higher photo limit).
        Website::where('business_id', $this->business->id)->update(['template_key' => 'photo_booth_reference_kaleb']);
        $this->applyTheme($this->theme($in) ?? []);
        $this->line('Uploading gallery, badges, icons, logo');
        $this->gallery($in['gallery'], null, true);
        if (! empty($in['badges'])) {
            $this->gallery($in['badges'], 'award_badge');
        }
        if (! empty($in['icons'])) {
            $this->gallery($in['icons'], 'section_icon');
        }
        if (! empty($in['closing_background'])) {
            $this->gallery([$in['closing_background']], 'closing_background');
        }
        if (! empty($in['logo'])) {
            $this->jpost($this->url('logo.upload'), ['logo' => $this->file($in['logo']), 'logo_alt' => $in['business']['name']]);
        }
        foreach ($in['copy'] as $stepKey => $value) {
            if (is_string($value) && trim($value) === '') {
                continue; // a line the inputs leave blank keeps the wizard's own default
            }
            $this->step($stepKey, ['value' => $value]);
        }

        $this->pageContent($in, $boothRows, $eventRows);
        Website::where('business_id', $this->business->id)->update(['template_key' => 'photo_booth_reference_kaleb']);
        $this->applyTheme($this->theme($in) ?? []);
    }

    /** @return array<int, array<string, mixed>> the booth services: `booths` (a list), or the single Kaleb `booth` */
    private function booths(array $in): array
    {
        return array_values($in['booths'] ?? [$in['booth']]);
    }

    /** @return array<int, string> every photo file the page content refers to, once each */
    private function pagePhotoFiles(array $pages): array
    {
        return ($this->inputs)::pagePhotoFiles($pages);
    }

    /**
     * The colours the inputs ask for (`theme`: brand_color, secondary_brand_color and any BrandColors::PALETTE_KEYS), validated the way the
     * Look screen validates them. Returns null (after printing why) when one is not a plain hex colour; [] when the inputs set none.
     *
     * @return array<string, string>|null
     */
    private function theme(array $in): ?array
    {
        $out = [];
        $allowed = array_merge(['brand_color', 'secondary_brand_color'], \App\Library\Website\Design\BrandColors::PALETTE_KEYS);
        foreach ((array) ($in['theme'] ?? []) as $key => $value) {
            $hex = in_array($key, $allowed, true) ? \App\Library\Website\Design\BrandColors::normalize((string) $value) : null;
            if ($hex === null) {
                $this->error("theme.{$key} is not a known colour key or not a plain #rrggbb value.");

                return null;
            }
            $out[$key] = $hex;
        }

        return $out;
    }

    /** Writes the theme tokens onto the business's website through the same service the Look screen uses (Generate keeps them). */
    private function applyTheme(array $theme): void
    {
        if ($theme === []) {
            return;
        }
        $website = Website::where('business_id', $this->business->id)->firstOrFail();
        $look = app(\App\Library\Website\Design\WebsiteLookService::class);
        foreach ($theme as $key => $hex) {
            match ($key) {
                'brand_color' => $look->setBrandColor($website, $hex),
                'secondary_brand_color' => $look->setSecondaryColor($website, $hex),
                default => $look->setPaletteColor($website, $key, $hex),
            };
        }
        $this->line('  theme ' . json_encode($theme));
    }

    private function pageContent(array $in, array $boothRows, array $eventRows): void
    {
        $pages = $in['page_content'] ?? [];
        if ($pages !== []) {
            $this->line('Uploading per-page photos and saving page content');
            $files = array_values(array_unique(array_merge($this->pagePhotoFiles($pages), $in['gallery_page'] ?? [])));
            $shapes = method_exists($this->inputs, 'galleryPageShapes') ? ($this->inputs)::galleryPageShapes() : [];
            $uids = [];
            foreach ($files as $file) {
                $uids[$file] = $this->gallery([$file], isset($shapes[$file]) ? 'tile_' . $shapes[$file] : null)[0];
                foreach (['r900', 'r768'] as $rendition) {
                    $name = str_replace('-r1200.webp', "-{$rendition}.webp", $file);
                    if ($name !== $file && is_file($this->assets . '/' . $name)) {
                        $res = $this->http->withHeaders(['Accept' => 'application/json'])->post(route('customer.workspaces.businesses.website.setup.gallery.update', [$this->workspaceUid, $this->business->uid, $uids[$file]]), ['rendition' => $this->file($name)]);
                        if ($res->getStatusCode() !== 200) {
                            throw new \RuntimeException("rendition {$name} was refused: " . substr((string) $res->getContent(), 0, 400));
                        }
                    }
                }
            }
            $this->pagePhotoUids = $uids;
            $json = function (string $key) use ($pages, $uids): string {
                $c = $pages[$key] ?? [];
                foreach (array_merge(['hero_photo', 'cta_photo'], array_filter(array_keys($c), fn ($k) => str_starts_with($k, 'row_photo_') || str_starts_with($k, 'row_mobile_'))) as $photo) {
                    if (isset($c[$photo])) {
                        $c[$photo] = $uids[$c[$photo]];
                    }
                }
                foreach (['photos', 'booth_photos'] as $listKey) {
                    if (isset($c[$listKey])) {
                        $c[$listKey] = array_map(fn ($file) => $uids[$file], $c[$listKey]);
                    }
                }

                return json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            };
            $this->step('booth_services', ['items' => array_map(fn (array $row) => $row + ['page_content' => $json('booth:' . $row['name'])], $boothRows)]);
            $this->step('event_types', ['items' => array_map(fn (array $row) => $row + ['page_content' => $json('event:' . $row['name'])], $eventRows)]);
            $this->step('service_area_cities', [
                'value' => $in['cities'],
                'page_details' => array_map(fn (string $city) => $json('area:' . trim(explode(',', $city)[0])), $in['cities']),
            ]);
        }

        foreach ($in['legal'] ?? [] as $kind => $document) {
            foreach (['title', 'body'] as $part) {
                $this->step('legal_' . $kind . '_' . $part, ['value' => $document[$part]]);
            }
        }
    }
}

/** In-process HTTP client (kept out of the Command class: the trait's options() clashes with Command::options()). */
final class SeedKalebHttp
{
    use InteractsWithAuthentication, InteractsWithContainer, InteractsWithSession, MakesHttpRequests;

    public $app;

    public function __construct($app)
    {
        $this->app = $app;
    }
}
