<?php

namespace Tests\Feature\Grove;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Models\BusinessVoiceCall;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

class GroveAdsCallingTest extends TestCase
{
    use RefreshDatabase;
    use AssistantTestSupport;

    public function test_missed_calls_are_listed_only_to_people_they_rang_and_ads_without_an_account_say_so(): void
    {
        $this->bootAssistant();
        config(['grove.api_enabled' => true, 'grove.enabled_modules' => ['*']]);
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Call Venue', 'Call Account');
        $this->authenticateAs($customer);
        $url = fn (string $route, array $extra = []): string => route('customer.workspaces.businesses.grove.' . $route, array_merge([$workspace->uid, $business->uid], $extra));
        $call = BusinessVoiceCall::query()->create(['uid' => (string) Str::uuid(), 'business_id' => $business->id, 'kind' => 'inbound', 'direction' => 'inbound', 'status' => 'ended', 'caller_number' => '+13035550188', 'to_hash' => 'x', 'client_state_hash' => 'y', 'idempotency_key' => 'k1']);

        $read = fn () => $this->postJson($url('reads', ['call_history']), ['args' => ['missed' => true]])->assertOk();
        $this->assertSame(0, $read()->json('data.count'), 'It never rang this person.');

        $call->forceFill(['answered_by_user_id' => $customer->user->id])->save();
        $this->assertSame(1, $read()->json('data.count'));
        $this->assertStringNotContainsString('5550188', json_encode($read()->json('data')));

        $this->postJson($url('reads', ['ads_performance']), ['args' => []])->assertOk()->assertJsonPath('available', false);
        $this->postJson($url('actions.prepare'), ['tool' => 'set_ad_campaign', 'args' => ['channel' => 'google', 'campaign' => 'x', 'state' => 'pause'], 'client_request_id' => (string) Str::uuid()])->assertStatus(422);
    }
}
