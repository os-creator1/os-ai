<?php

namespace App\Library\Messaging;

use App\Enums\Messaging\BusinessMessagingIdentityStatus;
use App\Enums\Messaging\BusinessMessagingNumberStatus;
use App\Library\PlatformOwner\PlatformAdminAuditLog;
use App\Library\PlatformOwner\PlatformOwnerAuthority;
use App\Library\AgencyOutreach\AgencyOutreachBusinessResolver;
use App\Models\AgencyProspectingChannel;
use App\Models\AppConfig;
use App\Models\Business;
use App\Models\BusinessMessagingNumber;
use App\Models\SendingServer;
use App\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * The ONE SMS sender for Notify-your-team staff alerts: a managed number the Platform Owner has
 * selected from their OWN configured numbers. Every business uses it; no business can change or
 * replace it, and a business's own number is never substituted when it is missing.
 *
 * "Their own" means an active number of the managed messaging identity of a Business owned by the
 * Platform Owner account — the same managed numbers (and the same ManagedMessageDispatcher) every
 * other managed send already uses. Only the selection is stored here (app_config); the transport,
 * billing and provider call stay in the existing dispatcher.
 */
class PlatformStaffAlertSender
{
    public const SETTING = 'staff_alert_sms_number_id';

    /**
     * An agency's existing BYO Telnyx connection + number, as the alternative to a managed number. Stored as JSON
     * {channel_id, sending_server_id, number}: the owning connection AND the number, so a channel that was repointed to
     * another connection or number stops matching instead of silently sending from something else. No credential is copied.
     * Exactly one of the two settings is ever set.
     */
    public const BYO_SETTING = 'staff_alert_sms_byo_channel_id';

    public function __construct(
        private readonly PlatformOwnerAuthority $authority,
        private readonly PlatformAdminAuditLog $audit,
    ) {
    }

    /**
     * The numbers this Platform Owner may choose from.
     *
     * @return list<BusinessMessagingNumber>
     */
    public function optionsFor(int $ownerUserId): array
    {
        return BusinessMessagingNumber::query()
            ->where('status', BusinessMessagingNumberStatus::Active->value)
            ->whereIn('business_messaging_identity_id', function ($query) use ($ownerUserId) {
                $query->select('id')->from('business_messaging_identities')
                    ->where('status', BusinessMessagingIdentityStatus::Active->value)
                    ->whereIn('business_id', Business::query()->where('customer_id', $ownerUserId)->select('id'));
            })
            ->orderBy('id')
            ->get()
            ->all();
    }

    /** The stored choice, usable or not (for the settings screen). */
    public function selectedNumberId(): ?int
    {
        $value = AppConfig::query()->where('setting', self::SETTING)->value('value');

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** @return array{channel_id: int, sending_server_id: int, number: string}|null the stored BYO choice, usable or not */
    public function selectedByo(): ?array
    {
        $decoded = json_decode((string) AppConfig::query()->where('setting', self::BYO_SETTING)->value('value'), true);

        return is_array($decoded) && (int) ($decoded['channel_id'] ?? 0) > 0
            ? ['channel_id' => (int) $decoded['channel_id'], 'sending_server_id' => (int) ($decoded['sending_server_id'] ?? 0), 'number' => (string) ($decoded['number'] ?? '')]
            : null;
    }

    public function selectedByoChannelId(): ?int
    {
        return $this->selectedByo()['channel_id'] ?? null;
    }

    /**
     * The BYO Telnyx connections the Platform Owner may choose a staff-alert sender from: every active Telnyx channel of
     * an agency Workspace that has its own single active Business (the shape the BYO dispatcher itself requires).
     * Readiness (verified key, no restriction) is re-proven by the dispatcher at send time.
     *
     * @return list<AgencyProspectingChannel>
     */
    public function byoOptions(): array
    {
        return AgencyProspectingChannel::query()
            ->where('provider', SendingServer::TYPE_TELNYX)
            ->where('status', AgencyProspectingChannel::STATUS_ACTIVE)
            ->orderBy('id')
            ->get()
            ->filter(fn (AgencyProspectingChannel $c): bool => $this->ownBusinessOf($c) !== null)
            ->values()
            ->all();
    }

    public function ownBusinessOf(AgencyProspectingChannel $channel): ?Business
    {
        $workspace = Workspace::query()->find((int) $channel->workspace_id);

        return $workspace === null ? null : AgencyOutreachBusinessResolver::forWorkspace($workspace);
    }

    /**
     * The selected sender, only while it is still usable, or null (the caller records an SMS failure and never substitutes
     * another sender).
     *
     *   managed  an active number on an active identity of a Business that still belongs to a platform administrator
     *   byo      an active Telnyx channel of that administrator's own Workspace; its readiness is re-proven by the dispatcher
     *
     * @return array{kind: 'managed', number: BusinessMessagingNumber, business: Business}|array{kind: 'byo', channel: AgencyProspectingChannel, business: Business}|null
     */
    public function resolve(): ?array
    {
        $byo = $this->selectedByo();

        if ($byo !== null) {
            $channel = AgencyProspectingChannel::query()->find($byo['channel_id']);
            $business = $channel === null ? null : $this->ownBusinessOf($channel);

            // The saved connection AND number must still be the channel's: a repointed or renumbered channel is unavailable.
            if ($channel === null || $business === null
                || $channel->provider !== SendingServer::TYPE_TELNYX
                || $channel->status !== AgencyProspectingChannel::STATUS_ACTIVE
                || (int) $channel->sending_server_id !== $byo['sending_server_id']
                || E164Normalizer::normalize((string) $channel->sender_number) !== $byo['number']) {
                return null;
            }

            return ['kind' => 'byo', 'channel' => $channel, 'business' => $business];
        }

        $id = $this->selectedNumberId();
        $number = $id === null ? null : BusinessMessagingNumber::query()->find($id);

        if ($number === null || $number->status !== BusinessMessagingNumberStatus::Active) {
            return null;
        }

        $identity = $number->identity ?? null;
        $business = $identity === null || $identity->status !== BusinessMessagingIdentityStatus::Active
            ? null
            : Business::query()->find((int) $identity->business_id);

        $owner = $business === null ? null : \App\Models\User::query()->find((int) $business->customer_id);

        if ($business === null || $owner === null || ! $owner->is_admin) {
            return null;
        }

        return ['kind' => 'managed', 'number' => $number, 'business' => $business];
    }

    /**
     * Platform Owner only. Re-reads is_admin from the database (PlatformOwnerAuthority). A managed number must be one of the
     * actor's own; a BYO connection must be one listed by byoOptions(). Choosing one kind clears the other, so there is always exactly one sender.
     *
     * @param 'managed'|'byo' $kind
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @throws ValidationException
     */
    public function select(int $actorUserId, int $id, string $kind = 'managed'): void
    {
        $this->authority->assertAdministrator($actorUserId);

        $options = $kind === 'byo' ? $this->byoOptions() : $this->optionsFor($actorUserId);
        $chosen = collect($options)->first(fn ($o): bool => (int) $o->id === $id);

        if (! in_array($kind, ['managed', 'byo'], true) || $chosen === null) {
            throw ValidationException::withMessages(['number_id' => 'Choose one of the listed SMS numbers.']);
        }

        $before = ['managed' => $this->selectedNumberId(), 'byo' => $this->selectedByo()];

        AppConfig::query()->updateOrCreate(['setting' => self::SETTING], ['value' => $kind === 'managed' ? (string) $id : '']);
        AppConfig::query()->updateOrCreate(['setting' => self::BYO_SETTING], ['value' => $kind === 'byo' ? json_encode([
            'channel_id' => (int) $chosen->id,
            'sending_server_id' => (int) $chosen->sending_server_id,
            'number' => (string) E164Normalizer::normalize((string) $chosen->sender_number),
        ]) : '']);

        $this->audit->record(
            $actorUserId,
            'staff_alert_sms_sender.selected',
            $kind === 'byo' ? 'agency_prospecting_channel' : 'business_messaging_number',
            (string) $id,
            'Selected the SMS sender used for staff notification alerts.',
            null,
            ['from' => $before, 'to' => [$kind => $id]],
        );
    }
}
