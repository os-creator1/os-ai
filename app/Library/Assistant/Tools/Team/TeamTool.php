<?php

namespace App\Library\Assistant\Tools\Team;

use App\Enums\Workspace\WorkspaceBusinessAccessScope;
use App\Enums\Workspace\WorkspaceMembershipRole;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Workspace\WorkspaceMemberInvitationManager;
use App\Models\WorkspaceMemberInvitation;
use App\Models\WorkspaceMembership;

/** Who is on the team, what role each has and which areas are hidden from them. Owner and admins only. */
final class TeamTool extends BaseRead
{
    protected const KEY = 'team';

    protected const TITLE = 'Team members and roles';

    protected const MODULE = 'team';

    public function description(): string
    {
        return 'List team members, their roles, access and pending invitations. No args.';
    }

    public function available(AssistantContext $context): bool
    {
        return parent::available($context) && self::manages($context);
    }

    public static function manages(AssistantContext $context): bool
    {
        return app(WorkspaceMemberInvitationManager::class)->actorMayGrant((int) $context->user->id, $context->workspace, WorkspaceMembershipRole::Staff, WorkspaceBusinessAccessScope::Selected, [$context->business->id]);
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $rows = WorkspaceMembership::query()->with('user')->where('workspace_id', $context->workspace->id)->where('is_active', true)->limit(50)->get()
            ->map(fn (WorkspaceMembership $m): array => [(string) trim(($m->user?->first_name ?? '') . ' ' . ($m->user?->last_name ?? '')), (string) $m->role->value, (string) $m->business_access_scope->value])->all();
        $pending = WorkspaceMemberInvitation::query()->where('workspace_id', $context->workspace->id)->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->limit(20)->pluck('email')->all();
        $url = $this->url($context, 'customer.workspaces.show');

        return new ToolResult(
            $this->key(),
            ['members' => array_map(fn (array $r): array => ['role' => $r[1], 'access' => $r[2]], $rows), 'pending_invitations' => count($pending)],
            [['label' => 'Team members', 'value' => (string) count($rows)], ['label' => 'Pending invitations', 'value' => (string) count($pending)]],
            $url === null ? [] : [['label' => 'Manage team', 'url' => $url]],
            ['Changing or removing an existing member is done on the team page.'],
            blocks: Blocks::list(Blocks::table(['Name', 'Role', 'Business access'], $rows, 'Team'), $pending === [] ? null : Blocks::table(['Invited'], array_map(fn (string $e): array => [$e], $pending), 'Pending')),
        );
    }
}
