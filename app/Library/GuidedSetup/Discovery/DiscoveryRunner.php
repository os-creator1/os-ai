<?php

namespace App\Library\GuidedSetup\Discovery;

use App\Jobs\GuidedSetup\ReadGuidedSetupSources;
use App\Library\ExternalSite\ExternalSiteException;
use App\Library\GuidedSetup\EventLog;
use App\Library\GuidedSetup\SessionManager;
use App\Library\GuidedSetup\SuggestionStore;
use App\Models\GuidedSetupSession;
use App\Models\GuidedSetupSource;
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
    ) {
    }

    /** @throws \InvalidArgumentException when the setup already holds as many sources as it may */
    public function add(GuidedSetupSession $session, string $type, string $label, ?string $url = null, ?string $body = null): GuidedSetupSource
    {
        $hash = hash('sha256', $type.'|'.($url ?? '').'|'.($body ?? ''));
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

    public function isStale(GuidedSetupSource $source): bool
    {
        return in_array($source->status, ['pending', 'working'], true)
            && $source->updated_at->lt(now()->subMinutes((int) config('guided_setup.stale_discovery_minutes', 3)));
    }

    public function run(GuidedSetupSession $session): void
    {
        foreach ($session->sources()->where('status', 'pending')->get() as $source) {
            // Claim it: a second worker (or a duplicate job) finds nothing to do.
            if (GuidedSetupSource::query()->whereKey($source->id)->where('status', 'pending')->update(['status' => 'working', 'updated_at' => now()]) !== 1) {
                continue;
            }

            try {
                $result = $this->reader->read($session, $source);
                $this->suggestions->merge($session, $source, $result['facts']);
                $source->refresh()->update(['status' => 'ready', 'error_code' => null, 'body' => $result['body'], 'meta' => $result['meta'] ?: null]);
                $this->events->record($session, 'source_read', ['type' => $source->type, 'facts' => count($result['facts'])]);
            } catch (ExternalSiteException $e) {
                $this->fail($session, $source, $e->getMessage());
            } catch (Throwable $e) {
                Log::warning('Guided setup could not read a source.', ['source' => $source->id, 'exception' => $e::class, 'message' => $e->getMessage()]);
                $this->fail($session, $source, 'unreadable');
            }
        }

        $this->summarize($session->refresh());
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
