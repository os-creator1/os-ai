<?php

namespace App\Library\Assistant\Rollout;

use Illuminate\Support\Facades\DB;

/**
 * Who gets the new assistant tools. Everything added after the original Home assistant is OFF until an operator
 * switches its module on: for one Workspace, for a share of all accounts, or for everyone. The emergency stop switches
 * off every assistant write (old and new) and every new read at once.
 *
 * Read from the database each time it is asked, so a change applies to running workers immediately.
 */
final class Rollout
{
    public const ALL = '*';

    /** What the Home assistant could already do before Grove. These are not part of the rollout. */
    public const BASELINE = [
        'ads_status', 'automations_status', 'business_snapshot', 'find_contact', 'create_appointment', 'create_booking_type',
        'draft_reply', 'growth_recommendations', 'open_page', 'prepare_automation', 'recent_work', 'schedule', 'seo_status',
        'unanswered_conversations', 'waiting_message', 'website_and_listings',
    ];

    public const MODULES = [
        'memory', 'contacts', 'conversations', 'crm', 'calendar', 'automations', 'marketing', 'business', 'money',
        'website', 'agency', 'analytics', 'onboarding', 'gbp', 'ads', 'calling', 'team',
    ];

    /** The rows that can matter to this Workspace. @return array<int, object> */
    public function rows(int $workspaceId): array
    {
        return DB::table('grove_rollouts')->whereIn('workspace_id', [0, $workspaceId])->get()->all();
    }

    public function killed(int $workspaceId, ?array $rows = null): bool
    {
        if ((bool) config('grove.kill_switch')) {
            return true;
        }

        foreach ($rows ?? $this->rows($workspaceId) as $row) {
            if ($row->module === self::ALL && ! $row->enabled) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, object>|null  $rows  from rows(), so one listing costs one query
     */
    public function allows(string $key, string $module, bool $writes, int $workspaceId, ?array $rows = null): bool
    {
        // The operator's off switch holds for every surface, not only the ones that build the tool registry.
        if (in_array($module, (array) config('grove.disabled_modules', []), true)) {
            return false;
        }

        $baseline = in_array($key, self::BASELINE, true);

        if ($baseline && ! $writes) {
            return true;
        }

        $rows ??= $this->rows($workspaceId);

        if ($this->killed($workspaceId, $rows)) {
            return false;
        }

        return $baseline || $this->moduleEnabled($module, $workspaceId, $rows);
    }

    public function moduleEnabled(string $module, int $workspaceId, ?array $rows = null): bool
    {
        // The original "core" group gained only the memory tool.
        $module = $module === 'core' ? 'memory' : $module;
        $global = null;

        foreach ($rows ?? $this->rows($workspaceId) as $row) {
            if ($row->module !== $module) {
                continue;
            }

            // A choice made for this account wins over everything else.
            if ((int) $row->workspace_id !== 0) {
                return (bool) $row->enabled;
            }

            $global = $row;
        }

        $env = (array) config('grove.enabled_modules', []);

        if (in_array(self::ALL, $env, true) || in_array($module, $env, true)) {
            return true;
        }

        // A stable slice: the same accounts stay in as the percentage grows.
        return $global !== null && (bool) $global->enabled && (crc32($module . ':' . $workspaceId) % 100) < (int) $global->percentage;
    }

    public function set(string $module, int $workspaceId, bool $enabled, int $percentage = 100, ?int $byUserId = null): void
    {
        if ($module !== self::ALL && ! in_array($module, self::MODULES, true)) {
            throw new \InvalidArgumentException('Unknown module: ' . $module);
        }

        DB::table('grove_rollouts')->updateOrInsert(
            ['module' => $module, 'workspace_id' => $workspaceId],
            ['enabled' => $enabled, 'percentage' => max(0, min(100, $percentage)), 'updated_by_user_id' => $byUserId, 'updated_at' => now(), 'created_at' => now()],
        );
    }

    /** Remove one account's own choice, so it follows the general setting again. */
    public function forget(string $module, int $workspaceId): void
    {
        DB::table('grove_rollouts')->where('module', $module)->where('workspace_id', $workspaceId)->delete();
    }

    /** @return array<int, object> */
    public function all(): array
    {
        return DB::table('grove_rollouts')->orderBy('module')->orderBy('workspace_id')->get()->all();
    }
}
