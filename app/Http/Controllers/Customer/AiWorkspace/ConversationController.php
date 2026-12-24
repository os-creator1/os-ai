<?php

namespace App\Http\Controllers\Customer\AiWorkspace;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Finding and renaming your own conversations. Neither the assistant routes nor the Grove API offers
 * these, so they live here over the same tables: they read text and change only a title. Every query
 * is bound to this Workspace, this Business and this person. No model is called.
 *
 * To move into the Grove conversation API when it grows them (docs/ai-workspace/README.md).
 */
class ConversationController extends Controller
{
    use ResolvesBusinessTenancy;

    private const LIMIT = 20;

    public function search(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        $like = '%' . addcslashes(trim($data['q']), '%_\\') . '%';

        $rows = $this->mine($workspaceUid, $businessUid)
            ->whereNotNull('last_message_at')
            ->where(fn (Builder $q) => $q->where('title', 'like', $like)->orWhereHas(
                'messages',
                fn (Builder $m) => $m->whereIn('role', [AssistantMessage::ROLE_USER, 'assistant'])->where('kind', '!=', 'notice')->where('body', 'like', $like),
            ))
            ->orderByDesc('last_message_at')->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();

        return response()->json([
            'conversations' => $rows->map(fn (AssistantConversation $c): array => [
                'uid' => $c->uid,
                'title' => (string) ($c->title ?: 'Conversation'),
                'preview' => $c->last_message_at?->diffForHumans() ?? '',
            ])->all(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function rename(Request $request, string $workspaceUid, string $businessUid, string $conversationUid): JsonResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:120']]);
        $title = trim(Str::limit(trim(strip_tags($data['title'])), 120, ''));
        abort_if($title === '', 422, 'Give the conversation a name.');

        $conversation = $this->mine($workspaceUid, $businessUid)->where('uid', $conversationUid)->first() ?? abort(404);
        $conversation->update(['title' => $title]);

        return response()->json(['uid' => $conversation->uid, 'title' => $title]);
    }

    private function mine(string $workspaceUid, string $businessUid): Builder
    {
        [$workspace, $business] = $this->resolveBusinessTenancy($workspaceUid, $businessUid);

        return AssistantConversation::query()
            ->where('workspace_id', $workspace->id)
            ->where('business_id', $business->id)
            ->where('user_id', (int) Auth::id());
    }
}
