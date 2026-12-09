<?php

namespace App\Library\Website;

use App\Enums\Website\WebsiteStatus;
use App\Events\Website\WebsitePublished;
use App\Models\Website;
use App\Models\WebsiteAsset;
use App\Models\WebsiteForm;
use App\Models\WebsiteRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Website Generation + Hosting Slice A contract §9.1/§10. The publish
 * algorithm and rollback, exactly as locked. No network operation runs
 * inside either transaction — no AI call, no outbound HTTP, no queue
 * dispatch requiring an external round trip before commit.
 * WebsitePublished (§9.2) is ShouldDispatchAfterCommit, so dispatching
 * it from inside the transaction is safe: Laravel itself defers running
 * any listener until the transaction actually commits.
 */
final class WebsitePublisher
{
    public function __construct(
        private readonly WebsiteSnapshotBuilder $snapshotBuilder,
        private readonly WebsiteSectionValidator $sectionValidator,
    ) {
    }

    /**
     * @throws ValidationException
     */
    public function publish(Website $website, int $actingUserId): WebsiteRevision
    {
        \App\Library\NicheBlueprint\Safety\BlueprintSafetyGuard::check('website_publish');

        return DB::transaction(function () use ($website, $actingUserId) {
            // Locks the Website row for the duration of the transaction,
            // serializing concurrent publish attempts for the SAME
            // Website and making the version_number increment below
            // race-safe.
            $lockedWebsite = Website::where('id', $website->id)->lockForUpdate()->first();

            $this->validateDraft($lockedWebsite);

            $snapshot = $this->snapshotBuilder->build($lockedWebsite);

            // Per-page "last significant change" for the sitemap's <lastmod>, measured against what is live right now.
            $live = $lockedWebsite->published_revision_id === null
                ? null
                : WebsiteRevision::query()->whereKey($lockedWebsite->published_revision_id)->value('snapshot');
            $snapshot = \App\Library\Website\Seo\WebsitePageLastModified::stamp($snapshot, is_array($live) ? $live : null, now());

            $nextVersion = (int) WebsiteRevision::where('website_id', $lockedWebsite->id)->max('version_number') + 1;

            $revision = WebsiteRevision::create([
                'website_id' => $lockedWebsite->id,
                'version_number' => $nextVersion,
                'snapshot' => $snapshot,
                'schema_version' => WebsiteSnapshotBuilder::SCHEMA_VERSION,
                'created_by' => $actingUserId,
                'created_at' => now(),
            ]);

            $lockedWebsite->update([
                'published_revision_id' => $revision->id,
                'status' => WebsiteStatus::Published,
            ]);

            $this->markAssetsPublished($snapshot);

            WebsitePublished::dispatch($lockedWebsite->id, $revision->id, $lockedWebsite->business_id);

            return $revision;
        });
    }

    /**
     * @throws ValidationException
     */
    public function rollback(Website $website, string $revisionUid): WebsiteRevision
    {
        return DB::transaction(function () use ($website, $revisionUid) {
            $lockedWebsite = Website::where('id', $website->id)->lockForUpdate()->first();

            $revision = WebsiteRevision::where('website_id', $lockedWebsite->id)->where('uid', $revisionUid)->first();

            abort_unless($revision !== null, 404);

            $lockedWebsite->update([
                'published_revision_id' => $revision->id,
                'status' => WebsiteStatus::Published,
            ]);

            // Contract §10 — a rollback is, from WebsitePublished's own
            // perspective, indistinguishable from any other change of
            // the live revision: it emits the same event.
            WebsitePublished::dispatch($lockedWebsite->id, $revision->id, $lockedWebsite->business_id);

            return $revision;
        });
    }

    /**
     * @throws ValidationException
     */
    private function validateDraft(Website $website): void
    {
        $pages = $website->pages;

        if ($pages->isEmpty()) {
            throw ValidationException::withMessages([
                'website' => ['A Website must have at least one page before it can be published.'],
            ]);
        }

        if ($pages->where('is_home', true)->count() !== 1) {
            throw ValidationException::withMessages([
                'website' => ['A Website must have exactly one homepage before it can be published.'],
            ]);
        }

        // Every non-home page needs a real, unique slug: a NULL one is an
        // unreachable page and a duplicate "/" in the sitemap.
        $slugs = [];
        foreach ($pages->where('is_home', false) as $page) {
            if ($page->slug === null || ! WebsiteSlugRules::isValid((string) $page->slug) || isset($slugs[$page->slug])) {
                throw ValidationException::withMessages([
                    'website' => ['The page "'.$page->title.'" needs its own web address (slug) before the Website can be published.'],
                ]);
            }

            $slugs[$page->slug] = true;
        }

        $validAssetUids = WebsiteAsset::where('website_id', $website->id)->pluck('uid')->all();
        $validFormUids = WebsiteForm::where('website_id', $website->id)->pluck('uid')->all();

        $validFormsModuleUids = app(\App\Library\Website\Forms\WebsiteFormsModuleReferences::class)->knownUids($website->business);

        foreach ($pages as $page) {
            $this->sectionValidator->validate($page->sections ?? [], $validAssetUids, true, $validFormUids, true, $validFormsModuleUids);
        }

        // The strict photograph policy of the guided builder: a draft may be built without photos, but it is only
        // published once the homepage, every shown booth and every backdrop have real ones.
        $missing = app(WebsiteMediaRequirements::class)->missing($website);

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'photos' => array_map(fn (array $item) => $item['detail'], $missing),
            ]);
        }
    }

    private function markAssetsPublished(array $snapshot): void
    {
        $uids = collect($snapshot['assets'] ?? [])->pluck('uid')->all();

        if (empty($uids)) {
            return;
        }

        WebsiteAsset::whereIn('uid', $uids)
            ->whereNull('first_published_at')
            ->update(['first_published_at' => now()]);
    }
}
