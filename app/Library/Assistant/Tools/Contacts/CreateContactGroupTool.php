<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Models\ContactGroups;
use App\Repositories\Contracts\ContactsRepository;

final class CreateContactGroupTool extends BaseAction
{
    protected const KEY = 'create_contact_group';

    protected const TITLE = 'Create a contact group';

    protected const MODULE = 'contacts';

    protected const PERMISSIONS = ['create_contact_group'];

    public function __construct(private readonly ContactsRepository $contacts)
    {
    }

    public function description(): string
    {
        return 'Create a new (empty) contact group/list. args: name.';
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'min:2', 'max:100']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $name = trim((string) $args['name']);

        if ($this->taken($context, $name)) {
            throw new AssistantActionRefused('duplicate_name', "You already have a group called \"{$name}\".");
        }

        return new ActionPreview(
            title: 'Create contact group',
            lines: [$this->line('Name', $name)],
            effects: ['An empty group is created. Nothing is sent.'],
            recipients: [],
            cost: null,
            resolved: ['name' => $name],
            confirmLabel: 'Create group',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return ['taken' => $this->taken($context, (string) $resolved['name'])];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        if ($this->taken($context, (string) $resolved['name'])) {
            throw new AssistantActionRefused('duplicate_name', 'A group with that name now exists.');
        }

        $group = $this->contacts->store(['name' => $resolved['name'], 'business_id' => $context->business->id, 'user_id' => $context->business->customer_id]);

        return new ActionOutcome("The group \"{$group->name}\" was created.", $this->url($context, 'customer.workspaces.businesses.people.index'), ['group_uid' => (string) $group->uid]);
    }

    private function taken(AssistantContext $context, string $name): bool
    {
        return ContactGroups::query()->where('business_id', $context->business->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists();
    }
}
