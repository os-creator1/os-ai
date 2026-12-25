<?php

namespace App\Library\Assistant\Tools\Support;

use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Contacts\ContactDirectory;
use App\Models\ContactGroups;
use App\Models\Contacts;
use App\Models\ContactTag;
use App\Models\Tag;

/**
 * A bulk audience: named contacts, a group, a tag, or everyone — always narrowed to what this actor can see. The ids
 * are resolved at preview time and STORED, so the confirmation is bound to exactly that recipient set; a change to who
 * matches makes the proposal stale.
 */
trait SelectsContacts
{
    protected const MAX_BULK = 500;

    /** @return array<string, mixed> */
    protected function audienceRules(): array
    {
        return [
            'contacts' => ['nullable', 'array', 'max:20'],
            'contacts.*' => ['string', 'max:80'],
            'group' => ['nullable', 'string', 'max:120'],
            'with_tag' => ['nullable', 'string', 'max:60'],
            'everyone' => ['nullable', 'boolean'],
            'segment' => ['nullable', 'string', 'max:80'],
        ] + ContactConditions::rules();
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{ids: array<int, int>, description: string, names: array<int, string>, selector: array<string, mixed>}
     */
    protected function selectContacts(AssistantContext $context, array $args): array
    {
        $selector = array_filter(array_intersect_key($args, array_flip(['contacts', 'group', 'with_tag', 'everyone', 'where', 'segment'])), fn ($v) => $v !== null && $v !== [] && $v !== false && $v !== '');

        if ($selector === []) {
            throw new AssistantMissingInformation(['Which contacts? Name them, or give a group, a tag, a condition, or say everyone.']);
        }

        if (isset($selector['segment'])) {
            $segment = \App\Models\AssistantSegment::query()->where('business_id', $context->business->id)->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $selector['segment'])])->first()
                ?? throw new AssistantMissingInformation(["I couldn't find a segment called \"{$selector['segment']}\". Which one?"]);
            $selector['where'] = array_merge((array) $segment->conditions, (array) ($selector['where'] ?? []));
        }

        if (isset($selector['contacts'])) {
            $uids = array_map(fn (string $ref): string => $this->oneContact($context, $ref)['uid'], array_values($selector['contacts']));
            $selector = ['uids' => array_values(array_unique($uids))];
        }

        $ids = $this->matching($context, $selector);

        if ($ids === []) {
            throw new AssistantActionRefused('empty_audience', 'No contacts match that, so there is nothing to change.');
        }

        if (count($ids) > self::MAX_BULK) {
            throw new AssistantActionRefused('audience_too_large', 'That is ' . count($ids) . ' contacts. I can change at most ' . self::MAX_BULK . ' at once; narrow it by group or tag.');
        }

        $names = array_values(array_map(fn (array $c): string => (string) ($c['name'] ?: $c['phone']), app(ContactDirectory::class)->summaries($context->business, array_slice($ids, 0, 10), (int) $context->user->id)));
        $description = match (true) {
            isset($selector['uids']) => count($ids) === 1 ? '1 named contact' : count($ids) . ' named contacts',
            isset($selector['group']) => 'Group "' . $selector['group'] . '"' . (isset($selector['with_tag']) ? ' tagged "' . $selector['with_tag'] . '"' : ''),
            isset($selector['with_tag']) => 'Contacts tagged "' . $selector['with_tag'] . '"',
            isset($selector['segment']) => 'Segment "' . $selector['segment'] . '"',
            isset($selector['where']) => 'Contacts matching ' . $this->describeConditions((array) $selector['where']),
            default => 'Everyone',
        };

        return ['ids' => $ids, 'description' => $description . ' (' . count($ids) . ')', 'names' => $names, 'selector' => $selector];
    }

    /** @param array<string, mixed> $selector @return array<int, int> sorted */
    protected function matching(AssistantContext $context, array $selector): array
    {
        $query = Contacts::query()
            ->where('business_id', $context->business->id)
            ->whereIn('id', app(ContactDirectory::class)->matchingContactIds($context->business, '', (int) $context->user->id));

        if (isset($selector['uids'])) {
            $query->whereIn('uid', $selector['uids']);
        }

        if (isset($selector['group'])) {
            $group = ContactGroups::query()->where('business_id', $context->business->id)->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $selector['group'])])->first()
                ?? throw new AssistantMissingInformation(["I couldn't find a group called \"{$selector['group']}\". Which group?"]);
            $query->where('group_id', $group->id);
        }

        if (isset($selector['with_tag'])) {
            $tag = $this->existingTag($context, (string) $selector['with_tag']);
            $query->whereIn('id', ContactTag::query()->where('tag_id', $tag->id)->select('contact_id'));
        }

        if (isset($selector['where'])) {
            app(ContactConditions::class)->apply($query, $context, (array) $selector['where']);
        }

        return $query->orderBy('id')->limit(self::MAX_BULK + 1)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @param array<string, mixed> $where */
    protected function describeConditions(array $where): string
    {
        return implode(', ', array_map(fn (string $k, mixed $v): string => str_replace('_', ' ', $k) . ': ' . (is_bool($v) ? ($v ? 'yes' : 'no') : str_replace('_', ' ', (string) $v)), array_keys($where), $where));
    }

    /**
     * Which of already-chosen records this actor can still see. Filtered before any limit, so a large Business never
     * loses one, and re-read at confirmation so lost Location access stops the change.
     *
     * @param  array<int, int>  $ids
     * @return array<int, int> sorted
     */
    protected function visible(AssistantContext $context, array $ids): array
    {
        return Contacts::query()
            ->where('business_id', $context->business->id)
            ->whereIn('id', $ids)
            ->whereIn('id', app(ContactDirectory::class)->matchingContactIds($context->business, '', (int) $context->user->id))
            ->orderBy('id')
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    protected function existingTag(AssistantContext $context, string $name): Tag
    {
        return Tag::query()->where('business_id', $context->business->id)->whereNull('archived_at')->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])->first()
            ?? throw new AssistantMissingInformation(["I couldn't find a tag called \"{$name}\". Which tag?"]);
    }
}
