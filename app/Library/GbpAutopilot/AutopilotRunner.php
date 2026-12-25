<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\Approvals;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\TaskStatus;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\GbpAutopilotAuthorization;
use App\Models\GbpPublishItem;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Autopilot has no publishing path of its own: it approves eligible queue items on the authorizer's recorded consent,
 * through the same Approvals call a click makes, so every pause, permission, freshness and limit check still applies.
 * Profile edits are never eligible.
 */
final class AutopilotRunner
{
    public function __construct(
        private readonly Authorizations $authorizations,
        private readonly Approvals $approvals,
        private readonly AgencySeoContext $context,
    ) {}

    /** @return int items approved */
    public function run(Workspace $agency, Business $business): int
    {
        if (! Authorizations::enabled() || GbpSettings::mode((int) $agency->id, (int) $business->id) !== GbpSettings::AUTOPILOT
            || $this->context->paused((int) $agency->id, (int) $business->id)
            // Nothing runs unwatched that the business cannot be told about within 48 hours.
            || ! ChangeNotices::canNotify((int) $agency->id, $business)) {
            return 0;
        }
        $approved = 0;
        foreach (array_keys(Authorizations::OPERATIONS) as $operation) {
            $grant = $this->authorizations->active($agency, $business, $operation);
            $actor = $grant === null ? null : User::query()->find($grant->granted_by_user_id);
            if ($actor === null || ! $this->authorizations->stands((int) $grant->id, $business)) {
                continue;
            }
            foreach ($this->eligible($agency, $business, $operation, $grant) as $task) {
                try {
                    $this->approvals->approve($actor, $agency, $task->uid, $task->token(), (int) $grant->id);
                    $approved++;
                } catch (ExecutionRefused) {
                    // It stays in the queue for a person, who sees why when they try.
                }
            }
        }

        return $approved;
    }

    /** @return list<AgencySeoTask> only as many as the authorization's limit still allows */
    private function eligible(Workspace $agency, Business $business, string $operation, GbpAutopilotAuthorization $grant): array
    {
        $tasks = AgencySeoTask::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->where('status', TaskStatus::AwaitingApproval->value)->where('edited', false)
            ->whereIn('action_type', $operation === 'post' ? ['content'] : ['gbp_item'])->orderBy('id')->get();
        $used = fn (int $days): int => AgencySeoTask::query()->where('business_id', $business->id)->where('payload->autopilot', $grant->id)
            ->where('approved_at', '>=', now()->subDays($days))->count();

        // An Autopilot post goes out unseen, so it needs a photo whose rights were recorded.
        $hasApprovedPhoto = MediaRights::approvedPhoto($business) !== null;

        return match ($operation) {
            // Posts: template-written only, due within the coming week, one per calendar date.
            'post' => $tasks->filter(function (AgencySeoTask $t) use ($business, $hasApprovedPhoto) {
                if (! $hasApprovedPhoto || ($t->payload['type'] ?? null) !== 'gbp_post' || $t->payload['on'] > now()->addDays(7)->toDateString()) {
                    return false;
                }
                $source = DB::table('agency_seo_contents')->where('business_id', $business->id)->where('uid', $t->payload['content'])->value('source');

                return $source === 'template' && PostGuard::problems((string) ($t->proposed_value['v'] ?? '')) === [];
            })->take(max(0, (int) ($grant->terms['max_per_week'] ?? 0) - $used(7)))->values()->all(),

            'photo' => $tasks->filter(function (AgencySeoTask $t) use ($business) {
                if (($t->payload['kind'] ?? null) !== 'photo') {
                    return false;
                }
                $item = GbpPublishItem::query()->where('business_id', $business->id)->where('uid', $t->payload['item'])->first();

                return $item !== null && MediaRights::decision((int) $business->id, (int) $item->website_asset_id)?->decision === 'approved';
            })->take(max(0, (int) ($grant->terms['max_per_month'] ?? 0) - $used(30)))->values()->all(),

            // Replies: the rating floor and no sensitive wording; at most five a day.
            'review_reply' => $tasks->filter(function (AgencySeoTask $t) use ($business, $grant) {
                if (($t->payload['kind'] ?? null) !== 'review_reply') {
                    return false;
                }
                $item = GbpPublishItem::query()->where('business_id', $business->id)->where('uid', $t->payload['item'])->first();

                return $item !== null && $item->failure_reason !== 'possible_duplicate' && (int) $item->review_rating >= max(4, (int) ($grant->terms['min_rating'] ?? 5))
                    && ReviewTriage::reasons((int) $item->review_rating, (string) $item->review_excerpt) === [];
            })->take(max(0, 5 - $used(1)))->values()->all(),

            default => [],
        };
    }
}
