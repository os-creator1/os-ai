<?php

namespace Tests\Feature\Snippets;

use App\Models\MessageSnippet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Snippets\Concerns\SnippetFixtures;
use Tests\TestCase;

class SnippetSettingsHttpTest extends TestCase
{
    use RefreshDatabase;
    use SnippetFixtures;

    private function url(string $name, $workspace, $business, array $extra = []): string
    {
        return route('customer.workspaces.businesses.snippets.' . $name, [$workspace->uid, $business->uid, ...$extra]);
    }

    public function test_list_page_shows_only_this_workspaces_snippets_with_a_preview(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        [, $otherBusiness] = $this->crmTenant('Other Co', 'Other');
        $this->snippet($business, ['name' => 'Mine one', 'shortcut' => 'mine']);
        $this->snippet($otherBusiness, ['name' => 'Foreign secret', 'shortcut' => 'foreign']);
        $this->authenticateAs($customer);

        $this->get($this->url('index', $workspace, $business))
            ->assertOk()
            ->assertSee('Mine one')
            ->assertSee('/mine')
            ->assertDontSee('Foreign secret');
    }

    public function test_another_workspaces_snippet_is_a_404_to_edit_update_duplicate_and_delete(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        [, $otherBusiness] = $this->crmTenant('Other Co', 'Other');
        $foreign = $this->snippet($otherBusiness, ['shortcut' => 'foreign']);
        $this->authenticateAs($customer);

        $this->get($this->url('edit', $workspace, $business, [$foreign->uid]))->assertNotFound();
        $this->post($this->url('update', $workspace, $business, [$foreign->uid]), ['name' => 'Hijack', 'shortcut' => 'hijack', 'sms_enabled' => 1, 'sms_body' => 'x'])->assertNotFound();
        $this->post($this->url('duplicate', $workspace, $business, [$foreign->uid]))->assertNotFound();
        $this->post($this->url('destroy', $workspace, $business, [$foreign->uid]))->assertNotFound();

        $this->assertSame('foreign', $foreign->fresh()->shortcut);
    }

    public function test_create_sms_only_email_only_and_both_channels_and_a_draft(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);

        $this->postJson($this->url('store', $workspace, $business), [
            'name' => 'Both', 'shortcut' => 'both', 'sms_enabled' => 1, 'email_enabled' => 1,
            'sms_body' => 'Hi {{contact_first_name}}', 'email_subject' => 'Hello {{contact_first_name}}', 'email_body' => 'Body {{business_name}}',
            'first_name_fallback' => 'there',
        ])->assertOk()->assertJsonPath('draft', false);

        $this->postJson($this->url('store', $workspace, $business), [
            'name' => 'Email only', 'shortcut' => 'em', 'email_enabled' => 1, 'email_subject' => 'S', 'email_body' => 'B',
        ])->assertOk();

        // An incomplete draft (enabled SMS with nothing written yet) may be saved.
        $this->postJson($this->url('store', $workspace, $business), [
            'name' => 'Draft', 'shortcut' => 'draft', 'sms_enabled' => 1, 'sms_body' => '',
        ])->assertOk()->assertJsonPath('draft', true);

        $this->assertSame(3, MessageSnippet::query()->where('business_id', $business->id)->count());
    }

    public function test_shortcut_must_be_unique_per_workspace_but_may_repeat_across_workspaces(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        [, $otherBusiness] = $this->crmTenant('Other Co', 'Other');
        $this->snippet($otherBusiness, ['shortcut' => 'deposit']);
        $this->authenticateAs($customer);

        $payload = ['name' => 'Deposit', 'shortcut' => '/Deposit', 'sms_enabled' => 1, 'sms_body' => 'x'];
        $this->postJson($this->url('store', $workspace, $business), $payload)->assertOk();
        $this->postJson($this->url('store', $workspace, $business), ['name' => 'Deposit 2'] + $payload)
            ->assertStatus(422)->assertJsonPath('status', 'error');
    }

    public function test_unknown_variables_and_a_multi_line_subject_are_refused(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);

        $this->postJson($this->url('store', $workspace, $business), ['name' => 'A', 'shortcut' => 'a', 'sms_enabled' => 1, 'sms_body' => 'Hi {{not_a_thing}}'])
            ->assertStatus(422);
        $this->postJson($this->url('store', $workspace, $business), ['name' => 'B', 'shortcut' => 'b', 'email_enabled' => 1, 'email_subject' => "Line\nbreak", 'email_body' => 'x'])
            ->assertStatus(422)->assertJsonPath('status', 'error');
        $this->assertSame(0, MessageSnippet::query()->where('business_id', $business->id)->count());
    }

    public function test_preview_uses_only_an_authorized_contact_of_this_workspace(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        [, $otherBusiness] = $this->crmTenant('Other Co', 'Other');
        $mine = $this->crmContact($business, ['FIRST_NAME' => 'Dana']);
        $foreign = $this->crmContact($otherBusiness, ['FIRST_NAME' => 'Mallory']);
        $this->authenticateAs($customer);

        $ok = $this->postJson($this->url('preview', $workspace, $business), ['contact_uid' => $mine->uid, 'sms_body' => 'Hi {{contact_first_name}}'])->assertOk();
        $this->assertStringContainsString('Dana', json_encode($ok->json('sms')));

        $bad = $this->postJson($this->url('preview', $workspace, $business), ['contact_uid' => $foreign->uid, 'sms_body' => 'Hi {{contact_first_name}}'])->assertOk();
        $this->assertStringNotContainsString('Mallory', json_encode($bad->json()));
        $this->assertNull($bad->json('contact'));
    }

    public function test_updating_content_bumps_the_version_and_duplicate_gets_a_new_shortcut(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $s = $this->snippet($business, ['shortcut' => 'orig']);
        $this->authenticateAs($customer);

        $this->postJson($this->url('update', $workspace, $business, [$s->uid]), ['name' => $s->name, 'shortcut' => 'orig', 'sms_enabled' => 1, 'sms_body' => 'Changed'])->assertOk();
        $this->assertSame(2, $s->fresh()->version);

        $this->post($this->url('duplicate', $workspace, $business, [$s->uid]))->assertRedirect();
        $this->assertSame(2, MessageSnippet::query()->where('business_id', $business->id)->count());
        $this->assertSame(2, MessageSnippet::query()->where('business_id', $business->id)->distinct()->count('shortcut'));
    }

    public function test_the_new_and_edit_pages_render_for_this_workspaces_snippet(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $s = $this->snippet($business, ['name' => 'Deposit reminder', 'shortcut' => 'deposit']);
        $this->authenticateAs($customer);

        $this->get($this->url('create', $workspace, $business))->assertOk()->assertSee('contact_first_name');
        $this->get($this->url('edit', $workspace, $business, [$s->uid]))->assertOk()->assertSee('Deposit reminder')->assertSee('deposit');
    }

    public function test_settings_menu_lists_the_snippets_entry(): void
    {
        [$customer, $business, $workspace] = $this->crmTenant();
        $this->authenticateAs($customer);

        $this->get($this->url('index', $workspace, $business))->assertOk()->assertSee('Email &amp; SMS snippets', false);
    }
}
