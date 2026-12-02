<?php

namespace Tests\Feature\Website\Gallery;

use App\Enums\Website\WebsiteAssetPurpose;
use App\Library\Website\Gallery\WebsiteGalleryManager;
use App\Models\WebsiteAsset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Website\Concerns\CreatesWebsiteFixtures;
use Tests\TestCase;

/**
 * Website Builder redesign — proves the v1 gallery step's reorder/cover
 * mechanics (multi-upload itself just loops the already-tested
 * WebsiteAssetUploadService, so is not re-proven here).
 */
class WebsiteGalleryManagerTest extends TestCase
{
    use RefreshDatabase;
    use CreatesWebsiteFixtures;

    private function asset($website, int $sortOrder = 0, WebsiteAssetPurpose $purpose = WebsiteAssetPurpose::Gallery): WebsiteAsset
    {
        return WebsiteAsset::create([
            'website_id' => $website->id,
            'disk' => 'public',
            'path' => 'images/websites/' . $website->uid . '/' . uniqid('', true) . '.png',
            'mime_type' => 'image/png',
            'size' => 1024,
            'sort_order' => $sortOrder,
            'purpose' => $purpose->value,
        ]);
    }

    public function test_the_large_gallery_limit_belongs_only_to_the_luxury_reference_template(): void
    {
        [, $business] = $this->entitledTenant();
        $website = $this->createWebsite($business);

        $website->template_key = 'photo_booth_reference_kaleb';
        $this->assertSame(100, WebsiteGalleryManager::maxGalleryFor($website));

        foreach (['photo_booth_reference_booths', 'photo_booth_reference_greenbelt', null, ''] as $other) {
            $website->template_key = $other;
            $this->assertSame(24, WebsiteGalleryManager::maxGalleryFor($website), 'Every other template keeps the 24 photo limit.');
        }
        $this->assertSame(24, WebsiteGalleryManager::maxGalleryFor(null));
        $this->assertSame(24, WebsiteGalleryManager::MAX_GALLERY_ASSETS);
    }

    public function test_an_animated_gif_is_accepted_only_as_an_award_badge_and_is_stored_byte_for_byte(): void
    {
        [, $business] = $this->entitledTenant();
        $website = $this->createWebsite($business);
        $path = __DIR__ . '/fixtures/animated-badge.gif';
        $source = file_get_contents($path);
        $timing = function (string $gif): array {
            preg_match_all('/\x21\xF9\x04.(..)/s', $gif, $m);

            return array_map(fn (string $d) => unpack('v', $d)[1], $m[1]);
        };
        $this->assertSame([10, 20, 30], $timing($source), 'fixture: three frames, 100/200/300 ms');

        $manager = app(WebsiteGalleryManager::class);
        $file = fn () => new \Illuminate\Http\UploadedFile($path, 'badge.gif', 'image/gif', null, true);

        $asset = $manager->uploadMany($website, [$file()], WebsiteAssetPurpose::Gallery, 'award_badge')[0];
        $stored = file_get_contents(public_path($asset->path));
        $this->assertSame('image/gif', $asset->mime_type);
        $this->assertSame(hash('sha256', $source), hash('sha256', $stored), 'delivered byte for byte');
        $this->assertSame([10, 20, 30], $timing($stored), 'every frame keeps its delay');

        $this->expectException(\App\Exceptions\Website\InvalidWebsiteAssetException::class);
        $manager->uploadMany($website, [$file()], WebsiteAssetPurpose::Gallery, null);
    }

    public function test_an_owner_supplied_rendition_is_stored_as_uploaded_for_the_same_picture_only(): void
    {
        [, $business] = $this->entitledTenant();
        $website = $this->createWebsite($business);
        $manager = app(WebsiteGalleryManager::class);
        $tmp = sys_get_temp_dir();
        $image = function (int $w, int $h, string $kind) use ($tmp): \Illuminate\Http\UploadedFile {
            $im = imagecreatetruecolor($w, $h);
            imagefill($im, 0, 0, imagecolorallocate($im, 200, 40, 40));
            $path = tempnam($tmp, 'rend') . '.' . $kind;
            $kind === 'webp' ? imagewebp($im, $path, 80) : imagepng($im, $path);

            return new \Illuminate\Http\UploadedFile($path, 'r.' . $kind, 'image/' . $kind, null, true);
        };

        $asset = $manager->uploadMany($website, [$image(120, 80, 'png')], WebsiteAssetPurpose::Gallery)[0];

        $file = $image(60, 40, 'webp');
        $bytes = file_get_contents($file->getRealPath());
        $stored = $manager->attachRendition($website, $asset, $file);
        $this->assertSame(['w' => 60, 'h' => 40], ['w' => $stored['w'], 'h' => $stored['h']]);
        $this->assertSame(hash('sha256', $bytes), hash('sha256', file_get_contents(public_path($stored['path']))), 'delivered byte for byte');
        $this->assertSame([60], array_column(app(\App\Library\Website\Media\ImageVariants::class)->supplied($asset->path), 'w'));
        $this->assertSame([60], array_column(\App\Library\Website\Media\ResponsiveImage::renditionsFor($asset->path), 'w'));
        $this->assertNotContains(60, array_column(app(\App\Library\Website\Media\ImageVariants::class)->existing($asset->path), 'w'), 'a supplied rendition is never mistaken for a platform derivative');

        $html = (string) \App\Library\Website\Media\ResponsiveImage::tag(['url' => 'http://x/o.png', 'width' => 120, 'height' => 80, 'renditions' => \App\Library\Website\Media\ResponsiveImage::renditionsFor($asset->path)], '100vw', ['rendition_sizes' => '(max-width: 767px) 60px, 120px']);
        $this->assertStringContainsString(' 60w, http://x/o.png 120w', $html);
        $this->assertStringContainsString('src="http://x/o.png"', $html, 'the original stays the fallback');
        $plain = (string) \App\Library\Website\Media\ResponsiveImage::tag(['url' => 'http://x/o.png', 'width' => 120, 'height' => 80, 'renditions' => \App\Library\Website\Media\ResponsiveImage::renditionsFor($asset->path)], '100vw');
        $this->assertStringNotContainsString('srcset', $plain, 'a surface that does not ask for renditions renders exactly as before');

        foreach ([[$image(60, 60, 'webp'), 'proportions'], [$image(60, 40, 'png'), 'WebP']] as [$bad, $why]) {
            try {
                $manager->attachRendition($website, $asset, $bad);
                $this->fail("a rendition with wrong {$why} was accepted");
            } catch (\App\Exceptions\Website\InvalidWebsiteAssetException) {
                $this->addToAssertionCount(1);
            }
        }

        // One file per width, never removed: the same size replaces in place, a different height at a supplied width is refused (a published revision may reference the file).
        $manager->attachRendition($website, $asset, $image(600, 400, 'webp'));
        $manager->attachRendition($website, $asset, $image(600, 400, 'webp'));
        try {
            $manager->attachRendition($website, $asset, $image(600, 401, 'webp'));
            $this->fail('a different height at an existing width was accepted');
        } catch (\App\Exceptions\Website\InvalidWebsiteAssetException $e) {
            $this->assertStringContainsString('already exists', $e->getMessage());
        }
        $this->assertSame([60, 600], array_column(app(\App\Library\Website\Media\ImageVariants::class)->supplied($asset->path), 'w'));
        $this->assertCount(2, glob(public_path(dirname($asset->path) . '/v/' . pathinfo($asset->path, PATHINFO_FILENAME) . '-r*.webp')));

        // The quota counts supplied renditions, and replacing a width adds only the difference.
        $suppliedBytes = array_sum(array_map(fn ($r) => filesize(public_path($r['path'])), app(\App\Library\Website\Media\ImageVariants::class)->supplied($asset->path)));
        $asset->forceFill(['size' => WebsiteGalleryManager::MAX_TOTAL_UPLOAD_BYTES - $suppliedBytes - 10])->save();
        $manager->attachRendition($website, $asset, $image(60, 40, 'webp'));          // same width: a replacement, still within the limit
        try {
            $manager->attachRendition($website, $asset, $image(90, 60, 'webp'));      // a new width pushes the total over the limit
            $this->fail('a rendition beyond the storage limit was accepted');
        } catch (\App\Exceptions\Website\InvalidWebsiteAssetException $e) {
            $this->assertStringContainsString('storage limit', $e->getMessage());
        }

        $other = $this->createWebsite($this->entitledTenant()[1]);
        $this->expectException(\App\Exceptions\Website\InvalidWebsiteAssetException::class);
        $manager->attachRendition($other, $asset, $image(60, 40, 'webp'));
    }

    public function test_reorder_rewrites_every_assets_sort_order_to_the_given_position(): void
    {
        [, $business] = $this->entitledTenant();
        $website = $this->createWebsite($business);
        $a = $this->asset($website, 0);
        $b = $this->asset($website, 1);
        $c = $this->asset($website, 2);

        app(WebsiteGalleryManager::class)->reorder($website, WebsiteAssetPurpose::Gallery, [$c->uid, $a->uid, $b->uid]);

        $this->assertSame(0, $c->fresh()->sort_order);
        $this->assertSame(1, $a->fresh()->sort_order);
        $this->assertSame(2, $b->fresh()->sort_order);
    }

    public function test_reorder_refuses_a_list_missing_one_of_the_websites_assets(): void
    {
        [, $business] = $this->entitledTenant();
        $website = $this->createWebsite($business);
        $a = $this->asset($website, 0);
        $this->asset($website, 1);

        $this->expectException(\App\Exceptions\Website\InvalidWebsiteAssetException::class);
        app(WebsiteGalleryManager::class)->reorder($website, WebsiteAssetPurpose::Gallery, [$a->uid]);
    }

    public function test_reorder_refuses_a_foreign_assets_uid(): void
    {
        [, $business] = $this->entitledTenant();
        $website = $this->createWebsite($business);
        [, $otherBusiness] = $this->entitledTenant();
        $otherWebsite = $this->createWebsite($otherBusiness);
        $foreign = $this->asset($otherWebsite, 0);
        $mine = $this->asset($website, 0);

        $this->expectException(\App\Exceptions\Website\InvalidWebsiteAssetException::class);
        app(WebsiteGalleryManager::class)->reorder($website, WebsiteAssetPurpose::Gallery, [$foreign->uid]);
    }

    public function test_setting_a_cover_clears_any_prior_cover(): void
    {
        [, $business] = $this->entitledTenant();
        $website = $this->createWebsite($business);
        $a = $this->asset($website, 0);
        $b = $this->asset($website, 1);
        $manager = app(WebsiteGalleryManager::class);

        $manager->setCover($website, $a);
        $this->assertTrue($a->fresh()->is_cover);

        $manager->setCover($website, $b);
        $this->assertFalse($a->fresh()->is_cover, 'Setting a new cover must clear the prior one — only one cover at a time.');
        $this->assertTrue($b->fresh()->is_cover);
    }

    public function test_setting_a_cover_on_a_foreign_asset_is_refused(): void
    {
        [, $business] = $this->entitledTenant();
        $website = $this->createWebsite($business);
        [, $otherBusiness] = $this->entitledTenant();
        $otherWebsite = $this->createWebsite($otherBusiness);
        $foreign = $this->asset($otherWebsite, 0);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        app(WebsiteGalleryManager::class)->setCover($website, $foreign);
    }

    /**
     * Independent-review correction round 2 — updating title/category
     * must refresh an AUTOGENERATED alt text (never one the owner
     * explicitly typed) so the deterministic policy stays truthful after
     * metadata changes.
     */
    public function test_updating_title_refreshes_an_autogenerated_alt_text(): void
    {
        [, $business] = $this->entitledTenant(['name' => 'Snap Booth Co']);
        $website = $this->createWebsite($business);
        $asset = $this->asset($website);
        $asset->forceFill(['alt_text' => 'Snap Booth Co', 'alt_text_is_custom' => false])->save();

        app(WebsiteGalleryManager::class)->setTitleAndCategory($website, $asset, WebsiteAssetPurpose::Gallery, 'Open-air booth in action', null);

        $this->assertSame('Open-air booth in action', $asset->fresh()->alt_text);
        $this->assertFalse($asset->fresh()->alt_text_is_custom);
    }

    public function test_an_explicit_user_alt_text_is_never_overwritten_by_a_later_metadata_update(): void
    {
        [, $business] = $this->entitledTenant();
        $website = $this->createWebsite($business);
        $asset = $this->asset($website);

        app(WebsiteGalleryManager::class)->setTitleAndCategory($website, $asset, WebsiteAssetPurpose::Gallery, 'Some title', null, 'My own hand-written alt text');
        $this->assertSame('My own hand-written alt text', $asset->fresh()->alt_text);
        $this->assertTrue($asset->fresh()->alt_text_is_custom);

        // A LATER metadata update with no new custom alt text must leave
        // the owner's own explicit text alone.
        app(WebsiteGalleryManager::class)->setTitleAndCategory($website, $asset->fresh(), WebsiteAssetPurpose::Gallery, 'A different title', 'a-category');

        $this->assertSame('My own hand-written alt text', $asset->fresh()->alt_text, 'An explicitly user-edited alt text must never be silently regenerated.');
    }
}
