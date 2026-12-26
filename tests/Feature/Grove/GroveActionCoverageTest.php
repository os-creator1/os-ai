<?php

namespace Tests\Feature\Grove;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Models\BusinessDocument;
use App\Models\BusinessLocation;
use App\Models\CatalogItem;
use App\Models\Contacts;
use App\Models\CrmOpportunity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

/** Every write action is driven through preview and confirmation against the real domain service. */
class GroveActionCoverageTest extends TestCase
{
    use RefreshDatabase;
    use AssistantTestSupport;

    private $business;

    private $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAssistant();
        config(['grove.api_enabled' => true, 'grove.enabled_modules' => ['*']]);
        [$customer, $this->business, $this->workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Coverage Venue', 'Coverage Account');
        DB::table('businesses')->where('id', $this->business->id)->update(['currency_code' => 'USD']);
        $this->business->refresh();
        $this->authenticateAs($customer);
    }

    private function url(string $route, array $extra = []): string
    {
        return route('customer.workspaces.businesses.grove.' . $route, array_merge([$this->workspace->uid, $this->business->uid], $extra));
    }

    /** Prepare and confirm; the message carries the server's own words when something is refused. */
    private function run_(string $tool, array $args): array
    {
        $prepared = $this->postJson($this->url('actions.prepare'), ['tool' => $tool, 'args' => $args, 'client_request_id' => (string) Str::uuid()]);
        $this->assertSame(201, $prepared->status(), $tool . ' prepare: ' . $prepared->getContent());
        $action = $prepared->json('proposal');
        $done = $this->postJson($this->url('actions.confirm', [$action['uid']]), ['confirmation_token' => $action['confirmation_token']]);
        $this->assertSame('completed', $done->json('state'), $tool . ' confirm: ' . $done->getContent());

        return $done->json() + ['uid' => $action['uid']];
    }

    private function seedContact(string $phone = '3035550150', string $first = 'Mira'): void
    {
        $group = $this->contactGroup($this->business);
        $this->run_('create_contact', ['phone' => $phone, 'first_name' => $first, 'group' => $group->name]);
    }

    public function test_contact_actions(): void
    {
        $this->seedContact();
        $this->run_('add_contact_tag', ['contacts' => ['3035550150'], 'tag' => 'vip']);
        $this->run_('remove_contact_tag', ['contacts' => ['3035550150'], 'tag' => 'vip']);
        $this->run_('create_custom_field', ['label' => 'Wedding date', 'type' => 'date']);
        $this->run_('set_contact_field', ['contact' => '3035550150', 'field' => 'Wedding date', 'value' => '2027-05-01']);
        $this->run_('unsubscribe_contacts', ['contacts' => ['3035550150']]);

        $this->assertSame('unsubscribe', Contacts::query()->where('business_id', $this->business->id)->value('status'));
    }

    public function test_opportunity_actions(): void
    {
        $this->seedContact();
        $this->run_('create_pipeline', ['name' => 'Events']);
        $this->run_('create_opportunity', ['contact' => '3035550150', 'title' => 'Barn wedding', 'value' => 2500, 'pipeline' => 'Events']);
        $this->run_('move_opportunity', ['opportunity' => 'Barn wedding', 'stage' => 'Qualified']);
        $this->run_('update_opportunity', ['opportunity' => 'Barn wedding', 'value' => 3000]);

        $this->assertSame(300000, (int) CrmOpportunity::query()->where('business_id', $this->business->id)->value('value_minor'));
    }

    public function test_undo_targets_the_same_deal_after_a_rename(): void
    {
        $this->seedContact();
        $this->run_('create_pipeline', ['name' => 'Events']);
        $this->run_('create_opportunity', ['contact' => '3035550150', 'title' => 'Barn wedding', 'value' => 2500, 'pipeline' => 'Events']);
        $moved = $this->run_('move_opportunity', ['opportunity' => 'Barn wedding', 'stage' => 'Qualified']);
        $this->run_('update_opportunity', ['opportunity' => 'Barn wedding', 'title' => 'Barn party']);
        $this->run_('create_opportunity', ['contact' => '3035550150', 'title' => 'Barn wedding', 'value' => 10, 'pipeline' => 'Events']);

        $undo = $this->postJson($this->url('actions.undo', [$moved['uid']]))->assertCreated()->json('proposal');

        $this->assertStringContainsString('Barn party', (string) json_encode($undo));
    }

    public function test_steps_after_a_wait_are_explained_too(): void
    {
        $this->run_('build_automation', ['name' => 'Follow up', 'trigger' => 'contact_created', 'steps' => [['type' => 'wait', 'days' => 1], ['type' => 'send_sms', 'message' => 'Hello']]]);
        $version = DB::table('automation_workflow_versions')->orderByDesc('id')->first();
        $definition = json_decode($version->definition, true);

        // The nested shape: each step hanging off the one before it.
        [$wait, $send] = $definition['root']['next'];
        $wait['next'] = [$send];
        $definition['root']['next'] = [$wait];
        DB::table('automation_workflow_versions')->where('id', $version->id)->update(['definition' => json_encode($definition)]);

        $this->postJson($this->url('reads', ['explain_automation']), ['args' => ['name' => 'Follow up']])->assertOk()->assertJsonPath('facts.0.value', '2');
    }

    public function test_duplicate_totals_cover_every_number(): void
    {
        $group = $this->contactGroup($this->business);

        foreach (range(1, 23) as $i) {
            foreach ([1, 2] as $copy) {
                Contacts::create(['customer_id' => $group->customer_id, 'business_id' => $this->business->id, 'group_id' => $group->id, 'phone' => (string) (13035550100 + $i), 'status' => 'subscribe']);
            }
        }

        $this->postJson($this->url('reads', ['find_duplicate_contacts']))->assertOk()->assertJsonPath('data.duplicate_numbers', 23)->assertJsonPath('data.extra_records', 23);
    }

    public function test_marketing_and_automation_drafts(): void
    {
        $this->seedContact();
        $this->run_('draft_newsletter', ['name' => 'Spring', 'subject' => 'Spring offers', 'body' => 'Hello from the venue.']);
        $this->run_('build_automation', ['name' => 'Welcome', 'trigger' => 'contact_created', 'steps' => [['type' => 'wait', 'days' => 1], ['type' => 'send_sms', 'message' => 'Welcome!']]]);

        $this->assertSame(0, DB::table('automation_workflows')->where('business_id', $this->business->id)->where('status', 'active')->count(), 'Never published.');
    }

    public function test_business_money_and_website_actions(): void
    {
        $this->seedContact();
        $this->run_('update_business_details', ['description' => 'A barn venue outside Denver.']);
        $this->run_('update_opening_hours', ['days' => ['weekdays'], 'open' => '09:00', 'close' => '17:00']);
        $this->run_('create_package', ['name' => 'Gold', 'price' => 1200]);
        $this->run_('draft_document', ['kind' => 'invoice', 'contact' => '3035550150', 'title' => 'Deposit', 'items' => [['name' => 'Deposit', 'quantity' => 1, 'price' => 500]]]);

        $this->assertSame(120000, (int) CatalogItem::query()->where('business_id', $this->business->id)->value('price_minor'));
        $this->assertSame('draft', BusinessDocument::query()->where('business_id', $this->business->id)->firstOrFail()->status->value);
        $this->assertNotEmpty(BusinessLocation::query()->where('business_id', $this->business->id)->firstOrFail()->hours['monday']);

        $this->website($this->business, 'draft');
        $this->run_('create_website_page', ['title' => 'Gallery']);
        $this->run_('update_website_page', ['page' => 'Gallery', 'seo_title' => 'Gallery of our barn', 'meta_description' => 'Photos from real events.']);

        $this->run_('create_website_page', ['title' => 'Prices']);
        $this->run_('manage_website', ['op' => 'move_page', 'page' => 'Prices', 'position' => 1]);
        $this->run_('manage_website', ['op' => 'brand_colors', 'primary' => '#1a56db']);
        $this->run_('create_website_page', ['title' => 'Old offers']);
        $this->run_('manage_website', ['op' => 'delete_page', 'page' => 'Old offers']);
        $site = \App\Models\Website::query()->where('business_id', $this->business->id)->firstOrFail();
        $this->assertSame('Prices', $site->pages()->orderBy('sort_order')->orderBy('id')->value('title'));
        $this->assertSame('#1a56db', $site->theme['brand_color']);
        $this->assertFalse($site->pages()->where('title', 'Old offers')->exists());
        $this->postJson($this->url('reads', ['website_health']), ['args' => []])->assertOk()->assertJsonPath('available', true);
    }

    public function test_calendar_actions(): void
    {
        $this->seedContact();
        $this->run_('create_booking_type', ['name' => 'Tour', 'duration_minutes' => 30]);
        // The fixture's staff member works Mondays on the Consultation service.
        $this->run_('create_appointment', ['contact' => '3035550150', 'service' => 'Consultation', 'date' => '2026-09-14', 'time' => '11:00']);
        $this->run_('reschedule_appointment', ['contact' => 'Mira', 'new_date' => '2026-09-21', 'new_time' => '14:00']);
        $this->run_('cancel_appointment', ['contact' => 'Mira']);
    }

    public function test_remember(): void
    {
        $this->run_('remember', ['fact' => 'We close for two weeks in January.']);

        $this->assertDatabaseHas('assistant_memories', ['business_id' => $this->business->id, 'content' => 'We close for two weeks in January.']);
    }
}
