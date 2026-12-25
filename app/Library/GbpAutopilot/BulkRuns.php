<?php

namespace App\Library\GbpAutopilot;

use App\Jobs\AgencySeo\PrepareGoogleForClient;
use App\Models\AgencySeoTask;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * One all-client preparation from the screen: a queued job per client, so any number of clients fits and one failure
 * stays its own. Progress is kept in the cache for a day under the agency's own key; the work itself is in the
 * approval queue, which is where it stays.
 */
final class BulkRuns
{
    private const KEEP_HOURS = 24;

    /**
     * @param  list<string>  $uids
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $input  what was submitted, to offer a retry of the failed ones
     */
    public function start(User $actor, Workspace $agency, string $operation, array $uids, array $args, array $input): string
    {
        // Refuses the whole request here, and settles which of these are this agency's clients.
        $clients = app(BulkPrepare::class)->named($actor, $agency, $operation, $uids);
        $run = (string) Str::uuid();
        Cache::put(self::key($agency, $run), ['operation' => $operation, 'clients' => $clients, 'input' => $input], now()->addHours(self::KEEP_HOURS));
        // Worked out once here, not again by every job.
        $duplicates = $operation === 'description' ? app(BulkPrepare::class)->duplicates($agency) : [];
        foreach (array_keys($clients) as $uid) {
            if (isset($duplicates[$uid])) {
                $this->finished((int) $agency->id, $run, (string) $uid, ['status' => 'skipped', 'note' => $duplicates[$uid], 'tasks' => []]);

                continue;
            }
            PrepareGoogleForClient::dispatch($run, (int) $agency->id, (int) $actor->id, $operation, (string) $uid, $args);
        }

        return $run;
    }

    /** @param  array{status: string, note: string, tasks: list<AgencySeoTask>}  $row */
    public function finished(int $agencyId, string $run, string $uid, array $row): void
    {
        Cache::put('gbp-bulk:'.$agencyId.':'.$run.':'.$uid, ['status' => $row['status'], 'note' => $row['note'],
            'tasks' => array_map(fn (AgencySeoTask $t): int => (int) $t->id, $row['tasks'])], now()->addHours(self::KEEP_HOURS));
    }

    /** @return array{input: array<string, mixed>, rows: list<array<string, mixed>>}|null */
    public function results(Workspace $agency, string $run): ?array
    {
        $meta = Cache::get(self::key($agency, $run));
        if ($meta === null) {
            return null;
        }
        $rows = [];
        foreach ($meta['clients'] as $uid => $name) {
            $row = Cache::get(self::key($agency, $run).':'.$uid) ?? ['status' => 'waiting', 'note' => 'Waiting to be prepared.', 'tasks' => []];
            $row['tasks'] = $row['tasks'] === [] ? [] : AgencySeoTask::query()->where('agency_workspace_id', $agency->id)
                ->whereIn('id', $row['tasks'])->where('status', 'awaiting_approval')->orderBy('id')->get()->all();
            $rows[] = ['uid' => $uid, 'name' => $name] + $row;
        }

        return ['input' => $meta['input'], 'rows' => $rows];
    }

    private static function key(Workspace $agency, string $run): string
    {
        return 'gbp-bulk:'.$agency->id.':'.$run;
    }
}
