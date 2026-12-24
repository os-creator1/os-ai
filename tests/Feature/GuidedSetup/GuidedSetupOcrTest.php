<?php

namespace Tests\Feature\GuidedSetup;

use App\Library\GuidedSetup\Discovery\OcrReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;

/** Runs the real Tesseract and pdftoppm; CI installs both. */
class GuidedSetupOcrTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();

        if (! app(OcrReader::class)->readsPdf()) {
            $this->markTestSkipped('tesseract and pdftoppm are not installed here.');
        }
    }

    /** A price list that exists only as pixels. */
    private function scan(): string
    {
        $small = imagecreatetruecolor(360, 130);
        imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
        $ink = imagecolorallocate($small, 0, 0, 0);

        foreach (['Packages', '', 'Classic Package', '$450 for two hours with an attendant.', '', 'Deluxe Package', '$650 for three hours with prints.'] as $i => $line) {
            imagestring($small, 5, 10, 6 + $i * 17, $line, $ink);
        }

        $large = imagescale($small, 1440, 520, IMG_BICUBIC);
        ob_start();
        imagepng($large);

        return (string) ob_get_clean();
    }

    public function test_a_photo_of_a_price_list_is_read_by_the_queued_job_and_stays_unconfirmed(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        // The real database queue and a real worker run, not a fake.
        config(['queue.default' => 'database']);

        $this->post(route('customer.guided-setup.files', ['session' => $session->uid]), ['kind' => 'price_list', 'file' => UploadedFile::fake()->createWithContent('prices.png', $this->scan())])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('pending', $session->sources()->firstOrFail()->status);
        $this->assertSame(1, $session->files()->where('kind', 'scan')->count());

        $this->artisan('queue:work', ['--once' => true, '--queue' => (string) config('guided_setup.queue')])->assertSuccessful();

        $source = $session->sources()->firstOrFail();
        $this->assertSame('ready', $source->status, (string) $source->error_code);
        $this->assertSame(0, $session->files()->count(), 'The picture is deleted once read.');
        $packages = $session->suggestions()->where('field_key', 'package')->get();
        $this->assertNotEmpty($packages, (string) $source->body);
        $this->assertTrue($session->suggestions()->get()->every(fn ($s) => $s->confidence === 'low' && $s->status === 'suggested'));

        $this->post(route('customer.guided-setup.confirm-all', ['session' => $session->uid]));
        $this->assertTrue($session->suggestions()->get()->every(fn ($s) => $s->status === 'suggested'), 'Bulk confirm never accepts a machine reading.');
    }

    public function test_a_scanned_pdf_is_read_the_same_way(): void
    {
        $image = imagecreatefromstring($this->scan());
        ob_start();
        imagejpeg($image, null, 92);
        $jpeg = (string) ob_get_clean();
        $objects = ['<</Type/Catalog/Pages 2 0 R>>', '<</Type/Pages/Kids[3 0 R]/Count 1>>', '<</Type/Page/Parent 2 0 R/MediaBox[0 0 720 260]/Resources<</XObject<</I 4 0 R>>>>/Contents 5 0 R>>',
            '<</Type/XObject/Subtype/Image/Width 1440/Height 520/ColorSpace/DeviceRGB/BitsPerComponent 8/Filter/DCTDecode/Length '.strlen($jpeg).">>\nstream\n".$jpeg."\nendstream",
            "<</Length 29>>\nstream\nq 720 0 0 260 0 0 cm /I Do Q\nendstream"];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n".implode('', array_map(fn ($o) => sprintf("%010d 00000 n \n", $o), $offsets))."trailer\n<</Size 6/Root 1 0 R>>\nstartxref\n{$xref}\n%%EOF";

        $this->assertStringContainsString('450', (string) app(OcrReader::class)->read($pdf, 'application/pdf'));
    }

    public function test_hostile_or_empty_files_are_refused_without_leaving_bytes_behind(): void
    {
        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        $url = route('customer.guided-setup.files', ['session' => $session->uid]);

        $this->post($url, ['kind' => 'document', 'file' => UploadedFile::fake()->createWithContent('x.png', '<?php system("id");')])->assertRedirect();
        $this->post($url, ['kind' => 'document', 'file' => UploadedFile::fake()->createWithContent('x.svg', '<svg onload="alert(1)"/>')])->assertRedirect();
        $this->assertSame(0, $session->sources()->count());

        $blank = imagecreatetruecolor(200, 200);
        ob_start();
        imagepng($blank);
        $this->post($url, ['kind' => 'document', 'file' => UploadedFile::fake()->createWithContent('blank.png', (string) ob_get_clean())])->assertRedirect();

        $this->assertSame('no_text', $session->sources()->firstOrFail()->error_code);
        // The picture is kept, so "Try again" reads it again rather than reading nothing and reporting success.
        $this->post(route('customer.guided-setup.retry', ['session' => $session->uid, 'source' => $session->sources()->firstOrFail()->uid]));
        $this->assertSame(['failed', 'no_text'], [$session->sources()->firstOrFail()->status, $session->sources()->firstOrFail()->error_code]);
    }
}
