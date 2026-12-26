<?php

namespace Tests\Feature\OwnerApp;

use App\Library\Voice\VoiceCallCostRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\OwnerApp\Concerns\OwnerAppFixtures;
use Tests\TestCase;

class OwnerCallCostTest extends TestCase
{
    use OwnerAppFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOwnerApp();
        $this->signIn();
    }

    private function payload(string $cost = '0.0106', string $currency = 'USD', array $extra = []): array
    {
        return $extra + ['call_control_id' => 'v3:abc', 'status' => 'success', 'total_cost' => $cost, 'billed_duration_secs' => 60,
            'cost_parts' => [['call_part' => 'sip-trunking', 'cost' => $cost, 'currency' => $currency]]];
    }

    private function record(string $id, array $payload, ?int $channel = null): string
    {
        return app(VoiceCallCostRecorder::class)->record($id, $payload, now()->toIso8601String(), $channel);
    }

    private function usage(): array
    {
        return $this->ownerGet('overview?range=30d')->assertOk()->json('data.usage');
    }

    public function test_voice_cost_is_unavailable_until_the_carrier_reports_it_and_never_zero(): void
    {
        $this->assertNull($this->usage()['call_cost']['value']);
        $this->assertStringContainsString('No carrier cost recorded', $this->usage()['call_cost']['note']);

        $this->assertSame('ignored', $this->record('e0', $this->payload(extra: ['status' => 'error', 'total_cost' => null])));
        $this->assertDatabaseCount('voice_call_costs', 0);
    }

    public function test_only_platform_paid_usd_cost_is_counted_and_a_redelivery_adds_nothing(): void
    {
        $this->assertSame('recorded', $this->record('e1', $this->payload('0.0106')));
        $this->assertSame('duplicate', $this->record('e1', $this->payload('0.0106')));
        $this->record('e2', $this->payload('0.5000'), 7); // the agency's own Telnyx account
        $this->record('e3', $this->payload('0.9000', 'EUR'));

        $this->assertSame(10600, $this->usage()['call_cost']['value']);
        $this->assertSame(3, DB::table('voice_call_costs')->count());
    }

    public function test_number_rental_is_unavailable_when_none_is_recorded(): void
    {
        $this->assertNull($this->usage()['number_rental_monthly']['value']);
    }
}
