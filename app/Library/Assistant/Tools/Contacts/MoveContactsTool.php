<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\RefusesInDemo;
use App\Library\Assistant\Tools\Support\SelectsContacts;
use App\Models\ContactGroups;
use App\Models\Contacts;
use App\Repositories\Contracts\ContactsRepository;

/** Move a set of contacts to another list, through the contact list's own bulk move. */
final class MoveContactsTool extends BaseAction
{
    use RefusesInDemo;
    use SelectsContacts;

    protected const KEY = 'move_contacts';

    protected const TITLE = 'Move contacts to a group';

    protected const MODULE = 'contacts';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['update_contact', 'view_contact'];

    public function __construct(private readonly ContactsRepository $contacts)
    {
    }

    public function description(): string
    {
        return 'Move contacts into another group. args: to (group name) and who: contacts (names), group, with_tag or everyone. Audience may also be segment (saved name) or where (conditions as in find_contacts).';
    }

    public function rules(): array
    {
        return ['to' => ['required', 'string', 'max:120']] + $this->audienceRules();
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();
        $target = ContactGroups::query()->where('business_id', $context->business->id)->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $args['to']))])->first()
            ?? throw new AssistantMissingInformation(["I couldn't find a group called \"{$args['to']}\". Which group?"], ContactGroups::query()->where('business_id', $context->business->id)->orderBy('name')->limit(8)->pluck('name')->all());
        $audience = $this->selectContacts($context, $args);
        $moving = Contacts::query()->whereIn('id', $audience['ids'])->where('group_id', '!=', $target->id)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($moving === []) {
            throw new AssistantActionRefused('nothing_to_change', 'Those contacts are already in that group.');
        }

        return new ActionPreview(
            title: 'Move contacts',
            lines: [$this->line('Audience', $audience['description']), $this->line('Contacts that move', (string) count($moving)), $this->line('Into', (string) $target->name), $this->line('Examples', implode(', ', array_slice($audience['names'], 0, 5)))],
            effects: ['They leave their current group.'],
            recipients: [],
            cost: null,
            resolved: ['ids' => $moving, 'group_id' => (int) $target->id],
            confirmLabel: 'Move',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return [
            'contacts' => Contacts::query()->whereIn('id', $this->visible($context, $resolved['ids']))->orderBy('id')->get(['id', 'group_id'])->map(fn ($c): array => [(int) $c->id, (int) $c->group_id])->all(),
            'target' => ContactGroups::query()->where('business_id', $context->business->id)->whereKey($resolved['group_id'])->exists(),
        ];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $visible = $this->visible($context, $resolved['ids']);

        if (count($visible) !== count($resolved['ids'])) {
            throw new AssistantActionRefused('contact_changed', 'Some of those contacts are no longer available to you, so nothing was moved.');
        }

        $byGroup = Contacts::query()->whereIn('id', $visible)->get(['uid', 'group_id'])->groupBy('group_id');

        foreach ($byGroup as $groupId => $rows) {
            $source = ContactGroups::query()->where('business_id', $context->business->id)->find($groupId)
                ?? throw new AssistantActionRefused('contact_changed', 'One of the groups is no longer available, so nothing was moved.');
            $this->contacts->batchContactMove($source, ['ids' => $rows->pluck('uid')->all(), 'target_group' => $resolved['group_id']]);
        }

        $count = count($resolved['ids']);

        return new ActionOutcome($count . ' ' . ($count === 1 ? 'contact' : 'contacts') . ' moved.', $this->url($context, 'customer.workspaces.businesses.people.index'));
    }
}
