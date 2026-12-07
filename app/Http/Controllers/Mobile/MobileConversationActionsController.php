<?php

namespace App\Http\Controllers\Mobile;

use App\Library\Mobile\MobileBusinessAccess;
use App\Library\Mobile\MobileConversationNotifier;
use App\Library\Workspace\LocationAccessGuard;
use App\Events\Mobile\MobileConversationChanged;
use App\Library\Workspace\WorkspaceManager;
use App\Models\Business;
use App\Models\ChatBox;
use App\Models\ChatBoxNote;
use App\Models\Templates;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Thread actions the phone design adds to a conversation: internal notes, assignment, mark-unread, close/reopen, the
 * assignable team and the Business's saved SMS templates. Same tenancy chain and Location rule as every other mobile
 * conversation route; every miss is the one 404. Nothing here can send: a note is a row in `chat_box_notes`, never a
 * `chat_box_messages` row, so it has no path to a provider.
 */
class MobileConversationActionsController extends MobileController
{
    /** @return array{0: Workspace, 1: Business, 2: ChatBox}|null */
    private function load(Request $request, string $workspaceUid, string $businessUid, string $uid): ?array
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CONVERSATIONS, 'chat_box');

        if ($resolved === null) {
            return null;
        }

        [$workspace, $business] = $resolved;
        $box = ChatBox::query()->where('uid', $uid)->where('business_id', $business->id)->first();

        if ($box === null) {
            return null;
        }

        if ($box->location_id !== null) {
            $location = $box->location;

            if ($location === null || ! app(LocationAccessGuard::class)->userCanAccessLocation((int) $this->actor($request)->id, $location)) {
                return null;
            }
        }

        return [$workspace, $business, $box];
    }

    public function storeNote(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        $loaded = $this->load($request, $workspaceUid, $businessUid, $uid);

        if ($loaded === null) {
            return $this->notFound();
        }

        [, $business, $box] = $loaded;
        $v = Validator::make($request->all(), ['body' => ['required', 'string', 'max:2000']]);
        $body = trim((string) $request->input('body'));

        if ($v->fails() || $body === '') {
            return $this->fail('validation_failed', 'Write a note first.', 422);
        }

        $note = ChatBoxNote::create([
            'box_id' => $box->id, 'business_id' => $business->id, 'user_id' => $this->actor($request)->id,
            'kind' => ChatBoxNote::KIND_NOTE, 'body' => $body,
        ]);

        return response()->json(['data' => ['note' => $this->presentNote($note, $this->actor($request))]], 201)->header('Cache-Control', 'no-store');
    }

    public function assign(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        $loaded = $this->load($request, $workspaceUid, $businessUid, $uid);

        if ($loaded === null) {
            return $this->notFound();
        }

        [$workspace, $business, $box] = $loaded;
        $actor = $this->actor($request);
        $target = null;
        $userUid = $request->input('user_uid');

        if ($userUid !== null && $userUid !== '') {
            $target = collect($this->assignable($workspace, $business))->firstWhere('uid', (string) $userUid);

            if ($target === null) {
                return $this->fail('validation_failed', 'That teammate cannot be assigned here.', 422);
            }
        }

        DB::table('chat_boxes')->where('id', $box->id)->where('business_id', $business->id)->update(['assigned_user_id' => $target?->id]);

        ChatBoxNote::create([
            'box_id' => $box->id, 'business_id' => $business->id, 'user_id' => $actor->id, 'kind' => ChatBoxNote::KIND_ASSIGNMENT,
            'body' => $target === null ? 'Unassigned' : 'Assigned to ' . $this->name($target),
        ]);

        return response()->json(['data' => ['uid' => $box->uid, 'assigned_to' => $target === null ? null : $this->person($target)]])->header('Cache-Control', 'no-store');
    }

    public function unread(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        $loaded = $this->load($request, $workspaceUid, $businessUid, $uid);

        if ($loaded === null) {
            return $this->notFound();
        }

        [, $business, $box] = $loaded;
        // Straight to the column (no model save) so the thread keeps its place in the inbox.
        DB::table('chat_boxes')->where('id', $box->id)->where('business_id', $business->id)->update(['notification' => DB::raw('GREATEST(notification, 1)')]);
        app(MobileConversationNotifier::class)->changed($box->setRelation('business', $business), MobileConversationChanged::STATUS);

        return response()->json(['data' => ['uid' => $box->uid, 'unread' => true]])->header('Cache-Control', 'no-store');
    }

    public function close(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        return $this->setClosed($request, $workspaceUid, $businessUid, $uid, true);
    }

    public function reopen(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        return $this->setClosed($request, $workspaceUid, $businessUid, $uid, false);
    }

    private function setClosed(Request $request, string $workspaceUid, string $businessUid, string $uid, bool $closed): JsonResponse
    {
        $loaded = $this->load($request, $workspaceUid, $businessUid, $uid);

        if ($loaded === null) {
            return $this->notFound();
        }

        [, $business, $box] = $loaded;
        DB::table('chat_boxes')->where('id', $box->id)->where('business_id', $business->id)->update(['closed_at' => $closed ? now() : null]);
        ChatBoxNote::create([
            'box_id' => $box->id, 'business_id' => $business->id, 'user_id' => $this->actor($request)->id,
            'kind' => ChatBoxNote::KIND_STATUS, 'body' => $closed ? 'Conversation closed' : 'Conversation reopened',
        ]);

        return response()->json(['data' => ['uid' => $box->uid, 'closed' => $closed]])->header('Cache-Control', 'no-store');
    }

    /** Teammates a conversation can be assigned to: active members of this Workspace who may open this Business, plus the owner. */
    public function team(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CONVERSATIONS, 'chat_box');

        if ($resolved === null) {
            return $this->notFound();
        }

        return response()->json(['data' => array_map(fn (User $u) => $this->person($u), $this->assignable($resolved[0], $resolved[1]))])
            ->header('Cache-Control', 'no-store');
    }

    /** The Business's own active SMS templates (never another Business's, never another user's legacy rows). */
    public function templates(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CONVERSATIONS, 'chat_box');

        if ($resolved === null) {
            return $this->notFound();
        }

        $search = trim((string) $request->query('search', ''));
        $rows = Templates::query()->where('business_id', $resolved[1]->id)->where('status', true)
            ->when($search !== '', function ($q) use ($search) {
                $like = '%' . addcslashes($search, '%_\\') . '%';
                $q->where(fn ($w) => $w->where('name', 'LIKE', $like)->orWhere('message', 'LIKE', $like));
            })
            ->orderBy('name')->limit(100)->get(['uid', 'name', 'message']);

        return response()->json(['data' => $rows->map(fn ($t) => ['uid' => $t->uid, 'name' => $t->name, 'body' => (string) $t->message])->values()])
            ->header('Cache-Control', 'no-store');
    }

    /** @return list<User> */
    private function assignable(Workspace $workspace, Business $business): array
    {
        $ids = WorkspaceMembership::query()->where('workspace_id', $workspace->id)->where('is_active', true)->whereNull('removed_at')->pluck('user_id')->all();
        $ids[] = $workspace->owner_user_id;
        $manager = app(WorkspaceManager::class);

        return User::query()->whereIn('id', array_unique(array_filter($ids)))->where('status', true)->orderBy('first_name')->get()
            ->filter(fn (User $u) => $manager->userCanAccessBusiness((int) $u->id, $business))->values()->all();
    }

    /** @return array{uid: string, name: string} */
    private function person(User $u): array
    {
        return ['uid' => (string) $u->uid, 'name' => $this->name($u)];
    }

    private function name(User $u): string
    {
        return trim($u->first_name . ' ' . $u->last_name) ?: (string) $u->email;
    }

    /** @return array<string, mixed> */
    public static function presentNote(ChatBoxNote $note, ?User $author): array
    {
        return [
            'id' => (int) $note->id,
            'uid' => $note->uid,
            'kind' => $note->kind,
            'body' => $note->body,
            'author' => $author === null ? null : trim($author->first_name . ' ' . $author->last_name),
            'created_at' => $note->created_at?->toIso8601String(),
        ];
    }
}
