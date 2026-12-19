<?php

namespace App\Library\Crm;

use Illuminate\Database\Eloquent\Builder;

/**
 * The ONE way a list of contacts (or of rows that point at a contact) is narrowed by tag. `any`: the contact has at least one
 * of the tags. `all`: it has every one. `none`: it has none of them. Membership is read from contact_tags alone, and the ids
 * are this Business's own tags (the caller resolves them), so another Business's tag can never match.
 */
final class ContactTagFilter
{
    public const MODES = ['any', 'all', 'none'];

    /**
     * @param  string  $contactIdColumn  the column holding the contact id, e.g. `contacts.id` or `crm_opportunities.contact_id`
     * @param  list<int>  $tagIds
     */
    public static function apply(Builder $query, string $contactIdColumn, array $tagIds, string $mode): void
    {
        if ($tagIds === []) {
            return;
        }

        $member = static fn ($sub, array $ids) => $sub->selectRaw('1')->from('contact_tags')
            ->whereColumn('contact_tags.contact_id', $contactIdColumn)
            ->whereIn('contact_tags.tag_id', $ids);

        match ($mode) {
            'none' => $query->whereNotExists(fn ($sub) => $member($sub, $tagIds)),
            'all' => collect($tagIds)->each(fn (int $id) => $query->whereExists(fn ($sub) => $member($sub, [$id]))),
            default => $query->whereExists(fn ($sub) => $member($sub, $tagIds)),
        };
    }

    public static function mode(mixed $value): string
    {
        return in_array($value, self::MODES, true) ? (string) $value : 'any';
    }
}
