package com.motiongrove.mobile.calls

import com.google.firebase.messaging.RemoteMessage
import expo.modules.notifications.service.ExpoFirebaseMessagingService
import org.json.JSONObject
import java.util.regex.Pattern

/**
 * Receives the Telnyx wake-up FCM message natively, BEFORE any JavaScript exists, and shows the call at once. It then hands the same
 * message to expo-notifications (super), which starts the JS side that verifies the call with the server and takes over from here.
 */
class MgMessagingService : ExpoFirebaseMessagingService() {
    override fun onMessageReceived(remoteMessage: RemoteMessage) {
        try { handleCall(remoteMessage.data) } catch (_: Throwable) { /* never lose the normal push path */ }
        super.onMessageReceived(remoteMessage)
    }

    private fun handleCall(data: Map<String, String>) {
        if (!CallsConfig.selfManaged(applicationContext)) return
        val raw = data["metadata"] ?: return
        val meta = JSONObject(raw)
        val id = meta.optString("call_id", meta.optString("callId", ""))
        // Same rule as the JavaScript and iOS sides: only a UUID call_id is a call, and it is the call's id everywhere.
        if (!UUID.matcher(id).matches()) return
        CallEngine.show(applicationContext, id.lowercase(), meta.optString("caller_number").ifBlank { null }, meta.optString("caller_name").ifBlank { null }, null)
    }

    private companion object {
        val UUID: Pattern = Pattern.compile("^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$")
    }
}
