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

/** Delete a named set, group or tag of contacts (never "everyone"), bounded and bound to exactly the previewed records. */
final class DeleteContactsTool extends BaseAction
{
    use RefusesInDemo;
    use SelectsContacts;

    private const MOST = 100;

    protected const KEY = 'delete_contacts';

    protected const TITLE = 'Delete several contacts';

    protected const MODULE = 'contacts';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['delete_contact', 'view_contact'];

    public function __construct(private readonly ContactsRepository $contacts)
    {
    }

    public function description(): string
    {
        return 'Permanently delete several contacts (at most ' . self::MOST . '). args: contacts (names), group or with_tag. Audience may also be segment (saved name) or where (conditions as in find_contacts).';
    }

    public function rules(): array
    {
        return array_diff_key($this->audienceRules(), ['everyone' => 1]);
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $this->refuseInDemo();

        if (empty($args['contacts']) && empty($args['group']) && empty($args['with_tag'])) {
            throw new AssistantMissingInformation(['Which contacts should be deleted? Name them, or give a group or a tag.']);
        }

        $audience = $this->selectContacts($context, $args);

        if (count($audience['ids']) > self::MOST) {
            throw new AssistantActionRefused('audience_too_large', 'That is ' . count($audience['ids']) . ' contacts. I delete at most ' . self::MOST . ' at once; use the contact list for more.');
        }

        return new ActionPreview(
            title: 'Delete ' . count($audience['ids']) . ' contacts',
            lines: [$this->line('Audience', $audience['description']), $this->line('Examples', implode(', ', array_slice($audience['names'], 0, 10)))],
            effects: ['This cannot be undone.'],
            recipients: $audience['names'],
            cost: null,
            resolved: ['ids' => $audience['ids']],
            confirmLabel: 'Delete',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return Contacts::query()->whereIn('id', $this->visible($context, $resolved['ids']))->orderBy('id')->get(['id', 'group_id', 'phone'])
            ->map(fn ($c): array => [(int) $c->id, (int) $c->group_id, (string) $c->phone])->all();
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $visible = $this->visible($context, $resolved['ids']);

        if (count($visible) !== count($resolved['ids'])) {
            throw new AssistantActionRefused('contact_changed', 'Some of those contacts are no longer available to you, so nothing was deleted.');
        }

        $byGroup = Contacts::query()->whereIn('id', $visible)->get(['uid', 'group_id'])->groupBy('group_id');

        foreach ($byGroup as $groupId => $rows) {
            $group = ContactGroups::query()->where('business_id', $context->business->id)->find($groupId)
                ?? throw new AssistantActionRefused('contact_changed', 'One of the groups is no longer available, so nothing was deleted.');
            $this->contacts->batchContactDestroy($group, $rows->pluck('uid')->all());
        }

        return new ActionOutcome(count($resolved['ids']) . ' contacts were deleted.');
    }
}
