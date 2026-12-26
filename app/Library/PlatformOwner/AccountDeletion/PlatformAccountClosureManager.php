<?php

namespace App\Library\PlatformOwner\AccountDeletion;

use App\Events\Workspace\AgencyClientRelationshipTerminated;
use App\Listeners\AgencySeo\StopAgencySeoForUnlinkedClient;
use App\Enums\AgencyBilling\AgencyClientSubscriptionStatus;
use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Enums\PlatformOwner\AccountClosureState;
use App\Enums\Workspace\AgencyClientRelationshipStatus;
use App\Exceptions\AgencyBilling\AgencyBillingException;
use App\Exceptions\PlatformBilling\PlatformBillingException;
use App\Library\AgencyBilling\AgencyClientSubscriptionFinalizer;
use App\Library\AgencyBilling\AgencyStripeGateway;
use App\Library\AgencySeo\Google\GoogleSeoConnector;
use App\Library\GoogleAds\GoogleAdsConnectionManager;
use App\Library\BusinessEmail\BusinessEmailAccountManager;
use App\Library\Calendar\ExternalCalendar\ExternalCalendarConnectionManager;
use App\Library\GoogleBusinessProfile\GoogleBusinessProfileConnectionManager;
use App\Library\MetaAds\MetaAdsConnectionManager;
use App\Library\PlatformBilling\PlatformStripeGateway;
use App\Library\PlatformBilling\PlatformSubscriptionFinalizer;
use App\Library\PlatformOwner\PlatformAdminAuditLog;
use App\Library\PlatformOwner\PlatformOwnerAuthority;
use App\Library\Usage\UsageBillingCheckoutManager;
use App\Models\AdditionalBusinessSlotAgreement;
use App\Models\AgencyClientSubscription;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\Business;
use App\Models\BusinessEmailAccount;
use App\Models\BusinessGoogleConnection;
use App\Models\BusinessMetaConnection;
use App\Models\ExternalCalendarConnection;
use App\Models\PlatformAccountClosure;
use App\Models\PlatformSubscription;
use App\Models\User;
use App\Repositories\Contracts\AgencyClientWorkspaceRelationshipRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * THE one authority for deleting a customer account. Nothing else — no
 * controller, no legacy CustomerController — may remove a customer's user,
 * Workspaces or Businesses.
 *
 * WHY A LIFECYCLE AND NOT A TRANSACTION. Cancelling a Stripe subscription and
 * deleting local rows cannot be one atomic operation: the provider call can
 * succeed while the local write fails, or fail after Stripe acted. So the
 * operation is a durable, resumable state machine
 * (platform_account_closures), and every step is idempotent:
 *
 *   1. lock_down         ONE local transaction, BEFORE any provider call: the
 *                        account can no longer sign in; sessions and tokens are
 *                        revoked; every member's access to the owned Workspaces
 *                        is removed; Workspaces and Businesses go inactive;
 *                        paid activity is paused and auto-recharge disabled;
 *                        outreach, campaigns, schedules, automations, websites
 *                        and forms stop; Agency relationships end. Nothing
 *                        owned by anyone else moves. Whatever happens at the
 *                        provider afterwards, nobody can run billable work.
 *   2. cancel_billing    every subscription that could still charge is
 *                        cancelled THROUGH ITS PROVIDER GATEWAY (the provider
 *                        is read first, so an outcome that was uncertain is
 *                        converged, not repeated), and the confirmed result is
 *                        recorded ONLY through the authoritative finalizer. If
 *                        the finalizer fails the item stays pending and is
 *                        reconciled on retry; local status is never written
 *                        directly and a row is never deleted or relabelled.
 *   3. disconnect        provider connections (Google, Meta, mailbox, calendar).
 *   4. finalize          only when no provider or accounting prerequisite is
 *                        outstanding: either erase the account-owned rows
 *                        (no protected history) -> DELETED, or keep them
 *                        locked -> CLOSED. Otherwise the closure stays CLOSING
 *                        with a visible, actionable list of what is pending.
 *
 * "Complete" is only ever reported when the final state really is final.
 * A failed provider cancellation leaves CLOSING, never CLOSED/DELETED.
 */
class PlatformAccountClosureManager
{
    /**
     * The lease. A run renews it (heartbeat) before every external call and
     * every item, and every guarded write renews it too, so only a worker stuck
     * inside ONE operation for longer than this can lose it — and a worker that
     * has lost it is stopped at its next heartbeat (AccountClosureClaimLost) and
     * can write nothing further. Every provider call is bounded far below this
     * by the HTTP client timeouts.
     */
    private const CLAIM_SECONDS = 300;

    public function __construct(
        private readonly PlatformOwnerAuthority $authority,
        private readonly PlatformAdminAuditLog $audit,
        private readonly PlatformAccountAssessor $assessor,
        private readonly AccountRecordGraph $graph,
    ) {
    }

    /**
     * Initiate (or resume, or re-confirm as already done) the deletion of one
     * customer account.
     *
     * @throws AccountClosureRefused  nothing was changed
     */
    public function request(int $actorId, string $targetUid, string $typedEmail, string $reason, string $fingerprint): PlatformAccountClosure
    {
        $this->authority->assertAdministrator($actorId);

        $reason = trim($reason);

        if (mb_strlen($reason) < 3) {
            throw new AccountClosureRefused(__('Say why (at least 3 characters).'));
        }

        $user = User::query()->where('uid', $targetUid)->first();

        if ($user === null) {
            $tombstone = PlatformAccountClosure::query()->where('user_uid', $targetUid)->first();

            if ($tombstone !== null) {
                // A repeated request for an account that is already gone.
                return $tombstone;
            }

            throw new AccountClosureRefused(__('That account no longer exists.'));
        }

        if ($user->is_admin || (int) $user->id === $actorId) {
            throw new AccountClosureRefused(__('Administrator accounts, and your own account, can never be deleted here.'));
        }

        if (! hash_equals(mb_strtolower(trim($user->email)), mb_strtolower(trim($typedEmail)))) {
            throw new AccountClosureRefused(__('The typed email does not match this account.'));
        }

        $closure = PlatformAccountClosure::query()->where('user_uid', $user->uid)->first();

        if ($closure === null) {
            $assessment = $this->assessor->assess($user);

            if ($assessment['verdict'] === PlatformAccountAssessor::VERDICT_BLOCKED) {
                throw new AccountClosureRefused(__('Deletion is blocked for this account: :r', ['r' => implode(' ', $assessment['reasons'])]));
            }

            if (! hash_equals($assessment['fingerprint'], $fingerprint)) {
                throw new AccountClosureRefused(__('This account changed after you reviewed it. Review the updated impact and confirm again.'));
            }

            $closure = $this->open($actorId, $user, $reason, $assessment);
        }

        return $this->advance($closure);
    }

    /**
     * "Permanently delete account": the login and the email address are released
     * and everything the account owns is erased. Where protected financial
     * history exists it is retained, anonymized, and the account stops counting
     * as a signup, customer, trial or conversion. Works on an active account and
     * on one that was already closed.
     *
     * Every refusal that protects other people still applies (administrators,
     * the acting user, a mismatched email, a stale review, a blocked graph), and
     * outstanding provider obligations keep the closure PENDING with the actual
     * blocker and a retry. Once the login has been released, every later step
     * and every retry is scoped by the account's stable ids, so a retry after
     * the email was given to another account cannot touch that account.
     *
     * @throws AccountClosureRefused  nothing was changed
     */
    public function requestPermanent(int $actorId, string $targetUid, string $typedEmail, string $reason, string $fingerprint): PlatformAccountClosure
    {
        $this->authority->assertAdministrator($actorId);

        $reason = trim($reason);

        if (mb_strlen($reason) < 3) {
            throw new AccountClosureRefused(__('Say why (at least 3 characters).'));
        }

        $closure = PlatformAccountClosure::query()->where('user_uid', $targetUid)->first();

        // The login is already released (or was erased by the earlier flow): only
        // the remaining cleanup, if any, can still run. Nothing here reads an
        // email, so it cannot reach whichever account holds that address now.
        if ($closure !== null && ($closure->released_at !== null || $closure->state === AccountClosureState::Deleted)) {
            return $this->advance($closure);
        }

        $user = User::query()->where('uid', $targetUid)->first();

        if ($user === null) {
            throw new AccountClosureRefused(__('That account no longer exists.'));
        }

        if ($user->is_admin || (int) $user->id === $actorId) {
            throw new AccountClosureRefused(__('Administrator accounts, and your own account, can never be deleted here.'));
        }

        if (! hash_equals(mb_strtolower(trim($user->email)), mb_strtolower(trim($typedEmail)))) {
            throw new AccountClosureRefused(__('The typed email does not match this account.'));
        }

        $assessment = $this->assessor->assess($user);

        if ($assessment['verdict'] === PlatformAccountAssessor::VERDICT_BLOCKED) {
            throw new AccountClosureRefused(__('Deletion is blocked for this account: :r', ['r' => implode(' ', $assessment['reasons'])]));
        }

        if (! hash_equals($assessment['fingerprint'], $fingerprint)) {
            throw new AccountClosureRefused(__('This account changed after you reviewed it. Review the updated impact and confirm again.'));
        }

        $scope = $this->scopeOf($user);

        if ($closure === null) {
            $closure = $this->open($actorId, $user, $reason, $assessment, 'permanent', $scope);
        } else {
            // A closing or already-closed account being deleted for good.
            DB::table('platform_account_closures')->where('id', $closure->id)->update([
                'mode' => 'permanent',
                'scope' => json_encode($scope),
                'reason' => $reason,
                'requested_by_user_id' => $actorId,
                'state' => AccountClosureState::Closing->value,
                'outcome' => null,
                'completed_at' => null,
                'updated_at' => now(),
            ]);
            $closure->refresh();
            $this->audit->record($actorId, 'user.permanent_deletion_requested', 'user', $user->uid, 'Requested permanent deletion of an already ' . ($assessment['closure']['state'] ?? 'closing') . ' account', $reason);
        }

        return $this->advance($closure);
    }

    /**
     * The account's stable ids, captured before anything is removed.
     *
     * @return array{user_id: int, workspace_ids: array<int, int>, business_ids: array<int, int>, files: array<int, array{disk: string, path: string}>}
     */
    private function scopeOf(User $user): array
    {
        $workspaceIds = DB::table('workspaces')->where('owner_user_id', $user->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $businessIds = $workspaceIds === [] ? [] : DB::table('businesses')->whereIn('workspace_id', $workspaceIds)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return ['user_id' => (int) $user->id, 'workspace_ids' => $workspaceIds, 'business_ids' => $businessIds, 'files' => []];
    }

    /**
     * Resume an unfinished closure (the Retry button and the scheduled sweep).
     * $actorId null is the scheduled sweep, which acts under the authority of
     * whoever requested the closure, re-checked below.
     */
    public function resume(string $closureUid, ?int $actorId = null): PlatformAccountClosure
    {
        $closure = PlatformAccountClosure::query()->where('uid', $closureUid)->firstOrFail();

        if ($actorId !== null) {
            $this->authority->assertAdministrator($actorId);
        }

        return $this->advance($closure);
    }

    /**
     * Run every outstanding step once. Safe to call repeatedly and
     * concurrently: only one run holds the claim.
     */
    public function advance(PlatformAccountClosure $closure): PlatformAccountClosure
    {
        $claimed = $this->claim($closure);

        if ($claimed === null) {
            // Already final, or another run holds the lease: report the current row.
            return $closure->refresh();
        }

        $closure = $claimed;

        try {
            $this->run($closure);
        } catch (AccountClosureClaimLost) {
            // Another worker took over after this one stalled. Write nothing.
            Log::warning('account-closure.claim-lost', ['closure' => $closure->uid]);
        } catch (Throwable $e) {
            report($e);

            try {
                $this->record($closure, 'run', 'failed', 'The run stopped on an unexpected error; it will be retried.');
                $this->write($closure, ['last_error' => 'Unexpected error: ' . class_basename($e)]);
            } catch (AccountClosureClaimLost) {
            }
        } finally {
            // Release only OUR lease; a successor's is left alone.
            DB::table('platform_account_closures')
                ->where('id', $closure->id)->where('claim_token', $closure->claim_token)
                ->update(['claimed_at' => null, 'claim_token' => null]);
        }

        return $closure->refresh();
    }

    // -- the lifecycle ----------------------------------------------------------

    private function run(PlatformAccountClosure $closure): void
    {
        $this->heartbeat($closure);

        // Re-check authority and identity immediately before acting, every run.
        $this->authority->assertAdministrator((int) $closure->requested_by_user_id);

        if ($closure->mode === 'permanent' && $closure->released_at !== null) {
            // The login is already released. Only stored-file cleanup can remain,
            // and it is driven by the paths recorded in the closure's own scope.
            $this->completeRelease($closure);

            return;
        }

        $user = User::query()->where('uid', $closure->user_uid)->first();

        if ($user === null) {
            // The row is gone but the closure never recorded it (a crash after the
            // purge commit): the purge transaction also marks the closure Deleted,
            // so this is only reachable if the user vanished some other way.
            $this->write($closure, ['state' => AccountClosureState::Deleted, 'outcome' => 'deleted', 'completed_at' => now(), 'pending_items' => [], 'last_error' => null]);

            return;
        }

        if ($user->is_admin || (int) $user->id === (int) $closure->requested_by_user_id) {
            throw new AccountClosureRefused('Administrator or acting accounts can never be closed.');
        }

        $this->lockDown($closure, $user);

        $pending = [];
        $pending = array_merge($pending, $this->cancelBilling($closure, $user));
        $pending = array_merge($pending, $this->disconnectExternal($closure, $user));

        $this->finalize($closure, $user, $pending);
    }

    private function open(int $actorId, User $user, string $reason, array $assessment, string $mode = 'close', ?array $scope = null): PlatformAccountClosure
    {
        try {
            $closure = PlatformAccountClosure::create([
                'user_id' => $user->id,
                'user_uid' => $user->uid,
                'user_email' => $user->email,
                'user_name' => trim($user->first_name . ' ' . $user->last_name) ?: null,
                'requested_by_user_id' => $actorId,
                'reason' => $reason,
                'state' => AccountClosureState::Closing,
                'mode' => $mode,
                'scope' => $scope,
                'preflight' => $assessment,
                'steps' => [],
                'pending_items' => [],
            ]);
        } catch (QueryException $e) {
            // Two requests raced; user_uid is unique, so they converge on one row.
            $existing = PlatformAccountClosure::query()->where('user_uid', $user->uid)->first();

            if ($existing === null) {
                throw $e;
            }

            return $existing;
        }

        $this->audit->record($actorId, $mode === 'permanent' ? 'user.permanent_deletion_requested' : 'user.deletion_requested', 'user', $user->uid, 'Requested ' . ($mode === 'permanent' ? 'permanent ' : '') . 'deletion of ' . $user->email . ' (' . $assessment['verdict'] . ')', $reason, ['verdict' => $assessment['verdict']]);

        return $closure;
    }

    private function claim(PlatformAccountClosure $closure): ?PlatformAccountClosure
    {
        $uid = $closure->uid;

        return DB::transaction(function () use ($uid) {
            $locked = PlatformAccountClosure::query()->where('uid', $uid)->lockForUpdate()->first();

            if ($locked === null || $locked->state->isFinal()) {
                return null;
            }

            if ($locked->claim_token !== null && $locked->claimed_at !== null && $locked->claimed_at->gt(now()->subSeconds(self::CLAIM_SECONDS))) {
                return null;
            }

            $token = (string) Str::uuid();

            DB::table('platform_account_closures')->where('id', $locked->id)->update([
                'claim_token' => $token,
                'claimed_at' => now(),
                'last_attempt_at' => now(),
                'attempts' => $locked->attempts + 1,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Renew the lease, or stop. Called before every external call and item.
     *
     * @throws AccountClosureClaimLost
     */
    private function heartbeat(PlatformAccountClosure $closure): void
    {
        $this->guarded($closure, fn ($query) => $query->update(['claimed_at' => now()]));
    }

    /**
     * Every write the lease-holder makes goes through here: it is applied only
     * while this run still holds the lease, and it renews the lease.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws AccountClosureClaimLost
     */
    private function write(PlatformAccountClosure $closure, array $attributes): void
    {
        $row = $attributes;

        foreach (['preflight', 'steps', 'pending_items', 'scope'] as $json) {
            if (array_key_exists($json, $row) && $row[$json] !== null) {
                $row[$json] = json_encode($row[$json]);
            }
        }

        if (($row['state'] ?? null) instanceof AccountClosureState) {
            $row['state'] = $row['state']->value;
        }

        $row['claimed_at'] = now();
        $row['updated_at'] = now();

        $this->guarded($closure, fn ($query) => $query->update($row));

        $closure->forceFill($attributes)->syncOriginal();
    }

    /**
     * @throws AccountClosureClaimLost
     */
    private function guarded(PlatformAccountClosure $closure, callable $do): void
    {
        $query = fn () => DB::table('platform_account_closures')->where('id', $closure->id)->where('claim_token', $closure->claim_token);

        // MySQL reports 0 changed rows for an identical update, so a zero is only
        // "lost" if the lease row itself is gone.
        if ($do($query()) === 0 && ! $query()->exists()) {
            throw new AccountClosureClaimLost();
        }
    }

    // -- step 1 -----------------------------------------------------------------

    /**
     * Everything that must be true before the first provider call, applied in
     * ONE transaction so it is all-or-nothing and idempotent.
     */
    private function lockDown(PlatformAccountClosure $closure, User $user): void
    {
        $actorId = (int) $closure->requested_by_user_id;

        DB::transaction(function () use ($user, $actorId, $closure) {
            $user->forceFill([
                'status' => false,
                'password_changed_at' => now(),
                'remember_token' => null,
                'api_token' => null,
            ])->save();

            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }

            if (Schema::hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $user->id)->delete();
            }

            DB::table('view_as_sessions')->where('actor_user_id', $user->id)->delete();

            $owned = fn ($q) => $q->select('id')->from('workspaces')->where('owner_user_id', $user->id);

            // Their seats in other people's Workspaces. Those Workspaces are untouched.
            DB::table('workspace_memberships')->where('user_id', $user->id)->whereNotIn('workspace_id', $owned)
                ->update(['is_active' => false, 'updated_at' => now()]);

            // Per-user legacy work.
            DB::table('campaigns')->where('user_id', $user->id)->whereIn('status', PlatformAccountAssessor::RUNNING_CAMPAIGN_STATUSES)
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
            DB::table('automations')->where('user_id', $user->id)->where('status', 'active')
                ->update(['status' => 'inactive', 'updated_at' => now()]);
            DB::table('schedule_messages')->where('user_id', $user->id)->where('schedule_on', '>=', now()->subMinutes(3))->delete();

            $workspaceIds = DB::table('workspaces')->where('owner_user_id', $user->id)->pluck('id')->all();

            if ($workspaceIds === []) {
                return;
            }

            $businessIds = DB::table('businesses')->whereIn('workspace_id', $workspaceIds)->pluck('id')->all();

            // Every member of every owned Workspace, then the Workspace and its Businesses.
            DB::table('workspace_memberships')->whereIn('workspace_id', $workspaceIds)->update(['is_active' => false, 'updated_at' => now()]);
            DB::table('workspaces')->whereIn('id', $workspaceIds)->update(['is_active' => false, 'updated_at' => now()]);
            DB::table('businesses')->whereIn('workspace_id', $workspaceIds)->where('status', '!=', 'inactive')->update(['status' => 'inactive', 'updated_at' => now()]);

            foreach ($workspaceIds as $workspaceId) {
                DB::table('workspace_usage_controls')->updateOrInsert(
                    ['workspace_id' => $workspaceId],
                    ['paid_activity_paused_at' => now(), 'paid_activity_paused_by_user_id' => $actorId, 'updated_at' => now(), 'created_at' => now()],
                );
            }

            if ($businessIds !== []) {
                DB::table('business_usage_wallets')->whereIn('business_id', $businessIds)->where('auto_recharge_enabled', true)
                    ->update(['auto_recharge_enabled' => false, 'updated_at' => now()]);
                DB::table('automation_workflows')->whereIn('business_id', $businessIds)->where('status', 'published')->update(['status' => 'paused', 'updated_at' => now()]);
                DB::table('websites')->whereIn('business_id', $businessIds)->where('status', 'published')->update(['status' => 'archived', 'updated_at' => now()]);
                DB::table('form_deployments')->whereIn('form_id', fn ($q) => $q->select('id')->from('forms')->whereIn('business_id', $businessIds))->update(['is_enabled' => false, 'updated_at' => now()]);
            }

            DB::table('agency_prospect_campaigns')->whereIn('workspace_id', $workspaceIds)->where('status', 'active')->update(['status' => 'paused', 'updated_at' => now()]);
            DB::table('agency_prospects')->whereIn('workspace_id', $workspaceIds)->where('status', 'active')->update(['status' => 'stopped', 'updated_at' => now()]);

            // Standing approvals to spend or send end now: both the Agency's own
            // approvals and approvals about these Businesses, linked or not.
            DB::table('agency_seo_authorizations')->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereIn('agency_workspace_id', $workspaceIds)->orWhereIn('business_id', $businessIds))
                ->update(['revoked_at' => now()]);

            $this->terminateRelationships($workspaceIds, $actorId, $closure);
        });

        $this->record($closure, 'lock_down', 'done', 'Sign-in, sessions, tokens, member access, Workspaces, Businesses, paid activity, campaigns, schedules, automations, outreach, websites and Agency relationships stopped.');
    }

    // -- step 2 -----------------------------------------------------------------

    /**
     * @return array<int, string> outstanding items
     */
    private function cancelBilling(PlatformAccountClosure $closure, User $user): array
    {
        $pending = [];
        $this->heartbeat($closure);
        $workspaceIds = DB::table('workspaces')->where('owner_user_id', $user->id)->pluck('id')->all();

        if ($workspaceIds === []) {
            $this->record($closure, 'cancel_billing', 'done', 'No Workspaces, so no subscriptions.');

            return [];
        }

        foreach (PlatformSubscription::query()->whereIn('workspace_id', $workspaceIds)->get() as $sub) {
            if (! $this->assessor->platformSubscriptionIsLive($sub)) {
                continue;
            }

            $this->heartbeat($closure);

            try {
                $this->cancelPlatformSubscription($closure, $sub);
            } catch (AccountClosureClaimLost $e) {
                throw $e;
            } catch (AccountClosureReconciliationPending) {
                $pending[] = 'Platform subscription ' . $sub->uid . ' is cancelled at the payment provider, but recording that locally failed; it will be reconciled on retry.';
            } catch (Throwable $e) {
                report($e);
                $pending[] = 'Platform subscription ' . $sub->uid . ' could not be cancelled with the payment provider yet; it will be retried. It may still be charging.';
            }
        }

        $agency = app(AgencyStripeGateway::class);

        foreach (AgencyClientSubscription::query()
            ->where(fn ($q) => $q->whereIn('client_workspace_id', $workspaceIds)->orWhereIn('agency_workspace_id', $workspaceIds))
            ->get() as $sub) {
            if (! $this->assessor->agencySubscriptionIsLive($sub)) {
                continue;
            }

            if ((string) $sub->connected_account_id === '') {
                $pending[] = 'Agency client subscription ' . $sub->uid . ' has no connected account recorded; it cannot be cancelled automatically and may still be charging.';

                continue;
            }

            $this->heartbeat($closure);

            try {
                $this->cancelAgencySubscription($closure, $agency, $sub);
            } catch (AccountClosureClaimLost $e) {
                throw $e;
            } catch (AccountClosureReconciliationPending) {
                $pending[] = 'Agency client subscription ' . $sub->uid . ' is cancelled at the payment provider, but recording that locally failed; it will be reconciled on retry.';
            } catch (Throwable $e) {
                report($e);
                $pending[] = 'Agency client subscription ' . $sub->uid . ' could not be cancelled with the payment provider yet; it will be retried. It may still be charging.';
            }
        }

        foreach (AdditionalBusinessSlotAgreement::query()->whereIn('workspace_id', $workspaceIds)->get() as $agreement) {
            if (! $this->assessor->slotAgreementIsCharging($agreement)) {
                continue;
            }

            $this->heartbeat($closure);

            try {
                app(UsageBillingCheckoutManager::class)->requestSlotAgreementCancellation($agreement, (int) $closure->requested_by_user_id, 'Account closure: ' . $closure->reason);
            } catch (Throwable $e) {
                report($e);
                $pending[] = 'Slot agreement #' . $agreement->id . ' could not be set to stop renewing yet; it will be retried.';
            }
        }

        $this->record($closure, 'cancel_billing', $pending === [] ? 'done' : 'pending', $pending === [] ? 'No subscription can still charge.' : count($pending) . ' billing item(s) outstanding.');

        return $pending;
    }

    private function cancelPlatformSubscription(PlatformAccountClosure $closure, PlatformSubscription $sub): void
    {
        $gateway = app(PlatformStripeGateway::class);
        $id = (string) $sub->provider_subscription_id;

        // Read the authority first: if an earlier attempt's outcome was uncertain
        // the provider may already have cancelled it.
        $snapshot = $gateway->retrieveSubscription($id);

        if (! $snapshot->status->isTerminal()) {
            $snapshot = $gateway->cancelSubscriptionNow($id, 'account-closure:' . $closure->uid . ':platform:' . $sub->uid);
        }

        if (! $snapshot->status->isTerminal()) {
            throw PlatformBillingException::because(PlatformBillingException::PROVIDER_FAILED);
        }

        // The provider has ended it. Record that ONLY through the authoritative
        // finalizer; if it cannot, stay pending (the retry re-reads the provider,
        // sees it ended, and reconciles without cancelling again).
        try {
            app(PlatformSubscriptionFinalizer::class)->apply($sub, $snapshot);
            $sub->refresh();
        } catch (Throwable $e) {
            report($e);

            throw new AccountClosureReconciliationPending('platform', 0, $e);
        }

        if ($this->assessor->platformSubscriptionIsLive($sub)) {
            throw new AccountClosureReconciliationPending('platform');
        }
    }

    private function cancelAgencySubscription(PlatformAccountClosure $closure, AgencyStripeGateway $gateway, AgencyClientSubscription $sub): void
    {
        $account = (string) $sub->connected_account_id;
        $id = (string) $sub->provider_subscription_id;
        $ended = fn ($snapshot) => in_array($snapshot->status, [AgencyClientSubscriptionStatus::Canceled, AgencyClientSubscriptionStatus::IncompleteExpired], true);

        $snapshot = $gateway->retrieveSubscription($account, $id);

        if (! $ended($snapshot)) {
            $snapshot = $gateway->cancelSubscriptionNow($account, $id, 'account-closure:' . $closure->uid . ':agency:' . $sub->uid);
        }

        if (! $ended($snapshot)) {
            throw AgencyBillingException::because(AgencyBillingException::PROVIDER_FAILED);
        }

        try {
            app(AgencyClientSubscriptionFinalizer::class)->apply($sub, $snapshot);
            $sub->refresh();
        } catch (Throwable $e) {
            report($e);

            throw new AccountClosureReconciliationPending('agency', 0, $e);
        }

        if ($this->assessor->agencySubscriptionIsLive($sub)) {
            throw new AccountClosureReconciliationPending('agency');
        }
    }

    // -- step 3 -----------------------------------------------------------------

    /**
     * Provider connections. Local lockdown already happened; these are the
     * external revocations, each retryable on its own.
     *
     * @return array<int, string> outstanding items
     */
    private function disconnectExternal(PlatformAccountClosure $closure, User $user): array
    {
        $pending = [];
        $actorId = (int) $closure->requested_by_user_id;
        $workspaceIds = DB::table('workspaces')->where('owner_user_id', $user->id)->pluck('id')->all();
        $businessIds = $workspaceIds === [] ? [] : DB::table('businesses')->whereIn('workspace_id', $workspaceIds)->pluck('id')->all();

        if ($businessIds !== []) {
            $pending = array_merge($pending, $this->disconnectProviders($closure, $businessIds, $actorId));
        }

        foreach (ExternalCalendarConnection::query()->where('user_id', $user->id)->whereIn('state', ['pending', 'active'])->get() as $connection) {
            $this->heartbeat($closure);

            try {
                app(ExternalCalendarConnectionManager::class)->disconnect($connection, $actorId);
            } catch (Throwable $e) {
                report($e);
                $pending[] = 'A calendar connection could not be disconnected yet; it will be retried.';
            }
        }

        $this->record($closure, 'disconnect', $pending === [] ? 'done' : 'pending', $pending === [] ? 'Provider connections disconnected.' : count($pending) . ' item(s) outstanding.');

        return $pending;
    }

    /**
     * @param  array<int, int>  $workspaceIds
     */
    private function terminateRelationships(array $workspaceIds, int $actorId, PlatformAccountClosure $closure): void
    {
        $repository = app(AgencyClientWorkspaceRelationshipRepository::class);

        $relationships = AgencyClientWorkspaceRelationship::query()
            ->where('status', AgencyClientRelationshipStatus::Active->value)
            ->where(fn ($q) => $q->whereIn('agency_workspace_id', $workspaceIds)->orWhereIn('client_workspace_id', $workspaceIds))
            ->get();

        foreach ($relationships as $relationship) {
            $reason = 'Account closure ' . $closure->user_uid;
            $repository->markTerminated($relationship, $actorId, $reason);

            // The repository fires no unlink event, so the same cleanup is run here, now, while the rows that name
            // the Agency's queued work still exist: approved posts go back to draft and its automations stop.
            app(StopAgencySeoForUnlinkedClient::class)->handle(new AgencyClientRelationshipTerminated(
                (int) $relationship->id, (int) $relationship->agency_workspace_id, (int) $relationship->client_workspace_id, $actorId, $reason,
            ));
        }
    }

    /**
     * @param  array<int, int>  $businessIds
     * @return array<int, string>
     */
    private function disconnectProviders(PlatformAccountClosure $closure, array $businessIds, int $actorId): array
    {
        $pending = [];

        foreach (BusinessGoogleConnection::query()->whereIn('product', array_column(GoogleConnectionProduct::cases(), 'value'))
            ->whereIn('business_id', $businessIds)->whereIn('state', ['pending', 'active'])->get() as $connection) {
            $this->heartbeat($closure);

            try {
                // One table holds several Google products, and each one's own
                // manager is the only thing allowed to destroy its grant.
                match ($connection->product) {
                    GoogleConnectionProduct::BusinessProfile => app(GoogleBusinessProfileConnectionManager::class)->disconnect($connection, $actorId),
                    GoogleConnectionProduct::GoogleAds => app(GoogleAdsConnectionManager::class)->disconnect($connection, $actorId),
                    GoogleConnectionProduct::SearchConsole, GoogleConnectionProduct::Analytics => app(GoogleSeoConnector::class)
                        ->disconnect(Business::query()->findOrFail($connection->business_id), $connection->product),
                };
            } catch (Throwable $e) {
                report($e);
                $pending[] = 'A Google connection could not be disconnected yet; it will be retried.';
            }
        }

        foreach (BusinessMetaConnection::query()->whereIn('business_id', $businessIds)->whereIn('state', ['pending', 'active'])->get() as $connection) {
            $this->heartbeat($closure);

            try {
                app(MetaAdsConnectionManager::class)->disconnect($connection, $actorId);
            } catch (Throwable $e) {
                report($e);
                $pending[] = 'A Meta connection could not be disconnected yet; it will be retried.';
            }
        }

        foreach (BusinessEmailAccount::query()->whereIn('business_id', $businessIds)->whereIn('state', ['pending', 'active'])->get() as $account) {
            $this->heartbeat($closure);

            try {
                app(BusinessEmailAccountManager::class)->disconnect($account);
            } catch (Throwable $e) {
                report($e);
                $pending[] = 'A connected mailbox could not be disconnected yet; it will be retried.';
            }
        }

        return $pending;
    }

    // -- step 4 -----------------------------------------------------------------

    /**
     * @param  array<int, string>  $pending
     */
    private function finalize(PlatformAccountClosure $closure, User $user, array $pending): void
    {
        $this->heartbeat($closure);
        $assessment = $this->assessor->assess($user);

        if ($assessment['connected_services']['carrier_numbers'] > 0) {
            $pending[] = $assessment['connected_services']['carrier_numbers'] . ' messaging number(s) are still held at the carrier. Release them through the Messaging Numbers lifecycle, then retry.';
        }

        if ($assessment['billing_commitments']['charging'] > 0 && $pending === []) {
            // Defence in depth: the assessor still sees something able to charge.
            $pending[] = 'A subscription or agreement is still able to charge; it will be retried.';
        }

        if ($pending !== []) {
            $this->write($closure, [
                'pending_items' => array_values(array_unique($pending)),
                'last_error' => implode(' ', array_values(array_unique($pending))),
            ]);

            $this->record($closure, 'finalize', 'pending', 'Waiting on provider or accounting prerequisites.');
            $this->audit->record((int) $closure->requested_by_user_id, 'user.closure_pending', 'user', $user->uid, 'Closure of ' . $user->email . ' is pending: ' . count($pending) . ' item(s) outstanding');

            return;
        }

        if ($closure->mode === 'permanent') {
            $this->releasePermanently($closure, $user);

            return;
        }

        if ($assessment['verdict'] === PlatformAccountAssessor::VERDICT_DELETE) {
            $this->erase($closure, $user);

            return;
        }

        $this->write($closure, [
            'state' => AccountClosureState::Closed,
            'outcome' => 'closed_retained',
            'pending_items' => [],
            'last_error' => null,
            'completed_at' => now(),
        ]);

        $this->record($closure, 'finalize', 'done', 'Account closed. Protected records are retained, locked.');
        $this->audit->record((int) $closure->requested_by_user_id, 'user.closed', 'user', $user->uid, 'Closed ' . $user->email . '; protected records retained', $closure->reason, ['retained' => array_column($assessment['protected_records'], 'label')]);
    }

    private function erase(PlatformAccountClosure $closure, User $user): void
    {
        $userId = (int) $user->id;
        $uid = (string) $user->uid;
        $email = (string) $user->email;
        $files = [];

        try {
            DB::transaction(function () use ($closure, $userId, $email, &$files) {
                // The destructive step re-proves, under a row lock, that this run
                // STILL holds the lease: a worker that stalled and was replaced can
                // never erase.
                $held = PlatformAccountClosure::query()->whereKey($closure->id)->where('claim_token', $closure->claim_token)->lockForUpdate()->exists();

                if (! $held) {
                    throw new AccountClosureClaimLost();
                }

                // Re-derive inside the transaction: ownership is checked against
                // the database at the instant of deletion, not the earlier read.
                $workspaceIds = DB::table('workspaces')->where('owner_user_id', $userId)->pluck('id')->map(fn ($id) => (int) $id)->all();
                $this->graph->forgetOwnerAlerts((string) $closure->user_uid, $workspaceIds);
                $selection = $this->graph->discover($userId, $workspaceIds);

                if ($selection->blockers !== [] || $selection->unsupported !== [] || $this->graph->protectedRecords($selection) !== []) {
                    throw new AccountClosureRefused('Protected or external records appeared; the account can no longer be erased.');
                }

                $files = $this->graph->files($selection);
                $this->graph->purge($selection);

                foreach (['password_resets', 'password_reset_tokens'] as $table) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->where('email', $email)->delete();
                    }
                }

                $this->write($closure, [
                    'state' => AccountClosureState::Deleted,
                    'outcome' => 'deleted',
                    'user_id' => null,
                    'pending_items' => [],
                    'last_error' => null,
                    'completed_at' => now(),
                    'preflight' => null,
                ]);
            }, 3);
        } catch (AccountClosureRefused $e) {
            // Became ineligible between the check and the lock: close instead.
            $this->write($closure, ['state' => AccountClosureState::Closed, 'outcome' => 'closed_retained', 'pending_items' => [], 'last_error' => null, 'completed_at' => now()]);
            $this->record($closure, 'finalize', 'done', $e->getMessage());

            return;
        }

        foreach ($files as $file) {
            try {
                Storage::disk($file['disk'])->delete($file['path']);
            } catch (Throwable $e) {
                Log::warning('account-closure.file-cleanup-failed', ['closure' => $closure->uid, 'disk' => $file['disk']]);
            }
        }

        $this->record($closure, 'finalize', 'done', 'Account and all account-owned data erased.');
        $this->audit->record((int) $closure->requested_by_user_id, 'user.deleted', 'user', $uid, 'Deleted ' . $email . ' and all account-owned data', $closure->reason);
    }

    // -- permanent deletion -----------------------------------------------------

    /**
     * ONE transaction releases the login and the email address, erases what may
     * be erased, anonymizes what must be retained, and records the account's
     * stable ids as excluded from analytics. The closure is NOT marked Deleted
     * here: that only happens in {@see completeRelease()}, once the stored files
     * the account owned are really gone.
     */
    private function releasePermanently(PlatformAccountClosure $closure, User $user): void
    {
        $userId = (int) $user->id;
        $uid = (string) $user->uid;
        $email = (string) $user->email;

        try {
            $name = trim((string) $closure->user_name);
            $identity = array_values(array_filter([$email, $name], fn ($v) => $v !== ''));

            DB::transaction(function () use ($closure, $userId, $uid, $email, $identity) {
                $held = PlatformAccountClosure::query()->whereKey($closure->id)->where('claim_token', $closure->claim_token)->lockForUpdate()->exists();

                if (! $held) {
                    throw new AccountClosureClaimLost();
                }

                $workspaceIds = DB::table('workspaces')->where('owner_user_id', $userId)->pluck('id')->map(fn ($id) => (int) $id)->all();
                $this->graph->forgetOwnerAlerts($uid, $workspaceIds);
                $selection = $this->graph->discover($userId, $workspaceIds);

                if ($selection->unsupported !== []) {
                    throw new AccountClosureRefused('The account owns data the deletion graph cannot enumerate safely (' . implode(', ', $selection->unsupported) . ').');
                }

                $retain = $this->graph->protectedRecords($selection) !== [] || $selection->blockers !== [];
                $files = [];
                $outcome = 'deleted';

                if (! $retain) {
                    $files = $this->graph->files($selection);
                    $this->graph->purge($selection);
                } else {
                    $keep = $this->graph->retainedRows($selection);
                    $doomed = $this->graph->withoutRetained($selection, $keep);
                    $files = $this->graph->files($doomed);
                    $this->graph->purge($selection, $doomed);
                    $this->graph->anonymize($keep, $uid);
                    $this->graph->scrubRetainedReferences($userId, array_keys($keep['workspaces'] ?? []), array_keys($keep['businesses'] ?? []));
                    $this->excludeFromAnalytics($closure, $keep);
                    $outcome = 'deleted_anonymized';
                }

                if (! $retain) {
                    $this->graph->scrubRetainedReferences($userId, [], []);
                }

                // A retained Agency relationship's termination note may quote the
                // address. Only rows of THIS account's Workspaces are touched.
                if ($workspaceIds !== []) {
                    foreach ($identity as $needle) {
                        DB::table('agency_client_workspace_relationships')
                            ->where(fn ($q) => $q->whereIn('agency_workspace_id', $workspaceIds)->orWhereIn('client_workspace_id', $workspaceIds))
                            ->where('termination_reason', 'like', '%' . addcslashes($needle, '%_\\') . '%')
                            ->update(['termination_reason' => 'Account closure ' . $uid]);
                    }
                }

                // The address is free from this instant. Anything that could
                // still let someone in through it goes in the same transaction:
                // password-reset links keyed by the address this account held.
                foreach (['password_resets', 'password_reset_tokens'] as $table) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->where('email', $email)->delete();
                    }
                }

                // The audit trail keeps what was done, not who the person was.
                $redacted = $this->redact((string) $closure->reason, $identity);
                DB::table('platform_admin_actions')->where('subject_type', 'user')->where('subject_ref', $uid)
                    ->update(['summary' => 'Account action (identity removed)', 'reason' => $redacted]);

                $scope = $closure->scope ?? [];
                $scope['files'] = array_values(array_unique(array_map('json_encode', $files)));

                // The closure record keeps its uid, the actor, timestamps and the
                // outcome; the original email and name are removed with the login.
                $this->write($closure, [
                    'user_email' => 'released-' . $closure->uid . '@deleted.invalid',
                    'user_name' => null,
                    'reason' => $redacted,
                    'outcome' => $outcome,
                    'scope' => $scope,
                    'user_id' => $retain ? $userId : null,
                    'released_at' => now(),
                    'pending_items' => [],
                    'last_error' => null,
                    'preflight' => null,
                ]);
            }, 3);
        } catch (AccountClosureRefused $e) {
            $this->write($closure, ['pending_items' => [$e->getMessage()], 'last_error' => $e->getMessage()]);
            $this->record($closure, 'finalize', 'pending', 'The account cannot be permanently deleted yet.');

            return;
        }

        PermanentlyDeletedAccounts::forgetCachedTotals();
        $this->record($closure, 'release', 'done', 'Login and email address released; account data erased or anonymized.');
        $this->completeRelease($closure->refresh());
    }

    /**
     * @param  array<int, string>  $needles
     */
    private function redact(string $text, array $needles): string
    {
        foreach ($needles as $needle) {
            $text = str_ireplace($needle, '[removed]', $text);
        }

        return $text;
    }

    /**
     * Stored files recorded in the closure's own scope, removed by path. A file
     * that cannot be removed keeps the closure PENDING with a retry; the account
     * is reported "Permanently deleted" only when nothing remains.
     */
    private function completeRelease(PlatformAccountClosure $closure): void
    {
        $this->heartbeat($closure);

        $scope = $closure->scope ?? [];
        $remaining = [];

        foreach ($scope['files'] ?? [] as $encoded) {
            $file = is_string($encoded) ? json_decode($encoded, true) : $encoded;

            if (! is_array($file) || ! isset($file['disk'], $file['path'])) {
                continue;
            }

            try {
                Storage::disk($file['disk'])->delete($file['path']);

                if (Storage::disk($file['disk'])->exists($file['path'])) {
                    throw new \RuntimeException('file still present');
                }
            } catch (Throwable $e) {
                Log::warning('account-closure.file-cleanup-failed', ['closure' => $closure->uid, 'disk' => $file['disk']]);
                $remaining[] = is_string($encoded) ? $encoded : json_encode($file);
            }
        }

        $scope['files'] = $remaining;

        if ($remaining !== []) {
            $pending = [count($remaining) . ' stored file(s) belonging to this account could not be deleted yet. The login and email address are already released; retry to finish.'];
            $this->write($closure, ['scope' => $scope, 'pending_items' => $pending, 'last_error' => $pending[0]]);
            $this->record($closure, 'cleanup', 'pending', 'Stored files remain.');

            return;
        }

        $this->write($closure, [
            'scope' => $scope,
            'state' => AccountClosureState::Deleted,
            'pending_items' => [],
            'last_error' => null,
            'completed_at' => now(),
        ]);

        $this->record($closure, 'cleanup', 'done', 'Permanently deleted.');
        $this->audit->record((int) $closure->requested_by_user_id, 'user.permanently_deleted', 'user', (string) $closure->user_uid, 'Permanently deleted an account (' . $closure->outcome . ')', $closure->reason);
    }

    /**
     * Record the retained rows' STABLE ids so the owner's signup, customer,
     * trial and conversion figures stop counting them.
     *
     * @param  array<string, array<int, bool>>  $keep
     */
    private function excludeFromAnalytics(PlatformAccountClosure $closure, array $keep): void
    {
        $now = now();
        $kinds = ['users' => PermanentlyDeletedAccounts::USER, 'workspaces' => PermanentlyDeletedAccounts::WORKSPACE, 'businesses' => PermanentlyDeletedAccounts::BUSINESS];

        foreach ($kinds as $table => $type) {
            foreach (array_keys($keep[$table] ?? []) as $id) {
                DB::table('platform_account_exclusions')->insertOrIgnore([
                    'closure_uid' => $closure->uid,
                    'subject_type' => $type,
                    'subject_id' => $id,
                    'created_at' => $now,
                ]);
            }
        }
    }

    // -- bookkeeping ------------------------------------------------------------

    private function record(PlatformAccountClosure $closure, string $step, string $status, string $detail): void
    {
        $steps = $closure->steps ?? [];
        $steps[$step] = ['status' => $status, 'detail' => $detail, 'at' => now()->toIso8601String()];
        $this->write($closure, ['steps' => $steps]);
    }
}
