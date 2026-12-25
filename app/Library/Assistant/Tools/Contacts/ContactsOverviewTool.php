<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\Contacts\ContactDirectory;
use App\Library\Crm\TagManager;
use App\Library\CustomFields\CustomFieldDefinitionManager;
use App\Models\ContactGroups;
use Illuminate\Support\Facades\DB;

/** Counts only: totals, consent state, groups, tags and custom fields. No person is named. */
final class ContactsOverviewTool extends BaseRead
{
    protected const KEY = 'contacts_overview';

    protected const TITLE = 'Contacts overview';

    protected const MODULE = 'contacts';

    protected const PERMISSIONS = ['view_contact'];

    public function __construct(
        private readonly ContactDirectory $directory,
        private readonly TagManager $tags,
        private readonly CustomFieldDefinitionManager $fields,
    ) {
    }

    public function description(): string
    {
        return 'How many contacts there are, how many are subscribed or unsubscribed, and the names of groups, tags and custom fields with their sizes. No args.';
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $ids = $this->directory->matchingContactIds($context->business, '', (int) $context->user->id);
        $byStatus = DB::table('contacts')->whereIn('id', $ids)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $byGroup = DB::table('contacts')->whereIn('id', $this->directory->matchingContactIds($context->business, '', (int) $context->user->id))
            ->selectRaw('group_id, count(*) as total')->groupBy('group_id')->pluck('total', 'group_id');
        // Group names follow the contact list's own rule: the group permission, and only groups with a visible contact.
        $groups = ! $context->can('view_contact_group') ? [] : ContactGroups::query()->where('business_id', $context->business->id)->whereIn('id', $byGroup->keys())->orderBy('name')->limit(25)->get(['id', 'name'])
            ->map(fn (ContactGroups $g): array => ['name' => (string) $g->name, 'contacts' => (int) ($byGroup[$g->id] ?? 0)])->all();
        $tagNames = $this->tags->tagsForBusiness($context->business)->take(30)->pluck('name')->all();
        $fieldNames = $this->fields->forBusiness($context->business)->take(30)->pluck('label')->all();
        $total = (int) $byStatus->sum();
        $subscribed = (int) ($byStatus['subscribe'] ?? 0);

        return new ToolResult(
            $this->key(),
            ['total' => $total, 'subscribed' => $subscribed, 'unsubscribed' => $total - $subscribed, 'groups' => $groups, 'tags' => $tagNames, 'custom_fields' => $fieldNames],
            [
                ['label' => 'Contacts', 'value' => (string) $total],
                ['label' => 'Subscribed to texts', 'value' => (string) $subscribed],
            ],
            array_values(array_filter([($u = $this->url($context, 'customer.workspaces.businesses.people.index')) ? ['label' => 'Open contacts', 'url' => $u] : null])),
            blocks: Blocks::list(Blocks::table(['Group', 'Contacts'], array_map(fn (array $g): array => [$g['name'], $g['contacts']], $groups), 'Contact groups')),
        );
    }
}
