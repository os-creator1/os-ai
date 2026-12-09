<?php

namespace Tests\Feature\Website;

use App\Enums\Website\WebsiteDomainStatus;
use App\Library\Website\WebsiteStarterDraftService;
use App\Models\Website;
use App\Models\WebsiteDomain;
use App\Models\WebsitePage;
use App\Models\WebsiteTemplate;
use Database\Seeders\WebsiteTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Calendar\Concerns\CreatesCalendarHttpFixtures;
use Tests\TestCase;

/**
 * Every website gets a short numeric preview code, and while it has no real domain anyone with `/preview{code}` can open its CURRENT DRAFT
 * without logging in: never indexable, and gone the moment a real domain is active.
 */
class WebsitePreviewAddressTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCalendarHttpFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WebsiteTemplateSeeder::class);
        $this->bootCalendarHttpFixtures();
        DB::table('businesses')->where('id', $this->business->id)->update(['phone' => '3125550188', 'name' => 'Luma Photo Booth Co']);
        $this->business = $this->business->fresh();
    }

    /** A DRAFT site (never published) with a home page and a second page. */
    private function draftSite(): Website
    {
        $website = app(WebsiteStarterDraftService::class)->createShellFromTemplate($this->business, WebsiteTemplate::findActiveOrFail('photo_booth_modern'));
        WebsitePage::create(['website_id' => $website->id, 'title' => 'Home', 'slug' => null, 'is_home' => true, 'sections' => [['type' => 'hero', 'data' => ['heading' => 'Hello from the draft', 'subheading' => null, 'background_image' => null, 'primary_cta' => null, 'secondary_cta' => null]]], 'sort_order' => 0, 'noindex' => false]);
        WebsitePage::create(['website_id' => $website->id, 'title' => 'Gallery', 'slug' => 'gallery', 'is_home' => false, 'sections' => [['type' => 'hero', 'data' => ['heading' => 'Our gallery page', 'subheading' => null, 'background_image' => null, 'primary_cta' => null, 'secondary_cta' => null]]], 'sort_order' => 1, 'noindex' => false]);

        return $website->fresh();
    }

    public function test_a_new_website_gets_a_five_digit_code_and_the_address_is_built_from_the_preview_host(): void
    {
        $website = $this->draftSite();

        $this->assertMatchesRegularExpression('/\A[0-9]{5}\z/', (string) $website->preview_code);
        $this->assertSame('https://motiongrovebooth.com/preview' . $website->preview_code, $website->previewUrl());
        $this->assertSame('https://motiongrovebooth.com/preview' . $website->preview_code . '/gallery', $website->previewUrl('gallery'));
    }

    public function test_a_visitor_with_no_login_sees_the_draft_home_and_a_second_page_and_the_links_stay_in_the_preview(): void
    {
        $website = $this->draftSite();
        $code = $website->preview_code;

        $home = $this->get('/preview' . $code)->assertOk();
        $home->assertSee('<title>Home | Luma Photo Booth Co', false)->assertSee('Hello from the', false);
        $home->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $this->assertStringContainsString('noindex', (string) $home->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', (string) $home->headers->get('Cache-Control'));
        $this->assertStringContainsString('/preview' . $code . '/gallery', $home->getContent(), 'the menu links to the other pages inside the preview');

        $this->get('/preview' . $code . '/gallery')->assertOk()->assertSee('<title>Gallery | Luma Photo Booth Co', false);
        $this->get('/preview' . $code . '/nope')->assertNotFound();
    }

    public function test_the_wrong_code_a_short_code_and_a_site_with_a_real_domain_all_404(): void
    {
        $website = $this->draftSite();
        $code = $website->preview_code;

        $this->get('/preview' . ($code === '99999' ? '99998' : '99999'))->assertNotFound();
        $this->get('/preview1234')->assertNotFound();

        WebsiteDomain::create(['website_id' => $website->id, 'domain' => 'luma-booth.example', 'status' => WebsiteDomainStatus::Active->value, 'is_primary' => true]);
        $this->get('/preview' . $code)->assertNotFound();
        $this->assertNull($website->fresh()->previewUrl());
    }

    public function test_codes_are_unique_and_grow_a_digit_only_when_five_digit_codes_run_out(): void
    {
        $first = $this->draftSite();
        $this->assertSame(5, strlen($first->preview_code));
        $this->assertNotSame($first->preview_code, Website::newPreviewCode(), 'a new code never repeats an existing one');

        // Every five-digit code reported as taken: the real generator moves to six digits, and to seven when those run out too.
        $this->assertMatchesRegularExpression('/\A[0-9]{6}\z/', Website::newPreviewCode(fn (string $code): bool => strlen($code) === 5));
        $this->assertMatchesRegularExpression('/\A[0-9]{7}\z/', Website::newPreviewCode(fn (string $code): bool => strlen($code) <= 6));
    }
}
