<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\ActivityLog;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\TaskStatus;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\BusinessGoogleLocation;
use App\Models\GbpAutopilotAuthorization;
use App\Models\GbpPublishItem;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * The standing consent Autopilot acts on: one operation, one client, stated limits, granted by the agency owner who
 * confirms the client agreed. Revoking it pulls back anything it approved that has not yet been sent.
 */
final class Authorizations
{
    /** operation => [label, term, min, max, default] */
    public const OPERATIONS = [
        'post' => ['Weekly Google posts written from approved templates', 'max_per_week', 1, 7, 1],
        'photo' => ['Photo uploads that have recorded media rights approval', 'max_per_month', 1, 30, 4],
        'review_reply' => ['Template replies to positive, routine reviews', 'min_rating', 4, 5, 5],
    ];

    public function __construct(private readonly AgencySeoContext $context) {}

    public static function enabled(): bool
    {
        return (bool) config('gbp_autopilot.autopilot.enabled');
    }

    public const NOT_AVAILABLE = 'Autopilot is not available for this account: Google allows automatic use only by the owner of the Google project this service runs on. Use Assisted mode, where a person approves each item.';

    /** Is this one of the project owner's own workspaces? See config gbp_autopilot.autopilot.workspaces. */
    public static function availableFor(Workspace $manager): bool
    {
        return in_array((string) $manager->uid, (array) config('gbp_autopilot.autopilot.workspaces'), true);
    }

    /** @return GbpAutopilotAuthorization|null the live grant for this operation, only while the link it was given under stands */
    public function active(Workspace $agency, Business $business, string $operation): ?GbpAutopilotAuthorization
    {
        $link = $this->context->relationship((int) $agency->id, $business);
        if ($link === null || ! self::availableFor($agency)) {
            return null;
        }

        $grant = GbpAutopilotAuthorization::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->where('relationship_id', $link->id)->where('operation', $operation)->whereNull('revoked_at')->latest('id')->first();

        return $grant !== null && self::current($grant) ? $grant : null;
    }

    /** Not lapsed, and the business is still connected to the profile that was agreed to. */
    public static function current(GbpAutopilotAuthorization $grant): bool
    {
        if ($grant->expires_at !== null && \Illuminate\Support\Carbon::parse($grant->expires_at)->isPast()) {
            return false;
        }

        return $grant->business_google_location_id !== null
            && (int) self::profileOf((int) $grant->business_id) === (int) $grant->business_google_location_id;
    }

    public static function connected(int $businessId): bool
    {
        return self::profileOf($businessId) !== null;
    }

    private static function profileOf(int $businessId): ?int
    {
        return BusinessGoogleLocation::query()->where('business_id', $businessId)->where('has_voice_of_merchant', true)->orderBy('id')->value('id');
    }

    /** Is this grant still one Autopilot may act on right now? */
    public function stands(int $authorizationId, Business $business): bool
    {
        $grant = GbpAutopilotAuthorization::query()->whereKey($authorizationId)->where('business_id', $business->id)->whereNull('revoked_at')->first();
        if (! self::enabled() || $grant === null || ! self::current($grant)) {
            return false;
        }
        $agency = Workspace::query()->find($grant->agency_workspace_id);

        return $agency !== null && self::availableFor($agency) && (int) $this->context->relationship((int) $agency->id, $business)?->id === (int) $grant->relationship_id
            && $this->context->hasAuthority((int) $grant->granted_by_user_id, $agency)
            && GbpSettings::mode((int) $agency->id, (int) $business->id) === GbpSettings::AUTOPILOT;
    }

    /** @throws ExecutionRefused */
    public function grant(User $actor, Workspace $agency, Business $business, string $operation, int $limit, string $consentNote): GbpAutopilotAuthorization
    {
        $spec = self::OPERATIONS[$operation] ?? throw new ExecutionRefused('That operation cannot run automatically.');
        $link = $this->context->relationship((int) $agency->id, $business);
        if ($link === null || ! $this->context->maySpend($actor, $agency)) {
            throw new ExecutionRefused('Only the agency owner can authorize Autopilot for a linked client.');
        }
        if (! self::availableFor($agency)) {
            throw new ExecutionRefused(self::NOT_AVAILABLE);
        }
        $consentNote = trim($consentNote);
        if (mb_strlen($consentNote) < 10) {
            throw new ExecutionRefused('Record how the client agreed (who, when, and where it is kept).');
        }
        if (self::profileOf((int) $business->id) === null) {
            throw new ExecutionRefused('Connect and verify the Google profile first: the authorization is for that profile.');
        }
        [, $term, $min, $max] = $spec;

        return DB::transaction(function () use ($actor, $agency, $business, $operation, $limit, $consentNote, $link, $term, $min, $max, $spec) {
            $this->revoke($actor, $agency, $business, $operation, 'Replaced by a new authorization.');
            $grant = GbpAutopilotAuthorization::query()->create([
                'agency_workspace_id' => $agency->id, 'business_id' => $business->id, 'relationship_id' => $link->id, 'operation' => $operation,
                'terms' => [$term => max($min, min($max, $limit))], 'consent_note' => mb_substr($consentNote, 0, 300),
                'granted_by_user_id' => $actor->id, 'granted_at' => now(),
                'expires_at' => now()->addDays(max(1, min(365, (int) config('gbp_autopilot.authorization_days', 180)))),
                'business_google_location_id' => self::profileOf((int) $business->id),
            ]);
            ActivityLog::record((int) $agency->id, (int) $business->id, 'authorized', 'Autopilot authorized for '.$business->name.': '.$spec[0].'.',
                ['actor_user_id' => $actor->id, 'trigger' => 'manual']);

            return $grant;
        });
    }

    /**
     * Stops one operation (or all) and returns unsent items it approved to the queue. The caller has already checked
     * the actor: the agency's staff, or the client business's own manager (who may always stop it).
     */
    public function revoke(User $actor, Workspace $agency, Business $business, ?string $operation = null, string $reason = 'Revoked.'): int
    {
        $grants = GbpAutopilotAuthorization::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->whereNull('revoked_at')->when($operation !== null, fn ($q) => $q->where('operation', $operation))->get();
        foreach ($grants as $grant) {
            $grant->update(['revoked_at' => now(), 'revoked_by_user_id' => $actor->id, 'revoke_reason' => mb_substr($reason, 0, 120)]);
            $this->pullBack($grant);
            ActivityLog::record((int) $agency->id, (int) $business->id, 'revoked', 'Autopilot authorization removed for '.$business->name.': '
                .(self::OPERATIONS[$grant->operation][0] ?? $grant->operation).'.', ['actor_user_id' => $actor->id, 'trigger' => 'manual']);
        }

        return $grants->count();
    }

    private function pullBack(GbpAutopilotAuthorization $grant): void
    {
        $tasks = AgencySeoTask::query()->where('business_id', $grant->business_id)->where('payload->autopilot', $grant->id)
            ->whereIn('status', [TaskStatus::Approved->value, TaskStatus::Scheduled->value])->get();
        foreach ($tasks as $task) {
            $uid = $task->action_type === 'gbp_item' ? $task->payload['item']
                : substr((string) DB::table('agency_seo_contents')->where('uid', $task->payload['content'] ?? '')->value('published_ref'), 4);
            $pulled = GbpPublishItem::query()->where('business_id', $grant->business_id)->where('uid', $uid)->where('status', GbpPublishItem::STATUS_APPROVED)
                ->update(['status' => GbpPublishItem::STATUS_DRAFT, 'approved_at' => null, 'approved_by_user_id' => null]);
            // Already on its way or published: the record stays as it is.
            if ($pulled === 0 && $task->status === TaskStatus::Scheduled) {
                continue;
            }
            $task->update(['status' => TaskStatus::AwaitingApproval, 'approved_at' => null, 'approved_by_user_id' => null, 'scheduled_for' => null,
                'executed_at' => null, 'failure_reason' => null, 'payload' => array_diff_key($task->payload, ['autopilot' => 1, 'approved_token' => 1])]);
        }
    }
}
