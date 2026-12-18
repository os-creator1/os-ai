<?php

namespace App\Http\Controllers\Mobile;

use App\Library\Automation\Calling\AutomationCallCoordinator;
use App\Library\Automation\Calling\AutomationCallRefusedException;
use App\Library\Contacts\ContactDirectory;
use App\Models\AutomationCallAttempt;
use App\Models\AutomationEnrollment;
use App\Library\Mobile\MobileBusinessAccess;
use App\Library\Voice\BrowserCallOrchestrator;
use App\Library\Voice\BrowserCallsUnavailableException;
use App\Library\Voice\BrowserCredentialProvisioner;
use App\Library\Voice\BrowserSessionToken;
use App\Library\Voice\Byo\AgencyByoVoice;
use App\Library\Voice\CallingAuthority;
use App\Library\Voice\CustomerCallPlacer;
use App\Library\Voice\CustomerCallRefusedException;
use App\Library\Voice\Inbound\InboundCallingGate;
use App\Library\Voice\Inbound\InboundCallRouter;
use App\Library\Workspace\LocationAccessGuard;
use App\Models\Business;
use App\Models\BusinessVoiceBrowserCredential;
use App\Models\BusinessVoiceCall;
use App\Models\ChatBox;
use App\Models\Contacts;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The phone's live calling: the SAME session, presence, claim/decline, place and hang-up paths the CRM browser softphone uses
 * (BrowserCredentialProvisioner, InboundCallRouter, CustomerCallPlacer, BrowserCallOrchestrator), authorised by the same
 * CallingAuthority and Location rules. The phone only ever receives a short-lived login token for the WebRTC client: never an
 * API key, SIP password or provider credential. A refusal or any access miss is the uniform {error} shape / 404.
 */
class MobileVoiceController extends MobileController
{
    /**
     * Which of this person's clients is asking: `android:<id>` / `ios:<id>`, the exact phone this token was issued to. Each client has its OWN
     * calling credential, so a phone is only ever rung (and only ever hung up) by calls meant for it.
     */
    private function clientKey(Request $request): string
    {
        $tokenId = $request->user()?->currentAccessToken()?->id;
        $device = $tokenId === null ? null : \App\Models\MobileDevice::query()->where('personal_access_token_id', $tokenId)->first(['id', 'platform']);

        return $device === null ? 'android:0' : $device->platform . ':' . $device->id;
    }

    /** Start (or refresh) this person's calling session: returns only a short-lived login token for the native WebRTC client. */
    public function session(Request $request, string $workspaceUid, string $businessUid, BrowserCredentialProvisioner $provisioner): JsonResponse
    {
        $business = $this->callingBusiness($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return $this->notFound();
        }

        try {
            if (! (bool) config('messaging.voice.customer_calls.enabled')) {
                throw new BrowserCallsUnavailableException('browser_calling_unavailable', 'Calling is not available right now.');
            }

            $session = $provisioner->loginSession($business, (int) $this->actor($request)->id, AgencyByoVoice::resolveFor($business), $this->clientKey($request));
        } catch (CustomerCallRefusedException $e) {
            return $this->fail($e->reason, $e->getMessage(), $e->httpStatus);
        } catch (BrowserCallsUnavailableException $e) {
            // Operators need to know WHY a phone cannot sign in to calling (a missing production setting, Telnyx refusing a credential).
            // Reason codes only: nothing secret, nothing about the caller.
            Log::warning('Mobile calling session unavailable', ['business_id' => $business->id, 'reason' => $e->reason]);

            return $this->fail($e->reason, $e->getMessage(), 503);
        } catch (\Throwable $e) {
            Log::warning('Mobile calling session failed', ['business_id' => $business->id, 'exception' => $e::class]);

            return $this->fail('browser_calling_unavailable', 'Calling is not available right now.', 503);
        }

        return $this->ok($session);
    }

    /** Availability heartbeat: this phone is signed in and can take an inbound call. */
    public function presence(Request $request, string $workspaceUid, string $businessUid, InboundCallingGate $gate): JsonResponse
    {
        $business = $this->callingBusiness($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return $this->notFound();
        }

        if (! $gate->available($business)) {
            return $this->fail('inbound_unavailable', 'Inbound calling is not available.', 503);
        }

        $active = BrowserSessionToken::resolve($request->input('session_id'), $business, (int) $this->actor($request)->id);
        $byo = AgencyByoVoice::selectedChannel($business);
        $matches = $active !== null && ($byo === null
            ? (int) $active->agency_prospecting_channel_id === 0
            : ((int) $active->agency_prospecting_channel_id === (int) $byo->id && $active->webrtc_connection_id === trim((string) $byo->voice_webrtc_connection_id)));

        // A phone still signed in on the old shared credential must sign in again (its line does so by itself on this answer): only its OWN credential may report it available.
        if ($matches && $active->client_key !== $this->clientKey($request)) {
            $matches = false;
        }

        if (! $matches) {
            return $this->fail('browser_session_required', 'Start a calling session first.', 409);
        }

        BusinessVoiceBrowserCredential::query()->whereKey($active->id)->update(['presence_at' => now()]);

        return $this->ok(['available' => true]);
    }

    /** Inbound calls ringing THIS person's phone right now. */
    public function incoming(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->callingBusiness($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return $this->notFound();
        }

        $userId = (int) $this->actor($request)->id;
        $calls = BusinessVoiceCall::query()->where('business_id', $business->id)->where('kind', 'inbound')
            ->where('status', BusinessVoiceCall::STATUS_INITIATED)->whereNull('claimed_leg_id')
            ->whereHas('legs', fn ($q) => $q->where('user_id', $userId)->where('status', 'ringing'))
            ->orderBy('id')->limit(3)->get();

        return $this->ok($calls->map(fn (BusinessVoiceCall $c) => $this->present($c))->all());
    }

    /** The one-winner claim. Only after this succeeds does the phone answer its audio leg. */
    public function answer(Request $request, string $workspaceUid, string $businessUid, string $callUid, InboundCallRouter $router): JsonResponse
    {
        $call = $this->inboundFor($request, $workspaceUid, $businessUid, $callUid);

        if ($call === null) {
            return $this->notFound();
        }

        $result = $router->claim($call, (int) $this->actor($request)->id, $this->clientKey($request));

        if (! $result['ok']) {
            return $this->fail((string) $result['code'], $result['code'] === 'already_answered' ? 'Someone else already answered this call.' : 'This call is no longer ringing.', 409);
        }

        return $this->ok($this->present($call->refresh()));
    }

    public function decline(Request $request, string $workspaceUid, string $businessUid, string $callUid, InboundCallRouter $router): JsonResponse
    {
        $call = $this->inboundFor($request, $workspaceUid, $businessUid, $callUid);

        if ($call === null) {
            return $this->notFound();
        }

        $router->decline($call, (int) $this->actor($request)->id, $this->clientKey($request));

        return $this->ok($this->present($call->refresh()));
    }

    /** Place an outbound call staff-first: rings this phone, dials the contact only once the phone answers. */
    public function store(Request $request, string $workspaceUid, string $businessUid, CustomerCallPlacer $placer): JsonResponse
    {
        $business = $this->callingBusiness($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return $this->notFound();
        }

        $v = Validator::make($request->all(), [
            'contact_uid' => ['required_without_all:conversation_uid,number', 'nullable', 'string', 'max:64'],
            'conversation_uid' => ['required_without_all:contact_uid,number', 'nullable', 'string', 'max:64'],
            // A number typed on the keypad: no saved contact needed. It goes through the same placer, so opt-outs, billing, number
            // ownership and abuse limits apply exactly as for a contact.
            'number' => ['required_without_all:contact_uid,conversation_uid', 'nullable', 'string', 'max:32'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9_\-:.]+$/'],
            'from' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        if ($v->fails()) {
            return $this->fail('validation_failed', (string) $v->errors()->first(), 422);
        }

        $userId = (int) $this->actor($request)->id;
        $contact = null;
        $number = null;

        if ($request->filled('contact_uid')) {
            $contact = Contacts::query()->where('uid', $request->input('contact_uid'))->where('business_id', $business->id)->first();

            if ($contact === null || ! $this->contactReachable($contact, $userId)) {
                return $this->fail('contact_not_found', 'Contact not found.', 404);
            }
        } elseif ($request->filled('number')) {
            $e164 = \App\Library\Messaging\E164Normalizer::normalize(trim((string) $request->input('number')));

            if ($e164 === null) {
                return $this->fail('invalid_destination', 'Enter a valid phone number including the country code.', 422);
            }

            $region = \App\Library\Contacts\ContactPhone::regionFor($business);
            $forms = \App\Library\Contacts\ContactPhone::candidates($e164, $region);
            $existing = $forms === [] ? collect() : Contacts::query()->where('business_id', $business->id)->whereIn('phone', $forms)->orderBy('id')->get();

            // A number that IS a saved contact is called as that contact. If that contact is one this person may not reach, typing the
            // number must not get around it.
            foreach ($existing as $candidate) {
                if (! $this->contactReachable($candidate, $userId)) {
                    return $this->fail('contact_not_found', 'Contact not found.', 404);
                }
            }
            $contact = $existing->first();
            $number = $contact === null ? $e164 : null;
        } else {
            $box = ChatBox::query()->where('uid', $request->input('conversation_uid'))->where('business_id', $business->id)->first();

            if ($box !== null && $box->location_id !== null) {
                $location = $box->location;

                if ($location === null || ! app(LocationAccessGuard::class)->userCanAccessLocation($userId, $location)) {
                    $box = null;
                }
            }

            if ($box === null) {
                return $this->fail('conversation_not_found', 'Conversation not found.', 404);
            }

            $contact = $box->resolveDisplayContact($business);

            if ($contact !== null && ! $this->contactReachable($contact, $userId)) {
                return $this->fail('conversation_not_found', 'Conversation not found.', 404);
            }

            $number = '+' . \App\Library\Business\Migration\ChatBoxBusinessBackfillV1::normalizeCounterparty((string) $box->to);
        }

        try {
            [$call, $replay] = $placer->place($business, $contact, $userId, (string) $request->input('idempotency_key'), 'browser', $number, $request->input('from'), $this->clientKey($request));
        } catch (CustomerCallRefusedException $e) {
            return $this->fail($e->reason, $e->getMessage(), $e->httpStatus);
        }

        $status = $call->status === BusinessVoiceCall::STATUS_FAILED ? 502 : ($replay ? 200 : 202);

        return response()->json(['data' => $this->present($call), 'duplicate' => $replay], $status)->header('Cache-Control', 'no-store');
    }

    /** End a call from the phone: both legs hang up and the record closes. Only the person on the call may end it. */
    public function hangup(Request $request, string $workspaceUid, string $businessUid, string $callUid, BrowserCallOrchestrator $orchestrator, InboundCallRouter $inbound): JsonResponse
    {
        $business = $this->callingBusiness($request, $workspaceUid, $businessUid);
        $call = $business === null ? null : BusinessVoiceCall::query()->where('business_id', $business->id)->whereIn('kind', ['customer', 'inbound'])->where('uid', $callUid)->first();
        $userId = (int) $this->actor($request)->id;

        if ($call === null) {
            return $this->notFound();
        }

        if ($call->kind === 'inbound') {
            if ((int) $call->answered_by_user_id !== $userId) {
                return $this->notFound();
            }

            $call = $inbound->userHangup($call);
        } else {
            $contact = $call->contact_id === null ? null : Contacts::query()->find($call->contact_id);

            if ((int) $call->initiated_by_user_id !== $userId || ($contact !== null && ! $this->contactReachable($contact, $userId))) {
                return $this->notFound();
            }

            $call = $orchestrator->userHangup($call);
        }

        return $this->ok($this->present($call));
    }

    private function callingBusiness(Request $request, string $workspaceUid, string $businessUid): ?Business
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CRM, null);

        return $resolved !== null && app(CallingAuthority::class)->mayCall($this->actor($request), $resolved[1]) ? $resolved[1] : null;
    }

    private function inboundFor(Request $request, string $workspaceUid, string $businessUid, string $callUid): ?BusinessVoiceCall
    {
        $business = $this->callingBusiness($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return null;
        }

        $call = BusinessVoiceCall::query()->where('business_id', $business->id)->where('kind', 'inbound')->where('uid', $callUid)->first();
        $userId = (int) $this->actor($request)->id;

        return $call !== null && ((int) $call->answered_by_user_id === $userId || $call->legs()->where('user_id', $userId)->exists()) ? $call : null;
    }

    private function contactReachable(Contacts $contact, int $userId): bool
    {
        if ($contact->location_id === null) {
            return true;
        }

        $location = $contact->location;

        return $location !== null && app(LocationAccessGuard::class)->userCanAccessLocation($userId, $location);
    }

    // ---- What the person needs to see about the contact during a call ------------------------------------------------------------

    /** The open (else latest) deal for a contact the person may call: stage, event details and its notes. */
    public function context(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        [$business, $contact] = $this->contextTarget($request, $workspaceUid, $businessUid, (string) $request->query('contact_uid', ''));

        return $business === null || $contact === null ? $this->notFound() : $this->ok($this->presentContext($business, $contact));
    }

    /** Adds a note to the contact's deal from the call screen. A repeated `token` returns the note already saved. */
    public function addContextNote(Request $request, string $workspaceUid, string $businessUid, \App\Library\Crm\CrmOpportunityService $deals): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'contact_uid' => ['required', 'string', 'max:64'],
            'body' => ['required', 'string', 'max:' . \App\Models\CrmOpportunityNote::BODY_MAX],
            'token' => ['nullable', 'uuid'],
        ]);

        if ($v->fails()) {
            return $this->fail('validation_failed', 'Write a note first.', 422);
        }

        [$business, $contact] = $this->contextTarget($request, $workspaceUid, $businessUid, (string) $request->input('contact_uid'));

        if ($business === null || $contact === null) {
            return $this->notFound();
        }

        $deal = $this->dealFor($business, $contact);

        if ($deal === null) {
            return $this->fail('no_deal', 'There is no deal for this contact to add the note to yet.', 422);
        }

        try {
            $deals->addNote($deal, (string) $request->input('body'), (int) $this->actor($request)->id, $request->input('token'));
        } catch (\App\Library\Crm\CrmRuleException $e) {
            return $this->fail('validation_failed', $e->getMessage(), 422);
        }

        return $this->ok($this->presentContext($business, $contact), 201);
    }

    /** @return array{0: ?Business, 1: ?Contacts} */
    private function contextTarget(Request $request, string $workspaceUid, string $businessUid, string $contactUid): array
    {
        $business = $this->callingBusiness($request, $workspaceUid, $businessUid);

        if ($business === null || $contactUid === '') {
            return [null, null];
        }

        $contact = Contacts::query()->where('uid', $contactUid)->where('business_id', $business->id)->first();

        return [$business, $contact !== null && $this->contactReachable($contact, (int) $this->actor($request)->id) ? $contact : null];
    }

    private function dealFor(Business $business, Contacts $contact): ?\App\Models\CrmOpportunity
    {
        $q = \App\Models\CrmOpportunity::query()->where('business_id', $business->id)->where('contact_id', $contact->id);

        return (clone $q)->where('status', \App\Enums\Crm\CrmOpportunityStatus::Open)->latest('id')->first() ?? $q->latest('id')->first();
    }

    /** @return array<string, mixed> */
    private function presentContext(Business $business, Contacts $contact): array
    {
        $deal = $this->dealFor($business, $contact);
        $values = DB::table('custom_field_values as v')
            ->join('custom_field_definitions as d', 'd.id', '=', 'v.definition_id')
            ->where('v.contact_id', $contact->id)->where('d.business_id', $business->id)->whereNull('d.archived_at')
            ->get(['d.key', 'v.value_text', 'v.value_number', 'v.value_date'])
            ->mapWithKeys(fn ($r) => [strtolower((string) $r->key) => $r->value_text !== null && $r->value_text !== '' ? (string) $r->value_text : ($r->value_number !== null ? rtrim(rtrim(number_format((float) $r->value_number, 2, '.', ''), '0'), '.') : ($r->value_date !== null ? (string) $r->value_date : null))]);
        $pick = fn (array $keys) => collect($keys)->map(fn ($k) => $values[$k] ?? null)->first(fn ($v) => $v !== null && $v !== '');
        $date = $deal?->event_date?->toDateString() ?? $pick(['event_date']);
        $notes = $deal === null ? collect() : $deal->notes()->with('author:id,first_name,last_name')->limit(30)->get();

        return [
            'contact_uid' => (string) $contact->uid,
            'deal_uid' => $deal?->uid,
            'stage' => $deal?->stage?->name,
            'event_type' => $pick(['event_type', 'event']),
            'guests' => $pick(['guests', 'guest_count', 'number_of_guests']),
            'event_date' => $date,
            'notes_count' => $deal === null ? 0 : $deal->notes()->count(),
            'notes' => $notes->map(fn ($n) => [
                'uid' => (string) $n->uid, 'body' => (string) $n->body,
                'author' => $n->author === null ? null : trim($n->author->first_name . ' ' . $n->author->last_name),
                'created_at' => $n->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    // ---- "Call me, then call the lead" invitations --------------------------------------------------------------------------------

    /** Open invitations for this person (and ones that ended in the last few minutes, so an outcome can be shown). */
    public function invites(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->callingBusiness($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return $this->notFound();
        }

        $rows = AutomationCallAttempt::query()->where('business_id', $business->id)->where('staff_user_id', $this->actor($request)->id)
            ->where(fn ($q) => $q->where(fn ($o) => $o->where('status', AutomationCallAttempt::RINGING_STAFF)->where('expires_at', '>', now()))
                ->orWhere('updated_at', '>', now()->subMinutes(10)))
            ->orderByDesc('id')->limit(10)->get();

        return $this->ok($rows->map(fn (AutomationCallAttempt $a) => $this->presentInvite($a, $business))->values());
    }

    public function invite(Request $request, string $workspaceUid, string $businessUid, string $inviteUid): JsonResponse
    {
        [$business, $attempt] = $this->resolveInvite($request, $workspaceUid, $businessUid, $inviteUid);

        return $attempt === null ? $this->notFound() : $this->ok($this->presentInvite($attempt, $business));
    }

    /** Explicit acceptance: the only thing that can start the call. Rings THIS phone's audio; the lead is dialled later, once it connects. */
    public function acceptInvite(Request $request, string $workspaceUid, string $businessUid, string $inviteUid, AutomationCallCoordinator $coordinator): JsonResponse
    {
        [$business, $attempt] = $this->resolveInvite($request, $workspaceUid, $businessUid, $inviteUid);

        if ($attempt === null) {
            return $this->notFound();
        }

        try {
            [$attempt, $call] = $coordinator->accept($attempt, $this->actor($request), 'tok' . ($request->user()->currentAccessToken()?->id ?? '0'));
        } catch (AutomationCallRefusedException $e) {
            return $this->fail($e->errorCode, $e->getMessage(), $e->status);
        }

        return $this->ok(['invite' => $this->presentInvite($attempt, $business), 'call' => $this->present($call)], 202);
    }

    public function declineInvite(Request $request, string $workspaceUid, string $businessUid, string $inviteUid, AutomationCallCoordinator $coordinator): JsonResponse
    {
        [$business, $attempt] = $this->resolveInvite($request, $workspaceUid, $businessUid, $inviteUid);

        if ($attempt === null) {
            return $this->notFound();
        }

        try {
            $attempt = $coordinator->decline($attempt, $this->actor($request));
        } catch (AutomationCallRefusedException $e) {
            return $this->fail($e->errorCode, $e->getMessage(), $e->status);
        }

        return $this->ok($this->presentInvite($attempt, $business));
    }

    /** @return array{0: ?Business, 1: ?AutomationCallAttempt} */
    private function resolveInvite(Request $request, string $workspaceUid, string $businessUid, string $inviteUid): array
    {
        $business = $this->callingBusiness($request, $workspaceUid, $businessUid);
        $attempt = $business === null ? null : AutomationCallAttempt::query()->where('business_id', $business->id)->where('uid', $inviteUid)
            ->where('staff_user_id', $this->actor($request)->id)->first();

        return [$business, $attempt];
    }

    /** @return array<string, mixed> */
    private function presentInvite(AutomationCallAttempt $a, Business $business): array
    {
        $person = app(ContactDirectory::class)->summaries($business, [(int) $a->contact_id], null)[(int) $a->contact_id] ?? null;
        $name = trim((string) ($person['name'] ?? ''));
        $enrollment = AutomationEnrollment::query()->with('workflow')->find($a->enrollment_id);
        $call = $a->voice_call_id === null ? null : BusinessVoiceCall::query()->find($a->voice_call_id);
        $choice = collect(app(CustomerCallPlacer::class)->callingChoices($business))->firstWhere('id', $a->from_selector);

        $uiState = match (true) {
            $a->status === AutomationCallAttempt::RINGING_STAFF && $a->expires_at->isFuture() => 'ringing',
            in_array($a->status, [AutomationCallAttempt::ACCEPTING, AutomationCallAttempt::STAFF_RINGING], true) => 'connecting',
            in_array($a->status, [AutomationCallAttempt::STAFF_CONNECTED, AutomationCallAttempt::DIALING_LEAD], true) => 'calling_lead',
            $a->status === AutomationCallAttempt::CONNECTED => 'connected',
            default => 'ended',
        };

        return [
            'id' => (string) $a->uid,
            'status' => $a->status,
            'ui_state' => $uiState,
            'expires_at' => $a->expires_at->toIso8601String(),
            'outcome' => $a->outcome,
            'outcome_text' => $a->isTerminal() ? AutomationCallCoordinator::reasonText($a->outcome) : null,
            'business' => ['uid' => (string) $business->uid, 'name' => (string) $business->name],
            'lead' => ['contact_uid' => $person['uid'] ?? null, 'name' => $name !== '' ? $name : null, 'first_name' => $name !== '' ? explode(' ', $name)[0] : null],
            'inquiry' => ['source' => $this->inquirySource($enrollment), 'received_at' => $enrollment?->enrolled_at?->toIso8601String()],
            'from_number' => $choice['phone'] ?? null,
            'call_id' => $call?->uid,
            // After a lead that did not connect the person can call back by hand (an ordinary staff-first call): never an automatic redial.
            'manual_callback' => in_array($a->status, [AutomationCallAttempt::LEAD_UNREACHABLE, AutomationCallAttempt::STAFF_ENDED, AutomationCallAttempt::COMPLETED], true) && $person !== null,
        ];
    }

    /** What the person is told the lead did: the form they submitted when the journey started from one, otherwise the workflow's own name. */
    private function inquirySource(?\App\Models\AutomationEnrollment $enrollment): string
    {
        if ($enrollment === null) {
            return 'Automation';
        }

        if ($enrollment->trigger_type === \App\Enums\Automation\Workflow\WorkflowTriggerType::FormSubmitted) {
            $config = DB::table('automation_workflow_nodes')->where('version_id', $enrollment->version_id)->where('node_type', 'trigger')->value('config');
            $formId = (int) (json_decode((string) $config, true)['form_id'] ?? 0);
            $name = $formId > 0 ? DB::table('forms')->where('id', $formId)->where('business_id', $enrollment->business_id)->value('name') : null;

            return $name ? 'Form: ' . $name : 'Form submission';
        }

        return (string) ($enrollment->workflow?->name ?? 'Automation');
    }

    /** @return array<string, mixed> */
    private function present(BusinessVoiceCall $call): array
    {
        $inbound = $call->kind === 'inbound';
        $person = null;

        if ($call->contact_id !== null) {
            $business = Business::query()->find($call->business_id);
            $person = $business === null ? null : (app(ContactDirectory::class)->summaries($business, [(int) $call->contact_id], null)[(int) $call->contact_id] ?? null);
        }

        return [
            'id' => (string) $call->uid,
            'direction' => $inbound ? 'inbound' : 'outbound',
            'status' => $call->status,
            // An inbound call that a phone has claimed is still "connecting" until Telnyx confirms the bridge: never "connected" before that.
            'ui_state' => $inbound && $call->status === 'initiated' && $call->claimed_leg_id !== null
                ? 'connecting'
                : (['requested' => 'connecting', 'initiated' => 'ringing', 'answered' => 'connected', 'ended' => 'ended', 'failed' => 'failed'][$call->status] ?? 'connecting'),
            'channel' => $call->channel,
            'outcome' => $call->outcome,
            'failure_code' => $call->failure_code,
            'hangup_cause' => $call->hangup_cause, // the provider's reason (timeout, call_rejected, normal_clearing...): shown in test-build diagnostics
            'initiated_at' => $call->initiated_at?->toIso8601String(),
            'answered_at' => $call->answered_at?->toIso8601String(),
            'ended_at' => $call->ended_at?->toIso8601String(),
            'duration_seconds' => $call->duration_seconds,
            'contact' => $person === null ? null : ['uid' => $person['uid'], 'name' => $person['name'], 'phone' => $person['phone']],
            'caller' => $inbound && $call->caller_number !== null ? '+' . ltrim((string) $call->caller_number, '+') : null,
        ];
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'no-store');
    }
}
