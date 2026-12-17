package com.motiongrove.mobile.calls

import android.app.Notification
import android.app.Service
import android.content.Intent
import android.content.pm.ServiceInfo
import android.os.Build
import android.os.IBinder
import androidx.core.app.NotificationCompat
import com.motiongrove.mobile.R

/**
 * Foreground service for the life of a ringing or ongoing call (type phoneCall). It keeps the process alive when the app was swiped
 * away and lets the incoming-call notification take over a locked screen. It owns no state: it shows whatever [CallEngine] holds and
 * stops itself as soon as there is no call.
 *
 * Whoever calls startForegroundService() promises Android that startForeground() follows within seconds, so EVERY path here calls it,
 * even when the call is already gone: otherwise Android kills the whole app.
 */
class MgCallService : Service() {
    override fun onBind(intent: Intent?): IBinder? = null

    /**
     * While the phone only RINGS the service is a plain phoneCall one. Once the person has pressed Answer, the call needs the microphone:
     * Android only lets a service capture audio if it was started as (or upgraded to) a microphone-type one, and it allows that
     * upgrade only while the person is interacting (they just tapped Answer). So at that moment it is re-declared as phoneCall +
     * microphone; if the system refuses, it falls back to phoneCall alone and the call continues as before.
     */
    private fun foreground(n: Notification, withMic: Boolean = false): Boolean {
        val ok = foregroundInner(n, withMic)
        Crumbs.add(this, "call service: foreground " + (if (ok) "ok" else "FAILED") + (if (withMic) " (mic)" else ""))
        return ok
    }

    override fun onDestroy() { Crumbs.add(this, "call service: destroyed"); super.onDestroy() }

    private fun foregroundInner(n: Notification, withMic: Boolean): Boolean {
        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R && withMic && checkSelfPermission(android.Manifest.permission.RECORD_AUDIO) == android.content.pm.PackageManager.PERMISSION_GRANTED) {
                try {
                    startForeground(CallNotifications.ID, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_PHONE_CALL or ServiceInfo.FOREGROUND_SERVICE_TYPE_MICROPHONE)
                    return true
                } catch (t: Throwable) { Crumbs.add(this, "mic type refused " + Crumbs.why(t)) }
            }
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) startForeground(CallNotifications.ID, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_PHONE_CALL)
            else startForeground(CallNotifications.ID, n)
            return true
        } catch (t: Throwable) { Crumbs.add(this, "phoneCall type refused " + Crumbs.why(t)) }
        return try { startForeground(CallNotifications.ID, n); true } catch (_: Throwable) { false }
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val e = CallEngine.current
        if (e == null) {
            // Started for a call that is already gone: satisfy the foreground contract with a placeholder, then leave at once.
            CallNotifications.ensureChannels(this)
            val placeholder = NotificationCompat.Builder(this, CallNotifications.CHANNEL_ONGOING)
                .setSmallIcon(R.drawable.notification_icon).setContentTitle("Call ended").setPriority(NotificationCompat.PRIORITY_MIN).build()
            foreground(placeholder)
            try { stopForeground(STOP_FOREGROUND_REMOVE) } catch (_: Throwable) { }
            CallNotifications.cancelNotification(this)
            stopSelf()
            return START_NOT_STICKY
        }
        val n = CallNotifications.build(this, e)
        if (!foreground(n, e.state != CallEngine.State.RINGING)) {
            // Not allowed to run as a foreground service right now: the notification alone must still ring.
            CallNotifications.notify(this, n)
            stopSelf()
        }
        return START_NOT_STICKY
    }
}
