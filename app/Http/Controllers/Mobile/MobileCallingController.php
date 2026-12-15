<?php

namespace App\Http\Controllers\Mobile;

use App\Library\Mobile\MobileBusinessAccess;
use App\Library\Voice\ConversationCalling;
use App\Library\Contacts\ContactDirectory;
use App\Library\Voice\CallingAuthority;
use App\Library\Voice\CustomerCallPlacer;
use App\Models\Business;
use App\Models\BusinessVoiceCall;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 1 calling is CAPABILITY ONLY: it reports whether this person could call from this Business, reusing
 * ConversationCalling (platform switches, Telnyx/BYO readiness, the `place_voice_calls` authority). It never
 * contacts Telnyx, mints a credential or places a call. The Phase 2 session/answer endpoints will wrap the
 * existing BrowserCredentialProvisioner / VoiceCallController paths (docs/mobile/ARCHITECTURE.md).
 */
class MobileCallingController extends MobileController
{
    public function capability(Request $request, string $workspaceUid, string $businessUid, ConversationCalling $calling): JsonResponse
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CRM, null);

        if ($resolved === null) {
            return $this->notFound();
        }

        [, $business] = $resolved;
        $unavailable = $calling->unavailableReason($business);
        $unauthorized = $calling->unauthorizedReason($business);

        return response()->json(['data' => [
            'available' => $unavailable === null && $unauthorized === null,
            'reason' => $unavailable ?? $unauthorized,
            'phase' => 'capability-only',
        ]])->header('Cache-Control', 'no-store');
    }

    /**
     * This person's call log for the Business: outbound customer calls, plus inbound calls that rang them or that they answered (the same
     * visibility the web call screens use). A call to a Contact at a Location they cannot reach is left out, never shown as a bare number.
     */
    public function history(Request $request, string $workspaceUid, string $businessUid, CallingAuthority $authority): JsonResponse
    {
        $business = $this->callingBusiness($request, $workspaceUid, $businessUid, $authority);

        if ($business === null) {
            return $this->notFound();
        }

        $userId = (int) $this->actor($request)->id;
        $calls = BusinessVoiceCall::query()
            ->where('business_id', $business->id)
            ->whereIn('kind', ['customer', 'inbound'])
            ->where(fn ($q) => $q->where('kind', 'customer')
                ->orWhere(fn ($i) => $i->where('kind', 'inbound')->where(fn ($p) => $p->where('answered_by_user_id', $userId)
                    ->orWhereHas('legs', fn ($l) => $l->where('user_id', $userId)))))
            ->orderByDesc('id')
            ->limit(min(100, max(1, (int) $request->query('limit', 50))))
            ->get();

        $ids = $calls->pluck('contact_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $people = $ids === [] ? [] : app(ContactDirectory::class)->summaries($business, $ids, $userId);

        $rows = [];

        foreach ($calls as $call) {
            $person = $call->contact_id === null ? null : ($people[(int) $call->contact_id] ?? null);

            if ($call->contact_id !== null && $person === null && $call->kind !== 'inbound') {
                continue; // a contact this person may not reach: same answer as the web screens (not found)
            }

            $rows[] = $this->present($call, $person);
        }

        return response()->json(['data' => $rows])->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $workspaceUid, string $businessUid, string $callUid, CallingAuthority $authority): JsonResponse
    {
        $business = $this->callingBusiness($request, $workspaceUid, $businessUid, $authority);
        $call = $business === null ? null : BusinessVoiceCall::query()->where('business_id', $business->id)->whereIn('kind', ['customer', 'inbound'])->where('uid', $callUid)->first();

        if ($call === null) {
            return $this->notFound();
        }

        $userId = (int) $this->actor($request)->id;

        if ($call->kind === 'inbound' && (int) $call->answered_by_user_id !== $userId && ! $call->legs()->where('user_id', $userId)->exists()) {
            return $this->notFound();
        }

        $person = $call->contact_id === null ? null : (app(ContactDirectory::class)->summaries($business, [(int) $call->contact_id], $userId)[(int) $call->contact_id] ?? null);

        if ($call->contact_id !== null && $person === null && $call->kind !== 'inbound') {
            return $this->notFound();
        }

        return response()->json(['data' => $this->present($call, $person)])->header('Cache-Control', 'no-store');
    }

    /** The numbers this person may call from (opaque, Business-bound tokens): the same list the web number picker offers. */
    public function numbers(Request $request, string $workspaceUid, string $businessUid, CallingAuthority $authority, CustomerCallPlacer $placer): JsonResponse
    {
        $business = $this->callingBusiness($request, $workspaceUid, $businessUid, $authority);

        if ($business === null) {
            return $this->notFound();
        }

        return response()->json(['data' => array_map(fn (array $c) => ['id' => $c['id'], 'number' => $c['phone'], 'primary' => $c['primary']], $placer->callingChoices($business))])
            ->header('Cache-Control', 'no-store');
    }

    private function callingBusiness(Request $request, string $workspaceUid, string $businessUid, CallingAuthority $authority): ?Business
    {
        $resolved = $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CRM, null);

        if ($resolved === null || ! $authority->mayCall($this->actor($request), $resolved[1])) {
            return null;
        }

        return $resolved[1];
    }

    /** @param array{uid: string, name: ?string, phone: string}|null $person */
    private function present(BusinessVoiceCall $call, ?array $person): array
    {
        $inbound = $call->kind === 'inbound';

        return [
            'id' => (string) $call->uid,
            'direction' => $inbound ? 'inbound' : 'outbound',
            'status' => $call->status,
            // A claimed inbound call is "connecting" until Telnyx confirms the bridge, never "connected" before that.
            'ui_state' => $inbound && $call->status === 'initiated' && $call->claimed_leg_id !== null
                ? 'connecting'
                : (['requested' => 'connecting', 'initiated' => 'ringing', 'answered' => 'connected', 'ended' => 'ended', 'failed' => 'failed'][$call->status] ?? 'connecting'),
            'failure_code' => $call->failure_code,
            'hangup_cause' => $call->hangup_cause,
            'missed' => $inbound && $call->answered_at === null && in_array($call->status, ['ended', 'failed'], true),
            'duration_seconds' => $call->duration_seconds,
            'at' => ($call->initiated_at ?? $call->created_at)?->toIso8601String(),
            'contact' => $person === null ? null : ['uid' => $person['uid'], 'name' => $person['name'], 'phone' => $person['phone']],
            'number' => $inbound && $person === null && $call->caller_number !== null ? '+' . ltrim((string) $call->caller_number, '+') : null,
        ];
    }
}
