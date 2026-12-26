<?php

namespace Tests\Feature\Grove;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantToolRegistry;
use App\Library\Assistant\Owner\OwnerAction;
use App\Library\Assistant\Owner\OwnerActionRegistry;
use App\Library\Assistant\Owner\OwnerActionService;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Assistant\Concerns\AssistantTestSupport;
use Tests\TestCase;

/** Platform-owner actions: separate registry, off by default, administrator only, confirmed once. */
class GroveOwnerActionTest extends TestCase
{
    use RefreshDatabase;
    use AssistantTestSupport;

    private static int $runs = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAssistant();
        self::$runs = 0;
        config(['grove.owner_actions_enabled' => true]);

        $action = new class implements OwnerAction {
            public function key(): string
            {
                return 'owner_test_action';
            }

            public function description(): string
            {
                return 'A test action.';
            }

            public function rules(): array
            {
                return ['note' => ['required', 'string']];
            }

            public function preview(User $actor, array $args): array
            {
                return ['title' => 'Test', 'lines' => [['label' => 'Note', 'value' => $args['note']]], 'effects' => [], 'resolved' => ['note' => $args['note']]];
            }

            public function fingerprint(User $actor, array $resolved): string
            {
                return hash('sha256', 'same');
            }

            public function execute(User $actor, array $resolved): array
            {
                GroveOwnerActionTest::ran();

                return ['message' => 'Done.'];
            }
        };

        $this->app->instance(OwnerActionRegistry::class, new OwnerActionRegistry([$action]));
    }

    public static function ran(): void
    {
        self::$runs++;
    }

    private function user(bool $admin): User
    {
        [$customer] = $this->tenant(WorkspacePlanTier::Growth, 'Owner Test ' . Str::random(4), 'Acc ' . Str::random(4));
        DB::table('users')->where('id', $customer->user_id)->update(['is_admin' => $admin]);

        return User::query()->findOrFail($customer->user_id);
    }

    public function test_a_customer_can_neither_discover_nor_prepare_owner_actions(): void
    {
        $customer = $this->user(false);
        $service = app(OwnerActionService::class);

        $this->assertSame([], $service->discover($customer));
        $this->assertNull(app(AssistantToolRegistry::class)->action('owner_test_action'));
        $this->expectException(AuthorizationException::class);
        $service->prepare($customer, 'owner_test_action', ['note' => 'x'], (string) Str::uuid());
    }

    public function test_the_flag_off_disables_everything_even_for_an_administrator(): void
    {
        $admin = $this->user(true);
        config(['grove.owner_actions_enabled' => false]);

        $this->assertSame([], app(OwnerActionService::class)->discover($admin));
        $this->expectException(AssistantActionRefused::class);
        app(OwnerActionService::class)->prepare($admin, 'owner_test_action', ['note' => 'x'], (string) Str::uuid());
    }

    public function test_an_administrator_confirms_with_the_token_and_it_runs_once(): void
    {
        $admin = $this->user(true);
        $service = app(OwnerActionService::class);
        $proposal = $service->prepare($admin, 'owner_test_action', ['note' => 'hello'], (string) Str::uuid());

        try {
            $service->confirm($admin, $proposal->uid, str_repeat('0', 64));
            $this->fail('A wrong token must be refused.');
        } catch (AssistantActionRefused $e) {
            $this->assertSame('token_mismatch', $e->reason);
        }

        $this->assertSame(0, self::$runs);
        $this->assertSame('completed', $service->confirm($admin, $proposal->uid, $service->token($proposal))->status);
        $service->confirm($admin, $proposal->uid, $service->token($proposal));
        $this->assertSame(1, self::$runs);
    }

    public function test_losing_administrator_access_between_preview_and_confirm_blocks_it(): void
    {
        $admin = $this->user(true);
        $service = app(OwnerActionService::class);
        $proposal = $service->prepare($admin, 'owner_test_action', ['note' => 'hello'], (string) Str::uuid());
        DB::table('users')->where('id', $admin->id)->update(['is_admin' => false]);

        try {
            $service->confirm($admin, $proposal->uid, $service->token($proposal));
            $this->fail('Revoked administrator must be refused.');
        } catch (AuthorizationException) {
        }

        $this->assertSame(0, self::$runs);
    }
}
