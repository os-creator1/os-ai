<?php

namespace App\Library\Messaging;

use App\Enums\Messaging\BusinessMessagingIdentityStatus;
use App\Enums\Messaging\BusinessMessagingNumberStatus;
use App\Library\PlatformOwner\PlatformAdminAuditLog;
use App\Library\PlatformOwner\PlatformOwnerAuthority;
use App\Models\AppConfig;
use App\Models\Business;
use App\Models\BusinessMessagingNumber;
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

    /**
     * The selected number, only while it is still usable: active, on an active identity of a Business that
     * still belongs to a platform administrator. Null otherwise (the caller records an SMS failure).
     *
     * @return array{number: BusinessMessagingNumber, business: Business}|null
     */
    public function resolve(): ?array
    {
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

        return ['number' => $number, 'business' => $business];
    }

    /**
     * Platform Owner only. Re-reads is_admin from the database (PlatformOwnerAuthority) and refuses a number that is
     * not one of the actor's own.
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @throws ValidationException
     */
    public function select(int $actorUserId, int $numberId): BusinessMessagingNumber
    {
        $this->authority->assertAdministrator($actorUserId);

        $allowed = collect($this->optionsFor($actorUserId))->first(fn (BusinessMessagingNumber $n): bool => (int) $n->id === $numberId);

        if ($allowed === null) {
            throw ValidationException::withMessages(['number_id' => 'Choose one of your own active SMS numbers.']);
        }

        $before = $this->selectedNumberId();

        AppConfig::query()->updateOrCreate(['setting' => self::SETTING], ['value' => (string) $numberId]);

        $this->audit->record(
            $actorUserId,
            'staff_alert_sms_sender.selected',
            'business_messaging_number',
            (string) $numberId,
            'Selected the SMS number used for staff notification alerts.',
            null,
            ['from_number_id' => $before, 'to_number_id' => $numberId],
        );

        return $allowed;
    }
}
