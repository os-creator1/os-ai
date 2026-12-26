<?php

namespace App\Library\AgencySeo\Content;

use App\Enums\Website\WebsiteAssetPurpose;
use App\Library\Website\Setup\PageContent;
use App\Library\AgencySeo\SnapshotDiff;
use App\Exceptions\Seo\ArticleException;
use App\Models\WebsiteForm;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\AgencySeo\KeywordResearch;
use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\Sites\SitePublisher;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpAutopilot\MediaRights;
use App\Library\GbpAutopilot\PostGuard;
use App\Library\GbpAutopilot\PostLink;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\Seo\Content\ArticleManager;
use App\Library\Website\Seo\WebsitePageLastModified;
use App\Library\Website\WebsiteDraftPageService;
use App\Library\Website\WebsitePublisher;
use App\Library\Website\WebsiteSnapshotBuilder;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoSiteChange;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\GbpPublishItem;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteAsset;
use App\Models\WebsiteRevision;
use Illuminate\Support\Str;

/**
 * Publishes ONE approved piece of content through the pipeline that owns its destination: the Google publishing queue,
 * the article manager, the website builder, or the served-site overlay. A builder draft with other unpublished edits is
 * never published on the client's behalf.
 */
final class ContentPublisher
{
    public function __construct(
        private readonly GbpPublisher $google,
        private readonly ProfileAudit $profile,
        private readonly ArticleManager $articles,
        private readonly SitePublisher $sites,
        private readonly ClientFacts $facts,
        private readonly WebsiteDraftPageService $pages,
        private readonly WebsitePublisher $websites,
        private readonly WebsiteSnapshotBuilder $snapshots,
    ) {}

    /**
     * Publishing and recording it happen in one transaction: an interrupted or refused run leaves nothing half done,
     * so approving again can never publish the same draft twice. The live page is read only after that commits.
     *
     * @return array{status: TaskStatus, message: string, rollback?: array<string, mixed>, retry?: bool}
     */
    public function run(AgencySeoTask $task, Business $business, User $approver): array
    {
        $result = DB::transaction(function () use ($task, $business, $approver) {
            $content = AgencySeoContent::query()->where('agency_workspace_id', $task->agency_workspace_id)->where('business_id', $business->id)
                ->where('uid', $task->payload['content'])->lockForUpdate()->first() ?? throw new ExecutionRefused('The draft no longer exists.');
            if ($content->published_at !== null) {
                return ['status' => TaskStatus::Completed, 'message' => 'Already published.'];
            }
            if ($task->edited) {
                $content->update(['body' => (string) $task->proposed_value['v'], 'source' => 'person']);
            }

            $result = $content->type === 'gbp_post' ? $this->post($content, $business, $approver, isset($task->payload['autopilot'])) : $this->website($content, $business, $approver);
            if (in_array($result['status'], [TaskStatus::Completed, TaskStatus::Verified], true)) {
                $content->update(['published_at' => now(), 'published_ref' => $result['ref'] ?? $content->published_ref]);
            } elseif (isset($result['ref'])) {
                // Queued for Google, or saved to a builder draft: not published until that is confirmed.
                $content->update(['published_ref' => $result['ref']]);
            }
            unset($result['ref']);

            return $result;
        });

        if (($change = $result['change'] ?? null) !== null) {
            unset($result['change']);
            if ($this->sites->verify($change)) {
                $result = ['status' => TaskStatus::Verified, 'message' => 'Published and confirmed on the live page.'] + $result;
            }
        }

        return $result;
    }

    public function rollback(AgencySeoTask $task, Business $business, User $actor): string
    {
        $undo = $task->rollback ?? [];
        if (isset($undo['change'])) {
            $change = AgencySeoSiteChange::query()->where('business_id', $business->id)->where('uid', $undo['change'])->first()
                ?? throw new ExecutionRefused('That change no longer exists.');
            $this->sites->revert($business, $change);

            return 'Removed from the public site.';
        }
        if (isset($undo['article'])) {
            $article = $this->articles->find($business, $undo['article']) ?? throw new ExecutionRefused('The article no longer exists.');
            $this->articles->archive((int) $actor->id, $business, $article);

            return 'The article was archived and is no longer public.';
        }
        if (isset($undo['revision'])) {
            $website = Website::query()->where('business_id', $business->id)->first();
            if ($website === null || WebsiteRevision::query()->find($website->published_revision_id)?->uid !== $undo['published']) {
                throw new ExecutionRefused('The website was published again since, so undo it in the builder.');
            }
            $this->websites->rollback($website, $undo['revision']);

            return 'The previous published version is live again. The added content is still in the draft.';
        }
        throw new ExecutionRefused('A published Google post cannot be removed from here; delete it on Google.');
    }

    private function post(AgencySeoContent $content, Business $business, User $approver, bool $autopilot = false): array
    {
        // One post per draft: whatever was queued before is looked at first.
        $queued = str_starts_with((string) $content->published_ref, 'gbp:')
            ? GbpPublishItem::query()->where('business_id', $business->id)->where('uid', substr((string) $content->published_ref, 4))->lockForUpdate()->first() : null;
        if ($queued?->status === GbpPublishItem::STATUS_PUBLISHED) {
            return ['status' => TaskStatus::Verified, 'message' => 'Already published on Google.'];
        }
        if (in_array($queued?->status, [GbpPublishItem::STATUS_APPROVED, GbpPublishItem::STATUS_SENDING], true)) {
            return ['status' => TaskStatus::Scheduled, 'message' => 'Already queued for Google.'];
        }
        if ($queued?->failure_reason === 'outcome_unknown') {
            throw new ExecutionRefused('Google may already have this post. Check the profile before posting it again.');
        }
        if ($queued?->status === GbpPublishItem::STATUS_DRAFT) {
            $queued->delete();
        }
        if (($problems = PostGuard::problems((string) $content->body)) !== []) {
            throw new ExecutionRefused(implode(' ', $problems));
        }
        // Never the same post twice: compare with what this profile actually received recently.
        if (PostGuard::repeats((string) $content->body, GbpPublishItem::query()->where('business_id', $business->id)->where('kind', GbpPublishItem::KIND_POST)
            ->whereIn('status', [GbpPublishItem::STATUS_APPROVED, GbpPublishItem::STATUS_SENDING, GbpPublishItem::STATUS_PUBLISHED])
            ->where('created_at', '>=', now()->subDays(ContentCalendar::NO_REPEAT_DAYS))->pluck('body'))) {
            throw new ExecutionRefused('This repeats a recent post. Change the text before approving it.');
        }
        $pair = $this->profile->writable($business);
        if ($pair === null) {
            return ['status' => TaskStatus::Blocked, 'retry' => true, 'message' => 'Approved. Connect and verify the Google Business Profile, then approve it again.'];
        }
        $site = (string) \App\Library\AgencySeo\ClientFacts::siteUrl($business);
        $url = str_starts_with($site, 'https://') ? $site : null;
        // Only photos Google accepts: a gallery JPEG or PNG, as the publishing queue's own drafts use.
        $photos = fn () => WebsiteAsset::query()->whereHas('website', fn ($q) => $q->where('business_id', $business->id))
            ->where('purpose', WebsiteAssetPurpose::Gallery->value)->whereIn('mime_type', ['image/jpeg', 'image/png'])->whereNotNull('first_published_at');
        [$cta, $url] = PostLink::callToAction($url, $business->phone,
            GbpSettings::options((int) $content->agency_workspace_id, (int) $business->id)['tracking']);
        $asset = ($content->meta['asset_id'] ?? null) ? $photos()->whereNotIn('id', MediaRights::excluded((int) $business->id))->find($content->meta['asset_id']) : null;
        // One added after the draft was written counts; without any, it can be approved later.
        $asset ??= $photos()->whereNotIn('id', MediaRights::excluded((int) $business->id))->latest('id')->first();
        // Autopilot only ever uses a photo whose rights were recorded.
        if ($autopilot) {
            $asset = MediaRights::approvedPhoto($business, $asset?->id);
        }
        if ($asset === null) {
            return ['status' => TaskStatus::Blocked, 'retry' => true, 'message' => 'Approved, but a Google post needs a photo. Add one to the website in the builder, publish it, then approve again.'];
        }
        $item = GbpPublishItem::create(['business_id' => $business->id, 'business_google_location_id' => $pair[1]->id, 'kind' => GbpPublishItem::KIND_POST,
            'status' => GbpPublishItem::STATUS_DRAFT, 'source' => 'manual', 'body' => $content->body, 'cta_type' => $cta, 'cta_url' => $url,
            'website_asset_id' => $asset->id]);
        if ($this->google->approve($approver, $business, [$item->uid])['approved'] !== 1) {
            $item->delete();
            throw new ExecutionRefused('Google would not accept this text (empty or too long). Edit it and approve again.');
        }

        return ['status' => TaskStatus::Scheduled, 'ref' => 'gbp:'.$item->uid, 'message' => GbpPublisher::enabled()
            ? 'Approved and queued for Google.' : 'Approved. Google publishing is switched off on this server, so it waits in the queue.'];
    }

    private function website(AgencySeoContent $content, Business $business, User $approver): array
    {
        $sites = $this->facts->staticSites($business);
        foreach ($sites as $site) {
            if ($this->sites->host($site) !== null) {
                return $this->overlay($content, $business, $site, $approver);
            }
        }
        $website = Website::query()->where('business_id', $business->id)->first();
        if ($sites !== [] || $website === null) {
            return ['status' => TaskStatus::Blocked, 'manual' => true, 'message' => $sites !== []
                ? 'Approved. This site is not served by MotionGrove, so add the text to it by hand, or point its domain here.'
                : 'Approved. This website is not one MotionGrove can edit; copy the text to it by hand.'];
        }

        return $content->type === 'article' ? $this->article($content, $business, $approver) : $this->builder($content, $website, $approver);
    }

    private function overlay(AgencySeoContent $content, Business $business, string $site, User $approver): array
    {
        [$path, $kind, $value] = $this->destination($content, $business);
        $change = $this->sites->publish($business, $site, $path, $kind, $value, (int) $approver->id);
         return ['status' => TaskStatus::Completed, 'ref' => 'site:'.$change->uid, 'rollback' => ['change' => $change->uid], 'change' => $change,
            'message' => 'Published. The live page has not been confirmed yet; it is re-checked automatically.'];
    }

    /**
     * Where a draft goes on a served site, and as what.
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>} path, change kind, value
     */
    public function destination(AgencySeoContent $content, Business $business): array
    {
        $slug = (string) ($content->meta['slug'] ?? Str::slug($content->title));
        $value = ['title' => $content->title, 'body' => $content->body];

        return match ($content->type) {
            'article' => ['/blog/'.$slug, 'page', $value + ['description' => $this->summary($content->body)]],
            'service_page', 'location_page' => ['/'.$slug, 'page', $value + ['description' => $this->summary($content->body)]],
            'internal_link' => [(string) ($content->meta['target'] ?? '/'), 'block', ['title' => '', 'body' => '', 'slot' => $content->slot_key,
                'link' => ['path' => $this->linkTarget($content, $business), 'text' => $content->body]]],
            default => [(string) ($content->meta['target'] ?? '/'), 'block', $value + ['slot' => $content->slot_key]],
        };
    }

    private function linkTarget(AgencySeoContent $content, Business $business): string
    {
        return KeywordResearch::pageFor($this->facts->gather($business), (string) $content->meta['service'])
            ?? throw new ExecutionRefused('The page to link to no longer exists.');
    }

    private function article(AgencySeoContent $content, Business $business, User $approver): array
    {
        try {
            $article = $this->articles->create((int) $approver->id, $business, ['title' => Str::limit($content->title, 150, ''), 'body' => $content->body,
                'meta_description' => $this->summary($content->body), 'excerpt' => $this->summary($content->body)]);
            $this->articles->publish((int) $approver->id, $business, $article);
        } catch (ArticleException $e) {
            // Thrown inside run()'s transaction, so the draft article is rolled back with it.
            throw new ExecutionRefused($e->customerMessage());
        }

        return ['status' => TaskStatus::Completed, 'ref' => 'article:'.$article->uid, 'rollback' => ['article' => $article->uid], 'message' => 'The article is published.'];
    }

    private function builder(AgencySeoContent $content, Website $website, User $approver): array
    {
        $website = Website::query()->whereKey($website->id)->lockForUpdate()->firstOrFail();
        $website->pages()->lockForUpdate()->get();
        WebsiteForm::query()->where('website_id', $website->id)->lockForUpdate()->get();
        $live = $website->published_revision_id ? WebsiteRevision::query()->find($website->published_revision_id) : null;
        $clean = $live !== null && SnapshotDiff::same($this->snapshots->build($website), $live->snapshot);
        $link = $content->type === 'internal_link' ? $this->linkTarget($content, $website->business) : null;
        $sections = self::sections($content, $link);

        if (in_array($content->type, ['service_page', 'location_page'], true)) {
            try {
                $this->pages->createPage($website, ['title' => Str::limit($content->title, 147, ''), 'slug' => (string) $content->meta['slug'], 'is_home' => false,
                    'seo_title' => Str::limit($content->title, 67, ''), 'meta_description' => $this->summary($content->body), 'noindex' => false, 'sections' => $sections]);
            } catch (ValidationException $e) {
                throw new ExecutionRefused(collect($e->errors())->flatten()->first() ?? 'The page could not be added.');
            }
        } else {
            $target = trim((string) ($content->meta['target'] ?? '/'), '/');
            $page = $target === '' ? $website->pages()->where('is_home', true)->first() : $website->pages()->where('slug', $target)->first();
            if ($page === null) {
                throw new ExecutionRefused('The target page no longer exists.');
            }
            // A section already in the draft (saved earlier, not yet published) is not added a second time.
            if (! str_contains(json_encode((array) $page->sections), trim(json_encode($sections), '[]'))) {
                $this->pages->updatePage($website, $page, ['sections' => array_merge((array) $page->sections, $sections)]
                    + $page->only(['title', 'slug', 'is_home', 'seo_title', 'meta_description', 'noindex']));
            }
        }

        if (! $clean) {
            return ['status' => TaskStatus::Blocked, 'manual' => true, 'ref' => 'draft:'.$website->uid,
                'message' => 'Saved to the draft. Publish the website from the builder'.($live === null ? '.' : ' after checking its other unpublished changes.')];
        }
        $revision = $this->websites->publish($website->refresh(), (int) $approver->id);

        return ['status' => TaskStatus::Completed, 'ref' => 'revision:'.$revision->uid, 'rollback' => ['revision' => $live->uid, 'published' => $revision->uid], 'message' => 'Published.'];
    }

    /** Has the text saved to the builder draft been published since? */
    public function inPublishedSite(AgencySeoContent $content, Business $business): bool
    {
        $website = Website::query()->where('business_id', $business->id)->first();
        $live = $website?->published_revision_id ? WebsiteRevision::query()->find($website->published_revision_id) : null;
        if ($live === null) {
            return false;
        }
        $isPage = in_array($content->type, ['service_page', 'location_page'], true);
        $slug = trim((string) ($isPage ? $content->meta['slug'] : ($content->meta['target'] ?? '')), '/');
        $page = collect($live->snapshot['pages'] ?? [])->first(fn (array $p): bool => $slug === '' ? (bool) $p['is_home'] : $p['slug'] === $slug);
        $link = $content->type === 'internal_link' ? $this->linkTarget($content, $business) : null;
        $words = fn (array $section): string => (string) preg_replace('/\s+/u', ' ', trim((string) ($section['data']['body'] ?? json_encode($section['data']['items'] ?? []))));

        return $page !== null && collect(self::sections($content, $link))->every(fn (array $wanted): bool => collect($page['sections'])
            ->contains(fn (array $s): bool => $s['type'] === $wanted['type'] && $words($s) === $words($wanted)));
    }

    /** @return list<array{type: string, data: array<string, mixed>}> */
    public static function sections(AgencySeoContent $content, ?string $linkPath = null): array
    {
        if ($content->type === 'internal_link') {
            // A real link: the public page resolves this same-site path to the page's address.
            $blocks = [['type' => 'paragraph', 'text' => '['.str_replace(['[', ']'], '', trim($content->body)).']('.$linkPath.')']];

            return [['type' => 'text', 'data' => ['body' => PageContent::plain($blocks), 'blocks' => $blocks]]];
        }
        if ($content->type === 'faq') {
            preg_match_all('/^###\s+(.+?)\s*\n+(.+?)(?=\n###|\z)/ms', $content->body, $m, PREG_SET_ORDER);
            if ($m !== []) {
                return [['type' => 'faq', 'data' => ['heading' => Str::limit($content->title, 117, ''), 'items' => array_map(
                    fn (array $q): array => ['question' => Str::limit(trim($q[1]), 197, ''), 'answer' => Str::limit(trim($q[2]), 997, '')], array_slice($m, 0, 20))]]];
            }
        }
        $blocks = [];
        foreach (preg_split('/\n{2,}/', trim($content->body)) as $chunk) {
            // A heading is one line; text directly under it is its own block.
            if (preg_match('/^(#{2,4})\s+([^\n]+)\n?(.*)$/s', $chunk, $h)) {
                $blocks[] = ['type' => 'heading', 'level' => strlen($h[1]), 'text' => trim($h[2])];
                if (($chunk = trim($h[3])) === '') {
                    continue;
                }
            }
            if (str_starts_with($chunk, '- ')) {
                $blocks[] = ['type' => 'list', 'items' => array_map(fn ($i) => ['text' => trim(ltrim($i, '- '))], explode("\n", $chunk))];
            } else {
                $blocks[] = ['type' => 'paragraph', 'text' => trim($chunk)];
            }
        }

        // The body is derived from the blocks, so the public page shows the headings and lists rather than the plain text.
        return [['type' => 'text', 'data' => ['heading' => Str::limit($content->title, 117, ''), 'body' => Str::limit(PageContent::plain($blocks), 11900, ''), 'blocks' => $blocks]]];
    }

    private function summary(string $markdown): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', preg_replace(['/^#.*$/m', '/^-\s*/m'], '', $markdown)));

        return mb_strlen($text) <= 155 ? $text : rtrim(mb_substr($text, 0, 152)).'…';
    }
}
