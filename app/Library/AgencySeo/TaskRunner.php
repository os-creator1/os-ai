<?php

namespace App\Library\AgencySeo;

use App\Library\GbpAutopilot\Authorizations;
use App\Library\GbpAutopilot\GbpSettings;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\GbpPublishItem;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs an approved task exactly once. The world is checked again first: relationship, authority, pause, permission,
 * budget, and that the recommendation is still the one that was approved.
 */
final class TaskRunner
{
    public const MAX_ATTEMPTS = 3;

    public const VERIFY_BATCH = 300;

    public const STALE_MINUTES = 15;

    public function __construct(
        private readonly AgencySeoContext $context,
        private readonly Executor $executor,
        private readonly ClientRefresher $refresher,
    ) {}

    public function run(int $taskId): void
    {
        $task = AgencySeoTask::query()->find($taskId);
        if ($task === null || $task->status !== TaskStatus::Approved || $task->scheduled_for?->isFuture()) {
            return;
        }

        // One task per client at a time; another worker's turn is left to the sweeper.
        $lock = Cache::lock('agency-seo:client:'.$task->business_id, 300);
        if (! $lock->get()) {
            return;
        }

        try {
            $this->attempt($task);
        } finally {
            $lock->release();
        }
    }

    private function attempt(AgencySeoTask $task): void
    {
        $business = Business::query()->find($task->business_id);
        $agency = Workspace::query()->find($task->agency_workspace_id);
        $link = $business && $agency ? $this->context->relationship((int) $agency->id, $business) : null;
        if ($link === null || (int) $link->id !== (int) $task->relationship_id) {
            $this->finish($task, TaskStatus::Superseded, 'The client is no longer linked to this agency.');

            return;
        }
        if ($this->context->paused((int) $agency->id, (int) $business->id)) {
            return; // stays approved; runs after resume (and is re-checked then)
        }
        $approver = User::query()->find($task->approved_by_user_id);
        if ($approver === null || ! $this->context->hasAuthority((int) $approver->id, $agency)) {
            $this->finish($task, TaskStatus::Failed, 'The person who approved this no longer has access to the agency.');

            return;
        }
        if ($this->context->decision((int) $agency->id, (int) $business->id, (string) ($task->payload['permission'] ?? '')) === Permissions::DISABLED) {
            $this->finish($task, TaskStatus::Failed, 'This kind of action was switched off.');

            return;
        }
        if (($task->recurring_cost || $task->cost_micros > 0)
            && ($refusal = AgencyBudget::refusal((int) $agency->id, (int) $business->id, (int) $task->cost_micros)) !== null) {
            $this->finish($task, TaskStatus::Failed, $refusal);

            return;
        }
        if (GbpSettings::mode((int) $agency->id, (int) $business->id) === GbpSettings::MANUAL && Approvals::writesToGoogle($task)) {
            return; // held: the client is in Manual mode now
        }
        // Autopilot's approval lasts only as long as the authorization it rested on.
        if (isset($task->payload['autopilot']) && ! app(Authorizations::class)->stands((int) $task->payload['autopilot'], $business)) {
            $task->update(['status' => TaskStatus::AwaitingApproval, 'approved_at' => null, 'approved_by_user_id' => null, 'scheduled_for' => null,
                'payload' => array_diff_key($task->payload, ['autopilot' => 1, 'approved_token' => 1])]);

            return;
        }
        if (($task->payload['approved_token'] ?? null) !== $task->token()) {
            $task->update(['status' => TaskStatus::AwaitingApproval, 'approved_at' => null, 'approved_by_user_id' => null, 'scheduled_for' => null]);
            ActivityLog::task($task, 'stale', '"'.$task->title.'" for '.$business->name.' is not what was approved, so it was not run.');

            return;
        }
        // A requested change is not planned from facts; ProfileWriter refuses it if Google changed since it was prepared.
        if ($task->action_type !== 'geo_scan' && $task->rule_id !== \App\Library\GbpAutopilot\ChangeRequests::RULE && ! $this->unchanged($task, $link, $business)) {
            return; // TaskStore::sync has already moved it back to the queue (or closed it)
        }

        $claimed = AgencySeoTask::query()->whereKey($task->id)->where('status', TaskStatus::Approved->value)
            ->update(['status' => TaskStatus::Executing->value, 'attempts' => $task->attempts + 1, 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }
        $task->refresh();

        try {
            $result = $this->executor->run($task, $link, $business, $approver);
        } catch (ExecutionRefused $e) {
            $this->finish($task, $e->status, $e->getMessage());

            return;
        } catch (Throwable $e) {
            Log::warning('Agency SEO task failed.', ['task' => $task->uid, 'exception' => $e::class, 'message' => $e->getMessage()]);
            if ($task->attempts < self::MAX_ATTEMPTS) {
                $task->update(['status' => TaskStatus::Approved, 'scheduled_for' => now()->addMinutes(5 ** $task->attempts),
                    'failure_reason' => 'Temporary problem; it will be retried.']);
            } else {
                $this->finish($task, TaskStatus::Failed, 'It failed '.self::MAX_ATTEMPTS.' times. Check the client and try again.');
            }

            return;
        }

        $status = $result['status'];
        // Nothing was done for want of something that can be connected later: it may be approved again.
        // `manual`: a person finishes it outside this screen, and may say so.
        $payload = array_diff_key($task->payload, ['retry' => 1, 'manual' => 1])
            + (($result['retry'] ?? false) ? ['retry' => true] : []) + (($result['manual'] ?? false) ? ['manual' => true] : []);
        $task->update(['payload' => $payload,
            'status' => $status, 'failure_reason' => $status === TaskStatus::Completed || $status === TaskStatus::Verified ? null : $result['message'],
            'rollback' => $result['rollback'] ?? null, 'executed_at' => now(), 'scheduled_for' => null,
            'verified_at' => $status === TaskStatus::Verified ? now() : null,
        ]);
        ActivityLog::task($task, $status->value, $task->title.' for '.$business->name.': '.$result['message'], [
            'actor_user_id' => $approver->id, 'result' => $result['message'], 'cost_micros' => $result['cost'] ?? 0,
        ]);
    }

    /** Re-plan from current facts; an approval never outlives the thing it approved. */
    private function unchanged(AgencySeoTask $task, $link, Business $business): bool
    {
        $drafts = $this->refresher->drafts($link, $business);
        foreach ($drafts as $draft) {
            if ($draft['rule'] === $task->rule_id && $draft['subject'] === $task->subject && TaskStore::hash($draft) === $task->input_hash) {
                return true;
            }
        }
        $this->refresher->sync($link, $business, $drafts);
        ActivityLog::task($task, 'stale', '"'.$task->title.'" for '.$business->name.' changed after it was approved, so it was not run.');

        return false;
    }

    private function finish(AgencySeoTask $task, TaskStatus $status, string $message): void
    {
        $task->update(['status' => $status, 'failure_reason' => $message, 'scheduled_for' => null]);
        ActivityLog::task($task, $status->value, $task->title.': '.$message, ['failure_reason' => $message]);
    }

    /** Due retries, stuck runs, and follow-up verification. Safe to run any number of times. */
    public function sweep(): int
    {
        // A worker died mid-run: the outcome is unknown, so it is never replayed.
        foreach (AgencySeoTask::query()->where('status', TaskStatus::Executing->value)
            ->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))->limit(100)->get() as $task) {
            $this->finish($task, TaskStatus::Failed, 'The run was interrupted and its outcome is unknown. Check the client before approving again.');
        }

        // A scan whose worker died: what was charged is unknown, so its reservation stays counted.
        \App\Models\AgencySeoGeoScan::query()->where('status', 'running')->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => 'failed', 'failure_reason' => 'The scan was interrupted.', 'completed_at' => now()]);

        $due = AgencySeoTask::query()->where('status', TaskStatus::Approved->value)
            ->where(fn ($q) => $q->whereNull('scheduled_for')->orWhere('scheduled_for', '<=', now()))
            ->orderBy('approved_at')->get(['id', 'agency_workspace_id', 'business_id'])
            // Held work is left out before the batch is cut, so it cannot keep other clients' turns.
            ->lazy()->reject(fn (AgencySeoTask $t): bool => $this->context->paused((int) $t->agency_workspace_id, (int) $t->business_id))
            ->take(50)->pluck('id')->collect();
        foreach ($due as $id) {
            try {
                $this->run((int) $id);
            } catch (Throwable $e) {
                Log::warning('Agency SEO sweep failed for one task.', ['task_id' => $id, 'exception' => $e::class]);
            }
        }

        $this->verify();

        return $due->count();
    }

    /** Read back what was sent or patched. Nothing is called verified without seeing it. */
    public function verify(): void
    {
        // Only what can be checked: a Blocked task waits for a person, except a patch someone may have deployed.
        // Least recently looked at first, so a long list of unresolved ones cannot keep others from their turn.
        $waiting = AgencySeoTask::query()->whereNotNull('executed_at')
            ->where(fn ($q) => $q->where(fn ($s) => $s->where('status', TaskStatus::Scheduled->value)->whereIn('action_type', ['gbp_item', 'gbp_profile', 'content', 'static_patch']))
                ->orWhere(fn ($b) => $b->where('status', TaskStatus::Blocked->value)->whereIn('action_type', ['gbp_item', 'static_patch']))
                // Saved to a builder draft, or a title change waiting there: published by the owner, it is done.
                ->orWhere(fn ($b) => $b->where('status', TaskStatus::Blocked->value)->where('action_type', 'website_meta'))
                ->orWhere(fn ($b) => $b->where('status', TaskStatus::Blocked->value)->where('action_type', 'content')
                    ->whereIn('payload->content', \App\Models\AgencySeoContent::query()->select('uid')->whereNull('published_at')->where('published_ref', 'like', 'draft:%'))))
            ->orderBy('updated_at')->orderBy('id')->limit(self::VERIFY_BATCH)->get();
        foreach ($waiting as $task) {
            $task->touch();
            if ($task->action_type === 'gbp_profile') {
                $this->verifyProfile($task);

                continue;
            }
            if ($task->status === TaskStatus::Blocked && $task->action_type !== 'gbp_item') {
                $this->confirmPublished($task);

                continue;
            }
            if ($task->action_type === 'content') {
                $this->verifyPost($task);

                continue;
            }
            if ($task->action_type === 'gbp_item') {
                $item = GbpPublishItem::query()->where('business_id', $task->business_id)->where('uid', $task->payload['item'])->first();
                if ($item?->status === GbpPublishItem::STATUS_PUBLISHED) {
                    $task->update(['status' => TaskStatus::Verified, 'verified_at' => now(), 'failure_reason' => null]);
                    ActivityLog::task($task, 'verified', $task->title.' is published on Google.', ['verification' => 'Google accepted the item.']);
                } elseif ($item === null || $item->status === GbpPublishItem::STATUS_FAILED) {
                    $this->finish($task, TaskStatus::Failed, 'Google did not accept it ('.($item?->failure_reason ?: 'item removed').').');
                }
            } elseif ($task->action_type === 'static_patch') {
                $this->confirmPublished($task);
            }
        }
        $this->verifySites();
    }

    private function verifyProfile(AgencySeoTask $task): void
    {
        $business = Business::query()->find($task->business_id);
        if ($task->status !== TaskStatus::Scheduled || $business === null) {
            return;
        }
        try {
            if (app(Gbp\ProfileWriter::class)->live($task, $business)) {
                $task->update(['status' => TaskStatus::Verified, 'verified_at' => now(), 'failure_reason' => null]);
                ActivityLog::task($task, 'verified', $task->title.' is visible on Google.', ['verification' => 'Read back from the profile.']);
            } elseif ($task->executed_at?->lt(now()->subDays(14))) {
                $this->finish($task, TaskStatus::Failed, 'Google still does not show this change after 14 days. It may have been declined; check the profile.');
            }
        } catch (Throwable $e) {
            Log::warning('Agency SEO could not verify a profile change.', ['task' => $task->uid, 'exception' => $e::class]);
        }
    }

    /** A change left for a person to publish or deploy: done once it is found on the site. */
    public function confirmPublished(AgencySeoTask $task): void
    {
        if ($task->action_type === 'static_patch') {
            if (app(StaticSeoPatch::class)->live($task)) {
                $task->update(['status' => TaskStatus::Verified, 'verified_at' => now(), 'failure_reason' => null]);
                ActivityLog::task($task, 'verified', $task->title.' is live on the built page.', ['verification' => 'Read from the built page.']);
            }

            return;
        }
        $business = Business::query()->find($task->business_id);
        if ($business === null) {
            return;
        }
        try {
            if ($task->action_type === 'content') {
                $content = \App\Models\AgencySeoContent::query()->where('uid', $task->payload['content'])->first();
                if ($content === null || ! app(Content\ContentPublisher::class)->inPublishedSite($content, $business)) {
                    return;
                }
                $content->update(['published_at' => now()]);
            } else {
                $website = \App\Models\Website::query()->where('business_id', $business->id)->first();
                $live = $website?->published_revision_id ? \App\Models\WebsiteRevision::query()->find($website->published_revision_id) : null;
                $page = collect($live?->snapshot['pages'] ?? [])->firstWhere('uid', $task->payload['page'] ?? null);
                $field = ($task->payload['field'] ?? '') === 'seo_title' ? 'seo_title' : 'meta_description';
                if ($page === null || ($page['seo'][$field] ?? null) !== trim((string) ($task->proposed_value['v'] ?? ''))) {
                    return;
                }
            }
        } catch (ExecutionRefused) {
            return;
        }
        $task->update(['status' => TaskStatus::Verified, 'verified_at' => now(), 'executed_at' => now(), 'failure_reason' => null]);
        ActivityLog::task($task, 'verified', $task->title.' is published on the website.', ['verification' => 'Found in the published website.']);
    }

    private function verifyPost(AgencySeoTask $task): void
    {
        $ref = (string) \Illuminate\Support\Facades\DB::table('agency_seo_contents')->where('uid', $task->payload['content'] ?? '')->value('published_ref');
        if ($task->status !== TaskStatus::Scheduled || ! str_starts_with($ref, 'gbp:')) {
            return;
        }
        $item = GbpPublishItem::query()->where('business_id', $task->business_id)->where('uid', substr($ref, 4))->first();
        if ($item?->status === GbpPublishItem::STATUS_PUBLISHED) {
            \Illuminate\Support\Facades\DB::table('agency_seo_contents')->where('uid', $task->payload['content'])->update(['published_at' => now(), 'updated_at' => now()]);
            $task->update(['status' => TaskStatus::Verified, 'verified_at' => now(), 'failure_reason' => null]);
            ActivityLog::task($task, 'verified', $task->title.' is published on Google.', ['verification' => 'Google accepted the post.']);
        } elseif ($item === null || $item->status === GbpPublishItem::STATUS_FAILED) {
            $this->finish($task, TaskStatus::Failed, 'Google did not accept it ('.($item?->failure_reason ?: 'item removed').').');
        }
    }

    /** Published site changes not yet seen on the live page are read again. */
    private function verifySites(): void
    {
        $sites = app(Sites\SitePublisher::class);
        foreach (\App\Models\AgencySeoSiteChange::query()->where('status', 'published')->whereNull('verified_at')->orderBy('updated_at')->orderBy('id')->limit(20)->get() as $change) {
            $change->touch();
            if (! $sites->verify($change)) {
                continue;
            }
            $task = AgencySeoTask::query()->where('business_id', $change->business_id)->where('status', TaskStatus::Completed->value)
                ->whereIn('action_type', ['content', 'site_meta'])->get()->first(fn ($t) => ($t->rollback['change'] ?? null) === $change->uid);
            $task?->update(['status' => TaskStatus::Verified, 'verified_at' => now(), 'failure_reason' => null]);
        }
    }
}
