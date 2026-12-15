package com.motiongrove.mobile.calls

import android.content.Context
import android.content.Intent
import android.media.AudioAttributes
import android.media.AudioFocusRequest
import android.media.AudioManager
import android.os.Handler
import android.os.Looper
import android.telecom.CallAudioState
import android.telecom.DisconnectCause
import java.util.concurrent.CopyOnWriteArrayList

/** A message for the JavaScript side: type is "answer", "end" (decline or hang up from the call screen) or "mute". */
internal data class JsEvent(val type: String, val callId: String, val muted: Boolean = false)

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
    }

    private const val RING_TIMEOUT_MS = 45_000L
    private const val REMEMBER_ENDED_MS = 120_000L

    private val main = Handler(Looper.getMainLooper())
    private val lock = Any()
    private val recentlyEnded = LinkedHashMap<String, Long>()
    private val listeners = CopyOnWriteArrayList<() -> Unit>()
    private val pending = CopyOnWriteArrayList<JsEvent>()
    private var timeout: Runnable? = null
    private var focus: AudioFocusRequest? = null

    @Volatile var current: Entry? = null
        private set

    /** Set while a React context is alive; null means JavaScript is not running (cold start, killed). */
    @Volatile var jsEmitter: ((JsEvent) -> Boolean)? = null

    fun addListener(f: () -> Unit) { listeners.add(f) }
    fun removeListener(f: () -> Unit) { listeners.remove(f) }
    private fun changed() { main.post { listeners.forEach { try { it() } catch (_: Throwable) { } } } }

    /** Events JS has not seen yet (a decline or answer pressed before React existed). Reading clears them. */
    fun drain(): List<JsEvent> { val out = pending.toList(); pending.clear(); return out }

    private fun toJs(ctx: Context, e: JsEvent) {
        val emit = jsEmitter
        val delivered = try { emit?.invoke(e) == true } catch (_: Throwable) { false }
        // Not delivered (React not running, or not ready yet): keep it for JavaScript to read when it starts.
        if (!delivered) {
            pending.add(e)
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
        changed()
        return true
    }

    /** Telecom created the connection for the call. */
    fun attach(callId: String, c: MgConnection) {
        val e = current
        if (e != null && e.callId == callId) {
            e.connection = c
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
            timeout = null
        }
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
        pending.clear()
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
        CallNotifications.cancel(app)
        releaseAudio(app)
        changed()
    }

    private fun prune() {
        val now = System.currentTimeMillis()
        val it = recentlyEnded.entries.iterator()
        while (it.hasNext()) if (now - it.next().value > REMEMBER_ENDED_MS) it.remove()
    }

    private fun takeAudio(app: Context) {
        try {
            val am = app.getSystemService(Context.AUDIO_SERVICE) as AudioManager
            val req = AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN_TRANSIENT)
                .setAudioAttributes(AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_VOICE_COMMUNICATION).setContentType(AudioAttributes.CONTENT_TYPE_SPEECH).build())
                .setOnAudioFocusChangeListener { }
                .build()
            focus = req
            am.requestAudioFocus(req)
            am.mode = AudioManager.MODE_IN_COMMUNICATION
        } catch (_: Throwable) { }
    }

    private fun releaseAudio(app: Context) {
        try {
            val am = app.getSystemService(Context.AUDIO_SERVICE) as AudioManager
            focus?.let { am.abandonAudioFocusRequest(it) }
            focus = null
            @Suppress("DEPRECATION")
            am.isSpeakerphoneOn = false
            am.mode = AudioManager.MODE_NORMAL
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
