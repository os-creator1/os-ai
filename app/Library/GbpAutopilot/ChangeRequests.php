<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\ActivityLog;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\AgencySeo\Gbp\ProfilePlanner;
use App\Library\AgencySeo\Permissions;
use App\Library\AgencySeo\Rulebook;
use App\Library\AgencySeo\TaskStatus;
use App\Library\AgencySeo\TaskStore;
use App\Library\Business\BusinessKnowledgeProfileManager;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\BusinessGoogleLocation;
use App\Models\GbpProfileChange;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * A change someone asked for (hours, holiday hours, description, website, phone, service descriptions) or a restore of
 * an earlier value. It only becomes a task in the approval queue with the current and proposed value; sending it is the
 * existing approval, TaskRunner and ProfileWriter path, which refuses to overwrite anything changed in the meantime.
 */
final class ChangeRequests
{
    public const RULE = 'GBP-REQUEST';

    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    private const TITLES = ['hours' => 'Change the opening hours on Google', 'special_hours' => 'Set special hours on Google',
        'gbp_description' => 'Change the Google business description', 'websiteUri' => 'Change the website link on Google',
        'phone' => 'Change the phone number on Google', 'service_descriptions' => 'Update service descriptions on Google'];

    public function __construct(private readonly AgencySeoContext $context, private readonly ProfileAudit $audit) {}

    /**
     * hours: {day: [{open, close}]} for the days that change ([] = closed). special_hours: [{date, closed, open, close}].
     * service_descriptions: [{name, description}]. The others: a string.
     *
     * @throws ExecutionRefused
     */
    public function request(User $actor, Workspace $agency, Business $business, string $field, mixed $input, ?string $restoreOf = null): AgencySeoTask
    {
        $link = $this->context->relationship((int) $agency->id, $business);
        if ($link === null || ! $this->context->hasAuthority((int) $actor->id, $agency)) {
            throw new ExecutionRefused('This client is not managed by your agency.');
        }
        if (! isset(self::TITLES[$field])) {
            throw new ExecutionRefused('That profile field cannot be changed from here.');
        }
        if ($this->context->decision((int) $agency->id, (int) $business->id, 'gbp_update') === Permissions::DISABLED) {
            throw new ExecutionRefused('Google profile updates are switched off for this client.');
        }
        $audit = ProfileAudit::latest((int) $business->id);
        if ($audit === null) {
            $this->audit->run($business);
            $audit = ProfileAudit::latest((int) $business->id);
        }
        if ($audit === null) {
            throw new ExecutionRefused('Connect and verify this business\'s Google profile first.');
        }
        $profile = (array) $audit['profile'];
        [$value, $expected, $current, $proposed] = $restoreOf !== null
            ? $this->restored($field, $input, $profile)
            : $this->prepared($business, $field, $input, $profile);
        if ($field !== 'service_descriptions' && $proposed === $current) {
            throw new ExecutionRefused('The profile already shows that.');
        }

        $subject = ($restoreOf !== null ? 'restore:' : 'request:').$field;
        $draft = ['current' => $current, 'proposed' => $proposed, 'cost' => 0, 'blocked' => false,
            'payload' => ['location_id' => $audit['location_id'], 'field' => $field, 'value' => $value, 'expected' => ProfilePlanner::fingerprint($expected)]];
        $rule = Rulebook::get(self::RULE);
        $values = [
            'relationship_id' => $link->id, 'category' => $rule['category'], 'action_type' => 'gbp_profile', 'priority' => $rule['priority'],
            'title' => ($restoreOf !== null ? 'Restore: ' : '').self::TITLES[$field], 'reason' => $rule['reason'], 'expected_benefit' => $rule['benefit'],
            'risk' => $rule['risk'], 'evidence' => [$restoreOf !== null ? 'Puts back the value seen before a change detected on the profile.' : 'Requested by '.$actor->displayName().'.'],
            'current_value' => ['v' => $current], 'proposed_value' => ['v' => $proposed], 'payload' => $draft['payload'] + ['permission' => 'gbp_update'],
            'public_change' => true, 'cost_micros' => 0, 'recurring_cost' => false, 'input_hash' => TaskStore::hash($draft),
            'status' => TaskStatus::AwaitingApproval, 'edited' => false, 'approved_at' => null, 'approved_by_user_id' => null, 'attempts' => 0,
            'failure_reason' => null, 'rejection_reason' => null, 'snoozed_until' => null, 'executed_at' => null, 'verified_at' => null,
            'scheduled_for' => null, 'rollback' => null,
        ];

        $existing = AgencySeoTask::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->where('rule_id', self::RULE)->where('subject', $subject)->first();
        if ($existing?->status === TaskStatus::Executing) {
            throw new ExecutionRefused('A change to this is being sent right now. Try again in a minute.');
        }
        $task = $existing ?? new AgencySeoTask(['agency_workspace_id' => $agency->id, 'business_id' => $business->id, 'rule_id' => self::RULE, 'subject' => $subject]);
        $task->fill($values)->save();
        ActivityLog::task($task, 'discovered', 'Prepared "'.$task->title.'" for '.$business->name.'.', ['actor_user_id' => $actor->id, 'trigger' => 'requested']);

        return $task->refresh();
    }

    /** Queues the earlier value for approval; never sends anything itself. */
    public function restore(User $actor, Workspace $agency, Business $business, string $changeUid): AgencySeoTask
    {
        $change = GbpProfileChange::query()->where('business_id', $business->id)->where('uid', $changeUid)->first();
        $field = $change === null ? null : (ProfileHistory::RESTORABLE[$change->field] ?? null);
        if ($field === null) {
            throw new ExecutionRefused('That earlier value cannot be restored from here.');
        }
        $task = $this->request($actor, $agency, $business, $field, $change->before['v'] ?? null, $changeUid);
        $change->update(['status' => 'restoring']);

        return $task;
    }

    /** After an approved hours change is sent, MotionGrove's verified hours follow, so it is not proposed back. */
    public function applied(AgencySeoTask $task, Business $business): void
    {
        if ($task->rule_id !== self::RULE || ($task->payload['field'] ?? null) !== 'hours' || $task->approved_by_user_id === null) {
            return;
        }
        // The location this Google listing is bound to, not merely the business's first one.
        $location = $business->locations()->find(BusinessGoogleLocation::query()->where('business_id', $business->id)
            ->whereKey($task->payload['location_id'] ?? 0)->value('business_location_id'));
        if ($location === null) {
            return;
        }
        $week = array_fill_keys(self::DAYS, []);
        foreach ((array) ($task->payload['value'] ?? []) as $p) {
            $day = strtolower((string) ($p['openDay'] ?? ''));
            if (isset($week[$day])) {
                $week[$day][] = ['open' => self::clock((array) ($p['openTime'] ?? [])), 'close' => self::clock((array) ($p['closeTime'] ?? []))];
            }
        }
        try {
            app(BusinessKnowledgeProfileManager::class)->updateLocationHours($business, $location, $week, 'manual_edit', (int) $task->approved_by_user_id, true);
        } catch (\Throwable $e) {
            Log::warning('Google hours were changed but the recorded hours could not be updated.', ['task' => $task->uid, 'exception' => $e::class]);
        }
    }

    /** @return array{0: mixed, 1: mixed, 2: mixed, 3: mixed} value to send, Google field it replaces, shown current, shown proposed */
    private function prepared(Business $business, string $field, mixed $input, array $profile): array
    {
        switch ($field) {
            case 'hours':
                $current = (array) ($profile['regularHours']['periods'] ?? []);
                $days = array_intersect_key((array) $input, array_flip(self::DAYS));
                if ($days === []) {
                    throw new ExecutionRefused('Say which day changes and its new hours.');
                }
                foreach ($days as $periods) {
                    foreach ((array) $periods as $p) {
                        if (! self::time($p['open'] ?? null) || ! self::time($p['close'] ?? null) || $p['close'] <= $p['open']) {
                            throw new ExecutionRefused('Use 24-hour times such as 09:00 to 17:00, closing after opening.');
                        }
                    }
                }
                $changed = array_map('strtoupper', array_keys($days));
                $value = array_merge(array_values(array_filter($current, fn ($p) => ! in_array($p['openDay'] ?? '', $changed, true))), ProfilePlanner::periods($days));
                if ($value === []) {
                    throw new ExecutionRefused('That would remove every opening hour. Change the open or closed status on Google instead.');
                }

                return [$value, $profile['regularHours'] ?? null, ProfileHistory::readable('hours', $current), ProfileHistory::readable('hours', $value)];

            case 'special_hours':
                if (empty($profile['regularHours'])) {
                    throw new ExecutionRefused('Google only accepts special hours once regular opening hours are set.');
                }
                $current = (array) ($profile['specialHours']['specialHourPeriods'] ?? []);
                $byDate = [];
                foreach ($current as $p) {
                    $d = (array) ($p['startDate'] ?? []);
                    $date = sprintf('%04d-%02d-%02d', $d['year'] ?? 0, $d['month'] ?? 0, $d['day'] ?? 0);
                    if ($date >= now()->toDateString()) {
                        $byDate[$date] = $p;
                    }
                }
                $asked = 0;
                foreach ((array) $input as $row) {
                    $date = (string) ($row['date'] ?? '');
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
                        || $date < now()->toDateString() || $date > now()->addYear()->toDateString()) {
                        throw new ExecutionRefused('Give a date within the next year.');
                    }
                    $on = ['year' => (int) substr($date, 0, 4), 'month' => (int) substr($date, 5, 2), 'day' => (int) substr($date, 8, 2)];
                    if ($row['closed'] ?? false) {
                        $byDate[$date] = ['startDate' => $on, 'endDate' => $on, 'closed' => true];
                    } else {
                        if (! self::time($row['open'] ?? null) || ! self::time($row['close'] ?? null) || $row['close'] <= $row['open']) {
                            throw new ExecutionRefused('Use 24-hour times such as 09:00 to 17:00, closing after opening, or mark the day closed.');
                        }
                        $time = fn (string $t): array => array_filter(['hours' => (int) substr($t, 0, 2), 'minutes' => (int) substr($t, 3, 2)]);
                        $byDate[$date] = ['startDate' => $on, 'openTime' => $time($row['open']), 'endDate' => $on, 'closeTime' => $time($row['close'])];
                    }
                    $asked++;
                }
                if ($asked === 0) {
                    throw new ExecutionRefused('Give at least one date.');
                }
                ksort($byDate);
                $value = array_values($byDate);

                return [$value, $profile['specialHours'] ?? null, ProfileHistory::readable('special_hours', $current), ProfileHistory::readable('special_hours', $value)];

            case 'gbp_description':
                $value = trim((string) $input);
                if (mb_strlen($value) > ProfilePlanner::DESCRIPTION_MAX) {
                    throw new ExecutionRefused('Keep the description within '.ProfilePlanner::DESCRIPTION_MAX.' characters.');
                }
                if (($problems = PostGuard::problems($value)) !== []) {
                    throw new ExecutionRefused(implode(' ', $problems));
                }

                return [$value, $profile['profile']['description'] ?? null, $profile['profile']['description'] ?? '(none)', $value];

            case 'websiteUri':
                $value = trim((string) $input);
                if (! str_starts_with($value, 'https://') || filter_var($value, FILTER_VALIDATE_URL) === false || strlen($value) > 2000) {
                    throw new ExecutionRefused('Give the full https:// address of the live website.');
                }

                return [$value, $profile['websiteUri'] ?? null, $profile['websiteUri'] ?? '(empty)', $value];

            case 'phone':
                $value = trim((string) $input);
                if (preg_match('/^\+?[0-9 ().-]{7,20}$/', $value) !== 1 || strlen((string) preg_replace('/\D/', '', $value)) < 7) {
                    throw new ExecutionRefused('Give a valid phone number.');
                }

                return [$value, $profile['phoneNumbers'] ?? null, $profile['phoneNumbers']['primaryPhone'] ?? '(empty)', $value];

            default: // service_descriptions
                if (empty($profile['categories']['primaryCategory']['name'])) {
                    throw new ExecutionRefused('The profile needs a primary category before services can be described.');
                }
                $listed = array_filter(array_map(fn ($i) => $i['freeFormServiceItem']['label']['displayName'] ?? null, (array) ($profile['serviceItems'] ?? [])));
                $known = array_map('mb_strtolower', array_merge(array_values($listed), app(ClientFacts::class)->gather($business)['services']));
                $value = [];
                foreach (array_slice((array) $input, 0, 30) as $row) {
                    $name = trim((string) ($row['name'] ?? ''));
                    $text = trim((string) ($row['description'] ?? ''));
                    if ($name === '' || $text === '') {
                        continue;
                    }
                    if (! in_array(mb_strtolower($name), $known, true)) {
                        throw new ExecutionRefused('"'.mb_substr($name, 0, 60).'" is not a recorded service of this business.');
                    }
                    if (mb_strlen($text) > 300 || PostGuard::problems($text) !== []) {
                        throw new ExecutionRefused('Service descriptions are up to 300 characters, with no links, phone numbers or email addresses.');
                    }
                    $value[] = ['name' => mb_substr($name, 0, 140), 'description' => $text];
                }
                if ($value === []) {
                    throw new ExecutionRefused('Write at least one service description.');
                }

                return [$value, $profile['serviceItems'] ?? null, count($listed).' services listed', array_map(fn ($v) => $v['name'].': '.$v['description'], $value)];
        }
    }

    /** An earlier Google value, sent back exactly as it was. */
    private function restored(string $field, mixed $before, array $profile): array
    {
        if ($before === null || $before === [] || $before === '') {
            throw new ExecutionRefused('The earlier value was empty. Remove it on Google if that is what you want.');
        }
        [$googleField, $shown] = match ($field) {
            'hours' => [$profile['regularHours'] ?? null, 'hours'],
            'special_hours' => [$profile['specialHours'] ?? null, 'special_hours'],
            'gbp_description' => [$profile['profile']['description'] ?? null, 'description'],
            'websiteUri' => [$profile['websiteUri'] ?? null, 'website'],
            'phone' => [$profile['phoneNumbers'] ?? null, 'phone'],
            default => throw new ExecutionRefused('That earlier value cannot be restored from here.'),
        };
        $current = ProfileHistory::fields($profile)[$shown];

        return [$before, $googleField, ProfileHistory::readable($shown, $current), ProfileHistory::readable($shown, $before)];
    }

    private static function time(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }

    private static function clock(array $time): string
    {
        return sprintf('%02d:%02d', $time['hours'] ?? 0, $time['minutes'] ?? 0);
    }
}
