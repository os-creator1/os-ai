<?php

namespace Tests\Feature\Mobile;

use App\Models\BusinessMessagingNumber;
use App\Models\BusinessVoiceCall;
use App\Models\ContactGroups;
use App\Models\Contacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\Support\MobileFixtures;
use Tests\TestCase;

/**
 * Calling, Phase 2a: the read side only — call log, one call's state, number choices, capability. No provider is contacted (Http is faked and
 * stray requests fail the test); nothing here can place a call. Audio from the phone is a separate, device-and-credential-dependent item.
 */
class MobileCallingTest extends TestCase
{
    use MobileFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMobileFixtures();
    }

    private function voiceCall($business, array $attrs): BusinessVoiceCall
    {
        $number = BusinessMessagingNumber::query()->firstOrFail();

        return BusinessVoiceCall::create(array_merge([
            'uid' => (string) Str::uuid(), 'business_id' => $business->id, 'business_messaging_number_id' => $number->id,
            'to_hash' => hash('sha256', Str::random(8)), 'kind' => 'customer', 'status' => 'ended', 'initiated_at' => now(), 'duration_seconds' => 42,
        ], $attrs));
    }

    private function contact($business, string $phone): Contacts
    {
        $group = ContactGroups::query()->where('business_id', $business->id)->first()
            ?? ContactGroups::create(['customer_id' => $business->customer_id, 'business_id' => $business->id, 'name' => 'Contacts', 'status' => true]);

        return Contacts::create(['customer_id' => $group->customer_id, 'business_id' => $business->id, 'group_id' => $group->id, 'phone' => $phone, 'first_name' => 'Ann', 'last_name' => 'Lee', 'status' => Contacts::STATUS_SUBSCRIBE]);
    }

    public function test_history_lists_my_calls_with_the_contact_and_hides_inbound_calls_that_never_reached_me_and_other_businesses(): void
    {
        [$owner, $business, $workspace] = $this->managedTenant();
        $token = $this->tokenFor($owner);
        $ann = $this->contact($business, '14155550142');

        $out = $this->voiceCall($business, ['contact_id' => $ann->id, 'status' => 'ended']);
        $missed = $this->voiceCall($business, ['kind' => 'inbound', 'direction' => 'inbound', 'status' => 'ended', 'answered_by_user_id' => $owner->user->id, 'caller_number' => '+14155550177', 'duration_seconds' => null]);
        $this->voiceCall($business, ['kind' => 'inbound', 'direction' => 'inbound', 'status' => 'ended', 'caller_number' => '+14155550999']); // rang someone else
        [, $other] = $this->managedTenant('+14155550288');
        $this->voiceCall($other, ['contact_id' => null]);

        $rows = $this->mobile($token, 'GET', $this->path($workspace, $business, 'calls'))->assertOk()->json('data');
        $byId = collect($rows)->keyBy('id');

        $this->assertCount(2, $rows);
        $this->assertSame('outbound', $byId[$out->uid]['direction']);
        $this->assertSame($ann->uid, $byId[$out->uid]['contact']['uid']);
        $this->assertSame(42, $byId[$out->uid]['duration_seconds']);
        $this->assertSame('inbound', $byId[$missed->uid]['direction']);
        $this->assertTrue($byId[$missed->uid]['missed']);
        $this->assertSame('+14155550177', $byId[$missed->uid]['number']);

        $this->mobile($token, 'GET', $this->path($workspace, $business, 'calls/' . $out->uid))->assertOk()->assertJsonPath('data.ui_state', 'ended');
    }

    public function test_a_call_of_another_business_or_an_unknown_call_is_a_uniform_404_and_numbers_never_dial(): void
    {
        [$owner, $business, $workspace] = $this->managedTenant();
        $token = $this->tokenFor($owner);
        [, $other] = $this->managedTenant('+14155550288');
        $foreign = $this->voiceCall($other, []);

        $this->mobile($token, 'GET', $this->path($workspace, $business, 'calls/' . $foreign->uid))->assertNotFound();
        $this->mobile($token, 'GET', $this->path($workspace, $business, 'calls/' . Str::uuid()))->assertNotFound();
        $this->mobile($token, 'GET', $this->path($workspace, $business, 'calls/numbers'))->assertOk()->assertJsonStructure(['data']);
        $this->mobile($token, 'GET', $this->path($workspace, $business, 'calls/capability'))->assertOk()->assertJsonPath('data.available', false);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer bad'])->getJson($this->path($workspace, $business, 'calls'))->assertUnauthorized();
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }
}
