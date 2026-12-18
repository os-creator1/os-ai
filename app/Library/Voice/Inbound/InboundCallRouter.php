<?php

namespace App\Library\Voice\Inbound;

use App\Library\Messaging\E164Normalizer;
use App\Library\Voice\BrowserCredentialProvisioner;
use App\Library\AgencyOutreach\AgencyOutreachBusinessResolver;
use App\Library\Voice\Byo\AgencyByoVoice;
use App\Library\Voice\VoiceCallStatusRecorder;
use App\Library\Voice\VoiceTransport;
use App\Models\AgencyProspectingChannel;
use App\Models\Workspace;
use App\Library\Workspace\BusinessRouteAccess;
use App\Models\Business;
use App\Models\BusinessInboundCallSetting;
use App\Models\BusinessMessagingNumber;
use App\Models\BusinessVoiceBrowserCredential;
use App\Models\BusinessVoiceCall;
use App\Models\BusinessVoiceCallLeg;
use App\Models\Contacts;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Routes ONE inbound call (Telnyx Call Control) from signature-verified webhooks. Called only after the controller has
 * verified the Ed25519 signature.
 *
 *   call.initiated (incoming)  -> the called number is resolved to exactly one Business (never from anything the caller
 *                                 controls), limits and loop checks run, the call is saved, then per the Business's mode
 *                                 its available users' browsers are rung and/or the verified personal phone is dialled.
 *   a leg answers              -> exactly one leg may win (compare-and-set on claimed_leg_id); every other leg is hung up
 *                                 and the winner is bridged to the caller.
 *   every leg ends unanswered  -> next phase (forward) or a recorded missed/declined call; the caller is rejected, never
 *                                 left ringing.
 *
 * Idempotent per Telnyx event id; every state change happens under a row lock and every network command runs AFTER the
 * transaction commits (so no lock spans an HTTP call) with a deterministic command_id. The caller's own leg is never
 * answered until somebody has actually answered, so a caller is never connected into silence.
 */
final class InboundCallRouter
{
    private const API_BASE = 'https://api.telnyx.com/v2';

    public function __construct(
        private readonly TelnyxCallCommands $commands,
        private readonly InboundCallingGate $gate,
        private readonly ForwardDestinationPolicy $policy,
        private readonly BrowserCredentialProvisioner $credentials,
        private readonly ForwardVerifier $verifier,
    ) {
    }

    /** The Telnyx account the call being handled runs on (null = the platform's). Set by bind() at every entry point. */
    private ?VoiceTransport $tx = null;

    /** An agency call whose pinned account changed: no command may be sent with someone else's credentials. */
    private bool $txBlocked = false;

    private function bind(?BusinessVoiceCall $call, bool $dial = false): void
    {
        $this->tx = null;
        $this->txBlocked = false;
        if ($call === null || $call->agency_prospecting_channel_id === null) {
            return;
        }
        $t = $dial ? VoiceTransport::forCallDial($call) : VoiceTransport::forCall($call);
        $t === null ? $this->txBlocked = true : $this->tx = $t;
    }

    /** Structured, privacy-safe trace of one inbound call (ids, counts, provider codes and timings only: never a number, name or credential). */
    private function trace(BusinessVoiceCall|int $call, string $step, array $context = []): void
    {
        $id = $call instanceof BusinessVoiceCall ? $call->id : $call;
        Log::info('inbound_call.' . $step, ['voice_call_id' => $id] + $context);
    }

    /** @param array<string, mixed> $body */
    private function send(string $callControlId, string $action, array $body = [], string $key = ''): bool
    {
        return $this->txBlocked ? false : $this->commands->send($callControlId, $action, $body, $key, $this->tx);
    }

    /** @param array<string, mixed> $body @return 'ok'|'rejected'|'unknown' */
    private function dispatch(string $callControlId, string $action, array $body = [], string $key = ''): string
    {
        return $this->txBlocked ? TelnyxCallCommands::REJECTED : $this->commands->dispatch($callControlId, $action, $body, $key, $this->tx);
    }

    /** @return string|null applied|duplicate|ignored, or null when the event is not about an inbound/verification call */
    public function apply(string $eventId, string $type, string $callControlId, array $payload, ?string $occurredAt = null, ?int $channelId = null): ?string
    {
        $this->bind(null);
        if ($callControlId === '' || ! str_starts_with($type, 'call.')) {
            return null;
        }
        if (! ($channelId === null ? $this->gate->platformEnabled() : $this->gate->byoEnabled())) {
            return null; // flag off: this class does nothing at all and existing behaviour is untouched
        }

        if ($type === 'call.initiated' && ($payload['direction'] ?? null) === 'incoming') {
            return $this->newInbound($eventId, $callControlId, $payload, $channelId);
        }

        $after = null;
        $result = DB::transaction(function () use ($eventId, $type, $callControlId, $payload, $occurredAt, $channelId, &$after): ?string {
            $found = $this->locate($callControlId, $payload);
            if ($found === null) {
                return null;
            }
            [$call, $leg] = $found;
            // An event only ever reaches a call of the account it arrived on: a webhook can never act on another tenant's call.
            if ((int) $call->agency_prospecting_channel_id !== (int) $channelId) {
                return null;
            }
            $this->bind($call);

            try {
                $call->getConnection()->table('business_voice_call_events')->insert([
                    'provider_event_id' => $eventId, 'business_voice_call_id' => $call->id,
                    'event_type' => $type, 'applied' => true, 'received_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return VoiceCallStatusRecorder::DUPLICATE;
            }

            $at = ($type === 'call.hangup' ? $this->parse($payload['end_time'] ?? null) : null) ?? $this->parse($occurredAt) ?? now();
            $after = $call->kind === 'forward_verify'
                ? $this->verifier->transition($call, $type, $payload, $at)
                : $this->transition($call, $leg, $type, $payload, $at);
            $call->save();

            return VoiceCallStatusRecorder::APPLIED;
        });

        if ($after !== null) {
            $after();
        }

        return $result;
    }

    // ------------------------------------------------------------------ new inbound call

    private function newInbound(string $eventId, string $callerLegId, array $payload, ?int $channelId = null): ?string
    {
        $channel = null;
        $number = null;
        if ($channelId !== null) {
            // An agency's OWN Telnyx account: the called number must be this channel's voice number, and the call belongs to the
            // agency's own Business. Everything below (dial, answer, bridge, hang up) uses that account's key, never the platform's.
            $channel = AgencyProspectingChannel::query()->with('sendingServer')->find($channelId);
            if ($channel === null || ! $channel->voice_enabled || ! AgencyByoVoice::readiness($channel)['ok']) {
                return null;
            }
            if (isset($payload['connection_id']) && (string) $payload['connection_id'] !== trim((string) $channel->voice_connection_id)) {
                return null;
            }
            $to = E164Normalizer::normalize(is_string($payload['to'] ?? null) ? $payload['to'] : null);
            if ($to === null || $to !== E164Normalizer::normalize('+' . ltrim((string) $channel->voice_number, '+'))) {
                return null;
            }
            $workspace = Workspace::query()->find((int) $channel->workspace_id);
            $business = $workspace === null ? null : AgencyOutreachBusinessResolver::forWorkspace($workspace);
            $this->tx = AgencyByoVoice::transport($channel);
            $this->txBlocked = $this->tx === null;
            $from = E164Normalizer::normalize(is_string($payload['from'] ?? null) ? $payload['from'] : null);
            if ($business === null || $this->tx === null) {
                return null;
            }
        } else {
            $connection = trim((string) config('messaging.voice.connection_id'));
            if (isset($payload['connection_id']) && (string) $payload['connection_id'] !== $connection) {
                return null; // not this platform's Call Control application
            }

            $to = E164Normalizer::normalize(is_string($payload['to'] ?? null) ? $payload['to'] : null);
            $from = E164Normalizer::normalize(is_string($payload['from'] ?? null) ? $payload['from'] : null);
            $number = $to === null ? null : BusinessMessagingNumber::query()->where('phone_number', $to)->with('identity')->get()
                ->first(fn (BusinessMessagingNumber $n) => $n->isActive() && $n->voice_assigned_at !== null && $n->voice_connection_id === $connection);
            $business = $number?->identity?->business;
            if ($number === null || $business === null) {
                return null; // not a number this platform routes: untouched
            }
        }
        if (! ($channel === null ? $this->gate->available($business) : $this->gate->byoEnabled()) || $business->status?->value !== 'active') {
            return null;
        }

        $setting = BusinessInboundCallSetting::query()->where('business_id', $business->id)->first();
        if ($setting === null && $channel !== null) {
            // An agency that connected its own number to the app expects calls to ring it: with no saved choice, ring the app.
            $setting = new BusinessInboundCallSetting(['business_id' => $business->id, 'mode' => BusinessInboundCallSetting::MODE_BROWSER, 'browser_ring_secs' => (int) config('messaging.voice.inbound.browser_ring_secs_default')]);
        }
        if ($setting === null || $setting->mode === BusinessInboundCallSetting::MODE_OFF) {
            $this->send($callerLegId, 'reject', ['cause' => 'CALL_REJECTED'], 'off');

            return VoiceCallStatusRecorder::IGNORED;
        }

        $cfg = (array) config('messaging.voice.inbound');
        $tokens = [];
        $callId = null;

        $pin = $channel !== null ? AgencyByoVoice::pin($channel) : null;
        $duplicate = DB::transaction(function () use ($eventId, $callerLegId, $number, $channel, $pin, $business, $setting, $from, $to, $cfg, &$tokens, &$callId): bool {
            // Serialise inbound arrivals for this number so the limit checks and the insert are one atomic step.
            $channel === null
                ? BusinessMessagingNumber::query()->whereKey($number->id)->lockForUpdate()->first()
                : AgencyProspectingChannel::query()->whereKey($channel->id)->lockForUpdate()->first();
            if (BusinessVoiceCall::query()->where('telnyx_call_control_id', $callerLegId)->exists()) {
                return true;
            }

            $window = now()->subSeconds((int) $cfg['max_duration_secs'] + 300);
            $active = BusinessVoiceCall::query()->where('business_id', $business->id)->where('kind', 'inbound')
                ->whereIn('status', [BusinessVoiceCall::STATUS_REQUESTED, BusinessVoiceCall::STATUS_INITIATED, BusinessVoiceCall::STATUS_ANSWERED])
                ->where('created_at', '>', $window)->count();
            $hour = BusinessVoiceCall::query()->where('business_id', $business->id)->where('kind', 'inbound')->where('created_at', '>', now()->subHour())->count();
            $blocked = null;
            if ($active >= (int) $cfg['max_concurrent_per_business'] || $hour >= (int) $cfg['max_per_hour_per_business']) {
                $blocked = 'limit_reached';
            } elseif ($from !== null && (($this->isPlatformNumber($from) && ! $this->isStaffPlacedCall($from, (string) $to)) || $this->isForwardNumber($setting, $from))) {
                // A call from one of our own numbers (or our forward target) would loop, unless a person on this platform just placed it on purpose.
                $blocked = 'loop_prevented';
            }

            $call = BusinessVoiceCall::create([
                'uid' => (string) Str::uuid(), 'kind' => 'inbound', 'direction' => 'inbound', 'channel' => 'inbound',
                'business_id' => $business->id, 'business_messaging_number_id' => $number?->id,
                'agency_prospecting_channel_id' => $channel?->id,
                'transport_account_hash' => $pin['account'] ?? null, 'transport_config_hash' => $pin['config'] ?? null,
                'to_hash' => BusinessVoiceCall::hashDestination((string) $to),
                'from_hash' => $from !== null ? BusinessVoiceCall::hashDestination($from) : null,
                'caller_number' => $from,
                'telnyx_call_control_id' => $callerLegId,
                'contact_id' => $from !== null ? Contacts::query()->where('business_id', $business->id)->where('phone', ltrim($from, '+'))->value('id') : null,
                'route_mode' => $setting->mode, 'phase' => $blocked === null ? 'ringing_browser' : 'done',
                'status' => $blocked === null ? BusinessVoiceCall::STATUS_INITIATED : BusinessVoiceCall::STATUS_ENDED,
                'initiated_at' => now(),
                'ended_at' => $blocked === null ? null : now(),
                'outcome' => $blocked === null ? null : 'missed', 'failure_code' => $blocked,
                'ring_deadline_at' => now()->addSeconds($setting->browser_ring_secs + 8),
            ]);
            $callId = $call->id;
            $call->getConnection()->table('business_voice_call_events')->insert([
                'provider_event_id' => $eventId, 'business_voice_call_id' => $call->id, 'event_type' => 'call.initiated', 'applied' => true, 'received_at' => now(),
            ]);

            if ($blocked === null && $setting->usesBrowser()) {
                // One leg per eligible CLIENT credential (web / android / ios) of each person: every device really rings, each on its own
                // credential, and the loser legs are ended by this server (never by a client rejecting someone else's invitation).
                foreach ($this->eligibleTargets($business, (int) $cfg['max_browser_fanout'], $channel) as [$userId, $credential]) {
                    $token = bin2hex(random_bytes(32));
                    $leg = BusinessVoiceCallLeg::create([
                        'business_voice_call_id' => $call->id, 'kind' => BusinessVoiceCallLeg::KIND_BROWSER, 'user_id' => $userId,
                        'browser_credential_id' => $credential->id, 'client_state_hash' => hash('sha256', $token),
                    ]);
                    $tokens[$leg->id] = [$token, $userId, BrowserCredentialProvisioner::sipUriOf($credential)];
                }
            }

            return false;
        });

        if ($duplicate || $callId === null) {
            return VoiceCallStatusRecorder::DUPLICATE;
        }

        $call = BusinessVoiceCall::query()->find($callId);
        if ($call->status !== BusinessVoiceCall::STATUS_INITIATED) {
            $this->bind($call);
            $this->send($callerLegId, 'reject', ['cause' => 'USER_BUSY'], 'limit');

            return VoiceCallStatusRecorder::APPLIED;
        }

        $this->bind($call, true);
        $pushed = [];
        foreach ($tokens as $legId => [$token, $userId, $uri]) {
            $this->dialLeg($call, (int) $legId, $uri, $channel === null ? (string) $number->phone_number : (string) $this->tx?->fromNumber, $token, (int) $setting->browser_ring_secs, (int) $cfg['max_duration_secs'] + 90);

            // Wake the person's phone too (privacy-safe push), once per person. Never allowed to disturb the webhook that is routing the call.
            if (isset($pushed[$userId])) {
                continue;
            }
            $pushed[$userId] = true;
            try {
                \App\Jobs\Mobile\SendMobileCallPush::dispatch((int) $userId, (int) $call->id);
            } catch (\Throwable) {
            }
        }

        $this->trace($call, 'ringing', ['byo' => $channel !== null, 'legs' => count($tokens)]);
        $this->advance($callId);

        return VoiceCallStatusRecorder::APPLIED;
    }

    /** Client credentials that may ring: signed in (or natively reachable), permitted, not busy. @return list<array{0: int, 1: BusinessVoiceBrowserCredential}> */
    private function eligibleTargets(Business $business, int $limit, ?AgencyProspectingChannel $channel = null): array
    {
        $fresh = now()->subSeconds((int) config('messaging.voice.inbound.presence_ttl_secs'));
        $busy = BusinessVoiceCall::query()->whereIn('status', [BusinessVoiceCall::STATUS_REQUESTED, BusinessVoiceCall::STATUS_INITIATED, BusinessVoiceCall::STATUS_ANSWERED])
            ->where('created_at', '>', now()->subSeconds((int) config('messaging.voice.inbound.max_duration_secs') + 300))
            ->where(fn ($q) => $q->whereNotNull('answered_by_user_id')->orWhereNotNull('initiated_by_user_id'))
            ->get(['answered_by_user_id', 'initiated_by_user_id', 'kind', 'status', 'claimed_leg_id'])
            ->flatMap(fn ($c) => $c->kind === 'inbound' && $c->status === BusinessVoiceCall::STATUS_INITIATED && $c->claimed_leg_id === null ? [] : [(int) $c->answered_by_user_id, (int) $c->initiated_by_user_id])
            ->filter()->all();

        // A user already ringing for another inbound call is busy too, so each browser has at most one ringing call.
        $ringing = BusinessVoiceCallLeg::query()->where('status', 'ringing')->whereNotNull('user_id')
            ->whereIn('business_voice_call_id', BusinessVoiceCall::query()->where('kind', 'inbound')->where('status', BusinessVoiceCall::STATUS_INITIATED)->select('id'))
            ->pluck('user_id')->map(fn ($v) => (int) $v)->all();
        $busy = array_merge($busy, $ringing);

        $targets = [];
        $users = [];
        // Inbound routing is platform-managed only: an agency's own-Telnyx (BYO) softphone credential is never rung from here.
        // A phone with a registered native call address (PushKit / FCM) is reachable even with no open app: Telnyx wakes it when this leg
        // is dialled. Everyone else still needs a fresh presence heartbeat.
        $native = app(\App\Library\Mobile\MobileRecipients::class)->nativeCallUserIds($business);
        $rows = BusinessVoiceBrowserCredential::query()->where('business_id', $business->id)->where('agency_prospecting_channel_id', (int) $channel?->id)
            ->when($channel !== null, fn ($q) => $q->where('webrtc_connection_id', trim((string) $channel->voice_webrtc_connection_id)))
            ->where('expires_at', '>', now())
            ->where(fn ($q) => $q->where('presence_at', '>', $fresh)->orWhereIn('user_id', $native))
            ->orderByDesc('presence_at')->get();
        // Reinstalls and re-sign-ins leave old phone credentials behind, and every one of them still wakes the same phone. Each extra one is
        // another leg (counted against the provider's concurrent-call limit), another wake-up, and another hangup the answer has to wait for.
        // A user's phones ring through their NEWEST few credentials per platform (two covers a real second phone), never the whole pile.
        $keepPerPlatform = max(1, (int) config('messaging.voice.inbound.max_phone_clients_per_platform', 2));
        $newestPhoneIds = $rows->filter(fn ($r) => BrowserCredentialProvisioner::isPhoneClient($r->client_key))
            ->groupBy(fn ($r) => $r->user_id . '|' . strtok((string) $r->client_key, ':'))
            ->flatMap(fn ($group) => $group->sortByDesc(fn ($r) => sprintf('%012d-%012d', $r->updated_at?->getTimestamp() ?? 0, $r->id))->take($keepPerPlatform)->pluck('id'))
            ->map(fn ($id) => (int) $id)->all();
        foreach ($rows as $row) {
            // A phone is reachable by its wake-up even with no open app; the browser only while its page heartbeats.
            $isPhone = BrowserCredentialProvisioner::isPhoneClient($row->client_key);
            if ($isPhone && ! in_array((int) $row->id, $newestPhoneIds, true)) {
                continue;
            }
            if (! $isPhone && ($row->presence_at === null || \Illuminate\Support\Carbon::parse($row->presence_at)->lte($fresh))) {
                continue;
            }
            $user = User::query()->find($row->user_id);
            if ($user === null || in_array((int) $user->id, $busy, true)
                || ! app(\App\Library\Voice\CallingAuthority::class)->mayCall($user, $business)
                || ! app(BusinessRouteAccess::class)->actorMayUseBusiness($user, $business)) {
                continue;
            }
            if (! isset($users[(int) $user->id]) && count($users) >= $limit) {
                continue;
            }
            $users[(int) $user->id] = true;
            $targets[] = [(int) $user->id, $row];
        }

        return $targets;
    }

    /**
     * True when a person on this platform has, within the last two minutes, placed a call from this platform number to this very number (the
     * CRM / app calling another business's line). A forwarding leg is never a customer call row, so a forward loop is still blocked.
     */
    private function isStaffPlacedCall(string $from, string $to): bool
    {
        $number = BusinessMessagingNumber::query()->where('phone_number', $from)->value('id');

        return $number !== null && BusinessVoiceCall::query()->where('kind', 'customer')->where('direction', 'outbound')
            ->where('business_messaging_number_id', $number)->where('to_hash', BusinessVoiceCall::hashDestination($to))
            ->whereIn('status', [BusinessVoiceCall::STATUS_REQUESTED, BusinessVoiceCall::STATUS_INITIATED, BusinessVoiceCall::STATUS_ANSWERED])
            ->where('created_at', '>', now()->subMinutes(2))->exists();
    }

    private function isPlatformNumber(string $e164): bool
    {
        return BusinessMessagingNumber::query()->where('phone_number', $e164)->exists();
    }

    private function isForwardNumber(BusinessInboundCallSetting $setting, string $e164): bool
    {
        return $setting->forward_number_hash !== null
            && hash_equals($setting->forward_number_hash, BusinessInboundCallSetting::hashNumber((int) $setting->business_id, $e164));
    }

    // ------------------------------------------------------------------ event transitions

    /** @return \Closure|null network step to run after commit */
    private function transition(BusinessVoiceCall $call, ?BusinessVoiceCallLeg $leg, string $type, array $payload, Carbon $at): ?\Closure
    {
        $terminal = in_array($call->status, [BusinessVoiceCall::STATUS_ENDED, BusinessVoiceCall::STATUS_FAILED], true);

        if ($leg === null) { // the caller's own leg
            if ($type === 'call.hangup' && ! $terminal) {
                $ids = $this->liveLegIds($call);
                if ($call->claimed_leg_id !== null && $call->answered_at !== null) {
                    $this->close($call, $at, $payload);
                } else {
                    $this->finish($call, $at, 'missed', 'caller_hangup', $payload);
                    $call->legs()->whereIn('status', ['ringing'])->update(['status' => 'ended']);
                }

                return fn () => $this->hangupAll($ids);
            }

            return $type === 'call.bridged' ? $this->bridgeConfirmed($call, $at) : null;
        }

        if ($terminal) {
            // A leg that outlived its call (late answer/ring) must not ring or answer into silence.
            return $type === 'call.hangup' ? null : fn () => $this->send((string) $leg->call_control_id, 'hangup', [], 'stray');
        }

        if ($type === 'call.answered') {
            return $this->legAnswered($call, $leg, $at);
        }

        if ($type === 'call.bridged') {
            return (int) $call->claimed_leg_id === (int) $leg->id ? $this->bridgeConfirmed($call, $at) : null;
        }

        if ($type === 'call.hangup') {
            if ((int) $call->claimed_leg_id === (int) $leg->id) { // the answered side hung up: the call is over
                $callerLeg = (string) $call->telnyx_call_control_id;
                $others = $this->liveLegIds($call, (int) $leg->id);
                $leg->status = 'ended';
                $leg->save();
                if ($call->answered_at === null) {
                    $this->trace($call, 'claimed_leg_hung_up_before_answer', ['cause' => $this->cause($payload), 'sip_code' => $payload['sip_hangup_cause'] ?? null, 'source' => $payload['hangup_source'] ?? null]);
                    // Claimed but the browser never connected the audio: a recorded miss, and the caller is released.
                    $bridging = $call->phase === 'bridging';
                    $this->finish($call, $at, 'missed', $bridging ? 'bridge_failed' : 'answer_failed', $payload);
                    $rejectCaller = $callerLeg;

                    return function () use ($rejectCaller, $others, $bridging): void {
                        $this->hangupAll($others);
                        // Once the caller has been answered it can only be hung up, not rejected.
                        $bridging ? $this->send($rejectCaller, 'hangup', [], 'answerfail') : $this->send($rejectCaller, 'reject', ['cause' => 'USER_BUSY'], 'answerfail');
                    };
                }
                $this->close($call, $at, $payload);

                return fn () => $this->hangupAll(array_merge([$callerLeg], $others));
            }
            if ($leg->status === 'ringing') {
                $leg->status = 'ended';
                $leg->save();

                return $this->decideAdvance($call);
            }
        }

        return null;
    }

    private function legAnswered(BusinessVoiceCall $call, BusinessVoiceCallLeg $leg, Carbon $at): ?\Closure
    {
        $legId = (string) $leg->call_control_id;

        if ($leg->kind === BusinessVoiceCallLeg::KIND_PHONE) {
            if ($call->claimed_leg_id !== null) {
                // The winner's own answer re-delivered under a new event id is not a loser: it must never hang up the winning leg.
                return (int) $call->claimed_leg_id === (int) $leg->id ? null : fn () => $this->send($legId, 'hangup', [], 'lost');
            }
            $call->claimed_leg_id = $leg->id;
            $call->outcome = 'forwarded';
        } else {
            // A browser leg may only connect after the user's claim (the one-winner gate) named exactly this leg.
            if ((int) $call->claimed_leg_id !== (int) $leg->id) {
                return fn () => $this->send($legId, 'hangup', [], 'unclaimed');
            }
            $call->outcome = 'answered';
        }

        if ($call->bridged_at !== null || $call->phase === 'bridging') {
            return null; // a re-delivered answer under a new event id never answers or bridges twice
        }
        $leg->status = 'claimed';
        $leg->save();
        // The leg's audio is up, but the call is NOT connected yet: the caller is not answered and nothing is bridged. It stays
        // "bridging" (shown as connecting, never as connected) until Telnyx confirms the bridge with call.bridged, and that
        // confirmation has a bounded time: the sweeper ends a call whose bridge never confirms.
        $call->phase = 'bridging';
        $call->ring_deadline_at = now()->addSeconds((int) config('messaging.voice.inbound.bridge_confirm_secs', 15));
        $caller = (string) $call->telnyx_call_control_id;
        $others = $this->liveLegIds($call, (int) $leg->id);
        $callId = (int) $call->id;

        return function () use ($caller, $legId, $others, $callId): void {
            $this->hangupAll($others);
            // Answer the caller only now that somebody has; then join the two legs. Either failing drops both.
            $this->trace($callId, 'call_answered_webhook');
            $answered = $this->dispatch($caller, 'answer', [], 'answer');
            $bridged = $answered === TelnyxCallCommands::REJECTED ? $answered : $this->dispatch($legId, 'bridge', ['call_control_id' => $caller], 'bridge');
            $this->trace($callId, 'bridge_commands', ['caller_answer' => $answered, 'bridge' => $bridged]);

            if ($answered !== TelnyxCallCommands::REJECTED && $bridged !== TelnyxCallCommands::REJECTED) {
                // Accepted, or an ambiguous result (timeout / 5xx): the command may well have worked. Do NOT tear anything down: the
                // call.bridged webhook confirms it, or the bridge deadline ends the call.
                if ($answered === TelnyxCallCommands::UNKNOWN || $bridged === TelnyxCallCommands::UNKNOWN) {
                    $this->trace($callId, 'bridge_result_ambiguous', ['caller_answer' => $answered, 'bridge' => $bridged]);
                }

                return;
            }

            // Telnyx definitively refused. Fail the call only if it was never confirmed bridged, atomically; a call.bridged that has
            // already arrived stands, and then nothing is hung up.
            $failed = BusinessVoiceCall::query()->whereKey($callId)->where('status', BusinessVoiceCall::STATUS_INITIATED)->whereNull('bridged_at')
                ->update(['status' => BusinessVoiceCall::STATUS_FAILED, 'phase' => 'done', 'failure_code' => 'bridge_failed', 'outcome' => 'failed', 'ended_at' => now()]);
            if ($failed === 0) {
                $this->trace($callId, 'bridge_refusal_ignored');

                return;
            }
            $this->send($legId, 'hangup', [], 'bridgefail');
            $this->send($caller, 'hangup', [], 'bridgefail');
            $this->trace($callId, 'bridge_failed');
        };
    }

    /**
     * Telnyx's call.bridged: the two legs really are joined. Only now is the call answered and connected. Idempotent: the provider
     * sends it for each leg, and a replay, or one for a call already ended, changes nothing.
     */
    private function bridgeConfirmed(BusinessVoiceCall $call, Carbon $at): ?\Closure
    {
        if ($call->status !== BusinessVoiceCall::STATUS_INITIATED || $call->phase !== 'bridging' || $call->claimed_leg_id === null || $call->bridged_at !== null) {
            return null;
        }
        $call->status = BusinessVoiceCall::STATUS_ANSWERED;
        $call->answered_at = $at;
        $call->bridged_at = $at;
        $call->phase = 'done';
        $this->trace($call, 'bridge_confirmed');

        return null;
    }

    // ------------------------------------------------------------------ user actions (claim / decline / hangup)

    /** One-winner answer. @return array{ok: bool, code: string|null} */
    public function claim(BusinessVoiceCall $call, int $userId, string $client = BrowserCredentialProvisioner::WEB): array
    {
        $after = null;
        $result = DB::transaction(function () use ($call, $userId, $client, &$after): array {
            $locked = BusinessVoiceCall::query()->whereKey($call->id)->where('kind', 'inbound')->lockForUpdate()->first();
            if ($locked === null || $locked->status !== BusinessVoiceCall::STATUS_INITIATED) {
                return ['ok' => false, 'code' => 'call_not_ringing'];
            }
            $this->bind($locked);
            if ($locked->claimed_leg_id !== null) {
                $this->trace($locked, 'claim_refused', ['code' => 'already_answered']);

                return ['ok' => false, 'code' => 'already_answered'];
            }
            $leg = $this->clientLeg($locked, $userId, $client);
            if ($leg === null) {
                return ['ok' => false, 'code' => 'call_not_ringing'];
            }
            $locked->claimed_leg_id = $leg->id;
            $locked->answered_by_user_id = $userId;
            // From the claim the phone has a bounded time to bring its audio up; the sweeper then ends the call as a recorded
            // answer timeout (both legs hung up) instead of leaving the caller ringing and the phone on "Connecting".
            $locked->ring_deadline_at = now()->addSeconds((int) config('messaging.voice.inbound.answer_connect_secs', 25));
            $locked->save();
            $this->trace($locked, 'claimed', ['leg_id' => $leg->id, 'byo' => $locked->agency_prospecting_channel_id !== null, 'ringing_for_secs' => $locked->initiated_at === null ? null : (int) $locked->initiated_at->diffInSeconds(now())]);
            $leg->status = 'claimed';
            $leg->save();
            $others = $this->liveLegIds($locked, (int) $leg->id);
            $after = fn () => $this->hangupAll($others);

            return ['ok' => true, 'code' => null];
        });

        if ($after !== null) {
            // The winner must not wait for the losers to be hung up: each hangup is a provider API round trip, and with several
            // ringing legs that held the phone's answer for many seconds. They are hung up right after the reply is sent.
            // Run after the response has been sent to the client (the framework's terminate step). In the console (queue workers, commands, tests) there is
            // no response to wait for, so it runs at once.
            if (app()->runningInConsole()) {
                $after();
            } else {
                app()->terminating(function () use ($after): void {
                    try {
                        $after();
                    } catch (\Throwable $e) {
                        Log::warning('inbound_call.cleanup_hangups_failed', ['error' => class_basename($e)]);
                    }
                });
            }
        }

        return $result;
    }

    /** The ringing leg of THIS client's credential. A client can only ever claim or decline the invitation that was dialled to it. */
    private function clientLeg(BusinessVoiceCall $locked, int $userId, string $client): ?BusinessVoiceCallLeg
    {
        return $locked->legs()->where('kind', BusinessVoiceCallLeg::KIND_BROWSER)->where('user_id', $userId)->where('status', 'ringing')
            ->whereIn('browser_credential_id', BusinessVoiceBrowserCredential::query()->where('business_id', $locked->business_id)->where('user_id', $userId)
                ->where('client_key', BrowserCredentialProvisioner::normalizeClient($client))->select('id'))
            ->lockForUpdate()->first();
    }

    public function decline(BusinessVoiceCall $call, int $userId, string $client = BrowserCredentialProvisioner::WEB): bool
    {
        $after = null;
        $found = DB::transaction(function () use ($call, $userId, $client, &$after): bool {
            $locked = BusinessVoiceCall::query()->whereKey($call->id)->where('kind', 'inbound')->lockForUpdate()->first();
            if ($locked === null || $locked->status !== BusinessVoiceCall::STATUS_INITIATED || $locked->claimed_leg_id !== null) {
                return false;
            }
            $this->bind($locked);
            $leg = $this->clientLeg($locked, $userId, $client);
            if ($leg === null) {
                return false;
            }
            $leg->status = 'declined';
            $leg->save();
            $ccid = (string) $leg->call_control_id;
            $next = $this->decideAdvance($locked);
            $after = function () use ($ccid, $next): void {
                $this->send($ccid, 'hangup', [], 'decline');
                if ($next !== null) {
                    $next();
                }
            };

            return true;
        });

        if ($after !== null) {
            $after();
        }

        return $found;
    }

    /** The user hung up an answered call from the CRM: end every leg and close the record. */
    public function userHangup(BusinessVoiceCall $call, string $code = 'user_hangup'): BusinessVoiceCall
    {
        $ids = [];
        DB::transaction(function () use ($call, $code, &$ids): void {
            $locked = BusinessVoiceCall::query()->whereKey($call->id)->lockForUpdate()->first();
            if ($locked === null || in_array($locked->status, [BusinessVoiceCall::STATUS_ENDED, BusinessVoiceCall::STATUS_FAILED], true)) {
                return;
            }
            $this->bind($locked);
            $ids = array_merge([(string) $locked->telnyx_call_control_id], $this->liveLegIds($locked));
            if ($locked->answered_at !== null) {
                $this->close($locked, now(), ['hangup_cause' => 'user_hangup']);
            } else {
                $this->finish($locked, now(), 'missed', $code, []);
            }
            $locked->legs()->whereIn('status', ['ringing', 'claimed'])->update(['status' => 'ended']);
            $locked->save();
        });
        $this->hangupAll($ids);

        return $call->refresh();
    }

    /**
     * Backstop for lost/late webhooks (run every minute): nothing may ring or stay open beyond its bound.
     *
     * @return int number of calls it acted on
     */
    public function expireStale(): int
    {
        $acted = 0;
        $maxSecs = (int) config('messaging.voice.inbound.max_duration_secs');

        foreach (BusinessVoiceCall::query()->where('kind', 'inbound')->where('status', BusinessVoiceCall::STATUS_INITIATED)
            ->where('ring_deadline_at', '<', now()->subSeconds(5))->get() as $call) {
            if ($call->claimed_leg_id !== null) {
                $code = $call->phase === 'bridging' ? 'bridge_timeout' : 'answer_timeout';
                $this->trace($call, $code, ['claimed_leg_id' => $call->claimed_leg_id]);
                $this->userHangup($call, $code); // claimed but the audio never connected: a recorded failure, both legs released
            } else {
                $this->advance((int) $call->id, true);
            }
            $acted++;
        }

        foreach (BusinessVoiceCall::query()->where('kind', 'inbound')->where('status', BusinessVoiceCall::STATUS_ANSWERED)
            ->where('answered_at', '<', now()->subSeconds($maxSecs + 30))->get() as $call) {
            $this->userHangup($call);
            $acted++;
        }

        $acted += BusinessVoiceCall::query()->where('kind', 'forward_verify')
            ->whereIn('status', [BusinessVoiceCall::STATUS_REQUESTED, BusinessVoiceCall::STATUS_INITIATED])->where('created_at', '<', now()->subMinutes(5))
            ->update(['status' => BusinessVoiceCall::STATUS_FAILED, 'failure_code' => 'expired', 'ended_at' => now()]);

        return $acted;
    }

    // ------------------------------------------------------------------ advance (browser -> phone -> missed)

    /** Run the next phase if nothing is still ringing. Safe to call repeatedly. */
    public function advance(int $callId, bool $force = false): void
    {
        $after = DB::transaction(function () use ($callId, $force): ?\Closure {
            $call = BusinessVoiceCall::query()->whereKey($callId)->where('kind', 'inbound')->lockForUpdate()->first();
            $this->bind($call);

            return $call === null ? null : $this->decideAdvance($call, $force);
        });

        if ($after !== null) {
            $after();
        }
    }

    /** Mutates the locked call and returns an optional network step. Never advances an answered/closed call. */
    private function decideAdvance(BusinessVoiceCall $call, bool $force = false): ?\Closure
    {
        if ($call->status !== BusinessVoiceCall::STATUS_INITIATED || $call->claimed_leg_id !== null) {
            return null;
        }

        $ringing = $call->legs()->where('status', 'ringing')->lockForUpdate()->get();
        if ($ringing->isNotEmpty() && ! $force) {
            return null;
        }
        $stray = $ringing->pluck('call_control_id')->filter()->map(fn ($v) => (string) $v)->all();
        $call->legs()->where('status', 'ringing')->update(['status' => 'ended']);

        $setting = BusinessInboundCallSetting::query()->where('business_id', $call->business_id)->first();
        $phoneTried = $call->legs()->where('kind', BusinessVoiceCallLeg::KIND_PHONE)->exists();

        if ($call->agency_prospecting_channel_id === null && $call->phase === 'ringing_browser' && ! $phoneTried && $setting !== null && $setting->usesForwarding()) {
            $destination = $this->forwardDestination($setting, (int) $call->business_id);
            if ($destination !== null) {
                $token = bin2hex(random_bytes(32));
                $leg = BusinessVoiceCallLeg::create([
                    'business_voice_call_id' => $call->id, 'kind' => BusinessVoiceCallLeg::KIND_PHONE,
                    'client_state_hash' => hash('sha256', $token),
                ]);
                $call->phase = 'forwarding';
                $call->ring_deadline_at = now()->addSeconds((int) config('messaging.voice.inbound.forward_ring_secs') + 10);
                $call->save();
                $callId = (int) $call->id;
                $legId = (int) $leg->id;
                $number = BusinessMessagingNumber::query()->find($call->business_messaging_number_id);
                $from = (string) $number?->phone_number;

                return function () use ($stray, $callId, $legId, $destination, $from, $token): void {
                    $this->hangupAll($stray);
                    $fresh = BusinessVoiceCall::query()->find($callId);
                    if ($fresh !== null) {
                        $this->dialLeg($fresh, $legId, $destination, $from, $token, (int) config('messaging.voice.inbound.forward_ring_secs'), (int) config('messaging.voice.inbound.max_duration_secs'));
                        $this->advance($callId); // a dial that failed outright must not leave the caller ringing
                    }
                };
            }
        }

        // Nothing left to try: a reliable recorded outcome, and the caller is released (never left ringing).
        $declined = ! $phoneTried && $call->legs()->where('status', 'declined')->exists();
        $this->finish($call, now(), $declined ? 'declined' : 'missed', $declined ? 'declined' : 'no_answer', []);
        $caller = (string) $call->telnyx_call_control_id;

        return function () use ($stray, $caller, $declined): void {
            $this->hangupAll($stray);
            $this->send($caller, 'reject', ['cause' => $declined ? 'CALL_REJECTED' : 'USER_BUSY'], 'final');
        };
    }

    /** The verified, policy-valid, cap-respecting forwarding number — or null (browser-only / unverified / capped). */
    private function forwardDestination(BusinessInboundCallSetting $setting, int $businessId): ?string
    {
        if (! $setting->forwardVerified()) {
            return null;
        }
        [$e164] = $this->policy->check((string) $setting->forward_number);
        if ($e164 === null) {
            return null;
        }

        $cfg = (array) config('messaging.voice.inbound');
        $today = BusinessVoiceCall::query()->where('business_id', $businessId)->where('kind', 'inbound')->where('created_at', '>', now()->startOfDay());
        $attempts = BusinessVoiceCallLeg::query()->where('kind', BusinessVoiceCallLeg::KIND_PHONE)->where('created_at', '>', now()->startOfDay())
            ->whereIn('business_voice_call_id', BusinessVoiceCall::query()->where('business_id', $businessId)->select('id'))->count();
        $secs = (int) (clone $today)->where('outcome', 'forwarded')->sum('duration_seconds');
        if ($attempts >= (int) $cfg['max_forward_attempts_per_day'] || $secs >= (int) $cfg['max_forward_secs_per_day']) {
            return null;
        }

        return $e164;
    }

    // ------------------------------------------------------------------ leg dialling + helpers

    private function dialLeg(BusinessVoiceCall $call, int $legId, ?string $to, string $from, string $token, int $ringSecs, int $limitSecs): void
    {
        if ($this->txBlocked) { // an agency call never dials with credentials other than the ones it was pinned to
            BusinessVoiceCallLeg::query()->whereKey($legId)->where('status', 'ringing')->update(['status' => 'failed']);

            return;
        }
        $fail = function () use ($legId): void {
            BusinessVoiceCallLeg::query()->whereKey($legId)->where('status', 'ringing')->update(['status' => 'failed']);
        };
        if ($to === null || $to === '') {
            $fail();

            return;
        }

        try {
            $response = Http::withToken($this->tx !== null ? $this->tx->apiKey : trim((string) config('services.telnyx.api_key')))->timeout(20)->acceptJson()->asJson()->post(self::API_BASE . '/calls', [
                'connection_id' => $this->tx !== null ? $this->tx->connectionId : trim((string) config('messaging.voice.connection_id')),
                'to' => $to, 'from' => $from,
                'webhook_url' => $this->tx !== null ? $this->tx->webhookUrl : (string) (config('messaging.voice.webhook_url') ?: route('webhooks.telnyx_voice')),
                'client_state' => base64_encode($token),
                'timeout_secs' => max(5, $ringSecs),
                'time_limit_secs' => max(30, min($limitSecs, 3700)),
            ]);
        } catch (\Throwable) {
            $fail();

            return;
        }

        $id = (string) $response->json('data.call_control_id', '');
        if (! $response->successful() || $id === '') {
            Log::warning('Telnyx inbound leg dial rejected', ['voice_call_id' => $call->id, 'http_status' => $response->status(), 'provider_code' => $response->json('errors.0.code')]);
            $fail();

            return;
        }
        BusinessVoiceCallLeg::query()->whereKey($legId)->whereNull('call_control_id')->update(['call_control_id' => $id]);
    }

    /** @return list<string> */
    private function liveLegIds(BusinessVoiceCall $call, ?int $exceptLegId = null): array
    {
        return $call->legs()->whereIn('status', ['ringing', 'claimed'])->whereNotNull('call_control_id')
            ->when($exceptLegId !== null, fn ($q) => $q->where('id', '!=', $exceptLegId))->pluck('call_control_id')->map(fn ($v) => (string) $v)->all();
    }

    /** @param list<string> $ids */
    private function hangupAll(array $ids): void
    {
        foreach (array_unique(array_filter($ids)) as $id) {
            $this->send($id, 'hangup', [], 'cleanup');
        }
    }

    private function close(BusinessVoiceCall $call, Carbon $at, array $payload): void
    {
        $call->status = BusinessVoiceCall::STATUS_ENDED;
        $call->phase = 'done';
        $call->ended_at = $at;
        $call->hangup_cause = $this->cause($payload);
        $call->duration_seconds = $call->answered_at !== null ? (int) max(0, $call->answered_at->diffInSeconds($at, false)) : null;
    }

    private function finish(BusinessVoiceCall $call, Carbon $at, string $outcome, ?string $code, array $payload): void
    {
        $call->status = BusinessVoiceCall::STATUS_ENDED;
        $call->phase = 'done';
        $call->ended_at = $at;
        $call->outcome = $outcome;
        $call->failure_code = $code;
        $call->hangup_cause = $this->cause($payload);
        $call->duration_seconds = null;
        $call->save();
    }

    private function locate(string $callControlId, array $payload): ?array
    {
        $call = BusinessVoiceCall::query()->whereIn('kind', ['inbound', 'forward_verify'])->where('telnyx_call_control_id', $callControlId)->lockForUpdate()->first();
        if ($call !== null) {
            return [$call, null];
        }

        $state = $payload['client_state'] ?? null;
        $token = is_string($state) ? base64_decode($state, true) : false;
        $hash = $token !== false && preg_match('/^[a-f0-9]{64}$/', (string) $token) ? hash('sha256', (string) $token) : null;

        $leg = BusinessVoiceCallLeg::query()->where('call_control_id', $callControlId)->first();
        if ($leg === null && $hash !== null) {
            $leg = BusinessVoiceCallLeg::query()->where('client_state_hash', $hash)->whereNull('call_control_id')->first();
        }
        if ($leg !== null) {
            $call = BusinessVoiceCall::query()->whereKey($leg->business_voice_call_id)->lockForUpdate()->first();
            if ($call === null) {
                return null;
            }
            $leg->refresh();
            if ($leg->call_control_id === null) {
                $leg->call_control_id = $callControlId; // an event outran our own save of the dial response
                $leg->save();
            }

            return [$call, $leg];
        }

        if ($hash !== null) { // a verification call whose event outran the saved id
            $call = BusinessVoiceCall::query()->where('kind', 'forward_verify')->where('client_state_hash', $hash)->whereNull('telnyx_call_control_id')->lockForUpdate()->first();
            if ($call !== null) {
                $call->telnyx_call_control_id = $callControlId;

                return [$call, null];
            }
        }

        return null;
    }

    private function cause(array $payload): ?string
    {
        $cause = $payload['hangup_cause'] ?? null;

        return is_string($cause) ? substr($cause, 0, 64) : null;
    }

    private function parse(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
