package com.motiongrove.mobile.calls

import android.app.ActivityManager
import android.content.Context
import android.content.Intent
import android.media.AudioAttributes
import android.media.AudioFocusRequest
import android.media.AudioManager
import android.media.RingtoneManager
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.telecom.CallAudioState
import android.telecom.DisconnectCause
import java.util.concurrent.CopyOnWriteArrayList

/** A message for the JavaScript side: type is "answer", "end" (decline or hang up from the call screen) or "mute". */
internal data class JsEvent(val type: String, val callId: String, val muted: Boolean = false, val at: Long = System.currentTimeMillis())

/**
 * The single owner of call state. Everything that can change a call (the push handler, Telecom, the notification buttons, the call
 * screen, JavaScript) goes through here, so a ring can never be left behind: every path ends in [dismiss].
 *
 * One call at a time: a second, different call while one is ringing or active is ignored (the server already treats the user as busy).
 */
internal object CallEngine {
    enum class State { RINGING, ANSWERED, ACTIVE }

    class Entry(val callId: String, var number: String, var name: String?, var business: String?) {
        @Volatile var state = State.RINGING
        @Volatile var answeredAt = 0L
        @Volatile var muted = false
        @Volatile var speaker = false
        @Volatile var bluetooth = false
        @Volatile var bluetoothAvailable = false
        @Volatile var connection: MgConnection? = null
        @Volatile var alerted = false
    }

    private const val RING_TIMEOUT_MS = 45_000L
    // Answered but the audio never came up (JavaScript never reported it connected): never stay on "Connecting…" for ever.
    private const val ANSWER_TIMEOUT_MS = 30_000L
    private const val REMEMBER_ENDED_MS = 120_000L

    private val main = Handler(Looper.getMainLooper())
    private val lock = Any()
    private val recentlyEnded = LinkedHashMap<String, Long>()
    private val listeners = CopyOnWriteArrayList<() -> Unit>()
    private const val PENDING_TTL_MS = 10 * 60_000L
    private var audioTaken = false
    private var timeout: Runnable? = null
    private var focus: AudioFocusRequest? = null

    @Volatile var current: Entry? = null
        private set

    /** Set while a React context is alive; null means JavaScript is not running (cold start, killed). */
    @Volatile var jsEmitter: ((JsEvent) -> Boolean)? = null

    /** True once the running JavaScript has subscribed to call events (a bare React instance is not enough: the bundle may still be loading). */
    @Volatile var jsSubscribed = false

    fun addListener(f: () -> Unit) { listeners.add(f) }
    fun removeListener(f: () -> Unit) { listeners.remove(f) }
    private fun changed() { main.post { listeners.forEach { try { it() } catch (_: Throwable) { } } } }

    /**
     * Events JavaScript has not seen yet (an answer or decline pressed before React was listening). Kept in storage, not just memory, so a
     * decline is not lost if the process is reclaimed before JavaScript runs. Reading clears them; very old ones are dropped.
     */
    fun drain(ctx: Context): List<JsEvent> = synchronized(pendingLock) {
        val prefs = ctx.applicationContext.getSharedPreferences("mg_calls_pending", Context.MODE_PRIVATE)
        val raw = prefs.getString("events", null)
        prefs.edit().remove("events").apply()
        val out = ArrayList<JsEvent>()
        if (raw != null) try {
            val arr = org.json.JSONArray(raw)
            val now = System.currentTimeMillis()
            for (i in 0 until arr.length()) {
                val o = arr.getJSONObject(i)
                val at = o.optLong("at", 0L)
                if (now - at <= PENDING_TTL_MS) out.add(JsEvent(o.getString("type"), o.getString("callId"), o.optBoolean("muted", false), at))
            }
        } catch (_: Throwable) { }
        out
    }

    private val pendingLock = Any()

    private fun queue(ctx: Context, e: JsEvent) = synchronized(pendingLock) {
        val prefs = ctx.applicationContext.getSharedPreferences("mg_calls_pending", Context.MODE_PRIVATE)
        val arr = try { org.json.JSONArray(prefs.getString("events", "[]")) } catch (_: Throwable) { org.json.JSONArray() }
        arr.put(org.json.JSONObject().put("type", e.type).put("callId", e.callId).put("muted", e.muted).put("at", e.at))
        prefs.edit().putString("events", arr.toString()).apply()
    }

    private fun toJs(ctx: Context, e: JsEvent) {
        val emit = jsEmitter
        val delivered = try { emit?.invoke(e) == true } catch (_: Throwable) { false }
        // Not delivered (React not running, or not listening yet): keep it for JavaScript to read when it starts.
        if (!delivered) {
            queue(ctx, e)
            if (e.type == "answer") launchApp(ctx)
        }
    }

    /** Shows (or updates) the ringing call. Returns false if it was ignored (signed out, busy, or already finished). */
    fun show(ctx: Context, callId: String, number: String?, name: String?, business: String?): Boolean {
        val app = ctx.applicationContext
        if (!CallsConfig.selfManaged(app) || !CallsConfig.enabled(app)) return false
        val created: Entry
        synchronized(lock) {
            prune()
            if (recentlyEnded.containsKey(callId)) return false
            val cur = current
            if (cur != null) {
                if (cur.callId != callId) return false // busy
                if (!number.isNullOrBlank()) cur.number = number
                if (!name.isNullOrBlank()) cur.name = name
                if (!business.isNullOrBlank()) cur.business = business
                changed()
                CallNotifications.refresh(app, cur)
                return true
            }
            created = Entry(callId, number?.takeIf { it.isNotBlank() } ?: "", name?.takeIf { it.isNotBlank() }, business?.takeIf { it.isNotBlank() } ?: CallsConfig.business(app))
            current = created
            val t = Runnable { end(app, callId, "unanswered") }
            timeout = t
            main.postDelayed(t, RING_TIMEOUT_MS)
        }
        // Register with Telecom (best effort) and ALWAYS show our own UI: a refusal or a missing callback must not silence the ring.
        TelecomGlue.addIncoming(app, created)
        CallNotifications.showRinging(app, created)
        // With MotionGrove open in front, Android only shows a small heads-up for a full-screen call notification. Open the call screen
        // ourselves so an incoming call is never missed while the app is in use.
        Ringer.start(app)
        val front = appInForeground()
        Crumbs.add(app, if (front) "app in front: opening the call screen" else "app not in front: heads-up and full-screen notification")
        if (front) {
            main.post {
                try { app.startActivity(Intent(app, CallActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_REORDER_TO_FRONT)) } catch (_: Throwable) { }
            }
        }
        changed()
        return true
    }

    private fun appInForeground(): Boolean = try {
        val info = ActivityManager.RunningAppProcessInfo()
        ActivityManager.getMyMemoryState(info)
        info.importance == ActivityManager.RunningAppProcessInfo.IMPORTANCE_FOREGROUND
    } catch (_: Throwable) { false }

    /** Telecom created the connection for the call. */
    fun attach(callId: String, c: MgConnection) {
        val e = current
        if (e != null && e.callId == callId) {
            e.connection = c
            // The call may have been answered before Telecom created its connection: bring Telecom's state up to date.
            if (e.state != State.RINGING) c.setActive()
        } else {
            c.setDisconnected(DisconnectCause(DisconnectCause.CANCELED))
            c.destroy()
        }
    }

    fun onTelecomFailed(ctx: Context, callId: String) {
        val e = current ?: return
        if (e.callId == callId && e.state == State.RINGING) CallNotifications.showRinging(ctx.applicationContext, e)
    }

    fun onShowUi(ctx: Context) {
        val e = current ?: return
        if (e.state == State.RINGING) CallNotifications.showRinging(ctx.applicationContext, e)
    }

    /** The person pressed Answer (notification, call screen or Telecom). */
    fun answer(ctx: Context, callId: String): Boolean {
        val app = ctx.applicationContext
        val e: Entry
        synchronized(lock) {
            e = current ?: return false
            if (e.callId != callId || e.state != State.RINGING) return false
            e.state = State.ANSWERED
            e.answeredAt = System.currentTimeMillis()
            timeout?.let { main.removeCallbacks(it) }
            val t = Runnable {
                val cur = current
                if (cur != null && cur.callId == callId && cur.state == State.ANSWERED) {
                    toJs(app, JsEvent("end", callId)) // so JavaScript releases the server call and the audio leg too
                    end(app, callId, "failed")
                }
            }
            timeout = t
            main.postDelayed(t, ANSWER_TIMEOUT_MS)
        }
        Ringer.stop()
        e.connection?.setActive()
        takeAudio(app)
        CallNotifications.showOngoing(app, e)
        toJs(app, JsEvent("answer", callId))
        changed()
        return true
    }

    /** Decline from the ringing screen or notification. */
    fun decline(ctx: Context, callId: String) {
        val e = current ?: return
        if (e.callId != callId) return
        toJs(ctx.applicationContext, JsEvent("end", callId))
        dismiss(ctx.applicationContext, callId, DisconnectCause.REJECTED)
    }

    /** End from the ongoing-call screen or notification. */
    fun hangup(ctx: Context, callId: String) {
        val e = current ?: return
        if (e.callId != callId) return
        toJs(ctx.applicationContext, JsEvent("end", callId))
        dismiss(ctx.applicationContext, callId, DisconnectCause.LOCAL)
    }

    /** JavaScript decided the call is over (caller hung up, answered elsewhere, expired, failed, sign-out). Safe to call twice. */
    fun end(ctx: Context, callId: String, reason: String) {
        // Remember it even if nothing is showing: a late or duplicate wake-up for a finished call must not ring.
        synchronized(lock) { recentlyEnded[callId] = System.currentTimeMillis() }
        val cause = when (reason) {
            "unanswered" -> DisconnectCause.MISSED
            "failed" -> DisconnectCause.ERROR
            "answered_elsewhere", "declined_elsewhere" -> DisconnectCause.CANCELED
            else -> DisconnectCause.REMOTE
        }
        dismiss(ctx.applicationContext, callId, cause)
    }

    /** JavaScript reports the audio is connected: the ongoing-call UI and timer start from here. */
    fun markActive(ctx: Context, callId: String) {
        val e = current ?: return
        if (e.callId != callId) return
        if (e.state == State.RINGING) return
        synchronized(lock) { timeout?.let { main.removeCallbacks(it) }; timeout = null } // connected: the answer deadline is over
        // The timer counts connected time: it starts when the audio does, not when Answer was pressed.
        if (e.state == State.ANSWERED) e.answeredAt = System.currentTimeMillis()
        e.state = State.ACTIVE
        e.connection?.setActive()
        CallNotifications.showOngoing(ctx.applicationContext, e)
        changed()
    }

    fun setMuted(ctx: Context, callId: String, muted: Boolean) {
        val e = current ?: return
        if (e.callId != callId) return
        e.muted = muted
        toJs(ctx.applicationContext, JsEvent("mute", callId, muted))
        changed()
    }

    fun setSpeaker(ctx: Context, on: Boolean) {
        val e = current ?: return
        e.speaker = on
        if (on) e.bluetooth = false
        val c = e.connection
        if (c != null) {
            @Suppress("DEPRECATION")
            c.setAudioRoute(if (on) CallAudioState.ROUTE_SPEAKER else CallAudioState.ROUTE_EARPIECE)
        } else {
            @Suppress("DEPRECATION")
            (ctx.applicationContext.getSystemService(Context.AUDIO_SERVICE) as AudioManager).isSpeakerphoneOn = on
        }
        changed()
    }

    fun setBluetooth(on: Boolean) {
        val e = current ?: return
        val c = e.connection ?: return
        e.bluetooth = on
        if (on) e.speaker = false
        @Suppress("DEPRECATION")
        c.setAudioRoute(if (on) CallAudioState.ROUTE_BLUETOOTH else CallAudioState.ROUTE_EARPIECE)
        changed()
    }

    fun onAudioState(state: CallAudioState?) {
        val e = current ?: return
        if (state == null) return
        e.speaker = state.route == CallAudioState.ROUTE_SPEAKER
        e.bluetooth = state.route == CallAudioState.ROUTE_BLUETOOTH
        e.bluetoothAvailable = (state.supportedRouteMask and CallAudioState.ROUTE_BLUETOOTH) != 0
        changed()
    }

    /** Sign-out, revoked access, process teardown: nothing may keep ringing or stay ongoing. */
    fun clearAll(ctx: Context) {
        val app = ctx.applicationContext
        val e = current
        if (e != null) dismiss(app, e.callId, DisconnectCause.LOCAL)
        CallsConfig.clear(app)
        synchronized(pendingLock) { app.getSharedPreferences("mg_calls_pending", Context.MODE_PRIVATE).edit().clear().apply() }
    }

    private fun dismiss(app: Context, callId: String, cause: Int) {
        val e: Entry
        synchronized(lock) {
            e = current ?: return
            if (e.callId != callId) return
            current = null
            timeout?.let { main.removeCallbacks(it) }
            timeout = null
            recentlyEnded[callId] = System.currentTimeMillis()
        }
        val c = e.connection
        e.connection = null
        if (c != null) { try { c.setDisconnected(DisconnectCause(cause)); c.destroy() } catch (_: Throwable) { } }
        Ringer.stop()
        CallNotifications.cancel(app)
        releaseAudio(app)
        changed()
    }

    private fun prune() {
        val now = System.currentTimeMillis()
        val it = recentlyEnded.entries.iterator()
        while (it.hasNext()) if (now - it.next().value > REMEMBER_ENDED_MS) it.remove()
    }

    private var previousMode = AudioManager.MODE_NORMAL

    private fun takeAudio(app: Context) {
        try {
            val am = app.getSystemService(Context.AUDIO_SERVICE) as AudioManager
            val req = AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN_TRANSIENT)
                .setAudioAttributes(AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_VOICE_COMMUNICATION).setContentType(AudioAttributes.CONTENT_TYPE_SPEECH).build())
                .setOnAudioFocusChangeListener { }
                .build()
            focus = req
            previousMode = am.mode
            am.requestAudioFocus(req)
            am.mode = AudioManager.MODE_IN_COMMUNICATION
            audioTaken = true
        } catch (_: Throwable) { }
    }

    /** Only undoes what THIS call changed: a ring that was never answered must not disturb another app's or a phone call's audio. */
    private fun releaseAudio(app: Context) {
        if (!audioTaken) return
        audioTaken = false
        try {
            val am = app.getSystemService(Context.AUDIO_SERVICE) as AudioManager
            focus?.let { am.abandonAudioFocusRequest(it) }
            focus = null
            @Suppress("DEPRECATION")
            am.isSpeakerphoneOn = false
            am.mode = previousMode
        } catch (_: Throwable) { }
    }

    /** Answered with React Native not running: start the app (hidden behind the call screen) so the call can be connected. */
    private fun launchApp(ctx: Context) {
        try {
            val i = ctx.packageManager.getLaunchIntentForPackage(ctx.packageName) ?: return
            i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
            ctx.startActivity(i)
            main.postDelayed({
                try {
                    ctx.startActivity(Intent(ctx, CallActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_REORDER_TO_FRONT))
                } catch (_: Throwable) { }
            }, 400)
        } catch (_: Throwable) { }
    }
}

/**
 * Plays the phone's ringtone itself while a call rings. The notification channel's sound is not enough: Samsung and the user's own channel
 * settings can silence it. Respects the ringer switch: silent and vibrate modes stay quiet.
 */
internal object Ringer {
    private var ringtone: android.media.Ringtone? = null

    @Synchronized fun start(ctx: Context) {
        stop()
        try {
            val am = ctx.getSystemService(Context.AUDIO_SERVICE) as AudioManager
            if (am.ringerMode != AudioManager.RINGER_MODE_NORMAL) { Crumbs.add(ctx, "ringtone skipped: phone is on silent or vibrate"); return }
            val r = RingtoneManager.getRingtone(ctx, RingtoneManager.getDefaultUri(RingtoneManager.TYPE_RINGTONE)) ?: run { Crumbs.add(ctx, "ringtone skipped: none available"); return }
            r.audioAttributes = AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_NOTIFICATION_RINGTONE).setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION).build()
            if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.P) r.isLooping = true
            r.play()
            ringtone = r
            Crumbs.add(ctx, "ringtone started")
        } catch (e: Throwable) { Crumbs.add(ctx, "ringtone failed: " + e.javaClass.simpleName) }
    }

    @Synchronized fun stop() {
        try { ringtone?.stop() } catch (_: Throwable) { }
        ringtone = null
    }
}
