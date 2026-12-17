package com.motiongrove.mobile.calls

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.media.AudioAttributes
import android.media.RingtoneManager
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.app.Person
import androidx.core.content.ContextCompat
import com.motiongrove.mobile.R

/**
 * The heads-up / lock-screen side of a call: a CallStyle notification whose full-screen intent opens [CallActivity] when the phone is
 * locked (if Android allows full-screen intents; otherwise the heads-up notification still rings with Answer / Decline), the ringtone
 * and vibration (channel settings, so the person's own sound / Do Not Disturb choices apply), and the ongoing-call notification.
 */
internal object CallNotifications {
    const val CHANNEL_RING = "mg_calls_incoming_v1"
    const val CHANNEL_ONGOING = "mg_calls_ongoing_v1"
    const val ID = 4207
    const val ACTION_ANSWER = "com.motiongrove.mobile.calls.ANSWER"
    const val ACTION_DECLINE = "com.motiongrove.mobile.calls.DECLINE"
    const val ACTION_HANGUP = "com.motiongrove.mobile.calls.HANGUP"
    const val EXTRA_CALL_ID = "callId"
    private const val BRAND = 0xFFB4514A.toInt()

    fun ensureChannels(ctx: Context) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
        val nm = ctx.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        if (nm.getNotificationChannel(CHANNEL_RING) == null) {
            val ring = NotificationChannel(CHANNEL_RING, "Incoming calls", NotificationManager.IMPORTANCE_HIGH).apply {
                description = "Rings when a customer calls your business"
                setSound(
                    RingtoneManager.getDefaultUri(RingtoneManager.TYPE_RINGTONE),
                    AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_NOTIFICATION_RINGTONE).setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION).build(),
                )
                enableVibration(true)
                vibrationPattern = longArrayOf(0, 900, 700, 900, 700)
                lockscreenVisibility = Notification.VISIBILITY_PUBLIC
                setShowBadge(false)
            }
            nm.createNotificationChannel(ring)
        }
        if (nm.getNotificationChannel(CHANNEL_ONGOING) == null) {
            val on = NotificationChannel(CHANNEL_ONGOING, "Ongoing call", NotificationManager.IMPORTANCE_LOW).apply {
                description = "Shown while you are on a call"
                setSound(null, null)
                enableVibration(false)
                lockscreenVisibility = Notification.VISIBILITY_PUBLIC
                setShowBadge(false)
            }
            nm.createNotificationChannel(on)
        }
    }

    private fun title(e: CallEngine.Entry): String = Format.displayName(e.name, e.number)

    /** The smaller line under the name: the formatted number (only when the name above is not already it), then the call kind and Business. */
    private fun detail(e: CallEngine.Entry, kind: String): String {
        val number = if (e.number.isNotBlank() && title(e) != Format.number(e.number)) Format.number(e.number) else null
        return listOfNotNull(number, kind, e.business).joinToString(" · ")
    }

    private fun uiIntent(ctx: Context): PendingIntent =
        PendingIntent.getActivity(
            ctx, 1,
            Intent(ctx, CallActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )

    /** Android 12+ forbids a notification button that goes through a receiver to open an activity, so Answer is an activity intent. */
    private fun answerIntent(ctx: Context, id: String): PendingIntent =
        PendingIntent.getActivity(
            ctx, 2,
            Intent(ctx, CallActivity::class.java).setAction(ACTION_ANSWER).putExtra(EXTRA_CALL_ID, id)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )

    private fun actionIntent(ctx: Context, code: Int, action: String, id: String): PendingIntent =
        PendingIntent.getBroadcast(
            ctx, code,
            Intent(ctx, CallActionReceiver::class.java).setAction(action).putExtra(EXTRA_CALL_ID, id).setPackage(ctx.packageName),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )

    private fun person(e: CallEngine.Entry): Person = Person.Builder().setName(title(e)).setImportant(true).build()

    fun build(ctx: Context, e: CallEngine.Entry): Notification {
        ensureChannels(ctx)
        val ringing = e.state == CallEngine.State.RINGING
        // Ring (sound + vibration + heads-up) on the FIRST post only; later refreshes (name arrives, Telecom callback) update silently.
        val first = !e.alerted
        e.alerted = true
        val b = NotificationCompat.Builder(ctx, if (ringing) CHANNEL_RING else CHANNEL_ONGOING)
            .setSmallIcon(R.drawable.notification_icon)
            .setColor(BRAND)
            .setCategory(NotificationCompat.CATEGORY_CALL)
            .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
            .setOngoing(true)
            .setContentIntent(uiIntent(ctx))
            .setOnlyAlertOnce(!first)
        if (ringing) {
            b.setPriority(NotificationCompat.PRIORITY_MAX)
                .setContentTitle(title(e))
                .setContentText(detail(e, "Incoming call"))
                .setFullScreenIntent(uiIntent(ctx), true)
                .setTimeoutAfter(50_000)
                .setStyle(NotificationCompat.CallStyle.forIncomingCall(person(e), actionIntent(ctx, 3, ACTION_DECLINE, e.callId), answerIntent(ctx, e.callId)))
        } else {
            b.setPriority(NotificationCompat.PRIORITY_LOW)
                .setContentTitle(title(e))
                .setContentText(detail(e, "Call"))
                .setUsesChronometer(true)
                .setShowWhen(true)
                .setWhen(if (e.answeredAt > 0) e.answeredAt else System.currentTimeMillis())
                .setStyle(NotificationCompat.CallStyle.forOngoingCall(person(e), actionIntent(ctx, 4, ACTION_HANGUP, e.callId)))
        }
        val n = b.build()
        // Repeat the ringtone and vibration until the notification is removed (the ring ends only when the call does).
        if (ringing) n.flags = n.flags or Notification.FLAG_INSISTENT
        return n
    }

    /** Ring: as a foreground service (keeps the process alive and lets the full-screen intent through); plain notification if refused. */
    fun showRinging(ctx: Context, e: CallEngine.Entry) = post(ctx, e)

    fun showOngoing(ctx: Context, e: CallEngine.Entry) = post(ctx, e)

    fun refresh(ctx: Context, e: CallEngine.Entry) = post(ctx, e)

    private fun post(ctx: Context, e: CallEngine.Entry) {
        try {
            ContextCompat.startForegroundService(ctx, Intent(ctx, MgCallService::class.java))
            Crumbs.add(ctx, "call service: start requested (" + e.state + ")")
        } catch (t: Throwable) {
            Crumbs.add(ctx, "call service: start REFUSED " + Crumbs.why(t))
            notify(ctx, build(ctx, e))
        }
    }

    fun notify(ctx: Context, n: Notification) {
        try { (ctx.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager).notify(ID, n) } catch (_: Throwable) { }
    }

    fun cancelNotification(ctx: Context) {
        try { (ctx.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager).cancel(ID) } catch (_: Throwable) { }
    }

    fun cancel(ctx: Context) {
        try { ctx.stopService(Intent(ctx, MgCallService::class.java)) } catch (_: Throwable) { }
        cancelNotification(ctx)
    }
}
