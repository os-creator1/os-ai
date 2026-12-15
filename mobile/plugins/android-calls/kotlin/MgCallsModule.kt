package com.motiongrove.mobile.calls

import android.Manifest
import android.app.NotificationManager
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.provider.Settings
import androidx.core.app.NotificationManagerCompat
import com.facebook.react.bridge.Arguments
import com.facebook.react.bridge.Promise
import com.facebook.react.bridge.ReactApplicationContext
import com.facebook.react.bridge.ReactContextBaseJavaModule
import com.facebook.react.bridge.ReactMethod
import com.facebook.react.modules.core.DeviceEventManagerModule

/** The JavaScript face of the native call engine. JS never draws the call: it verifies it with the server and tells native when it is over. */
class MgCallsModule(private val rc: ReactApplicationContext) : ReactContextBaseJavaModule(rc) {
    override fun getName() = "MGCalls"

    override fun getConstants(): MutableMap<String, Any> = hashMapOf("mode" to CallsConfig.mode(rc))

    override fun initialize() {
        super.initialize()
        CallEngine.jsEmitter = { e ->
            if (rc.hasActiveReactInstance()) {
                val m = Arguments.createMap().apply { putString("type", e.type); putString("callId", e.callId); putBoolean("muted", e.muted) }
                rc.getJSModule(DeviceEventManagerModule.RCTDeviceEventEmitter::class.java).emit("MGCallsEvent", m)
                true
            } else false
        }
    }

    override fun invalidate() {
        CallEngine.jsEmitter = null
        super.invalidate()
    }

    @ReactMethod fun addListener(eventName: String) { /* required by NativeEventEmitter */ }
    @ReactMethod fun removeListeners(count: Int) { /* required by NativeEventEmitter */ }

    /** Signed in with incoming calls on: remembers the Business so a call can name it before JavaScript has run. */
    @ReactMethod
    fun setContext(business: String?) {
        CallsConfig.setContext(rc, business)
        TelecomGlue.ensureAccount(rc)
        CallNotifications.ensureChannels(rc)
    }

    /** Signed out / access revoked: nothing may ring or stay ongoing. */
    @ReactMethod
    fun clearContext() { CallEngine.clearAll(rc) }

    @ReactMethod
    fun showIncoming(callId: String, number: String?, name: String?, business: String?) {
        CallEngine.show(rc, callId, number, name, business)
    }

    @ReactMethod
    fun setActive(callId: String) { CallEngine.markActive(rc, callId) }

    @ReactMethod
    fun endCall(callId: String, reason: String) { CallEngine.end(rc, callId, reason) }

    /** Answer / decline / mute that happened before JavaScript was listening. */
    @ReactMethod
    fun drainEvents(promise: Promise) {
        val out = Arguments.createArray()
        for (e in CallEngine.drain()) {
            out.pushMap(Arguments.createMap().apply { putString("type", e.type); putString("callId", e.callId); putBoolean("muted", e.muted) })
        }
        promise.resolve(out)
    }

    /** What is and is not ready, read from the OS right now. */
    @ReactMethod
    fun getStatus(promise: Promise) {
        try {
            val nm = rc.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            CallNotifications.ensureChannels(rc)
            val ringChannelOk = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                (nm.getNotificationChannel("mg_calls_incoming_v1")?.importance ?: NotificationManager.IMPORTANCE_HIGH) != NotificationManager.IMPORTANCE_NONE
            } else true
            val map = Arguments.createMap().apply {
                putString("mode", CallsConfig.mode(rc))
                putBoolean("notifications", NotificationManagerCompat.from(rc).areNotificationsEnabled() && ringChannelOk)
                putBoolean("microphone", rc.checkSelfPermission(Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED)
                putBoolean("fullScreen", if (Build.VERSION.SDK_INT >= 34) nm.canUseFullScreenIntent() else true)
                putBoolean("account", TelecomGlue.ensureAccount(rc))
            }
            promise.resolve(map)
        } catch (t: Throwable) {
            promise.reject("status", t)
        }
    }

    @ReactMethod
    fun openNotificationSettings() {
        open(Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS).putExtra(Settings.EXTRA_APP_PACKAGE, rc.packageName))
    }

    @ReactMethod
    fun openFullScreenSettings() {
        if (Build.VERSION.SDK_INT >= 34) open(Intent(Settings.ACTION_MANAGE_APP_USE_FULL_SCREEN_INTENT, Uri.parse("package:${rc.packageName}")))
        else openNotificationSettings()
    }

    private fun open(i: Intent) {
        i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        try { rc.startActivity(i) } catch (_: Throwable) {
            try { rc.startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:${rc.packageName}")).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)) } catch (_: Throwable) { }
        }
    }
}
