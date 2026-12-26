<?php

namespace App\Library\GbpAutopilot;

use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\AgencySeo\TaskStatus;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\GbpProfileChange;
use App\Models\GbpPublishItem;
use App\Models\Workspace;
use Illuminate\Support\Carbon;

/**
 * Everything about one client's Google profile that needs attention, in one list, from stored records only. A supported
 * correction is already waiting in the approval queue (`fix` = approve); the rest say what to do. Nothing is reverted.
 */
final class Health
{
    public function __construct(private readonly Blockers $blockers, private readonly Insights $insights, private readonly ClientFacts $facts) {}

    /** @return list<array{key: string, severity: string, text: string, fix: string}> blocking first */
    public function issues(Workspace $agency, Business $business): array
    {
        $out = [];
        $add = function (string $key, string $text, string $fix, string $severity = 'warning') use (&$out): void {
            $out[$key] ??= compact('key', 'severity', 'text', 'fix');
        };
        foreach ($this->blockers->for($agency, $business) as $b) {
            $add($b['key'], $b['problem'], $b['fix'], $b['severity']);
        }

        // Corrections the planner has already prepared: one click to approve.
        foreach (AgencySeoTask::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->where('action_type', 'gbp_profile')->where('status', TaskStatus::AwaitingApproval->value)->orderBy('id')->limit(12)->get() as $task) {
            $add('fix:'.$task->uid, $task->title, 'Prepared and waiting in Approvals.');
        }

        foreach (GbpProfileChange::query()->where('business_id', $business->id)->where('status', 'open')->where('origin', 'external')->latest('detected_at')->limit(6)->get() as $change) {
            $add('changed:'.$change->field, (ProfileHistory::FIELDS[$change->field] ?? $change->field).' was changed on Google.',
                'Check it. Nothing is changed back unless someone approves it.');
        }

        $waiting = GbpPublishItem::query()->where('business_id', $business->id)->where('kind', GbpPublishItem::KIND_REVIEW_REPLY)
            ->where('status', GbpPublishItem::STATUS_DRAFT)->count();
        if ($waiting > 0) {
            $add('reviews', $waiting.' '.($waiting === 1 ? 'review has' : 'reviews have').' no published reply.', 'Read and approve the drafted replies.');
        }

        $audit = ProfileAudit::latest((int) $business->id);
        $prepared = fn (string $field): bool => AgencySeoTask::query()->where('business_id', $business->id)->where('action_type', 'gbp_profile')
            ->where('status', TaskStatus::AwaitingApproval->value)->where('payload->field', $field)->exists();
        if ($audit !== null) {
            $p = (array) $audit['profile'];
            $facts = $this->facts->gather($business);
            foreach ($this->insights->completeness($business) as $check) {
                if ($check['ok'] === false) {
                    $add('check:'.$check['label'], 'Profile check not met: '.$check['label'].($check['note'] === '' ? '.' : ' ('.$check['note'].').'), 'Open the client to prepare or make the change.');
                }
            }
            $description = mb_strtolower((string) ($p['profile']['description'] ?? ''));
            if ($description !== '' && $facts['services'] !== [] && ! $prepared('gbp_description')
                && array_filter($facts['services'], fn (string $s): bool => str_contains($description, mb_strtolower($s))) === []) {
                $add('description_outdated', 'The description mentions none of the recorded services, so it may be out of date.', 'Prepare a new description.');
            }
            if (($unset = $this->insights->unsetAttributes($business)) !== []) {
                $add('attributes', 'Attributes not filled in: '.implode(', ', array_slice($unset, 0, 5)).'.', 'Set the ones that are true.');
            }
            if (! empty($p['serviceArea']) && empty($p['serviceArea']['places']['placeInfos'] ?? []) && empty($p['storefrontAddress'])) {
                $add('service_area', 'This service-area business has no service areas listed.', 'Add the areas it really serves.');
            }
            $country = strtoupper((string) ($business->country_code ?: ($facts['locations'][0]['country'] ?? '')));
            $set = array_map(fn (array $s): string => sprintf('%04d-%02d-%02d', $s['startDate']['year'] ?? 0, $s['startDate']['month'] ?? 0, $s['startDate']['day'] ?? 0),
                (array) ($p['specialHours']['specialHourPeriods'] ?? []));
            foreach (Seasons::holidays(Carbon::parse(now((string) ($business->timezone ?: 'UTC'))->toDateString()), $country) as $date => $name) {
                if (! empty($p['regularHours']['periods']) && ! in_array($date, $set, true)) {
                    $add('holiday:'.$date, 'No special hours set for '.$name.' ('.Carbon::parse($date)->format('j M').').', 'Confirm whether it opens, then set holiday hours.');
                }
            }
        }

        $rank = ['blocking' => 0, 'warning' => 1];
        uasort($out, fn (array $a, array $b): int => $rank[$a['severity']] <=> $rank[$b['severity']]);

        return array_values($out);
    }
}
