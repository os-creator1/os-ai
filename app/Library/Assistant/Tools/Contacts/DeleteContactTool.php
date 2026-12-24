<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\RefusesInDemo;
use App\Models\ContactGroups;
use App\Repositories\Contracts\ContactsRepository;

/** Delete one named contact, through the same repository call as the contact list. Deliberately one at a time. */
final class DeleteContactTool extends BaseAction
{
    use RefusesInDemo;

    protected const KEY = 'delete_contact';

    protected const TITLE = 'Delete a contact';

    protected const MODULE = 'contacts';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['delete_contact', 'view_contact'];

    public function __construct(private readonly ContactsRepository $contacts)
    {
    }

    public function description(): string
    {
        return 'Permanently delete ONE contact. args: contact (name or number).';
    }

    public function rules(): array
    {
        return ['contact' => ['required', 'string', 'max:120']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $found = $this->oneContact($context, (string) $args['contact']);

        return new ActionPreview(
            title: 'Delete contact',
            lines: [$this->line('Contact', $this->label($found)), $this->line('Phone', (string) $found['phone'])],
            effects: ['This cannot be undone.'],
            recipients: [$this->label($found)],
            cost: null,
            resolved: ['contact_uid' => (string) $found['uid']],
            confirmLabel: 'Delete',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $contact = $this->contactOrRefuse($context, (string) $resolved['contact_uid']);

        return [(string) $contact->phone, (int) $contact->group_id];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $contact = $this->contactOrRefuse($context, (string) $resolved['contact_uid']);
        $group = ContactGroups::query()->where('business_id', $context->business->id)->find($contact->group_id)
            ?? throw new AssistantActionRefused('contact_changed', 'That contact is no longer available, so nothing was deleted.');

        if (! $this->contacts->contactDestroy($group, $contact->uid)) {
            throw new AssistantActionRefused('not_deleted', 'That contact could not be deleted.');
        }

        return new ActionOutcome('The contact was deleted.');
    }
}
