<?php

namespace Tests\Unit\Website;

use App\Library\Website\Design\BrandColors;
use App\Library\Website\Setup\PageContent;
use Tests\Support\WebsiteAcceptance\KalebReferenceInputs;
use Tests\Support\WebsiteAcceptance\ModernMomentsReferenceInputs;
use Tests\TestCase;

/**
 * The Modern Moments inputs are complete, use only the customer's own words and photos, and every page's content is accepted by the real
 * PageContent rules (nothing is cut, refused or dropped). Needs no database and no photo pack.
 */
final class ModernMomentsReferenceInputsTest extends TestCase
{
    public function test_the_guard_passes_once_the_copy_is_filled(): void
    {
        $this->assertSame([], ModernMomentsReferenceInputs::missingCopy());
    }

    public function test_the_customers_shape_six_services_two_event_types_one_area_no_reviews(): void
    {
        $in = ModernMomentsReferenceInputs::all();
        $this->assertCount(6, $in['booths']);
        $this->assertSame(['Brand Activations', 'Weddings & Social'], array_column($in['events'], 'name'));
        $this->assertSame(['Orlando, FL'], $in['cities']);
        $this->assertSame([], $in['testimonials']);
        $this->assertSame('custom_quote', $in['pricing_strategy']);
        $this->assertSame('quote_request', $in['primary_cta']);
    }

    public function test_every_photo_is_one_of_the_captured_theocdn_files_and_the_badge_is_not_used(): void
    {
        $captured = json_decode((string) file_get_contents(base_path('docs/acceptance/modern-moments-build/captured-pages.json')), true)['photos'];
        $known = [];
        foreach ($captured as $url => $file) {
            if (str_contains($url, 'theocdn.com')) {
                $known[$file] = true;
            }
        }
        $in = ModernMomentsReferenceInputs::all();
        $files = array_merge($in['gallery'], $in['gallery_page'], [$in['logo']], ModernMomentsReferenceInputs::pagePhotoFiles($in['page_content']));
        foreach ($in['booths'] as $b) {
            $files[] = $b['cover'];
        }
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertArrayHasKey($file, $known, "{$file} is not a captured theocdn.com photo");
            $this->assertStringNotContainsString('Powered_By', $file);
        }
    }

    public function test_page_content_is_accepted_whole_by_the_real_page_content_rules(): void
    {
        $in = ModernMomentsReferenceInputs::all();
        $names = array_merge(array_column($in['booths'], 'name'), array_column($in['events'], 'name'), ['Orlando']);
        $this->assertCount(9, $in['page_content']);
        foreach ($in['page_content'] as $key => $content) {
            [, $name] = explode(':', $key, 2);
            $this->assertContains($name, $names, "{$key} names no booth, event or area");
            $owned = [];
            $mapped = $content;
            foreach (ModernMomentsReferenceInputs::pagePhotoFiles([$key => $content]) as $file) {
                $owned[] = 'uid-' . $file;
            }
            foreach (['hero_photo', 'cta_photo'] as $k) {
                if (isset($mapped[$k])) {
                    $mapped[$k] = 'uid-' . $mapped[$k];
                }
            }
            foreach (['photos', 'booth_photos'] as $k) {
                if (isset($mapped[$k])) {
                    $mapped[$k] = array_map(fn ($f) => 'uid-' . $f, $mapped[$k]);
                }
            }
            $clean = PageContent::normalize($mapped, $owned, $key);
            $this->assertEqualsCanonicalizing(array_keys($mapped), array_keys($clean), "{$key}: a field was dropped or cut");
            $fields = PageContent::fields();
            foreach ($mapped as $field => $value) {
                if (is_string($value) && ($fields[$field]['type'] ?? '') === 'text') {
                    $this->assertSame(trim($value), $clean[$field], "{$key}.{$field} was changed by the rules");
                }
            }
        }
    }

    public function test_no_other_business_text_and_the_theme_is_valid(): void
    {
        $in = ModernMomentsReferenceInputs::all();
        $json = json_encode($in, JSON_UNESCAPED_UNICODE);
        foreach (KalebReferenceInputs::tokensOfTheFirstBusiness() as $token) {
            $this->assertStringNotContainsString($token, $json, "Kaleb text {$token} in the inputs");
        }
        foreach ($in['theme'] as $key => $hex) {
            $this->assertNotNull(BrandColors::normalize($hex), $key);
        }
        $this->assertSame('#C59A54', $in['theme']['brand_color']);
    }
}
