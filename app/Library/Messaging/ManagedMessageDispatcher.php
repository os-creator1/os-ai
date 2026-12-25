<?php

namespace App\Library\Messaging;

use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Messaging\MessageDispatchStatus;
use App\Enums\Messaging\MessagingOperationStatus;
use App\Enums\Messaging\MessagingProvider;
use App\Enums\Messaging\MessagingTransportMode;
use App\Enums\Messaging\ProviderErrorCategory;
use App\Library\Messaging\Contracts\MessagingProviderAdapter;
use App\Library\Messaging\DTO\OutboundMessageRequest;
use App\Library\Messaging\DTO\OutboundMessageResult;
use App\Library\Messaging\Exceptions\MessagingCampaignAssignmentNotConfirmedException;
use App\Library\Messaging\Exceptions\MessagingIdentityConflictException;
use App\Library\Messaging\Exceptions\MessagingProviderNotConfiguredException;
use App\Library\Usage\UsageWalletManager;
use App\Models\Business;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Slice 3 §4.5 — the single outbound orchestration point for managed
 * messaging.
 *
 * Isolation is structural, not advisory: the identity and the number are
 * always re-resolved from the tenancy-verified Business model, so no caller
 * can supply an identity or number id and no request input can reach that
 * decision (T-MSG-11, T-MSG-12).
 *
 * Ordering, exactly as §4.5 step 6 requires: the operation row and the usage
 * measurement are both written BEFORE the adapter call, and both are
 * idempotent on the same operationKey. The provider call is made outside any
 * open transaction (§4.9).
 *
 * business_messaging_operations is accessed through the query builder rather
 * than an Eloquent model because §4.11's allowlist defines no model path for
 * that table, while naming this class as one of its two permitted writers.
 *
 * No RFC-005 reserve()/commit()/release() call is made for managed telecom
 * transport in Slice 3, and no retail rate is ever activated.
 */
class ManagedMessageDispatcher
{
    public const TABLE = 'business_messaging_operations';

    public function __construct(
        private readonly BusinessMessagingIdentityResolver $resolver,
        private readonly UsageWalletManager $walletManager,
        private readonly ManagedTransportBilling $billing,
    ) {
    }

    /**
     * @param list<string> $mediaUrls
     *
     * @return OutboundMessageResult never Accepted unless the provider itself
     *                               confirmed acceptance
     *
     * @throws MessagingIdentityConflictException when the Business has no
     *                                            single active identity, no
     *                                            single active primary
     *                                            number, or an unusable
     *                                            destination — in every case
     *                                            with zero provider calls
     * @throws MessagingCampaignAssignmentNotConfirmedException when the
     *                                            resolved primary number is
     *                                            local and its own carrier-side
     *                                            campaign assignment is not yet
     *                                            Confirmed — likewise zero
     *                                            provider calls, zero
     *                                            operation row, zero usage
     *                                            measurement
     */
    public function dispatch(
        Business $business,
        string $toNumber,
        string $body,
        string $operationKey,
        array $mediaUrls = [],
        string $quantity = '1',
        ?\App\Library\Messaging\DTO\LocationSendContext $location = null,
        ?\App\Models\BusinessMessagingNumber $selectedNumber = null,
    ): OutboundMessageResult {
        \App\Library\NicheBlueprint\Safety\BlueprintSafetyGuard::check('sms_send');

        if (\App\Library\PlatformOwner\ServiceSwitches::blocked((int) $business->workspace_id, \App\Library\PlatformOwner\ServiceSwitches::SMS)) {
            throw new MessagingProviderNotConfiguredException('SMS is switched off for this account.');
        }

        // §4.4 — the platform kill switch, enforced HERE and not only inside
        // TelnyxMessagingAdapter's constructor.
        //
        // Relying on the adapter alone made the switch depend on which
        // adapter happened to be bound: the real one refuses to construct,
        // but any adapter that does not self-check — the deterministic fake
        // the suite binds, or any future one — sails straight past it. A
        // platform-wide switch that only works for one implementation is not
        // a switch. Checking first also means a disabled platform writes no
        // operation row and no measurement row at all, rather than recording
        // an attempt it never intended to make.
        if (! (bool) config('messaging.managed_messaging_enabled')) {
            throw new MessagingProviderNotConfiguredException(
                'Managed messaging is disabled by [messaging.managed_messaging_enabled].',
            );
        }

        // §4.9 — a confirmed acceptance is never re-sent to the provider
        // under the same operation key; the recorded result is returned.
        //
        // SCOPED BY BUSINESS, matching the table's unique index column for
        // column. The key is caller-chosen — a campaign id and recipient, or
        // a client token — so two Businesses can legitimately produce the
        // same string. Looking it up globally meant the second Business's
        // send resolved to the FIRST Business's row and was handed its
        // provider message id: one tenant reading another's send, and its
        // own send silently never happening.
        $existing = DB::table(self::TABLE)
            ->where('business_id', (int) $business->id)
            ->where('operation_key', $operationKey)
            ->first();

        if ($existing !== null) {
            // Verified after retrieval as well as in the WHERE clause: a row
            // returned to this caller must provably be this Business's.
            if ((int) $existing->business_id !== (int) $business->id) {
                throw new MessagingIdentityConflictException(
                    'A recorded operation was resolved for the wrong Business; refusing to return it.',
                );
            }

            return self::resultFromRecordedOperation($existing);
        }

        $identity = $this->resolver->resolveForBusiness($business);

        if ($identity === null) {
            throw new MessagingIdentityConflictException(sprintf(
                'Business [%d] has no single active managed messaging identity.',
                (int) $business->id,
            ));
        }

        // Fails closed on zero or several active primary numbers — there is
        // deliberately no "first number" fallback.
        //
        // A caller that has been told WHICH of the identity's numbers to speak from (the
        // Platform Owner's staff-alert sender) passes it; it must belong to this very identity
        // and be active, or the send is refused — never swapped for the primary.
        if ($selectedNumber !== null) {
            if ((int) $selectedNumber->business_messaging_identity_id !== (int) $identity->id
                || $selectedNumber->status !== \App\Enums\Messaging\BusinessMessagingNumberStatus::Active) {
                throw new MessagingIdentityConflictException(sprintf(
                    'Number [%d] is not an active number of messaging identity [%d].',
                    (int) $selectedNumber->id,
                    (int) $identity->id,
                ));
            }

            $number = $selectedNumber;
        } else {
            $number = $this->resolver->resolvePrimaryNumber($identity);
        }

        // A caller that must speak for a Location (Automations) passes it, and the
        // number must be provably that Location's — checked BEFORE any operation row,
        // measurement or provider call, exactly like every other pre-flight refusal.
        // A caller that passes none is unchanged.
        if ($location !== null && ! $this->resolver->numberServes($number, $business, $location)) {
            throw new MessagingIdentityConflictException(sprintf(
                'Number [%d] cannot be shown to belong to the Location this message is for.',
                (int) $number->id,
            ));
        }

        // Review correction — the SAME fail-closed check
        // TextMessagingController::situation()'s own Ready gate applies,
        // enforced here too so a number can never send merely because a
        // screen happened to render "Ready" (or because it never
        // re-checked at all): a local number's carrier-side enablement is
        // Requested, not Confirmed, until checkCampaignAssignmentStatus()
        // actually polls Telnyx and finds it complete. Zero provider
        // calls, zero operation row, zero usage measurement — exactly
        // like every other pre-flight refusal above.
        if (! $number->isCampaignAssignmentConfirmedOrNotRequired()) {
            throw new MessagingCampaignAssignmentNotConfirmedException(sprintf(
                'Number [%d] is not yet confirmed enabled for messaging by the carrier (campaign_assignment_status: %s).',
                (int) $number->id,
                $number->campaign_assignment_status ?? 'null',
            ));
        }

        $normalizedTo = E164Normalizer::normalize($toNumber);

        if ($normalizedTo === null) {
            throw new MessagingIdentityConflictException(
                'A managed message destination must be an explicit, valid international number.',
            );
        }

        $messageType = $mediaUrls === [] ? 'sms' : 'mms';

        // Canonical per-segment billing (ManagedTransportBilling). A refusal
        // is thrown HERE, before the operation row and before any provider
        // contact, exactly like every other pre-flight refusal above. A no-op
        // while the messaging_transport meter is unmetered/unpriced.
        $reservationId = $this->billing->reserve($business, $operationKey, $quantity, $messageType, (string) $number->number_type?->value);

        try {
            $operationId = $this->recordAttempt($business, (int) $identity->id, $operationKey, $messageType);
        } catch (\Throwable $e) {
            $this->billing->release($reservationId);

            throw $e;
        }

        // The RFC-005-owned measurement, before the provider call and
        // idempotent on the same key. Quantity only — never a price.
        $this->walletManager->recordMeasurement(
            $business,
            PlatformFeature::MessagingTransport,
            $quantity,
            'segment',
            $operationKey,
            MessagingTransportMode::Managed->value,
        );

        try {
            $adapter = app(MessagingProviderAdapter::class);
        } catch (MessagingProviderNotConfiguredException) {
            // §4.4 — the kill switch is off, or credentials are absent. A
            // clearly reported failure, never a false "sent".
            $this->billing->release($reservationId);
            $this->finalize($operationId, MessagingOperationStatus::Rejected, null, ProviderErrorCategory::Configuration);

            return OutboundMessageResult::rejected(ProviderErrorCategory::Configuration);
        }

        try {
            $result = $adapter->send(new OutboundMessageRequest(
                businessMessagingIdentityId: (int) $identity->id,
                businessMessagingNumberId: (int) $number->id,
                messagingProfileId: (string) $identity->messaging_profile_id,
                fromNumber: (string) $number->phone_number,
                toNumber: $normalizedTo,
                body: $body,
                mediaUrls: $mediaUrls,
                operationKey: $operationKey,
            ));
        } catch (\Throwable $e) {
            // The provider outcome is unknown: do not keep the customer's
            // money held. A later delivery callback / replay settles truth.
            $this->billing->release($reservationId);

            throw $e;
        }

        // Charged only on the provider's own confirmed acceptance.
        if ($result->accepted) {
            $this->billing->commit($reservationId, $quantity);
        } else {
            $this->billing->release($reservationId);
        }

        // Only the provider's own confirmed acceptance counts as success.
        $this->finalize(
            $operationId,
            $result->accepted ? MessagingOperationStatus::Accepted : MessagingOperationStatus::Rejected,
            $result->providerMessageId,
            $result->errorCategory,
        );

        return $result;
    }

    private function recordAttempt(
        Business $business,
        int $identityId,
        string $operationKey,
        string $messageType,
    ): int {
        // A short, separate transaction that commits before the adapter call
        // — no provider request is ever made inside an open transaction.
        return DB::transaction(function () use ($business, $identityId, $operationKey, $messageType): int {
            $now = Carbon::now();

            return (int) DB::table(self::TABLE)->insertGetId([
                'business_id' => (int) $business->id,
                'business_messaging_identity_id' => $identityId,
                'transport_mode' => MessagingTransportMode::Managed->value,
                'provider' => MessagingProvider::Telnyx->value,
                'direction' => 'outbound',
                'message_type' => $messageType,
                'operation_key' => $operationKey,
                'status' => MessagingOperationStatus::Attempted->value,
                'occurred_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    private function finalize(
        int $operationId,
        MessagingOperationStatus $status,
        ?string $providerMessageId,
        ?ProviderErrorCategory $errorCategory,
    ): void {
        DB::table(self::TABLE)->where('id', $operationId)->update([
            'status' => $status->value,
            'provider_message_id' => $providerMessageId,
            'error_category' => $errorCategory?->value,
            'updated_at' => Carbon::now(),
        ]);
    }

    private static function resultFromRecordedOperation(object $operation): OutboundMessageResult
    {
        $status = MessagingOperationStatus::tryFrom((string) $operation->status);
        $accepted = in_array($status, [
            MessagingOperationStatus::Accepted,
            MessagingOperationStatus::Delivered,
        ], true);

        $errorCategory = $operation->error_category !== null
            ? ProviderErrorCategory::tryFrom((string) $operation->error_category)
            : null;

        return new OutboundMessageResult(
            accepted: $accepted,
            providerMessageId: $operation->provider_message_id !== null ? (string) $operation->provider_message_id : null,
            status: $accepted ? MessageDispatchStatus::Accepted : MessageDispatchStatus::Rejected,
            errorCategory: $accepted ? null : ($errorCategory ?? ProviderErrorCategory::Unknown),
        );
    }
}
