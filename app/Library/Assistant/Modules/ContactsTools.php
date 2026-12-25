<?php

namespace App\Library\Assistant\Modules;

final class ContactsTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'contacts';
    }

    public function reads(): array
    {
        return [
            \App\Library\Assistant\Tools\ContactSearchTool::class,
            \App\Library\Assistant\Tools\Contacts\ContactsOverviewTool::class,
            \App\Library\Assistant\Tools\Contacts\DuplicateContactsTool::class,
            \App\Library\Assistant\Tools\Contacts\FindContactsTool::class,
        ];
    }

    public function actions(): array
    {
        return [
            \App\Library\Assistant\Tools\Contacts\DeleteContactsTool::class,
            \App\Library\Assistant\Tools\Contacts\SaveSegmentTool::class,
            \App\Library\Assistant\Tools\Contacts\ExportContactsTool::class,
            \App\Library\Assistant\Tools\Contacts\OrganiseContactsTool::class,
            \App\Library\Assistant\Tools\Contacts\MergeContactsTool::class,
            \App\Library\Assistant\Tools\Contacts\MoveContactsTool::class,
            \App\Library\Assistant\Tools\Contacts\CreateContactTool::class,
            \App\Library\Assistant\Tools\Contacts\UpdateContactTool::class,
            \App\Library\Assistant\Tools\Contacts\ImportContactsTool::class,
            \App\Library\Assistant\Tools\Contacts\AddContactTagTool::class,
            \App\Library\Assistant\Tools\Contacts\RemoveContactTagTool::class,
            \App\Library\Assistant\Tools\Contacts\UnsubscribeContactsTool::class,
            \App\Library\Assistant\Tools\Contacts\CreateContactGroupTool::class,
            \App\Library\Assistant\Tools\Contacts\CreateCustomFieldTool::class,
            \App\Library\Assistant\Tools\Contacts\SetCustomFieldTool::class,
            \App\Library\Assistant\Tools\Contacts\DeleteContactTool::class,
        ];
    }

    public function keywords(): array
    {
        return ['contact', 'contacts', 'customer', 'customers', 'lead', 'leads', 'tag', 'tags', 'group', 'segment', 'audience', 'import', 'csv', 'spreadsheet', 'duplicate', 'merge', 'export', 'download', 'find', 'who', 'everyone', 'people', 'unsubscribe', 'opt out', 'phone', 'email', 'field'];
    }
}
