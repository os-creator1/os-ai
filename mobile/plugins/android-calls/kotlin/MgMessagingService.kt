package com.motiongrove.mobile.calls

import com.google.firebase.messaging.RemoteMessage
import expo.modules.notifications.notifications.RemoteMessageSerializer
import expo.modules.notifications.service.ExpoFirebaseMessagingService
import expo.modules.notifications.service.delegates.FirebaseMessagingDelegate
import org.json.JSONObject
import java.util.regex.Pattern

/**
 * Receives the Telnyx wake-up FCM message natively, BEFORE any JavaScript exists, and shows the call at once.
 *
 * A call wake-up is NOT forwarded to expo-notifications' normal path: that path would also draw its own visible notification from the
 * message's `title`/`message` text ("Incoming call!"), which nothing ever removes (a second, stale presentation of the same call). The JS
 * side that verifies the call with the server is still started, through the same background-task hook expo uses.
 *
 * The push's caller number/name are NOT shown: Telnyx puts the number of the leg it is ringing us from there, which is OUR OWN business
 * number. The screen shows "Incoming call" until the server (authenticated) names the real caller.
 */
class MgMessagingService : ExpoFirebaseMessagingService() {
    override fun onMessageReceived(remoteMessage: RemoteMessage) {
        val handled = try { handleCall(remoteMessage.data) } catch (_: Throwable) { false }
        if (handled) {
            try {
                FirebaseMessagingDelegate.runTaskManagerTasks(applicationContext, RemoteMessageSerializer.toBundle(remoteMessage))
                return
            } catch (_: Throwable) { /* fall back to the normal path rather than lose the wake-up */ }
        }
        super.onMessageReceived(remoteMessage)
    }

    private fun handleCall(data: Map<String, String>): Boolean {
        if (!CallsConfig.selfManaged(applicationContext)) return false
        val raw = data["metadata"] ?: return false
        val meta = JSONObject(raw)
        val id = meta.optString("call_id", meta.optString("callId", ""))
        // Same rule as the JavaScript and iOS sides: only a UUID call_id is a call, and it is the call's id everywhere.
        if (!UUID.matcher(id).matches()) return false
        Crumbs.add(applicationContext, "push received, ringing")
        CallEngine.show(applicationContext, id.lowercase(), null, null, null)
        return true
    }

    private companion object {
        val UUID: Pattern = Pattern.compile("^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$")
    }
}
