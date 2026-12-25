<?php

namespace App\Library\AgencySeo\Sites;

use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\SiteLeads\StaticSiteHosts;
use App\Models\AgencySeoSiteChange;
use App\Models\Business;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Publishes, verifies and rolls back approved changes on the static sites MotionGrove serves. A site is served when its
 * registry entry lists `hosts`; for any other registered site nothing here can reach the public, and callers say so.
 */
final class SitePublisher
{
    public function __construct(private readonly ClientFacts $facts, private readonly StaticSiteHosts $hosts) {}

    /** The hostname MotionGrove serves this site on, or null when it is hosted elsewhere. */
    public function host(string $siteKey): ?string
    {
        $host = array_search($siteKey, $this->hosts->hosts(), true);

        return $host === false ? null : (string) $host;
    }

    /** @param  array<string, mixed>  $value */
    public function publish(Business $business, string $siteKey, string $path, string $kind, array $value, int $userId): AgencySeoSiteChange
    {
        $this->assertOwned($business, $siteKey);
        $path = SiteOverlay::normalize($path);
        if ($this->host($siteKey) === null) {
            throw new ExecutionRefused('MotionGrove does not serve this site. Point its domain here (add "hosts" in sites/site-leads.json) to publish from here.');
        }
        if (preg_match('#^/(?:[a-z0-9][a-z0-9-]*(?:/[a-z0-9][a-z0-9-]*)*)?$#D', $path) !== 1) {
            throw new ExecutionRefused('That page address is not valid.');
        }
        $file = $this->file($siteKey, $path);
        if ($kind === 'page') {
            if ($file !== null || $path === '/') {
                throw new ExecutionRefused('A page already exists at '.$path.'.');
            }
            if (SiteOverlay::page((string) file_get_contents($this->file($siteKey, '/')), new AgencySeoSiteChange(['uid' => 'check', 'path' => $path, 'value' => $value]), '') === null) {
                throw new ExecutionRefused('This site\'s template has no <main> area, so a page cannot be added safely.');
            }
        } elseif ($file === null && ! SiteOverlay::published($siteKey)->where('kind', 'page')->where('path', $path)->count()) {
            throw new ExecutionRefused('The page no longer exists on the site.');
        }

        $change = null;
        // A task still running for an account being deleted must not leave a published change behind.
        app(\App\Library\AgencySeo\AgencySeoContext::class)->whileServing((int) $business->id, null, function () use (&$change, $business, $siteKey, $path, $kind, $value, $userId): void {
            $same = AgencySeoSiteChange::query()->where('site_key', $siteKey)->where('path', $path)->where('kind', $kind)->lockForUpdate()->get()
                ->filter(fn ($c) => ($c->value['slot'] ?? null) === ($value['slot'] ?? null));
            AgencySeoSiteChange::query()->whereKey($same->where('status', 'published')->pluck('id')->all())->update(['status' => 'superseded']);

            $change = AgencySeoSiteChange::query()->create(['business_id' => $business->id, 'site_key' => $siteKey, 'path' => $path, 'kind' => $kind,
                'value' => $value, 'version' => (int) $same->max('version') + 1, 'status' => 'published', 'published_by_user_id' => $userId, 'published_at' => now()]);
        });
        if ($change === null) {
            throw new ExecutionRefused('This business is no longer active, so nothing was published.');
        }

        // Never leave a change live that the safety check would drop.
        if ($kind !== 'page' && $file !== null && $this->rendered($siteKey, $path) === file_get_contents($file)) {
            $this->revert($business, $change);
            throw new ExecutionRefused('The change could not be applied without touching the page\'s forms or scripts, so it was not published.');
        }

        return $change;
    }

    /** Restores what was there before this change. */
    public function revert(Business $business, AgencySeoSiteChange $change): void
    {
        $this->assertOwned($business, $change->site_key);
        DB::transaction(function () use ($change) {
            $change = AgencySeoSiteChange::query()->lockForUpdate()->find($change->id);
            if ($change === null || $change->status !== 'published') {
                throw new ExecutionRefused('A newer change replaced this one, or it was already undone.');
            }
            $change->update(['status' => 'reverted']);
            AgencySeoSiteChange::query()->where('site_key', $change->site_key)->where('path', $change->path)->where('kind', $change->kind)
                ->where('status', 'superseded')->orderByDesc('version')->get()
                ->first(fn ($c) => ($c->value['slot'] ?? null) === ($change->value['slot'] ?? null))?->update(['status' => 'published']);
        });
    }

    /** Reads the public page and confirms the change is in it. */
    public function verify(AgencySeoSiteChange $change): bool
    {
        $host = $this->host($change->site_key);
        if ($host === null || $change->status !== 'published') {
            return false;
        }
        try {
            $response = Http::timeout(10)->connectTimeout(5)->withOptions(['allow_redirects' => ['max' => 2]])
                ->get('https://'.$host.rtrim($change->path, '/').'/?mgv='.$change->uid);
        } catch (\Throwable) {
            return false;
        }
        $expected = match ($change->kind) {
            'title' => '<title>'.e($change->value['text']).'</title>',
            'description' => 'content="'.e($change->value['text']).'"',
            default => 'data-mg-change="'.$change->uid.'"',
        };
        $ok = $response->successful() && str_contains($response->body(), $expected);
        if ($ok) {
            $change->update(['verified_at' => now()]);
        }

        return $ok;
    }

    /** The page as visitors will see it; with $pending, as it would look after publishing (preview). */
    public function rendered(string $siteKey, string $path, ?AgencySeoSiteChange $pending = null): ?string
    {
        $path = SiteOverlay::normalize($path);
        $changes = SiteOverlay::published($siteKey);
        if ($pending !== null) {
            $changes = $changes->push($pending);
        }
        $file = $this->file($siteKey, $path);
        if ($file !== null) {
            return SiteOverlay::apply((string) file_get_contents($file), $path, $changes);
        }
        $page = $changes->where('kind', 'page')->where('path', $path)->last();
        $home = $this->file($siteKey, '/');
        if ($page === null || $home === null) {
            return null;
        }
        $html = SiteOverlay::page((string) file_get_contents($home), $page, 'https://'.($this->host($siteKey) ?? 'preview.invalid'));

        return $html === null ? null : SiteOverlay::apply($html, $path, $changes);
    }

    private function file(string $siteKey, string $path): ?string
    {
        if (preg_match('/^[a-z0-9_-]+$/D', $siteKey) !== 1) {
            return null;
        }
        $root = realpath(StaticSiteHosts::sitesRoot().'/'.$siteKey.'/site');
        $file = $root === false ? false : realpath($root.rtrim($path, '/').'/index.html');

        return $file !== false && str_starts_with($file, $root.DIRECTORY_SEPARATOR) ? $file : null;
    }

    private function assertOwned(Business $business, string $siteKey): void
    {
        if (! in_array($siteKey, $this->facts->staticSites($business), true)) {
            throw new ExecutionRefused('That site does not belong to this client.');
        }
    }
}
