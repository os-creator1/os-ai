<?php

namespace App\Library\Crm;

use App\Events\Crm\ContactTagAdded;
use App\Events\Crm\ContactTagRemoved;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Models\Business;
use App\Models\ContactTag;
use App\Models\Contacts;
use App\Models\Tag;
use App\Repositories\Contracts\ContactTagRepository;
use App\Repositories\Contracts\TagRepository;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Contact Tags foundation §3 — THE ONE canonical boundary for creating,
 * renaming, archiving, attaching and detaching tags. Controllers, and any
 * future Automation node, call this class — never
 * `TagRepository`/`ContactTagRepository` directly, and never a raw pivot
 * write — mirroring `CrmOpportunityService`'s own exact role in this
 * codebase: tenancy is RE-DERIVED here on every call, never assumed of the
 * caller, and every mutation is one transaction.
 *
 * CORRECTED (independent review, correction round 1). The first revision's
 * tenancy "re-derivation" read `$contact->business_id`/`$tag->business_id`
 * straight off the MODEL INSTANCE the caller handed in — which is exactly
 * as trustworthy as that caller's own code, not the database. `contact_tags`
 * carries no composite `(contact_id, business_id)` FK (only a plain
 * `contact_id` FK — see the migration's own docblock for why a composite FK
 * into the shared `contacts` table was judged disproportionate), so nothing
 * stopped a genuinely real Contact row belonging to Business B, loaded once,
 * then handed around with its in-memory `business_id` property mutated to
 * Business A, from reaching `attachTag()`/`detachTag()` and succeeding.
 *
 * Every method below that accepts an existing `Contact` or `Tag` now
 * re-reads that row FRESH, by primary key, from the database — inside the
 * mutation's own transaction, with a row lock where a concurrent mutation
 * of the SAME row could otherwise race this check — and compares THAT
 * freshly loaded row's `business_id` to the given Business. Every
 * subsequent repository call and event field uses the freshly loaded
 * AUTHORITATIVE model, never the caller's original instance: a caller
 * cannot smuggle a stale `location_id` or `name` into an event, because the
 * event is built from data this class itself just read.
 */
class TagManager
{
    private readonly TagDependencies $dependencies;

    public function __construct(
        private readonly TagRepository $tags,
        private readonly ContactTagRepository $contactTags,
        ?TagDependencies $dependencies = null,
    ) {
        $this->dependencies = $dependencies ?? app(TagDependencies::class);
    }

    /**
     * CORRECTED (correction round 1, §2) — the pre-write
     * `findByNormalizedName()` check is a courtesy for the ordinary case
     * (a fast, friendly `CrmRuleException` instead of a round-trip to the
     * database), never the actual safety guarantee: `tags_business_normalized
     * _unique` is. A concurrent create of the same normalized name that
     * wins the race is let through by that check and then refused by the
     * unique index itself — caught here and translated into the SAME
     * customer-safe exception, never a raw `UniqueConstraintViolationException`
     * reaching the caller.
     *
     * CORRECTED FURTHER (correction round 2) — `tags` also carries a `uid`
     * unique constraint (and any future one this class does not yet know
     * about). Catching `UniqueConstraintViolationException` broadly and
     * ALWAYS translating it to "a tag named X already exists" would
     * misreport a completely unrelated collision as a duplicate name. The
     * catch now re-queries `(business_id, normalized_name)` — the ONE fact
     * that actually proves a normalized-name race is what lost — and only
     * translates when that query confirms it; any other cause is rethrown
     * exactly as the database reported it.
     */
    public function createTag(Business $business, string $name, ?string $color = null): Tag
    {
        [$displayName, $normalized] = $this->normalize($name);
        $color = TagPalette::normalize($color);

        if ($this->tags->findByNormalizedName($business, $normalized) !== null) {
            throw new CrmRuleException("A tag named \"{$displayName}\" already exists.");
        }

        try {
            return DB::transaction(fn () => $this->tags->create($business, $displayName, $normalized, $color));
        } catch (UniqueConstraintViolationException $exception) {
            if ($this->tags->findByNormalizedName($business, $normalized) !== null) {
                throw new CrmRuleException("A tag named \"{$displayName}\" already exists.");
            }

            // Some OTHER unique constraint lost the race (e.g. `uid`) —
            // never disguised as a duplicate name.
            throw $exception;
        }
    }

    public function renameTag(Business $business, Tag $tag, string $name): Tag
    {
        [$displayName, $normalized] = $this->normalize($name);

        return DB::transaction(function () use ($business, $tag, $displayName, $normalized): Tag {
            $authoritative = $this->authoritativeTag($business, $tag, lock: true);

            $existing = $this->tags->findByNormalizedName($business, $normalized);

            if ($existing !== null && (int) $existing->id !== (int) $authoritative->id) {
                throw new CrmRuleException("A tag named \"{$displayName}\" already exists.");
            }

            // Renaming never touches `contact_tags`: every existing membership
            // row references `tag_id`, not the name, so every Contact already
            // wearing this tag keeps it, under its new display name, with zero
            // additional writes.
            try {
                return $this->tags->rename($authoritative, $displayName, $normalized);
            } catch (UniqueConstraintViolationException $exception) {
                // Correction round 1, §2 — a concurrent create/rename to the
                // same normalized name won the race between the check above
                // and this write; the row lock narrows the window to almost
                // nothing, but "almost" is not "never", so the unique index
                // is still the real backstop.
                //
                // Correction round 2 — only translate when that is
                // PROVABLY what happened: re-query the normalized name and
                // require the collision to belong to some OTHER tag (never
                // this one). `uid` is also unique on `tags`; an unrelated
                // violation is rethrown exactly as reported, never
                // disguised as a duplicate name.
                $collision = $this->tags->findByNormalizedName($business, $normalized);

                if ($collision !== null && (int) $collision->id !== (int) $authoritative->id) {
                    throw new CrmRuleException("A tag named \"{$displayName}\" already exists.");
                }

                throw $exception;
            }
        });
    }

    public function archiveTag(Business $business, Tag $tag): Tag
    {
        return DB::transaction(function () use ($business, $tag): Tag {
            $authoritative = $this->authoritativeTag($business, $tag, lock: true);

            // Archiving never touches `contact_tags` — see the
            // `create_tags_table` migration's own docblock. Every existing
            // membership row is left exactly as it is.
            return $this->tags->archive($authoritative);
        });
    }

    /**
     * Idempotent: attaching an already-attached pair returns null and fires
     * no event — neither a second membership row nor a second
     * `ContactTagAdded` occurrence is ever created, including under a
     * genuine concurrent race (the repository's own unique-constraint catch
     * handles that, not a check here).
     *
     * `$origin` is an OPAQUE causation reference a caller may attach (the
     * Automations engine passes `automation_step_run:{id}`). It is copied onto
     * the event verbatim and never interpreted here, so this domain stays
     * ignorant of who consumes it while a consumer can tell its own writes apart
     * from a person's — the one thing loop prevention needs.
     */
    public function attachTag(Business $business, Contacts $contact, Tag $tag, ?string $origin = null): ?ContactTag
    {
        return DB::transaction(function () use ($business, $contact, $tag, $origin): ?ContactTag {
            // Lock order fixed (Contact, then Tag) everywhere both are
            // locked in this class, so two concurrent attach/detach calls
            // naming the same pair in either argument order can never
            // deadlock against each other.
            $authoritativeContact = $this->authoritativeContact($business, $contact, lock: true);
            $authoritativeTag = $this->authoritativeTag($business, $tag, lock: true);

            if ($authoritativeTag->isArchived()) {
                throw new CrmRuleException("The tag \"{$authoritativeTag->name}\" is archived and cannot be attached to a new contact.");
            }

            $membership = $this->contactTags->attach($authoritativeContact, $authoritativeTag);

            if ($membership === null) {
                return null;
            }

            ContactTagAdded::dispatch(
                businessId: (int) $business->id,
                contactId: (int) $authoritativeContact->id,
                tagId: (int) $authoritativeTag->id,
                tagName: $authoritativeTag->name,
                locationId: $authoritativeContact->location_id !== null ? (int) $authoritativeContact->location_id : null,
                membershipId: (int) $membership->id,
                origin: $origin,
            );

            return $membership;
        });
    }

    /**
     * Idempotent: detaching an already-absent pair returns false and fires
     * no event, including under a genuine concurrent race against another
     * detach of the same row.
     */
    public function detachTag(Business $business, Contacts $contact, Tag $tag): bool
    {
        return $this->detachMembership($business, $contact, $tag) !== null;
    }

    /**
     * The one detach implementation: `detachTag()` is its boolean view. Returns
     * the id of the membership row it removed (the id the `ContactTagRemoved`
     * occurrence key is built from), or null when the pair was already absent.
     * `$origin` is the same opaque causation reference `attachTag()` takes.
     */
    public function detachMembership(Business $business, Contacts $contact, Tag $tag, ?string $origin = null): ?int
    {
        return DB::transaction(function () use ($business, $contact, $tag, $origin): ?int {
            $authoritativeContact = $this->authoritativeContact($business, $contact, lock: true);
            $authoritativeTag = $this->authoritativeTag($business, $tag, lock: true);

            $membershipId = $this->contactTags->detach($authoritativeContact, $authoritativeTag);

            if ($membershipId === null) {
                return null;
            }

            ContactTagRemoved::dispatch(
                businessId: (int) $business->id,
                contactId: (int) $authoritativeContact->id,
                tagId: (int) $authoritativeTag->id,
                tagName: $authoritativeTag->name,
                locationId: $authoritativeContact->location_id !== null ? (int) $authoritativeContact->location_id : null,
                membershipId: $membershipId,
                origin: $origin,
            );

            return $membershipId;
        });
    }

    /**
     * Inline creation ("+ Create …" in a tag picker): the existing tag when one
     * already has this name — compared the way uniqueness is, so "VIP", "vip"
     * and " Vip " are one tag — otherwise a new one.
     *
     * Creating a tag attaches it to nobody and fires no event, so it can never
     * start an automation; only attaching it later does, as it always did.
     * An archived tag with the same name is never silently reused or revived.
     *
     * @return array{0: Tag, 1: bool} the tag, and whether it was just created
     */
    public function findOrCreateTag(Business $business, string $name, ?string $color = null): array
    {
        [$displayName, $normalized] = $this->normalize($name);

        $existing = $this->tags->findByNormalizedName($business, $normalized);

        if ($existing !== null) {
            if ($existing->isArchived()) {
                throw new CrmRuleException("\"{$existing->name}\" is archived. Restore it in Settings → Tags to use it again.");
            }

            return [$existing, false];
        }

        try {
            return [$this->createTag($business, $displayName, $color), true];
        } catch (CrmRuleException $exception) {
            // A concurrent create of the same name won: hand back that tag.
            $winner = $this->tags->findByNormalizedName($business, $normalized);

            if ($winner !== null && ! $winner->isArchived()) {
                return [$winner, false];
            }

            throw $exception;
        }
    }

    /** Rename and/or recolour in one step; a null `$color` clears it back to the default. */
    public function updateTag(Business $business, Tag $tag, string $name, ?string $color): Tag
    {
        $color = TagPalette::normalize($color);

        return DB::transaction(function () use ($business, $tag, $name, $color): Tag {
            $renamed = $this->renameTag($business, $tag, $name);

            return $this->tags->recolor($renamed, $color);
        });
    }

    public function restoreTag(Business $business, Tag $tag): Tag
    {
        return DB::transaction(fn (): Tag => $this->tags->restore($this->authoritativeTag($business, $tag, lock: true)));
    }

    /**
     * Permanently deletes tags. All or none: if any named tag is still used by
     * an automation nothing is deleted and the refusal names each one.
     *
     * Only the tag and its memberships are removed (`contact_tags` cascades from
     * the tag). Contacts, conversations and opportunities are untouched, and no
     * "tag removed" occurrence is raised — an administrative clean-up is not a
     * person taking a tag off a contact, so it never starts an automation.
     *
     * @param  list<Tag>  $tags
     * @return array{deleted: int, detached: int}
     *
     * @throws TagInUseException
     */
    public function deleteTags(Business $business, array $tags, string $workspaceUid, string $businessUid): array
    {
        if ($tags === []) {
            throw new CrmRuleException('Choose at least one tag.');
        }

        return DB::transaction(function () use ($business, $tags, $workspaceUid, $businessUid): array {
            $authoritative = collect($tags)
                ->map(fn (Tag $tag): Tag => $this->authoritativeTag($business, $tag, lock: true))
                ->unique('id')
                ->values();

            $uses = $this->dependencies->forBusiness($business, $workspaceUid, $businessUid);
            $blocked = $authoritative->filter(fn (Tag $tag): bool => ! empty($uses[(int) $tag->id]));

            if ($blocked->isNotEmpty()) {
                throw new TagInUseException(
                    $blocked->map(fn (Tag $tag): array => ['tag' => $tag->name, 'uses' => $uses[(int) $tag->id]])->values()->all(),
                );
            }

            $counts = $this->tags->contactCounts($business);
            $detached = 0;

            foreach ($authoritative as $tag) {
                $detached += $counts[(int) $tag->id] ?? 0;
                $this->tags->delete($tag);
            }

            return ['deleted' => $authoritative->count(), 'detached' => $detached];
        });
    }

    /**
     * Contacts wearing each tag, keyed by tag id.
     *
     * @return array<int, int>
     */
    public function contactCounts(Business $business): array
    {
        return $this->tags->contactCounts($business);
    }

    /** @return Collection<int, Tag> */
    public function tagsForBusiness(Business $business, bool $includeArchived = false): Collection
    {
        return $this->tags->listForBusiness($business, $includeArchived);
    }

    /** @return Collection<int, Tag> */
    public function tagsForContact(Business $business, Contacts $contact): Collection
    {
        // A read, not a mutation — no row lock is taken, but the Contact is
        // still re-read fresh rather than trusted from the caller's instance.
        $authoritative = $this->authoritativeContact($business, $contact);

        return $this->contactTags->tagsForContact($authoritative);
    }

    /**
     * Every tag of each contact, for a page of contacts, in ONE query (the Contacts list, the pipeline cards). A contact of
     * another Business can never appear: both the tag and the membership are scoped to this Business.
     *
     * @param  list<int>  $contactIds
     * @return array<int, list<array{id: int, uid: string, name: string, color: string, archived: bool}>> keyed by contact id
     */
    public function tagsByContact(Business $business, array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }

        $rows = Tag::query()
            ->join('contact_tags', 'contact_tags.tag_id', '=', 'tags.id')
            ->where('tags.business_id', $business->id)
            ->where('contact_tags.business_id', $business->id)
            ->whereIn('contact_tags.contact_id', $contactIds)
            ->orderBy('tags.name')
            ->get(['tags.*', 'contact_tags.contact_id as membership_contact_id']);

        $byContact = [];

        foreach ($rows as $tag) {
            $byContact[(int) $tag->membership_contact_id][] = $tag->pickerPayload();
        }

        return $byContact;
    }

    /**
     * Make a contact carry exactly these tags (the New/Edit contact forms). Tags already on the contact are left alone —
     * including an archived one, which is only removed when the person removes it — and only a tag of THIS Business can be
     * named. Adds and removals go through the same canonical attach/detach as everything else, in one transaction.
     *
     * @param  list<string>  $tagUids
     * @return array{added: int, removed: int}
     */
    public function syncContactTags(Business $business, Contacts $contact, array $tagUids, ?int $maxNew = null): array
    {
        return DB::transaction(function () use ($business, $contact, $tagUids, $maxNew): array {
            $wanted = $this->tags->listForBusiness($business, true)->whereIn('uid', array_values(array_unique($tagUids)))->keyBy('id');

            if ($wanted->count() !== count(array_unique($tagUids))) {
                throw new CrmRuleException('One of those tags no longer exists.');
            }

            $current = $this->contactTags->tagsForContact($this->authoritativeContact($business, $contact))->keyBy('id');

            // Tags the contact already holds always round-trip; only NEW ones are limited, so an edit of a contact that
            // already carries many tags (live picker, bulk add) never fails for the tags it was not asked to change.
            if ($maxNew !== null && $wanted->keys()->diff($current->keys())->count() > $maxNew) {
                throw new CrmRuleException('Add up to ' . $maxNew . ' tags at a time.');
            }

            $added = 0;
            $removed = 0;

            foreach ($current as $id => $tag) {
                if (! $wanted->has($id)) {
                    $this->detachMembership($business, $contact, $tag) !== null && $removed++;
                }
            }

            foreach ($wanted as $id => $tag) {
                if (! $current->has($id)) {
                    $this->attachTag($business, $contact, $tag) !== null && $added++;
                }
            }

            return ['added' => $added, 'removed' => $removed];
        });
    }

    /**
     * Add (or remove) several tags on several contacts at once, all or nothing. Each pair still goes through the one
     * canonical attach/detach, so it behaves exactly like doing it by hand (a person tagging a contact starts the same
     * automations it always did). Returns how many contact–tag memberships actually changed.
     *
     * @param  list<Contacts>  $contacts
     * @param  list<Tag>  $tags
     */
    public function bulkChange(Business $business, array $contacts, array $tags, bool $add): int
    {
        return DB::transaction(function () use ($business, $contacts, $tags, $add): int {
            $changed = 0;

            foreach ($contacts as $contact) {
                foreach ($tags as $tag) {
                    $done = $add
                        ? $this->attachTag($business, $contact, $tag) !== null
                        : $this->detachMembership($business, $contact, $tag) !== null;
                    $changed += $done ? 1 : 0;
                }
            }

            return $changed;
        });
    }

    /** @return array{0: string, 1: string} [display name, normalized name] */
    private function normalize(string $name): array
    {
        // Whitespace never makes a second tag: surrounding space is dropped and any run inside collapses to one space.
        $displayName = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($displayName === '') {
            throw new CrmRuleException('A tag needs a name.');
        }

        return [$displayName, mb_strtolower($displayName)];
    }

    /**
     * Re-reads the Contact fresh BY PRIMARY KEY and verifies the
     * AUTHORITATIVE row's own `business_id` — never the caller's possibly
     * stale or forged in-memory instance. `$lock` takes a row lock for the
     * duration of the enclosing transaction, for the mutation paths where a
     * concurrent change to this exact Contact must not interleave with this
     * decision.
     */
    private function authoritativeContact(Business $business, Contacts $contact, bool $lock = false): Contacts
    {
        $query = Contacts::query()->whereKey($contact->getKey());

        if ($lock) {
            $query->lockForUpdate();
        }

        $authoritative = $query->first();

        if ($authoritative === null || $authoritative->business_id === null || (int) $authoritative->business_id !== (int) $business->id) {
            throw new CrmRuleException('This contact does not belong to this business.');
        }

        return $authoritative;
    }

    /**
     * The Tag-side sibling of `authoritativeContact()` — same re-read-by-
     * primary-key, same never-trust-the-instance discipline.
     */
    private function authoritativeTag(Business $business, Tag $tag, bool $lock = false): Tag
    {
        $query = Tag::query()->whereKey($tag->getKey());

        if ($lock) {
            $query->lockForUpdate();
        }

        $authoritative = $query->first();

        if ($authoritative === null || (int) $authoritative->business_id !== (int) $business->id) {
            throw new CrmRuleException('This tag does not belong to this business.');
        }

        return $authoritative;
    }
}
