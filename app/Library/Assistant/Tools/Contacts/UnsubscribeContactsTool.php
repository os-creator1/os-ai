<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsContacts;
use App\Models\ContactGroups;
use App\Models\Contacts;

/**
 * Opt contacts OUT of texts. There is deliberately no way to opt anyone back in from chat: consent is the person's to
 * give, and re-subscribing is not offered.
 */
final class UnsubscribeContactsTool extends BaseAction
{
    use SelectsContacts;

    protected const KEY = 'unsubscribe_contacts';

    protected const TITLE = 'Unsubscribe contacts';

    protected const MODULE = 'contacts';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['update_contact'];

    public function description(): string
    {
        return 'Stop texting contacts who asked to opt out. args: ONE audience: contacts (list), group, or with_tag. You can NEVER subscribe anyone back. Audience may also be segment (saved name) or where (conditions as in find_contacts).';
    }

    public function rules(): array
    {
        return array_diff_key($this->audienceRules(), ['everyone' => true]);
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $audience = $this->selectContacts($context, $args);
        $ids = $this->subscribed($context, $audience['ids']);

        if ($ids === []) {
            throw new AssistantActionRefused('already_unsubscribed', 'Those contacts are already unsubscribed.');
        }

        return new ActionPreview(
            title: 'Unsubscribe contacts',
            lines: [$this->line('Audience', $audience['description']), $this->line('Contacts that change', (string) count($ids)), $this->line('Examples', implode(', ', array_slice($audience['names'], 0, 5)))],
            effects: ['These contacts stop receiving your text messages and campaigns.', 'This cannot be reversed from chat; a contact opts back in themselves.'],
            recipients: [],
            cost: null,
            resolved: ['ids' => $ids],
            confirmLabel: 'Unsubscribe',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return ['subscribed' => $this->subscribed($context, $resolved['ids'])];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $ids = $this->subscribed($context, $resolved['ids']);
        $count = Contacts::query()->where('business_id', $context->business->id)->whereIn('id', $ids)->update(['status' => 'unsubscribe']);

        foreach (ContactGroups::query()->where('business_id', $context->business->id)->whereIn('id', Contacts::query()->whereIn('id', $ids)->select('group_id'))->get() as $group) {
            $group->updateCache();
        }

        return new ActionOutcome($count . ' contact' . ($count === 1 ? ' was' : 's were') . ' unsubscribed.', $this->url($context, 'customer.workspaces.businesses.people.index'), ['count' => $count]);
    }

    /** @param array<int, int> $ids @return array<int, int> */
    private function subscribed(AssistantContext $context, array $ids): array
    {
        return Contacts::query()
            ->where('business_id', $context->business->id)
            ->whereIn('id', $this->visible($context, $ids))
            ->where('status', 'subscribe')
            ->orderBy('id')
            ->pluck('id')->map(fn ($v): int => (int) $v)->all();
    }
}
