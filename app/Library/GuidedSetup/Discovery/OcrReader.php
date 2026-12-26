<?php

namespace App\Library\GuidedSetup\Discovery;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Reads words from a photo, screenshot or scanned PDF with Tesseract on our own server: nothing is sent to anyone.
 * The programs get fixed arguments and our own temporary file names only, with limits on pixels, pages and time.
 * What comes out is untrusted text like any other source, and is only ever a low-confidence suggestion.
 */
final class OcrReader
{
    public const IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp'];

    private const MAX_SIDE = 8000;

    private const MAX_PIXELS = 30_000_000;

    public function available(): bool
    {
        return config('guided_setup.ocr.enabled') && $this->binary('tesseract') !== null
            && \App\Jobs\GuidedSetup\ReadGuidedSetupSources::queueCanHoldIt();
    }

    public function readsPdf(): bool
    {
        return $this->available() && $this->binary('pdftoppm') !== null;
    }

    /** Is this a picture we are willing to decode? */
    public function acceptableImage(string $bytes): bool
    {
        $info = @getimagesizefromstring($bytes);

        return $info !== false
            && in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)
            && $info[0] <= self::MAX_SIDE && $info[1] <= self::MAX_SIDE && $info[0] * $info[1] <= self::MAX_PIXELS;
    }

    /** @return ?string null when nothing readable came out */
    public function read(string $bytes, string $mime): ?string
    {
        $this->sweep();
        // All pages share one budget, so a slow file cannot outlive the queue job that reads it.
        $deadline = microtime(true) + (int) config('guided_setup.ocr.total_seconds', 120);
        $directory = sys_get_temp_dir().'/gs-ocr-'.bin2hex(random_bytes(8));

        if (! mkdir($directory, 0700)) {
            return null;
        }

        try {
            if ($mime === 'application/pdf') {
                if (! $this->readsPdf() || ! str_starts_with($bytes, '%PDF')) {
                    return null;
                }

                file_put_contents($directory.'/input.pdf', $bytes);
                $pages = (int) config('guided_setup.ocr.max_pages', 5);
                // -scale-to bounds the pixels whatever page size the file claims.
                $this->run([(string) $this->binary('pdftoppm'), '-png', '-scale-to', '2200', '-f', '1', '-l', (string) $pages, $directory.'/input.pdf', $directory.'/page']);
                $images = glob($directory.'/page*.png') ?: [];
                sort($images);
            } else {
                if (! $this->acceptableImage($bytes)) {
                    return null;
                }

                file_put_contents($directory.'/input.img', $bytes);
                $images = [$directory.'/input.img'];
            }

            $text = '';

            foreach ($images as $image) {
                $left = $deadline - microtime(true);

                if ($left < 1) {
                    break;
                }

                $text .= $this->run([(string) $this->binary('tesseract'), $image, 'stdout', '-l', 'eng'], $left)."\n";

                if (mb_strlen($text) >= (int) config('guided_setup.uploads.max_text_chars', 60000)) {
                    break;
                }
            }

            $text = trim((string) preg_replace('/[^\P{C}\n\r\t]/u', '', mb_scrub($text, 'UTF-8')));

            // A handful of stray marks is not a reading.
            return preg_match_all('/\p{L}/u', $text) >= 10 ? mb_substr($text, 0, (int) config('guided_setup.uploads.max_text_chars', 60000)) : null;
        } catch (Throwable $e) {
            Log::warning('Guided setup could not read a picture.', ['exception' => $e::class]);

            return null;
        } finally {
            array_map('unlink', glob($directory.'/*') ?: []);
            @rmdir($directory);
        }
    }

    /** Working folders left behind by a worker that was killed mid-read. */
    private function sweep(): void
    {
        foreach (glob(sys_get_temp_dir().'/gs-ocr-*', GLOB_ONLYDIR) ?: [] as $old) {
            if ((int) @filemtime($old) < time() - 3600) {
                array_map('unlink', glob($old.'/*') ?: []);
                @rmdir($old);
            }
        }
    }

    /** @param list<string> $command */
    private function run(array $command, ?float $limit = null): string
    {
        $process = new Process($command, env: ['OMP_THREAD_LIMIT' => '1']);
        $each = (float) config('guided_setup.ocr.timeout_seconds', 45);
        $process->setTimeout($limit === null ? $each : min($each, $limit));
        $process->mustRun();

        return $process->getOutput();
    }

    private function binary(string $name): ?string
    {
        $configured = config('guided_setup.ocr.'.$name);

        if (is_string($configured) && $configured !== '') {
            return is_executable($configured) ? $configured : null;
        }

        return (new ExecutableFinder())->find($name);
    }
}
