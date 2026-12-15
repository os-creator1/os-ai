package com.motiongrove.mobile.calls

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent

/** Decline / End buttons on the call notifications. */
class CallActionReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val id = intent.getStringExtra(CallNotifications.EXTRA_CALL_ID) ?: return
        when (intent.action) {
            CallNotifications.ACTION_DECLINE -> CallEngine.decline(context, id)
            CallNotifications.ACTION_HANGUP -> CallEngine.hangup(context, id)
        }
    }
}
