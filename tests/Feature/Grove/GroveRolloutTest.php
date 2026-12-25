<?php

namespace Tests\Feature\Grove;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Assistant\Owner\OwnerActionService;
use App\Library\Assistant\Rollout\Rollout;
use App\Models\ContactGroups;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

/** New tools are off until switched on; the emergency stop reaches previews that were already prepared. */
class GroveRolloutTest extends TestCase
{
    use RefreshDatabase;
    use AssistantTestSupport;

    private $business;

    private $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAssistant();
        config(['grove.api_enabled' => true, 'grove.enabled_modules' => []]);
        [$customer, $this->business, $this->workspace] = $this->tenant(WorkspacePlanTier::Growth, 'Rollout Venue', 'Rollout Account');
        $this->authenticateAs($customer);
    }

    private function url(string $route, array $extra = []): string
    {
        return route('customer.workspaces.businesses.grove.' . $route, array_merge([$this->workspace->uid, $this->business->uid], $extra));
    }

    private function keys(): array
    {
        return collect($this->getJson($this->url('capabilities'))->assertOk()->json('capabilities'))->pluck('key')->all();
    }

    private function prepare(string $tool, array $args)
    {
        return $this->postJson($this->url('actions.prepare'), ['tool' => $tool, 'args' => $args, 'client_request_id' => (string) Str::uuid()]);
    }

    private function rollout(): Rollout
    {
        return app(Rollout::class);
    }

    public function test_memory_cannot_be_written_while_it_is_not_rolled_out(): void
    {
        $this->postJson($this->url('memory.store'), ['content' => 'We close on Mondays.'])->assertNotFound();

        config(['grove.enabled_modules' => ['memory']]);
        $this->postJson($this->url('memory.store'), ['content' => 'We close on Mondays.'])->assertCreated();
    }

    public function test_by_default_only_the_original_assistant_tools_exist(): void
    {
        $this->assertSame([], array_values(array_diff($this->keys(), Rollout::BASELINE)));
        $this->assertNotSame([], $this->keys());
        $this->prepare('create_contact_group', ['name' => 'Nope'])->assertNotFound();
    }

    public function test_a_switched_off_look_up_cannot_be_reached_directly_or_by_the_model(): void
    {
        $this->postJson($this->url('reads', ['contacts_overview']), ['args' => []])->assertNotFound();
        $this->modelSays(['action' => 'read', 'tool' => 'contacts_overview', 'args' => []]);
        $reply = $this->postJson($this->url('messages'), ['q' => 'How is my list looking overall?', 'client_message_id' => (string) Str::uuid()])->assertOk();
        $this->assertStringNotContainsString('Subscribed to texts', $reply->getContent());

        $this->rollout()->set('contacts', 0, true);
        $this->postJson($this->url('reads', ['contacts_overview']), ['args' => []])->assertOk();
    }

    public function test_one_account_can_be_switched_on_and_off_without_touching_others(): void
    {
        $this->rollout()->set('contacts', (int) $this->workspace->id, true);
        $this->assertContains('create_contact_group', $this->keys());
        $this->assertNotContains('create_pipeline', $this->keys());
        $this->assertFalse($this->rollout()->moduleEnabled('contacts', (int) $this->workspace->id + 1000));

        // The account's own choice beats a general switch-on.
        $this->rollout()->set('contacts', 0, true);
        $this->rollout()->set('contacts', (int) $this->workspace->id, false);
        $this->assertNotContains('create_contact_group', $this->keys());
    }

    public function test_a_percentage_is_stable_and_only_grows(): void
    {
        $in = function (int $percent): array {
            $this->rollout()->set('crm', 0, true, $percent);

            return array_values(array_filter(range(1, 400), fn (int $id): bool => $this->rollout()->moduleEnabled('crm', $id)));
        };
        $ten = $in(10);
        $half = $in(50);

        $this->assertSame([], $in(0));
        $this->assertGreaterThan(10, count($ten));
        $this->assertLessThan(80, count($ten));
        $this->assertSame([], array_values(array_diff($ten, $half)));
        $this->assertCount(400, $in(100));
    }

    public function test_switching_a_module_off_stops_an_already_prepared_action(): void
    {
        $this->rollout()->set('contacts', 0, true);
        $action = $this->prepare('create_contact_group', ['name' => 'Held'])->assertCreated()->json('proposal');
        $this->rollout()->set('contacts', 0, false);

        $this->postJson($this->url('actions.confirm', [$action['uid']]), ['confirmation_token' => $action['confirmation_token']])->assertJsonPath('state', 'stale');
        $this->assertSame(0, ContactGroups::query()->where('business_id', $this->business->id)->where('name', 'Held')->count());
    }

    public function test_the_emergency_stop_blocks_old_and_new_writes(): void
    {
        $this->rollout()->set('contacts', 0, true);
        $this->assertSame(0, Artisan::call('grove:rollout', ['action' => 'kill']));

        $this->assertNotContains('create_contact_group', $this->keys());
        $this->assertNotContains('create_booking_type', $this->keys());
        $this->assertContains('recent_work', $this->keys(), 'Original look-ups keep working.');

        Artisan::call('grove:rollout', ['action' => 'resume']);
        $this->assertContains('create_contact_group', $this->keys());

        config(['grove.kill_switch' => true]);
        $this->assertNotContains('create_contact_group', $this->keys());
    }

    public function test_the_command_switches_modules_and_refuses_unknown_names(): void
    {
        $this->assertSame(0, Artisan::call('grove:rollout', ['action' => 'enable', 'module' => 'crm', '--workspace' => $this->workspace->uid]));
        $this->assertContains('create_pipeline', $this->keys());
        $this->assertNotSame(0, Artisan::call('grove:rollout', ['action' => 'enable', 'module' => 'everything']));
    }

    public function test_the_platform_owner_switches_the_rollout_through_the_owner_registry(): void
    {
        config(['grove.owner_actions_enabled' => true]);
        $owner = User::create(['first_name' => 'Plat', 'last_name' => 'Owner', 'email' => 'owner-' . uniqid() . '@example.test', 'status' => true, 'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin']);
        $service = app(OwnerActionService::class);

        $proposal = $service->prepare($owner, 'owner_set_ai_rollout', ['module' => 'contacts', 'enabled' => true, 'workspace' => $this->workspace->uid], (string) Str::uuid());
        $this->assertNotContains('create_contact_group', $this->keys(), 'A preview changes nothing.');
        // Widening needs step-up; nothing can vouch for it here until an app binds a verifier.
        try {
            $service->confirm($owner, $proposal->uid, $service->token($proposal));
            $this->fail('A step-up action ran without step-up.');
        } catch (\App\Library\Assistant\AssistantActionRefused $e) {
            $this->assertSame('step_up_required', $e->reason);
        }
        $this->assertNotContains('create_contact_group', $this->keys());

        $this->app->instance(\App\Library\Assistant\Owner\OwnerStepUp::class, new class implements \App\Library\Assistant\Owner\OwnerStepUp {
            public function verified(\App\Models\User $owner, string $actionKey): bool
            {
                return true;
            }
        });
        $this->assertSame('completed', $service->confirm($owner, $proposal->uid, $service->token($proposal))->status);
        $this->app->offsetUnset(\App\Library\Assistant\Owner\OwnerStepUp::class);
        $this->assertContains('create_contact_group', $this->keys());

        $stop = $service->prepare($owner, 'owner_set_ai_rollout', ['module' => '*', 'enabled' => false], (string) Str::uuid());
        $service->confirm($owner, $stop->uid, $service->token($stop));
        $this->assertNotContains('create_contact_group', $this->keys());
    }
}
