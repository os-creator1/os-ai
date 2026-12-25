<?php

namespace App\Library\Assistant\Tools\Contacts;

final class AddContactTagTool extends TagContactsAction
{
    protected const KEY = 'add_contact_tag';

    protected const TITLE = 'Tag contacts';

    public function description(): string
    {
        return 'Add a tag (created if new) to contacts. args: tag, and ONE audience: contacts (list of names/phones), group, with_tag, or everyone:true. Audience may also be segment (saved name) or where (conditions as in find_contacts).';
    }

    protected function removing(): bool
    {
        return false;
    }
}
