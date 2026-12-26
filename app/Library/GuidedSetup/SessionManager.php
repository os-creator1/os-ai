<?php

namespace App\Library\GuidedSetup;

use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Library\Workspace\BusinessRouteAccess;
use App\Library\Business\BusinessLocationManager;
use App\Models\Business;
use App\Models\GuidedSetupMessage;
use App\Models\GuidedSetupSession;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Who may see and change a setup. A setup belongs to the person who started it; once it is tied to a Business it
 * also requires that person to still be allowed to change that Business. Agency drafts are open to anyone with
 * agency authority over the agency Workspace that made them.
 */
final class SessionManager
{
    public function __construct(
        private readonly BusinessLocationManager $access,
        private readonly EventLog $events,
    ) {
    }

    public function canAccess(User $actor, GuidedSetupSession $session): bool
    {
        if ($session->agency_workspace_id !== null && $session->business_id === null) {
            return $this->hasAgencyAuthority($actor, (int) $session->agency_workspace_id);
        }

        // An agency applying its own draft acts through its audited view of that one client Business.
        if ($session->agency_workspace_id !== null && $session->business_id !== null
            && app(BusinessRouteAccess::class)->viewedBusinessIdFor((int) $actor->id) === (int) $session->business_id) {
            return $this->hasAgencyAuthority($actor, (int) $session->agency_workspace_id);
        }

        if ((int) $session->user_id !== (int) $actor->id) {
            return false;
        }

        return $session->business_id === null
            || ($session->business !== null && $this->access->canManage((int) $actor->id, $session->business));
    }

    /** True when an agency is looking at a setup that has been handed to the client: consent stays theirs. */
    public function actingForClient(User $actor, GuidedSetupSession $session): bool
    {
        return $session->agency_workspace_id !== null && (int) $session->user_id !== (int) $actor->id;
    }

    /** Once the client changes an agency-prepared setup, it is theirs and the agency stops applying it. */
    public function noteClientAction(User $actor, GuidedSetupSession $session): void
    {
        if ($session->agency_workspace_id !== null && $session->business_id !== null
            && ! $this->actingForClient($actor, $session) && ! $this->hasAgencyAuthority($actor, (int) $session->agency_workspace_id)) {
            $this->events->once($session, 'claimed_by_client');
        }
    }

    public function hasAgencyAuthority(User $actor, int $workspaceId): bool
    {
        $workspace = Workspace::query()->find($workspaceId);

        return $workspace !== null
            && app(AgencyClientRelationshipManager::class)->actorHasAgencyAuthority((int) $actor->id, $workspace);
    }

    /** @return \Illuminate\Support\Collection<int, Workspace> workspaces whose client setups this person may prepare */
    public function agencyWorkspacesFor(User $actor): \Illuminate\Support\Collection
    {
        return Workspace::query()->whereIn('id', $this->businessesFor($actor)->pluck('workspace_id'))->get()
            ->filter(fn (Workspace $w) => $this->hasAgencyAuthority($actor, (int) $w->id)
                && app(AgencyClientRelationshipManager::class)->agencyWorkspaceHasManagementEligibility($w))->values();
    }

    /** @throws AuthorizationException */
    public function find(User $actor, string $uid): GuidedSetupSession
    {
        $session = GuidedSetupSession::query()->where('uid', $uid)->first();

        if ($session === null || ! $this->canAccess($actor, $session)) {
            throw new AuthorizationException('That setup is not available.');
        }

        return $session;
    }

    /** @return Collection<int, Business> the Businesses this person may set up (owner or admin authority) */
    public function businessesFor(User $actor): Collection
    {
        $workspaceIds = Workspace::query()->where('owner_user_id', $actor->id)->pluck('id')
            ->merge(\App\Models\WorkspaceMembership::query()->where('user_id', $actor->id)->where('is_active', true)->pluck('workspace_id'));

        return Business::query()->whereIn('workspace_id', $workspaceIds->unique()->values())->orderBy('id')->limit(100)->get()
            ->filter(fn (Business $b) => $this->access->canManage((int) $actor->id, $b))->values();
    }

    /** The person's own open setup for this Business (or their one not yet tied to a Business). */
    public function current(User $actor, ?Business $business): ?GuidedSetupSession
    {
        return GuidedSetupSession::query()
            ->where('user_id', $actor->id)
            // Agency drafts are not the person's own setup until the client has taken one over.
            ->where(fn ($q) => $q->whereNull('agency_workspace_id')->orWhereNotNull('shared_with_workspace_id'))
            ->where('status', '!=', GuidedSetupSession::ABANDONED)
            ->when($business !== null, fn ($q) => $q->where('business_id', $business->id), fn ($q) => $q->whereNull('business_id'))
            ->latest('id')
            ->first();
    }

    /** Resume the open setup, or start one. Starting twice never makes two. */
    public function start(User $actor, ?Business $business): GuidedSetupSession
    {
        if ($business !== null && ! $this->access->canManage((int) $actor->id, $business)) {
            throw new AuthorizationException('Only the account owner or an account admin can set up this business.');
        }

        return \Illuminate\Support\Facades\Cache::lock('guided-setup:start:'.$actor->id, 10)->block(5, function () use ($actor, $business) {
            $existing = $this->current($actor, $business);

            if ($existing !== null) {
                return $existing;
            }

            $session = GuidedSetupSession::create([
                'user_id' => $actor->id,
                'business_id' => $business?->id,
                'status' => GuidedSetupSession::OPEN,
                'step' => 'discover',
                'website_url' => $business?->website_url,
                'started_at' => now(),
                'last_activity_at' => now(),
            ]);

            $this->events->record($session, 'started', ['existing_business' => $business !== null]);
            app(Playbooks\IndustryInference::class)->apply($session);
            $this->say($session, "Let's set up your business. What's your website?", 'welcome');

            return $session;
        });
    }

    public function say(GuidedSetupSession $session, string $body, string $kind = 'text', array $payload = []): GuidedSetupMessage
    {
        return $this->message($session, 'assistant', $body, $kind, $payload);
    }

    /** A client message id makes a retried or double-clicked send harmless: the second one returns null. */
    public function hear(GuidedSetupSession $session, string $body, ?string $clientMessageId = null): ?GuidedSetupMessage
    {
        try {
            return $this->message($session, 'user', $body, 'text', [], $clientMessageId);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function message(GuidedSetupSession $session, string $role, string $body, string $kind, array $payload, ?string $clientMessageId = null): GuidedSetupMessage
    {
        $session->forceFill(['last_activity_at' => now()])->save();

        return GuidedSetupMessage::create([
            'session_id' => $session->id,
            'role' => $role,
            'kind' => $kind,
            'body' => mb_substr($body, 0, 4000),
            'payload' => $payload === [] ? null : $payload,
            'client_message_id' => $clientMessageId,
        ]);
    }

    public function answer(GuidedSetupSession $session, string $key, mixed $value): void
    {
        $answers = $session->answers ?? [];
        $answers[$key] = $value;
        $session->forceFill([
            'answers' => $answers,
            'skipped' => array_values(array_diff($session->skipped ?? [], [$key])),
            'last_activity_at' => now(),
        ])->save();
    }

    public function skip(GuidedSetupSession $session, string $key): void
    {
        $session->forceFill([
            'skipped' => array_values(array_unique([...($session->skipped ?? []), $key])),
            'last_activity_at' => now(),
        ])->save();
        $this->events->record($session, 'question_skipped', ['question' => $key]);
    }
}
