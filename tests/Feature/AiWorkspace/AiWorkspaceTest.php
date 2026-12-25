<?php

namespace Tests\Feature\AiWorkspace;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\AiWorkspace\OnboardingPanelProvider;
use App\Library\AiWorkspace\WorkspaceMode;
use App\Library\Assistant\AssistantContext;
use App\Models\AssistantConversation;
use App\Models\Contacts;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

/** The AI workspace: its flag, the Classic/AI choice, AI Home, the command list and the page chrome. No model is ever called. */
class AiWorkspaceTest extends TestCase
{
    use RefreshDatabase;
    use AssistantTestSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAssistant();
        config(['ai_workspace.enabled' => true]);
    }

    private function commands(): TestResponse
    {
        return $this->getJson(route('user.workspace.commands'));
    }

    /** @return array<int, string> */
    private function commandIds(): array
    {
        return array_column($this->commands()->assertOk()->json('commands'), 'id');
    }

    public function test_classic_is_the_default_and_home_is_unchanged_for_it(): void
    {
        [$customer] = $this->tenant(WorkspacePlanTier::Growth);
        $this->authenticateAs($customer);

        $html = $this->get(route('user.home'))->assertOk()->getContent();

        $this->assertStringContainsString('data-role="command-center"', $html);
        $this->assertStringNotContainsString('data-role="ai-home"', $html);
        // The switch, the command bar and Ask Grove are offered alongside Classic.
        $this->assertStringContainsString('data-role="aiw-topbar"', $html);
        $this->assertStringContainsString('js/ai-workspace/command-bar.js', $html);
    }

    public function test_with_the_flag_off_nothing_of_it_exists(): void
    {
        config(['ai_workspace.enabled' => false]);
        [$customer] = $this->tenant(WorkspacePlanTier::Growth);
        $customer->user->forceFill(['workspace_mode' => WorkspaceMode::AI])->save();
        $this->authenticateAs($customer);

        $html = $this->get(route('user.home'))->assertOk()->getContent();

        $this->assertStringContainsString('data-role="command-center"', $html);
        $this->assertStringNotContainsString('ai-workspace', $html);
        $this->assertStringNotContainsString('data-role="aiw-topbar"', $html);
        $this->commands()->assertNotFound();
        $this->post(route('user.account.workspace-mode'), ['mode' => 'ai'])->assertNotFound();
    }

    public function test_the_choice_is_saved_per_account_and_switches_home_both_ways(): void
    {
        [$customer] = $this->tenant(WorkspacePlanTier::Growth, 'Mode Venue', 'Mode Account');
        [$other] = $this->tenant(WorkspacePlanTier::Growth, 'Other Venue', 'Other Account');
        $this->authenticateAs($customer);

        $this->post(route('user.account.workspace-mode'), ['mode' => 'ai'])->assertRedirect(route('user.home'));

        $this->assertSame('ai', $customer->user->fresh()->workspace_mode);
        $this->assertNull($other->user->fresh()->workspace_mode, 'Only the acting account changes.');
        $html = $this->get(route('user.home'))->assertOk()->getContent();
        $this->assertStringContainsString('data-role="ai-home"', $html);
        $this->assertStringNotContainsString('data-role="command-center"', $html);

        $this->post(route('user.account.workspace-mode'), ['mode' => 'classic']);
        $this->assertStringContainsString('data-role="command-center"', $this->get(route('user.home'))->getContent());
    }

    public function test_an_unknown_mode_is_refused(): void
    {
        [$customer] = $this->tenant(WorkspacePlanTier::Core);
        $this->authenticateAs($customer);

        $this->postJson(route('user.account.workspace-mode'), ['mode' => 'turbo'])->assertUnprocessable();
        $this->assertNull($customer->user->fresh()->workspace_mode);
    }

    public function test_a_guest_reaches_neither_endpoint(): void
    {
        $this->commands()->assertUnauthorized();
        $this->postJson(route('user.account.workspace-mode'), ['mode' => 'ai'])->assertUnauthorized();
    }

    public function test_ai_home_shows_the_real_sections_and_calls_no_model(): void
    {
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Bright Venue', 'Bright Account');
        $customer->user->forceFill(['workspace_mode' => WorkspaceMode::AI, 'first_name' => 'Jordan'])->save();
        $this->authenticateAs($customer);

        $html = $this->get(route('user.home'))->assertOk()->getContent();

        foreach (['ai-home-briefing', 'grove-chat', 'ai-home-metrics', 'ai-home-recommendations', 'ai-home-appointments', 'ai-home-activity', 'ai-home-conversations', 'ai-home-modules'] as $role) {
            $this->assertStringContainsString('data-role="' . $role . '"', $html, $role);
        }

        $this->assertStringContainsString(', Jordan', $html);
        $this->assertStringContainsString('Nothing booked in the next 14 days.', $html);
        $this->assertStringContainsString(route('customer.workspaces.businesses.people.index', [$workspace->uid, $business->uid]), $html);
        // The floating button is not added on top of the page's own conversation.
        $this->assertSame(1, substr_count($html, 'data-role="grove-chat"'));
        $this->assertSame(0, $this->aiCalls());
    }

    public function test_recent_conversations_are_only_this_persons_in_this_business(): void
    {
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Mine Venue', 'Mine Account');
        [$other, $otherBusiness, $otherWorkspace] = $this->tenant(WorkspacePlanTier::Growth, 'Theirs Venue', 'Theirs Account');

        foreach ([[$workspace, $business, $customer, 'My own question'], [$otherWorkspace, $otherBusiness, $other, 'Somebody elses question']] as [$w, $b, $c, $title]) {
            AssistantConversation::query()->create([
                'uid' => (string) Str::uuid(), 'workspace_id' => $w->id, 'business_id' => $b->id, 'user_id' => $c->user_id,
                'title' => $title, 'last_message_at' => now(), 'message_count' => 1,
            ]);
        }

        $customer->user->forceFill(['workspace_mode' => WorkspaceMode::AI])->save();
        $this->authenticateAs($customer);

        $html = $this->get(route('user.home'))->assertOk()->getContent();

        $this->assertStringContainsString('My own question', $html);
        $this->assertStringNotContainsString('Somebody elses question', $html);
        $this->assertStringNotContainsString($otherBusiness->uid, $html);
    }

    public function test_conversation_search_and_rename_reach_only_your_own_in_this_business(): void
    {
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Find Venue', 'Find Account');
        [$other, $otherBusiness, $otherWorkspace] = $this->tenant(WorkspacePlanTier::Growth, 'Far Venue', 'Far Account');
        $make = function ($w, $b, $c, string $title, string $body): AssistantConversation {
            $conversation = AssistantConversation::query()->create([
                'uid' => (string) Str::uuid(), 'workspace_id' => $w->id, 'business_id' => $b->id, 'user_id' => $c->user_id,
                'title' => $title, 'last_message_at' => now(), 'message_count' => 1,
            ]);
            $conversation->messages()->create(['uid' => (string) Str::uuid(), 'role' => 'user', 'kind' => 'text', 'body' => $body]);

            return $conversation;
        };
        $mine = $make($workspace, $business, $customer, 'Pricing', 'What about wedding packages?');
        $make($workspace, $business, $customer, 'Hours', 'When are we open?');
        $theirs = $make($otherWorkspace, $otherBusiness, $other, 'Wedding secrets', 'wedding budget');
        $this->authenticateAs($customer);
        $url = fn (string $name, array $extra = [], $w = null, $b = null): string => route('customer.workspaces.businesses.home.assistant.' . $name, array_merge([($w ?? $workspace)->uid, ($b ?? $business)->uid], $extra));

        $found = $this->getJson($url('search') . '?q=wedding')->assertOk()->json('conversations');
        $this->assertSame([$mine->uid], array_column($found, 'uid'), 'A match in the text, and never somebody else\'s.');
        $this->assertSame([], $this->getJson($url('search') . '?q=%25%25')->assertOk()->json('conversations'), 'A wildcard is just a character.');
        $this->getJson($url('search', [], $otherWorkspace, $otherBusiness) . '?q=wedding')->assertNotFound();

        $this->postJson($url('rename', [$mine->uid]), ['title' => '  <b>Wedding</b> prices '])->assertOk()->assertJson(['title' => 'Wedding prices']);
        $this->assertSame('Wedding prices', $mine->refresh()->title);
        $this->postJson($url('rename', [$mine->uid]), ['title' => '<i></i>'])->assertStatus(422);
        $this->postJson($url('rename', [$theirs->uid]), ['title' => 'Taken'])->assertNotFound();
        $this->assertSame('Wedding secrets', $theirs->refresh()->title);
        $this->assertSame(0, $this->aiCalls());
    }

    public function test_agency_ai_home_shows_only_this_agencys_clients(): void
    {
        ['agencyOwner' => $agency, 'agencyWorkspace' => $agencyWorkspace, 'clientBusiness' => $clientBusiness] = $this->createAgencyManagedClient(null, 'Managed Bakery', 'Managed Account');
        [, $stranger] = $this->tenant(WorkspacePlanTier::Growth, 'Unrelated Florist', 'Unrelated Account');
        $agency->user->forceFill(['workspace_mode' => WorkspaceMode::AI])->save();
        $this->authenticateAs($agency);
        $this->post(route('customer.context.account.switch'), ['workspace' => $agencyWorkspace->uid]);

        $html = $this->get(route('user.home'))->assertOk()->getContent();
        $this->assertStringContainsString('data-role="ai-agency-home"', $html);
        $this->assertStringContainsString($clientBusiness->name, $html);
        $this->assertStringNotContainsString('Unrelated Florist', $html);
        // The design's sidebar, without a chat list; the agency API only when it is installed and on.
        $this->assertStringContainsString('class="aiw-side"', $html);
        $this->assertStringNotContainsString('data-role="ai-home-conversations"', $html);
        $this->assertStringNotContainsString('data-grove=', $html);

        $response = $this->commands()->assertOk();
        $this->assertContains('client:' . $clientBusiness->uid, array_column($response->json('commands'), 'id'));
        $this->assertStringNotContainsString($stranger->uid, $response->getContent());
        $this->assertSame(0, $this->aiCalls());
    }

    public function test_ai_home_sidebar_lists_only_what_the_classic_menu_offers(): void
    {
        [$customer, $business] = $this->tenant(WorkspacePlanTier::Growth, 'Sidebar Venue', 'Sidebar Account');
        $customer->user->forceFill(['workspace_mode' => WorkspaceMode::AI])->save();
        $this->authenticateAs($customer);

        $html = $this->get(route('user.home'))->assertOk()->getContent();
        preg_match('#<nav class="aiw-nav" aria-label="Modules".*?</nav>#s', $html, $nav);
        preg_match_all('#<a href="([^"]+)"#', $nav[0] ?? '', $links);
        $offered = array_column($this->commands()->assertOk()->json('commands'), 'url');

        $this->assertGreaterThan(3, count($links[1]));
        foreach ($links[1] as $link) {
            $path = parse_url(html_entity_decode($link), PHP_URL_PATH);
            if ($path !== parse_url(route('user.home'), PHP_URL_PATH)) {
                $this->assertContains($path, array_map(fn ($u) => parse_url((string) $u, PHP_URL_PATH), $offered), $link);
            }
        }
        $this->assertStringContainsString($business->name, $html);
        $this->assertStringContainsString('id="aiw-i-spark"', $html);
    }

    public function test_an_onboarding_panel_provider_replaces_the_built_in_checklist(): void
    {
        [$customer] = $this->bareTenant(WorkspacePlanTier::Growth, 'New Venue', 'New Account');
        $customer->user->forceFill(['workspace_mode' => WorkspaceMode::AI])->save();
        $this->authenticateAs($customer);

        $this->assertStringContainsString('data-role="ai-home-setup"', $this->get(route('user.home'))->assertOk()->getContent());

        $this->app->bind('test.onboarding', fn () => new class implements OnboardingPanelProvider {
            public function panel(AssistantContext $context): ?array
            {
                return ['view' => 'customer.ai-workspace._setup', 'data' => ['setup' => ['done' => 0, 'steps' => [['title' => 'Panel from the provider', 'outcome' => '', 'done' => false, 'action' => null]]]]];
            }
        });
        $this->app->tag(['test.onboarding'], OnboardingPanelProvider::TAG);

        $this->assertStringContainsString('Panel from the provider', $this->get(route('user.home'))->getContent());
    }

    public function test_the_command_list_is_this_business_and_this_actors(): void
    {
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Cmd Venue', 'Cmd Account');
        [, $otherBusiness] = $this->tenant(WorkspacePlanTier::Growth, 'Hidden Venue', 'Hidden Account');
        $this->authenticateAs($customer);

        $response = $this->commands()->assertOk();
        $ids = array_column($response->json('commands'), 'id');

        foreach (['page:home', 'page:contacts', 'create:contact'] as $id) {
            $this->assertContains($id, $ids);
        }

        $this->assertNotEmpty(array_filter($ids, fn (string $id): bool => str_starts_with($id, 'setting:')), 'Settings are searchable.');
        $this->assertSame(route('customer.workspaces.businesses.search', [$workspace->uid, $business->uid], false), $response->json('search'));
        $this->assertSame(route('customer.workspaces.businesses.home.assistant.message', [$workspace->uid, $business->uid], false), $response->json('assistant.message'));
        $this->assertStringNotContainsString($otherBusiness->uid, $response->getContent());
        $this->assertStringNotContainsString('Hidden Venue', $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(0, $this->aiCalls());
    }

    public function test_commands_follow_the_actors_permissions(): void
    {
        [$customer] = $this->tenant(WorkspacePlanTier::Growth);
        $this->authenticateAs($customer, ['view_reports']);

        $ids = $this->commandIds();

        foreach (['create:contact', 'create:message', 'create:automation', 'page:contacts', 'page:conversations', 'page:automations'] as $id) {
            $this->assertNotContains($id, $ids);
        }
    }

    public function test_every_offered_destination_opens(): void
    {
        [$customer] = $this->tenant(WorkspacePlanTier::Growth, 'Open Venue', 'Open Account');
        $this->authenticateAs($customer);

        foreach ($this->commands()->json('commands') as $command) {
            if ($command['url'] === null) {
                continue;
            }

            $status = $this->get($command['url'])->getStatusCode();
            $this->assertContains($status, [200, 302], $command['id'] . ' → ' . $command['url']);
        }
    }

    public function test_the_grove_api_is_used_only_when_it_is_installed_and_on(): void
    {
        [$customer] = $this->tenant(WorkspacePlanTier::Growth);
        $this->authenticateAs($customer);
        config(['grove.api_enabled' => true]);

        if (\Illuminate\Support\Facades\Route::has('customer.workspaces.businesses.grove.capabilities')) {
            $this->assertStringEndsWith('/grove', (string) $this->commands()->json('assistant.grove'));
        } else {
            $this->assertNull($this->commands()->json('assistant.grove'), 'A flag alone never points the browser at routes that do not exist.');
        }
    }

    public function test_a_record_page_offers_ask_grove_about_that_record(): void
    {
        [$customer, $business, $workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Record Venue', 'Record Account');
        $this->contactsAdded($business, 1, now()->toDateString());
        $contact = Contacts::query()->where('business_id', $business->id)->firstOrFail();
        $this->authenticateAs($customer);

        $html = $this->get(route('customer.workspaces.businesses.people.show', [$workspace->uid, $business->uid, $contact->uid]))->assertOk()->getContent();

        preg_match('#<script type="application/json" id="aiw-config">(.*?)</script>#s', $html, $match);
        $config = json_decode($match[1] ?? '', true);

        $this->assertSame('contact', $config['page']['type']);
        $this->assertSame($contact->uid, $config['page']['uid']);
        $this->assertStringStartsWith('Summarize this customer', $config['page']['prompt']);
        $this->assertCount(2, $config['page']['prompts']);

        $board = $this->get(route('customer.workspaces.businesses.crm.board', [$workspace->uid, $business->uid]))->assertOk()->getContent();
        preg_match('#<script type="application/json" id="aiw-config">(.*?)</script>#s', $board, $match);
        $this->assertSame('pipeline', json_decode($match[1] ?? '', true)['page']['type']);
        $this->assertSame(0, $this->aiCalls());
    }

    public function test_an_admin_portal_user_gets_none_of_it(): void
    {
        $this->ensureRequiredAppConfigRowsExist();
        $admin = User::query()->findOrFail($this->platformAdminId());

        $this->assertFalse(WorkspaceMode::availableTo($admin));
    }
}
