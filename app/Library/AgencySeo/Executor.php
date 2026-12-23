<?php

namespace App\Library\AgencySeo;

use App\Exceptions\Seo\ArticleException;
use App\Models\WebsiteArticle;
use App\Models\WebsiteForm;
use Illuminate\Support\Facades\DB;
use App\Library\AgencySeo\Content\ContentPublisher;
use App\Library\AgencySeo\Gbp\ProfileWriter;
use App\Library\AgencySeo\Sites\SitePublisher;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\Seo\Content\ArticleManager;
use App\Library\Website\Seo\WebsitePageLastModified;
use App\Library\Website\WebsiteDraftPageService;
use App\Library\Website\WebsitePublisher;
use App\Library\Website\WebsiteSnapshotBuilder;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\BusinessLocalSeoSetting;
use App\Models\GbpPublishItem;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteRevision;

/**
 * Carries out ONE approved task through the existing, supported pipeline for its kind, and says truthfully where it
 * ended: completed, scheduled (waiting for Google), or blocked on a step a person has to take. Callers (TaskRunner) have
 * already re-checked the relationship, the permission, the budget and that the recommendation has not changed.
 */
final class Executor
{
    public function __construct(
        private readonly GbpPublisher $publisher,
        private readonly WebsiteDraftPageService $pages,
        private readonly WebsitePublisher $websites,
        private readonly WebsiteSnapshotBuilder $snapshots,
        private readonly ArticleManager $articles,
    ) {}

    /** @return array{status: TaskStatus, message: string, rollback?: array<string, mixed>, cost?: int} */
    public function run(AgencySeoTask $task, AgencyClientWorkspaceRelationship $link, Business $business, User $approver): array
    {
        return match ($task->action_type) {
            'gbp_item' => $this->gbpItem($task, $business, $approver),
            'review_policy' => $this->reviewPolicy($task, $business, $approver),
            'rank_package' => $this->rankPackage($task, $business, $approver),
            'website_meta' => $this->websiteMeta($task, $business, $approver),
            'site_meta' => $this->siteMeta($task, $business, $approver),
            'static_patch' => ['status' => TaskStatus::Blocked, 'message' => 'Approved. MotionGrove does not serve this site: download the patch and deploy it where the site is hosted, or point its domain here. It is verified automatically once live.'],
            'content' => app(ContentPublisher::class)->run($task, $business, $approver),
            'gbp_profile' => app(ProfileWriter::class)->apply($task, $business),
            'article' => $this->article($task, $business, $approver),
            'manual', 'manual_public' => ['status' => TaskStatus::Blocked, 'message' => 'Approved. Complete the step shown, then mark it done.'],
            'geo_scan' => app(GeoScanner::class)->execute($task, $business),
            default => throw new ExecutionRefused('This action is not supported.'),
        };
    }

    /** Undo what run() changed, using what it recorded. */
    public function rollback(AgencySeoTask $task, AgencyClientWorkspaceRelationship $link, Business $business, User $actor): string
    {
        $undo = $task->rollback ?? [];

        switch ($task->action_type) {
            case 'review_policy':
                BusinessLocalSeoSetting::query()->updateOrCreate(['business_id' => $business->id], [
                    'auto_review_requests' => (bool) ($undo['auto'] ?? false), 'updated_by_user_id' => $actor->id,
                ]);

                return 'Review requests were switched back '.(($undo['auto'] ?? false) ? 'on.' : 'off.');

            case 'rank_package':
                $n = AgencyRankApproval::stop((int) $link->id, $undo['targets'] ?? []);

                return 'Stopped tracking '.$n.' searches. History is kept.';

            case 'website_meta':
                return $this->rollbackWebsite($task, $business, $actor, $undo);

            case 'article':
                $article = $this->articles->find($business, $task->payload['article']);
                if ($article === null) {
                    throw new ExecutionRefused('The article no longer exists.');
                }
                $this->articles->archive((int) $actor->id, $business, $article);

                return 'The article was archived and is no longer public.';

            case 'content':
            case 'site_meta':
                return app(ContentPublisher::class)->rollback($task, $business, $actor);

            case 'gbp_profile':
                return app(ProfileWriter::class)->rollback($task, $business);

            default:
                throw new ExecutionRefused('This change cannot be undone from here.');
        }
    }

    private function gbpItem(AgencySeoTask $task, Business $business, User $approver): array
    {
        $item = GbpPublishItem::query()->where('business_id', $business->id)->where('uid', $task->payload['item'])->first();
        if ($item === null || in_array($item->status, [GbpPublishItem::STATUS_REJECTED, GbpPublishItem::STATUS_FAILED], true)) {
            throw new ExecutionRefused('The draft is no longer in the publishing queue.');
        }
        if ($item->status === GbpPublishItem::STATUS_PUBLISHED) {
            return ['status' => TaskStatus::Verified, 'message' => 'Published on Google.'];
        }
        if ($item->status === GbpPublishItem::STATUS_DRAFT) {
            if ($task->edited && $item->kind !== GbpPublishItem::KIND_PHOTO) {
                $item->update(['body' => (string) $task->proposed_value['v']]);
            }
            $result = $this->publisher->approve($approver, $business, [$item->uid]);
            if ($result['approved'] !== 1) {
                throw new ExecutionRefused('Google would not accept this text (empty or too long). Edit it and approve again.');
            }
        }

        return ['status' => TaskStatus::Scheduled, 'message' => GbpPublisher::enabled()
            ? 'Approved and queued for Google.'
            : 'Approved. Google publishing is switched off on this server, so it waits in the queue.'];
    }

    /** A title or description on a site MotionGrove serves: published at once, then read back from the public page. */
    private function siteMeta(AgencySeoTask $task, Business $business, User $approver): array
    {
        $sites = app(SitePublisher::class);
        $slug = $task->payload['slug'] === 'home' ? '/' : '/'.$task->payload['slug'];
        $change = $sites->publish($business, $task->payload['site'], $slug, $task->payload['field'] === 'title' ? 'title' : 'description',
            ['text' => trim((string) ($task->proposed_value['v'] ?? ''))], (int) $approver->id);
        $verified = $sites->verify($change);

        return ['status' => $verified ? TaskStatus::Verified : TaskStatus::Completed, 'rollback' => ['change' => $change->uid],
            'message' => $verified ? 'Published and confirmed on the live page.' : 'Published. The live page has not been confirmed yet; it is re-checked automatically.'];
    }

    private function reviewPolicy(AgencySeoTask $task, Business $business, User $approver): array
    {
        $before = BusinessLocalSeoSetting::for($business);
        BusinessLocalSeoSetting::query()->updateOrCreate(['business_id' => $business->id], [
            'auto_review_requests' => true, 'review_delay_hours' => (int) ($task->payload['delay_hours'] ?? 12), 'updated_by_user_id' => $approver->id,
        ]);

        return ['status' => TaskStatus::Completed, 'message' => 'Review requests are on for completed events.', 'rollback' => ['auto' => (bool) $before->auto_review_requests]];
    }

    private function rankPackage(AgencySeoTask $task, Business $business, User $approver): array
    {
        $ids = AgencyRankApproval::activate($approver, $business, $task->payload);

        return ['status' => TaskStatus::Completed, 'message' => 'Tracking '.count($ids).' searches every '.$task->payload['days'].' days.', 'rollback' => ['targets' => $ids]];
    }

    /**
     * Change one SEO field of one page. It goes live only when doing so publishes nothing else: a draft with other
     * unpublished edits is never published on the client's behalf. The website, its pages and its forms stay locked
     * from the comparison to the publish.
     */
    private function websiteMeta(AgencySeoTask $task, Business $business, User $approver): array
    {
        return DB::transaction(function () use ($task, $business, $approver) {
            $website = Website::query()->where('business_id', $business->id)->lockForUpdate()->first();
            $website?->pages()->lockForUpdate()->get();
            if ($website !== null) {
                WebsiteForm::query()->where('website_id', $website->id)->lockForUpdate()->get();
            }
            $page = $website?->pages()->where('uid', $task->payload['page'])->first();
            if ($page === null) {
                throw new ExecutionRefused('The page no longer exists.');
            }
            $field = $task->payload['field'] === 'seo_title' ? 'seo_title' : 'meta_description';
            $value = trim((string) ($task->proposed_value['v'] ?? ''));
            $live = $website->published_revision_id ? WebsiteRevision::query()->find($website->published_revision_id) : null;
            $clean = $live !== null && SnapshotDiff::same($this->snapshots->build($website), $live->snapshot);
            $old = $page->{$field};

            $this->write($website, $page, [$field => $value]);
            $rollback = ['page' => $page->uid, 'field' => $field, 'old' => $old, 'previous_revision' => null, 'published_revision' => null];

            if (! $clean) {
                return ['status' => TaskStatus::Blocked, 'manual' => true, 'rollback' => $rollback, 'message' => $live === null
                    ? 'Saved to the draft. The website has not been published yet, so publish it from the builder.'
                    : 'Saved to the draft. The draft has other unpublished changes, so publish it from the builder after checking them.'];
            }

            $revision = $this->websites->publish($website->refresh(), (int) $approver->id);

            return ['status' => TaskStatus::Completed, 'message' => 'Published.', 'rollback' => ['previous_revision' => $live->uid, 'published_revision' => $revision->uid] + $rollback];
        });
    }

    private function rollbackWebsite(AgencySeoTask $task, Business $business, User $actor, array $undo): string
    {
        $website = Website::query()->where('business_id', $business->id)->first();
        $page = $website?->pages()->where('uid', $undo['page'] ?? '')->first();
        if ($page === null) {
            throw new ExecutionRefused('The page no longer exists.');
        }
        $this->write($website, $page, [$undo['field'] => $undo['old']]);

        if (($undo['published_revision'] ?? null) === null) {
            return 'The draft was restored.';
        }
        $current = WebsiteRevision::query()->find($website->published_revision_id);
        if ($current?->uid !== $undo['published_revision']) {
            return 'The draft was restored. The website was published again since, so publish it from the builder to make this live.';
        }
        $this->websites->rollback($website, $undo['previous_revision']);

        return 'The previous published version is live again.';
    }

    private function write(Website $website, \App\Models\WebsitePage $page, array $change): void
    {
        $this->pages->updatePage($website, $page, $change + $page->only(['title', 'slug', 'is_home', 'seo_title', 'meta_description', 'noindex', 'sections']));
    }

    /** Publishes exactly the text that was approved: the row is locked and compared before it goes live. */
    private function article(AgencySeoTask $task, Business $business, User $approver): array
    {
        return DB::transaction(function () use ($task, $business, $approver) {
            $article = WebsiteArticle::query()->where('business_id', $business->id)->where('uid', $task->payload['article'])->lockForUpdate()->first();
            if ($article === null) {
                throw new ExecutionRefused('The article no longer exists.');
            }
            if (ArticleFingerprint::of($article) !== ($task->payload['fingerprint'] ?? null)) {
                throw new ExecutionRefused('The article changed after it was approved, so it was not published. Review it again.');
            }
            try {
                $this->articles->publish((int) $approver->id, $business, $article);
            } catch (ArticleException $e) {
                throw new ExecutionRefused($e->customerMessage());
            }

            return ['status' => TaskStatus::Completed, 'message' => 'The article is published.', 'rollback' => ['article' => $article->uid]];
        });
    }
}
