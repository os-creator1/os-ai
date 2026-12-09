<?php

namespace Tests\Feature\LocalSeo;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\LocalSeo\AutoReviewRequester;
use App\Library\LocalSeo\EventFollowUpCompleter;
use App\Library\LocalSeo\EventFollowUpDetector;
use App\Library\Messaging\BusinessSmsSendingPath;
use App\Library\Website\Setup\ServiceAreaDetails;
use App\Models\Business;
use App\Models\BusinessEventFollowUp;
use App\Models\BusinessLocalSeoSetting;
use App\Models\BusinessLocation;
use App\Models\Contacts;
use App\Models\Country;
use App\Models\QuestionnaireResponse;
use App\Models\SeoBacklinkVenue;
use App\Models\SeoReviewRequest;
use App\Repositories\Contracts\CampaignRepository;
use Database\Seeders\PhotoboothWebsiteSetupQuestionnaireSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\Feature\Seo\Concerns\CreatesSeoReviewFixtures;
use Tests\TestCase;

/**
 * Local SEO "After every event": finished events become follow-ups; the owner's venue/city/photos feed the website gallery,
 * the area's confirmed local details and the Backlinks venues; automatic review requests ask everyone the same way, once,
 * through the core send door, and are recorded in the Reviews ledger.
 */
class AfterEventPipelineTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSeoReviewFixtures;

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();
        parent::tearDown();
    }

    /** @return array{0: \App\Models\Customer, 1: Business, 2: \App\Models\Workspace, 3: BusinessLocation} */
    private function world(): array
    {
        [$customer, $business, $workspace] = $this->entitledTenant(WorkspacePlanTier::Growth);
        DB::table('businesses')->where('id', $business->id)->update(['timezone' => 'America/Toronto', 'name' => 'Snap Booth Co']);
        $location = $this->reviewLocation($business, 'Main');
        // The send door only parses numbers in a country the platform sends to.
        Country::query()->firstOrCreate(['iso_code' => 'US', 'country_code' => '1'], ['name' => 'United States', 'status' => true]);

        return [$customer, $business->fresh(), $workspace, $location];
    }

    private function completedAppointment(BusinessLocation $location, Contacts $contact, int $staffUserId, string $startAt, string $status = 'completed', ?string $venue = null): int
    {
        $typeId = DB::table('booking_types')->insertGetId([
            'uid' => (string) Str::uuid(), 'public_booking_uuid' => (string) Str::uuid(),
            'business_location_id' => $location->id, 'name' => 'Event', 'duration_minutes' => 240, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('appointments')->insertGetId([
            'uid' => (string) Str::uuid(), 'business_location_id' => $location->id, 'booking_type_id' => $typeId,
            'staff_user_id' => $staffUserId, 'contact_id' => $contact->id, 'status' => $status,
            'start_at' => $startAt, 'end_at' => Carbon::parse($startAt)->addHours(4), 'reschedule_count' => 0,
            'resolved_at' => $status === 'completed' ? now()->subDay() : null,
            'meeting_location_type' => $venue === null ? null : 'custom', 'meeting_location_custom' => $venue,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function contactField(Business $business, string $key, string $label, string $type): int
    {
        return DB::table('custom_field_definitions')->insertGetId([
            'uid' => (string) Str::uuid(), 'business_id' => $business->id, 'entity' => 'contact', 'key' => $key, 'label' => $label,
            'type' => $type, 'position' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function setValue(Business $business, int $definitionId, Contacts $contact, array $value): void
    {
        DB::table('custom_field_values')->insert(array_merge([
            'business_id' => $business->id, 'definition_id' => $definitionId, 'contact_id' => $contact->id,
            'created_at' => now(), 'updated_at' => now(),
        ], $value));
    }

    private function createWebsite(Business $business): \App\Models\Website
    {
        return \App\Models\Website::create(['business_id' => $business->id, 'name' => 'Test Website', 'status' => \App\Enums\Website\WebsiteStatus::Draft]);
    }

    private function enableAutoReviews(Business $business): void
    {
        BusinessLocalSeoSetting::query()->create(['business_id' => $business->id, 'auto_review_requests' => true, 'review_delay_hours' => 12]);
    }

    /** Replaces only the transport: the sender path resolves and the core send door records what it was given. */
    private function fakeSendDoor(bool $succeeds = true): void
    {
        $paths = Mockery::mock(BusinessSmsSendingPath::class)->makePartial();
        $paths->shouldReceive('resolveForLocation')->andReturn(['originator' => '+14165550100', 'sending_server' => null]);
        $this->app->instance(BusinessSmsSendingPath::class, $paths);

        $campaigns = Mockery::mock(CampaignRepository::class);
        $campaigns->shouldReceive('checkQuickSendValidation')->andReturnUsing(fn ($data) => new JsonResponse(['status' => 'success', 'sender_id' => $data['sender_id'], 'sms_type' => 'plain', 'user_id' => $data['user_id']]));
        $campaigns->shouldReceive('quickSend')->andReturnUsing(function ($campaign, $data) use ($succeeds) {
            $this->sent[] = $data;

            return new JsonResponse(['status' => $succeeds ? 'success' : 'error']);
        });
        $this->app->instance(CampaignRepository::class, $campaigns);
    }

    public function test_a_completed_appointment_becomes_one_follow_up_and_a_scheduled_one_does_not(): void
    {
        [$customer, $business, , $location] = $this->world();
        $contact = $this->reviewContact($business, $location);
        $this->completedAppointment($location, $contact, $customer->user->id, '2026-12-07 18:00:00', venue: 'Grand Hall');
        $this->completedAppointment($location, $contact, $customer->user->id, '2026-12-08 18:00:00', 'scheduled');

        $detector = app(EventFollowUpDetector::class);
        $this->assertSame(1, $detector->sync($business));
        $this->assertSame(0, $detector->sync($business), 'Idempotent: a second run records nothing new.');

        $followUp = BusinessEventFollowUp::query()->sole();
        $this->assertSame('appointment', $followUp->source_type);
        $this->assertSame('2026-12-07', $followUp->event_date->toDateString());
        $this->assertSame('Grand Hall', $followUp->venue_name);
        $this->assertSame('pending', $followUp->status);
    }

    public function test_a_won_deal_whose_event_date_has_passed_becomes_a_follow_up_with_the_contacts_venue_and_city(): void
    {
        [, $business, , $location] = $this->world();
        $contact = $this->reviewContact($business, $location);
        $later = $this->reviewContact($business, $location, ['FIRST_NAME' => 'Sam']);

        $date = $this->contactField($business, 'event_date', 'Event date', 'date');
        $venue = $this->contactField($business, 'venue', 'Venue', 'text');
        $city = $this->contactField($business, 'venue_city', 'Venue city', 'text');
        $this->setValue($business, $date, $contact, ['value_date' => '2026-12-06']);
        $this->setValue($business, $venue, $contact, ['value_text' => 'Oakridge Barn']);
        $this->setValue($business, $city, $contact, ['value_text' => 'Mississauga']);
        $this->setValue($business, $date, $later, ['value_date' => '2026-12-20']);

        $won = $this->reviewOpportunity($business, $contact);
        $future = $this->reviewOpportunity($business, $later);
        DB::table('crm_opportunities')->whereIn('id', [$won->id, $future->id])->update(['status' => 'won', 'won_at' => now()]);

        $this->assertSame(1, app(EventFollowUpDetector::class)->sync($business));

        $followUp = BusinessEventFollowUp::query()->sole();
        $this->assertSame('opportunity', $followUp->source_type);
        $this->assertSame($won->id, (int) $followUp->source_id);
        $this->assertSame('Oakridge Barn', $followUp->venue_name);
        $this->assertSame('Mississauga', $followUp->venue_city);
    }

    public function test_review_requests_are_off_by_default_and_nothing_is_scheduled_or_sent(): void
    {
        [$customer, $business, , $location] = $this->world();
        $this->makeReviewLink($business, $location);
        $contact = $this->reviewContact($business, $location);
        $this->completedAppointment($location, $contact, $customer->user->id, '2026-12-07 18:00:00');
        $this->fakeSendDoor();

        app(EventFollowUpDetector::class)->sync($business);
        $requester = app(AutoReviewRequester::class);

        $this->assertSame(0, $requester->schedule($business));
        $this->assertSame(0, $requester->sendDue());
        $this->assertNull(BusinessEventFollowUp::query()->sole()->review_state);
        $this->assertSame([], $this->sent);
    }

    public function test_an_enabled_business_asks_once_after_the_event_and_records_it_in_the_reviews_ledger(): void
    {
        [$customer, $business, , $location] = $this->world();
        $this->makeReviewLink($business, $location, 'https://g.page/r/snapbooth/review');
        $this->enableAutoReviews($business);
        $contact = $this->reviewContact($business, $location, ['FIRST_NAME' => 'Pat']);
        $this->completedAppointment($location, $contact, $customer->user->id, '2026-12-08 23:00:00');
        $this->fakeSendDoor();

        app(EventFollowUpDetector::class)->sync($business);
        $requester = app(AutoReviewRequester::class);
        $this->assertSame(1, $requester->schedule($business));

        $followUp = BusinessEventFollowUp::query()->sole();
        $this->assertSame('scheduled', $followUp->review_state);
        // Event day 2026-12-08 in Toronto ends 23:59:59 local; +12 h = 2026-12-09 11:59:59 local = 16:59:59 UTC.
        $this->assertSame('2026-12-09 16:59:59', $followUp->review_send_at->utc()->format('Y-m-d H:i:s'));

        $this->assertSame(0, $requester->sendDue(), 'Not due yet.');

        Carbon::setTestNow(Carbon::parse('2026-12-09 17:30:00', 'UTC'));
        $this->assertSame(1, $requester->sendDue());
        $this->assertSame(0, $requester->sendDue(), 'Exactly once.');

        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Hi Pat, thank you for choosing Snap Booth Co', $this->sent[0]['message']);
        $this->assertStringContainsString('https://g.page/r/snapbooth/review', $this->sent[0]['message']);
        $this->assertSame('local-seo:review:'.$followUp->id, $this->sent[0]['managed_operation_key']);
        $this->assertDoesNotMatchRegularExpression('/5 ?star|rate us|discount|gift|only if|happy/i', $this->sent[0]['message']);

        $followUp->refresh();
        $this->assertSame('sent', $followUp->review_state);
        $request = SeoReviewRequest::query()->sole();
        $this->assertSame($followUp->seo_review_request_id, $request->id);
        $this->assertSame('sms', $request->channel instanceof \BackedEnum ? $request->channel->value : $request->channel);
        $this->assertSame($contact->id, (int) $request->contact_id);
        $this->assertSame($location->id, (int) $request->business_location_id);
    }

    public function test_objective_reasons_skip_the_request_and_say_why(): void
    {
        [$customer, $business, , $location] = $this->world();
        $this->enableAutoReviews($business);
        $this->fakeSendDoor();

        $noLink = $this->reviewContact($business, $location);
        $this->completedAppointment($location, $noLink, $customer->user->id, '2026-12-07 18:00:00');
        app(EventFollowUpDetector::class)->sync($business);
        app(AutoReviewRequester::class)->schedule($business);
        $this->assertSame('no_review_link', BusinessEventFollowUp::query()->sole()->review_reason);

        BusinessEventFollowUp::query()->delete();
        $this->makeReviewLink($business, $location);

        $optedOut = $this->reviewContact($business, $location);
        DB::table('contacts')->where('id', $optedOut->id)->update(['status' => 'unsubscribe']);
        $asked = $this->reviewContact($business, $location);
        $this->makeReviewRequest($business, $location, $asked, ['requested_at' => now()->subDays(10)]);
        $this->completedAppointment($location, $optedOut, $customer->user->id, '2026-12-07 18:00:00');
        $this->completedAppointment($location, $asked, $customer->user->id, '2026-12-07 19:00:00');

        app(EventFollowUpDetector::class)->sync($business);
        app(AutoReviewRequester::class)->schedule($business);

        $reasons = BusinessEventFollowUp::query()->whereIn('contact_id', [$optedOut->id, $asked->id])->pluck('review_reason', 'contact_id');
        $this->assertSame('contact_unsubscribed', $reasons[$optedOut->id]);
        $this->assertSame('asked_recently', $reasons[$asked->id]);
        $this->assertSame([], $this->sent);
    }

    public function test_a_contact_who_opts_out_after_scheduling_is_not_texted(): void
    {
        [$customer, $business, , $location] = $this->world();
        $this->makeReviewLink($business, $location);
        $this->enableAutoReviews($business);
        $contact = $this->reviewContact($business, $location);
        $this->completedAppointment($location, $contact, $customer->user->id, '2026-12-07 18:00:00');
        $this->fakeSendDoor();

        app(EventFollowUpDetector::class)->sync($business);
        app(AutoReviewRequester::class)->schedule($business);
        DB::table('contacts')->where('id', $contact->id)->update(['status' => 'unsubscribe']);

        Carbon::setTestNow(Carbon::parse('2026-12-12 17:00:00', 'UTC'));
        $this->assertSame(0, app(AutoReviewRequester::class)->sendDue());
        $this->assertSame('contact_unsubscribed', BusinessEventFollowUp::query()->sole()->review_reason);
        $this->assertSame([], $this->sent);
    }

    public function test_completing_an_event_adds_photos_area_details_and_a_backlink_venue(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $this->seed(PhotoboothWebsiteSetupQuestionnaireSeeder::class);
        [$customer, $business, , $location] = $this->world();
        $website = $this->createWebsite($business);
        $definition = \App\Models\QuestionnaireDefinition::where('key', PhotoboothWebsiteSetupQuestionnaireSeeder::KEY)->firstOrFail();
        $response = QuestionnaireResponse::create([
            'business_id' => $business->id, 'website_id' => $website->id, 'questionnaire_definition_id' => $definition->id,
            'questionnaire_version_id' => $definition->publishedVersion()->id, 'status' => 'completed',
            'answers' => ['service_area_cities' => ['Toronto, ON', 'Mississauga, ON']], 'answers_revision' => 3, 'started_at' => now(),
        ]);

        $contact = $this->reviewContact($business, $location);
        $this->completedAppointment($location, $contact, $customer->user->id, '2026-12-07 18:00:00');
        app(EventFollowUpDetector::class)->sync($business);
        $followUp = BusinessEventFollowUp::query()->sole();

        $result = app(EventFollowUpCompleter::class)->complete($customer->user, $business, $followUp, ' Oakridge  Barn ', 'mississauga', [
            UploadedFile::fake()->image('one.jpg', 1200, 800),
            UploadedFile::fake()->image('two.jpg', 1200, 800),
        ]);

        $this->assertSame(['photos' => 2, 'area' => 'mississauga-on', 'venue_added' => true], $result);

        $assets = $website->assets()->get();
        $this->assertCount(2, $assets);
        $this->assertSame(['Event at Oakridge Barn, mississauga'], $assets->pluck('alt_text')->unique()->values()->all());

        $answers = $response->fresh()->answers;
        $this->assertSame(4, (int) $response->fresh()->answers_revision);
        $entry = $answers[ServiceAreaDetails::ANSWER_KEY]['mississauga-on'];
        $this->assertSame('Mississauga, ON', $entry['name']);
        $this->assertSame(['Oakridge Barn'], $entry['venues']);
        $this->assertEqualsCanonicalizing($assets->pluck('uid')->all(), $entry['photos']);
        $this->assertSame(['Toronto, ON', 'Mississauga, ON'], $answers['service_area_cities'], 'The area list itself is untouched.');

        $venue = SeoBacklinkVenue::query()->sole();
        $this->assertSame('Oakridge Barn', $venue->name);
        $this->assertSame('event_followup:'.$followUp->uid, $venue->relationship_evidence[0]['ref']);

        $followUp->refresh();
        $this->assertSame('done', $followUp->status);
        $this->assertCount(2, $followUp->photo_asset_uids);
    }

    public function test_a_city_outside_the_service_areas_changes_no_area_details(): void
    {
        $this->seed(PhotoboothWebsiteSetupQuestionnaireSeeder::class);
        [$customer, $business, , $location] = $this->world();
        $website = $this->createWebsite($business);
        $definition = \App\Models\QuestionnaireDefinition::where('key', PhotoboothWebsiteSetupQuestionnaireSeeder::KEY)->firstOrFail();
        $response = QuestionnaireResponse::create([
            'business_id' => $business->id, 'website_id' => $website->id, 'questionnaire_definition_id' => $definition->id,
            'questionnaire_version_id' => $definition->publishedVersion()->id, 'status' => 'completed',
            'answers' => ['service_area_cities' => ['Toronto']], 'answers_revision' => 1, 'started_at' => now(),
        ]);
        $contact = $this->reviewContact($business, $location);
        $this->completedAppointment($location, $contact, $customer->user->id, '2026-12-07 18:00:00');
        app(EventFollowUpDetector::class)->sync($business);

        $result = app(EventFollowUpCompleter::class)->complete($customer->user, $business, BusinessEventFollowUp::query()->sole(), 'Lakeside Inn', 'Barrie', []);

        $this->assertNull($result['area']);
        $this->assertSame(1, (int) $response->fresh()->answers_revision);
        $this->assertArrayNotHasKey(ServiceAreaDetails::ANSWER_KEY, $response->fresh()->answers);
    }

    public function test_the_events_page_settings_and_actions_work_through_http_and_stay_inside_the_business(): void
    {
        [$customer, $business, $workspace, $location] = $this->world();
        $contact = $this->reviewContact($business, $location);
        $this->completedAppointment($location, $contact, $customer->user->id, '2026-12-07 18:00:00', venue: 'Grand Hall');
        app(EventFollowUpDetector::class)->sync($business);
        $followUp = BusinessEventFollowUp::query()->sole();

        $this->authenticateAsSeoCustomer($customer, $this->reviewPermissions());
        $url = fn (string $name, array $extra = []) => route('customer.workspaces.businesses.seo.events.'.$name, array_merge([$workspace->uid, $business->uid], $extra));

        $this->get($url('index'))->assertOk()->assertSee('After every event')->assertSee('Grand Hall');

        $this->post($url('settings'), ['auto_review_requests' => '1', 'review_delay_hours' => '6'])->assertRedirect($url('index'));
        $settings = BusinessLocalSeoSetting::for($business);
        $this->assertTrue($settings->auto_review_requests);
        $this->assertSame(6, $settings->delayHours());

        $this->post($url('skip', [$followUp->uid]))->assertRedirect($url('index'));
        $this->assertSame('skipped', $followUp->fresh()->status);

        // Another Business's follow-up is not reachable from this one.
        [, $otherBusiness, , $otherLocation] = $this->world();
        $otherContact = $this->reviewContact($otherBusiness, $otherLocation);
        $this->completedAppointment($otherLocation, $otherContact, $customer->user->id, '2026-12-07 18:00:00');
        app(EventFollowUpDetector::class)->sync($otherBusiness);
        $foreign = BusinessEventFollowUp::query()->where('business_id', $otherBusiness->id)->sole();

        $this->post($url('skip', [$foreign->uid]))->assertNotFound();
        $this->assertSame('pending', $foreign->fresh()->status);
    }

    public function test_a_core_workspace_cannot_reach_the_events_page(): void
    {
        [$customer, $business, $workspace] = $this->entitledTenant(WorkspacePlanTier::Core);
        $this->authenticateAsSeoCustomer($customer, $this->reviewPermissions());

        $this->get(route('customer.workspaces.businesses.seo.events.index', [$workspace->uid, $business->uid]))->assertNotFound();
    }
}
