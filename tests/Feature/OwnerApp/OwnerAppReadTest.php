<?php

namespace Tests\Feature\OwnerApp;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Entitlement\EntitlementManager;
use App\Library\OwnerApp\Ai\OwnerIntentInterpreter;
use App\Library\OwnerApp\Health\SensitiveText;
use App\Library\OwnerApp\Stats\RevenueIngestor;
use App\Models\PlatformAnnouncement;
use App\Models\PlatformSubscriptionEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

class OwnerAppReadTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
        Mail::fake();
        Notification::fake();
    }

    private function invoiceEvent(string $type, array $object, ?string $customer): void
    {
        PlatformSubscriptionEvent::create([
            'provider_event_id' => 'evt_' . Str::random(12), 'event_type' => $type, 'provider_customer_id' => $customer,
            'payload_encrypted' => json_encode(['data' => ['object' => $object]]), 'payload_hash' => Str::random(64), 'provider_created_at' => now(),
        ]);
    }

    public function test_search_filters_and_detail(): void
    {
        $this->signIn();
        [, , $soon] = $this->trialAccount(1, name: 'Tomorrow Bakery');
        [, , $later] = $this->trialAccount(20, name: 'Later Dental');
        app(EntitlementManager::class)->startProviderConfirmedTrial($soon, now()->addDay()->setTime(12, 0), $this->platformAdminId(), 'Noon tomorrow.');

        $names = fn (string $query) => array_column($this->ownerGet('accounts?' . $query)->assertOk()->json('data.items'), 'account_name');

        $this->assertSame(['Tomorrow Bakery'], $names('q=bakery'));
        $this->assertSame(['Tomorrow Bakery'], $names('filter=trial_expiring&days=1&timezone=UTC'));
        $this->assertContains('Later Dental', $names('filter=trials'));
        $this->assertSame([], $names('q=%25%25'));

        $detail = $this->ownerGet('accounts/' . $later->uid)->assertOk()->json('data');
        $this->assertNotEmpty($detail['modules']);
        $this->assertStringContainsString('/workspaces/' . $later->uid, $detail['web_url']);
        $this->assertStringNotContainsString('token', $detail['web_url']);
        $this->ownerGet('accounts/' . Str::uuid())->assertNotFound();
        $this->ownerGet('users?q=Tomorrow')->assertOk();
    }

    public function test_inactive_accounts_count_web_and_phone_activity(): void
    {
        $this->signIn();
        [$customer, , $quiet] = $this->trialAccount(30, name: 'Quiet Co');
        $quiet->forceFill(['created_at' => now()->subDays(60)])->save();

        $names = fn () => array_column($this->ownerGet('accounts?filter=inactive&days=14')->json('data.items'), 'account_name');
        $this->assertContains('Quiet Co', $names());

        $customer->user->forceFill(['last_access_at' => now()->subDay()])->save();
        $this->assertNotContains('Quiet Co', $names());
    }

    public function test_unavailable_figures_are_never_reported_as_zero(): void
    {
        $this->signIn();
        $data = $this->ownerGet('overview')->assertOk()->json('data');

        foreach (['revenue.today', 'revenue.month', 'accounts.churn_rate', 'accounts.conversion_rate', 'accounts.failed_payments', 'usage.call_cost', 'profitability.gross_margin'] as $path) {
            $metric = data_get($data, $path);
            $this->assertFalse($metric['available'], $path);
            $this->assertNull($metric['value'], $path);
            $this->assertNotEmpty($metric['note'], $path);
        }

        $this->ownerGet('overview?range=custom&from=2020-01-01&to=2026-01-01')->assertStatus(422);
        $this->ownerGet('overview?range=custom')->assertStatus(422);

        foreach (['today', 'week', 'month', '90d', 'year'] as $range) {
            $this->ownerGet('overview?range=' . $range . '&timezone=America/New_York')->assertOk();
        }
    }

    public function test_mrr_normalises_the_billing_cycle_and_excludes_complimentary(): void
    {
        $this->signIn();
        $fixture = $this->subscribedWorkspace(WorkspacePlanTier::Core);
        $mrr = $this->ownerGet('overview')->json('data.recurring.mrr.value.USD');
        $cycle = $fixture['subscription']->billing_cycle_snapshot;
        $factor = $cycle === 'monthly' ? 1 : ($cycle === 'yearly' ? 1 / 12 : (365.25 / 28) / 12);
        $this->assertSame((int) round(99 * 100 * $factor), $mrr);

        app(EntitlementManager::class)->grantComplimentaryStatus($fixture['workspace'], $this->platformAdminId(), 'Comp.');
        $this->assertSame([], $this->ownerGet('overview')->json('data.recurring.mrr.value'));
    }

    public function test_revenue_is_recorded_once_from_stored_invoices_and_ignores_other_products(): void
    {
        $this->signIn();
        $fixture = $this->subscribedWorkspace(WorkspacePlanTier::Core);
        $customer = (string) $fixture['subscription']->provider_customer_id;
        $invoice = ['id' => 'in_1', 'object' => 'invoice', 'amount_paid' => 9900, 'currency' => 'usd', 'status_transitions' => ['paid_at' => now()->timestamp]];
        $this->invoiceEvent('invoice.paid', $invoice, $customer);
        $this->invoiceEvent('invoice.paid', $invoice, $customer);
        $this->invoiceEvent('invoice.paid', ['id' => 'in_other', 'amount_paid' => 500, 'currency' => 'usd'], 'cus_unrelated');
        $this->invoiceEvent('invoice.payment_failed', ['id' => 'in_2', 'amount_due' => 9900, 'currency' => 'usd'], $customer);

        $ingestor = app(RevenueIngestor::class);
        $this->assertSame(2, $ingestor->ingest());
        $this->assertSame(0, $ingestor->ingest());

        $data = $this->ownerGet('overview')->json('data');
        $this->assertSame(9900, $data['revenue']['today']['value']['USD']);
        $this->assertSame(1, $data['accounts']['failed_payments']['value']);
    }

    public function test_health_reports_unknown_when_it_cannot_know_and_sanitises_errors(): void
    {
        $this->signIn();
        \DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SendThing']), 'failed_at' => now(),
            'exception' => 'RuntimeException: could not mail jane@example.com with Bearer abcdef123456 at +1 (415) 555-0134']);

        $response = $this->ownerGet('health')->assertOk();
        $checks = collect($response->json('data.checks'))->keyBy('key');

        $this->assertSame('unknown', $checks['scheduler']['status']);
        $this->assertSame('unknown', $checks['ssl']['status']);
        $this->assertSame(1, $checks['failed_jobs']['count']);

        foreach (['jane@example.com', 'abcdef123456', '555-0134'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }

        $this->artisan('owner-app:sweep');
        $this->assertSame('ok', collect($this->ownerGet('health')->json('data.checks'))->keyBy('key')['scheduler']['status']);
    }

    public function test_sensitive_text_removes_secrets(): void
    {
        foreach ([
            'password=hunter2' => 'hunter2',
            'https://user:pw@host.test/path?sig=abc' => 'pw@',
            'key sk_live_abcdef123456' => 'sk_live_abcdef123456',
            'SQLSTATE[23000] (SQL: insert into users values (bob))' => 'bob',
        ] as $input => $secret) {
            $this->assertStringNotContainsString($secret, SensitiveText::clean($input));
        }
    }

    public function test_an_announcement_needs_a_preview_and_approval_before_anyone_sees_it(): void
    {
        $this->signIn();
        [$customer] = $this->trialAccount(10, WorkspacePlanTier::Growth);
        $audience = ['kind' => 'tiers', 'tiers' => ['growth']];

        $this->ownerPost('announcements/audience', ['audience' => $audience])->assertOk()->assertJsonPath('data.recipients', 1);

        $uid = $this->ownerPost('announcements', ['title' => 'Maintenance', 'body' => 'Sunday 02:00 UTC.', 'severity' => 'warning',
            'channels' => ['banner'], 'audience' => $audience])->assertCreated()->json('data.uid');
        $this->assertSame('draft', PlatformAnnouncement::query()->sole()->effectiveStatus()->value);

        $preview = $this->preview('owner_announcement', ['announcement' => $uid, 'op' => 'publish']);
        $this->assertStringContainsString('1 people', json_encode($preview['lines']));
        $this->assertTrue($preview['requires_step_up']);
        $this->assertSame('draft', PlatformAnnouncement::query()->sole()->effectiveStatus()->value, 'A preview sends nothing.');

        $this->perform('owner_announcement', ['announcement' => $uid, 'op' => 'publish'])->assertOk();
        $this->assertSame('published', PlatformAnnouncement::query()->sole()->effectiveStatus()->value);
        $this->ownerGet('announcements/' . $uid)->assertOk();

        $this->perform('owner_announcement', ['announcement' => $uid, 'op' => 'cancel'])->assertOk();
        $this->assertSame('cancelled', PlatformAnnouncement::query()->sole()->effectiveStatus()->value);
        Mail::assertNothingSent();
    }

    public function test_the_audience_approved_is_the_audience_sent(): void
    {
        $this->signIn();
        $this->trialAccount(10, WorkspacePlanTier::Growth, 'One');
        $uid = $this->ownerPost('announcements', ['title' => 'Hi', 'body' => 'There', 'severity' => 'info', 'channels' => ['banner'],
            'audience' => ['kind' => 'tiers', 'tiers' => ['growth']]])->json('data.uid');
        $args = ['announcement' => $uid, 'op' => 'publish'];
        $preview = $this->preview('owner_announcement', $args);
        $this->trialAccount(10, WorkspacePlanTier::Growth, 'Two');
        $this->stepUp();

        $this->ownerPost('actions/owner_announcement/execute', ['args' => $args, 'fingerprint' => $preview['fingerprint'], 'idempotency_key' => (string) Str::uuid()])
            ->assertStatus(409);
    }

    public function test_the_assistant_is_off_without_an_engine_and_can_only_propose_with_one(): void
    {
        $this->signIn();
        [, , $workspace] = $this->trialAccount(5);

        $this->ownerGet('actions')->assertOk()->assertJsonPath('data.ai_available', false);
        $this->ownerPost('ai/requests', ['request' => 'Give them 30 more days'])->assertStatus(409)->assertJsonPath('error.code', 'ai_unavailable');

        config(['owner.ai_enabled' => true]);
        $fake = new class($workspace->uid) implements OwnerIntentInterpreter {
            public ?string $action = 'owner_set_trial';

            public function __construct(private string $uid)
            {
            }

            public function interpret(User $owner, string $request, array $catalog): array
            {
                return ['action' => $this->action, 'reply' => 'Here is the change.', 'args' => ['workspace' => $this->uid, 'days' => 30, 'reason' => $request]];
            }
        };
        $this->app->instance(OwnerIntentInterpreter::class, $fake);
        $before = $this->summary($workspace)->trialEndsAt->getTimestamp();

        $this->ownerPost('ai/requests', ['request' => 'Give them 30 more days'])->assertOk()->assertJsonPath('data.preview.requires_step_up', true);
        $this->assertSame($before, $this->summary($workspace)->trialEndsAt->getTimestamp(), 'Asking changes nothing.');

        $fake->action = 'owner_run_shell';
        $this->ownerPost('ai/requests', ['request' => 'do anything'])->assertNotFound();
    }
}
