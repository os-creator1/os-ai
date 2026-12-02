<?php

namespace Tests\Feature\AgencyOutreach;

use App\Jobs\Outreach\OutreachInitialSendJob;
use App\Library\AgencyOutreach\AgencyOutreachReadiness;
use App\Library\AgencyOutreach\OutreachCampaignDiagnostics;
use App\Library\AgencyOutreach\OutreachCampaignService;
use App\Library\AgencyOutreach\OutreachTemplateManager;
use App\Models\AgencyProspectCampaign;
use App\Models\AgencyProspectingSetting;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgencyOutreach\Concerns\CreatesOutreachUiFixtures;
use Tests\TestCase;

/**
 * PR #742 review findings, each reproduced against the real readiness, diagnostics and campaign page:
 *
 *  1. launch readiness validates the messages THIS campaign will send (its snapshot, or its opener in opener-only mode),
 *     in both directions of disagreement with the Workspace script, while sender / wallet / eligibility checks stay shared;
 *  2. the campaign page's reply preview uses the same campaign mode and message selection as the sender;
 *  3. opening "Messages & mode" on a legacy draft and saving without editing keeps the saved opener exactly.
 *
 * Fictional data; the provider is never called (the start job is faked).
 */
class OutreachCampaignReadinessPreviewTest extends TestCase
{
    use RefreshDatabase;
    use CreatesOutreachUiFixtures;

    private const TOKEN = '{{agency.calendar_link}}';

    private const WS_BROKEN = ['message_1' => 'WS one.', 'message_2' => 'WS two.', 'message_3' => 'WS three has no link.'];

    private function snapshot(array $over = []): array
    {
        return OutreachTemplateManager::snapshotOf($over + [
            'message_1' => 'CAMP one.', 'message_2' => 'CAMP two.', 'message_3' => 'CAMP three, book here: ' . self::TOKEN,
            'followup_message' => 'CAMP follow-up ' . self::TOKEN, 'followup_enabled' => true, 'follow_up_delay_hours' => 24, 'sequence_steps' => null,
        ]);
    }

    private function agencyWithCampaign(array $campaign = [], array $opts = []): array
    {
        $a = $this->outreachAgency('Alpha', $opts);
        $a['campaign']->update($campaign);
        $this->authenticateAs($a['customer']);

        return $a;
    }

    private function breakWorkspaceScript(array $a, array $fields = self::WS_BROKEN): void
    {
        AgencyProspectingSetting::query()->where('workspace_id', $a['workspace']->id)->update($fields);
    }

    private function start(array $a): void
    {
        Queue::fake();
        $this->post($this->outreachRoute('campaigns.start', $a['workspace'], [$a['campaign']->uid]))->assertRedirect();
    }

    // ------------------------------------------------------------------ 1. launch readiness

    public function test_a_valid_automated_campaign_launches_when_only_the_workspace_message_text_is_incomplete(): void
    {
        $a = $this->agencyWithCampaign(['script_snapshot' => $this->snapshot()]);
        $this->breakWorkspaceScript($a);

        // The Workspace checklist (what the Overview shows) is still blocked; the campaign's own is not.
        $workspaceReadiness = app(AgencyOutreachReadiness::class)->forWorkspace($a['workspace']);
        $this->assertStringContainsString('Message 3 must include your calendar link', (string) $workspaceReadiness->firstBlockingReason());
        $this->assertNull(app(AgencyOutreachReadiness::class)->forWorkspace($a['workspace'], $a['campaign']->fresh())->firstBlockingReason());

        $this->start($a);

        $this->assertSame('active', $a['campaign']->fresh()->status->value);
        Queue::assertPushed(OutreachInitialSendJob::class, 1);

        // Pause and resume read the same campaign-aware checklist.
        $service = app(OutreachCampaignService::class);
        $this->assertTrue($service->pause($a['workspace'], $a['campaign']->fresh())['ok']);
        $this->assertTrue($service->resume($a['workspace'], $a['campaign']->fresh())['ok']);
    }

    public function test_an_invalid_campaign_snapshot_is_blocked_even_when_the_workspace_script_is_valid(): void
    {
        $a = $this->agencyWithCampaign(['script_snapshot' => $this->snapshot(['message_3' => 'CAMP three has no link.'])]);

        $this->assertNull(app(AgencyOutreachReadiness::class)->forWorkspace($a['workspace'])->firstBlockingReason(), 'the Workspace script is valid');

        $this->start($a);

        $this->assertSame('draft', $a['campaign']->fresh()->status->value);
        Queue::assertNotPushed(OutreachInitialSendJob::class);
        $this->assertStringContainsString('Message 3 must include your calendar link', (string) session('flash_error'));
    }

    public function test_a_custom_campaign_sequence_must_contain_the_calendar_link_and_at_least_one_message(): void
    {
        $a = $this->agencyWithCampaign(['script_snapshot' => $this->snapshot()]);

        $steps = [['id' => 'a', 'body' => 'Custom step without a link', 'enabled' => true, 'advance_on' => 'reply', 'delay_hours' => 0]];
        $a['campaign']->update(['script_snapshot' => $this->snapshot(['sequence_steps' => $steps])]);
        $this->start($a);
        $this->assertSame('draft', $a['campaign']->fresh()->status->value);
        $this->assertStringContainsString('Include your calendar link', (string) session('flash_error'));

        $a['campaign']->update(['script_snapshot' => $this->snapshot(['sequence_steps' => [['id' => 'a', 'body' => 'Off', 'enabled' => false, 'advance_on' => 'reply', 'delay_hours' => 0]]])]);
        $this->start($a);
        $this->assertSame('draft', $a['campaign']->fresh()->status->value);
        $this->assertStringContainsString('Add at least one message', (string) session('flash_error'));

        $with = [['id' => 'a', 'body' => 'Book here ' . self::TOKEN, 'enabled' => true, 'advance_on' => 'reply', 'delay_hours' => 0]];
        $a['campaign']->update(['script_snapshot' => $this->snapshot(['sequence_steps' => $with])]);
        $this->start($a);
        $this->assertSame('active', $a['campaign']->fresh()->status->value, 'a custom sequence that includes the link launches');
    }

    public function test_opener_only_validates_the_effective_opener_not_the_workspace_script(): void
    {
        // The Workspace script is broken, but an opener-only campaign never sends it: it launches.
        $a = $this->agencyWithCampaign([
            'reply_mode' => AgencyProspectCampaign::REPLY_OPENER_ONLY, 'script_snapshot' => $this->snapshot(),
            'opening_message' => 'Hi {{prospect.first_name}}, quick intro.',
        ]);
        $this->breakWorkspaceScript($a);
        $this->start($a);
        $this->assertSame('active', $a['campaign']->fresh()->status->value);
    }

    public function test_an_opener_only_opener_that_needs_the_calendar_link_is_blocked_without_one(): void
    {
        $a = $this->agencyWithCampaign([
            'reply_mode' => AgencyProspectCampaign::REPLY_OPENER_ONLY, 'script_snapshot' => $this->snapshot(),
            'opening_message' => 'Book a quick call: ' . self::TOKEN,
        ], ['calendar' => null]);

        $this->start($a);

        $this->assertSame('draft', $a['campaign']->fresh()->status->value);
        $this->assertStringContainsString('calendar link', strtolower((string) session('flash_error')));
    }

    public function test_shared_sender_and_wallet_checks_stay_in_force_for_a_campaign_with_a_valid_copy(): void
    {
        $a = $this->agencyWithCampaign(['script_snapshot' => $this->snapshot()], ['number' => false, 'registration' => null]);

        $reason = app(AgencyOutreachReadiness::class)->forWorkspace($a['workspace'], $a['campaign']->fresh())->firstBlockingReason();

        $this->assertNotNull($reason, 'no sending number: still blocked, whatever the campaign copy says');
        $this->start($a);
        $this->assertSame('draft', $a['campaign']->fresh()->status->value);
    }

    // ------------------------------------------------------------------ wallet recovery ("Resume sending")

    private function holdOpener(array $a): void
    {
        \App\Models\AgencyProspectMessage::create([
            'workspace_id' => $a['workspace']->id, 'campaign_member_id' => $a['member']->id, 'direction' => 'outbound',
            'purpose' => 'initial', 'operation_key' => 'outreach:initial:held-' . $a['member']->id, 'body' => 'Held opener', 'status' => 'paused',
            'failure_reason' => 'insufficient_balance',
        ]);
    }

    public function test_resume_sending_uses_the_campaign_aware_checklist_for_an_opener_only_campaign_without_a_booking_url(): void
    {
        $a = $this->agencyWithCampaign([
            'reply_mode' => AgencyProspectCampaign::REPLY_OPENER_ONLY, 'script_snapshot' => $this->snapshot(),
            'status' => 'active', 'opening_message' => 'Hi {{prospect.first_name}}, quick intro.',
        ], ['calendar' => null]);
        $this->holdOpener($a);

        $this->post($this->outreachRoute('sending.resume', $a['workspace']))->assertRedirect()->assertSessionHas('flash_success');
    }

    public function test_resume_sending_follows_the_campaign_copy_not_a_broken_workspace_script(): void
    {
        $a = $this->agencyWithCampaign(['script_snapshot' => $this->snapshot(), 'status' => 'active']);
        $this->breakWorkspaceScript($a);
        $this->holdOpener($a);

        $this->post($this->outreachRoute('sending.resume', $a['workspace']))->assertRedirect()->assertSessionHas('flash_success');
    }

    public function test_resume_sending_is_blocked_by_an_invalid_campaign_copy_and_by_the_shared_wallet_check(): void
    {
        $a = $this->agencyWithCampaign(['script_snapshot' => $this->snapshot(['message_3' => 'No link here.']), 'status' => 'active']);
        $this->holdOpener($a);

        $this->post($this->outreachRoute('sending.resume', $a['workspace']))->assertRedirect()->assertSessionHas('flash_error');
        $this->assertStringContainsString('Message 3 must include your calendar link', (string) session('flash_error'));

        // A valid copy is still stopped by the shared wallet check.
        $a['campaign']->update(['script_snapshot' => $this->snapshot()]);
        \Illuminate\Support\Facades\DB::table('business_usage_wallets')->where('business_id', $a['business']->id)->update(['paid_activity_paused_at' => now()]);
        $this->post($this->outreachRoute('sending.resume', $a['workspace']))->assertRedirect()->assertSessionHas('flash_error');
    }

    // ------------------------------------------------------------------ 2. preview accuracy

    public function test_an_automated_campaign_previews_its_own_saved_wording(): void
    {
        $a = $this->agencyWithCampaign(['script_snapshot' => $this->snapshot(), 'status' => 'active', 'opening_message' => 'Opener text.']);
        $this->breakWorkspaceScript($a);

        $diagnostics = app(OutreachCampaignDiagnostics::class)->forCampaign($a['workspace'], $a['campaign']->fresh());

        $this->assertNotNull($diagnostics['first_reply']);
        $this->assertStringContainsString('CAMP', $diagnostics['first_reply']['preview']);
        $this->assertStringNotContainsString('WS ', $diagnostics['first_reply']['preview']);

        $html = $this->get($this->outreachRoute('campaigns.show', $a['workspace'], [$a['campaign']->uid]))->assertOk()->getContent();
        $this->assertStringContainsString('CAMP', $this->section($html, 'first-reply'));
        $this->assertStringNotContainsString('WS one', $html);
    }

    public function test_an_opener_only_campaign_shows_the_actual_opener_and_says_you_handle_replies(): void
    {
        $a = $this->agencyWithCampaign([
            'reply_mode' => AgencyProspectCampaign::REPLY_OPENER_ONLY, 'script_snapshot' => $this->snapshot(),
            'status' => 'active', 'opening_message' => 'Opener-only intro for {{prospect.first_name}}.',
        ]);
        // One prospect has already received the opener, so the per-prospect "next message" list applies.
        $a['member']->update(['stage' => 1]);
        \App\Models\AgencyProspectMessage::query()->create([
            'workspace_id' => $a['workspace']->id, 'campaign_member_id' => $a['member']->id, 'direction' => 'outbound',
            'status' => 'sent', 'purpose' => 'initial', 'body' => 'Opener-only intro for Alpha.',
        ]);

        $diagnostics = app(OutreachCampaignDiagnostics::class)->forCampaign($a['workspace'], $a['campaign']->fresh());

        $this->assertSame('You handle replies', $diagnostics['first_reply']['label']);
        $this->assertSame('', $diagnostics['first_reply']['preview'], 'no automated reply is previewed');
        $this->assertStringContainsString('Opener-only intro for', $diagnostics['opener']);
        $this->assertSame(['You handle replies'], array_unique(array_column($diagnostics['next_by_member'], 'next')));
        $this->assertSame([], array_filter($diagnostics['warnings'], fn ($w) => str_contains($w, 'no reply message')), 'opener-only never warns about a missing automatic reply');

        $html = $this->get($this->outreachRoute('campaigns.show', $a['workspace'], [$a['campaign']->uid]))->assertOk()->getContent();
        $block = $this->section($html, 'reply-diagnostics');
        $this->assertStringContainsString('You handle replies', $block);
        $this->assertStringContainsString('Opener-only intro for', $block);
        $this->assertStringNotContainsString('CAMP', $block, 'no automated reply text is previewed');
    }

    // ------------------------------------------------------------------ 3. legacy draft preservation

    public function test_saving_messages_on_a_legacy_draft_without_editing_keeps_the_saved_opener_exactly(): void
    {
        $custom = "Hi {{prospect.first_name}}, custom opener line one.\nLine two with {{agency.name}} — exactly this.";
        $a = $this->agencyWithCampaign(['opening_message' => $custom]);
        $this->assertNull($a['campaign']->script_snapshot, 'a legacy draft: no snapshot');
        $this->assertNotSame($custom, OutreachTemplateManager::currentSettings($a['workspace'])['opening_message'], 'differs from the Workspace default');

        $url = $this->outreachRoute('campaigns.show', $a['workspace'], [$a['campaign']->uid]);
        $this->assertSame($this->normalise($custom), $this->normalise($this->messageForm($this->get($url)->getContent())['opening_message']), 'the editor shows the saved opener');

        // Save exactly what the browser would post (textareas use CRLF line breaks), without editing.
        $posted = $this->messageForm($this->get($url)->getContent());
        $posted['opening_message'] = str_replace("\n", "\r\n", $posted['opening_message']);
        $this->post($this->outreachRoute('campaigns.messages', $a['workspace'], [$a['campaign']->uid]), $posted)->assertSessionHas('flash_success');

        $this->assertSame($custom, $a['campaign']->fresh()->opening_message, 'byte-for-byte unchanged');
        $this->assertSame($this->normalise($custom), $this->normalise($this->messageForm($this->get($url)->getContent())['opening_message']), 'and it survives a reopen');
    }

    public function test_an_intentional_opener_edit_on_a_legacy_draft_persists(): void
    {
        $a = $this->agencyWithCampaign(['opening_message' => 'Original custom opener.']);
        $url = $this->outreachRoute('campaigns.show', $a['workspace'], [$a['campaign']->uid]);

        $posted = $this->messageForm($this->get($url)->getContent());
        $posted['opening_message'] = 'Edited opener on purpose.';
        $this->post($this->outreachRoute('campaigns.messages', $a['workspace'], [$a['campaign']->uid]), $posted)->assertSessionHas('flash_success');

        $this->assertSame('Edited opener on purpose.', $a['campaign']->fresh()->opening_message);
        $this->assertSame('Edited opener on purpose.', $this->messageForm($this->get($url)->getContent())['opening_message']);
    }

    public function test_the_legacy_first_reply_message_is_editable_and_drives_the_preview(): void
    {
        // Legacy three-message flow: when the first text differs from Message 1, a prospect's first reply gets Message 1.
        $a = $this->agencyWithCampaign(['opening_message' => 'A custom first text.', 'status' => 'draft']);
        $url = $this->outreachRoute('campaigns.show', $a['workspace'], [$a['campaign']->uid]);

        $form = $this->messageForm($this->get($url)->getContent());
        $this->assertArrayHasKey('message_1', $form, 'Message 1 is exposed in the editor');
        $this->assertNotSame('', trim($form['message_1']));

        $form['message_1'] = 'Edited first reply.';
        $this->post($this->outreachRoute('campaigns.messages', $a['workspace'], [$a['campaign']->uid]), $form)->assertSessionHas('flash_success');

        $campaign = $a['campaign']->fresh();
        $this->assertSame('Edited first reply.', $campaign->script_snapshot['message_1']);
        $this->assertSame('A custom first text.', $campaign->opening_message);
        $this->assertSame('Edited first reply.', $this->messageForm($this->get($url)->getContent())['message_1'], 'and it survives a reopen');
        $this->assertStringContainsString('Edited first reply.', app(OutreachCampaignDiagnostics::class)->forCampaign($a['workspace'], $campaign)['first_reply']['preview']);
    }

    // ------------------------------------------------------------------ helpers

    private function normalise(string $s): string
    {
        return str_replace("\r\n", "\n", $s);
    }

    /** The inner HTML of the element carrying data-role="$role". */
    private function section(string $html, string $role): string
    {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        $node = (new DOMXPath($dom))->query('//*[@data-role="' . $role . '"]')->item(0);
        $this->assertNotNull($node, "missing data-role={$role}");

        return $dom->saveHTML($node);
    }

    /** What a browser would submit from the "Messages & mode" form on the campaign page. */
    private function messageForm(string $html): array
    {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        $xp = new DOMXPath($dom);
        $form = $xp->query('//*[@data-role="campaign-messages"]//form')->item(0);
        $this->assertNotNull($form, 'the Messages & mode form is on the page');

        $out = [];
        foreach ($xp->query('.//textarea|.//input[@name]|.//select', $form) as $el) {
            $name = $el->getAttribute('name');
            if ($name === '' || $name === '_token') {
                continue;
            }
            if ($el->nodeName === 'input' && in_array($el->getAttribute('type'), ['checkbox', 'radio'], true) && ! $el->hasAttribute('checked')) {
                continue;
            }
            if ($el->nodeName === 'select') {
                $selected = $xp->query('.//option[@selected]', $el)->item(0) ?? $xp->query('.//option', $el)->item(0);
                $out[$name] = $selected?->getAttribute('value') ?? '';
                continue;
            }
            $out[$name] = $el->nodeName === 'textarea' ? $el->textContent : $el->getAttribute('value');
        }

        return $out;
    }
}
