<?php

namespace Tests\Feature\Insights\Concerns;

use App\Models\BookingType;
use App\Models\BusinessVoiceCall;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Canonical rows for the insight scenarios. Nothing here calls a provider. */
trait CreatesInsightFixtures
{
    private function voiceCall(array $row): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('business_voice_calls')->insert($row + [
            'uid' => (string) Str::uuid(), 'business_id' => $this->business->id, 'business_messaging_number_id' => 1,
            'kind' => 'customer', 'status' => 'ended', 'created_at' => now()->subHours(3), 'updated_at' => now(),
        ]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    protected function missedCall(string $from): void
    {
        $this->voiceCall([
            'direction' => 'inbound', 'outcome' => 'missed', 'to_hash' => BusinessVoiceCall::hashDestination('+15550001111'),
            'from_hash' => BusinessVoiceCall::hashDestination($from),
        ]);
    }

    protected function outboundCall(string $to): void
    {
        $this->voiceCall(['direction' => 'outbound', 'to_hash' => BusinessVoiceCall::hashDestination($to), 'created_at' => now()->subHour()]);
    }

    /** @return array{contact_id: int, staff_user_id: int, booking_type_id: int, id: int} */
    protected function appointment(CarbonInterface $start, int $minutes, array $overrides = []): array
    {
        $typeId = $overrides['booking_type_id'] ?? BookingType::create([
            'business_location_id' => $this->primaryLocation->id, 'name' => 'Session ' . Str::random(5), 'duration_minutes' => $minutes,
        ])->id;

        $row = array_merge([
            'uid' => (string) Str::uuid(),
            'business_location_id' => $this->primaryLocation->id,
            'booking_type_id' => $typeId,
            'staff_user_id' => $this->business->customer_id,
            'contact_id' => $overrides['contact_id'] ?? $this->crmContact($this->business)->id,
            'status' => 'scheduled',
            'start_at' => $start,
            'end_at' => $start->copy()->addMinutes($minutes),
            'created_at' => now()->subDays(10),
            'updated_at' => now(),
        ], $overrides);

        return ['id' => DB::table('appointments')->insertGetId($row), 'contact_id' => $row['contact_id'], 'staff_user_id' => $row['staff_user_id'], 'booking_type_id' => $typeId];
    }

    protected function analyticsProperty(CarbonInterface $startedAt): int
    {
        return DB::table('website_analytics_properties')->insertGetId([
            'public_key' => Str::random(32), 'owner_type' => 'website', 'workspace_id' => $this->workspace->id,
            'business_id' => $this->business->id, 'collection_started_at' => $startedAt, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function pageviews(int $propertyId, int $count, int $daysAgo, string $kind = 'pageview'): void
    {
        DB::table('website_analytics_events')->insert(array_map(fn () => [
            'property_id' => $propertyId, 'dedupe_key' => Str::random(40), 'kind' => $kind,
            'occurred_at' => now()->subDays($daysAgo), 'created_at' => now(),
        ], range(1, $count)));
    }

    protected function googleConnection(string $state): void
    {
        DB::table('business_google_connections')->insert([
            'uid' => (string) Str::uuid(), 'business_id' => $this->business->id, 'state' => $state,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
