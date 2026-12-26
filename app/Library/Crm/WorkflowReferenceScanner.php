<?php

namespace App\Library\Crm;

use App\Library\Automation\Workflow\Conditions\ConditionSubjectRegistry;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\Business;

/**
 * Finds the automations (visual workflows) that still point at a Business's tag
 * or pipeline, so deleting either one can stop and say which automation to fix
 * first instead of silently breaking it.
 *
 * Only versions that can still run or be edited count: the current draft, the
 * published version, and any superseded version a journey that has not finished
 * (active or waiting) is still pinned to, of every workflow that is not
 * archived. A purely historical version never runs again, nor does an archived
 * workflow.
 *
 * Definitions are read as stored (a JSON document of steps), by the same keys
 * the builder writes: `tag_id`, `pipeline_id`, `stage_id`, `from_stage_id`,
 * `to_stage_id`, the `contact.has_tag:{id}` condition subject, and the stage id
 * held as the operand of an `opportunity.stage` condition.
 */
class WorkflowReferenceScanner
{
    private const STAGE_KEYS = ['stage_id', 'from_stage_id', 'to_stage_id'];

    /**
     * @return array{tags: array<int, array<string, array{name: string, url: string}>>, pipelines: array<int, array<string, array{name: string, url: string}>>, stages: array<int, array<string, array{name: string, url: string}>>}
     */
    public function scan(Business $business, string $workspaceUid, string $businessUid): array
    {
        $found = ['tags' => [], 'pipelines' => [], 'stages' => []];

        $workflows = AutomationWorkflow::query()
            ->where('business_id', $business->id)
            ->where('status', '!=', 'archived')
            ->get(['id', 'uid', 'name', 'published_version_id'])
            ->keyBy('id');

        if ($workflows->isEmpty()) {
            return $found;
        }

        $versions = AutomationWorkflowVersion::query()
            ->where('business_id', $business->id)
            ->whereIn('workflow_id', $workflows->keys()->all())
            ->where(function ($query): void {
                $query->where('state', 'draft')->orWhere('state', 'published')
                    // A superseded version still runs for every unfinished journey pinned to it.
                    ->orWhere(function ($superseded): void {
                        $superseded->where('state', 'superseded')->whereExists(function ($enrollments): void {
                            $enrollments->selectRaw('1')->from('automation_enrollments')
                                ->whereColumn('automation_enrollments.version_id', 'automation_workflow_versions.id')
                                ->whereIn('automation_enrollments.status', ['active', 'waiting']);
                        });
                    });
            })
            ->get(['id', 'workflow_id', 'definition']);

        foreach ($versions as $version) {
            $workflow = $workflows[$version->workflow_id] ?? null;

            if ($workflow === null) {
                continue;
            }

            $entry = [
                'name' => (string) $workflow->name,
                'url' => route('customer.workspaces.businesses.automations.workflows.index', [$workspaceUid, $businessUid]) . '/' . $workflow->uid,
            ];

            $this->walk($version->definition ?? [], function (string $kind, int $id) use (&$found, $workflow, $entry): void {
                $found[$kind][$id]['wf:' . $workflow->id] = $entry;
            });
        }

        return $found;
    }

    /** @param  callable(string, int): void  $found  kind is tags|pipelines|stages */
    private function walk(mixed $node, callable $found): void
    {
        if (is_array($node)) {
            // An If/Else `opportunity.stage` condition keeps its stage id in `operand`, not under one of STAGE_KEYS.
            if (($node['subject'] ?? null) === ConditionSubjectRegistry::OPPORTUNITY_STAGE && $this->positive($node['operand'] ?? null) !== null) {
                $found('stages', $this->positive($node['operand']));
            }

            foreach ($node as $key => $value) {
                if ($key === 'tag_id' && $this->positive($value) !== null) {
                    $found('tags', $this->positive($value));
                } elseif ($key === 'pipeline_id' && $this->positive($value) !== null) {
                    $found('pipelines', $this->positive($value));
                } elseif (in_array($key, self::STAGE_KEYS, true) && $this->positive($value) !== null) {
                    $found('stages', $this->positive($value));
                } elseif (is_string($value) && str_starts_with($value, ConditionSubjectRegistry::HAS_TAG_PREFIX)) {
                    $tagId = ConditionSubjectRegistry::tagId($value);

                    if ($tagId !== null) {
                        $found('tags', $tagId);
                    }
                }

                $this->walk($value, $found);
            }
        }
    }

    private function positive(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return is_string($value) && ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }
}
