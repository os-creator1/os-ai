package com.motiongrove.mobile.calls

import android.Manifest
import android.app.NotificationManager
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Handler
import android.os.Looper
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

    // Delivering means: a React instance exists AND the JavaScript side has said it is listening (jsReady). Until then events are queued.
    private val emitter: (JsEvent) -> Boolean = { e ->
        if (rc.hasActiveReactInstance() && CallEngine.jsSubscribed) {
            val m = Arguments.createMap().apply { putString("type", e.type); putString("callId", e.callId); putBoolean("muted", e.muted) }
            rc.getJSModule(DeviceEventManagerModule.RCTDeviceEventEmitter::class.java).emit("MGCallsEvent", m)
            true
        } else false
    }

    override fun initialize() {
        super.initialize()
        CallEngine.jsSubscribed = false // a new JavaScript runtime: it has to announce itself again
        CallEngine.jsEmitter = emitter
    }

    // React Native stops JavaScript timers while no activity is resumed (a call answered from the lock screen or the call screen, or a
    // runtime started by a push): setTimeout never fires there, which left the audio setup waiting forever. These timers live in native
    // code and wake JavaScript with an event, so they run in the background too.
    private val timerHandler = Handler(Looper.getMainLooper())
    private val timers = java.util.concurrent.ConcurrentHashMap<Int, Runnable>()

    @ReactMethod
    fun startTimer(id: Int, ms: Double) {
        val r = Runnable {
            timers.remove(id)
            if (rc.hasActiveReactInstance()) {
                rc.getJSModule(DeviceEventManagerModule.RCTDeviceEventEmitter::class.java).emit("MGCallsTimer", id)
            }
        }
        timers[id] = r
        timerHandler.postDelayed(r, ms.toLong().coerceAtLeast(0L))
    }

    @ReactMethod
    fun cancelTimer(id: Int) { timers.remove(id)?.let { timerHandler.removeCallbacks(it) } }

    override fun invalidate() {
        // Only undo what this instance installed: a newer instance may already have taken over.
        if (CallEngine.jsEmitter === emitter) { CallEngine.jsEmitter = null; CallEngine.jsSubscribed = false }
        timers.values.forEach { timerHandler.removeCallbacks(it) }
        timers.clear()
        super.invalidate()
    }

    /** One line of the JavaScript side's own progress, kept in native storage so it survives any JavaScript runtime being replaced or frozen. */
    @ReactMethod
    fun crumb(text: String) { Crumbs.add(rc, "js " + text) }

    /** JavaScript is subscribed to MGCallsEvent: from now on events are delivered live; call drainEvents right after for what came before. */
    @ReactMethod
    fun jsReady() { CallEngine.jsSubscribed = true }

    @ReactMethod fun addListener(eventName: String) { /* required by NativeEventEmitter */ }
    @ReactMethod fun removeListeners(count: Int) { /* required by NativeEventEmitter */ }

    /** Signed in with incoming calls on: remembers the Business so a call can name it before JavaScript has run. */
    @ReactMethod
    fun setContext(business: String?, promise: Promise) {
        try {
            CallsConfig.setContext(rc, business)
            CallNotifications.ensureChannels(rc)
            // Always a fresh registration: also replaces an account left by an older build, and retries after an earlier failure.
            val r = TelecomGlue.register(rc)
            promise.resolve(Arguments.createMap().apply { putBoolean("ok", r.ok); putString("error", r.error); putString("detail", r.detail); putString("verified", r.verified) })
        } catch (t: Throwable) {
            promise.resolve(Arguments.createMap().apply { putBoolean("ok", false); putString("error", "setContext " + TelecomGlue.sanitize(t)) })
        }
    }

    /** Signed out / access revoked: nothing may ring or stay ongoing. */
    @ReactMethod
    fun clearContext() { CallEngine.clearAll(rc) }

    @ReactMethod
    fun showIncoming(callId: String, number: String?, name: String?, business: String?) {
        CallEngine.show(rc, callId, number, name, business)
        // The app is open in front (it has a resumed screen): put the call screen on top of it. Android only shows a small banner for a
        // call notification while an app is in use, and a missed banner is a missed call.
        val act = rc.currentActivity
        val cur = CallEngine.current
        if (act != null && cur != null && cur.callId.equals(callId, ignoreCase = true) && cur.state == CallEngine.State.RINGING) {
            Crumbs.add(rc, "app in front (screen resumed): opening the call screen")
            Handler(Looper.getMainLooper()).post {
                try { act.startActivity(Intent(act, CallActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_REORDER_TO_FRONT or Intent.FLAG_ACTIVITY_SINGLE_TOP)) } catch (_: Throwable) { }
            }
        }
    }

    @ReactMethod
    fun setSpeaker(on: Boolean) { CallEngine.setSpeaker(rc, on) }

    @ReactMethod
    fun setActive(callId: String) { CallEngine.markActive(rc, callId) }

    @ReactMethod
    fun endCall(callId: String, reason: String) { CallEngine.end(rc, callId, reason) }

    /** Answer / decline / mute that happened before JavaScript was listening. */
    @ReactMethod
    fun drainEvents(promise: Promise) {
        val out = Arguments.createArray()
        for (e in CallEngine.drain(rc)) {
            out.pushMap(Arguments.createMap().apply { putString("type", e.type); putString("callId", e.callId); putBoolean("muted", e.muted) })
        }
        promise.resolve(out)
    }

    /**
     * Why this app's recent processes died, as recorded by Android itself (crash, low memory, frozen, stopped by the user...), newest
     * first, plus how old the current process is. Shows whether a push-started process was killed before it could finish a call.
     */
    @ReactMethod
    fun getExitReasons(promise: Promise) {
        val out = Arguments.createArray()
        try {
            out.pushString("This process started " + ((android.os.SystemClock.elapsedRealtime() - android.os.Process.getStartElapsedRealtime()) / 1000) + "s ago")
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                val am = rc.getSystemService(Context.ACTIVITY_SERVICE) as android.app.ActivityManager
                val now = System.currentTimeMillis()
                for (i in am.getHistoricalProcessExitReasons(rc.packageName, 0, 8)) {
                    val name = when (i.reason) {
                        1 -> "EXIT_SELF"; 2 -> "SIGNALED"; 3 -> "LOW_MEMORY"; 4 -> "CRASH"; 5 -> "CRASH_NATIVE"; 6 -> "ANR"; 7 -> "INIT_FAILURE"
                        8 -> "PERMISSION_CHANGE"; 9 -> "EXCESSIVE_RESOURCE_USAGE"; 10 -> "USER_REQUESTED"; 11 -> "USER_STOPPED"; 12 -> "DEPENDENCY_DIED"
                        13 -> "OTHER"; 14 -> "FREEZER"; 15 -> "PACKAGE_STATE_CHANGE"; 16 -> "PACKAGE_UPDATED"; else -> "UNKNOWN(" + i.reason + ")"
                    }
                    val imp = when (i.importance) {
                        100 -> "foreground"; 125 -> "foreground-service"; 200 -> "visible"; 230 -> "perceptible"; 300 -> "service"; 400 -> "cached"; else -> i.importance.toString()
                    }
                    val ago = (now - i.timestamp) / 1000
                    val age = if (ago < 120) ago.toString() + "s" else (ago / 60).toString() + "m"
                    out.pushString("Exit " + age + " ago: " + name + " (was " + imp + ", status " + i.status + ")" + (i.description?.let { " " + it.take(60).replace(Regex("[0-9]{5,}"), "#") } ?: ""))
                }
            }
        } catch (_: Throwable) { /* diagnostics only */ }
        for (c in Crumbs.all(rc)) out.pushString("Native: " + c)
        promise.resolve(out)
    }

    /** What is and is not ready, read from the OS right now. */
    @ReactMethod
    fun getStatus(promise: Promise) {
        try {
            val nm = rc.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            CallNotifications.ensureChannels(rc)
            val ringChannelOk = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                (nm.getNotificationChannel(CallNotifications.CHANNEL_RING)?.importance ?: NotificationManager.IMPORTANCE_HIGH) != NotificationManager.IMPORTANCE_NONE
            } else true
            val map = Arguments.createMap().apply {
                putString("mode", CallsConfig.mode(rc))
                putBoolean("notifications", NotificationManagerCompat.from(rc).areNotificationsEnabled() && ringChannelOk)
                putBoolean("microphone", rc.checkSelfPermission(Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED)
                putBoolean("fullScreen", if (Build.VERSION.SDK_INT >= 34) nm.canUseFullScreenIntent() else true)
                val reg = TelecomGlue.last?.takeIf { it.ok } ?: TelecomGlue.register(rc)
                putBoolean("account", reg.ok)
                putString("accountVerified", reg.verified)
                putString("accountError", reg.error)
                putString("accountDetail", reg.detail)
                putInt("sdk", Build.VERSION.SDK_INT)
                putString("device", (Build.MANUFACTURER + " " + Build.MODEL).take(40))
                putBoolean("permManageOwnCalls", rc.checkSelfPermission(Manifest.permission.MANAGE_OWN_CALLS) == PackageManager.PERMISSION_GRANTED)
                putBoolean("permReadPhoneState", rc.checkSelfPermission(Manifest.permission.READ_PHONE_STATE) == PackageManager.PERMISSION_GRANTED)
                putBoolean("permPostNotifications", Build.VERSION.SDK_INT < 33 || rc.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED)
                putBoolean("contextSaved", CallsConfig.enabled(rc))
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
