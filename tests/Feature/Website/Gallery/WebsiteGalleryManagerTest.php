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
