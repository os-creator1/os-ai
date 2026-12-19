<?php

namespace App\Library\Crm;

use App\Models\Business;

/**
 * What still uses a tag — the answer Settings → Tags needs before it lets one
 * be deleted. Today a tag is referenced by automations only (the Add tag and
 * Remove tag steps, a tag trigger's filter and an If/Else "has tag" condition);
 * the contacts wearing it are not a dependency, they are the people affected.
 */
class TagDependencies
{
    public function __construct(private readonly WorkflowReferenceScanner $workflows)
    {
    }

    /**
     * Automations using each tag, keyed by tag id.
     *
     * @return array<int, list<array{kind: string, name: string, url: string}>>
     */
    public function forBusiness(Business $business, string $workspaceUid, string $businessUid): array
    {
        $scan = $this->workflows->scan($business, $workspaceUid, $businessUid);
        $out = [];

        foreach ($scan['tags'] as $tagId => $workflows) {
            foreach ($workflows as $workflow) {
                $out[$tagId][] = ['kind' => 'automation', 'name' => $workflow['name'], 'url' => $workflow['url']];
            }
        }

        return $out;
    }
}
