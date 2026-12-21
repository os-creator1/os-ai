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
