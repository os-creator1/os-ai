<?php

namespace App\Console\Commands;

use App\Library\Assistant\Rollout\Rollout;
use App\Models\Workspace;
use Illuminate\Console\Command;

/** Operator control of the assistant rollout: status, enable, disable, reset, kill, resume. */
class GroveRollout extends Command
{
    protected $signature = 'grove:rollout {action=status : status|enable|disable|reset|kill|resume}
        {module? : a module name, or "all"}
        {--workspace= : one Workspace uid; omit for every account}
        {--percent=100 : share of accounts when enabling for everyone}';

    protected $description = 'Switch new assistant tools on or off, or stop all assistant actions';

    public function handle(Rollout $rollout): int
    {
        $action = (string) $this->argument('action');

        if ($action === 'kill' || $action === 'resume') {
            $action === 'kill' ? $rollout->set(Rollout::ALL, 0, false) : $rollout->forget(Rollout::ALL, 0);
            $this->info($action === 'kill' ? 'Emergency stop is ON: no assistant action can run.' : 'Emergency stop is off.');

            return self::SUCCESS;
        }

        if ($action !== 'status') {
            $module = (string) $this->argument('module');
            $modules = $module === 'all' ? Rollout::MODULES : [$module];

            if (! in_array($action, ['enable', 'disable', 'reset'], true) || array_diff($modules, Rollout::MODULES) !== []) {
                $this->error('Use status, enable, disable, reset, kill or resume. Modules: ' . implode(', ', Rollout::MODULES) . ', all.');

                return self::INVALID;
            }

            $workspaceId = 0;

            if ($this->option('workspace') !== null) {
                $workspaceId = (int) Workspace::query()->where('uid', $this->option('workspace'))->value('id');

                if ($workspaceId === 0) {
                    $this->error('No Workspace has that uid.');

                    return self::INVALID;
                }
            }

            foreach ($modules as $name) {
                $action === 'reset'
                    ? $rollout->forget($name, $workspaceId)
                    : $rollout->set($name, $workspaceId, $action === 'enable', (int) $this->option('percent'));
            }
        }

        $this->table(['Module', 'Workspace', 'On', 'Percent'], array_map(
            fn (object $r): array => [$r->module, $r->workspace_id === 0 ? 'everyone' : $r->workspace_id, $r->enabled ? 'yes' : 'no', $r->percentage],
            $rollout->all(),
        ));

        return self::SUCCESS;
    }
}
