<?php

namespace App\Library\OwnerApp\Actions\Types;

use App\Library\OwnerApp\Actions\ActionPlan;
use App\Library\OwnerApp\Actions\OwnerAction;
use App\Library\OwnerApp\OwnerAppException;
use App\Library\PlatformAutomation\Announcements\PlatformAnnouncementAudience;
use App\Library\PlatformAutomation\Announcements\PlatformAnnouncementManager;
use App\Models\PlatformAnnouncement;
use App\Models\User;
use Carbon\CarbonImmutable;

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
        return ['announcement' => ['required', 'uuid'], 'op' => ['required', 'in:publish,schedule,cancel'], 'publish_at' => ['nullable', 'date', 'required_if:op,schedule']];
    }

    public function plan(User $owner, array $args): ActionPlan
    {
        $a = PlatformAnnouncement::query()->where('uid', $args['announcement'])->first()
            ?? throw new OwnerAppException('not_found', 'That announcement does not exist.', 404);
        $op = $args['op'];
        $status = $a->effectiveStatus()->value;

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

        $recipients = PlatformAnnouncementAudience::query((array) $a->audience)->count();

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
                $publishAt ? ['label' => 'Publishes', 'value' => $publishAt->utc()->format('M j, Y H:i') . ' UTC'] : null,
                $a->expires_at ? ['label' => 'Expires', 'value' => $a->expires_at->format('M j, Y H:i') . ' UTC'] : null,
            ])),
            warnings: $op === 'cancel' && $status === 'published'
                ? ['Banners disappear now. Notifications and emails already delivered cannot be recalled.']
                : (in_array('email', (array) $a->channels, true) && $op !== 'cancel' ? ['This sends email.'] : []),
            state: ['status' => $status, 'updated' => $a->updated_at?->getTimestamp(), 'content' => [$a->title, $a->body, $a->channels, $a->audience],
                'recipients' => $op === 'cancel' ? null : $recipients],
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
}
