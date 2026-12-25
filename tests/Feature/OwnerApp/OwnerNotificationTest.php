<?php

namespace Tests\Feature\OwnerApp;

use App\Library\BusinessEmail\Imap\ImapHostGuard;
use App\Library\Mobile\Push\MobilePushTransport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

/** Owner notifications: recorded once, preferences and quiet hours honoured, nothing identifying on a lock screen. */
class OwnerNotificationTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    private object $push;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
        $this->signIn();
        config(['owner.push_enabled' => true, 'mobile.push.enabled' => true]);
        $this->push = new class implements MobilePushTransport {
            public array $sent = [];

            public bool $down = false;

            public function send(array $messages): array
            {
                if ($this->down) {
                    throw new \RuntimeException('down');
                }
                $this->sent[] = $messages;

                return array_fill(0, count($messages), ['status' => 'ok']);
            }
        };
        $this->app->instance(MobilePushTransport::class, $this->push);
    }

    private function registerPhone(): void
    {
        $this->app['auth']->forgetGuards();
        $this->putJson('/api/owner/v1/push-token', ['token' => 'ExponentPushToken[owner-phone-0001]'],
            ['Authorization' => 'Bearer ' . $this->session['access_token']])->assertOk();
    }

    private function types(): array
    {
        return DB::table('owner_notifications')->pluck('type')->countBy()->all();
    }

    public function test_an_occurrence_is_recorded_once_and_the_lock_screen_names_nobody(): void
    {
        $this->registerPhone();
        $this->artisan('owner-app:notify')->assertSuccessful();
        DB::table('owner_notifications')->delete();
        $this->push->sent = [];
        [, , $workspace] = $this->trialAccount(2);

        $this->artisan('owner-app:notify')->assertSuccessful();
        $first = DB::table('owner_notifications')->count();
        $this->artisan('owner-app:notify')->assertSuccessful();

        $this->assertSame($first, DB::table('owner_notifications')->count(), 'a second run adds nothing');
        $this->assertSame(1, $this->types()['trial_ending']);
        $this->assertCount(1, $this->push->sent);
        $payload = json_encode($this->push->sent);
        $this->assertStringNotContainsString($workspace->name, $payload);
        $this->assertStringNotContainsString('@', $payload);

        $history = $this->ownerGet('notifications')->assertOk()->json('data');
        $this->assertStringContainsString($workspace->name, json_encode($history['items']), 'the detail is inside the app');
        $this->assertSame($first, $history['unread']);
        $this->ownerPost('notifications/read')->assertOk();
        $this->assertSame(0, $this->ownerGet('notifications')->json('data.unread'));
    }

    public function test_quiet_hours_hold_the_push_and_a_switched_off_kind_is_never_pushed(): void
    {
        $this->registerPhone();
        $now = CarbonImmutable::now('UTC');
        $settings = fn (array $body) => $this->withHeaders(['Authorization' => 'Bearer ' . $this->session['access_token']])
            ->putJson('/api/owner/v1/notification-settings', $body);
        $settings(['quiet_start' => $now->subHour()->format('H:i'), 'quiet_end' => $now->addHour()->format('H:i'), 'timezone' => 'UTC'])->assertOk();
        $this->trialAccount(2);

        $this->artisan('owner-app:notify')->assertSuccessful();
        $this->assertSame([], $this->push->sent);
        $this->assertGreaterThan(0, DB::table('owner_notifications')->where('push_status', 'pending')->count());

        $settings(['quiet_start' => null, 'quiet_end' => null, 'types' => ['trial_ending' => false, 'registration' => false]])->assertOk();
        $this->artisan('owner-app:notify')->assertSuccessful();

        $this->assertStringNotContainsString('trial', json_encode($this->push->sent));
        $this->assertSame(0, DB::table('owner_notifications')->where('type', 'trial_ending')->where('push_status', 'sent')->count());
    }

    public function test_a_revoked_phone_gets_nothing_and_a_provider_outage_is_retried(): void
    {
        $this->registerPhone();
        $this->trialAccount(2);

        $this->push->down = true;
        $this->artisan('owner-app:notify')->assertSuccessful();
        $this->assertGreaterThan(0, DB::table('owner_notifications')->where('push_status', 'pending')->count());

        $this->push->down = false;
        DB::table('owner_app_devices')->update(['revoked_at' => now()]);
        $this->artisan('owner-app:notify')->assertSuccessful();
        $this->assertSame([], $this->push->sent);
    }

    public function test_nothing_is_pushed_while_push_is_off(): void
    {
        $this->registerPhone();
        config(['owner.push_enabled' => false]);
        $this->trialAccount(2);

        $this->artisan('owner-app:notify')->assertSuccessful();

        $this->assertSame([], $this->push->sent);
        $this->assertGreaterThan(0, DB::table('owner_notifications')->count(), 'still recorded');
    }

    public function test_a_push_token_must_be_one_and_needs_an_owner_session(): void
    {
        $this->app['auth']->forgetGuards();
        $this->putJson('/api/owner/v1/push-token', ['token' => null])->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->putJson('/api/owner/v1/push-token', ['token' => 'nonsense'], ['Authorization' => 'Bearer ' . $this->session['access_token']])->assertStatus(422);
    }

    public function test_the_uptime_probe_needs_two_misses_and_refuses_private_addresses(): void
    {
        $this->app->instance(ImapHostGuard::class, new ImapHostGuard(fn (string $host) => $host === 'inside.com' ? ['10.0.0.1'] : ['93.184.216.34']));
        Http::fake(['https://shop.com/' => Http::response('', 503)]);
        $probe = app(\App\Library\OwnerApp\Health\UptimeProbe::class);

        $this->assertFalse($probe->up('shop.com'));
        $this->assertFalse($probe->up('inside.com'), 'an address inside the network is never requested');
        Http::assertSentCount(1);
    }
}
