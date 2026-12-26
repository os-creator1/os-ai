<?php

namespace Tests\Feature\GuidedSetup;

use App\Models\BusinessPaymentPreference;
use App\Models\GuidedSetupSession;
use App\Models\Website;
use App\Models\WebsiteAsset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

class GuidedSetupBrandingFinanceTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    private function logo(string $rgb = 'c2185b'): UploadedFile
    {
        $image = imagecreatetruecolor(120, 60);
        imagefill($image, 0, 0, imagecolorallocate($image, hexdec(substr($rgb, 0, 2)), hexdec(substr($rgb, 2, 2)), hexdec(substr($rgb, 4, 2))));
        ob_start();
        imagepng($image);

        return UploadedFile::fake()->createWithContent('logo.png', ob_get_clean());
    }

    private function built(): array
    {
        [$owner, $business] = $this->owner();

        return [$owner, $business, $this->startSetup($business->uid)];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();
    }

    private function setupUrl(GuidedSetupSession $session, string $name, array $extra = []): string
    {
        return route('customer.guided-setup.'.$name, ['session' => $session->uid] + $extra);
    }

    public function test_an_approved_logo_and_colour_are_applied_to_the_website_look(): void
    {
        [, $business, $session] = $this->built();
        $this->post($this->setupUrl($session, 'logo.upload'), ['logo' => $this->logo()])->assertSessionMissing('guided_setup_problem');
        $file = $session->files()->firstOrFail();
        $this->get($this->setupUrl($session, 'logo.preview', ['file' => $file->uid]))->assertOk()->assertHeader('content-type', 'image/png');
        $this->assertNull(Website::query()->where('business_id', $business->id)->first(), 'A preview must not change anything.');

        $this->post($this->setupUrl($session, 'branding'), ['logo' => $file->uid, 'color' => '#c2185b'])->assertSessionMissing('guided_setup_problem');

        $website = Website::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('#c2185b', $website->theme['brand_color']);
        $asset = WebsiteAsset::query()->where('uid', $website->theme['logo_asset_uid'])->firstOrFail();
        $this->assertFileExists(public_path($asset->path));
        $this->assertNotSame('published', $website->status->value ?? $website->status);
        @unlink(public_path($asset->path));
    }

    public function test_existing_branding_is_only_replaced_when_the_owner_says_so(): void
    {
        [, $business, $session] = $this->built();
        $this->post($this->setupUrl($session, 'branding'), ['color' => '#111111'])->assertSessionMissing('guided_setup_problem');

        $this->post($this->setupUrl($session, 'branding'), ['color' => '#c2185b'])->assertSessionHas('guided_setup_problem');
        $this->assertSame('#111111', Website::query()->where('business_id', $business->id)->firstOrFail()->theme['brand_color']);

        $this->post($this->setupUrl($session, 'branding'), ['color' => '#c2185b', 'replace' => 1])->assertSessionMissing('guided_setup_problem');
        $this->assertSame('#c2185b', Website::query()->where('business_id', $business->id)->firstOrFail()->theme['brand_color']);
    }

    public function test_only_a_logo_that_was_found_can_be_fetched_and_only_a_picture_can_be_uploaded(): void
    {
        [, , $session] = $this->built();
        $this->post($this->setupUrl($session, 'logo.fetch'), ['url' => 'http://169.254.169.254/latest/meta-data'])->assertSessionHas('guided_setup_problem');
        $this->post($this->setupUrl($session, 'logo.upload'), ['logo' => UploadedFile::fake()->createWithContent('logo.png', '<?php echo 1;')])->assertSessionHas('guided_setup_problem');
        $this->assertSame(0, $session->files()->count());
    }

    public function test_payment_terms_are_saved_only_when_confirmed_and_never_invented(): void
    {
        [, $business, $session] = $this->built();
        $url = $this->setupUrl($session, 'payment-terms');

        $this->post($url, ['deposit_type' => 'percent', 'deposit_percent' => 25, 'balance_due' => 'days_before_event', 'balance_days_before' => 14])->assertSessionHasErrors('confirm');
        $this->post($url, ['deposit_type' => 'percent', 'deposit_percent' => 0, 'balance_due' => 'after_deposit', 'confirm' => 1])->assertSessionHas('guided_setup_problem');
        $this->assertSame(0, BusinessPaymentPreference::query()->count());

        $this->post($url, ['deposit_type' => 'percent', 'deposit_percent' => 25, 'balance_due' => 'days_before_event', 'balance_days_before' => 14, 'cancellation_terms' => 'Deposits are kept.', 'confirm' => 1])
            ->assertSessionMissing('guided_setup_problem');

        $saved = BusinessPaymentPreference::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame([25, 14, 'Deposits are kept.', null, null], [$saved->deposit_percent, $saved->balance_days_before, $saved->cancellation_terms, $saved->invoice_notes, $saved->tax_note]);
        $this->assertSame($business->currency_code, $saved->currency_code);
    }

    public function test_another_account_cannot_reach_branding_or_terms(): void
    {
        [, , $session] = $this->built();
        $this->post($this->setupUrl($session, 'logo.upload'), ['logo' => $this->logo()]);
        $file = $session->files()->firstOrFail();

        $this->owner(\App\Enums\Entitlement\WorkspacePlanTier::Growth, 'Other Co');
        $this->get($this->setupUrl($session, 'logo.preview', ['file' => $file->uid]))->assertNotFound();
        $this->post($this->setupUrl($session, 'branding'), ['color' => '#c2185b'])->assertNotFound();
        $this->post($this->setupUrl($session, 'payment-terms'), ['deposit_type' => 'none', 'confirm' => 1])->assertNotFound();
    }
}
