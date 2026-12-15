package com.motiongrove.mobile.calls

import android.content.ComponentName
import android.content.Context
import android.net.Uri
import android.os.Build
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

    /** Outcome of the last registration attempt. [error] and [detail] are sanitized and safe to show on screen. */
    data class Registration(val ok: Boolean, val registered: Boolean, val verified: String, val error: String?, val detail: String?, val at: Long)

    @Volatile var last: Registration? = null
        private set

    /** Short, safe description of a failure: exception class and a trimmed message with digits runs and long tokens removed. */
    fun sanitize(t: Throwable): String {
        val msg = (t.message ?: "").replace(Regex("[0-9]{5,}"), "#").replace(Regex("[A-Za-z0-9_\\-]{28,}"), "…").replace(Regex("\\s+"), " ").trim()
        val cls = t.javaClass.simpleName.ifEmpty { "Throwable" }
        return if (msg.isEmpty()) cls else "$cls: ${msg.take(160)}"
    }

    private fun accountDefinition(h: PhoneAccountHandle) = PhoneAccount.builder(h, "MotionGrove")
        .setCapabilities(PhoneAccount.CAPABILITY_SELF_MANAGED)
        .setShortDescription("MotionGrove business calls")
        .addSupportedUriScheme(PhoneAccount.SCHEME_TEL)
        .build()

    /**
     * Registers (or re-registers: Telecom replaces an account with the same handle, which also refreshes one left by an older build)
     * the self-managed account and verifies it, recording exactly what happened.
     *
     * Success is decided by registerPhoneAccount() not throwing, then confirmed WITHOUT getPhoneAccount(): reading a PhoneAccount back can
     * be refused to apps without READ_PHONE_STATE, which used to turn a successful registration into a permanent "not set up". Android 13+
     * offers getOwnSelfManagedPhoneAccounts(), which only needs MANAGE_OWN_CALLS.
     */
    fun register(ctx: Context): Registration {
        val now = System.currentTimeMillis()
        val tm = try { ctx.getSystemService(Context.TELECOM_SERVICE) as? TelecomManager } catch (t: Throwable) { null }
        if (tm == null) return remember(Registration(false, false, "none", "NoTelecom: no TelecomManager on this device", null, now))
        val h = handle(ctx)
        try {
            tm.registerPhoneAccount(accountDefinition(h))
        } catch (t: Throwable) {
            return remember(Registration(false, false, "none", "register " + sanitize(t), null, now))
        }
        var verified = "register-returned"
        var detail: String? = null
        if (Build.VERSION.SDK_INT >= 33) {
            try {
                val own = tm.ownSelfManagedPhoneAccounts
                if (own.contains(h)) verified = "own-list"
                else return remember(Registration(false, true, "own-list", "Registered, but Telecom does not list the account", "own accounts: ${own.size}", now))
            } catch (t: Throwable) { detail = "own-list unavailable: " + sanitize(t) }
        }
        if (verified == "register-returned") {
            try {
                verified = if (tm.getPhoneAccount(h) != null) "lookup" else "lookup-null"
                if (verified == "lookup-null") detail = "lookup returned nothing (registration itself did not fail)"
            } catch (t: Throwable) { detail = "lookup refused: " + sanitize(t) /* not a registration failure */ }
        }
        return remember(Registration(true, true, verified, null, detail, now))
    }

    private fun remember(r: Registration): Registration { last = r; return r }

    /** True when the account is registered; registers on first use and after a failure, otherwise reuses the verified result. */
    fun ensureAccount(ctx: Context, force: Boolean = false): Boolean {
        val l = last
        return (if (!force && l != null && l.ok) l else register(ctx)).ok
    }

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
