<?php

namespace App\Library\AgencyOutreach;

use App\Models\AgencyProspectingChannel;
use App\Models\Workspace;

/**
 * Whether Outreach should offer the "Set up phone" shortcut: Outreach (and
 * Conversations/Automations) send from the agency's chosen sender, so it is needed
 * until that sender can actually send — the agency's own Telnyx account when it has
 * chosen one (AgencyByoSender), otherwise its MotionGrove number (the same
 * MessagingReadinessReader the Phone & Messaging page reads), so the two can never
 * disagree. Read-only: no provider call.
 */
final class PhoneSetupHint
{
    public function __construct(private readonly MessagingReadinessReader $readiness)
    {
    }

    public function needed(Workspace $workspace): bool
    {
        $business = AgencyOutreachBusinessResolver::forWorkspace($workspace);

        if ($business === null) {
            return true;
        }

        // A chosen own-Telnyx sender means a number IS configured; whether it can send right now is
        // reported by problem(), never as "not set up".
        if (AgencyByoSender::selectedChannel($business) !== null) {
            return false;
        }

        return ($this->readiness->situation($business)['state'] ?? null) !== 'ready';
    }

    /** Stored codes that describe the shared Telnyx connection rather than one number. */
    private const ACCOUNT_CODES = ['invalid_api_key', 'missing_credentials', 'unverified', 'disconnected'];

    /**
     * A configured sender that cannot send now: its last four digits, its real status, and whether the cause is
     * this one number or the shared Telnyx account. Null when setup is missing (see needed()) or sending works.
     *
     * @return array{scope: 'number'|'account', last4: string, code: string, message: string}|null
     */
    public function problem(Workspace $workspace): ?array
    {
        $business = AgencyOutreachBusinessResolver::forWorkspace($workspace);
        $byo = AgencyByoSender::selectedChannel($business);

        if ($byo === null) {
            return null;
        }

        $state = AgencyByoSender::sendReadiness($byo);

        if ($state['ok']) {
            return null;
        }

        $code = (string) $state['code'];
        $account = in_array($code, self::ACCOUNT_CODES, true);

        // A restriction is stored per number. When every live number on this one Telnyx account is restricted,
        // it is the account, not a single number.
        if ($code === 'sender_restricted') {
            // Each connected number has its own SendingServer row; numbers of one Telnyx account share its Messaging profile.
            $profile = trim((string) $byo->sendingServer?->c1);
            $siblings = $profile === '' ? collect([$byo]) : AgencyProspectingChannel::query()
                ->where('workspace_id', (int) $byo->workspace_id)
                ->where('provider', $byo->provider)
                ->where('status', '!=', AgencyProspectingChannel::STATUS_DISCONNECTED)
                ->with('sendingServer')
                ->get()
                ->filter(fn ($c) => trim((string) $c->sendingServer?->c1) === $profile);
            $account = $siblings->count() > 1 && $siblings->every(fn ($c) => AgencyByoSender::restrictionActive($c));
        }

        return [
            'scope' => $account ? 'account' : 'number',
            'last4' => substr(preg_replace('/\D/', '', (string) $byo->sender_number), -4),
            'code' => $code,
            'message' => (string) $state['message'],
        ];
    }
}
