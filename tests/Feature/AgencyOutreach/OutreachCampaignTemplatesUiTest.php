<?php

namespace Tests\Feature\AgencyOutreach;

use App\Library\AgencyOutreach\OutreachTemplateManager;
use App\Models\AgencyOutreachTemplate;
use App\Models\AgencyProspectCampaign;
use App\Models\ContactGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\AgencyOutreach\Concerns\CreatesOutreachUiFixtures;
use Tests\TestCase;

/**
 * Outreach templates: save / duplicate / rename / edit, choosing one when creating a campaign (the campaign
 * keeps its own copy), the mode on the campaign page, and Workspace isolation.
 */
class OutreachCampaignTemplatesUiTest extends TestCase
{
    use RefreshDatabase;
    use CreatesOutreachUiFixtures;

    private function group(array $a): ContactGroups
    {
        return ContactGroups::create(['customer_id' => $a['business']->customer_id, 'business_id' => $a['business']->id, 'name' => 'Leads', 'status' => true]);
    }

    private function createCampaign(array $a, array $extra = [])
    {
        return $this->post($this->outreachRoute('campaigns.managed.store', $a['workspace']), array_merge([
            'name' => 'From template', 'opening_message' => 'Hi there', 'group_mode' => 'existing',
            'contact_group_uid' => $this->group($a)->uid,
        ], $extra));
    }

    public function test_save_duplicate_rename_and_edit_a_template_without_touching_the_original(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->authenticateAs($a['customer']);

        $this->post($this->outreachRoute('templates.store', $a['workspace']), ['name' => 'Standard'])->assertSessionHasNoErrors();
        $original = AgencyOutreachTemplate::where('workspace_id', $a['workspace']->id)->sole();
        $this->assertSame('automated', $original->reply_mode);
        $this->assertSame($a['workspace']->id, (int) $original->workspace_id);
        $this->assertNotEmpty($original->settings['message_1']);
        $this->assertNull($original->settings['sequence_steps'], 'The current automated sequence is preserved as it is.');

        $this->post($this->outreachRoute('templates.duplicate', $a['workspace'], [$original->uid]))->assertSessionHasNoErrors();
        $copy = AgencyOutreachTemplate::where('workspace_id', $a['workspace']->id)->where('id', '!=', $original->id)->sole();
        $this->assertSame('Copy of Standard', $copy->name);

        $this->post($this->outreachRoute('templates.rename', $a['workspace'], [$copy->uid]), ['name' => 'Short & sweet'])->assertSessionHasNoErrors();
        $this->post($this->outreachRoute('templates.update', $a['workspace'], [$copy->uid]), [
            'reply_mode' => 'opener_only', 'opening_message' => 'Edited opener {{agency.name}}', 'message_2' => 'Edited second',
            '_followup_present' => 1, 'follow_up_delay_hours' => 48,
        ])->assertSessionHasNoErrors();

        $copy->refresh();
        $this->assertSame('Short & sweet', $copy->name);
        $this->assertSame('opener_only', $copy->reply_mode);
        $this->assertSame('Edited opener {{agency.name}}', $copy->settings['opening_message']);
        $this->assertSame(48, $copy->settings['follow_up_delay_hours']);
        $this->assertFalse($copy->settings['followup_enabled'], 'An unchecked box switches the follow-up off.');

        $original->refresh();
        $this->assertSame('Standard', $original->name);
        $this->assertSame('automated', $original->reply_mode);
        $this->assertNotSame('Edited second', $original->settings['message_2']);

        $this->get($this->outreachRoute('templates.index', $a['workspace']))->assertOk()->assertSee('Standard')->assertSee('Short &amp; sweet', false);
    }

    public function test_a_campaign_keeps_its_own_copy_when_the_template_is_edited_later(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->authenticateAs($a['customer']);
        $this->post($this->outreachRoute('templates.store', $a['workspace']), ['name' => 'Opener only', 'reply_mode' => 'opener_only']);
        $template = AgencyOutreachTemplate::where('workspace_id', $a['workspace']->id)->sole();

        $this->createCampaign($a, ['template_uid' => $template->uid, 'reply_mode' => 'opener_only', 'opening_message' => 'Custom opener for this campaign'])
            ->assertSessionHasNoErrors();

        $campaign = AgencyProspectCampaign::where('name', 'From template')->sole();
        $this->assertTrue($campaign->isOpenerOnly());
        $this->assertSame($template->id, (int) $campaign->template_id);
        $this->assertSame('Custom opener for this campaign', $campaign->opening_message);
        $snapshot = $campaign->script_snapshot;
        $this->assertSame($template->settings['message_2'], $snapshot['message_2']);

        $this->post($this->outreachRoute('templates.update', $a['workspace'], [$template->uid]), [
            'opening_message' => 'Template changed later', 'message_2' => 'Changed second',
        ])->assertSessionHasNoErrors();

        $campaign->refresh();
        $this->assertSame('Custom opener for this campaign', $campaign->opening_message);
        $this->assertSame($snapshot, $campaign->script_snapshot);
        $this->assertTrue($campaign->isOpenerOnly());
    }

    public function test_a_campaign_created_without_choosing_a_template_copies_the_current_automated_sequence(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->authenticateAs($a['customer']);

        $this->createCampaign($a)->assertSessionHasNoErrors();

        $campaign = AgencyProspectCampaign::where('name', 'From template')->sole();
        $this->assertFalse($campaign->isOpenerOnly());
        $this->assertNull($campaign->template_id);
        $this->assertSame(OutreachTemplateManager::currentSettings($a['workspace'])['message_3'], $campaign->script_snapshot['message_3']);
    }

    public function test_the_draft_page_shows_the_mode_and_what_launch_will_do(): void
    {
        $a = $this->outreachAgency('Alpha');
        $a['campaign']->update(['reply_mode' => 'opener_only']);
        $this->authenticateAs($a['customer']);

        $html = $this->get($this->outreachRoute('campaigns.show', $a['workspace'], [$a['campaign']->uid]))->assertOk()->getContent();

        $this->assertStringContainsString('One SMS per prospect. You handle all replies.', $html);
        $this->assertStringContainsString('data-role="launch-eligible"', $html);
        $this->assertMatchesRegularExpression('/<b>1<\/b>\s+eligible\s+prospect/', $html);
        $this->assertStringContainsString('Sending from:', $html);

        $this->post($this->outreachRoute('campaigns.messages', $a['workspace'], [$a['campaign']->uid]), [
            'reply_mode' => 'automated', 'opening_message' => 'New draft opener', '_followup_present' => 1, 'followup_enabled' => 1, 'follow_up_delay_hours' => 24,
        ])->assertSessionHasNoErrors();
        $this->assertFalse($a['campaign']->fresh()->isOpenerOnly());
        $this->assertSame('New draft opener', $a['campaign']->fresh()->opening_message);
    }

    public function test_the_new_campaign_panel_offers_templates_and_both_modes(): void
    {
        $a = $this->outreachAgency('Alpha');
        $this->authenticateAs($a['customer']);
        $this->post($this->outreachRoute('templates.store', $a['workspace']), ['name' => 'Saved one']);

        $this->get($this->outreachRoute('campaigns.index', $a['workspace']))->assertOk()
            ->assertSee('data-role="template-select"', false)
            ->assertSee('Saved one')
            ->assertSee('Opener only — I handle replies')
            ->assertSee('Automated sequence');
    }

    public function test_templates_belong_to_their_workspace(): void
    {
        $a = $this->outreachAgency('Alpha');
        $b = $this->outreachAgency('Beta');
        $this->authenticateAs($b['customer']);
        $this->post($this->outreachRoute('templates.store', $b['workspace']), ['name' => 'Beta private']);
        $theirs = AgencyOutreachTemplate::where('workspace_id', $b['workspace']->id)->sole();

        $this->flushSession(); // drop Beta's own flash message
        $this->authenticateAs($a['customer']);

        $this->get($this->outreachRoute('templates.index', $a['workspace']))->assertOk()->assertDontSee('Beta private');
        $this->post($this->outreachRoute('templates.duplicate', $a['workspace'], [$theirs->uid]))->assertNotFound();
        $this->post($this->outreachRoute('templates.rename', $a['workspace'], [$theirs->uid]), ['name' => 'Hijacked'])->assertNotFound();
        $this->post($this->outreachRoute('templates.update', $a['workspace'], [$theirs->uid]), ['opening_message' => 'Hijacked'])->assertNotFound();
        $this->createCampaign($a, ['template_uid' => $theirs->uid])->assertSessionHasErrors('template_uid');

        $this->assertSame('Beta private', $theirs->fresh()->name);
        $this->assertSame(0, AgencyProspectCampaign::where('name', 'From template')->count());
    }
}
