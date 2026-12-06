<?php

namespace Tests\Feature\Marketing;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\AgencySite\AgencySiteBookingService;
use App\Library\AgencySite\AgencySiteManager;
use App\Models\AgencySite;
use App\Models\BookingType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\AgencyBilling\Concerns\CreatesAgencySaasFixtures;
use Tests\TestCase;

/** Fictional fixtures only. */
class AgencyCalendarCloneBookingTypesTest extends TestCase
{
    use CreatesAgencySaasFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->platformAdminId();
        $this->ensureRequiredAppConfigRowsExist();
        $this->bindFakeAgencyStripe();
    }

    /** @return array{0: \App\Models\Workspace, 1: BookingType, 2: AgencySite, 3: BookingType} agency, booth type, site, demo type */
    private function fixture(): array
    {
        [$owner, $business, $agency] = $this->tenant(WorkspacePlanTier::Agency, 'Booth Business', 'Booth Agency');
        app(\App\Library\Business\BusinessLocationManager::class)->upsertPrimaryLocation($business, ['service_mode' => 'storefront', 'country_code' => 'US']);
        $booking = app(AgencySiteBookingService::class);
        $booth = $booking->create((int) $owner->user_id, $agency, ['name' => 'Booth call', 'duration_minutes' => 15, 'default_hours' => true]);
        $booth->update(['booking_window_days' => 45, 'buffer_after_minutes' => 10]);
        $demo = $booking->create((int) $owner->user_id, $agency, ['name' => 'Demo call', 'duration_minutes' => 30]);

        $sites = app(AgencySiteManager::class);
        $sites->ensure((int) $owner->user_id, $agency);
        $sites->save((int) $owner->user_id, $agency, ['x.booking_type_uid' => $booth->public_booking_uuid]);

        config([
            'marketing.landing.official_paths.photobooth' => (string) $agency->uid,
            'demo_booking.booking_type_uuid' => $demo->public_booking_uuid,
        ]);

        return [$agency, $booth, AgencySite::query()->where('agency_workspace_id', $agency->id)->firstOrFail(), $demo];
    }

    public function test_dry_run_writes_nothing_and_a_foreign_workspace_is_refused(): void
    {
        [$agency, , $site] = $this->fixture();
        $types = BookingType::query()->count();

        $this->artisan('agency-calendar:clone-booking-types', ['workspace_uid' => $agency->uid])->assertSuccessful();
        $this->assertSame($types, BookingType::query()->count());

        $this->artisan('agency-calendar:clone-booking-types', ['workspace_uid' => 'cb403a56-3fb9-4694-b04e-a407495622db', '--apply' => true])->assertFailed();
        $this->assertSame($types, BookingType::query()->count());
        $this->assertSame(AgencySite::DRAFT, $site->fresh()->status);
    }

    public function test_apply_copies_the_types_repoints_the_draft_and_is_idempotent(): void
    {
        [$agency, $booth, $site, $demo] = $this->fixture();
        $before = BookingType::query()->count();

        $this->artisan('agency-calendar:clone-booking-types', ['workspace_uid' => $agency->uid, '--apply' => true])->assertSuccessful();

        $this->assertSame($before + 2, BookingType::query()->count());
        $copy = BookingType::query()->where('name', 'Booth call (website)')->firstOrFail();
        $this->assertNotSame($booth->public_booking_uuid, $copy->public_booking_uuid);
        $this->assertSame(15, $copy->duration_minutes);
        $this->assertSame(45, $copy->booking_window_days);
        $this->assertSame(10, $copy->buffer_after_minutes);
        $this->assertSame($booth->business_location_id, $copy->business_location_id);
        $this->assertTrue($copy->staff()->where('users.id', $agency->owner_user_id)->exists(), 'agency owner is the staff');
        $this->assertSame($copy->public_booking_uuid, AgencySiteManager::values($site->fresh())['x.booking_type_uid']);
        $this->assertSame(AgencySite::DRAFT, $site->fresh()->status, 'never published');
        $this->assertNotNull(BookingType::query()->where('name', 'Demo call (website)')->first());
        $this->assertSame('Booth call', $booth->fresh()->name, 'source untouched');
        $this->assertSame('Demo call', $demo->fresh()->name, 'source untouched');

        // Default rerun: the draft now holds the copy, so nothing new is created and the draft is unchanged.
        $count = BookingType::query()->count();
        $this->artisan('agency-calendar:clone-booking-types', ['workspace_uid' => $agency->uid, '--apply' => true])->assertSuccessful();
        $this->assertSame($count, BookingType::query()->count(), 'a default rerun creates nothing');
        $this->assertSame($copy->public_booking_uuid, AgencySiteManager::values($site->fresh())['x.booking_type_uid']);

        // Explicitly naming the original sources reuses the same copies.
        $this->artisan('agency-calendar:clone-booking-types', ['workspace_uid' => $agency->uid, '--source' => [$booth->public_booking_uuid, $demo->public_booking_uuid], '--apply' => true])->assertSuccessful();
        $this->assertSame($count, BookingType::query()->count(), 'existing copies are reused');
    }

    public function test_a_later_invalid_source_leaves_no_partial_copy(): void
    {
        [$agency, $booth, $site] = $this->fixture();
        $before = BookingType::query()->count();

        $this->artisan('agency-calendar:clone-booking-types', ['workspace_uid' => $agency->uid, '--source' => [$booth->public_booking_uuid, '00000000-0000-4000-8000-000000000000'], '--apply' => true])->assertFailed();

        $this->assertSame($before, BookingType::query()->count(), 'nothing is created when a later source is invalid');
        $this->assertSame($booth->public_booking_uuid, AgencySiteManager::values($site->fresh())['x.booking_type_uid']);
    }

    public function test_one_type_shared_by_both_sites_is_copied_once_and_connects_both(): void
    {
        [$agency, $booth, $site] = $this->fixture();
        config(['demo_booking.booking_type_uuid' => $booth->public_booking_uuid]);
        $before = BookingType::query()->count();

        $this->artisan('agency-calendar:clone-booking-types', ['workspace_uid' => $agency->uid, '--apply' => true])
            ->expectsOutputToContain('DEMO_BOOKING_TYPE_UUID=')
            ->assertSuccessful();

        $this->assertSame($before + 1, BookingType::query()->count(), 'a shared type is copied once');
        $copy = BookingType::query()->where('name', 'Booth call (website)')->firstOrFail();
        $this->assertSame($copy->public_booking_uuid, AgencySiteManager::values($site->fresh())['x.booking_type_uid']);
    }

    public function test_same_named_sources_and_a_long_name_are_handled_without_guessing(): void
    {
        [$agency, $booth, , $demo] = $this->fixture();
        $demo->update(['name' => $booth->name]);
        $before = BookingType::query()->count();

        $this->artisan('agency-calendar:clone-booking-types', ['workspace_uid' => $agency->uid, '--apply' => true])->assertFailed();
        $this->assertSame($before, BookingType::query()->count(), 'two sources with one name are refused before any write');

        $demo->update(['name' => 'Demo call']);
        $booth->update(['name' => str_repeat('x', 120)]);
        $this->artisan('agency-calendar:clone-booking-types', ['workspace_uid' => $agency->uid, '--apply' => true])->assertSuccessful();
        $copy = BookingType::query()->where('name', 'like', '%(website)')->where('id', '!=', $demo->id)->get()->first(fn ($t) => str_starts_with($t->name, 'xxx'));
        $this->assertNotNull($copy, 'the full suffix survives on a 120-character name');
        $this->assertLessThanOrEqual(120, mb_strlen($copy->name));
        $this->assertNotSame($booth->id, $copy->id);
    }

    public function test_an_unknown_source_or_empty_suffix_changes_nothing(): void
    {
        [$agency] = $this->fixture();
        $before = BookingType::query()->count();

        $this->artisan('agency-calendar:clone-booking-types', ['workspace_uid' => $agency->uid, '--source' => ['00000000-0000-4000-8000-000000000000'], '--apply' => true])->assertFailed();
        $this->artisan('agency-calendar:clone-booking-types', ['workspace_uid' => $agency->uid, '--suffix' => ' ', '--apply' => true])->assertFailed();
        $this->assertSame($before, BookingType::query()->count());
    }
}
