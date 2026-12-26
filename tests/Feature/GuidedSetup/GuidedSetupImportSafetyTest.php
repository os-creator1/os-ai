<?php

namespace Tests\Feature\GuidedSetup;

use App\Library\GuidedSetup\Agency\AgencyOnboarding;
use App\Library\GuidedSetup\Agency\BoundedSheetReader;
use App\Library\GuidedSetup\Discovery\DocumentTextReader;
use App\Library\GuidedSetup\Discovery\OcrReader;
use App\Models\GuidedSetupSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Tests\Feature\GuidedSetup\Concerns\SetsUpGuidedSetup;
use Tests\TestCase;
use ZipArchive;

class GuidedSetupImportSafetyTest extends TestCase
{
    use RefreshDatabase;
    use SetsUpGuidedSetup;

    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuidedSetup();
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->made, 'is_file'));
        parent::tearDown();
    }

    private function zip(array $parts): string
    {
        $path = $this->made[] = tempnam(sys_get_temp_dir(), 'gs-test-');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($parts as $name => $body) {
            $zip->addFromString($name, $body);
        }
        $zip->close();

        return $path;
    }

    private function sheet(string $rows): string
    {
        return '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$rows.'</sheetData></worksheet>';
    }

    private function cell(string $at, string $text): string
    {
        return '<c r="'.$at.'" t="inlineStr"><is><t>'.$text.'</t></is></c>';
    }

    private function refused(\Closure $do): string
    {
        try {
            $do();
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        $this->fail('The file should have been refused.');
    }

    public function test_a_sparse_workbook_costs_only_the_cells_it_has(): void
    {
        $path = $this->zip(['xl/worksheets/sheet1.xml' => $this->sheet(
            '<row r="1">'.$this->cell('A1', 'name').$this->cell('B1', 'email').'</row>'
            .'<row r="2">'.$this->cell('A2', 'Alpha').$this->cell('XFD2', 'far away').'</row>'
            .'<row r="1048576">'.$this->cell('B1048576', 'last@x.example').$this->cell('XFD1048576', 'corner').'</row>')]);

        $before = memory_get_usage();
        $started = microtime(true);
        $rows = app(BoundedSheetReader::class)->rows($path);

        $this->assertSame([['name', 'email'], ['Alpha'], ['', 'last@x.example']], $rows);
        $this->assertLessThan(8_000_000, memory_get_usage() - $before);
        $this->assertLessThan(2.0, microtime(true) - $started);
    }

    public function test_oversized_expanding_and_malformed_workbooks_are_refused(): void
    {
        $reader = app(BoundedSheetReader::class);
        $many = '';
        for ($i = 1; $i <= 1002; $i++) {
            $many .= '<row r="'.$i.'">'.$this->cell('A'.$i, 'x').'</row>';
        }

        $this->assertStringContainsString('too large', $this->refused(fn () => $reader->rows($this->zip(['xl/worksheets/sheet1.xml' => $this->sheet($many)]))));
        // Nine megabytes of spaces packs into a few kilobytes.
        $bomb = $this->zip(['xl/worksheets/sheet1.xml' => $this->sheet(str_repeat(' ', 9_000_000))]);
        $this->assertLessThan(100_000, filesize($bomb));
        $this->assertStringContainsString('too large', $this->refused(fn () => $reader->rows($bomb)));
        $this->assertStringContainsString('could not be read', $this->refused(fn () => $reader->rows($this->zip(['xl/worksheets/sheet1.xml' => '<!DOCTYPE x [<!ENTITY a "aaaa">]><worksheet>&a;</worksheet>']))));
        $this->assertStringContainsString('could not be read', $this->refused(fn () => $reader->rows($this->zip(['other.txt' => 'nothing']))));
        $junk = $this->made[] = tempnam(sys_get_temp_dir(), 'gs-test-');
        file_put_contents($junk, 'not a zip');
        $this->assertStringContainsString('could not be opened', $this->refused(fn () => $reader->rows($junk)));
    }

    public function test_large_and_wide_client_lists_are_refused_before_they_use_memory(): void
    {
        [$topology] = [$this->createAgencyManagedClient()];
        $onboarding = app(AgencyOnboarding::class);
        $actor = $topology['agencyOwner']->user;
        $agency = $topology['agencyWorkspace'];

        $wide = 'name,'.implode(',', array_fill(0, 3000, 'c'))."\n".str_repeat("a\n", 100_000);
        $before = memory_get_peak_usage();
        $this->assertStringContainsString('too many columns', $this->refused(fn () => $onboarding->import($actor, $agency, $wide)));
        $this->assertStringContainsString('up to 50', $this->refused(fn () => $onboarding->import($actor, $agency, "name\n".str_repeat("Client\n", 200_000))));
        $this->assertLessThan(20_000_000, memory_get_peak_usage() - $before);
        $this->assertSame(0, GuidedSetupSession::query()->count());
    }

    public function test_a_document_that_expands_too_far_and_a_broken_pdf_give_no_text(): void
    {
        $reader = app(DocumentTextReader::class);

        $this->assertNull($reader->read($this->zip(['word/document.xml' => '<w:t>'.str_repeat('a', 9_000_000).'</w:t>']), 'docx'));
        foreach (['%PDF-1.7 stream'."\n".str_repeat("\x00\xff", 50_000).'endstream', '%PDF-1.4', "%PDF\nstream\n".gzcompress(str_repeat('A', 20_000_000))."\nendstream"] as $bytes) {
            $path = $this->made[] = tempnam(sys_get_temp_dir(), 'gs-test-');
            file_put_contents($path, $bytes);
            $this->assertNull($reader->read($path, 'pdf'));
        }
    }

    public function test_huge_pictures_and_broken_scans_are_rejected_and_leave_no_temporary_files(): void
    {
        $ocr = app(OcrReader::class);
        // A PNG header that claims 20,000 pixels a side in a few dozen bytes.
        $huge = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 20000, 20000)."\x08\x02\x00\x00\x00".pack('N', 0);
        $this->assertFalse($ocr->acceptableImage($huge));
        $this->assertFalse($ocr->acceptableImage('not an image'));

        if ($ocr->readsPdf()) {
            $old = sys_get_temp_dir().'/gs-ocr-leftover';
            @mkdir($old);
            file_put_contents($old.'/page-1.png', 'x');
            touch($old, time() - 7200);

            $this->assertNull($ocr->read('%PDF-1.7 this is not really a pdf', 'application/pdf'));
            $this->assertSame([], glob(sys_get_temp_dir().'/gs-ocr-*'));
        }

        [, $business] = $this->owner();
        $session = $this->startSetup($business->uid);
        $path = $this->made[] = tempnam(sys_get_temp_dir(), 'gs-test-');
        file_put_contents($path, $huge);
        $this->post(route('customer.guided-setup.files', ['session' => $session->uid]), ['kind' => 'document', 'file' => new UploadedFile($path, 'huge.png', 'image/png', null, true)])->assertRedirect();
        $this->assertSame(0, $session->files()->count());
    }
}
