<?php

namespace App\Http\Controllers\Mobile;

use App\Library\Conversations\UnifiedEmailInbox;
use App\Library\Mobile\MobileBusinessAccess;
use App\Models\Business;
use App\Models\BusinessEmailMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Email channel of the unified inbox, read-side only, over the SAME read model the web inbox uses
 * (UnifiedEmailInbox: Business scope, then the actor's Location reach). It stores nothing new, sends nothing and calls no
 * provider. Product rule kept: the SMS inbox "All" list never includes email — email has its own view (this controller).
 * The thread key travels in the path URL-encoded (provider ids are not URL-safe in the web; here they are encoded).
 */
class MobileEmailController extends MobileController
{
    private const PER_PAGE = 30;

    public function threads(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return $this->notFound();
        }

        $filter = $request->query('filter') === 'unread' ? 'unread' : 'all';
        $search = trim(mb_substr((string) $request->query('search', ''), 0, 80));
        $page = max(1, (int) $request->query('page', 1));
        $all = app(UnifiedEmailInbox::class)->threads($business, (int) $this->actor($request)->id, $search);

        if ($filter === 'unread') {
            $all = $all->filter(fn (array $t) => $t['unread'])->values();
        }

        $slice = $all->forPage($page, self::PER_PAGE)->values();

        return response()->json([
            'data' => $slice->map(fn (array $t) => [
                'key' => $t['key'],
                'subject' => $t['subject'] !== '' ? $t['subject'] : '(no subject)',
                'counterpart' => $t['counterpart'],
                'preview' => mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $t['latest']->body_text)), 0, 140),
                'direction' => $t['latest']->direction === 'inbound' ? 'inbound' : 'outbound',
                'count' => $t['count'],
                'unread' => $t['unread'],
                'at' => $t['at']->toIso8601String(),
            ]),
            'meta' => ['page' => $page, 'next_page' => $all->count() > $page * self::PER_PAGE ? $page + 1 : null, 'total' => $all->count()],
        ])->header('Cache-Control', 'no-store');
    }

    /** One thread, oldest first. Opening it marks it read, like the web inbox. */
    public function thread(Request $request, string $workspaceUid, string $businessUid, string $key): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid);

        if ($business === null || $key === '' || strlen($key) > 255) {
            return $this->notFound();
        }

        $messages = app(UnifiedEmailInbox::class)->thread($business, (int) $this->actor($request)->id, $key);

        if ($messages->isEmpty()) {
            return $this->notFound();
        }

        if ($messages->contains(fn ($m) => $m->marked_unread_at !== null)) {
            BusinessEmailMessage::query()->whereIn('id', $messages->pluck('id'))->update(['marked_unread_at' => null]);
        }

        return response()->json(['data' => [
            'key' => $key,
            'subject' => trim((string) $messages->last()->subject) !== '' ? (string) $messages->last()->subject : '(no subject)',
            'messages' => $messages->map(fn ($m) => [
                'uid' => $m->uid,
                'direction' => $m->direction === 'inbound' ? 'inbound' : 'outbound',
                'from_name' => $m->from_name,
                'from_email' => $m->from_email,
                'to_email' => $m->to_email,
                'body' => (string) $m->body_text,
                'status' => $m->status?->value,
                'at' => (UnifiedEmailInbox::activityAt($m))->toIso8601String(),
            ])->values(),
            'contact_uid' => optional(\App\Models\Contacts::query()->where('business_id', $business->id)->whereKey($messages->pluck('contact_id')->filter()->first())->first())->uid,
        ]])->header('Cache-Control', 'no-store');
    }

    public function unread(Request $request, string $workspaceUid, string $businessUid, string $key): JsonResponse
    {
        return $this->act($request, $workspaceUid, $businessUid, $key, ['marked_unread_at' => now()], 'unread');
    }

    public function archive(Request $request, string $workspaceUid, string $businessUid, string $key): JsonResponse
    {
        return $this->act($request, $workspaceUid, $businessUid, $key, ['archived_at' => now()], 'archived');
    }

    /** @param array<string, mixed> $values */
    private function act(Request $request, string $workspaceUid, string $businessUid, string $key, array $values, string $action): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid);

        if ($business === null || $key === '' || strlen($key) > 255) {
            return $this->notFound();
        }

        /** @var Builder $rows */
        $rows = app(UnifiedEmailInbox::class)->visible($business, (int) $this->actor($request)->id)
            ->where(fn ($q) => $q->where('provider_thread_id', $key)->orWhere('uid', $key));

        if (! (clone $rows)->exists()) {
            return $this->notFound();
        }

        $rows->update($values);

        return response()->json(['data' => ['key' => $key, 'action' => $action]])->header('Cache-Control', 'no-store');
    }

    private function business(Request $request, string $workspaceUid, string $businessUid): ?Business
    {
        return $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CONVERSATIONS, 'chat_box')[1] ?? null;
    }
}
