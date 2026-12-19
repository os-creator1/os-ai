<?php

namespace App\Repositories\Contracts;

use App\Models\Business;
use App\Models\Tag;
use Illuminate\Support\Collection;

/**
 * Contact Tags foundation §3 — pure persistence for the `tags` table.
 * Carries no tenancy decision of its own beyond scoping every query to the
 * given Business; the uniqueness/archiving RULES live in `TagManager`, the
 * one canonical boundary above this repository.
 */
interface TagRepository extends BaseRepository
{
    public function findByUid(Business $business, string $uid): ?Tag;

    public function findByNormalizedName(Business $business, string $normalizedName): ?Tag;

    public function create(Business $business, string $name, string $normalizedName, ?string $color = null): Tag;

    public function rename(Tag $tag, string $name, string $normalizedName): Tag;

    public function archive(Tag $tag): Tag;

    public function restore(Tag $tag): Tag;

    public function recolor(Tag $tag, ?string $color): Tag;

    /** Removes the tag row; its contact memberships go with it (FK cascade). Never a contact. */
    public function delete(Tag $tag): void;

    /**
     * Contacts wearing each tag, keyed by tag id.
     *
     * @return array<int, int>
     */
    public function contactCounts(Business $business): array;

    /** @return Collection<int, Tag> */
    public function listForBusiness(Business $business, bool $includeArchived = false): Collection;
}
