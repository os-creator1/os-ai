package com.motiongrove.mobile.calls

import android.app.Service
import android.content.Intent
import android.content.pm.ServiceInfo
import android.os.Build
import android.os.IBinder

/**
 * Foreground service for the life of a ringing or ongoing call (type phoneCall). It keeps the process alive when the app was swiped
 * away and lets the incoming-call notification take over a locked screen. It owns no state: it shows whatever [CallEngine] holds and
 * stops itself as soon as there is no call.
 */
class MgCallService : Service() {
    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val e = CallEngine.current
        if (e == null) {
            // Started for a call that is already gone: satisfy the foreground contract, then leave.
            try { stopForeground(STOP_FOREGROUND_REMOVE) } catch (_: Throwable) { }
            stopSelf()
            return START_NOT_STICKY
        }
        val n = CallNotifications.build(this, e)
        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) startForeground(CallNotifications.ID, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_PHONE_CALL)
            else startForeground(CallNotifications.ID, n)
        } catch (_: Throwable) {
            // Not allowed to run as a foreground service right now: the notification alone must still ring.
            CallNotifications.notify(this, n)
        }
        return START_NOT_STICKY
    }
}
