<?php

namespace App\Library\GuidedSetup\Discovery;

use App\Jobs\GuidedSetup\ReadGuidedSetupSources;
use App\Library\ExternalSite\ExternalSiteException;
use App\Library\GuidedSetup\Branding\BrandingSetup;
use App\Library\GuidedSetup\EventLog;
use App\Library\GuidedSetup\SessionManager;
use App\Library\GuidedSetup\SuggestionStore;
use App\Models\GuidedSetupFile;
use App\Models\GuidedSetupSession;
use App\Models\GuidedSetupSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queues sources and reads them. A source that fails says why and can be retried; one lost worker never strands
 * a setup, because a source stuck in "working" past the stale window is treated as failed.
 */
final class DiscoveryRunner
{
    public function __construct(
        private readonly SourceReader $reader,
        private readonly SuggestionStore $suggestions,
        private readonly SessionManager $sessions,
        private readonly EventLog $events,
        private readonly OcrReader $ocr,
    ) {
    }

    /** @throws \InvalidArgumentException when the setup already holds as many sources as it may */
    public function add(GuidedSetupSession $session, string $type, string $label, ?string $url = null, ?string $body = null, ?string $fingerprint = null): GuidedSetupSource
    {
        $hash = hash('sha256', $type.'|'.($url ?? '').'|'.($body ?? $fingerprint ?? ''));
        $source = $session->sources()->where('content_hash', $hash)->first();

        if ($source === null) {
            if ($session->sources()->count() >= (int) config('guided_setup.uploads.max_sources_per_session', 12)) {
                throw new \InvalidArgumentException('That is as many files and links as one setup can read.');
            }

            $source = GuidedSetupSource::create([
                'session_id' => $session->id,
                'type' => $type,
                'label' => mb_substr($label, 0, 190),
                'url' => $url,
                'body' => $body,
                'content_hash' => $hash,
                'status' => 'pending',
            ]);
            $this->events->record($session, 'source_added', ['type' => $type]);
        } elseif ($source->status === 'failed' || $this->isStale($source) || $type === 'website' || $type === 'google_profile') {
            // Sharing the same website again is a request to read it again.
            $source->update(['status' => 'pending', 'error_code' => null]);
        } else {
            return $source;
        }

        ReadGuidedSetupSources::dispatch($session->id)->onQueue((string) config('guided_setup.queue', 'default'))->afterCommit();

        return $source;
    }

    /**
     * A photo or scanned PDF: the bytes wait in the database for the worker, and are deleted as soon as they have
     * been read (or cannot be).
     */
    public function addScan(GuidedSetupSession $session, string $type, string $label, string $bytes, string $mime): GuidedSetupSource
    {
        $content = hash('sha256', $bytes);

        return DB::transaction(function () use ($session, $type, $label, $bytes, $mime, $content) {
            $source = $this->add($session, $type, $label, fingerprint: 'scan:'.$content);

            if ($source->status === 'pending' && ! $session->files()->where('source_id', $source->id)->exists()) {
                GuidedSetupFile::create(['session_id' => $session->id, 'source_id' => $source->id, 'kind' => 'scan', 'mime' => $mime,
                    'name' => mb_substr($label, 0, 190), 'bytes_base64' => base64_encode($bytes), 'content_hash' => $content]);
            }

            return $source;
        });
    }

    public function isStale(GuidedSetupSource $source): bool
    {
        return in_array($source->status, ['pending', 'working'], true)
            && $source->updated_at->lt(now()->subMinutes((int) config('guided_setup.stale_discovery_minutes', 3)));
    }

    public function run(GuidedSetupSession $session): void
    {
        $started = microtime(true);

        foreach ($session->sources()->where('status', 'pending')->get() as $i => $source) {
            // Many slow files are read over several jobs, each inside its own time limit.
            if ($i > 0 && microtime(true) - $started > 100) {
                ReadGuidedSetupSources::dispatch($session->id)->onQueue((string) config('guided_setup.queue', 'default'));

                break;
            }

            // Claim it: a second worker (or a duplicate job) finds nothing to do.
            if (GuidedSetupSource::query()->whereKey($source->id)->where('status', 'pending')->update(['status' => 'working', 'updated_at' => now()]) !== 1) {
                continue;
            }

            try {
                $scan = $session->files()->where('kind', 'scan')->where('source_id', $source->id)->first();

                if ($scan !== null) {
                    $text = $this->ocr->read($scan->bytes(), $scan->mime);

                    if ($text === null) {
                        $this->fail($session, $source, 'no_text');

                        continue;
                    }

                    $source->update(['body' => $text, 'meta' => ['ocr' => true]]);
                    $source->refresh();
                }

                $result = $this->reader->read($session, $source);
                $ocr = (bool) ($source->meta['ocr'] ?? false);

                if ($ocr) {
                    // Machine reading can misread a price: never confident enough to be accepted in bulk.
                    $result['facts'] = array_map(fn (Fact $f) => new Fact($f->field, $f->item, $f->value, Fact::LOW, mb_substr('Read from a picture, check it: '.$f->evidence, 0, 300)), $result['facts']);
                    $result['meta'] = ($result['meta'] ?? []) + ['ocr' => true];
                }

                $this->suggestions->merge($session, $source, $result['facts']);
                $session->files()->where('kind', 'scan')->where('source_id', $source->id)->delete();
                $source->refresh()->update(['status' => 'ready', 'error_code' => null, 'body' => $result['body'], 'meta' => $result['meta'] ?: null]);
                $this->events->record($session, 'source_read', ['type' => $source->type, 'facts' => count($result['facts'])]);
            } catch (ExternalSiteException $e) {
                $this->fail($session, $source, $e->getMessage());
            } catch (Throwable $e) {
                Log::warning('Guided setup could not read a source.', ['source' => $source->id, 'exception' => $e::class, 'message' => $e->getMessage()]);
                $this->fail($session, $source, 'unreadable');
            }
        }

        app(\App\Library\GuidedSetup\Playbooks\IndustryInference::class)->apply($session->refresh());
        $this->holdLogo($session->refresh());
        $this->summarize($session->refresh());
    }

    /** Bring the first logo found over now, so it can be previewed without another click. */
    private function holdLogo(GuidedSetupSession $session): void
    {
        $logo = $this->suggestions->live($session, 'brand.logo')->first();

        if ($logo === null || $session->files()->where('kind', 'logo')->exists()) {
            return;
        }

        try {
            app(BrandingSetup::class)->fetchLogo($session, (string) $logo->value['text']);
        } catch (Throwable $e) {
            // The preview button remains; a logo that cannot be fetched is not a failed reading.
            Log::info('Guided setup could not fetch a found logo.', ['session' => $session->id, 'exception' => $e::class]);
        }
    }

    private function fail(GuidedSetupSession $session, GuidedSetupSource $source, string $code): void
    {
        $source->refresh()->update(['status' => 'failed', 'error_code' => mb_substr($code, 0, 48)]);
        $this->events->record($session, 'source_failed', ['type' => $source->type, 'code' => mb_substr($code, 0, 48)]);
        $this->sessions->say($session, $source->type === 'website'
            ? "I couldn't read that website. Check the address and try again, or tell me about your business in your own words."
            : "I couldn't read \"{$source->label}\". You can try another file or just type the details.", 'source_failed');
    }

    private function summarize(GuidedSetupSession $session): void
    {
        if ($session->sources()->whereIn('status', ['pending', 'working'])->exists()) {
            return;
        }

        $live = $this->suggestions->live($session);

        if ($live->isEmpty()) {
            return;
        }

        if ($session->step === 'discover') {
            $session->update(['step' => 'review']);
        }

        $parts = [];
        foreach (['package' => 'package', 'service' => 'service', 'faq' => 'FAQ'] as $field => $word) {
            $n = $live->where('field_key', $field)->count();
            if ($n > 0) {
                $parts[] = $n.' '.$word.($n === 1 ? '' : 's');
            }
        }

        $this->sessions->say($session, ($parts === [] ? "I've read what you shared." : 'I found '.implode(', ', $parts).'.')
            .' Check the cards and change anything that is wrong.', 'found');
    }
}
