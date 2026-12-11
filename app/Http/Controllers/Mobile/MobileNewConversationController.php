<?php

namespace App\Http\Controllers\Mobile;

use App\Enums\Messaging\BusinessMessagingNumberStatus;
use App\Library\Contacts\ContactDirectory;
use App\Library\Conversations\ConversationHistoryWriter;
use App\Library\Conversations\ConversationSender;
use App\Library\Messaging\BusinessMessagingIdentityResolver;
use App\Library\Messaging\ManagedDispatchDelegate;
use App\Library\Mobile\MobileBusinessAccess;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Business;
use App\Models\BusinessMessagingNumber;
use App\Models\ChatBox;
use App\Models\ChatBoxMessage;
use App\Models\Contacts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

/**
 * Start a conversation from the phone: pick a contact (or type a number), pick one of the Business's own sender numbers, send the
 * first text. The send is ConversationSender::reply — the same opt-out, wallet, readiness and managed-dispatch path as every other
 * mobile reply — so a first text cannot bypass anything a reply cannot. A thread created for a first text that is then refused is
 * removed again, so a refused "new message" leaves no empty conversation behind.
 */
class MobileNewConversationController extends MobileController
{
    /** Contact picker. Same Business + Location rules as the Contacts list; never another Business's contacts. */
    public function contacts(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CONVERSATIONS, 'chat_box');

        if ($resolved === null || ! \Illuminate\Support\Facades\Gate::allows('view_contact')) {
            return $this->notFound();
        }

        $q = trim(mb_substr((string) $request->query('search', ''), 0, 80));
        $rows = app(ContactDirectory::class)->search($resolved[1], $q, 20, (int) $this->actor($request)->id);

        return response()->json(['data' => array_map(fn (array $c) => [
            'uid' => $c['uid'], 'name' => $c['name'], 'phone' => '+' . ltrim((string) $c['phone'], '+'),
        ], $rows)])->header('Cache-Control', 'no-store');
    }

    /** The Locations this person may reach in this Business (the inbox Location filter). */
    public function locations(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CONVERSATIONS, 'chat_box');

        if ($resolved === null) {
            return $this->notFound();
        }

        $ids = app(\App\Library\BusinessEmail\BusinessEmailLocationScope::class)->accessibleLocationIds((int) $this->actor($request)->id, $resolved[1]);
        $rows = \App\Models\BusinessLocation::query()->where('business_id', $resolved[1]->id)->whereIn('id', $ids)->orderBy('name')->get(['uid', 'name']);

        return response()->json(['data' => $rows->map(fn ($l) => ['uid' => $l->uid, 'name' => $l->name])->values()])->header('Cache-Control', 'no-store');
    }

    /** The Business's own active sender numbers, primary first. Empty = messaging is not set up (the app says so). */
    public function senders(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CONVERSATIONS, 'chat_box');

        if ($resolved === null) {
            return $this->notFound();
        }

        return response()->json(['data' => $this->senderNumbers($resolved[1])])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CONVERSATIONS, 'chat_box');

        if ($resolved === null) {
            return $this->notFound();
        }

        [, $business] = $resolved;
        $v = Validator::make($request->all(), [
            'body' => ['required', 'string', 'max:1600'],
            'idempotency_key' => ['required', 'uuid'],
            'contact_uid' => ['nullable', 'string', 'max:64'],
            'phone' => ['nullable', 'string', 'max:32'],
            'from' => ['nullable', 'string', 'max:32'],
        ]);
        $body = trim((string) $request->input('body'));

        if ($v->fails() || $body === '') {
            return $this->fail('validation_failed', $v->errors()->first() ?: 'Write a message first.', 422);
        }

        if (config('app.stage') == 'demo') {
            return $this->fail('unavailable', 'Sending is not available in demo mode.', 422);
        }

        if (! ManagedDispatchDelegate::isManaged((int) $business->id)) {
            return $this->fail('messaging_unavailable', 'Mobile messaging requires a connected managed or BYO messaging sender.', 422);
        }

        $actorId = (int) $this->actor($request)->id;
        $contact = null;

        if ($request->filled('contact_uid')) {
            $contact = app(ContactDirectory::class)->findForBusiness($business, (string) $request->input('contact_uid'), $actorId);

            if ($contact === null) {
                return $this->notFound();
            }

            $number = (string) $contact->phone;
        } else {
            $number = (string) $request->input('phone');
        }

        $e164 = $this->e164($number);

        if ($e164 === null) {
            return $this->fail('validation_failed', 'Enter a valid phone number including the country code.', 422);
        }

        $senders = $this->senderNumbers($business);

        if ($senders === []) {
            return $this->fail('messaging_not_ready', 'Texting is not set up for this business yet.', 422);
        }

        $from = $request->filled('from') ? $this->e164((string) $request->input('from')) : $senders[0]['number'];

        if ($from === null || ! in_array($from, array_column($senders, 'number'), true)) {
            return $this->fail('validation_failed', 'Choose one of this business’s own numbers to send from.', 422);
        }

        $writer = app(ConversationHistoryWriter::class);
        $box = $writer->conversationFor($business, $from, $e164);

        if ($box === null) {
            return $this->fail('validation_failed', 'Enter a valid phone number including the country code.', 422);
        }

        $isNew = ! $box->exists;

        if ($box->location_id !== null) {
            $location = $box->location()->first();

            if ($location === null || ! app(LocationAccessGuard::class)->userCanAccessLocation($actorId, $location)) {
                return $this->notFound();
            }
        }

        // An existing thread for this person + number is simply reused, so "New message" never forks a conversation.
        $key = strtolower((string) $request->input('idempotency_key'));
        $replay = $box->exists ? ChatBoxMessage::query()->where('box_id', $box->id)->where('send_uid', $key)->exists() : false;
        $box->reply_by_customer = $box->reply_by_customer ?? true;
        $box->save();
        $box->setRelation('business', $business);

        $response = $replay ? null : app(ConversationSender::class)->reply($box, $body, null, $key, true);
        $bubble = ChatBoxMessage::query()->where('box_id', $box->id)->where('send_uid', $key)->first();
        $ok = $replay || (($response?->getData()->status ?? null) === 'success');

        if (! $ok) {
            if ($isNew && ! ChatBoxMessage::query()->where('box_id', $box->id)->exists()) {
                $box->delete();
            }

            $payload = $response?->getData();

            return response()->json(['error' => [
                'code' => ($payload->reason ?? null) === 'opted_out' ? 'opted_out' : (($payload->reason ?? null) === 'unresolved_variable' ? 'unresolved_variable' : ($bubble?->send_failure_reason ?? 'send_refused')),
                'message' => ($payload->message ?? null) ?: 'This message could not be sent.',
                'retryable' => false,
                'send_uid' => $bubble?->send_uid,
            ]], 422)->header('Cache-Control', 'no-store');
        }

        return response()->json(['data' => ['conversation_uid' => $box->uid, 'send_uid' => $key, 'status' => $bubble?->send_status ?? 'sent']], 201)
            ->header('Cache-Control', 'no-store');
    }

    /** @return list<array{number: string, label: string, primary: bool}> */
    private function senderNumbers(Business $business): array
    {
        $identity = app(BusinessMessagingIdentityResolver::class)->resolveForBusiness($business);

        if ($identity === null) {
            return [];
        }

        return BusinessMessagingNumber::query()->where('business_messaging_identity_id', $identity->id)
            ->where('status', BusinessMessagingNumberStatus::Active->value)->orderByDesc('is_primary')->orderBy('id')->get()
            ->map(fn (BusinessMessagingNumber $n) => [
                'number' => (string) $n->phone_number, 'label' => $this->pretty((string) $n->phone_number), 'primary' => (bool) $n->is_primary,
            ])->values()->all();
    }

    private function e164(string $raw): ?string
    {
        $digits = preg_replace('/[^\d+]/', '', $raw) ?? '';

        if ($digits === '') {
            return null;
        }

        try {
            $util = PhoneNumberUtil::getInstance();
            $parsed = $util->parse($digits[0] === '+' ? $digits : '+' . $digits);

            return $util->isPossibleNumber($parsed) ? '+' . $parsed->getCountryCode() . $parsed->getNationalNumber() : null;
        } catch (NumberParseException) {
            return null;
        }
    }

    private function pretty(string $e164): string
    {
        try {
            $util = PhoneNumberUtil::getInstance();

            return $util->format($util->parse($e164), \libphonenumber\PhoneNumberFormat::NATIONAL);
        } catch (NumberParseException) {
            return $e164;
        }
    }
}
