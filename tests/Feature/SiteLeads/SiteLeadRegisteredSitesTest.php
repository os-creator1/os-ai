<?php

namespace Tests\Feature\SiteLeads;

use App\Enums\Automation\Workflow\WorkflowTriggerType;
use App\Library\Automation\Workflow\Runtime\StaffAlertLeadFacts;
use App\Library\Crm\CrmPipelineService;
use App\Library\CustomFields\CustomFieldValueCodec;
use App\Library\CustomFields\CustomFieldValueService;
use App\Library\SiteLeads\SiteLeadFieldCatalog;
use App\Models\BusinessLocation;
use App\Models\Contacts;
use App\Models\FormSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Automations\Concerns\CreatesAutomationFixtures;
use Tests\Feature\Automations\Workflow\Runtime\Support\BuildsWorkflows;
use Tests\TestCase;

/**
 * EVERY site registered in sites/site-leads.json, end to end against the real backend (a disposable test business,
 * nothing external): its OWN built quote form (sites/<key>/site/index.html) is filled in field by field and posted to
 * POST /site-leads/<key>, and then
 *
 *   - every answer is on the submission, under its standard question;
 *   - every answer with a CRM destination is on the contact's custom field (created automatically);
 *   - a Contact and an Opportunity exist;
 *   - a "Notify your team" alert lists each answer once.
 *
 * A new site is covered by this test as soon as it is registered and built: no per-site test code.
 * (The browser check in each site's tools only proves the page posts; this proves what the backend does with it.)
 */
class SiteLeadRegisteredSitesTest extends TestCase
{
    use RefreshDatabase;
    use CreatesAutomationFixtures;
    use BuildsWorkflows;

    /** @return array<string, array{0: string}> */
    public static function registeredSites(): array
    {
        $registry = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/sites/site-leads.json'), true);

        // A hosting-only entry ("leads": false) has no lead form; SiteLeadRegistryFilesTest checks it posts nothing.
        return collect($registry['sites'] ?? [])->reject(fn (array $entry) => ($entry['leads'] ?? true) === false)
            ->keys()->mapWithKeys(fn (string $key) => [$key => [$key]])->all();
    }

    /**
     * The page's own quote form, filled in like a visitor would: every field it shows gets a plausible value.
     *
     * @return array<string, string> posted name => value
     */
    private function filledForm(string $key): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML((string) file_get_contents(base_path('sites/'.$key.'/site/index.html')));
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form[@data-quote]')->item(0);
        $this->assertNotNull($form, $key.': the home page has a quote form');

        $answers = [];

        foreach ($xpath->query('.//*[@name]', $form) as $field) {
            $name = $field->getAttribute('name');

            $answers[$name] = match (true) {
                $name === 'website' => '', // the honeypot stays empty, as for a person
                $name === 'name' => 'Test Visitor',
                $name === 'phone' => '+1 (312) 555-0144',
                $name === 'email' => 'visitor@example.test',
                $field->getAttribute('type') === 'date' => '2027-06-12',
                $name === 'guests' => '120',
                $field->nodeName === 'select' => $this->firstChoice($xpath, $field),
                $field->nodeName === 'textarea' => 'Test inquiry details for '.$key.'.',
                default => 'Sample '.str_replace('_', ' ', $name),
            };
        }

        $answers['source_page'] = 'https://motiongrovebooth.com/'.$key.'/index.html';

        return $answers;
    }

    private function firstChoice(\DOMXPath $xpath, \DOMElement $select): string
    {
        foreach ($xpath->query('.//option', $select) as $option) {
            $value = $option->hasAttribute('value') ? $option->getAttribute('value') : trim($option->textContent);

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    #[DataProvider('registeredSites')]
    public function test_the_sites_own_form_reaches_the_crm_and_the_staff_alert(string $key): void
    {
        $registry = json_decode((string) file_get_contents(base_path('sites/site-leads.json')), true);
        $entry = $registry['sites'][$key];

        [, $business, $workspace] = $this->entitledTenant();
        BusinessLocation::create(['business_id' => $business->id, 'name' => 'Main', 'service_mode' => 'storefront', 'country_code' => 'US']);
        app(CrmPipelineService::class)->setUpStandardPipeline($business);
        $origin = $entry['origins'][0];
        // The real entry (origins, field aliases), pointed at the disposable test business.
        config(['site_leads.sites.'.$key => array_merge($entry, ['business_uid' => $business->uid])]);

        $staff = User::findOrFail($this->createCustomer()->user_id);
        $this->addMember($workspace, $staff, \App\Enums\Workspace\WorkspaceMembershipRole::Staff);
        $this->publishWorkflow($business, [[
            'key' => (string) Str::uuid(),
            'type' => 'internal_notification',
            'config' => ['message' => 'New website inquiry', 'staff_alert' => ['recipients' => [(int) $staff->id], 'channels' => ['in_app']]],
        ], $this->endStep()], WorkflowTriggerType::FormSubmitted);

        $answers = $this->filledForm($key);
        $this->withHeaders(['Origin' => $origin])->post('/site-leads/'.$key, $answers)->assertOk()->assertJson(['ok' => true]);

        // 1. The submission keeps every answer, under its standard question.
        $submission = FormSubmission::query()->where('business_id', $business->id)->sole();
        $posted = collect($answers)->except('website')->filter(fn (string $v) => $v !== '');
        foreach ($posted as $name => $value) {
            $this->assertContains($name, SiteLeadFieldCatalog::keys(), $key.': "'.$name.'" is a standard name');
            // (the phone is stored as its digits)
            $expected = $name === 'phone' ? preg_replace('/\D/', '', $value) : $value;
            $this->assertSame($expected, $submission->values[$name] ?? null, $key.': "'.$name.'" is on the submission');
        }
        $this->assertNull($submission->values[SiteLeadFieldCatalog::OTHER_ANSWERS] ?? null, $key.': nothing fell through to Other answers');

        // 2. Contact and Opportunity; every answer with a CRM destination is on the contact.
        $this->assertNotNull($submission->crm_opportunity_id, $key.': an opportunity was created');
        $contact = Contacts::query()->where('business_id', $business->id)->sole();
        $saved = app(CustomFieldValueService::class)->valuesFor($business, $contact)
            ->mapWithKeys(fn (array $e) => [$e['definition']->label => CustomFieldValueCodec::display($e['definition'], $e['value'], $business)]);
        $expectedFields = 0;
        foreach (SiteLeadFieldCatalog::FIELDS as $field) {
            if (isset($field['crm']) && $posted->has($field['key'])) {
                $expectedFields++;
                $this->assertTrue($saved->has($field['crm']['label']), $key.': "'.$field['key'].'" is saved to the contact field "'.$field['crm']['label'].'"');
            }
        }
        $this->assertSame($expectedFields, $saved->count(), $key.': nothing else was written to the contact');
        $this->assertGreaterThan(0, $expectedFields, $key.': the form asks at least one inquiry detail');

        // 3. The staff alert lists the inquiry once each, with no raw merge tokens.
        $alert = (string) json_decode((string) DB::table('platform_database_notifications')->where('notifiable_id', $staff->id)->value('data'), true)['message'];
        $this->assertStringNotContainsString('{{', $alert);
        $this->assertSame(1, substr_count($alert, 'Name: Test Visitor'), $key);
        $this->assertSame(1, substr_count($alert, 'Phone: +13125550144'), $key);
        foreach (StaffAlertLeadFacts::EVENT as $label => $field) {
            if ($posted->has($field)) {
                $shown = $field === 'event_date' ? '12 Jun 2027' : $posted[$field];
                $this->assertSame(1, substr_count($alert, $label.': '.$shown), $key.': "'.$label.'" in the alert');
            }
        }
        if ($posted->has('message')) {
            $this->assertSame(1, substr_count($alert, "Additional message:\n".$posted['message']), $key);
        }
    }
}
