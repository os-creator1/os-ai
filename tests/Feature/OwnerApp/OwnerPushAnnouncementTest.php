<?php

namespace Tests\Feature\OwnerApp;

use App\Jobs\PlatformAutomation\DeliverPlatformAnnouncementChunk;
use App\Library\Mobile\Push\MobilePushTransport;
use App\Models\MobileDevice;
use App\Models\PlatformAnnouncement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Mobile\Support\FakePushTransport;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Owner-controlled push announcements. The push provider is a fake: nothing is ever sent. */
class OwnerPushAnnouncementTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    private FakePushTransport $push;

    private User $withPhone;

    private User $withoutPhone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
        Http::preventStrayRequests();
        Mail::fake();
        config(['mobile.push.enabled' => true]);
        $this->push = new FakePushTransport();
        $this->app->instance(MobilePushTransport::class, $this->push);
        $this->signIn();

        [, , $a] = $this->trialAccount(name: 'Phone Co');
        [, , $b] = $this->trialAccount(name: 'Desk Co');
        $this->withPhone = User::query()->findOrFail($a->owner_user_id);
        $this->withoutPhone = User::query()->findOrFail($b->owner_user_id);
        $this->registerPhone($this->withPhone);
    }

    private function registerPhone(User $user): void
    {
        $token = $user->createToken('mobile', ['mobile']);
        MobileDevice::create([
            'user_id' => $user->id, 'personal_access_token_id' => $token->accessToken->id, 'installation_id' => 'phone-' . $user->id,
            'platform' => 'android', 'push_provider' => 'expo', 'push_token' => 'ExponentPushToken[' . str_repeat('a', 22) . ']',
            'push_token_hash' => hash('sha256', (string) $user->id),
        ]);
    }

    private function draft(array $extra = []): string
    {
        return $this->ownerPost('announcements', $extra + [
            'title' => 'Maintenance tonight', 'body' => 'We will be briefly offline at 11pm.', 'severity' => 'info', 'channels' => ['push'],
            'audience' => ['kind' => 'users', 'refs' => [$this->withPhone->uid, $this->withoutPhone->uid]],
        ])->assertCreated()->json('data.uid');
    }

    private function act(string $uid, array $args)
    {
        return $this->perform('owner_announcement', ['announcement' => $uid] + $args);
    }

    public function test_the_preview_counts_people_and_reachable_phones_and_sends_nothing(): void
    {
        $uid = $this->draft();
        $lines = collect($this->preview('owner_announcement', ['announcement' => $uid, 'op' => 'publish'])['lines'])->pluck('value', 'label');

        $this->assertSame('2 people', $lines['Reaches now']);
        $this->assertSame('1 of them', $lines['With a phone that can be notified']);
        $this->assertSame([], $this->push->sent);
    }

    public function test_publishing_pushes_once_and_reports_who_was_actually_reached(): void
    {
        $uid = $this->draft();
        $this->act($uid, ['op' => 'publish'])->assertOk();

        $this->assertCount(1, $this->push->sent);
        $message = $this->push->sent[0];
        $this->assertSame('Maintenance tonight', $message['title']);
        $this->assertSame(['v' => 1, 't' => 'announcement', 'c' => $uid], $message['data']);

        // A redelivered queue job must not notify anyone twice.
        $id = (int) PlatformAnnouncement::query()->where('uid', $uid)->value('id');
        DeliverPlatformAnnouncementChunk::dispatchSync($id, [(int) $this->withPhone->id, (int) $this->withoutPhone->id]);
        $this->assertCount(1, $this->push->sent);

        $delivery = collect($this->ownerGet('announcements/' . $uid)->json('data.delivery'))->firstWhere('channel', 'push');
        $this->assertSame(2, $delivery['targeted']);
        $this->assertSame(1, $delivery['delivered']);
    }

    public function test_a_test_goes_to_one_person_and_leaves_the_draft_alone(): void
    {
        $uid = $this->draft();
        $this->act($uid, ['op' => 'test', 'test_email' => $this->withPhone->email])->assertOk();

        $this->assertCount(1, $this->push->sent);
        $this->assertSame('[Test] Maintenance tonight', $this->push->sent[0]['title']);
        $this->assertSame('draft', $this->ownerGet('announcements/' . $uid)->json('data.status'));
        $this->assertDatabaseCount('platform_announcement_receipts', 0);

        $this->ownerPost('actions/owner_announcement/preview', ['args' => ['announcement' => $uid, 'op' => 'test', 'test_email' => $this->withoutPhone->email]])
            ->assertStatus(422)->assertJsonPath('error.code', 'refused');
    }

    public function test_cancelling_a_scheduled_push_means_nothing_is_ever_sent(): void
    {
        $uid = $this->draft();
        $this->act($uid, ['op' => 'schedule', 'publish_at' => now()->addHour()->toIso8601String()])->assertOk();
        $this->act($uid, ['op' => 'cancel'])->assertOk();

        $this->travel(2)->hours();
        $this->artisan('platform-announcements:sweep')->assertSuccessful();

        $this->assertSame([], $this->push->sent);
    }

    public function test_an_expired_announcement_is_not_pushed_by_a_late_job(): void
    {
        $uid = $this->draft(['expires_at' => now()->addHour()->toIso8601String()]);
        $announcement = PlatformAnnouncement::query()->where('uid', $uid)->firstOrFail();
        $announcement->forceFill(['status' => 'published'])->save();
        $this->travel(2)->hours();

        DeliverPlatformAnnouncementChunk::dispatchSync($announcement->id, [(int) $this->withPhone->id]);

        $this->assertSame([], $this->push->sent);
    }

    public function test_push_is_refused_when_the_server_has_it_switched_off(): void
    {
        $uid = $this->draft();
        config(['mobile.push.enabled' => false]);

        $this->ownerPost('actions/owner_announcement/preview', ['args' => ['announcement' => $uid, 'op' => 'publish']])
            ->assertStatus(422)->assertJsonPath('error.code', 'refused');
    }

    public function test_a_preview_of_the_same_number_of_different_people_cannot_be_confirmed(): void
    {
        $uid = $this->draft();
        $args = ['announcement' => $uid, 'op' => 'publish'];
        $preview = $this->preview('owner_announcement', $args);
        // Same count, one person swapped.
        \App\Models\User::query()->whereKey($this->withoutPhone->id)->update(['status' => false]);
        $this->withoutPhone->replicate()->forceFill(['uid' => (string) Str::uuid(), 'email' => 'new-person@example.test', 'status' => true])->save();
        $this->stepUp();

        $this->ownerPost('actions/owner_announcement/execute', ['args' => $args, 'fingerprint' => $preview['fingerprint'], 'idempotency_key' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('error.code', 'stale_preview');
        $this->assertSame([], $this->push->sent);
    }
}
