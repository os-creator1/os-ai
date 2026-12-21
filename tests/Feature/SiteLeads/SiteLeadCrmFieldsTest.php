<?php

namespace Tests\Feature\SiteLeads;

use App\Enums\Forms\FormDeploymentSource;
use App\Library\CustomFields\CustomFieldDefinitionManager;
use App\Library\CustomFields\CustomFieldValueCodec;
use App\Library\CustomFields\CustomFieldValueService;
use App\Library\Forms\FormManager;
use App\Library\SiteLeads\SiteLeadFieldCatalog;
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
use Tests\Feature\Forms\Concerns\CreatesFormsFixtures;
use Tests\TestCase;

/**
 * A MotionGrove-hosted website's inquiry reaches the business's CRM in full: every answer the page shows is saved to the
 * matching Contact custom field (created when missing, reused when it exists), existing forms are repaired in place, and
 * the submission keeps every answer as posted.
 */
class SiteLeadCrmFieldsTest extends TestCase
{
    use CreatesFormsFixtures;
    use RefreshDatabase;

    private const ORIGIN = 'https://booths.example.com';

    /** The fields Mae Photo Booth's quote form posts today (sites/maephotobooth/tools/build.py). */
    private const MAE = [
        'name' => 'Ada Lovelace',
        'phone' => '+1 (312) 555-0144',
        'email' => 'ada@example.test',
        'event_date' => '2027-06-12',
        'venue' => 'Naper Settlement',
        'guests' => '150',
        'service' => 'Mirror',
        'source_page' => 'https://booths.example.com/index.html',
    ];

    /** The fields the site-leads form had before this fix (no "Save answer to" mappings). */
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

    /** @return array{0: Business, 1: BusinessLocation} */
    private function business(string $name = 'Harbor Lane Studios', string $phone = '(415) 555-0199', string $key = 'harbor', array $entry = []): array
    {
        [, $business] = $this->formsTenant(name: $name);
        $business->forceFill(['phone' => $phone])->save();
        $location = $this->formsLocation($business);
        $this->formsPipeline($business);

        config(['site_leads.sites.'.$key => array_merge([
            'business_name' => $name,
            'business_uid' => $business->uid,
            'origins' => [self::ORIGIN],
        ], $entry)]);

        return [$business->fresh(), $location];
    }

    private function lead(array $answers, string $key = 'harbor')
    {
        return $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/'.$key, $answers);
    }

    /** @return array<string, string> custom field key => displayed value */
    private function contactFields(Business $business, Contacts $contact): array
    {
        return app(CustomFieldValueService::class)->valuesFor($business, $contact)
            ->mapWithKeys(fn (array $e) => [$e['definition']->key => CustomFieldValueCodec::display($e['definition'], $e['value'], $business)])
            ->all();
    }

    private function contactOf(FormSubmission $submission): Contacts
    {
        return Contacts::query()->findOrFail($submission->contact_id);
    }

    /** A site whose form was provisioned before this fix: the old questions, no mappings, already taking leads. */
    private function legacyForm(Business $business, BusinessLocation $location, string $key = 'harbor'): array
    {
        $forms = app(FormManager::class);
        $form = $forms->create($business, [
            'name' => 'Website quote request ('.$key.')',
            'intro' => 'Quote requests sent from the '.$key.' website.',
            'submit_label' => 'Request my quote',
            'create_opportunity' => true,
            'fields' => self::LEGACY_FIELDS,
        ]);
        $form = $forms->activate($business, $form);
        $deployment = $forms->setDeployment($business, $form, $location, true, FormDeploymentSource::DirectLink);
        SiteLeadForm::query()->create(['site_key' => $key, 'business_id' => $business->id, 'form_id' => $form->id]);

        return [$form->fresh(), $deployment];
    }

    public function test_mae_photo_booth_fields_are_saved_to_the_contact_of_the_right_business(): void
    {
        [$business] = $this->business('Mae Photo Booth', '(630) 555-0100', 'maephotobooth');

        $this->lead(self::MAE, 'maephotobooth')->assertOk()->assertJson(['ok' => true]);

        $submission = FormSubmission::query()->sole();
        $this->assertSame([
            'event_date' => '12 Jun 2027',
            'guest_count' => '150',
            'service_requested' => 'Mirror',
            'venue' => 'Naper Settlement',
        ], collect($this->contactFields($business, $this->contactOf($submission)))->sortKeys()->all());

        // The original submission keeps every answer exactly as posted.
        $this->assertSame('Naper Settlement', $submission->values['venue']);
        $this->assertSame('150', $submission->values['guests']);
        $this->assertSame('Mirror', $submission->values['service']);
        $this->assertSame('https://booths.example.com/index.html', $submission->values['source_page']);
        $this->assertNotNull($submission->crm_opportunity_id);
    }

    public function test_a_new_site_form_maps_every_standard_answer_and_creates_the_missing_fields_once(): void
    {
        [$business] = $this->business();

        $this->lead(self::MAE)->assertOk();
        $this->lead(['name' => 'Grace Hopper', 'phone' => '+1 312 555 0177', 'event_type' => 'Corporate event'])->assertOk();

        $form = Form::query()->sole();
        $fields = collect($form->currentVersion()->fields)->keyBy('key');

        foreach (['event_date', 'event_type', 'guests', 'venue', 'city', 'booth_location', 'start_time', 'service', 'message'] as $key) {
            $this->assertNotEmpty($fields[$key]['custom_field_uid'] ?? null, $key.' is mapped');
        }
        foreach (['name', 'phone', 'email', 'source_page', 'other_answers'] as $key) {
            $this->assertEmpty($fields[$key]['custom_field_uid'] ?? null, $key.' is not a custom field');
        }

        // One definition per standard field, never duplicated by the second lead; no new version for an up-to-date form.
        $this->assertSame(1, (int) $form->current_version);
        $keys = CustomFieldDefinition::query()->where('business_id', $business->id)->pluck('key')->sort()->values()->all();
        $this->assertSame(['booth_location', 'event_city', 'event_date', 'event_type', 'guest_count', 'inquiry_message', 'service_requested', 'start_time', 'venue'], $keys);
    }

    public function test_an_existing_form_without_mappings_is_repaired_in_place_on_its_next_lead(): void
    {
        [$business, $location] = $this->business();
        [$form, $deployment] = $this->legacyForm($business, $location);

        $this->lead(self::MAE)->assertOk();

        $form->refresh();
        $this->assertSame(2, (int) $form->current_version, 'a new version of the SAME form');
        $this->assertSame(1, Form::query()->count());
        $this->assertSame((int) $form->id, (int) SiteLeadForm::query()->sole()->form_id);
        $this->assertSame((int) $deployment->id, (int) FormDeployment::query()->sole()->id);
        $this->assertSame((int) $deployment->id, (int) FormSubmission::query()->sole()->form_deployment_id);

        $fields = collect($form->currentVersion()->fields)->keyBy('key');
        $this->assertSame('Venue or city', $fields['venue']['label'], 'the owner-visible question is kept as it was');
        $this->assertNotEmpty($fields['venue']['custom_field_uid']);
        $this->assertArrayHasKey('event_type', $fields->all(), 'missing standard questions are appended');
        $this->assertFalse($fields['event_type']['required']);

        $contact = $this->contactOf(FormSubmission::query()->sole());
        $this->assertSame('12 Jun 2027', $this->contactFields($business, $contact)['event_date']);

        $this->lead(self::MAE)->assertOk();
        $this->assertSame(2, (int) $form->fresh()->current_version, 'repairing again writes nothing');
    }

    public function test_an_existing_contact_is_reused_and_owner_mappings_and_fields_are_kept(): void
    {
        [$business] = $this->business();
        $definitions = app(CustomFieldDefinitionManager::class);
        $eventDate = $definitions->create($business, 'Event Date', 'date');
        $booth = $definitions->create($business, 'Booth', 'select', ['Mirror', '360', 'DSLR Digital']);
        $guests = $definitions->create($business, 'Guests', 'number');

        $this->lead(self::MAE)->assertOk();
        $this->lead(array_merge(self::MAE, ['event_date' => '2027-08-01', 'guests' => '1,200', 'service' => '360']))->assertOk();

        $this->assertSame(1, Contacts::query()->where('business_id', $business->id)->count());
        $contact = $this->contactOf(FormSubmission::query()->latest('id')->first());
        $values = $this->contactFields($business, $contact);
        $this->assertSame('1 Aug 2027', $values[$eventDate->key], 'reused "Event Date" (date)');
        $this->assertSame('360', $values[$booth->key], 'reused select "Booth" by alias, choice matched by label');
        $this->assertSame('1200', $values[$guests->key], 'reused number "Guests" by alias, "1,200" converted');
        $this->assertSame(0, CustomFieldDefinition::query()->where('business_id', $business->id)->whereIn('key', ['event_date_2', 'guest_count', 'service_requested'])->count());

        // The owner re-points "Booth or service" to a field of their own: the repair leaves it alone.
        $mine = $definitions->create($business, 'Package wanted', 'text');
        $form = Form::query()->sole();
        $fields = collect($form->currentVersion()->fields)->map(fn ($f) => $f['key'] === 'service' ? array_merge($f, ['custom_field_uid' => $mine->uid]) : $f)->all();
        app(FormManager::class)->update($business, $form, ['name' => $form->name, 'create_opportunity' => true, 'fields' => $fields]);
        $version = (int) $form->fresh()->current_version;

        $this->lead(array_merge(self::MAE, ['service' => 'Sky 360']))->assertOk();
        $this->assertSame($version, (int) $form->fresh()->current_version);
        $this->assertSame('Sky 360', $this->contactFields($business, $contact)[$mine->key]);
    }

    public function test_a_partial_inquiry_saves_only_what_was_given(): void
    {
        [$business] = $this->business();

        $this->lead(['name' => 'Ada Lovelace', 'phone' => '+1 (312) 555-0144'])->assertOk();

        $this->assertSame([], $this->contactFields($business, $this->contactOf(FormSubmission::query()->sole())));
        $this->assertSame(0, CustomFieldValue::query()->count());
    }

    public function test_conversions_and_values_a_field_cannot_hold_are_kept_on_the_submission(): void
    {
        [$business] = $this->business();
        app(CustomFieldDefinitionManager::class)->create($business, 'Guest count', 'number');

        $this->lead(array_merge(self::MAE, [
            'event_date' => '6/12/2027',
            'guests' => 'about 150',
            'how_did_you_hear' => 'Instagram',
            'event_type' => 'Wedding',
        ]))->assertOk();

        $submission = FormSubmission::query()->sole();
        $values = $this->contactFields($business, $this->contactOf($submission));
        $this->assertSame('12 Jun 2027', $values['event_date'], 'a typed US date is converted');
        $this->assertSame('Wedding', $values['event_type']);
        $this->assertArrayNotHasKey('guest_count', $values, 'a number field never receives "about 150"');
        $this->assertSame('about 150', $submission->values['guests'], '...but the answer is kept');
        $this->assertSame('How did you hear: Instagram', $submission->values['other_answers'], 'an unknown field is never dropped');

        // A date nobody can convert is not guessed: it is kept, labelled, and the lead still goes through.
        $this->lead(array_merge(self::MAE, ['event_date' => 'next spring', 'phone' => '+1 312 555 0101']))->assertOk();
        $second = FormSubmission::query()->latest('id')->first();
        $this->assertNull($second->values['event_date'] ?? null);
        $this->assertStringContainsString('Event date: next spring', $second->values['other_answers']);
    }

    public function test_service_and_event_type_and_venue_and_booth_location_stay_separate(): void
    {
        [$business] = $this->business();

        $this->lead(array_merge(self::MAE, ['event_type' => 'Wedding', 'service' => 'Mirror', 'venue' => 'Example Hotel', 'booth_location' => 'Ballroom foyer', 'city' => 'Chicago', 'start_time' => '6:00 PM']))->assertOk();

        $values = $this->contactFields($business, $this->contactOf(FormSubmission::query()->sole()));
        $this->assertSame('Wedding', $values['event_type']);
        $this->assertSame('Mirror', $values['service_requested']);
        $this->assertSame('Example Hotel', $values['venue']);
        $this->assertSame('Ballroom foyer', $values['booth_location']);
        $this->assertSame('Chicago', $values['event_city']);
        $this->assertSame('6:00 PM', $values['start_time']);
    }

    public function test_a_site_alias_files_an_event_type_posted_as_service_under_event_type(): void
    {
        [$business] = $this->business(entry: ['field_aliases' => ['service' => 'event_type']]);

        $this->lead(['name' => 'Ada Lovelace', 'phone' => '+1 (312) 555-0144', 'service' => 'Birthday'])->assertOk();

        $submission = FormSubmission::query()->sole();
        $this->assertSame('Birthday', $submission->values['event_type']);
        $this->assertNull($submission->values['service'] ?? null);
        $values = $this->contactFields($business, $this->contactOf($submission));
        $this->assertSame(['event_type' => 'Birthday'], $values);

        // The rebuilt page posts both names: then `service` is the booth, as it says.
        $this->lead(['name' => 'Ada Lovelace', 'phone' => '+1 (312) 555-0144', 'event_type' => 'Wedding', 'service' => 'Roamer booth'])->assertOk();
        $latest = FormSubmission::query()->latest('id')->first();
        $this->assertSame(['Wedding', 'Roamer booth'], [$latest->values['event_type'], $latest->values['service']]);
        $this->assertNull($latest->values['other_answers'] ?? null);
    }

    public function test_a_repeat_inquiry_for_a_different_event_updates_the_contact_and_keeps_both_submissions(): void
    {
        [$business] = $this->business();

        $this->lead(self::MAE)->assertOk();
        $this->lead(array_merge(self::MAE, ['event_date' => '2027-12-31', 'venue' => 'Rooftop Bar', 'guests' => '80']))->assertOk();

        $this->assertSame(1, Contacts::query()->count());
        $contact = $this->contactOf(FormSubmission::query()->latest('id')->first());
        $values = $this->contactFields($business, $contact);
        $this->assertSame(['31 Dec 2027', 'Rooftop Bar', '80'], [$values['event_date'], $values['venue'], $values['guest_count']]);
        $this->assertSame(['2027-06-12', '2027-12-31'], FormSubmission::query()->orderBy('id')->get()->map(fn ($s) => $s->values['event_date'])->all());
    }

    public function test_each_business_gets_its_own_fields_and_contacts(): void
    {
        [$first] = $this->business('Harbor Lane Studios', '(415) 555-0199', 'harbor');
        [$second] = $this->business('Bayside Booths', '(212) 555-0100', 'bayside');

        $this->lead(self::MAE, 'harbor')->assertOk();
        $this->lead(array_merge(self::MAE, ['venue' => 'Pier 39']), 'bayside')->assertOk();

        foreach ([$first, $second] as $business) {
            $this->assertSame(9, CustomFieldDefinition::query()->where('business_id', $business->id)->count());
            $this->assertSame(1, Contacts::query()->where('business_id', $business->id)->count());
        }

        $mapped = collect(Form::query()->where('business_id', $first->id)->sole()->currentVersion()->fields)->pluck('custom_field_uid')->filter();
        $this->assertSame($mapped->count(), CustomFieldDefinition::query()->where('business_id', $first->id)->whereIn('uid', $mapped)->count(), 'a form only maps its own business\'s fields');

        $secondContact = Contacts::query()->where('business_id', $second->id)->sole();
        $this->assertSame('Pier 39', $this->contactFields($second, $secondContact)['venue']);
        $this->assertSame('Naper Settlement', $this->contactFields($first, Contacts::query()->where('business_id', $first->id)->sole())['venue']);
    }

    public function test_an_archived_or_incompatible_field_is_left_alone_and_never_duplicated(): void
    {
        [$business] = $this->business();
        $definitions = app(CustomFieldDefinitionManager::class);
        $venue = $definitions->create($business, 'Venue', 'text');
        $definitions->archive($business, $venue);
        $definitions->create($business, 'Event date', 'text');

        $this->lead(self::MAE)->assertOk();

        $this->assertSame(1, CustomFieldDefinition::query()->where('business_id', $business->id)->where('label', 'Venue')->count());
        $this->assertSame(1, CustomFieldDefinition::query()->where('business_id', $business->id)->where('label', 'Event date')->count());
        $fields = collect(Form::query()->sole()->currentVersion()->fields)->keyBy('key');
        $this->assertEmpty($fields['venue']['custom_field_uid'] ?? null);
        $this->assertEmpty($fields['event_date']['custom_field_uid'] ?? null);

        $submission = FormSubmission::query()->sole();
        $this->assertSame('Naper Settlement', $submission->values['venue']);
        $this->assertSame('2027-06-12', $submission->values['event_date']);
    }

    public function test_a_required_question_the_page_does_not_show_falls_back_to_email_even_if_it_is_standard(): void
    {
        [$business] = $this->business();
        $this->lead(self::MAE)->assertOk();

        // The owner makes "Event city" required; Mae's page has no such field.
        $form = Form::query()->sole();
        $fields = collect($form->currentVersion()->fields)->map(fn ($f) => $f['key'] === 'city' ? array_merge($f, ['required' => true]) : $f)->all();
        app(FormManager::class)->update($business, $form, ['name' => $form->name, 'create_opportunity' => true, 'fields' => $fields]);

        $this->lead(self::MAE)->assertStatus(503)->assertJson(['ok' => false])->assertJsonMissingPath('errors');

        // A page that shows the field gets the error to show its visitor.
        $this->lead(array_merge(self::MAE, ['city' => '']))->assertStatus(422)->assertJsonValidationErrors('city', 'errors');
        $this->assertSame(1, FormSubmission::query()->count());
    }

    public function test_the_automatic_repair_never_overwrites_an_owner_edit_made_meanwhile(): void
    {
        [$business, $location] = $this->business();
        [$form] = $this->legacyForm($business, $location);
        $stale = Form::query()->findOrFail($form->id); // what a lead's request read before the owner saved

        // The owner renames a question and adds their own, after that read.
        $fields = collect($form->currentVersion()->fields)->map(fn ($f) => $f['key'] === 'venue' ? array_merge($f, ['label' => 'Where is the party?']) : $f)
            ->push(['key' => 'budget', 'label' => 'Budget', 'type' => 'text', 'required' => false])->all();
        app(FormManager::class)->update($business, $form, ['name' => $form->name, 'create_opportunity' => true, 'fields' => $fields]);

        $result = app(\App\Library\SiteLeads\SiteLeadFormRepairer::class)->apply($business, $stale);

        $this->assertTrue($result['version_written']);
        $current = collect($form->fresh()->currentVersion()->fields)->keyBy('key');
        $this->assertSame(3, (int) $form->fresh()->current_version, 'written on top of the owner\'s version 2');
        $this->assertSame('Where is the party?', $current['venue']['label']);
        $this->assertArrayHasKey('budget', $current->all());
        $this->assertNotEmpty($current['venue']['custom_field_uid']);
    }

    public function test_a_lead_falls_back_to_email_when_a_failed_repair_leaves_the_form_unable_to_keep_its_answers(): void
    {
        [$business, $location] = $this->business();
        [$form] = $this->legacyForm($business, $location);
        // The owner filled the first page to its limit, so the automatic repair cannot add the missing questions.
        $fields = self::LEGACY_FIELDS;
        for ($i = count($fields); $i < \App\Library\Forms\FormDefinitionNormalizer::MAX_FIELDS_PER_PAGE; $i++) {
            $fields[] = ['key' => 'owner_q'.$i, 'label' => 'Owner question '.$i, 'type' => 'text', 'required' => false];
        }
        app(FormManager::class)->update($business, $form, ['name' => $form->name, 'create_opportunity' => true, 'fields' => $fields]);
        $form = $form->fresh();
        $version = (int) $form->current_version;

        // The old version has no "event_type" question: acknowledging this lead would silently drop that answer.
        $this->lead(array_merge(self::MAE, ['event_type' => 'Wedding']))->assertStatus(503)->assertJson(['ok' => false]);
        $this->assertSame(0, FormSubmission::query()->count());
        $this->assertSame($version, (int) $form->fresh()->current_version, 'the repair could not be made');

        // A lead the old version can keep in full is still recorded.
        $this->lead(self::MAE)->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('Naper Settlement', FormSubmission::query()->sole()->values['venue']);
    }

    public function test_every_registered_site_form_posts_only_names_that_have_a_destination(): void
    {
        $registry = json_decode((string) file_get_contents(base_path('sites/site-leads.json')), true);
        $this->assertSame(SiteLeadFieldCatalog::keys(), $registry['standard_fields'], 'the registry list sites check against is the catalog');

        foreach ($registry['sites'] as $key => $entry) {
            if (($entry['leads'] ?? true) === false) {
                continue; // hosting only: no form (SiteLeadRegistryFilesTest checks it posts nothing)
            }

            $pages = glob(base_path('sites/'.$key.'/site').'/{,*/,*/*/}index.html', GLOB_BRACE) ?: [];
            $this->assertNotEmpty($pages, $key.' is built');
            $forms = 0;

            foreach ($pages as $page) {
                $dom = new \DOMDocument;
                @$dom->loadHTML((string) file_get_contents($page));

                foreach ((new \DOMXPath($dom))->query('//form[@data-quote]') as $form) {
                    $forms++;
                    $names = [];
                    foreach ((new \DOMXPath($dom))->query('.//*[@name]', $form) as $input) {
                        $names[] = $input->getAttribute('name');
                    }

                    $this->assertSame([], array_values(array_diff($names, SiteLeadFieldCatalog::keys(), ['website'])), $key.': '.$page.' posts a name with no destination');
                    $this->assertContains('phone', $names, $key);
                    $this->assertSame(count($names), count(array_unique($names)), $key.': a name is posted twice');
                }
            }

            $this->assertGreaterThan(0, $forms, $key.' has a quote form');
        }
    }
}
