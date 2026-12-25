<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\Content\ContentCalendar;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\AgencySeo\Permissions;
use App\Library\GbpAutopilot\Actions\ImproveDescription;
use App\Library\GbpAutopilot\Actions\ScheduleMonth;
use App\Library\GbpAutopilot\Actions\SetHolidayHours;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * One Google preparation across several agency clients. It only fills the existing approval queue, through the same
 * actions the catalogue offers: approval, rejection (cancel) and retries of sending stay with that queue. Every client
 * is checked on its own, and one refusal or failure never stops the rest.
 */
final class BulkPrepare
{
    public const OPERATIONS = [
        'month' => 'Plan the next 30 days of posts',
        'holiday_hours' => 'Set holiday hours',
        'description' => 'Improve business descriptions',
    ];

    public function __construct(private readonly AgencySeoContext $context, private readonly AgencySeoBoard $board, private readonly ClientFacts $facts) {}

    /**
     * The agency's clients matching the filters.
     *
     * @param  array{industry?: ?string, city?: ?string, connection?: ?string}  $filters
     * @return list<array{business: Business, city: string, industry: string, connected: bool}>
     */
    public function clients(Workspace $agency, array $filters = []): array
    {
        $audit = app(ProfileAudit::class);
        $out = [];
        foreach ($this->board->businesses($agency) as $business) {
            $row = ['business' => $business, 'city' => (string) ($business->primaryLocation?->city ?? ''),
                'industry' => (string) ($business->industry?->value ?? ''), 'connected' => $audit->writable($business) !== null];
            if (($filters['industry'] ?? '') !== '' && $row['industry'] !== $filters['industry']) {
                continue;
            }
            if (($filters['city'] ?? '') !== '' && mb_stripos($row['city'], trim((string) $filters['city'])) === false) {
                continue;
            }
            if (($filters['connection'] ?? '') !== '' && $row['connected'] !== ($filters['connection'] === 'connected')) {
                continue;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * What preparing would do, client by client. Writes nothing and calls no provider.
     *
     * @param  list<string>  $uids
     * @param  array<string, mixed>  $args
     * @return list<array{uid: string, name: string, eligible: bool, line: string}>
     */
    public function preview(User $actor, Workspace $agency, string $operation, array $uids, array $args, bool $duplicatesChecked = false): array
    {
        $this->authorize($actor, $agency, $operation);
        $rows = [];
        $duplicates = $operation === 'description' && ! $duplicatesChecked ? $this->duplicates($agency) : [];
        foreach ($this->selected($agency, $uids) as $business) {
            $reason = $this->ineligible($agency, $business, $operation, $args);
            $line = $reason ?? $this->line($agency, $business, $operation, $args);
            // Each description must say something of its own, not another client's text under a new name.
            if ($reason === null && isset($duplicates[$business->uid])) {
                $reason = $line = $duplicates[$business->uid];
            }
            $rows[] = ['uid' => $business->uid, 'name' => (string) $business->name, 'eligible' => $reason === null, 'line' => $line];
        }

        return $rows;
    }

    /**
     * Prepares for the ticked clients. Safe to run again for the ones that failed: nothing is duplicated.
     *
     * @param  list<string>  $uids
     * @param  array<string, mixed>  $args
     * @return list<array{uid: string, name: string, status: string, note: string, tasks: list<AgencySeoTask>}>
     */
    public function run(User $actor, Workspace $agency, string $operation, array $uids, array $args, bool $duplicatesChecked = false): array
    {
        $allowed = collect($this->preview($actor, $agency, $operation, $uids, $args, $duplicatesChecked))->keyBy('uid');
        $rows = [];
        foreach ($this->selected($agency, $uids) as $business) {
            $check = $allowed[$business->uid];
            $row = ['uid' => $business->uid, 'name' => (string) $business->name, 'status' => 'skipped', 'note' => $check['line'], 'tasks' => []];
            if ($check['eligible']) {
                try {
                    $action = app(['month' => ScheduleMonth::class, 'holiday_hours' => SetHolidayHours::class, 'description' => ImproveDescription::class][$operation]);
                    $result = $action->run($actor, $agency, ['client' => $business->uid] + $args);
                    $row = ['status' => 'prepared', 'note' => $result['message'], 'tasks' => $this->waiting($agency, $business, $operation)] + $row;
                } catch (ExecutionRefused $e) {
                    $row['note'] = $e->getMessage();
                } catch (\Throwable $e) {
                    Log::warning('Google bulk preparation failed for one client.', ['business_id' => $business->id, 'exception' => $e::class]);
                    $row = ['status' => 'failed', 'note' => 'Something went wrong. Try this client again.'] + $row;
                }
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Clients whose recorded facts would give the same description as an earlier client. Compared across all of them,
     * so asking one at a time gives the same answer as asking for all.
     *
     * @return array<string, string> uid => why it is left out
     */
    public function duplicates(Workspace $agency): array
    {
        $first = [];
        $out = [];
        foreach ($this->board->businesses($agency) as $business) {
            $shape = $this->shape($agency, $business);
            if (isset($first[$shape])) {
                $out[$business->uid] = 'Its recorded facts give the same text as '.$first[$shape].'. Add this business\'s own description first.';
            }
            $first[$shape] ??= (string) $business->name;
        }

        return $out;
    }

    private function shape(Workspace $agency, Business $business): string
    {
        return mb_strtolower(str_ireplace((string) $business->name, '', (string) ServiceDescriptions::profile($this->facts->gather($business))));
    }

    /**
     * The ticked businesses that are this agency's clients.
     *
     * @param  list<string>  $uids
     * @return array<string, string> uid => name
     */
    public function named(User $actor, Workspace $agency, string $operation, array $uids): array
    {
        $this->authorize($actor, $agency, $operation);

        return collect($this->selected($agency, $uids))->mapWithKeys(fn (Business $b): array => [$b->uid => (string) $b->name])->all();
    }

    private function authorize(User $actor, Workspace $agency, string $operation): void
    {
        if (! isset(self::OPERATIONS[$operation])) {
            throw new ExecutionRefused('Choose what to prepare.');
        }
        if (! $this->context->eligible($agency) || ! $this->context->hasAuthority((int) $actor->id, $agency)) {
            throw new ExecutionRefused('You do not manage this agency\'s clients.');
        }
    }

    /** @return list<Business> only this agency's current clients; anything else is ignored */
    private function selected(Workspace $agency, array $uids): array
    {
        return array_values(array_filter($this->board->businesses($agency), fn (Business $b): bool => in_array($b->uid, $uids, true)));
    }

    private function ineligible(Workspace $agency, Business $business, string $operation, array $args): ?string
    {
        $id = (int) $business->id;
        $permission = $operation === 'month' ? 'post_preparation' : 'gbp_update';

        if ($this->context->relationship((int) $agency->id, $business) === null) {
            return 'No longer linked.';
        }
        if (GbpSettings::mode((int) $agency->id, $id) === GbpSettings::MANUAL) {
            return 'In Manual mode.';
        }
        if ($this->context->paused((int) $agency->id, $id)) {
            return 'Automation is paused.';
        }
        if ($this->context->decision((int) $agency->id, $id, $permission) === Permissions::DISABLED) {
            return 'Switched off for this client.';
        }
        $facts = $this->facts->gather($business);
        if ($operation !== 'holiday_hours' && ($facts['services'] === [] || empty($facts['locations'][0]['city']))) {
            return 'No recorded service and town.';
        }
        if ($operation === 'month') {
            return null;
        }
        $audit = ProfileAudit::latest($id);
        if ($audit === null) {
            return 'Its Google profile is not connected or has not been read yet.';
        }
        if ($operation === 'holiday_hours') {
            if (empty($audit['profile']['regularHours']['periods'])) {
                return 'Google only accepts holiday hours once regular hours are set.';
            }
            $today = now((string) ($business->timezone ?: 'UTC'))->toDateString();
            foreach ((array) ($args['dates'] ?? []) as $d) {
                if ((string) ($d['date'] ?? '') < $today) {
                    return 'That date is already past for this business.';
                }
            }

            foreach ((array) ($args['dates'] ?? []) as $d) {
                if (! ($d['closed'] ?? false) && (empty($d['open']) || empty($d['close']))) {
                    return 'Say closed, or give opening and closing times.';
                }
            }

            return ($args['dates'] ?? []) === [] ? 'Give at least one date.' : null;
        }

        return null;
    }

    private function line(Workspace $agency, Business $business, string $operation, array $args): string
    {
        $facts = $this->facts->gather($business);
        if ($operation === 'description') {
            return (string) ServiceDescriptions::profile($facts);
        }
        if ($operation === 'holiday_hours') {
            return implode('; ', array_map(fn (array $d): string => Carbon::parse($d['date'])->format('D j M').': '
                .(($d['closed'] ?? false) ? 'closed' : ($d['open'] ?? '?').' to '.($d['close'] ?? '?')), (array) ($args['dates'] ?? [])));
        }
        $facts['gbp_options'] = GbpSettings::options((int) $agency->id, (int) $business->id);
        $facts['timezone'] = $business->timezone;
        $dates = array_values(array_map(fn (array $s): string => Carbon::parse($s['date'])->format('j M'),
            array_filter(ContentCalendar::slots($facts), fn (array $s): bool => $s['type'] === 'gbp_post')));

        return 'Posting dates: '.implode(', ', $dates).'.';
    }

    /** @return list<AgencySeoTask> what is now waiting for this client, to approve or withdraw */
    private function waiting(Workspace $agency, Business $business, string $operation): array
    {
        return AgencySeoTask::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->where('status', 'awaiting_approval')
            ->when($operation === 'month', fn ($q) => $q->where('action_type', 'content')->where('payload->type', 'gbp_post'))
            ->when($operation !== 'month', fn ($q) => $q->where('rule_id', ChangeRequests::RULE)
                ->where('subject', 'request:'.($operation === 'holiday_hours' ? 'special_hours' : 'gbp_description')))
            ->orderBy('id')->get()->all();
    }
}
