<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\TaskStatus;
use App\Models\AgencySeoActivity;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\BusinessGoogleLocation;
use App\Models\GbpProfileChange;
use App\Models\GbpProfileSnapshot;
use App\Models\Notifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the Google profile held each time it was read, and what changed between reads. Google's content is kept
 * encrypted and never longer than 30 days (Business Profile API policy); nothing is ever reverted automatically.
 */
final class ProfileHistory
{
    /** Tasks other than profile changes whose "current" value is something read from Google. */
    public const GOOGLE_RULES = ['REV-REPLY', 'GBP-DUPLICATE', 'DATA-CONSISTENCY', 'GBP-PHOTOS'];

    /** field => label. */
    public const FIELDS = [
        'title' => 'Business name', 'description' => 'Description', 'primary_category' => 'Primary category',
        'additional_categories' => 'Additional categories', 'website' => 'Website', 'phone' => 'Phone', 'hours' => 'Opening hours',
        'special_hours' => 'Holiday and special hours', 'services' => 'Services', 'address' => 'Address',
        'service_area' => 'Service area', 'open_status' => 'Open or closed status',
    ];

    /** Fields an earlier value can be put back through the same approval queue. */
    public const RESTORABLE = ['description' => 'gbp_description', 'website' => 'websiteUri', 'phone' => 'phone', 'hours' => 'hours', 'special_hours' => 'special_hours'];

    /** Which change field a profile write of ours touches. */
    private const WRITTEN = ['gbp_description' => ['description'], 'websiteUri' => ['website'], 'phone' => ['phone'], 'hours' => ['hours'],
        'special_hours' => ['special_hours'], 'services' => ['services'], 'service_descriptions' => ['services'], 'category' => ['additional_categories'],
        'primary_category' => ['primary_category', 'additional_categories'], 'service_area' => ['service_area'], 'attributes' => [], 'appointment' => []];

    public static function days(): int
    {
        return max(1, min(30, (int) config('gbp_autopilot.history_days', 30)));
    }

    /** @return array<string, mixed> */
    public static function fields(array $profile): array
    {
        return [
            'title' => $profile['title'] ?? null,
            'description' => $profile['profile']['description'] ?? null,
            'primary_category' => $profile['categories']['primaryCategory']['displayName'] ?? null,
            'additional_categories' => array_values(array_column((array) ($profile['categories']['additionalCategories'] ?? []), 'displayName')),
            'website' => $profile['websiteUri'] ?? null,
            'phone' => $profile['phoneNumbers']['primaryPhone'] ?? null,
            'hours' => $profile['regularHours']['periods'] ?? [],
            'special_hours' => $profile['specialHours']['specialHourPeriods'] ?? [],
            'services' => array_values((array) ($profile['serviceItems'] ?? [])),
            'address' => $profile['storefrontAddress'] ?? null,
            'service_area' => $profile['serviceArea'] ?? null,
            'open_status' => $profile['openInfo']['status'] ?? null,
        ];
    }

    /** @return int changes noticed since the last read */
    public function record(Business $business, BusinessGoogleLocation $binding, array $profile): int
    {
        $data = self::fields($profile);
        $fingerprint = hash('sha256', \App\Library\AgencySeo\Gbp\ProfilePlanner::fingerprint($data));
        $last = GbpProfileSnapshot::query()->where('business_id', $business->id)->where('business_google_location_id', $binding->id)
            ->where('captured_at', '>=', now()->subDays(self::days()))->latest('captured_at')->latest('id')->first();

        if ($last !== null && $last->fingerprint === $fingerprint) {
            $last->update(['captured_at' => now()]); // read again just now, so it is current content

            return 0;
        }

        GbpProfileSnapshot::query()->create(['business_id' => $business->id, 'business_google_location_id' => $binding->id,
            'fingerprint' => $fingerprint, 'data' => $data, 'captured_at' => now()]);
        if ($last === null) {
            return 0;
        }

        $mine = AgencySeoTask::query()->where('business_id', $business->id)->where('action_type', 'gbp_profile')
            ->where('executed_at', '>=', Carbon::parse($last->captured_at)->subDay())->get()
            ->flatMap(fn (AgencySeoTask $t): array => self::WRITTEN[$t->payload['field'] ?? ''] ?? [])->unique()->all();
        $count = 0;
        $external = [];
        foreach ($data as $field => $value) {
            $before = $last->data[$field] ?? null;
            if (\App\Library\AgencySeo\Gbp\ProfilePlanner::fingerprint($before) === \App\Library\AgencySeo\Gbp\ProfilePlanner::fingerprint($value)) {
                continue;
            }
            $origin = in_array($field, $mine, true) ? 'motiongrove' : 'external';
            GbpProfileChange::query()->create(['uid' => (string) Str::uuid(), 'business_id' => $business->id,
                'business_google_location_id' => $binding->id, 'field' => $field, 'before' => ['v' => $before], 'after' => ['v' => $value],
                'origin' => $origin, 'status' => 'open', 'detected_at' => now()]);
            $count++;
            if ($origin === 'external') {
                $external[] = self::FIELDS[$field];
            }
        }

        if ($external !== [] && $business->customer_id !== null) {
            Notifications::create(['user_id' => $business->customer_id, 'notification_for' => 'customer', 'notification_type' => 'google_business_profile',
                'message' => mb_substr('Changed on Google for '.$business->name.': '.implode(', ', $external).'. Check that it is right.', 0, 250), 'mark_read' => 0]);
        }

        return $count;
    }

    /** Readable form of a stored value. */
    public static function readable(string $field, mixed $value): string
    {
        if ($value === null || $value === [] || $value === '') {
            return '(empty)';
        }
        $time = fn (array $t): string => sprintf('%02d:%02d', $t['hours'] ?? 0, $t['minutes'] ?? 0);
        $date = fn (array $d): string => sprintf('%04d-%02d-%02d', $d['year'] ?? 0, $d['month'] ?? 0, $d['day'] ?? 0);

        return match ($field) {
            'hours' => implode('; ', array_map(fn ($p) => ucfirst(strtolower((string) ($p['openDay'] ?? ''))).' '.$time((array) ($p['openTime'] ?? [])).'–'.$time((array) ($p['closeTime'] ?? [])), (array) $value)),
            'special_hours' => implode('; ', array_map(fn ($p) => $date((array) ($p['startDate'] ?? [])).' '.(($p['closed'] ?? false) ? 'closed' : $time((array) ($p['openTime'] ?? [])).'–'.$time((array) ($p['closeTime'] ?? []))), (array) $value)),
            'services' => implode(', ', array_map(fn ($i) => $i['freeFormServiceItem']['label']['displayName'] ?? str_replace(['job_type_id:', '_'], ['', ' '], (string) ($i['structuredServiceItem']['serviceTypeId'] ?? '')), (array) $value)),
            'address' => implode(', ', array_filter(array_merge((array) ($value['addressLines'] ?? []), [$value['locality'] ?? null, $value['administrativeArea'] ?? null, $value['postalCode'] ?? null]))),
            'service_area' => implode(', ', array_column((array) ($value['places']['placeInfos'] ?? []), 'placeName')) ?: '(area set)',
            default => is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value,
        };
    }

    /** Deletes Google content past its retention window. Safe to run any number of times. */
    public function purge(?Carbon $now = null): int
    {
        $now ??= now();
        $cutoff = $now->copy()->subDays(self::days());
        // Copies were read from Google up to a week before they were written down, so they go a week sooner.
        $copies = $now->copy()->subDays(max(1, self::days() - 7));
        $removed = GbpProfileSnapshot::query()->where('captured_at', '<', $cutoff)->delete()
            + GbpProfileChange::query()->where('detected_at', '<', $copies)->delete()
            + DB::table('agency_seo_gbp_audits')->where('fetched_at', '<', $cutoff)->delete();

        // Profile tasks keep what Google held (to show and to undo); past the window that goes too.
        // Snoozing or rejecting touches a task without reading Google again, so planner tasks left undecided or turned
        // down also age from when they were written. A requested change keeps its row for months and is exempt.
        $removed += $this->strip(AgencySeoTask::query()->where('action_type', 'gbp_profile')->where(fn ($q) => $q->where('updated_at', '<', $copies)
            ->orWhere(fn ($w) => $w->where('created_at', '<', $copies)->where('rule_id', '!=', ChangeRequests::RULE)
                ->whereIn('status', [TaskStatus::AwaitingApproval->value, TaskStatus::Blocked->value, TaskStatus::Snoozed->value, TaskStatus::Rejected->value]))));
        $removed += $this->stripTimeline(AgencySeoActivity::query()->where('occurred_at', '<', $copies));

        // Review ratings, and the copy of the review shown beside a waiting reply.
        $removed += \App\Models\GbpPublishItem::query()->whereNotNull('review_rating')->where('created_at', '<', $cutoff)->update(['review_rating' => null]);
        $removed += AgencySeoTask::query()->where('rule_id', 'REV-REPLY')->where('created_at', '<', $cutoff)->whereNotNull('current_value')->update(['current_value' => null]);
        // Only the displayed value goes, so age alone decides; a later read simply fills it again.
        $removed += AgencySeoTask::query()->whereIn('rule_id', self::GOOGLE_RULES)->where('created_at', '<', $copies)->whereNotNull('current_value')->update(['current_value' => null]);

        return $removed;
    }

    /** Access to the profile ended: everything read from Google for this business goes now, and nothing waits to be sent. */
    public function forget(int $businessId): void
    {
        GbpProfileSnapshot::query()->where('business_id', $businessId)->delete();
        GbpProfileChange::query()->where('business_id', $businessId)->delete();
        DB::table('agency_seo_gbp_audits')->where('business_id', $businessId)->delete();
        \App\Models\GbpPublishItem::query()->where('business_id', $businessId)->update(['review_excerpt' => null, 'review_rating' => null]);
        $this->strip(AgencySeoTask::query()->where('business_id', $businessId)->where('action_type', 'gbp_profile'));
        AgencySeoTask::query()->where('business_id', $businessId)->where(fn ($q) => $q->where('action_type', 'gbp_item')->orWhereIn('rule_id', self::GOOGLE_RULES))
            ->update(['current_value' => null, 'rollback' => null]);
        $this->stripTimeline(AgencySeoActivity::query()->where('business_id', $businessId));
        \App\Models\GbpAutopilotAuthorization::query()->where('business_id', $businessId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** Removes the values from profile tasks. One still waiting to be sent is withdrawn: what it was based on is gone. */
    private function strip(\Illuminate\Database\Eloquent\Builder $tasks): int
    {
        $count = 0;
        // One being sent right now is left alone; the next purge takes it.
        foreach ($tasks->where('status', '!=', TaskStatus::Executing->value)->get() as $task) {
            $payload = (array) $task->payload;
            if (! isset($task->current_value) && ! isset($task->rollback) && ! isset($task->proposed_value) && ! isset($payload['value'])) {
                continue;
            }
            $waiting = $task->status->isOpen() || in_array($task->status, [TaskStatus::Approved, TaskStatus::Scheduled], true);
            // A change the planner wrote from the business's own facts stays approvable; only Google's side goes.
            if ($waiting && $task->rule_id !== ChangeRequests::RULE) {
                if ($task->current_value !== null || $task->rollback !== null) {
                    $task->update(['current_value' => null, 'rollback' => null]);
                    $count++;
                }

                continue;
            }
            // Withdrawn or failed ones cannot be revived empty: the blank hash makes the planner write them afresh.
            $status = $waiting || $task->status === TaskStatus::Failed ? TaskStatus::Superseded : $task->status;
            $task->update(['current_value' => null, 'rollback' => null, 'proposed_value' => null,
                'payload' => array_diff_key($payload, ['value' => 1, 'asked' => 1, 'expected_link' => 1]),
                'status' => $status] + ($status === TaskStatus::Superseded ? ['input_hash' => ''] : []));
            $count++;
        }

        return $count;
    }

    private function stripTimeline(\Illuminate\Database\Eloquent\Builder $entries): int
    {
        return $entries->where(fn ($q) => $q->whereNotNull('old_value')->orWhereNotNull('new_value'))
            ->whereIn('task_id', AgencySeoTask::query()->select('id')->where(fn ($q) => $q->where('action_type', 'gbp_profile')->orWhereIn('rule_id', self::GOOGLE_RULES)))
            ->toBase()->update(['old_value' => null, 'new_value' => null]);
    }
}
