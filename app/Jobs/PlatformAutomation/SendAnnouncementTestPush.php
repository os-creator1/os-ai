<?php

namespace App\Jobs\PlatformAutomation;

use App\Library\Mobile\MobileRecipients;
use App\Library\Mobile\Push\MobilePushSender;
use App\Models\PlatformAnnouncement;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** A test copy of an announcement, to one person's phones only. Its own dedupe key, so a retry cannot double it. */
class SendAnnouncementTestPush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $announcementId, public readonly int $userId, public readonly string $testId)
    {
    }

    public function handle(MobileRecipients $recipients, MobilePushSender $push): void
    {
        $announcement = PlatformAnnouncement::query()->find($this->announcementId);
        $user = User::query()->find($this->userId);

        if ($announcement !== null && $user !== null) {
            $push->sendAnnouncement($recipients->pushDevicesFor($user), 'announcement-test:' . $this->testId, '[Test] ' . $announcement->title, $announcement->body, $announcement->uid, 3600);
        }
    }
}
