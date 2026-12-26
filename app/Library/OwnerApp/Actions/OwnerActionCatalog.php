<?php

namespace App\Library\OwnerApp\Actions;

use App\Library\OwnerApp\Auth\OwnerAccess;
use App\Library\PlatformOwner\PlatformAdminAuditLog;

/** The closed list of things the Owner app can change. Nothing outside this list can be executed. */
final class OwnerActionCatalog
{
    /** The key of every action below, known without building them. A test keeps the two lists equal. */
    public const KEYS = [
        'owner_set_trial', 'owner_complimentary_access', 'owner_temporary_plan_access', 'owner_set_module', 'owner_set_service',
        'owner_change_plan', 'owner_account_status', 'owner_business_status', 'owner_user_account', 'owner_agency_link',
        'owner_end_grant', 'owner_announcement', 'owner_retry',
    ];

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

    /** @return list<string> */
    public function keys(): array
    {
        return array_map(fn (string $class) => app($class)->key(), self::ACTIONS);
    }

    public function action(string $key): OwnerAction
    {
        foreach (self::ACTIONS as $class) {
            $action = app($class);

            if ($action->key() === $key) {
                return $action;
            }
        }

        throw new \App\Library\OwnerApp\OwnerAppException('unknown_action', 'Unknown action.', 404);
    }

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
