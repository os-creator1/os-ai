<?php

namespace Tests\Feature\PlatformOwner;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Exceptions\PlatformBilling\PlatformBillingException;
use App\Library\PlatformOwner\AccountDeletion\AccountRecordGraph;
use App\Library\PlatformOwner\AccountDeletion\PlatformAccountAssessor;
use App\Library\PlatformOwner\PlatformOwnerOverviewReader;
use App\Library\PlatformOwner\PlatformUserDirectory;
use App\Models\PlatformAccountClosure;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\PlatformOwner\Concerns\PlatformOwnerFixtures;
use Tests\TestCase;

/**
 * Platform Owner > Users > account > Danger zone > "Permanently delete account".
 *
 * Everything runs on the disposable test database with fake providers
 * (FakePlatformStripeGateway) and no real data.
 */
class PlatformAccountPermanentDeletionTest extends TestCase
{
    use RefreshDatabase;
    use PlatformOwnerFixtures;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootPlatformOwnerFixtures();
        $this->admin = $this->actingAsPlatformOwner(array_merge($this->ownerPermissions, ['view customer', 'delete customer']));
    }

    // -- helpers ------------------------------------------------------------------

    private function fingerprint(User $user): string
    {
        return app(PlatformAccountAssessor::class)->assess($user)['fingerprint'];
    }

    private function permanentlyDelete(User $user, ?string $typed = null, ?string $fingerprint = null, ?string $reason = null)
    {
        return $this->post(route('admin.platform-users.permanent-destroy', $user->uid), [
            'confirm_email' => $typed ?? $user->email,
            'reason' => $reason ?? 'False signup holding a real client email',
            'fingerprint' => $fingerprint ?? $this->fingerprint($user),
        ]);
    }

    /** A signup with nothing but a login and an email address. */
    private function falseSignup(string $email): User
    {
        $user = $this->createCustomer()->user;
        $user->forceFill(['email' => $email])->save();

        return $user->fresh();
    }

    private function seedResetLink(string $email, string $token = 'stale-token'): void
    {
        $table = Schema::hasTable('password_reset_tokens') ? 'password_reset_tokens' : 'password_resets';
        DB::table($table)->insert(['email' => $email, 'token' => Hash::make($token), 'created_at' => now()]);
    }

    private function resetLinkWorksFor(User $user, string $token = 'stale-token'): bool
    {
        return Password::broker()->tokenExists($user, $token);
    }

    private function assignEmailThroughAccountUpdate(User $target, string $email): void
    {
        $this->put(route('admin.customers.update', $target->uid), [
            'first_name' => 'Real',
            'last_name' => 'Client',
            'email' => $email,
            'timezone' => 'America/New_York',
            'locale' => 'en',
        ])->assertSessionHasNoErrors()->assertSessionHas('status', 'success');
    }

    /** @return array<string, mixed> what the owner's signup, customer, trial and conversion figures say right now */
    private function ownerFigures(): array
    {
        $overview = app(PlatformOwnerOverviewReader::class)->overview();

        return [
            'users' => app(PlatformUserDirectory::class)->paginate()->total(),
            'workspaces' => $overview['workspaces']['total'],
            'businesses' => $overview['businessesTotal'],
            'assignmentsByStatus' => $overview['assignmentsByStatus'],
            'assignmentsByTier' => $overview['assignmentsByTier'],
            'trial' => $overview['recordedLifecycle']['trial'],
            'subscriptionsByStatus' => $overview['subscriptionsByStatus'],
        ];
    }

    /** @return array<string, mixed> */
    private function financials(): array
    {
        return [
            'subscription_rows' => DB::table('platform_subscriptions')->count(),
            'subscription_total' => (string) DB::table('platform_subscriptions')->sum('price_snapshot'),
            'subscription_events' => DB::table('platform_subscription_events')->count(),
            'provider_ids' => DB::table('platform_subscriptions')->orderBy('id')->pluck('provider_subscription_id')->all(),
        ];
    }

    /** @return array<int, string> "table.column" holding the value anywhere, the closure record included */
    private function residualIdentity(string $needle): array
    {
        $found = [];
        $columns = DB::select(
            "select table_name as t, column_name as c from information_schema.columns where table_schema = ? and data_type in ('varchar','char','text','mediumtext','longtext','json','tinytext')",
            [DB::connection()->getDatabaseName()],
        );

        foreach ($columns as $column) {
            if (DB::table($column->t)->where($column->c, 'like', '%' . $needle . '%')->exists()) {
                $found[] = $column->t . '.' . $column->c;
            }
        }

        return $found;
    }

    // -- the exact case -----------------------------------------------------------

    public function test_deleting_a_false_signup_frees_its_email_for_the_real_growth_trial_client(): void
    {
        $shared = 'real.client@example.test';

        // B: the real Growth client, in a trial, who needs the email.
        $b = $this->subscribedWorkspace(WorkspacePlanTier::Growth, 14);
        $bUser = $b['customer']->user;
        $bBefore = [
            'workspace_id' => $b['workspace']->id,
            'workspace_uid' => $b['workspace']->uid,
            'subscription_id' => $b['subscription']->id,
            'provider_subscription_id' => $b['subscription']->provider_subscription_id,
            'trial_ends_at' => (string) $b['subscription']->trial_ends_at,
            'price_snapshot' => (string) $b['subscription']->price_snapshot,
            'assignment' => DB::table('workspace_plan_assignments')->where('workspace_id', $b['workspace']->id)->first(),
        ];
        $this->assertNotNull($b['subscription']->trial_ends_at, 'fixture must be a real trial');

        // A: the false signup occupying that email, with a reset link already sent.
        $a = $this->falseSignup($shared);
        $this->seedResetLink($shared);
        $this->assertTrue($this->resetLinkWorksFor($a));

        $before = $this->ownerFigures();
        $this->assertSame(1, $before['trial']);

        // The confirmation names the target email and what will be removed.
        $this->get(route('admin.platform-users.permanent-delete', $a->uid))->assertOk()
            ->assertSee('Permanently delete account')
            ->assertSee($shared)
            ->assertSee('available to any other account')
            ->assertSee('email-only account');

        // A is deleted synchronously through the owner route.
        $this->permanentlyDelete($a)->assertRedirect(route('admin.platform-users.index'))->assertSessionHas('status', 'success');

        $this->assertFalse(User::where('id', $a->id)->exists(), 'the login is gone');
        $this->assertSame(0, DB::table('customers')->where('user_id', $a->id)->count());
        $closure = PlatformAccountClosure::where('user_uid', $a->uid)->firstOrFail();
        $this->assertSame('deleted', $closure->state->value);
        $this->assertSame('permanent', $closure->mode);
        $this->assertSame('deleted', $closure->outcome);
        $this->assertNotNull($closure->released_at);
        $this->assertSame([], $this->residualIdentity($shared));

        // The deleted signup disappears from the list and the historical counts...
        $after = $this->ownerFigures();
        $this->assertSame($before['users'] - 1, $after['users']);
        $this->assertSame($before['workspaces'], $after['workspaces']);
        $this->assertSame($before['trial'], $after['trial']);
        // (the search box echoes the query, so look for the list row itself)
        $this->get(route('admin.platform-users.index', ['q' => $shared]))->assertOk()->assertDontSee('<div class="text-muted small">' . $shared . '</div>', false);

        // ...and the email is immediately free for the existing account, through
        // the existing account-update path.
        $this->assignEmailThroughAccountUpdate($bUser, $shared);
        $this->assertSame($shared, $bUser->fresh()->email);

        // B keeps its workspace, subscription id, trial end and agreed price.
        $subscription = DB::table('platform_subscriptions')->where('workspace_id', $bBefore['workspace_id'])->first();
        $this->assertSame($bBefore['subscription_id'], (int) $subscription->id);
        $this->assertSame($bBefore['provider_subscription_id'], $subscription->provider_subscription_id);
        $this->assertSame($bBefore['trial_ends_at'], (string) \Carbon\Carbon::parse($subscription->trial_ends_at));
        $this->assertSame($bBefore['price_snapshot'], (string) $subscription->price_snapshot);
        $this->assertSame($bBefore['workspace_uid'], DB::table('workspaces')->where('id', $bBefore['workspace_id'])->value('uid'));
        $this->assertSame((int) $bUser->id, (int) DB::table('workspaces')->where('id', $bBefore['workspace_id'])->value('owner_user_id'));
        $this->assertEquals($bBefore['assignment'], DB::table('workspace_plan_assignments')->where('workspace_id', $bBefore['workspace_id'])->first());

        // The old reset link cannot sign anyone in as the account that took the address.
        $this->assertFalse($this->resetLinkWorksFor($bUser->fresh()));

        // B counts exactly once, and appears normally under its new address.
        $final = $this->ownerFigures();
        $this->assertSame($after, $final);
        $this->assertSame(1, app(PlatformUserDirectory::class)->paginate(['q' => $shared])->total());
        $this->get(route('admin.platform-users.index', ['q' => $shared]))->assertOk()->assertSee('<div class="text-muted small">' . $shared . '</div>', false);
    }

    public function test_retrying_the_deletion_after_the_email_was_reassigned_touches_nothing_else(): void
    {
        $shared = 'reassigned@example.test';
        $b = $this->subscribedWorkspace(WorkspacePlanTier::Growth, 14);
        $bUser = $b['customer']->user;
        $a = $this->falseSignup($shared);
        $a->forceFill(['first_name' => 'Zora', 'last_name' => 'Quillfeather'])->save();
        $financials = $this->financials();

        // The reason the operator typed quotes the person; it is redacted too.
        $this->permanentlyDelete($a, null, null, 'False signup by Zora Quillfeather using ' . $shared)->assertSessionHas('status', 'success');
        $this->assignEmailThroughAccountUpdate($bUser, $shared);
        $this->seedResetLink($shared, 'fresh-token-for-b');

        // The closure record no longer holds the original identity, but keeps the
        // audit facts: uid, actor, timestamps and outcome.
        $closure = PlatformAccountClosure::where('user_uid', $a->uid)->firstOrFail();
        $this->assertNotSame($shared, $closure->user_email);
        $this->assertStringNotContainsStringIgnoringCase('reassigned@', (string) $closure->user_email);
        $this->assertNull($closure->user_name);
        $this->assertStringNotContainsStringIgnoringCase($shared, (string) $closure->reason);
        $this->assertStringNotContainsStringIgnoringCase('Quillfeather', (string) $closure->reason);
        $this->assertNotEmpty($closure->uid);
        $this->assertSame((int) $this->admin->id, (int) $closure->requested_by_user_id);
        $this->assertSame('deleted', $closure->outcome);
        $this->assertSame('deleted', $closure->state->value);
        $this->assertNotNull($closure->created_at);
        $this->assertNotNull($closure->released_at);
        $this->assertNotNull($closure->completed_at);
        $this->assertSame([], $this->residualIdentity('Quillfeather'));
        $this->assertSame([], array_values(array_filter($this->residualIdentity($shared), fn ($c) => ! str_starts_with($c, 'users.') && ! str_starts_with($c, 'password_re'))), 'only the new holder (B) carries the address');

        $figures = $this->ownerFigures();
        $audit = DB::table('platform_admin_actions')->count();
        $bRow = DB::table('users')->where('id', $bUser->id)->first();
        $closureRow = DB::table('platform_account_closures')->where('id', $closure->id)->first();

        // Repeat the owner request for A (double click, stale tab), with A's old
        // address typed again, and press Retry. Both are scoped to A's uid.
        $this->permanentlyDelete($a, $shared, str_repeat('a', 64))->assertRedirect(route('admin.platform-users.index'));
        $this->post(route('admin.platform-users.closure.retry', $a->uid))->assertRedirect();

        $this->assertEquals($bRow, DB::table('users')->where('id', $bUser->id)->first());
        $this->assertSame($figures, $this->ownerFigures());
        $this->assertEquals($closureRow, DB::table('platform_account_closures')->where('id', $closure->id)->first());
        $this->assertTrue($this->resetLinkWorksFor($bUser->fresh(), 'fresh-token-for-b'), 'a retry must not delete reset links by email');
        $this->assertSame(1, DB::table('platform_subscriptions')->where('workspace_id', $b['workspace']->id)->count());
        $this->assertSame($financials, $this->financials(), 'financial totals stay intact');
        $this->assertSame($audit, DB::table('platform_admin_actions')->count());
        $this->assertSame(1, PlatformAccountClosure::where('user_uid', $a->uid)->count());
    }

    public function test_cleanup_that_is_pending_after_release_shows_its_blocker_and_a_retry_that_never_reads_the_email(): void
    {
        $shared = 'pending.cleanup@example.test';
        $b = $this->subscribedWorkspace(WorkspacePlanTier::Growth, 14);
        $bUser = $b['customer']->user;

        // A owns a stored file whose disk is offline.
        [$customer] = $this->tenant(WorkspacePlanTier::Core, 'Clean Studio', 'Clean Workspace');
        $a = $customer->user;
        $a->forceFill(['email' => $shared])->save();
        $businessId = (int) DB::table('businesses')->where('workspace_id', DB::table('workspaces')->where('owner_user_id', $a->id)->value('id'))->value('id');
        $backdrop = DB::table('business_backdrops')->insertGetId(['uid' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $businessId, 'name' => 'Arch', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('business_backdrop_images')->insert(['uid' => (string) \Illuminate\Support\Str::uuid(), 'business_backdrop_id' => $backdrop, 'disk' => 'public', 'path' => 'backdrops/arch.jpg', 'mime_type' => 'image/jpeg', 'size' => 10, 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $offline = \Mockery::mock(Filesystem::class);
        $offline->shouldReceive('delete')->andThrow(new RuntimeException('disk offline'));
        $offline->shouldReceive('exists')->andReturn(true);
        Storage::set('public', $offline);

        $this->permanentlyDelete($a)
            ->assertRedirect(route('admin.platform-users.deletion', $a->uid))
            ->assertSessionHas('status', 'warning');

        // The login and email are already released, but it is NOT "Permanently deleted".
        $this->assertFalse(User::where('id', $a->id)->exists());
        $closure = PlatformAccountClosure::where('user_uid', $a->uid)->firstOrFail();
        $this->assertSame('closing', $closure->state->value);
        $this->assertNotNull($closure->released_at);
        $this->assertStringContainsString('1 stored file(s)', implode(' ', $closure->pending_items));

        $this->get(route('admin.platform-users.deletion', $a->uid))->assertOk()
            ->assertSee('Not permanently deleted yet')->assertSee('1 stored file(s)')->assertSee('Retry now')->assertDontSee('badge-light-danger">Permanently deleted', false);
        $this->get(route('admin.platform-users.index'))->assertSee('Permanent deletion not finished');
        $this->get(route('admin.platform-users.show', $a->uid))->assertRedirect(route('admin.platform-users.deletion', $a->uid));

        // The pending deletion is identifiable without showing the released address.
        $closure->refresh();
        $this->assertNotSame($shared, $closure->user_email);
        $this->assertNull($closure->user_name);
        $short = substr($a->uid, 0, 8);
        foreach ([route('admin.platform-users.deletion', $a->uid), route('admin.platform-users.index')] as $url) {
            $this->get($url)->assertOk()->assertSee($short)->assertDontSee($shared);
        }

        // The email goes to B while the cleanup is still pending.
        $this->assignEmailThroughAccountUpdate($bUser, $shared);
        $this->seedResetLink($shared, 'b-token');
        $bUserRow = DB::table('users')->where('id', $bUser->id)->first();

        // Retry while the disk is still offline: still pending, still honest.
        $this->post(route('admin.platform-users.closure.retry', $a->uid))->assertRedirect(route('admin.platform-users.deletion', $a->uid));
        $this->assertSame('closing', $closure->refresh()->state->value);

        // Disk back: the retry finishes from the recorded paths, and only then is it deleted.
        $online = \Mockery::mock(Filesystem::class);
        $online->shouldReceive('delete')->once()->with('backdrops/arch.jpg')->andReturn(true);
        $online->shouldReceive('exists')->andReturn(false);
        Storage::set('public', $online);

        $this->post(route('admin.platform-users.closure.retry', $a->uid))->assertRedirect(route('admin.platform-users.index'))->assertSessionHas('status', 'success');
        $this->assertSame('deleted', $closure->refresh()->state->value);
        $this->assertNotNull($closure->completed_at);

        $this->assertEquals($bUserRow, DB::table('users')->where('id', $bUser->id)->first());
        $this->assertTrue($this->resetLinkWorksFor($bUser->fresh(), 'b-token'));
        $this->assertSame(1, DB::table('platform_subscriptions')->where('workspace_id', $b['workspace']->id)->count());
    }

    // -- closed accounts and retained financial history ---------------------------

    public function test_an_already_closed_account_is_permanently_deleted_with_financial_history_retained_anonymized(): void
    {
        $email = 'closed.growth@example.test';
        $keeper = $this->subscribedWorkspace(WorkspacePlanTier::Growth, 14);

        $fixture = $this->subscribedWorkspace(WorkspacePlanTier::Growth);
        $business = $this->addBusiness($fixture['customer'], $fixture['workspace'], 'Billed Studio');
        $user = $fixture['customer']->user;
        $user->forceFill(['email' => $email, 'first_name' => 'Casey', 'last_name' => 'Closed'])->save();
        $workspaceId = (int) $fixture['workspace']->id;
        $this->seedResetLink($email);

        // Financial history (a cost reconciliation whose provider error quotes the
        // address) and legal evidence (an acceptance whose free-text offer reference does).
        $reconciliation = DB::table('messaging_cost_reconciliations')->insertGetId([
            'business_id' => $business->id, 'operation_id' => 1, 'direction' => 'outbound', 'provider_message_id' => 'msg_fake_1',
            'billed_micro' => 12000, 'carrier_cost_micro' => 8000, 'surcharge_micro' => 1000, 'expected_micro' => 9000, 'adjustment_micro' => 250, 'settled_micro' => 9250,
            'revision' => 2, 'attempts' => 1, 'status' => 'settled', 'last_error' => 'bounced for ' . $email, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $acceptedAt = now()->startOfSecond();
        $acceptance = DB::table('legal_acceptances')->insertGetId([
            'user_id' => $user->id, 'workspace_id' => $workspaceId, 'document_slug' => 'terms', 'document_version' => '2026-01', 'snapshot_id' => 7,
            'context' => 'signup', 'offer_ref' => 'offer for ' . $email, 'accepted_at' => $acceptedAt,
        ]);
        $reconBefore = DB::table('messaging_cost_reconciliations')->where('id', $reconciliation)->first();

        // Close it first (the existing flow), so this is an already-closed account.
        $this->post(route('admin.platform-users.destroy', $user->uid), [
            'confirm_email' => $email, 'reason' => 'Customer request', 'fingerprint' => $this->fingerprint($user->fresh()),
        ])->assertSessionHas('status', 'warning');
        $this->assertSame('closed', PlatformAccountClosure::where('user_uid', $user->uid)->firstOrFail()->state->value);
        $this->get(route('admin.platform-users.show', $user->uid))->assertSee('Permanently delete account');

        $financials = $this->financials();
        $before = $this->ownerFigures();
        $keeperTrial = DB::table('platform_subscriptions')->where('workspace_id', $keeper['workspace']->id)->first();

        $this->permanentlyDelete($user->fresh())->assertRedirect(route('admin.platform-users.index'))
            ->assertSessionHas('status', 'success')
            ->assertSessionHas('message', fn ($m) => str_contains($m, 'Permanently deleted') && str_contains($m, 'retained'));

        $closure = PlatformAccountClosure::where('user_uid', $user->uid)->firstOrFail();
        $this->assertSame('deleted', $closure->state->value);
        $this->assertSame('deleted_anonymized', $closure->outcome);

        // Retained financial records: the rows, the amounts and the provider ids survive.
        $this->assertSame($financials, $this->financials(), 'historical revenue totals are preserved');
        $retained = DB::table('platform_subscriptions')->where('workspace_id', $workspaceId)->first();
        $this->assertNotNull($retained);
        $this->assertSame($fixture['provider_subscription_id'], $retained->provider_subscription_id);

        // The cost reconciliation and the acceptance event are retained; only the
        // free text that quoted the person is gone.
        $reconAfter = DB::table('messaging_cost_reconciliations')->where('id', $reconciliation)->first();
        $this->assertNull($reconAfter->last_error);
        $this->assertEquals(array_diff_key((array) $reconBefore, ['last_error' => 1, 'updated_at' => 1]), array_diff_key((array) $reconAfter, ['last_error' => 1, 'updated_at' => 1]));
        $legal = DB::table('legal_acceptances')->where('id', $acceptance)->first();
        $this->assertNull($legal->offer_ref);
        $this->assertSame([(int) $user->id, $workspaceId, 'terms', '2026-01', 7, 'signup', (string) $acceptedAt], [(int) $legal->user_id, (int) $legal->workspace_id, $legal->document_slug, $legal->document_version, (int) $legal->snapshot_id, $legal->context, (string) \Carbon\Carbon::parse($legal->accepted_at)]);
        $this->assertNotSame($email, $closure->fresh()->user_email);
        $this->assertNull($closure->fresh()->user_name);

        // The person is gone from everything that remains, the closure record included.
        $this->assertSame([], $this->residualIdentity($email));
        $this->assertSame([], $this->residualIdentity('Casey'));
        $row = DB::table('users')->where('id', $user->id)->first();
        $this->assertNotSame($email, $row->email);
        $this->assertSame('Deleted', $row->first_name);
        $this->assertFalse((bool) $row->status);
        $this->assertSame('Deleted account', DB::table('workspaces')->where('id', $workspaceId)->value('name'));
        $this->assertFalse(Password::broker()->tokenExists(User::find($user->id), 'stale-token'));

        // Stable-id exclusions: counts drop, revenue does not.
        $this->assertSame(1, DB::table('platform_account_exclusions')->where('subject_type', 'user')->where('subject_id', $user->id)->count());
        $this->assertSame(1, DB::table('platform_account_exclusions')->where('subject_type', 'workspace')->where('subject_id', $workspaceId)->count());
        $this->assertSame(0, DB::table('platform_account_exclusions')->where('subject_id', $keeper['workspace']->id)->where('subject_type', 'workspace')->count());
        $after = $this->ownerFigures();
        $this->assertSame($before['users'] - 1, $after['users']);
        $this->assertSame($before['workspaces'] - 1, $after['workspaces']);
        $this->assertSame($before['businesses'] - 1, $after['businesses']);
        $this->assertSame(array_sum($before['subscriptionsByStatus']) - 1, array_sum($after['subscriptionsByStatus']));
        $this->assertSame($before['trial'], $after['trial']);
        $this->assertEquals($keeperTrial, DB::table('platform_subscriptions')->where('workspace_id', $keeper['workspace']->id)->first());
        $this->get(route('admin.platform-users.show', $user->uid))->assertRedirect(route('admin.platform-users.index'));
        $this->get(route('admin.workspaces.index'))->assertOk()->assertDontSee('Billed Studio')->assertDontSee('Deleted account');

        // The freed address goes to a different account and counts normally there:
        // exclusion is by stable id, never by the address.
        $newcomer = $this->falseSignup('someone.else@example.test');
        $this->assignEmailThroughAccountUpdate($newcomer, $email);
        // The newcomer is a new account: it counts once, and the deleted one still does not.
        $this->assertSame($after['users'] + 1, $this->ownerFigures()['users']);
        $this->assertSame(1, app(PlatformUserDirectory::class)->paginate(['q' => $email])->total());
        $this->get(route('admin.platform-users.index', ['q' => $email]))->assertSee($email);

        // Audit keeps what was done, not who the person was.
        $this->assertSame(0, DB::table('platform_admin_actions')->where('summary', 'like', '%' . $email . '%')->count());
        $this->assertGreaterThan(0, DB::table('platform_admin_actions')->where('action', 'user.permanently_deleted')->count());
    }

    public function test_an_active_account_with_billing_is_cancelled_with_the_provider_before_anything_is_released(): void
    {
        $fixture = $this->subscribedWorkspace(WorkspacePlanTier::Growth);
        $this->addBusiness($fixture['customer'], $fixture['workspace'], 'Billed Studio');
        $user = $fixture['customer']->user;
        $email = $user->email;
        $this->seedResetLink($email);
        $this->stripe->failWith = PlatformBillingException::because(PlatformBillingException::PROVIDER_FAILED);

        $this->permanentlyDelete($user)->assertRedirect(route('admin.platform-users.show', $user->uid))->assertSessionHas('status', 'warning');

        // Blocked and honest: not deleted, login not released, the blocker is shown, with Retry.
        $closure = PlatformAccountClosure::where('user_uid', $user->uid)->firstOrFail();
        $this->assertSame('closing', $closure->state->value);
        $this->assertNull($closure->released_at);
        $this->assertSame($email, User::find($user->id)->email);
        $this->assertFalse((bool) User::find($user->id)->status);
        $this->assertSame(0, DB::table('platform_account_exclusions')->count(), 'nothing is excluded until the login is released');
        $this->get(route('admin.platform-users.show', $user->uid))->assertOk()
            ->assertSee('not finished')->assertSee('could not be cancelled with the payment provider')->assertSee('Retry now')
            ->assertDontSee('Permanently deleted');
        $this->get(route('admin.platform-users.index'))->assertSee($email);

        $this->stripe->failWith = null;
        $this->post(route('admin.platform-users.closure.retry', $user->uid))->assertRedirect(route('admin.platform-users.index'))->assertSessionHas('status', 'success');

        $closure->refresh();
        $this->assertSame('deleted', $closure->state->value);
        $this->assertSame('deleted_anonymized', $closure->outcome);
        $this->assertNotSame($email, User::find($user->id)->email);
        $this->assertFalse(Password::broker()->tokenExists(User::find($user->id), 'stale-token'));
    }

    // -- refusals ----------------------------------------------------------------

    public function test_unauthorized_callers_cannot_permanently_delete_anyone(): void
    {
        $victim = $this->falseSignup('victim@example.test');
        [$customer] = $this->tenant(WorkspacePlanTier::Core, 'Other Studio', 'Other');
        $figures = $this->ownerFigures();

        // An owner without the delete permission.
        $this->actingAsPlatformOwner($this->ownerPermissions);
        $this->get(route('admin.platform-users.permanent-delete', $victim->uid))->assertUnauthorized();
        $this->post(route('admin.platform-users.permanent-destroy', $victim->uid), [
            'confirm_email' => $victim->email, 'reason' => 'x y z', 'fingerprint' => str_repeat('a', 64),
        ])->assertUnauthorized();
        $this->get(route('admin.platform-users.deletion', $victim->uid))->assertUnauthorized();

        // A customer.
        $this->actingAs($customer->user);
        $this->post(route('admin.platform-users.permanent-destroy', $victim->uid), [
            'confirm_email' => $victim->email, 'reason' => 'x y z', 'fingerprint' => str_repeat('a', 64),
        ])->assertUnauthorized();

        $this->assertTrue(User::where('id', $victim->id)->exists());
        $this->assertSame(0, PlatformAccountClosure::count());
        $this->assertSame($figures, $this->ownerFigures());
    }

    public function test_administrators_the_acting_user_wrong_emails_and_stale_reviews_are_refused(): void
    {
        $target = $this->falseSignup('target@example.test');
        $otherAdmin = User::create(['first_name' => 'Ada', 'last_name' => 'Min', 'email' => 'ada@example.test', 'status' => true, 'is_admin' => true, 'is_customer' => false, 'active_portal' => 'admin']);

        $fp = $this->fingerprint($target);
        $refuse = fn (User $user, array $overrides = []) => $this->post(route('admin.platform-users.permanent-destroy', $user->uid), $overrides + [
            'confirm_email' => $user->email, 'reason' => 'Customer request', 'fingerprint' => $this->fingerprint($user),
        ])->assertSessionHas('status', 'error');

        $refuse($otherAdmin);          // administrators
        $refuse($this->admin);         // self
        $refuse($target, ['confirm_email' => 'nobody@example.test']);
        $refuse($target, ['fingerprint' => str_repeat('b', 64)]);   // stale review
        $this->assertSame($fp, $this->fingerprint($target));

        // A reason that is too short is a validation error, and changes nothing.
        $this->post(route('admin.platform-users.permanent-destroy', $target->uid), ['confirm_email' => $target->email, 'reason' => 'ab', 'fingerprint' => $fp])
            ->assertSessionHasErrors('reason');

        foreach ([$otherAdmin, $this->admin, $target] as $user) {
            $this->assertTrue(User::where('id', $user->id)->exists());
        }

        $this->assertSame(0, PlatformAccountClosure::count());
    }

    public function test_other_customers_workspaces_are_never_touched(): void
    {
        $agencyFixture = $this->subscribedWorkspace(WorkspacePlanTier::Growth, 14);
        [$bystander] = $this->tenant(WorkspacePlanTier::Core, 'Bystander Studio', 'Bystander');
        [$target] = $this->tenant(WorkspacePlanTier::Core, 'Doomed Studio', 'Doomed');

        // The target is merely a member of the bystander's workspace.
        $bystanderWorkspace = DB::table('workspaces')->where('owner_user_id', $bystander->user->id)->value('id');
        DB::table('workspace_memberships')->updateOrInsert(
            ['workspace_id' => $bystanderWorkspace, 'user_id' => $target->user->id],
            ['role' => 'staff', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        );
        $before = [
            'bystander' => DB::table('workspaces')->where('id', $bystanderWorkspace)->first(),
            'growth' => DB::table('platform_subscriptions')->where('workspace_id', $agencyFixture['workspace']->id)->first(),
        ];

        $this->permanentlyDelete($target->user)->assertSessionHas('status', 'success');

        $this->assertFalse(User::where('id', $target->user->id)->exists());
        $this->assertEquals($before['bystander'], DB::table('workspaces')->where('id', $bystanderWorkspace)->first());
        $this->assertEquals($before['growth'], DB::table('platform_subscriptions')->where('workspace_id', $agencyFixture['workspace']->id)->first());
        $this->assertTrue(User::where('id', $bystander->user->id)->exists());
        $this->assertSame(0, DB::table('workspace_memberships')->where('user_id', $target->user->id)->count());
    }

    public function test_a_user_named_by_records_elsewhere_is_kept_anonymized_and_the_rest_is_erased(): void
    {
        [$customer] = $this->tenant(WorkspacePlanTier::Core, 'Clean Studio', 'Clean Workspace');
        $user = $customer->user;
        $email = $user->email;
        $workspaceId = (int) DB::table('workspaces')->where('owner_user_id', $user->id)->value('id');

        // A shared record that someone else relies on names this user, so the
        // user row cannot be erased without breaking it.
        $currency = DB::table('currencies')->insertGetId(['uid' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $user->id, 'name' => 'Shared Dollar', 'code' => 'SHD', 'format' => '${PRICE}', 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $before = $this->ownerFigures();

        $this->permanentlyDelete($user)->assertSessionHas('status', 'success');

        $closure = PlatformAccountClosure::where('user_uid', $user->uid)->firstOrFail();
        $this->assertSame('deleted', $closure->state->value);
        $this->assertSame('deleted_anonymized', $closure->outcome);
        $this->assertSame($user->id, (int) DB::table('currencies')->where('id', $currency)->value('user_id'), 'the other owner\'s record still resolves');
        $this->assertNotSame($email, DB::table('users')->where('id', $user->id)->value('email'));
        $this->assertSame(0, DB::table('workspaces')->where('id', $workspaceId)->count(), 'what the account owned is erased');
        $this->assertSame([], $this->residualIdentity($email));

        $after = $this->ownerFigures();
        $this->assertSame($before['users'] - 1, $after['users']);
        $this->assertSame($before['workspaces'] - 1, $after['workspaces']);
        $this->assertSame(1, DB::table('platform_account_exclusions')->where('subject_type', 'user')->where('subject_id', $user->id)->count());
    }

    public function test_every_anonymization_column_exists_in_the_schema(): void
    {
        $reflection = new \ReflectionClassConstant(AccountRecordGraph::class, 'IDENTITY_COLUMNS');

        foreach ($reflection->getValue() as $table => $columns) {
            $this->assertTrue(Schema::hasTable($table), $table);

            foreach ($columns as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), $table . '.' . $column);
            }
        }
    }
}
