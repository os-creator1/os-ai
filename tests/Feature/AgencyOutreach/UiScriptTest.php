<?php

namespace Tests\Feature\AgencyOutreach;

use App\Models\AgencyProspectingSetting;
use App\Models\BookingType;
use App\Models\BusinessLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\AgencyOutreach\Concerns\CreatesOutreachUiFixtures;
use Tests\TestCase;

/**
 * Script & Settings: what is shown, the save round trip (canonical tokens,
 * calendar URL, version), warnings that never block, and the live preview.
 */
class UiScriptTest extends TestCase
{
    use RefreshDatabase;
    use CreatesOutreachUiFixtures;

    public function test_an_agency_that_never_saved_sees_the_neutral_defaults_and_the_coming_later_booking_mode(): void
    {
        $a = $this->outreachAgency('Alpha', ['script' => false]);
        $this->authenticateAs($a['customer']);

        $html = $this->get($this->outreachRoute('script.show', $a['workspace']))->assertOk()->getContent();

        $this->assertStringContainsString('{{agency.calendar_link}}', $html);
        $this->assertStringContainsString('Calendar link', $html);
        $this->assertStringContainsString('coming later', $html);
        $this->assertStringContainsString('data-role="sequence-editor"', $html);
        $this->assertStringContainsString('legacy-3', $html, 'The three-message flow is the starter sequence.');
        $this->assertStringContainsString('data-merge-insert="{{agency.name}}"', $html);
        $this->assertStringContainsString('data-merge-insert="{{prospect.company}}"', $html);
        $this->assertSame(0, AgencyProspectingSetting::where('workspace_id', $a['workspace']->id)->count(), 'Defaults are never persisted by merely viewing.');
    }

    public function test_save_round_trip_canonicalises_tokens_updates_the_calendar_url_and_bumps_the_version(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->authenticateAs($a['customer']);
        $before = (int) AgencyProspectingSetting::where('workspace_id', $a['workspace']->id)->value('script_version');

        $this->post($this->outreachRoute('script.update', $a['workspace']), [
            'agency_name' => 'Round Trip Co',
            'message_1' => 'Hi, {{ Agency_Name }} here.',
            'message_2' => 'Open to a call?',
            'message_3' => 'Book here: {{calendar_link}}',
            'booking_url' => 'https://book.example.com/slot',
            'website_url' => 'https://roundtrip.example.com',
            'follow_up_delay_hours' => 48,
            'followup_enabled' => '1',
            'ai_enabled' => '0',
        ])->assertRedirect($this->outreachRoute('script.show', $a['workspace']))->assertSessionHas('flash_success');

        $row = AgencyProspectingSetting::where('workspace_id', $a['workspace']->id)->first();
        $this->assertSame('Hi, {{agency.name}} here.', $row->message_1);
        $this->assertSame('Book here: {{agency.calendar_link}}', $row->message_3);
        $this->assertSame('https://book.example.com/slot', $row->booking_url);
        $this->assertSame('Round Trip Co', $row->agency_name);
        $this->assertSame(48, (int) $row->follow_up_delay_hours);
        $this->assertFalse((bool) $row->ai_enabled);
        $this->assertTrue((bool) $row->followup_enabled);
        $this->assertSame('calendar_link', $row->scheduling_mode);
        $this->assertGreaterThan($before, (int) $row->script_version);

        $this->get($this->outreachRoute('script.show', $a['workspace']))
            ->assertSee('https://book.example.com/slot')->assertSee('Hi, {{agency.name}} here.', false);
    }

    public function test_unknown_tokens_and_a_message_three_without_the_link_warn_but_still_save(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->authenticateAs($a['customer']);

        $this->post($this->outreachRoute('script.update', $a['workspace']), [
            'message_1' => 'Hello {{nonsense.token}}',
            'message_3' => 'No link here.',
        ])->assertSessionHas('flash_success')->assertSessionHas('outreach_warnings');

        $warnings = implode(' ', session('outreach_warnings'));
        $this->assertStringContainsString('calendar link', $warnings);
        $this->assertStringContainsString('nonsense.token', $warnings);
        $this->assertSame('No link here.', AgencyProspectingSetting::where('workspace_id', $a['workspace']->id)->value('message_3'));
    }

    public function test_the_editor_saves_a_variable_length_sequence_and_answers_and_an_emptied_list_stays_empty(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->authenticateAs($a['customer']);

        $this->post($this->outreachRoute('script.update', $a['workspace']), [
            'sequence_steps_present' => 1,
            'sequence_steps' => [
                ['id' => 'one', 'body' => 'First {{ Agency_Name }}', 'advance_on' => 'reply', 'enabled' => 1],
                ['id' => '', 'body' => 'Second {{calendar_link}}', 'advance_on' => 'reply', 'enabled' => 1],
                ['id' => 'nudge', 'body' => 'Still there?', 'advance_on' => 'time', 'delay_hours' => 12, 'enabled' => 1],
                ['id' => 'four', 'body' => 'Fourth', 'advance_on' => 'reply', 'enabled' => 0],
            ],
            'faq_entries_present' => 1,
            'faq_entries' => [['id' => 'q1', 'question' => 'Cost?', 'answer' => 'Free to start.', 'keywords' => 'cost, price']],
            'faq_fallback' => 'continue',
            'sequence_paused' => 0,
        ])->assertSessionHas('flash_success');

        $row = AgencyProspectingSetting::where('workspace_id', $a['workspace']->id)->first();
        $this->assertCount(4, $row->sequence_steps);
        $this->assertSame('First {{agency.name}}', $row->sequence_steps[0]['body']);
        $this->assertNotSame('', $row->sequence_steps[1]['id'], 'A new step is given a stable id.');
        $this->assertSame(12, $row->sequence_steps[2]['delay_hours']);
        $this->assertFalse($row->sequence_steps[3]['enabled']);
        $this->assertSame(['cost', 'price'], $row->faq_entries[0]['keywords']);
        $this->assertSame('continue', $row->faq_fallback);

        // The page shows the saved sequence to edit.
        $html = $this->get($this->outreachRoute('script.show', $a['workspace']))->assertOk()->getContent();
        $this->assertStringContainsString('Still there?', $html);

        // Deleting every message posts an empty list, which is saved as empty (not ignored).
        $this->post($this->outreachRoute('script.update', $a['workspace']), ['sequence_steps_present' => 1])->assertSessionHas('flash_success');
        $this->assertSame([], AgencyProspectingSetting::where('workspace_id', $a['workspace']->id)->first()->sequence_steps);
    }

    public function test_an_invalid_calendar_url_is_refused_and_nothing_is_saved(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->authenticateAs($a['customer']);

        $this->post($this->outreachRoute('script.update', $a['workspace']), [
            'message_1' => 'Should not persist', 'booking_url' => 'javascript:alert(1)',
        ])->assertSessionHasErrors('booking_url');

        $row = AgencyProspectingSetting::where('workspace_id', $a['workspace']->id)->first();
        $this->assertSame('https://cal.example.com/alpha', $row->booking_url);
        $this->assertStringNotContainsString('Should not persist', (string) $row->message_1);
    }

    public function test_the_preview_renders_with_the_saved_agency_and_a_sample_prospect_and_never_another_agencys_data(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->outreachAgency('Bravo');
        $this->authenticateAs($a['customer']);

        $json = $this->postJson($this->outreachRoute('script.preview', $a['workspace']), [
            'text' => 'Hi {{prospect.first_name}} at {{prospect.company}} from {{agency_name}}: {{calendar_link}} {{bogus.x}}',
        ])->assertOk()->json();

        $this->assertStringContainsString('Alex', $json['preview']);
        $this->assertStringContainsString('Example Company', $json['preview']);
        $this->assertStringContainsString('Alpha Agency', $json['preview']);
        $this->assertStringContainsString('https://cal.example.com/alpha', $json['preview']);
        $this->assertStringNotContainsString('Bravo', $json['preview']);
        $this->assertStringNotContainsString('{{', $json['preview']);
        $this->assertTrue($json['has_calendar_link']);
        $this->assertSame(['{{bogus.x}}'], $json['unknown']);
    }

    public function test_the_preview_recognises_company_name_and_contact_company_as_the_prospects_company(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->authenticateAs($a['customer']);

        $json = $this->postJson($this->outreachRoute('script.preview', $a['workspace']), [
            'text' => 'Hi {{company_name}}, {{ contact.company }} from {{agency_name}}',
        ])->assertOk()->json();

        $this->assertSame('Hi Example Company, Example Company from Alpha Agency', $json['preview']);
        $this->assertSame([], $json['unknown']);
    }

    public function test_the_booking_type_picker_lists_only_active_booking_types_of_the_agencys_own_business(): void
    {
        $a = $this->outreachAgency('Alpha');
        $b = $this->outreachAgency('Bravo');

        $mk = function ($business, string $name, bool $active) {
            $location = BusinessLocation::create(['business_id' => $business->id, 'service_mode' => 'storefront', 'country_code' => 'US', 'name' => $name . ' Loc']);

            return BookingType::create(['business_location_id' => $location->id, 'name' => $name, 'duration_minutes' => 30, 'is_active' => $active]);
        };
        $mine = $mk($a['business'], 'Discovery Call', true);
        $mk($a['business'], 'Retired Call', false);
        $mk($b['business'], 'Bravo Secret Call', true);

        $this->authenticateAs($a['customer']);
        $html = $this->get($this->outreachRoute('script.show', $a['workspace']))->assertOk()->getContent();

        $this->assertStringContainsString('Discovery Call', $html);
        $this->assertStringContainsString(route('public.booking.show', $mine->public_booking_uuid), $html);
        $this->assertStringNotContainsString('Retired Call', $html);
        $this->assertStringNotContainsString('Bravo Secret Call', $html);
    }

    public function test_the_scheduling_calendar_is_saved_selected_and_never_cleared_by_an_unrelated_save(): void
    {
        $a = $this->outreachAgency('Alpha');
        $location = BusinessLocation::create(['business_id' => $a['business']->id, 'service_mode' => 'storefront', 'country_code' => 'US', 'name' => 'Alpha Loc']);
        $type = BookingType::create(['business_location_id' => $location->id, 'name' => 'Discovery Call', 'duration_minutes' => 30, 'is_active' => true]);
        $url = route('public.booking.show', $type->public_booking_uuid);

        $this->authenticateAs($a['customer']);
        $this->post($this->outreachRoute('script.update', $a['workspace']), ['booking_url' => 'https://motiongrovebooth.com/', 'scheduling_booking_url' => $url])->assertSessionHasNoErrors();
        $this->assertSame($url, AgencyProspectingSetting::query()->where('workspace_id', $a['workspace']->id)->value('scheduling_booking_url'));
        $this->assertStringContainsString('value="' . $url . '" selected', preg_replace('/\s+/', ' ', $this->get($this->outreachRoute('script.show', $a['workspace']))->getContent()));

        // A saved calendar whose type is no longer listed stays selected, so the next save does not silently clear it.
        $gone = 'https://old.example.test/book/0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
        AgencyProspectingSetting::query()->where('workspace_id', $a['workspace']->id)->update(['scheduling_booking_url' => $gone]);
        $html = preg_replace('/\s+/', ' ', $this->get($this->outreachRoute('script.show', $a['workspace']))->getContent());
        $this->assertStringContainsString('value="' . $gone . '" selected', $html);

        $this->post($this->outreachRoute('script.update', $a['workspace']), ['scheduling_booking_url' => 'https://motiongrovebooth.com/'])->assertSessionHasErrors('scheduling_booking_url');
    }

    public function test_the_existing_agent_setup_route_still_works(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->authenticateAs($a['customer']);

        $this->get($this->outreachRoute('settings.show', $a['workspace']))->assertOk();
    }

    public function test_the_opener_limit_shows_defaults_saves_and_leaves_the_script_version_alone(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->authenticateAs($a['customer']);
        $url = $this->outreachRoute('script.update', $a['workspace']);

        $html = $this->get($this->outreachRoute('script.show', $a['workspace']))->assertOk()->getContent();
        $this->assertStringContainsString('name="opener_daily_cap"', $html);
        $this->assertStringContainsString('value="50"', $html, 'Existing Agencies default to 50.');

        $before = (int) AgencyProspectingSetting::where('workspace_id', $a['workspace']->id)->value('script_version');
        $this->post($url, ['opener_daily_cap' => '120'])->assertSessionHas('flash_success');

        $row = AgencyProspectingSetting::where('workspace_id', $a['workspace']->id)->first();
        $this->assertSame(120, $row->opener_daily_cap);
        $this->assertSame($before, (int) $row->script_version, 'Changing the limit is not a new message version.');

        $this->post($url, ['opener_daily_cap' => ''])->assertSessionHas('flash_success');
        $this->assertNull($row->fresh()->opener_daily_cap, 'Blank returns to the default.');
    }

    public function test_invalid_opener_limits_are_rejected_and_nothing_is_saved(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->authenticateAs($a['customer']);
        $url = $this->outreachRoute('script.update', $a['workspace']);

        foreach (['0', '-5', '2.5', '501', 'abc', '1e2'] as $bad) {
            $this->post($url, ['opener_daily_cap' => $bad])->assertSessionHasErrors('opener_daily_cap');
            $this->assertNull(AgencyProspectingSetting::where('workspace_id', $a['workspace']->id)->value('opener_daily_cap'), "'{$bad}' must not persist.");
        }

        foreach (['1', '500'] as $ok) {
            $this->post($url, ['opener_daily_cap' => $ok])->assertSessionHasNoErrors();
        }
    }

    public function test_the_opener_limit_is_isolated_between_workspaces(): void
    {
        $a = $this->outreachAgency('Alpha');
        $b = $this->outreachAgency('Beta');
        $this->authenticateAs($a['customer']);

        $this->post($this->outreachRoute('script.update', $b['workspace']), ['opener_daily_cap' => 7])->assertNotFound();
        $this->post($this->outreachRoute('script.update', $a['workspace']), ['opener_daily_cap' => 9])->assertSessionHas('flash_success');

        $this->assertSame(9, AgencyProspectingSetting::where('workspace_id', $a['workspace']->id)->value('opener_daily_cap'));
        $this->assertNull(AgencyProspectingSetting::where('workspace_id', $b['workspace']->id)->value('opener_daily_cap'));
    }
}
