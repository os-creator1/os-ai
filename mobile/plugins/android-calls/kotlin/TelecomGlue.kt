package com.motiongrove.mobile.calls

import android.content.ComponentName
import android.content.Context
import android.net.Uri
import android.os.Bundle
import android.telecom.PhoneAccount
import android.telecom.PhoneAccountHandle
import android.telecom.TelecomManager

/**
 * Registers MotionGrove as a SELF-MANAGED calling app and reports incoming calls to Telecom. A self-managed account needs no user
 * action in system settings (unlike a normal calling account), is never the default dialer and does not touch SIM settings.
 * Every call is best effort: if Telecom refuses, the call screen is still shown by [CallNotifications].
 */
internal object TelecomGlue {
    const val EXTRA_CALL_ID = "mg_call_id"

    fun handle(ctx: Context) = PhoneAccountHandle(ComponentName(ctx, MgConnectionService::class.java), "motiongrove-calls")

    fun ensureAccount(ctx: Context): Boolean = try {
        val tm = ctx.getSystemService(Context.TELECOM_SERVICE) as TelecomManager
        val h = handle(ctx)
        if (tm.getPhoneAccount(h) == null) {
            val account = PhoneAccount.builder(h, "MotionGrove")
                .setCapabilities(PhoneAccount.CAPABILITY_SELF_MANAGED)
                .addSupportedUriScheme(PhoneAccount.SCHEME_TEL)
                .build()
            tm.registerPhoneAccount(account)
        }
        tm.getPhoneAccount(h) != null
    } catch (_: Throwable) { false }

    fun addIncoming(ctx: Context, e: CallEngine.Entry) {
        try {
            if (!ensureAccount(ctx)) return
            val tm = ctx.getSystemService(Context.TELECOM_SERVICE) as TelecomManager
            val mine = Bundle().apply { putString(EXTRA_CALL_ID, e.callId) }
            val extras = Bundle().apply {
                putParcelable(TelecomManager.EXTRA_INCOMING_CALL_ADDRESS, Uri.fromParts(PhoneAccount.SCHEME_TEL, e.number.ifBlank { "unknown" }, null))
                putBundle(TelecomManager.EXTRA_INCOMING_CALL_EXTRAS, mine)
            }
            tm.addNewIncomingCall(handle(ctx), extras)
        } catch (_: Throwable) { /* our own UI is shown regardless */ }
    }
}
