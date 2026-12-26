<?php

namespace App\Library\GuidedSetup;

use App\Jobs\GuidedSetup\ReadGuidedSetupSources;
use App\Library\Business\BusinessLocaleOptions;
use App\Library\GuidedSetup\Discovery\OcrReader;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * What this server needs before guided setup is switched on. Read-only: it changes nothing, calls no provider and
 * reports whether a secret is set, never what it is.
 */
final class Readiness
{
    public const OK = 'ok';

    /** Something optional is unavailable; the rest works. */
    public const WARN = 'warn';

    /** Do not switch guided setup on until this is put right. */
    public const FAIL = 'fail';

    /** @return list<array{area: string, check: string, state: string, detail: string}> */
    public function checks(): array
    {
        $rows = [];
        $add = function (string $area, string $check, string $state, string $detail) use (&$rows): void {
            $rows[] = compact('area', 'check', 'state', 'detail');
        };

        foreach (['dom' => 'reading websites', 'mbstring' => 'reading text', 'intl' => 'country and currency lists', 'fileinfo' => 'uploads',
            'zip' => 'Excel and Word files', 'xmlreader' => 'Excel and Word files', 'gd' => 'logos and pictures'] as $extension => $for) {
            $add('PHP', $extension, extension_loaded($extension) ? self::OK : self::FAIL, extension_loaded($extension) ? 'loaded' : "missing: needed for {$for}");
        }
        $add('PHP', 'pcntl', extension_loaded('pcntl') ? self::OK : self::WARN, extension_loaded('pcntl') ? 'loaded (job time limits apply)' : 'missing: the worker cannot enforce job time limits');

        $this->ocr($add);
        $this->sizes($add);
        $this->queue($add);
        $this->data($add);
        $this->connections($add);

        foreach (['enabled' => 'GUIDED_SETUP_ENABLED', 'auto_for_new' => 'GUIDED_SETUP_AUTO_FOR_NEW', 'ocr.enabled' => 'GUIDED_SETUP_OCR_ENABLED', 'ai_extraction_enabled' => 'GUIDED_SETUP_AI_EXTRACTION_ENABLED (paid)'] as $key => $name) {
            $add('Switches', $name, self::OK, config('guided_setup.'.$key) ? 'on' : 'off');
        }

        return $rows;
    }

    private function ocr(\Closure $add): void
    {
        if (! config('guided_setup.ocr.enabled')) {
            $add('OCR', 'Pictures and scans', self::WARN, 'switched off: owners type or upload text instead');

            return;
        }

        $finder = new ExecutableFinder();
        $tesseract = config('guided_setup.ocr.tesseract') ?: $finder->find('tesseract');
        $pdf = config('guided_setup.ocr.pdftoppm') ?: $finder->find('pdftoppm');
        $english = false;

        if ($tesseract !== null && is_executable((string) $tesseract)) {
            try {
                $process = new Process([(string) $tesseract, '--list-langs']);
                $process->setTimeout(10);
                $process->run();
                $english = preg_match('/^eng$/m', $process->getOutput().$process->getErrorOutput()) === 1;
            } catch (Throwable) {
                // Reported below.
            }
        }

        $add('OCR', 'tesseract with English', $english ? self::OK : self::WARN, $english ? 'available' : 'not available: picture uploads are not offered (apt: tesseract-ocr tesseract-ocr-eng)');
        $add('OCR', 'pdftoppm', $pdf !== null && is_executable((string) $pdf) ? self::OK : self::WARN, $pdf !== null && is_executable((string) $pdf) ? 'available' : 'not available: scanned PDFs are refused (apt: poppler-utils)');

        if (! ReadGuidedSetupSources::queueCanHoldIt()) {
            $add('OCR', 'queue', self::WARN, 'switched off by itself until the queue retry time is longer than the reading job');
        }
    }

    private function sizes(\Closure $add): void
    {
        $needed = (int) config('guided_setup.uploads.max_kilobytes') * 1024;

        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $value = (string) ini_get($key);
            $bytes = $this->bytes($value);
            $add('Uploads', $key, $bytes === 0 || $bytes >= $needed ? self::OK : self::WARN,
                "{$value} on this command line (check the web PHP and Nginx too); files up to ".(int) ($needed / 1024 / 1024).' MB are accepted');
        }

        $memory = (string) ini_get('memory_limit');
        $add('Uploads', 'memory_limit', $this->bytes($memory) <= 0 || $this->bytes($memory) >= 256 * 1024 * 1024 ? self::OK : self::WARN, "{$memory}; 256M or more is advised");
    }

    private function queue(\Closure $add): void
    {
        $connection = (string) config('queue.default');
        $driver = (string) config("queue.connections.{$connection}.driver");
        $retry = config("queue.connections.{$connection}.retry_after");
        $job = (new ReadGuidedSetupSources(0))->timeout;

        if ($driver === 'sync' || $driver === 'null') {
            $add('Queue', 'connection', self::FAIL, "{$connection}: websites and files would be read inside the web request (or not at all)");
        } else {
            $add('Queue', 'connection', self::OK, "{$connection} ({$driver})");
            $add('Queue', 'retry_after', ReadGuidedSetupSources::queueCanHoldIt() ? self::OK : self::WARN,
                $retry === null ? 'not set by this driver; keep it above '.$job.' seconds' : "{$retry} seconds; the reading job may run {$job}");
        }

        $queue = (string) config('guided_setup.queue', 'default');
        $worked = [];

        try {
            foreach (app(Schedule::class)->events() as $event) {
                if (str_contains((string) $event->command, 'queue:work') && preg_match('/--queue=([\w,\-]+)/', (string) $event->command, $m)) {
                    $worked = array_merge($worked, explode(',', $m[1]));
                }
            }
        } catch (Throwable) {
            // Reported as unknown.
        }

        $add('Queue', "worker for \"{$queue}\"", $worked === [] || in_array($queue, $worked, true) ? self::OK : self::FAIL,
            $worked === [] ? 'no scheduled worker found: make sure one serves this queue'
                : (in_array($queue, $worked, true) ? 'served by the scheduled worker (needs schedule:run every minute)' : 'the scheduled worker serves only '.implode(', ', array_unique($worked))));

        if ($driver === 'database') {
            try {
                $waiting = DB::table((string) config("queue.connections.{$connection}.table", 'jobs'))->whereNull('reserved_at')->where('available_at', '<', now()->subMinutes(10)->getTimestamp())->count();
                $add('Queue', 'backlog', $waiting === 0 ? self::OK : self::WARN, $waiting === 0 ? 'nothing waiting over 10 minutes' : "{$waiting} jobs waiting over 10 minutes: is the worker running?");
            } catch (Throwable) {
                $add('Queue', 'jobs table', self::FAIL, 'cannot be read');
            }
        }
    }

    private function data(\Closure $add): void
    {
        foreach (['guided_setup_sessions', 'guided_setup_field_states', 'business_payment_preferences'] as $table) {
            $add('Database', $table, Schema::hasTable($table) ? self::OK : self::FAIL, Schema::hasTable($table) ? 'present' : 'missing: run php artisan migrate --force');
        }

        $count = count(app(BusinessLocaleOptions::class)->currencies());
        $add('Database', 'active currencies', $count > 0 ? self::OK : self::FAIL, $count > 0 ? "{$count} offered" : 'none: a new business cannot be created. Add one under Admin, Currencies');
    }

    private function connections(\Closure $add): void
    {
        foreach ([
            'Gmail' => 'business_email.google',
            'Google Calendar' => 'calendar_external.google',
            'Google Business Profile' => 'services.google_business_profile',
            'Analytics and Search Console' => 'agency_seo.google',
        ] as $name => $key) {
            $config = (array) config($key);
            $missing = array_values(array_filter(['client_id', 'client_secret', 'redirect'], fn (string $k) => blank($config[$k] ?? null)));
            $add('Google', $name, $missing === [] ? self::OK : self::WARN, $missing === [] ? 'configured' : 'optional, not configured ('.implode(', ', $missing).' not set)');
        }
    }

    private function bytes(string $value): int
    {
        $number = (int) $value;

        return match (strtoupper(substr(trim($value), -1))) {
            'G' => $number * 1024 ** 3,
            'M' => $number * 1024 ** 2,
            'K' => $number * 1024,
            default => $number,
        };
    }
}
