<?php

namespace App\Library\Assistant\Tools\Contacts;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Capability\ReversibleAction;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsContacts;
use App\Library\Crm\TagManager;
use App\Models\Contacts;
use App\Models\ContactTag;
use App\Models\Tag;

/** Shared body of adding and removing a tag across a bulk audience, through TagManager (events and automations run). */
abstract class TagContactsAction extends BaseAction implements ReversibleAction
{
    use SelectsContacts;

    protected const MODULE = 'contacts';

    protected const RISK = Risk::Medium;

    protected const PERMISSIONS = ['update_contact'];

    protected const FEATURES = ['crm'];

    protected const REVERSIBLE = true;

    public function __construct(protected readonly TagManager $tags)
    {
    }

    abstract protected function removing(): bool;

    public function rules(): array
    {
        return ['tag' => ['required', 'string', 'min:1', 'max:60']] + $this->audienceRules();
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $name = trim((string) $args['tag']);
        $tag = $this->removing()
            ? $this->existingTag($context, $name)
            : Tag::query()->where('business_id', $context->business->id)->whereNull('archived_at')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        $audience = $this->selectContacts($context, $args);
        $changing = $this->changing($context, $audience['ids'], $tag);

        if ($changing === []) {
            throw new AssistantActionRefused('nothing_to_change', $this->removing() ? 'None of those contacts has that tag.' : 'All of those contacts already have that tag.');
        }

        $verb = $this->removing() ? 'Remove tag' : 'Add tag';

        return new ActionPreview(
            title: $verb . ' "' . ($tag?->name ?? $name) . '"',
            lines: [
                $this->line('Audience', $audience['description']),
                $this->line('Contacts that change', (string) count($changing)),
                $this->line('Examples', implode(', ', array_slice($audience['names'], 0, 5))),
            ],
            effects: array_values(array_filter([
                $tag === null ? 'The tag "' . $name . '" is new and will be created.' : null,
                'Automations that watch this tag will run for the contacts that change. No message is sent by this step itself.',
            ])),
            recipients: [],
            cost: null,
            resolved: ['tag' => $tag?->name ?? $name, 'ids' => $changing, 'new_tag' => $tag === null],
            confirmLabel: $verb,
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        $tag = Tag::query()->where('business_id', $context->business->id)->whereNull('archived_at')->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $resolved['tag'])])->first();

        return ['changing' => $this->changing($context, $resolved['ids'], $tag), 'tag' => $tag?->id];
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $tag = Tag::query()->where('business_id', $context->business->id)->whereNull('archived_at')->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $resolved['tag'])])->first();

        if ($tag === null) {
            if ($this->removing()) {
                throw new AssistantActionRefused('tag_gone', 'That tag no longer exists.');
            }

            $tag = $this->tags->createTag($context->business, (string) $resolved['tag']);
        }

        $done = [];

        foreach (Contacts::query()->where('business_id', $context->business->id)->whereIn('id', $resolved['ids'])->get() as $contact) {
            $changed = $this->removing()
                ? $this->tags->detachTag($context->business, $contact, $tag)
                : $this->tags->attachTag($context->business, $contact, $tag) !== null;

            if ($changed) {
                $done[] = (int) $contact->id;
            }
        }

        return new ActionOutcome(
            ($this->removing() ? 'Removed' : 'Added') . ' the tag "' . $tag->name . '" ' . ($this->removing() ? 'from ' : 'to ') . count($done) . ' contact' . (count($done) === 1 ? '' : 's') . '.',
            $this->url($context, 'customer.workspaces.businesses.people.index'),
            ['tag' => $tag->name, 'ids' => $done],
        );
    }

    public function inverse(AssistantContext $context, array $resolved, array $details): ?array
    {
        $uids = Contacts::query()->where('business_id', $context->business->id)->whereIn('id', $details['ids'] ?? [])->pluck('uid')->all();

        // The named-contact form is bounded; a larger change is undone by tag from the Contacts page.
        return $uids === [] || count($uids) > 20 ? null : [$this->removing() ? 'add_contact_tag' : 'remove_contact_tag', ['tag' => $details['tag'], 'contacts' => array_map(fn (string $u): string => (string) Contacts::query()->where('uid', $u)->value('phone'), $uids)]];
    }

    /** @param array<int, int> $ids @return array<int, int> those whose tag state this action would change */
    private function changing(AssistantContext $context, array $ids, ?Tag $tag): array
    {
        $visible = array_values(array_intersect($ids, $this->matching($context, ['everyone' => true])));

        if ($tag === null) {
            return $visible;
        }

        $has = ContactTag::query()->where('tag_id', $tag->id)->whereIn('contact_id', $visible)->pluck('contact_id')->map(fn ($v): int => (int) $v)->all();

        return array_values($this->removing() ? array_intersect($visible, $has) : array_diff($visible, $has));
    }
}
