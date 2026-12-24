<?php

namespace App\Library\OwnerApp\Actions;

use App\Library\OwnerApp\Auth\OwnerAccess;
use App\Library\PlatformOwner\PlatformAdminAuditLog;

/** The closed list of things the Owner app can change. Nothing outside this list can be executed. */
final class OwnerActionCatalog
{
    private const ACTIONS = [
        Types\TrialSetAction::class,
        Types\ComplimentaryAction::class,
        Types\TemporaryPlanAccessAction::class,
        Types\EntitlementAction::class,
        Types\ServiceSwitchAction::class,
        Types\PlanChangeAction::class,
        Types\AccountStatusAction::class,
        Types\BusinessStatusAction::class,
        Types\UserAccountAction::class,
        Types\AgencyLinkAction::class,
        Types\EndGrantAction::class,
        Types\AnnouncementAction::class,
        Types\RetryAction::class,
    ];

    public function runner(): OwnerActionRunner
    {
        $actions = [];

        foreach (self::ACTIONS as $class) {
            $action = app($class);
            $actions[$action->key()] = $action;
        }

        return new OwnerActionRunner($actions, app(OwnerAccess::class), app(PlatformAdminAuditLog::class));
    }
}
