<?php

namespace Tests\Feature\SiteLeads;

use App\Enums\Forms\FormDeploymentSource;
use App\Library\CustomFields\CustomFieldDefinitionManager;
use App\Library\CustomFields\CustomFieldValueCodec;
use App\Library\CustomFields\CustomFieldValueService;
use App\Library\Forms\FormManager;
use App\Library\Forms\FormSubmissionService;
use App\Library\Forms\FormOperationToken;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\Contacts;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\Form;
use App\Models\FormDeployment;
use App\Models\FormSubmission;
use App\Models\SiteLeadForm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Forms\Concerns\CreatesFormsFixtures;
use Tests\TestCase;

/**
 * php artisan site-leads:repair — diagnoses a site's form, repairs its mappings, and restores the inquiry details past
 * leads kept but never saved to the contact. Dry run by default; never overwrites; never mixes events; triggers nothing.
 */
class SiteLeadsRepairCommandTest extends TestCase
{
    use CreatesFormsFixtures;
    use RefreshDatabase;

    private const LEGACY_FIELDS = [
        ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'contact_name' => true],
        ['key' => 'phone', 'label' => 'Phone', 'type' => 'phone', 'required' => true],
        ['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => false],
        ['key' => 'event_date', 'label' => 'Event date', 'type' => 'date', 'required' => false],
        ['key' => 'venue', 'label' => 'Venue or city', 'type' => 'text', 'required' => false],
        ['key' => 'guests', 'label' => 'Guest count', 'type' => 'text', 'required' => false],
        ['key' => 'service', 'label' => 'Service', 'type' => 'text', 'required' => false],
        ['key' => 'message', 'label' => 'Message', 'type' => 'textarea', 'required' => false],
        ['key' => 'source_page', 'label' => 'Sent from page', 'type' => 'text', 'required' => false],
    ];

    private Business $business;

    private Form $form;

    private FormDeployment $deployment;

    protected function setUp(): void
    {
        parent::setUp();

        [, $business] = $this->formsTenant(name: 'Mae Photo Booth');
        $business->forceFill(['phone' => '(630) 555-0100'])->save();
        $this->business = $business->fresh();
        $location = $this->formsLocation($this->business);
        $this->formsPipeline($this->business);
        config(['site_leads.sites.maephotobooth' => ['business_name' => 'Mae Photo Booth', 'business_uid' => $this->business->uid, 'origins' => ['https://maephotobooth.com']]]);

        [$this->form, $this->deployment] = $this->legacySite($this->business, $location, 'maephotobooth');
    }

    /** A form provisioned before this fix, linked to the site: no mappings. */
    private function legacySite(Business $business, BusinessLocation $location, string $key): array
    {
        $forms = app(FormManager::class);
        $form = $forms->activate($business, $forms->create($business, ['name' => 'Website quote request ('.$key.')', 'create_opportunity' => true, 'fields' => self::LEGACY_FIELDS]));
        $deployment = $forms->setDeployment($business, $form, $location, true, FormDeploymentSource::DirectLink);
        SiteLeadForm::query()->create(['site_key' => $key, 'business_id' => $business->id, 'form_id' => $form->id]);

        return [$form->fresh(), $deployment];
    }

    /** A historical lead, recorded against the unmapped form exactly as production recorded it. */
    private function pastLead(array $answers, ?FormDeployment $deployment = null): FormSubmission
    {
        $deployment ??= $this->deployment;
        app(FormSubmissionService::class)->submit((string) $deployment->uid, array_merge([
            'name' => 'Ada Lovelace', 'phone' => '+1 (312) 555-0144', 'email' => 'ada@example.test',
            'event_date' => '2027-06-12', 'venue' => 'Naper Settlement', 'guests' => '150', 'service' => 'Mirror',
        ], $answers, [FormSubmissionService::TOKEN_FIELD => FormOperationToken::issue($deployment)]));

        return FormSubmission::query()->latest('id')->firstOrFail();
    }

    /** @return array<string, string> */
    private function values(Contacts $contact): array
    {
        return app(CustomFieldValueService::class)->valuesFor($this->business, $contact)
            ->mapWithKeys(fn (array $e) => [$e['definition']->key => CustomFieldValueCodec::display($e['definition'], $e['value'], $this->business)])->sortKeys()->all();
    }

    /** @return array<string, int> */
    private function sideEffectCounts(): array
    {
        return [
            'contacts' => Contacts::query()->count(),
            'submissions' => FormSubmission::query()->count(),
            'opportunities' => DB::table('crm_opportunities')->count(),
            'enrollments' => DB::table('automation_enrollments')->count(),
            'notifications' => DB::table('platform_database_notifications')->count(),
            'messages' => DB::table('business_messaging_operations')->count(),
        ];
    }

    public function test_past_leads_were_never_saved_to_the_contact_but_kept_every_answer(): void
    {
        $submission = $this->pastLead([]);

        $this->assertSame([], $this->values(Contacts::query()->findOrFail($submission->contact_id)));
        $this->assertSame('Naper Settlement', $submission->values['venue']);
    }

    public function test_a_dry_run_reports_and_writes_nothing(): void
    {
        $this->pastLead([]);
        $before = [$this->form->current_version, CustomFieldDefinition::query()->count(), CustomFieldValue::query()->count()];

        $this->artisan('site-leads:repair', ['--site' => 'maephotobooth', '--details' => true])
            ->expectsOutputToContain('DRY RUN')
            ->expectsOutputToContain('would: save "Venue or city" to contact field, saved to new contact field "Venue"')
            ->expectsOutputToContain('Past leads: 1 submission(s) from 1 contact(s)')
            ->expectsOutputToContain('Contact fields: 4 restorable')
            ->expectsOutputToContain('Venue = "Naper Settlement"')
            ->assertSuccessful();

        $this->assertSame($before, [$this->form->fresh()->current_version, CustomFieldDefinition::query()->count(), CustomFieldValue::query()->count()]);
    }

    public function test_apply_repairs_the_mappings_and_restore_fills_only_empty_fields_without_side_effects(): void
    {
        $ada = $this->pastLead([]);
        $grace = $this->pastLead(['name' => 'Grace Hopper', 'phone' => '+1 312 555 0177', 'venue' => 'Rooftop Bar', 'event_date' => '2027-09-09']);

        // Grace's contact already has a venue the owner typed: it is never overwritten, and none of her event is mixed in.
        $venue = app(CustomFieldDefinitionManager::class)->create($this->business, 'Venue', 'text');
        app(CustomFieldValueService::class)->set($this->business, Contacts::query()->findOrFail($grace->contact_id), $venue, 'The Drake');

        $before = $this->sideEffectCounts();
        Bus::fake();
        Queue::fake();
        Mail::fake();
        Notification::fake();
        Event::fake([\App\Events\Forms\FormSubmissionRecorded::class]);

        // --apply alone: mappings repaired, values untouched.
        $this->artisan('site-leads:repair', ['--site' => 'maephotobooth', '--apply' => true])
            ->expectsOutputToContain('Repaired: wrote version 2 of the same form.')
            ->assertSuccessful();
        $this->assertSame(2, (int) $this->form->fresh()->current_version);
        $this->assertSame((int) $this->form->id, (int) SiteLeadForm::query()->sole()->form_id);
        $this->assertSame(1, CustomFieldValue::query()->count());

        $this->artisan('site-leads:repair', ['--site' => 'maephotobooth', '--apply' => true, '--restore-values' => true])
            ->expectsOutputToContain('Mappings already complete: no new version written.')
            ->expectsOutputToContain('Contact fields: 4 restored, 0 already correct, 1 conflict(s) left alone')
            ->assertSuccessful();

        $this->assertSame(['event_date' => '12 Jun 2027', 'guest_count' => '150', 'service_requested' => 'Mirror', 'venue' => 'Naper Settlement'], $this->values(Contacts::query()->findOrFail($ada->contact_id)));
        $this->assertSame(['venue' => 'The Drake'], $this->values(Contacts::query()->findOrFail($grace->contact_id)), 'a conflicting contact gets none of that inquiry');

        // Nothing was sent, queued, notified, enrolled or created.
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
        Event::assertNotDispatched(\App\Events\Forms\FormSubmissionRecorded::class);
        $this->assertSame($before, $this->sideEffectCounts());

        // Running it again changes nothing.
        $this->artisan('site-leads:repair', ['--site' => 'maephotobooth', '--apply' => true, '--restore-values' => true])
            ->expectsOutputToContain('Contact fields: 0 restored, 4 already correct, 1 conflict(s) left alone')
            ->assertSuccessful();
        $this->assertSame(2, (int) $this->form->fresh()->current_version);
    }

    public function test_a_contact_with_several_different_inquiries_is_only_restored_with_use_latest_and_never_mixed(): void
    {
        $first = $this->pastLead(['event_date' => '2027-06-12', 'venue' => 'Naper Settlement']);
        $this->pastLead(['event_date' => '2027-12-31', 'venue' => '', 'guests' => '40']);
        $contact = Contacts::query()->findOrFail($first->contact_id);

        $this->artisan('site-leads:repair', ['--site' => 'maephotobooth', '--apply' => true, '--restore-values' => true])
            ->expectsOutputToContain('1 contact(s) with several different inquiries (skipped')
            ->assertSuccessful();
        $this->assertSame([], $this->values($contact));

        $this->artisan('site-leads:repair', ['--site' => 'maephotobooth', '--apply' => true, '--restore-values' => true, '--use-latest' => true])
            ->assertSuccessful();
        // Only the latest inquiry: its blank venue is NOT filled from the earlier event.
        $this->assertSame(['event_date' => '31 Dec 2027', 'guest_count' => '40', 'service_requested' => 'Mirror'], $this->values($contact));
    }

    public function test_an_inquiry_is_not_restored_around_a_detail_it_left_unanswered_that_the_contact_already_has(): void
    {
        // The contact already has a venue (another event, or the owner typed it); this inquiry gave no venue.
        $ada = $this->pastLead(['venue' => '']);
        $venue = app(CustomFieldDefinitionManager::class)->create($this->business, 'Venue', 'text');
        $contact = Contacts::query()->findOrFail($ada->contact_id);
        app(CustomFieldValueService::class)->set($this->business, $contact, $venue, 'The Drake');

        $this->artisan('site-leads:repair', ['--site' => 'maephotobooth', '--apply' => true, '--restore-values' => true, '--use-latest' => true, '--details' => true])
            ->expectsOutputToContain('Contact fields: 0 restored, 0 already correct, 1 conflict(s) left alone')
            ->expectsOutputToContain('Venue is "The Drake" on the contact, "(not answered)" on submission')
            ->assertSuccessful();

        $this->assertSame(['venue' => 'The Drake'], $this->values($contact), 'the date, guests and service of this inquiry are not mixed with that venue');
    }

    public function test_an_answer_the_field_cannot_hold_beside_a_stored_value_blocks_the_whole_inquiry(): void
    {
        // A numeric Guest count already holds 100; this inquiry wrote "about 150", which a number field cannot take.
        $ada = $this->pastLead(['guests' => 'about 150']);
        $guests = app(CustomFieldDefinitionManager::class)->create($this->business, 'Guest count', 'number');
        $contact = Contacts::query()->findOrFail($ada->contact_id);
        app(CustomFieldValueService::class)->set($this->business, $contact, $guests, '100');

        $this->artisan('site-leads:repair', ['--site' => 'maephotobooth', '--apply' => true, '--restore-values' => true, '--details' => true])
            ->expectsOutputToContain('Contact fields: 0 restored, 0 already correct, 1 conflict(s) left alone')
            ->expectsOutputToContain('Guest count is "100" on the contact, "about 150" on submission')
            ->assertSuccessful();

        $this->assertSame(['guest_count' => '100'], $this->values($contact), 'the date, venue and service of this inquiry are not filled around it');
    }

    public function test_restoring_locks_the_contacts_field_values_before_checking_them(): void
    {
        $this->pastLead([]);
        $this->artisan('site-leads:repair', ['--site' => 'maephotobooth', '--apply' => true])->assertSuccessful();

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'custom_field_values')) {
                $queries[] = $query->sql;
            }
        });
        $this->artisan('site-leads:repair', ['--site' => 'maephotobooth', '--apply' => true, '--restore-values' => true])
            ->expectsOutputToContain('Contact fields: 4 restored')
            ->assertSuccessful();

        // An owner saving the contact's fields from the CRM waits on these locks until the restore commits, so the
        // whole-inquiry conflict check cannot read one venue and then fill around another.
        $lock = collect($queries)->search(fn (string $sql) => str_contains($sql, 'for update') && str_contains($sql, '`contact_id` = ?'));
        $this->assertNotFalse($lock, 'the contact\'s field values are locked');
        $this->assertNotFalse(collect($queries)->search(fn (string $sql, int $i) => $i > $lock && str_starts_with(strtolower($sql), 'select') && ! str_contains($sql, 'for update')), 'and read after the lock');
        $this->assertSame([], collect($queries)->slice(0, $lock)->filter(fn (string $sql) => str_starts_with(strtolower($sql), 'insert') || str_starts_with(strtolower($sql), 'update'))->values()->all(), 'nothing is written before the lock');
    }

    public function test_it_targets_one_site_or_business_and_leaves_others_alone(): void
    {
        [, $other] = $this->formsTenant(name: 'Bayside Booths');
        $otherLocation = $this->formsLocation($other);
        $this->formsPipeline($other);
        config(['site_leads.sites.bayside' => ['business_name' => 'Bayside Booths', 'business_uid' => $other->uid, 'origins' => ['https://bayside.example.com']]]);
        [$otherForm] = $this->legacySite($other, $otherLocation, 'bayside');

        $this->artisan('site-leads:repair', ['--business' => $this->business->uid, '--apply' => true])->assertSuccessful();

        $this->assertSame(2, (int) $this->form->fresh()->current_version);
        $this->assertSame(1, (int) $otherForm->fresh()->current_version);
        $this->assertSame(0, CustomFieldDefinition::query()->where('business_id', $other->id)->count());

        $this->artisan('site-leads:repair', ['--site' => 'nobody'])->assertFailed();
        $this->artisan('site-leads:repair', ['--restore-values' => true])->assertExitCode(2);
    }

    public function test_an_event_type_a_site_posted_as_service_is_restored_as_event_type(): void
    {
        config(['site_leads.sites.maephotobooth.field_aliases' => ['service' => 'event_type']]);
        $lead = $this->pastLead(['service' => 'Birthday']);

        $this->artisan('site-leads:repair', ['--site' => 'maephotobooth', '--apply' => true, '--restore-values' => true])->assertSuccessful();

        $values = $this->values(Contacts::query()->findOrFail($lead->contact_id));
        $this->assertSame('Birthday', $values['event_type']);
        $this->assertArrayNotHasKey('service_requested', $values);
    }
}
