<?php

namespace Tests\Feature\SiteLeads;

use App\Enums\Business\BusinessStatus;
use App\Enums\Entitlement\PlatformFeature;
use App\Models\Business;
use App\Models\Contacts;
use App\Models\FormSubmission;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Forms\Concerns\CreatesFormsFixtures;
use Tests\TestCase;

/**
 * php artisan site-leads:check — read only. It reports, per registered site, whether a lead posted now would reach
 * its business, why not, and which businesses might be the right one to pin; it never picks one and never writes.
 */
class SiteLeadsCheckCommandTest extends TestCase
{
    use CreatesFormsFixtures;
    use RefreshDatabase;

    private const ORIGIN = 'https://booths.example.com';

    private const LEAD = ['name' => 'Ada Lovelace', 'phone' => '+1 (312) 555-0144', 'email' => 'ada@example.test', 'event_date' => '2027-06-12'];

    /** An active business with Forms access, a location and a pipeline: a lead to it is accepted. */
    private function liveBusiness(string $name, string $phone): Business
    {
        [, $business] = $this->formsTenant(name: $name);
        $business->forceFill(['phone' => $phone])->save();
        $this->formsLocation($business);
        $this->formsPipeline($business);

        return $business->fresh();
    }

    private function register(string $key, array $entry): void
    {
        config(['site_leads.sites.'.$key => $entry + ['origins' => [self::ORIGIN]]]);
    }

    /** @return list<string> every SQL statement that writes, while $run runs */
    private function writesDuring(callable $run): array
    {
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });
        $run();

        return $writes;
    }

    public function test_a_site_whose_phone_no_active_business_has_is_broken_and_lists_the_businesses_to_confirm(): void
    {
        // The client's business exists, but as a draft; another business has a similar name. Neither is picked.
        $draft = $this->liveBusiness('Lumina Aura Events', '(720) 917-8741');
        $draft->forceFill(['status' => BusinessStatus::Draft])->save();
        $similar = $this->liveBusiness('Lumina Aura Events Denver', '(303) 555-0100');
        $this->register('lumina', ['business_name' => 'Lumina Aura Events', 'phone' => '+17209178741']);

        $writes = $this->writesDuring(fn () => $this->artisan('site-leads:check', ['--site' => 'lumina'])
            ->expectsOutputToContain('READ ONLY')
            ->expectsOutputToContain('BROKEN: no active business has the registry phone.')
            ->expectsOutputToContain('uid '.$draft->uid.' | "Lumina Aura Events" | status draft | phone (720) 917-8741')
            ->expectsOutputToContain('uid '.$similar->uid.' | "Lumina Aura Events Denver" | status active')
            ->expectsOutputToContain('1 site(s) cannot deliver leads: lumina.')
            ->assertFailed());

        $this->assertSame([], $writes, 'the check writes nothing');
        $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/lumina', self::LEAD)->assertStatus(503);
    }

    public function test_search_finds_a_business_registered_under_another_name(): void
    {
        $elite = $this->liveBusiness('Your Elite Dj and Events', '(909) 555-0123');
        $this->register('daniel', ['business_name' => 'Weddings and Events by Daniel', 'phone' => '+19099292017']);

        $this->artisan('site-leads:check', ['--site' => 'daniel', '--search' => 'elite'])
            ->expectsOutputToContain('BROKEN: no active business has the registry phone.')
            ->expectsOutputToContain('uid '.$elite->uid.' | "Your Elite Dj and Events" | status active | phone (909) 555-0123 | has an active location')
            ->assertFailed();
    }

    public function test_a_site_found_by_phone_works_but_asks_for_its_uid_to_be_pinned(): void
    {
        $business = $this->liveBusiness('Mae Photo Booths LLC', '(630) 233-4716');
        $this->register('mae', ['business_name' => 'Mae Photo Booths LLC', 'phone' => '+16302334716']);

        $this->artisan('site-leads:check', ['--site' => 'mae'])
            ->expectsOutputToContain('Business "Mae Photo Booths LLC" (uid '.$business->uid.'), found by phone +16302334716')
            ->expectsOutputToContain('OK, but not pinned')
            ->expectsOutputToContain('"business_uid": "'.$business->uid.'"')
            ->expectsOutputToContain('Every lead site reaches a business.')
            ->assertSuccessful();
    }

    public function test_a_pinned_site_is_ok_and_a_pin_to_a_missing_business_is_broken(): void
    {
        $business = $this->liveBusiness('Mae Photo Booths LLC', '(630) 233-4716');
        $this->register('mae', ['business_uid' => $business->uid]);
        $this->register('stale', ['business_uid' => 'abcdef1234567']);

        $this->artisan('site-leads:check', ['--site' => 'mae'])->expectsOutputToContain('OK: leads reach this business.')->assertSuccessful();
        $this->artisan('site-leads:check', ['--site' => 'stale'])
            ->expectsOutputToContain('BROKEN: the pinned business_uid abcdef1234567 is not an active business.')
            ->assertFailed();
    }

    public function test_a_business_without_forms_access_is_broken(): void
    {
        $business = $this->liveBusiness('Mae Photo Booths LLC', '(630) 233-4716');
        $this->denyFeature(Workspace::query()->findOrFail($business->workspace_id), PlatformFeature::Forms);
        $this->register('mae', ['business_uid' => $business->uid]);

        $this->artisan('site-leads:check', ['--site' => 'mae'])
            ->expectsOutputToContain('BROKEN: the business has no Forms access on its plan.')
            ->assertFailed();
    }

    public function test_a_site_form_or_link_the_owner_switched_off_is_broken(): void
    {
        $business = $this->liveBusiness('Mae Photo Booths LLC', '(630) 233-4716');
        $this->register('mae', ['business_uid' => $business->uid]);
        $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/mae', self::LEAD)->assertOk();
        $form = \App\Models\Form::query()->sole();
        $forms = app(\App\Library\Forms\FormManager::class);

        $forms->deactivate($business, $form);
        $this->artisan('site-leads:check', ['--site' => 'mae'])
            ->expectsOutputToContain('BROKEN: the site\'s form "'.$form->name.'" (#'.$form->id.') is switched off.')
            ->assertFailed();
        $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/mae', self::LEAD)->assertStatus(503);

        $form = $forms->activate($business, $form->fresh());
        $forms->setDeployment($business, $form, \App\Models\BusinessLocation::query()->where('business_id', $business->id)->sole(), false);
        $this->artisan('site-leads:check', ['--site' => 'mae'])
            ->expectsOutputToContain('is switched off at location "Downtown".')
            ->assertFailed();
        $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/mae', self::LEAD)->assertStatus(503);
    }

    public function test_a_required_question_the_sites_page_does_not_ask_is_broken(): void
    {
        // The real built Mae page decides what can be answered.
        $business = $this->liveBusiness('Mae Photo Booths LLC', '(630) 233-4716');
        $this->register('maephotobooth', ['business_uid' => $business->uid]);
        $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/maephotobooth', self::LEAD)->assertOk();
        $this->artisan('site-leads:check', ['--site' => 'maephotobooth'])->expectsOutputToContain('OK: leads reach this business.')->assertSuccessful();

        $form = \App\Models\Form::query()->sole();
        app(\App\Library\Forms\FormManager::class)->update($business, $form, ['name' => $form->name, 'create_opportunity' => true,
            'fields' => array_merge($form->currentVersion()->fields, [['key' => 'budget', 'label' => 'Budget', 'type' => 'text', 'required' => true]])]);

        $this->artisan('site-leads:check', ['--site' => 'maephotobooth'])
            ->expectsOutputToContain('requires "Budget", which the website\'s page does not ask.')
            ->assertFailed();
        $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/maephotobooth', self::LEAD)->assertStatus(503);
    }

    public function test_a_form_whose_first_page_is_too_full_to_repair_is_broken(): void
    {
        // A form made before the standard questions existed, whose first page the owner then filled to the limit.
        $business = $this->liveBusiness('Mae Photo Booths LLC', '(630) 233-4716');
        $location = \App\Models\BusinessLocation::query()->where('business_id', $business->id)->sole();
        $this->register('maephotobooth', ['business_uid' => $business->uid]);
        $fields = [['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'contact_name' => true], ['key' => 'phone', 'label' => 'Phone', 'type' => 'phone', 'required' => true]];
        for ($i = 2; $i < \App\Library\Forms\FormDefinitionNormalizer::MAX_FIELDS_PER_PAGE; $i++) {
            $fields[] = ['key' => 'owner_q'.$i, 'label' => 'Owner question '.$i, 'type' => 'text', 'required' => false];
        }
        $forms = app(\App\Library\Forms\FormManager::class);
        $form = $forms->activate($business, $forms->create($business, ['name' => 'Website quote request (maephotobooth)', 'create_opportunity' => true, 'fields' => $fields]));
        $forms->setDeployment($business, $form, $location, true, \App\Enums\Forms\FormDeploymentSource::DirectLink);
        \App\Models\SiteLeadForm::query()->create(['site_key' => 'maephotobooth', 'business_id' => $business->id, 'form_id' => $form->id]);

        $this->artisan('site-leads:check', ['--site' => 'maephotobooth'])
            ->expectsOutputToContain('the repair that adds them is refused ("A page can have at most '.\App\Library\Forms\FormDefinitionNormalizer::MAX_FIELDS_PER_PAGE.' questions.")')
            ->assertFailed();
        $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/maephotobooth', array_merge(self::LEAD, ['event_type' => 'Wedding']))->assertStatus(503);
    }

    public function test_a_form_whose_repair_breaks_another_form_rule_is_broken(): void
    {
        // The owner replaced the standard Phone question with an optional one under another key. The page has room,
        // but the repair's added `phone` question would make a second phone question, which forms refuse.
        $business = $this->liveBusiness('Mae Photo Booths LLC', '(630) 233-4716');
        $location = \App\Models\BusinessLocation::query()->where('business_id', $business->id)->sole();
        $this->register('maephotobooth', ['business_uid' => $business->uid]);
        $fields = [['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'contact_name' => true], ['key' => 'mobile', 'label' => 'Mobile', 'type' => 'phone', 'required' => false]];
        $forms = app(\App\Library\Forms\FormManager::class);
        $form = $forms->activate($business, $forms->create($business, ['name' => 'Website quote request (maephotobooth)', 'create_opportunity' => true, 'fields' => $fields]));
        $forms->setDeployment($business, $form, $location, true, \App\Enums\Forms\FormDeploymentSource::DirectLink);
        \App\Models\SiteLeadForm::query()->create(['site_key' => 'maephotobooth', 'business_id' => $business->id, 'form_id' => $form->id]);

        $writes = $this->writesDuring(fn () => $this->artisan('site-leads:check', ['--site' => 'maephotobooth'])
            ->expectsOutputToContain('the repair that adds them is refused ("A form can have only one phone number question.")')
            ->assertFailed());

        $this->assertSame([], $writes, 'the check validates the repair without writing it');
        $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/maephotobooth', self::LEAD)->assertStatus(503);
    }

    public function test_headings_do_not_count_against_the_page_limit_when_the_repair_fits(): void
    {
        // 13 questions and a heading: adding the 12 missing standard questions makes 25 questions, which fits.
        $business = $this->liveBusiness('Mae Photo Booths LLC', '(630) 233-4716');
        $location = \App\Models\BusinessLocation::query()->where('business_id', $business->id)->sole();
        $this->register('maephotobooth', ['business_uid' => $business->uid]);
        $fields = [['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'contact_name' => true], ['key' => 'phone', 'label' => 'Phone', 'type' => 'phone', 'required' => true],
            ['key' => 'intro_heading', 'label' => 'About your event', 'type' => 'heading']];
        for ($i = 0; $i < 11; $i++) {
            $fields[] = ['key' => 'owner_q'.$i, 'label' => 'Owner question '.$i, 'type' => 'text', 'required' => false];
        }
        $forms = app(\App\Library\Forms\FormManager::class);
        $form = $forms->activate($business, $forms->create($business, ['name' => 'Website quote request (maephotobooth)', 'create_opportunity' => true, 'fields' => $fields]));
        $forms->setDeployment($business, $form, $location, true, \App\Enums\Forms\FormDeploymentSource::DirectLink);
        \App\Models\SiteLeadForm::query()->create(['site_key' => 'maephotobooth', 'business_id' => $business->id, 'form_id' => $form->id]);

        $this->artisan('site-leads:check', ['--site' => 'maephotobooth'])->expectsOutputToContain('OK: leads reach this business.')->assertSuccessful();
        $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/maephotobooth', array_merge(self::LEAD, ['event_type' => 'Wedding']))->assertOk();
    }

    public function test_an_alias_does_not_hide_a_question_the_page_posts_under_its_own_name(): void
    {
        // Big Bang's page posts both `service` and `event_type`; its legacy alias service → event_type applies only to
        // the old page. A required Service question is answerable.
        $business = $this->liveBusiness('Big Bang Fotos', '(404) 918-1205');
        $this->register('bigbangfotos', ['business_uid' => $business->uid, 'field_aliases' => ['service' => 'event_type']]);
        $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/bigbangfotos', array_merge(self::LEAD, ['service' => 'Mirror', 'event_type' => 'Wedding']))->assertOk();

        $form = \App\Models\Form::query()->sole();
        app(\App\Library\Forms\FormManager::class)->update($business, $form, ['name' => $form->name, 'create_opportunity' => true,
            'fields' => collect($form->currentVersion()->fields)->map(fn (array $f) => $f['key'] === 'service' ? array_merge($f, ['required' => true]) : $f)->all()]);

        $this->artisan('site-leads:check', ['--site' => 'bigbangfotos'])->expectsOutputToContain('OK: leads reach this business.')->assertSuccessful();
        $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/bigbangfotos', array_merge(self::LEAD, ['service' => 'Mirror', 'event_type' => 'Wedding']))->assertOk();
    }

    public function test_a_full_first_page_that_already_keeps_every_answer_the_page_posts_is_ok(): void
    {
        // Every answer Mae's page sends has a question (the honeypot is not an answer); only unused catalog questions
        // (city, booth location, start time, message, other answers) are missing, and the page is full.
        $business = $this->liveBusiness('Mae Photo Booths LLC', '(630) 233-4716');
        $location = \App\Models\BusinessLocation::query()->where('business_id', $business->id)->sole();
        $this->register('maephotobooth', ['business_uid' => $business->uid]);
        $fields = [['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'contact_name' => true], ['key' => 'phone', 'label' => 'Phone', 'type' => 'phone', 'required' => true]];
        foreach (['email' => 'email', 'event_date' => 'date', 'event_type' => 'text', 'guests' => 'text', 'service' => 'text', 'venue' => 'text', 'source_page' => 'text'] as $key => $type) {
            $fields[] = ['key' => $key, 'label' => ucfirst(str_replace('_', ' ', $key)), 'type' => $type, 'required' => false];
        }
        for ($i = count($fields); $i < \App\Library\Forms\FormDefinitionNormalizer::MAX_FIELDS_PER_PAGE; $i++) {
            $fields[] = ['key' => 'owner_q'.$i, 'label' => 'Owner question '.$i, 'type' => 'text', 'required' => false];
        }
        $forms = app(\App\Library\Forms\FormManager::class);
        $form = $forms->activate($business, $forms->create($business, ['name' => 'Website quote request (maephotobooth)', 'create_opportunity' => true, 'fields' => $fields]));
        $forms->setDeployment($business, $form, $location, true, \App\Enums\Forms\FormDeploymentSource::DirectLink);
        \App\Models\SiteLeadForm::query()->create(['site_key' => 'maephotobooth', 'business_id' => $business->id, 'form_id' => $form->id]);

        $this->artisan('site-leads:check', ['--site' => 'maephotobooth'])->expectsOutputToContain('OK: leads reach this business.')->assertSuccessful();
        $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/maephotobooth', array_merge(self::LEAD, ['event_type' => 'Wedding', 'venue' => 'Naper Settlement', 'website' => '']))->assertOk();
    }

    public function test_hosting_only_and_unusable_entries_are_told_apart(): void
    {
        $this->register('vilnius', ['leads' => false, 'hosts' => ['vilnius.example']]);
        $this->register('noform', ['business_name' => 'No Phone Yet']);

        $this->artisan('site-leads:check', ['--site' => 'vilnius'])
            ->expectsOutputToContain('OK (hosting only)')
            ->assertSuccessful();
        $this->artisan('site-leads:check', ['--site' => 'noform'])
            ->expectsOutputToContain('BROKEN: the registry entry is unusable: no business_uid and no phone')
            ->assertFailed();
        $this->artisan('site-leads:repair', ['--site' => 'vilnius'])
            ->expectsOutputToContain('hosting only ("leads": false): no lead form, nothing to repair.')
            ->assertSuccessful();
    }

    public function test_submissions_without_a_contact_are_explained(): void
    {
        $business = $this->liveBusiness('Big Bang Fotos', '(404) 918-1205');
        $this->register('bigbang', ['business_uid' => $business->uid]);
        $post = fn (array $lead) => $this->withHeaders(['Origin' => self::ORIGIN])->post('/site-leads/bigbang', $lead)->assertOk();

        // 1. A lead whose contact the owner later deleted.
        $post(self::LEAD);
        Contacts::query()->findOrFail(FormSubmission::query()->sole()->contact_id)->delete();

        // 2. Two contacts at the location already share a phone: the next lead from it cannot pick one.
        $post(array_merge(self::LEAD, ['phone' => '+1 (312) 555-0177']));
        Contacts::query()->where('phone', 'like', '%3125550177')->firstOrFail()->replicate(['uid'])->save();
        $post(array_merge(self::LEAD, ['phone' => '+1 (312) 555-0177', 'event_date' => '2027-07-01']));

        $this->artisan('site-leads:check', ['--site' => 'bigbang', '--details' => true])
            ->expectsOutputToContain('2 submission(s) without a contact')
            ->expectsOutputToContain('1 "created": a contact was linked, then deleted or merged away later.')
            ->expectsOutputToContain('1 "ambiguous": several contacts at the location share the phone')
            ->expectsOutputToContain('phone "13125550177"')
            ->assertSuccessful();
    }
}
