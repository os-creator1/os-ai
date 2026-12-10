<?php

namespace Tests\Feature\SiteLeads;

use App\Library\Forms\FormManager;
use App\Library\SiteLeads\SiteLeadBusinessResolver;
use App\Library\SiteLeads\SiteLeadFormProvisioner;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\Contacts;
use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\SiteLeadForm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Forms\Concerns\CreatesFormsFixtures;
use Tests\TestCase;

/**
 * POST /site-leads/{key}: a registered static site's quote form files its lead into the right MotionGrove business,
 * through that business's auto-created "Website quote request" form, and nowhere else.
 */
class SiteLeadIntakeTest extends TestCase
{
    use CreatesFormsFixtures;
    use RefreshDatabase;

    private const ORIGIN = 'https://booths.example.com';

    private function register(string $key, array $entry): void
    {
        config(['site_leads.sites.'.$key => array_merge([
            'business_name' => 'Harbor Lane Studios',
            'phone' => '+14155550199',
            'business_uid' => null,
            'origins' => [self::ORIGIN, 'https://preview.example.org'],
        ], $entry)]);
    }

    /**
     * @return array{0: Business, 1: BusinessLocation}
     */
    private function business(string $name = 'Harbor Lane Studios', string $phone = '(415) 555-0199'): array
    {
        [, $business] = $this->formsTenant(name: $name);
        $business->forceFill(['phone' => $phone])->save();
        $location = $this->formsLocation($business);
        $this->formsPipeline($business);

        return [$business->fresh(), $location];
    }

    private function lead(string $key = 'harbor', array $overrides = [], ?string $origin = self::ORIGIN)
    {
        $headers = $origin === null ? [] : ['Origin' => $origin];

        return $this->withHeaders($headers)->post('/site-leads/'.$key, array_merge([
            'name' => 'Ada Lovelace',
            'phone' => '+1 (312) 555-0144',
            'email' => 'ada@example.test',
            'event_date' => '2027-06-12',
            'venue' => 'Naper Settlement',
            'guests' => '120',
            'service' => 'Mirror',
            'message' => 'Wedding reception, 6-10pm.',
            'source_page' => 'https://booths.example.com/locations/naperville-il/index.html',
        ], $overrides));
    }

    public function test_first_lead_creates_the_form_and_files_a_contact_and_opportunity_in_the_business(): void
    {
        [$business, $location] = $this->business();
        $this->register('harbor', []);

        $this->lead()->assertOk()->assertJson(['ok' => true])
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN);

        $form = Form::query()->where('business_id', $business->id)->sole();
        $this->assertSame('Website quote request (harbor)', $form->name);
        $this->assertTrue($form->isActive());

        $submission = FormSubmission::query()->sole();
        $this->assertSame((int) $business->id, (int) $submission->business_id);
        $this->assertSame((int) $location->id, (int) $submission->business_location_id);
        $this->assertNotNull($submission->contact_id);
        $this->assertNotNull($submission->crm_opportunity_id);
        $this->assertSame('Naper Settlement', $submission->values['venue']);
        $this->assertSame('Ada', Contacts::query()->findOrFail($submission->contact_id)->getValueByTag('FIRST_NAME'));

        $this->assertSame((int) $form->id, SiteLeadForm::query()->where('site_key', 'harbor')->sole()->form_id);
    }

    public function test_later_leads_reuse_the_same_form(): void
    {
        $this->business();
        $this->register('harbor', []);

        $this->lead()->assertOk();
        $this->lead('harbor', ['phone' => '+1 312 555 0177', 'name' => 'Grace Hopper'], 'https://preview.example.org')->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'https://preview.example.org');

        $this->assertSame(1, Form::query()->count());
        $this->assertSame(2, FormSubmission::query()->count());
        $this->assertSame(1, SiteLeadForm::query()->count());
    }

    public function test_unknown_site_and_foreign_or_missing_origin_are_refused_before_anything_is_written(): void
    {
        $this->business();
        $this->register('harbor', []);

        $this->lead('nobody')->assertNotFound();
        $this->lead('harbor', [], 'https://evil.example.net')->assertForbidden()->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->lead('harbor', [], null)->assertForbidden();

        $this->assertSame(0, Form::query()->count());
        $this->assertSame(0, FormSubmission::query()->count());
    }

    public function test_a_filled_honeypot_looks_like_success_and_stores_nothing(): void
    {
        $this->business();
        $this->register('harbor', []);

        $this->lead('harbor', ['website' => 'http://spam.example'])->assertOk()->assertJson(['ok' => true]);

        $this->assertSame(0, Form::query()->count());
        $this->assertSame(0, FormSubmission::query()->count());
    }

    public function test_a_missing_phone_is_a_validation_error_the_page_can_show(): void
    {
        $this->business();
        $this->register('harbor', []);

        $this->lead('harbor', ['phone' => ''])->assertStatus(422)->assertJsonValidationErrors('phone', 'errors')
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN);

        $this->assertSame(0, FormSubmission::query()->count());
    }

    public function test_the_business_is_found_by_uid_when_the_registry_names_one(): void
    {
        [$first] = $this->business('Harbor Lane Studios', '(415) 555-0199');
        [$second, $secondLocation] = $this->business('Bayside Booths', '(212) 555-0100');
        $this->register('bayside', ['business_uid' => $second->uid, 'phone' => '+14155550199']);

        $this->lead('bayside')->assertOk();

        $submission = FormSubmission::query()->sole();
        $this->assertSame((int) $second->id, (int) $submission->business_id);
        $this->assertSame((int) $secondLocation->id, (int) $submission->business_location_id);
        $this->assertSame(0, Form::query()->where('business_id', $first->id)->count());
    }

    public function test_a_malformed_explicit_uid_is_refused_instead_of_falling_back_to_the_phone(): void
    {
        $this->business('Harbor Lane Studios', '(415) 555-0199');
        $this->register('harbor', ['business_uid' => 'not a uid!', 'phone' => '+14155550199']);

        $this->lead()->assertNotFound();
        $this->assertSame(0, FormSubmission::query()->count());
    }

    public function test_a_phone_shared_by_two_businesses_is_refused_unless_the_name_settles_it(): void
    {
        $this->business('Harbor Lane Studios', '+1 415 555 0199');
        [$other] = $this->business('Harbor Lane Events', '415.555.0199');

        $this->register('harbor', ['business_name' => 'Somebody Else']);
        $this->lead()->assertStatus(503)->assertJson(['ok' => false]);
        $this->assertSame(0, FormSubmission::query()->count());

        $this->register('harbor', ['business_name' => 'harbor lane events']);
        $this->lead()->assertOk();
        $this->assertSame((int) $other->id, (int) FormSubmission::query()->sole()->business_id);
    }

    public function test_no_matching_business_is_refused_so_the_page_falls_back_to_email(): void
    {
        $this->business('Harbor Lane Studios', '(415) 555-0199');
        $this->register('harbor', ['phone' => '+17735550123']);

        $this->lead()->assertStatus(503)->assertHeader('Access-Control-Allow-Origin', self::ORIGIN);
        $this->assertSame(0, Form::query()->count());
    }

    public function test_an_owner_who_switches_the_form_off_is_respected(): void
    {
        [$business] = $this->business();
        $this->register('harbor', []);
        $this->lead()->assertOk();

        app(FormManager::class)->deactivate($business, Form::query()->sole());

        $this->lead()->assertStatus(503);
        $this->assertSame(1, Form::query()->count());
        $this->assertSame(1, FormSubmission::query()->count());
    }

    public function test_a_link_switched_off_at_the_resolved_location_is_respected_even_if_another_location_is_on(): void
    {
        [$business, $downtown] = $this->business();
        $uptown = $this->formsLocation($business, 'Uptown');
        $this->register('harbor', []);
        $this->lead()->assertOk();

        $form = Form::query()->sole();
        $manager = app(FormManager::class);
        $manager->setDeployment($business, $form, $uptown, true);
        $manager->setDeployment($business, $form, $downtown, false);

        $this->lead()->assertStatus(503);
        $this->assertSame(1, FormSubmission::query()->count());
    }

    public function test_a_new_primary_location_gets_its_own_link_and_receives_the_lead(): void
    {
        [$business, $downtown] = $this->business();
        $this->register('harbor', []);
        $this->lead()->assertOk();

        $uptown = $this->formsLocation($business, 'Uptown');
        $uptown->forceFill(['is_primary' => true])->save();

        $this->lead()->assertOk();
        $this->assertSame(1, Form::query()->count());
        $this->assertSame([$downtown->id, $uptown->id], FormSubmission::query()->orderBy('id')->pluck('business_location_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_an_owner_added_required_question_falls_back_to_email_instead_of_a_field_error(): void
    {
        [$business] = $this->business();
        $this->register('harbor', []);
        $this->lead()->assertOk();

        $form = Form::query()->sole();
        app(FormManager::class)->update($business, $form, [
            'name' => $form->name,
            'create_opportunity' => true,
            'fields' => array_merge(SiteLeadFormProvisioner::FIELDS, [
                ['key' => 'budget', 'label' => 'Budget', 'type' => 'text', 'required' => true],
            ]),
        ]);

        $this->lead()->assertStatus(503)->assertJson(['ok' => false])->assertJsonMissingPath('errors');
        $this->assertSame(1, FormSubmission::query()->count());
    }

    public function test_phone_comparison_ignores_formatting_and_a_one_sided_country_code(): void
    {
        $this->assertTrue(SiteLeadBusinessResolver::samePhone('16302334716', '(630) 233-4716'));
        $this->assertTrue(SiteLeadBusinessResolver::samePhone('6302334716', '+1 630 233 4716'));
        $this->assertFalse(SiteLeadBusinessResolver::samePhone('16302334716', '(630) 233-4717'));
        $this->assertFalse(SiteLeadBusinessResolver::samePhone('16302334716', '233-4716'));
    }
}
