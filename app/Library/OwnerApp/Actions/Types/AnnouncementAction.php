<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\Actions\OwnerAction;
use App\Jobs\PlatformAutomation\SendAnnouncementTestPush;
use App\Library\Mobile\MobileRecipients;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\PlatformAutomation\Announcements\PlatformAnnouncementAudience;
use App\Library\PlatformAutomation\Announcements\PlatformAnnouncementManager;
use App\Models\PlatformAnnouncement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Publish, schedule or cancel an announcement through the one canonical announcement manager. The preview shows the
 * message and how many people it reaches; if the audience changes before approval the preview goes stale.
 */
class AnnouncementAction implements OwnerAction
{
    public function __construct(private readonly PlatformAnnouncementManager $announcements)
    {
    }

    public function key(): string
    {
        return 'owner_announcement';
    }

    public function description(): string
    {
        return 'Publish, schedule or cancel an announcement';
    }

    public function sensitive(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['announcement' => ['required', 'uuid'], 'op' => ['required', 'in:publish,schedule,cancel,test'], 'publish_at' => ['nullable', 'date', 'required_if:op,schedule'],
            'test_email' => ['nullable', 'email', 'required_if:op,test']];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $a = PlatformAnnouncement::query()->where('uid', $args['announcement'])->first()
            ?? throw new OwnerAppException('not_found', 'That announcement does not exist.', 404);
        $op = $args['op'];
        $status = $a->effectiveStatus()->value;
        $push = in_array('push', (array) $a->channels, true);

        if ($push && $op !== 'cancel' && ! config('mobile.push.enabled')) {
            throw new OwnerAppException('refused', 'Phone notifications are turned off on the server (MOBILE_PUSH_ENABLED). Remove the push channel or turn them on.');
        }

        if ($op === 'test') {
            return $this->testPlan($a, (string) $args['test_email']);
        }

        if ($op !== 'cancel' && ! in_array($status, ['draft', 'scheduled'], true)) {
            throw new OwnerAppException('refused', 'Only a draft or scheduled announcement can be sent.');
        }

        if ($op === 'cancel' && in_array($status, ['cancelled', 'expired'], true)) {
            throw new OwnerAppException('refused', 'It has already finished.');
        }

        $publishAt = $op === 'schedule' ? CarbonImmutable::parse($args['publish_at']) : null;

        if ($publishAt !== null && ! $publishAt->isFuture()) {
            throw new OwnerAppException('refused', 'Pick a time in the future.');
        }

        if ($op !== 'cancel' && $a->expires_at !== null && $a->expires_at->lte($publishAt ?? now())) {
            throw new OwnerAppException('refused', 'It would expire before it is published.');
        }

        $ids = PlatformAnnouncementAudience::query((array) $a->audience)->pluck('users.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $recipients = count($ids);

        if ($op !== 'cancel' && $recipients === 0) {
            throw new OwnerAppException('refused', 'Nobody is in that audience.');
        }

        $title = ['publish' => 'Send ', 'schedule' => 'Schedule ', 'cancel' => 'Cancel '][$op] . '"' . $a->title . '"';

        return new ActionPlan(
            title: $title,
            lines: array_values(array_filter([
                ['label' => 'Title', 'value' => $a->title],
                ['label' => 'Message', 'value' => $a->body],
                ['label' => 'Shown as', 'value' => implode(', ', (array) $a->channels) . ' · ' . $a->severity],
                ['label' => $op === 'cancel' ? 'Audience' : 'Reaches now', 'value' => $recipients . ' people'],
                $push && $op !== 'cancel' ? ['label' => 'With a phone that can be notified', 'value' => $this->reachableByPush((array) $a->audience) . ' of them'] : null,
                $publishAt ? ['label' => 'Publishes', 'value' => $publishAt->utc()->format('M j, Y H:i') . ' UTC'] : null,
                $a->expires_at ? ['label' => 'Expires', 'value' => $a->expires_at->format('M j, Y H:i') . ' UTC'] : null,
            ])),
            warnings: $op === 'cancel' && $status === 'published'
                ? ['Banners disappear now. Notifications and emails already delivered cannot be recalled.']
                : array_values(array_filter([
                    in_array('email', (array) $a->channels, true) && $op !== 'cancel' ? 'This sends email.' : null,
                    $op === 'schedule' ? 'Who receives it is worked out again when it is sent, so the number can differ then.' : null,
                ])),
            state: ['status' => $status, 'updated' => $a->updated_at?->getTimestamp(), 'content' => [$a->title, $a->body, $a->channels, $a->audience],
                // The people themselves, not only how many: one leaving as another joins is a different audience.
                'recipients' => $op === 'cancel' ? null : hash('sha256', implode(',', $ids))],
            before: ['status' => $status],
            after: ['status' => ['publish' => 'published', 'schedule' => 'scheduled', 'cancel' => 'cancelled'][$op], 'recipients' => $recipients],
            subjectType: 'announcement',
            subjectRef: $a->uid,
            apply: function () use ($a, $op, $publishAt): string {
                if ($op === 'publish') {
                    $this->announcements->publishNow($a);

                    return 'Announcement sent.';
                }

                if ($op === 'schedule') {
                    $a->forceFill(['publish_at' => $publishAt])->save();
                    $this->announcements->schedule($a);

                    return 'Announcement scheduled.';
                }

                $this->announcements->cancel($a);

                return 'Announcement cancelled.';
            },
        );
    }

    /** One person, one push marked as a test. It does not publish the announcement or count as a delivery. */
    private function testPlan(PlatformAnnouncement $a, string $email): ActionPlan
    {
        if (! in_array('push', (array) $a->channels, true)) {
            throw new OwnerAppException('refused', 'A test sends a phone notification, and this announcement has no push channel.');
        }

        $user = User::query()->where('email', $email)->first()
            ?? throw new OwnerAppException('refused', 'No user has that email address.');
        $devices = app(MobileRecipients::class)->pushDevicesFor($user);

        if ($devices->isEmpty()) {
            throw new OwnerAppException('refused', 'That person has no phone signed in with notifications allowed.');
        }

        return new ActionPlan(
            title: 'Send a test of "' . $a->title . '"',
            lines: [
                ['label' => 'To', 'value' => $user->email . ' (' . $devices->count() . ' phone(s))'],
                ['label' => 'Notification title', 'value' => '[Test] ' . $a->title],
                ['label' => 'Notification text', 'value' => mb_substr($a->body, 0, 240)],
            ],
            warnings: [],
            state: ['updated' => $a->updated_at?->getTimestamp(), 'devices' => $devices->pluck('id')->all()],
            before: [],
            after: ['test_sent_to' => $user->uid],
            subjectType: 'announcement',
            subjectRef: $a->uid,
            apply: function () use ($a, $user): string {
                // Queued after commit: the provider is never called inside the confirming transaction.
                SendAnnouncementTestPush::dispatch($a->id, (int) $user->id, (string) Str::uuid())->afterCommit();

                return 'Test notification queued.';
            },
        );
    }

    private function reachableByPush(array $audience): int
    {
        return DB::table('mobile_devices')->whereNotNull('push_token')->where('push_token', '!=', '')
            ->whereIn('user_id', PlatformAnnouncementAudience::query($audience))->distinct()->count('user_id');
    }
}
