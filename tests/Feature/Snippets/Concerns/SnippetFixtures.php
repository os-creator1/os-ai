<?php

namespace Tests\Feature\Snippets\Concerns;

use App\Library\Snippets\MessageSnippetManager;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\Contacts;
use App\Models\MessageSnippet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Crm\Concerns\CreatesCrmFixtures;

trait SnippetFixtures
{
    use CreatesCrmFixtures;

    protected function snippet(Business $business, array $attrs = []): MessageSnippet
    {
        return app(MessageSnippetManager::class)->create($business, $attrs + [
            'name' => 'Snippet ' . Str::random(4),
            'shortcut' => 'sn' . strtolower(Str::random(6)),
            'sms_enabled' => true,
            'email_enabled' => false,
            'sms_body' => 'Hi {{contact_first_name}}, see you soon.',
        ]);
    }

    protected function location(Business $business): BusinessLocation
    {
        return $business->locations()->first() ?? BusinessLocation::create([
            'business_id' => $business->id, 'name' => 'Studio', 'service_mode' => 'storefront',
            'country_code' => 'US', 'is_primary' => true,
        ]);
    }

    /** A scheduled booking in the future for the contact; optionally on an opportunity. */
    protected function booking(Business $business, Contacts $contact, ?int $opportunityId = null, int $inDays = 10): int
    {
        $location = $this->location($business);
        $typeId = DB::table('booking_types')->insertGetId([
            'uid' => (string) Str::uuid(), 'public_booking_uuid' => (string) Str::uuid(),
            'business_location_id' => $location->id, 'name' => 'Walkthrough', 'duration_minutes' => 30,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $start = now()->addDays($inDays)->setTime(15, 0);

        return DB::table('appointments')->insertGetId([
            'uid' => (string) Str::uuid(), 'business_location_id' => $location->id, 'booking_type_id' => $typeId,
            'staff_user_id' => $business->customer_id, 'contact_id' => $contact->id, 'crm_opportunity_id' => $opportunityId,
            'status' => 'scheduled', 'start_at' => $start, 'end_at' => $start->copy()->addMinutes(30),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A sent document on the opportunity with the given deposit/balance (minor units). */
    protected function terms(Business $business, Contacts $contact, int $opportunityId, ?int $deposit, ?int $balance): int
    {
        $location = $this->location($business);
        $docId = DB::table('business_documents')->insertGetId([
            'uid' => (string) Str::uuid(), 'business_id' => $business->id, 'business_location_id' => $location->id,
            'contact_id' => $contact->id, 'crm_opportunity_id' => $opportunityId, 'kind' => 'proposal', 'status' => 'sent',
            'requires_signature' => true, 'title' => 'Proposal', 'currency_code' => 'USD',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $versionId = DB::table('business_document_versions')->insertGetId([
            'uid' => (string) Str::uuid(), 'business_document_id' => $docId, 'version_number' => 1, 'state' => 'sent',
            'content' => json_encode(['body' => 'x']), 'subtotal_minor' => 10000, 'total_minor' => 10000,
            'currency_code' => 'USD', 'schema_version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_documents')->where('id', $docId)->update(['current_version_id' => $versionId]);

        $seq = 1;
        foreach (['deposit' => $deposit, 'balance' => $balance] as $kind => $amount) {
            if ($amount === null) {
                continue;
            }
            DB::table('business_document_payment_schedule_items')->insert([
                'uid' => (string) Str::uuid(), 'business_document_version_id' => $versionId, 'sequence' => $seq++,
                'kind' => $kind, 'amount_minor' => $amount, 'currency_code' => 'USD', 'status' => 'pending',
                'reminder_count' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $docId;
    }
}
