<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Entitlement\PlatformFeature;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Library\Crm\Exceptions\CrmRuleException;
use App\Library\Crm\TagDependencies;
use App\Library\Crm\TagInUseException;
use App\Library\Crm\TagManager;
use App\Library\Crm\TagPalette;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Business;
use App\Models\Contacts;
use App\Models\Tag;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Contact Tags foundation §6 — the minimum customer CRM surface: manage a
 * Business's available tags, and attach/detach them on a Contact. Mirrors
 * `CrmOpportunitiesController`'s exact conventions (business tenancy
 * resolution first, reused Contacts permissions, manual uid resolution,
 * Location ACL re-derived from the persisted row) rather than inventing a
 * new controller shape.
 */
class ContactTagsController extends CustomerBaseController
{
    use ResolvesBusinessTenancy;

    private const VIEW_PERMISSION = 'view_contact';

    private const MANAGE_PERMISSION = 'update_contact';

    public function __construct(private readonly TagManager $tags, private readonly TagDependencies $dependencies)
    {
    }

    /**
     * The original standalone page. Tags are managed in one place — Settings →
     * Tags — so the old address leads there rather than keeping a second page.
     */
    public function list(string $workspaceUid, string $businessUid): RedirectResponse
    {
        $this->business($workspaceUid, $businessUid);
        $this->authorize(self::VIEW_PERMISSION);

        return redirect()->route('customer.workspaces.businesses.settings.tags.index', [$workspaceUid, $businessUid]);
    }

    /** Settings → Tags. */
    public function settings(string $workspaceUid, string $businessUid): View
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::VIEW_PERMISSION);

        $counts = $this->tags->contactCounts($business);
        $uses = $this->dependencies->forBusiness($business, $workspaceUid, $businessUid);

        $rows = $this->tags->tagsForBusiness($business, true)->map(fn (Tag $tag): array => [
            'tag' => $tag,
            'uid' => $tag->uid,
            'name' => $tag->name,
            'color' => $tag->displayColor(),
            'rawColor' => $tag->color,
            'archived' => $tag->isArchived(),
            'contacts' => $counts[(int) $tag->id] ?? 0,
            'uses' => $uses[(int) $tag->id] ?? [],
        ]);

        return view('customer.settings.tags.index', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'business' => $business,
            'rows' => $rows,
            'swatches' => TagPalette::SWATCHES,
        ]);
    }

    public function storeFromSettings(string $workspaceUid, string $businessUid, Request $request): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);

        $data = $request->validate(['name' => ['required', 'string', 'max:191'], 'color' => ['nullable', 'string', 'max:7']]);

        try {
            $tag = $this->tags->createTag($business, $data['name'], $data['color'] ?? null);
        } catch (CrmRuleException $exception) {
            return back()->withInput()->withErrors(['tag' => $exception->getMessage()]);
        }

        return back()->with('flash_success', '"' . $tag->name . '" created.');
    }

    public function update(string $workspaceUid, string $businessUid, string $tagUid, Request $request): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $tag = $this->tag($business, $tagUid);

        $data = $request->validate(['name' => ['required', 'string', 'max:191'], 'color' => ['nullable', 'string', 'max:7']]);

        try {
            $tag = $this->tags->updateTag($business, $tag, $data['name'], $data['color'] ?? null);
        } catch (CrmRuleException $exception) {
            return back()->withInput()->withErrors(['tag' => $exception->getMessage()]);
        }

        return back()->with('flash_success', '"' . $tag->name . '" saved.');
    }

    public function restore(string $workspaceUid, string $businessUid, string $tagUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $tag = $this->tags->restoreTag($business, $this->tag($business, $tagUid));

        return back()->with('flash_success', '"' . $tag->name . '" restored.');
    }

    public function destroy(string $workspaceUid, string $businessUid, string $tagUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);

        return $this->deleteTags($business, [$this->tag($business, $tagUid)], $workspaceUid, $businessUid);
    }

    public function bulkDestroy(string $workspaceUid, string $businessUid, Request $request): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);

        $data = $request->validate(['tags' => ['required', 'array', 'min:1', 'max:200'], 'tags.*' => ['string', 'max:64']]);
        $all = $this->tags->tagsForBusiness($business, true)->keyBy('uid');

        // A uid of another Business simply is not in this Business's list.
        $selected = collect($data['tags'])->map(fn (string $uid) => $all->get($uid) ?? abort(404))->all();

        return $this->deleteTags($business, $selected, $workspaceUid, $businessUid);
    }

    /**
     * Picker search: this Business's active tags, filtered by what was typed,
     * with the colour each pill is drawn in. `exact` tells the picker whether to
     * offer "+ Create" (it does not when the typed name already exists).
     */
    public function search(string $workspaceUid, string $businessUid, Request $request): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::VIEW_PERMISSION);

        $query = mb_strtolower(trim((string) $request->query('q', '')));
        $all = $this->tags->tagsForBusiness($business, true);

        $matches = $all
            ->reject(fn (Tag $tag): bool => $tag->isArchived())
            ->filter(fn (Tag $tag): bool => $query === '' || str_contains(mb_strtolower($tag->name), $query))
            ->take(50)
            ->map(fn (Tag $tag): array => $this->payload($tag))
            ->values();

        return response()->json([
            'tags' => $matches,
            'exact' => $query !== '' && $all->contains(fn (Tag $tag): bool => mb_strtolower($tag->name) === $query),
        ]);
    }

    /** Inline creation: reuse the tag with this name, or create it. */
    public function quickCreate(string $workspaceUid, string $businessUid, Request $request): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);

        $data = $request->validate(['name' => ['required', 'string', 'max:191'], 'color' => ['nullable', 'string', 'max:7']]);

        try {
            [$tag, $created] = $this->tags->findOrCreateTag($business, $data['name'], $data['color'] ?? null);
        } catch (CrmRuleException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['tag' => $this->payload($tag), 'created' => $created], $created ? 201 : 200);
    }

    /** @return array{id: int, uid: string, name: string, color: string, archived: bool} */
    private function payload(Tag $tag): array
    {
        return $tag->pickerPayload();
    }

    /** @param  list<Tag>  $tags */
    private function deleteTags(Business $business, array $tags, string $workspaceUid, string $businessUid): RedirectResponse
    {
        try {
            $result = $this->tags->deleteTags($business, $tags, $workspaceUid, $businessUid);
        } catch (TagInUseException $exception) {
            return back()->with('flash_error', $exception->getMessage())->with('tag_blockers', $exception->blockers);
        } catch (CrmRuleException $exception) {
            return back()->with('flash_error', $exception->getMessage());
        }

        $message = $result['deleted'] === 1 ? 'Tag deleted' : $result['deleted'] . ' tags deleted';

        if ($result['detached'] > 0) {
            $message .= ' and removed from ' . $result['detached'] . ' ' . ($result['detached'] === 1 ? 'contact' : 'contacts');
        }

        return back()->with('flash_success', $message . '.');
    }

    public function store(string $workspaceUid, string $businessUid, Request $request): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);

        $data = $request->validate(['name' => ['required', 'string', 'max:191']]);

        try {
            $this->tags->createTag($business, $data['name']);
        } catch (CrmRuleException $exception) {
            return back()->withInput()->withErrors(['name' => $exception->getMessage()]);
        }

        return back()->with('status', 'Tag created.');
    }

    public function rename(string $workspaceUid, string $businessUid, string $tagUid, Request $request): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $tag = $this->tag($business, $tagUid);

        $data = $request->validate(['name' => ['required', 'string', 'max:191']]);

        try {
            $this->tags->renameTag($business, $tag, $data['name']);
        } catch (CrmRuleException $exception) {
            return back()->withInput()->withErrors(['name' => $exception->getMessage()]);
        }

        return back()->with('status', 'Tag renamed.');
    }

    public function archive(string $workspaceUid, string $businessUid, string $tagUid): RedirectResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $tag = $this->tag($business, $tagUid);

        $this->tags->archiveTag($business, $tag);

        return back()->with(['status' => 'Tag archived.', 'flash_success' => '"' . $tag->name . '" archived.']);
    }

    /**
     * CORRECTED (independent review, correction round 1). A phone number is
     * never a stable Contact identity — two Contacts in one Business may
     * legitimately share one, and silently choosing `first()` between them
     * could attach the wrong one. `contact_uid` is the same stable,
     * non-numeric identity `detach()` already resolves through, so this
     * carries no new identity scheme.
     */
    public function attach(string $workspaceUid, string $businessUid, string $tagUid, Request $request): RedirectResponse|JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $tag = $this->tag($business, $tagUid);

        $data = $request->validate(['contact_uid' => ['required', 'string']]);
        $contact = $this->contact($business, $data['contact_uid']);

        try {
            $this->tags->attachTag($business, $contact, $tag);
        } catch (CrmRuleException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors(['contact_uid' => $exception->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json(['status' => 'success', 'tag' => $tag->pickerPayload()]);
        }

        return back()->with('status', 'Tag added.');
    }

    public function detach(Request $request, string $workspaceUid, string $businessUid, string $tagUid, string $contactUid): RedirectResponse|JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);
        $tag = $this->tag($business, $tagUid);
        $contact = $this->contact($business, $contactUid);

        $this->tags->detachTag($business, $contact, $tag);

        if ($request->expectsJson()) {
            return response()->json(['status' => 'success']);
        }

        return back()->with('status', 'Tag removed.');
    }

    /**
     * Add or remove tags on many contacts at once (the Contacts list's bulk bar). Every contact must belong to this Business
     * and sit at a Location the actor may reach — one that does not answers 404 and nothing is changed — and every tag must be
     * one of this Business's own (an archived tag can be removed but not added).
     */
    public function bulk(string $workspaceUid, string $businessUid, Request $request): JsonResponse
    {
        $business = $this->business($workspaceUid, $businessUid);
        $this->authorize(self::MANAGE_PERMISSION);

        $data = $request->validate([
            'action' => ['required', 'in:add,remove'],
            'contact_uids' => ['required', 'array', 'min:1', 'max:200'],
            'contact_uids.*' => ['string', 'max:64'],
            'tag_uids' => ['required', 'array', 'min:1', 'max:25'],
            'tag_uids.*' => ['string', 'max:64'],
        ]);

        $contactUids = array_values(array_unique($data['contact_uids']));
        $tagUids = array_values(array_unique($data['tag_uids']));

        $contacts = Contacts::query()->where('business_id', $business->id)->whereIn('uid', $contactUids)->get();
        $tags = $this->tags->tagsForBusiness($business, true)->whereIn('uid', $tagUids)->values();

        if ($contacts->count() !== count($contactUids) || $tags->count() !== count($tagUids)) {
            abort(404);
        }

        foreach ($contacts as $contact) {
            $this->assertLocationAccessible($contact);
        }

        $add = $data['action'] === 'add';

        try {
            $changed = $this->tags->bulkChange($business, $contacts->all(), $tags->all(), $add);
        } catch (CrmRuleException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $people = $contacts->count() === 1 ? '1 contact' : $contacts->count() . ' contacts';
        $names = $tags->count() === 1 ? '“' . $tags->first()->name . '”' : $tags->count() . ' tags';

        return response()->json([
            'status' => 'success',
            'changed' => $changed,
            'message' => $add ? "Added {$names} to {$people}." : "Removed {$names} from {$people}.",
        ]);
    }

    private function business(string $workspaceUid, string $businessUid): Business
    {
        [, $business] = $this->resolveEntitledBusinessTenancy($workspaceUid, $businessUid, PlatformFeature::Crm->value);

        return $business;
    }

    private function tag(Business $business, string $uid): Tag
    {
        return $this->tags->tagsForBusiness($business, true)->firstWhere('uid', $uid) ?? abort(404);
    }

    /**
     * Re-derives the Contact's own Location from its persisted row and
     * re-checks `LocationAccessGuard` against it — the exact shape
     * `CrmOpportunitiesController::opportunity()` already uses for a
     * Location-bound CRM row. A null `location_id` is not Location-gated at
     * all; Business-level access alone governs that Contact.
     */
    private function contact(Business $business, string $uid): Contacts
    {
        $contact = Contacts::query()->where('business_id', $business->id)->where('uid', $uid)->first() ?? abort(404);

        $this->assertLocationAccessible($contact);

        return $contact;
    }

    private function assertLocationAccessible(Contacts $contact): void
    {
        if ($contact->location_id === null) {
            return;
        }

        $location = $contact->location;

        if ($location === null || ! app(LocationAccessGuard::class)->userCanAccessLocation((int) Auth::id(), $location)) {
            abort(404);
        }
    }
}
