<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\AssistantHandles;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Assistant\Tools\Support\SelectsContacts;
use App\Library\Contacts\ContactDirectory;
use App\Models\AssistantSegment;

/** Contacts matching conditions, a group, a tag or a saved segment. The model gets handles; the customer gets names. */
final class FindContactsTool extends BaseRead
{
    use SelectsContacts;

    protected const KEY = 'find_contacts';

    protected const TITLE = 'Find contacts by conditions';

    protected const MODULE = 'contacts';

    protected const PERMISSIONS = ['view_contact'];

    public function description(): string
    {
        return 'Find contacts matching conditions. args: any of where (object: status, added, inquired, has_email, has_opportunity, has_appointment, without_tag, location, field+value), group, with_tag, segment, everyone. Periods: today, last_week, last_month, last_30_days, this_year, etc. Also lists saved segments when no args are given.';
    }

    public function rules(): array
    {
        return $this->audienceRules();
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $segments = AssistantSegment::query()->where('business_id', $context->business->id)->orderBy('name')->pluck('name')->all();

        if (array_filter($args, fn ($v) => $v !== null && $v !== [] && $v !== false) === []) {
            return new ToolResult($this->key(), ['saved_segments' => $segments], [['label' => 'Saved segments', 'value' => (string) count($segments)]]);
        }

        try {
            $chosen = $this->selectContacts($context, $args);
        } catch (AssistantActionRefused $e) {
            return $e->reason === 'empty_audience'
                ? new ToolResult($this->key(), ['match_count' => 0], [['label' => 'Matching contacts', 'value' => '0']])
                : ToolResult::unavailable($this->key(), $e->getMessage());
        }

        $people = array_values(app(ContactDirectory::class)->summaries($context->business, array_slice($chosen['ids'], 0, 20), (int) $context->user->id));

        return new ToolResult(
            $this->key(),
            ['match_count' => count($chosen['ids']), 'matches' => array_map(fn (array $c): array => ['handle' => AssistantHandles::for($context, 'contact', (string) $c['uid'])], $people)],
            [['label' => 'Matching contacts', 'value' => (string) count($chosen['ids'])]],
            array_values(array_filter([($u = $this->url($context, 'customer.workspaces.businesses.people.index')) ? ['label' => 'Open contacts', 'url' => $u] : null])),
            count($chosen['ids']) > count($people) ? ['Showing the first ' . count($people) . '.'] : [],
            blocks: Blocks::list(Blocks::table(['Name', 'Phone'], array_map(fn (array $c): array => [(string) ($c['name'] ?: '—'), (string) $c['phone']], $people), $chosen['description'])),
        );
    }
}
