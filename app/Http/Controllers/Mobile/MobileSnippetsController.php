<?php

namespace App\Http\Controllers\Mobile;

use App\Library\Mobile\MobileBusinessAccess;
use App\Library\Snippets\MessageSnippetManager;
use App\Library\Snippets\SnippetCatalog;
use App\Library\Snippets\SnippetContext;
use App\Library\Snippets\SnippetPreviewService;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Business;
use App\Models\ChatBox;
use App\Models\MessageSnippet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Email & SMS snippets on the phone. A thin shell over the SAME services the website uses (MessageSnippetManager for every save rule,
 * SnippetPreviewService / SnippetRenderer for every value), so a snippet saved here is the one the web composer and the email automations
 * read, and the other way round.
 *
 * Permission: the Conversations module and `chat_box` (exactly as the web's Settings → Email & SMS snippets). A snippet, conversation or
 * contact of another Business is the one uniform 404. The conversation's contact is re-authorized for the actor's Locations, and a
 * booking is only ever one of THAT contact's (SnippetContext resolves it), so no other customer's value can appear.
 */
class MobileSnippetsController extends MobileController
{
    public function __construct(
        private readonly MessageSnippetManager $snippets,
        private readonly SnippetPreviewService $preview,
    ) {
    }

    /** Saved snippets (all, or one channel), searchable by name or shortcut, plus the variable catalog the editor offers. */
    public function index(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return $this->notFound();
        }

        $channel = in_array($request->query('channel'), [MessageSnippet::CHANNEL_SMS, MessageSnippet::CHANNEL_EMAIL], true) ? (string) $request->query('channel') : null;
        $rows = $this->snippets->list($business, $channel, mb_substr((string) $request->query('q', ''), 0, 80))->map(fn (MessageSnippet $s): array => $this->row($s))->values();

        return response()->json(['data' => ['snippets' => $rows, 'variables' => SnippetCatalog::groups()]])->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid);
        $snippet = $business === null ? null : $this->snippets->find($business, $uid);

        if ($snippet === null) {
            return $this->notFound();
        }

        return response()->json(['data' => ['snippet' => $this->full($snippet), 'variables' => SnippetCatalog::groups()]])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return $this->notFound();
        }

        try {
            $snippet = $this->snippets->create($business, $this->input($request), (int) $this->actor($request)->id);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }

        return response()->json(['data' => ['snippet' => $this->full($snippet)]], 201)->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid);
        $snippet = $business === null ? null : $this->snippets->find($business, $uid);

        if ($snippet === null) {
            return $this->notFound();
        }

        try {
            $snippet = $this->snippets->update($business, $snippet, $this->input($request));
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }

        return response()->json(['data' => ['snippet' => $this->full($snippet)]])->header('Cache-Control', 'no-store');
    }

    /** Snippets usable as a TEXT (enabled and written) for this conversation's contact, each with its preview filled in. */
    public function forConversation(Request $request, string $workspaceUid, string $businessUid, string $uid): JsonResponse
    {
        $found = $this->conversation($request, $workspaceUid, $businessUid, $uid);

        if ($found === null) {
            return $this->notFound();
        }

        [$business, $contact] = $found;
        $context = SnippetContext::forConversation($business, $contact, (string) $request->query('booking', ''), $this->locationIds($request, $business));

        $rows = $this->snippets->usable($business, MessageSnippet::CHANNEL_SMS, mb_substr((string) $request->query('q', ''), 0, 80))
            ->map(fn (MessageSnippet $s): array => ['uid' => $s->uid, 'name' => $s->name, 'shortcut' => $s->shortcut, 'preview' => $this->withLocations($business, $this->preview->renderSnippet($s, MessageSnippet::CHANNEL_SMS, $context))])
            ->values();

        return response()->json(['data' => ['contact_uid' => $contact?->uid, 'snippets' => $rows]])->header('Cache-Control', 'no-store');
    }

    /** One snippet rendered for this conversation's contact (and the chosen booking): what Insert puts in the draft. */
    public function render(Request $request, string $workspaceUid, string $businessUid, string $uid, string $snippetUid): JsonResponse
    {
        $found = $this->conversation($request, $workspaceUid, $businessUid, $uid);

        if ($found === null) {
            return $this->notFound();
        }

        [$business, $contact] = $found;
        $snippet = $this->snippets->find($business, $snippetUid);

        if ($snippet === null || ! $snippet->isReadyFor(MessageSnippet::CHANNEL_SMS)) {
            return $this->notFound();
        }

        $context = SnippetContext::forConversation($business, $contact, (string) $request->input('booking', ''), $this->locationIds($request, $business));

        return response()->json(['data' => [
            'snippet' => ['uid' => $snippet->uid, 'name' => $snippet->name, 'shortcut' => $snippet->shortcut],
            'contact_uid' => $contact?->uid,
            'render' => $this->withLocations($business, $this->preview->renderSnippet($snippet, MessageSnippet::CHANNEL_SMS, $context)),
        ]])->header('Cache-Control', 'no-store');
    }

    /**
     * The app opens a booking by (appointment, location): add the location uid to every booking row of a render. Only this Business's
     * locations are ever looked up, so another Business's uid can never be returned.
     *
     * @param array<string, mixed> $render
     *
     * @return array<string, mixed>
     */
    private function withLocations(Business $business, array $render): array
    {
        $rows = array_values(array_filter([$render['booking'] ?? null, ...($render['bookings'] ?? [])]));
        $uids = array_values(array_unique(array_map(fn (array $r): string => (string) $r['uid'], $rows)));

        if ($uids === []) {
            return $render;
        }

        $locations = DB::table('appointments as a')
            ->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
            ->where('l.business_id', (int) $business->id)->whereIn('a.uid', $uids)
            ->select('a.uid as appointment_uid', 'l.uid as location_uid')->pluck('location_uid', 'appointment_uid')->all();
        $add = fn (array $r): array => $r + ['location_uid' => $locations[$r['uid']] ?? null];

        if (($render['booking'] ?? null) !== null) {
            $render['booking'] = $add($render['booking']);
        }

        $render['bookings'] = array_map($add, $render['bookings'] ?? []);

        return $render;
    }

    private function business(Request $request, string $workspaceUid, string $businessUid): ?Business
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CONVERSATIONS, 'chat_box');

        return $resolved === null ? null : $resolved[1];
    }

    /**
     * The Locations this person may reach (same rule as the mobile calendar). A booking anywhere else is never offered and never
     * contributes a value to the rendered text, even for a legacy contact that has no Location of its own.
     *
     * @return list<int>
     */
    private function locationIds(Request $request, Business $business): array
    {
        return app(\App\Library\Calendar\CalendarScheduleService::class)->accessibleLocations($business, (int) $this->actor($request)->id)
            ->map(fn ($l) => (int) $l->id)->values()->all();
    }

    /** @return array{0: Business, 1: \App\Models\Contacts|null}|null */
    private function conversation(Request $request, string $workspaceUid, string $businessUid, string $uid): ?array
    {
        $business = $this->business($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return null;
        }

        $box = ChatBox::query()->where('uid', $uid)->where('business_id', $business->id)->first();

        if ($box === null) {
            return null;
        }

        $userId = (int) $this->actor($request)->id;

        if ($box->location_id !== null) {
            $location = $box->location;

            if ($location === null || ! app(LocationAccessGuard::class)->userCanAccessLocation($userId, $location)) {
                return null;
            }
        }

        // The contact the conversation shows, only when this person may reach it (Business + Location ACL): otherwise values render as absent.
        $display = $box->resolveDisplayContact($business);
        $contact = $display === null ? null : $this->preview->authorizedContact($business, (string) $display->uid, $userId);

        return [$business, $contact];
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        return $request->only(['name', 'shortcut', 'sms_enabled', 'email_enabled', 'sms_body', 'email_subject', 'email_body', 'first_name_fallback']);
    }

    /** @return array<string, mixed> */
    private function row(MessageSnippet $s): array
    {
        $smsReady = $s->sms_enabled && trim((string) $s->sms_body) !== '';

        return [
            'uid' => $s->uid,
            'name' => $s->name,
            'shortcut' => $s->shortcut,
            'sms' => (bool) $s->sms_enabled,
            'email' => (bool) $s->email_enabled,
            'draft' => ($s->sms_enabled && ! $s->isReadyFor('sms')) || ($s->email_enabled && ! $s->isReadyFor('email')),
            'preview' => $smsReady ? (string) $s->sms_body : ($s->email_enabled ? (string) $s->email_body : ''),
        ];
    }

    /** @return array<string, mixed> */
    private function full(MessageSnippet $s): array
    {
        return $this->row($s) + [
            'sms_body' => $s->sms_body,
            'email_subject' => $s->email_subject,
            'email_body' => $s->email_body,
            'first_name_fallback' => $s->first_name_fallback,
            'version' => (int) $s->version,
        ];
    }

    private function invalid(ValidationException $e): JsonResponse
    {
        return response()->json(['error' => [
            'code' => 'validation_failed',
            'message' => (string) collect($e->errors())->flatten()->first(),
            'fields' => $e->errors(),
        ]], 422)->header('Cache-Control', 'no-store');
    }
}
