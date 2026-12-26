<?php

namespace App\Library\Messaging;

use App\Enums\Entitlement\PlatformFeature;
use App\Enums\Messaging\MessagingTransportMode;
use App\Library\Messaging\DTO\OutboundMessageResult;
use App\Library\Messaging\Exceptions\MessagingIdentityConflictException;
use App\Library\Usage\UsageWalletManager;
use App\Models\Business;
use App\Models\Campaigns;
use App\Models\CustomerBasedSendingServer;
use App\Models\Reports;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Slice 3 §4.5 — the narrow pre-dispatch seam the two production
 * convergence points share.
 *
 * Both legacy entry points (EloquentCampaignRepository::quickSend() and
 * Campaigns::sendSMS(), the point campaignBuilder()'s async chain converges
 * on) ask this one question before touching a provider: does this Business
 * have managed messaging, and if so, has the managed path already handled
 * the send?
 *
 * It returns null when the send is NOT managed, so the caller falls through
 * to its existing legacy/BYO behaviour completely unchanged — Slice 3 adds a
 * branch in front of the legacy path, it does not rewrite it.
 *
 * A Business whose managed identity exists but cannot be used (no single
 * active primary number, an unusable destination) fails closed here with
 * zero provider calls, rather than silently falling back to the legacy
 * provider — falling back would defeat the isolation this slice exists to
 * establish.
 */
class ManagedDispatchDelegate
{
    /**
     * §4.8's unit for telecom transport, shared by the managed and BYO
     * measurement paths so the two are directly comparable in one table.
     */
    public const MEASUREMENT_UNIT = 'segment';

    /**
     * The ONLY message types managed messaging may carry.
     *
     * This gate lives here, in the delegate itself, rather than only at the
     * call sites — because it was only at the call sites that it went wrong.
     * `Campaigns::sendSMS()` runs the delegation BEFORE its own `sms_type`
     * switch, so a managed Business's VOICE campaign was being handed to the
     * SMS adapter, sent as a text message, and recorded and measured as
     * messaging transport. The customer ordered a phone call and got an SMS.
     *
     * Defence in depth is the point: the call sites are ordered correctly
     * now, and this list also refuses anything that reaches the delegate
     * with an unsupported or unknown type. Voice belongs to the legacy voice
     * path and stays there; an unrecognised type falls through to legacy
     * unchanged rather than being guessed at.
     *
     * @var list<string>
     */
    public const SUPPORTED_MESSAGE_TYPES = ['plain', 'unicode', 'mms'];

    /**
     * Whether managed messaging is allowed to carry this message type at
     * all. Anything not explicitly listed — voice above all — is refused.
     */
    public static function supportsMessageType(?string $smsType): bool
    {
        return $smsType !== null && in_array($smsType, self::SUPPORTED_MESSAGE_TYPES, true);
    }

    private static function workspaceIdOf(int $businessId): ?int
    {
        $id = Business::query()->whereKey($businessId)->value('workspace_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @param list<string> $mediaUrls
     * @param string|null  $historySource who asked for the send, recorded on its
     *                                    conversation history row
     *                                    (ConversationHistoryWriter::SOURCE_*)
     * @param string|null  $sendUid       Conversations failed-send/retry (item 2)
     *                                    — the stable identity of ONE customer-visible
     *                                    bubble, passed through unchanged to
     *                                    ConversationHistoryWriter so a retry's
     *                                    acceptance updates that SAME bubble instead
     *                                    of creating a second one. Null for every
     *                                    caller that does not offer a customer
     *                                    Retry (unchanged behaviour).
     *
     * @param bool $requireManaged Correction round 6, item 3 — a historical
     *                             PR-301 retry bubble is PERMANENTLY a
     *                             managed-transport message: once true, a
     *                             failure to resolve the identity HERE
     *                             (even though an earlier controller-level
     *                             check saw one moments ago — the exact
     *                             race this closes) fails closed with
     *                             MessagingIdentityConflictException
     *                             instead of returning null, so the caller
     *                             can never fall through to a legacy/BYO
     *                             provider for this send. Every other
     *                             caller (a first reply, a genuinely
     *                             non-managed Business's quick send, an
     *                             automation, a campaign) leaves this
     *                             false and keeps today's fall-through
     *                             behaviour exactly as it is.
     *
     * @return OutboundMessageResult|null null when this Business has no
     *                                    managed identity and the caller
     *                                    should proceed with its legacy path
     *                                    ($requireManaged false only)
     */
    public static function attempt(
        ?int $businessId,
        ?string $toNumber,
        ?string $body,
        ?string $operationKey = null,
        array $mediaUrls = [],
        string $quantity = '1',
        ?string $smsType = null,
        ?string $historySource = null,
        ?string $sendUid = null,
        ?int $conversationBoxId = null,
        bool $requireManaged = false,
        ?\App\Library\Messaging\DTO\LocationSendContext $location = null,
    ): ?OutboundMessageResult {
        if ($businessId === null || $toNumber === null || $toNumber === '') {
            return null;
        }

        // The platform owner's per-account switch. Refusing here, before the
        // managed/legacy decision, stops every transport: managed, the
        // agency's own sender and legacy gateways alike.
        $service = $smsType === 'voice' ? \App\Library\PlatformOwner\ServiceSwitches::CALLING : \App\Library\PlatformOwner\ServiceSwitches::SMS;

        if (\App\Library\PlatformOwner\ServiceSwitches::blocked(self::workspaceIdOf($businessId), $service)) {
            return OutboundMessageResult::rejected(\App\Enums\Messaging\ProviderErrorCategory::Restricted);
        }

        // Voice, and anything else managed messaging does not carry, falls
        // straight through to the legacy path. See SUPPORTED_MESSAGE_TYPES.
        if (! self::supportsMessageType($smsType)) {
            return null;
        }

        $business = Business::query()->find($businessId);

        if (! $business instanceof Business) {
            return null;
        }

        // The agency's explicitly chosen own-Telnyx sender is the transport when
        // one is selected — through this same seam, so Conversations, Outreach,
        // Automations and campaigns all reach it with no separate engine. Chosen
        // and unusable means refused (ByoSenderNotReadyException), never a quiet
        // switch to the platform-paid managed path or a legacy gateway.
        // A retry of an existing bubble keeps the transport its conversation started on
        // (found from the conversation's own number), not whatever is the default now.
        $byoChannel = $conversationBoxId !== null
            ? \App\Library\AgencyOutreach\AgencyByoSender::channelForConversation($business, $conversationBoxId)
            : \App\Library\AgencyOutreach\AgencyByoSender::selectedChannel($business);

        if ($byoChannel !== null) {
            if ($operationKey === null || $operationKey === '') {
                throw new MessagingIdentityConflictException(sprintf(
                    'Dispatch for Business [%d] requires a durable operation key; refusing to invent one.',
                    $businessId,
                ));
            }

            $byoResult = app(ByoMessageDispatcher::class)->dispatch(
                $business,
                $byoChannel,
                $toNumber,
                (string) $body,
                $operationKey,
                $mediaUrls,
                $quantity,
            );

            if ($byoResult->accepted) {
                self::recordConversationHistory($business, $toNumber, $body, $mediaUrls, $smsType, $operationKey, $historySource, $sendUid, $conversationBoxId);
            }

            return $byoResult;
        }

        // Resolved from the Business alone — never from caller input.
        $identity = app(BusinessMessagingIdentityResolver::class)->resolveForBusiness($business);

        if ($identity === null) {
            // Correction round 6, item 3 — THE lowest seam where the
            // managed-vs-legacy decision is actually made. An earlier
            // controller-level isManaged() precheck is not enough on its
            // own: the identity can be archived/deactivated in the gap
            // between that check and this one, in the SAME request. For a
            // caller that has said this send MUST be managed, that gap
            // must never silently resolve to "fall through to legacy" —
            // it fails closed instead, exactly like the narrower
            // already-established case below (a missing operation key).
            if ($requireManaged) {
                throw new MessagingIdentityConflictException(sprintf(
                    'Managed-only dispatch for Business [%d] found no resolvable identity; refusing to fall through to legacy transport.',
                    $businessId,
                ));
            }

            return null;
        }

        // FAIL CLOSED on a missing durable key, rather than inventing one.
        //
        // This used to read `$operationKey ?? ('managed:' . $businessId .
        // ':' . Str::uuid())`. A random per-call key is not idempotency, it
        // is the appearance of idempotency: on the queued campaign path,
        // where SendMessage really is retried, every retry minted a new key
        // and so produced another provider call, another operation row,
        // another measurement and another Reports row. The suppression test
        // never caught it because it called the dispatcher directly with a
        // fixed key.
        //
        // A caller that cannot name the durable identity of its own send
        // does not get to send through managed transport. Refusing is
        // recoverable; silently double-charging a customer is not.
        if ($operationKey === null || $operationKey === '') {
            throw new MessagingIdentityConflictException(sprintf(
                'Managed dispatch for Business [%d] requires a durable operation key; refusing to invent one.',
                $businessId,
            ));
        }

        $result = app(ManagedMessageDispatcher::class)->dispatch(
            $business,
            $toNumber,
            (string) $body,
            $operationKey,
            $mediaUrls,
            $quantity,
            $location,
        );

        if ($result->accepted) {
            self::recordConversationHistory($business, $toNumber, $body, $mediaUrls, $smsType, $operationKey, $historySource, $sendUid, $conversationBoxId);
        }

        return $result;
    }

    /**
     * Conversations is the canonical history of what happened with a person, so
     * a managed send the provider accepted must also exist there — with its
     * final text — or it would show once, optimistically, and be gone on reopen.
     *
     * Every managed send crosses attempt(), so this is the one place that
     * happens, for every caller: a reply from Conversations, an Outreach quick
     * send, an automation, a campaign.
     *
     * THE SEND HAS ALREADY HAPPENED. A failure to record history must never
     * turn an accepted send into a reported failure — that would invite the
     * caller to send it again. So it is caught and logged (Business, operation,
     * exception class; never the number or the text), and the accepted result
     * is returned unchanged. It reconciles by itself: the same logical send
     * replayed (a retried job, a repeated request with the same key) gets the
     * recorded result from the dispatcher WITHOUT a second provider call, comes
     * back through here, and the writer records it exactly once.
     *
     * A replay of a send whose history already exists writes nothing: the
     * writer finds the row by the send's own operation id.
     *
     * $conversationBoxId (correction round 6, item 2) is the ORIGINAL
     * logical bubble's own ChatBox id, passed through unchanged for a
     * tracked retry so the writer updates THAT conversation, never one
     * re-derived from the Business's CURRENT primary managed number. Null
     * for every caller that is not retrying an already-tracked bubble
     * (unchanged behaviour).
     *
     * @param list<string> $mediaUrls
     */
    private static function recordConversationHistory(
        Business $business,
        string $toNumber,
        ?string $body,
        array $mediaUrls,
        ?string $smsType,
        string $operationKey,
        ?string $historySource,
        ?string $sendUid,
        ?int $conversationBoxId,
    ): void {
        try {
            app(\App\Library\Conversations\ConversationHistoryWriter::class)->recordManagedOutbound(
                $business,
                $toNumber,
                $body,
                $mediaUrls,
                $smsType,
                $operationKey,
                $historySource,
                $sendUid,
                $conversationBoxId,
            );
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::error('conversation_history.managed_outbound_not_recorded', [
                'business_id' => (int) $business->id,
                'operation_key_hash' => hash('sha256', $operationKey),
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * §4.5 step 9 — "the calling flow's existing conversation/message
     * persistence proceeds using the confirmed providerMessageId".
     *
     * `Campaigns::send()` hands whatever `sendSMS()` returns straight to
     * `track_message()`, which reads `->id`, `->status`, `->sms_count` and
     * `->cost` AND ALSO indexes it as an array (`$response['status']`,
     * `$response['cost']`, Campaigns.php:741-743). The legacy provider path
     * satisfies both because it returns a `Reports` Eloquent model, which is
     * ArrayAccess. A plain stdClass is not, so returning one threw
     * "Cannot use object of type stdClass as array" — and because the sync
     * queue runs `SendMessage` inside `Batch::add()`'s own bookkeeping
     * transaction, that throw rolled back the batch transaction and took the
     * operation and measurement rows with it. The rows were never the
     * problem; the return shape was.
     *
     * So a managed send returns the same kind of value a legacy send does.
     * The tracking log, the delivered/failed counters and the sms_unit
     * accounting all keep working, unchanged, on managed traffic.
     *
     * `sending_server_id` is deliberately null: managed transport has no
     * legacy SendingServer, the column is nullable, and inventing one would
     * be a lie about which server carried the message.
     */
    public static function recordLegacyReport(
        Campaigns $campaign,
        array $preparedData,
        OutboundMessageResult $result,
        ?string $operationKey = null,
    ): Reports {
        // ACCEPTANCE IS NOT DELIVERY (audit P7).
        //
        // This used to write 'Delivered' the moment the provider ACCEPTED
        // the message. Three things went wrong at once: the customer was
        // shown a delivery that had not happened; `track_message()` reads
        // this exact string and debited legacy SMS credit for it, so managed
        // transport consumed legacy balance merely because a provider said
        // "queued"; and a later FAILED delivery callback updated only the
        // operation row, leaving the Report permanently claiming Delivered.
        //
        // 'Sent' is the honest state, and it deliberately does not contain
        // the substring 'Delivered' — which is what every legacy consumer,
        // the sms_unit debit included, tests for. The Report becomes
        // Delivered or Failed only when a real delivery callback says so,
        // through syncCorrelatedReport().
        $status = $result->accepted ? 'Sent' : 'Failed';

        $attributes = [
            'user_id' => $campaign->user_id,
            'business_id' => $campaign->business_id,
            'to' => str_replace(['(', ')', '+', '-', ' '], '', (string) ($preparedData['phone'] ?? '')),
            'message' => $preparedData['message'] ?? null,
            'sms_type' => $preparedData['sms_type'] ?? $campaign->sms_type,
            'status' => $status,
            'customer_status' => $status,
            'direction' => Reports::DIRECTION_OUTGOING,
            'cost' => $preparedData['cost'] ?? 0,
            'sms_count' => $preparedData['sms_count'] ?? 1,
            'sending_server_id' => null,
        ];

        if (isset($preparedData['sender_id'])) {
            $attributes['from'] = $preparedData['sender_id'];
        }

        if (isset($preparedData['campaign_id'])) {
            $attributes['campaign_id'] = $preparedData['campaign_id'];
        }

        if (isset($preparedData['media_url'])) {
            $attributes['media_url'] = $preparedData['media_url'];
        }

        // The managed operation this report belongs to, by its own identity:
        // (Business, operation key) is unique on the operations table.
        $operationId = $operationKey !== null && $campaign->business_id !== null
            ? DB::table(ManagedMessageDispatcher::TABLE)
                ->where('business_id', (int) $campaign->business_id)
                ->where('operation_key', $operationKey)
                ->value('id')
            : null;

        // ONE MANAGED OPERATION CAN BE TRACKED BY MORE THAN ONE CAMPAIGN JOB.
        //
        // Two contacts of the campaign on the same number share one operation
        // key, and a redelivered job reaches it again. The dispatcher returns
        // the recorded result with no second provider call, but each tracked
        // job still needs its OWN report: `track_message()` stores the report id
        // as `tracking_logs.message_id`, which is unique, and campaign
        // per-recipient accounting depends on it. So the report is written here
        // exactly as it always was — and stamped with its operation, so the
        // Conversations timeline can prove, by that identity, that the
        // conversation message already stands for every report of the send.
        if ($operationId !== null) {
            $attributes['business_messaging_operation_id'] = (int) $operationId;
        }

        $report = Reports::create($attributes);

        // The durable correlation. Without it a delivery callback has no way
        // to find the customer-visible record except by guessing from
        // (Business, phone, roughly when) — ambiguous the moment a Business
        // messages the same recipient twice.
        if ($operationId !== null) {
            DB::table(ManagedMessageDispatcher::TABLE)
                ->where('id', (int) $operationId)
                ->whereNull('report_id')
                ->update(['report_id' => (int) $report->id, 'updated_at' => Carbon::now()]);
        }

        return $report;
    }

    /**
     * True when this Business sends through managed messaging, without
     * dispatching anything — for callers that only need to branch.
     */
    public static function isManaged(?int $businessId): bool
    {
        if ($businessId === null) {
            return false;
        }

        $business = Business::query()->find($businessId);

        if (! $business instanceof Business) {
            return false;
        }

        // An agency that chose its own Telnyx account is on the tracked dispatch
        // seam just like a managed Business: Conversations must route its sends
        // through attempt(), which either sends via that account or refuses.
        if (\App\Library\AgencyOutreach\AgencyByoSender::selectedChannel($business) !== null) {
            return true;
        }

        return app(BusinessMessagingIdentityResolver::class)->resolveForBusiness($business) !== null;
    }

    /**
     * Slice 3 §4.7/§4.8 — T-MSG-35, T-BYO-1, T-BYO-2.
     *
     * "BYO transport gets zero platform transport rate or wallet debit;
     * §4.8's recordMeasurement() call with transport_marker: 'byo' is how a
     * BYO send is still measured."
     *
     * WHERE THIS IS CALLED, AND WHY THERE.
     *
     * The authoritative successful-dispatch boundary is the point where the
     * legacy provider layer has returned a persisted `Reports` row whose
     * status says Delivered. Before that point the send may still fail;
     * after it, the transport genuinely happened. Both of Slice 3's two
     * contracted convergence points reach it, so this is called from both
     * and from nowhere else.
     *
     * WHAT MAKES A SEND "BYO", AUTHORITATIVELY.
     *
     * Not the request. Not `$input['business_id']`, not `$input['user_id']`,
     * neither of which is trustworthy (see the implementation document's
     * §7(g)). The Business is resolved from persisted state only: the
     * `customer_based_sending_servers` row that assigns the SendingServer
     * this send actually used to a Business. A gateway with no such
     * assignment is an admin/legacy shared server, not a customer's own BYO
     * connection, and is deliberately not measured here.
     *
     * WHY IT IS SAFE TO RUN ON EVERY LEGACY SEND.
     *
     * A managed Business never reaches the legacy switch at all — `attempt()`
     * intercepts it upstream. The managed-identity check below is therefore
     * belt-and-braces, and exists so that a future path which somehow sent a
     * managed Business's traffic through a legacy gateway would be refused a
     * `byo` marker rather than silently mislabelled.
     *
     * IDEMPOTENCY. The key is derived from the `Reports` row's own uid — the
     * authoritative persisted identity of this one dispatch, minted once by
     * `HasUid`. Re-processing the same dispatch record cannot produce a
     * second measurement, because `recordOnce()` is idempotent on the key
     * and the key is a pure function of the row. It is deliberately not
     * random per call, which would defeat the whole mechanism.
     *
     * WHAT THIS DOES NOT DO. No reservation. No wallet debit. No spending-cap
     * consumption. No rate, no activation, no ledger entry. No
     * `business_messaging_operations` row — a BYO send is not a managed
     * operation and must never masquerade as one. And nothing about the
     * provider's credentials is carried into the measurement: the row holds
     * a business id, a feature key, a quantity, a unit and a marker.
     *
     * @param object|string|null $dispatchResult whatever the legacy provider
     *                                           layer returned — a `Reports`
     *                                           model on success, or an error
     *                                           string
     */
    public static function recordByoMeasurement(
        ?int $sendingServerId,
        mixed $dispatchResult,
        string $quantity = '1',
    ): bool {
        if ($sendingServerId === null || ! is_object($dispatchResult)) {
            return false;
        }

        // A failed send is never recorded as transport that happened.
        $status = $dispatchResult->status ?? null;

        if (! is_string($status) || substr_count($status, 'Delivered') !== 1) {
            return false;
        }

        $sendIdentity = $dispatchResult->uid ?? null;

        if (! is_string($sendIdentity) || $sendIdentity === '') {
            return false;
        }

        // Authoritative ownership: the persisted assignment row, never the
        // request. Read-only access to CustomerBasedSendingServer, which
        // §4.11 permits and this slice adds no column or method to.
        $assignment = CustomerBasedSendingServer::query()
            ->where('sending_server', $sendingServerId)
            ->where('status', 1)
            ->first();

        if ($assignment === null || $assignment->business_id === null) {
            return false;
        }

        $business = Business::query()->find((int) $assignment->business_id);

        if (! $business instanceof Business) {
            return false;
        }

        // A managed Business's traffic is never labelled BYO.
        if (app(BusinessMessagingIdentityResolver::class)->resolveForBusiness($business) !== null) {
            return false;
        }

        app(UsageWalletManager::class)->recordMeasurement(
            $business,
            PlatformFeature::MessagingTransport,
            $quantity,
            self::MEASUREMENT_UNIT,
            'byo:' . $sendIdentity,
            MessagingTransportMode::Byo->value,
        );

        return true;
    }

    /**
     * Whether a failure from attempt() is a managed-path conflict (which
     * must fail closed) rather than an ordinary legacy outcome.
     */
    public static function isManagedConflict(\Throwable $e): bool
    {
        return $e instanceof MessagingIdentityConflictException;
    }
}
