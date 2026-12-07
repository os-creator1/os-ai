<?php

namespace App\Http\Controllers\Mobile;

use App\Library\Conversations\UnifiedEmailInbox;
use App\Library\Mobile\MobileBusinessAccess;
use App\Models\Business;
use App\Models\BusinessEmailMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\DTO\BusinessEmail\BusinessEmailSendRequest;
use App\Enums\BusinessEmail\BusinessEmailMessageStatus;
use App\Enums\BusinessEmail\BusinessEmailSource;
use App\Exceptions\BusinessEmail\BusinessEmailSendRefusedException;
use App\Library\BusinessEmail\BusinessEmailSender;
use App\Library\BusinessEmail\SafeEmailMarkup;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Contacts;
use Illuminate\Support\Facades\Validator;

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

    /**
     * Reply to one recorded message in its own thread, through the SAME BusinessEmailSender the web uses (authorized business sender,
     * recorded row, same-key retry semantics). The recipient is the stored message's counterpart, never client input. A repeat of the
     * same send_token is a replay answered from the recorded row: it never reaches the provider twice.
     */
    public function reply(Request $request, string $workspaceUid, string $businessUid, string $messageUid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid);
        $original = $business === null ? null : $this->visibleMessage($business, (int) $this->actor($request)->id, $messageUid);

        if ($business === null || $original === null) {
            return $this->notFound();
        }

        $v = Validator::make($request->all(), [
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'send_token' => ['required', 'uuid'],
        ]);

        if ($v->fails() || trim((string) $request->input('body')) === '') {
            return $this->fail('validation_failed', $v->errors()->first() ?: 'Write a message first.', 422);
        }

        $contact = $this->reachableContact($business, $original->contact_id, (int) $this->actor($request)->id);

        if ($original->contact_id !== null && $contact === null) {
            return $this->notFound();
        }

        $markup = SafeEmailMarkup::convert((string) $request->input('body'));

        return $this->deliver(new BusinessEmailSendRequest(
            business: $business,
            contact: $contact,
            subject: (string) $request->input('subject'),
            bodyText: $markup['text'],
            operationKey: 'reply:' . strtolower((string) $request->input('send_token')),
            source: BusinessEmailSource::Manual,
            location: null,
            sentByUserId: (int) $this->actor($request)->id,
            inResponseTo: $original,
            bodyHtml: $markup['html'],
        ), 'Reply sent.');
    }

    /**
     * Forward a message to a Contact of this Business (the existing sender only ever addresses a Contact's own recorded address or a
     * thread counterpart: a free-typed recipient is deliberately not offered, so forwarding cannot become an open relay). The original is
     * quoted below the person's note. Attachments are not carried: the email sender has no attachment support.
     */
    public function forward(Request $request, string $workspaceUid, string $businessUid, string $messageUid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid);
        $userId = (int) $this->actor($request)->id;
        $original = $business === null ? null : $this->visibleMessage($business, $userId, $messageUid);

        if ($business === null || $original === null) {
            return $this->notFound();
        }

        $v = Validator::make($request->all(), [
            'contact_uid' => ['required', 'string', 'max:64'],
            'body' => ['nullable', 'string', 'max:20000'],
            'send_token' => ['required', 'uuid'],
        ]);

        if ($v->fails()) {
            return $this->fail('validation_failed', $v->errors()->first(), 422);
        }

        $target = Contacts::query()->where('business_id', $business->id)->where('uid', (string) $request->input('contact_uid'))->first();
        $target = $target !== null ? $this->reachableContact($business, $target->id, $userId) : null;

        if ($target === null) {
            return $this->notFound();
        }

        $subject = (string) $original->subject;
        $subject = 'Fwd: ' . preg_replace('/^\s*(fwd?:\s*)+/i', '', $subject === '' ? '(no subject)' : $subject);
        $quoted = trim((string) $request->input('body', '')) . "\n\n---------- Forwarded message ----------\nFrom: " . $original->from_email
            . "\nSubject: " . (string) $original->subject . "\n\n" . (string) $original->body_text;
        $markup = SafeEmailMarkup::convert(trim($quoted));

        return $this->deliver(new BusinessEmailSendRequest(
            business: $business,
            contact: $target,
            subject: mb_substr($subject, 0, 255),
            bodyText: $markup['text'],
            operationKey: 'forward:' . strtolower((string) $request->input('send_token')),
            source: BusinessEmailSource::Manual,
            location: null,
            sentByUserId: $userId,
            bodyHtml: $markup['html'],
        ), 'Forwarded.');
    }

    private function deliver(BusinessEmailSendRequest $send, string $okMessage): JsonResponse
    {
        try {
            $message = app(BusinessEmailSender::class)->send($send);
        } catch (BusinessEmailSendRefusedException $e) {
            return response()->json(['error' => ['code' => 'refused', 'message' => $e->userMessage(), 'retryable' => false]], 422)->header('Cache-Control', 'no-store');
        }

        $status = $message->status;

        if ($status === BusinessEmailMessageStatus::Accepted) {
            return response()->json(['data' => ['uid' => $message->uid, 'status' => 'accepted', 'message' => $okMessage]])->header('Cache-Control', 'no-store');
        }

        if ($status === BusinessEmailMessageStatus::Unconfirmed) {
            return response()->json(['error' => ['code' => 'unconfirmed', 'message' => 'We could not confirm whether this email was sent. Check your sent mail before trying again.', 'retryable' => false]], 422)->header('Cache-Control', 'no-store');
        }

        if ($status === BusinessEmailMessageStatus::Failed) {
            $category = $message->failure_category;
            $retryable = $category === null || ($category->isRetryable() && (int) $message->attempts < (int) config('business_email.send.max_attempts', 3));

            return response()->json(['error' => ['code' => 'send_failed', 'message' => $category?->customerMessage() ?? 'The email could not be sent.', 'retryable' => $retryable]], 422)->header('Cache-Control', 'no-store');
        }

        // Queued / sending: already in flight on another request for this token.
        return response()->json(['data' => ['uid' => $message->uid, 'status' => 'sending', 'message' => 'This email is already being sent.']], 202)->header('Cache-Control', 'no-store');
    }

    private function visibleMessage(Business $business, int $userId, string $uid): ?BusinessEmailMessage
    {
        return app(UnifiedEmailInbox::class)->visible($business, $userId)->where('uid', $uid)->first();
    }

    private function reachableContact(Business $business, ?int $contactId, int $userId): ?Contacts
    {
        if ($contactId === null) {
            return null;
        }

        $contact = Contacts::query()->where('business_id', $business->id)->find($contactId);

        if ($contact === null) {
            return null;
        }

        if ($contact->location_id !== null && ! (($loc = $contact->location) !== null && app(LocationAccessGuard::class)->userCanAccessLocation($userId, $loc))) {
            return null;
        }

        return $contact;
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
