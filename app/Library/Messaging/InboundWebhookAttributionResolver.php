<?php

namespace App\Library\Messaging;

use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Messaging\InboundWebhookEventKind;
use App\Enums\Messaging\MessagingOperationStatus;
use App\Enums\Messaging\MessagingProvider;
use App\Enums\Messaging\MessagingTransportMode;
use App\Enums\Messaging\WebhookRejectionReason;
use App\Library\AgencyOutreach\AgencyByoSender;
use App\Library\AgencyOutreach\AgencyOutreachBusinessResolver;
use App\Library\Conversations\ConversationHistoryWriter;
use App\Library\Messaging\Contracts\MessagingProviderAdapter;
use App\Library\Messaging\DTO\InboundWebhookEvent;
use App\Library\Messaging\Exceptions\MessagingProviderNotConfiguredException;
use App\Library\SMSCounter;
use App\Library\Usage\UsageWalletManager;
use App\Models\AgencyProspectingChannel;
use App\Models\Business;
use App\Models\BusinessMessagingIdentity;
use App\Models\Reports;
use App\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Slice 3 §4.6 — fail-closed attribution for managed Telnyx inbound traffic.
 *
 * Two independent signals must agree before anything is attributed: the
 * Messaging Profile ID and the destination number. Neither is ever, on its
 * own, sufficient — that single-signal shortcut is the exact defect this
 * resolver exists to prevent. There is no global-first-match, no optional
 * Business fallback, no user-provided Business id, and no URL path segment
 * involved in the decision.
 *
 * Every refusal writes exactly one idempotent rejection row, updates no
 * conversation or message row, debits no wallet, triggers no automation, and
 * attributes to no Business.
 *
 * Response codes are chosen for semantic honesty only (§4.6.4); correctness
 * against duplicate delivery rests entirely on the idempotency guards, never
 * on a status code.
 */
class InboundWebhookAttributionResolver
{
    /**
     * How many times an unattributable DELIVERY callback is asked for
     * redelivery before this platform accepts that it will never be
     * attributable.
     *
     * Sized for the early-DLR race it exists to survive — a callback that
     * beat its own operation's finalization is resolvable on the very next
     * attempt — while staying small enough that a genuinely foreign
     * provider_message_id cannot make a provider retry indefinitely.
     */
    public const EARLY_DLR_RETRY_BUDGET = 3;

    /**
     * The outcome of one locked delivery-status transition.
     *
     * These exist so the decision can be made while the operation row is held
     * FOR UPDATE while the rejection record and the HTTP answer are produced
     * after the lock is released. They are not a second transition policy:
     * MessagingOperationStatus remains the only authority, and each value
     * below is simply the answer it already gave.
     */
    private const TRANSITION_APPLIED = 'applied';

    private const TRANSITION_MALFORMED = 'malformed';

    private const TRANSITION_DUPLICATE = 'duplicate';

    private const TRANSITION_REGRESSIVE = 'regressive';

    private const TRANSITION_REPORT_INTEGRITY = 'report_integrity';

    public function __construct(
        private readonly BusinessMessagingIdentityResolver $resolver,
        private readonly MessagingWebhookRejectionRecorder $rejections,
        private readonly UsageWalletManager $walletManager,
        private readonly ConversationHistoryWriter $history,
        private readonly InboundOptOutHandler $optOuts,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        $rawBody = $request->getContent();

        try {
            $adapter = app(MessagingProviderAdapter::class);
        } catch (MessagingProviderNotConfiguredException) {
            // Fail closed when managed messaging is not active: nothing is
            // attributed, and no rejection row is written for traffic we are
            // not configured to receive at all.
            return response()->json(['status' => 'ignored'], 200);
        }

        // 1. Signature verification, first, always.
        if (! $adapter->verifyInboundSignature($rawBody, self::headers($request))) {
            $this->rejections->record(
                WebhookRejectionReason::InvalidSignature,
                MessagingProvider::Telnyx,
                $rawBody,
            );

            return response()->json(['status' => 'rejected'], 403);
        }

        // 2. Parse. A verified body that is not the expected shape is a 400.
        try {
            $event = $adapter->parseInboundWebhook($rawBody);
        } catch (\Throwable) {
            $this->rejections->record(
                WebhookRejectionReason::MalformedPayload,
                MessagingProvider::Telnyx,
                $rawBody,
            );

            return response()->json(['status' => 'rejected'], 400);
        }

        // 3. Branch by kind — the two shapes have opposite expected states
        // for (provider, provider_message_id).
        return $event->kind === InboundWebhookEventKind::DeliveryStatus
            ? $this->handleDeliveryStatus($event, $rawBody)
            : $this->handleMessageReceived($event, $rawBody);
    }

    /**
     * An agency's OWN Telnyx account's webhook, for one of its channels.
     *
     * Authentication is account-specific: the channel is identified by its opaque
     * uid plus its HMAC token (checked by the controller), and the request must
     * carry a valid Ed25519 signature from the public key THIS agency stored for
     * the channel — the platform key never vouches for it, and this agency's key
     * never vouches for managed traffic. Attribution then needs the event's
     * Messaging profile AND destination number to be this channel's own — or, for
     * an agency that points ONE shared Messaging profile at this one URL, those of
     * exactly one other eligible Telnyx channel of the SAME Workspace (see
     * sharedProfileChannelsFor); the Business is that Workspace's own Business,
     * never anything in the payload. An event for anyone else's number, profile or
     * message id changes nothing.
     */
    public function handleAgencyByo(Request $request, AgencyProspectingChannel $channel): JsonResponse
    {
        $rawBody = $request->getContent();
        $publicKey = trim((string) $channel->webhook_public_key);

        if ($publicKey === '' || ! TelnyxMessagingAdapter::verifySignatureWithKey($publicKey, $rawBody, self::headers($request))) {
            $this->rejections->record(WebhookRejectionReason::InvalidSignature, MessagingProvider::Telnyx, $rawBody);

            return response()->json(['status' => 'rejected'], 403);
        }

        try {
            $event = TelnyxMessagingAdapter::parseWebhookBody($rawBody);
        } catch (\Throwable) {
            $this->rejections->record(WebhookRejectionReason::MalformedPayload, MessagingProvider::Telnyx, $rawBody);

            return response()->json(['status' => 'rejected'], 400);
        }

        // A validly signed event proves the agency's webhook setup works end to end.
        if ($channel->webhook_verified_at === null) {
            $channel->forceFill(['webhook_verified_at' => Carbon::now()])->save();
        }

        $credentials = AgencyByoSender::credentials($channel);
        $profileId = $event->messagingProfileId !== null ? trim($event->messagingProfileId) : '';

        // Evidence the payload carries must be THIS channel's, or nothing happens.
        if ($profileId !== '' && ($credentials === null || $profileId !== $credentials['profile_id'])) {
            $this->rejections->record(WebhookRejectionReason::ConflictingMapping, MessagingProvider::Telnyx, $rawBody, $profileId, $event->destinationNumber);

            return response()->json(['status' => 'unattributed'], 200);
        }

        if ($event->kind === InboundWebhookEventKind::DeliveryStatus) {
            return $this->handleDeliveryStatus($event, $rawBody, $channel);
        }

        return $this->handleAgencyByoMessageReceived($channel, $event, $rawBody, $profileId, $credentials);
    }

    /** @param array{api_key: string, profile_id: string}|null $credentials */
    private function handleAgencyByoMessageReceived(
        AgencyProspectingChannel $channel,
        InboundWebhookEvent $event,
        string $rawBody,
        string $profileId,
        ?array $credentials,
    ): JsonResponse {
        if ($event->providerMessageId !== null && $event->providerMessageId !== ''
            && DB::table(ManagedMessageDispatcher::TABLE)
                ->where('provider', MessagingProvider::Telnyx->value)
                ->where('provider_message_id', $event->providerMessageId)
                ->exists()) {
            $this->rejections->record(WebhookRejectionReason::Duplicate, MessagingProvider::Telnyx, $rawBody, $profileId, $event->destinationNumber);

            return response()->json(['status' => 'duplicate'], 200);
        }

        $destination = E164Normalizer::normalize($event->destinationNumber);
        $own = E164Normalizer::normalize((string) $channel->sender_number);

        // Both signals, as for managed: this channel's Messaging profile AND this channel's number.
        if ($profileId === '' || $destination === null) {
            $this->rejections->record(WebhookRejectionReason::MalformedPayload, MessagingProvider::Telnyx, $rawBody, $event->messagingProfileId, $event->destinationNumber);

            return response()->json(['status' => 'rejected'], 400);
        }

        $workspace = Workspace::query()->find((int) $channel->workspace_id);
        $business = $workspace !== null ? AgencyOutreachBusinessResolver::forWorkspace($workspace) : null;

        if ($credentials === null || $business === null) {
            $this->rejections->record(WebhookRejectionReason::UnknownMapping, MessagingProvider::Telnyx, $rawBody, $profileId, $destination);

            return response()->json(['status' => 'unattributed'], 200);
        }

        // Direct match: the number the event is for is the number of the channel whose URL authenticated it.
        // Otherwise the agency may have pointed ONE Messaging profile at this one URL while sending from several
        // numbers, so the event is for a sibling channel — resolved below, or not at all.
        $target = $channel;

        if ($own === null || $destination !== $own) {
            $siblings = $this->sharedProfileChannelsFor($channel, $destination, $profileId);

            if ($siblings->count() !== 1) {
                // None eligible (unknown, disconnected, other profile/account, a managed number) is unattributed;
                // so is more than one, because guessing whose reply it is would put it in the wrong thread.
                $this->rejections->record(
                    $siblings->count() > 1 ? WebhookRejectionReason::ConflictingMapping : WebhookRejectionReason::UnknownMapping,
                    MessagingProvider::Telnyx,
                    $rawBody,
                    $profileId,
                    $destination,
                );

                return response()->json(['status' => 'unattributed'], 200);
            }

            $target = $siblings->first();
        }

        if (! $this->persistInboundFor((int) $business->id, null, MessagingTransportMode::Byo, $target, $event, $destination)) {
            return response()->json(['status' => 'duplicate'], 200);
        }

        return response()->json(['status' => 'accepted'], 200);
    }

    /**
     * The OTHER Telnyx channels of the authenticated channel's own Workspace that this message.received could be for.
     * Nothing in the payload picks the tenant: the Workspace is the authenticated channel's, and a channel is
     * eligible only when ALL of these hold, so the caller can demand exactly one:
     *
     *  - it is not the receiving channel (that is the direct-match path) and is not disconnected;
     *  - its own saved number, normalized, is the event's destination;
     *  - its own saved Messaging profile is the verified event's profile;
     *  - where it stores a webhook key, that key is the one that just verified the event (a different key is a
     *    different Telnyx account, however the profile ids read);
     *  - the destination is not a number bought through the platform (a managed number belongs to its Business's
     *    managed identity and is never claimed by an agency's own account).
     *
     * @return \Illuminate\Support\Collection<int, AgencyProspectingChannel>
     */
    private function sharedProfileChannelsFor(AgencyProspectingChannel $channel, string $destination, string $profileId): \Illuminate\Support\Collection
    {
        if (\App\Models\BusinessMessagingNumber::query()->where('phone_number', $destination)->exists()) {
            return collect();
        }

        $verifiedKey = trim((string) $channel->webhook_public_key);

        return AgencyProspectingChannel::query()
            ->where('workspace_id', (int) $channel->workspace_id)
            ->where('provider', \App\Models\SendingServer::TYPE_TELNYX)
            ->where('status', '!=', AgencyProspectingChannel::STATUS_DISCONNECTED)
            ->where('id', '!=', (int) $channel->id)
            ->with('sendingServer')
            ->orderBy('id')
            ->get()
            ->filter(function (AgencyProspectingChannel $candidate) use ($destination, $profileId, $verifiedKey): bool {
                if (E164Normalizer::normalize((string) $candidate->sender_number) !== $destination) {
                    return false;
                }

                $credentials = AgencyByoSender::credentials($candidate);

                if ($credentials === null || $credentials['profile_id'] !== $profileId) {
                    return false;
                }

                $candidateKey = trim((string) $candidate->webhook_public_key);

                return $candidateKey === '' || $candidateKey === $verifiedKey;
            })
            ->values();
    }

    private function handleMessageReceived(InboundWebhookEvent $event, string $rawBody): JsonResponse
    {
        // A row already existing for this exact pair means this inbound
        // message was already processed — a true replay.
        if ($event->providerMessageId !== null && $event->providerMessageId !== '') {
            $alreadyProcessed = DB::table(ManagedMessageDispatcher::TABLE)
                ->where('provider', MessagingProvider::Telnyx->value)
                ->where('provider_message_id', $event->providerMessageId)
                ->exists();

            if ($alreadyProcessed) {
                $this->rejections->record(
                    WebhookRejectionReason::Duplicate,
                    MessagingProvider::Telnyx,
                    $rawBody,
                    $event->messagingProfileId,
                    $event->destinationNumber,
                );

                return response()->json(['status' => 'duplicate'], 200);
            }
        }

        // 4. Both signals must be present and normalizable before either is
        // resolved; a missing one is a malformed payload, not an
        // unattributable one.
        $profileId = $event->messagingProfileId !== null ? trim($event->messagingProfileId) : '';
        $normalizedDestination = E164Normalizer::normalize($event->destinationNumber);

        if ($profileId === '' || $normalizedDestination === null) {
            $this->rejections->record(
                WebhookRejectionReason::MalformedPayload,
                MessagingProvider::Telnyx,
                $rawBody,
                $event->messagingProfileId,
                $event->destinationNumber,
            );

            return response()->json(['status' => 'rejected'], 400);
        }

        $identityByProfile = $this->resolver->resolveByMessagingProfileId($profileId);
        $identityByNumber = $this->resolver->resolveByPhoneNumber($normalizedDestination);

        if ($identityByProfile === null || $identityByNumber === null) {
            $this->rejections->record(
                WebhookRejectionReason::UnknownMapping,
                MessagingProvider::Telnyx,
                $rawBody,
                $profileId,
                $normalizedDestination,
                $identityByProfile?->id,
                $identityByNumber?->id,
            );

            return response()->json(['status' => 'unattributed'], 200);
        }

        if ((int) $identityByProfile->id !== (int) $identityByNumber->id) {
            $this->rejections->record(
                WebhookRejectionReason::ConflictingMapping,
                MessagingProvider::Telnyx,
                $rawBody,
                $profileId,
                $normalizedDestination,
                (int) $identityByProfile->id,
                (int) $identityByNumber->id,
            );

            return response()->json(['status' => 'unattributed'], 200);
        }

        // 5. Only on full agreement. A delivery that loses the unique-key
        //    race reports the duplicate it is, rather than claiming an
        //    effect another copy actually produced.
        if (! $this->persistInbound($identityByProfile, $event, $normalizedDestination)) {
            return response()->json(['status' => 'duplicate'], 200);
        }

        return response()->json(['status' => 'accepted'], 200);
    }

    private function handleDeliveryStatus(InboundWebhookEvent $event, string $rawBody, ?AgencyProspectingChannel $byoChannel = null): JsonResponse
    {
        // 1. Locate, never create. The two Telnyx endpoints are walled off from
        // each other: the platform-signed managed endpoint can only move a
        // managed operation, and an agency's own endpoint can only move an
        // operation that agency's channel sent — an id belonging to anyone else
        // is simply "not found" here.
        $operation = $event->providerMessageId === null || $event->providerMessageId === ''
            ? null
            : DB::table(ManagedMessageDispatcher::TABLE)
                ->where('provider', MessagingProvider::Telnyx->value)
                ->where('provider_message_id', $event->providerMessageId)
                ->when(
                    $byoChannel === null,
                    fn ($query) => $query->where('transport_mode', MessagingTransportMode::Managed->value),
                    fn ($query) => $query
                        ->where('transport_mode', MessagingTransportMode::Byo->value)
                        ->where('agency_prospecting_channel_id', (int) $byoChannel->id),
                )
                ->first();

        if ($operation === null) {
            // THE EARLY-DLR RACE (audit P10).
            //
            // A delivery callback can legitimately arrive between the
            // provider accepting a message and this platform durably
            // attaching the returned provider_message_id to its operation
            // row. Answering 200 told the provider "understood, do not send
            // that again" — and the callback was then lost for good, leaving
            // the operation stuck at accepted forever.
            //
            // A 503 asks for redelivery, by which time finalization has
            // completed. The bound is deliberate and operational: the
            // recorder returns the occurrence count for this exact
            // fingerprint, and after EARLY_DLR_RETRY_BUDGET redeliveries
            // this stops asking and accepts the callback as genuinely
            // unattributable — so a provider_message_id that never belonged
            // here cannot make a provider retry forever.
            $rejection = $this->rejections->record(
                WebhookRejectionReason::UnknownMapping,
                MessagingProvider::Telnyx,
                $rawBody,
                $event->messagingProfileId,
                $event->destinationNumber,
            );

            if ((int) $rejection->occurrence_count <= self::EARLY_DLR_RETRY_BUDGET) {
                return response()->json(['status' => 'retry'], 503);
            }

            return response()->json(['status' => 'unattributed'], 200);
        }

        // 2. Business-identity validation against any evidence the payload
        // also carries — a mismatch is a conflict, never a state change.
        if (! $this->deliveryEvidenceAgrees($event, $operation)) {
            $this->rejections->record(
                WebhookRejectionReason::ConflictingMapping,
                MessagingProvider::Telnyx,
                $rawBody,
                $event->messagingProfileId,
                $event->destinationNumber,
                null,
                null,
            );

            return response()->json(['status' => 'rejected'], 200);
        }

        // 3. Status-transition guard. Replay for a delivery-status event is a
        // function of the row's CURRENT status, never of the row existing.
        //
        // The TARGET is a pure function of the payload, so it is parsed here.
        // The CURRENT status is not: it is durable state two callbacks can
        // contend for, and it is therefore read under a lock below.
        // `delivery_unconfirmed`: the carrier gave no delivered/failed answer. That is a real, valid Telnyx
        // outcome and an UNCERTAIN one — it must not be rejected (a 400 makes Telnyx retry and flag the
        // webhook), must not read as delivered, and must not read as a safely retryable failure.
        if (self::normalizedDeliveryStatus($event->deliveryStatus) === 'delivery_unconfirmed') {
            return $this->recordUnconfirmedDelivery($operation, $event, $rawBody);
        }

        $target = self::targetStatus($event->deliveryStatus);

        // A well-formed status this platform has no transition for (queued, sending, a future Telnyx
        // value) is acknowledged without touching any state; an absent or malformed one stays a 400.
        if ($target === null && preg_match('/^[a-z][a-z_]{0,63}$/', self::normalizedDeliveryStatus($event->deliveryStatus)) === 1) {
            return response()->json(['status' => 'ignored'], 200);
        }

        if ($target === null) {
            $this->rejections->record(
                WebhookRejectionReason::MalformedPayload,
                MessagingProvider::Telnyx,
                $rawBody,
                $event->messagingProfileId,
                $event->destinationNumber,
            );

            return response()->json(['status' => 'rejected'], 400);
        }

        // THE DELIVERY-STATUS LOST-UPDATE RACE (Security Correction 39).
        //
        // This method used to decide the transition from the UNLOCKED read at
        // the top: two callbacks for one operation could both read
        // 'accepted', both independently validate — one to Delivered, one to
        // Failed, each legal from 'accepted' — and then both write. The later
        // write won, landing Delivered → Failed (or the reverse), a
        // transition MessagingOperationStatus forbids outright. Validating a
        // decision against a value another worker is already changing is not
        // a guard.
        //
        // The row is now re-selected FOR UPDATE inside the transaction and
        // the current status is derived from THAT row, so the second caller
        // blocks until the first commits and then sees its result — 'failed'
        // is no longer 'accepted', so the second transition is refused as the
        // policy already says it should be.
        //
        // The lock is held across BOTH the operation update and the
        // correlated Report synchronization, because they are one transition.
        // No provider or network call happens inside it: every branch below
        // is a database read or write, and rejection recording and the JSON
        // response both happen after the lock is released.
        $outcome = DB::transaction(function () use ($operation, $target, $event): string {
            $locked = DB::table(ManagedMessageDispatcher::TABLE)
                ->where('id', $operation->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                // The row existed for the unlocked read and does not now.
                return self::TRANSITION_MALFORMED;
            }

            $current = MessagingOperationStatus::tryFrom((string) $locked->status);

            if ($current === null) {
                return self::TRANSITION_MALFORMED;
            }

            if ($current === $target) {
                // Exact replay — a no-op, recognized only AFTER the first
                // valid transition into that status has actually been applied.
                return self::TRANSITION_DUPLICATE;
            }

            if (! $current->allowsDeliveryTransitionTo($target)) {
                // Regressive or otherwise invalid — the operation can never
                // move backward through a delivery-status callback.
                return self::TRANSITION_REGRESSIVE;
            }

            // Finding 2 — the correlated Report is validated BEFORE the
            // operation moves, deliberately.
            //
            // Returning an outcome from this closure COMMITS the transaction,
            // so discovering a Report integrity failure after updating the
            // operation would commit that update and leave the pair
            // disagreeing — exactly the partial transition §5 forbids. The
            // operation and its customer-visible Report are one transition:
            // either both move or neither does.
            $report = $locked->report_id !== null
                ? $this->integrityCheckedCorrelatedReport($locked)
                : null;

            if ($locked->report_id !== null && $report === null) {
                return self::TRANSITION_REPORT_INTEGRITY;
            }

            DB::table(ManagedMessageDispatcher::TABLE)
                ->where('id', $locked->id)
                ->update([
                    'status' => $target->value,
                    // The callback's own timestamp, never the original send's.
                    'occurred_at' => $event->occurredAt,
                    'updated_at' => Carbon::now(),
                ]);

            if ($report !== null) {
                $this->syncCorrelatedReport($report, $target);
            }

            // Conversations failed-send/retry (item 5) — a delivery FAILURE
            // is the one transition Conversations must also reflect: the
            // bubble that showed Sent becomes Delivery failed, in the same
            // transaction as the operation's own transition.
            if ($target === MessagingOperationStatus::Failed) {
                $this->history->markManagedOutboundDeliveryFailed((int) $locked->id);
            }

            // Phase 2B — the carrier confirmed delivery: the bubble that showed Sent shows Delivered, and phones are told.
            if ($target === MessagingOperationStatus::Delivered) {
                $this->history->markManagedOutboundDelivered((int) $locked->id);
            }

            if ($target === MessagingOperationStatus::Failed || $target === MessagingOperationStatus::Delivered) {
                event(new \App\Events\Conversation\OutboundDeliveryStateChanged((int) $locked->id));
            }

            return self::TRANSITION_APPLIED;
        });

        // Rejection recording and the response happen outside the lock. The
        // transition policy is not duplicated here — every decision above was
        // made by MessagingOperationStatus against the locked row, and this
        // only translates that one decision into an answer.
        return match ($outcome) {
            self::TRANSITION_MALFORMED => $this->refuseDeliveryStatus(
                WebhookRejectionReason::MalformedPayload, $event, $rawBody, 'rejected', 400,
            ),
            self::TRANSITION_DUPLICATE => $this->refuseDeliveryStatus(
                WebhookRejectionReason::Duplicate, $event, $rawBody, 'duplicate', 200,
            ),
            self::TRANSITION_REGRESSIVE => $this->refuseDeliveryStatus(
                WebhookRejectionReason::RegressiveTransition, $event, $rawBody, 'rejected', 200,
            ),
            self::TRANSITION_REPORT_INTEGRITY => $this->refuseDeliveryStatus(
                WebhookRejectionReason::ConflictingMapping, $event, $rawBody, 'rejected', 200,
            ),
            default => response()->json(['status' => 'accepted'], 200),
        };
    }

    /**
     * Record one delivery-status refusal and answer it, outside the lock.
     */
    private function refuseDeliveryStatus(
        WebhookRejectionReason $reason,
        InboundWebhookEvent $event,
        string $rawBody,
        string $status,
        int $code,
    ): JsonResponse {
        $this->rejections->record(
            $reason,
            MessagingProvider::Telnyx,
            $rawBody,
            $event->messagingProfileId,
            $event->destinationNumber,
        );

        return response()->json(['status' => $status], $code);
    }

    /**
     * Finding 2 — the correlated Report must pass the same Business integrity
     * Correction 38 applies at the DLR seam.
     *
     * The database cannot express `operation.business_id == report.business_id`
     * as a constraint, and the current tree is safe only because exactly one
     * application writer sets `report_id`. That is an argument about today's
     * callers, not a guarantee, so the invariant is enforced where the Report
     * is actually mutated.
     */
    private function integrityCheckedCorrelatedReport(object $operation): ?Reports
    {
        $report = Reports::find((int) $operation->report_id);

        if ($report === null) {
            return null;
        }

        $operationBusinessId = $operation->business_id ?? null;
        $reportBusinessId = $report->business_id;

        if ($operationBusinessId === null
            || $reportBusinessId === null
            || (int) $reportBusinessId !== (int) $operationBusinessId) {
            return null;
        }

        // A managed send writes no legacy sending_server_id (§4.5), so a
        // Report correlated to a managed operation must not claim one.
        if ($report->sending_server_id !== null) {
            return null;
        }

        return $report;
    }

    /**
     * ATOMIC, and idempotent by the DATABASE rather than by a prior read.
     *
     * What was here before: an `exists()` check upstream, then an unguarded
     * insert, then the measurement OUTSIDE any transaction. Two concurrent
     * copies of the same webhook both passed the check; one hit the unique
     * index and surfaced a 500. Worse, a crash between the insert and the
     * measurement left an operation row whose measurement could never be
     * written, because every later replay would see that row and take the
     * duplicate branch — the usage was lost permanently.
     *
     * The insert and its measurement are now one transaction, committing
     * together or not at all, and losing the unique key is treated as what
     * it is: a replay another copy already handled.
     *
     * @return bool false when this delivery lost the race, so the caller can
     *              report a duplicate instead of claiming an effect it did
     *              not produce
     */
    private function persistInbound(
        BusinessMessagingIdentity $identity,
        InboundWebhookEvent $event,
        string $destinationNumber,
    ): bool {
        return $this->persistInboundFor((int) $identity->business_id, (int) $identity->id, MessagingTransportMode::Managed, null, $event, $destinationNumber);
    }

    /**
     * The one inbound persistence, shared by managed traffic (an identity) and an
     * agency's own Telnyx channel (no identity; the channel is recorded on the
     * operation instead). Same transaction, same unique-key replay guard, same
     * conversation bridge, opt-out handling and domain event for both.
     */
    private function persistInboundFor(
        int $businessId,
        ?int $identityId,
        MessagingTransportMode $mode,
        ?AgencyProspectingChannel $channel,
        InboundWebhookEvent $event,
        string $destinationNumber,
    ): bool {
        $now = Carbon::now();
        $messageType = $event->mediaUrls === [] ? 'sms' : 'mms';
        $operationId = null;
        $conversationBoxId = null;

        try {
            DB::transaction(function () use ($identityId, $mode, $channel, $event, $businessId, $destinationNumber, $messageType, $now, &$operationId, &$conversationBoxId): void {
                $operationId = DB::table(ManagedMessageDispatcher::TABLE)->insertGetId([
                    'business_id' => $businessId,
                    'business_messaging_identity_id' => $identityId,
                    'transport_mode' => $mode->value,
                    'sender_number' => $channel !== null ? $destinationNumber : null,
                    'agency_prospecting_channel_id' => $channel?->id,
                    'provider' => MessagingProvider::Telnyx->value,
                    'direction' => 'inbound',
                    'message_type' => $messageType,
                    'operation_key' => null,
                    'provider_message_id' => $event->providerMessageId,
                    'status' => MessagingOperationStatus::Delivered->value,
                    'occurred_at' => $event->occurredAt,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $business = Business::query()->find($businessId);

                if ($business instanceof Business && $event->providerMessageId !== null) {
                    $this->walletManager->recordMeasurement(
                        $business,
                        PlatformFeature::MessagingTransport,
                        self::segmentQuantityFor($event->body),
                        'segment',
                        'inbound:' . MessagingProvider::Telnyx->value . ':' . $event->providerMessageId,
                        $mode->value,
                    );
                }

                // Managed inbound → canonical conversation history bridge.
                //
                // Same transaction as the operation row: either both land, or
                // neither does. A webhook redelivery never reaches here a
                // second time — it was already turned away above as a
                // duplicate before persistInbound() was ever called — so this
                // write happens exactly once per real inbound message, same
                // as the operation row and the domain event below.
                if ($business instanceof Business && $event->fromNumber !== null && trim($event->fromNumber) !== '') {
                    $conversationBoxId = $this->bridgeToCanonicalConversation(
                        $business,
                        $destinationNumber,
                        $event->fromNumber,
                        $event->body,
                        $event->mediaUrls,
                        $messageType,
                    );

                    // A STOP-like command withdraws SMS consent for THIS Business
                    // only. Same transaction and same single execution as the
                    // history write above, and before the domain event below
                    // fires, so no automation can text the sender back.
                    $this->optOuts->handle($business, $event->fromNumber, $event->body);
                }
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        // Automations V2-F §9 — the domain fact, emitted only here: after the
        // dual-signal attribution above agreed on ONE identity, and only for
        // the copy of this message that won the unique insert, so a duplicate
        // webhook delivery emits nothing. Keyed by the operation row just
        // written. The sender is carried as a value because this path stores
        // no per-message sender anywhere.
        if ($operationId !== null && $event->fromNumber !== null && trim($event->fromNumber) !== '') {
            event(\App\Events\Conversation\InboundMessageReceived::fromManagedOperation(
                $businessId,
                $event->fromNumber,
                (int) $operationId,
                $conversationBoxId,
            ));
        }

        return true;
    }

    /**
     * The managed inbound → canonical conversation history bridge.
     *
     * Closes the exact gap this class's docblock never claimed to solve: a
     * managed inbound message reached this method, agreed on ONE Business, and
     * the only lasting effect used to be an operational row in
     * `business_messaging_operations` — a table Inbox, BusinessConversationReadModel
     * and `contact.replied_since_enrollment` have never read. This method makes it
     * land in the SAME two tables the legacy path has always written —
     * `chat_boxes` and `chat_box_messages` — in the SAME orientation
     * (`from` = the Business's own number, `to` = the external contact), so a
     * managed reply and a legacy reply from the same person converge on one
     * thread instead of the customer's history depending on which transport
     * happened to carry it.
     *
     * IDENTITY IS THE TWO NUMBERS ALREADY PROVEN, NEVER THE BODY. Both `$to`
     * and the destination number were dual-signal attributed by the caller
     * before this ever runs; the message text plays no part in deciding whose
     * conversation this is.
     *
     * NORMALIZATION. `MessageReceivedTriggerSource::normalizePhone()` — the
     * one scheme `contact.replied_since_enrollment` joins `chat_boxes.to`
     * against — not a second, differently-formatted copy. Writing E.164 here
     * instead would silently make every managed reply invisible to that
     * subject, which is the exact defect this bridge exists to close.
     *
     * ATOMIC WITH THE OPERATION ROW. The caller runs this inside the same
     * transaction as the `business_messaging_operations` insert, so a webhook
     * that ends up with an operation row also ends up with its conversation
     * row, and one that fails leaves neither — never a billed operation with
     * silently missing history.
     *
     * @param  list<string>  $mediaUrls
     */
    private function bridgeToCanonicalConversation(
        Business $business,
        string $businessNumber,
        string $contactNumber,
        ?string $body,
        array $mediaUrls,
        string $messageType,
    ): ?int {
        // The conversation identity and the inbound write now live in the one
        // canonical writer, which managed OUTBOUND history shares — so a reply
        // and the message it answers can never key two different threads.
        return $this->history->recordManagedInbound($business, $businessNumber, $contactNumber, $body, $mediaUrls, $messageType);
    }

    /**
     * The real segment count, from the repository's OWN counting authority.
     *
     * This used to be the literal `'1'`, so a long inbound message was
     * measured as one segment however many it actually occupied — the meter
     * under-reported exactly the traffic that costs most. `SMSCounter` is
     * what the rest of this codebase counts with; a second algorithm here
     * would be guaranteed to disagree with it eventually.
     */
    private static function segmentQuantityFor(?string $body): string
    {
        if ($body === null || $body === '') {
            return '1';
        }

        return (string) max(1, (int) (new SMSCounter())->count($body)->messages);
    }

    /**
     * Slice 3 §4.9 / audit P7 — the operation row and the customer-visible
     * Report are two representations of one fact, so a delivery callback
     * moves both.
     *
     * The correlation is the operation's own `report_id` foreign key, added
     * to this slice's still-unmerged migration. The alternative — matching
     * on (Business, phone number, roughly when) — is ambiguous the moment a
     * Business messages the same recipient twice, and guessing which of two
     * sends a callback belongs to is not something a billing record should
     * ever do.
     */
    private function syncCorrelatedReport(Reports $report, MessagingOperationStatus $target): void
    {
        $status = match ($target) {
            MessagingOperationStatus::Delivered => 'Delivered',
            MessagingOperationStatus::Failed => 'Failed',
            default => null,
        };

        if ($status === null) {
            return;
        }

        // Keyed by the Report this caller already resolved AND integrity
        // checked, never by a primary key taken straight off the operation
        // row: whereKey($operation->report_id) would mutate whatever sits at
        // that id, which is the whole point of the check upstream.
        Reports::query()
            ->whereKey($report->getKey())
            ->update([
                'status' => $status,
                'customer_status' => $status,
                'updated_at' => Carbon::now(),
            ]);
    }

    /**
     * A delivery-status payload that also carries Profile/number evidence is
     * cross-checked against the stored operation's own identity; evidence
     * resolving to a different Business is a conflict.
     */
    private function deliveryEvidenceAgrees(InboundWebhookEvent $event, object $operation): bool
    {
        $storedIdentityId = $operation->business_messaging_identity_id !== null
            ? (int) $operation->business_messaging_identity_id
            : null;

        if ($storedIdentityId === null) {
            return true;
        }

        foreach ([
            $this->resolver->resolveByMessagingProfileId($event->messagingProfileId),
            $this->resolver->resolveByPhoneNumber($event->destinationNumber),
        ] as $resolved) {
            if ($resolved instanceof BusinessMessagingIdentity && (int) $resolved->id !== $storedIdentityId) {
                return false;
            }
        }

        return true;
    }

    private static function normalizedDeliveryStatus(?string $deliveryStatus): string
    {
        return strtolower(trim((string) $deliveryStatus));
    }

    /**
     * Record an uncertain delivery outcome WITHOUT moving the operation: it stays `accepted` (so a later
     * delivered/failed callback can still settle it), and a delivered/failed row is never touched. Nothing
     * here resends, and nothing here reads or writes sender readiness.
     */
    private function recordUnconfirmedDelivery(object $operation, InboundWebhookEvent $event, string $rawBody): JsonResponse
    {
        $outcome = DB::transaction(function () use ($operation): string {
            $locked = DB::table(ManagedMessageDispatcher::TABLE)->where('id', $operation->id)->lockForUpdate()->first();

            if ($locked === null) {
                return self::TRANSITION_MALFORMED;
            }

            if ((string) $locked->status !== MessagingOperationStatus::Accepted->value) {
                // Delivered/failed/rejected is already settled: an uncertain report cannot regress it.
                return self::TRANSITION_REGRESSIVE;
            }

            if ($locked->delivery_unconfirmed_at !== null) {
                return self::TRANSITION_DUPLICATE;
            }

            DB::table(ManagedMessageDispatcher::TABLE)->where('id', $locked->id)->update([
                'delivery_unconfirmed_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);

            return self::TRANSITION_APPLIED;
        });

        return match ($outcome) {
            self::TRANSITION_MALFORMED => $this->refuseDeliveryStatus(WebhookRejectionReason::MalformedPayload, $event, $rawBody, 'rejected', 400),
            self::TRANSITION_DUPLICATE => $this->refuseDeliveryStatus(WebhookRejectionReason::Duplicate, $event, $rawBody, 'duplicate', 200),
            self::TRANSITION_REGRESSIVE => $this->refuseDeliveryStatus(WebhookRejectionReason::RegressiveTransition, $event, $rawBody, 'rejected', 200),
            default => response()->json(['status' => 'accepted'], 200),
        };
    }

    private static function targetStatus(?string $deliveryStatus): ?MessagingOperationStatus
    {
        if ($deliveryStatus === null) {
            return null;
        }

        return match (strtolower(trim($deliveryStatus))) {
            'delivered' => MessagingOperationStatus::Delivered,
            'failed', 'delivery_failed', 'sending_failed', 'undelivered' => MessagingOperationStatus::Failed,
            'sent', 'accepted' => MessagingOperationStatus::Accepted,
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function headers(Request $request): array
    {
        $headers = [];

        foreach ($request->headers->all() as $key => $value) {
            $headers[$key] = is_array($value) ? ($value[0] ?? null) : $value;
        }

        return $headers;
    }
}
