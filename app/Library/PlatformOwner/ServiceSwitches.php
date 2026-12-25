<?php

namespace App\Library\PlatformOwner;

use App\Models\WorkspaceServiceBlock;

/**
 * Per-account off switches for the delivery services that have no plan feature of their own. They are operator
 * controls, not entitlements: an account has every service unless a row here says otherwise, so no plan, price or
 * subscription is involved. A temporary block ends by itself at `expires_at`; nothing has to run for that.
 *
 * Enforced where each service executes:
 *  calling  CallingAuthority, InboundCallingGate, CustomerCallPlacer
 *  sms      ManagedDispatchDelegate and both message dispatchers
 *  email    BusinessEmailSender (mail a business sends; never sign-in or billing mail)
 *  ai       AiGateway (workspace calls; never the platform's own)
 */
final class ServiceSwitches
{
    public const CALLING = 'calling';

    public const SMS = 'sms';

    public const EMAIL = 'email';

    public const AI = 'ai';

    public const LABELS = [self::CALLING => 'Calling', self::SMS => 'SMS', self::EMAIL => 'Email', self::AI => 'AI'];

    public static function blocked(?int $workspaceId, string $service): bool
    {
        return $workspaceId !== null && WorkspaceServiceBlock::query()->where('workspace_id', $workspaceId)->where('service', $service)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
    }

    /** @return array<string, WorkspaceServiceBlock> only the blocks in force now */
    public static function active(int $workspaceId): array
    {
        return WorkspaceServiceBlock::query()->where('workspace_id', $workspaceId)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->get()->keyBy('service')->all();
    }

    public static function block(int $workspaceId, string $service, ?\DateTimeInterface $expiresAt, int $actorId, string $reason): void
    {
        WorkspaceServiceBlock::query()->updateOrCreate(['workspace_id' => $workspaceId, 'service' => $service],
            ['expires_at' => $expiresAt, 'actor_user_id' => $actorId, 'reason' => $reason]);
    }

    public static function unblock(int $workspaceId, string $service): void
    {
        WorkspaceServiceBlock::query()->where('workspace_id', $workspaceId)->where('service', $service)->delete();
    }
}
