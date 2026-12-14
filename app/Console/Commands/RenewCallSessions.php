<?php

namespace App\Console\Commands;

use App\Library\Voice\BrowserCredentialProvisioner;
use App\Models\BusinessVoiceBrowserCredential;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Keeps closed-app ringing alive without the person opening MotionGrove. For every phone with a registered native call address on a
 * still-valid session it (1) slides the mobile session expiry forward and (2) extends the Telnyx credential of the Business that phone
 * is signed into, in place. Both stop at `mobile.calls.max_session_days` after the sign-in; revoked sessions (password reset, sign
 * out everywhere), disabled accounts and signed-out phones are never touched. Bounded and idempotent.
 */
class RenewCallSessions extends Command
{
    protected $signature = 'voice:renew-call-sessions';

    protected $description = 'Extend sessions and Telnyx credentials of phones registered for native incoming calls';

    public function handle(BrowserCredentialProvisioner $provisioner): int
    {
        $within = now()->addDays((int) config('mobile.calls.renew_within_days'));
        $cap = (int) config('mobile.calls.max_session_days');
        $sessions = 0;
        $credentials = 0;

        $rows = DB::table('mobile_devices as d')
            ->join('personal_access_tokens as t', 't.id', '=', 'd.personal_access_token_id')
            ->join('users as u', 'u.id', '=', 'd.user_id')
            ->where('u.status', true)
            ->whereNotNull('d.voip_token')->where('d.voip_token', '!=', '')
            ->where('t.expires_at', '>', now())
            ->where(fn ($q) => $q->whereNull('u.password_changed_at')->orWhereColumn('t.created_at', '>', 'u.password_changed_at'))
            ->get(['d.user_id', 'd.voip_business_uid', 't.id as token_id', 't.created_at as token_created', 't.expires_at as token_expires']);

        foreach ($rows as $row) {
            $limit = \Illuminate\Support\Carbon::parse($row->token_created)->addDays($cap);
            if ($limit->lte(now())) {
                continue; // signed in too long ago: the person must open the app and sign in again
            }

            $expires = \Illuminate\Support\Carbon::parse($row->token_expires);
            if ($expires->lte($within)) {
                $next = now()->addDays(\App\Http\Controllers\Mobile\MobileAuthController::TOKEN_DAYS);
                DB::table('personal_access_tokens')->where('id', $row->token_id)->update(['expires_at' => $next->gt($limit) ? $limit : $next]);
                $sessions++;
            }

            $credential = BusinessVoiceBrowserCredential::query()
                ->whereIn('business_id', DB::table('businesses')->where('uid', (string) $row->voip_business_uid)->select('id'))
                ->where('user_id', $row->user_id)->where('agency_prospecting_channel_id', 0)
                ->where('expires_at', '>', now())->first();
            if ($credential !== null && $credential->expires_at->lte($within) && $provisioner->extend($credential)) {
                $credentials++;
            }
        }

        $this->info("Extended {$sessions} session(s) and {$credentials} credential(s).");

        return self::SUCCESS;
    }
}
