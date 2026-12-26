<?php

namespace App\Library\Assistant\Tools\Team;

use App\Enums\Workspace\WorkspaceBusinessAccessScope;
use App\Enums\Workspace\WorkspaceMembershipRole;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\RequiresStepUp;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\RefusesInDemo;
use App\Library\Workspace\WorkspaceMemberInvitationManager;
use App\Models\AssistantActionProposal;
use Illuminate\Support\Facades\DB;

/** Invite one person to work in this business, as staff or (owner only) admin. */
final class InviteTeamMemberTool extends BaseAction implements RequiresStepUp
{
    use RefusesInDemo;

    protected const KEY = 'invite_team_member';

    protected const TITLE = 'Invite a team member';

    protected const MODULE = 'team';

    protected const RISK = Risk::High;

    public function description(): string
    {
        return 'Invite someone to the team for this business. args: email, role (staff or admin).';
    }

    public function rules(): array
    {
        return ['email' => ['required', 'email', 'max:190'], 'role' => ['nullable', 'in:staff,admin']];
    }

    public function available(AssistantContext $context): bool
    {
        return parent::available($context) && TeamTool::manages($context);
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $role = WorkspaceMembershipRole::from((string) ($args['role'] ?? 'staff'));
        $this->assertMayGrant($context, $role);
        $email = mb_strtolower(trim((string) $args['email']));

        return new ActionPreview(
            title: 'Invite team member',
            lines: [$this->line('Email', $email), $this->line('Role', ucfirst($role->value)), $this->line('Can access', (string) $context->business->name . ' only')],
            effects: ['An invitation email is sent. They get this access when they accept.', 'You will be asked for your password to confirm.'],
            recipients: [$email],
            cost: null,
            resolved: ['email' => $email, 'role' => $role->value],
            confirmLabel: 'Send invitation',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return [TeamTool::manages($context)];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $role = WorkspaceMembershipRole::from($resolved['role']);
        $this->assertMayGrant($context, $role);
        $proposalUid = (string) $resolved['_proposal_uid'];

        DB::afterCommit(function () use ($context, $resolved, $role, $proposalUid): void {
            try {
                app(WorkspaceMemberInvitationManager::class)->invite((int) $context->user->id, $context->workspace, $resolved['email'], $role, WorkspaceBusinessAccessScope::Selected, [(int) $context->business->id]);
                [$ok, $note] = [true, 'The invitation was sent.'];
            } catch (\Throwable $e) {
                report($e);
                [$ok, $note] = [false, 'The invitation was not sent. This person may already be a member or already invited.'];
            }

            AssistantActionProposal::query()->where('uid', $proposalUid)->update(['result' => json_encode(['ok' => $ok, 'message' => $note, 'url' => null, 'details' => []])]);
        });

        return new ActionOutcome('The invitation is being sent.');
    }

    private function assertMayGrant(AssistantContext $context, WorkspaceMembershipRole $role): void
    {
        if (! app(WorkspaceMemberInvitationManager::class)->actorMayGrant((int) $context->user->id, $context->workspace, $role, WorkspaceBusinessAccessScope::Selected, [(int) $context->business->id])) {
            throw new AssistantActionRefused('not_allowed', 'You are not allowed to give that access.');
        }
    }
}
