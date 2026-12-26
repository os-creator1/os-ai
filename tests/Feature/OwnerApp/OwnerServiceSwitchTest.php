<?php

namespace Tests\Feature\OwnerApp;

use App\Enums\BusinessEmail\BusinessEmailFailureCategory;
use App\DTO\BusinessEmail\BusinessEmailSendRequest;
use App\Enums\BusinessEmail\BusinessEmailSource;
use App\Exceptions\BusinessEmail\BusinessEmailSendRefusedException;
use App\Library\Ai\AiGateway;
use App\Library\Ai\AiRequest;
use App\Library\Ai\Enums\AiLane;
use App\Library\Ai\Enums\AiModelRoute;
use App\Library\Ai\Enums\AiRefusalReason;
use App\Library\Ai\Enums\AiUsageCategory;
use App\Library\Automation\AutomationEligibility;
use App\Library\BusinessEmail\BusinessEmailSender;
use App\Library\Messaging\ManagedDispatchDelegate;
use App\Library\PlatformOwner\ServiceSwitches;
use App\Library\Voice\CallingAuthority;
use App\Models\Contacts;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

/** Calling, SMS, email and AI switches, each proven at the code that actually does the work. */
class OwnerServiceSwitchTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    private $workspace;

    private $business;

    private $bystanderWorkspace;

    private $bystander;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
        Http::preventStrayRequests();
        $this->signIn();
        [, $this->business, $this->workspace] = $this->trialAccount();
        [, $this->bystander, $this->bystanderWorkspace] = $this->trialAccount(name: 'Other Co');
    }

    private function switchService(string $service, string $state = 'off', array $extra = []): void
    {
        $this->perform('owner_set_service', ['workspace' => $this->workspace->uid, 'service' => $service, 'state' => $state, 'reason' => 'Test switch.'] + $extra)
            ->assertOk()->assertJsonPath('data.status', 'completed');
    }

    private function serviceRow(string $key): array
    {
        return collect($this->ownerGet('accounts/' . $this->workspace->uid)->assertOk()->json('data.services'))->firstWhere('key', $key);
    }

    private function sendSms($business, string $type = 'plain')
    {
        return ManagedDispatchDelegate::attempt((int) $business->id, '14165550100', 'Hello', 'op-' . uniqid(), smsType: $type);
    }

    public function test_every_service_is_on_by_default_and_shows_inherited_override_and_effective(): void
    {
        foreach (array_keys(ServiceSwitches::LABELS) as $key) {
            $row = $this->serviceRow($key);
            $this->assertTrue($row['inherited'], $key);
            $this->assertNull($row['override'], $key);
            $this->assertTrue($row['effective'], $key);
        }

        $this->switchService('sms');
        $row = $this->serviceRow('sms');
        $this->assertSame('off', $row['override']);
        $this->assertFalse($row['effective']);
        $this->assertTrue($this->serviceRow('email')['effective']);
    }

    public function test_sms_and_voice_messages_are_refused_at_the_dispatch_seam_for_that_account_only(): void
    {
        // Without a managed number the seam hands over to the legacy path.
        $this->assertNull($this->sendSms($this->business));

        $this->switchService('sms');

        $result = $this->sendSms($this->business);
        $this->assertNotNull($result, 'a refusal, so no legacy gateway runs either');
        $this->assertFalse($result->accepted);
        $this->assertNull($this->sendSms($this->bystander), 'another account is untouched');
        $this->assertNull($this->sendSms($this->business, 'voice'), 'a voice message is calling, not SMS');

        $this->switchService('calling');
        $this->assertFalse($this->sendSms($this->business, 'voice')->accepted);
    }

    public function test_calling_stops_for_everyone_on_the_account_until_it_is_turned_back_on(): void
    {
        $owner = User::query()->findOrFail($this->workspace->owner_user_id);
        $authority = app(CallingAuthority::class);
        $this->assertTrue($authority->mayCall($owner, $this->business->fresh()));

        $this->switchService('calling');
        $this->assertFalse($authority->mayCall($owner, $this->business->fresh()));
        $this->assertTrue($authority->mayCall(User::query()->find($this->bystanderWorkspace->owner_user_id), $this->bystander->fresh()));

        $this->switchService('calling', 'on');
        $this->assertTrue($authority->mayCall($owner, $this->business->fresh()));
    }

    public function test_a_temporary_switch_expires_by_itself(): void
    {
        $this->switchService('sms', 'off', ['days' => 3]);
        $this->assertFalse($this->sendSms($this->business)->accepted);

        $this->travel(3)->days();
        $this->travel(1)->minutes();

        $this->assertNull($this->sendSms($this->business), 'back on with no job having run');
        $this->assertFalse(ServiceSwitches::blocked((int) $this->workspace->id, 'sms'));
    }

    public function test_business_email_is_refused_before_anything_is_recorded(): void
    {
        $contact = Contacts::create(['customer_id' => $this->workspace->owner_user_id, 'business_id' => $this->business->id, 'phone' => '14165550111', 'status' => 'subscribe']);
        $request = new BusinessEmailSendRequest(business: $this->business, contact: $contact, subject: 'Hi', bodyText: 'There', source: BusinessEmailSource::Manual, operationKey: 'switch-test');

        $this->switchService('email');

        try {
            app(BusinessEmailSender::class)->send($request);
            $this->fail('Expected a refusal.');
        } catch (BusinessEmailSendRefusedException $e) {
            $this->assertSame(BusinessEmailFailureCategory::SendingDisabled, $e->category);
        }

        $this->assertDatabaseCount('business_email_messages', 0);
    }

    public function test_ai_calls_for_the_account_are_refused_before_any_provider_call(): void
    {
        config(['services.openai.active' => true]);
        $this->switchService('ai');

        $result = app(AiGateway::class)->complete(AiRequest::forWorkspace(
            workspace: $this->workspace,
            business: $this->business,
            category: AiUsageCategory::AskAssistant,
            lane: AiLane::Interactive,
            route: AiModelRoute::Assistant,
            messages: [['role' => 'user', 'content' => 'Hi']],
            maxOutputTokens: 50,
            idempotencyKey: 'switch-ai-1',
            actorUserId: (int) $this->workspace->owner_user_id,
        ));

        $this->assertSame(AiRefusalReason::EntitlementMissing, $result->refusalReason);
        $this->assertDatabaseCount('ai_usage_ledger', 0);
    }

    public function test_disabling_an_existing_module_stops_its_execution_service_too(): void
    {
        $eligible = function (): bool {
            app()->forgetScopedInstances();

            return app(AutomationEligibility::class)->entitled($this->workspace->fresh(), $this->business->fresh());
        };
        $this->assertTrue($eligible());

        $this->perform('owner_set_module', ['workspace' => $this->workspace->uid, 'module' => 'automations', 'state' => 'disabled', 'reason' => 'Off.'])->assertOk();

        $this->assertFalse($eligible());
    }

    public function test_switching_needs_the_password_again_and_refuses_no_ops(): void
    {
        $args = ['workspace' => $this->workspace->uid, 'service' => 'sms', 'state' => 'off', 'reason' => 'Test.'];
        $preview = $this->preview('owner_set_service', $args);
        $this->assertTrue($preview['requires_step_up']);
        $this->ownerPost('actions/owner_set_service/execute', ['args' => $args, 'fingerprint' => $preview['fingerprint'], 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()])
            ->assertStatus(403)->assertJsonPath('error.code', 'step_up_required');

        $this->ownerPost('actions/owner_set_service/preview', ['args' => ['state' => 'on'] + $args])->assertStatus(422);
    }
}
