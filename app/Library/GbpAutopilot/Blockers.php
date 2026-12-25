<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\AgencySeo\Gbp\ProfileWriter;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\GbpPublishing\GbpPublishingEligibility;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\GbpAutopilotAuthorization;
use App\Models\GbpAutomationSetting;
use App\Models\GbpPublishItem;
use App\Models\Notifications;
use App\Models\Workspace;

/**
 * Why routine work is not happening, in plain words with what to do about it. Read from stored records and settings;
 * it calls nothing. `severity` is "blocking" (nothing of that kind goes out) or "warning".
 */
final class Blockers
{
    /** An approved item still not sent after this long is stuck. */
    private const STUCK_HOURS = 24;

    public function __construct(
        private readonly AgencySeoContext $context,
        private readonly Authorizations $authorizations,
        private readonly GbpPublishingEligibility $eligibility,
    ) {}

    /** @return list<array{key: string, severity: string, problem: string, fix: string}> */
    public function for(Workspace $agency, Business $business): array
    {
        $out = [];
        $add = function (string $key, string $problem, string $fix, string $severity = 'blocking') use (&$out): void {
            $out[] = compact('key', 'severity', 'problem', 'fix');
        };
        $mode = GbpSettings::mode((int) $agency->id, (int) $business->id);
        if ($mode === GbpSettings::MANUAL) {
            $add('manual', 'This business is in Manual mode, so nothing is sent to Google.', 'Change the mode to Assisted or Autopilot.', 'warning');
        }
        if ($this->context->paused((int) $agency->id, (int) $business->id)) {
            $add('paused', 'Automation is paused.', 'Resume it.');
        }
        if (! $this->eligibility->allows($business)) {
            $add('plan', 'The plan for this business does not include Google Business Profile.', 'Upgrade the plan.');
        }
        if (! GbpPublisher::enabled()) {
            $add('publishing_off', 'Google publishing is switched off on this server.', 'The platform operator sets GBP_PUBLISHING_ENABLED.');
        }
        if (! ProfileWriter::enabled()) {
            $add('writes_off', 'Google profile editing is switched off on this server.', 'The platform operator sets AGENCY_SEO_GBP_WRITES_ENABLED.', 'warning');
        }
        $profileReady = app(ProfileAudit::class)->writable($business) !== null;
        if (! $profileReady) {
            $add('connection', 'No connected, verified Google Business Profile.', 'Connect the profile and finish Google verification.');
        }
        if ($mode === GbpSettings::AUTOPILOT && ! Authorizations::availableFor($agency)) {
            $add('autopilot_unavailable', Authorizations::NOT_AVAILABLE, 'Change the mode to Assisted.');
        } elseif ($mode === GbpSettings::AUTOPILOT) {
            if (! Authorizations::enabled()) {
                $add('autopilot_off', 'Autopilot is switched off on this server, so items wait for approval.', 'The platform operator sets GBP_AUTOPILOT_ENABLED.');
            }
            if (! ChangeNotices::enabled()) {
                $add('notices_off', 'Change notices are switched off on this server, so Autopilot waits.', 'The platform operator sets GBP_CHANGE_NOTICES_ENABLED.');
            } elseif (ChangeNotices::address((int) $agency->id, $business) === null) {
                $add('notice_address', 'No email address to tell this business about changes. Google requires that within 48 hours.', 'Add the client\'s address in its Google preferences.');
            }
            $lapsed = GbpAutopilotAuthorization::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->whereNull('revoked_at')->get()
                ->reject(fn (GbpAutopilotAuthorization $g): bool => Authorizations::current($g));
            if ($lapsed->isNotEmpty()) {
                $add('reauthorize', 'An Autopilot authorization has expired or was for a different Google profile.', 'Ask the client again and authorize it anew.');
            }
            $granted = array_filter(array_keys(Authorizations::OPERATIONS), fn (string $op): bool => $this->authorizations->active($agency, $business, $op) !== null);
            if ($granted === []) {
                $add('unauthorized', 'Autopilot is on but nothing has been authorized.', 'Authorize posts, photos or review replies.');
            }
            if (array_intersect(['post', 'photo'], $granted) !== [] && MediaRights::approvedPhoto($business) === null) {
                $add('photos', 'No photo has recorded media rights, so Autopilot cannot post or upload.', 'Approve photos under "Photos and media rights".');
            }
        }
        $facts = app(ClientFacts::class)->gather($business);
        if ($facts['services'] === [] || empty($facts['locations'][0]['city'])) {
            $add('facts', 'The business has no recorded service or town, so posts cannot be written.', 'Add its services and location.');
        }
        if ($profileReady && ProfileAudit::latest((int) $business->id) === null) {
            $add('stale', 'The profile has not been read recently.', 'It is read again on the next daily run.', 'warning');
        }

        if (($late = ChangeNotices::overdue((int) $business->id)) > 0) {
            $add('notice_overdue', $late.' '.($late === 1 ? 'change was' : 'changes were').' made more than 48 hours ago without the business being told.',
                'Add its notice address, or tell it yourself today.', 'warning');
        }

        $failed = GbpPublishItem::query()->where('business_id', $business->id)->where('status', GbpPublishItem::STATUS_FAILED)
            ->where('updated_at', '>=', now()->subDays(14))->count();
        if ($failed > 0) {
            $add('failed_items', $failed.' '.($failed === 1 ? 'item' : 'items').' failed to publish in the last 14 days.', 'Open the publishing history; nothing is retried on its own.', 'warning');
        }
        $stuck = GbpPublishItem::query()->where('business_id', $business->id)->where('status', GbpPublishItem::STATUS_APPROVED)
            ->where('approved_at', '<', now()->subHours(self::STUCK_HOURS))->count();
        if ($stuck > 0) {
            $add('stuck', $stuck.' approved '.($stuck === 1 ? 'item has' : 'items have').' not been sent after a day.', 'Check the problems above and that the scheduler is running.');
        }
        $tasks = AgencySeoTask::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->whereIn('action_type', ['gbp_item', 'gbp_profile', 'content'])->where('status', TaskStatus::Failed->value)
            ->where('updated_at', '>=', now()->subDays(14))->latest('updated_at')->limit(3)->get();
        foreach ($tasks as $task) {
            $add('task:'.$task->uid, $task->title.': '.$task->failure_reason, 'Review it in Approvals.', 'warning');
        }

        return $out;
    }

    /** One notification when something new starts blocking; silent while it stays the same. */
    public function alert(Workspace $agency, Business $business): void
    {
        $row = GbpAutomationSetting::query()->firstOrNew(['agency_workspace_id' => $agency->id, 'business_id' => $business->id]);
        if (GbpSettings::mode((int) $agency->id, (int) $business->id) !== GbpSettings::AUTOPILOT) {
            return;
        }
        $blocking = array_values(array_filter($this->for($agency, $business), fn (array $b): bool => $b['severity'] === 'blocking' && $b['key'] !== 'paused'));
        $hash = $blocking === [] ? null : sha1(implode('|', array_column($blocking, 'key')));
        if ($hash === $row->alerted_hash) {
            return;
        }
        $row->alerted_hash = $hash;
        $row->save();
        if ($hash !== null && $agency->owner_user_id !== null) {
            Notifications::create(['user_id' => $agency->owner_user_id, 'notification_for' => 'customer', 'notification_type' => 'google_business_profile',
                'message' => mb_substr('Google automation is blocked for '.$business->name.': '.$blocking[0]['problem'], 0, 250), 'mark_read' => 0]);
        }
    }
}
